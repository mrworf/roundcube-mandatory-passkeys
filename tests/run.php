<?php
declare(strict_types=1);

use MandatoryPasskeys\Enrollment;
use MandatoryPasskeys\Mailbox;

require '/suite/vendor/autoload.php';
$config = require __DIR__.'/config.php';
$connect = fn() => new PDO($config['dsn'], $config['user'], $config['password']);
$db = $connect();
$db->exec(file_get_contents('/suite/schema.sql'));
$store = new Enrollment($db);
$second = new Enrollment($connect());
$alice = Mailbox::resolve($config, 'Alice');
$bob = Mailbox::resolve($config, 'bob@example.org');
$browser = random_bytes(32);
$ok = fn() => true;

function check(bool $result, string $description): void
{
    if (!$result) {
        throw new RuntimeException($description);
    }
    echo "PASS $description\n";
}

check($alice->login === 'alice@example.org', 'default domain and case');
$local = array_replace($config, ['username_domain'=>'', 'passkeys_login_format'=>'local', 'login_lc'=>0]);
check(Mailbox::resolve($local, 'Alice')->login === 'Alice', 'local username and case preservation');
foreach ([[$local,'alice@example.org'], [$config,'a@@b'], [['imap_host'=>['a','b']]+$config,'alice']] as [$settings,$name]) {
    try {
        Mailbox::resolve($settings, $name);
        throw new RuntimeException('Unexpected identity accepted');
    } catch (InvalidArgumentException) {
        check(true,'ambiguous or invalid identity rejected');
    }
}

exec('php bin/passkeys.php enroll alice', $lines, $exit);
check($exit === 0 && count($lines) === 1 && strlen($lines[0]) === 64, 'CLI returns one 256-bit invitation');
$token = $lines[0];
$row = $db->query('SELECT digest,extract(epoch from expires_at-now()) AS ttl FROM mp_enrollment')->fetch();
check($row['digest'] === hash('sha256',$token) && abs($row['ttl']-604800)<15, 'hashed seven-day invitation');
$other = $store->issue($bob,'tester','1h');
check(!$store->redeem($bob,$token,$browser,$ok),'wrong account');
check(!$store->redeem($alice,$token,$browser,fn()=>false),'backend rejection');
$won = $store->redeem($alice,$token,$browser,function () use ($second,$alice,$token,$ok) {
    check($second->redeem($alice,$token,random_bytes(32),$ok),'second redemption wins during IMAP check');
    return true;
});
check(!$won && !$store->redeem($alice,$token,$browser,$ok), 'losing request and replay denied');
$db->exec("INSERT INTO mp_credential (credential_id,account_id,generation,public_key,wrapped_key,name)
    SELECT 'id',id,generation,'pub','wrapped','test' FROM mp_account WHERE mailbox='alice@example.org';
    INSERT INTO mp_vault SELECT id,generation,'encrypted' FROM mp_account WHERE mailbox='alice@example.org'");
$db->exec("ALTER TABLE mp_audit ADD CONSTRAINT fail_reset CHECK (event <> 'reset')");
try {
    $store->issue($alice, 'tester');
    throw new RuntimeException('Expected failure');
} catch (PDOException) {
    check($db->query('SELECT count(*) FROM mp_credential')->fetchColumn() === 1, 'failed audit rolls back deletion');
}
$db->exec('ALTER TABLE mp_audit DROP CONSTRAINT fail_reset');
$next = $store->issue($alice, 'tester');
check($next['generation']===2 && $next['keys']===1 && $next['vaults']===1 && $next['flows']===1,
    'reset deletes old generation including credential, vault and browser binding');
check($db->query('SELECT generation FROM mp_cleanup')->fetchColumn() === 1,'cleanup queued for old generation');
check(!$store->redeem($alice,$next['token'],$browser,function () use ($second,$alice) {
    $second->issue($alice,'tester');
    return true;
}), 'concurrent reset blocks in-flight redemption');
check($store->redeem($bob,$other['token'],$browser,$ok),'other mailbox unaffected');
$expire = $store->issue($alice,'tester');
$db->exec("UPDATE mp_enrollment SET expires_at=now() WHERE phase='invitation'");
check(!$store->redeem($alice,$expire['token'],$browser,$ok),'expired token rejected');
$limit = $store->issue($alice,'tester');
for ($i=0; $i<5; ++$i) {
    $store->redeem($alice,$limit['token'],$browser,fn()=>false);
}
check(!$store->redeem($alice,$limit['token'],$browser,$ok),'attempt cap');
