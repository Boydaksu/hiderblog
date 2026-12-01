<?php

declare(strict_types=1);

namespace Core\Security;

use RuntimeException;
use Throwable;

/**
 * Thrown when SecretVault encounters a missing/weak master key, failed AEAD authentication,
 * or invalid rotation state (SEC-12 fail-closed).
 */
final class SecretVaultException extends RuntimeException
{
    public const string ERROR_MISSING_MASTER_KEY = 'missing_master_key';
    public const string ERROR_UNKNOWN_KEY_ID = 'unknown_key_id';
    public const string ERROR_DECRYPT_FAILED = 'decrypt_failed';
    public const string ERROR_CRYPTO_UNAVAILABLE = 'crypto_unavailable';
    public const string ERROR_INVALID_FORMAT = 'invalid_envelope_format';

    public function __construct(
        string $message,
        public readonly string $errorCode = self::ERROR_DECRYPT_FAILED,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
