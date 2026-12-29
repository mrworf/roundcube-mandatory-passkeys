<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

// Use the operator's exact hostname for both the TLS connection and mailbox identity.
return static function (string $name): string {
    $host = getenv($name);
    if (!$host || !str_contains($host, '.') || str_ends_with($host, '.')
        || filter_var($host, FILTER_VALIDATE_IP)
        || !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
        throw new RuntimeException("Set $name to a fully qualified DNS name without a scheme or port.");
    }
    return $host;
};
