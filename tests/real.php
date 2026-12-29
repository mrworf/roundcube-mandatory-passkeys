<?php
// Manual testing only. No automation points to this service.
$hostname = require '/opt/mp-host.php';
$mailHost = $hostname('MP_MAIL_HOST');
return (require '/opt/mp-database.php') + [
    'redis'=>'cache', 'proxy'=>gethostbyname('gateway'),
    'imap_host'=>"ssl://{$mailHost}:993",
    'smtp_host'=>"tls://{$mailHost}:587",
    'origin'=>'https://webmail.localhost:8944',
    'passkeys_login_format'=>getenv('MAILBOX_FORMAT') ?: 'email',
    'username_domain'=>getenv('MAILBOX_DOMAIN') ?: '',
    'login_lc'=>2, 'key'=>'/tls/server', 'session_key'=>'/tls/session',
    'plugins'=>['archive','zipdownload'],
];
