<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use PDO;
use Throwable;

/** Only controlled event names, numeric IDs and opaque references cross this boundary. */
final class Audit
{
    private array $messages = [];

    private function __construct(private PDO $db) {}

    public static function operation(): string
    {
        return bin2hex(random_bytes(16));
    }

    public static function keyRef(string $credential): string
    {
        return hash('sha256', "mp-key-ref/v1/".$credential);
    }

    public static function atomic(PDO $db, callable $work): mixed
    {
        $audit = new self($db);
        $db->beginTransaction();
        try {
            $result = $work($audit);
            $db->commit();
        } catch (Throwable $error) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $error;
        }
        foreach ($audit->messages as $message) {
            error_log($message);
        }
        return $result;
    }

    public function record(string $event, array $account, string $operation, string $actor = 'web',
        string $outcome = 'success', ?string $reason = null, ?string $ip = null,
        ?string $target = null, ?string $authorizer = null, ?int $sessions = null,
        int $keys = 0, int $vaults = 0, int $flows = 0): void
    {
        $stmt = $this->db->prepare('INSERT INTO mp_audit
            (event,account_id,generation,operation_id,actor,outcome,reason,client_ip,
             credential_ref,authorizer_ref,removed_sessions,removed_keys,removed_vaults,removed_enrollments)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?) RETURNING id');
        $stmt->execute([$event,$account['id'] ?? null,$account['generation'] ?? null,$operation,
            $actor,$outcome,$reason,filter_var($ip,FILTER_VALIDATE_IP) ?: null,
            $target,$authorizer,$sessions,$keys,$vaults,$flows]);
        // Avoid usernames, IPs, operator labels, key references and exception text in logs.
        $this->messages[] = 'passkeys '.json_encode([
            'event_id'=>$stmt->fetchColumn(),'operation'=>str_replace('-','',$operation),
            'event'=>$event,'outcome'=>$outcome,'reason'=>$reason,'removed_sessions'=>$sessions,
        ], JSON_THROW_ON_ERROR);
    }

    /** Call after rollback. A failure in the audit sink must never authorize a request. */
    public static function failure(?PDO $db, string $event, string $reason, array $account = [],
        ?string $ip = null, ?string $operation = null, string $actor = 'web'): void
    {
        $operation ??= self::operation();
        try {
            if (!$db) {
                throw new \RuntimeException();
            }
            self::atomic($db, fn(self $audit) =>
                $audit->record($event,$account,$operation,$actor,'failure',$reason,$ip));
        } catch (Throwable) {
            error_log('passkeys '.json_encode(['event'=>$event,'outcome'=>'failure','reason'=>$reason,
                'operation'=>str_replace('-','',$operation),'audit_store'=>'unavailable']));
        }
    }
}
