<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\RoomAvailability;
use Illuminate\Support\Facades\DB;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000]);
    $this->rooms = [];

    foreach (['101', '102'] as $number) {
        $this->rooms[] = DB::table('rooms')->insertGetId([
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
 * A reservation of the test type. Defaults to a confirmed two-night stay from 2026-12-10.
 *
 * @param  array<string, mixed>  $attributes
 */
function raStay(array $attributes = []): int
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
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-12',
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

it('counts the busiest night, so back-to-back stays do not block the room between them', function () {
    // Two rooms. One guest leaves on the 11th as another arrives. Each night has at most one guest.
    raStay(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11', 'nights' => 1]);
    raStay(['check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2]);

    expect(app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-10', '2026-12-13'))->toBe(1);
});

it('counts the rooms of the type not out of order', function () {
    DB::table('rooms')->where('id', $this->rooms[1])->update(['housekeeping_status' => 'Out of Order']);

    expect(app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-10', '2026-12-13'))->toBe(1);
});

it('ignores cancelled, no-show, checked out, waitlist, inquiry and quoted rows', function () {
    foreach (['Cancelled', 'No Show', 'Checked Out', 'Waitlist', 'Inquiry', 'Quoted'] as $status) {
        raStay(['status' => $status, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13', 'nights' => 3]);
    }

    expect(app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-10', '2026-12-13'))->toBe(2);
});

it('counts a confirmed or in-house stay against the room', function () {
    raStay(['status' => 'Checked In', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13', 'nights' => 3]);
    raStay(['status' => 'Confirmed', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13', 'nights' => 3]);

    expect(app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-10', '2026-12-13'))->toBe(0);
});

it('does not count another hotel\'s stays', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    raStay(['property_id' => $other->id, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13', 'nights' => 3]);

    expect(app(RoomAvailability::class)->freeRooms($this->hotel, $this->type->id, '2026-12-10', '2026-12-13'))->toBe(2);
});
