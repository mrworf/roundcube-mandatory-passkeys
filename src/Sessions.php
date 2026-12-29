<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use Redis;
use PDO;

final class Sessions
{
    public function __construct(private Redis $cache) {}

    private static function index(array $a): string
    {
        return "mp:index:$a[id]:$a[generation]";
    }

    public function bind(array $a): void
    {
        $index = self::index($a);
        $sid = session_id();
        $result = $this->cache->multi()->hSet($index, $sid, $a['credential_id'])
            ->expire($index, 30000)->setex("mp:idle:$sid", 1800, '1')->exec();
        Envelope::require(is_array($result) && !in_array(false,$result,true));
    }

    public function indexed(array $a, string $sid): bool
    {
        return $this->cache->hGet(self::index($a),$sid) === $a['credential_id'];
    }

    public function check(array $a, bool $activity = false): void
    {
        $sid = session_id();
        Envelope::require($a['until'] > time() && $this->indexed($a,$sid)
            && $this->cache->exists("mp:idle:$sid"));
        if ($activity) {
            Envelope::require($this->cache->expire("mp:idle:$sid",1800));
        }
    }

    public function end(array $a): void
    {
        $this->cache->hDel(self::index($a), session_id());
        $this->cache->del('mp:idle:'.session_id());
    }

    private function purge(array $job): int
    {
        $index = self::index($job);
        // Keep raw IDs only in the volatile session index. This also handles v1 sessions.
        $credential = '';
        if ($job['credential_ref'] !== null) {
            $values = $this->cache->hVals($index);
            Envelope::require(is_array($values));
            foreach ($values as $value) {
                if (Audit::keyRef($value) === $job['credential_ref']) {
                    $credential = $value;
                    break;
                }
            }
        }
        // A short-lived receipt preserves counts if the process stops before SQL commit.
        // The explicit scope prevents an absent key from selecting the whole generation.
        $count = $this->cache->eval(<<<'LUA'
            local records = redis.call('HGETALL', KEYS[1])
            local total = tonumber(redis.call('GET', KEYS[2]) or '0')
            for i=1,#records,2 do
                local sid = records[i]
                if ARGV[1] == 'generation' or (ARGV[2] ~= '' and records[i+1] == ARGV[2]) then
                    total = total + redis.call('DEL',sid)
                    redis.call('DEL','mp:idle:'..sid)
                    redis.call('HDEL',KEYS[1],sid)
                end
            end
            redis.call('SETEX',KEYS[2],3600,total)
            return total
        LUA, [$index,'mp:receipt:'.$job['operation_id'],
            $job['credential_ref'] === null ? 'generation' : 'credential',$credential], 2);
        Envelope::require(is_int($count));
        return $count;
    }

    public static function monitor(string $server): void
    {
        $cache = new Redis();
        Envelope::require($cache->connect($server,6379,2,null,0,2));
        $info = $cache->info('memory');
        $errors = $cache->info('errorstats');
        Envelope::require(is_array($info) && is_array($errors));
        $limit = (int) $info['maxmemory'];
        $used = (int) $info['used_memory'];
        if (!$limit || $used >= 0.8*$limit || isset($errors['errorstat_OOM'])) {
            error_log('passkeys '.json_encode(['event'=>'redis_capacity','used_bytes'=>$used,
                'limit_bytes'=>$limit,'oom_since_start'=>$errors['errorstat_OOM'] ?? null]));
        }
    }

    // A batch counts work done here. For one operation, null means that the job
    // was already gone. Only the worker's audit entry can supply its count.
    public static function drain(PDO $db, string $server, ?string $operation = null): ?int
    {
        $total = 0;
        $cache = new Redis();
        $failed = false;
        $jobs = $operation ? [$operation] : $db->query(
            'SELECT operation_id FROM mp_cleanup ORDER BY requested_at')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($jobs as $id) {
            $job = [];
            try {
                $count = Audit::atomic($db, function (Audit $audit) use ($db,$cache,$server,$id,&$job,$operation) {
                    $stmt = $db->prepare('SELECT account_id AS id,generation,operation_id,credential_ref
                        FROM mp_cleanup WHERE operation_id=? FOR UPDATE SKIP LOCKED');
                    $stmt->execute([$id]);
                    $job = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
                    if (!$job) {
                        // The worker may have claimed this specific synchronous job.
                        // Do not report it as completed until the row is actually gone.
                        if ($operation === null) {
                            return 0;
                        }
                        $check = $db->prepare('SELECT 1 FROM mp_cleanup WHERE operation_id=?');
                        $check->execute([$id]);
                        // An active worker is not a failed cleanup attempt.
                        return $check->fetchColumn() ? false : null;
                    }
                    if (!$cache->isConnected()) {
                        Envelope::require($cache->connect($server,6379,2,null,0,2));
                    }
                    $removed = (new self($cache))->purge($job);
                    $audit->record('cleanup',$job,$id,'cleanup',target:$job['credential_ref'],sessions:$removed);
                    $stmt = $db->prepare('DELETE FROM mp_cleanup WHERE operation_id=?');
                    $stmt->execute([$id]);
                    Envelope::require($stmt->rowCount() === 1);
                    return $removed;
                });
                if ($count === false) {
                    $failed = true;
                    break;
                }
                if ($count === null) {
                    return null;
                }
                $total += $count;
            } catch (\Throwable) {
                Audit::failure($db,'cleanup','retry_required',$job,operation:$id,actor:'cleanup');
                $failed = true;
                if (!$cache->isConnected()) {
                    break;
                }
            }
        }
        if ($failed) {
            throw new \RuntimeException('Session cleanup pending');
        }
        return $total;
    }
}
