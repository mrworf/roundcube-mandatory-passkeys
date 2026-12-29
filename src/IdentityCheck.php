<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use InvalidArgumentException;
use PDO;

final class IdentityCheck
{
    /** Report record IDs, never mailbox names or credentials. */
    public static function run(PDO $db, array $config, callable $report): bool
    {
        $backend = $config['imap_host'];
        $host = parse_url($backend, PHP_URL_HOST);
        if (!$host) {
            throw new InvalidArgumentException('Expected one IMAP host.');
        }
        $ok = true;
        $db->beginTransaction();
        try {
            $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
            $rows = $db->query("SELECT 'account' AS kind, id, backend, mailbox FROM mp_account
                UNION ALL SELECT 'profile', user_id, mail_host, username FROM users");
            foreach ($rows as $row) {
                $expected = $row['kind'] === 'account' ? $backend : $host;
                $reason = null;
                if ($row['backend'] !== $expected) {
                    $reason = 'different mail server';
                } else {
                    try {
                        $target = Mailbox::resolve($config, $row['mailbox']);
                        if ($target->login !== $row['mailbox'] || $target->backend !== $backend) {
                            $reason = 'login or host would change';
                        }
                    } catch (InvalidArgumentException) {
                        $reason = 'login incompatible with mailbox settings';
                    }
                }
                if ($reason !== null) {
                    $report(sprintf('%s %d — %s', $row['kind'], $row['id'], $reason));
                    $ok = false;
                }
            }
        } finally {
            $db->rollBack();
        }
        return $ok;
    }
}
