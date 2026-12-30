<?php
// SPDX-License-Identifier: GPL-3.0-or-later
return (require '/entrypoint-tasks/database.php') + [
    'redis'=>'cache', 'proxy'=>gethostbyname('gateway'),
    'imap_host'=>'mail:3143', 'smtp_host'=>'mail:3025', 'greenmail'=>true,
    'origin'=>'https://localhost:8943', 'key'=>'/tls/server', 'session_key'=>'/tls/session',
    'plugins'=>file_exists('/tls/alternate') ? ['http_authentication'] : ['archive','zipdownload'],
    'passkeys_help_message'=>'Help for test users',
    'passkeys_help_url'=>'https://example.org/help',
    'passkeys_help_email'=>'support@example.org',
];
