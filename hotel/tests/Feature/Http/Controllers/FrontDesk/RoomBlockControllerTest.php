<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Support\RoomAvailability;
use App\Support\RoomOccupancy;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-10']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'adults_capacity' => 4, 'children_capacity' => 1]);

    $this->rooms = [];

    foreach (['101', '102'] as $number) {
        $this->rooms[] = DB::table('rooms')->insertGetId([
            'property_id' => $this->hotel->id,
            'room_number' => $number,
            'room_type_id' => $this->standard->id,
            'housekeeping_status' => 'Clean',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
});

/**
 * @param  array<string, mixed>  $attributes
 */
function rbStay(array $attributes = []): int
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

function rbUrl(string $path = ''): string
{
    return '/api/properties/'.test()->hotel->id.'/room-blocks'.$path;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function rbRequest(array $overrides = []): array
{
    return array_merge([
        'room_id' => test()->rooms[0],
        'reason' => 'Maintenance',
        'from_date' => '2026-12-14',
        'to_date' => '2026-12-15',
        'note' => 'Air conditioning repair',
    ], $overrides);
}

it('blocks a room, lists the block and records it in the audit log', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(rbUrl(), rbRequest())->assertCreated()
        ->assertJsonPath('data.room', '101')
        ->assertJsonPath('data.status', 'Active');

    $this->getJson(rbUrl())->assertOk()
        ->assertJsonPath('data.0.room', '101')
        ->assertJsonPath('data.0.reason', 'Maintenance')
        ->assertJsonPath('data.0.from', '2026-12-14')
        ->assertJsonPath('data.0.to', '2026-12-15')
        ->assertJsonPath('data.0.note', 'Air conditioning repair');

    expect(AuditLog::where('event', 'room_block.created')->exists())->toBeTrue();
});

it('refuses a block over a live booking and names the booking', function () {
    $code = DB::table('reservations')->where('id', rbStay([
        'room_id' => test()->rooms[0],
        'check_in_date' => '2026-12-14',
        'check_out_date' => '2026-12-16',
        'nights' => 2,
    ]))->value('code');

    Sanctum::actingAs($this->desk);

    $response = $this->postJson(rbUrl(), rbRequest());

    $response->assertUnprocessable()->assertJsonValidationErrors(['room_id']);
    expect(implode(' ', $response->json('errors.room_id')))->toContain($code);
    expect(DB::table('room_blocks')->count())->toBe(0);
});

it('refuses a second active block on the same room over the same nights', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(rbUrl(), rbRequest())->assertCreated();

    $this->postJson(rbUrl(), rbRequest(['from_date' => '2026-12-15', 'to_date' => '2026-12-16']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['room_id']);

    expect(DB::table('room_blocks')->count())->toBe(1);
});

it('needs the last night to be on or after the first', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(rbUrl(), rbRequest(['from_date' => '2026-12-15', 'to_date' => '2026-12-14']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['to_date']);

    expect(DB::table('room_blocks')->count())->toBe(0);
});

it('takes a blocked room out of the free count and out of assignment for the blocked nights', function () {
    Sanctum::actingAs($this->desk);
    $this->postJson(rbUrl(), rbRequest(['room_id' => test()->rooms[0]]))->assertCreated();

    $free = app(RoomAvailability::class)->freeRooms($this->hotel, $this->standard->id, '2026-12-14', '2026-12-16');
    expect($free)->toBe(1);

    expect(RoomOccupancy::isFree($this->rooms[0], '2026-12-14', '2026-12-16', 0, '2026-12-10'))->toBeFalse()
        ->and(RoomOccupancy::isFree($this->rooms[0], '2026-12-16', '2026-12-18', 0, '2026-12-10'))->toBeTrue();
});

it('frees the room again once the block is released', function () {
    Sanctum::actingAs($this->desk);
    $blockId = $this->postJson(rbUrl(), rbRequest())->assertCreated()->json('data.id');

    $this->postJson(rbUrl("/{$blockId}/release"))
        ->assertOk()
        ->assertJsonPath('data.status', 'Released');

    expect(DB::table('room_blocks')->where('id', $blockId)->value('block_status'))->toBe('Released')
        ->and(RoomOccupancy::isFree($this->rooms[0], '2026-12-14', '2026-12-16', 0, '2026-12-10'))->toBeTrue()
        ->and(AuditLog::where('event', 'room_block.released')->exists())->toBeTrue();

    $this->postJson(rbUrl("/{$blockId}/release"))->assertUnprocessable();
});

it('lets the same room be blocked again after a release', function () {
    Sanctum::actingAs($this->desk);
    $blockId = $this->postJson(rbUrl(), rbRequest())->assertCreated()->json('data.id');
    $this->postJson(rbUrl("/{$blockId}/release"))->assertOk();

    $this->postJson(rbUrl(), rbRequest(['from_date' => '2026-12-14', 'to_date' => '2026-12-15']))->assertCreated();
});
