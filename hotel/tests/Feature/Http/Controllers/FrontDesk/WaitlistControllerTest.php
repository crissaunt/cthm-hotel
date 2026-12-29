<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-10']);

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->standard = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'adults_capacity' => 4, 'children_capacity' => 1]);

    foreach (['101', '102'] as $number) {
        DB::table('rooms')->insert([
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
function wlStay(array $attributes = []): int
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
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'nights' => 3,
        'adults' => 1,
        'amount_before_tax' => 0,
        'tax_amount' => 0,
        'amount_after_tax' => 0,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function wlUrl(string $path = ''): string
{
    return '/api/properties/'.test()->hotel->id.'/waitlist'.$path;
}

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function wlRequest(array $overrides = []): array
{
    return array_merge([
        'guest_name' => 'Maria Santos',
        'phone' => '0917 555 0100',
        'room_type_id' => test()->standard->id,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
    ], $overrides);
}

it('adds a stay to the waitlist without taking a room', function () {
    wlStay();
    wlStay();
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl(), wlRequest())->assertCreated();

    $entry = DB::table('reservations')->where('status', 'Waitlist')->first();
    expect($entry)->not->toBeNull()
        ->and($entry->room_id)->toBeNull()
        ->and((float) $entry->amount_after_tax)->toBe(3000.0);

    $this->getJson(wlUrl())->assertOk()
        ->assertJsonPath('data.0.guest_name', 'Maria Santos')
        ->assertJsonPath('data.0.rooms_free_now', 0);

    expect(AuditLog::where('event', 'waitlist.added')->exists())->toBeTrue();
});

it('needs a phone number or an email so the desk can call the guest back', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl(), wlRequest(['phone' => null]))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['phone', 'email']);

    expect(DB::table('reservations')->where('status', 'Waitlist')->exists())->toBeFalse();
});

it('does not count waitlist entries as rooms taken', function () {
    wlStay(['check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13']);
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl(), wlRequest(['adults' => 1]))->assertCreated();
    $this->postJson(wlUrl(), wlRequest(['guest_name' => 'Second Guest', 'adults' => 1]))->assertCreated();

    $this->getJson(wlUrl())->assertOk()
        ->assertJsonPath('data.0.rooms_free_now', 1);
});

it('books a waitlist entry once a room is free, and prices the stay again', function () {
    $entry = DB::table('reservations')->where('id', wlStay(['status' => 'Waitlist']))->first();
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl('/'.$entry->id.'/book'))
        ->assertOk()
        ->assertJsonPath('data.status', 'Confirmed');

    $booked = DB::table('reservations')->where('id', $entry->id)->first();
    expect($booked->status)->toBe('Confirmed');
    expect(DB::table('reservation_night_rates')->where('reservation_id', $entry->id)->count())->toBe(3);
    expect(AuditLog::where('event', 'waitlist.booked')->exists())->toBeTrue();
});

it('refuses to book a waitlist entry while its room type is still full', function () {
    wlStay();
    wlStay();
    $entryId = wlStay(['status' => 'Waitlist']);
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl('/'.$entryId.'/book'))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['room_type_id']);

    expect(DB::table('reservations')->where('id', $entryId)->value('status'))->toBe('Waitlist');
});

it('cancels a waitlist entry but not a confirmed booking', function () {
    $waitlistId = wlStay(['status' => 'Waitlist']);
    $confirmedId = wlStay();
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl('/'.$waitlistId.'/cancel'))->assertOk()->assertJsonPath('data.status', 'Cancelled');
    $this->postJson(wlUrl('/'.$confirmedId.'/cancel'))->assertUnprocessable();

    expect(DB::table('reservations')->where('id', $waitlistId)->value('status'))->toBe('Cancelled');
    expect(DB::table('reservations')->where('id', $confirmedId)->value('status'))->toBe('Confirmed');
    expect(AuditLog::where('event', 'waitlist.cancelled')->exists())->toBeTrue();
});

it('does not show or change another hotel\'s waitlist', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other Hotel', 'short_code' => 'OTH']));
    $otherType = RoomType::forceCreate(['property_id' => $other->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 900]);
    $foreignGuest = DB::table('guests')->insertGetId(['code' => 'G-FOREIGN', 'first_name' => 'Other', 'full_name' => 'Other', 'created_at' => now(), 'updated_at' => now()]);
    $foreignId = DB::table('reservations')->insertGetId([
        'code' => 'RES-FOREIGN', 'property_id' => $other->id, 'guest_id' => $foreignGuest, 'guest_name' => 'Other', 'status' => 'Waitlist',
        'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $otherType->id,
        'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13', 'nights' => 3, 'adults' => 1,
        'amount_before_tax' => 0, 'tax_amount' => 0, 'amount_after_tax' => 0, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $this->getJson(wlUrl())->assertOk()->assertJsonCount(0, 'data');
    $this->postJson(wlUrl('/'.$foreignId.'/cancel'))->assertNotFound();
    expect(DB::table('reservations')->where('id', $foreignId)->value('status'))->toBe('Waitlist');
});

it('is forbidden without front desk access', function () {
    $outsider = Access::userWith([]);
    $outsider->properties()->attach($this->hotel);
    Sanctum::actingAs($outsider);

    $this->getJson(wlUrl())->assertForbidden();
});

it('refuses to book a waitlist entry once its arrival date has passed', function () {
    $late = wlStay(['status' => 'Waitlist', 'check_in_date' => '2026-12-09', 'check_out_date' => '2026-12-12']);
    $today = wlStay(['status' => 'Waitlist']);
    Sanctum::actingAs($this->desk);

    $this->postJson(wlUrl("/{$late}/book"))->assertUnprocessable()->assertJsonValidationErrors('check_in_date');
    $this->postJson(wlUrl("/{$today}/book"))->assertOk();

    expect(DB::table('reservations')->where('id', $late)->value('status'))->toBe('Waitlist');
});
