<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bookings that hold a room and are not confirmed yet. Only a confirmed booking can be given a room, checked in or
 * marked a no-show, so the desk confirms the booking first or cancels it.
 */
final class Unconfirmed
{
    public const STATUSES = ['Requested', 'Held', 'Pending Payment'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly History $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Confirms the booking and ends its hold. The booking already counts against availability, so no room is taken here.
     */
    public function confirm(Property $property, int $reservationId, ?User $user): void
    {
        $before = DB::transaction(function () use ($property, $reservationId, $user): object {
            $businessDate = $this->businessDate->lockForPosting($property);
            $reservation = DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservationId)->lockForUpdate()->first();
            abort_if($reservation === null, Response::HTTP_NOT_FOUND);

            if (! in_array($reservation->status, self::STATUSES, true)) {
                throw ValidationException::withMessages(['status' => "A booking that is {$reservation->status} cannot be confirmed."]);
            }

            if (substr((string) $reservation->check_out_date, 0, 10) <= $businessDate->toDateString()) {
                throw ValidationException::withMessages(['check_out_date' => 'The dates of this stay have passed. Change the dates or cancel the booking.']);
            }

            DB::table('reservations')->where('id', $reservationId)->update(['status' => 'Confirmed', 'hold_expires_on' => null, 'updated_at' => now()]);

            $this->history->record($property, $reservationId, 'confirmed', $reservation, DB::table('reservations')->where('id', $reservationId)->first(), [
                'user_id' => $user?->getKey(),
            ]);

            return $reservation;
        });

        $this->audit->record('reservation.confirmed', null, ['code' => $before->code, 'from' => $before->status], $property, $user);
    }
}
