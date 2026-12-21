<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view', 'folio.post']);
    Finance::taxCodes($this->hotel->id);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
});

/**
 * Insert a confirmed stay of two nights: 5,000 before tax, 600 tax.
 *
 * @param  array<string, mixed>  $attributes
 */
function folioStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'nights' => 2,
        'adults' => 1,
        'amount_before_tax' => 5000,
        'tax_amount' => 600,
        'amount_after_tax' => 5600,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

it('opens a folio for each live booking without a room charge and skips cancelled ones', function () {
    folioStay();
    folioStay(['status' => 'Cancelled']);
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$this->hotel->id}/folios")
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.total', 0)
        ->assertJsonPath('data.0.balance', 0)
        ->assertJsonPath('data.0.number', fn (string $number) => str_starts_with($number, 'FOLIO-'));

    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('posts a food and beverage charge with VAT from its transaction code and updates the balance', function () {
    folioStay();
    Sanctum::actingAs($this->desk);
    $folioId = $this->getJson("/api/properties/{$this->hotel->id}/folios")->json('data.0.id');

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/charges", [
        'charge_type' => 'Food & Beverage',
        'description' => 'Dinner for one',
        'amount' => 1000,
    ])->assertCreated()
        ->assertJsonPath('data.totals.grand_total', 1120)
        ->assertJsonPath('data.totals.balance', 1120);

    expect(DB::table('folio_charges')->where('description', 'Dinner for one')->first())
        ->gst_rate->toEqual(12)
        ->gst_amount->toEqual(120)
        ->total->toEqual(1120);
});

it('records a payment against the folio and refuses a negative or unknown one', function () {
    folioStay();
    Sanctum::actingAs($this->desk);
    $folioId = $this->getJson("/api/properties/{$this->hotel->id}/folios")->json('data.0.id');

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/charges", [
        'charge_type' => 'Misc',
        'description' => 'Stay',
        'amount' => 5000,
    ])->assertCreated()->assertJsonPath('data.totals.grand_total', 5600);

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/payments", [
        'mode' => 'Cash',
        'amount' => 5000,
    ])->assertCreated()
        ->assertJsonPath('data.totals.payments', 5000)
        ->assertJsonPath('data.totals.balance', 600);

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/payments", [
        'mode' => 'Cash',
        'amount' => -5000,
    ])->assertUnprocessable()->assertJsonValidationErrors('amount');

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/payments", [
        'mode' => 'Barter',
        'amount' => 100,
    ])->assertUnprocessable()->assertJsonValidationErrors('mode');
});

it('does not show or change the folio of another hotel', function () {
    folioStay(['property_id' => $this->otherHotel->id, 'room_type_id' => RoomType::forceCreate(['property_id' => $this->otherHotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500])->id]);
    Sanctum::actingAs($this->desk);

    $otherFolioId = DB::table('folios')->insertGetId([
        'code' => 'FOLIO-2026-99999',
        'property_id' => $this->otherHotel->id,
        'status' => 'Open',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->getJson("/api/properties/{$this->hotel->id}/folios/{$otherFolioId}")->assertNotFound();
    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$otherFolioId}/payments", ['mode' => 'Cash', 'amount' => 10])->assertNotFound();
});

it('lists each bill with its room and stay', function () {
    $room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_type_id' => $this->type->id, 'room_number' => '101', 'created_at' => now(), 'updated_at' => now()]);
    folioStay(['room_id' => $room, 'status' => 'Checked In']);
    folioStay();
    Sanctum::actingAs($this->desk);

    $bills = collect($this->getJson("/api/properties/{$this->hotel->id}/folios")->assertOk()->json('data'));

    expect($bills)->toHaveCount(2)
        ->and($bills->firstWhere('stay_status', 'Checked In'))->toMatchArray(['room_number' => '101', 'room_type' => 'Standard', 'arrival' => '2026-12-11', 'departure' => '2026-12-13'])
        ->and($bills->firstWhere('stay_status', 'Confirmed')['room_number'])->toBeNull();
});
