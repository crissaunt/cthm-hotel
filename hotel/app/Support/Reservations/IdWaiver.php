<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Check-in needs the main guest's ID, or a reason for going ahead without it. This is hotel policy.
 * The reason is kept in the booking history, with who gave it and when.
 */
final class IdWaiver
{
    public const ACTION = 'id_waived';

    /** The history note when only other people in the room had no ID. */
    private const OTHERS = 'Other guests in the room';

    public function __construct(private readonly History $history, private readonly AuditLogger $audit) {}

    /**
     * Refuses stays whose main guest has no ID on file, unless a reason is given. The reason is then recorded on each.
     * Call inside the check-in transaction.
     *
     * @param  Collection<int, object>  $stays  Rows with id, code, guest_id and guest_name.
     * @param  bool  $othersIncomplete  Someone else in the room has no ID. That never refuses a check-in, but a reason given for it is kept.
     */
    public function check(Property $property, Collection $stays, ?string $reason, ?int $userId, bool $othersIncomplete = false): void
    {
        $withId = DB::table('guests')
            ->whereIn('id', $stays->pluck('guest_id')->filter())
            ->whereNotNull('id_number')
            ->where('id_number', '!=', '')
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
        $missing = $stays->reject(fn (object $stay): bool => $stay->guest_id !== null && in_array((int) $stay->guest_id, $withId, true));

        $mainGuest = $missing->isNotEmpty();

        if (! $mainGuest) {
            if (! $othersIncomplete || blank($reason)) {
                return;
            }

            $missing = $stays;
        }

        if (blank($reason)) {
            throw ValidationException::withMessages([
                'id_waiver_reason' => 'No ID on file for '.$missing->pluck('guest_name')->implode(', ').'. Record the ID, or give a reason to check in without it.',
            ]);
        }

        $details = ['reason' => $reason, 'note' => $mainGuest ? null : self::OTHERS, 'user_id' => $userId];
        $this->history->recordMany($property, self::ACTION, $missing->mapWithKeys(fn (object $stay): array => [(int) $stay->id => $details])->all());
        $this->audit->recordMany('reservation.id_waived', $missing->map(fn (object $stay): array => ['code' => $stay->code, 'reason' => $reason])->values()->all(), $property);
    }

    /**
     * @return array{reason: string, main_guest: bool, by: ?string, at: string}|null
     */
    public static function latest(int $reservationId): ?array
    {
        $row = DB::table('reservation_changes')
            ->leftJoin('users', 'users.id', '=', 'reservation_changes.user_id')
            ->where('reservation_changes.reservation_id', $reservationId)
            ->where('reservation_changes.action', self::ACTION)
            ->orderByDesc('reservation_changes.id')
            ->first(['reservation_changes.reason', 'reservation_changes.note', 'reservation_changes.created_at', 'users.name']);

        return $row === null ? null : ['reason' => (string) $row->reason, 'main_guest' => $row->note !== self::OTHERS, 'by' => $row->name, 'at' => (string) $row->created_at];
    }
}
