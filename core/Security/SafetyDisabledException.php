<?php

declare(strict_types=1);

namespace Core\Security;

use Core\Enums\HttpStatus;
use RuntimeException;

/**
 * Thrown when a temporarily restricted high-risk capability is invoked while
 * its ST95 stabilization safety gate is fail-closed.
 */
final class SafetyDisabledException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $flag,
        public readonly string $ownerPhase,
        public readonly string $reEnableCondition,
        public readonly HttpStatus $httpStatus = HttpStatus::SERVICE_UNAVAILABLE,
    ) {
        parent::__construct($message, $httpStatus->value);
    }

    /**
     * @return array{
     *     ok: false,
     *     blocked: true,
     *     flag: string,
     *     http_status: int,
     *     owner_phase: string,
     *     re_enable_condition: string,
     *     error: string
     * }
     */
    public function toArray(): array
    {
        return [
            'ok' => false,
            'blocked' => true,
            'flag' => $this->flag,
            'http_status' => $this->httpStatus->value,
            'owner_phase' => $this->ownerPhase,
            're_enable_condition' => $this->reEnableCondition,
            'error' => $this->getMessage(),
        ];
    }
}
