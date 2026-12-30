<?php
// SPDX-License-Identifier: GPL-3.0-or-later
$hostname = require '/entrypoint-tasks/host.php';
$mailHost = $hostname('MP_MAIL_HOST');
return (require '/entrypoint-tasks/database.php') + [
    'redis'=>'cache',
    'proxy'=>gethostbyname('gateway'),
    'imap_host'=>"ssl://{$mailHost}:993",
    'smtp_host'=>"tls://{$mailHost}:587",
    'origin'=>'https://'.$hostname('MP_WEB_HOST'),
    'key'=>'/run/secrets/wrapping_key',
    'session_key'=>'/run/secrets/session_key',
    'plugins'=>getenv('ROUNDCUBEMAIL_COMPOSER_PLUGINS')
        ? ['archive','zipdownload','banner_ics','contextmenu','show_folder_size','newmail_notifier','html5_notifier']
        : ['archive','zipdownload','newmail_notifier'],
    'passkeys_help_message'=>getenv('PASSKEYS_HELP_MESSAGE') ?: null,
    'passkeys_help_url'=>getenv('PASSKEYS_HELP_URL') ?: null,
    'passkeys_help_email'=>getenv('PASSKEYS_HELP_EMAIL') ?: null,
];
