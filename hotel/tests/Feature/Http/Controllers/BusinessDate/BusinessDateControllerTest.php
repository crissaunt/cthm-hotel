<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\RoomType;
use App\Models\User;
use App\Support\BusinessDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->property = Property::create(Access::propertyPayload(['business_date' => '2026-12-10']));
});

it('shows the open business date', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->getJson("/api/properties/{$this->property->id}/business-date")
        ->assertOk()
        ->assertJsonPath('data.business_date', '2026-12-10');
});

it('advances the business date by one day and audits it', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/properties/{$this->property->id}/business-date/advance", ['business_date' => '2026-12-10'])
        ->assertOk()
        ->assertJsonPath('data.business_date', '2026-12-11');

    $log = AuditLog::query()->where('event', 'business_date.advanced')->firstOrFail();

    expect($log->changes)->toBe(['from' => '2026-12-10', 'to' => '2026-12-11']);
});

it('refuses advancing without business_date.advance', function () {
    $user = Access::userWith(['business_date.view', 'properties.access_all']);
    Sanctum::actingAs($user);

    $this->getJson("/api/properties/{$this->property->id}/business-date")->assertOk();
    $this->postJson("/api/properties/{$this->property->id}/business-date/advance", ['business_date' => '2026-12-10'])->assertForbidden();
});

it('refuses an unassigned property', function () {
    Sanctum::actingAs(Access::userWith(['business_date.view']));

    $this->getJson("/api/properties/{$this->property->id}/business-date")->assertForbidden();
});

it('refuses transactions dated before the business date without business_date.backdate', function () {
    $frontDesk = Access::userWith(['business_date.view']);

    expect(fn () => app(BusinessDate::class)->assertTransactionDate($this->property, '2026-12-09', $frontDesk))
        ->toThrow(ValidationException::class);
});

it('allows backdating with business_date.backdate, and future dates for anyone', function () {
    $finance = Access::userWith(['business_date.view', 'business_date.backdate']);
    $frontDesk = Access::userWith(['business_date.view']);

    expect(app(BusinessDate::class)->assertTransactionDate($this->property, '2026-12-09', $finance)->toDateString())
        ->toBe('2026-12-09');
    expect(app(BusinessDate::class)->assertTransactionDate($this->property, '2026-12-12', $frontDesk)->toDateString())
        ->toBe('2026-12-12');
});

it('runs the night audit when advancing, so a guest due out blocks it', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $type = RoomType::forceCreate(['property_id' => $this->property->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 2500]);
    $guestId = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Ana', 'full_name' => 'Ana Cruz', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('reservations')->insert([
        'code' => 'RES-1', 'property_id' => $this->property->id, 'guest_id' => $guestId, 'guest_name' => 'Ana Cruz',
        'status' => 'Checked In', 'source' => 'Manual', 'booking_type' => 'Individual', 'room_type_id' => $type->id,
        'check_in_date' => '2026-12-08', 'check_out_date' => '2026-12-10', 'nights' => 2, 'adults' => 1,
        'amount_before_tax' => 5000, 'tax_amount' => 600, 'amount_after_tax' => 5600, 'advance_paid' => 0,
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->postJson("/api/properties/{$this->property->id}/business-date/advance", ['business_date' => '2026-12-10'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('departures');

    expect(app(BusinessDate::class)->current($this->property->fresh())->toDateString())->toBe('2026-12-10');
    expect(AuditLog::query()->where('event', 'night_audit.closed')->exists())->toBeFalse();
});

it('records a night audit when the date is advanced', function () {
    Sanctum::actingAs(User::factory()->admin()->create());

    $this->postJson("/api/properties/{$this->property->id}/business-date/advance", ['business_date' => '2026-12-10'])
        ->assertOk()
        ->assertJsonPath('data.audit.closed_date', '2026-12-10');

    expect(AuditLog::query()->where('event', 'night_audit.closed')->exists())->toBeTrue();
});
