<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Run inside the isolated test container. Do not emit session contents.
require '/var/www/html/plugins/passkeys/vendor/autoload.php';
$redis = new Redis();
$redis->connect('cache');
$session = trim(stream_get_contents(STDIN));
$record = $redis->get($session);
if (!$record || str_contains($record,'peach')) {
    throw new RuntimeException('Invalid session storage');
}
$index = $redis->keys('mp:index:*');
foreach ($index as $key) {
    $credential = $redis->hGet($key,$session);
    if (!$credential) {
        continue;
    }
    [,,$id,$generation] = explode(':',$key);
    session_id($session);
    $ref = ['id'=>$id,'generation'=>$generation,'credential_id'=>$credential,'until'=>time()+28800];
    $sessions = new MandatoryPasskeys\Sessions($redis);
    $sessions->check($ref,true);
    $ref['until'] = time()-1;
    try {
        $sessions->check($ref,true);
        throw new RuntimeException('Absolute deadline ignored');
    } catch (DomainException) {
        exit(0);
    }
}
exit(1);
