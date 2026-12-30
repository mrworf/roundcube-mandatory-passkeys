<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

final class Compatibility
{
    public static function supports(string $version): bool
    {
        return preg_match('/^1\.7\.(?:[7-9]|[1-9][0-9]+)$/D', $version) === 1;
    }
}
