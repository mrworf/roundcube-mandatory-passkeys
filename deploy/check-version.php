<?php
// SPDX-License-Identifier: GPL-3.0-or-later
require __DIR__.'/passkeys/src/Compatibility.php';

$source = file_get_contents($argv[1].'/program/include/iniset.php');
if (!preg_match("~define\\('RCMAIL_VERSION',\\s*'([^']+)'\\)~", $source, $match)
    || !MandatoryPasskeys\Compatibility::supports($match[1])) {
    fwrite(STDERR, "Unsupported Roundcube release. Use stable 1.7.x from 1.7.7 onwards.\n");
    exit(1);
}
