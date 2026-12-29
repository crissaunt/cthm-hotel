<?php

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Role;
use App\Support\Reservations\RestrictionOverride;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Support\Access;

beforeEach(function () {
    $this->override = app(RestrictionOverride::class);
    $this->manager = Access::userWith(['front_desk.view', 'reservations.override_restrictions']);
    $this->desk = Access::userWith(['front_desk.view']);
    $this->broken = [
        ['rule_id' => 1, 'rule' => 'New Year', 'type' => 'stop_sell', 'date' => '2026-12-31', 'message' => 'Dec 31 is closed for sale.'],
        ['rule_id' => 2, 'rule' => 'Holidays', 'type' => 'min_nights', 'date' => '2026-12-31', 'message' => 'Arrivals on Dec 31 need at least 2 nights.'],
    ];
});

it('lets a stay that breaks nothing through', function () {
    expect($this->override->authorise([], null, $this->desk))->toBeFalse()
        ->and($this->override->authorise([], 'Not needed', $this->manager))->toBeFalse();
});

it('refuses a broken rule without a reason, and names every rule', function (?string $reason) {
    try {
        $this->override->authorise($this->broken, $reason, $this->manager);
        $this->fail('The stay was let through.');
    } catch (ValidationException $e) {
        expect($e->errors())->toBe(['rate_restrictions' => ['Dec 31 is closed for sale. Arrivals on Dec 31 need at least 2 nights.']]);
    }
})->with([null, '', '   ']);

it('refuses a reason from someone who may not override', function () {
    foreach ([$this->broken, []] as $broken) {
        foreach ([$this->desk, null] as $user) {
            try {
                $this->override->authorise($broken, 'Regular guest', $user);
                $this->fail('The stay was let through.');
            } catch (HttpException $e) {
                expect($e->getStatusCode())->toBe(403);
            }
        }
    }
});

it('lets a permitted user override with a reason', function () {
    expect($this->override->authorise($this->broken, 'Regular guest', $this->manager))->toBeTrue();
});

it('keeps the reason and the rules in the booking history and the audit log', function () {
    $hotel = Property::create(Access::propertyPayload());
    $guest = DB::table('guests')->insertGetId(['code' => 'G-1', 'first_name' => 'Ana', 'created_at' => now(), 'updated_at' => now()]);
    $type = DB::table('room_types')->insertGetId(['property_id' => $hotel->id, 'room_type_code' => 'STD', 'room_type_name' => 'Standard', 'base_price' => 1000, 'created_at' => now(), 'updated_at' => now()]);
    $id = DB::table('reservations')->insertGetId(['code' => 'RES-1', 'property_id' => $hotel->id, 'guest_id' => $guest, 'guest_name' => 'Ana', 'status' => 'Confirmed', 'room_type_id' => $type, 'check_in_date' => '2026-12-31', 'check_out_date' => '2027-01-01', 'nights' => 1, 'adults' => 1, 'created_at' => now(), 'updated_at' => now()]);

    $this->override->record($hotel, $id, $this->broken, '  Regular guest ', $this->manager);

    $messages = array_column($this->broken, 'message');
    $change = DB::table('reservation_changes')->where('reservation_id', $id)->sole();
    expect($change->action)->toBe('restriction_overridden')
        ->and($change->reason)->toBe('Regular guest')
        ->and((int) $change->user_id)->toBe($this->manager->id)
        ->and(json_decode($change->related, true))->toBe(['rules' => $messages]);

    $log = AuditLog::query()->where('event', 'reservation.restriction_overridden')->sole();
    expect($log->user_id)->toBe($this->manager->id)
        ->and($log->property_id)->toBe($hotel->id)
        ->and($log->changes)->toEqual(['code' => 'RES-1', 'reason' => 'Regular guest', 'rules' => $messages]);
});

it('gives the permission to Hotel Admin and not to Front Desk', function () {
    $keys = fn (string $role): array => Role::query()->where('name', $role)->firstOrFail()->permissions()->pluck('key')->all();

    expect($keys('Hotel Admin'))->toContain('reservations.override_restrictions')
        ->and($keys('Administrator'))->toContain('reservations.override_restrictions')
        ->and($keys('Front Desk'))->not->toContain('reservations.override_restrictions');
});
