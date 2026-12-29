<?php
return [
    'dsn'=>'pgsql:host=db;dbname=roundcube', 'user'=>'postgres', 'password'=>'fixture',
    'redis'=>'cache', 'proxy'=>gethostbyname('gateway'),
    'imap_host'=>'mail:3143', 'smtp_host'=>'mail:3025', 'greenmail'=>true,
    'passkeys_login_format'=>'email', 'login_lc'=>2,
    'origin'=>'https://localhost:8943', 'key'=>'/tls/server', 'session_key'=>'/tls/session',
    'plugins'=>file_exists('/tls/alternate') ? ['http_authentication'] : ['archive','zipdownload'],
    'passkeys_help_message'=>'Help for test users',
    'passkeys_help_url'=>'https://example.org/help',
    'passkeys_help_email'=>'support@example.org',
];
