<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 0]);

    $this->roomIds = [];
    foreach (['101', '102'] as $number) {
        $this->roomIds[] = DB::table('rooms')->insertGetId([
            'property_id' => $this->hotel->id,
            'room_number' => $number,
            'room_type_id' => $this->type->id,
            'housekeeping_status' => 'Clean',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

/**
 * A two-night group of the given rooms. Each room has two adults: the primary guest named here, and one other adult.
 *
 * @param  list<array<string, mixed>>  $rooms
 * @return array<string, mixed>
 */
function groupPayload(int $typeId, array $rooms): array
{
    return [
        'name' => 'Sharma Wedding',
        'type' => 'Wedding',
        'arrival' => '2026-12-11',
        'departure' => '2026-12-13',
        'payer' => 'company',
        'main_guest' => 'Acme Corp',
        'phone_code' => '+91',
        'phone' => '9810011006',
        'rooms' => array_map(
            fn (string $name): array => [
                'room_type_id' => $typeId,
                'guest_name' => $name,
                'adults' => 2,
                'children' => 0,
                'occupants' => ["Partner of {$name}"],
            ],
            $rooms,
        ),
    ];
}

/** Puts an ID on file for every guest, as the desk does before check-in. */
function groupIdsOnFile(): void
{
    DB::table('guests')->update(['id_number' => 'P1234567']);
}

it('creates a group with a block and one confirmed reservation per room', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->assertCreated()
        ->json('data.id');

    expect(DB::table('group_bookings')->where('id', $groupId)->value('status'))->toBe('Confirmed');
    expect(DB::table('group_bookings')->where('id', $groupId)->value('payer_name'))->toBe('Acme Corp');
    expect(DB::table('group_room_blocks')->where('group_booking_id', $groupId)->value('rooms_blocked'))->toBe(2);
    expect(DB::table('reservations')->where('group_booking_id', $groupId)->where('booking_type', 'Group')->count())->toBe(2);
    expect((float) DB::table('reservations')->where('group_booking_id', $groupId)->value('amount_before_tax'))->toBe(5000.0);

    $this->getJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}")
        ->assertOk()
        ->assertJsonCount(2, 'data.rooming')
        ->assertJsonPath('data.movements.0.arrivals', 2)
        ->assertJsonPath('data.movements.0.in_house', 2)
        ->assertJsonPath('data.movements.2.departures', 2);

    $this->getJson("/api/properties/{$this->hotel->id}/group-bookings")
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Sharma Wedding')
        ->assertJsonPath('data.0.company', 'Acme Corp');
});

it('refuses a group that asks for more rooms than are free', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['A', 'B', 'C']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rooms');

    expect(DB::table('group_bookings')->count())->toBe(0);
    expect(DB::table('reservations')->count())->toBe(0);
});

it('refuses more adults in a room than the room type holds', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['adults_capacity' => 1]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('rooms.0.adults');
});

it('refuses group check-in until every due room has a room', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->json('data.id');

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->pluck('id')->all();
    DB::table('reservations')->where('id', $reservationIds[0])->update(['room_id' => $this->roomIds[0]]);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');
});

it('checks in the group once every due room has a room', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->json('data.id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id')->all();
    groupIdsOnFile();
    DB::table('reservations')->where('id', $reservationIds[0])->update(['room_id' => $this->roomIds[0]]);
    DB::table('reservations')->where('id', $reservationIds[1])->update(['room_id' => $this->roomIds[1]]);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertOk()
        ->assertJsonPath('data.checked_in', 2);

    expect(DB::table('reservations')->where('group_booking_id', $groupId)->where('status', 'Checked In')->count())->toBe(2);
    expect(DB::table('rooms')->whereIn('id', $this->roomIds)->where('occupancy_status', 'Occupied')->count())->toBe(2);
});

it('refuses group check-in while one of its rooms is dirty', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->json('data.id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id')->all();
    DB::table('reservations')->where('id', $reservationIds[0])->update(['room_id' => $this->roomIds[0]]);
    DB::table('reservations')->where('id', $reservationIds[1])->update(['room_id' => $this->roomIds[1]]);
    DB::table('rooms')->where('id', $this->roomIds[1])->update(['housekeeping_status' => 'Dirty']);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');

    expect(DB::table('reservations')->where('group_booking_id', $groupId)->where('status', 'Checked In')->count())->toBe(0);
});

it('refuses group check-in while a past guest is still checked into one of its rooms', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->json('data.id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id')->all();
    groupIdsOnFile();
    DB::table('reservations')->where('id', $reservationIds[0])->update(['room_id' => $this->roomIds[0]]);
    DB::table('reservations')->where('id', $reservationIds[1])->update(['room_id' => $this->roomIds[1]]);

    // A guest who was due out on 10 December and is still checked into room 102.
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-OVER', 'first_name' => 'Late', 'created_at' => now(), 'updated_at' => now()]);
    $overstay = DB::table('reservations')->insertGetId([
        'code' => 'RES-OVER', 'property_id' => $this->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Late Leaver',
        'status' => 'Checked In', 'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $this->type->id,
        'room_id' => $this->roomIds[1], 'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-10', 'adults' => 1,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['room_id' => '102']);

    expect(DB::table('reservations')->where('group_booking_id', $groupId)->where('status', 'Checked In')->count())->toBe(0);

    // Assigning another stay starting today to that room is refused too.
    $this->postJson("/api/properties/{$this->hotel->id}/reservations/room-assignments", ['assignments' => [
        ['reservation_id' => $reservationIds[0], 'room_id' => $this->roomIds[1]],
    ]])->assertUnprocessable();

    DB::table('reservations')->where('id', $overstay)->update(['status' => 'Checked Out']);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in")
        ->assertOk()
        ->assertJsonPath('data.checked_in', 2);
});

it('does not show a group through another hotel the user can also open', function () {
    $this->desk->properties()->attach($this->otherHotel);
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das']))
        ->json('data.id');

    $this->getJson("/api/properties/{$this->otherHotel->id}/group-bookings/{$groupId}")
        ->assertNotFound();
});

it('refuses a hotel the user does not belong to', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->otherHotel->id}/group-bookings")
        ->assertForbidden();
});

it('saves a quotation that prices and names the rooms without holding them', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/quotations", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->assertCreated()
        ->json('data.id');

    expect(DB::table('group_bookings')->where('id', $groupId)->value('status'))->toBe('Quoted');
    expect(DB::table('reservations')->where('group_booking_id', $groupId)->where('status', 'Quoted')->count())->toBe(2);

    $this->getJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/quotation")
        ->assertOk()
        ->assertJsonPath('data.status', 'Quoted')
        ->assertJsonPath('data.lines.0.room_type', 'Standard')
        ->assertJsonPath('data.lines.0.rooms', 2)
        ->assertJsonPath('data.totals.total', 10000)
        ->assertJsonPath('data.terms.0', 'Rooms are not held until the group is booked.');

    // The rooms are still free, so a confirmed group can take both of them.
    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Meera Rao', 'Dev Rao']))
        ->assertCreated();
});

it('books a quotation into confirmed reservations once, and only if the rooms are still free', function () {
    Sanctum::actingAs($this->desk);

    $quoteId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/quotations", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->assertCreated()
        ->json('data.id');

    // Another group takes both rooms while the quotation is open, so booking it must fail.
    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Meera Rao', 'Dev Rao']))
        ->assertCreated();

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$quoteId}/book")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rooms']);

    expect(DB::table('group_bookings')->where('id', $quoteId)->value('status'))->toBe('Quoted');
});

it('books a quotation when its rooms are free', function () {
    Sanctum::actingAs($this->desk);

    $quoteId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/quotations", groupPayload($this->type->id, ['Ananya Das']))
        ->assertCreated()
        ->json('data.id');

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$quoteId}/book")
        ->assertOk()
        ->assertJsonPath('data.status', 'Confirmed');

    expect(DB::table('group_bookings')->where('id', $quoteId)->value('status'))->toBe('Confirmed');
    expect(DB::table('reservations')->where('group_booking_id', $quoteId)->where('status', 'Confirmed')->count())->toBe(1);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$quoteId}/book")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);
});

it('renames guests on the rooming list but not rooms that have checked in', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->assertCreated()
        ->json('data.id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id')->all();
    groupIdsOnFile();

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/rooming", [
        'rooms' => [['reservation_id' => $reservationIds[0], 'guest_name' => 'Ananya Sen']],
    ])->assertOk()->assertJsonPath('data.updated', 1);

    expect(DB::table('reservations')->where('id', $reservationIds[0])->value('guest_name'))->toBe('Ananya Sen');

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in", [
        'reservation_ids' => [$reservationIds[1]],
    ])->assertUnprocessable();

    DB::table('reservations')->where('id', $reservationIds[1])->update(['room_id' => $this->roomIds[1]]);
    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in", [
        'reservation_ids' => [$reservationIds[1]],
    ])->assertOk()->assertJsonPath('data.checked_in', 1);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/rooming", [
        'rooms' => [['reservation_id' => $reservationIds[1], 'guest_name' => 'Renamed']],
    ])->assertUnprocessable();
});

it('checks in only the rooms it is asked for', function () {
    Sanctum::actingAs($this->desk);

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))
        ->assertCreated()
        ->json('data.id');

    $reservationIds = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id')->all();
    groupIdsOnFile();
    foreach ($reservationIds as $index => $reservationId) {
        DB::table('reservations')->where('id', $reservationId)->update(['room_id' => $this->roomIds[$index]]);
    }

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}/check-in", [
        'reservation_ids' => [$reservationIds[0]],
    ])->assertOk()->assertJsonPath('data.checked_in', 1);

    expect(DB::table('reservations')->where('id', $reservationIds[0])->value('status'))->toBe('Checked In');
    expect(DB::table('reservations')->where('id', $reservationIds[1])->value('status'))->toBe('Confirmed');
});

it('stores the contact person of a company group as the main guest and the company as the payer', function () {
    Sanctum::actingAs($this->desk);

    $payload = groupPayload($this->type->id, ['Ananya Das']);
    $payload['contact_name'] = 'Priya Sharma';

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", $payload)
        ->assertCreated()
        ->json('data.id');

    expect(DB::table('group_bookings')->where('id', $groupId)->value('main_guest_name'))->toBe('Priya Sharma');
    expect(DB::table('group_bookings')->where('id', $groupId)->value('payer_name'))->toBe('Acme Corp');
});

it('needs a name for every adult in a room and keeps the others as stay occupants', function () {
    Sanctum::actingAs($this->desk);

    $payload = groupPayload($this->type->id, ['Ananya Das']);
    $payload['rooms'][0]['occupants'] = [];

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['rooms.0.occupants']);

    $payload['rooms'][0]['occupants'] = ['Ravi Das'];

    $groupId = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", $payload)
        ->assertCreated()
        ->json('data.id');

    $reservationId = DB::table('reservations')->where('group_booking_id', $groupId)->value('id');

    expect(DB::table('reservations')->where('id', $reservationId)->value('guest_name'))->toBe('Ananya Das');
    expect(DB::table('stay_occupants')->where('reservation_id', $reservationId)->pluck('full_name')->all())->toBe(['Ravi Das']);

    $this->getJson("/api/properties/{$this->hotel->id}/group-bookings/{$groupId}")
        ->assertOk()
        ->assertJsonPath('data.rooming.0.guest', 'Ananya Das')
        ->assertJsonPath('data.rooming.0.others', ['Ravi Das']);
});

it('accepts a quotation that expires before the group arrives, but not one that has already expired', function () {
    Sanctum::actingAs($this->desk);
    $url = "/api/properties/{$this->hotel->id}/group-bookings/quotations";
    $quote = ['arrival' => '2026-12-20', 'departure' => '2026-12-22'] + groupPayload($this->type->id, ['Ananya Das']);

    $id = $this->postJson($url, $quote + ['valid_until' => '2026-12-15'])->assertCreated()->json('data.id');
    $this->getJson("/api/properties/{$this->hotel->id}/group-bookings/{$id}")->assertJsonPath('data.valid_until', '2026-12-15');

    $this->postJson($url, $quote + ['valid_until' => '2026-12-11'])->assertCreated();
    $this->postJson($url, $quote + ['valid_until' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('valid_until');
});

it('refuses a group whose arrival date has passed', function (string $path) {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings{$path}", ['arrival' => '2026-12-10'] + groupPayload($this->type->id, ['Ananya Das']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors('arrival');

    expect(DB::table('group_bookings')->count())->toBe(0);
})->with(['booking' => '', 'quotation' => '/quotations']);

it('refuses to book a quotation once its arrival date has passed', function () {
    Sanctum::actingAs($this->desk);
    $id = $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/quotations", groupPayload($this->type->id, ['Ananya Das']))->assertCreated()->json('data.id');
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings/{$id}/book")->assertUnprocessable()->assertJsonValidationErrors('arrival');

    expect(DB::table('group_bookings')->where('id', $id)->value('status'))->toBe('Quoted');
});

it('links a group to its company account and bills the rooms to it at group check-in', function (bool $approved) {
    $company = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'credit_allowed' => $approved, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);
    $url = "/api/properties/{$this->hotel->id}/group-bookings";

    $groupId = $this->postJson($url, ['company_id' => $company] + groupPayload($this->type->id, ['Ananya Das', 'Ravi Das']))->assertCreated()->json('data.id');
    $ids = DB::table('reservations')->where('group_booking_id', $groupId)->orderBy('id')->pluck('id');

    expect(DB::table('reservations')->whereIn('id', $ids)->where('company_id', $company)->count())->toBe(2);
    $this->getJson("{$url}/{$groupId}")->assertJsonPath('data.payer_linked', true);

    foreach ($ids as $index => $id) {
        DB::table('reservations')->where('id', $id)->update(['room_id' => $this->roomIds[$index]]);
    }
    groupIdsOnFile();
    $this->postJson("{$url}/{$groupId}/check-in")->assertOk()->assertJsonPath('data.checked_in', 2);

    expect(DB::table('folios')->whereIn('reservation_id', $ids)->where('billed_company_id', $company)->count())->toBe($approved ? 2 : 0);
})->with(['approved' => true, 'not approved' => false]);

it('refuses a company account that is turned off', function () {
    $company = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'disabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/group-bookings", ['company_id' => $company] + groupPayload($this->type->id, ['Ananya Das']))
        ->assertJsonValidationErrors('company_id');
});
