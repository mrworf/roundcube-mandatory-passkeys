<?php
// SPDX-License-Identifier: GPL-3.0-or-later
// Mounted only in the disposable GreenMail stack.
if (is_file('/tls/disabled')) {
    $config['plugins'] = [];
}
if (is_file('/tls/ip-change')) {
    $config['proxy_whitelist'] = [];
    $_SERVER['HTTPS'] = 'on';
}
