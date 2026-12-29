<?php

namespace App\Support\Pricing;

use App\Models\Property;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Works out which rate restrictions a stay breaks. It only reports them: RestrictionOverride decides whether the
 * booking may go ahead.
 *
 * Stop-sell looks at every night of the stay, and the departure date is not a night. Closed to arrival, minimum nights
 * and maximum nights look at the arrival date; closed to departure looks at the departure date. A blank room type or
 * rate plan on a rule means all of them. A stay with no rate plan (a group or package booking) meets only the rules
 * that are for every plan.
 */
final class RateRestrictions
{
    /**
     * The enabled rules that touch these dates, both ends included. Load them once to check several stays.
     *
     * @return Collection<int, object>
     */
    public function rules(Property $property, string $from, string $until): Collection
    {
        return DB::table('rate_restrictions')
            ->where('property_id', $property->getKey())
            ->where('disabled', false)
            ->where('start_date', '<=', $until)
            ->where('end_date', '>=', $from)
            ->orderBy('id')
            ->get();
    }

    /**
     * @return list<array{rule_id: int, rule: string, type: string, date: string, message: string}>
     */
    public function check(Property $property, int $roomTypeId, ?int $ratePlanId, string $checkIn, string $checkOut): array
    {
        return $this->broken($this->rules($property, $checkIn, $checkOut), $roomTypeId, $ratePlanId, $checkIn, $checkOut);
    }

    /**
     * Closed nights first, then arrival, departure, minimum and maximum. The same limit from two rules is listed once.
     *
     * @param  Collection<int, object>  $rules  from rules(), covering at least this stay
     * @return list<array{rule_id: int, rule: string, type: string, date: string, message: string}>
     */
    public function broken(Collection $rules, int $roomTypeId, ?int $ratePlanId, string $checkIn, string $checkOut): array
    {
        $rules = $this->matching($rules, $roomTypeId, $ratePlanId);
        $nights = $this->nights($checkIn, $checkOut);
        $count = count($nights);
        $broken = [];

        foreach ($nights as $night) {
            foreach ($rules as $rule) {
                if ($rule->stop_sell && $this->covers($rule, $night)) {
                    $broken[] = $this->row($rule, 'stop_sell', $night, $this->wording($rule, 'stop_sell', $night));
                }
            }
        }

        foreach ($rules as $rule) {
            if ($rule->closed_to_arrival && $this->covers($rule, $checkIn)) {
                $broken[] = $this->row($rule, 'closed_to_arrival', $checkIn, $this->wording($rule, 'closed_to_arrival', $checkIn));
            }
        }

        foreach ($rules as $rule) {
            if ($rule->closed_to_departure && $this->covers($rule, $checkOut)) {
                $broken[] = $this->row($rule, 'closed_to_departure', $checkOut, $this->wording($rule, 'closed_to_departure', $checkOut));
            }
        }

        foreach ($rules as $rule) {
            if ($rule->min_nights !== null && $count < (int) $rule->min_nights && $this->covers($rule, $checkIn)) {
                $broken[] = $this->row($rule, 'min_nights', $checkIn, $this->wording($rule, 'min_nights', $checkIn));
            }
        }

        foreach ($rules as $rule) {
            if ($rule->max_nights !== null && $count > (int) $rule->max_nights && $this->covers($rule, $checkIn)) {
                $broken[] = $this->row($rule, 'max_nights', $checkIn, $this->wording($rule, 'max_nights', $checkIn));
            }
        }

        return collect($broken)->unique('message')->values()->all();
    }

    /**
     * The rules a change to a booking breaks. A booking that was already accepted stays valid, so only what changed is
     * checked. An in-house guest may always leave early, and is never held to a minimum.
     *
     * @param  object  $reservation  the booking as it is saved now
     * @param  array{check_in_date: string, check_out_date: string, room_type_id: int, rate_plan_id: ?int}  $new
     * @param  int|null  $ratePlanId  the plan the changed stay is priced with
     * @return list<array{rule_id: int, rule: string, type: string, date: string, message: string}>
     */
    public function brokenByChange(Property $property, object $reservation, array $new, ?int $ratePlanId, bool $inHouse): array
    {
        $arrival = substr((string) $reservation->check_in_date, 0, 10);
        $departure = substr((string) $reservation->check_out_date, 0, 10);
        $savedPlan = $reservation->rate_plan_id === null ? null : (int) $reservation->rate_plan_id;
        $repriced = $new['room_type_id'] !== (int) $reservation->room_type_id || $new['rate_plan_id'] !== $savedPlan;
        $arrivalMoved = $new['check_in_date'] !== $arrival;
        $departureMoved = $new['check_out_date'] !== $departure;

        if (! $repriced && ! $arrivalMoved && ! $departureMoved) {
            return [];
        }

        if ($inHouse && $new['check_out_date'] <= $departure) {
            return [];
        }

        $broken = $this->check($property, $new['room_type_id'], $ratePlanId, $new['check_in_date'], $new['check_out_date']);

        if ($repriced) {
            return $broken;
        }

        $booked = $this->nights($arrival, $departure);

        return array_values(array_filter($broken, fn (array $row): bool => match ($row['type']) {
            'stop_sell' => ! in_array($row['date'], $booked, true),
            'closed_to_arrival' => $arrivalMoved,
            'closed_to_departure' => $departureMoved,
            'min_nights' => ! $inHouse,
            default => true,
        }));
    }

    /**
     * Every rule on one date, for a calendar: whether the night is closed for sale, and each rule in words.
     *
     * @param  Collection<int, object>  $rules  from rules(), covering at least this date
     * @return array{closed: bool, restrictions: list<string>}
     */
    public function onDate(Collection $rules, int $roomTypeId, ?int $ratePlanId, string $date): array
    {
        $covering = $this->matching($rules, $roomTypeId, $ratePlanId)->filter(fn (object $rule): bool => $this->covers($rule, $date));
        $words = [];

        foreach (['stop_sell', 'closed_to_arrival', 'closed_to_departure', 'min_nights', 'max_nights'] as $type) {
            foreach ($covering as $rule) {
                if ($rule->{$type}) {
                    $words[] = $this->wording($rule, $type, $date);
                }
            }
        }

        return ['closed' => $covering->contains(fn (object $rule): bool => (bool) $rule->stop_sell), 'restrictions' => array_values(array_unique($words))];
    }

    /**
     * @param  Collection<int, object>  $rules
     * @return Collection<int, object>
     */
    private function matching(Collection $rules, int $roomTypeId, ?int $ratePlanId): Collection
    {
        return $rules->filter(fn (object $rule): bool => ($rule->room_type_id === null || (int) $rule->room_type_id === $roomTypeId)
            && ($rule->rate_plan_id === null || (int) $rule->rate_plan_id === $ratePlanId));
    }

    private function wording(object $rule, string $type, string $date): string
    {
        $day = CarbonImmutable::parse($date)->format('M j');

        return match ($type) {
            'stop_sell' => "{$day} is closed for sale.",
            'closed_to_arrival' => "Guests cannot arrive on {$day}.",
            'closed_to_departure' => "Guests cannot leave on {$day}.",
            'min_nights' => "Arrivals on {$day} need at least {$this->length((int) $rule->min_nights)}.",
            default => "Arrivals on {$day} can stay at most {$this->length((int) $rule->max_nights)}.",
        };
    }

    /**
     * @return list<string>
     */
    private function nights(string $checkIn, string $checkOut): array
    {
        $nights = [];

        for ($night = CarbonImmutable::parse($checkIn); $night->toDateString() < $checkOut; $night = $night->addDay()) {
            $nights[] = $night->toDateString();
        }

        return $nights;
    }

    private function covers(object $rule, string $date): bool
    {
        if (substr((string) $rule->start_date, 0, 10) > $date || substr((string) $rule->end_date, 0, 10) < $date) {
            return false;
        }

        if ($rule->days_of_week === null || trim((string) $rule->days_of_week) === '') {
            return true;
        }

        $days = array_map(fn (string $day): string => strtolower(substr(trim($day), 0, 3)), explode(',', (string) $rule->days_of_week));

        return in_array(strtolower(CarbonImmutable::parse($date)->format('D')), $days, true);
    }

    /**
     * @return array{rule_id: int, rule: string, type: string, date: string, message: string}
     */
    private function row(object $rule, string $type, string $date, string $message): array
    {
        return ['rule_id' => (int) $rule->id, 'rule' => (string) $rule->restriction_name, 'type' => $type, 'date' => $date, 'message' => $message];
    }

    private function length(int $nights): string
    {
        return $nights === 1 ? '1 night' : "{$nights} nights";
    }
}
