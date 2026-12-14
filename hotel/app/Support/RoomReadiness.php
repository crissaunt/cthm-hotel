<?php

namespace App\Support;

/**
 * Whether a room's housekeeping status lets a guest move in.
 */
final class RoomReadiness
{
    /** Housekeeping statuses a guest cannot be checked into. */
    public const NOT_READY = ['Dirty', 'Out of Order'];

    public static function blocksCheckIn(?string $housekeepingStatus): bool
    {
        return in_array($housekeepingStatus, self::NOT_READY, true);
    }
}
