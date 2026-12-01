<?php

declare(strict_types=1);

namespace Core\Installer;

/**
 * Immutable server compatibility check item rendered by the installation wizard.
 */
final readonly class RequirementCheck
{
    public function __construct(
        public string $id,
        public string $label,
        public bool $passed,
        public bool $required,
        public string $current,
        public string $expected,
        public string $hint = '',
    ) {}

    /**
     * @return array{id: string, label: string, passed: bool, required: bool, current: string, expected: string, hint: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'label' => $this->label,
            'passed' => $this->passed,
            'required' => $this->required,
            'current' => $this->current,
            'expected' => $this->expected,
            'hint' => $this->hint,
        ];
    }
}
