<?php

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());
    DB::table('properties')->where('id', $this->hotel->id)->update(['business_date' => '2026-12-12']);

    $this->cook = Access::userWith(['fb.view']);
    $this->cook->properties()->attach($this->hotel);
    Sanctum::actingAs($this->cook);

    $this->barOutlet = kdsOutlet($this->hotel->id, 'Poolside Bar');
    $this->restaurantOutlet = kdsOutlet($this->hotel->id, 'Main Restaurant');
    $this->beer = kdsMenuItem($this->hotel->id, 'Kingfisher Beer', 'Bar');
    $this->kebab = kdsMenuItem($this->hotel->id, 'Chicken Tikka', 'Tandoor');

    $this->base = "/api/properties/{$this->hotel->id}/fb/kitchen";
});

function kdsOutlet(int $propertyId, string $name): int
{
    return DB::table('fb_outlets')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function kdsMenuItem(int $propertyId, string $name, string $station): int
{
    $categoryId = DB::table('fb_menu_categories')->insertGetId([
        'property_id' => $propertyId,
        'name' => 'Kitchen '.$station,
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return DB::table('fb_menu_items')->insertGetId([
        'property_id' => $propertyId,
        'fb_menu_category_id' => $categoryId,
        'name' => $name,
        'price' => 200,
        'station' => $station,
        'is_available' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

/**
 * Creates a check at an outlet with one line per menu item, sent to the kitchen when $sent is true.
 *
 * @param  list<int>  $menuItemIds
 */
function kdsCheck(int $propertyId, int $outletId, array $menuItemIds, bool $sent = true, ?string $sentAt = null): int
{
    $checkId = DB::table('fb_checks')->insertGetId([
        'code' => 'CHK-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT),
        'property_id' => $propertyId,
        'fb_outlet_id' => $outletId,
        'service' => 'Dine In',
        'table_label' => 'T'.random_int(1, 20),
        'status' => 'Open',
        'business_date' => '2026-12-12',
        'total' => 0,
        'opened_by' => 'Test',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach ($menuItemIds as $menuItemId) {
        $item = DB::table('fb_menu_items')->where('id', $menuItemId)->first();
        DB::table('fb_check_items')->insert([
            'fb_check_id' => $checkId,
            'fb_menu_item_id' => $menuItemId,
            'item_name' => $item->name,
            'unit_price' => $item->price,
            'quantity' => 1,
            'kot_sent_at' => $sent ? ($sentAt ?? now()) : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    return $checkId;
}

it('lists only lines sent to the kitchen and not yet served, oldest ticket first', function () {
    $older = kdsCheck($this->hotel->id, $this->restaurantOutlet, [$this->kebab], sentAt: '2026-12-12 12:00:00');
    $newer = kdsCheck($this->hotel->id, $this->barOutlet, [$this->beer], sentAt: '2026-12-12 12:30:00');
    kdsCheck($this->hotel->id, $this->barOutlet, [$this->beer], sent: false);

    $tickets = $this->getJson("{$this->base}/tickets")->assertOk()->json('data.tickets');

    expect(collect($tickets)->pluck('check_id')->all())->toBe([$older, $newer])
        ->and($tickets[0]['lines'][0]['name'])->toBe('Chicken Tikka')
        ->and($tickets[0]['lines'][0]['station'])->toBe('Tandoor');
});

it('filters the tickets by station and by outlet', function () {
    kdsCheck($this->hotel->id, $this->restaurantOutlet, [$this->kebab]);
    kdsCheck($this->hotel->id, $this->barOutlet, [$this->beer]);

    $byStation = $this->getJson("{$this->base}/tickets?station=Bar")->assertOk()->json('data.tickets');
    expect($byStation)->toHaveCount(1)
        ->and($byStation[0]['lines'][0]['name'])->toBe('Kingfisher Beer');

    $byOutlet = $this->getJson("{$this->base}/tickets?outlet_id={$this->restaurantOutlet}")->assertOk()->json('data.tickets');
    expect($byOutlet)->toHaveCount(1)
        ->and($byOutlet[0]['outlet'])->toBe('Main Restaurant');
});

it('marks a ticket served, takes it off the screen and records it', function () {
    $checkId = kdsCheck($this->hotel->id, $this->barOutlet, [$this->beer, $this->kebab]);

    $this->postJson("{$this->base}/tickets/{$checkId}/serve")
        ->assertOk()
        ->assertJsonPath('data.served', 2);

    $this->getJson("{$this->base}/tickets")->assertJsonPath('data.tickets', []);
    expect(AuditLog::query()->where('event', 'fb.ticket_served')->count())->toBe(1);

    $this->postJson("{$this->base}/tickets/{$checkId}/serve")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Nothing is waiting on this ticket.');
});

it('refuses the kitchen display without fb.view', function () {
    $outsider = Access::userWith(['housekeeping.view']);
    $outsider->properties()->attach($this->hotel);
    Sanctum::actingAs($outsider);

    $this->getJson("{$this->base}/tickets")->assertForbidden();
});

it('will not serve a ticket that belongs to another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $otherOutlet = kdsOutlet($otherHotel->id, 'Lobby Lounge');
    $otherItem = kdsMenuItem($otherHotel->id, 'Coke', 'Bar');
    $otherCheck = kdsCheck($otherHotel->id, $otherOutlet, [$otherItem]);

    $this->postJson("{$this->base}/tickets/{$otherCheck}/serve")->assertNotFound();
});
