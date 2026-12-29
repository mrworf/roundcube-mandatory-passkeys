<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

// Roundcube reads settings before it loads the plugin autoloader.
if (!class_exists(\MandatoryPasskeys\Mailbox::class)) {
    require_once '/usr/src/roundcubemail/plugins/passkeys/src/Mailbox.php';
}

// Each service receives exactly one login. Only the web worker needs the staged copy.
$role = getenv('MP_ROLE') ?: 'mp_web';
$host = getenv('ROUNDCUBEMAIL_DB_HOST') ?: 'roundcubedb';
$file = $role === 'mp_web' ? '/run/mp/web-password' : '/run/secrets/mp_password';
$password = trim((string) file_get_contents($file));
if (!in_array($role,['mp_web','mp_admin','mp_cleanup_worker'],true)
    || !in_array($host,['roundcubedb','db'],true) || !preg_match('/^[a-f0-9]{64}$/D',$password)) {
    throw new RuntimeException('Invalid database configuration');
}
return \MandatoryPasskeys\Mailbox::fromEnvironment() + ['user'=>$role,'password'=>$password,'dsn'=>"pgsql:host=$host;dbname=roundcube",
    'roundcube_dsn'=>"pgsql://$role:$password@$host/roundcube"];
