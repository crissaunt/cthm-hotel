<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\ArrivalQueue;
use App\Support\Audit\AuditLogger;
use App\Support\BookingFile;
use App\Support\Bookings\Bookings;
use App\Support\BulkUpdate;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\Payers;
use App\Support\Folio\PaymentModes;
use App\Support\Folio\UnchargedStay;
use App\Support\GuestIdentity;
use App\Support\Housekeeping;
use App\Support\Money;
use App\Support\Pricing\RateEngine;
use App\Support\Pricing\RateRestrictions;
use App\Support\Reservations\CancellationPolicy;
use App\Support\Reservations\CardSignature;
use App\Support\Reservations\CheckOutActions;
use App\Support\Reservations\History;
use App\Support\Reservations\IdWaiver;
use App\Support\Reservations\NoShows;
use App\Support\Reservations\RestrictionOverride;
use App\Support\RoomAvailability;
use App\Support\RoomCapacity;
use App\Support\RoomOccupancy;
use App\Support\RoomReadiness;
use App\Support\RoomSchedule;
use App\Support\StayGuests;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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

    /** A deposit paid at booking must be between these shares of the booking total. */
    private const DEPOSIT_MIN_PERCENT = 20;

    private const DEPOSIT_MAX_PERCENT = 30;

    /** Allowed values, as documented on the reservations table columns. */
    private const BOOKED_VIA = ['Direct', 'Phone', 'Walk-in', 'OTA', 'Website', 'Agent'];

    private const MARKET_SEGMENTS = ['Corporate', 'Leisure', 'Group', 'MICE', 'Government', 'Wedding', 'Long Stay', 'Airline Crew', 'Complimentary', 'House Use'];

    private const PURPOSES = ['Leisure', 'Business', 'Event / Wedding', 'Medical', 'Pilgrimage', 'Crew', 'Other'];

    private const TITLES = ['Mr', 'Mrs', 'Ms', 'Dr', 'Prof', 'Other'];

    private const CUSTOMER_TYPES = ['Individual', 'Group', 'Corporate', 'Government Agency', 'VIP', 'Conference Delegate'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly RoomAvailability $availability,
        private readonly RateEngine $rates,
        private readonly RateRestrictions $restrictions,
        private readonly RestrictionOverride $restrictionOverride,
        private readonly Folios $folios,
        private readonly Deposits $deposits,
        private readonly Ledger $ledger,
        private readonly Payers $payers,
        private readonly IdWaiver $idWaiver,
        private readonly UnchargedStay $uncharged,
        private readonly History $history,
        private readonly StayGuests $guests,
        private readonly CardSignature $cardSignature,
    ) {}

    /**
     * Room types a booking can be made for, with the price the server will charge.
     */
    public function roomTypes(Property $property): JsonResponse
    {
        $roomTypes = DB::table('room_types')
            ->where('property_id', $property->getKey())
            ->orderBy('room_type_name')
            ->get([
                'id', 'room_type_name', 'description', 'base_price', 'base_occupancy', 'tax_percent', 'adults_capacity', 'children_capacity',
                'bed_type', 'room_view', 'air_conditioning', 'bathroom', 'smoking_allowed', 'amenities',
            ]);

        return response()->json(['data' => $roomTypes->map(fn (object $roomType): array => [
            'id' => (int) $roomType->id,
            'name' => (string) $roomType->room_type_name,
            'description' => $roomType->description,
            'base_price' => (float) $roomType->base_price,
            'base_occupancy' => $roomType->base_occupancy !== null ? (int) $roomType->base_occupancy : null,
            'tax_percent' => (float) ($roomType->tax_percent ?? 0),
            'adults_capacity' => $roomType->adults_capacity !== null ? (int) $roomType->adults_capacity : null,
            'children_capacity' => $roomType->children_capacity !== null ? (int) $roomType->children_capacity : null,
            'bed_type' => $roomType->bed_type,
            'room_view' => $roomType->room_view,
            'air_conditioning' => $roomType->air_conditioning,
            'bathroom' => $roomType->bathroom,
            'smoking_allowed' => (bool) $roomType->smoking_allowed,
            'amenities' => $roomType->amenities,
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

        // Only plans the engine will price a booking with: enabled and nightly. Hourly and block plans are not offered.
        $ratePlans = DB::table('rate_plans')
            ->where('property_id', $property->getKey())
            ->where('disabled', false)
            ->where(fn (Builder $nightly) => $nightly->whereNull('billing_basis')->orWhere('billing_basis', 'Nightly'))
            ->orderByDesc('is_default')
            ->orderBy('rate_plan_name')
            ->get(['id', 'rate_plan_name', 'code', 'modifier_type', 'modifier_value', 'is_default', 'cancellation_policy']);

        return response()->json(['data' => [
            'rate_plans' => $ratePlans->map(fn (object $plan): array => [
                'id' => (int) $plan->id,
                'name' => (string) $plan->rate_plan_name,
                'code' => $plan->code,
                'modifier_type' => $plan->modifier_type,
                'modifier_value' => (float) $plan->modifier_value,
                'is_default' => (bool) $plan->is_default,
                'cancellation_policy' => $plan->cancellation_policy,
            ])->values()->all(),
            'companies' => $companies->map(fn (object $company): array => [
                'id' => (int) $company->id,
                'name' => (string) $company->company_name,
            ])->values()->all(),
            'travel_agents' => $travelAgents->map(fn (object $agent): array => [
                'id' => (int) $agent->id,
                'name' => (string) $agent->agent_name,
            ])->values()->all(),
            // What the guest arranged to pay, separate from how a deposit was paid.
            'payment_arrangements' => BookingFile::PAYMENT_ARRANGEMENTS,
            'payment_modes' => PaymentModes::ALL,
        ]]);
    }

    /**
     * Books one room type for a stay. Price is calculated here from the room type, never from the request.
     *
     * A booking is saved with its guest history review, special request review and payment arrangement. A deposit
     * taken now is posted to the folio in the same transaction, so the booking and its money succeed or fail together.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $request->merge([
            ...GuestIdentity::nameFields($request),
            'phone' => $this->phoneDigits($request->input('phone')),
            'email' => is_string($request->input('email')) && trim($request->input('email')) !== '' ? mb_strtolower(trim($request->input('email'))) : null,
            'special_requests' => BookingFile::normaliseRequests($request->input('special_requests')),
        ]);

        $validated = $request->validate([
            'guest_name' => ['required', 'string', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            // Empty for a guest with only one name.
            'last_name' => ['nullable', 'string', 'max:255'],
            // Either a phone or an email must reach the guest. A phone is kept as digits, with an optional leading +.
            'phone' => ['required_without:email', 'nullable', 'regex:/^\+?\d{7,15}$/'],
            'email' => ['required_without:phone', 'nullable', 'email:rfc', 'max:255'],
            'guest_id' => ['nullable', 'integer'],
            'new_guest' => ['sometimes', 'boolean'],
            'guest_history_reviewed' => ['required', 'accepted'],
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
            'rate_plan_id' => ['nullable', 'integer'],
            'booked_via' => ['nullable', 'string', Rule::in(self::BOOKED_VIA)],
            'market_segment' => ['nullable', 'string', Rule::in(self::MARKET_SEGMENTS)],
            'purpose' => ['nullable', 'string', Rule::in(self::PURPOSES)],
            'special_requests' => ['nullable', 'string', 'max:2000'],
            'special_requests_reviewed' => ['required', 'accepted'],
            'special_requests_guaranteed' => ['sometimes', 'boolean'],
            'payment_arrangement' => ['required', Rule::in(BookingFile::PAYMENT_ARRANGEMENTS)],
            'payment_mode' => ['nullable', 'string', Rule::in(PaymentModes::ALL)],
            'advance_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,2'],
            'payment_reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => ($request->input('payment_arrangement') === 'Deposit paid')
                && in_array($request->input('payment_mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'restriction_override_reason' => RestrictionOverride::RULES,
            'valet_parking' => ['sometimes', 'boolean'],
            'early_checkin' => ['sometimes', 'boolean'],
            'late_checkout' => ['sometimes', 'boolean'],
            'title' => ['nullable', 'string', Rule::in(self::TITLES)],
            'address_line' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:255'],
            'other_contacts' => ['nullable', 'string', 'max:1000'],
            'customer_type' => ['nullable', 'string', Rule::in(self::CUSTOMER_TYPES)],
            'arrival_time' => ['nullable', 'date_format:H:i'],
            'departure_time' => ['nullable', 'date_format:H:i'],
            'special_needs' => ['nullable', 'string', 'max:2000'],
            'other_services' => ['nullable', 'string', 'max:2000'],
            ...StayGuests::bookingRules(),
        ], [
            'occupants.*.full_name.required' => 'Enter a name for every guest you added.',
        ], ['occupants.*.age' => 'age']);

        [$reservation, $created, $advance] = DB::transaction(function () use ($request, $validated, $property): array {
            // Serialises bookings for this property so two requests cannot both take the last room.
            $this->businessDate->lockForClose($property);

            // A repeated submission returns the booking the first attempt made, and posts nothing new.
            // This runs before the availability check, since the first attempt now holds the room.
            $key = $validated['idempotency_key'] ?? null;

            if ($key !== null) {
                $existing = $this->reservations($property)->where('reservations.idempotency_key', $key)->first();

                if ($existing !== null) {
                    return [$existing, false, 0.0];
                }
            }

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

            // The same engine prices the read-only quote, so the saved amount matches what the desk was shown.
            $quote = $this->rates->quote(
                $property,
                (int) $roomType->id,
                $validated['check_in_date'],
                $validated['check_out_date'],
                (int) $validated['adults'],
                (int) ($validated['children'] ?? 0),
                isset($validated['rate_plan_id']) ? (int) $validated['rate_plan_id'] : null,
            );

            $broken = $this->restrictions->check($property, (int) $roomType->id, $quote['rate_plan']['id'] ?? null, $validated['check_in_date'], $validated['check_out_date']);
            $overridden = $this->restrictionOverride->authorise($broken, $validated['restriction_override_reason'] ?? null, $request->user());

            $total = round($quote['before_tax'] + $quote['tax'], 2);
            $advance = $this->advanceAmount($validated, $total);

            if ($validated['payment_arrangement'] === 'Bill to company' && ! isset($validated['company_id'])) {
                throw ValidationException::withMessages(['company_id' => 'Choose the company the stay is billed to.']);
            }

            $guestId = Bookings::guestFor($property, $validated, true);

            $userId = $request->user()?->getKey();
            $reservationId = Bookings::create($property, $validated, 'Confirmed', $quote, $guestId, [
                'idempotency_key' => $key,
                'payment_arrangement' => $validated['payment_arrangement'],
                'is_pay_at_hotel' => $validated['payment_arrangement'] === 'Pay at hotel',
                'guest_history_reviewed_at' => now(),
                'guest_history_reviewed_by_id' => $userId,
                'special_requests_reviewed_at' => now(),
                'special_requests_reviewed_by_id' => $userId,
                'special_requests_guaranteed' => (bool) ($validated['special_requests_guaranteed'] ?? false),
            ]);

            $this->guests->saveBooked($reservationId, $validated);

            if ($overridden) {
                $this->restrictionOverride->record($property, $reservationId, $broken, $validated['restriction_override_reason'], $request->user());
            }

            // The cancellation policy in force now is kept with the booking, so a later policy change does not alter it.
            DB::table('reservations')->where('id', $reservationId)->update([
                'cancellation_policy' => json_encode(app(CancellationPolicy::class)->current($property, (bool) $quote['non_refundable'])),
            ]);

            if ($advance > 0) {
                $this->postDeposit($property, $reservationId, $advance, $validated, $userId);
            }

            $row = DB::table('reservations')
                ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
                ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
                ->where('reservations.id', $reservationId)
                ->select($this->columns())
                ->firstOrFail();

            return [$row, true, $advance];
        });

        if ($created) {
            $this->audit->record('reservation.created', null, [
                'code' => $reservation->code,
                'room_type' => $reservation->room_type_name,
                'check_in' => $reservation->check_in_date,
                'check_out' => $reservation->check_out_date,
                'total' => (float) $reservation->amount_after_tax,
                'payment_arrangement' => $validated['payment_arrangement'],
                'advance' => $advance,
            ], $property);

            if ($advance > 0) {
                $this->audit->record('folio.payment_recorded', null, [
                    'folio' => DB::table('folios')->where('reservation_id', $reservation->id)->value('code'),
                    'mode' => $validated['payment_mode'],
                    'amount' => $advance,
                ], $property);
            }
        }

        return response()->json(['data' => $this->row($reservation)], $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Checks the payment arrangement and the amount taken now. Returns the deposit to post, which is zero when none is taken.
     *
     * @param  array<string, mixed>  $validated
     */
    private function advanceAmount(array $validated, float $total): float
    {
        $amount = round((float) ($validated['advance_amount'] ?? 0), 2);

        if ($validated['payment_arrangement'] !== 'Deposit paid') {
            if ($amount > 0) {
                throw ValidationException::withMessages(['advance_amount' => 'Only a deposit paid can record an amount. Choose Deposit paid, or clear the amount.']);
            }

            return 0.0;
        }

        if ($amount <= 0) {
            throw ValidationException::withMessages(['advance_amount' => 'Enter the deposit amount.']);
        }

        if (blank($validated['payment_mode'] ?? null)) {
            throw ValidationException::withMessages(['payment_mode' => 'Choose how the deposit was paid.']);
        }

        $minimum = round($total * self::DEPOSIT_MIN_PERCENT / 100, 2);
        $maximum = round($total * self::DEPOSIT_MAX_PERCENT / 100, 2);

        if (Money::cents($amount) < Money::cents($minimum) || Money::cents($amount) > Money::cents($maximum)) {
            throw ValidationException::withMessages(['advance_amount' => sprintf(
                'The deposit must be between %d%% and %d%% of the booking total: %s to %s.',
                self::DEPOSIT_MIN_PERCENT,
                self::DEPOSIT_MAX_PERCENT,
                '₱'.number_format($minimum, 2),
                '₱'.number_format($maximum, 2),
            )]);
        }

        return $amount;
    }

    /**
     * Posts the deposit as an Advance payment on the stay's folio, once, through the folio ledger. The key stops a
     * second posting; the ledger keeps the folio totals and the stay's advance paid in step.
     *
     * @param  array<string, mixed>  $validated
     */
    private function postDeposit(Property $property, int $reservationId, float $amount, array $validated, ?int $userId): void
    {
        $this->folios->openMissing($property, [$reservationId]);

        $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $reservationId)->value('id'));

        $this->ledger->recordPayment(
            $property,
            $folio,
            'Advance',
            $validated['payment_mode'],
            Money::cents($amount),
            $validated['payment_reference'] ?? null,
            'advance:'.$reservationId,
            $userId,
        );
    }

    /**
     * A phone number as digits, with one leading plus when one was typed. Blank means no phone.
     */
    private function phoneDigits(mixed $phone): ?string
    {
        if (! is_string($phone)) {
            return null;
        }

        $digits = (string) preg_replace('/\D+/', '', $phone);

        if ($digits === '') {
            return null;
        }

        return str_starts_with(trim($phone), '+') ? '+'.$digits : $digits;
    }

    /**
     * Reservations of the hotel, with each file's completeness. Pass file=incomplete to list only the unfinished ones,
     * and arriving=1 to list only bookings still to arrive, confirmed or not.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'max:140'],
            'arriving' => ['nullable', 'boolean'],
            'check_in_from' => ['nullable', 'date_format:Y-m-d'],
            'check_in_to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:check_in_from'],
            'file' => ['nullable', 'string', 'in:incomplete'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
        ]);

        $query = $this->reservations($property);

        // The first few matches for the search at the top of the page: guests in the hotel, then arrivals, then past stays.
        if (isset($validated['limit'])) {
            $query->limit((int) $validated['limit'])
                ->orderByRaw("case when reservations.status = 'Checked In' then 0 when reservations.status in ('Confirmed', 'Pending Payment', 'Held', 'Requested') then 1 else 2 end")
                ->orderByRaw("case when reservations.status in ('Checked Out', 'Cancelled', 'No Show') then null else reservations.check_in_date end")
                ->orderByDesc('reservations.check_in_date');
        }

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

        if ($request->boolean('arriving')) {
            $query->whereIn('reservations.status', self::ARRIVING);
        }

        if (filled($validated['check_in_from'] ?? null)) {
            $query->where('reservations.check_in_date', '>=', $validated['check_in_from']);
        }

        if (filled($validated['check_in_to'] ?? null)) {
            $query->where('reservations.check_in_date', '<=', $validated['check_in_to']);
        }

        $rows = $this->rows($query->orderBy('reservations.check_in_date')->orderBy('reservations.id'));

        $files = BookingFile::forReservations($property, array_column($rows, 'id'));
        $rows = array_map(fn (array $row): array => $row + ['file' => $files[$row['id']] ?? null], $rows);

        if (($validated['file'] ?? null) === 'incomplete') {
            $rows = array_values(array_filter($rows, fn (array $row): bool => $row['file'] !== null && ! $row['file']['complete']));
        }

        return response()->json(['data' => $rows]);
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

        [$arrivals, $inHouse, $departures] = $this->rowLists(
            $arrivals->orderBy('reservations.check_in_date')->orderBy('reservations.id'),
            $inHouse->orderBy('reservations.check_out_date')->orderBy('reservations.id'),
            $departures->orderBy('reservations.check_out_date')->orderBy('reservations.id'),
        );

        return response()->json(['data' => [
            'date' => $start,
            'until' => $end === $start ? null : $end,
            'business_date' => $businessDate,
            'currency' => $property->currency,
            'arrivals' => $arrivals,
            'in_house' => $inHouse,
            'departures' => $departures,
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
        return $this->availability->freeRooms($property, $roomTypeId, $checkIn, $checkOut) > 0;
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
            'reservations.arrival_time',
            'reservations.departure_time',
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
            $this->businessDate->lockForClose($property);

            $businessDate = $this->businessDate->current($property)->toDateString();

            $stays = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->whereIn('id', array_column($validated['assignments'], 'reservation_id'))
                ->get(['id', 'status', 'room_type_id', 'check_in_date', 'check_out_date'])
                ->keyBy('id');
            $rooms = $this->rooms($property, array_column($validated['assignments'], 'room_id'));
            $schedule = $stays->isEmpty() ? null : RoomSchedule::load($rooms->keys(), (string) $stays->min('check_in_date'), (string) $stays->max('check_out_date'));
            $placed = [];

            foreach ($validated['assignments'] as $index => $assignment) {
                $field = "assignments.{$index}";

                $reservation = $stays->get((int) $assignment['reservation_id']);

                if ($reservation === null) {
                    throw ValidationException::withMessages(["{$field}.reservation_id" => 'This reservation is not in this hotel.']);
                }

                if ($reservation->status !== 'Confirmed') {
                    throw ValidationException::withMessages(["{$field}.reservation_id" => 'Only confirmed reservations can be given a room here.']);
                }

                $roomId = (int) $assignment['room_id'];
                $this->assertCanTakeRoom($schedule, $rooms->get($roomId), $reservation, (string) $reservation->check_in_date, $businessDate, "{$field}.room_id");
                $schedule->place($reservation, $roomId);
                $placed[(int) $reservation->id] = ['room_id' => $roomId];
            }

            BulkUpdate::byId('reservations', ['room_id' => 'bigint'], $placed, [
                'room_assigned_by_id' => $request->user()?->getKey(),
                'room_assigned_at' => now(),
                'updated_at' => now(),
            ]);

            return count($validated['assignments']);
        });

        $this->audit->record('reservation.rooms_assigned', null, ['count' => $assigned], $property);

        return response()->json(['data' => ['assigned' => $assigned]]);
    }

    /**
     * Puts a confirmed stay in a room of its booked type that is free for the rest of the stay. The caller holds the
     * property lock, so two desks cannot take the same room.
     *
     * @param  object  $stay  With id, room_type_id and check_out_date.
     * @param  string  $from  The first night the room has to be free.
     * @param  string  $field  The request field a refusal is reported on.
     */
    private function placeInRoom(Property $property, object $stay, int $roomId, string $from, string $businessDate, string $field, ?int $userId): void
    {
        $schedule = RoomSchedule::load([$roomId], $from, (string) $stay->check_out_date);
        $this->assertCanTakeRoom($schedule, $this->rooms($property, [$roomId])->get($roomId), $stay, $from, $businessDate, $field);

        DB::table('reservations')->where('id', $stay->id)->update([
            'room_id' => $roomId,
            'room_assigned_by_id' => $userId,
            'room_assigned_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Rooms of this hotel, by id.
     *
     * @param  list<int|string>  $ids
     * @return Collection<int, object>
     */
    private function rooms(Property $property, array $ids): Collection
    {
        return DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->whereIn('id', $ids)
            ->get(['id', 'room_type_id', 'housekeeping_status'])
            ->keyBy('id');
    }

    /**
     * Refuses a room that is not this hotel's, not of the booked type, out of order or taken on those nights.
     */
    private function assertCanTakeRoom(RoomSchedule $schedule, ?object $room, object $stay, string $from, string $businessDate, string $field): void
    {
        if ($room === null) {
            throw ValidationException::withMessages([$field => 'This room is not in this hotel.']);
        }

        if ((int) $room->room_type_id !== (int) $stay->room_type_id) {
            throw ValidationException::withMessages([$field => 'That room is not of the type booked.']);
        }

        if ($room->housekeeping_status === 'Out of Order') {
            throw ValidationException::withMessages([$field => 'That room is out of order.']);
        }

        if (! $schedule->isFree((int) $room->id, $from, (string) $stay->check_out_date, (int) $stay->id, $businessDate)) {
            throw ValidationException::withMessages([$field => 'That room is taken on those dates, or its guest has not checked out yet.']);
        }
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
            // The times given at booking follow, so a cleared time does not come back from them.
            'arrival_time' => $validated['planned_check_in_time'] ?? null,
            'departure_time' => $validated['planned_check_out_time'] ?? null,
            'updated_at' => now(),
        ]);

        return response()->json(['data' => [
            'planned_check_in' => $validated['planned_check_in_time'] ?? null,
            'planned_check_out' => $validated['planned_check_out_time'] ?? null,
        ]]);
    }

    /**
     * Checks a confirmed guest in. The stay needs a room, its arrival date must not be after the business date, and the
     * main guest needs an ID on file or a recorded reason for not having one.
     */
    public function checkIn(Request $request, Property $property, int $reservation): JsonResponse
    {
        return DB::transaction(function () use ($request, $property, $reservation): JsonResponse {
            // Exclusive lock: check-in changes the room, so it cannot overlap another room change or the audit.
            $this->businessDate->lockForClose($property);

            return $this->checkInLocked($request, $property, $reservation);
        });
    }

    private function checkInLocked(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            // The room picked during check-in. Left out, the guest keeps the room already assigned.
            'room_id' => ['nullable', 'integer'],
            'id_waiver_reason' => ['nullable', 'string', 'max:255'],
            'identity' => ['sometimes', 'array'],
            ...StayGuests::identityRules('identity.'),
            ...StayGuests::occupantRules('sometimes'),
            ...CardSignature::rules('sometimes'),
        ], [
            'occupants.*.full_name.required' => 'Enter a name for every guest you added.',
        ], ['identity.email' => 'email', 'identity.phone' => 'phone', 'identity.id_number' => 'ID number', 'occupants.*.age' => 'age', 'occupants.*.id_number' => 'ID number']);

        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'room_id', 'check_in_date', 'guest_id', 'guest_name', 'room_type_id', 'adults', 'check_out_date']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        if ($record->status !== 'Confirmed') {
            throw ValidationException::withMessages(['status' => 'Only confirmed reservations can check in.']);
        }

        $businessDate = $this->businessDate->current($property)->toDateString();
        $picked = isset($validated['room_id']) ? (int) $validated['room_id'] : null;

        if ($picked !== null && $picked !== (int) $record->room_id) {
            // A late arrival only needs the room from tonight, as the list of free rooms says.
            $this->placeInRoom($property, $record, $picked, max($businessDate, (string) $record->check_in_date), $businessDate, 'room_id', $request->user()?->getKey());
            $record->room_id = $picked;
        }

        if ($record->room_id === null) {
            throw ValidationException::withMessages(['room_id' => 'Assign a room before check-in.']);
        }

        $room = DB::table('rooms')->where('id', $record->room_id)->first(['room_number', 'housekeeping_status']);

        if ($room !== null && RoomReadiness::blocksCheckIn($room->housekeeping_status)) {
            throw ValidationException::withMessages([
                'room_id' => "Room {$room->room_number} is {$room->housekeeping_status}. Ask housekeeping to clean it, or move the guest before check-in.",
            ]);
        }

        if ($record->check_in_date > $businessDate) {
            throw ValidationException::withMessages(['check_in_date' => "This stay arrives on {$record->check_in_date}, after the business date."]);
        }

        if (RoomOccupancy::occupiedRooms([$record->room_id], [$record->id])->isNotEmpty()) {
            throw ValidationException::withMessages([
                'room_id' => "Room {$room?->room_number} still has a guest checked in. Check that guest out or move this guest to another room first.",
            ]);
        }

        // The guests typed in during check-in are saved with it: if anything here is refused, none of it is kept.
        if (isset($validated['identity']) && ($record->guest_id !== null || array_filter($validated['identity']) !== [])) {
            $this->guests->saveIdentity($property, $record, $validated['identity']);
        }

        if (isset($validated['occupants'])) {
            $this->guests->saveOccupants($record, $validated['occupants']);
        }

        if (isset($validated['signature'])) {
            $this->cardSignature->save($property, $record, $validated['signature'], $request->user()?->getKey());
        }

        $this->idWaiver->check($property, collect([$record]), $validated['id_waiver_reason'] ?? null, $request->user()?->getKey(), StayGuests::othersWithoutId($record));

        DB::table('reservations')->where('id', $record->id)->update([
            'status' => 'Checked In',
            'actual_check_in' => now(),
            'checked_in_at' => now(),
            'checked_in_by_id' => $request->user()?->getKey(),
            'updated_at' => now(),
        ]);

        DB::table('rooms')->where('id', $record->room_id)->update(['occupancy_status' => 'Occupied', 'updated_at' => now()]);

        ArrivalQueue::end([$record->id]);

        $this->audit->record('reservation.checked_in', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => (int) $record->id, 'status' => 'Checked In']]);
    }

    /**
     * Marks a confirmed booking whose arrival date has passed as a no-show. Fees and charges are not handled here.
     */
    public function markNoShow(Request $request, Property $property, int $reservation, NoShows $noShows): JsonResponse
    {
        $validated = $request->validate([
            'quote_token' => ['nullable', 'string', 'max:128'],
            'override_fee' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,2'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'note' => ['nullable', 'string', 'max:2000'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        return response()->json(['data' => $noShows->mark($property, $reservation, [
            ...$validated,
            'key' => $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null),
        ], $request->user())]);
    }

    /**
     * One reservation with its guest, room, billing, security deposit, booking file and confirmation document.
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
                'reservations.planned_check_in_time', 'reservations.planned_check_out_time', 'reservations.arrival_time', 'reservations.departure_time', 'reservations.guest_id',
                'room_types.room_type_name', 'rooms.room_number', 'guests.phone', 'guests.email', 'vip_levels.name as vip_level',
                'guests.id_number', 'guests.nationality', 'guests.id_type',
                'reservations.room_charges_allowed', 'rooms.housekeeping_status',
                'reservations.discount_amount', 'reservations.advance_paid', 'reservations.payment_arrangement',
                'reservations.special_requests_guaranteed', 'reservations.special_requests_reviewed_at',
                'reservations.guest_history_reviewed_at',
                'reservations.revision', 'reservations.room_type_id', 'reservations.rate_plan_id',
                'reservations.guarantee_type', 'reservations.guarantee_reference', 'reservations.no_show_fee',
                'reservations.company_id', 'reservations.travel_agent_id', 'reservations.room_id',
            ]);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        $instructions = DB::table('stay_instructions')
            ->where('reservation_id', $record->id)
            ->orderBy('id')
            ->get(['id', 'department', 'instruction', 'status']);

        $stays = $record->guest_id === null ? 1 : DB::table('reservations')
            ->where('guest_id', $record->guest_id)
            ->whereNotIn('status', RoomAvailability::NOT_HOLDING)
            ->count();

        $folio = DB::table('folios')->where('reservation_id', $record->id)->first(['id', 'code', 'grand_total', 'payments_total', 'balance']);

        $nights = max((int) $record->nights, 1);

        $confirmations = DB::table('reservation_confirmations')
            ->leftJoin('users', 'users.id', '=', 'reservation_confirmations.confirmed_by_id')
            ->where('reservation_confirmations.reservation_id', $record->id)
            ->orderByDesc('reservation_confirmations.confirmed_at')
            ->orderByDesc('reservation_confirmations.id')
            ->get(['reservation_confirmations.method', 'reservation_confirmations.confirmed_at', 'reservation_confirmations.note', 'users.name as by']);

        $file = BookingFile::forReservations($property, [(int) $record->id])[(int) $record->id] ?? null;

        return response()->json(['data' => [
            'id' => (int) $record->id,
            'ref' => (string) $record->code,
            'status' => (string) $record->status,
            'revision' => (int) $record->revision,
            'room_type_id' => (int) $record->room_type_id,
            'rate_plan_id' => $record->rate_plan_id === null ? null : (int) $record->rate_plan_id,
            'guarantee' => $record->guarantee_type === null ? null : ['type' => (string) $record->guarantee_type, 'reference' => $record->guarantee_reference],
            'no_show_fee' => $record->no_show_fee === null ? null : round((float) $record->no_show_fee, 2),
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
                // Another guest is still checked in to the assigned room, so this one cannot move in yet.
                'occupied' => $record->room_id !== null && RoomOccupancy::occupiedRooms([$record->room_id], [$record->id])->isNotEmpty(),
                'capacity' => RoomCapacity::of((int) $record->room_type_id),
            ],
            'stay' => [
                'arrival' => (string) $record->check_in_date,
                'departure' => (string) $record->check_out_date,
                // Check-in is refused until the business date reaches the arrival.
                'arrives_later' => (string) $record->check_in_date > $this->businessDate->current($property)->toDateString(),
                'nights' => (int) $record->nights,
                'adults' => (int) $record->adults,
                'children' => (int) ($record->children ?? 0),
                'rate_per_night' => round((float) $record->amount_before_tax / $nights, 2),
                'planned_check_in' => self::clock($record->planned_check_in_time ?? $record->arrival_time),
                'planned_check_out' => self::clock($record->planned_check_out_time ?? $record->departure_time),
            ],
            'special_requests' => $record->special_requests,
            'special_requests_guaranteed' => (bool) $record->special_requests_guaranteed,
            'special_requests_reviewed' => $record->special_requests_reviewed_at !== null,
            'guest_history_reviewed' => $record->guest_history_reviewed_at !== null,
            'payment' => [
                'arrangement' => $record->payment_arrangement,
                'advance' => round((float) $record->advance_paid, 2),
                'balance' => round((float) $record->amount_after_tax - (float) $record->advance_paid, 2),
            ],
            'booking_file' => $file,
            'confirmations' => $confirmations->map(fn (object $confirmation): array => [
                'method' => (string) $confirmation->method,
                'confirmed_at' => (string) $confirmation->confirmed_at,
                'by' => $confirmation->by,
                'note' => $confirmation->note,
            ])->values()->all(),
            'document' => $this->confirmationDocument($property, $record),
            'id_on_file' => filled($record->id_number),
            'id_waiver' => IdWaiver::latest((int) $record->id),
            'card_signature' => CardSignature::latest((int) $record->id),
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
            // Set while a guest in house has no room night on the bill, which check-out has to settle.
            'room_night_due' => ($night = $record->status === 'Checked In' ? $this->uncharged->nightDue((int) $record->id) : null) === null ? null : ['date' => $night['date'], 'total' => $night['total']],
            'payer' => $this->payers->summary($record),
            'security_deposit' => $this->deposits->summary($property, $record),
        ]]);
    }

    /**
     * The booking confirmation document: what the guest is told about the stay. It is not a receipt or an invoice.
     *
     * @return array<string, mixed>
     */
    private function confirmationDocument(Property $property, object $record): array
    {
        $rates = DB::table('reservation_night_rates')
            ->where('reservation_id', $record->id)
            ->orderBy('idx')
            ->get(['stay_date', 'rate']);

        return [
            'property' => [
                'name' => $property->property_name,
                'address' => collect([$property->address_line, $property->city, $property->state, $property->country, $property->pincode])
                    ->filter()
                    ->implode(', '),
            ],
            'confirmation_number' => (string) $record->code,
            'guest' => [
                'name' => (string) $record->guest_name,
                'phone' => $record->phone,
                'email' => $record->email,
            ],
            'arrival' => (string) $record->check_in_date,
            'departure' => (string) $record->check_out_date,
            'check_in_time' => substr((string) $property->checkin_time, 0, 5),
            'check_out_time' => substr((string) $property->checkout_time, 0, 5),
            'room' => [
                'type' => (string) $record->room_type_name,
                'quantity' => 1,
                'adults' => (int) $record->adults,
                'children' => (int) ($record->children ?? 0),
            ],
            'nightly_rates' => $rates->map(fn (object $night): array => [
                'date' => (string) $night->stay_date,
                'rate' => round((float) $night->rate, 2),
            ])->values()->all(),
            'taxes' => round((float) $record->tax_amount, 2),
            'discount' => round((float) ($record->discount_amount ?? 0), 2),
            'total' => round((float) $record->amount_after_tax, 2),
            'advance_paid' => round((float) $record->advance_paid, 2),
            'balance' => round((float) $record->amount_after_tax - (float) $record->advance_paid, 2),
            'special_requests' => $record->special_requests,
            'special_requests_note' => $record->special_requests_guaranteed
                ? 'Confirmed by the hotel.'
                : 'Subject to availability unless confirmed by the hotel.',
            'conditions' => BookingFile::DEFAULT_CONDITIONS,
            'issued_by' => auth()->user()?->name,
            'issued_on' => $this->businessDate->current($property)->toDateString(),
        ];
    }

    /**
     * Saves the special requests of a stay, with the staff review that says they were checked.
     *
     * Changing the text clears an earlier review unless the same request marks it reviewed again.
     */
    public function updateSpecialRequests(Request $request, Property $property, int $reservation): JsonResponse
    {
        $request->merge(['special_requests' => BookingFile::normaliseRequests($request->input('special_requests'))]);

        $validated = $request->validate([
            'special_requests' => ['nullable', 'string', 'max:2000'],
            'reviewed' => ['sometimes', 'boolean'],
            'guaranteed' => ['sometimes', 'boolean'],
        ]);

        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'special_requests', 'special_requests_reviewed_at']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        $text = $validated['special_requests'] ?? null;
        $changed = $text !== $record->special_requests;
        $reviewed = (bool) ($validated['reviewed'] ?? false);

        $update = ['special_requests' => $text, 'updated_at' => now()];

        if ($reviewed) {
            $update['special_requests_reviewed_at'] = now();
            $update['special_requests_reviewed_by_id'] = $request->user()?->getKey();
        } elseif ($changed) {
            $update['special_requests_reviewed_at'] = null;
            $update['special_requests_reviewed_by_id'] = null;
        }

        if (array_key_exists('guaranteed', $validated)) {
            $update['special_requests_guaranteed'] = (bool) $validated['guaranteed'];
        }

        DB::table('reservations')->where('id', $record->id)->update($update);

        if ($changed || $reviewed) {
            $this->audit->record('reservation.special_requests_updated', null, ['changed' => $changed, 'reviewed' => $reviewed], $property);
        }

        $isReviewed = $reviewed || (! $changed && $record->special_requests_reviewed_at !== null);

        return response()->json(['data' => ['special_requests' => $text, 'reviewed' => $isReviewed]]);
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
     * Checks an in-house guest out. The folio must be settled and any held security deposit returned or applied.
     * What the desk did to the bill during the check-out comes as actions, and is saved with it or not at all.
     */
    public function checkOut(Request $request, Property $property, int $reservation, CheckOutActions $actions): JsonResponse
    {
        $validated = $request->validate(CheckOutActions::rules());

        return DB::transaction(function () use ($request, $property, $reservation, $actions, $validated): JsonResponse {
            // Exclusive lock: check-out changes the room and the folio, so it cannot overlap the audit.
            $this->businessDate->lockForClose($property);
            // Before the actions, so a check-out sent twice says so instead of failing on the closed bill.
            $this->assertCheckedIn($this->findReservation($property, $reservation));
            $actions->run($request, $property, $reservation, $validated['actions'] ?? []);

            return $this->checkOutLocked($request, $property, $reservation);
        });
    }

    /**
     * The stay as it would be after these check-out actions. They run for real and are then undone, so the desk sees
     * the exact bill, or the reason an action is refused, and nothing is saved.
     */
    public function previewCheckOut(Request $request, Property $property, int $reservation, CheckOutActions $actions): JsonResponse
    {
        $validated = $request->validate(CheckOutActions::rules());

        DB::beginTransaction();

        try {
            $this->businessDate->lockForClose($property);
            $this->assertCheckedIn($this->findReservation($property, $reservation));
            $actions->run($request, $property, $reservation, $validated['actions'] ?? []);

            return $this->show($property, $reservation);
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Charges the first night of a stay that has no room night on its bill, so the guest can pay it and check out.
     */
    public function chargeRoomNight(Request $request, Property $property, int $reservation): JsonResponse
    {
        $record = $this->findReservation($property, $reservation);
        $chargeId = DB::transaction(fn (): int => $this->uncharged->charge($property, $reservation, $request->user()?->getKey()));

        $this->audit->record('reservation.room_night_charged', null, ['code' => $record->code, 'charge_id' => $chargeId], $property);

        return response()->json(['data' => ['charge_id' => $chargeId]], Response::HTTP_CREATED);
    }

    /** A stored time as 15:30. Older bookings only have the time given at booking, so callers fall back to it. */
    private static function clock(?string $time): ?string
    {
        return blank($time) ? null : substr($time, 0, 5);
    }

    private function assertCheckedIn(object $record): void
    {
        if ($record->status !== 'Checked In') {
            throw ValidationException::withMessages(['status' => $record->status === 'Checked Out'
                ? 'This guest is already checked out.'
                : 'Only guests who are checked in can check out.']);
        }
    }

    private function checkOutLocked(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate(['no_room_charge_reason' => ['nullable', 'string', 'max:255']]);
        $record = $this->findReservation($property, $reservation);
        $this->assertCheckedIn($record);

        $folioId = DB::table('folios')->where('reservation_id', $reservation)->value('id');
        $folio = $folioId === null ? null : $this->ledger->lockFolio($property, (int) $folioId);
        $noChargeReason = $this->noRoomChargeReason($request, $reservation, $validated['no_room_charge_reason'] ?? null);

        // A company or travel agent takes the room, so the guest only settles what is left.
        if ($folio !== null && $this->payers->dueFromGuest($folio) > 0) {
            throw ValidationException::withMessages(['balance' => 'Settle the folio balance before check-out.']);
        }

        $deposit = DB::table('security_deposits')->where('reservation_id', $reservation)->value('id');

        if ($deposit !== null && $this->deposits->heldCents((int) $deposit) > 0) {
            throw ValidationException::withMessages(['security_deposit' => 'Refund the security deposit, or put it toward the bill, before check-out.']);
        }

        $billed = $folio === null ? null : $this->payers->bill($property, $folio, $request->user()?->getKey());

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

        if ($billed !== null) {
            $this->audit->record('folio.billed_to_account', null, ['folio' => $folio->code, ...$billed], $property);
        }

        if ($noChargeReason !== null) {
            $this->history->record($property, $reservation, 'room_charge_waived', null, null, ['reason' => $noChargeReason, 'user_id' => $request->user()?->getKey()]);
            $this->audit->record('reservation.room_charge_waived', null, ['code' => $record->code, 'reason' => $noChargeReason], $property);
        }

        $this->audit->record('reservation.checked_out', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id' => $reservation, 'status' => 'Checked Out']]);
    }

    /**
     * A stay with no room night on its bill needs a supervisor's reason to leave. Null when the stay was charged.
     */
    private function noRoomChargeReason(Request $request, int $reservation, ?string $reason): ?string
    {
        if ($this->uncharged->nightDue($reservation) === null) {
            return null;
        }

        if (blank($reason)) {
            throw ValidationException::withMessages(['room_night' => 'No room night has been charged for this stay. Charge the first night, or have a supervisor record why there is no charge.']);
        }

        abort_unless((bool) $request->user()?->hasPermission('folio.waive_room_charge'), Response::HTTP_FORBIDDEN, 'Only a supervisor can check a guest out with no room night charged.');

        return $reason;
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
        return $this->rowLists($query)[0];
    }

    /**
     * Several lists at once, with the folios of all of them read in a single query.
     *
     * @return list<list<array<string, mixed>>>
     */
    private function rowLists(Builder ...$queries): array
    {
        $lists = array_map(fn (Builder $query): Collection => $query->get(), array_values($queries));
        $reservationIds = collect($lists)->flatMap(fn (Collection $rows): Collection => $rows->pluck('id'))->unique()->values();

        // What each guest owes is the folio balance less what a company or travel agent pays, as check-out shows it.
        $balances = [];
        // A balance of zero is not "paid" while nothing has been charged or paid yet.
        $started = [];
        // Before arrival no room night is on the folio yet, so what is left to pay comes from the booked price.
        $toPay = [];
        $upcoming = collect($lists)->flatten(1)->whereIn('status', self::ARRIVING)->keyBy('id');

        $folios = DB::table('folios')->whereIn('reservation_id', $reservationIds)->get();
        $amounts = $this->payers->amounts($folios->pluck('id'));

        foreach ($folios as $folio) {
            if ($upcoming->has((int) $folio->reservation_id)) {
                $toPay[(int) $folio->reservation_id] = $this->payers->leftToPay($folio, $upcoming->get((int) $folio->reservation_id), $amounts[(int) $folio->id]);
            }

            $balances[(int) $folio->reservation_id] = ($balances[(int) $folio->reservation_id] ?? 0) + $this->payers->dueFromGuest($folio, $amounts[(int) $folio->id]);
            $started[(int) $folio->reservation_id] = ($started[(int) $folio->reservation_id] ?? false) || (float) $folio->grand_total != 0 || (float) $folio->payments_total != 0;
        }

        return array_map(fn (Collection $rows): array => $rows->map(fn (object $row): array => $this->row($row) + [
            'balance' => isset($balances[(int) $row->id]) ? Money::float($balances[(int) $row->id]) : null,
            'bill_empty' => ! ($started[(int) $row->id] ?? false),
            'to_pay' => match (true) {
                isset($toPay[(int) $row->id]) => Money::float($toPay[(int) $row->id]),
                $upcoming->has((int) $row->id) => Money::float(max(0, Money::cents($row->amount_after_tax) - Money::cents($row->advance_paid))),
                default => null,
            },
        ])->values()->all(), $lists);
    }

    /**
     * The room is the room number, or the room type while no room is assigned. room_number and room_type give the two apart.
     *
     * @return array{id: int, ref: string, guest: string, room: string, room_number: ?string, room_type: string, arrival: string, departure: string, status: string, type: string, source: string, total: float, advance: float, adults: int, planned_check_in: ?string, planned_check_out: ?string}
     */
    private function row(object $row): array
    {
        return [
            'planned_check_in' => self::clock($row->planned_check_in_time ?? $row->arrival_time),
            'planned_check_out' => self::clock($row->planned_check_out_time ?? $row->departure_time),
            'id' => (int) $row->id,
            'ref' => (string) $row->code,
            'guest' => (string) ($row->guest_name ?? ''),
            'room' => (string) ($row->room_number ?? $row->room_type_name),
            'room_number' => $row->room_number !== null ? (string) $row->room_number : null,
            'room_type' => (string) $row->room_type_name,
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
