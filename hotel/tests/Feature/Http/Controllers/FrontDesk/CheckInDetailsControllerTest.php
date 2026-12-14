<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11', 'security_deposit_amount' => 5000]);

    $this->desk = Access::userWith(['front_desk.view', 'deposits.collect']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 0]);
});

/**
 * A confirmed stay for one adult, arriving today, with a guest record.
 */
function checkInStay(int $propertyId, int $typeId, string $status = 'Confirmed'): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ananya', 'full_name' => 'Ananya Das', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8),
        'property_id' => $propertyId,
        'guest_id' => $guestId,
        'guest_name' => 'Ananya Das',
        'status' => $status,
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => $typeId,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'nights' => 1,
        'adults' => 1,
        'children' => 0,
        'amount_before_tax' => 2500,
        'tax_amount' => 0,
        'amount_after_tax' => 2500,
        'advance_paid' => 0,
        'room_charges_allowed' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('saves the main guest identity and shows it on the stay', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/identity", [
        'phone' => '+91 98100 11006',
        'email' => 'Ananya@Example.com',
        'nationality' => 'Indian',
        'id_type' => 'Passport',
        'id_number' => 'P1234567',
    ])->assertOk()->assertJsonPath('data.id_on_file', true);

    $guestId = DB::table('reservations')->where('id', $stayId)->value('guest_id');
    expect(DB::table('guests')->where('id', $guestId)->first(['email', 'id_type', 'id_number']))
        ->email->toBe('ananya@example.com')
        ->id_type->toBe('Passport');

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}")
        ->assertJsonPath('data.identity.id_number', 'P1234567')
        ->assertJsonPath('data.id_on_file', true);
});

it('refuses an identity type that is not on the list', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/identity", ['id_type' => 'Library card'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('id_type');
});

it('replaces the other guests staying in the room', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->putJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/occupants", [
        'occupants' => [['full_name' => 'Ravi Das', 'age' => 30, 'gender' => 'Male', 'nationality' => 'Indian', 'id_type' => 'National ID', 'id_number' => 'N1']],
    ])->assertOk()->assertJsonPath('data.count', 1);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}")
        ->assertJsonCount(1, 'data.occupants')
        ->assertJsonPath('data.occupants.0.full_name', 'Ravi Das');

    $this->putJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/occupants", ['occupants' => []])
        ->assertOk();

    expect(DB::table('stay_occupants')->where('reservation_id', $stayId)->count())->toBe(0);
});

it('turns room charges off and on', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id);
    Sanctum::actingAs($this->desk);

    $this->patchJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/charges-allowed", ['allowed' => false])
        ->assertOk()
        ->assertJsonPath('data.allowed', false);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}")
        ->assertJsonPath('data.room_charges_allowed', false)
        ->assertJsonPath('data.required_deposit', 5000);
});

it('takes the security deposit into the deposit ledger, apart from the folio', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id, 'Checked In');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/security-deposit", ['mode' => 'Card', 'amount' => 5000, 'reference' => 'AUTH-4411'])
        ->assertCreated();

    expect(DB::table('folio_payments')->count())->toBe(0)
        ->and(DB::table('security_deposit_transactions')->where('kind', 'Collect')->value('amount'))->toEqual(5000);

    $this->getJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}")
        ->assertJsonPath('data.security_deposit.held', 5000)
        ->assertJsonPath('data.security_deposit.status', 'Held');
});

it('refuses a deposit on a stay that is closed', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id, 'Checked Out');
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/reservations/{$stayId}/security-deposit", ['mode' => 'Cash', 'amount' => 5000])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');
});

it('records a security deposit once when the same request is sent twice', function () {
    $stayId = checkInStay($this->hotel->id, $this->type->id, 'Checked In');
    Sanctum::actingAs($this->desk);
    $url = "/api/properties/{$this->hotel->id}/reservations/{$stayId}/security-deposit";
    $payload = ['mode' => 'Card', 'amount' => 5000, 'reference' => 'AUTH-7', 'idempotency_key' => 'deposit-form-7'];

    $first = $this->postJson($url, $payload)->assertCreated()->json('data.transaction_id');
    $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.transaction_id', $first);

    // The same key with a different amount is a mistake, not a retry.
    $this->postJson($url, ['amount' => 6000] + $payload)->assertUnprocessable()->assertJsonValidationErrors('idempotency_key');

    expect(DB::table('security_deposit_transactions')->where('kind', 'Collect')->count())->toBe(1)
        ->and(DB::table('folio_payments')->count())->toBe(0)
        ->and(DB::table('audit_logs')->where('event', 'security_deposit.collected')->count())->toBe(1);
});
