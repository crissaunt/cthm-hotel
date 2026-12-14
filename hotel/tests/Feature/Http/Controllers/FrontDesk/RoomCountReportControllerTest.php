<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);

    $this->desk = Access::userWith(['front_desk.view', 'night_audit.close']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->roomId = rcRoom('101');
});

/** Adds a room of the test hotel's standard type. */
function rcRoom(string $number, string $status = 'Clean'): int
{
    return DB::table('rooms')->insertGetId([
        'property_id' => test()->hotel->id,
        'room_number' => $number,
        'room_type_id' => test()->type->id,
        'housekeeping_status' => $status,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * A stay from 2026-12-10 to 2026-12-13: three nights, 7,500 before tax and 900 tax, so 2,500 a night plus 300 tax.
 *
 * @param  array<string, mixed>  $attributes
 */
function rcStay(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);
    $roomId = $attributes['room_id'] ?? test()->roomId;

    if (($attributes['status'] ?? 'Checked In') === 'Checked In' && $roomId !== null) {
        DB::table('rooms')->where('id', $roomId)->update(['occupancy_status' => 'Occupied']);
    }

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => 'Maria Santos',
        'status' => 'Checked In',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'room_id' => $roomId,
        'check_in_date' => '2026-12-10',
        'check_out_date' => '2026-12-13',
        'nights' => 3,
        'adults' => 1,
        'children' => 0,
        'amount_before_tax' => 7500,
        'tax_amount' => 900,
        'amount_after_tax' => 8400,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/** @param  array<string, mixed>  $attributes */
function rcFolio(int $reservationId, array $attributes = []): int
{
    return DB::table('folios')->insertGetId(array_merge([
        'code' => 'FOLIO-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'reservation_id' => $reservationId,
        'guest_name' => 'Maria Santos',
        'bill_to_name' => 'Maria Santos',
        'billed_to_guest' => true,
        'status' => 'Open',
        'folio_type' => 'Guest',
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/** @param  array<string, mixed>  $attributes */
function rcCharge(int $folioId, array $attributes = []): void
{
    DB::table('folio_charges')->insert(array_merge([
        'folio_id' => $folioId,
        'posting_date' => '2026-12-10',
        'stay_date' => '2026-12-10',
        'charge_type' => 'Room',
        'description' => 'Room night',
        'qty' => 1,
        'rate' => 0,
        'amount' => 0,
        'gst_amount' => 0,
        'total' => 0,
        'auto_posted' => false,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

/** @param  array<string, mixed>  $attributes */
function rcPayment(int $folioId, array $attributes = []): void
{
    DB::table('folio_payments')->insert(array_merge([
        'folio_id' => $folioId,
        'posting_date' => '2026-12-10',
        'payment_kind' => 'Payment',
        'mode' => 'Cash',
        'amount' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function rcUrl(?string $date = null): string
{
    $query = $date !== null ? "?date={$date}" : '';

    return '/api/properties/'.test()->hotel->id."/reports/room-count{$query}";
}

/** A checksum of every table the report reads, so a write of any kind shows up. */
function rcChecksum(): string
{
    $tables = ['properties', 'rooms', 'reservations', 'room_blocks', 'folios', 'folio_charges', 'folio_payments', 'night_audit_runs', 'audit_logs'];

    return md5(collect($tables)->map(fn (string $table): string => $table.DB::table($table)->orderBy('id')->get()->toJson())->implode('|'));
}

it('reads posted room revenue for a closed date and ignores the current state of the room', function () {
    $stay = rcStay();
    rcCharge(rcFolio($stay), ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'auto_posted' => true, 'idempotency_key' => "room-night:{$stay}:2026-12-10"]);
    DB::table('rooms')->where('id', $this->roomId)->update(['housekeeping_status' => 'Out of Order']);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['business_date_state'])->toEqual('closed')
        ->and($data['rows'][0]['status'])->toEqual('posted')
        ->and($data['rows'][0]['posted'])->toEqual(2500.0)
        ->and($data['revenue']['posted'])->toEqual(2500.0)
        ->and($data['revenue']['projected'])->toEqual(0.0)
        ->and($data['inventory']['out_of_order'])->toBeNull()
        ->and($data['metrics']['adr'])->toEqual(2500.0);
});

it('projects unposted nights on the open date and flags them as missing on a closed date', function () {
    rcStay();
    Sanctum::actingAs($this->desk);

    $open = $this->getJson(rcUrl('2026-12-11'))->assertOk()->json('data');

    expect($open['business_date_state'])->toEqual('open')
        ->and($open['rows'][0]['status'])->toEqual('projected')
        ->and($open['revenue']['projected'])->toEqual(2500.0)
        ->and($open['revenue']['posted'])->toEqual(0.0);

    $closed = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($closed['rows'][0]['status'])->toEqual('missing')
        ->and($closed['revenue']['projected'])->toEqual(0.0)
        ->and(collect($closed['discrepancies'])->pluck('type')->all())->toContain('missing_room_charge');
});

it('leaves voided charges out, nets reversals, and keeps adjustments apart from posted revenue', function () {
    $stay = rcStay();
    $folio = rcFolio($stay);
    rcCharge($folio, ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'auto_posted' => true, 'idempotency_key' => "room-night:{$stay}:2026-12-10"]);
    rcCharge($folio, ['amount' => -500, 'gst_amount' => -60, 'total' => -560, 'reservation_id' => $stay, 'reversal_of' => 'RV-1']);
    rcCharge($folio, ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'void_reason' => 'Posted twice', 'voided_by_id' => $this->desk->id]);
    rcCharge($folio, ['charge_type' => 'Discount', 'amount' => -200, 'gst_amount' => 0, 'total' => -200, 'reservation_id' => $stay]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['revenue']['posted'])->toEqual(2000.0)
        ->and($data['revenue']['posted_tax'])->toEqual(240.0)
        ->and($data['revenue']['posted_total'])->toEqual(2240.0)
        ->and($data['revenue']['adjustments'])->toEqual(-200.0)
        ->and($data['rows'][0]['posted'])->toEqual(2000.0);
});

it('reads ledger corrections the same way: a void and its original drop out, a later reversal nets, an adjustment shows apart', function () {
    $stay = rcStay();
    $folio = rcFolio($stay);
    rcCharge($folio, ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'auto_posted' => true, 'idempotency_key' => "room-night:{$stay}:2026-12-10"]);
    $voided = DB::table('folio_charges')->insertGetId(['folio_id' => $folio, 'posting_date' => '2026-12-10', 'stay_date' => '2026-12-10', 'charge_type' => 'Room', 'amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'void_reason' => 'Posted twice', 'voided_by_id' => $this->desk->id, 'created_at' => now(), 'updated_at' => now()]);
    rcCharge($folio, ['entry_kind' => 'Void', 'reverses_charge_id' => $voided, 'amount' => -2500, 'gst_amount' => -300, 'total' => -2800, 'reservation_id' => $stay]);
    rcCharge($folio, ['entry_kind' => 'Adjustment', 'adjusts_charge_id' => $voided, 'amount' => -100, 'gst_amount' => -12, 'total' => -112, 'reservation_id' => $stay]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['revenue']['posted'])->toEqual(2500.0)
        ->and($data['revenue']['adjustments'])->toEqual(-112.0);
});

it('keeps food, laundry, payments and deposits out of room revenue', function () {
    $stay = rcStay();
    $folio = rcFolio($stay);
    rcCharge($folio, ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'auto_posted' => true, 'idempotency_key' => "room-night:{$stay}:2026-12-10"]);
    rcCharge($folio, ['charge_type' => 'Food & Beverage', 'amount' => 800, 'gst_amount' => 96, 'total' => 896, 'reservation_id' => $stay]);
    rcCharge($folio, ['charge_type' => 'Laundry', 'amount' => 300, 'gst_amount' => 36, 'total' => 336, 'reservation_id' => $stay]);
    rcPayment($folio, ['payment_kind' => 'Payment', 'mode' => 'Cash', 'amount' => 1000]);
    rcPayment($folio, ['payment_kind' => 'Security Deposit', 'mode' => 'Card', 'amount' => 5000]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['revenue']['posted'])->toEqual(2500.0)
        ->and($data['rows'][0]['paid'])->toEqual(1000.0)
        ->and($data['rows'][0]['payments'])->toEqual([['mode' => 'Cash', 'amount' => 1000.0]])
        ->and($data['rows'][0]['settlement'])->toEqual('partial');
});

it('counts a room once when a house use stay and a house use block both hold it', function () {
    $secondRoom = rcRoom('102');
    rcStay(['market_segment' => 'House Use', 'guest_name' => 'Hotel staff']);
    DB::table('room_blocks')->insert([
        'property_id' => $this->hotel->id,
        'room_id' => $this->roomId,
        'reason' => 'House Use',
        'from_date' => '2026-12-10',
        'to_date' => '2026-12-12',
        'block_status' => 'Active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($secondRoom)->toBeInt()
        ->and($data['inventory']['total_rooms'])->toEqual(2)
        ->and($data['inventory']['house_use'])->toEqual(1)
        ->and($data['inventory']['occupied'])->toEqual(0)
        ->and($data['inventory']['vacant'])->toEqual(1);
});

it('counts PAX per room for a group, not the whole group in every room', function () {
    $secondRoom = rcRoom('102');
    $thirdRoom = rcRoom('103');
    rcStay(['room_id' => $this->roomId, 'adults' => 2, 'children' => 1]);
    rcStay(['room_id' => $secondRoom, 'adults' => 2, 'children' => 0]);
    rcStay(['room_id' => $thirdRoom, 'adults' => 1, 'children' => 0]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect(collect($data['rows'])->pluck('pax')->all())->toEqual([3, 2, 1])
        ->and($data['inventory']['occupied'])->toEqual(3);
});

it('counts a room once when two stays claim it, and names both in a discrepancy', function () {
    rcStay(['code' => 'RES-ALPHA']);
    rcStay(['code' => 'RES-BETA']);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    $duplicate = collect($data['discrepancies'])->firstWhere('type', 'duplicate_occupancy');

    expect($data['inventory']['occupied'])->toEqual(1)
        ->and($duplicate)->not->toBeNull()
        ->and($duplicate['message'])->toContain('RES-ALPHA')
        ->and($duplicate['message'])->toContain('RES-BETA');
});

it('returns null for occupancy, ADR and RevPAR when no room can be sold', function () {
    DB::table('room_blocks')->insert([
        'property_id' => $this->hotel->id,
        'room_id' => $this->roomId,
        'reason' => 'Maintenance',
        'from_date' => '2026-12-10',
        'to_date' => '2026-12-10',
        'block_status' => 'Active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['inventory']['sellable'])->toEqual(0)
        ->and($data['metrics']['occupancy_pct'])->toBeNull()
        ->and($data['metrics']['adr'])->toBeNull()
        ->and($data['metrics']['revpar'])->toBeNull();
});

it('leaves out payments after the date, and bills to a company only when it has credit', function () {
    $company = DB::table('corporate_accounts')->insertGetId(['company_name' => 'Acme Test Co', 'credit_allowed' => false, 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    $stay = rcStay();
    $folio = rcFolio($stay, ['billed_company_id' => $company]);
    rcCharge($folio, ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay]);
    rcPayment($folio, ['posting_date' => '2026-12-11', 'amount' => 2800]);
    Sanctum::actingAs($this->desk);

    $data = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($data['rows'][0]['paid'])->toEqual(0.0)
        ->and($data['rows'][0]['settlement'])->toEqual('unpaid')
        ->and($data['rows'][0]['billed_to'])->toBeNull();

    DB::table('corporate_accounts')->where('id', $company)->update(['credit_allowed' => true]);

    $withCredit = $this->getJson(rcUrl('2026-12-10'))->assertOk()->json('data');

    expect($withCredit['rows'][0]['billed_to'])->toEqual('Charge to Acme Test Co');
});

it('refuses another hotel, and users without front desk access', function () {
    $other = Property::create(Access::propertyPayload(['property_name' => 'Davao Test Hotel', 'short_code' => 'DTH']));
    Sanctum::actingAs($this->desk);

    $this->getJson("/api/properties/{$other->id}/reports/room-count")->assertForbidden();

    $noFrontDesk = Access::userWith(['night_audit.close']);
    $noFrontDesk->properties()->attach($this->hotel);
    Sanctum::actingAs($noFrontDesk);

    $this->getJson(rcUrl('2026-12-10'))->assertForbidden();
});

it('refuses a date after the business date', function () {
    Sanctum::actingAs($this->desk);

    $this->getJson(rcUrl('2026-12-12'))->assertUnprocessable()->assertJsonValidationErrors('date');
});

it('writes nothing when the report is generated, and leaves a missing business date unset', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => null]);
    $stay = rcStay();
    rcCharge(rcFolio($stay), ['amount' => 2500, 'gst_amount' => 300, 'total' => 2800, 'reservation_id' => $stay, 'auto_posted' => true]);
    $before = rcChecksum();
    Sanctum::actingAs($this->desk);

    $this->getJson(rcUrl('2026-12-10'))->assertOk();
    $this->getJson(rcUrl())->assertOk();

    expect(rcChecksum())->toEqual($before)
        ->and(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toBeNull();
});

it('reconciles a closed date to the night audit run that closed it', function () {
    rcStay();
    Sanctum::actingAs($this->desk);

    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    $data = $this->getJson(rcUrl('2026-12-11'))->assertOk()->json('data');

    expect($data['business_date_state'])->toEqual('closed')
        ->and($data['reconciliation']['audit_run'])->toBeTrue()
        ->and($data['reconciliation']['auto_posted'])->toEqual(2800.0)
        ->and($data['reconciliation']['difference'])->toEqual(0.0)
        ->and($data['rows'][0]['status'])->toEqual('posted')
        ->and($data['discrepancies'])->toEqual([]);
});
