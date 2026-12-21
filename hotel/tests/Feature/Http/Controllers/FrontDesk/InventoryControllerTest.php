<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-10']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'adults_capacity' => 2, 'children_capacity' => 1]);
    $this->suite = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 3000, 'adults_capacity' => 2, 'children_capacity' => 1]);

    $this->rooms = [];

    foreach (['101' => $this->standard->id, '102' => $this->standard->id, '103' => $this->standard->id, '201' => $this->suite->id] as $number => $typeId) {
        $this->rooms[$number] = DB::table('rooms')->insertGetId([
            'property_id' => $this->hotel->id,
            'room_number' => (string) $number,
            'room_type_id' => $typeId,
            'housekeeping_status' => 'Clean',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

/**
 * @param  array<string, mixed>  $attributes
 */
function invStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.strtoupper(str()->random(8)), 'first_name' => 'Guest', 'full_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.strtoupper(str()->random(8)),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Guest',
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->standard->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'nights' => 2,
        'adults' => 1,
        'amount_before_tax' => 0,
        'tax_amount' => 0,
        'amount_after_tax' => 0,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function invUrl(string $query = ''): string
{
    return '/api/properties/'.test()->hotel->id.'/inventory'.$query;
}

/**
 * @param  array<string, mixed>  $response
 * @return array<string, mixed>
 */
function invNight(array $response, int $typeId, string $date): array
{
    $type = collect($response['data']['room_types'])->firstWhere('id', $typeId);

    return collect($type['nights'])->firstWhere('date', $date);
}

it('starts at the business date and counts sold, unassigned and free rooms per night', function () {
    Sanctum::actingAs($this->desk);

    invStay(['room_id' => $this->rooms['101']]);
    invStay();
    invStay(['status' => 'Cancelled']);
    invStay(['status' => 'Waitlist']);

    $response = $this->getJson(invUrl('?days=5'))->assertOk()
        ->assertJsonPath('data.from', '2026-12-10')
        ->assertJsonPath('data.business_date', '2026-12-10')
        ->assertJsonCount(5, 'data.dates')
        ->json();

    expect(invNight($response, $this->standard->id, '2026-12-10'))->toMatchArray(['sold' => 0, 'free' => 3]);
    expect(invNight($response, $this->standard->id, '2026-12-11'))->toMatchArray(['sold' => 2, 'unassigned' => 1, 'blocked' => 0, 'free' => 1]);
    expect(invNight($response, $this->standard->id, '2026-12-13'))->toMatchArray(['sold' => 0, 'free' => 3]);

    $total = collect($response['data']['totals'])->firstWhere('date', '2026-12-11');
    expect($total)->toMatchArray(['rooms' => 4, 'sold' => 2, 'free' => 2, 'occupancy_pct' => 50]);
});

it('leaves out-of-order rooms out of inventory and counts active blocks on both their dates', function () {
    Sanctum::actingAs($this->desk);

    DB::table('rooms')->where('id', $this->rooms['103'])->update(['housekeeping_status' => 'Out of Order']);
    DB::table('room_blocks')->insert(['property_id' => $this->hotel->id, 'room_id' => $this->rooms['102'], 'reason' => 'Maintenance', 'from_date' => '2026-12-12', 'to_date' => '2026-12-13', 'block_status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('room_blocks')->insert(['property_id' => $this->hotel->id, 'room_id' => $this->rooms['101'], 'reason' => 'Maintenance', 'from_date' => '2026-12-12', 'to_date' => '2026-12-13', 'block_status' => 'Released', 'created_at' => now(), 'updated_at' => now()]);
    // A block on the out-of-order room is not counted twice.
    DB::table('room_blocks')->insert(['property_id' => $this->hotel->id, 'room_id' => $this->rooms['103'], 'reason' => 'Maintenance', 'from_date' => '2026-12-12', 'to_date' => '2026-12-13', 'block_status' => 'Active', 'created_at' => now(), 'updated_at' => now()]);

    $response = $this->getJson(invUrl('?from=2026-12-11&days=4'))->assertOk()->json();
    $standard = collect($response['data']['room_types'])->firstWhere('id', $this->standard->id);

    expect($standard['rooms'])->toBe(2)->and($standard['out_of_order'])->toBe(1);
    expect(invNight($response, $this->standard->id, '2026-12-11'))->toMatchArray(['blocked' => 0, 'free' => 2]);
    expect(invNight($response, $this->standard->id, '2026-12-12'))->toMatchArray(['blocked' => 1, 'free' => 1]);
    expect(invNight($response, $this->standard->id, '2026-12-13'))->toMatchArray(['blocked' => 1, 'free' => 1]);
    expect(invNight($response, $this->standard->id, '2026-12-14'))->toMatchArray(['blocked' => 0, 'free' => 2]);
});

it('shows an overbooking as a negative free count', function () {
    Sanctum::actingAs($this->desk);

    invStay(['room_type_id' => $this->suite->id]);
    invStay(['room_type_id' => $this->suite->id]);

    $response = $this->getJson(invUrl('?from=2026-12-11&days=1'))->assertOk()->json();

    expect(invNight($response, $this->suite->id, '2026-12-11'))->toMatchArray(['sold' => 2, 'free' => -1]);
});

it('keeps an overstaying guest on the business date', function () {
    Sanctum::actingAs($this->desk);

    invStay(['status' => 'Checked In', 'room_id' => $this->rooms['101'], 'check_in_date' => '2026-12-07', 'check_out_date' => '2026-12-09']);

    $response = $this->getJson(invUrl('?days=2'))->assertOk()->json();

    expect(invNight($response, $this->standard->id, '2026-12-10'))->toMatchArray(['sold' => 1, 'free' => 2]);
    expect(invNight($response, $this->standard->id, '2026-12-11'))->toMatchArray(['sold' => 0, 'free' => 3]);
});

it('does not count a guest due out on the business date for that night', function () {
    Sanctum::actingAs($this->desk);

    invStay(['status' => 'Checked In', 'room_id' => $this->rooms['101'], 'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-10']);
    invStay(['status' => 'Confirmed', 'room_id' => $this->rooms['101'], 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11']);

    $response = $this->getJson(invUrl('?days=1'))->assertOk()->json();

    expect(invNight($response, $this->standard->id, '2026-12-10'))->toMatchArray(['sold' => 1, 'free' => 2]);
});

it('prices each night per open nightly rate plan, default first, with seasons', function () {
    Sanctum::actingAs($this->desk);

    DB::table('rate_plans')->insert([
        ['property_id' => $this->hotel->id, 'rate_plan_name' => 'Best Available', 'code' => 'BAR', 'modifier_type' => 'Percent', 'modifier_value' => 0, 'is_default' => true, 'disabled' => false, 'billing_basis' => 'Nightly', 'created_at' => now(), 'updated_at' => now()],
        ['property_id' => $this->hotel->id, 'rate_plan_name' => 'Advance Saver', 'code' => 'ADV', 'modifier_type' => 'Percent', 'modifier_value' => -10, 'is_default' => false, 'disabled' => false, 'billing_basis' => 'Nightly', 'created_at' => now(), 'updated_at' => now()],
        ['property_id' => $this->hotel->id, 'rate_plan_name' => 'Day Use', 'code' => 'DAY', 'modifier_type' => 'Percent', 'modifier_value' => 0, 'is_default' => false, 'disabled' => false, 'billing_basis' => 'Hourly', 'created_at' => now(), 'updated_at' => now()],
        ['property_id' => $this->hotel->id, 'rate_plan_name' => 'Old Plan', 'code' => 'OLD', 'modifier_type' => 'Percent', 'modifier_value' => 0, 'is_default' => false, 'disabled' => true, 'billing_basis' => 'Nightly', 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('seasons')->insert(['code' => 'SEA-00001', 'property_id' => $this->hotel->id, 'season_name' => 'Holiday', 'start_date' => '2026-12-11', 'end_date' => '2026-12-11', 'adjustment_type' => 'Percent', 'adjustment_value' => 20, 'priority' => 1, 'created_at' => now(), 'updated_at' => now()]);
    // A season that needs two nights does not change a one-night price.
    DB::table('seasons')->insert(['code' => 'SEA-00002', 'property_id' => $this->hotel->id, 'season_name' => 'Long stay', 'start_date' => '2026-12-12', 'end_date' => '2026-12-12', 'adjustment_type' => 'Percent', 'adjustment_value' => 50, 'priority' => 5, 'minimum_nights' => 2, 'created_at' => now(), 'updated_at' => now()]);

    $response = $this->getJson(invUrl('?days=3'))->assertOk()->json();
    $rates = collect($response['data']['room_types'])->firstWhere('id', $this->standard->id)['rates'];

    expect(collect($rates)->pluck('code')->all())->toBe(['BAR', 'ADV']);
    expect($rates[0]['is_default'])->toBeTrue();
    expect(collect($rates[0]['nights'])->pluck('rate')->all())->toEqual([1000, 1200, 1000]);
    expect($rates[0]['nights'][1]['season'])->toBe('Holiday');
    expect(collect($rates[1]['nights'])->pluck('rate')->all())->toEqual([900, 1080, 900]);
});

it('shows a base rate row when the hotel has no rate plans', function () {
    Sanctum::actingAs($this->desk);

    $response = $this->getJson(invUrl('?days=1'))->assertOk()->json();
    $rates = collect($response['data']['room_types'])->firstWhere('id', $this->suite->id)['rates'];

    expect($rates)->toHaveCount(1);
    expect($rates[0])->toMatchArray(['plan_id' => null, 'name' => 'Base rate']);
    expect($rates[0]['nights'][0]['rate'])->toEqual(3000);
});

it('rejects more than 31 days and needs front desk access', function () {
    Sanctum::actingAs($this->desk);
    $this->getJson(invUrl('?days=32'))->assertUnprocessable()->assertJsonValidationErrors('days');

    Sanctum::actingAs(Access::userWith([]));
    $this->getJson(invUrl())->assertForbidden();
});
