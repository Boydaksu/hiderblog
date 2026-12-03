<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Config;

/**
 * Centralized AEAD Secret Vault with HKDF purpose isolation, key versioning,
 * lossless key rotation, log masking, and fail-closed missing-key rejection.
 */
final class SecretVault
{
    public const string ENVELOPE_PREFIX = 'sv:v1:';
    public const string BACKUP_MAGIC = "HBSVBK1\0";
    /** Streamed backup envelope: libsodium secretstream in 1 MiB chunks (memory stays flat). */
    public const string BACKUP_STREAM_MAGIC = "HBSVBK2\0";
    private const int STREAM_CHUNK_BYTES = 1048576;
    public const int MIN_KEY_LENGTH = 16;

    /** @var list<string> */
    private const array SENSITIVE_KEY_TOKENS = [
        'password',
        'pass',
        'secret',
        'token',
        'api_key',
        'app_key',
        'totp',
        'recovery',
        'authorization',
        'cookie',
        'private_key',
        'webhook_url',
    ];

    public function __construct(
        private readonly Config $config,
    ) {}

    /**
     * Checks whether a non-empty valid master key is configured.
     */
    public function hasValidMasterKey(): bool
    {
        return strlen(trim($this->config->string('security.app_key', ''))) >= self::MIN_KEY_LENGTH;
    }

    /**
     * Fails closed if running in installed production mode without a valid master key.
     */
    public function assertProductionReady(): void
    {
        if ($this->config->loadedFromFile && $this->config->environment === 'production' && !$this->hasValidMasterKey()) {
            throw new SecretVaultException(
                'Kritik güvenlik hatası: Üretim ortamında geçerli bir security.app_key tanımlanmadan sistem başlatılamaz.',
                SecretVaultException::ERROR_MISSING_MASTER_KEY,
            );
        }
    }

    public function activeKeyId(): string
    {
        $rawId = trim($this->config->string('security.app_key_id', 'k1'));
        $clean = preg_replace('/[^a-zA-Z0-9_\-]/', '', $rawId) ?? '';

        return $clean !== '' ? substr($clean, 0, 16) : 'k1';
    }

    /**
     * Derives an isolated 256-bit subkey for a specific purpose using HKDF-SHA256.
     */
    public function deriveKey(string $purpose, ?string $keyId = null): string
    {
        $targetId = $keyId ?? $this->activeKeyId();
        $master = $this->resolveMasterKeyBytes($targetId);

        $cleanPurpose = trim($purpose);
        if ($cleanPurpose === '') {
            throw new SecretVaultException('SecretVault amaç (purpose) etiketi boş olamaz.', SecretVaultException::ERROR_INVALID_FORMAT);
        }

        $info = sprintf('hiderblog:sv:v1:%s:%s', $cleanPurpose, $targetId);

        return hash_hkdf('sha256', $master, 32, $info, '');
    }

    /**
     * Encrypts plaintext with AES-256-GCM bound to purpose and keyId via AAD.
     */
    public function encrypt(string $plaintext, string $purpose): string
    {
        if ($plaintext === '') {
            return '';
        }

        if (!function_exists('openssl_encrypt')) {
            throw new SecretVaultException('OpenSSL uzantısı yüklü değil.', SecretVaultException::ERROR_CRYPTO_UNAVAILABLE);
        }

        $keyId = $this->activeKeyId();
        $subkey = $this->deriveKey($purpose, $keyId);
        $iv = random_bytes(12);
        $tag = '';
        $aad = $purpose . '|' . $keyId;

        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $subkey, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if (!is_string($ciphertext) || $tag === '') {
            throw new SecretVaultException('AEAD şifreleme başarısız oldu.', SecretVaultException::ERROR_CRYPTO_UNAVAILABLE);
        }

        return self::ENVELOPE_PREFIX . $keyId . ':' . base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypts an `sv:v1:` envelope, optionally delegating legacy prefixed values for lossless migration.
     *
     * @param (callable(string): string)|null $legacyDecryptor
     */
    public function decrypt(string $stored, string $purpose, ?callable $legacyDecryptor = null): string
    {
        if ($stored === '') {
            return '';
        }

        if (str_starts_with($stored, self::ENVELOPE_PREFIX)) {
            if (!function_exists('openssl_decrypt')) {
                throw new SecretVaultException('OpenSSL uzantısı yüklü değil.', SecretVaultException::ERROR_CRYPTO_UNAVAILABLE);
            }

            $rest = substr($stored, strlen(self::ENVELOPE_PREFIX));
            $parts = explode(':', $rest, 2);
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw new SecretVaultException('Bozuk SecretVault zarf biçimi.', SecretVaultException::ERROR_INVALID_FORMAT);
            }

            [$keyId, $b64] = $parts;
            $raw = base64_decode($b64, true);
            if (!is_string($raw) || strlen($raw) <= 28) {
                throw new SecretVaultException('Bozuk SecretVault şifreli yük.', SecretVaultException::ERROR_INVALID_FORMAT);
            }

            $iv = substr($raw, 0, 12);
            $tag = substr($raw, 12, 16);
            $ciphertext = substr($raw, 28);
            $aad = $purpose . '|' . $keyId;

            $subkey = $this->deriveKey($purpose, $keyId);
            $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $subkey, OPENSSL_RAW_DATA, $iv, $tag, $aad);
            if (!is_string($plain)) {
                throw new SecretVaultException(
                    'Gizli veri doğrulaması veya çözülmesi başarısız (geçersiz anahtar, yanlış amaç veya kurcalanmış veri).',
                    SecretVaultException::ERROR_DECRYPT_FAILED,
                );
            }

            return $plain;
        }

        if ($legacyDecryptor !== null) {
            return $legacyDecryptor($stored);
        }

        return $stored;
    }

    public function needsRotation(string $stored): bool
    {
        if ($stored === '') {
            return false;
        }

        $expectedPrefix = self::ENVELOPE_PREFIX . $this->activeKeyId() . ':';

        return !str_starts_with($stored, $expectedPrefix);
    }

    /**
     * Decrypts a stored secret (using previous or legacy key) and re-encrypts under the active keyId.
     *
     * @param (callable(string): string)|null $legacyDecryptor
     */
    public function rotate(string $stored, string $purpose, ?callable $legacyDecryptor = null): string
    {
        if ($stored === '') {
            return '';
        }

        $plaintext = $this->decrypt($stored, $purpose, $legacyDecryptor);

        return $plaintext === '' ? '' : $this->encrypt($plaintext, $purpose);
    }

    /**
     * Encrypts arbitrary binary data (e.g. backups) using XChaCha20-Poly1305 (or AES-256-GCM fallback).
     */
    public function encryptBinary(string $plaintext, string $purpose = 'backup_archive'): string
    {
        $keyId = $this->activeKeyId();
        $subkey = $this->deriveKey($purpose, $keyId);

        if (function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_encrypt')) {
            $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $aad = $purpose . '|' . $keyId;
            $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plaintext, $aad, $nonce, $subkey);
            $idLen = strlen($keyId);

            return self::BACKUP_MAGIC . chr($idLen) . $keyId . $nonce . $cipher;
        }

        return $this->encrypt($plaintext, $purpose);
    }

    /**
     * Encrypts a file to another file chunk by chunk, so a backup of any size needs ~2 MB of memory.
     * Falls back to the whole-file envelope when secretstream is not available.
     */
    public function encryptFile(string $sourcePath, string $targetPath, string $purpose = 'backup_archive'): void
    {
        if (!function_exists('sodium_crypto_secretstream_xchacha20poly1305_init_push')) {
            $raw = @file_get_contents($sourcePath);
            if (!is_string($raw) || @file_put_contents($targetPath, $this->encryptBinary($raw, $purpose), LOCK_EX) === false) {
                throw new SecretVaultException('Şifreli yedek dosyası yazılamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
            }
            return;
        }

        $in = @fopen($sourcePath, 'rb');
        $out = @fopen($targetPath, 'wb');
        if ($in === false || $out === false) {
            throw new SecretVaultException('Şifreleme için dosya açılamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
        }

        try {
            $keyId = $this->activeKeyId();
            $aad = $purpose . '|' . $keyId;
            [$state, $header] = sodium_crypto_secretstream_xchacha20poly1305_init_push($this->deriveKey($purpose, $keyId));
            fwrite($out, self::BACKUP_STREAM_MAGIC . chr(strlen($keyId)) . $keyId . $header);

            $chunk = self::readFull($in, self::STREAM_CHUNK_BYTES);
            while (true) {
                $next = self::readFull($in, self::STREAM_CHUNK_BYTES);
                $tag = $next === '' ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                if (fwrite($out, sodium_crypto_secretstream_xchacha20poly1305_push($state, $chunk, $aad, $tag)) === false) {
                    throw new SecretVaultException('Şifreli yedek dosyası yazılamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
                }
                if ($next === '') {
                    break;
                }
                $chunk = $next;
            }
        } finally {
            fclose($in);
            fclose($out);
        }
    }

    /**
     * Decrypts a file written by encryptFile() (or an older whole-file envelope) to $targetPath.
     */
    public function decryptFile(string $sourcePath, string $targetPath, string $purpose = 'backup_archive'): void
    {
        $in = @fopen($sourcePath, 'rb');
        if ($in === false) {
            throw new SecretVaultException('Şifreli yedek dosyası okunamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
        }

        $magic = (string) fread($in, strlen(self::BACKUP_STREAM_MAGIC));
        if ($magic !== self::BACKUP_STREAM_MAGIC) {
            fclose($in);
            $blob = @file_get_contents($sourcePath);
            if (!is_string($blob) || $blob === '') {
                throw new SecretVaultException('Şifreli yedek dosyası okunamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
            }
            if (@file_put_contents($targetPath, $this->decryptBinary($blob, $purpose), LOCK_EX) === false) {
                throw new SecretVaultException('Çözülen yedek yazılamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
            }
            return;
        }

        $out = @fopen($targetPath, 'wb');
        if ($out === false) {
            fclose($in);
            throw new SecretVaultException('Çözülen yedek yazılamadı.', SecretVaultException::ERROR_INVALID_FORMAT);
        }

        $finished = false;
        try {
            $idLen = ord((string) fread($in, 1));
            $keyId = $idLen > 0 ? (string) fread($in, $idLen) : '';
            $header = (string) fread($in, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen($keyId) !== $idLen || strlen($header) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new SecretVaultException('Bozuk şifreli yedek dosyası.', SecretVaultException::ERROR_INVALID_FORMAT);
            }
            $aad = $purpose . '|' . $keyId;
            $state = sodium_crypto_secretstream_xchacha20poly1305_init_pull($header, $this->deriveKey($purpose, $keyId));
            $cipherChunk = self::STREAM_CHUNK_BYTES + SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

            while (($cipher = self::readFull($in, $cipherChunk)) !== '') {
                $res = sodium_crypto_secretstream_xchacha20poly1305_pull($state, $cipher, $aad);
                if (!is_array($res)) {
                    throw new SecretVaultException('Şifreli yedek anahtarı geçersiz veya veri bozuk.', SecretVaultException::ERROR_DECRYPT_FAILED);
                }
                fwrite($out, $res[0]);
                if ($res[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL) {
                    $finished = true;
                    break;
                }
            }
            if (!$finished) {
                // A truncated file must not pass as a complete backup.
                throw new SecretVaultException('Şifreli yedek dosyası eksik (yarıda kesilmiş).', SecretVaultException::ERROR_DECRYPT_FAILED);
            }
        } finally {
            fclose($in);
            fclose($out);
            if (!$finished) {
                @unlink($targetPath);
            }
        }
    }

    /** fread() may return short reads on some streams; keep reading until $len bytes or EOF. */
    private static function readFull($handle, int $len): string
    {
        $buf = '';
        while (strlen($buf) < $len && !feof($handle)) {
            $part = fread($handle, $len - strlen($buf));
            if ($part === false || $part === '') {
                break;
            }
            $buf .= $part;
        }

        return $buf;
    }

    public function decryptBinary(string $blob, string $purpose = 'backup_archive'): string
    {
        if (str_starts_with($blob, self::BACKUP_MAGIC)) {
            if (!function_exists('sodium_crypto_aead_xchacha20poly1305_ietf_decrypt')) {
                throw new SecretVaultException('Libsodium XChaCha20 desteği mevcut değil.', SecretVaultException::ERROR_CRYPTO_UNAVAILABLE);
            }

            $offset = strlen(self::BACKUP_MAGIC);
            if (strlen($blob) <= $offset + 1 + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES) {
                throw new SecretVaultException('Bozuk şifreli yedek dosyası.', SecretVaultException::ERROR_INVALID_FORMAT);
            }

            $idLen = ord($blob[$offset]);
            $offset++;
            $keyId = substr($blob, $offset, $idLen);
            $offset += $idLen;
            $nonce = substr($blob, $offset, SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
            $ciphertext = substr($blob, $offset + SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);

            $subkey = $this->deriveKey($purpose, $keyId);
            $aad = $purpose . '|' . $keyId;
            $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($ciphertext, $aad, $nonce, $subkey);

            if (!is_string($plain)) {
                throw new SecretVaultException('Şifreli yedek anahtarı geçersiz veya veri bozuk.', SecretVaultException::ERROR_DECRYPT_FAILED);
            }

            return $plain;
        }

        return $this->decrypt($blob, $purpose);
    }

    /**
     * Ensures sensitive configuration/key files carry restrictive POSIX permissions (0600 by default).
     */
    public static function ensureSecurePermissions(string $path, int $mode = 0600): bool
    {
        if (!is_file($path)) {
            return false;
        }

        return @chmod($path, $mode);
    }

    /**
     * Masks a sensitive value for UI display or logs without revealing inner characters.
     */
    public static function mask(string $secret, int $visiblePrefix = 4, int $visibleSuffix = 4): string
    {
        $trimmed = trim($secret);
        if ($trimmed === '') {
            return '';
        }

        $len = strlen($trimmed);
        if ($len <= ($visiblePrefix + $visibleSuffix + 2)) {
            return str_repeat('*', min(8, max(3, $len)));
        }

        return substr($trimmed, 0, $visiblePrefix) . '****' . substr($trimmed, -$visibleSuffix);
    }

    /**
     * Recursively redacts secret-bearing keys from log/audit context arrays.
     *
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function sanitizeForLog(array $context): array
    {
        $sanitized = [];
        foreach ($context as $key => $value) {
            $lowerKey = strtolower((string) $key);
            $isSensitive = false;
            foreach (self::SENSITIVE_KEY_TOKENS as $token) {
                if (str_contains($lowerKey, $token)) {
                    $isSensitive = true;
                    break;
                }
            }

            if ($isSensitive) {
                $sanitized[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $sanitized[$key] = self::sanitizeForLog($value);
            } else {
                $sanitized[$key] = $value;
            }
        }

        return $sanitized;
    }

    private function resolveMasterKeyBytes(string $keyId): string
    {
        $activeId = $this->activeKeyId();
        $activeRaw = trim($this->config->string('security.app_key', ''));

        if ($keyId === $activeId) {
            return $this->normalizeMasterKey($activeRaw);
        }

        $previous = $this->config->get('security.previous_app_keys', []);
        if (is_array($previous) && isset($previous[$keyId]) && is_string($previous[$keyId])) {
            return $this->normalizeMasterKey(trim($previous[$keyId]));
        }

        throw new SecretVaultException(
            sprintf('Bilinmeyen veya rotasyondan kaldırılmış SecretVault anahtar kimliği: %s', $keyId),
            SecretVaultException::ERROR_UNKNOWN_KEY_ID,
        );
    }

    private function normalizeMasterKey(string $rawKey): string
    {
        if (strlen($rawKey) < self::MIN_KEY_LENGTH) {
            throw new SecretVaultException(
                'SecretVault işlemi için geçerli (en az 16 karakter) security.app_key tanımlı değil.',
                SecretVaultException::ERROR_MISSING_MASTER_KEY,
            );
        }

        if (strlen($rawKey) === 64 && ctype_xdigit($rawKey)) {
            $bin = hex2bin($rawKey);
            if (is_string($bin) && $bin !== '') {
                return $bin;
            }
        }

        return $rawKey;
    }
}
