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

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 0]);
    $this->deluxe = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 4000, 'tax_percent' => 0]);

    $this->currentRoom = transferRoom($this->hotel->id, $this->standard->id, '101', 'Occupied');
    $this->freeRoom = transferRoom($this->hotel->id, $this->standard->id, '102', 'Vacant');
});

/**
 * A room of a hotel with the given type and housekeeping state.
 */
function transferRoom(int $propertyId, int $typeId, string $number, string $occupancy, ?string $housekeeping = 'Clean'): int
{
    return DB::table('rooms')->insertGetId([
        'property_id' => $propertyId,
        'room_number' => $number,
        'room_type_id' => $typeId,
        'occupancy_status' => $occupancy,
        'housekeeping_status' => $housekeeping,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * A stay of the given status in the given room, arriving 2026-12-10 and leaving 2026-12-13.
 */
function transferStay(int $propertyId, int $typeId, ?int $roomId, string $status = 'Checked In', string $checkIn = '2026-12-10', string $checkOut = '2026-12-13'): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ananya', 'full_name' => 'Ananya Das', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Ananya Das',
        'status' => $status,
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => $typeId,
        'room_id' => $roomId,
        'check_in_date' => $checkIn,
        'check_out_date' => $checkOut,
        'nights' => 3,
        'adults' => 1,
        'amount_before_tax' => 7500,
        'tax_amount' => 0,
        'amount_after_tax' => 7500,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lists only free rooms of the same type for the guest', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    transferRoom($this->hotel->id, $this->standard->id, '103', 'Vacant', 'Out of Order');
    transferRoom($this->hotel->id, $this->deluxe->id, '201', 'Vacant');
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer-options")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.number', '102');
});

it('moves an in-house guest and frees the old room', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])
        ->assertOk()
        ->assertJsonPath('data.room', '102')
        ->assertJsonPath('data.previous_room', '101');

    expect(DB::table('reservations')->where('id', $stayId)->value('room_id'))->toBe($this->freeRoom);
    expect(DB::table('rooms')->where('id', $this->currentRoom)->first(['occupancy_status', 'housekeeping_status'])->occupancy_status)->toBe('Vacant');
    expect(DB::table('rooms')->where('id', $this->currentRoom)->value('housekeeping_status'))->toBe('Dirty');
    expect(DB::table('rooms')->where('id', $this->freeRoom)->value('occupancy_status'))->toBe('Occupied');
});

it('refuses a room of another type', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    $deluxeRoom = transferRoom($this->hotel->id, $this->deluxe->id, '201', 'Vacant');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $deluxeRoom])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');

    expect(DB::table('reservations')->where('id', $stayId)->value('room_id'))->toBe($this->currentRoom);
});

it('refuses an out of order room', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    $broken = transferRoom($this->hotel->id, $this->standard->id, '103', 'Vacant', 'Out of Order');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $broken])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');
});

it('refuses a room that another stay holds during the rest of this stay', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    transferStay($this->hotel->id, $this->standard->id, $this->freeRoom, 'Confirmed', '2026-12-12', '2026-12-14');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');
});

it('allows a room that was vacated before today', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    transferStay($this->hotel->id, $this->standard->id, $this->freeRoom, 'Checked Out', '2026-12-08', '2026-12-11');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])
        ->assertOk();
});

it('refuses a transfer for a guest who has already left', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, null, 'Checked Out', '2026-12-08', '2026-12-11');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

it('moves a confirmed guest before arrival', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom, 'Confirmed', '2026-12-13', '2026-12-15');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])
        ->assertOk()
        ->assertJsonPath('data.room', '102');

    expect(DB::table('reservations')->where('id', $stayId)->value('room_id'))->toBe($this->freeRoom);
});

it('leaves both rooms as they are when the guest has not arrived, even with someone else still in the old room', function () {
    transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom, 'Confirmed', '2026-12-13', '2026-12-15');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $this->freeRoom])->assertOk();

    expect(DB::table('rooms')->where('id', $this->currentRoom)->first())->occupancy_status->toBe('Occupied')->housekeeping_status->toBe('Clean')
        ->and(DB::table('rooms')->where('id', $this->freeRoom)->first())->occupancy_status->toBe('Vacant')->housekeeping_status->toBe('Clean');
});

it('refuses a room of another hotel', function () {
    $stayId = transferStay($this->hotel->id, $this->standard->id, $this->currentRoom);
    $otherType = RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 0]);
    $foreignRoom = transferRoom($this->otherHotel->id, $otherType->id, '901', 'Vacant');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/room-transfer", ['room_id' => $foreignRoom])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('room_id');
});
