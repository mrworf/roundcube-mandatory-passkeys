<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use lbuchs\WebAuthn\WebAuthn;
use MandatoryPasskeys\Envelope as E;
use PDO;
use Redis;

final class Ceremonies
{
    private WebAuthn $auth;
    private E $vault;
    private array $auditContext = [];

    public function auditContext(): array
    {
        return $this->auditContext;
    }

    public function __construct(private PDO $db, private Redis $cache, private array $config, private string $ip)
    {
        $this->auth = new WebAuthn('Webmail', parse_url($config['origin'],PHP_URL_HOST), ['none','packed','apple','fido-u2f'], true);
        $this->vault = new E($config['key']);
    }

    private function query(string $sql, mixed ...$params): \PDOStatement
    {
        $q = $this->db->prepare($sql);
        $q->execute($params);
        return $q;
    }

    // A wrong operation, challenge or reviewed change must miss the key entirely.
    // GETDEL can then consume the matching step exactly once, without a read/delete race.
    private function slot(string $kind, ?array $session, array $flow, string $proof): string
    {
        $operation = $flow['operation'] ?? '';
        if (!is_string($operation) || !preg_match('/^[0-9a-f]{32}$/D',$operation) || $proof === '') {
            throw new OperationConflict();
        }
        $scope = [session_id(),$session['id'] ?? null,$session['generation'] ?? null,
            $session['credential_id'] ?? null,$operation,$proof];
        if ($kind === 'release' && $session) {
            // The same mailbox can unlock with several passkeys. The intermediate
            // value alone cannot identify which change the user just approved.
            $scope[] = [$flow['intent'] ?? '',$flow['target'] ?? '',$flow['original'] ?? '',$flow['name'] ?? ''];
        }
        return 'mp:'.$kind.':'.hash('sha256',json_encode($scope,JSON_THROW_ON_ERROR));
    }

    private function give(string $kind, ?array $session, array $flow, string $proof, int $ttl = 120): void
    {
        $slot = $this->slot($kind,$session,$flow,$proof);
        E::require($this->cache->set($slot,json_encode($flow,JSON_THROW_ON_ERROR),['nx','ex'=>$ttl]));
    }

    private function take(string $kind, ?array $session, array $input, string $proof): array
    {
        $raw = $this->cache->rawCommand('GETDEL',$this->slot($kind,$session,$input,$proof));
        if (!is_string($raw)) {
            throw new OperationConflict();
        }
        $flow = json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        $this->auditContext = array_intersect_key($flow,array_flip(['operation','id','generation']));
        return $flow;
    }

    private function owner(array $ref, string $state): array
    {
        $a = $this->query('SELECT * FROM mp_account WHERE id=? AND generation=? AND backend=? AND state=? FOR UPDATE',
            $ref['id'],$ref['generation'],$this->config['imap_host'],$state)->fetch(PDO::FETCH_ASSOC);
        E::require((bool)$a);
        return $a;
    }

    public function valid(array $ref): bool
    {
        return (bool)$this->query("SELECT 1 FROM mp_account a JOIN mp_credential k ON a.id=k.account_id
            WHERE a.id=? AND a.generation=? AND a.state='active' AND k.verified AND k.credential_id=?
            AND a.backend=? AND a.mailbox=?", $ref['id'],$ref['generation'],$ref['credential_id'],
            $this->config['imap_host'],$ref['mailbox'])->fetchColumn();
    }

    public function listing(array $ref): array
    {
        return $this->query("SELECT name, credential_id, created_at,last_used_at,last_used_ip,last_action
            FROM mp_credential WHERE account_id=? AND generation=? AND verified ORDER BY created_at",
            $ref['id'],$ref['generation'])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function backend(string $login, #[\SensitiveParameter] string $password): bool
    {
        if ($password === '') {
            return false;
        }
        $host = $this->config['imap_host'];
        $test = ($this->config['greenmail'] ?? false) && $host === 'mail:3143';
        $url = parse_url($test ? 'imap://mail:3143' : $host);
        E::require($test || in_array($url['scheme'],['ssl','imaps','tls'],true));
        $imap = new \rcube_imap_generic();
        try {
            return $imap->connect($url['host'],$login,$password,[
                'port'=>$url['port'],'timeout'=>10,
                'ssl_mode'=>$test ? null : ($url['scheme']==='tls' ? 'tls' : 'ssl'),
                'socket_options'=>['ssl'=>['verify_peer'=>true,'verify_peer_name'=>true]]
            ]);
        } finally {
            $imap->closeConnection();
        }
    }

    private function creation(array $a, string $inner, ?array $session, string $operation): array
    {
        $exclude = array_map(fn($row)=>E::decode($row['credential_id']),$this->listing($a));
        $options = $this->auth->getCreateArgs(hex2bin($a['handle']),$a['mailbox'],$a['mailbox'],120,true,true,null,$exclude)->publicKey;
        $options->attestation = 'none';
        $challenge = E::encode($this->auth->getChallenge()->getBinaryString());
        $this->give('creation',$session,['id'=>$a['id'],'generation'=>$a['generation'],'first'=>!$session,
            'operation'=>$operation,'challenge'=>$challenge],$challenge);
        return compact('options','operation','inner') + ['binding'=>hash('sha256',E::context($a))];
    }

    private function begin(array $input): array
    {
        $target = Mailbox::resolve($this->config,$input['mailbox']);
        $secret = random_bytes(32);
        $operation = Audit::operation();
        $this->auditContext = ['operation'=>$operation];
        E::require((new Enrollment($this->db))->redeem($target,$input['invitation'],$secret,
            function ($mailbox,$account) use ($input) {
                $this->auditContext += $account;
                return $this->backend($mailbox->login,$input['password']);
            },$this->ip,$operation));
        return Audit::atomic($this->db, function (Audit $audit) use ($input,$secret,$operation) {
            $a = $this->query("SELECT a.* FROM mp_account a JOIN mp_enrollment e ON e.account_id=a.id
                WHERE e.phase='browser' AND e.digest=? AND e.expires_at>now() AND a.state='registering'
                FOR UPDATE OF a",hash('sha256',$secret))->fetch(PDO::FETCH_ASSOC);
            E::require((bool)$a);
            [$cipher,$inner] = $this->vault->create($a,$input['password']);
            $this->query('INSERT INTO mp_vault VALUES (?,?,?)',$a['id'],$a['generation'],$cipher);
            $this->query('DELETE FROM mp_enrollment WHERE account_id=?',$a['id']);
            return $this->creation($a,$inner,null,$operation);
        });
    }

    private function client(array $input): array
    {
        $json = E::decode($input['client']);
        $data = json_decode($json,true,12,JSON_THROW_ON_ERROR);
        E::require($data['origin']===$this->config['origin'] && !($data['crossOrigin'] ?? false));
        return [$json,$data['challenge']];
    }

    private function register(array $input, ?array $session): array
    {
        [$client,$challenge] = $this->client($input);
        $flow = $this->take('creation',$session,$input,$challenge);
        E::require($flow['first'] === ($session === null) && (!$session || $session['id']===$flow['id']));
        $key = $this->auth->processCreate($client,E::decode($input['attestation']),
            E::decode($flow['challenge']),true,true,false);
        $id = E::encode((string)$key->credentialId);
        E::require($id === $input['credential'] && strlen(E::decode($input['wrapped']))===100);
        $name = self::name($input['name']);
        Audit::atomic($this->db, function (Audit $audit) use ($flow,$id,$key,$input,$name,$session) {
            $a = $this->owner($flow,$flow['first'] ? 'registering' : 'active');
            E::require(!$session || $this->valid($session));
            $this->query("DELETE FROM mp_credential WHERE account_id=? AND NOT verified AND pending_until<now()", $a['id']);
            $this->query("INSERT INTO mp_credential(credential_id,account_id,generation,public_key,wrapped_key,name,counter,pending_until)
                VALUES (?,?,?,?,?,?,?,now()+interval '10 minutes')",$id,$a['id'],$a['generation'],$key->credentialPublicKey,
                $input['wrapped'],$name,$key->signatureCounter ?? 0);
            if ($flow['first']) {
                $this->query("UPDATE mp_account SET state='verifying' WHERE id=?",$a['id']);
            }
            $audit->record('registered',$a,$flow['operation'],ip:$this->ip,target:Audit::keyRef($id));
        });
        return $this->challenge($session ? 'activate' : 'first',$session,$id,$name,operation:$flow['operation']);
    }

    private function challenge(string $intent, ?array $session, string $target, string $name = '',
        string $original = '', ?string $operation = null): array
    {
        if ($intent === 'login' || $intent === 'add') {
            E::require($target === '' && $original === '' && $name === '');
        }
        $ids = [];
        if (in_array($intent,['first','activate'],true)) {
            $ids = [E::decode($target)];
        } elseif ($session) {
            $matched = false;
            foreach ($this->listing($session) as $row) {
                if ($target === $row['credential_id']) {
                    $matched = $original === $row['name'];
                    if ($intent === 'delete') {
                        continue;
                    }
                }
                $ids[] = E::decode($row['credential_id']);
            }
            E::require(count($ids)>0);
            if ($intent !== 'add' && !$matched) {
                throw new OperationConflict();
            }
            if ($intent === 'rename') {
                E::require($name === self::name($name) && $name !== $original);
            } elseif ($intent === 'delete') {
                E::require($name === '');
            }
        }
        $operation ??= Audit::operation();
        $options = $this->auth->getGetArgs($ids,120,true,true,true,true,true,true)->publicKey;
        $challenge = E::encode($this->auth->getChallenge()->getBinaryString());
        $flow = compact('intent','target','original','name','operation','challenge') + ['owner'=>$session['id'] ?? null];
        $this->give('assertion',$session,$flow,$challenge);
        return compact('options','operation');
    }

    private function credential(array $flow, string $id, ?array $session): array
    {
        $key = $this->query("SELECT a.*,k.credential_id,k.public_key,k.wrapped_key,k.counter,k.verified,
            k.pending_until>clock_timestamp() AS fresh FROM mp_account a JOIN mp_credential k ON a.id=k.account_id
            WHERE k.credential_id=? AND a.backend=?", $id,$this->config['imap_host'])->fetch(PDO::FETCH_ASSOC);
        E::require((bool)$key && $flow['owner']===($session['id'] ?? null)
            && (!$session || ($key['id']===$session['id'] && $this->valid($session))));
        E::require($key['state']===($flow['intent']==='first' ? 'verifying' : 'active'));
        if (in_array($flow['intent'],['activate','first'],true)) {
            E::require($flow['target']===$id && !$key['verified'] && $key['fresh']);
        } else {
            E::require($key['verified'] && ($flow['intent']!=='delete' || $flow['target']!==$id));
        }
        return $key;
    }

    private function assertion(array $input, ?array $session): array
    {
        [$client,$challenge] = $this->client($input);
        $flow = $this->take('assertion',$session,$input,$challenge);
        $id = $input['credential'];
        $a = $this->credential($flow,$id,$session);
        E::require(($input['handle']==='' && $flow['intent']!=='login')
            || hash_equals(hex2bin($a['handle']),E::decode($input['handle'])));
        $this->auditContext += array_intersect_key($a,array_flip(['id','generation']));
        $this->auth->processGet($client,E::decode($input['data']),E::decode($input['signature']),
            $a['public_key'],E::decode($flow['challenge']),$a['counter'],true,true);
        $counter = $this->auth->getSignatureCounter() ?? 0;
        E::require($this->query('UPDATE mp_credential SET counter=? WHERE credential_id=? AND generation=? AND counter=?',
            max($counter,$a['counter']),$id,$a['generation'],$a['counter'])->rowCount()===1);
        // Each verified assertion gets a fresh, short-lived receipt. The operation
        // ID is also used in the audit log and is never sufficient for approval.
        $approval = bin2hex(random_bytes(16));
        $this->give('release',$session,$flow+['id'=>$a['id'],'generation'=>$a['generation'],'credential_id'=>$id],$approval,30);
        return ['approval'=>$approval,'wrapped'=>$a['wrapped_key'],'binding'=>hash('sha256',E::context($a))];
    }

    private function unlock(?array $session, array $input): array
    {
        $flow = $this->take('release',$session,$input,$input['approval'] ?? '');
        $a = $this->credential($flow,$flow['credential_id'],$session);
        E::require($flow['generation']===$a['generation'] && $flow['id']===$a['id']);
        $cipher = $this->query('SELECT ciphertext FROM mp_vault WHERE account_id=? AND generation=?',
            $a['id'],$a['generation'])->fetchColumn();
        return [$flow,$a,$this->vault->recover($a,$input['inner'],$cipher)];
    }

    public function authorize(array $input): array
    {
        [$flow,$a,$password] = $this->unlock(null,$input);
        E::require(in_array($flow['intent'],['login','first'],true));
        return [$flow,$a['mailbox'],$password];
    }

    private function stamp(Audit $audit, array $flow, string $action): void
    {
        $this->query('UPDATE mp_credential SET verified=true,pending_until=NULL,last_used_at=clock_timestamp(),
            last_used_ip=?,last_action=? WHERE credential_id=?',$this->ip,$action,$flow['credential_id']);
        $signer = Audit::keyRef($flow['credential_id']);
        $target = in_array($action,['delete','rename'],true) ? Audit::keyRef($flow['target']) : $signer;
        $audit->record($action,$flow,$flow['operation'],ip:$this->ip,target:$target,authorizer:$signer);
    }

    public function approve(array $flow, string $username): array
    {
        return Audit::atomic($this->db, function (Audit $audit) use ($flow,$username) {
            $this->owner($flow,$flow['intent']==='first' ? 'verifying' : 'active');
            $a = $this->credential($flow,$flow['credential_id'],null);
            E::require($username===$a['mailbox']);
            $this->query("UPDATE mp_account SET state='active' WHERE id=?",$a['id']);
            $this->stamp($audit,$flow,'login');
            $ref = array_intersect_key($a,array_flip(['id','generation','mailbox','credential_id']));
            $ref['until'] = time()+28800;
            (new Sessions($this->cache))->bind($ref);
            return $ref;
        });
    }

    private static function name(string $value): string
    {
        $name = trim($value);
        E::require($name!=='' && mb_strlen($name)<=128 && !preg_match('/[[:cntrl:]]/u',$name));
        return $name;
    }

    private function manage(array $session, array $input): array
    {
        [$flow,$a,$password] = $this->unlock($session,$input);
        $action = $flow['intent'];
        if ($action==='activate') {
            E::require($this->backend($a['mailbox'],$password));
        }
        sodium_memzero($password);
        $result = Audit::atomic($this->db, function (Audit $audit) use ($session,$flow,$action,$input) {
            $a = $this->owner($session,'active');
            $this->credential($flow,$flow['credential_id'],$session);
            if ($action==='delete') {
                // A distinct active signing key must still exist under the same account lock.
                if ($this->query('DELETE FROM mp_credential WHERE account_id=? AND credential_id=? AND verified AND name=?',
                    $a['id'],$flow['target'],$flow['original'])->rowCount()!==1) {
                    throw new OperationConflict();
                }
                $target = Audit::keyRef($flow['target']);
                $this->query('INSERT INTO mp_cleanup (account_id,generation,operation_id,credential_ref)
                    VALUES (?,?,?,?)',$a['id'],$a['generation'],$flow['operation'],$target);
                $audit->record('cleanup',$a,$flow['operation'],'web','pending',ip:$this->ip,target:$target);
            } elseif ($action==='rename') {
                if ($this->query('UPDATE mp_credential SET name=? WHERE account_id=? AND credential_id=? AND verified AND name=?',
                    $flow['name'],$a['id'],$flow['target'],$flow['original'])->rowCount()!==1) {
                    throw new OperationConflict();
                }
            } else {
                E::require(in_array($action,['add','activate'],true));
            }
            $this->stamp($audit,$flow,$action);
            return $action==='add' ? $this->creation($a,$input['inner'],$session,$flow['operation']) : [];
        });
        if ($action==='delete') {
            // Revocation is already committed. A worker will retry a failed purge.
            try {
                Sessions::drain($this->db,$this->config['redis'],$flow['operation']);
                $result['cleanupPending'] = false;
            } catch (\Throwable) {
                $result['cleanupPending'] = true;
            }
            $result['signedOut'] = $flow['target'] === $session['credential_id'];
        }
        return $result;
    }

    public function dispatch(string $step, array $input, ?array $session): array
    {
        $action = $input['intent'] ?? 'login';
        return match ($step) {
            'begin' => !$session ? $this->begin($input) : throw new \DomainException(),
            'register' => $this->register($input,$session),
            'challenge' => (!$session && $action==='login') || ($session && in_array($action,['add','delete','rename'],true))
                ? $this->challenge($action,$session,$input['target'] ?? '',$input['name'] ?? '',$input['original'] ?? '')
                : throw new \DomainException(),
            'assert' => $this->assertion($input,$session),
            'manage' => $session ? $this->manage($session,$input) : throw new \DomainException(),
            default => throw new \DomainException()
        };
    }
}
