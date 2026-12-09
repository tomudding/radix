<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * One local-only drop of a body as its groups page shows it, read-only: the name and the member
 * count the resolver derived from the register, and the SCIM state of the row, which is null
 * until the first push gives the drop one.
 */
final readonly class ScimBodyDrop
{
    public function __construct(
        public string $displayName,
        public int $memberCount,
        public ?DateTimeImmutable $scimSyncedAt,
    ) {
    }
}
