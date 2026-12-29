<?php

namespace App\Support\Pricing;

use App\Models\Property;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Prices a stay one night at a time. Order for each night: the room type's base price (single-occupancy price
 * for one adult when set), then the matching season, then the rate plan, then extra adults above the base
 * occupancy. Each night is rounded to 2 decimals and never goes below zero. Tax is the room type's tax on the total.
 *
 * Children, extra beds, the room levy, vouchers, and company and agent rates are not priced here. The quote lists
 * them in not_included, so the desk can tell the guest. Rate restrictions are checked by RateRestrictions.
 */
final class RateEngine
{
    /**
     * @param  RateBook|null  $book  Already read rates that cover these dates, for a page that prices several stays.
     * @return array{nights: int, lines: list<array{date: string, base: float, season: string|null, rate: float}>, before_tax: float, tax_percent: float, tax: float, total: float, rate_plan: array{id: int, name: string, code: string|null, cancellation_policy: string|null}|null, non_refundable: bool, not_included: list<string>}
     */
    public function quote(Property $property, int $roomTypeId, string $checkIn, string $checkOut, int $adults, int $children, ?int $ratePlanId, ?RateBook $book = null): array
    {
        $book ??= RateBook::load($property, $checkIn, $checkOut, $roomTypeId, $ratePlanId);
        $roomType = $book->roomType($roomTypeId);

        if ($roomType === null) {
            throw ValidationException::withMessages(['room_type_id' => 'Choose a room type of this hotel.']);
        }

        $plan = $book->plan($ratePlanId);

        if ($ratePlanId !== null && $plan === null) {
            throw ValidationException::withMessages(['rate_plan_id' => 'Choose an open nightly rate plan of this hotel.']);
        }

        $nights = (int) Carbon::parse($checkIn)->diffInDays(Carbon::parse($checkOut));

        $seasons = $book->seasons($roomTypeId, $checkIn, $checkOut);

        $lines = [];
        $nonRefundable = false;

        for ($index = 0; $index < $nights; $index++) {
            $date = Carbon::parse($checkIn)->addDays($index)->toDateString();
            $base = (float) $roomType->base_price;

            if ($adults === 1 && $roomType->single_occupancy_price !== null) {
                $base = (float) $roomType->single_occupancy_price;
            }

            $season = $this->seasonFor($seasons, $date, $nights, $roomTypeId);
            $rate = $season !== null ? $this->adjust($base, $season->adjustment_type, $season->adjustment_value) : $base;
            $rate = $plan !== null ? $this->adjust($rate, $plan->modifier_type, $plan->modifier_value) : $rate;

            $baseOccupancy = (int) ($roomType->base_occupancy ?? 2);
            if ($roomType->extra_adult_price !== null && $adults > $baseOccupancy) {
                $rate += ($adults - $baseOccupancy) * (float) $roomType->extra_adult_price;
            }

            $nonRefundable = $nonRefundable || ($season !== null && (bool) $season->non_refundable);

            $lines[] = [
                'date' => $date,
                'base' => round($base, 2),
                'season' => $season?->season_name,
                'rate' => round(max($rate, 0), 2),
            ];
        }

        $beforeTax = round(array_sum(array_column($lines, 'rate')), 2);
        $taxPercent = (float) ($roomType->tax_percent ?? 0);
        $tax = round($beforeTax * $taxPercent / 100, 2);

        return [
            'nights' => $nights,
            'lines' => $lines,
            'before_tax' => $beforeTax,
            'tax_percent' => $taxPercent,
            'tax' => $tax,
            'total' => round($beforeTax + $tax, 2),
            'rate_plan' => $plan === null ? null : [
                'id' => (int) $plan->id,
                'name' => (string) $plan->rate_plan_name,
                'code' => $plan->code,
                'cancellation_policy' => $plan->cancellation_policy,
            ],
            'non_refundable' => $nonRefundable,
            'not_included' => [...$this->notIncluded($roomType, $children, $book->hasLongStayDiscount($roomTypeId, $nights)), ...$this->seasonsMissed($seasons, $lines, $nights, $roomTypeId)],
        ];
    }

    /**
     * The price of each night from $from up to (not including) $until, before tax, for every room type of the hotel
     * under each of the given rate plans, as a one-night stay for the room type's base occupancy: the figure an
     * inventory grid shows. It applies the same base price, season and rate plan rules as quote(), so a one-night
     * booking on that date costs what the grid says. Seasons that need a longer stay do not apply to a one-night
     * price. With no plans, each room type has one entry, under key 0, at the base price.
     *
     * The whole grid takes one query, however many room types and plans the hotel has.
     *
     * @param  Collection<int, object>  $roomTypes  rows of room_types with id, base_price, single_occupancy_price, base_occupancy and adults_capacity
     * @param  Collection<int, object>  $plans  rows of rate_plans with id, modifier_type and modifier_value
     * @return array<int, array<int, list<array{date: string, rate: float, season: string|null}>>> by room type id, then plan id
     */
    public function nightlyRates(Property $property, string $from, string $until, Collection $roomTypes, Collection $plans): array
    {
        $seasons = DB::table('seasons')
            ->where('property_id', $property->getKey())
            ->where('disabled', false)
            ->where('start_date', '<', $until)
            ->where('end_date', '>=', $from)
            ->get();

        $rates = [];

        foreach ($roomTypes as $roomType) {
            $typeId = (int) $roomType->id;
            $adults = max(1, min((int) ($roomType->base_occupancy ?? 2), (int) ($roomType->adults_capacity ?? PHP_INT_MAX)));
            $base = $adults === 1 && $roomType->single_occupancy_price !== null
                ? (float) $roomType->single_occupancy_price
                : (float) $roomType->base_price;
            $typeSeasons = $seasons->filter(fn (object $season): bool => $season->room_type_id === null || (int) $season->room_type_id === $typeId);

            for ($date = Carbon::parse($from); $date->lt(Carbon::parse($until)); $date = $date->copy()->addDay()) {
                $day = $date->toDateString();
                $season = $this->seasonFor($typeSeasons, $day, 1, $typeId);
                $seasonal = $season !== null ? $this->adjust($base, $season->adjustment_type, $season->adjustment_value) : $base;

                foreach ($plans->isEmpty() ? [null] : $plans as $plan) {
                    $rate = $plan !== null ? $this->adjust($seasonal, $plan->modifier_type, $plan->modifier_value) : $seasonal;

                    $rates[$typeId][(int) ($plan->id ?? 0)][] = [
                        'date' => $day,
                        'rate' => round(max($rate, 0), 2),
                        'season' => $season?->season_name,
                    ];
                }
            }
        }

        return $rates;
    }

    /** The plan a stay with no plan named is priced with, or null when the hotel has no default. */
    public function defaultPlanId(Property $property): ?int
    {
        $id = self::openPlans($property)->where('is_default', true)->value('id');

        return $id === null ? null : (int) $id;
    }

    /** The plans a stay can be priced with: this hotel's, enabled and nightly. */
    public static function openPlans(Property $property): Builder
    {
        return DB::table('rate_plans')
            ->where('property_id', $property->getKey())
            ->where('disabled', false)
            ->where(fn (Builder $query) => $query->whereNull('billing_basis')->orWhere('billing_basis', 'Nightly'));
    }

    /**
     * The season for one night: the highest priority that matches the date, weekday and length of stay. Ties go to the newest.
     */
    private function seasonFor(Collection $seasons, string $date, int $nights, int $roomTypeId): ?object
    {
        $weekday = Carbon::parse($date)->format('D');

        return $seasons
            ->filter(function (object $season) use ($date, $nights, $weekday): bool {
                if ((string) $season->start_date > $date || (string) $season->end_date < $date) {
                    return false;
                }

                if ((int) ($season->minimum_nights ?? 0) > $nights) {
                    return false;
                }

                if ($season->days_of_week === null || trim((string) $season->days_of_week) === '') {
                    return true;
                }

                $days = array_map(fn (string $day): string => ucfirst(strtolower(substr(trim($day), 0, 3))), explode(',', (string) $season->days_of_week));

                return in_array($weekday, $days, true);
            })
            ->sortBy([['priority', 'desc'], ['id', 'desc']])
            ->first();
    }

    private function adjust(float $amount, ?string $type, ?float $value): float
    {
        if ($value === null) {
            return $amount;
        }

        return match ($type ?? 'Percent') {
            'Amount' => $amount + $value,
            'Absolute' => $value,
            default => $amount * (1 + $value / 100),
        };
    }

    /**
     * What this quote does not include, so the desk can say so to the guest.
     *
     * @return list<string>
     */
    private function notIncluded(object $roomType, int $children, bool $longStay): array
    {
        $notes = ['Vouchers and discount codes', 'Company and travel agent rates', 'Extra beds'];

        if ($children > 0) {
            $notes[] = 'Children are not priced (no ages are taken)';
        }

        if ($roomType->room_levy_amount !== null) {
            $notes[] = 'Room levy';
        }

        if ($longStay) {
            $notes[] = 'Long-stay discount';
        }

        return $notes;
    }

    /**
     * Seasons that would have priced a night of this stay if it were longer, so a missed season price is never silent.
     *
     * @param  list<array{date: string}>  $lines
     * @return list<string>
     */
    private function seasonsMissed(Collection $seasons, array $lines, int $nights, int $roomTypeId): array
    {
        $notes = [];

        foreach ($lines as $line) {
            $season = $this->seasonFor($seasons, $line['date'], PHP_INT_MAX, $roomTypeId);

            if ($season !== null && (int) ($season->minimum_nights ?? 0) > $nights) {
                $notes[] = "{$season->season_name} price not applied: needs {$season->minimum_nights} nights";
            }
        }

        return array_values(array_unique($notes));
    }
}
