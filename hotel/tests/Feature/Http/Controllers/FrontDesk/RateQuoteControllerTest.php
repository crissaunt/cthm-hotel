<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Pricing\RateEngine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate([
        'property_id' => $this->hotel->id,
        'room_type_code' => 'STD',
        'room_type_name' => 'Standard',
        'base_price' => 1000,
        'tax_percent' => 10,
        'base_occupancy' => 2,
        'extra_adult_price' => 200,
        'adults_capacity' => 4,
        'children_capacity' => 2,
    ]);
    $this->roomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '101',
        'room_type_id' => $this->type->id,
        'housekeeping_status' => 'Clean',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function rqPlan(array $attributes = []): int
{
    return DB::table('rate_plans')->insertGetId(array_merge([
        'property_id' => test()->hotel->id,
        'rate_plan_name' => 'Plan '.str()->random(5),
        'code' => 'P'.strtoupper(str()->random(6)),
        'modifier_type' => 'Percent',
        'modifier_value' => 0,
        'billing_basis' => 'Nightly',
        'is_default' => false,
        'disabled' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function rqSeason(array $attributes = []): int
{
    return DB::table('seasons')->insertGetId(array_merge([
        'code' => 'SEA-'.strtoupper(str()->random(8)),
        'property_id' => test()->hotel->id,
        'season_name' => 'Season '.str()->random(4),
        'room_type_id' => null,
        'start_date' => '2026-12-01',
        'end_date' => '2026-12-31',
        'adjustment_type' => 'Percent',
        'adjustment_value' => 0,
        'priority' => 0,
        'minimum_nights' => null,
        'non_refundable' => false,
        'disabled' => false,
        'days_of_week' => null,
        'is_holiday' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/**
 * @param  array<string, mixed>  $attributes
 */
function rqQuote(array $attributes = [], int $adults = 2, int $children = 0, ?int $planId = null, string $checkIn = '2026-12-11', string $checkOut = '2026-12-13'): array
{
    return app(RateEngine::class)->quote(test()->hotel, test()->type->id, $checkIn, $checkOut, $adults, $children, $planId);
}

it('prices each night at the base price with tax on the total', function () {
    $quote = rqQuote();

    expect($quote)
        ->nights->toBe(2)
        ->before_tax->toBe(2000.0)
        ->tax->toBe(200.0)
        ->total->toBe(2200.0)
        ->rate_plan->toBeNull();
    expect(array_column($quote['lines'], 'rate'))->toBe([1000.0, 1000.0]);
});

it('applies a season to the nights it covers only', function () {
    rqSeason(['start_date' => '2026-12-11', 'end_date' => '2026-12-11', 'adjustment_value' => 20, 'season_name' => 'Peak']);

    $quote = rqQuote();

    expect(array_column($quote['lines'], 'rate'))->toBe([1200.0, 1000.0]);
    expect($quote['lines'][0]['season'])->toBe('Peak');
    expect($quote['lines'][1]['season'])->toBeNull();
});

it('uses the highest priority season, and the newest when priorities tie', function () {
    rqSeason(['season_name' => 'Low', 'adjustment_type' => 'Percent', 'adjustment_value' => 20, 'priority' => 1]);
    rqSeason(['season_name' => 'High', 'adjustment_type' => 'Amount', 'adjustment_value' => 50, 'priority' => 2]);

    expect(rqQuote()['lines'][0]['rate'])->toBe(1050.0);
    expect(rqQuote()['lines'][0]['season'])->toBe('High');

    rqSeason(['season_name' => 'Tie old', 'adjustment_type' => 'Amount', 'adjustment_value' => 10, 'priority' => 5]);
    rqSeason(['season_name' => 'Tie new', 'adjustment_type' => 'Amount', 'adjustment_value' => 30, 'priority' => 5]);

    expect(rqQuote()['lines'][0]['season'])->toBe('Tie new');
});

it('applies Absolute seasons as the rate itself', function () {
    rqSeason(['adjustment_type' => 'Absolute', 'adjustment_value' => 1500, 'start_date' => '2026-12-11', 'end_date' => '2026-12-11']);

    expect(array_column(rqQuote()['lines'], 'rate'))->toBe([1500.0, 1000.0]);
});

it('applies a season only on its days of the week', function () {
    rqSeason(['days_of_week' => 'Sat', 'adjustment_value' => 50, 'start_date' => '2026-12-11', 'end_date' => '2026-12-12']);

    // 11 December 2026 is a Friday and 12 December a Saturday.
    expect(array_column(rqQuote()['lines'], 'rate'))->toBe([1000.0, 1500.0]);
});

it('applies a season only when the stay has its minimum nights', function () {
    rqSeason(['minimum_nights' => 3, 'adjustment_value' => 50]);

    expect(rqQuote()['before_tax'])->toBe(2000.0);
    expect(rqQuote(checkOut: '2026-12-14')['before_tax'])->toBe(4500.0);
});

it('ignores disabled, other room type and other property seasons', function () {
    rqSeason(['disabled' => true, 'adjustment_value' => 50]);

    $other = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 3000]);
    rqSeason(['room_type_id' => $other->id, 'adjustment_value' => 50]);

    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    rqSeason(['property_id' => $otherHotel->id, 'adjustment_value' => 50]);

    expect(rqQuote()['before_tax'])->toBe(2000.0);
});

it('applies a named nightly plan as a percent, an amount or an absolute rate', function (string $type, float $value, float $expected) {
    $planId = rqPlan(['modifier_type' => $type, 'modifier_value' => $value]);

    $quote = rqQuote(planId: $planId);

    expect($quote['lines'][0]['rate'])->toBe($expected);
    expect($quote['rate_plan']['id'])->toBe($planId);
})->with([
    'percent' => ['Percent', -10.0, 900.0],
    'amount' => ['Amount', -50.0, 950.0],
    'absolute' => ['Absolute', 700.0, 700.0],
]);

it('uses the default plan when none is named', function () {
    $defaultId = rqPlan(['is_default' => true, 'modifier_value' => -10]);

    $quote = rqQuote();

    expect($quote['before_tax'])->toBe(1800.0);
    expect($quote['rate_plan']['id'])->toBe($defaultId);
});

it('refuses a named plan that is disabled, not nightly, or belongs to another hotel', function () {
    $disabled = rqPlan(['disabled' => true]);
    $hourly = rqPlan(['billing_basis' => 'Hourly']);
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    $foreign = rqPlan(['property_id' => $otherHotel->id]);

    foreach ([$disabled, $hourly, $foreign] as $planId) {
        expect(fn () => rqQuote(planId: $planId))->toThrow(ValidationException::class);
    }
});

it('prices one adult at the single-occupancy price when the room has one', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['single_occupancy_price' => 800]);

    expect(array_column(rqQuote(adults: 1)['lines'], 'rate'))->toBe([800.0, 800.0]);
    expect(array_column(rqQuote(adults: 2)['lines'], 'rate'))->toBe([1000.0, 1000.0]);
});

it('adds the extra adult price for each adult above the base occupancy', function () {
    $quote = rqQuote(adults: 3);

    expect(array_column($quote['lines'], 'rate'))->toBe([1200.0, 1200.0]);
    expect($quote['before_tax'])->toBe(2400.0);
});

it('rounds each night to two decimals', function () {
    $planId = rqPlan(['modifier_type' => 'Percent', 'modifier_value' => -33.333]);

    expect(rqQuote(planId: $planId)['lines'][0]['rate'])->toBe(666.67);
});

it('lists what the quote does not price', function () {
    $quote = rqQuote(children: 1);

    expect($quote['not_included'])
        ->toContain('Extra beds')
        ->toContain('Vouchers and discount codes');
    expect(implode(' ', $quote['not_included']))->toContain('Children are not priced');
});

it('reports a non-refundable season', function () {
    rqSeason(['non_refundable' => true, 'start_date' => '2026-12-11', 'end_date' => '2026-12-11']);

    expect(rqQuote()['non_refundable'])->toBeTrue();
});

it('returns the quote from the read-only endpoint', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/rate-quote?".http_build_query([
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
    ]))
        ->assertOk()
        ->assertJsonPath('data.total', 2200)
        ->assertJsonPath('data.nights', 2);
});

it('refuses the quote without front_desk.view or for a user not attached to the hotel', function () {
    Sanctum::actingAs(Access::userWith(['night_audit.close']));
    $this->getJson("/api/properties/{$this->hotel->id}/rate-quote?room_type_id={$this->type->id}&check_in_date=2026-12-11&check_out_date=2026-12-13&adults=2")
        ->assertForbidden();

    Sanctum::actingAs(Access::userWith(['front_desk.view']));
    $this->getJson("/api/properties/{$this->hotel->id}/rate-quote?room_type_id={$this->type->id}&check_in_date=2026-12-11&check_out_date=2026-12-13&adults=2")
        ->assertForbidden();
});

it('saves a booking at the quoted amount with one night-rate row per night', function () {
    rqSeason(['start_date' => '2026-12-11', 'end_date' => '2026-12-11', 'adjustment_value' => 20]);
    $planId = rqPlan(['rate_plan_name' => 'Corporate', 'modifier_value' => -10]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'rate_plan_id' => $planId,
    ])->assertCreated();

    // Night 1: 1000 + 20% = 1200, then -10% = 1080. Night 2: 900.
    $reservation = DB::table('reservations')->where('guest_name', 'Maria Santos')->first();
    expect($reservation)
        ->amount_before_tax->toEqual(1980)
        ->tax_amount->toEqual(198)
        ->rate_plan_id->toBe($planId);

    $nights = DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->orderBy('idx')->get();
    expect($nights)->toHaveCount(2);
    expect($nights->sum('rate'))->toEqual(1980);
    expect($nights->first()->stay_date)->toStartWith('2026-12-11');
});

it('refuses a booking with a rate plan that is not open for nightly stays', function () {
    $disabled = rqPlan(['disabled' => true]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'rate_plan_id' => $disabled,
    ])->assertUnprocessable()->assertJsonValidationErrors('rate_plan_id');

    expect(DB::table('reservations')->count())->toBe(0);
});
