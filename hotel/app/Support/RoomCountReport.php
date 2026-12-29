<?php

namespace App\Support;

use App\Models\Property;
use App\Support\Folio\Ledger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Room count and sales for one business date, rebuilt from the records the hotel keeps today.
 *
 * Read only: nothing is written. Room state history is not stored, so a closed date is reconstructed from
 * reservations, room blocks and folio rows, and current room statuses are used only for the open business date.
 * Money is summed in integer cents and converted back once.
 */
final class RoomCountReport
{
    /** Statuses of guests due to arrive and not yet in house. */
    private const ARRIVING = ['Confirmed', 'Pending Payment', 'Held', 'Requested'];

    /** Statuses of stays that were in house at some point. */
    private const STAYED = ['Checked In', 'Checked Out'];

    /** Market segments whose rooms are not sold, so they are left out of ADR. */
    private const NOT_SOLD = ['Complimentary', 'House Use'];

    /** Folio rows that adjust a room's rate. They are shown apart from posted room revenue. */
    private const ADJUSTMENT_TYPES = ['Rate Adjustment', 'Discount', 'Allowance'];

    /**
     * Credits that settle a folio, net of refunds and corrections: the folio ledger's own list. Security deposits held
     * apart are not payments of charges until they are applied to the bill.
     */
    private const PAYMENT_KINDS = Ledger::CREDIT_KINDS;

    /** The date the hotel is on today. A date before it is closed; the open date is the one that can still change. */
    public static function openDate(Property $property): string
    {
        return $property->business_date !== null
            ? CarbonImmutable::instance($property->business_date)->toDateString()
            : CarbonImmutable::now($property->timezone ?: 'UTC')->toDateString();
    }

    /**
     * @return array<string, mixed>
     */
    public function build(Property $property, string $date): array
    {
        $isOpen = $date === self::openDate($property);
        $discrepancies = [];

        $stays = $this->stays($property, $date);
        $stayIds = $stays->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();

        $postings = $this->postedRoomCharges($property, $date);
        $adjustments = $this->roomAdjustments($property, $date);
        $payments = $this->payments($property, $date);
        $charges = $this->chargesToDate($property, $date);
        $companies = $this->billedCompanies($property, $stayIds);
        $nightRates = $this->nightRates($stayIds, $date);

        $rooms = $this->rooms($property);
        $blocks = $this->activeBlocks($property, $date);

        $guestRooms = [];
        $houseRooms = [];
        $roomStays = [];
        $rows = [];
        $projectedCents = 0;
        $soldCents = 0;
        $soldRoomIds = [];
        $hasMissing = false;

        foreach ($stays as $stay) {
            $id = (int) $stay->id;
            $roomId = $stay->room_id !== null ? (int) $stay->room_id : null;
            $departure = self::dateOf($stay->check_out_business_date) ?? self::dateOf($stay->check_out_date);
            $occupiesNight = $departure > $date;
            $nightly = RoomNight::nightly($stay, $nightRates[$id] ?? null);
            $posted = $postings[$id] ?? null;
            $postedCents = $posted['cents'] ?? 0;
            $rowProjectedCents = 0;

            if ($posted !== null && $posted['total'] > 0) {
                $status = 'posted';
            } elseif ($occupiesNight && $isOpen) {
                $status = 'projected';
                $rowProjectedCents = self::cents($nightly['amount']);
            } elseif ($occupiesNight) {
                $status = 'missing';
                $hasMissing = true;
                $discrepancies[] = $this->discrepancy('missing_room_charge', "{$stay->code} in room ".($stay->room_number ?? '—')." has no room charge for {$date}.", $stay->room_number);
            } else {
                $status = 'none';
            }

            $projectedCents += $rowProjectedCents;
            $rowRevenueCents = $status === 'posted' ? $postedCents : $rowProjectedCents;

            if ($occupiesNight && $roomId !== null) {
                $roomStays[$roomId][] = (string) $stay->code;

                if ($stay->market_segment === 'House Use') {
                    $houseRooms[$roomId] = true;
                } else {
                    $guestRooms[$roomId] = true;
                }
            }

            if ($occupiesNight && in_array($status, ['posted', 'projected'], true) && ! in_array($stay->market_segment, self::NOT_SOLD, true) && $roomId !== null) {
                $soldCents += $rowRevenueCents;
                $soldRoomIds[$roomId] = true;
            }

            if ($stay->status === 'Checked In' && $roomId === null) {
                $discrepancies[] = $this->discrepancy('checked_in_no_room', "{$stay->code} is checked in with no room assigned.", null);
            }

            $paid = $payments[$id] ?? ['cents' => 0, 'modes' => []];
            $charged = $charges[$id] ?? 0;
            $balance = $charged - $paid['cents'];

            $rows[] = [
                'room' => $stay->room_number !== null ? (string) $stay->room_number : null,
                'room_type' => (string) ($stay->room_type_name ?? ''),
                'reservation' => (string) $stay->code,
                'guest' => (string) ($stay->guest_name ?? ''),
                'market_segment' => $stay->market_segment,
                'pax' => (int) $stay->adults + (int) $stay->children,
                'check_in' => self::dateOf($stay->check_in_date),
                'check_out' => $departure,
                'departed' => $stay->status === 'Checked Out' || $stay->actual_check_out !== null,
                'departs_on_date' => $departure === $date,
                'rate' => $occupiesNight ? $nightly['amount'] : null,
                'posted' => self::money($postedCents),
                'posted_total' => self::money($posted['total'] ?? 0),
                'projected' => self::money($rowProjectedCents),
                'status' => $status,
                'payments' => array_map(
                    fn (string $mode, int $cents): array => ['mode' => $mode, 'amount' => self::money($cents)],
                    array_keys($paid['modes']),
                    array_values($paid['modes']),
                ),
                'paid' => self::money($paid['cents']),
                'settlement' => $this->settlement($charged, $paid['cents'], $balance),
                'billed_to' => $companies[$id] ?? null,
            ];
        }

        $rows = $this->sortByRoom($rows);

        // Posted room charges that do not match a stay on this date are shown as discrepancies, never dropped.
        foreach ($postings as $reservationId => $posted) {
            if (! in_array($reservationId, $stayIds, true) && $posted['total'] !== 0) {
                $discrepancies[] = $this->discrepancy('posted_without_stay', self::money($posted['total']).' of room charges posted for '.$date.' do not match a stay on this date.', null);
            }
        }

        $duplicateRooms = array_filter($roomStays, fn (array $codes): bool => count($codes) > 1);
        foreach ($duplicateRooms as $roomId => $codes) {
            $discrepancies[] = $this->discrepancy('duplicate_occupancy', 'Room '.($rooms[$roomId]->room_number ?? $roomId).' is held by '.implode(', ', $codes)." on {$date}. Counted once.", (string) ($rooms[$roomId]->room_number ?? ''));
        }

        $blockedRooms = $this->roomIdsOf($blocks, fn (object $block): bool => $block->reason !== 'House Use');
        $houseRooms += $this->roomIdsOf($blocks, fn (object $block): bool => $block->reason === 'House Use');

        foreach (array_intersect_key($guestRooms, $blockedRooms + $houseRooms) as $roomId => $_) {
            $discrepancies[] = $this->discrepancy('blocked_and_occupied', 'Room '.($rooms[$roomId]->room_number ?? $roomId)." is blocked and occupied on {$date}. Counted as occupied.", (string) ($rooms[$roomId]->room_number ?? ''));
        }

        $house = array_diff_key($houseRooms, $guestRooms);
        $blocked = array_diff_key($blockedRooms, $guestRooms + $house);
        $outOfOrder = $isOpen
            ? array_diff_key($this->outOfOrderRooms($rooms), $guestRooms + $house + $blocked)
            : null;

        $total = count($rooms);
        $occupiedCount = count($guestRooms);
        $houseCount = count($house);
        $blockedCount = count($blocked);
        $outOfOrderCount = $outOfOrder === null ? null : count($outOfOrder);
        $sellable = $total - $houseCount - $blockedCount - ($outOfOrderCount ?? 0);
        $vacant = $total - $occupiedCount - $houseCount - $blockedCount - ($outOfOrderCount ?? 0);

        $postedCentsAll = $this->sumCents($postings, 'cents');
        $postedTaxAll = $this->sumCents($postings, 'tax');
        $postedTotalAll = $this->sumCents($postings, 'total');
        $adjustmentCents = $this->sumCents($adjustments, 'total');
        $estimatedCents = $postedCentsAll + $projectedCents;

        $soldCount = count($soldRoomIds);

        return [
            'business_date' => $date,
            'business_date_state' => $isOpen ? 'open' : 'closed',
            'open_business_date' => self::openDate($property),
            'rows' => $rows,
            'revenue' => [
                'posted' => self::money($postedCentsAll),
                'projected' => self::money($projectedCents),
                'estimated_total' => self::money($estimatedCents),
                'posted_tax' => self::money($postedTaxAll),
                'posted_total' => self::money($postedTotalAll),
                'adjustments' => self::money($adjustmentCents),
            ],
            'inventory' => [
                'total_rooms' => $total,
                'occupied' => $occupiedCount,
                'vacant' => $vacant,
                'house_use' => $houseCount,
                'blocked' => $blockedCount,
                'out_of_order' => $outOfOrderCount,
                'sellable' => $sellable,
                'vacant_includes_out_of_order' => ! $isOpen,
            ],
            'availability' => $this->availability($rooms, $guestRooms, $house, $blocked, $outOfOrder),
            'activity' => $this->activity($property, $date, $isOpen),
            'metrics' => [
                'occupancy_pct' => $sellable > 0 ? round($occupiedCount / $sellable * 100, 1) : null,
                'adr' => $soldCount > 0 ? round($soldCents / $soldCount / 100, 2) : null,
                'revpar' => $sellable > 0 ? round($estimatedCents / 100 / $sellable, 2) : null,
                'adr_partial' => $hasMissing,
            ],
            'reconciliation' => $this->reconciliation($property, $date, $isOpen, $postedTotalAll, $discrepancies),
            'discrepancies' => $discrepancies,
            'limitations' => $this->limitations($isOpen),
        ];
    }

    /** Stays in house on the date, including a guest who leaves that day. */
    private function stays(Property $property, string $date): Collection
    {
        return DB::table('reservations')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->leftJoin('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->where('reservations.property_id', $property->getKey())
            ->whereIn('reservations.status', self::STAYED)
            ->where('reservations.check_in_date', '<=', $date)
            ->whereRaw('COALESCE(reservations.check_out_business_date, reservations.check_out_date) >= ?', [$date])
            ->orderBy('reservations.id')
            ->get([
                'reservations.id',
                'reservations.code',
                'reservations.status',
                'reservations.guest_name',
                'reservations.room_id',
                'rooms.room_number',
                'room_types.room_type_name',
                'reservations.adults',
                'reservations.children',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.check_out_business_date',
                'reservations.actual_check_out',
                'reservations.market_segment',
                'reservations.nights',
                'reservations.amount_before_tax',
                'reservations.tax_amount',
            ]);
    }

    /**
     * Posted room revenue for the date, keyed by reservation id (0 when the charge has no reservation).
     *
     * @return array<int, array{cents: int, tax: int, total: int}>
     */
    private function postedRoomCharges(Property $property, string $date): array
    {
        $postings = [];

        $rows = DB::table('folio_charges')
            ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_charges.charge_type', 'Room')
            ->where('folio_charges.stay_date', $date)
            ->whereNull('folio_charges.void_reason')
            ->whereNull('folio_charges.voided_by_id')
            // A voided charge is left out with its Void row; a reversal from a later day nets against it. Adjustments are shown apart.
            ->whereNotIn('folio_charges.entry_kind', ['Void', 'Adjustment'])
            ->groupBy('folio_charges.reservation_id')
            ->get([
                'folio_charges.reservation_id',
                DB::raw('SUM(folio_charges.amount) as amount'),
                DB::raw('SUM(folio_charges.gst_amount) as tax'),
                DB::raw('SUM(folio_charges.total) as total'),
            ]);

        foreach ($rows as $row) {
            $postings[(int) ($row->reservation_id ?? 0)] = [
                'cents' => self::cents($row->amount),
                'tax' => self::cents($row->tax),
                'total' => self::cents($row->total),
            ];
        }

        return $postings;
    }

    /**
     * Rate adjustments tied to the date, keyed by reservation id. Shown apart from posted room revenue.
     *
     * @return array<int, array{total: int}>
     */
    private function roomAdjustments(Property $property, string $date): array
    {
        $adjustments = [];

        $rows = DB::table('folio_charges')
            ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where(fn (Builder $kind) => $kind
                ->whereIn('folio_charges.charge_type', self::ADJUSTMENT_TYPES)
                ->orWhere(fn (Builder $room) => $room->where('folio_charges.charge_type', 'Room')->where('folio_charges.entry_kind', 'Adjustment')))
            ->where('folio_charges.stay_date', $date)
            ->whereNull('folio_charges.void_reason')
            ->whereNull('folio_charges.voided_by_id')
            ->where('folio_charges.entry_kind', '!=', 'Void')
            ->groupBy('folio_charges.reservation_id')
            ->get(['folio_charges.reservation_id', DB::raw('SUM(folio_charges.total) as total')]);

        foreach ($rows as $row) {
            $adjustments[(int) ($row->reservation_id ?? 0)] = ['total' => self::cents($row->total)];
        }

        return $adjustments;
    }

    /**
     * Payments posted on or before the date, by reservation, with the total and each mode's amount.
     *
     * @return array<int, array{cents: int, modes: array<string, int>}>
     */
    private function payments(Property $property, string $date): array
    {
        $payments = [];

        $rows = DB::table('folio_payments')
            ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_payments.posting_date', '<=', $date)
            ->whereIn('folio_payments.payment_kind', self::PAYMENT_KINDS)
            ->groupBy('folios.reservation_id', 'folio_payments.mode')
            ->get(['folios.reservation_id', 'folio_payments.mode', DB::raw('SUM(folio_payments.amount) as amount')]);

        foreach ($rows as $row) {
            $reservationId = (int) ($row->reservation_id ?? 0);
            $payments[$reservationId] ??= ['cents' => 0, 'modes' => []];
            $cents = self::cents($row->amount);
            $payments[$reservationId]['cents'] += $cents;
            $payments[$reservationId]['modes'][(string) $row->mode] = ($payments[$reservationId]['modes'][(string) $row->mode] ?? 0) + $cents;
        }

        return $payments;
    }

    /**
     * Room and other charges posted on or before the date, with tax, by reservation. Used for settlement status.
     *
     * @return array<int, int>
     */
    private function chargesToDate(Property $property, string $date): array
    {
        $charges = [];

        $rows = DB::table('folio_charges')
            ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_charges.posting_date', '<=', $date)
            ->whereNull('folio_charges.void_reason')
            ->whereNull('folio_charges.voided_by_id')
            ->groupBy('folios.reservation_id')
            ->get(['folios.reservation_id', DB::raw('SUM(folio_charges.total) as total')]);

        foreach ($rows as $row) {
            $charges[(int) ($row->reservation_id ?? 0)] = self::cents($row->total);
        }

        return $charges;
    }

    /**
     * The rate each stay pays on one date, keyed by reservation id. Stays without a row fall back to the average.
     *
     * @param  list<int>  $reservationIds
     * @return array<int, object>
     */
    private function nightRates(array $reservationIds, string $date): array
    {
        if ($reservationIds === []) {
            return [];
        }

        return DB::table('reservation_night_rates')
            ->whereIn('reservation_id', $reservationIds)
            ->where('stay_date', $date)
            ->get(['reservation_id', 'rate', 'gst_rate'])
            ->keyBy('reservation_id')
            ->all();
    }

    /**
     * Names for stays billed to a company or travel agent approved for billing. A link alone is not enough.
     *
     * @param  list<int>  $reservationIds
     * @return array<int, string>
     */
    private function billedCompanies(Property $property, array $reservationIds): array
    {
        if ($reservationIds === []) {
            return [];
        }

        $companies = [];

        $rows = DB::table('folios')
            ->leftJoin('corporate_accounts', fn ($join) => $join->on('corporate_accounts.id', '=', 'folios.billed_company_id')
                ->where('corporate_accounts.credit_allowed', true)->where('corporate_accounts.disabled', false))
            ->leftJoin('travel_agents', fn ($join) => $join->on('travel_agents.id', '=', 'folios.billed_travel_agent_id')
                ->where('travel_agents.credit_allowed', true)->where('travel_agents.disabled', false))
            ->where('folios.property_id', $property->getKey())
            ->whereIn('folios.reservation_id', $reservationIds)
            ->where(fn ($named) => $named->whereNotNull('corporate_accounts.id')->orWhereNotNull('travel_agents.id'))
            ->orderBy('folios.id')
            ->get(['folios.reservation_id', 'corporate_accounts.company_name', 'travel_agents.agent_name']);

        foreach ($rows as $row) {
            $companies[(int) $row->reservation_id] ??= 'Charge to '.($row->company_name ?? $row->agent_name);
        }

        return $companies;
    }

    /** @return Collection<int, object> */
    private function rooms(Property $property): Collection
    {
        return DB::table('rooms')
            ->join('room_types', 'room_types.id', '=', 'rooms.room_type_id')
            ->where('rooms.property_id', $property->getKey())
            ->orderBy('rooms.room_number')
            ->get(['rooms.id', 'rooms.room_number', 'rooms.housekeeping_status', 'room_types.room_type_name'])
            ->keyBy(fn (object $room): int => (int) $room->id);
    }

    /**
     * Room blocks in force on the date. A block released on or after that day was still in force on it.
     *
     * @return Collection<int, object>
     */
    private function activeBlocks(Property $property, string $date): Collection
    {
        $nextDay = CarbonImmutable::parse($date)->addDay()->toDateString();

        return DB::table('room_blocks')
            ->where('property_id', $property->getKey())
            ->where('from_date', '<=', $date)
            ->where('to_date', '>=', $date)
            ->where(fn (Builder $active) => $active
                ->where('block_status', 'Active')
                ->orWhere('released_on', '>=', $nextDay))
            ->get(['room_id', 'reason']);
    }

    /**
     * Room ids of the blocks that match.
     *
     * @param  Collection<int, object>  $blocks
     * @param  callable(object): bool  $matches
     * @return array<int, true>
     */
    private function roomIdsOf(Collection $blocks, callable $matches): array
    {
        $ids = [];

        foreach ($blocks as $block) {
            if ($matches($block)) {
                $ids[(int) $block->room_id] = true;
            }
        }

        return $ids;
    }

    /**
     * @param  Collection<int, object>  $rooms
     * @return array<int, true>
     */
    private function outOfOrderRooms(Collection $rooms): array
    {
        $ids = [];

        foreach ($rooms as $room) {
            if ($room->housekeeping_status === 'Out of Order') {
                $ids[(int) $room->id] = true;
            }
        }

        return $ids;
    }

    /**
     * Rooms by type: how many there are, how many are occupied and how many can be sold.
     *
     * @param  Collection<int, object>  $rooms
     * @param  array<int, true>  $guestRooms
     * @param  array<int, true>  $house
     * @param  array<int, true>  $blocked
     * @param  array<int, true>|null  $outOfOrder
     * @return list<array{room_type: string, inventory: int, occupied: int, sellable: int}>
     */
    private function availability(Collection $rooms, array $guestRooms, array $house, array $blocked, ?array $outOfOrder): array
    {
        $byType = [];

        foreach ($rooms as $roomId => $room) {
            $type = (string) $room->room_type_name;
            $byType[$type] ??= ['room_type' => $type, 'inventory' => 0, 'occupied' => 0, 'sellable' => 0];
            $byType[$type]['inventory']++;

            if (isset($guestRooms[$roomId])) {
                $byType[$type]['occupied']++;
            }

            $unavailable = isset($house[$roomId]) || isset($blocked[$roomId]) || isset($outOfOrder[$roomId]);

            if (! $unavailable) {
                $byType[$type]['sellable']++;
            }
        }

        return array_values($byType);
    }

    /**
     * Arrivals and departures, kept apart from room inventory.
     *
     * @return array{arrivals_due: int, arrived: int, departures_due: int, departed: int}
     */
    private function activity(Property $property, string $date, bool $isOpen): array
    {
        $reservations = DB::table('reservations')->where('property_id', $property->getKey());

        return [
            'arrivals_due' => (clone $reservations)->where('check_in_date', $date)->whereIn('status', self::ARRIVING)->count(),
            'arrived' => (clone $reservations)->where('check_in_date', $date)->whereIn('status', self::STAYED)->count(),
            'departures_due' => (clone $reservations)->where('status', 'Checked In')->whereRaw('COALESCE(check_out_business_date, check_out_date) = ?', [$date])->count(),
            'departed' => (clone $reservations)->where('status', 'Checked Out')->where('check_out_business_date', $date)->count(),
        ];
    }

    /**
     * Ties the report to the night audit run for a closed date. The open date has no run yet.
     *
     * @param  list<array<string, mixed>>  $discrepancies
     * @return array<string, mixed>
     */
    private function reconciliation(Property $property, string $date, bool $isOpen, int $postedTotalCents, array &$discrepancies): array
    {
        if ($isOpen) {
            return ['available' => false, 'note' => 'Available once the business date is closed.'];
        }

        $run = DB::table('night_audit_runs')
            ->where('property_id', $property->getKey())
            ->where('business_date', $date)
            ->where('status', '!=', 'Draft')
            ->first(['amount_posted']);

        $autoPostedCents = self::cents(
            DB::table('folio_charges')
                ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
                ->where('folios.property_id', $property->getKey())
                ->where('folio_charges.charge_type', 'Room')
                ->where('folio_charges.stay_date', $date)
                ->where('folio_charges.auto_posted', true)
                ->where('folio_charges.idempotency_key', 'like', 'room-night:%')
                ->sum('folio_charges.total'),
        );

        $auditCents = $run !== null ? self::cents($run->amount_posted) : null;
        $difference = $auditCents !== null ? $auditCents - $autoPostedCents : null;

        if ($run === null) {
            $discrepancies[] = $this->discrepancy('no_audit_run', "No night audit run is recorded for {$date}.", null);
        } elseif ($difference !== 0) {
            $discrepancies[] = $this->discrepancy('reconciliation_difference', 'Posted room revenue differs from the night audit run by '.self::money(abs($difference)).'.', null);
        }

        return [
            'available' => true,
            'audit_run' => $run !== null,
            'audit_amount' => $auditCents !== null ? self::money($auditCents) : null,
            'auto_posted' => self::money($autoPostedCents),
            'later_changes' => self::money($postedTotalCents - $autoPostedCents),
            'difference' => $difference !== null ? self::money($difference) : null,
        ];
    }

    /** @return list<string> */
    private function limitations(bool $isOpen): array
    {
        $limitations = [
            'Reconstructed from the records held today. This is not a stored snapshot, so later edits change the figures for a past date.',
            'A room transfer overwrites the reservation\'s room, so a moved guest appears in their current room for the whole stay.',
            'Rates and dates on a booking are kept as current values only. A later change shows for past dates too.',
            'Departures use the actual check-out business date where recorded, otherwise the booked check-out date.',
            'Payments and charges are counted only when posted on or before the date shown.',
        ];

        if (! $isOpen) {
            $limitations[] = 'Room cleaning and out-of-order status are not kept by date, so out-of-order rooms are not shown for a closed date.';
        }

        return $limitations;
    }

    /** @return array{type: string, message: string, room: string|null} */
    private function discrepancy(string $type, string $message, mixed $room): array
    {
        return ['type' => $type, 'message' => $message, 'room' => $room !== null ? (string) $room : null];
    }

    private function settlement(int $charged, int $paid, int $balance): string
    {
        if ($charged <= 0 && $paid <= 0) {
            return 'none';
        }

        if ($balance <= 0) {
            return 'paid';
        }

        return $paid <= 0 ? 'unpaid' : 'partial';
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<array<string, mixed>>
     */
    private function sortByRoom(array $rows): array
    {
        usort($rows, fn (array $a, array $b): int => strnatcmp((string) ($a['room'] ?? 'zzz'), (string) ($b['room'] ?? 'zzz')));

        return $rows;
    }

    /**
     * @param  array<int, array<string, int>>  $values
     */
    private function sumCents(array $values, string $key): int
    {
        return array_sum(array_column($values, $key));
    }

    private static function dateOf(mixed $value): ?string
    {
        return $value === null ? null : substr((string) $value, 0, 10);
    }

    private static function cents(mixed $value): int
    {
        return (int) round(((float) $value) * 100);
    }

    private static function money(int $cents): float
    {
        return round($cents / 100, 2);
    }
}
