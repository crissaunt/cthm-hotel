<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

/*
 * Phase 2 acceptance: the deposit taken with a new booking goes through the folio ledger.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '201', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->url = "/api/properties/{$this->hotel->id}/reservations";
});

function advanceBooking(array $overrides = []): array
{
    return [...bfBookingFields(),
        'guest_name' => 'Advance Guest',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-13',
        'adults' => 2,
        'payment_arrangement' => 'Deposit paid',
        'advance_amount' => '1000.50',
        'payment_mode' => 'Cash',
        ...$overrides,
    ];
}

it('posts the booking deposit through the ledger, with who took it, and counts it as advance paid', function () {
    Sanctum::actingAs($this->desk);

    $id = $this->postJson($this->url, advanceBooking(['idempotency_key' => 'bk-1']))->assertCreated()->json('data.id');
    $this->postJson($this->url, advanceBooking(['idempotency_key' => 'bk-1']))->assertOk();

    $payment = DB::table('folio_payments')->sole();
    $folio = DB::table('folios')->where('reservation_id', $id)->first();

    expect($payment)->payment_kind->toBe('Advance')->idempotency_key->toBe("advance:{$id}")->recorded_by_id->toBe($this->desk->id)
        ->and((float) $payment->amount)->toBe(1000.5)
        ->and((float) $folio->payments_total)->toBe(1000.5)
        ->and((float) DB::table('reservations')->where('id', $id)->value('advance_paid'))->toBe(1000.5);
});

it('needs a reference for a card or e-wallet deposit, and saves no booking without one', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson($this->url, advanceBooking(['payment_mode' => 'GCash']))->assertUnprocessable()->assertJsonValidationErrors('payment_reference');
    $this->postJson($this->url, advanceBooking(['payment_mode' => 'Card', 'payment_reference' => 'AUTH-55']))->assertCreated();

    expect(DB::table('reservations')->count())->toBe(1)
        ->and(DB::table('folio_payments')->value('reference'))->toBe('AUTH-55');
});

it('refuses a deposit with more than two decimals', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson($this->url, advanceBooking(['advance_amount' => '100.005']))->assertUnprocessable()->assertJsonValidationErrors('advance_amount');

    expect(DB::table('reservations')->count())->toBe(0);
});
