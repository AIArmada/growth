<?php

declare(strict_types=1);

namespace AIArmada\Growth\Events;

use Carbon\CarbonImmutable;

final readonly class ExperimentCreated
{
    public function __construct(
        public string $experimentId,
        public string $propertyId,
        public ?string $ownerType,
        public ?string $ownerId,
        public CarbonImmutable $occurredAt,
    ) {}
}
