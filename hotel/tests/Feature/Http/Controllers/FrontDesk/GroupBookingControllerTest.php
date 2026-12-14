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
 * A two-night group of the given rooms, each with its own guest name.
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
            fn (string $name): array => ['room_type_id' => $typeId, 'guest_name' => $name, 'adults' => 2, 'children' => 0],
            $rooms,
        ),
    ];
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
