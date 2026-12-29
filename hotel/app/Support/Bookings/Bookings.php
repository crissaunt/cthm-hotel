<?php

namespace App\Support\Bookings;

use App\Models\Property;
use App\Support\GuestIdentity;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Writes a reservation row, its guest and its nightly rates. Shared by a confirmed booking and a waitlist entry.
 *
 * Callers run this inside their own transaction and lock.
 */
class Bookings
{
    /**
     * The guest record a booking belongs to.
     *
     * A returning guest is the same phone and the same name. In strict mode (the front-desk booking) a phone that
     * belongs to other guests is never resolved silently: staff choose one of them, or confirm a new guest.
     *
     * @param  array<string, mixed>  $validated
     */
    public static function guestFor(Property $property, array $validated, bool $strict = false): int
    {
        $vipLevelId = $validated['vip_level_id'] ?? null;
        $guestId = null;

        if ($strict && isset($validated['guest_id'])) {
            $stayed = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->where('guest_id', $validated['guest_id'])
                ->exists();

            if (! $stayed) {
                throw ValidationException::withMessages(['guest_id' => 'Choose a guest who has stayed at this hotel.']);
            }

            $guestId = (int) $validated['guest_id'];
        } else {
            $guestId = GuestIdentity::match($property, $validated['phone'] ?? null, $validated['guest_name']);

            if ($strict && ($validated['new_guest'] ?? false) === true) {
                if ($guestId !== null) {
                    throw ValidationException::withMessages(['guest_id' => 'A guest with this name and phone already exists. Choose them instead.']);
                }
            } elseif ($strict && $guestId === null && GuestIdentity::byPhone($property, $validated['phone'] ?? null) !== []) {
                throw ValidationException::withMessages(['guest_id' => 'This phone number belongs to other guests. Choose one of them, or confirm this is a new guest.']);
            }
        }

        if ($guestId !== null) {
            $guest = DB::table('guests')->where('id', $guestId)->first(['email', 'vip_level_id', 'first_name', 'last_name', 'full_name']);
            // A guest saved under one name field gets the split the desk entered, as long as the name itself is the same.
            $split = isset($validated['last_name']) && $guest->last_name === null
                && GuestIdentity::name($guest->full_name ?: $guest->first_name) === GuestIdentity::name($validated['guest_name']);
            DB::table('guests')->where('id', $guestId)->update(array_filter(array_merge([
                'email' => $guest->email === null && isset($validated['email']) ? mb_strtolower($validated['email']) : null,
                'first_name' => $split ? $validated['first_name'] : null,
                'last_name' => $split ? $validated['last_name'] : null,
                'vip' => $vipLevelId !== null ? true : null,
                'vip_level_id' => $vipLevelId,
                'updated_at' => now(),
            ], self::profileFields($validated)), fn (mixed $value): bool => $value !== null));

            return $guestId;
        }

        $guestId = DB::table('guests')->insertGetId(array_merge([
            'code' => 'pending-'.Str::uuid(),
            'first_name' => $validated['first_name'] ?? $validated['guest_name'],
            'last_name' => $validated['last_name'] ?? null,
            'full_name' => $validated['guest_name'],
            'phone' => $validated['phone'] ?? null,
            'email' => isset($validated['email']) ? mb_strtolower($validated['email']) : null,
            'vip' => $vipLevelId !== null,
            'vip_level_id' => $vipLevelId,
            'created_at' => now(),
            'updated_at' => now(),
        ], self::profileFields($validated)));
        DB::table('guests')->where('id', $guestId)->update(['code' => 'G-'.str_pad((string) $guestId, 5, '0', STR_PAD_LEFT)]);

        return $guestId;
    }

    /**
     * @param  array<string, mixed>  $validated  Booking fields that have passed the booking validation.
     * @param  array{nights: int, before_tax: float, tax: float, tax_percent: float, rate_plan: ?array{id: int}, lines: list<array{date: string, rate: float}>}  $quote
     * @param  array<string, mixed>  $bookingFile  Extra columns for a front-desk booking: review stamps, payment arrangement, idempotency key.
     * @return int The new reservation id.
     */
    public static function create(Property $property, array $validated, string $status, array $quote, int $guestId, array $bookingFile = []): int
    {
        $reservationId = DB::table('reservations')->insertGetId(array_merge([
            'code' => 'pending-'.Str::uuid(),
            'property_id' => $property->getKey(),
            'guest_id' => $guestId,
            'guest_name' => $validated['guest_name'],
            'status' => $status,
            'source' => 'Manual',
            'channel' => $validated['booked_via'] ?? null,
            'rate_plan_id' => $quote['rate_plan']['id'] ?? null,
            'company_id' => $validated['company_id'] ?? null,
            'travel_agent_id' => $validated['travel_agent_id'] ?? null,
            'booking_type' => 'Individual',
            'room_type_id' => (int) $validated['room_type_id'],
            'check_in_date' => $validated['check_in_date'],
            'check_out_date' => $validated['check_out_date'],
            'nights' => $quote['nights'],
            'adults' => $validated['adults'],
            'children' => $validated['children'] ?? 0,
            'market_segment' => $validated['market_segment'] ?? null,
            'purpose' => $validated['purpose'] ?? null,
            'special_requests' => $validated['special_requests'] ?? null,
            'arrival_time' => $validated['arrival_time'] ?? null,
            'departure_time' => $validated['departure_time'] ?? null,
            // The screens show and change these two; they start as the times given at booking.
            'planned_check_in_time' => $validated['arrival_time'] ?? null,
            'planned_check_out_time' => $validated['departure_time'] ?? null,
            'special_needs' => $validated['special_needs'] ?? null,
            'other_services' => $validated['other_services'] ?? null,
            'payment_mode' => $validated['payment_mode'] ?? null,
            'valet_parking' => $validated['valet_parking'] ?? false,
            'early_checkin' => $validated['early_checkin'] ?? false,
            'late_checkout' => $validated['late_checkout'] ?? false,
            'amount_before_tax' => $quote['before_tax'],
            'tax_amount' => $quote['tax'],
            'amount_after_tax' => round($quote['before_tax'] + $quote['tax'], 2),
            'advance_paid' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $bookingFile));
        DB::table('reservations')->where('id', $reservationId)->update([
            'code' => 'RES-'.now()->format('Y').'-'.str_pad((string) $reservationId, 5, '0', STR_PAD_LEFT),
        ]);

        self::writeNightRates($reservationId, $quote);

        return $reservationId;
    }

    /**
     * The customer profile columns a booking may set on its guest. Only the ones given are written.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, mixed>
     */
    private static function profileFields(array $validated): array
    {
        return [
            'title' => $validated['title'] ?? null,
            'address_line' => $validated['address_line'] ?? null,
            'city' => $validated['city'] ?? null,
            'other_contacts' => $validated['other_contacts'] ?? null,
            'customer_type' => $validated['customer_type'] ?? null,
            'company_id' => $validated['company_id'] ?? null,
            'nationality' => $validated['nationality'] ?? null,
        ];
    }

    /**
     * Replaces a reservation's nightly rates with the ones in the quote.
     *
     * @param  array{tax_percent: float, lines: list<array{date: string, rate: float}>}  $quote
     */
    public static function writeNightRates(int $reservationId, array $quote): void
    {
        DB::table('reservation_night_rates')->where('reservation_id', $reservationId)->delete();

        $now = now();

        DB::table('reservation_night_rates')->insert(array_map(fn (array $line, int $index): array => [
            'reservation_id' => $reservationId,
            'idx' => $index,
            'stay_date' => $line['date'],
            'rate' => $line['rate'],
            'gst_rate' => $quote['tax_percent'],
            'created_at' => $now,
            'updated_at' => $now,
        ], $quote['lines'], array_keys($quote['lines'])));
    }
}
