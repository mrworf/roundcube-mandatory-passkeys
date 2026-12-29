<?php
// SPDX-License-Identifier: GPL-3.0-or-later
$policy = require getenv('PASSKEYS_CONFIG');
// Read the runtime secret from tmpfs. Keep it out of generated configuration files.
$config['db_dsnw'] = $policy['roundcube_dsn'];
$config['db_dsnr'] = '';
foreach (['imap_host','smtp_host','login_lc','username_domain','username_domain_forced'] as $option) {
    if (isset($policy[$option])) {
        $config[$option] = $policy[$option];
    }
}
$config['plugins'] = array_merge(['passkeys'], $policy['plugins'] ?? []);
$config['session_storage'] = 'redis';
$config['redis_hosts'] = [$policy['redis'].':6379'];
$config['ip_check'] = true;
$config['session_samesite'] = 'Strict';
$config['session_lifetime'] = 30;
$config['proxy_whitelist'] = [$policy['proxy']];
$config['force_https'] = true;
$config['cipher_method'] = 'AES-256-GCM';
$config['des_key'] = hex2bin(trim(file_get_contents($policy['session_key'])));
$config['log_session_id'] = 0;
$config['enable_installer'] = false;
$config['user_aliases'] = false;
$config['smtp_user'] = '%u';
$config['smtp_pass'] = '%p';
$config['imap_conn_options'] = $config['smtp_conn_options'] = [
    'ssl' => ['verify_peer'=>true,'verify_peer_name'=>true,'allow_self_signed'=>false]
];
foreach (['imap_debug','smtp_debug','session_debug','redis_debug','sql_debug','devel_mode','log_logins'] as $flag) {
    $config[$flag] = false;
}
$config['debug_level'] = 1;
