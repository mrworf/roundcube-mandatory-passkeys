<?php
$hostname = require '/opt/mp-host.php';
$mailHost = $hostname('MP_MAIL_HOST');
return (require '/opt/mp-database.php') + [
    'redis'=>'cache',
    'proxy'=>gethostbyname('gateway'),
    'imap_host'=>"ssl://{$mailHost}:993",
    'smtp_host'=>"tls://{$mailHost}:587",
    'passkeys_login_format'=>getenv('MAILBOX_FORMAT') ?: 'email',
    'username_domain'=>getenv('MAILBOX_DOMAIN') ?: '',
    'login_lc'=>(int)(getenv('LOGIN_LC') === false ? 2 : getenv('LOGIN_LC')),
    'origin'=>'https://'.$hostname('MP_WEB_HOST'),
    'key'=>'/run/secrets/wrapping_key',
    'session_key'=>'/run/secrets/session_key',
    'plugins'=>['archive','zipdownload','banner_ics','contextmenu','show_folder_size','newmail_notifier','html5_notifier'],
    'passkeys_help_message'=>null,
    'passkeys_help_url'=>null,
    'passkeys_help_email'=>null,
];
