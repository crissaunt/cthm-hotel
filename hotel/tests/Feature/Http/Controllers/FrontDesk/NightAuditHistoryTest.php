<?php

use App\Models\Property;
use App\Models\RoomType;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-11']);
    $this->url = "/api/properties/{$this->hotel->id}/night-audit/history";

    // Front desk staff who cannot close the day can still read the list.
    $this->desk = Access::userWith(['front_desk.view']);
    $this->desk->properties()->attach($this->hotel);
    Sanctum::actingAs($this->desk);
});

/**
 * @param  array<string, mixed>  $attributes
 */
function pastAudit(string $date, array $attributes = []): void
{
    DB::table('night_audit_runs')->insert(array_merge([
        'property_id' => test()->hotel->id,
        'business_date' => $date,
        'status' => 'Completed',
        'room_charges_posted' => 2,
        'amount_posted' => 5600.5,
        'no_shows_flagged' => 0,
        'run_trigger' => 'Manual',
        'run_by_id' => test()->desk->id,
        'exceptions' => 0,
        'created_at' => "{$date} 18:30:00",
        'updated_at' => "{$date} 18:30:00",
    ], $attributes));
}

it('lists a day after it is closed, with who closed it', function () {
    $manager = Access::userWith(['front_desk.view', 'night_audit.close']);
    $manager->properties()->attach($this->hotel);
    Sanctum::actingAs($manager);
    $this->postJson("/api/properties/{$this->hotel->id}/night-audit/close", ['business_date' => '2026-12-11'])->assertOk();

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonCount(1, 'data.audits')
        ->assertJsonPath('data.audits.0.business_date', '2026-12-11')
        ->assertJsonPath('data.audits.0.status', 'Completed')
        ->assertJsonPath('data.audits.0.room_nights', 0)
        ->assertJsonPath('data.audits.0.closed_by', $manager->name);
});

it('gives the recorded figures, newest day first, by the hotel clock', function () {
    pastAudit('2026-12-09');
    pastAudit('2026-12-10', ['status' => 'Completed with Warnings', 'exceptions' => 3, 'run_by_id' => null]);

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.audits.0', [
            'business_date' => '2026-12-10',
            'status' => 'Completed with Warnings',
            'trigger' => 'Manual',
            'room_nights' => 2,
            'amount_posted' => 5600.5,
            'no_shows' => 0,
            'exceptions' => 3,
            'closed_by' => null,
            'closed_at' => '2026-12-11T02:30:00+08:00',
        ])
        ->assertJsonPath('data.audits.1.business_date', '2026-12-09');
});

it('counts the no-shows due on each closed day, as the no-show report does', function () {
    pastAudit('2026-12-09');
    pastAudit('2026-12-10');
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Maria', 'full_name' => 'Maria Santos', 'created_at' => now(), 'updated_at' => now()]);
    $otherHotel = Property::create(Access::propertyPayload(['short_code' => 'OTH', 'property_name' => 'Other Hotel']));

    $type = RoomType::forceCreate(['property_id' => $this->hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);

    foreach ([[$this->hotel->id, 'No Show'], [$this->hotel->id, 'No Show'], [$this->hotel->id, 'Cancelled'], [$otherHotel->id, 'No Show']] as $index => [$propertyId, $status]) {
        DB::table('reservations')->insert([
            'code' => "RES-{$index}", 'property_id' => $propertyId, 'guest_id' => $guestId, 'guest_name' => 'Maria Santos', 'status' => $status,
            'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $type->id, 'check_in_date' => '2026-12-10', 'check_out_date' => '2026-12-12', 'nights' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.audits.0.no_shows', 2)
        ->assertJsonPath('data.audits.1.no_shows', 0);
});

it('shows the last 30 days unless dates are given', function () {
    pastAudit('2026-11-10');
    pastAudit('2026-11-11');
    pastAudit('2026-12-10');

    $this->getJson($this->url)
        ->assertOk()
        ->assertJsonPath('data.from', '2026-11-11')
        ->assertJsonPath('data.to', '2026-12-11')
        ->assertJsonCount(2, 'data.audits');

    $this->getJson("{$this->url}?from=2026-11-10&to=2026-11-11")
        ->assertOk()
        ->assertJsonPath('data.from', '2026-11-10')
        ->assertJsonPath('data.to', '2026-11-11')
        ->assertJsonCount(2, 'data.audits');
});

it('refuses dates that are the wrong way round or more than a year apart', function () {
    $this->getJson("{$this->url}?from=2026-12-10&to=2026-12-01")->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson("{$this->url}?from=2027-01-01")->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson("{$this->url}?from=2025-01-01&to=2026-12-01")->assertUnprocessable()->assertJsonValidationErrors('from');
    $this->getJson("{$this->url}?from=yesterday")->assertUnprocessable()->assertJsonValidationErrors('from');
});

it('leaves out other hotels and refuses staff of another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['short_code' => 'OTH', 'property_name' => 'Other Hotel']));
    pastAudit('2026-12-10', ['property_id' => $otherHotel->id]);

    $this->getJson($this->url)->assertOk()->assertJsonCount(0, 'data.audits');
    $this->getJson("/api/properties/{$otherHotel->id}/night-audit/history")->assertForbidden();
});

it('needs front_desk.view', function () {
    $user = Access::userWith(['housekeeping.view']);
    $user->properties()->attach($this->hotel);
    Sanctum::actingAs($user);

    $this->getJson($this->url)->assertForbidden();
});
