<?php

/*
 * One competing request for the PostgreSQL concurrency tests. Boots the app against the same isolated test database
 * as the test that started it, waits for the shared start time, runs one action, and prints the outcome as JSON.
 *
 * Usage: php worker.php <action> <json arguments> <start unix time with microseconds>
 */

use App\Models\Property;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Money;
use App\Support\NightAudit;
use App\Support\Reservations\Amendments;
use App\Support\Reservations\Cancellations;
use App\Support\Reservations\NoShows;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[$script, $action, $json, $startAt] = $argv;
$args = json_decode($json, true);

if (DB::getDriverName() !== 'pgsql' || ! str_ends_with((string) DB::connection()->getDatabaseName(), '_test')) {
    fwrite(STDERR, "Refusing to run outside an isolated *_test PostgreSQL database.\n");
    exit(2);
}

DB::connection()->getPdo();
while (microtime(true) < (float) $startAt) {
    usleep(200);
}

$began = microtime(true);
$property = Property::query()->findOrFail($args['property_id']);
$dates = app(BusinessDate::class);
$ledger = app(Ledger::class);
$deposits = app(Deposits::class);

try {
    $result = match ($action) {
        'open-folios' => app(Folios::class)->openMissing($property),
        'refund' => DB::transaction(function () use ($property, $dates, $ledger, $args) {
            $dates->lockForPosting($property);
            $folio = $ledger->lockOpenFolio($property, $args['folio_id']);

            return $ledger->refund($property, $folio, 'Cash', Money::cents($args['amount']), null, 'race', $args['key'] ?? null, null);
        }),
        'payment' => DB::transaction(function () use ($property, $dates, $ledger, $args) {
            $dates->lockForPosting($property);
            $folio = $ledger->lockOpenFolio($property, $args['folio_id']);

            return $ledger->recordPayment($property, $folio, 'Payment', 'Cash', Money::cents($args['amount']), null, $args['key'] ?? null, null);
        }),
        'reverse-payment' => DB::transaction(function () use ($property, $dates, $ledger, $args) {
            $dates->lockForPosting($property);
            $folio = $ledger->lockOpenFolio($property, $args['folio_id']);

            return $ledger->reversePayment($property, $folio, $args['payment_id'], 'race', null);
        }),
        'deposit-apply' => DB::transaction(function () use ($property, $dates, $deposits, $args) {
            $dates->lockForPosting($property);
            $stay = DB::table('reservations')->where('id', $args['reservation_id'])->first();

            return $deposits->apply($property, $stay, Money::cents($args['amount']), ['reason' => 'race', 'key' => $args['key'] ?? null]);
        }),
        'deposit-refund' => DB::transaction(function () use ($property, $dates, $deposits, $args) {
            $dates->lockForPosting($property);
            $stay = DB::table('reservations')->where('id', $args['reservation_id'])->first();

            return $deposits->refund($property, $stay, Money::cents($args['amount']), ['mode' => 'Cash', 'reason' => 'race', 'key' => $args['key'] ?? null]);
        }),
        'check-out' => (function () use ($args) {
            $user = User::query()->findOrFail($args['user_id']);
            $response = app()->handle(Request::create("/api/properties/{$args['property_id']}/reservations/{$args['reservation_id']}/check-out", 'POST', server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$args['token'],
            ]));

            if ($response->getStatusCode() !== 200) {
                throw new RuntimeException('check-out '.$response->getStatusCode().': '.$response->getContent());
            }

            return 'checked out';
        })(),
        'cancel' => app(Cancellations::class)->cancel($property, $args['reservation_id'], [
            'quote_token' => $args['quote_token'], 'reason' => 'Change of plans', 'requested_by' => 'race', 'channel' => 'Phone', 'key' => $args['key'] ?? null,
        ], null)['result']['cancellation_number'],
        'amend' => app(Amendments::class)->amend($property, $args['reservation_id'], $args['changes'], [
            'revision' => $args['quote']['revision'], 'expected_total' => $args['quote']['proposed']['total'], 'quote_token' => $args['quote']['quote_token'],
            'reason' => 'Guest request', 'requested_by' => 'race', 'channel' => 'Phone', 'key' => $args['key'] ?? null,
        ], null)['result']['revision'],
        'no-show' => app(NoShows::class)->mark($property, $args['reservation_id'], ['quote_token' => $args['quote_token'] ?? null, 'key' => $args['key'] ?? null], null)['fee'],
        'post' => (function () use ($args) {
            $response = app()->handle(Request::create($args['path'], 'POST', $args['body'] ?? [], server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.$args['token'],
            ]));

            if ($response->getStatusCode() >= 300) {
                throw new RuntimeException('POST '.$response->getStatusCode().': '.mb_substr((string) $response->getContent(), 0, 200));
            }

            return $response->getStatusCode();
        })(),
        // Holds the night audit's exclusive lock for a second, then rolls the date, as the audit's close step does.
        'hold-close' => DB::transaction(function () use ($property, $dates, $args) {
            $dates->lockForClose($property);
            usleep(1_000_000);

            return $dates->advance($property, User::query()->findOrFail($args['user_id']))->toDateString();
        }),
        'night-audit' => app(NightAudit::class)->close($property, User::query()->findOrFail($args['user_id']), $args['date']),
        default => throw new InvalidArgumentException("Unknown action {$action}"),
    };

    echo json_encode(['ok' => true, 'result' => $result, 'ms' => (int) ((microtime(true) - $began) * 1000)]);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'error' => $e::class.': '.mb_substr($e->getMessage(), 0, 300), 'ms' => (int) ((microtime(true) - $began) * 1000)]);
}
