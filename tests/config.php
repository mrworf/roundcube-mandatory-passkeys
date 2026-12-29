<?php
// SPDX-License-Identifier: GPL-3.0-or-later
return MandatoryPasskeys\Mailbox::fromEnvironment() + [
    'redis' => 'cache',
    'dsn' => 'pgsql:host=store;dbname=postgres',
    'user' => 'postgres',
    'password' => 'disposable',
    'imap_host' => 'ssl://imap.example.org:993',
];
