<?php

namespace App\Support\Reservations;

use App\Models\Property;
use Illuminate\Support\Facades\DB;

/**
 * The append-only history of what was changed on a booking, by whom and at whose request. Rows are only ever added.
 * Snapshots hold booking facts only: never identity document numbers, card numbers or payment references.
 */
final class History
{
    /** The booking fields a snapshot may hold. */
    public const SNAPSHOT_FIELDS = [
        'status', 'room_type_id', 'room_id', 'check_in_date', 'check_out_date', 'nights', 'adults', 'children',
        'rate_plan_id', 'amount_before_tax', 'tax_amount', 'amount_after_tax', 'advance_paid', 'payment_arrangement',
        'cancellation_number', 'cancellation_fee', 'cancellation_reason',
    ];

    /**
     * @param  array{requested_by?: ?string, channel?: ?string, reason?: ?string, note?: ?string, related?: array<string, mixed>, user_id?: ?int}  $details
     */
    public function record(Property $property, int $reservationId, string $action, ?object $before, ?object $after, array $details = []): int
    {
        return (int) DB::table('reservation_changes')->insertGetId(self::row($property, $reservationId, $action, $before, $after, $details));
    }

    /**
     * Records the same kind of change on several bookings at once.
     *
     * @param  array<int, array<string, mixed>>  $detailsById  reservation id => details, as record() takes them
     */
    public function recordMany(Property $property, string $action, array $detailsById): void
    {
        $rows = [];

        foreach ($detailsById as $reservationId => $details) {
            $rows[] = self::row($property, $reservationId, $action, null, null, $details);
        }

        DB::table('reservation_changes')->insert($rows);
    }

    /**
     * @param  array<string, mixed>  $details
     * @return array<string, mixed>
     */
    private static function row(Property $property, int $reservationId, string $action, ?object $before, ?object $after, array $details): array
    {
        return [
            'property_id' => $property->getKey(),
            'reservation_id' => $reservationId,
            'action' => $action,
            'before' => $before === null ? null : json_encode(self::snapshot($before)),
            'after' => $after === null ? null : json_encode(self::snapshot($after)),
            'requested_by' => $details['requested_by'] ?? null,
            'channel' => $details['channel'] ?? null,
            'reason' => $details['reason'] ?? null,
            'note' => $details['note'] ?? null,
            'related' => isset($details['related']) ? json_encode($details['related']) : null,
            'user_id' => $details['user_id'] ?? null,
            'created_at' => now(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshot(object $reservation): array
    {
        $values = (array) $reservation;

        return array_intersect_key($values, array_flip(self::SNAPSHOT_FIELDS));
    }
}
