<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\Bookings\Bookings;
use App\Support\BusinessDate;
use App\Support\GuestIdentity;
use App\Support\Pricing\RateEngine;
use App\Support\RoomAvailability;
use App\Support\StayGuests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Waitlist for stays that could not be booked. A waitlist entry is a reservation with status Waitlist.
 * It holds no room, so it never counts against availability. Staff book it once a room is free.
 */
class WaitlistController extends Controller
{
    private const BOOKED_VIA = ['Direct', 'Phone', 'Walk-in', 'OTA', 'Website', 'Agent'];

    private const MARKET_SEGMENTS = ['Corporate', 'Leisure', 'Group', 'MICE', 'Government', 'Wedding', 'Long Stay', 'Airline Crew', 'Complimentary', 'House Use'];

    private const PURPOSES = ['Leisure', 'Business', 'Event / Wedding', 'Medical', 'Pilgrimage', 'Crew', 'Other'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly RoomAvailability $availability,
        private readonly RateEngine $rates,
        private readonly StayGuests $guests,
    ) {}

    /**
     * Waitlist entries, oldest stay first. Each one says whether its room type has a room free right now.
     */
    public function index(Property $property): JsonResponse
    {
        $entries = DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('guests', 'guests.id', '=', 'reservations.guest_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.status', 'Waitlist')
            ->orderBy('reservations.check_in_date')
            ->orderBy('reservations.created_at')
            ->get([
                'reservations.id',
                'reservations.code',
                'reservations.guest_name',
                'guests.phone',
                'guests.email',
                'reservations.room_type_id',
                'room_types.room_type_name',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.nights',
                'reservations.adults',
                'reservations.children',
                'reservations.amount_after_tax',
                'reservations.created_at',
            ]);

        return response()->json(['data' => $entries->map(fn (object $entry): array => [
            'id' => (int) $entry->id,
            'code' => (string) $entry->code,
            'guest_name' => (string) $entry->guest_name,
            'phone' => $entry->phone,
            'email' => $entry->email,
            'room_type_id' => (int) $entry->room_type_id,
            'room_type' => (string) $entry->room_type_name,
            'check_in_date' => (string) $entry->check_in_date,
            'check_out_date' => (string) $entry->check_out_date,
            'nights' => (int) $entry->nights,
            'adults' => (int) $entry->adults,
            'children' => (int) $entry->children,
            'estimated_total' => (float) $entry->amount_after_tax,
            'rooms_free_now' => $this->availability->freeRooms(
                $property,
                (int) $entry->room_type_id,
                (string) $entry->check_in_date,
                (string) $entry->check_out_date,
            ),
            'created_at' => (string) $entry->created_at,
        ])->values()->all()]);
    }

    /**
     * Adds a stay to the waitlist. It is priced now as an estimate and re-priced when it is booked.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $request->merge(GuestIdentity::nameFields($request));

        $validated = $request->validate([
            'guest_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            // Empty for a guest with only one name.
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['required_without:email', 'nullable', 'string', 'max:50'],
            'email' => ['required_without:phone', 'nullable', 'email', 'max:255'],
            'room_type_id' => ['required', 'integer'],
            'check_in_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$this->businessDate->current($property)->toDateString()],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'rate_plan_id' => ['nullable', 'integer'],
            'booked_via' => ['nullable', 'string', Rule::in(self::BOOKED_VIA)],
            'market_segment' => ['nullable', 'string', Rule::in(self::MARKET_SEGMENTS)],
            'purpose' => ['nullable', 'string', Rule::in(self::PURPOSES)],
            'special_requests' => ['nullable', 'string', 'max:2000'],
            'arrival_time' => ['nullable', 'date_format:H:i'],
            'departure_time' => ['nullable', 'date_format:H:i'],
            ...StayGuests::bookingRules(),
        ], [
            'occupants.*.full_name.required' => 'Enter a name for every guest you added.',
        ], ['occupants.*.age' => 'age']);

        $reservationId = DB::transaction(function () use ($validated, $property): int {
            $this->businessDate->lockForClose($property);

            $roomType = DB::table('room_types')
                ->where('property_id', $property->getKey())
                ->where('id', $validated['room_type_id'])
                ->first(['id', 'adults_capacity', 'children_capacity']);

            if ($roomType === null) {
                throw ValidationException::withMessages(['room_type_id' => 'Choose a room type of this hotel.']);
            }

            $this->assertFitsParty($roomType, $validated);

            $quote = $this->rates->quote(
                $property,
                (int) $roomType->id,
                $validated['check_in_date'],
                $validated['check_out_date'],
                (int) $validated['adults'],
                (int) ($validated['children'] ?? 0),
                isset($validated['rate_plan_id']) ? (int) $validated['rate_plan_id'] : null,
            );

            $reservationId = Bookings::create($property, $validated, 'Waitlist', $quote, Bookings::guestFor($property, $validated));
            $this->guests->saveBooked($reservationId, $validated);

            return $reservationId;
        });

        $this->audit->record('waitlist.added', null, [
            'code' => DB::table('reservations')->where('id', $reservationId)->value('code'),
            'check_in' => $validated['check_in_date'],
            'check_out' => $validated['check_out_date'],
        ], $property);

        return response()->json(['data' => ['id' => $reservationId]], Response::HTTP_CREATED);
    }

    /**
     * Turns a waitlist entry into a confirmed booking if its room type still has a room free.
     * The price is taken again, so it matches today's rates.
     */
    public function book(Property $property, int $reservation): JsonResponse
    {
        $booked = DB::transaction(function () use ($property, $reservation): object {
            $this->businessDate->lockForClose($property);

            $entry = $this->waitlistEntry($property, $reservation);

            $roomType = DB::table('room_types')->where('id', $entry->room_type_id)->first(['id', 'adults_capacity', 'children_capacity']);
            abort_if($roomType === null, Response::HTTP_UNPROCESSABLE_ENTITY);

            if ($this->availability->freeRooms($property, (int) $entry->room_type_id, (string) $entry->check_in_date, (string) $entry->check_out_date) < 1) {
                throw ValidationException::withMessages(['room_type_id' => 'Still fully booked for these dates. Keep the guest on the waitlist.']);
            }

            $quote = $this->rates->quote(
                $property,
                (int) $entry->room_type_id,
                (string) $entry->check_in_date,
                (string) $entry->check_out_date,
                (int) $entry->adults,
                (int) $entry->children,
                $entry->rate_plan_id !== null ? (int) $entry->rate_plan_id : null,
            );

            DB::table('reservations')->where('id', $entry->id)->update([
                'status' => 'Confirmed',
                'rate_plan_id' => $quote['rate_plan']['id'] ?? null,
                'nights' => $quote['nights'],
                'amount_before_tax' => $quote['before_tax'],
                'tax_amount' => $quote['tax'],
                'amount_after_tax' => round($quote['before_tax'] + $quote['tax'], 2),
                'updated_at' => now(),
            ]);
            Bookings::writeNightRates((int) $entry->id, $quote);

            return $entry;
        });

        $this->audit->record('waitlist.booked', null, ['code' => $booked->code], $property);

        return response()->json(['data' => ['id' => (int) $booked->id, 'status' => 'Confirmed']]);
    }

    /**
     * Removes a stay from the waitlist. Only waitlist entries can be cancelled here.
     */
    public function cancel(Property $property, int $reservation): JsonResponse
    {
        $cancelled = DB::transaction(function () use ($property, $reservation): object {
            $this->businessDate->lockForClose($property);

            $entry = $this->waitlistEntry($property, $reservation);
            DB::table('reservations')->where('id', $entry->id)->update(['status' => 'Cancelled', 'updated_at' => now()]);

            return $entry;
        });

        $this->audit->record('waitlist.cancelled', null, ['code' => $cancelled->code], $property);

        return response()->json(['data' => ['id' => (int) $cancelled->id, 'status' => 'Cancelled']]);
    }

    /**
     * Finds a waitlist entry of this property. Anything else is a 404 for this hotel.
     */
    private function waitlistEntry(Property $property, int $reservation): object
    {
        $entry = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_type_id', 'check_in_date', 'check_out_date', 'adults', 'children', 'rate_plan_id']);

        abort_if($entry === null, Response::HTTP_NOT_FOUND);

        if ($entry->status !== 'Waitlist') {
            throw ValidationException::withMessages(['status' => 'Only waitlist entries can be changed here.']);
        }

        return $entry;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertFitsParty(object $roomType, array $validated): void
    {
        if ($roomType->adults_capacity !== null && $validated['adults'] > $roomType->adults_capacity) {
            throw ValidationException::withMessages(['adults' => "This room holds up to {$roomType->adults_capacity} adults."]);
        }

        if ($roomType->children_capacity !== null && ($validated['children'] ?? 0) > $roomType->children_capacity) {
            throw ValidationException::withMessages(['children' => "This room holds up to {$roomType->children_capacity} children."]);
        }
    }
}
