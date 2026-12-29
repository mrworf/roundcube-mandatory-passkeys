<?php
// SPDX-License-Identifier: GPL-3.0-or-later
declare(strict_types=1);

namespace MandatoryPasskeys;

final class Envelope
{
    private string $master;

    public function __construct(string $path)
    {
        $this->master = sodium_hex2bin(trim(file_get_contents($path)));
        self::require(strlen($this->master) === 32);
    }

    public static function require(bool $valid): void
    {
        if (!$valid) {
            throw new \DomainException('Operation rejected');
        }
    }

    public static function encode(string $bytes): string
    {
        return sodium_bin2base64($bytes, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public static function decode(string $encoded): string
    {
        return sodium_base642bin($encoded, SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public static function context(array $account): string
    {
        return json_encode(['mp1', $account['backend'], $account['mailbox'], $account['id'],
            $account['generation'], $account['handle']], JSON_THROW_ON_ERROR);
    }

    private function seal(string $value, string $aad, string $key): string
    {
        $nonce = random_bytes(24);
        return self::encode($nonce.sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($value, $aad, $nonce, $key));
    }

    private function open(string $value, string $aad, string $key): string
    {
        $bytes = self::decode($value);
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(substr($bytes,24), $aad, substr($bytes,0,24), $key);
        self::require($plain !== false);
        return $plain;
    }

    public function create(array $account, #[\SensitiveParameter] string $password): array
    {
        $data = random_bytes(32);
        $context = self::context($account);
        try {
            return [$this->seal($password, 'imap'.$context, $data), $this->seal($data, 'key'.$context, $this->master)];
        } finally {
            sodium_memzero($data);
        }
    }

    public function recover(array $account, #[\SensitiveParameter] string $inner, string $ciphertext): string
    {
        $context = self::context($account);
        $data = $this->open($inner, 'key'.$context, $this->master);
        try {
            return $this->open($ciphertext, 'imap'.$context, $data);
        } finally {
            sodium_memzero($data);
        }
    }
}
