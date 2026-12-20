<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Folio\Folios;
use App\Support\Reservations\CancellationPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;
use Tests\Support\Finance;

/*
 * Phase 3 acceptance: cancellation policy, quote, the locked cancellation, its charge, and settlement kept apart.
 */

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11', 'free_cancel_days' => 2, 'cancellation_fee' => 'First Night']);
    $this->otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->desk = Access::userWith(['front_desk.view', 'reservations.cancel', 'folio.post', 'folio.refund']);
    $this->desk->properties()->attach($this->hotel);
    $this->manager = Access::userWith(['front_desk.view', 'reservations.cancel', 'reservations.override_fee']);
    $this->manager->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id, ['T-CXL' => ['Cancellation Fee', 12], 'T-ROOM' => ['Room', 12]]);
    $this->base = "/api/properties/{$this->hotel->id}/reservations";
});

/**
 * A confirmed two-night booking: 5,000 before VAT, 5,600 with it.
 */
function cxlBooking(array $attributes = []): int
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Lea', 'full_name' => 'Lea Cruz', 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(6), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Lea Cruz',
        'status' => 'Confirmed', 'room_type_id' => test()->type->id, 'check_in_date' => '2026-12-15', 'check_out_date' => '2026-12-17',
        'nights' => 2, 'adults' => 1, 'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $attributes));
}

function cxlTiers(array $tiers): void
{
    foreach ($tiers as $days => $percent) {
        DB::table('cancellation_tiers')->insert(['property_id' => test()->hotel->id, 'days_before' => $days, 'charge_pct' => $percent, 'label' => "{$days}-day", 'created_at' => now(), 'updated_at' => now()]);
    }
}

function cxlRequest(array $quote, array $overrides = []): array
{
    return ['quote_token' => $quote['quote_token'], 'reason' => 'Change of plans', 'requested_by' => 'Lea Cruz (guest)', 'channel' => 'Phone', ...$overrides];
}

it('applies the tier whose days-before is the smallest that still covers the days left, on the whole stay before VAT', function (string $arrival, int $days, int $fee) {
    cxlTiers([1 => 100, 7 => 50]);
    $id = cxlBooking(['check_in_date' => $arrival]);
    Sanctum::actingAs($this->desk);

    $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertOk()
        ->assertJsonPath('data.days_before_arrival', $days)
        ->assertJsonPath('data.fee.total', $fee)
        ->assertJsonPath('data.policy.source', 'current');
})->with([
    'arrival passed or today' => ['2026-12-11', 0, 5600],
    'one day' => ['2026-12-12', 1, 5600],
    'two days' => ['2026-12-13', 2, 2800],
    'exactly seven days' => ['2026-12-18', 7, 2800],
    'eight days' => ['2026-12-19', 8, 0],
]);

it('falls back to the hotel setting: inside the free days the first night is charged, at its stored rate', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-12']);
    DB::table('reservation_night_rates')->insert([
        ['reservation_id' => $id, 'idx' => 0, 'stay_date' => '2026-12-12', 'rate' => 3000, 'created_at' => now(), 'updated_at' => now()],
        ['reservation_id' => $id, 'idx' => 1, 'stay_date' => '2026-12-13', 'rate' => 2000, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $free = cxlBooking(['check_in_date' => '2026-12-13']);
    Sanctum::actingAs($this->desk);

    $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertOk()
        ->assertJsonPath('data.basis', 'First Night')->assertJsonPath('data.fee.net', 3000)->assertJsonPath('data.fee.vat', 360);
    $this->getJson("{$this->base}/{$free}/cancellation-quote")->assertOk()->assertJsonPath('data.fee.total', 0);
});

it('uses the policy stored with the booking, not one changed later, and charges a non-refundable rate in full', function () {
    cxlTiers([3 => 10]);
    $policy = app(CancellationPolicy::class);
    $kept = cxlBooking(['cancellation_policy' => json_encode($policy->current($this->hotel))]);
    $nonRefundable = cxlBooking(['cancellation_policy' => json_encode($policy->current($this->hotel, true))]);
    DB::table('cancellation_tiers')->update(['charge_pct' => 90, 'days_before' => 30]);
    Sanctum::actingAs($this->desk);

    $this->getJson("{$this->base}/{$kept}/cancellation-quote")->assertOk()
        ->assertJsonPath('data.policy.source', 'booking')->assertJsonPath('data.fee.total', 0);
    $this->getJson("{$this->base}/{$nonRefundable}/cancellation-quote")->assertOk()->assertJsonPath('data.fee.total', 5600);
});

it('stores the policy in force on a new booking', function () {
    cxlTiers([5 => 25]);
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '301', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    Sanctum::actingAs($this->desk);

    $id = $this->postJson($this->base, [...bfBookingFields(), 'guest_name' => 'Policy Guest', 'room_type_id' => $this->type->id, 'check_in_date' => '2026-12-20', 'check_out_date' => '2026-12-21', 'adults' => 1])
        ->assertCreated()->json('data.id');

    $stored = json_decode(DB::table('reservations')->where('id', $id)->value('cancellation_policy'), true);

    expect($stored['tiers'])->toBe([['days_before' => 5, 'percent' => '25.0000', 'label' => '5-day']])->and($stored['version'])->toHaveLength(12);
});

it('refuses to work out a charge without a Cancellation Fee code, and cancels nothing', function () {
    DB::table('transaction_codes')->where('charge_type', 'Cancellation Fee')->delete();
    $id = cxlBooking(['check_in_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);

    $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertUnprocessable()->assertJsonValidationErrors('charge_type');

    expect(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Confirmed');
});

it('cancels, posts the charge once, releases the room and leaves what is still owed on an open folio', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);
    app(Folios::class)->openMissing($this->hotel, [$id]);
    $folioId = (int) DB::table('folios')->where('reservation_id', $id)->value('id');
    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 1000, 'payment_kind' => 'Advance'])->assertCreated();

    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertOk()
        ->assertJsonPath('data.fee.total', 2800)->assertJsonPath('data.still_owed', 1800)->json('data');

    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote), ['Idempotency-Key' => 'cx-1'])->assertCreated()
        ->assertJsonPath('data.status', 'Cancelled')
        ->assertJsonPath('data.fee', 2800)
        ->assertJsonPath('data.folio.status', 'Open')
        ->assertJsonPath('data.folio.balance', 1800);
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote), ['Idempotency-Key' => 'cx-1'])->assertOk();
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote), ['Idempotency-Key' => 'cx-2'])->assertUnprocessable()->assertJsonValidationErrors('status');

    $reservation = DB::table('reservations')->find($id);
    $change = DB::table('reservation_changes')->sole();

    expect($reservation->cancellation_number)->toBe("CXL-{$reservation->code}")
        ->and($reservation->cancelled_by_id)->toBe($this->desk->id)
        ->and($reservation->cancellation_channel)->toBe('Phone')
        ->and(DB::table('folio_charges')->where('charge_type', 'Cancellation Fee')->count())->toBe(1)
        ->and(DB::table('folio_payments')->where('payment_kind', 'Refund')->count())->toBe(0)
        ->and($change->action)->toBe('cancelled')
        ->and(json_decode($change->before, true)['status'])->toBe('Confirmed')
        ->and(json_decode($change->after, true)['status'])->toBe('Cancelled')
        ->and(json_decode($change->related, true)['folio_charge_id'])->toBe($reservation->cancellation_fee_charge_id)
        ->and(DB::table('audit_logs')->where('event', 'reservation.cancelled')->count())->toBe(1);

    // The folio stays listed on the bills screen until it is settled.
    $this->getJson("/api/properties/{$this->hotel->id}/folios")->assertOk()->assertJsonFragment(['id' => $folioId]);

    // The room is free again for the same dates.
    DB::table('rooms')->insert(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->postJson($this->base, [...bfBookingFields(), 'guest_name' => 'Next Guest', 'room_type_id' => $this->type->id, 'check_in_date' => '2026-12-12', 'check_out_date' => '2026-12-14', 'adults' => 1])->assertCreated();
});

it('never refunds on cancelling: an overpayment stays as credit until a refund is recorded after the money is returned', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);
    app(Folios::class)->openMissing($this->hotel, [$id]);
    $folioId = (int) DB::table('folios')->where('reservation_id', $id)->value('id');
    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/payments", ['mode' => 'Cash', 'amount' => 5000, 'payment_kind' => 'Advance'])->assertCreated();

    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertJsonPath('data.refund_due', 2200)->json('data');
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote))->assertCreated()->assertJsonPath('data.folio.balance', -2200)->assertJsonPath('data.folio.status', 'Open');

    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/refunds", ['mode' => 'Cash', 'amount' => 2200, 'reason' => 'Cancelled booking'])
        ->assertUnprocessable()->assertJsonValidationErrors('money_returned');
    $this->postJson("/api/properties/{$this->hotel->id}/folios/{$folioId}/refunds", ['mode' => 'Cash', 'amount' => 2200, 'reason' => 'Cancelled booking', 'money_returned' => true])
        ->assertCreated()->assertJsonPath('data.totals.balance', 0);
});

it('closes the folio with a free cancellation when nothing is owed either way', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-30']);
    app(Folios::class)->openMissing($this->hotel, [$id]);
    Sanctum::actingAs($this->desk);

    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertJsonPath('data.fee.total', 0)->json('data');
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote))->assertCreated()->assertJsonPath('data.folio.status', 'Closed')->assertJsonPath('data.fee', 0);

    expect(DB::table('folio_charges')->count())->toBe(0);
});

it('refuses a quote that went stale: the business date moved or the stay changed', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-13']);
    Sanctum::actingAs($this->desk);
    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertJsonPath('data.fee.total', 0)->json('data');

    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote))->assertUnprocessable()->assertJsonValidationErrors('quote_token');

    $fresh = $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertJsonPath('data.fee.total', 2800)->json('data');
    DB::table('reservations')->where('id', $id)->update(['amount_before_tax' => 6000]);
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($fresh))->assertUnprocessable()->assertJsonValidationErrors('quote_token');

    expect(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Confirmed')
        ->and(DB::table('folio_charges')->count())->toBe(0);
});

it('lets only staff with the override permission change the charge, and only with a reason', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-12']);
    Sanctum::actingAs($this->desk);
    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->json('data');

    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote, ['override_fee' => 0, 'override_reason' => 'Goodwill']))->assertUnprocessable()->assertJsonValidationErrors('override_fee');

    Sanctum::actingAs($this->manager);
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote, ['override_fee' => 500]))->assertUnprocessable()->assertJsonValidationErrors('override_reason');
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote, ['override_fee' => 500, 'override_reason' => 'Flight cancelled, goodwill']))
        ->assertCreated()->assertJsonPath('data.fee', 560);

    $reservation = DB::table('reservations')->find($id);

    expect($reservation->cancellation_fee_override_reason)->toBe('Flight cancelled, goodwill')
        ->and(json_decode(DB::table('reservation_changes')->value('related'), true))->toMatchArray(['quoted_fee' => '2500.00', 'override_reason' => 'Flight cancelled, goodwill']);
});

it('cancels only bookings not yet arrived, needs the permission, and keeps hotels apart', function () {
    $inHouse = cxlBooking(['status' => 'Checked In', 'check_in_date' => '2026-12-10']);
    $id = cxlBooking();
    $other = cxlBooking(['property_id' => $this->otherHotel->id]);
    $viewer = Access::userWith(['front_desk.view']);
    $viewer->properties()->attach($this->hotel);

    Sanctum::actingAs($this->desk);
    $this->getJson("{$this->base}/{$inHouse}/cancellation-quote")->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->getJson("{$this->base}/{$other}/cancellation-quote")->assertNotFound();
    $this->postJson("/api/properties/{$this->otherHotel->id}/reservations/{$other}/cancel", ['quote_token' => 'x', 'reason' => 'Other', 'requested_by' => 'x', 'channel' => 'Phone'])->assertForbidden();
    $this->postJson("{$this->base}/{$id}/cancel", ['quote_token' => 'x', 'reason' => 'Other', 'requested_by' => 'Lea', 'channel' => 'Phone'])->assertUnprocessable()->assertJsonValidationErrors('note');

    Sanctum::actingAs($viewer);
    $this->getJson("{$this->base}/{$id}/cancellation-quote")->assertOk();
    $this->postJson("{$this->base}/{$id}/cancel", ['quote_token' => 'x', 'reason' => 'Change of plans', 'requested_by' => 'Lea', 'channel' => 'Phone'])->assertForbidden();
});

it('protects the cancellation number with a unique index', function () {
    cxlBooking(['status' => 'Cancelled', 'cancellation_number' => 'CXL-SAME']);

    expect(fn () => cxlBooking(['status' => 'Cancelled', 'cancellation_number' => 'CXL-SAME']))->toThrow(QueryException::class);
});

it('shows the change history without payment references or identity numbers', function () {
    $id = cxlBooking(['check_in_date' => '2026-12-30']);
    DB::table('guests')->where('id', DB::table('reservations')->where('id', $id)->value('guest_id'))->update(['id_number' => 'P1234567']);
    Sanctum::actingAs($this->desk);
    $quote = $this->getJson("{$this->base}/{$id}/cancellation-quote")->json('data');
    $this->postJson("{$this->base}/{$id}/cancel", cxlRequest($quote, ['reason' => 'Other', 'note' => 'Booked twice by the agent']))->assertCreated();

    $history = $this->getJson("{$this->base}/{$id}/history")->assertOk()
        ->assertJsonPath('data.0.action', 'cancelled')
        ->assertJsonPath('data.0.note', 'Booked twice by the agent')
        ->assertJsonPath('data.0.by', $this->desk->name)
        ->json('data.0');

    expect(json_encode($history))->not->toContain('P1234567');
});
