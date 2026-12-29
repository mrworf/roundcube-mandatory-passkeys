<?php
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

    public function purge(array $a, string $credential = ''): int
    {
        $count = $this->cache->eval(<<<'LUA'
            local records = redis.call('HGETALL', KEYS[1])
            local total = 0
            for i=1,#records,2 do
                local sid = records[i]
                if ARGV[1] == '' or records[i+1] == ARGV[1] then
                    total = total + redis.call('DEL',sid)
                    redis.call('DEL','mp:idle:'..sid)
                    redis.call('HDEL',KEYS[1],sid)
                end
            end
            return total
        LUA, [self::index($a), $credential], 1);
        Envelope::require(is_int($count));
        return $count;
    }

    public static function drain(PDO $db, string $server): int
    {
        $cache = new Redis();
        $cache->connect($server,6379,3,null,0,3);
        $sessions = new self($cache);
        $total = 0;
        foreach ($db->query('SELECT account_id AS id,generation FROM mp_cleanup') as $row) {
            $total += $sessions->purge($row);
            $db->prepare('DELETE FROM mp_cleanup WHERE account_id=? AND generation=?')
                ->execute([$row['id'],$row['generation']]);
        }
        return $total;
    }
}
