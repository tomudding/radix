<?php

declare(strict_types=1);

namespace App\ViewModel\Scim;

use DateTimeImmutable;

/**
 * Everything the sync page shows about the SCIM sync: whether it is on, what the source is, how
 * many objects the source manages for us, and where the newest push stands. Read-only state; the
 * actions live on the page, not here.
 *
 * Failures are not shown here: they live in the Messenger failed transport and the logs, and a
 * stale {@see $lastSyncedAt} next to a failed transport entry is the per-object failure signal.
 */
final readonly class ScimSyncStatus
{
    /**
     * @param list<ScimSyncDrop> $associationWide
     *   the association-wide local-only drops — the board drops and the status drops — read-only
     */
    public function __construct(
        public bool $enabled,
        public string $baseUrl,
        public int $memberCount,
        public int $groupCount,
        public int $neverSynced,
        public ?DateTimeImmutable $lastSyncedAt,
        public array $associationWide,
    ) {
    }
}
