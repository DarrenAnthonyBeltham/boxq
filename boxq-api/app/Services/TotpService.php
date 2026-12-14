<?php

namespace App\Services;

use Illuminate\Support\Str;

/**
 * Pure RFC 6238 TOTP (Google Authenticator / Authy compatible) implementation.
 */
class TotpService
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(int $length = 32): string
    {
        $secret = '';
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::ALPHABET[random_int(0, 31)];
        }

        return $secret;
    }

    public function currentCode(string $secret, ?int $timestamp = null, int $period = 30, int $digits = 6): string
    {
        $time = $timestamp ?? time();
        $counter = (int) floor($time / $period);
        $key = $this->base32Decode($secret);
        $binCounter = pack('N*', 0).pack('N*', $counter);
        $hash = hash_hmac('sha1', $binCounter, $key, true);
        $offset = ord(substr($hash, -1)) & 0x0F;
        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        );

        return str_pad((string) ($truncated % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    public function verifyCode(string $secret, string $code, int $window = 1, ?int $timestamp = null): bool
    {
        $clean = preg_replace('/\D/', '', $code) ?? '';
        if (strlen($clean) !== 6) {
            return false;
        }

        $now = $timestamp ?? time();
        for ($i = -$window; $i <= $window; $i++) {
            $expected = $this->currentCode($secret, $now + ($i * 30));
            if (hash_equals($expected, $clean)) {
                return true;
            }
        }

        return false;
    }

    public function otpAuthUri(string $issuer, string $email, string $secret): string
    {
        $label = rawurlencode($issuer.':'.$email);

        return "otpauth://totp/{$label}?secret={$secret}&issuer=".rawurlencode($issuer).'&digits=6&period=30';
    }

    /**
     * @return array<int, string>
     */
    public function generateRecoveryCodes(int $count = 8): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = strtoupper(Str::random(4).'-'.Str::random(4));
        }

        return $codes;
    }

    private function base32Decode(string $secret): string
    {
        $secret = strtoupper(preg_replace('/[^A-Z2-7]/', '', $secret) ?? '');
        $bits = '';
        for ($i = 0; $i < strlen($secret); $i++) {
            $val = strpos(self::ALPHABET, $secret[$i]);
            if ($val === false) {
                continue;
            }
            $bits .= str_pad(decbin($val), 5, '0', STR_PAD_LEFT);
        }

        $output = '';
        for ($i = 0; $i + 8 <= strlen($bits); $i += 8) {
            $output .= chr((int) bindec(substr($bits, $i, 8)));
        }

        return $output;
    }
}
