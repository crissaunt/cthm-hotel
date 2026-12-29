<?php

namespace App\Support\Pricing;

use App\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Everything RateEngine needs to price stays of one property between two dates, read once. A page that prices several
 * room types or dates loads one book and passes it to every quote.
 */
final class RateBook
{
    /**
     * @param  Collection<int, object>  $roomTypes  by id
     * @param  Collection<int, object>  $plans  the open nightly plans that were asked for, by id
     * @param  Collection<int, object>  $seasons
     * @param  Collection<int, object>  $longStays
     */
    private function __construct(
        private readonly Collection $roomTypes,
        private readonly Collection $plans,
        private readonly Collection $seasons,
        private readonly Collection $longStays,
    ) {}

    /**
     * @param  int|null  $roomTypeId  Only this room type, or every type of the property.
     * @param  int|null  $ratePlanId  The plan the stays are priced with, or the hotel's default plan.
     */
    public static function load(Property $property, string $from, string $until, ?int $roomTypeId = null, ?int $ratePlanId = null): self
    {
        $ofHotel = fn (string $table) => DB::table($table)->where('property_id', $property->getKey());
        $forType = fn ($query) => $query->whereNull('room_type_id')->orWhere('room_type_id', $roomTypeId);

        return new self(
            $ofHotel('room_types')
                ->when($roomTypeId !== null, fn ($query) => $query->where('id', $roomTypeId))
                ->get(['id', 'base_price', 'single_occupancy_price', 'extra_adult_price', 'base_occupancy', 'tax_percent', 'room_levy_amount'])
                ->keyBy('id'),
            RateEngine::openPlans($property)
                ->when($ratePlanId !== null, fn ($query) => $query->where('id', $ratePlanId), fn ($query) => $query->where('is_default', true))
                ->get()
                ->keyBy('id'),
            $ofHotel('seasons')
                ->where('disabled', false)
                ->when($roomTypeId !== null, fn ($query) => $query->where($forType))
                ->where('start_date', '<=', $until)
                ->where('end_date', '>=', $from)
                ->get(),
            $ofHotel('long_stay_discounts')
                ->where('disabled', false)
                ->when($roomTypeId !== null, fn ($query) => $query->where($forType))
                ->get(['room_type_id', 'min_nights']),
        );
    }

    public function roomType(int $id): ?object
    {
        return $this->roomTypes->get($id);
    }

    /** The named plan when the book holds it, or the default plan when none is named. */
    public function plan(?int $id): ?object
    {
        return $id === null ? $this->plans->first(fn (object $plan): bool => (bool) $plan->is_default) : $this->plans->get($id);
    }

    /**
     * @return Collection<int, object>
     */
    public function seasons(int $roomTypeId, string $from, string $until): Collection
    {
        return $this->seasons->filter(fn (object $season): bool => ($season->room_type_id === null || (int) $season->room_type_id === $roomTypeId)
            && (string) $season->start_date <= $until
            && (string) $season->end_date >= $from);
    }

    public function hasLongStayDiscount(int $roomTypeId, int $nights): bool
    {
        return $this->longStays->contains(fn (object $discount): bool => $discount->min_nights !== null
            && (int) $discount->min_nights <= $nights
            && ($discount->room_type_id === null || (int) $discount->room_type_id === $roomTypeId));
    }
}
