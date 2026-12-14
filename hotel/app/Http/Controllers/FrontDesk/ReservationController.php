<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\GuestIdentity;
use App\Support\Housekeeping;
use App\Support\RoomOccupancy;
use App\Support\RoomReadiness;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Front desk reads for one property: the reservation list and the in-house view.
 *
 * Reads use the query builder because there is no Reservation model yet.
 */
class ReservationController extends Controller
{
    /** Statuses of guests who are due to arrive and have not checked in. */
    private const ARRIVING = ['Confirmed', 'Pending Payment', 'Held', 'Requested'];

    /** Allowed values, as documented on the reservations table columns. */
    private const BOOKED_VIA = ['Direct', 'Phone', 'Walk-in', 'OTA', 'Website', 'Agent'];

    private const MARKET_SEGMENTS = ['Corporate', 'Leisure', 'Group', 'MICE', 'Government', 'Wedding', 'Long Stay', 'Airline Crew', 'Complimentary', 'House Use'];

    private const PURPOSES = ['Leisure', 'Business', 'Event / Wedding', 'Medical', 'Pilgrimage', 'Crew', 'Other'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Room types a booking can be made for, with the price the server will charge.
     */
    public function roomTypes(Property $property): JsonResponse
    {
        $roomTypes = DB::table('room_types')
            ->where('property_id', $property->getKey())
            ->orderBy('room_type_name')
            ->get(['id', 'room_type_name', 'base_price', 'tax_percent', 'adults_capacity', 'children_capacity']);

        return response()->json(['data' => $roomTypes->map(fn (object $roomType): array => [
            'id' => (int) $roomType->id,
            'name' => (string) $roomType->room_type_name,
            'base_price' => (float) $roomType->base_price,
            'tax_percent' => (float) ($roomType->tax_percent ?? 0),
            'adults_capacity' => $roomType->adults_capacity !== null ? (int) $roomType->adults_capacity : null,
            'children_capacity' => $roomType->children_capacity !== null ? (int) $roomType->children_capacity : null,
        ])->values()->all()]);
    }

    /**
     * Companies and travel agents that a booking can be billed to or sold through. Both lists are shared by all hotels.
     */
    public function bookingOptions(Property $property): JsonResponse
    {
        $companies = DB::table('corporate_accounts')
            ->where('disabled', false)
            ->orderBy('company_name')
            ->get(['id', 'company_name']);

        $travelAgents = DB::table('travel_agents')
            ->where('disabled', false)
            ->orderBy('agent_name')
            ->get(['id', 'agent_name']);

        return response()->json(['data' => [
            'companies' => $companies->map(fn (object $company): array => [
                'id' => (int) $company->id,
                'name' => (string) $company->company_name,
            ])->values()->all(),
            'travel_agents' => $travelAgents->map(fn (object $agent): array => [
                'id' => (int) $agent->id,
                'name' => (string) $agent->agent_name,
            ])->values()->all(),
        ]]);
    }

    /**
     * Books one room type for a stay. Price is calculated here from the room type, never from the request.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'guest_name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'room_type_id' => ['required', 'integer'],
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'vip_level_id' => ['nullable', 'integer', Rule::exists('vip_levels', 'id')
                ->where('property_id', $property->getKey())
                ->where('disabled', false)],
            'company_id' => ['nullable', 'integer', Rule::exists('corporate_accounts', 'id')->where('disabled', false)],
            'travel_agent_id' => ['nullable', 'integer', Rule::exists('travel_agents', 'id')->where('disabled', false)],
            'booked_via' => ['nullable', 'string', Rule::in(self::BOOKED_VIA)],
            'market_segment' => ['nullable', 'string', Rule::in(self::MARKET_SEGMENTS)],
            'purpose' => ['nullable', 'string', Rule::in(self::PURPOSES)],
            'special_requests' => ['nullable', 'string', 'max:2000'],
            'valet_parking' => ['sometimes', 'boolean'],
            'early_checkin' => ['sometimes', 'boolean'],
            'late_checkout' => ['sometimes', 'boolean'],
        ]);

        $reservation = DB::transaction(function () use ($validated, $property): object {
            // Serialises bookings for this property so two requests cannot both take the last room.
            Property::query()->whereKey($property->getKey())->lockForUpdate()->first();

            $roomType = DB::table('room_types')
                ->where('property_id', $property->getKey())
                ->where('id', $validated['room_type_id'])
                ->first(['id', 'room_type_name', 'base_price', 'tax_percent', 'adults_capacity', 'children_capacity']);

            if ($roomType === null) {
                throw ValidationException::withMessages(['room_type_id' => 'Choose a room type of this hotel.']);
            }

            if ($roomType->adults_capacity !== null && $validated['adults'] > $roomType->adults_capacity) {
                throw ValidationException::withMessages(['adults' => "This room holds up to {$roomType->adults_capacity} adults."]);
            }

            if ($roomType->children_capacity !== null && ($validated['children'] ?? 0) > $roomType->children_capacity) {
                throw ValidationException::withMessages(['children' => "This room holds up to {$roomType->children_capacity} children."]);
            }

            if (! $this->hasAvailability($property, (int) $roomType->id, $validated['check_in_date'], $validated['check_out_date'])) {
                throw ValidationException::withMessages(['room_type_id' => 'No rooms of this type are free on those dates.']);
            }

            $nights = Carbon::parse($validated['check_in_date'])->diffInDays(Carbon::parse($validated['check_out_date']));
            $beforeTax = round((float) $roomType->base_price * $nights, 2);
            $tax = round($beforeTax * ((float) ($roomType->tax_percent ?? 0)) / 100, 2);

            // Codes come from the row id, so they are unique without reading a counter.
            $vipLevelId = $validated['vip_level_id'] ?? null;

            // A returning guest (same phone and same name) keeps one guest record. A different name on
            // the same phone is a different person, so it gets a record of its own.
            $guestId = GuestIdentity::match($property, $validated['phone'] ?? null, $validated['guest_name']);

            if ($guestId !== null) {
                $guest = DB::table('guests')->where('id', $guestId)->first(['email', 'vip_level_id']);
                DB::table('guests')->where('id', $guestId)->update(array_filter([
                    'email' => $guest->email === null && isset($validated['email']) ? mb_strtolower($validated['email']) : null,
                    'vip' => $vipLevelId !== null ? true : null,
                    'vip_level_id' => $vipLevelId,
                    'updated_at' => now(),
                ], fn (mixed $value): bool => $value !== null));
            } else {
                $guestId = DB::table('guests')->insertGetId([
                    'code' => 'pending-'.Str::uuid(),
                    'first_name' => $validated['guest_name'],
                    'full_name' => $validated['guest_name'],
                    'phone' => $validated['phone'] ?? null,
                    'email' => isset($validated['email']) ? mb_strtolower($validated['email']) : null,
                    'vip' => $vipLevelId !== null,
                    'vip_level_id' => $vipLevelId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('guests')->where('id', $guestId)->update(['code' => 'G-'.str_pad((string) $guestId, 5, '0', STR_PAD_LEFT)]);
            }

            $reservationId = DB::table('reservations')->insertGetId([
                'code' => 'pending-'.Str::uuid(),
                'property_id' => $property->getKey(),
                'guest_id' => $guestId,
                'guest_name' => $validated['guest_name'],
                'status' => 'Confirmed',
                'source' => 'Manual',
                'channel' => $validated['booked_via'] ?? null,
                'company_id' => $validated['company_id'] ?? null,
                'travel_agent_id' => $validated['travel_agent_id'] ?? null,
                'booking_type' => 'Individual',
                'room_type_id' => $roomType->id,
                'check_in_date' => $validated['check_in_date'],
                'check_out_date' => $validated['check_out_date'],
                'nights' => $nights,
                'adults' => $validated['adults'],
                'children' => $validated['children'] ?? 0,
                'market_segment' => $validated['market_segment'] ?? null,
                'purpose' => $validated['purpose'] ?? null,
                'special_requests' => $validated['special_requests'] ?? null,
                'valet_parking' => $validated['valet_parking'] ?? false,
                'early_checkin' => $validated['early_checkin'] ?? false,
                'late_checkout' => $validated['late_checkout'] ?? false,
                'amount_before_tax' => $beforeTax,
                'tax_amount' => $tax,
                'amount_after_tax' => round($beforeTax + $tax, 2),
                'advance_paid' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('reservations')->where('id', $reservationId)->update([
                'code' => 'RES-'.now()->format('Y').'-'.str_pad((string) $reservationId, 5, '0', STR_PAD_LEFT),
            ]);

            return DB::table('reservations')
                ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
                ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
                ->where('reservations.id', $reservationId)
                ->select($this->columns())
                ->firstOrFail();
        });

        $this->audit->record('reservation.created', null, [
            'code' => $reservation->code,
            'room_type' => $reservation->room_type_name,
            'check_in' => $reservation->check_in_date,
            'check_out' => $reservation->check_out_date,
            'total' => (float) $reservation->amount_after_tax,
        ], $property);

        return response()->json(['data' => $this->row($reservation)], Response::HTTP_CREATED);
    }

    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:140'],
            'check_in_from' => ['nullable', 'date_format:Y-m-d'],
            'check_in_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:check_in_from'],
        ]);

        $query = $this->reservations($property);

        if (filled($validated['search'] ?? null)) {
            $term = '%'.mb_strtolower(trim($validated['search'])).'%';

            $query->where(function (Builder $match) use ($term): void {
                $match->whereRaw('lower(reservations.code) like ?', [$term])
                    ->orWhereRaw('lower(reservations.guest_name) like ?', [$term])
                    ->orWhereRaw('lower(room_types.room_type_name) like ?', [$term])
                    ->orWhereRaw('lower(rooms.room_number) like ?', [$term]);
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('reservations.status', $validated['status']);
        }

        if (filled($validated['check_in_from'] ?? null)) {
            $query->where('reservations.check_in_date', '>=', $validated['check_in_from']);
        }

        if (filled($validated['check_in_to'] ?? null)) {
            $query->where('reservations.check_in_date', '<=', $validated['check_in_to']);
        }

        return response()->json(['data' => $this->rows($query->orderBy('reservations.check_in_date')->orderBy('reservations.id'))]);
    }

    /**
     * Guests due in, in house and due out for one day, or for a range of days when "until" is set.
     */
    public function inHouse(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:date'],
        ]);

        $businessDate = $this->businessDate->current($property)->toDateString();
        $start = $validated['date'] ?? $businessDate;
        $end = filled($validated['until'] ?? null) ? $validated['until'] : $start;

        // A view that covers the business date also carries what is overdue: bookings that should have
        // arrived before it and were not checked in, and guests who should have left and are still here
        // (listed with the departures, like a guest due out today).
        $includesToday = $start <= $businessDate && $businessDate <= $end;

        $arrivals = $this->reservations($property)
            ->whereIn('reservations.status', self::ARRIVING)
            ->where(fn (Builder $due) => $due
                ->whereBetween('reservations.check_in_date', [$start, $end])
                ->when($includesToday, fn (Builder $late) => $late->orWhere('reservations.check_in_date', '<', $start)));

        $inHouse = $this->reservations($property)
            ->where('reservations.status', 'Checked In')
            ->where('reservations.check_in_date', '<=', $end)
            ->where('reservations.check_out_date', '>', $start);

        $departures = $this->reservations($property)
            ->where(fn (Builder $due) => $due
                ->where(fn (Builder $leaving) => $leaving
                    ->whereIn('reservations.status', ['Checked In', 'Checked Out'])
                    ->whereBetween('reservations.check_out_date', [$start, $end]))
                ->when($includesToday, fn (Builder $late) => $late->orWhere(fn (Builder $overstay) => $overstay
                    ->where('reservations.status', 'Checked In')
                    ->where('reservations.check_out_date', '<', $start))));

        return response()->json(['data' => [
            'date' => $start,
            'until' => $end === $start ? null : $end,
            'currency' => $property->currency,
            'arrivals' => $this->rows($arrivals->orderBy('reservations.check_in_date')->orderBy('reservations.id')),
            'in_house' => $this->rows($inHouse->orderBy('reservations.check_out_date')->orderBy('reservations.id')),
            'departures' => $this->rows($departures->orderBy('reservations.check_out_date')->orderBy('reservations.id')),
        ]]);
    }

    private function reservations(Property $property): Builder
    {
        return DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.property_id', $property->getKey())
            ->select($this->columns());
    }

    /**
     * Whether at least one room of this type is not out of order and not taken by an overlapping stay.
     */
    private function hasAvailability(Property $property, int $roomTypeId, string $checkIn, string $checkOut): bool
    {
        $rooms = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $roomTypeId)
            ->where(fn (Builder $usable) => $usable->whereNull('housekeeping_status')->orWhere('housekeeping_status', '!=', 'Out of Order'))
            ->count();

        $taken = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('room_type_id', $roomTypeId)
            ->whereNotIn('status', ['Cancelled', 'Checked Out', 'No Show'])
            ->where('check_in_date', '<', $checkOut)
            ->where('check_out_date', '>', $checkIn)
            ->count();

        return $rooms - $taken > 0;
    }

    /**
     * @return list<string>
     */
    private function columns(): array
    {
        return [
            'reservations.id',
            'reservations.code',
            'reservations.guest_name',
            'reservations.status',
            'reservations.source',
            'reservations.booking_type',
            'reservations.check_in_date',
            'reservations.check_out_date',
            'reservations.adults',
            'reservations.amount_after_tax',
            'reservations.advance_paid',
            'reservations.planned_check_in_time',
            'reservations.planned_check_out_time',
            'room_types.room_type_name',
            'rooms.room_number',
        ];
    }

    /**
     * Places confirmed reservations in rooms. Each room must match the booked type and be free for the whole stay.
     * All assignments succeed together or none are saved.
     */
    public function assignRooms(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'assignments' => ['required', 'array', 'min:1', 'max:100'],
            'assignments.*.reservation_id' => ['required', 'integer'],
            'assignments.*.room_id' => ['required', 'integer'],
        ]);

        $assigned = DB::transaction(function () use ($validated, $property, $request): int {
            // Serialises room changes for this property, as bookings do.
            Property::query()->whereKey($property->getKey())->lockForUpdate()->first();

            $businessDate = $this->businessDate->current($property)->toDateString();

            foreach ($validated['assignments'] as $index => $assignment) {
                $field = "assignments.{$index}";

                $reservation = DB::table('reservations')
                    ->where('property_id', $property->getKey())
                    ->where('id', $assignment['reservation_id'])
                    ->first(['id', 'status', 'room_type_id', 'check_in_date', 'check_out_date']);

                if ($reservation === null) {
                    throw ValidationException::withMessages(["{$field}.reservation_id" => 'This reservation is not in this hotel.']);
                }

                if ($reservation->status !== 'Confirmed') {
                    throw ValidationException::withMessages(["{$field}.reservation_id" => 'Only confirmed reservations can be given a room here.']);
                }

                $room = DB::table('rooms')
                    ->where('property_id', $property->getKey())
                    ->where('id', $assignment['room_id'])
                    ->first(['id', 'room_type_id', 'housekeeping_status']);

                if ($room === null) {
                    throw ValidationException::withMessages(["{$field}.room_id" => 'This room is not in this hotel.']);
                }

                if ((int) $room->room_type_id !== (int) $reservation->room_type_id) {
                    throw ValidationException::withMessages(["{$field}.room_id" => 'That room is not of the type booked.']);
                }

                if ($room->housekeeping_status === 'Out of Order') {
                    throw ValidationException::withMessages(["{$field}.room_id" => 'That room is out of order.']);
                }

                if (! RoomOccupancy::isFree((int) $room->id, $reservation->check_in_date, $reservation->check_out_date, (int) $reservation->id, $businessDate)) {
                    throw ValidationException::withMessages(["{$field}.room_id" => 'That room is taken on those dates, or its guest has not checked out yet.']);
                }

                DB::table('reservations')->where('id', $reservation->id)->update([
                    'room_id' => $room->id,
                    'room_assigned_by_id' => $request->user()?->getKey(),
                    'room_assigned_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            return count($validated['assignments']);
        });

        $this->audit->record('reservation.rooms_assigned', null, ['count' => $assigned], $property);

        return response()->json(['data' => ['assigned' => $assigned]]);
    }

    /**
     * Saves the planned arrival and departure times of one reservation. Empty values clear them.
     */
    public function updateTimes(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'planned_check_in_time' => ['nullable', 'date_format:H:i'],
            'planned_check_out_time' => ['nullable', 'date_format:H:i'],
        ]);

        $exists = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->exists();

        abort_unless($exists, Response::HTTP_NOT_FOUND);

        DB::table('reservations')->where('id', $reservation)->update([
            'planned_check_in_time' => $validated['planned_check_in_time'] ?? null,
            'planned_check_out_time' => $validated['planned_check_out_time'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json(['data' => [
            'planned_check_in' => $validated['planned_check_in_time'] ?? null,
            'planned_check_out' => $validated['planned_check_out_time'] ?? null,
        ]]);
    }

    /**
     * Checks a confirmed guest in. The stay needs a room, and its arrival date must not be after the business date.
     */
    public function checkIn(Request $request, Property $property, int $reservation): JsonResponse
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_id', 'check_in_date']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        if ($record->status !== 'Confirmed') {
            throw ValidationException::withMessages(['status' => 'Only confirmed reservations can check in.']);
        }

        if ($record->room_id === null) {
            throw ValidationException::withMessages(['room_id' => 'Assign a room before check-in.']);
        }

        $room = DB::table('rooms')->where('id', $record->room_id)->first(['room_number', 'housekeeping_status']);

        if ($room !== null && RoomReadiness::blocksCheckIn($room->housekeeping_status)) {
            throw ValidationException::withMessages([
                'room_id' => "Room {$room->room_number} is {$room->housekeeping_status}. Mark it clean on Room Status or move the guest before check-in.",
            ]);
        }

        $businessDate = $this->businessDate->current($property)->toDateString();

        if ($record->check_in_date > $businessDate) {
            throw ValidationException::withMessages(['check_in_date' => "This stay arrives on {$record->check_in_date}, after the business date."]);
        }

        if (RoomOccupancy::occupiedRooms([$record->room_id], [$record->id])->isNotEmpty()) {
            throw ValidationException::withMessages([
                'room_id' => "Room {$room?->room_number} still has a guest checked in. Check that guest out or move this guest to another room first.",
            ]);
        }

        DB::table('reservations')->where('id', $record->id)->update([
            'status' => 'Checked In',
            'actual_check_in' => now(),
            'checked_in_at' => now(),
            'checked_in_by_id' => $request->user()?->getKey(),
            'updated_at' => now(),
        ]);

        DB::table('rooms')->where('id', $record->room_id)->update(['occupancy_status' => 'Occupied', 'updated_at' => now()]);

        $this->audit->record('reservation.checked_in', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'status' => 'Checked In']]);
    }

    /**
     * One reservation with its guest, room, billing and security deposit.
     */
    public function show(Property $property, int $reservation): JsonResponse
    {
        $record = DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->leftJoin('guests', 'guests.id', '=', 'reservations.guest_id')
            ->leftJoin('vip_levels', 'vip_levels.id', '=', 'guests.vip_level_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.id', $reservation)
            ->first([
                'reservations.id', 'reservations.code', 'reservations.guest_name', 'reservations.status', 'reservations.source',
                'reservations.channel', 'reservations.booking_type', 'reservations.check_in_date', 'reservations.check_out_date',
                'reservations.nights', 'reservations.adults', 'reservations.children', 'reservations.amount_before_tax',
                'reservations.tax_amount', 'reservations.amount_after_tax', 'reservations.special_requests',
                'reservations.planned_check_in_time', 'reservations.planned_check_out_time', 'reservations.guest_id',
                'room_types.room_type_name', 'rooms.room_number', 'guests.phone', 'guests.email', 'vip_levels.name as vip_level',
                'guests.id_number', 'guests.nationality', 'guests.id_type',
                'reservations.room_charges_allowed', 'rooms.housekeeping_status',
            ]);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        $instructions = DB::table('stay_instructions')
            ->where('reservation_id', $record->id)
            ->orderBy('id')
            ->get(['id', 'department', 'instruction', 'status']);

        $stays = $record->guest_id === null ? 1 : DB::table('reservations')
            ->where('guest_id', $record->guest_id)
            ->where('status', '!=', 'Cancelled')
            ->count();

        $folio = DB::table('folios')->where('reservation_id', $record->id)->first(['id', 'code', 'grand_total', 'payments_total', 'balance']);

        $deposits = $folio === null ? collect() : DB::table('folio_payments')
            ->where('folio_id', $folio->id)
            ->where('payment_kind', 'Security Deposit')
            ->orderBy('posting_date')
            ->get(['posting_date', 'mode', 'amount', 'reference']);

        $nights = max((int) $record->nights, 1);

        return response()->json(['data' => [
            'id' => (int) $record->id,
            'ref' => (string) $record->code,
            'status' => (string) $record->status,
            'source' => (string) ($record->source ?? 'Manual'),
            'channel' => $record->channel,
            'booking_type' => (string) ($record->booking_type ?? 'Individual'),
            'guest' => [
                'name' => (string) $record->guest_name,
                'phone' => $record->phone,
                'email' => $record->email,
                'vip_level' => $record->vip_level,
                'stays' => $stays,
            ],
            'room' => [
                'type' => (string) $record->room_type_name,
                'number' => $record->room_number,
                'housekeeping' => $record->housekeeping_status,
            ],
            'stay' => [
                'arrival' => (string) $record->check_in_date,
                'departure' => (string) $record->check_out_date,
                'nights' => (int) $record->nights,
                'adults' => (int) $record->adults,
                'children' => (int) ($record->children ?? 0),
                'rate_per_night' => round((float) $record->amount_before_tax / $nights, 2),
                'planned_check_in' => $record->planned_check_in_time ? substr((string) $record->planned_check_in_time, 0, 5) : null,
                'planned_check_out' => $record->planned_check_out_time ? substr((string) $record->planned_check_out_time, 0, 5) : null,
            ],
            'special_requests' => $record->special_requests,
            'id_on_file' => filled($record->id_number),
            'identity' => [
                'nationality' => $record->nationality,
                'id_type' => $record->id_type,
                'id_number' => $record->id_number,
            ],
            'occupants' => DB::table('stay_occupants')
                ->where('reservation_id', $record->id)
                ->orderBy('idx')
                ->get(['full_name', 'age', 'gender', 'nationality', 'id_type', 'id_number'])
                ->map(fn (object $occupant): array => [
                    'full_name' => (string) $occupant->full_name,
                    'age' => $occupant->age !== null ? (int) $occupant->age : null,
                    'gender' => $occupant->gender,
                    'nationality' => $occupant->nationality,
                    'id_type' => $occupant->id_type,
                    'id_number' => $occupant->id_number,
                ])
                ->values()
                ->all(),
            'room_charges_allowed' => (bool) $record->room_charges_allowed,
            'required_deposit' => round((float) $property->security_deposit_amount, 2),
            'instructions' => $instructions->map(fn (object $instruction): array => [
                'id' => (int) $instruction->id,
                'department' => (string) $instruction->department,
                'instruction' => (string) $instruction->instruction,
                'done' => $instruction->status === 'Done',
            ])->values()->all(),
            'folio' => $folio === null ? null : [
                'id' => (int) $folio->id,
                'number' => (string) $folio->code,
                'total' => round((float) ($folio->grand_total ?? 0), 2),
                'paid' => round((float) ($folio->payments_total ?? 0), 2),
                'balance' => round((float) ($folio->balance ?? 0), 2),
            ],
            'security_deposit' => [
                'held' => round((float) $deposits->sum('amount'), 2),
                'payments' => $deposits->map(fn (object $deposit): array => [
                    'date' => (string) $deposit->posting_date,
                    'mode' => (string) $deposit->mode,
                    'amount' => round((float) $deposit->amount, 2),
                ])->values()->all(),
            ],
        ]]);
    }

    /**
     * Saves the special requests written for a stay.
     */
    public function updateSpecialRequests(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'special_requests' => ['nullable', 'string', 'max:2000'],
        ]);

        $updated = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->update([
                'special_requests' => filled($validated['special_requests'] ?? null) ? trim($validated['special_requests']) : null,
                'updated_at' => now(),
            ]);

        abort_if($updated === 0, Response::HTTP_NOT_FOUND);

        return response()->json(['data' => ['special_requests' => $validated['special_requests'] ?? null]]);
    }

    /**
     * Adds an instruction for one department to a stay.
     */
    public function addInstruction(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'department' => ['required', 'string', 'in:Front Desk,Housekeeping,F&B,Concierge,Transport,Maintenance,Security'],
            'instruction' => ['required', 'string', 'max:500'],
        ]);

        $this->findReservation($property, $reservation);

        $id = DB::table('stay_instructions')->insertGetId([
            'reservation_id' => $reservation,
            'department' => $validated['department'],
            'instruction' => trim($validated['instruction']),
            'status' => 'Open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => ['id' => (int) $id]], Response::HTTP_CREATED);
    }

    /**
     * Marks an instruction done, or open again.
     */
    public function setInstructionDone(Request $request, Property $property, int $reservation, int $instruction): JsonResponse
    {
        $validated = $request->validate(['done' => ['required', 'boolean']]);

        $this->findReservation($property, $reservation);

        $updated = DB::table('stay_instructions')
            ->where('reservation_id', $reservation)
            ->where('id', $instruction)
            ->update([
                'status' => $validated['done'] ? 'Done' : 'Open',
                'done_by_id' => $validated['done'] ? $request->user()?->getKey() : null,
                'done_on' => $validated['done'] ? now() : null,
                'updated_at' => now(),
            ]);

        abort_if($updated === 0, Response::HTTP_NOT_FOUND);

        return response()->json(['data' => ['done' => (bool) $validated['done']]]);
    }

    /**
     * Checks an in-house guest out. The folio must be settled; a held security deposit is shown, not blocked.
     */
    public function checkOut(Request $request, Property $property, int $reservation): JsonResponse
    {
        $record = $this->findReservation($property, $reservation);

        if ($record->status !== 'Checked In') {
            throw ValidationException::withMessages(['status' => 'Only guests who are checked in can check out.']);
        }

        $balance = (float) DB::table('folios')->where('reservation_id', $reservation)->value('balance');

        if ($balance > 0) {
            throw ValidationException::withMessages(['balance' => 'Settle the folio balance before check-out.']);
        }

        DB::table('reservations')->where('id', $reservation)->update([
            'status' => 'Checked Out',
            'actual_check_out' => now(),
            'check_out_business_date' => $this->businessDate->current($property)->toDateString(),
            'updated_at' => now(),
        ]);

        // A settled folio is closed with the stay. One that still owes the guest money stays open until it is refunded.
        DB::table('folios')
            ->where('reservation_id', $reservation)
            ->where('status', 'Open')
            ->where(fn (Builder $settled) => $settled->whereNull('balance')->orWhereBetween('balance', [-0.004, 0.004]))
            ->update(['status' => 'Closed', 'closed_on' => now(), 'updated_at' => now()]);

        if ($record->room_id !== null) {
            DB::table('rooms')->where('id', $record->room_id)->update([
                'occupancy_status' => 'Vacant',
                'housekeeping_status' => 'Dirty',
                'updated_at' => now(),
            ]);

            Housekeeping::queueCheckoutClean($property->getKey(), (int) $record->room_id, $reservation);
        }

        $this->audit->record('reservation.checked_out', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => $reservation, 'status' => 'Checked Out']]);
    }

    private function findReservation(Property $property, int $reservation): object
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_id']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return list<array{id: int, ref: string, guest: string, room: string, arrival: string, departure: string, status: string, type: string, source: string, total: float, advance: float, adults: int}>
     */
    private function rows(Builder $query): array
    {
        return $query->get()->map(fn (object $row): array => $this->row($row))->values()->all();
    }

    /**
     * @return array{id: int, ref: string, guest: string, room: string, arrival: string, departure: string, status: string, type: string, source: string, total: float, advance: float, adults: int, planned_check_in: ?string, planned_check_out: ?string}
     */
    private function row(object $row): array
    {
        return [
            'planned_check_in' => $row->planned_check_in_time ? substr((string) $row->planned_check_in_time, 0, 5) : null,
            'planned_check_out' => $row->planned_check_out_time ? substr((string) $row->planned_check_out_time, 0, 5) : null,
            'id' => (int) $row->id,
            'ref' => (string) $row->code,
            'guest' => (string) ($row->guest_name ?? ''),
            'room' => (string) ($row->room_number ?? $row->room_type_name),
            'arrival' => (string) $row->check_in_date,
            'departure' => (string) $row->check_out_date,
            'status' => (string) $row->status,
            'type' => (string) ($row->booking_type ?? 'Individual'),
            'source' => (string) ($row->source ?? 'Manual'),
            'total' => (float) ($row->amount_after_tax ?? 0),
            'advance' => (float) ($row->advance_paid ?? 0),
            'adults' => (int) ($row->adults ?? 1),
        ];
    }
}
