<?php

use App\Models\Property;
use App\Models\Role;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/** The controls at the desk: room charges turned off, a stay with no room night, a missing ID, and too many guests. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->desk = scUser(['front_desk.view', 'folio.post']);
    $this->supervisor = scUser(['front_desk.view', 'folio.post', 'folio.adjust', 'folio.waive_room_charge', 'night_audit.close']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'adults_capacity' => 2, 'children_capacity' => 1]);
    Finance::taxCodes($this->hotel->id);
    $this->base = "/api/properties/{$this->hotel->id}";
    Sanctum::actingAs($this->desk);
});

function scUser(array $permissions): User
{
    $user = Access::userWith($permissions);
    $user->properties()->attach(test()->hotel);

    return $user;
}

/** A guest who arrived today for two nights at 2,500 plus 300 tax a night. */
function scStay(array $overrides = [], ?string $idNumber = null): int
{
    $room = DB::table('rooms')->insertGetId(['property_id' => test()->hotel->id, 'room_type_id' => test()->type->id, 'room_number' => (string) random_int(100, 99999), 'occupancy_status' => ($overrides['status'] ?? '') === 'Confirmed' ? 'Vacant' : 'Occupied', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $guest = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Leo', 'full_name' => 'Leo Cruz', 'id_number' => $idNumber, 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guest, 'guest_name' => 'Leo Cruz', 'status' => 'Checked In',
        'room_type_id' => test()->type->id, 'room_id' => $room, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ], $overrides));
    app(Folios::class)->openMissing(test()->hotel, [$id]);

    return $id;
}

function scFolio(int $stay): int
{
    return (int) DB::table('folios')->where('reservation_id', $stay)->value('id');
}

it('keeps guest spending off the bill when room charges are off, and still posts the hotel\'s own charges', function () {
    $stay = scStay(['room_charges_allowed' => false]);
    $url = "{$this->base}/folios/".scFolio($stay).'/charges';

    foreach (['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi'] as $type) {
        $this->postJson($url, ['charge_type' => $type, 'description' => 'x', 'amount' => 100])->assertUnprocessable()->assertJsonValidationErrors('charge_type');
    }

    expect(DB::table('folio_charges')->count())->toBe(0);

    foreach (['Stolen / Damaged Items', 'Misc'] as $type) {
        $this->postJson($url, ['charge_type' => $type, 'description' => 'x', 'amount' => 100])->assertCreated();
    }

    $this->patchJson("{$this->base}/reservations/{$stay}/charges-allowed", ['allowed' => true])->assertOk();
    $this->postJson($url, ['charge_type' => 'Minibar', 'description' => 'x', 'amount' => 100])->assertCreated();
});

it('returns the first charge to a retry sent after room charges were turned off', function () {
    $stay = scStay();
    $send = fn () => $this->postJson("{$this->base}/folios/".scFolio($stay).'/charges', ['charge_type' => 'Minibar', 'description' => 'x', 'amount' => 100, 'idempotency_key' => 'k1']);

    $send()->assertCreated();
    DB::table('reservations')->where('id', $stay)->update(['room_charges_allowed' => false]);
    $send()->assertCreated();

    expect(DB::table('folio_charges')->count())->toBe(1);
});

it('refuses check-out with no room night, then lets the desk charge it, take payment and check out', function () {
    $stay = scStay();

    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.room_night_due.total', 2800)->assertJsonPath('data.room_night_due.date', '2026-12-11');
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertUnprocessable()->assertJsonValidationErrors('room_night');

    $this->postJson("{$this->base}/reservations/{$stay}/room-night")->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/room-night")->assertUnprocessable()->assertJsonValidationErrors('room_night');
    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.room_night_due', null)->assertJsonPath('data.folio.balance', 2800);

    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertUnprocessable()->assertJsonValidationErrors('balance');
    $this->postJson("{$this->base}/folios/".scFolio($stay).'/payments', ['mode' => 'Cash', 'amount' => 2800])->assertCreated();
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertOk();

    expect(DB::table('reservation_changes')->count())->toBe(0);
});

it('lets only a supervisor waive the room night, and records the reason', function () {
    $stay = scStay();

    $this->postJson("{$this->base}/reservations/{$stay}/check-out", ['no_room_charge_reason' => 'Regular guest'])->assertForbidden();
    expect(DB::table('reservations')->where('id', $stay)->value('status'))->toBe('Checked In');

    Sanctum::actingAs($this->supervisor);
    $this->postJson("{$this->base}/reservations/{$stay}/check-out", ['no_room_charge_reason' => '  '])->assertUnprocessable()->assertJsonValidationErrors('room_night');
    $this->postJson("{$this->base}/reservations/{$stay}/check-out", ['no_room_charge_reason' => 'Air conditioning failed'])->assertOk();

    $this->getJson("{$this->base}/reservations/{$stay}/history")
        ->assertJsonPath('data.0.action', 'room_charge_waived')->assertJsonPath('data.0.reason', 'Air conditioning failed')->assertJsonPath('data.0.by', $this->supervisor->name);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.room_charge_waived']);
});

it('asks for nothing when the stay has no room price', function () {
    $stay = scStay(['amount_before_tax' => 0, 'tax_amount' => 0, 'amount_after_tax' => 0]);

    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.room_night_due', null);
    $this->postJson("{$this->base}/reservations/{$stay}/check-out")->assertOk();
});

it('needs folio.post to charge the night', function () {
    $stay = scStay();
    Sanctum::actingAs(scUser(['front_desk.view']));

    $this->postJson("{$this->base}/reservations/{$stay}/room-night")->assertForbidden();
});

it('never charges the night twice when the guest stays after all', function () {
    $stay = scStay();
    $this->postJson("{$this->base}/reservations/{$stay}/room-night")->assertCreated();

    Sanctum::actingAs($this->supervisor);
    $this->postJson("{$this->base}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    expect(DB::table('folio_charges')->where('charge_type', 'Room')->count())->toBe(1);
});

it('charges the night at the audit when the desk charge was undone', function () {
    $stay = scStay();
    $charge = $this->postJson("{$this->base}/reservations/{$stay}/room-night")->assertCreated()->json('data.charge_id');

    Sanctum::actingAs($this->supervisor);
    $this->postJson("{$this->base}/folios/".scFolio($stay)."/charges/{$charge}/reverse", ['reason' => 'Guest is staying'])->assertCreated();
    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.room_night_due.total', 2800);
    $this->postJson("{$this->base}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk()->assertJsonPath('data.room_nights', 1);

    expect((float) DB::table('folios')->where('id', scFolio($stay))->value('balance'))->toBe(2800.0);
});

it('needs the main guest\'s ID to check in, or a reason that stays on the booking', function () {
    $stay = scStay(['status' => 'Confirmed']);

    $this->postJson("{$this->base}/reservations/{$stay}/check-in")->assertUnprocessable()->assertJsonValidationErrors('id_waiver_reason');
    expect(DB::table('reservations')->where('id', $stay)->value('status'))->toBe('Confirmed');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['id_waiver_reason' => 'Passport is with the embassy'])->assertOk();
    $this->getJson("{$this->base}/reservations/{$stay}")
        ->assertJsonPath('data.id_waiver.reason', 'Passport is with the embassy')->assertJsonPath('data.id_waiver.by', $this->desk->name)->assertJsonPath('data.id_on_file', false);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.id_waived']);

    // Adding the ID later resolves the waiver without erasing it.
    $this->patchJson("{$this->base}/reservations/{$stay}/identity", ['id_type' => 'Passport', 'id_number' => 'P1'])->assertOk();
    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.id_on_file', true)->assertJsonPath('data.id_waiver.reason', 'Passport is with the embassy');
});

it('records no waiver when the ID is on file', function () {
    $stay = scStay(['status' => 'Confirmed'], 'P1');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['id_waiver_reason' => 'not needed'])->assertOk();
    expect(DB::table('reservation_changes')->count())->toBe(0);
});

it('applies the ID rule to each guest of a group', function () {
    $group = DB::table('group_bookings')->insertGetId(['code' => 'GRP-1', 'property_id' => $this->hotel->id, 'group_name' => 'Cruz', 'status' => 'Confirmed', 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'created_at' => now(), 'updated_at' => now()]);
    $without = scStay(['status' => 'Confirmed', 'group_booking_id' => $group, 'guest_name' => 'No Card']);
    $with = scStay(['status' => 'Confirmed', 'group_booking_id' => $group, 'guest_name' => 'Has Card'], 'P1');
    $url = "{$this->base}/group-bookings/{$group}/check-in";

    $error = $this->postJson($url)->assertUnprocessable()->json('errors.id_waiver_reason.0');
    expect($error)->toContain('No Card')->not->toContain('Has Card')
        ->and(DB::table('reservations')->where('status', 'Checked In')->count())->toBe(0);

    $this->postJson($url, ['id_waiver_reason' => 'IDs are with the tour leader'])->assertOk()->assertJsonPath('data.checked_in', 2);
    expect(DB::table('reservation_changes')->pluck('reservation_id')->all())->toBe([$without]);
});

it('limits the people in a room to what its type holds, counting the main guest', function () {
    $stay = scStay();
    $people = fn (int $count): array => ['occupants' => array_map(fn (int $i): array => ['full_name' => "Guest {$i}"], range(1, $count))];

    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.room.capacity', 3);
    $this->putJson("{$this->base}/reservations/{$stay}/occupants", $people(3))->assertUnprocessable()->assertJsonValidationErrors('occupants');
    $this->putJson("{$this->base}/reservations/{$stay}/occupants", $people(2))->assertOk();

    DB::table('room_types')->where('id', $this->type->id)->update(['children_capacity' => null]);
    $this->putJson("{$this->base}/reservations/{$stay}/occupants", $people(6))->assertOk();
});

it('gives the waiver to managers and not to the front desk', function () {
    $keys = fn (string $role) => Role::where('name', $role)->first()->permissions->pluck('key')->all();

    expect($keys('Hotel Admin'))->toContain('folio.waive_room_charge')->and($keys('Front Desk'))->not->toContain('folio.waive_room_charge');
});

it('saves the guests typed during check-in together with it', function () {
    $stay = scStay(['status' => 'Confirmed']);

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", [
        'identity' => ['phone' => '09171234567', 'email' => 'Leo@Example.com', 'nationality' => 'Filipino', 'id_type' => 'Passport', 'id_number' => 'P77'],
        'occupants' => [['full_name' => ' Ana Cruz ', 'age' => 30, 'gender' => 'Female', 'id_type' => 'Passport', 'id_number' => 'P78']],
    ])->assertOk();

    $guest = DB::table('guests')->where('id', DB::table('reservations')->where('id', $stay)->value('guest_id'))->first();
    expect($guest)->id_number->toBe('P77')->email->toBe('leo@example.com')
        ->and(DB::table('stay_occupants')->where('reservation_id', $stay)->pluck('full_name')->all())->toBe(['Ana Cruz'])
        ->and(DB::table('reservation_changes')->count())->toBe(0);
});

it('keeps none of the guests when the check-in is refused', function (array $body, string $field) {
    $stay = scStay(['status' => 'Confirmed']);

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", $body)->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(DB::table('reservations')->where('id', $stay)->value('status'))->toBe('Confirmed')
        ->and(DB::table('guests')->whereNotNull('phone')->orWhereNotNull('id_number')->count())->toBe(0)
        ->and(DB::table('stay_occupants')->count())->toBe(0);
})->with([
    'too many people' => [['identity' => ['phone' => '0917', 'id_number' => 'P1'], 'occupants' => [['full_name' => 'A'], ['full_name' => 'B'], ['full_name' => 'C']]], 'occupants'],
    'no ID and no reason' => [['identity' => ['phone' => '0917'], 'occupants' => [['full_name' => 'A']]], 'id_waiver_reason'],
    'a guest with no name' => [['identity' => ['id_number' => 'P1'], 'occupants' => [['full_name' => '']]], 'occupants.0.full_name'],
]);

/** The smallest valid PNG, as the signature pad sends it. */
const SC_SIGNATURE = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

it('saves the signature drawn at check-in with the check-in, and shows who recorded it', function () {
    $stay = scStay(['status' => 'Confirmed'], 'P1');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['signature' => ['method' => 'screen', 'image' => SC_SIGNATURE]])->assertOk();

    $this->getJson("{$this->base}/reservations/{$stay}")
        ->assertJsonPath('data.card_signature.method', 'screen')->assertJsonPath('data.card_signature.image', SC_SIGNATURE)->assertJsonPath('data.card_signature.by', $this->desk->name);
    $this->assertDatabaseHas('reservation_changes', ['reservation_id' => $stay, 'action' => 'card_signed', 'reason' => 'On screen']);
    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.card_signed']);
});

it('keeps no signature when the check-in is refused', function () {
    $stay = scStay(['status' => 'Confirmed']);

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['signature' => ['method' => 'screen', 'image' => SC_SIGNATURE]])->assertUnprocessable()->assertJsonValidationErrors('id_waiver_reason');

    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.card_signature', null);
    expect(DB::table('reservations')->where('id', $stay)->value('precheckin_signature'))->toBeNull();
});

it('checks a guest in without a signature', function () {
    $stay = scStay(['status' => 'Confirmed'], 'P1');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['signature' => null])->assertOk();

    $this->getJson("{$this->base}/reservations/{$stay}")->assertJsonPath('data.card_signature', null);
});

it('records a card signed later, and a paper signature replaces the drawing', function () {
    $stay = scStay();
    $url = "{$this->base}/reservations/{$stay}/card-signature";

    $this->putJson($url, ['signature' => ['method' => 'screen', 'image' => SC_SIGNATURE]])->assertOk()->assertJsonPath('data.image', SC_SIGNATURE);
    $this->putJson($url, ['signature' => ['method' => 'paper']])->assertOk()->assertJsonPath('data.method', 'paper')->assertJsonPath('data.image', null);

    expect(DB::table('reservation_changes')->where('reservation_id', $stay)->where('action', 'card_signed')->count())->toBe(2);
});

it('refuses a signature that is missing or is not a PNG drawing', function (array $signature, string $field) {
    $stay = scStay();

    $this->putJson("{$this->base}/reservations/{$stay}/card-signature", ['signature' => $signature])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(DB::table('reservation_changes')->count())->toBe(0);
})->with([
    'no drawing' => [['method' => 'screen'], 'signature.image'],
    'a script' => [['method' => 'screen', 'image' => 'data:text/html;base64,PHNjcmlwdD4='], 'signature.image'],
    'not really a PNG' => [['method' => 'screen', 'image' => 'data:image/png;base64,PHNjcmlwdD4='], 'signature.image'],
    'an unknown method' => [['method' => 'fax'], 'signature.method'],
]);

it('refuses a signature for a closed stay and for a stay of another hotel', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));
    $closed = scStay(['status' => 'Checked Out']);
    $elsewhere = scStay(['property_id' => $other->id]);

    $this->putJson("{$this->base}/reservations/{$closed}/card-signature", ['signature' => ['method' => 'paper']])->assertUnprocessable()->assertJsonValidationErrors('signature');
    $this->putJson("{$this->base}/reservations/{$elsewhere}/card-signature", ['signature' => ['method' => 'paper']])->assertNotFound();
});

it('keeps a reason given for another adult without an ID, and asks none for a child', function () {
    $adult = scStay(['status' => 'Confirmed'], 'P1');
    $child = scStay(['status' => 'Confirmed'], 'P2');
    $body = fn (int $age): array => ['occupants' => [['full_name' => 'Ana Cruz', 'age' => $age]], 'id_waiver_reason' => 'Left at home'];

    $this->postJson("{$this->base}/reservations/{$adult}/check-in", $body(30))->assertOk();
    $this->postJson("{$this->base}/reservations/{$child}/check-in", $body(9))->assertOk();

    $this->getJson("{$this->base}/reservations/{$adult}")->assertJsonPath('data.id_waiver.reason', 'Left at home')->assertJsonPath('data.id_waiver.main_guest', false);
    $this->getJson("{$this->base}/reservations/{$child}")->assertJsonPath('data.id_waiver', null);
});

function scRoom(string $number, array $overrides = []): int
{
    return DB::table('rooms')->insertGetId(array_merge(['property_id' => test()->hotel->id, 'room_type_id' => test()->type->id, 'room_number' => $number, 'occupancy_status' => 'Vacant', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()], $overrides));
}

it('puts the guest in the room picked during check-in and leaves the first room as it was', function () {
    $stay = scStay(['status' => 'Confirmed'], 'P1');
    $first = DB::table('reservations')->where('id', $stay)->value('room_id');
    $picked = scRoom('901');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['room_id' => $picked])->assertOk();

    expect(DB::table('reservations')->where('id', $stay)->value('room_id'))->toBe($picked)
        ->and(DB::table('rooms')->where('id', $picked)->value('occupancy_status'))->toBe('Occupied')
        ->and(DB::table('rooms')->where('id', $first)->first())->occupancy_status->toBe('Vacant')->housekeeping_status->toBe('Clean');
});

it('refuses a picked room that cannot take the guest, and assigns nothing', function (Closure $room) {
    $stay = scStay(['status' => 'Confirmed', 'room_id' => null], 'P1');

    $this->postJson("{$this->base}/reservations/{$stay}/check-in", ['room_id' => $room()])->assertUnprocessable()->assertJsonValidationErrors('room_id');

    expect(DB::table('reservations')->where('id', $stay)->first())->room_id->toBeNull()->status->toBe('Confirmed');
})->with([
    'dirty' => [fn () => scRoom('902', ['housekeeping_status' => 'Dirty'])],
    'out of order' => [fn () => scRoom('903', ['housekeeping_status' => 'Out of Order'])],
    'taken by another stay' => [fn () => DB::table('reservations')->where('id', scStay())->value('room_id')],
    'another room type' => [fn () => scRoom('904', ['room_type_id' => RoomType::forceCreate(['property_id' => test()->hotel->id, 'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 4000])->id])],
    'another hotel' => [fn () => scRoom('905', ['property_id' => Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']))->id])],
]);
