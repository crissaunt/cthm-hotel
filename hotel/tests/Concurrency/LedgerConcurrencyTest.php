<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Reservations\Amendments;
use App\Support\Reservations\Cancellations;
use App\Support\Reservations\NoShows;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Access;
use Tests\Support\Finance;
use Tests\TestCase;

/*
 * Races between real, separate PostgreSQL connections. Each test commits its fixture, then starts competing worker
 * processes (tests/Concurrency/worker.php) that wait for the same instant and run at once.
 *
 * Runs only when asked, against an isolated database whose name ends in _test:
 *   CTHM_CONCURRENCY=1 DB_CONNECTION=pgsql DB_DATABASE=cthm_test ... vendor/bin/pest tests/Concurrency
 * The database is wiped with migrate:fresh before each test.
 */

uses(TestCase::class);

beforeEach(function () {
    if (getenv('CTHM_CONCURRENCY') !== '1' || DB::getDriverName() !== 'pgsql') {
        $this->markTestSkipped('Set CTHM_CONCURRENCY=1 and use an isolated PostgreSQL *_test database.');
    }

    if (! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
        throw new RuntimeException('Refusing to wipe a database whose name does not end in _test.');
    }

    Artisan::call('migrate:fresh', ['--force' => true]);

    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11', 'security_deposit_amount' => 5000]);
    $this->hotel->refresh();
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    Finance::taxCodes($this->hotel->id);
});

/**
 * A checked-in stay with an open folio, committed. Returns [reservation id, folio id].
 *
 * @return array{0: int, 1: int}
 */
function raceStay(array $stay = []): array
{
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ria', 'full_name' => 'Ria Lim', 'id_number' => 'P1234567', 'created_at' => now(), 'updated_at' => now()]);
    $roomId = DB::table('rooms')->insertGetId(['property_id' => test()->hotel->id, 'room_type_id' => test()->type->id, 'room_number' => (string) random_int(100, 999), 'floor' => '1', 'occupancy_status' => 'Occupied', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ria Lim',
        'status' => 'Checked In', 'room_type_id' => test()->type->id, 'room_id' => $roomId, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-13',
        'nights' => 3, 'adults' => 1, 'amount_before_tax' => 7500, 'tax_amount' => 900, 'amount_after_tax' => 8400, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ], $stay));
    app(Folios::class)->openMissing(test()->hotel, [$id]);

    return [$id, (int) DB::table('folios')->where('reservation_id', $id)->value('id')];
}

/**
 * Starts the workers together and returns their decoded outcomes in order.
 *
 * @param  list<array{0: string, 1: array<string, mixed>, 2?: float}>  $jobs  action, arguments, optional extra delay in seconds
 * @return list<array{ok: bool, result?: mixed, error?: string, ms: int}>
 */
function race(array $jobs): array
{
    $start = microtime(true) + 1.5;
    $processes = [];

    foreach ($jobs as [$action, $args]) {
        $delay = $jobs[count($processes)][2] ?? 0.0;
        $command = [PHP_BINARY, __DIR__.'/worker.php', $action, json_encode($args + ['property_id' => test()->hotel->id]), (string) ($start + $delay)];
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), getenv());
        $processes[] = [$process, $pipes];
    }

    $outcomes = [];

    foreach ($processes as [$process, $pipes]) {
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        proc_close($process);
        $decoded = json_decode((string) $out, true);
        $outcomes[] = is_array($decoded) ? $decoded : ['ok' => false, 'error' => trim($out."\n".$err), 'ms' => 0];
    }

    return $outcomes;
}

function successes(array $outcomes): int
{
    return count(array_filter($outcomes, fn (array $o): bool => $o['ok']));
}

it('lets only one of four simultaneous refunds spend the same overpayment', function () {
    [, $folio] = raceStay();
    DB::table('folio_payments')->insert(['folio_id' => $folio, 'posting_date' => '2026-12-11', 'payment_kind' => 'Payment', 'mode' => 'Cash', 'amount' => 1000, 'created_at' => now(), 'updated_at' => now()]);
    app(Folios::class)->recalculate($folio);

    $outcomes = race(array_map(fn (int $i) => ['refund', ['folio_id' => $folio, 'amount' => 1000, 'key' => "refund-{$i}"]], range(1, 4)));

    expect(successes($outcomes))->toBe(1)
        ->and(DB::table('folio_payments')->where('payment_kind', 'Refund')->count())->toBe(1)
        ->and(DB::table('folios')->where('id', $folio)->value('balance'))->toBe('0.00');
});

it('opens one folio per booking when the bills are opened four times at once', function () {
    foreach (range(1, 20) as $i) {
        raceStay();
    }
    DB::table('folios')->delete();

    $outcomes = race(array_fill(0, 4, ['open-folios', []]));

    expect(successes($outcomes))->toBe(4)
        ->and(DB::table('folios')->count())->toBe(20)
        ->and(DB::table('folios')->distinct()->count('reservation_id'))->toBe(20)
        ->and(DB::table('folios')->where('code', 'like', 'pending-%')->count())->toBe(0);
});

it('writes one payment when the same request key arrives four times at once', function () {
    [, $folio] = raceStay();

    $outcomes = race(array_fill(0, 4, ['payment', ['folio_id' => $folio, 'amount' => 750, 'key' => 'same-key']]));

    expect(successes($outcomes))->toBe(4)
        ->and(DB::table('folio_payments')->count())->toBe(1)
        ->and(DB::table('folios')->where('id', $folio)->value('payments_total'))->toBe('750.00');
});

it('undoes a payment only once when two corrections race', function () {
    [, $folio] = raceStay();
    $payment = DB::table('folio_payments')->insertGetId(['folio_id' => $folio, 'posting_date' => '2026-12-11', 'payment_kind' => 'Payment', 'mode' => 'Cash', 'amount' => 500, 'created_at' => now(), 'updated_at' => now()]);

    $outcomes = race([['reverse-payment', ['folio_id' => $folio, 'payment_id' => $payment]], ['reverse-payment', ['folio_id' => $folio, 'payment_id' => $payment]]]);

    expect(successes($outcomes))->toBe(1)
        ->and(DB::table('folio_payments')->where('reverses_payment_id', $payment)->count())->toBe(1);
});

it('lets simultaneous deposit applications and refunds spend no more than is held', function () {
    [$stay, $folio] = raceStay();
    DB::table('folio_charges')->insert(['folio_id' => $folio, 'posting_date' => '2026-12-11', 'charge_type' => 'Misc', 'entry_kind' => 'Charge', 'amount' => 10000, 'gst_amount' => 0, 'total' => 10000, 'created_at' => now(), 'updated_at' => now()]);
    app(Folios::class)->recalculate($folio);
    DB::transaction(function () use ($stay) {
        app(BusinessDate::class)->lockForPosting($this->hotel);
        app(Deposits::class)->collect($this->hotel, DB::table('reservations')->find($stay), 300000, ['mode' => 'Cash']);
    });

    $outcomes = race([
        ['deposit-apply', ['reservation_id' => $stay, 'amount' => 2000, 'key' => 'a1']],
        ['deposit-apply', ['reservation_id' => $stay, 'amount' => 2000, 'key' => 'a2']],
        ['deposit-refund', ['reservation_id' => $stay, 'amount' => 2000, 'key' => 'r1']],
        ['deposit-refund', ['reservation_id' => $stay, 'amount' => 2000, 'key' => 'r2']],
    ]);

    $held = (float) DB::table('security_deposit_transactions')->sum('amount');

    expect(successes($outcomes))->toBe(1)
        ->and($held)->toBe(1000.0)
        ->and((float) DB::table('security_deposits')->where('reservation_id', $stay)->value('balance'))->toBe(1000.0);
});

it('never checks a guest out while a deposit refund races it: either the refund lands first or check-out is refused', function () {
    // Complimentary, so check-out does not also wait for a room night.
    [$stay] = raceStay(['amount_before_tax' => 0, 'tax_amount' => 0, 'amount_after_tax' => 0]);
    DB::transaction(function () use ($stay) {
        app(BusinessDate::class)->lockForPosting($this->hotel);
        app(Deposits::class)->collect($this->hotel, DB::table('reservations')->find($stay), 100000, ['mode' => 'Cash']);
    });
    $user = Access::userWith(['front_desk.view']);
    $user->properties()->attach($this->hotel);
    $token = $user->createToken('race')->plainTextToken;

    $outcomes = race([
        ['deposit-refund', ['reservation_id' => $stay, 'amount' => 1000, 'key' => 'r']],
        ['check-out', ['reservation_id' => $stay, 'user_id' => $user->id, 'token' => $token]],
    ]);

    $status = DB::table('reservations')->where('id', $stay)->value('status');
    $held = (float) DB::table('security_deposit_transactions')->sum('amount');

    expect($outcomes[0]['ok'])->toBeTrue()
        ->and($status === 'Checked Out' ? $held : 0.0)->toBe(0.0);
});

it('makes a payment that arrives during the night audit wait for it and land on the new business date', function () {
    [, $folio] = raceStay();
    $auditor = User::factory()->create();

    $outcomes = race([
        ['night-audit', ['user_id' => $auditor->id, 'date' => '2026-12-11']],
        ['payment', ['folio_id' => $folio, 'amount' => 100, 'key' => 'during-audit'], 0.05],
    ]);

    expect($outcomes[0]['ok'])->toBeTrue($outcomes[0]['error'] ?? '');

    $payment = DB::table('folio_payments')->where('idempotency_key', 'during-audit')->first();
    $roomNight = DB::table('folio_charges')->where('charge_type', 'Room')->where('folio_id', $folio)->first();

    expect($outcomes[1]['ok'])->toBeTrue()
        ->and(DB::table('properties')->where('id', $this->hotel->id)->value('business_date'))->toStartWith('2026-12-12')
        // The room night of the closed day is on the folio, posted through the ledger at the booked tax.
        ->and($roomNight)->not->toBeNull()
        ->and($roomNight->posting_date)->toBe('2026-12-11')
        ->and((float) $roomNight->gst_rate)->toBe(12.0)
        // The payment either finished before the audit locked the day, or waited and took the new date.
        ->and($payment->posting_date)->toBeIn(['2026-12-11', '2026-12-12']);

    if ($payment->posting_date === '2026-12-11') {
        expect(DB::table('night_audit_runs')->value('created_at') >= $payment->created_at)->toBeTrue();
    }
});

it('holds a posting until the day closes, so it cannot slip into a day the audit already totalled', function () {
    [, $folio] = raceStay();
    $auditor = User::factory()->create();

    $outcomes = race([
        ['hold-close', ['user_id' => $auditor->id]],
        ['payment', ['folio_id' => $folio, 'amount' => 100, 'key' => 'late'], 0.3],
    ]);

    expect(successes($outcomes))->toBe(2)
        ->and($outcomes[1]['ms'])->toBeGreaterThan(500)
        ->and(DB::table('folio_payments')->where('idempotency_key', 'late')->value('posting_date'))->toBe('2026-12-12');
});

/**
 * A confirmed booking arriving today with a clean room assigned, committed. Returns [reservation id, quote token].
 *
 * @return array{0: int, 1: string}
 */
function raceBooking(): array
{
    DB::table('transaction_codes')->insert(['code' => 'T-CXL', 'description' => 'Cancellation', 'property_id' => test()->hotel->id, 'txn_type' => 'Revenue', 'charge_type' => 'Cancellation Fee', 'default_tax_rate' => 12, 'tax_inclusive' => false, 'is_alcohol' => false, 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('properties')->where('id', test()->hotel->id)->update(['free_cancel_days' => 2, 'cancellation_fee' => 'First Night']);
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ria', 'full_name' => 'Ria Lim', 'id_number' => 'P1234567', 'created_at' => now(), 'updated_at' => now()]);
    $roomId = DB::table('rooms')->insertGetId(['property_id' => test()->hotel->id, 'room_type_id' => test()->type->id, 'room_number' => (string) random_int(100, 999), 'floor' => '1', 'occupancy_status' => 'Vacant', 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId([
        'code' => 'RES-'.str()->random(8), 'property_id' => test()->hotel->id, 'guest_id' => $guestId, 'guest_name' => 'Ria Lim',
        'status' => 'Confirmed', 'room_type_id' => test()->type->id, 'room_id' => $roomId, 'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13',
        'nights' => 2, 'adults' => 1, 'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    return [$id, app(Cancellations::class)->quote(test()->hotel, $id)['quote_token']];
}

it('lets a cancellation and a check-in of the same booking race: exactly one wins, and a cancelled booking is never in house', function () {
    [$id, $token] = raceBooking();
    $desk = Access::userWith(['front_desk.view']);
    $desk->properties()->attach($this->hotel);

    $outcomes = race([
        ['cancel', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'c1']],
        ['post', ['path' => "/api/properties/{$this->hotel->id}/reservations/{$id}/check-in", 'token' => $desk->createToken('race')->plainTextToken]],
    ]);

    $status = DB::table('reservations')->where('id', $id)->value('status');
    $fees = DB::table('folio_charges')->where('charge_type', 'Cancellation Fee')->count();

    expect(successes($outcomes))->toBe(1, json_encode($outcomes))
        ->and($status)->toBe($outcomes[0]['ok'] ? 'Cancelled' : 'Checked In')
        ->and($fees)->toBe($status === 'Cancelled' ? 1 : 0);
});

it('cancels once and posts one charge when two cancellations of the same booking race', function () {
    [$id, $token] = raceBooking();

    $outcomes = race([
        ['cancel', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'a']],
        ['cancel', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'b']],
        ['cancel', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'a']],
    ]);

    expect(DB::table('folio_charges')->where('charge_type', 'Cancellation Fee')->count())->toBe(1)
        ->and(DB::table('reservation_changes')->count())->toBe(1)
        ->and(successes($outcomes))->toBeGreaterThanOrEqual(1);
});

it('makes a cancellation that arrives during the day close wait, then refuses its quote from the closed day', function () {
    [$id, $token] = raceBooking();
    DB::table('reservations')->where('id', $id)->update(['check_in_date' => '2026-12-13', 'check_out_date' => '2026-12-15']);
    $token = app(Cancellations::class)->quote($this->hotel, $id)['quote_token'];
    $auditor = User::factory()->create();

    $outcomes = race([
        ['hold-close', ['user_id' => $auditor->id]],
        ['cancel', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'late'], 0.3],
    ]);

    // Quoted free on 11 Dec (two days out); after the close it is one day out and the first night is due.
    expect($outcomes[0]['ok'])->toBeTrue()
        ->and($outcomes[1]['ok'])->toBeFalse()
        ->and($outcomes[1]['ms'])->toBeGreaterThan(500)
        ->and($outcomes[1]['error'])->toContain('changed since it was shown')
        ->and(DB::table('reservations')->where('id', $id)->value('status'))->toBe('Confirmed');
});

it('lets only one of two amendments made from the same revision through', function () {
    [$id] = raceBooking();
    DB::table('room_types')->where('id', $this->type->id)->update(['tax_percent' => 12]);
    $amendments = app(Amendments::class);
    $longer = ['check_out_date' => '2026-12-14'];
    $more = ['adults' => 2];

    $outcomes = race([
        ['amend', ['reservation_id' => $id, 'changes' => $longer, 'quote' => $amendments->quote($this->hotel, $id, $longer), 'key' => 'x']],
        ['amend', ['reservation_id' => $id, 'changes' => $more, 'quote' => $amendments->quote($this->hotel, $id, $more), 'key' => 'y']],
    ]);

    $row = DB::table('reservations')->find($id);
    $loser = collect($outcomes)->firstWhere('ok', false);

    expect(successes($outcomes))->toBe(1, json_encode($outcomes))
        ->and((int) $row->revision)->toBe(1)
        ->and(DB::table('reservation_changes')->where('action', 'amended')->count())->toBe(1)
        ->and($loser['error'])->toContain('changed this booking after you opened it')
        // Exactly one of the two changes is in the booking, never both.
        ->and(((string) $row->check_out_date === '2026-12-14') xor ((int) $row->adults === 2))->toBeTrue();
});

it('keeps an in-house extension and the night audit consistent when they race', function () {
    [$id, $folio] = raceStay();
    DB::table('room_types')->where('id', $this->type->id)->update(['tax_percent' => 12]);
    $auditor = User::factory()->create();
    $changes = ['check_out_date' => '2026-12-14'];
    $quote = app(Amendments::class)->quote($this->hotel, $id, $changes);

    $outcomes = race([
        ['night-audit', ['user_id' => $auditor->id, 'date' => '2026-12-11']],
        ['amend', ['reservation_id' => $id, 'changes' => $changes, 'quote' => $quote, 'key' => 'ext'], 0.01],
    ]);

    expect($outcomes[0]['ok'])->toBeTrue($outcomes[0]['error'] ?? '');

    $row = DB::table('reservations')->find($id);
    $night = DB::table('folio_charges')->where('folio_id', $folio)->where('charge_type', 'Room')->where('stay_date', '2026-12-11')->sole();

    if ($outcomes[1]['ok']) {
        // The extension landed first: the audit posted the night at the rate the amendment stored.
        $rate = DB::table('reservation_night_rates')->where('reservation_id', $id)->where('stay_date', '2026-12-11')->value('rate');
        expect((string) $row->check_out_date)->toStartWith('2026-12-14')
            ->and((float) $night->amount)->toBe((float) $rate);
    } else {
        // The audit closed the day first: the quote from the old day is refused and the stay is unchanged.
        expect($outcomes[1]['error'])->toContain('changed since the quote')
            ->and((string) $row->check_out_date)->toStartWith('2026-12-13');
    }
});

it('lets a no-show and a check-in of the same booking race: exactly one wins', function () {
    [$id] = raceBooking();
    $desk = Access::userWith(['front_desk.view']);
    $desk->properties()->attach($this->hotel);

    $outcomes = race([
        ['no-show', ['reservation_id' => $id, 'key' => 'n1']],
        ['post', ['path' => "/api/properties/{$this->hotel->id}/reservations/{$id}/check-in", 'token' => $desk->createToken('race')->plainTextToken]],
    ]);

    expect(successes($outcomes))->toBe(1, json_encode($outcomes))
        ->and(DB::table('reservations')->where('id', $id)->value('status'))->toBe($outcomes[0]['ok'] ? 'No Show' : 'Checked In');
});

it('posts one no-show charge when two no-shows of a guaranteed booking race', function () {
    [$id] = raceBooking();
    DB::table('transaction_codes')->insert(['code' => 'T-NS', 'description' => 'No-show', 'property_id' => $this->hotel->id, 'txn_type' => 'Revenue', 'charge_type' => 'No-show Fee', 'default_tax_rate' => 12, 'tax_inclusive' => false, 'is_alcohol' => false, 'disabled' => false, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('reservations')->where('id', $id)->update(['guarantee_type' => 'Card pre-authorisation', 'guarantee_reference' => 'AUTH 55']);
    $token = app(NoShows::class)->quote($this->hotel, $id)['quote_token'];

    $outcomes = race([
        ['no-show', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'a']],
        ['no-show', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'b']],
        ['no-show', ['reservation_id' => $id, 'quote_token' => $token, 'key' => 'a']],
    ]);

    expect(DB::table('folio_charges')->where('charge_type', 'No-show Fee')->count())->toBe(1)
        ->and(DB::table('reservation_changes')->where('action', 'no_show')->count())->toBe(1)
        ->and(successes($outcomes))->toBeGreaterThanOrEqual(1);
});
