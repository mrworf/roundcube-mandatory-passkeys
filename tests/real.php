<?php
// Manual testing only. No automation points to this service.
return [
    'dsn'=>'pgsql:host=db;dbname=roundcube', 'user'=>'postgres', 'password'=>'fixture',
    'redis'=>'cache', 'proxy'=>gethostbyname('gateway'),
    'imap_host'=>'ssl://smtp.example.org:993',
    'smtp_host'=>'tls://smtp.example.org:587',
    'origin'=>'https://webmail.localhost:8944',
    'passkeys_login_format'=>getenv('MAILBOX_FORMAT') ?: 'email',
    'username_domain'=>getenv('MAILBOX_DOMAIN') ?: '',
    'login_lc'=>2, 'key'=>'/tls/server', 'session_key'=>'/tls/session',
    'plugins'=>['archive','zipdownload'],
];
