<?php
// SPDX-License-Identifier: GPL-3.0-or-later
http_response_code(503);
// Run before Roundcube's shutdown handler, including early exits during bootstrap.
// Only this internal request is disposable. Never write a readiness session.
register_shutdown_function(static function (): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_abort();
    }
    if (!headers_sent()) {
        header_remove('Set-Cookie');
    }
});
require '/var/www/html/program/include/iniset.php';
$app = rcmail::get_instance();
$plugin = $app->plugins->get_plugin('passkeys');
if ($plugin && $plugin->ready()) {
    http_response_code(204);
}
