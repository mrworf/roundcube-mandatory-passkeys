<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

use MandatoryPasskeys\Audit;
use MandatoryPasskeys\Enrollment;
use MandatoryPasskeys\IdentityCheck;
use MandatoryPasskeys\Mailbox;
use MandatoryPasskeys\Sessions;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

$cleanup = $argc === 2 && $argv[1] === 'cleanup';
$check = $argc === 2 && $argv[1] === 'check-identities';
if (!$cleanup && !$check && (($argv[1] ?? '') !== 'enroll' || !($argc === 3 || ($argc === 5 && $argv[3] === '--expires')))) {
    fwrite(STDERR, "Usage: php bin/passkeys.php enroll MAILBOX [--expires 7d|24h]\n");
    fwrite(STDERR, "       php bin/passkeys.php check-identities | cleanup\n");
    exit(2);
}

try {
    $config = require getenv('PASSKEYS_CONFIG') ?: dirname(__DIR__).'/config.local.php';
    $role = $check ? 'mp_web' : ($cleanup ? 'mp_cleanup_worker' : 'mp_admin');
    if (getenv('MP_ROLE') && $config['user'] !== $role) {
        throw new InvalidArgumentException('Run the command with its dedicated Compose service.');
    }
    $db = new PDO($config['dsn'], $config['user'], $config['password']);
    if ($check) {
        $valid = IdentityCheck::run($db, $config, static fn(string $line) => fwrite(STDERR, $line."\n"));
        fwrite(STDERR, $valid
            ? "Stored logins match the configuration. Verify mail server aliases and case rules separately.\n"
            : "Resolve the reported differences before switching policies or issuing invitations.\n");
        exit($valid ? 0 : 1);
    }
    if ($cleanup) {
        try {
            Sessions::monitor($config['redis']);
        } catch (Throwable) {
            Audit::failure(null,'redis_capacity','unavailable');
        }
        fprintf(STDERR, "Cleaned %d sessions.\n", Sessions::drain($db,$config['redis']));
        exit;
    }
    $target = Mailbox::resolve($config, $argv[2]);
    $store = new Enrollment($db);
    $actor = getenv('PASSKEYS_OPERATOR') ?: ('uid:'.posix_geteuid());
    $result = $store->issue($target, $actor, $argv[4] ?? '7d');
    fprintf(STDERR, "%s on %s, generation %d, expires %s. Removed %d keys, %d vaults, %d enrollments.\n",
        $target->login, $target->backend, $result['generation'], $result['expires'],
        $result['keys'], $result['vaults'], $result['flows']);
    if ($result['generation'] > 1) {
        fprintf(STDERR, "Reset operation %s.\n", $result['operation']);
        try {
            $count = Sessions::drain($db,$config['redis'],$result['operation']);
            if ($count === null) {
                fwrite(STDERR, "Cleanup is no longer queued. Check the audit event for the session count.\n");
            } else {
                fprintf(STDERR, "Cleaned %d sessions for this reset.\n", $count);
            }
        } catch (Throwable) {
            fwrite(STDERR, "Reset committed. Session cleanup pending. Run passkeys.php cleanup.\n");
            $pending = true;
        }
    }
    echo $result['token'], PHP_EOL;
    exit(isset($pending) ? 3 : 0);
} catch (InvalidArgumentException $e) {
    if (!$check) {
        Audit::failure($db ?? null, $cleanup ? 'cleanup' : 'issue','invalid_request',actor:'cli');
    }
    fwrite(STDERR, $e->getMessage()."\n");
    exit(2);
} catch (Throwable) {
    if (!$check && (!isset($db) || $cleanup)) {
        Audit::failure(null,$cleanup ? 'cleanup' : 'issue','service_unavailable');
    }
    fwrite(STDERR, "Command failed. Check database connectivity, schema and operator configuration.\n");
    exit(1);
}
