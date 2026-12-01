<?php

declare(strict_types=1);

namespace Modules\Ads;

/**
 * Immutable domain representation of a single row in `ad_slots`.
 */
final class AdSlot
{
    public private(set) int $id;

    public private(set) string $name;

    public private(set) AdPosition $position;

    public private(set) ?int $paragraphIndex;

    public private(set) AdDevice $device;

    public private(set) string $htmlCode;

    public private(set) bool $isActive;

    public bool $isAfterParagraph {
        get => $this->position === AdPosition::AFTER_PARAGRAPH && $this->paragraphIndex !== null && $this->paragraphIndex >= 1;
    }

    public bool $isDeviceSpecific {
        get => $this->device !== AdDevice::ALL;
    }

    public string $positionSummary {
        get => $this->position === AdPosition::AFTER_PARAGRAPH && $this->paragraphIndex !== null
            ? sprintf('%d. Paragraf Sonrası', $this->paragraphIndex)
            : $this->position->label();
    }

    public function __construct(
        int $id,
        string $name,
        AdPosition $position,
        ?int $paragraphIndex,
        AdDevice $device,
        string $htmlCode,
        bool $isActive,
    ) {
        $this->id = $id;
        $this->name = $name;
        $this->position = $position;
        $this->paragraphIndex = $position->requiresParagraphIndex() && $paragraphIndex !== null && $paragraphIndex >= 1
            ? min(255, $paragraphIndex)
            : null;
        $this->device = $device;
        $this->htmlCode = $htmlCode;
        $this->isActive = $isActive;
    }

    /**
     * Hydrates an AdSlot from a PDO associative row.
     *
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $position = AdPosition::fromString((string) ($row['position'] ?? 'after_paragraph'));
        $rawIndex = $row['paragraph_index'] ?? null;
        $paragraphIndex = is_numeric($rawIndex) ? (int) $rawIndex : null;

        return new self(
            id: (int) ($row['id'] ?? 0),
            name: (string) ($row['name'] ?? ''),
            position: $position,
            paragraphIndex: $paragraphIndex,
            device: AdDevice::fromString((string) ($row['device'] ?? 'all')),
            htmlCode: (string) ($row['html_code'] ?? ''),
            isActive: ((int) ($row['is_active'] ?? 0)) === 1,
        );
    }

    public function matchesDevice(AdDevice $visitorDevice): bool
    {
        return $this->device->matches($visitorDevice);
    }

    /**
     * @return array{
     *     id: int,
     *     name: string,
     *     position: string,
     *     position_label: string,
     *     paragraph_index: ?int,
     *     device: string,
     *     device_label: string,
     *     html_code: string,
     *     is_active: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'position' => $this->position->value,
            'position_label' => $this->positionSummary,
            'paragraph_index' => $this->paragraphIndex,
            'device' => $this->device->value,
            'device_label' => $this->device->label(),
            'html_code' => $this->htmlCode,
            'is_active' => $this->isActive,
        ];
    }
}
