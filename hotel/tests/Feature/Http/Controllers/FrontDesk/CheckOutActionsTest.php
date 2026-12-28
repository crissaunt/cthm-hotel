<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/** Everything done during a check-out is saved with it, and nothing before. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
    $this->room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_type_id' => $type->id, 'room_number' => '301', 'occupancy_status' => 'Occupied', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $guest = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Loren', 'full_name' => 'Loren', 'created_at' => now(), 'updated_at' => now()]);
    // Arrived today for one night at 2,500 plus 300 tax.
    $this->stay = DB::table('reservations')->insertGetId([
        'code' => 'RES-1', 'property_id' => $this->hotel->id, 'guest_id' => $guest, 'guest_name' => 'Loren', 'status' => 'Checked In',
        'room_type_id' => $type->id, 'room_id' => $this->room, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-12', 'nights' => 1, 'adults' => 1,
        'amount_before_tax' => 2500, 'tax_amount' => 300, 'amount_after_tax' => 2800, 'advance_paid' => 0, 'created_at' => now(), 'updated_at' => now(),
    ]);
    app(Folios::class)->openMissing($this->hotel, [$this->stay]);
    $this->url = "/api/properties/{$this->hotel->id}/reservations/{$this->stay}";

    coUser(['front_desk.view', 'folio.post', 'deposits.collect', 'deposits.settle', 'deposits.withhold']);
});

function coUser(array $permissions): void
{
    $user = Access::userWith($permissions);
    $user->properties()->attach(test()->hotel);
    Sanctum::actingAs($user);
}

/**
 * @return array{type: string, data: array<string, mixed>}
 */
function coPayment(float $amount, string $mode = 'Cash'): array
{
    return ['type' => 'payment', 'data' => ['mode' => $mode, 'amount' => $amount, 'payment_kind' => 'Payment', 'idempotency_key' => 'pay-'.$amount]];
}

/** Row counts of everything a check-out can write. */
function coRows(): array
{
    return collect(['folio_charges', 'folio_payments', 'security_deposit_transactions', 'cashier_transactions', 'audit_logs', 'reservation_changes', 'housekeeping_tasks'])
        ->mapWithKeys(fn (string $table): array => [$table => DB::table($table)->count()])->all();
}

it('shows the bill after the actions without saving any of them', function () {
    $this->postJson("{$this->url}/security-deposit", ['mode' => 'Cash', 'amount' => 1000])->assertCreated();
    $before = coRows();

    $this->postJson("{$this->url}/check-out-preview", ['actions' => [
        ['type' => 'room_night'],
        ['type' => 'deposit_apply', 'data' => ['amount' => 1000]],
        coPayment(1300),
    ]])
        ->assertOk()
        ->assertJsonPath('data.room_night_due', null)
        ->assertJsonPath('data.folio.total', 2800)
        ->assertJsonPath('data.payer.guest_owes', 500)
        ->assertJsonPath('data.security_deposit.held', 0);

    expect(coRows())->toBe($before)
        ->and((float) DB::table('folios')->value('balance'))->toBe(0.0)
        ->and(DB::table('reservations')->value('status'))->toBe('Checked In');
    $this->getJson($this->url)->assertJsonPath('data.security_deposit.held', 1000)->assertJsonPath('data.room_night_due.total', 2800);
});

it('saves the actions together with the check-out', function () {
    $this->postJson("{$this->url}/security-deposit", ['mode' => 'Cash', 'amount' => 1000])->assertCreated();

    $this->postJson("{$this->url}/check-out", ['actions' => [
        ['type' => 'room_night'],
        coPayment(2800),
        ['type' => 'deposit_refund', 'data' => ['amount' => 1000, 'mode' => 'Cash', 'money_returned' => true]],
    ]])->assertOk();

    expect(DB::table('reservations')->value('status'))->toBe('Checked Out')
        ->and(DB::table('folios')->value('status'))->toBe('Closed')
        ->and(DB::table('folio_charges')->where('charge_type', 'Room')->count())->toBe(1)
        ->and((float) DB::table('folio_payments')->sum('amount'))->toBe(2800.0)
        ->and(DB::table('audit_logs')->whereIn('event', ['reservation.room_night_charged', 'folio.payment_recorded', 'security_deposit.refund', 'reservation.checked_out'])->count())->toBe(4);
});

it('saves nothing when the check-out is refused', function (array $actions, string $field) {
    $before = coRows();

    $this->postJson("{$this->url}/check-out", ['actions' => $actions])->assertUnprocessable()->assertJsonValidationErrors($field);

    expect(coRows())->toBe($before)
        ->and(DB::table('reservations')->value('status'))->toBe('Checked In')
        ->and(DB::table('rooms')->value('occupancy_status'))->toBe('Occupied');
})->with([
    'the guest still owes' => [fn () => [['type' => 'room_night'], coPayment(1000)], 'balance'],
    'a payment has no reference' => [fn () => [['type' => 'room_night'], coPayment(2800, 'GCash')], 'reference'],
    'an unknown action' => [fn () => [['type' => 'something']], 'actions.0.type'],
]);

it('needs the same permission as doing the action on its own', function (string $type) {
    coUser(['front_desk.view']);

    foreach (['check-out-preview', 'check-out'] as $path) {
        $this->postJson("{$this->url}/{$path}", ['actions' => [['type' => $type, 'data' => ['amount' => 1]]]])->assertForbidden();
    }
})->with(['room_night', 'payer', 'payment', 'deposit_refund', 'deposit_apply', 'deposit_withhold', 'deposit_undo']);

it('does not preview a stay of another hotel', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Other', 'short_code' => 'OTH']));
    DB::table('reservations')->update(['property_id' => $other->id]);

    $this->postJson("{$this->url}/check-out-preview", ['actions' => []])->assertNotFound();
});

it('refuses a payment larger than what the guest owes', function () {
    foreach (['check-out-preview', 'check-out'] as $path) {
        $this->postJson("{$this->url}/{$path}", ['actions' => [['type' => 'room_night'], coPayment(28000)]])
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', 'The guest owes ₱2,800.00. Enter that amount or less.');
    }

    // Two payments may not pass the bill together either.
    $this->postJson("{$this->url}/check-out-preview", ['actions' => [['type' => 'room_night'], coPayment(2000), coPayment(801)]])->assertJsonValidationErrors('amount');
    $this->postJson("{$this->url}/check-out-preview", ['actions' => [['type' => 'room_night'], coPayment(2000), coPayment(800)]])->assertOk()->assertJsonPath('data.payer.guest_owes', 0);
    expect(DB::table('folio_payments')->count())->toBe(0);
});

it('says the guest is already checked out when the check-out is sent twice', function () {
    $body = ['actions' => [['type' => 'room_night'], coPayment(2800)]];
    $this->postJson("{$this->url}/check-out", $body)->assertOk();
    $after = coRows();

    $this->postJson("{$this->url}/check-out", $body)->assertUnprocessable()->assertJsonPath('errors.status.0', 'This guest is already checked out.');

    expect(coRows())->toBe($after);
});

it('tells an empty bill from a paid one in the guest lists', function () {
    $base = "/api/properties/{$this->hotel->id}";
    $this->getJson("{$base}/in-house")->assertJsonPath('data.in_house.0.balance', 0)->assertJsonPath('data.in_house.0.bill_empty', true);
    $this->getJson("{$base}/reservations")->assertJsonPath('data.0.bill_empty', true);

    $this->postJson("{$this->url}/room-night")->assertCreated();
    $folio = DB::table('folios')->value('id');
    $this->postJson("{$base}/folios/{$folio}/payments", ['mode' => 'Cash', 'amount' => 2800])->assertCreated();

    $this->getJson("{$base}/in-house")->assertJsonPath('data.in_house.0.balance', 0)->assertJsonPath('data.in_house.0.bill_empty', false);
});
