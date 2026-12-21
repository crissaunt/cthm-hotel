<?php

namespace App\Support\Folio;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Whether what a guest buys can go on the room's bill. The choice is made for the whole stay at check-in.
 *
 * Only guest spending is stopped. Room nights, fees, damage and other charges the hotel itself makes always post.
 */
final class RoomCharges
{
    public const GUEST_SPENDING = ['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi'];

    /**
     * @param  object  $folio  A folios row: id and reservation_id.
     * @param  ?string  $key  The request key. A retry of a charge that already posted is let through to return that charge.
     */
    public static function assertAllowed(object $folio, string $chargeType, ?string $key = null): void
    {
        if ($folio->reservation_id === null || ! in_array($chargeType, self::GUEST_SPENDING, true)) {
            return;
        }

        if ((bool) DB::table('reservations')->where('id', $folio->reservation_id)->value('room_charges_allowed')) {
            return;
        }

        if ($key !== null && DB::table('folio_charges')->where('folio_id', $folio->id)->where('idempotency_key', $key)->exists()) {
            return;
        }

        throw ValidationException::withMessages([
            'charge_type' => 'Charges to this room are turned off, so this cannot go on the bill. Take payment now, or turn room charges on in the booking.',
        ]);
    }
}
