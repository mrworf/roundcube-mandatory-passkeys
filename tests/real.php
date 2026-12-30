<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Manual testing only. No automation points to this service.
$hostname = require '/entrypoint-tasks/host.php';
$mailHost = $hostname('MP_MAIL_HOST');
return (require '/entrypoint-tasks/database.php') + [
    'redis'=>'cache', 'proxy'=>gethostbyname('gateway'),
    'imap_host'=>"ssl://{$mailHost}:993",
    'smtp_host'=>"tls://{$mailHost}:587",
    'origin'=>'https://webmail.localhost:8944',
    'key'=>'/tls/server', 'session_key'=>'/tls/session',
    'plugins'=>['archive','zipdownload'],
];
