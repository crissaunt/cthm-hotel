<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\VipLevel;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->otherType = RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
});

/**
 * Insert a reservation row directly. There is no Reservation model yet.
 *
 * @param  array<string, mixed>  $attributes
 */
function reservation(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId([
        'code' => 'G-'.str()->random(8),
        'first_name' => 'Guest',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Ananya Das',
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
        'amount_after_tax' => 2835,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

it('lists the reservations of the hotel with their room type', function () {
    reservation();
    reservation(['property_id' => $this->otherHotel->id, 'room_type_id' => $this->otherType->id, 'guest_name' => 'Ben Reyes']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.guest', 'Ananya Das')
        ->assertJsonPath('data.0.room', 'Standard')
        ->assertJsonPath('data.0.total', 2835)
        ->assertJsonPath('data.0.status', 'Confirmed');
});

it('filters reservations by status, check-in range and search text', function () {
    reservation(['code' => 'RES-2026-00001', 'guest_name' => 'Ananya Das', 'check_in_date' => '2026-12-11']);
    reservation(['code' => 'RES-2026-00002', 'guest_name' => 'Maria Santos', 'status' => 'Cancelled', 'check_in_date' => '2026-12-20']);
    Sanctum::actingAs($this->desk);

    $url = "/api/properties/{$this->hotel->id}/reservations";

    $this->getJson("{$url}?status=Cancelled")->assertJsonCount(1, 'data')->assertJsonPath('data.0.ref', 'RES-2026-00002');
    $this->getJson("{$url}?check_in_from=2026-12-15&check_in_to=2026-12-31")->assertJsonCount(1, 'data')->assertJsonPath('data.0.guest', 'Maria Santos');
    $this->getJson("{$url}?search=ananya")->assertJsonCount(1, 'data')->assertJsonPath('data.0.ref', 'RES-2026-00001');
    $this->getJson("{$url}?search=nobody")->assertOk()->assertJsonCount(0, 'data');
});

it('splits in-house guests into arrivals, in house and departures for a day', function () {
    reservation(['guest_name' => 'Arriving Guest', 'status' => 'Confirmed', 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12']);
    reservation(['guest_name' => 'Staying Guest', 'status' => 'Checked In', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-13']);
    reservation(['guest_name' => 'Leaving Guest', 'status' => 'Checked In', 'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/in-house?date=2026-12-11")
        ->assertOk()
        ->assertJsonPath('data.date', '2026-12-11')
        ->assertJsonPath('data.until', null)
        ->assertJsonPath('data.currency', 'PHP')
        ->assertJsonCount(1, 'data.arrivals')
        ->assertJsonPath('data.arrivals.0.guest', 'Arriving Guest')
        ->assertJsonCount(1, 'data.in_house')
        ->assertJsonPath('data.in_house.0.guest', 'Staying Guest')
        ->assertJsonCount(1, 'data.departures')
        ->assertJsonPath('data.departures.0.guest', 'Leaving Guest');
});

it('carries overdue arrivals and overdue departures into the business date', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    reservation(['guest_name' => 'Late Arrival', 'status' => 'Confirmed', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-12']);
    reservation(['guest_name' => 'Overstay Guest', 'status' => 'Checked In', 'check_in_date' => '2026-12-07', 'check_out_date' => '2026-12-10']);
    reservation(['guest_name' => 'Gone Guest', 'status' => 'Checked Out', 'check_in_date' => '2026-12-07', 'check_out_date' => '2026-12-10']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/in-house")
        ->assertOk()
        ->assertJsonPath('data.date', '2026-12-11')
        ->assertJsonCount(1, 'data.arrivals')
        ->assertJsonPath('data.arrivals.0.guest', 'Late Arrival')
        ->assertJsonCount(1, 'data.departures')
        ->assertJsonPath('data.departures.0.guest', 'Overstay Guest');

    // A future day does not repeat what is overdue today.
    $this->getJson("/api/properties/{$this->hotel->id}/in-house?date=2026-12-12")
        ->assertJsonCount(0, 'data.arrivals')
        ->assertJsonCount(0, 'data.departures');
});

it('gives the room number and room type apart, with no room number before a room is assigned', function () {
    $room = DB::table('rooms')->insertGetId([
        'property_id' => $this->hotel->id,
        'room_type_id' => $this->type->id,
        'room_number' => '201',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    reservation(['guest_name' => 'No Room Yet', 'check_in_date' => '2026-12-11']);
    reservation(['guest_name' => 'Has Room', 'room_id' => $room, 'check_in_date' => '2026-12-11']);
    Sanctum::actingAs($this->desk);

    $arrivals = collect($this->getJson("/api/properties/{$this->hotel->id}/in-house?date=2026-12-11")
        ->assertOk()
        ->json('data.arrivals'))->keyBy('guest');

    expect($arrivals['No Room Yet'])->toMatchArray(['room_number' => null, 'room_type' => 'Standard', 'room' => 'Standard'])
        ->and($arrivals['Has Room'])->toMatchArray(['room_number' => '201', 'room_type' => 'Standard', 'room' => '201']);
});

it('answers 404, not a server error, when the property in the address is not a number', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson('/api/properties/null/in-house')->assertNotFound();
    $this->getJson('/api/properties/abc/night-audit/checks')->assertNotFound();
    $this->getJson('/api/properties/null')->assertNotFound();
});

it('returns empty lists when the hotel has no reservations', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/in-house?date=2026-12-11")
        ->assertOk()
        ->assertJsonCount(0, 'data.arrivals')
        ->assertJsonCount(0, 'data.in_house')
        ->assertJsonCount(0, 'data.departures');

    $this->getJson("/api/properties/{$this->hotel->id}/reservations")
        ->assertOk()
        ->assertJsonCount(0, 'data');
});

it('refuses the reservation endpoints without front_desk.view', function () {
    $housekeeper = Access::userWith(['properties.view']);
    $housekeeper->properties()->attach($this->hotel);
    Sanctum::actingAs($housekeeper);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations")->assertForbidden();
    $this->getJson("/api/properties/{$this->hotel->id}/in-house")->assertForbidden();
});

it('refuses a hotel the user is not assigned to', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->otherHotel->id}/reservations")->assertForbidden();
});

it('creates a booking with the price calculated from the room type', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['tax_percent' => 12]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'email' => 'Maria@Example.com',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'amount_after_tax' => 1,
    ])
        ->assertCreated()
        ->assertJsonPath('data.guest', 'Maria Santos')
        ->assertJsonPath('data.room', 'Standard')
        ->assertJsonPath('data.status', 'Confirmed')
        ->assertJsonPath('data.total', 5600)
        ->assertJsonPath('data.arrival', '2026-12-11')
        ->assertJsonPath('data.departure', '2026-12-13');

    $reservation = DB::table('reservations')->where('guest_name', 'Maria Santos')->first();

    expect($reservation->code)->toMatch('/^RES-\d{4}-\d{5}$/')
        ->and($reservation->nights)->toBe(2)
        ->and((float) $reservation->amount_before_tax)->toBe(5000.0)
        ->and((float) $reservation->tax_amount)->toBe(600.0)
        ->and((float) $reservation->advance_paid)->toBe(0.0);

    expect(DB::table('guests')->where('id', $reservation->guest_id)->first())
        ->code->toMatch('/^G-\d{5}$/')
        ->email->toBe('maria@example.com');

    $this->assertDatabaseHas('audit_logs', ['event' => 'reservation.created', 'property_id' => $this->hotel->id]);
});

it('refuses a booking when every room of the type is taken on those dates', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    reservation(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Late Booker',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors('room_type_id');

    $this->assertDatabaseMissing('reservations', ['guest_name' => 'Late Booker']);
});

it('ignores cancelled stays and out-of-order rooms when counting availability', function () {
    DB::table('rooms')->insert([
        ['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'housekeeping_status' => 'Out of Order', 'created_at' => now(), 'updated_at' => now()],
        ['property_id' => $this->hotel->id, 'room_number' => '102', 'room_type_id' => $this->type->id, 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()],
    ]);
    reservation(['status' => 'Cancelled', 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Ben Reyes',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ])->assertCreated();
});

it('refuses a check-out date that is not after check-in', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Ben Reyes',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-12',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors('check_out_date');
});

it('refuses a room type that belongs to another hotel', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Ben Reyes',
        'room_type_id' => $this->otherType->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ])->assertUnprocessable()->assertJsonValidationErrors('room_type_id');
});

it('lists only the room types of the hotel', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/room-types")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $this->type->id)
        ->assertJsonPath('data.0.base_price', 2500);
});

it('saves the booking details and the VIP level of the guest', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['tax_percent' => 0]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $vip = VipLevel::forceCreate(['property_id' => $this->hotel->id, 'code' => 'GOLD', 'name' => 'Gold', 'disabled' => false]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 2,
        'children' => 1,
        'vip_level_id' => $vip->id,
        'booked_via' => 'Phone',
        'market_segment' => 'Corporate',
        'purpose' => 'Business',
        'special_requests' => 'High floor',
        'valet_parking' => true,
        'early_checkin' => true,
        'late_checkout' => false,
    ])->assertCreated();

    $reservation = DB::table('reservations')->where('guest_name', 'Maria Santos')->first();
    $guest = DB::table('guests')->where('id', $reservation->guest_id)->first();

    expect($reservation)
        ->children->toBe(1)
        ->channel->toBe('Phone')
        ->market_segment->toBe('Corporate')
        ->purpose->toBe('Business')
        ->special_requests->toBe('High floor')
        ->valet_parking->toBeTruthy()
        ->early_checkin->toBeTruthy()
        ->late_checkout->toBeFalsy();

    expect($guest)
        ->vip->toBeTruthy()
        ->vip_level_id->toBe($vip->id);
});

it('refuses a VIP level that belongs to another hotel or is disabled', function () {
    $otherVip = VipLevel::forceCreate(['property_id' => $this->otherHotel->id, 'code' => 'GOLD', 'name' => 'Gold', 'disabled' => false]);
    $disabledVip = VipLevel::forceCreate(['property_id' => $this->hotel->id, 'code' => 'OLD', 'name' => 'Old', 'disabled' => true]);
    Sanctum::actingAs($this->desk);

    foreach ([$otherVip->id, $disabledVip->id] as $vipLevelId) {
        $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
            'guest_name' => 'Maria Santos',
            'room_type_id' => $this->type->id,
            'check_in_date' => '2026-12-11',
            'check_out_date' => '2026-12-12',
            'adults' => 1,
            'vip_level_id' => $vipLevelId,
        ])->assertUnprocessable()->assertJsonValidationErrors('vip_level_id');
    }
});

it('refuses an unknown market segment, purpose or booked-via channel', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
        'market_segment' => 'Bogus',
        'purpose' => 'Holiday',
        'booked_via' => 'Carrier pigeon',
    ])->assertUnprocessable()->assertJsonValidationErrors(['market_segment', 'purpose', 'booked_via']);
});

it('refuses more adults or children than the room type holds', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['adults_capacity' => 2, 'children_capacity' => 1]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 3,
    ])->assertUnprocessable()->assertJsonValidationErrors('adults');

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 2,
        'children' => 2,
    ])->assertUnprocessable()->assertJsonValidationErrors('children');

    $this->assertDatabaseMissing('reservations', ['guest_name' => 'Maria Santos']);
});

it('lists the adult and child capacity of each room type', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['adults_capacity' => 3, 'children_capacity' => 2]);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/room-types")
        ->assertOk()
        ->assertJsonPath('data.0.adults_capacity', 3)
        ->assertJsonPath('data.0.children_capacity', 2);
});

it('lists only the active companies and travel agents', function () {
    DB::table('corporate_accounts')->insert([
        ['company_name' => 'Acme Corp', 'disabled' => false, 'created_at' => now(), 'updated_at' => now()],
        ['company_name' => 'Old Co', 'disabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    DB::table('travel_agents')->insert([
        ['agent_name' => 'Sunrise Tours', 'disabled' => false, 'created_at' => now(), 'updated_at' => now()],
        ['agent_name' => 'Closed Desk', 'disabled' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/booking-options")
        ->assertOk()
        ->assertJsonCount(1, 'data.companies')
        ->assertJsonPath('data.companies.0.name', 'Acme Corp')
        ->assertJsonCount(1, 'data.travel_agents')
        ->assertJsonPath('data.travel_agents.0.name', 'Sunrise Tours');
});

it('saves the company and travel agent of a booking and refuses disabled ones', function () {
    DB::table('room_types')->where('id', $this->type->id)->update(['adults_capacity' => 4]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $companyId = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Corp', 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    $agentId = DB::table('travel_agents')->insertGetId(['agent_name' => 'Sunrise Tours', 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    $disabledAgentId = DB::table('travel_agents')->insertGetId(['agent_name' => 'Closed Desk', 'disabled' => true, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $booking = [...bfBookingFields(),
        'guest_name' => 'Maria Santos',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 1,
    ];

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", $booking + ['company_id' => $companyId, 'travel_agent_id' => $agentId])
        ->assertCreated();

    expect(DB::table('reservations')->where('guest_name', 'Maria Santos')->first())
        ->company_id->toBe($companyId)
        ->travel_agent_id->toBe($agentId);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", $booking + ['travel_agent_id' => $disabledAgentId])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('travel_agent_id');
});

it('assigns rooms to confirmed reservations of the same type', function () {
    $roomId = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $reservationId = reservation();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/room-assignments", [
        'assignments' => [['reservation_id' => $reservationId, 'room_id' => $roomId]],
    ])->assertOk()->assertJsonPath('data.assigned', 1);

    expect(DB::table('reservations')->where('id', $reservationId)->first())
        ->room_id->toBe($roomId)
        ->room_assigned_by_id->toBe($this->desk->id);
});

it('saves none of the room assignments when one of them is refused', function () {
    $roomId = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $otherTypeRoomId = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '201', 'room_type_id' => RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'DLX', 'room_type_name' => 'Deluxe', 'base_price' => 3500])->id, 'created_at' => now(), 'updated_at' => now()]);
    $first = reservation();
    $second = reservation(['guest_name' => 'Ben Reyes']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/room-assignments", [
        'assignments' => [
            ['reservation_id' => $first, 'room_id' => $roomId],
            ['reservation_id' => $second, 'room_id' => $otherTypeRoomId],
        ],
    ])->assertUnprocessable()->assertJsonValidationErrors('assignments.1.room_id');

    expect(DB::table('reservations')->where('id', $first)->value('room_id'))->toBeNull();
});

it('refuses a room already taken on the same nights', function () {
    $roomId = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    reservation(['room_id' => $roomId, 'status' => 'Checked In']);
    $arrival = reservation(['guest_name' => 'Ben Reyes']);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/room-assignments", [
        'assignments' => [['reservation_id' => $arrival, 'room_id' => $roomId]],
    ])->assertUnprocessable()->assertJsonValidationErrors('assignments.0.room_id');
});

it('saves the planned arrival and departure times of a reservation', function () {
    $reservationId = reservation();
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$reservationId}/times", [
        'planned_check_in_time' => '15:30',
        'planned_check_out_time' => '11:00',
    ])->assertOk()->assertJsonPath('data.planned_check_in', '15:30');

    expect(DB::table('reservations')->where('id', $reservationId)->first())
        ->planned_check_in_time->toStartWith('15:30')
        ->planned_check_out_time->toStartWith('11:00');
});

it('does not save times for a reservation of another hotel', function () {
    $otherReservationId = reservation(['property_id' => $this->otherHotel->id, 'room_type_id' => $this->otherType->id]);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$otherReservationId}/times", [
        'planned_check_in_time' => '15:30',
    ])->assertNotFound();
});

/**
 * The booking form fields for a deposit paid now. Spreads bfBookingFields() and overrides the payment fields.
 *
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function depositBookingPayload(array $overrides = []): array
{
    return [...bfBookingFields(),
        'guest_name' => 'Deposit Guest',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'payment_arrangement' => 'Deposit paid',
        'advance_amount' => 1000,
        'payment_mode' => 'Cash',
        'payment_reference' => 'OR-1001',
        ...$overrides,
    ];
}

it('posts a deposit paid at booking as one advance payment on the folio', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '201', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload())
        ->assertCreated();

    $reservation = DB::table('reservations')->where('guest_name', 'Deposit Guest')->first();
    $payments = DB::table('folio_payments')
        ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
        ->where('folios.reservation_id', $reservation->id)
        ->get(['folio_payments.payment_kind', 'folio_payments.mode', 'folio_payments.amount', 'folio_payments.reference']);

    expect($payments)->toHaveCount(1)
        ->and($payments[0]->payment_kind)->toBe('Advance')
        ->and($payments[0]->mode)->toBe('Cash')
        ->and((float) $payments[0]->amount)->toBe(1000.0)
        ->and($payments[0]->reference)->toBe('OR-1001')
        ->and((float) $reservation->advance_paid)->toBe(1000.0)
        ->and($reservation->payment_arrangement)->toBe('Deposit paid');
});

it('refuses a deposit without a payment mode and saves no booking', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '202', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload(['payment_mode' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['payment_mode']);

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(0)
        ->and(DB::table('folio_payments')->count())->toBe(0);
});

it('refuses a deposit below 20 percent or above 30 percent of the booking total', function (int $amount) {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '204', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    // The stay is two nights at 2,500 before tax, so the booking total is 5,000 and the range is 1,000 to 1,500.
    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload(['advance_amount' => $amount]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['advance_amount']);

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(0);
})->with([999, 1501]);

it('accepts a deposit at exactly 20 percent or 30 percent of the booking total', function (int $amount) {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '205', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload(['advance_amount' => $amount]))
        ->assertCreated();
})->with([1000, 1500]);

it('refuses an amount taken when the payment arrangement is not a deposit paid', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '203', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload(['payment_arrangement' => 'Pay at hotel']))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['advance_amount']);

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(0);
});

it('refuses a deposit larger than the booking total', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '204', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload(['advance_amount' => 999999]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['advance_amount']);

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(0);
});

it('posts the deposit once when the same booking is submitted twice', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '205', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);
    $payload = depositBookingPayload(['idempotency_key' => 'desk-tab-42']);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", $payload)->assertCreated();
    $this->postJson("/api/properties/{$this->hotel->id}/reservations", $payload)->assertOk();

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(1)
        ->and(DB::table('folio_payments')->where('payment_kind', 'Advance')->count())->toBe(1);
});

it('refuses a booking until the guest history and special requests have been reviewed', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '206', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload([
        'guest_history_reviewed' => false,
        'special_requests_reviewed' => false,
    ]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['guest_history_reviewed', 'special_requests_reviewed']);

    expect(DB::table('reservations')->where('guest_name', 'Deposit Guest')->count())->toBe(0);
});

it('does not guarantee special requests unless the desk says so', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '207', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", depositBookingPayload([
        'special_requests' => 'High floor',
    ]))->assertCreated();

    expect((bool) DB::table('reservations')->where('guest_name', 'Deposit Guest')->value('special_requests_guaranteed'))->toBeFalse();
});

it('saves the customer profile and the stay details on the booking', function () {
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '201', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $response = $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Ramon Cruz',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'title' => 'Mr',
        'address_line' => '12 Rizal Avenue',
        'city' => 'Cebu City',
        'other_contacts' => "WhatsApp 0917 555 0199\nassistant@example.com",
        'customer_type' => 'Government Agency',
        'company_id' => null,
        'arrival_time' => '15:30',
        'departure_time' => '10:00',
        'special_needs' => 'Wheelchair access, ground floor',
        'other_services' => 'Airport transfer, spa booking',
        'payment_mode' => 'Card',
    ])->assertCreated();

    $reservation = DB::table('reservations')->where('id', $response->json('data.id'))->first();
    $guest = DB::table('guests')->where('id', $reservation->guest_id)->first();

    expect($guest)
        ->title->toBe('Mr')
        ->address_line->toBe('12 Rizal Avenue')
        ->city->toBe('Cebu City')
        ->other_contacts->toBe("WhatsApp 0917 555 0199\nassistant@example.com")
        ->customer_type->toBe('Government Agency');

    expect($reservation)
        ->arrival_time->toStartWith('15:30')
        ->departure_time->toStartWith('10:00')
        ->special_needs->toBe('Wheelchair access, ground floor')
        ->other_services->toBe('Airport transfer, spa booking')
        ->payment_mode->toBe('Card');
});

it('refuses an unknown title or customer type on a booking', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => 'Ramon Cruz',
        'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'title' => 'Sir',
        'customer_type' => 'Pirate',
    ])->assertUnprocessable()->assertJsonValidationErrors(['title', 'customer_type']);
});
