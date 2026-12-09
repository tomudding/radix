<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * One association-wide local-only drop as the sync page shows it, read-only: the name the sync
 * pushes and the SCIM state of its row, which is null until the first push gives the group one.
 */
final readonly class ScimSyncDrop
{
    public function __construct(
        public string $displayName,
        public ?string $scimId,
        public ?DateTimeImmutable $scimSyncedAt,
    ) {
    }
}
