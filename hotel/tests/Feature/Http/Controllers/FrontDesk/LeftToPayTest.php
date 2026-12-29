<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/** Room nights reach the bill only at End of Day, so what a guest still owes comes from the price of the whole stay. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
    $this->room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_type_id' => $this->type->id, 'room_number' => '301', 'occupancy_status' => 'Vacant', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $this->guest = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Loren', 'full_name' => 'Loren', 'created_at' => now(), 'updated_at' => now()]);
    $this->stay = ltpStay('RES-1');
    app(Folios::class)->openMissing($this->hotel, [$this->stay]);
    $this->folio = DB::table('folios')->where('reservation_id', $this->stay)->value('id');
    $this->url = "/api/properties/{$this->hotel->id}";

    $user = Access::userWith(['front_desk.view', 'folio.post']);
    $user->properties()->attach($this->hotel);
    Sanctum::actingAs($user);
});

/** Two nights at 2,500 plus tax: 5,600 in all. */
function ltpStay(string $code, array $with = []): int
{
    return DB::table('reservations')->insertGetId($with + [
        'code' => $code, 'property_id' => test()->hotel->id, 'guest_id' => test()->guest, 'guest_name' => 'Loren', 'status' => 'Confirmed',
        'room_type_id' => test()->type->id, 'room_id' => test()->room, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
}

function ltpPay(float $amount, array $with = [])
{
    return test()->postJson(test()->url.'/folios/'.test()->folio.'/payments', $with + ['mode' => 'Cash', 'payment_kind' => 'Payment', 'amount' => $amount]);
}

it('lists what is left of the whole stay after a part payment', function () {
    ltpPay(1000)->assertCreated();

    $row = collect($this->getJson("{$this->url}/in-house")->assertOk()->assertJsonPath('data.business_date', '2026-12-11')->json('data.arrivals'))->firstWhere('id', $this->stay);

    expect((float) $row['balance'])->toBe(-1000.0)
        ->and((float) $row['to_pay'])->toBe(4600.0);
});

it('takes payments up to the price of the whole stay and refuses more', function () {
    ltpPay(5600.01)->assertJsonValidationErrors(['amount' => 'The guest has ₱5,600.00 left to pay for the stay.']);
    ltpPay(5000)->assertCreated();
    ltpPay(601)->assertJsonValidationErrors(['amount' => 'The guest has ₱600.00 left to pay for the stay.']);
    ltpPay(600)->assertCreated();

    $this->getJson("{$this->url}/folios/{$this->folio}")->assertOk()->assertJsonPath('data.left_to_pay', 0);
    expect(DB::table('folio_payments')->count())->toBe(2);
});

it('takes more when the desk says it is on purpose', function () {
    ltpPay(6000, ['allow_overpayment' => true])->assertCreated();

    $this->getJson("{$this->url}/folios/{$this->folio}")->assertOk()->assertJsonPath('data.left_to_pay', -400);
});

it('answers a repeated payment even when nothing is left to pay', function () {
    ltpPay(5600, ['idempotency_key' => 'once'])->assertCreated();
    ltpPay(5600, ['idempotency_key' => 'once'])->assertSuccessful();

    expect(DB::table('folio_payments')->count())->toBe(1);
});

it('says when check-in is not open yet or the room still has a guest', function () {
    $this->getJson("{$this->url}/reservations/{$this->stay}")->assertOk()
        ->assertJsonPath('data.stay.arrives_later', false)
        ->assertJsonPath('data.room.occupied', false);

    ltpStay('RES-2', ['status' => 'Checked In', 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-11', 'nights' => 1]);
    DB::table('reservations')->where('id', $this->stay)->update(['check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-14']);

    $this->getJson("{$this->url}/reservations/{$this->stay}")->assertOk()
        ->assertJsonPath('data.stay.arrives_later', true)
        ->assertJsonPath('data.room.occupied', true);
});
