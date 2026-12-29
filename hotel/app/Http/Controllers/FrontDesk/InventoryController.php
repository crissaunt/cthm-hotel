<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Pricing\RateEngine;
use App\Support\Pricing\RateRestrictions;
use App\Support\RoomAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The inventory grid: for each room type and each night, how many rooms are sold, blocked, still to be given a
 * room number and left to sell, with the nightly price of each rate plan and the rate restrictions on it. The Booking Calendar shows it whole;
 * the Room Plan uses its price and unassigned rows.
 *
 * It counts the way RoomAvailability does, so the grid and the booking check agree: rooms that are out of order are
 * not inventory, every reservation status outside NOT_HOLDING takes a room for each night of its stay, and an active
 * block takes its room for every night from its first to its last date. A guest still checked in after the departure
 * date keeps the room until the business date. A guest due out on the business date itself is not counted for
 * that night: the room is sold to whoever arrives, as the booking check counts it.
 *
 * Free can go below zero when more rooms are sold than the type has (an overbooking); the grid shows that number
 * rather than hiding it. Read only: nothing is held or booked here.
 */
class InventoryController extends Controller
{
    /** Most nights one request returns. */
    private const MAX_DAYS = 31;

    private const DEFAULT_DAYS = 14;

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly RateEngine $rates,
        private readonly RateRestrictions $restrictions,
    ) {}

    public function show(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'days' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_DAYS],
        ]);

        $businessDate = $this->businessDate->current($property)->toDateString();
        $from = CarbonImmutable::parse($validated['from'] ?? $businessDate);
        $count = (int) ($validated['days'] ?? self::DEFAULT_DAYS);
        $dates = [];

        for ($index = 0; $index < $count; $index++) {
            $dates[] = $from->addDays($index)->toDateString();
        }

        $start = $dates[0];
        $end = $from->addDays($count)->toDateString();
        // An overstay (departure already past) holds its room through the business date, so it counts on that night.
        $overstayEnd = CarbonImmutable::parse($businessDate)->addDay()->toDateString();

        $roomTypes = DB::table('room_types')
            ->where('property_id', $property->getKey())
            ->orderBy('room_type_name')
            ->get(['id', 'room_type_name', 'base_price', 'single_occupancy_price', 'base_occupancy', 'adults_capacity']);

        $rooms = DB::table('rooms')
            ->where('property_id', $property->getKey())
            ->get(['id', 'room_type_id', 'housekeeping_status']);

        $stays = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->whereNotIn('status', RoomAvailability::NOT_HOLDING)
            ->where('check_in_date', '<', $end)
            ->where(fn (Builder $overlap) => $overlap
                ->where('check_out_date', '>', $start)
                ->orWhere(fn (Builder $overstay) => $overstay->where('status', 'Checked In')->where('check_out_date', '<', $businessDate)))
            ->get(['room_type_id', 'room_id', 'status', 'check_in_date', 'check_out_date'])
            ->map(function (object $stay) use ($businessDate, $overstayEnd): object {
                $stay->check_in_date = substr((string) $stay->check_in_date, 0, 10);
                $stay->check_out_date = substr((string) $stay->check_out_date, 0, 10);

                if ($stay->status === 'Checked In' && $stay->check_out_date < $businessDate) {
                    $stay->check_out_date = $overstayEnd;
                }

                return $stay;
            });

        // Active blocks on rooms that are not out of order: an out-of-order room is already left out of the inventory.
        $blocks = DB::table('room_blocks')
            ->join('rooms', 'rooms.id', '=', 'room_blocks.room_id')
            ->where('room_blocks.property_id', $property->getKey())
            ->where('room_blocks.block_status', 'Active')
            ->where('room_blocks.from_date', '<', $end)
            ->where('room_blocks.to_date', '>=', $start)
            ->where(fn (Builder $query) => $query->whereNull('rooms.housekeeping_status')->orWhere('rooms.housekeeping_status', '!=', 'Out of Order'))
            ->get(['rooms.room_type_id', 'room_blocks.from_date', 'room_blocks.to_date'])
            ->map(function (object $block): object {
                $block->from_date = substr((string) $block->from_date, 0, 10);
                $block->to_date = substr((string) $block->to_date, 0, 10);

                return $block;
            });

        $plans = DB::table('rate_plans')
            ->where('property_id', $property->getKey())
            ->where('disabled', false)
            ->where(fn (Builder $nightly) => $nightly->whereNull('billing_basis')->orWhere('billing_basis', 'Nightly'))
            ->orderByDesc('is_default')
            ->orderBy('rate_plan_name')
            ->get(['id', 'rate_plan_name', 'code', 'is_default', 'modifier_type', 'modifier_value']);

        $rates = $this->rates->nightlyRates($property, $start, $end, $roomTypes, $plans);
        $rules = $this->restrictions->rules($property, $start, $end);

        $totals = array_fill_keys($dates, ['rooms' => 0, 'sold' => 0, 'blocked' => 0, 'unassigned' => 0]);
        $types = [];

        foreach ($roomTypes as $roomType) {
            $typeId = (int) $roomType->id;
            $typeRooms = $rooms->where('room_type_id', $typeId);
            $outOfOrder = $typeRooms->where('housekeeping_status', 'Out of Order')->count();
            $inventory = $typeRooms->count() - $outOfOrder;
            $typeStays = $stays->where('room_type_id', $typeId);
            $typeBlocks = $blocks->where('room_type_id', $typeId);
            $nights = [];

            foreach ($dates as $date) {
                $covering = $typeStays->filter(fn (object $stay): bool => $stay->check_in_date <= $date && $stay->check_out_date > $date);
                $sold = $covering->count();
                $unassigned = $covering->whereNull('room_id')->count();
                $blocked = $typeBlocks->filter(fn (object $block): bool => $block->from_date <= $date && $block->to_date >= $date)->count();

                $nights[] = [
                    'date' => $date,
                    'sold' => $sold,
                    'blocked' => $blocked,
                    'unassigned' => $unassigned,
                    'free' => $inventory - $sold - $blocked,
                ];

                $totals[$date]['rooms'] += $inventory;
                $totals[$date]['sold'] += $sold;
                $totals[$date]['blocked'] += $blocked;
                $totals[$date]['unassigned'] += $unassigned;
            }

            $types[] = [
                'id' => $typeId,
                'name' => (string) $roomType->room_type_name,
                'rooms' => $inventory,
                'out_of_order' => $outOfOrder,
                'nights' => $nights,
                'rates' => $this->rateRows($plans, $rates[$typeId] ?? [], $rules, $typeId),
            ];
        }

        return response()->json(['data' => [
            'from' => $start,
            'dates' => $dates,
            'business_date' => $businessDate,
            'currency' => $property->currency,
            'totals' => array_map(fn (string $date): array => [
                'date' => $date,
                'rooms' => $totals[$date]['rooms'],
                'sold' => $totals[$date]['sold'],
                'blocked' => $totals[$date]['blocked'],
                'unassigned' => $totals[$date]['unassigned'],
                'free' => $totals[$date]['rooms'] - $totals[$date]['sold'] - $totals[$date]['blocked'],
                // Occupancy = rooms sold ÷ rooms available (the rooms that are not out of order).
                'occupancy_pct' => $totals[$date]['rooms'] > 0 ? round($totals[$date]['sold'] / $totals[$date]['rooms'] * 100, 1) : null,
            ], $dates),
            'room_types' => $types,
        ]]);
    }

    /**
     * One row of nightly prices per open nightly rate plan, default first. With no plans, one row at the base price.
     * Each night says whether that plan is closed for sale, and lists the rules on it in words.
     *
     * @param  Collection<int, object>  $plans
     * @param  array<int, list<array{date: string, rate: float, season: string|null}>>  $rates  one room type's nights, by plan id
     * @param  Collection<int, object>  $rules
     * @return list<array{plan_id: int|null, name: string, code: string|null, is_default: bool, nights: list<array{date: string, rate: float, season: string|null, closed: bool, restrictions: list<string>}>}>
     */
    private function rateRows(Collection $plans, array $rates, Collection $rules, int $typeId): array
    {
        $nights = fn (?int $planId): array => array_map(
            fn (array $night): array => [...$night, ...$this->restrictions->onDate($rules, $typeId, $planId, $night['date'])],
            $rates[$planId ?? 0] ?? [],
        );

        if ($plans->isEmpty()) {
            return [[
                'plan_id' => null,
                'name' => 'Base rate',
                'code' => null,
                'is_default' => true,
                'nights' => $nights(null),
            ]];
        }

        return $plans->map(fn (object $plan): array => [
            'plan_id' => (int) $plan->id,
            'name' => (string) $plan->rate_plan_name,
            'code' => $plan->code,
            'is_default' => (bool) $plan->is_default,
            'nights' => $nights((int) $plan->id),
        ])->values()->all();
    }
}
