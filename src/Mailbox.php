<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

use InvalidArgumentException;

final readonly class Mailbox
{
    private function __construct(public string $backend, public string $login) {}

    /** Validate the original strings before PHP can coerce them to a valid mode. */
    public static function fromEnvironment(): array
    {
        $case = getenv('LOGIN_LC');
        $mode = getenv('MAILBOX_FORMAT');
        $domain = getenv('MAILBOX_DOMAIN');
        $forced = getenv('MAILBOX_DOMAIN_FORCED');
        $case = $case === false ? '2' : $case;
        $mode = $mode === false ? 'email' : $mode;
        $domain = $domain === false ? '' : $domain;
        $forced = $forced === false ? '0' : $forced;
        if (!in_array($case, ['0','1','2'], true)) {
            throw new InvalidArgumentException('LOGIN_LC must be 0, 1 or 2.');
        }
        if (!in_array($mode, ['local','email'], true)) {
            throw new InvalidArgumentException('MAILBOX_FORMAT must be local or email.');
        }
        if ($domain !== '' && ($mode === 'local' || !filter_var('user@'.$domain, FILTER_VALIDATE_EMAIL)
            || !filter_var($domain, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))) {
            throw new InvalidArgumentException('MAILBOX_DOMAIN requires email mode and a valid domain.');
        }
        if (!in_array($forced, ['0','1'], true) || ($forced === '1' && $domain === '')) {
            throw new InvalidArgumentException('MAILBOX_DOMAIN_FORCED must be 0 or 1. For 1, set MAILBOX_DOMAIN.');
        }
        return ['passkeys_login_format'=>$mode, 'username_domain'=>$domain,
            'username_domain_forced'=>$forced === '1', 'login_lc'=>(int)$case];
    }

    /** Resolve a single fixed backend. Never pick the first host from a list. */
    public static function resolve(array $config, string $input): self
    {
        $backend = $config['imap_host'] ?? null;
        $fixture = ($config['greenmail'] ?? false) === true && $backend === 'mail:3143';
        $domain = $config['username_domain'] ?? '';
        $mode = $config['passkeys_login_format'] ?? null;
        $case = $config['login_lc'] ?? 2;
        if (!is_string($backend) || (!$fixture && (!preg_match('~^(?:ssl|imaps|tls)://([a-z0-9.-]+):([1-9][0-9]{0,4})$~iD', $backend, $host)
            || (int)$host[2] > 65535 || !filter_var($host[1], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))
            || !is_string($domain) || !in_array($case, [0, 1, 2, true, false], true)
            || !empty($config['user_aliases']) || !in_array($mode, ['local', 'email'], true)) {
            throw new InvalidArgumentException('Unsupported or ambiguous Roundcube configuration');
        }

        $parts = explode('@', $input);
        if (count($parts) > 2 || !preg_match('/^[A-Za-z0-9_+.-]+$/D', $parts[0])
            || !filter_var($parts[0].'@example.org', FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Invalid mailbox');
        }
        $local = ($case === 2 || $case === true) ? strtolower($parts[0]) : $parts[0];
        if ($mode === 'local') {
            if (isset($parts[1]) || $domain !== '') {
                throw new InvalidArgumentException('Expected a local username without a domain');
            }
            return new self(strtolower($backend), $local);
        }

        $suffix = $parts[1] ?? $domain;
        if ($suffix === '' || !filter_var($local.'@'.$suffix, FILTER_VALIDATE_EMAIL)
            || (!empty($config['username_domain_forced']) && strcasecmp($suffix, $domain) !== 0)) {
            throw new InvalidArgumentException('Missing or conflicting mailbox domain');
        }
        if (!empty($config['username_domain_forced'])) {
            $suffix = $domain;
        }
        return new self(strtolower($backend), $local.'@'.($case ? strtolower($suffix) : $suffix));
    }
}
