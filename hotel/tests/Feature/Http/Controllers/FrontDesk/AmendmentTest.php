<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/*
 * Phase 4 acceptance: amending a booking against a verified quote and revision, under the lock.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->hotel->refresh();
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view', 'reservations.amend', 'folio.post']);
    $this->desk->properties()->attach($this->hotel);
    $this->viewer = Access::userWith(['front_desk.view']);
    $this->viewer->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'tax_percent' => 12, 'adults_capacity' => 3]);
    $this->suite = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STE', 'room_type_name' => 'Suite', 'base_price' => 4000, 'tax_percent' => 12, 'adults_capacity' => 2]);
    $this->room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '201', 'room_type_id' => $this->suite->id, 'created_at' => now(), 'updated_at' => now()]);
    Finance::taxCodes($this->hotel->id, ['T-ROOM' => ['Room', 12]]);
    $this->base = "/api/properties/{$this->hotel->id}/reservations";
});

/**
 * A confirmed two-night Standard stay at 2,500 a night: 5,000 before VAT, 5,600 with it, with its nightly rates.
 */
function amBooking(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ana', 'full_name' => 'Ana Lim', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(6), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ana Lim',
        'status' => 'Confirmed', 'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-15', 'check_out_date' => '2026-12-17',
        'nights' => 2, 'adults' => 1, 'children' => 0, 'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $attributes));
    $reservation = DB::table('reservations')->find($id);
    $date = CarbonImmutable::parse($reservation->check_in_date);

    for ($night = 0; $night < (int) $reservation->nights; $night++) {
        DB::table('reservation_night_rates')->insert(['reservation_id' => $id, 'idx' => $night, 'stay_date' => $date->addDays($night)->toDateString(), 'rate' => 2500, 'gst_rate' => 12, 'created_at' => now(), 'updated_at' => now()]);
    }

    return $id;
}

function amConfirm(array $quote, array $changes, array $overrides = []): array
{
    return [...$changes, 'revision' => $quote['revision'], 'expected_total' => $quote['proposed']['total'], 'quote_token' => $quote['quote_token'],
        'reason' => 'Guest request', 'requested_by' => 'Ana Lim (guest)', 'channel' => 'Phone', ...$overrides];
}

it('quotes the change and saves it only with the quote, the expected total and the revision', function () {
    $id = amBooking();
    Sanctum::actingAs($this->desk);
    $changes = ['check_out_date' => '2026-12-18'];

    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()
        ->assertJsonPath('data.proposed.nights', 3)->assertJsonPath('data.proposed.total', 8400)
        ->assertJsonPath('data.difference', 2800)->assertJsonPath('data.available', true)
        ->assertJsonPath('data.reconfirmation_required', true)->json('data');

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes, ['expected_total' => 8000]))->assertUnprocessable()->assertJsonValidationErrors('quote_token');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes, ['quote_token' => str_repeat('a', 64)]))->assertUnprocessable()->assertJsonValidationErrors('quote_token');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertOk()
        ->assertJsonPath('data.revision', 1)->assertJsonPath('data.total', 8400)->assertJsonPath('data.check_out_date', '2026-12-18');

    $row = DB::table('reservations')->find($id);
    expect((int) $row->nights)->toBe(3)->and(Money::cents($row->amount_after_tax))->toBe(840000)
        ->and(DB::table('reservation_night_rates')->where('reservation_id', $id)->count())->toBe(3);
});

it('refuses a change made from a screen opened before another change', function () {
    $id = amBooking();
    Sanctum::actingAs($this->desk);
    $first = $this->postJson("{$this->base}/{$id}/amendment-quote", ['adults' => 2])->assertOk()->json('data');
    $second = $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-16'])->assertOk()->json('data');

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($first, ['adults' => 2]))->assertOk();
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($second, ['check_out_date' => '2026-12-16']))
        ->assertUnprocessable()->assertJsonValidationErrors('revision');

    expect(DB::table('reservations')->where('id', $id)->value('check_out_date'))->toStartWith('2026-12-17');
});

it('refuses a quote once the price changed before confirming', function () {
    $id = amBooking();
    Sanctum::actingAs($this->desk);
    $changes = ['check_out_date' => '2026-12-18'];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->json('data');

    DB::table('room_types')->where('id', $this->type->id)->update(['base_price' => 2700]);

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertUnprocessable()->assertJsonValidationErrors('quote_token');
    expect((int) DB::table('reservations')->where('id', $id)->value('revision'))->toBe(0);
});

it('counts the booking\'s own room as free, but not a room another booking holds', function () {
    $id = amBooking(['room_id' => $this->room]);
    amBooking(['room_id' => $this->room, 'check_in_date' => '2026-12-17', 'check_out_date' => '2026-12-19']);
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_in_date' => '2026-12-14'])->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.room_unassigned', false);
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-18'])->assertOk()->assertJsonPath('data.available', false)->json('data');

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, ['check_out_date' => '2026-12-18']))->assertUnprocessable()->assertJsonValidationErrors('room_type_id');
});

it('moves the booking to another room type and takes its room away, for the desk to assign again', function () {
    $id = amBooking(['room_id' => $this->room]);
    Sanctum::actingAs($this->desk);
    $changes = ['room_type_id' => $this->suite->id];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()
        ->assertJsonPath('data.room_unassigned', true)->assertJsonPath('data.proposed.total', 8960)->json('data');

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertOk()->assertJsonPath('data.room_unassigned', true);

    $row = DB::table('reservations')->find($id);
    expect((int) $row->room_type_id)->toBe($this->suite->id)->and($row->room_id)->toBeNull();
});

it('keeps payments as they are and never refunds an overpayment by itself', function () {
    $id = amBooking();
    app(Folios::class)->openMissing($this->hotel, [$id]);
    $ledger = app(Ledger::class);
    $folio = $ledger->lockOpenFolio($this->hotel, (int) DB::table('folios')->where('reservation_id', $id)->value('id'));
    $ledger->recordPayment($this->hotel, $folio, 'Advance', 'Cash', 560000, null, 'advance-test', $this->desk->id);
    $ledger->recalculate((int) $folio->id);
    Sanctum::actingAs($this->desk);

    $changes = ['check_out_date' => '2026-12-16'];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()
        ->assertJsonPath('data.proposed.total', 2800)->assertJsonPath('data.overpaid', 2800)->json('data');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertOk()->assertJsonPath('data.advance_paid', 5600)->assertJsonPath('data.owed_to_guest', 2800);

    expect(DB::table('folio_payments')->where('folio_id', $folio->id)->count())->toBe(1)
        ->and(Money::cents(DB::table('reservations')->where('id', $id)->value('advance_paid')))->toBe(560000);
});

it('says nothing is owed back when the guest has paid less than the changed stay costs', function () {
    $id = amBooking();
    app(Folios::class)->openMissing($this->hotel, [$id]);
    $ledger = app(Ledger::class);
    $folio = $ledger->lockOpenFolio($this->hotel, (int) DB::table('folios')->where('reservation_id', $id)->value('id'));
    $ledger->recordPayment($this->hotel, $folio, 'Advance', 'Cash', 100000, null, 'part-payment', $this->desk->id);
    $ledger->recalculate((int) $folio->id);
    Sanctum::actingAs($this->desk);

    $changes = ['check_out_date' => '2026-12-18'];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()->json('data');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertOk()
        ->assertJsonPath('data.folio_balance', -1000)->assertJsonPath('data.owed_to_guest', 0);
});

it('works out the advance the hotel\'s deposit policy asks for and what is still short', function () {
    DB::table('deposit_policies')->insert(['property_id' => $this->hotel->id, 'code' => 'HALF', 'name' => 'Half up front', 'deposit_type' => 'Percent', 'deposit_value' => 50, 'created_at' => now(), 'updated_at' => now()]);
    $id = amBooking(['advance_paid' => 1000]);
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-18'])->assertOk()
        ->assertJsonPath('data.deposit_required', 4200)->assertJsonPath('data.deposit_shortfall', 3200)->assertJsonPath('data.deposit_policy', 'Half up front');
});

it('keeps posted nights at their posted price for a guest in house, and booked nights at the booked price', function () {
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-16']);
    $this->hotel->refresh();
    $id = amBooking(['status' => 'Checked In', 'room_id' => $this->room]);
    DB::table('reservation_night_rates')->where('reservation_id', $id)->where('stay_date', '2026-12-15')->update(['rate' => 2000]);
    app(Folios::class)->openMissing($this->hotel, [$id]);
    $ledger = app(Ledger::class);
    $folio = $ledger->lockOpenFolio($this->hotel, (int) DB::table('folios')->where('reservation_id', $id)->value('id'));
    $ledger->postCharge($this->hotel, $folio, 'Room', 'Room night · 2026-12-15', 200000, ['idempotency_key' => "room-night:{$id}:2026-12-15", 'stay_date' => '2026-12-15']);
    DB::table('room_types')->where('id', $this->type->id)->update(['base_price' => 3000]);
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_in_date' => '2026-12-14'])->assertUnprocessable()->assertJsonValidationErrors('check_in_date');
    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-15'])->assertUnprocessable()->assertJsonValidationErrors('check_out_date');

    // Extending: the posted night stays at 2,000, the booked night at 2,500, and only the added night takes 3,000.
    $changes = ['check_out_date' => '2026-12-18'];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()
        ->assertJsonPath('data.nights_kept', 1)->assertJsonPath('data.nights_at_booked_rate', 1)->assertJsonPath('data.nights_repriced', 1)
        ->assertJsonPath('data.proposed.before_tax', 7500)->assertJsonPath('data.proposed.total', 8400)->json('data');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes))->assertOk();

    $rates = DB::table('reservation_night_rates')->where('reservation_id', $id)->orderBy('stay_date')->pluck('rate')->map(fn ($rate) => (float) $rate)->all();
    expect($rates)->toBe([2000.0, 2500.0, 3000.0])
        ->and(DB::table('folio_charges')->where('folio_id', $folio->id)->count())->toBe(1);

    // Adding a guest prices every night not yet posted again; the posted night still keeps its price.
    $changes = ['adults' => 2];
    $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->assertOk()
        ->assertJsonPath('data.nights_kept', 1)->assertJsonPath('data.nights_repriced', 2)->assertJsonPath('data.proposed.before_tax', 8000);
});

it('keeps the booked price of nights already booked when a stay before arrival is only lengthened', function () {
    $id = amBooking();
    DB::table('room_types')->where('id', $this->type->id)->update(['base_price' => 3000]);
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-18'])->assertOk()
        ->assertJsonPath('data.nights_at_booked_rate', 2)->assertJsonPath('data.proposed.before_tax', 8000)->assertJsonPath('data.difference', 3360);
    $this->postJson("{$this->base}/{$id}/amendment-quote", ['room_type_id' => $this->suite->id])->assertOk()
        ->assertJsonPath('data.nights_at_booked_rate', 0)->assertJsonPath('data.proposed.before_tax', 8000);
});

it('records before and after, who asked, how, why and who made the change, and flags the guest to be told again', function () {
    $id = amBooking();
    Sanctum::actingAs($this->desk);
    $changes = ['adults' => 2];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->json('data');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes, ['reason' => 'Other', 'note' => 'Bringing a friend']), ['Idempotency-Key' => 'amend-1'])->assertOk();

    $entry = collect($this->getJson("{$this->base}/{$id}/history")->assertOk()->json('data'))->firstWhere('action', 'amended');
    expect($entry['before']['adults'])->toBe(1)->and($entry['after']['adults'])->toBe(2)
        ->and($entry['requested_by'])->toBe('Ana Lim (guest)')->and($entry['channel'])->toBe('Phone')
        ->and($entry['note'])->toBe('Bringing a friend')->and($entry['by'])->toBe($this->desk->name)
        ->and($entry['related']['reconfirmation_required'])->toBeTrue();
    expect(DB::table('audit_logs')->where('event', 'reservation.amended')->count())->toBe(1);
});

it('applies the same request once when it is sent twice', function () {
    $id = amBooking();
    Sanctum::actingAs($this->desk);
    $changes = ['check_out_date' => '2026-12-18'];
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", $changes)->json('data');

    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes), ['Idempotency-Key' => 'same'])->assertOk()->assertJsonPath('data.revision', 1);
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, $changes), ['Idempotency-Key' => 'same'])->assertOk()->assertJsonPath('data.revision', 1);

    expect(DB::table('reservation_changes')->where('reservation_id', $id)->where('action', 'amended')->count())->toBe(1);
});

it('refuses cancelled or departed bookings, guests over capacity, and dates in the past', function () {
    $cancelled = amBooking(['status' => 'Cancelled']);
    $id = amBooking();
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$cancelled}/amendment-quote", ['adults' => 2])->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->postJson("{$this->base}/{$id}/amendment-quote", ['adults' => 4])->assertUnprocessable()->assertJsonValidationErrors('adults');
    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_in_date' => '2026-12-10'])->assertUnprocessable()->assertJsonValidationErrors('check_in_date');
});

it('needs the amend right to change a booking, and keeps each hotel to its own bookings', function () {
    $id = amBooking();
    Sanctum::actingAs($this->viewer);
    $quote = $this->postJson("{$this->base}/{$id}/amendment-quote", ['adults' => 2])->assertOk()->json('data');
    $this->postJson("{$this->base}/{$id}/amend", amConfirm($quote, ['adults' => 2]))->assertForbidden();

    Sanctum::actingAs($this->desk);
    $this->postJson("/api/properties/{$this->otherHotel->id}/reservations/{$id}/amendment-quote", ['adults' => 2])->assertForbidden();
});

it('treats an older booking without stored nightly rates as booked at its total spread evenly', function () {
    $id = amBooking();
    DB::table('reservation_night_rates')->where('reservation_id', $id)->delete();
    DB::table('room_types')->where('id', $this->type->id)->update(['base_price' => 3000]);
    Sanctum::actingAs($this->desk);

    $this->postJson("{$this->base}/{$id}/amendment-quote", ['check_out_date' => '2026-12-18'])->assertOk()
        ->assertJsonPath('data.nights_at_booked_rate', 2)->assertJsonPath('data.proposed.before_tax', 8000)->assertJsonPath('data.proposed.tax', 960);
});
