<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use Illuminate\Support\Facades\DB;
use Tests\Support\Access;
use Tests\Support\Finance;

/** A front desk page must not ask the database again for every row it shows. */
beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    $this->hotel->forceFill(['business_date' => '2026-12-11'])->save();
    Finance::taxCodes($this->hotel->id);
    $this->user = Access::userWith(['front_desk.view', 'folio.post', 'night_audit.close', 'business_date.view']);
    $this->user->properties()->attach($this->hotel);
    $this->url = "/api/properties/{$this->hotel->id}";
    $this->number = 0;
});

/** One more room type, room, company, guest in house, guest due today who waits for a room, and waitlist entry. */
function qcGrow(): void
{
    $test = test();
    $n = ++$test->number;
    $stamps = ['created_at' => now(), 'updated_at' => now()];
    $type = RoomType::forceCreate(['property_id' => $test->hotel->id, 'room_type_code' => "T{$n}", 'room_type_name' => "Type {$n}", 'base_price' => 2500])->id;
    $company = DB::table('corporate_accounts')->insertGetId(['company_name' => "Company {$n}", 'credit_allowed' => true, 'disabled' => false, ...$stamps]);
    $guest = DB::table('guests')->insertGetId(['code' => "G-{$n}", 'first_name' => "Guest {$n}", 'full_name' => "Guest {$n}", ...$stamps]);
    $room = fn (string $number, string $occupancy, string $state): int => DB::table('rooms')->insertGetId([
        'property_id' => $test->hotel->id, 'room_type_id' => $type, 'room_number' => $number, 'occupancy_status' => $occupancy, 'housekeeping_status' => $state, ...$stamps,
    ]);
    $stay = fn (string $code, array $with): int => DB::table('reservations')->insertGetId($with + [
        'code' => "{$code}-{$n}", 'property_id' => $test->hotel->id, 'guest_id' => $guest, 'guest_name' => "Guest {$n}", 'room_type_id' => $type,
        'check_in_date' => '2026-12-11', 'check_out_date' => '2026-12-13', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0, ...$stamps,
    ]);
    $room("{$n}1", 'Vacant', 'Clean');
    $inHouse = $stay('IN', ['status' => 'Checked In', 'room_id' => $room("{$n}2", 'Occupied', 'Clean')]);
    $due = $stay('DUE', ['status' => 'Confirmed', 'room_id' => $room("{$n}3", 'Vacant', 'Dirty'), 'queued_at' => now()]);
    $stay('WAIT', ['status' => 'Waitlist', 'room_id' => null]);

    app(Folios::class)->openMissing($test->hotel, [$inHouse, $due]);
    DB::table('folios')->whereIn('reservation_id', [$inHouse, $due])->update(['billed_company_id' => $company, 'billed_to_guest' => false]);
}

/** @return array{int, mixed} how many queries the request took, and its answer */
function qcRequest(string $method, string $path, array $body = []): array
{
    $token = test()->user->createToken('test')->plainTextToken;
    app('auth')->forgetGuards();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $response = test()->withToken($token)->json($method, test()->url.$path, $body)->assertSuccessful();
    $count = count(DB::getQueryLog());
    DB::disableQueryLog();

    return [$count, $response->json('data')];
}

it('takes the same number of queries however many rows there are', function (string $path) {
    qcGrow();
    [$few] = qcRequest('GET', $path);

    foreach (range(1, 4) as $ignored) {
        qcGrow();
    }

    [$many, $data] = qcRequest('GET', $path);

    expect($many)->toBe($few)->and($data)->not->toBeEmpty();
})->with([
    'bookings' => '/reservations',
    'arriving' => '/reservations?arriving=1',
    'guests in hotel' => '/in-house',
    'arrival queue' => '/arrival-queue',
    'waitlist' => '/waitlist',
    'bills' => '/folios',
    'guest history' => '/guests',
    'companies and agents' => '/billing-accounts',
    'room plan and calendar' => '/inventory?days=15',
    'availability' => '/availability?check_in_date=2026-12-11&check_out_date=2026-12-13&adults=1',
    'end of day checks' => '/night-audit/checks',
]);

it('shows the same money on a list as on the bill of each guest', function () {
    qcGrow();
    qcGrow();
    $folio = DB::table('folios')->join('reservations', 'reservations.id', '=', 'folios.reservation_id')->where('reservations.code', 'IN-1')->first(['folios.id', 'reservations.id as stay']);
    DB::transaction(function () use ($folio): void {
        $ledger = app(Ledger::class);
        $open = $ledger->lockFolio($this->hotel, (int) $folio->id);
        $ledger->postCharge($this->hotel, $open, 'Room', 'Room night', 280000, ['fixed_tax' => ['rate_micros' => 0, 'net' => 280000, 'tax' => 0]]);
        $ledger->postCharge($this->hotel, $open, 'Laundry', 'Shirts', 10000);
    });

    $lists = qcRequest('GET', '/in-house')[1];
    $rows = collect([...$lists['arrivals'], ...$lists['in_house']])->keyBy('id');
    $owed = qcRequest('GET', "/reservations/{$folio->stay}")[1]['payer']['guest_owes'];

    // The company pays the room; only the laundry is the guest's.
    expect((float) $rows[$folio->stay]['balance'])->toBe((float) $owed)->and((float) $owed)->toBeLessThan(2800.0)->toBeGreaterThan(0.0);
});

it('closes the day with the same number of queries for one guest or five', function () {
    $close = function (int $guests): int {
        foreach (range(1, $guests) as $ignored) {
            qcGrow();
        }

        DB::table('reservations')->whereIn('status', ['Confirmed', 'Waitlist'])->update(['status' => 'Cancelled']);
        DB::table('reservations')->where('status', 'Checked In')->update(['check_out_date' => '2026-12-20', 'nights' => 9]);
        $date = substr((string) DB::table('properties')->where('id', $this->hotel->id)->value('business_date'), 0, 10);
        [$count, $data] = qcRequest('POST', '/night-audit/close', ['business_date' => $date]);

        expect($data['room_nights'])->toBe($this->number);

        return $count;
    };

    expect($close(1))->toBe($close(4));

    $totals = DB::table('folios')->join('reservations', 'reservations.id', '=', 'folios.reservation_id')->where('reservations.code', 'like', 'IN-%')->orderBy('folios.id')->pluck('folios.grand_total')->map(fn (mixed $total): float => (float) $total);

    // 5,600 over nine nights: 555.56 and 66.67 tax. The first guest stayed both nights.
    expect($totals->all())->toBe([1244.46, 622.23, 622.23, 622.23, 622.23]);
});

it('gives many rooms at once with the same number of queries as one', function () {
    foreach (range(1, 5) as $ignored) {
        qcGrow();
    }

    $free = fn (int $n): array => [
        'reservation_id' => DB::table('reservations')->where('code', "DUE-{$n}")->value('id'),
        'room_id' => DB::table('rooms')->where('room_number', "{$n}1")->value('id'),
    ];

    [$one] = qcRequest('POST', '/reservations/room-assignments', ['assignments' => [$free(1)]]);
    [$many] = qcRequest('POST', '/reservations/room-assignments', ['assignments' => array_map($free, [2, 3, 4, 5])]);

    expect($many)->toBe($one)
        ->and(DB::table('reservations')->where('code', 'DUE-4')->value('room_id'))->toEqual($free(4)['room_id']);
});

it('refuses one room for two guests in the same request', function () {
    qcGrow();
    $first = DB::table('reservations')->where('code', 'DUE-1')->first();
    $second = DB::table('reservations')->insertGetId(['code' => 'DUE-X', 'room_id' => null] + collect((array) $first)->except(['id'])->all());
    $room = DB::table('rooms')->where('room_number', '11')->value('id');

    $this->actingAs($this->user, 'sanctum')->postJson("{$this->url}/reservations/room-assignments", ['assignments' => [
        ['reservation_id' => $first->id, 'room_id' => $room],
        ['reservation_id' => $second, 'room_id' => $room],
    ]])->assertUnprocessable()->assertJsonValidationErrors('assignments.1.room_id');

    expect((int) DB::table('reservations')->where('id', $first->id)->value('room_id'))->toBe((int) $first->room_id);
});

it('checks the sign-in, the permissions and the hotel with two queries', function () {
    [$count] = qcRequest('GET', '/business-date');

    expect($count)->toBe(2);
});

it('notices a cancelled token, a removed role, a removed hotel and a switched-off account on the next request', function (Closure $change, int $status) {
    $token = $this->user->createToken('test')->plainTextToken;
    $ask = function () use ($token): int {
        app('auth')->forgetGuards();

        return $this->withToken($token)->getJson("{$this->url}/in-house")->getStatusCode();
    };

    expect($ask())->toBe(200);
    $change($this->user);
    expect($ask())->toBe($status);
})->with([
    'token' => [fn (User $user) => $user->tokens()->delete(), 401],
    'role' => [fn (User $user) => $user->roles()->detach(), 403],
    'hotel' => [fn (User $user) => $user->properties()->detach(), 403],
    'account' => [fn (User $user) => $user->forceFill(['is_active' => false])->save(), 403],
]);

it('refuses a token with the wrong secret', function () {
    $id = strtok($this->user->createToken('test')->plainTextToken, '|');

    $this->withToken("{$id}|".str_repeat('a', 48))->getJson("{$this->url}/in-house")->assertUnauthorized();
});

it('names the hotels in the sign-in answer', function () {
    $user = Access::userWith(['front_desk.view', 'properties.view']);
    $user->forceFill(['password' => 'secret-password'])->save();
    $user->properties()->attach($this->hotel);

    $answer = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'secret-password'])->assertCreated();
    app('auth')->forgetGuards();
    $listed = $this->withToken($answer->json('token'))->getJson('/api/properties')->assertOk()->json('data');

    expect($answer->json('properties'))->toBe($listed)->and($listed)->toHaveCount(1);
});
