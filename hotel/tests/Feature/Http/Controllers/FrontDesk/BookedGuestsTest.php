<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500, 'adults_capacity' => 2, 'children_capacity' => 1]);
    $this->room = DB::table('rooms')->insertGetId(['property_id' => $this->hotel->id, 'room_number' => '101', 'room_type_id' => $this->type->id, 'housekeeping_status' => 'Clean', 'created_at' => now(), 'updated_at' => now()]);
    $this->base = "/api/properties/{$this->hotel->id}";

    $desk = Access::userWith(['front_desk.view']);
    $desk->properties()->attach($this->hotel);
    Sanctum::actingAs($desk);
});

/**
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function bgPayload(array $overrides = []): array
{
    return array_merge(bfBookingFields(), [
        'guest_name' => 'Maria Santos',
        'room_type_id' => test()->type->id,
        'check_in_date' => '2026-12-11',
        'check_out_date' => '2026-12-12',
        'adults' => 2,
        'children' => 1,
        'nationality' => 'Filipino',
        'occupants' => [['full_name' => ' Juan Santos '], ['full_name' => 'Ana Santos', 'age' => 7]],
    ], $overrides);
}

it('shows the guests named at booking when the stay is opened for check-in', function () {
    $id = $this->postJson("{$this->base}/reservations", bgPayload())->assertCreated()->json('data.id');

    $this->getJson("{$this->base}/reservations/{$id}")
        ->assertOk()
        ->assertJsonPath('data.identity.nationality', 'Filipino')
        ->assertJsonCount(2, 'data.occupants')
        ->assertJsonPath('data.occupants.0.full_name', 'Juan Santos')
        ->assertJsonPath('data.occupants.0.age', null)
        ->assertJsonPath('data.occupants.0.nationality', null)
        ->assertJsonPath('data.occupants.1.full_name', 'Ana Santos')
        ->assertJsonPath('data.occupants.1.age', 7);
});

it('books without any names, and does not save the guests twice when a booking is sent again', function () {
    $this->postJson("{$this->base}/reservations", bgPayload(['occupants' => [], 'idempotency_key' => 'one']))->assertCreated();
    expect(DB::table('stay_occupants')->count())->toBe(0);

    DB::table('reservations')->update(['status' => 'Cancelled']);
    $this->postJson("{$this->base}/reservations", bgPayload(['idempotency_key' => 'two']))->assertCreated();
    $this->postJson("{$this->base}/reservations", bgPayload(['idempotency_key' => 'two']))->assertOk();
    expect(DB::table('stay_occupants')->count())->toBe(2);
});

it('refuses more names than people, or a guest with no name, and saves no booking', function (array $change, string $field) {
    $this->postJson("{$this->base}/reservations", bgPayload($change))->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseCount('reservations', 0);
    $this->assertDatabaseCount('stay_occupants', 0);
})->with([
    'more names than people' => [['children' => 0], 'occupants'],
    'no name' => [['occupants' => [['full_name' => '', 'age' => 7]]], 'occupants.0.full_name'],
]);

it('keeps the names given for the waitlist', function () {
    DB::table('rooms')->delete();

    $id = $this->postJson("{$this->base}/waitlist", bgPayload())->assertCreated()->json('data.id');

    expect(DB::table('stay_occupants')->where('reservation_id', $id)->orderBy('idx')->pluck('full_name')->all())->toBe(['Juan Santos', 'Ana Santos']);
});

it('does not count a listed child as the second adult at check-in', function () {
    $id = $this->postJson("{$this->base}/reservations", bgPayload(['occupants' => [['full_name' => 'Ana Santos', 'age' => 7]]]))->assertCreated()->json('data.id');

    $this->postJson("{$this->base}/reservations/{$id}/check-in", [
        'room_id' => $this->room,
        'identity' => ['email' => 'guest@example.test', 'id_type' => 'Passport', 'id_number' => 'P1'],
        'id_waiver_reason' => 'Second adult arrives tonight',
    ])->assertOk();

    expect(DB::table('reservation_changes')->where('reservation_id', $id)->where('reason', 'Second adult arrives tonight')->count())->toBe(1);
});

it('shows the arrival and departure times given at booking, until they are changed or cleared', function () {
    $id = $this->postJson("{$this->base}/reservations", bgPayload(['arrival_time' => '15:30', 'departure_time' => '10:00']))
        ->assertCreated()->assertJsonPath('data.planned_check_in', '15:30')->json('data.id');

    $this->getJson("{$this->base}/reservations/{$id}")->assertJsonPath('data.stay.planned_check_in', '15:30')->assertJsonPath('data.stay.planned_check_out', '10:00');
    $this->getJson("{$this->base}/reservations")->assertJsonPath('data.0.planned_check_in', '15:30')->assertJsonPath('data.0.planned_check_out', '10:00');

    $this->patchJson("{$this->base}/reservations/{$id}/times", ['planned_check_in_time' => '18:00', 'planned_check_out_time' => null])->assertOk();
    $this->getJson("{$this->base}/reservations")->assertJsonPath('data.0.planned_check_in', '18:00')->assertJsonPath('data.0.planned_check_out', null);
});

it('shows the times of a booking saved before they were shared with the other screens', function () {
    $id = $this->postJson("{$this->base}/reservations", bgPayload(['arrival_time' => '15:30']))->assertCreated()->json('data.id');
    DB::table('reservations')->where('id', $id)->update(['planned_check_in_time' => null]);

    $this->getJson("{$this->base}/reservations")->assertJsonPath('data.0.planned_check_in', '15:30');
    $this->getJson("{$this->base}/reservations/{$id}")->assertJsonPath('data.stay.planned_check_in', '15:30');
});

it('keeps the times given for the waitlist', function () {
    DB::table('rooms')->delete();
    $id = $this->postJson("{$this->base}/waitlist", bgPayload(['arrival_time' => '15:30']))->assertCreated()->json('data.id');

    expect(DB::table('reservations')->where('id', $id)->value('planned_check_in_time'))->toStartWith('15:30');
});
