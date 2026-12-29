<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

final class Help
{
    public static function panel(array $policy, string $title, string $contact, string $support): string
    {
        $parts = [];
        $message = trim($policy['passkeys_help_message'] ?? '');
        $url = $policy['passkeys_help_url'] ?? '';
        $email = $policy['passkeys_help_email'] ?? '';
        if ($message!=='') {
            $parts[] = nl2br(htmlspecialchars($message));
        }
        if (filter_var($url,FILTER_VALIDATE_URL) && parse_url($url,PHP_URL_SCHEME)==='https') {
            $parts[] = '<a target="_blank" rel="noopener noreferrer" href="'.htmlspecialchars($url).'">' . htmlspecialchars($support) . '</a>';
        }
        if (filter_var($email,FILTER_VALIDATE_EMAIL)) {
            $parts[] = '<a href="mailto:'.htmlspecialchars($email).'">'.htmlspecialchars($email).'</a>';
        }
        return '<details id="mp-help"><summary>' . htmlspecialchars($title) . '</summary>'.
            implode('<br>',$parts ?: [htmlspecialchars($contact)]).'</details>';
    }

}
