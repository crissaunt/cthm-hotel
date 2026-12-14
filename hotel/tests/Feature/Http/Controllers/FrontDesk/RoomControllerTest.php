<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->roomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_number' => '101',
        'room_type_id' => $this->type->id,
        'housekeeping_status' => 'Dirty',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
});

it('sets the housekeeping status of a room and records the change', function () {
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$this->roomId}/housekeeping", [
        'housekeeping_status' => 'Clean',
    ])->assertOk()->assertJsonPath('data.housekeeping_status', 'Clean');

    expect(DB::table('rooms')->where('id', $this->roomId)->value('housekeeping_status'))->toBe('Clean');
    $this->assertDatabaseHas('audit_logs', ['event' => 'room.housekeeping_changed', 'property_id' => $this->hotel->id]);
});

it('takes a room out of service and puts it back', function () {
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$this->roomId}/housekeeping", [
        'housekeeping_status' => 'Out of Order',
    ])->assertOk();

    expect(DB::table('rooms')->where('id', $this->roomId)->value('housekeeping_status'))->toBe('Out of Order');

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$this->roomId}/housekeeping", [
        'housekeeping_status' => 'Dirty',
    ])->assertOk();

    expect(DB::table('rooms')->where('id', $this->roomId)->value('housekeeping_status'))->toBe('Dirty');
});

it('refuses to take out of service a room with a guest in it', function () {
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-00001', 'first_name' => 'Guest', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('reservations')->insert([
        'code' => 'RES-2026-00001',
        'property_id' => $this->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Guest',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => $this->type->id,
        'room_id' => $this->roomId,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'adults' => 1,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$this->roomId}/housekeeping", [
        'housekeeping_status' => 'Out of Order',
    ])->assertUnprocessable()->assertJsonValidationErrors('housekeeping_status');

    expect(DB::table('rooms')->where('id', $this->roomId)->value('housekeeping_status'))->toBe('Dirty');
});

it('refuses a room of another hotel and an unknown status', function () {
    $otherRoomId = DB::table('rooms')->insertGetId([
        'property_id' => $this->otherHotel->id,
        'room_number' => '101',
        'room_type_id' => RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500])->id,
        'housekeeping_status' => 'Dirty',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$otherRoomId}/housekeeping", [
        'housekeeping_status' => 'Clean',
    ])->assertNotFound();

    $this->patchJson("/api/properties/{$this->hotel->id}/rooms/{$this->roomId}/housekeeping", [
        'housekeeping_status' => 'Burnt',
    ])->assertUnprocessable()->assertJsonValidationErrors('housekeeping_status');
});
