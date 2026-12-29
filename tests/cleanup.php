<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Synthetic session records in the disposable unit suite only.
use MandatoryPasskeys\Audit;
use MandatoryPasskeys\Sessions;

$redis = new Redis();
$redis->connect('cache');
$queueDb = $connect();
$queueDb->exec('DELETE FROM mp_cleanup');
$account = $db->query("SELECT id,generation FROM mp_account WHERE mailbox='alice@example.org'")->fetch();
$index = "mp:index:$account[id]:$account[generation]";
$job = Audit::operation();
$ref = Audit::keyRef('target');
$db->prepare('INSERT INTO mp_cleanup(account_id,generation,operation_id,credential_ref) VALUES (?,?,?,?)')
    ->execute([$account['id'],$account['generation'],$job,$ref]);
foreach (['fixtureA'=>'target','fixtureB'=>'keep'] as $sid=>$credential) {
    $redis->hSet($index,$sid,$credential);
    $redis->setex($sid,120,'test');
    $redis->setex('mp:idle:'.$sid,120,'test');
}
$db->beginTransaction();
$db->query('SELECT * FROM mp_cleanup FOR UPDATE');
check(Sessions::drain($queueDb,'cache') === 0 && $redis->exists('fixtureA'), 'worker skips a job already claimed by another worker');
$db->rollBack();

// Simulate an interruption after the Redis purge, before a durable completion.
$db->exec("ALTER TABLE mp_audit ADD CONSTRAINT fail_finish CHECK (event <> 'cleanup' OR outcome <> 'success') NOT VALID");
try {
    Sessions::drain($queueDb,'cache');
    throw new LogicException('Expected a cleanup retry');
} catch (RuntimeException) {
    check($db->query('SELECT count(*) FROM mp_cleanup')->fetchColumn()===1 && !$redis->exists('fixtureA'),
        'interrupted completion retains the job after the Redis purge');
}
$db->exec('ALTER TABLE mp_audit DROP CONSTRAINT fail_finish');
check(Sessions::drain($connect(),'cache')===1 && Sessions::drain($connect(),'cache')===0,
    'restart preserves removal count and retry is idempotent');
check($redis->exists('fixtureB') && $redis->exists('mp:idle:fixtureB') && !$redis->exists('mp:idle:fixtureA')
    && $redis->hLen($index)===1, 'retry with missing target leaves unrelated sessions intact');
check($db->query("SELECT count(*) FROM mp_audit WHERE event='cleanup' AND outcome='success' AND removed_sessions=1")->fetchColumn()===1,
    'successful cleanup logged exactly once');
check($db->query("SELECT count(*) FROM mp_audit WHERE event='issue' AND outcome='failure' AND reason='transaction_failed'")->fetchColumn()===1,
    'failed reset logged independently of rollback');

// A reset and a worker can both be scheduled after the issuing transaction commits.
$reset = $store->issue($alice, 'tester');
$operation = $reset['operation'];
$db->beginTransaction();
$db->query('SELECT * FROM mp_cleanup FOR UPDATE');
try {
    Sessions::drain($queueDb,'cache',$operation);
    throw new LogicException('Claimed reset should still be pending');
} catch (RuntimeException $error) {
    check($error->getMessage() === 'Session cleanup pending', 'claimed reset remains pending');
} finally {
    $db->rollBack();
}
$failures = $db->prepare("SELECT count(*) FROM mp_audit WHERE operation_id=? AND outcome='failure'");
$failures->execute([$operation]);
check($failures->fetchColumn() === 0, 'a worker claim is not recorded as a failed cleanup');
check(Sessions::drain($queueDb,'cache') === 1 && !$redis->exists('fixtureB'),
    'worker removes a session from the previous generation');
check(Sessions::drain($db,'cache',$operation) === null, 'worker-first reset has no local count');
$completed = $db->prepare("SELECT removed_sessions FROM mp_audit
    WHERE operation_id=? AND event='cleanup' AND outcome='success'");
$completed->execute([$operation]);
check($completed->fetchAll(PDO::FETCH_COLUMN) === [1], 'worker count remains authoritative');
$empty = $store->issue($alice,'tester');
check(Sessions::drain($db,'cache',$empty['operation']) === 0, 'empty reset reports a measured zero');
