<?php
declare(strict_types=1);

use MandatoryPasskeys\Enrollment;
use MandatoryPasskeys\Mailbox;

if (PHP_SAPI !== 'cli') {
    exit;
}
require dirname(__DIR__).'/vendor/autoload.php';

if (($argv[1] ?? '') !== 'enroll' || !($argc === 3 || ($argc === 5 && $argv[3] === '--expires'))) {
    fwrite(STDERR, "Usage: php bin/passkeys.php enroll MAILBOX [--expires 7d|24h]\n");
    exit(2);
}

try {
    $config = require getenv('PASSKEYS_CONFIG') ?: dirname(__DIR__).'/config.local.php';
    $target = Mailbox::resolve($config, $argv[2]);
    $store = new Enrollment(new PDO($config['dsn'], $config['user'], $config['password']));
    $actor = getenv('PASSKEYS_OPERATOR') ?: ('uid:'.posix_geteuid());
    $result = $store->issue($target, $actor, $argv[4] ?? '7d');
    fprintf(STDERR, "%s on %s, generation %d, expires %s. Removed %d keys, %d vaults, %d enrollments.\n",
        $target->login, $target->backend, $result['generation'], $result['expires'],
        $result['keys'], $result['vaults'], $result['flows']);
    if ($result['generation'] > 1) {
        fwrite(STDERR, "Session cleanup queued. Redis enforcement is not implemented yet.\n");
    }
    echo $result['token'], PHP_EOL;
} catch (InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage()."\n");
    exit(2);
} catch (Throwable) {
    fwrite(STDERR, "Enrollment failed. Check database connectivity, schema and operator configuration.\n");
    exit(1);
}
