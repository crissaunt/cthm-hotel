<?php

use App\Models\Property;
use App\Models\RoomType;
use App\Support\Housekeeping;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    // 7:00 in the morning, hotel time: the early guest is at the desk and room 201's guest leaves at about 9:00.
    $this->travelTo(CarbonImmutable::parse('2026-12-16 07:00', 'Asia/Manila'));

    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-16', 'timezone' => 'Asia/Manila']);
    $this->hotel->refresh();

    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);

    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $this->room201 = aqRoom('201', 'Clean');
    $this->room202 = aqRoom('202', 'Clean');

    // Last night's guest is still in room 201 and checks out this morning.
    $this->departing = aqStay(['guest_name' => 'Leaving Guest', 'status' => 'Checked In', 'room_id' => $this->room201, 'check_in_date' => '2026-12-14', 'check_out_date' => '2026-12-16']);
    DB::table('rooms')->where('id', $this->room201)->update(['occupancy_status' => 'Occupied']);

    // Today's guest, booked into room 201, arrives early.
    $this->arriving = aqStay(['guest_name' => 'Juan Dela Cruz', 'room_id' => $this->room201]);
});

function aqRoom(string $number, string $housekeepingStatus): int
{
    return DB::table('rooms')->insertGetId([
        'property_id' => test()->hotel->id,
        'room_number' => $number,
        'room_type_id' => test()->type->id,
        'housekeeping_status' => $housekeepingStatus,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * A two-night stay from today, Confirmed unless the attributes say otherwise.
 *
 * @param  array<string, mixed>  $attributes
 */
function aqStay(array $attributes, bool $vip = false): int
{
    $name = $attributes['guest_name'] ?? 'Guest';
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-'.str()->random(8), 'first_name' => $name, 'full_name' => $name, 'id_number' => 'P1234567', 'vip' => $vip, 'created_at' => now(), 'updated_at' => now()]);

    return DB::table('reservations')->insertGetId(array_merge([
        'code' => 'RES-'.str()->random(8),
        'property_id' => test()->hotel->id,
        'guest_id' => $guestId,
        'guest_name' => $name,
        'status' => 'Confirmed',
        'source' => 'Manual',
        'booking_type' => 'Individual',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-16',
        'check_out_date' => '2026-12-18',
        'nights' => 2,
        'adults' => 1,
        'amount_before_tax' => 5000,
        'tax_amount' => 0,
        'amount_after_tax' => 5000,
        'advance_paid' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ], $attributes));
}

function aqUrl(string $path = ''): string
{
    return '/api/properties/'.test()->hotel->id.$path;
}

it('queues an early guest while the last guest is still in the room', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"), [
        'expected_ready' => '10:00',
        'contact' => '0917 555 0101',
        'note' => 'Luggage tag 14, waiting in the lobby cafe',
    ])->assertCreated();

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertOk()
        ->assertJsonPath('data.tiles.todays_arrivals', 1)
        ->assertJsonPath('data.tiles.waiting', 1)
        ->assertJsonPath('data.tiles.ready', 0)
        ->assertJsonCount(1, 'data.queue')
        ->assertJsonPath('data.queue.0.guest', 'Juan Dela Cruz')
        ->assertJsonPath('data.queue.0.room', '201')
        ->assertJsonPath('data.queue.0.room_code', 'OC')
        ->assertJsonPath('data.queue.0.queue_status', 'Room Pending')
        ->assertJsonPath('data.queue.0.contact', '0917 555 0101')
        ->assertJsonPath('data.queue.0.other_ready_rooms.0.number', '202')
        ->assertJsonCount(0, 'data.expected');

    // The booking is queued, not changed: no new reservation and the status stays Confirmed.
    expect(DB::table('reservations')->where('id', $this->arriving)->value('status'))->toBe('Confirmed');
    expect(DB::table('reservations')->count())->toBe(2);
});

it('follows the room from occupied to vacant dirty, cleaning and ready, and check-in ends the queue entry', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))->assertCreated();

    // 9:00: the last guest checks out and the room is vacant dirty.
    DB::table('reservations')->where('id', $this->departing)->update(['status' => 'Checked Out']);
    DB::table('rooms')->where('id', $this->room201)->update(['occupancy_status' => 'Vacant', 'housekeeping_status' => 'Dirty']);
    $taskId = Housekeeping::queueCheckoutClean($this->hotel->id, $this->room201, $this->departing);

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonPath('data.queue.0.room_code', 'VD')
        ->assertJsonPath('data.queue.0.room_state', 'dirty')
        ->assertJsonPath('data.queue.0.cleaning_task.priority', 'Urgent')
        ->assertJsonPath('data.tiles.being_cleaned', 1);

    // Housekeeping starts the clean.
    DB::table('housekeeping_tasks')->where('id', $taskId)->update(['status' => 'In Progress']);
    $this->getJson(aqUrl('/arrival-queue'))->assertJsonPath('data.queue.0.room_state', 'cleaning');

    // 10:00: housekeeping confirms the room.
    DB::table('housekeeping_tasks')->where('id', $taskId)->update(['status' => 'Completed']);
    DB::table('rooms')->where('id', $this->room201)->update(['housekeeping_status' => 'Inspected']);

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonPath('data.queue.0.room_code', 'VC')
        ->assertJsonPath('data.queue.0.queue_status', 'Ready for Check-in')
        ->assertJsonPath('data.tiles.ready', 1)
        ->assertJsonPath('data.queue.0.other_ready_rooms', []);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/check-in"))->assertOk();

    expect(DB::table('reservations')->where('id', $this->arriving)->value('queue_ended_at'))->not->toBeNull();
    $this->getJson(aqUrl('/arrival-queue'))->assertJsonCount(0, 'data.queue');
});

it('shows a guest without a room as arrived and waiting', function () {
    Sanctum::actingAs($this->desk);

    $noRoom = aqStay(['guest_name' => 'Maria Santos']);

    $this->postJson(aqUrl("/reservations/{$noRoom}/arrival-queue"))->assertCreated();

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonPath('data.queue.0.queue_status', 'Arrived – Waiting')
        ->assertJsonPath('data.queue.0.room_code', null);
});

it('puts rushed guests first, then VIPs, then the earliest arrivals', function () {
    Sanctum::actingAs($this->desk);

    $vip = aqStay(['guest_name' => 'Pedro Reyes'], vip: true);
    $later = aqStay(['guest_name' => 'Ana Cruz']);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))->assertCreated();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 07:30', 'Asia/Manila'));
    $this->postJson(aqUrl("/reservations/{$vip}/arrival-queue"))->assertCreated();
    $this->travelTo(CarbonImmutable::parse('2026-12-16 08:00', 'Asia/Manila'));
    $this->postJson(aqUrl("/reservations/{$later}/arrival-queue"))->assertCreated();

    expect($this->getJson(aqUrl('/arrival-queue'))->json('data.queue.*.guest'))->toBe(['Pedro Reyes', 'Juan Dela Cruz', 'Ana Cruz']);

    $this->patchJson(aqUrl("/reservations/{$later}/arrival-queue"), ['rush' => true])->assertOk();

    expect($this->getJson(aqUrl('/arrival-queue'))->json('data.queue.*.guest'))->toBe(['Ana Cruz', 'Pedro Reyes', 'Juan Dela Cruz']);
});

it('makes an open clean urgent, or creates one for a vacant dirty room, when a guest joins the queue', function () {
    Sanctum::actingAs($this->desk);

    DB::table('reservations')->where('id', $this->departing)->update(['status' => 'Checked Out']);
    DB::table('rooms')->where('id', $this->room201)->update(['occupancy_status' => 'Vacant', 'housekeeping_status' => 'Dirty']);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))->assertCreated();

    expect(DB::table('housekeeping_tasks')->where('room_id', $this->room201)->pluck('priority')->all())->toBe(['Urgent']);

    $other = aqStay(['guest_name' => 'Second Guest', 'room_id' => $this->room202]);
    DB::table('rooms')->where('id', $this->room202)->update(['housekeeping_status' => 'Dirty']);
    Housekeeping::createTask($this->hotel->id, $this->room202, 'Checkout Clean', 'Medium');

    $this->postJson(aqUrl("/reservations/{$other}/arrival-queue"))->assertCreated();

    expect(DB::table('housekeeping_tasks')->where('room_id', $this->room202)->pluck('priority')->all())->toBe(['Urgent']);
});

it('only queues a confirmed guest arriving today, once, with an expected time still to come', function () {
    Sanctum::actingAs($this->desk);

    $tomorrow = aqStay(['guest_name' => 'Tomorrow Guest', 'check_in_date' => '2026-12-17', 'check_out_date' => '2026-12-18']);

    $this->postJson(aqUrl("/reservations/{$tomorrow}/arrival-queue"))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['check_in_date']);

    $this->postJson(aqUrl("/reservations/{$this->departing}/arrival-queue"))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"), ['expected_ready' => '06:00'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['expected_ready']);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))->assertCreated();

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['status']);
});

it('flags the expected time once it passes and takes the guest out of the queue', function () {
    Sanctum::actingAs($this->desk);

    $this->postJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"), ['expected_ready' => '09:00'])->assertCreated();

    $this->travelTo(CarbonImmutable::parse('2026-12-16 09:20', 'Asia/Manila'));

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonPath('data.queue.0.overdue', true)
        ->assertJsonPath('data.queue.0.waited_minutes', 140);

    // Moving the guest to the top changes only that, so the passed expected time stays as it was.
    $this->patchJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"), ['rush' => true])->assertOk();

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonPath('data.queue.0.rush', true)
        ->assertJsonPath('data.queue.0.overdue', true);

    $this->deleteJson(aqUrl("/reservations/{$this->arriving}/arrival-queue"))->assertOk();

    $this->getJson(aqUrl('/arrival-queue'))
        ->assertJsonCount(0, 'data.queue')
        ->assertJsonPath('data.expected.0.guest', 'Juan Dela Cruz');
});

it('does not open another hotel\'s queue', function () {
    Sanctum::actingAs($this->desk);

    $other = Property::create(Access::propertyPayload(['property_name' => 'Bohol Bay Resort', 'short_code' => 'BBR']));

    $this->getJson("/api/properties/{$other->id}/arrival-queue")->assertForbidden();
});
