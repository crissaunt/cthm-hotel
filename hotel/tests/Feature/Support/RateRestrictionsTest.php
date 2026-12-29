<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Pricing\RateRestrictions;
use Illuminate\Support\Facades\DB;
use Tests\Support\Access;
use Tests\Support\Restrictions;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->type = rrType('STD');
    $this->plan = rrPlan('BAR');
});

function rrType(string $code): int
{
    return (int) RoomType::forceCreate(['property_id' => test()->hotel->id, 'room_type_code' => $code, 'room_type_name' => $code, 'base_price' => 1000])->id;
}

function rrPlan(string $code): int
{
    return Restrictions::plan(test()->hotel->id, $code);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function rrRule(array $attributes = []): int
{
    return Restrictions::rule(test()->hotel->id, $attributes);
}

/**
 * @return list<string>
 */
function rrMessages(string $checkIn, string $checkOut, ?int $plan = null): array
{
    return array_column(app(RateRestrictions::class)->check(test()->hotel, test()->type, $plan ?? test()->plan, $checkIn, $checkOut), 'message');
}

/**
 * What a change to a 29 to 31 December booking breaks.
 *
 * @param  array<string, mixed>  $changes
 * @return list<string>
 */
function rrChange(array $changes, bool $inHouse = false): array
{
    $booked = ['check_in_date' => '2026-12-29', 'check_out_date' => '2026-12-31', 'room_type_id' => test()->type, 'rate_plan_id' => test()->plan, 'adults' => 2, 'children' => 0];
    $new = [...$booked, ...$changes];

    return array_column(app(RateRestrictions::class)->brokenByChange(test()->hotel, (object) $booked, $new, $new['rate_plan_id'], $inHouse), 'message');
}

it('closes a night for sale, but not the departure date', function () {
    rrRule(['stop_sell' => true, 'start_date' => '2026-12-31']);

    expect(rrMessages('2026-12-30', '2027-01-01'))->toBe(['Dec 31 is closed for sale.'])
        ->and(rrMessages('2026-12-31', '2027-01-01'))->toBe(['Dec 31 is closed for sale.'])
        ->and(rrMessages('2026-12-29', '2026-12-31'))->toBe([])
        ->and(rrMessages('2027-01-01', '2027-01-02'))->toBe([]);
});

it('lists every closed night once, whichever rules close it', function () {
    rrRule(['stop_sell' => true]);
    rrRule(['stop_sell' => true]);

    expect(rrMessages('2026-12-29', '2027-01-02'))->toBe(['Dec 30 is closed for sale.', 'Dec 31 is closed for sale.']);
});

it('closes a date to arrivals only', function () {
    rrRule(['closed_to_arrival' => true, 'start_date' => '2026-12-31']);

    expect(rrMessages('2026-12-31', '2027-01-01'))->toBe(['Guests cannot arrive on Dec 31.'])
        ->and(rrMessages('2026-12-30', '2027-01-01'))->toBe([]);
});

it('closes a date to departures only', function () {
    rrRule(['closed_to_departure' => true, 'start_date' => '2027-01-01', 'end_date' => '2027-01-01']);

    expect(rrMessages('2026-12-30', '2027-01-01'))->toBe(['Guests cannot leave on Jan 1.'])
        ->and(rrMessages('2026-12-30', '2027-01-02'))->toBe([]);
});

it('asks for the minimum nights by arrival date', function () {
    rrRule(['min_nights' => 2]);

    expect(rrMessages('2026-12-30', '2026-12-31'))->toBe(['Arrivals on Dec 30 need at least 2 nights.'])
        ->and(rrMessages('2026-12-31', '2027-01-01'))->toBe(['Arrivals on Dec 31 need at least 2 nights.'])
        ->and(rrMessages('2026-12-30', '2027-01-01'))->toBe([])
        ->and(rrMessages('2026-12-29', '2026-12-30'))->toBe([])
        ->and(rrMessages('2027-01-01', '2027-01-02'))->toBe([]);
});

it('limits the maximum nights by arrival date', function () {
    $id = rrRule(['max_nights' => 5]);

    expect(rrMessages('2026-12-30', '2027-01-04'))->toBe([])
        ->and(rrMessages('2026-12-30', '2027-01-05'))->toBe(['Arrivals on Dec 30 can stay at most 5 nights.']);

    DB::table('rate_restrictions')->where('id', $id)->update(['max_nights' => 1]);
    expect(rrMessages('2026-12-30', '2027-01-01'))->toBe(['Arrivals on Dec 30 can stay at most 1 night.']);
});

it('applies only on the weekdays it names', function (string $days) {
    rrRule(['stop_sell' => true, 'days_of_week' => $days, 'start_date' => '2026-12-01']);

    expect(rrMessages('2026-12-24', '2026-12-26'))->toBe(['Dec 25 is closed for sale.']);
})->with(['Fri', 'mon, FRIDAY']);

it('ignores rules for something else', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay', 'short_code' => 'BBR']));
    rrRule(['stop_sell' => true, 'room_type_id' => rrType('STE')]);
    rrRule(['stop_sell' => true, 'rate_plan_id' => rrPlan('CORP')]);
    rrRule(['stop_sell' => true, 'disabled' => true]);
    rrRule(['stop_sell' => true, 'property_id' => $other->id]);

    expect(rrMessages('2026-12-30', '2027-01-01'))->toBe([]);
});

it('applies a rule for this room type and rate plan', function () {
    rrRule(['closed_to_arrival' => true, 'room_type_id' => $this->type, 'rate_plan_id' => $this->plan]);

    expect(rrMessages('2026-12-30', '2027-01-01'))->toBe(['Guests cannot arrive on Dec 30.']);
});

it('applies only rules for every plan to a stay with no rate plan', function () {
    rrRule(['closed_to_arrival' => true, 'rate_plan_id' => $this->plan]);
    rrRule(['min_nights' => 3]);

    $broken = app(RateRestrictions::class)->check($this->hotel, $this->type, null, '2026-12-30', '2027-01-01');

    expect(array_column($broken, 'type'))->toBe(['min_nights']);
});

it('returns every rule a stay breaks', function () {
    $first = rrRule(['stop_sell' => true, 'restriction_name' => 'New Year']);
    rrRule(['min_nights' => 2]);

    $broken = app(RateRestrictions::class)->check($this->hotel, $this->type, $this->plan, '2026-12-31', '2027-01-01');

    expect($broken)->toHaveCount(2)
        ->and($broken[0])->toBe(['rule_id' => $first, 'rule' => 'New Year', 'type' => 'stop_sell', 'date' => '2026-12-31', 'message' => 'Dec 31 is closed for sale.']);
});

it('checks nothing when only the guests of a booking change', function () {
    rrRule(['stop_sell' => true, 'min_nights' => 9, 'start_date' => '2026-12-01']);

    expect(rrChange(['adults' => 1]))->toBe([]);
});

it('checks every rule when the room type or rate plan changes', function () {
    rrRule(['stop_sell' => true, 'end_date' => '2026-12-30']);

    expect(rrChange(['room_type_id' => rrType('STE')]))->toBe(['Dec 30 is closed for sale.'])
        ->and(rrChange(['rate_plan_id' => rrPlan('CORP')]))->toBe(['Dec 30 is closed for sale.']);
});

it('checks only the added nights and the new departure when a booking is extended', function () {
    rrRule(['stop_sell' => true]);
    rrRule(['closed_to_arrival' => true, 'start_date' => '2026-12-29', 'end_date' => '2026-12-29']);
    rrRule(['closed_to_departure' => true, 'start_date' => '2027-01-01', 'end_date' => '2027-01-01']);

    expect(rrChange(['check_out_date' => '2027-01-01']))->toBe(['Dec 31 is closed for sale.', 'Guests cannot leave on Jan 1.']);
});

it('checks the length but not the unchanged departure when the arrival moves', function () {
    rrRule(['closed_to_departure' => true]);
    rrRule(['closed_to_arrival' => true, 'min_nights' => 2]);

    expect(rrChange(['check_in_date' => '2026-12-30']))->toBe(['Guests cannot arrive on Dec 30.', 'Arrivals on Dec 30 need at least 2 nights.']);
});

it('never blocks an in-house guest from leaving early', function () {
    rrRule(['closed_to_departure' => true, 'min_nights' => 2, 'start_date' => '2026-12-29']);

    expect(rrChange(['check_out_date' => '2026-12-30'], inHouse: true))->toBe([]);
});

it('checks added nights, departure and maximum when an in-house guest stays longer', function () {
    rrRule(['stop_sell' => true]);
    rrRule(['min_nights' => 9, 'max_nights' => 2, 'start_date' => '2026-12-29', 'end_date' => '2026-12-29']);
    rrRule(['closed_to_departure' => true, 'start_date' => '2027-01-01', 'end_date' => '2027-01-01']);

    expect(rrChange(['check_out_date' => '2027-01-01'], inHouse: true))->toBe([
        'Dec 31 is closed for sale.',
        'Guests cannot leave on Jan 1.',
        'Arrivals on Dec 29 can stay at most 2 nights.',
    ]);
});
