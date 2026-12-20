<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);

    $this->desk = Access::userWith(['front_desk.view', 'night_audit.close']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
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
 * A stay for the test hotel unless a property is given. Three nights from 2026-12-10, 7,500 before tax, 900 tax.
 *
 * @param  array<string, mixed>  $attributes
 */
function nacStay(array $attributes = []): int
{
    $roomId = $attributes['room_id'] ?? test()->roomId;
    $propertyId = $attributes['property_id'] ?? test()->hotel->id;

    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);

    if (($attributes['status'] ?? 'Checked In') === 'Checked In' && $roomId !== null) {
        DB::table('rooms')->where('id', $roomId)->update(['occupancy_status' => 'Occupied']);
    }

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => $roomId === null ? test()->type->id : DB::table('rooms')->where('id', $roomId)->value('room_type_id'),
        'room_id' => $roomId,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'nights' => 3,
        'adults' => 1,
        'amount_before_tax' => 7500,
        'tax_amount' => 900,
        'amount_after_tax' => 8400,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], array_diff_key($attributes, ['property_id' => true, 'room_id' => true])));
}

function nacRoom(int $propertyId, string $number, string $housekeepingStatus = 'Clean'): int
{
    $type = RoomType::forceCreate(['property_id' => $propertyId, 'room_type_code' => 'T'.strtoupper(str()->random(5)), 'room_type_name' => 'Test type', 'base_price' => 2500]);

    return DB::table('rooms')->insertGetId([
        'property_id' => $propertyId,
        'room_number' => $number,
        'room_type_id' => $type->id,
        'housekeeping_status' => $housekeepingStatus,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function nacOutlet(int $propertyId): int
{
    return DB::table('fb_outlets')->insertGetId(['property_id' => $propertyId, 'name' => 'Restaurant '.str()->random(6), 'created_at' => now(), 'updated_at' => now()]);
}

/**
 * @param  array<string, mixed>  $attributes
 */
function nacFbCheck(int $propertyId, int $outletId, array $attributes = []): void
{
    DB::table('fb_checks')->insert(array_merge([
        'code' => 'FB-'.str()->random(8),
        'property_id' => $propertyId,
        'fb_outlet_id' => $outletId,
        'service' => 'Dine In',
        'status' => 'Open',
        'business_date' => '2026-12-11',
        'total' => 850,
        'opened_by' => 'Test',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/**
 * The check with this key from a checks response.
 *
 * @return array<string, mixed>
 */
function nacItem(TestResponse $response, string $key): array
{
    return collect($response->json('data.checks'))->firstWhere('key', $key);
}

it('reads the checks without changing anything', function () {
    nacStay(['check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $before = [
        'folios' => DB::table('folios')->count(),
        'charges' => DB::table('folio_charges')->count(),
        'runs' => DB::table('night_audit_runs')->count(),
        'logs' => DB::table('night_audit_logs')->count(),
        'audit' => DB::table('audit_logs')->count(),
    ];

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")
        ->assertOk()
        ->assertJsonPath('data.business_date', '2026-12-11')
        ->assertJsonPath('data.can_close', false);

    expect(nacItem($response, 'departures')['count'])->toBe(1);
    expect(nacItem($response, 'folios_missing')['severity'])->toBe('passed');

    expect([
        'folios' => DB::table('folios')->count(),
        'charges' => DB::table('folio_charges')->count(),
        'runs' => DB::table('night_audit_runs')->count(),
        'logs' => DB::table('night_audit_logs')->count(),
        'audit' => DB::table('audit_logs')->count(),
    ])->toBe($before);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
});

it('blocks the close on an open food and beverage check dated on or before the business date', function () {
    nacFbCheck($this->hotel->id, nacOutlet($this->hotel->id), ['business_date' => '2026-12-10']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    expect(nacItem($response, 'fb_checks'))->toMatchArray(['severity' => 'blocker', 'count' => 1]);
    expect($response->json('data.can_close'))->toBeFalse();

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('fb_checks');

    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
});

it('ignores settled, future-dated and other-property food and beverage checks', function () {
    $outlet = nacOutlet($this->hotel->id);
    $otherProperty = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    $otherOutlet = nacOutlet($otherProperty->id);

    nacFbCheck($this->hotel->id, $outlet, ['status' => 'Settled', 'business_date' => '2026-12-11', 'settled_at' => now()]);
    nacFbCheck($this->hotel->id, $outlet, ['business_date' => '2026-12-12']);
    nacFbCheck($otherProperty->id, $otherOutlet, ['business_date' => '2026-12-10']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'fb_checks'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect(nacItem($response, 'fb_room_charges'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect($response->json('data.can_close'))->toBeTrue();
});

it('blocks the close on a guest due to arrive and clears it once marked no-show', function () {
    $arrivalId = nacStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-11', 'room_id' => null]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('arrivals');

    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")
        ->assertOk()
        ->assertJsonPath('data.checks.1.items.0.id', $arrivalId);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/no-show")->assertOk();

    expect(DB::table('reservations')->where('id', $arrivalId)->value('status'))->toBe('No Show');

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    expect(nacItem($response, 'arrivals'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect($response->json('data.can_close'))->toBeTrue();
});

it('refuses a no-show for a future arrival, a guest already in house, or without night_audit.close', function () {
    $futureId = nacStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-20', 'room_id' => null]);
    $inHouseId = nacStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$futureId}/no-show")->assertUnprocessable();
    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$inHouseId}/no-show")->assertUnprocessable();

    expect(DB::table('reservations')->where('id', $futureId)->value('status'))->toBe('Confirmed');
    expect(DB::table('reservations')->where('id', $inHouseId)->value('status'))->toBe('Checked In');

    $arrivalId = nacStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-11', 'room_id' => null]);
    $frontDeskOnly = Access::userWith(['front_desk.view']);
    $frontDeskOnly->properties()->attach($this->hotel);
    Sanctum::actingAs($frontDeskOnly);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$arrivalId}/no-show")->assertForbidden();
    expect(DB::table('reservations')->where('id', $arrivalId)->value('status'))->toBe('Confirmed');
});

it('blocks the close when an occupied room has no guest in house', function () {
    DB::table('rooms')->where('id', $this->roomId)->update(['occupancy_status' => 'Occupied']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'occupancy'))->toMatchArray(['severity' => 'blocker', 'count' => 1]);
    expect($response->json('data.can_close'))->toBeFalse();
});

it('blocks the close when a guest in house is in a room not marked occupied', function () {
    nacStay();
    DB::table('rooms')->where('id', $this->roomId)->update(['occupancy_status' => 'Vacant']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'occupancy'))->toMatchArray(['severity' => 'blocker', 'count' => 1]);
});

it('blocks the close when two guests in house share one room', function () {
    nacStay();
    nacStay();
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'occupancy'))->toMatchArray(['severity' => 'blocker', 'count' => 1]);
});

it('ignores dirty vacant rooms and reports open housekeeping tasks as a warning only', function () {
    nacRoom($this->hotel->id, '102', 'Dirty');
    DB::table('housekeeping_tasks')->insert([
        'code' => 'HK-'.str()->random(8),
        'property_id' => $this->hotel->id,
        'room_id' => $this->roomId,
        'status' => 'Pending',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'occupancy'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect(nacItem($response, 'housekeeping_tasks'))->toMatchArray(['severity' => 'warning', 'count' => 1]);
    expect($response->json('data.can_close'))->toBeTrue();
    expect($response->json('data.summary.warnings'))->toBe(1);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertOk()
        ->assertJsonPath('data.exceptions', 1);

    expect(DB::table('night_audit_runs')->where('property_id', $this->hotel->id)->value('status'))->toBe('Completed with Warnings');
});

it('reports a guest with no folio as recoverable and opens the folio when the day closes', function () {
    nacStay();
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'folios_missing'))->toMatchArray(['severity' => 'recoverable', 'count' => 1]);
    expect($response->json('data.can_close'))->toBeTrue();

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    expect(DB::table('folios')->count())->toBe(1);
    expect(DB::table('folio_charges')->where('charge_type', 'Room')->count())->toBe(1);
});

it('blocks the close when a guest in house has a closed folio', function () {
    nacStay();
    app(Folios::class)->openMissing($this->hotel);
    DB::table('folios')->update(['status' => 'Closed']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    expect(nacItem($response, 'folios_closed'))->toMatchArray(['severity' => 'blocker', 'count' => 1]);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('folios_closed');

    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('refuses a missing or malformed business date with 422 and writes no audit record', function (array $payload) {
    nacStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('business_date');

    expect(DB::table('night_audit_logs')->count())->toBe(0);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
})->with([
    'missing' => [[]],
    'wrong format' => [['business_date' => '11/12/2026']],
]);

it('refuses a stale business date with 409, changes nothing and writes no audit record', function () {
    nacStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-10'])
        ->assertStatus(409);

    expect(DB::table('night_audit_logs')->count())->toBe(0);
    expect(DB::table('night_audit_runs')->count())->toBe(0);
    expect(DB::table('folio_charges')->count())->toBe(0);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
});

it('writes a Held attempt when a blocker stops the close', function () {
    nacStay(['check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertUnprocessable();

    $log = DB::table('night_audit_logs')->where('property_id', $this->hotel->id)->get();
    expect($log)->toHaveCount(1);
    expect($log->first())
        ->status->toBe('Held')
        ->business_date->toStartWith('2026-12-11')
        ->user_id->toBe($this->desk->id)
        ->audit_id->toBeNull();
    expect($log->first()->message)->toContain('departing guest');
    expect(DB::table('night_audit_runs')->count())->toBe(0);
});

it('writes a run record and a linked Closed log when the day closes', function () {
    nacStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    $run = DB::table('night_audit_runs')->where('property_id', $this->hotel->id)->first();
    expect($run)
        ->business_date->toStartWith('2026-12-11')
        ->status->toBe('Completed')
        ->room_charges_posted->toBe(1)
        ->run_by_id->toBe($this->desk->id);

    $log = DB::table('night_audit_logs')->where('property_id', $this->hotel->id)->first();
    expect($log)
        ->status->toBe('Closed')
        ->audit_id->toBe($run->id)
        ->user_id->toBe($this->desk->id);
    expect($log->started_at)->not->toBeNull();
    expect($log->finished_at)->not->toBeNull();
});

it('posts each night at the rate booked for that night, not the stay average', function () {
    $stayId = nacStay();
    DB::table('reservation_night_rates')->insert([
        'reservation_id' => $stayId,
        'idx' => 1,
        'stay_date' => '2026-12-11',
        'rate' => 3000,
        'gst_rate' => 12,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    $charge = DB::table('folio_charges')->where('idempotency_key', "room-night:{$stayId}:2026-12-11")->first();
    expect($charge)->not->toBeNull()
        ->and((float) $charge->amount)->toBe(3000.0)
        ->and((float) $charge->gst_amount)->toBe(360.0)
        ->and((float) $charge->total)->toBe(3360.0);
});

it('rejects a second close of the same date and records and posts nothing twice', function () {
    nacStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();
    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertStatus(409);

    expect(DB::table('night_audit_runs')->where('property_id', $this->hotel->id)->count())->toBe(1);
    expect(DB::table('folio_charges')->where('charge_type', 'Room')->count())->toBe(1);
    expect(DB::table('night_audit_logs')->where('status', 'Closed')->count())->toBe(1);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-12');
});

it('rolls back every posting and writes one Failed attempt when the run record cannot be written', function () {
    nacStay();
    // A run already exists for this date, so the run insert violates the unique key after the room night is posted.
    DB::table('night_audit_runs')->insert([
        'property_id' => $this->hotel->id,
        'business_date' => '2026-12-11',
        'status' => 'Completed',
        'room_charges_posted' => 0,
        'amount_posted' => 0,
        'no_shows_flagged' => 0,
        'folios_opened' => 0,
        'run_trigger' => 'Manual',
        'run_by_id' => $this->desk->id,
        'exceptions' => 0,
        'log' => 'Seeded for a failure test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertStatus(500);

    expect(DB::table('folio_charges')->count())->toBe(0);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-11');
    expect(DB::table('night_audit_logs')->where('status', 'Failed')->where('property_id', $this->hotel->id)->count())->toBe(1);
    expect(DB::table('night_audit_logs')->where('status', 'Closed')->count())->toBe(0);
});

it('rejects a second room night under the same key in the database', function () {
    $stayId = nacStay();
    app(Folios::class)->openMissing($this->hotel);
    $folioId = DB::table('folios')->where('reservation_id', $stayId)->value('id');
    $charge = [
        'folio_id' => $folioId,
        'posting_date' => '2026-12-11',
        'stay_date' => '2026-12-11',
        'charge_type' => 'Room',
        'description' => 'Room night · 2026-12-11',
        'qty' => 1,
        'rate' => 2500,
        'amount' => 2500,
        'gst_amount' => 300,
        'total' => 2800,
        'auto_posted' => true,
        'idempotency_key' => "room-night:{$stayId}:2026-12-11",
        'reservation_id' => $stayId,
        'created_at' => now(),
        'updated_at' => now(),
    ];

    DB::table('folio_charges')->insert($charge);

    expect(fn () => DB::table('folio_charges')->insert($charge))
        ->toThrow(QueryException::class);
});

it('lets only attached users with front_desk.view read the checks', function () {
    Sanctum::actingAs(Access::userWith(['night_audit.close']));
    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertForbidden();

    $stranger = Access::userWith(['front_desk.view']);
    Sanctum::actingAs($stranger);
    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertForbidden();
});

it('keeps each property separate in the checks and the close', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    DB::table('properties')->where('id', $other->id)->update(['business_date' => '2026-12-11']);
    $otherRoom = nacRoom($other->id, '201');
    nacStay(['property_id' => $other->id, 'room_id' => $otherRoom, 'check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    expect(nacItem($response, 'departures'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect($response->json('data.can_close'))->toBeTrue();

    $this->getJson("/api/properties/{$other->id}/night-audit/checks")->assertForbidden();
});

/**
 * Sets the test clock to a Manila wall-clock time.
 */
function natAt(string $manila): void
{
    $instant = CarbonImmutable::parse($manila, 'Asia/Manila');

    Carbon::setTestNow($instant);
    CarbonImmutable::setTestNow($instant);
}

afterEach(function () {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

it('recommends 02:00 on the calendar day after the business date and warns before it', function () {
    natAt('2026-12-11 12:00');
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect($response->json('data.timing'))
        ->toMatchArray([
            'timezone' => 'Asia/Manila',
            'recommended_at' => '2026-12-12T02:00:00+08:00',
            'overdue_at' => '2026-12-13T02:00:00+08:00',
            'is_early' => true,
            'is_overdue' => false,
        ]);
    expect($response->json('data.timing.warnings'))->toHaveCount(1);
    expect($response->json('data.can_close'))->toBeTrue();
});

it('marks the close early just before 02:00 and on time from 02:00 on the next day', function (string $manila, bool $early) {
    natAt($manila);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect($response->json('data.timing.is_early'))->toBe($early);
    expect($response->json('data.timing.warnings') === [])->toBe(! $early);
})->with([
    'midnight starting the next day is early' => ['2026-12-12 00:00', true],
    'one minute before the recommended time is early' => ['2026-12-12 01:59', true],
    'the recommended time is on time' => ['2026-12-12 02:00', false],
]);

it('uses the property timezone for the early check, not UTC', function () {
    // 17:30 UTC is 01:30 in Manila on the 12th: still early. 18:00 UTC is 02:00 in Manila: on time.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-11T17:30:00Z'));
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-11T17:30:00Z'));
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")
        ->assertOk()
        ->assertJsonPath('data.timing.is_early', true);

    $onTime = CarbonImmutable::parse('2026-12-11T18:00:00Z');
    Carbon::setTestNow($onTime);
    CarbonImmutable::setTestNow($onTime);

    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")
        ->assertOk()
        ->assertJsonPath('data.timing.is_early', false);
});

it('marks a business date overdue 24 hours after its recommended time, and not before', function (string $manila, bool $overdue) {
    natAt($manila);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect($response->json('data.timing.is_overdue'))->toBe($overdue);
    expect($response->json('data.timing.is_early'))->toBeFalse();
    expect($response->json('data.timing.warnings') === [])->toBe(! $overdue);
})->with([
    'one minute before the overdue time' => ['2026-12-13 01:59', false],
    'at the overdue time' => ['2026-12-13 02:00', true],
]);

it('lets an early close proceed: the timing warning never blocks the close', function () {
    nacStay();
    natAt('2026-12-11 23:00');
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")
        ->assertOk()
        ->assertJsonPath('data.timing.is_early', true)
        ->assertJsonPath('data.can_close', true);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertOk()
        ->assertJsonPath('data.next_business_date', '2026-12-12');

    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-12');
});

it('closes a business date with zero occupied rooms and posts no room nights', function () {
    natAt('2026-12-12 02:30');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])
        ->assertOk()
        ->assertJsonPath('data.room_nights', 0)
        ->assertJsonPath('data.exceptions', 0);

    expect(DB::table('folio_charges')->count())->toBe(0);
    expect(DB::table('night_audit_logs')->where('status', 'Closed')->count())->toBe(1);
    expect(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-12');
});

it('does not block the close on an ordinary outstanding balance of a guest in house', function () {
    $stayId = nacStay(['advance_paid' => 0]);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();
    expect($response->json('data.can_close'))->toBeTrue();

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    $folio = DB::table('folios')->where('reservation_id', $stayId)->first();
    expect((float) DB::table('folio_charges')->where('folio_id', $folio->id)->sum('total'))->toBeGreaterThan(0.0);
});

it('does not block the close on a future reservation', function () {
    nacStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-20', 'room_id' => null]);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(nacItem($response, 'arrivals'))->toMatchArray(['severity' => 'passed', 'count' => 0]);
    expect($response->json('data.can_close'))->toBeTrue();

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();
});

it('does not block the close on laundry still in progress and leaves the orders untouched', function () {
    DB::table('laundry_orders')->insert([
        ['code' => 'LND-2026-00001', 'property_id' => $this->hotel->id, 'order_type' => 'House', 'status' => 'Requested', 'created_at' => now(), 'updated_at' => now()],
        ['code' => 'LND-2026-00002', 'property_id' => $this->hotel->id, 'order_type' => 'House', 'status' => 'In Process', 'created_at' => now(), 'updated_at' => now()],
    ]);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/night-audit/checks")->assertOk();

    expect(collect($response->json('data.checks'))->pluck('key')->all())->not->toContain('laundry');
    expect($response->json('data.can_close'))->toBeTrue();

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    expect(DB::table('laundry_orders')->pluck('status')->all())->toBe(['Requested', 'In Process']);
});

it('writes no business_date.advanced audit entry when the close fails', function () {
    nacStay();
    DB::table('night_audit_runs')->insert([
        'property_id' => $this->hotel->id,
        'business_date' => '2026-12-11',
        'status' => 'Completed',
        'room_charges_posted' => 0,
        'amount_posted' => 0,
        'no_shows_flagged' => 0,
        'folios_opened' => 0,
        'run_trigger' => 'Manual',
        'run_by_id' => $this->desk->id,
        'exceptions' => 0,
        'log' => 'Seeded for a failure test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertStatus(500);

    expect(DB::table('audit_logs')->where('event', 'business_date.advanced')->count())->toBe(0);
    expect(DB::table('audit_logs')->where('event', 'night_audit.closed')->count())->toBe(0);
});
