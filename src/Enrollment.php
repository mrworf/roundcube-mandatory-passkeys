<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use InvalidArgumentException;
use PDO;
use PDOStatement;
use Throwable;

final class Enrollment
{
    public function __construct(private readonly PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    }

    private function query(string $sql, mixed ...$values): PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($values);
        return $stmt;
    }

    public function issue(Mailbox $target, string $actor, string $duration = '7d'): array
    {
        if (!preg_match('/^([1-9][0-9]{0,5})([hd])$/D', $duration, $match)
            || !preg_match('/^[A-Za-z0-9@_.:-]{1,128}$/D', $actor)) {
            throw new InvalidArgumentException('Expected operator and positive duration in hours or days');
        }
        $hours = (int)$match[1] * ($match[2] === 'd' ? 24 : 1);
        $token = bin2hex(random_bytes(32));

        $operation = Audit::operation();
        $account = [];
        try {
            return Audit::atomic($this->db, function (Audit $audit) use ($target, $actor, $hours, $token, $operation, &$account) {
                $new = $this->query('INSERT INTO mp_account (backend,mailbox) VALUES (?,?)
                    ON CONFLICT (backend,mailbox) DO NOTHING', $target->backend, $target->login)->rowCount();
                [$id, $generation] = $this->query('SELECT id,generation FROM mp_account
                    WHERE backend=? AND mailbox=? FOR UPDATE', $target->backend, $target->login)->fetch(PDO::FETCH_NUM);

                $account = compact('id','generation');
                $keys = $this->query('DELETE FROM mp_credential WHERE account_id=?', $id)->rowCount();
                $vaults = $this->query('DELETE FROM mp_vault WHERE account_id=?', $id)->rowCount();
                $flows = $this->query('DELETE FROM mp_enrollment WHERE account_id=?', $id)->rowCount();
                if (!$new) {
                    $this->query('INSERT INTO mp_cleanup (account_id,generation,operation_id) VALUES (?,?,?)',
                        $id,$generation,$operation);
                    $audit->record('cleanup',$account,$operation,$actor,'pending');
                    $generation = $this->query("UPDATE mp_account SET handle=DEFAULT,generation=generation+1,state='invited'
                        WHERE id=? RETURNING generation", $id)->fetchColumn();
                }
                $expires = $this->query("INSERT INTO mp_enrollment (account_id,generation,phase,digest,expires_at)
                    VALUES (?,?,'invitation',?,clock_timestamp()+make_interval(hours => ?))
                    RETURNING expires_at", $id, $generation, hash('sha256', $token), $hours)->fetchColumn();
                $audit->record($new ? 'issued' : 'reset',compact('id','generation'),$operation,$actor,
                    keys:$keys, vaults:$vaults, flows:$flows);

                return compact('token','generation','expires','keys','vaults','flows','operation');
            });
        } catch (Throwable $error) {
            Audit::failure($this->db,'issue','transaction_failed',$account,operation:$operation,actor:$actor);
            throw $error;
        }
    }

    /**
     * The trusted IMAP adapter must authenticate the specified account on a separate
     * connection and close it before returning. No network call holds a row lock.
     */
    public function redeem(Mailbox $target, string $token, string $browserSecret, callable $verify, ?string $ip = null, ?string $operation = null): bool
    {
        if (strlen($browserSecret) < 32 || !preg_match('/^[a-f0-9]{64}$/D', $token)) {
            return false;
        }
        $digest = hash('sha256', $token);
        $attempt = $this->query("UPDATE mp_enrollment e SET attempts=attempts+1 FROM mp_account a
            WHERE a.id=e.account_id AND a.generation=e.generation AND a.state='invited'
            AND a.backend=? AND a.mailbox=? AND e.phase='invitation' AND e.digest=?
            AND e.expires_at>clock_timestamp() AND e.attempts<5 RETURNING e.account_id,e.generation",
            $target->backend, $target->login, $digest)->fetch(PDO::FETCH_NUM);
        if (!$attempt || $verify($target,['id'=>$attempt[0],'generation'=>$attempt[1]]) !== true) {
            return false;
        }

        return Audit::atomic($this->db, function (Audit $audit) use ($attempt,$digest,$browserSecret,$ip,$operation) {
            [$id,$generation] = $attempt;
            if (!$this->query("SELECT id FROM mp_account WHERE id=? AND generation=?
                AND state='invited' FOR UPDATE", $id, $generation)->fetchColumn()) {
                return false;
            }
            $changed = $this->query("UPDATE mp_enrollment SET phase='browser',digest=?,
                expires_at=clock_timestamp()+interval '10 minutes'
                WHERE account_id=? AND generation=? AND phase='invitation' AND digest=?
                AND expires_at>clock_timestamp()", hash('sha256', $browserSecret), $id, $generation, $digest);
            if (!$changed->rowCount()) {
                return false;
            }
            $this->query("UPDATE mp_account SET state='registering' WHERE id=?", $id);
            $audit->record('redeemed',compact('id','generation'),$operation ?? Audit::operation(),'mailbox',ip:$ip);
            return true;
        });
    }
}
