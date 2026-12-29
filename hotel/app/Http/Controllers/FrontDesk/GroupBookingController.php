<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\ArrivalQueue;
use App\Support\Audit\AuditLogger;
use App\Support\BulkUpdate;
use App\Support\BusinessDate;
use App\Support\Folio\Folios;
use App\Support\Folio\Payers;
use App\Support\Pricing\RateRestrictions;
use App\Support\Reservations\IdWaiver;
use App\Support\Reservations\RestrictionOverride;
use App\Support\RoomOccupancy;
use App\Support\RoomReadiness;
use App\Support\RoomWindow;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Group bookings: one group record, a room block per room type, and one reservation per room.
 *
 * A quotation is a group with status Quoted whose rooms are Quoted reservations. Those rooms hold nothing
 * until the group is booked, which turns them into Confirmed reservations.
 *
 * Reads and writes use the query builder, as the reservation controllers do.
 */
class GroupBookingController extends Controller
{
    private const GROUP_TYPES = ['Corporate', 'Wedding', 'Event', 'Tour', 'Other'];

    private const PAYERS = ['guest', 'company'];

    private const MAX_ROOMS = 100;

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly RateRestrictions $restrictions,
        private readonly RestrictionOverride $restrictionOverride,
        private readonly Folios $folios,
        private readonly Payers $payers,
    ) {}

    /**
     * Group bookings for the list, newest first. Filters match the screen: text, status and arrival dates.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', Rule::in(['Open', 'Quoted', 'Confirmed', 'Cancelled'])],
            'arrival_from' => ['nullable', 'date_format:Y-m-d'],
            'arrival_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:arrival_from'],
        ]);

        $query = DB::table('group_bookings')
            ->where('property_id', $property->getKey())
            ->orderByDesc('check_in_date')
            ->orderByDesc('id');

        if (filled($validated['search'] ?? null)) {
            $term = '%'.mb_strtolower(trim($validated['search'])).'%';

            $query->where(function (Builder $match) use ($term): void {
                $match->whereRaw('lower(group_name) like ?', [$term])
                    ->orWhereRaw('lower(coalesce(payer_name, \'\')) like ?', [$term]);
            });
        }

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        if (filled($validated['arrival_from'] ?? null)) {
            $query->where('check_in_date', '>=', $validated['arrival_from']);
        }

        if (filled($validated['arrival_to'] ?? null)) {
            $query->where('check_in_date', '<=', $validated['arrival_to']);
        }

        $groups = $query->get();

        return response()->json(['data' => $groups->map(fn (object $group): array => [
            'id' => (int) $group->id,
            'code' => (string) $group->code,
            'name' => (string) $group->group_name,
            'type' => $group->group_type,
            'company' => $group->payer === 'company' ? $group->payer_name : null,
            'arrival' => Carbon::parse($group->check_in_date)->toDateString(),
            'departure' => Carbon::parse($group->check_out_date)->toDateString(),
            'cutoff' => $group->cutoff_date !== null ? Carbon::parse($group->cutoff_date)->toDateString() : null,
            'status' => (string) $group->status,
        ])->values()->all()]);
    }

    /**
     * The rate restrictions a group on these dates would break, so the desk sees them before saving. Read only.
     */
    public function restrictions(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'arrival' => ['required', 'date_format:Y-m-d'],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'room_type_ids' => ['required', 'array', 'max:'.self::MAX_ROOMS],
            'room_type_ids.*' => ['integer'],
        ]);

        return response()->json(['data' => $this->restrictionMessages(
            $property,
            array_map(intval(...), array_values($validated['room_type_ids'])),
            $validated['arrival'],
            $validated['departure'],
        )]);
    }

    /**
     * @param  list<int>  $roomTypeIds
     * @return list<string>
     */
    private function restrictionMessages(Property $property, array $roomTypeIds, string $checkIn, string $checkOut): array
    {
        return array_column(array_merge(...array_values($this->brokenByType($property, $roomTypeIds, $checkIn, $checkOut))), 'message');
    }

    /**
     * Creates the group, its room blocks and one confirmed reservation per room, all or nothing.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $this->validatedGroup($request, $property);
        $group = $this->createGroup($property, $validated, 'Confirmed', $request->user());

        $this->audit->record('group_booking.created', null, [
            'code' => $group->code,
            'rooms' => count($validated['rooms']),
            'arrival' => $validated['arrival'],
            'departure' => $validated['departure'],
        ], $property);

        return response()->json(['data' => ['id' => (int) $group->id, 'code' => (string) $group->code]], Response::HTTP_CREATED);
    }

    /**
     * Saves the same group as a quotation. Its rooms are priced and named but not held.
     */
    public function storeQuotation(Request $request, Property $property): JsonResponse
    {
        $validated = $this->validatedGroup($request, $property);
        $group = $this->createGroup($property, $validated, 'Quoted', $request->user());

        $this->audit->record('group_booking.quoted', null, [
            'code' => $group->code,
            'rooms' => count($validated['rooms']),
            'arrival' => $validated['arrival'],
            'departure' => $validated['departure'],
        ], $property);

        return response()->json(['data' => ['id' => (int) $group->id, 'code' => (string) $group->code]], Response::HTTP_CREATED);
    }

    /**
     * Books a quotation: checks the rooms are still free and the dates are not restricted, then confirms the group and
     * its rooms.
     */
    public function book(Request $request, Property $property, int $group): JsonResponse
    {
        $record = $this->findGroup($property, $group);
        $reason = $request->validate(['restriction_override_reason' => RestrictionOverride::RULES])['restriction_override_reason'] ?? null;

        if ((string) $record->status !== 'Quoted') {
            throw ValidationException::withMessages(['status' => 'Only a quotation can be booked.']);
        }

        DB::transaction(function () use ($request, $property, $record, $reason): void {
            $this->businessDate->lockForClose($property);

            if (Carbon::parse($record->check_in_date)->toDateString() < $this->businessDate->current($property)->toDateString()) {
                throw ValidationException::withMessages(['arrival' => 'The arrival date has already passed. Make a new quotation with later dates.']);
            }

            $counts = DB::table('reservations')
                ->where('group_booking_id', $record->id)
                ->where('status', 'Quoted')
                ->groupBy('room_type_id')
                ->selectRaw('room_type_id, count(*) as total')
                ->pluck('total', 'room_type_id')
                ->map(fn (mixed $total): int => (int) $total)
                ->all();

            if ($counts === []) {
                throw ValidationException::withMessages(['status' => 'This quotation has no rooms to book.']);
            }

            $this->assertRoomsFree(
                $property,
                $counts,
                Carbon::parse($record->check_in_date)->toDateString(),
                Carbon::parse($record->check_out_date)->toDateString(),
            );

            $broken = $this->brokenByType($property, array_keys($counts), Carbon::parse($record->check_in_date)->toDateString(), Carbon::parse($record->check_out_date)->toDateString());
            $overridden = $this->restrictionOverride->authorise(array_merge(...array_values($broken)), $reason, $request->user());

            DB::table('reservations')
                ->where('group_booking_id', $record->id)
                ->where('status', 'Quoted')
                ->update(['status' => 'Confirmed', 'updated_at' => now()]);

            DB::table('group_bookings')->where('id', $record->id)->update(['status' => 'Confirmed', 'updated_at' => now()]);

            if ($overridden) {
                $this->recordOverride($property, (int) $record->id, $broken, (string) $reason, $request->user());
            }
        });

        $this->audit->record('group_booking.booked', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'code' => (string) $record->code, 'status' => 'Confirmed']]);
    }

    /**
     * Everything the printable quotation shows: the property's letterhead, the group, a line per room type and the terms.
     */
    public function quotation(Request $request, Property $property, int $group): JsonResponse
    {
        $record = $this->findGroup($property, $group);

        $rates = DB::table('group_room_blocks')
            ->where('group_booking_id', $record->id)
            ->pluck('block_rate', 'room_type_id')
            ->map(fn (mixed $rate): float => (float) $rate);

        $lines = DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->where('reservations.group_booking_id', $record->id)
            ->whereIn('reservations.status', ['Quoted', 'Confirmed'])
            ->groupBy('reservations.room_type_id', 'room_types.room_type_name')
            ->orderBy('room_types.room_type_name')
            ->get([
                'reservations.room_type_id',
                'room_types.room_type_name',
                DB::raw('count(*) as rooms'),
                DB::raw('max(reservations.nights) as nights'),
                DB::raw('sum(reservations.amount_before_tax) as before_tax'),
                DB::raw('sum(reservations.tax_amount) as tax'),
                DB::raw('sum(reservations.amount_after_tax) as total'),
            ])
            ->map(fn (object $line): array => [
                'room_type' => (string) $line->room_type_name,
                'rooms' => (int) $line->rooms,
                'nights' => (int) $line->nights,
                'rate' => (float) ($rates->get((int) $line->room_type_id) ?? 0),
                'before_tax' => round((float) $line->before_tax, 2),
                'tax' => round((float) $line->tax, 2),
                'total' => round((float) $line->total, 2),
            ])
            ->values()
            ->all();

        $validUntil = $record->cutoff_date !== null ? Carbon::parse($record->cutoff_date)->toDateString() : null;
        $arrival = Carbon::parse($record->check_in_date);
        $departure = Carbon::parse($record->check_out_date);

        $terms = [
            (string) $record->status === 'Quoted'
                ? 'Rooms are not held until the group is booked.'
                : 'Rooms are held for the group as booked.',
            'Each guest pays their own extras. Room prices exclude meals and extras unless stated.',
        ];

        if ($validUntil !== null) {
            $terms[] = "This quotation is valid until {$validUntil}.";
        }

        return response()->json(['data' => [
            'code' => (string) $record->code,
            'status' => (string) $record->status,
            'issued' => $this->businessDate->current($property)->toDateString(),
            'valid_until' => $validUntil,
            'property' => [
                'name' => (string) ($property->legal_name ?: $property->property_name),
                'address' => implode(', ', array_filter([
                    $property->address_line,
                    $property->city,
                    $property->state,
                    $property->pincode,
                    $property->country,
                ])),
                'phone' => $property->phone,
                'email' => $property->email,
                'gstin' => $property->gstin,
            ],
            'group' => [
                'name' => (string) $record->group_name,
                'type' => $record->group_type,
                'arrival' => $arrival->toDateString(),
                'departure' => $departure->toDateString(),
                'nights' => $arrival->diffInDays($departure),
            ],
            'payer' => $record->payer === 'company' ? $record->payer_name : $record->main_guest_name,
            'lines' => $lines,
            'totals' => [
                'rooms' => array_sum(array_column($lines, 'rooms')),
                'before_tax' => round(array_sum(array_column($lines, 'before_tax')), 2),
                'tax' => round(array_sum(array_column($lines, 'tax')), 2),
                'total' => round(array_sum(array_column($lines, 'total')), 2),
            ],
            'terms' => $terms,
        ]]);
    }

    /**
     * One group: its room blocks, its rooming list (one row per room), the money so far and the day-by-day movement sheet.
     */
    public function show(Request $request, Property $property, int $group): JsonResponse
    {
        $record = $this->findGroup($property, $group);

        $blocks = DB::table('group_room_blocks')
            ->join('room_types', 'room_types.id', '=', 'group_room_blocks.room_type_id')
            ->where('group_room_blocks.group_booking_id', $record->id)
            ->orderBy('group_room_blocks.idx')
            ->get([
                'room_types.room_type_name',
                'group_room_blocks.rooms_blocked',
                'group_room_blocks.block_rate',
            ]);

        $rooming = DB::table('reservations')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.group_booking_id', $record->id)
            ->orderBy('reservations.id')
            ->get([
                'reservations.id',
                'reservations.code',
                'reservations.guest_name',
                'reservations.status',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.adults',
                'reservations.children',
                'reservations.amount_after_tax',
                'reservations.advance_paid',
                'room_types.room_type_name',
                'rooms.room_number',
            ]);

        $othersByReservation = DB::table('stay_occupants')
            ->whereIn('reservation_id', $rooming->pluck('id'))
            ->orderBy('idx')
            ->get(['reservation_id', 'full_name'])
            ->groupBy('reservation_id')
            ->map(fn (Collection $names): array => $names->pluck('full_name')->values()->all());

        $rows = $rooming->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'guest' => (string) $row->guest_name,
            'room_type' => (string) $row->room_type_name,
            'room' => $row->room_number,
            'adults' => (int) $row->adults,
            'children' => (int) $row->children,
            'arrival' => Carbon::parse($row->check_in_date)->toDateString(),
            'departure' => Carbon::parse($row->check_out_date)->toDateString(),
            'status' => (string) $row->status,
            'amount' => round((float) $row->amount_after_tax, 2),
            'paid' => round((float) $row->advance_paid, 2),
            'others' => $othersByReservation->get($row->id, []),
        ])->values()->all();

        $charges = round(array_sum(array_column($rows, 'amount')), 2);
        $paid = round(array_sum(array_column($rows, 'paid')), 2);

        return response()->json(['data' => [
            'id' => (int) $record->id,
            'code' => (string) $record->code,
            'name' => (string) $record->group_name,
            'type' => $record->group_type,
            'status' => (string) $record->status,
            'arrival' => Carbon::parse($record->check_in_date)->toDateString(),
            'departure' => Carbon::parse($record->check_out_date)->toDateString(),
            'valid_until' => $record->cutoff_date !== null ? Carbon::parse($record->cutoff_date)->toDateString() : null,
            'payer' => $record->payer,
            'payer_name' => $record->payer_name,
            // The company has an account, so its rooms can be billed to it.
            'payer_linked' => $record->company_id !== null,
            'main_guest' => $record->main_guest_name,
            'main_guest_phone' => $record->main_guest_phone,
            'blocks' => $blocks->map(fn (object $block): array => [
                'room_type' => (string) $block->room_type_name,
                'rooms' => (int) $block->rooms_blocked,
                'rate' => (float) $block->block_rate,
            ])->values()->all(),
            'rooming' => $rows,
            'totals' => [
                'rooms' => count($rows),
                'charges' => $charges,
                'paid' => $paid,
                'due' => round($charges - $paid, 2),
            ],
            'restrictions' => (string) $record->status === 'Quoted' ? $this->restrictionMessages(
                $property,
                DB::table('reservations')->where('group_booking_id', $record->id)->distinct()->pluck('room_type_id')->map(fn (mixed $id): int => (int) $id)->all(),
                Carbon::parse($record->check_in_date)->toDateString(),
                Carbon::parse($record->check_out_date)->toDateString(),
            ) : [],
            'movements' => $this->movements(Carbon::parse($record->check_in_date), Carbon::parse($record->check_out_date), $rows),
        ]]);
    }

    /**
     * Renames guests on the rooming list. Only rooms that have not checked in or out can be renamed here.
     */
    public function updateRooming(Request $request, Property $property, int $group): JsonResponse
    {
        $record = $this->findGroup($property, $group);

        $validated = $request->validate([
            'rooms' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROOMS],
            'rooms.*.reservation_id' => ['required', 'integer'],
            'rooms.*.guest_name' => ['required', 'string', 'max:255'],
        ]);

        $stays = DB::table('reservations')
            ->where('group_booking_id', $record->id)
            ->whereIn('id', collect($validated['rooms'])->pluck('reservation_id')->map(fn (mixed $id): int => (int) $id)->all())
            ->get(['id', 'guest_id', 'status'])
            ->keyBy('id');

        foreach ($validated['rooms'] as $index => $room) {
            $stay = $stays->get((int) $room['reservation_id']);

            if ($stay === null) {
                throw ValidationException::withMessages(["rooms.{$index}.reservation_id" => 'This room is not part of this group.']);
            }

            if (! in_array((string) $stay->status, ['Quoted', 'Confirmed'], true)) {
                throw ValidationException::withMessages(["rooms.{$index}.reservation_id" => 'A room that has checked in or out cannot be renamed here.']);
            }
        }

        $stayNames = [];
        $guestNames = [];

        foreach ($validated['rooms'] as $room) {
            $stay = $stays->get((int) $room['reservation_id']);
            $name = trim($room['guest_name']);
            $stayNames[(int) $stay->id] = ['guest_name' => $name];

            if ($stay->guest_id !== null) {
                $guestNames[(int) $stay->guest_id] = ['first_name' => $name, 'full_name' => $name];
            }
        }

        DB::transaction(function () use ($stayNames, $guestNames): void {
            BulkUpdate::byId('reservations', ['guest_name' => 'text'], $stayNames, ['updated_at' => now()]);
            BulkUpdate::byId('guests', ['first_name' => 'text', 'full_name' => 'text'], $guestNames, ['last_name' => null, 'updated_at' => now()]);
        });

        $this->audit->record('group_booking.names_updated', null, ['code' => $record->code, 'rooms' => count($validated['rooms'])], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'updated' => count($validated['rooms'])]]);
    }

    /**
     * Checks in the group's rooms whose arrival is on or before the business date. A list of reservation ids
     * checks in only those rooms. Each room needs a room assigned first.
     */
    public function checkIn(Request $request, Property $property, int $group, IdWaiver $idWaiver): JsonResponse
    {
        $record = $this->findGroup($property, $group);

        $validated = $request->validate([
            'reservation_ids' => ['nullable', 'array', 'max:'.self::MAX_ROOMS],
            'reservation_ids.*' => ['integer'],
            'id_waiver_reason' => ['nullable', 'string', 'max:255'],
        ]);
        $reservationIds = isset($validated['reservation_ids']) ? array_map('intval', $validated['reservation_ids']) : null;

        $checkedIn = DB::transaction(function () use ($property, $record, $request, $reservationIds, $validated, $idWaiver): int {
            $this->businessDate->lockForClose($property);

            $businessDate = $this->businessDate->current($property)->toDateString();

            $due = DB::table('reservations')
                ->where('group_booking_id', $record->id)
                ->where('status', 'Confirmed')
                ->where('check_in_date', '<=', $businessDate)
                ->when($reservationIds !== null, fn (Builder $query) => $query->whereIn('id', $reservationIds))
                ->get(['id', 'code', 'room_id', 'guest_id', 'guest_name']);

            if ($due->isEmpty()) {
                throw ValidationException::withMessages(['status' => 'No rooms in this group are ready to check in.']);
            }

            $unassigned = $due->whereNull('room_id')->count();

            if ($unassigned > 0) {
                throw ValidationException::withMessages(['room_id' => "{$unassigned} room(s) still need a room before check-in."]);
            }

            $notReady = DB::table('rooms')
                ->whereIn('id', $due->pluck('room_id'))
                ->whereIn('housekeeping_status', RoomReadiness::NOT_READY)
                ->orderBy('room_number')
                ->pluck('room_number');

            if ($notReady->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'room_id' => 'Room(s) '.$notReady->implode(', ').' are not clean yet. Ask housekeeping to clean them, or move those guests before check-in.',
                ]);
            }

            $occupied = RoomOccupancy::occupiedRooms($due->pluck('room_id'), $due->pluck('id'));

            if ($occupied->isNotEmpty()) {
                throw ValidationException::withMessages([
                    'room_id' => 'Room(s) '.$occupied->implode(', ').' still have a guest checked in. Check those guests out or move this group to other rooms first.',
                ]);
            }

            $idWaiver->check($property, $due, $validated['id_waiver_reason'] ?? null, $request->user()?->getKey());

            DB::table('reservations')->whereIn('id', $due->pluck('id'))->update([
                'status' => 'Checked In',
                'actual_check_in' => now(),
                'checked_in_at' => now(),
                'checked_in_by_id' => $request->user()?->getKey(),
                'updated_at' => now(),
            ]);

            DB::table('rooms')->whereIn('id', $due->pluck('room_id'))->update(['occupancy_status' => 'Occupied', 'updated_at' => now()]);

            ArrivalQueue::end($due->pluck('id'));
            $this->billCompany($property, $record, $due->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());

            return $due->count();
        });

        $this->audit->record('group_booking.checked_in', null, ['code' => $record->code, 'rooms' => $checkedIn], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'checked_in' => $checkedIn]]);
    }

    /**
     * Rooms checked in from the group page skip the "Who pays" step, so a group its company pays for is billed to that
     * company here. A bill whose payer staff already chose is left alone, and so is a company not approved for billing.
     *
     * @param  list<int>  $reservationIds
     */
    private function billCompany(Property $property, object $group, array $reservationIds): void
    {
        $approved = $group->company_id !== null && DB::table('corporate_accounts')
            ->where('id', $group->company_id)->where('credit_allowed', true)->where('disabled', false)->exists();

        if (! $approved) {
            return;
        }

        $this->folios->openMissing($property, $reservationIds);

        foreach (DB::table('folios')->whereIn('reservation_id', $reservationIds)->where('status', 'Open')->whereNull('payer_set_at')->lockForUpdate()->get() as $folio) {
            $this->payers->set($folio, 'company', (int) $group->company_id, (string) $group->code);
        }
    }

    /**
     * The rules for a group, shared by a booking and a quotation.
     *
     * @return array<string, mixed>
     */
    private function validatedGroup(Request $request, Property $property): array
    {
        $businessDate = $this->businessDate->current($property)->toDateString();

        return $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'type' => ['nullable', 'string', Rule::in(self::GROUP_TYPES)],
            'arrival' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.$businessDate],
            'departure' => ['required', 'date_format:Y-m-d', 'after:arrival'],
            'payer' => ['required', 'string', Rule::in(self::PAYERS)],
            'main_guest' => ['required', 'string', 'max:255'],
            // The company's account on Companies & Agents, when it has one.
            'company_id' => ['nullable', 'integer', Rule::exists('corporate_accounts', 'id')->where('disabled', false)],
            'phone_code' => ['nullable', 'string', 'max:5'],
            'phone' => ['nullable', 'string', 'max:15'],
            // The last day the organiser can accept the price, which is normally before the group arrives.
            'valid_until' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:'.$businessDate],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'rooms' => ['required', 'array', 'min:1', 'max:'.self::MAX_ROOMS],
            'rooms.*.room_type_id' => ['required', 'integer'],
            'rooms.*.guest_name' => ['required', 'string', 'max:255'],
            'rooms.*.adults' => ['required', 'integer', 'min:1', 'max:20'],
            'rooms.*.children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'rooms.*.occupants' => ['nullable', 'array', 'max:19'],
            'rooms.*.occupants.*' => ['required', 'string', 'max:255'],
            'restriction_override_reason' => RestrictionOverride::RULES,
        ], [
            'company_id.exists' => 'Choose a company that is turned on in Companies & Agents.',
            'arrival.after_or_equal' => 'The arrival date has already passed. Choose today or a later date.',
            'valid_until.after_or_equal' => 'The quotation must be valid until today or a later date.',
        ]);
    }

    /**
     * Writes the group, its blocks and one reservation per room with the given status. A confirmed group must
     * have its rooms free and its dates open; a quotation holds nothing, so it is not checked.
     *
     * @param  array<string, mixed>  $validated
     */
    private function createGroup(Property $property, array $validated, string $status, ?User $user): object
    {
        return DB::transaction(function () use ($validated, $property, $status, $user): object {
            // Serialises bookings for this property so two requests cannot both take the last rooms.
            $this->businessDate->lockForClose($property);

            $checkIn = $validated['arrival'];
            $checkOut = $validated['departure'];
            $companyId = $validated['payer'] === 'company' ? ($validated['company_id'] ?? null) : null;
            $nights = Carbon::parse($checkIn)->diffInDays(Carbon::parse($checkOut));

            $roomTypes = DB::table('room_types')
                ->where('property_id', $property->getKey())
                ->whereIn('id', collect($validated['rooms'])->pluck('room_type_id')->unique()->all())
                ->get(['id', 'base_price', 'tax_percent', 'adults_capacity', 'children_capacity'])
                ->keyBy('id');

            $requestedPerType = [];

            foreach ($validated['rooms'] as $index => $room) {
                $roomType = $roomTypes->get((int) $room['room_type_id']);

                if ($roomType === null) {
                    throw ValidationException::withMessages(["rooms.{$index}.room_type_id" => 'Choose a room type of this hotel.']);
                }

                if ($roomType->adults_capacity !== null && $room['adults'] > $roomType->adults_capacity) {
                    throw ValidationException::withMessages(["rooms.{$index}.adults" => "This room holds up to {$roomType->adults_capacity} adults."]);
                }

                if ($roomType->children_capacity !== null && ($room['children'] ?? 0) > $roomType->children_capacity) {
                    throw ValidationException::withMessages(["rooms.{$index}.children" => "This room holds up to {$roomType->children_capacity} children."]);
                }

                // The primary guest is the first adult, so every other adult needs a name of their own.
                $otherAdults = $room['adults'] - 1;

                if (count($room['occupants'] ?? []) !== $otherAdults) {
                    throw ValidationException::withMessages(["rooms.{$index}.occupants" => "This room has {$room['adults']} adult(s), so enter {$otherAdults} other adult name(s)."]);
                }

                $requestedPerType[(int) $room['room_type_id']] = ($requestedPerType[(int) $room['room_type_id']] ?? 0) + 1;
            }

            $broken = [];
            $overridden = false;
            $reason = $validated['restriction_override_reason'] ?? null;

            if ($status === 'Confirmed') {
                $this->assertRoomsFree($property, $requestedPerType, $checkIn, $checkOut);
                $broken = $this->brokenByType($property, array_keys($requestedPerType), $checkIn, $checkOut);
                $overridden = $this->restrictionOverride->authorise(array_merge(...array_values($broken)), $reason, $user);
            }

            $groupId = DB::table('group_bookings')->insertGetId([
                'code' => 'pending-'.Str::uuid(),
                'property_id' => $property->getKey(),
                'group_name' => $validated['name'],
                'company_id' => $companyId,
                'group_type' => $validated['type'] ?? null,
                // For a company, the company is the payer and the contact person is the main guest.
                'main_guest_name' => $validated['payer'] === 'company' && filled($validated['contact_name'] ?? null)
                    ? trim($validated['contact_name'])
                    : $validated['main_guest'],
                'main_guest_phone' => $this->phone($validated['phone_code'] ?? null, $validated['phone'] ?? null),
                'payer' => $validated['payer'],
                'payer_name' => $validated['payer'] === 'company' ? $validated['main_guest'] : null,
                'check_in_date' => $checkIn,
                'check_out_date' => $checkOut,
                'cutoff_date' => $validated['valid_until'] ?? null,
                'status' => $status,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            DB::table('group_bookings')->where('id', $groupId)->update([
                'code' => 'GRP-'.now()->format('Y').'-'.str_pad((string) $groupId, 5, '0', STR_PAD_LEFT),
            ]);

            $now = now();
            $blocks = [];

            foreach ($requestedPerType as $roomTypeId => $count) {
                $blocks[] = [
                    'group_booking_id' => $groupId,
                    'idx' => count($blocks),
                    'room_type_id' => $roomTypeId,
                    'rooms_blocked' => $count,
                    'block_rate' => round((float) $roomTypes->get($roomTypeId)->base_price, 2),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            DB::table('group_room_blocks')->insert($blocks);

            $rooms = array_values($validated['rooms']);
            $guestIds = $this->insertNumbered('guests', 'G-', array_map(fn (array $room): array => [
                'first_name' => $room['guest_name'],
                'full_name' => $room['guest_name'],
                'created_at' => $now,
                'updated_at' => $now,
            ], $rooms));
            $stays = [];

            foreach ($rooms as $index => $room) {
                $roomType = $roomTypes->get((int) $room['room_type_id']);
                $beforeTax = round((float) $roomType->base_price * $nights, 2);
                $tax = round($beforeTax * ((float) ($roomType->tax_percent ?? 0)) / 100, 2);

                $stays[] = [
                    'property_id' => $property->getKey(),
                    'guest_id' => $guestIds[$index],
                    'guest_name' => $room['guest_name'],
                    'status' => $status,
                    'source' => 'Group',
                    'booking_type' => 'Group',
                    'group_booking_id' => $groupId,
                    // Check-in offers this company under "Who pays".
                    'company_id' => $companyId,
                    'room_type_id' => $roomType->id,
                    'check_in_date' => $checkIn,
                    'check_out_date' => $checkOut,
                    'nights' => $nights,
                    'adults' => $room['adults'],
                    'children' => $room['children'] ?? 0,
                    'amount_before_tax' => $beforeTax,
                    'tax_amount' => $tax,
                    'amount_after_tax' => round($beforeTax + $tax, 2),
                    'advance_paid' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            $occupants = [];

            foreach ($this->insertNumbered('reservations', 'RES-'.$now->format('Y').'-', $stays) as $index => $reservationId) {
                foreach (array_values($rooms[$index]['occupants'] ?? []) as $occupantIndex => $occupantName) {
                    $occupants[] = [
                        'reservation_id' => $reservationId,
                        'idx' => $occupantIndex,
                        'full_name' => trim($occupantName),
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }
            }

            DB::table('stay_occupants')->insert($occupants);

            if ($overridden) {
                $this->recordOverride($property, $groupId, $broken, (string) $reason, $user);
            }

            return DB::table('group_bookings')->where('id', $groupId)->first();
        });
    }

    /**
     * Inserts rows whose code is made from their id, which only exists after the insert.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<int> the new ids, in the order of the rows
     */
    private function insertNumbered(string $table, string $prefix, array $rows): array
    {
        $rows = array_map(fn (array $row): array => ['code' => 'pending-'.Str::uuid(), ...$row], $rows);
        DB::table($table)->insert($rows);

        $codes = array_column($rows, 'code');
        $idOf = DB::table($table)->whereIn('code', $codes)->pluck('id', 'code');
        $ids = array_map(fn (string $code): int => (int) $idOf[$code], $codes);

        BulkUpdate::byId($table, ['code' => 'text'], array_combine($ids, array_map(
            fn (int $id): array => ['code' => $prefix.str_pad((string) $id, 5, '0', STR_PAD_LEFT)],
            $ids,
        )));

        return $ids;
    }

    /**
     * Each room type's requested count must fit the rooms free on those dates.
     *
     * @param  array<int, int>  $requestedPerType  room type id => rooms asked for
     */
    private function assertRoomsFree(Property $property, array $requestedPerType, string $checkIn, string $checkOut): void
    {
        $rooms = RoomWindow::load($property, $checkIn, $checkOut);

        foreach ($requestedPerType as $roomTypeId => $count) {
            $free = $rooms->freeRooms($roomTypeId, $checkIn, $checkOut);

            if ($count > $free) {
                throw ValidationException::withMessages(['rooms' => "Only {$free} room(s) of one type are free on those dates, but {$count} were asked for."]);
            }
        }
    }

    /**
     * The rate restrictions the group breaks, by room type. A group has no rate plan, so only rules for every plan apply.
     *
     * @param  list<int>  $roomTypeIds
     * @return array<int, list<array{rule_id: int, rule: string, type: string, date: string, message: string}>>
     */
    private function brokenByType(Property $property, array $roomTypeIds, string $checkIn, string $checkOut): array
    {
        $rules = $this->restrictions->rules($property, $checkIn, $checkOut);

        if ($rules->isEmpty()) {
            return [];
        }

        $names = DB::table('room_types')->where('property_id', $property->getKey())->whereIn('id', $roomTypeIds)->orderBy('id')->pluck('room_type_name', 'id');
        $broken = [];

        foreach ($names as $id => $name) {
            $rows = $this->restrictions->broken($rules, (int) $id, null, $checkIn, $checkOut);

            if ($rows !== []) {
                $broken[(int) $id] = array_map(fn (array $row): array => [...$row, 'message' => "{$name}: {$row['message']}"], $rows);
            }
        }

        return $broken;
    }

    /**
     * Keeps the reason on each room of the group whose room type was restricted.
     *
     * @param  array<int, list<array{rule_id: int, rule: string, type: string, date: string, message: string}>>  $broken
     */
    private function recordOverride(Property $property, int $groupId, array $broken, string $reason, ?User $user): void
    {
        $rooms = DB::table('reservations')->where('group_booking_id', $groupId)->whereIn('room_type_id', array_keys($broken))->orderBy('id')->get(['id', 'room_type_id']);

        $this->restrictionOverride->recordMany(
            $property,
            $rooms->mapWithKeys(fn (object $room): array => [(int) $room->id => $broken[(int) $room->room_type_id]])->all(),
            $reason,
            $user,
        );
    }

    private function findGroup(Property $property, int $group): object
    {
        $record = DB::table('group_bookings')
            ->where('property_id', $property->getKey())
            ->where('id', $group)
            ->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * Per day from arrival to departure: guests arriving, leaving, and staying the night.
     *
     * @param  list<array{arrival: string, departure: string, status: string}>  $rows
     * @return list<array{date: string, arrivals: int, departures: int, in_house: int}>
     */
    private function movements(Carbon $arrival, Carbon $departure, array $rows): array
    {
        $days = [];

        for ($day = $arrival->copy(); $day->lte($departure); $day->addDay()) {
            $date = $day->toDateString();

            $days[] = [
                'date' => $date,
                'arrivals' => count(array_filter($rows, fn (array $row): bool => $row['arrival'] === $date)),
                'departures' => count(array_filter($rows, fn (array $row): bool => $row['departure'] === $date)),
                'in_house' => count(array_filter($rows, fn (array $row): bool => $row['arrival'] <= $date && $row['departure'] > $date)),
            ];
        }

        return $days;
    }

    private function phone(?string $code, ?string $number): ?string
    {
        $joined = trim(($code ?? '').' '.($number ?? ''));

        return $joined === '' ? null : $joined;
    }
}
