<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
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
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => 'Ria', 'full_name' => 'Ria Lim', 'created_at' => now(), 'updated_at' => now()]);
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
    [$stay] = raceStay();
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
