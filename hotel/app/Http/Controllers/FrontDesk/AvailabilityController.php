<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Pricing\RateBook;
use App\Support\Pricing\RateEngine;
use App\Support\Pricing\RateRestrictions;
use App\Support\RoomWindow;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What the desk can offer for a request: every room type's free rooms and price, and, when the requested type is
 * full, too small or restricted, other types and nearby dates that work, plus whether the guest can go on the waitlist.
 * Read only: nothing is held or booked here.
 */
class AvailabilityController extends Controller
{
    /** How far, in days either way, an alternative check-in may move. */
    private const DATE_SHIFT_DAYS = 3;

    /** Most alternative dates offered. */
    private const DATE_LIMIT = 5;

    public function __construct(
        private readonly RateEngine $rates,
        private readonly BusinessDate $businessDate,
        private readonly RateRestrictions $restrictions,
    ) {}

    public function show(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'room_type_id' => ['nullable', 'integer'],
        ]);

        $checkIn = $validated['check_in_date'];
        $checkOut = $validated['check_out_date'];
        $adults = (int) $validated['adults'];
        $children = (int) ($validated['children'] ?? 0);

        $types = DB::table('room_types')
            ->where('property_id', $property->getKey())
            ->orderBy('room_type_name')
            ->get(['id', 'room_type_name', 'adults_capacity', 'children_capacity']);

        // Covers the dates asked for and every nearby date that may be suggested.
        $from = Carbon::parse($checkIn)->subDays(self::DATE_SHIFT_DAYS)->toDateString();
        $until = Carbon::parse($checkOut)->addDays(self::DATE_SHIFT_DAYS)->toDateString();
        $rules = $this->restrictions->rules($property, $from, $until);
        $rooms = RoomWindow::load($property, $from, $until);
        $book = RateBook::load($property, $from, $until);

        $options = $types->map(fn (object $type): array => $this->option($property, $type, $rules, $rooms, $book, $checkIn, $checkOut, $adults, $children))->values()->all();

        $requested = null;
        $alternatives = null;

        if (isset($validated['room_type_id'])) {
            $requestedType = $types->firstWhere('id', (int) $validated['room_type_id']);

            if ($requestedType === null) {
                throw ValidationException::withMessages(['room_type_id' => 'Choose a room type of this hotel.']);
            }

            $requested = collect($options)->firstWhere('id', (int) $requestedType->id);

            if (! $requested['available']) {
                $alternatives = [
                    'room_types' => array_values(array_filter($options, fn (array $option): bool => $option['id'] !== $requested['id'] && $option['available'])),
                    'dates' => $this->alternativeDates($property, $requestedType, $rules, $rooms, $book, $checkIn, $checkOut, $adults, $children),
                ];
            }
        }

        return response()->json(['data' => [
            'check_in_date' => $checkIn,
            'check_out_date' => $checkOut,
            'nights' => (int) Carbon::parse($checkIn)->diffInDays(Carbon::parse($checkOut)),
            'room_types' => $options,
            'requested' => $requested,
            'alternatives' => $alternatives,
            'can_waitlist' => $requested !== null && ! $requested['available'],
        ]]);
    }

    /**
     * One room type for these dates and guests: how many rooms are free, whether the party fits, the rate restrictions
     * the stay breaks on the default rate plan, and the price.
     *
     * @param  Collection<int, object>  $rules
     * @return array{id: int, name: string, free_rooms: int, fits: bool, restrictions: list<string>, available: bool, nights: int, total: float}
     */
    private function option(Property $property, object $type, Collection $rules, RoomWindow $rooms, RateBook $book, string $checkIn, string $checkOut, int $adults, int $children): array
    {
        $free = $rooms->freeRooms((int) $type->id, $checkIn, $checkOut);
        $fits = ($type->adults_capacity === null || $adults <= (int) $type->adults_capacity)
            && ($type->children_capacity === null || $children <= (int) $type->children_capacity);
        $quote = $this->rates->quote($property, (int) $type->id, $checkIn, $checkOut, $adults, $children, null, $book);
        $broken = $this->restrictions->broken($rules, (int) $type->id, $quote['rate_plan']['id'] ?? null, $checkIn, $checkOut);

        return [
            'id' => (int) $type->id,
            'name' => (string) $type->room_type_name,
            'free_rooms' => $free,
            'fits' => $fits,
            'restrictions' => array_column($broken, 'message'),
            'available' => $free > 0 && $fits && $broken === [],
            'nights' => $quote['nights'],
            'total' => $quote['total'],
        ];
    }

    /**
     * The same room type, same number of nights, on dates a few days either side of the request. Closest first,
     * never before the business date.
     *
     * @param  Collection<int, object>  $rules
     * @return list<array{check_in_date: string, check_out_date: string, nights: int, free_rooms: int, total: float}>
     */
    private function alternativeDates(Property $property, object $type, Collection $rules, RoomWindow $rooms, RateBook $book, string $checkIn, string $checkOut, int $adults, int $children): array
    {
        $nights = (int) Carbon::parse($checkIn)->diffInDays(Carbon::parse($checkOut));
        $today = $this->businessDate->current($property)->toDateString();
        $dates = [];

        for ($distance = 1; $distance <= self::DATE_SHIFT_DAYS; $distance++) {
            foreach ([$distance, -$distance] as $shift) {
                $start = Carbon::parse($checkIn)->addDays($shift)->toDateString();

                if ($start < $today) {
                    continue;
                }

                $end = Carbon::parse($start)->addDays($nights)->toDateString();
                $option = $this->option($property, $type, $rules, $rooms, $book, $start, $end, $adults, $children);

                if (! $option['available']) {
                    continue;
                }

                $dates[] = [
                    'check_in_date' => $start,
                    'check_out_date' => $end,
                    'nights' => $option['nights'],
                    'free_rooms' => $option['free_rooms'],
                    'total' => $option['total'],
                ];

                if (count($dates) === self::DATE_LIMIT) {
                    return $dates;
                }
            }
        }

        return $dates;
    }
}
