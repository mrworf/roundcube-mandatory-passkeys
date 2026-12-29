<?php
// SPDX-License-Identifier: GPL-3.0-or-later
use MandatoryPasskeys\Mailbox;

$env = ['LOGIN_LC', 'MAILBOX_FORMAT', 'MAILBOX_DOMAIN', 'MAILBOX_DOMAIN_FORCED'];
$original = array_map('getenv', $env);
try {
    foreach ($env as $key) {
        putenv($key);
    }
    check(Mailbox::fromEnvironment()['login_lc'] === 2, 'unset case policy defaults to 2');
    foreach (['Alice@Example.org','Alice@example.org','alice@example.org'] as $mode=>$expected) {
        putenv("LOGIN_LC=$mode");
        putenv('MAILBOX_FORMAT=email');
        putenv('MAILBOX_DOMAIN=Example.org');
        $policy = Mailbox::fromEnvironment() + $config;
        check(Mailbox::resolve($policy,'Alice')->login === $expected
            && Mailbox::resolve($policy,'Alice@Example.org')->login === $expected, "email mode $mode");
        putenv('MAILBOX_FORMAT=local');
        putenv('MAILBOX_DOMAIN=');
        check(Mailbox::resolve(Mailbox::fromEnvironment()+$config,'Alice')->login === explode('@',$expected)[0],
            "local mode $mode");
    }
    putenv('MAILBOX_FORMAT=email');
    putenv('MAILBOX_DOMAIN=example.org');
    putenv('MAILBOX_DOMAIN_FORCED=1');
    putenv('LOGIN_LC=0');
    $forced = Mailbox::fromEnvironment()+$config;
    check(Mailbox::resolve($forced,'Alice@Example.ORG')->login === 'Alice@example.org',
        'forced domain uses the configured spelling');
    try {
        Mailbox::resolve($forced,'Alice@example.net');
        throw new RuntimeException('Unexpected domain accepted');
    } catch (InvalidArgumentException) {
        check(true,'forced domain rejects conflicting suffix');
    }
    foreach (['MAILBOX_FORMAT=local','MAILBOX_FORMAT=invalid','MAILBOX_DOMAIN=',
        'MAILBOX_DOMAIN=bad domain','MAILBOX_DOMAIN_FORCED=yes','LOGIN_LC=', 'LOGIN_LC= ',
        'LOGIN_LC=02','LOGIN_LC=0x','LOGIN_LC=1.0','LOGIN_LC=true','LOGIN_LC=3'] as $bad) {
        $key = explode('=',$bad)[0];
        $value = getenv($key);
        putenv($bad);
        try {
            Mailbox::fromEnvironment();
            throw new RuntimeException('Accepted invalid '.$key);
        } catch (InvalidArgumentException) {
            check(true,'rejected invalid '.$key);
        }
        putenv("$key=$value");
    }
} finally {
    foreach ($env as $i=>$key) {
        putenv($original[$i] === false ? $key : "$key=$original[$i]");
    }
}

$snapshot = fn() => $db->query('SELECT id, generation, state FROM mp_account ORDER BY id')->fetchAll();
$before = $snapshot();
exec('LOGIN_LC=invalid php bin/passkeys.php enroll Alice 2>/dev/null', $out, $code);
check($code === 2 && !$out && $snapshot() === $before, 'invalid policy leaves existing generations and stdout untouched');
$db->exec('CREATE TEMP TABLE users(user_id bigint, username text, mail_host text)');
$db->exec("INSERT INTO users VALUES (1,'alice@example.org','imap.example.org')");
$messages = [];
$report = static function ($message) use (&$messages) { $messages[] = $message; };
check(MandatoryPasskeys\IdentityCheck::run($db, $config, $report) && !$messages,
    'identity check accepts a consistent mapping');
$db->exec("INSERT INTO users VALUES (2,'Alice@example.org','imap.example.org'), (3,'alice','wrong.example.org')");
check(!MandatoryPasskeys\IdentityCheck::run($db, $config, $report)
    && count($messages)===2 && !str_contains(implode('', $messages),'alice')
    && $snapshot() === $before && !$db->inTransaction(), 'read-only preflight reports profile IDs for case and host mismatches');
check(!MandatoryPasskeys\IdentityCheck::run($db, $local, $report)
    && str_contains(implode('', $messages),'account '), 'preflight rejects incompatible plugin login formats');
