<?php

declare(strict_types=1);

namespace Core\Security;

use InvalidArgumentException;

/**
 * Pure PHP RFC 6238 / RFC 4226 TOTP (Google Authenticator compatible) generator & verifier.
 */
final class Totp
{
    private const string BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /**
     * Generates a cryptographically secure Base32 secret (default 32 chars = 160 bits).
     */
    public static function generateSecret(int $length = 32): string
    {
        if ($length < 16) {
            throw new InvalidArgumentException('TOTP secret length must be at least 16 Base32 characters.');
        }

        $secret = '';
        $bytes = random_bytes($length);
        for ($i = 0; $i < $length; $i++) {
            $secret .= self::BASE32_ALPHABET[ord($bytes[$i]) & 31];
        }

        return $secret;
    }

    /**
     * Computes the 6-digit RFC 6238 TOTP code for the given Base32 secret and UNIX timestamp.
     */
    public static function generateCode(
        string $secret,
        ?int $timestamp = null,
        int $period = 30,
        int $digits = 6,
    ): string {
        $key = self::base32Decode($secret);
        $time = $timestamp ?? time();
        $counter = intdiv($time, max(1, $period));

        return self::hotp($key, $counter, $digits);
    }

    /**
     * Computes HOTP from raw binary key and counter (RFC 4226).
     */
    public static function hotp(string $binaryKey, int $counter, int $digits = 6): string
    {
        $binCounter = pack('J', $counter);
        $hash = hash_hmac('sha1', $binCounter, $binaryKey, true);
        $offset = ord($hash[19]) & 0x0F;

        $truncated = (
            ((ord($hash[$offset]) & 0x7F) << 24)
            | ((ord($hash[$offset + 1]) & 0xFF) << 16)
            | ((ord($hash[$offset + 2]) & 0xFF) << 8)
            | (ord($hash[$offset + 3]) & 0xFF)
        );

        $mod = 10 ** $digits;

        return str_pad((string) ($truncated % $mod), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Verifies a user-supplied TOTP code in constant time across [-$window, +$window] intervals.
     */
    public static function verifyCode(
        string $secret,
        string $code,
        int $window = 1,
        ?int $timestamp = null,
        int $period = 30,
        int $digits = 6,
    ): bool {
        return self::verifyCodeWithStep($secret, $code, $window, $timestamp, $period, $digits) !== null;
    }

    /**
     * Verifies a TOTP code and returns the exact matched time-step slice (for replay prevention),
     * or null when verification fails.
     */
    public static function verifyCodeWithStep(
        string $secret,
        string $code,
        int $window = 1,
        ?int $timestamp = null,
        int $period = 30,
        int $digits = 6,
    ): ?int {
        $normalized = preg_replace('/[\s\-]/', '', trim($code)) ?? '';
        if (strlen($normalized) !== $digits || !ctype_digit($normalized)) {
            return null;
        }

        try {
            $key = self::base32Decode($secret);
        } catch (InvalidArgumentException) {
            return null;
        }

        $time = $timestamp ?? time();
        $currentSlice = intdiv($time, max(1, $period));

        for ($offset = -$window; $offset <= $window; $offset++) {
            $step = $currentSlice + $offset;
            $candidate = self::hotp($key, $step, $digits);
            if (hash_equals($candidate, $normalized)) {
                return $step;
            }
        }

        return null;
    }

    /**
     * Builds a standard otpauth://totp/ URI for Authenticator apps.
     */
    public static function provisioningUri(
        string $secret,
        string $accountName,
        string $issuer = 'HiderBlog',
        int $period = 30,
        int $digits = 6,
    ): string {
        $cleanIssuer = trim($issuer) !== '' ? trim($issuer) : 'HiderBlog';
        $label = rawurlencode($cleanIssuer) . ':' . rawurlencode(trim($accountName));
        $query = http_build_query([
            'secret' => strtoupper(preg_replace('/\s+/', '', $secret) ?? ''),
            'issuer' => $cleanIssuer,
            'algorithm' => 'SHA1',
            'digits' => $digits,
            'period' => $period,
        ], '', '&', PHP_QUERY_RFC3986);

        return 'otpauth://totp/' . $label . '?' . $query;
    }

    public static function base32Decode(string $base32): string
    {
        $clean = strtoupper(rtrim(preg_replace('/[\s\-]/', '', $base32) ?? '', '='));
        if ($clean === '') {
            throw new InvalidArgumentException('Empty Base32 secret.');
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';
        $len = strlen($clean);

        for ($i = 0; $i < $len; $i++) {
            $val = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($val === false) {
                throw new InvalidArgumentException(sprintf('Invalid Base32 character: "%s".', $clean[$i]));
            }
            $buffer = ($buffer << 5) | $val;
            $bitsLeft += 5;

            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }

        return $output;
    }

    public static function base32Encode(string $binary): string
    {
        if ($binary === '') {
            return '';
        }

        $buffer = 0;
        $bitsLeft = 0;
        $output = '';
        $len = strlen($binary);

        for ($i = 0; $i < $len; $i++) {
            $buffer = ($buffer << 8) | ord($binary[$i]);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $bitsLeft -= 5;
                $output .= self::BASE32_ALPHABET[($buffer >> $bitsLeft) & 31];
            }
        }

        if ($bitsLeft > 0) {
            $output .= self::BASE32_ALPHABET[($buffer << (5 - $bitsLeft)) & 31];
        }

        return $output;
    }
}
