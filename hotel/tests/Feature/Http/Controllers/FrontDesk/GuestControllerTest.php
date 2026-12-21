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
});

/**
 * Insert a guest and one stay for them.
 *
 * @param  array<string, mixed>  $guest
 * @param  array<string, mixed>  $stay
 */
function guestWithStay(array $guest, array $stay = []): void
{
    $guestId = DB::table('guests')->insertGetId(array_merge([
        'code' => 'G-'.str()->random(8),
        'first_name' => 'Maria',
        'full_name' => 'Maria Santos',
        'created_at' => now(),
        'updated_at' => now(),
    ], $guest));

    DB::table('reservations')->insert(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => $guest['full_name'] ?? 'Maria Santos',
        'status' => 'Checked Out',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-11-01',
        'check_out_date' => '2026-11-03',
        'adults' => 1,
        'amount_after_tax' => 5000,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $stay));
}

it('groups the stays of one guest by email and keeps different guests with the same name apart', function () {
    guestWithStay(['email' => 'maria@example.com', 'phone' => '0917 111 2222'], ['check_in_date' => '2026-11-01']);
    guestWithStay(['email' => 'MARIA@example.com', 'phone' => null], ['check_in_date' => '2026-12-01', 'check_out_date' => '2026-12-02', 'status' => 'Confirmed']);
    guestWithStay(['email' => 'other@example.com', 'phone' => '0999 000 1111']);
    Sanctum::actingAs($this->desk);

    $response = $this->getJson("/api/properties/{$this->hotel->id}/guests")->assertOk();
    $guests = collect($response->json('data'));

    expect($guests)->toHaveCount(2);

    $maria = $guests->firstWhere('key', 'email:maria@example.com|name:maria santos');
    expect($maria['reservations'])->toHaveCount(2)
        ->and($maria['phone'])->toBe('0917 111 2222');
});

it('tells apart two guests with the same name and different phones', function () {
    guestWithStay(['email' => null, 'phone' => '0917 111 2222']);
    guestWithStay(['email' => null, 'phone' => '0999 000 1111']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('shows the VIP level of a guest and leaves out other hotels', function () {
    $vipId = DB::table('vip_levels')->insertGetId([
        'property_id' => $this->hotel->id,
        'code' => 'GOLD',
        'name' => 'Gold',
        'disabled' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    guestWithStay(['email' => 'maria@example.com', 'vip' => true, 'vip_level_id' => $vipId]);
    guestWithStay(['email' => 'ben@example.com'], ['property_id' => $this->otherHotel->id]);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.vip_level', 'Gold')
        ->assertJsonPath('data.0.vip', true);
});

it('keeps apart two people who share a phone number', function () {
    guestWithStay(['email' => null, 'phone' => '0917 111 2222', 'full_name' => 'Maria Santos']);
    guestWithStay(['email' => null, 'phone' => '09171112222', 'first_name' => 'Jose', 'full_name' => 'Jose Santos']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson("/api/properties/{$this->hotel->id}/guests/lookup?phone=0917-111-2222")
        ->assertOk()
        ->assertJsonCount(2, 'data');
});

it('reuses the guest record for the same phone and name, and makes a new one when the name differs', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $book = fn (string $name, string $phone, string $in, string $out, bool $newGuest = false) => $this->postJson("/api/properties/{$this->hotel->id}/reservations", [...bfBookingFields(),
        'guest_name' => $name, 'phone' => $phone, 'room_type_id' => $this->type->id,
        'check_in_date' => $in, 'check_out_date' => $out, 'adults' => 1, 'new_guest' => $newGuest,
    ])->assertCreated()->json('data.id');

    $first = $book('Maria Santos', '0917 111 2222', '2026-12-12', '2026-12-13');
    $again = $book('maria  santos', '09171112222', '2026-12-14', '2026-12-15');
    $other = $book('Jose Santos', '0917 111 2222', '2026-12-16', '2026-12-17', true);

    $guestOf = fn (int $id) => DB::table('reservations')->where('id', $id)->value('guest_id');

    expect($guestOf($again))->toBe($guestOf($first))
        ->and($guestOf($other))->not->toBe($guestOf($first));
});

it('finds an earlier guest by name, phone or email and summarises their stays here', function () {
    guestWithStay(['email' => 'maria@example.com', 'phone' => '0917 111 2222', 'full_name' => 'Maria Santos'], ['check_in_date' => '2026-11-01', 'status' => 'Checked Out']);
    $mariaId = DB::table('guests')->where('full_name', 'Maria Santos')->value('id');
    DB::table('reservations')->insert([
        'code' => 'RES-MARIA2', 'property_id' => $this->hotel->id, 'guest_id' => $mariaId, 'guest_name' => 'Maria Santos',
        'status' => 'Confirmed', 'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $this->type->id,
        'check_in_date' => '2026-12-20', 'check_out_date' => '2026-12-21', 'adults' => 1,
        'amount_after_tax' => 0, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    guestWithStay(['email' => 'ben@example.com', 'phone' => '0999 000 1111', 'first_name' => 'Ben', 'full_name' => 'Ben Cruz']);
    guestWithStay(['email' => 'maria@example.com', 'full_name' => 'Maria Santos'], ['property_id' => $this->otherHotel->id]);
    Sanctum::actingAs($this->desk);

    $url = "/api/properties/{$this->hotel->id}/guests/search";

    $this->getJson("{$url}?name=maria")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Maria Santos')
        ->assertJsonPath('data.0.stays', 2)
        ->assertJsonPath('data.0.upcoming', 1)
        ->assertJsonPath('data.0.checked_out', 1)
        ->assertJsonPath('data.0.last_stay.arrival', '2026-12-20')
        ->assertJsonPath('data.0.last_stay.status', 'Confirmed');

    $this->getJson("{$url}?phone=09171112222")->assertOk()->assertJsonCount(1, 'data');
    $this->getJson("{$url}?email=BEN@example.com")->assertOk()->assertJsonPath('data.0.name', 'Ben Cruz');
    $this->getJson("{$url}?name=ben&phone=0917")->assertOk()->assertJsonCount(2, 'data');
});

it('needs a name, phone or email to search and returns nothing for an unknown guest', function () {
    guestWithStay(['email' => 'maria@example.com']);
    Sanctum::actingAs($this->desk);

    $url = "/api/properties/{$this->hotel->id}/guests/search";

    $this->getJson($url)->assertUnprocessable();
    $this->getJson("{$url}?name=&phone=&email=")->assertUnprocessable();
    $this->getJson("{$url}?name=nobody-here")->assertOk()->assertJsonCount(0, 'data');
});

it('gives each booking its room number apart from the room type, with none before a room is given', function () {
    $room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_type_id' => $this->type->id, 'room_number' => '101', 'created_at' => now(), 'updated_at' => now()]);
    guestWithStay(['email' => 'maria@example.com'], ['room_id' => $room, 'check_in_date' => '2026-11-01']);
    guestWithStay(['email' => 'maria@example.com'], ['check_in_date' => '2026-12-01', 'check_out_date' => '2026-12-02', 'status' => 'Confirmed']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/guests")
        ->assertOk()
        ->assertJsonPath('data.0.reservations.0.room_number', '101')
        ->assertJsonPath('data.0.reservations.1.room_number', null)
        ->assertJsonPath('data.0.reservations.1.room', 'Standard');
});
