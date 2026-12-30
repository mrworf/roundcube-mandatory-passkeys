<?php
// SPDX-License-Identifier: GPL-3.0-or-later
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

$master = tempnam('/tmp','server');
file_put_contents($master,bin2hex(random_bytes(32)));
$envelope = new MandatoryPasskeys\Envelope($master);
$account = $db->query("SELECT * FROM mp_account WHERE mailbox='alice@example.org'")->fetch();
[$vault,$inner] = $envelope->create($account,'only-for-enrollment');
check(!str_contains($vault,'only-for-enrollment') && $envelope->recover($account,$inner,$vault)==='only-for-enrollment',
    'authenticated vault round trip requires the browser intermediate');
foreach (['generation','mailbox','backend','handle','id'] as $field) {
    $different = $account;
    $different[$field] .= '2';
    try {
        $envelope->recover($different,$inner,$vault);
        throw new RuntimeException('Invalid record binding');
    } catch (DomainException) {
        check(true,'binding rejects changed '.$field);
    }
}
try {
    $envelope->recover($account, MandatoryPasskeys\Envelope::encode(random_bytes(100)), $vault);
    throw new RuntimeException('Unexpected recovery');
} catch (DomainException) {
    check(true,'outer ciphertext alone is unusable with the server key');
}
unlink($master);

$help = fn(array $cfg)=>MandatoryPasskeys\Help::panel($cfg,'Need help?','Contact administrator','Support');
for ($mask=0; $mask<=7; ++$mask) {
    $panel = $help([
        'passkeys_help_message'=>($mask&1) ? 'Contact <IT>' : null,
        'passkeys_help_url'=>($mask&2) ? 'https://example.org/support' : null,
        'passkeys_help_email'=>($mask&4) ? 'desk@example.org' : null,
    ]);
    check(str_contains($panel,'Contact administrator')===($mask===0)
        && str_contains($panel,'Contact &lt;IT&gt;')===(bool)($mask&1)
        && str_contains($panel,'https://example.org/support')===(bool)($mask&2)
        && str_contains($panel,'mailto:desk@example.org')===(bool)($mask&4), "help combination $mask");
}
check(str_contains($help(['passkeys_help_url'=>'javascript:invalid','passkeys_help_email'=>'bad']),
    'Contact administrator'), 'invalid support configuration uses default');
require __DIR__.'/cleanup.php';
require __DIR__.'/identity.php';

foreach (['1.7.7', '1.7.8', '1.7.10', '1.7.100'] as $version) {
    check(MandatoryPasskeys\Compatibility::supports($version), "supported maintenance version $version");
}
foreach (['1.7.6', '1.6.22', '1.8.0', '1.7.8-rc1', '1.7.7-dev', '1.7.07', "1.7.7\n"] as $version) {
    check(!MandatoryPasskeys\Compatibility::supports($version), 'unsupported Roundcube version rejected');
}
