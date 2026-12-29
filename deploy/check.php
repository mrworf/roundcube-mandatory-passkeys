<?php
http_response_code(503);
require '/var/www/html/program/include/iniset.php';
$app = rcmail::get_instance();
$plugin = $app->plugins->get_plugin('passkeys');
if ($plugin && $plugin->ready()) {
    http_response_code(204);
}
