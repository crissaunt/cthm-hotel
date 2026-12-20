<?php

use App\Models\Property;
use App\Models\RoomType;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00', 'Asia/Manila'));

    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-16', 'timezone' => 'Asia/Manila']);

    $this->housekeeper = Access::userWith(['housekeeping.view']);
    $this->housekeeper->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
});

/**
 * A room with a guest queued for it since 7:00.
 */
function qrQueuedRoom(string $number, string $housekeepingStatus, string $guest): int
{
    $roomId = DB::table('rooms')->insertGetId([
        'property_id' => test()->hotel->id,
        'room_number' => $number,
        'room_type_id' => test()->type->id,
        'housekeeping_status' => $housekeepingStatus,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => $guest, 'full_name' => $guest, 'created_at' => now(), 'updated_at' => now()]);

    DB::table('reservations')->insert([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => $guest,
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'room_id' => $roomId,
        'check_in_date' => '2026-12-16',
        'check_out_date' => '2026-12-17',
        'nights' => 1,
        'adults' => 1,
        'amount_before_tax' => 2500,
        'tax_amount' => 0,
        'amount_after_tax' => 2500,
        'advance_paid' => 0,
        'queued_at' => CarbonImmutable::parse('2026-12-16 07:00', 'Asia/Manila')->setTimezone(config('app.timezone')),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return $roomId;
}

it('lists the rooms queued guests are waiting for, with a rush for vacant dirty rooms', function () {
    Sanctum::actingAs($this->housekeeper);

    qrQueuedRoom('105', 'Dirty', 'Maria Santos');
    qrQueuedRoom('302', 'Clean', 'Pedro Reyes');

    $this->getJson("/api/properties/{$this->hotel->id}/housekeeping/queue-rooms")
        ->assertOk()
        ->assertJsonCount(2, 'data.rooms')
        ->assertJsonPath('data.rooms.0.room', '105')
        ->assertJsonPath('data.rooms.0.room_code', 'VD')
        ->assertJsonPath('data.rooms.0.priority', 'Rush')
        ->assertJsonPath('data.rooms.0.waited_minutes', 60)
        ->assertJsonPath('data.rooms.1.room', '302')
        ->assertJsonPath('data.rooms.1.priority', 'Ready')
        ->assertJsonPath('data.without_room', 0);
});

it('needs housekeeping.view', function () {
    $desk = Access::userWith(['front_desk.view']);
    $desk->properties()->attach($this->hotel);
    Sanctum::actingAs($desk);

    $this->getJson("/api/properties/{$this->hotel->id}/housekeeping/queue-rooms")->assertForbidden();
});
