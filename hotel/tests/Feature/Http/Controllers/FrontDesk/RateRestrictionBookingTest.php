<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Restrictions;

/*
 * Every way a booking is made or changed obeys the rate restrictions, whether or not a quote was asked for first.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000]);
    $this->suite = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 3000]);

    foreach ([['101', $this->type], ['102', $this->type], ['201', $this->suite]] as [$number, $type]) {
        DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => $number, 'room_type_id' => $type->id, 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    }

    $this->desk = Access::userWith(['front_desk.view', 'reservations.amend']);
    $this->manager = Access::userWith(['front_desk.view', 'reservations.amend', 'reservations.override_restrictions']);
    $this->desk->properties()->attach($this->hotel);
    $this->manager->properties()->attach($this->hotel);
    $this->base = "/api/properties/{$this->hotel->id}";
    Sanctum::actingAs($this->desk);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rrStay(array $overrides = []): array
{
    return ['room_type_id' => test()->type->id, 'check_in_date' => '2026-12-30', 'check_out_date' => '2027-01-01', 'adults' => 2, ...$overrides];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rrBooking(array $overrides = []): array
{
    return [...bfBookingFields(), 'guest_name' => 'Maria Santos', ...rrStay(), ...$overrides];
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rrGroup(array $overrides = []): array
{
    $room = fn (int $type, string $name): array => ['room_type_id' => $type, 'guest_name' => $name, 'adults' => 1, 'children' => 0, 'occupants' => []];

    return ['name' => 'Year-end', 'type' => 'Event', 'arrival' => '2026-12-30', 'departure' => '2027-01-01', 'payer' => 'guest', 'main_guest' => 'Ana Cruz',
        'rooms' => [$room(test()->type->id, 'Ana Cruz'), $room(test()->suite->id, 'Ben Cruz')], ...$overrides];
}

function rrNewYear(array $attributes = []): int
{
    return Restrictions::rule(test()->hotel->id, ['stop_sell' => true, 'start_date' => '2026-12-31', ...$attributes]);
}

it('quotes the price together with the rules the stay breaks', function () {
    $this->getJson("{$this->base}/rate-quote?".http_build_query(rrStay()))->assertOk()->assertJsonPath('data.restrictions', []);

    rrNewYear();

    $this->getJson("{$this->base}/rate-quote?".http_build_query(rrStay()))->assertOk()
        ->assertJsonPath('data.before_tax', 2000)
        ->assertJsonPath('data.restrictions', ['Dec 31 is closed for sale.']);
});

it('does not offer a restricted room type, and suggests only rooms and dates that are open', function () {
    rrNewYear(['room_type_id' => $this->type->id]);

    $data = $this->getJson("{$this->base}/availability?".http_build_query(rrStay()))->assertOk()->json('data');

    expect($data['requested'])->available->toBeFalse()->free_rooms->toBe(2)->restrictions->toBe(['Dec 31 is closed for sale.'])
        ->and($data['can_waitlist'])->toBeTrue()
        ->and(array_column($data['alternatives']['room_types'], 'name'))->toBe(['Suite'])
        ->and(array_column($data['alternatives']['dates'], 'check_in_date'))->toBe(['2026-12-29', '2027-01-01', '2026-12-28', '2027-01-02', '2026-12-27']);
});

it('refuses a restricted booking and leaves nothing behind', function () {
    rrNewYear();

    $this->postJson("{$this->base}/reservations", rrBooking())->assertUnprocessable()
        ->assertJsonValidationErrors(['rate_restrictions' => 'Dec 31 is closed for sale.']);

    expect(DB::table('reservations')->count())->toBe(0)
        ->and(DB::table('guests')->count())->toBe(0)
        ->and(DB::table('folios')->count())->toBe(0);
});

it('checks the default rate plan when none is chosen, and only the chosen one otherwise', function () {
    $default = Restrictions::plan($this->hotel->id, 'BAR', default: true);
    $other = Restrictions::plan($this->hotel->id, 'CORP');
    rrNewYear(['rate_plan_id' => $default]);

    $this->postJson("{$this->base}/reservations", rrBooking())->assertJsonValidationErrors('rate_restrictions');
    $this->postJson("{$this->base}/reservations", rrBooking(['rate_plan_id' => $other]))->assertCreated();
});

it('takes a restricted booking when a manager gives a reason, and records it', function () {
    rrNewYear();

    $this->postJson("{$this->base}/reservations", rrBooking(['restriction_override_reason' => 'Regular guest']))->assertForbidden();
    expect(DB::table('reservations')->count())->toBe(0);

    Sanctum::actingAs($this->manager);
    $id = $this->postJson("{$this->base}/reservations", rrBooking(['restriction_override_reason' => 'Regular guest']))->assertCreated()->json('data.id');

    $change = DB::table('reservation_changes')->where('reservation_id', $id)->where('action', 'restriction_overridden')->sole();
    expect($change->reason)->toBe('Regular guest')
        ->and(AuditLog::query()->where('event', 'reservation.restriction_overridden')->sole()->changes['rules'])->toBe(['Dec 31 is closed for sale.']);
});

it('records no override when the stay breaks nothing', function () {
    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/reservations", rrBooking(['restriction_override_reason' => 'Just in case']))->assertCreated();

    expect(DB::table('reservation_changes')->where('action', 'restriction_overridden')->count())->toBe(0);
});

it('never lets an override take a room that is not free', function () {
    rrNewYear();
    DB::table('rooms')->where('room_type_id', $this->type->id)->update(['housekeeping_status' => 'Out of Order']);
    Sanctum::actingAs($this->manager);

    $this->postJson("{$this->base}/reservations", rrBooking(['restriction_override_reason' => 'Regular guest']))->assertJsonValidationErrors('room_type_id');
});

it('returns the first booking when it is sent again after a rule is added', function () {
    $id = $this->postJson("{$this->base}/reservations", rrBooking(['idempotency_key' => 'rr-1']))->assertCreated()->json('data.id');
    rrNewYear();

    $this->postJson("{$this->base}/reservations", rrBooking(['idempotency_key' => 'rr-1']))->assertOk()->assertJsonPath('data.id', $id);
});

it('lets a guest join the waitlist for restricted dates, and checks when they are booked', function () {
    rrNewYear();

    $id = $this->postJson("{$this->base}/waitlist", ['guest_name' => 'Leo Tan', 'phone' => '09171234567', ...rrStay()])->assertCreated()->json('data.id');
    $this->getJson("{$this->base}/waitlist")->assertOk()->assertJsonPath('data.0.restrictions', ['Dec 31 is closed for sale.']);

    $this->postJson("{$this->base}/waitlist/{$id}/book")->assertJsonValidationErrors('rate_restrictions');
    $this->postJson("{$this->base}/waitlist/{$id}/book", ['restriction_override_reason' => 'Regular guest'])->assertForbidden();
    expect(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Waitlist');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/waitlist/{$id}/book", ['restriction_override_reason' => 'Regular guest'])->assertOk();
    expect(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Confirmed')
        ->and(DB::table('reservation_changes')->where('reservation_id', $id)->where('action', 'restriction_overridden')->count())->toBe(1);
});

it('says when a season price was not applied because the stay is too short', function () {
    $season = ['code' => 'SEA-1', 'property_id' => $this->hotel->id, 'season_name' => 'Holiday season 2026', 'start_date' => '2026-12-15', 'end_date' => '2027-01-05', 'adjustment_type' => 'Percent', 'adjustment_value' => 20, 'priority' => 2, 'minimum_nights' => 2, 'created_at' => now(), 'updated_at' => now()];
    DB::table('seasons')->insert($season);
    $note = 'Holiday season 2026 price not applied: needs 2 nights';

    $short = $this->getJson("{$this->base}/rate-quote?".http_build_query(rrStay(['check_out_date' => '2026-12-31'])))->assertOk()->json('data');
    expect($short['not_included'])->toContain($note)->and($short['before_tax'])->toEqual(1000);

    $long = $this->getJson("{$this->base}/rate-quote?".http_build_query(rrStay()))->assertOk()->json('data');
    expect($long['not_included'])->not->toContain($note)->and($long['before_tax'])->toEqual(2400);
});

it('checks a changed booking when it is quoted and again when it is saved', function () {
    $id = $this->postJson("{$this->base}/reservations", rrBooking(['check_in_date' => '2026-12-29', 'check_out_date' => '2026-12-31']))->assertCreated()->json('data.id');
    $changes = ['check_out_date' => '2027-01-01'];
    $confirm = fn (array $quote, array $extra = []): array => [...$changes, 'revision' => $quote['revision'], 'expected_total' => $quote['proposed']['total'], 'quote_token' => $quote['quote_token'], 'reason' => 'Guest request', 'requested_by' => 'Maria', 'channel' => 'Phone', ...$extra];

    // The rule is added after the desk was shown a clean quote.
    $quote = $this->postJson("{$this->base}/reservations/{$id}/amendment-quote", $changes)->assertOk()->assertJsonPath('data.restrictions', [])->json('data');
    Restrictions::rule($this->hotel->id, ['stop_sell' => true]);
    $this->postJson("{$this->base}/reservations/{$id}/amend", $confirm($quote))->assertJsonValidationErrors('rate_restrictions');

    // Dec 30 was already booked, so only the added night is named.
    $quote = $this->postJson("{$this->base}/reservations/{$id}/amendment-quote", $changes)->assertOk()->assertJsonPath('data.restrictions', ['Dec 31 is closed for sale.'])->json('data');
    $this->postJson("{$this->base}/reservations/{$id}/amend", $confirm($quote, ['restriction_override_reason' => 'Flight moved']))->assertForbidden();
    expect((string) DB::table('reservations')->where('id', $id)->value('check_out_date'))->toStartWith('2026-12-31');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/reservations/{$id}/amend", $confirm($quote, ['restriction_override_reason' => 'Flight moved']))->assertOk();
    expect(DB::table('reservation_changes')->where('reservation_id', $id)->where('action', 'restriction_overridden')->value('reason'))->toBe('Flight moved');
});

it('saves a change of guests on a booking the rules would now refuse', function () {
    $id = $this->postJson("{$this->base}/reservations", rrBooking())->assertCreated()->json('data.id');
    rrNewYear(['closed_to_arrival' => true, 'min_nights' => 9, 'start_date' => '2026-12-30']);

    $quote = $this->postJson("{$this->base}/reservations/{$id}/amendment-quote", ['adults' => 1])->assertOk()->assertJsonPath('data.restrictions', [])->json('data');
    $this->postJson("{$this->base}/reservations/{$id}/amend", ['adults' => 1, 'revision' => $quote['revision'], 'expected_total' => $quote['proposed']['total'], 'quote_token' => $quote['quote_token'], 'reason' => 'Guest request', 'requested_by' => 'Maria', 'channel' => 'Phone'])->assertOk();
});

it('lets an in-house guest leave early on a date closed to departures', function () {
    $id = $this->postJson("{$this->base}/reservations", rrBooking(['check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-14']))->assertCreated()->json('data.id');
    DB::table('reservations')->where('id', $id)->update(['status' => 'Checked In']);
    Restrictions::rule($this->hotel->id, ['closed_to_departure' => true, 'min_nights' => 5, 'start_date' => '2026-12-11']);

    $this->postJson("{$this->base}/reservations/{$id}/amendment-quote", ['check_out_date' => '2026-12-12'])->assertOk()->assertJsonPath('data.restrictions', []);
});

it('confirms a held booking whatever the rules say now', function () {
    $id = $this->postJson("{$this->base}/reservations", rrBooking())->assertCreated()->json('data.id');
    DB::table('reservations')->where('id', $id)->update(['status' => 'Held']);
    rrNewYear();

    $this->postJson("{$this->base}/reservations/{$id}/confirm")->assertOk();
});

it('checks a group per room type, and records an override on the rooms it covers', function () {
    rrNewYear(['room_type_id' => $this->suite->id]);
    $message = 'Suite: Dec 31 is closed for sale.';

    $this->postJson("{$this->base}/group-bookings", rrGroup())->assertJsonValidationErrors(['rate_restrictions' => $message]);
    $this->postJson("{$this->base}/group-bookings", rrGroup(['restriction_override_reason' => 'Contract']))->assertForbidden();
    expect(DB::table('group_bookings')->count())->toBe(0)->and(DB::table('reservations')->count())->toBe(0);

    Sanctum::actingAs($this->manager);
    $group = $this->postJson("{$this->base}/group-bookings", rrGroup(['restriction_override_reason' => 'Contract']))->assertCreated()->json('data.id');

    $suite = DB::table('reservations')->where('group_booking_id', $group)->where('room_type_id', $this->suite->id)->value('id');
    $change = DB::table('reservation_changes')->where('action', 'restriction_overridden')->sole();
    expect((int) $change->reservation_id)->toBe((int) $suite)->and($change->reason)->toBe('Contract');
});

it('saves a group quotation for restricted dates and checks it when it is booked', function () {
    rrNewYear();
    $id = $this->postJson("{$this->base}/group-bookings/quotations", rrGroup())->assertCreated()->json('data.id');
    $both = ['Standard: Dec 31 is closed for sale.', 'Suite: Dec 31 is closed for sale.'];

    $this->getJson("{$this->base}/group-bookings/{$id}")->assertOk()->assertJsonPath('data.restrictions', $both);
    $this->postJson("{$this->base}/group-bookings/{$id}/book")->assertJsonValidationErrors('rate_restrictions');
    expect(DB::table('group_bookings')->where('id', $id)->value('status'))->toBe('Quoted');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/group-bookings/{$id}/book", ['restriction_override_reason' => 'Contract'])->assertOk();
    expect(DB::table('reservation_changes')->where('action', 'restriction_overridden')->count())->toBe(2);
    $this->getJson("{$this->base}/group-bookings/{$id}")->assertOk()->assertJsonPath('data.restrictions', []);
});

it('does not hold a group to a rule for one rate plan', function () {
    rrNewYear(['rate_plan_id' => Restrictions::plan($this->hotel->id, 'BAR', default: true)]);

    $this->postJson("{$this->base}/group-bookings", rrGroup())->assertCreated();
});

it('checks the rate plan a group room is moved to, and keeps the override in its history', function () {
    $promo = Restrictions::plan($this->hotel->id, 'PROMO');
    rrNewYear(['rate_plan_id' => $promo]);
    $group = $this->postJson("{$this->base}/group-bookings", rrGroup())->assertCreated()->json('data.id');
    $id = DB::table('reservations')->where('group_booking_id', $group)->where('room_type_id', $this->type->id)->value('id');

    $quote = $this->postJson("{$this->base}/reservations/{$id}/amendment-quote", ['rate_plan_id' => $promo])->assertOk()
        ->assertJsonPath('data.restrictions', ['Dec 31 is closed for sale.'])->json('data');
    $change = ['rate_plan_id' => $promo, 'revision' => $quote['revision'], 'expected_total' => $quote['proposed']['total'], 'quote_token' => $quote['quote_token'], 'reason' => 'Guest request', 'requested_by' => 'Maria', 'channel' => 'Phone'];
    $this->postJson("{$this->base}/reservations/{$id}/amend", $change)->assertJsonValidationErrors('rate_restrictions');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/reservations/{$id}/amend", [...$change, 'restriction_override_reason' => 'Contract'])->assertOk();

    $override = collect($this->getJson("{$this->base}/reservations/{$id}/history")->assertOk()->json('data'))->firstWhere('action', 'restriction_overridden');
    expect($override)->reason->toBe('Contract')->related->toBe(['rules' => ['Dec 31 is closed for sale.']]);
});

it('lists what a group would break before it is saved', function () {
    rrNewYear(['room_type_id' => $this->suite->id]);
    $url = "{$this->base}/group-bookings/restrictions?".http_build_query(['arrival' => '2026-12-30', 'departure' => '2027-01-01', 'room_type_ids' => [$this->type->id, $this->suite->id]]);

    $this->getJson($url)->assertOk()->assertExactJson(['data' => ['Suite: Dec 31 is closed for sale.']]);

    Sanctum::actingAs(Access::userWith(['front_desk.view']));
    $this->getJson($url)->assertForbidden();
});

it('marks closed nights and other rules on the booking calendar, per rate plan', function () {
    $plan = Restrictions::plan($this->hotel->id, 'BAR', default: true);
    Restrictions::plan($this->hotel->id, 'CORP');
    rrNewYear(['rate_plan_id' => $plan]);
    Restrictions::rule($this->hotel->id, ['min_nights' => 2, 'end_date' => '2026-12-30', 'room_type_id' => $this->type->id]);

    $types = collect($this->getJson("{$this->base}/inventory?from=2026-12-30&days=3")->assertOk()->json('data.room_types'))->keyBy('id');
    $nights = fn (int $type, int $row): array => array_map(fn (array $night): array => [$night['closed'], $night['restrictions']], $types[$type]['rates'][$row]['nights']);
    $minimum = 'Arrivals on Dec 30 need at least 2 nights.';

    expect($nights($this->type->id, 0))->toBe([[false, [$minimum]], [true, ['Dec 31 is closed for sale.']], [false, []]])
        ->and($nights($this->type->id, 1))->toBe([[false, [$minimum]], [false, []], [false, []]])
        ->and($nights($this->suite->id, 0))->toBe([[false, []], [true, ['Dec 31 is closed for sale.']], [false, []]]);
});

it('shows a new rule on the calendar at once, even with the page cache on', function () {
    config(['cache.page_seconds' => 60]);
    $admin = Access::userWith(['front_desk.view', 'config.view', 'config.manage']);
    $admin->properties()->attach($this->hotel);
    Sanctum::actingAs($admin);
    $url = "{$this->base}/inventory?from=2026-12-31&days=1";

    $this->getJson($url)->assertOk()->assertJsonPath('data.room_types.0.rates.0.nights.0.closed', false);
    $this->postJson("{$this->base}/config/rate_restrictions", ['restriction_name' => 'New Year', 'start_date' => '2026-12-31', 'end_date' => '2026-12-31', 'stop_sell' => true])->assertCreated();
    $this->getJson($url)->assertOk()->assertJsonPath('data.room_types.0.rates.0.nights.0.closed', true);
});
