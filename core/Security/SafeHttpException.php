<?php

declare(strict_types=1);

namespace Core\Security;

use RuntimeException;
use Throwable;

/**
 * Exception thrown by SafeHttpClient when a request violates SSRF, TLS, DNS,
 * redirect, size-budget, or transport policies (SEC-04).
 */
final class SafeHttpException extends RuntimeException
{
    public const string ERROR_SAFETY_BLOCKED = 'safety_blocked';
    public const string ERROR_INVALID_URL = 'invalid_url';
    public const string ERROR_SCHEME_NOT_ALLOWED = 'scheme_not_allowed';
    public const string ERROR_PORT_NOT_ALLOWED = 'port_not_allowed';
    public const string ERROR_HOST_NOT_ALLOWED = 'host_not_allowed';
    public const string ERROR_DNS_RESOLUTION_FAILED = 'dns_resolution_failed';
    public const string ERROR_SSRF_BLOCKED = 'ssrf_blocked';
    public const string ERROR_REDIRECT_LIMIT = 'redirect_limit_exceeded';
    public const string ERROR_REDIRECT_INVALID = 'invalid_redirect';
    public const string ERROR_RESPONSE_TOO_LARGE = 'response_too_large';
    public const string ERROR_TLS_REQUIRED = 'tls_verification_required';
    public const string ERROR_TRANSPORT = 'transport_error';

    public function __construct(
        string $message,
        public readonly string $errorCode = self::ERROR_TRANSPORT,
        public readonly int $httpStatus = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
