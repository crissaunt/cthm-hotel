<?php

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());

    $this->manager = Access::userWith(['fb.view']);
    $this->manager->properties()->attach($this->hotel);
    Sanctum::actingAs($this->manager);

    $this->poolsideId = fbMenuOutlet($this->hotel->id, 'Poolside Bar', 1);
    $this->terraceId = fbMenuOutlet($this->hotel->id, 'The Terrace', 2);
    $this->beveragesId = fbMenuCategory($this->hotel->id, 'Beverages', 1);
    $this->alcoholId = fbMenuCategory($this->hotel->id, 'Alcohol', 2);
    $this->limeSodaId = fbMenuItem($this->hotel->id, $this->beveragesId, 'Fresh Lime Soda', 120, $this->poolsideId);
    $this->beerId = fbMenuItem($this->hotel->id, $this->alcoholId, 'Kingfisher Beer', 350, $this->poolsideId);

    $this->base = "/api/properties/{$this->hotel->id}/fb/menu";
});

function fbMenuOutlet(int $propertyId, string $name, int $sortOrder): int
{
    return DB::table('fb_outlets')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'sort_order' => $sortOrder,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function fbMenuCategory(int $propertyId, string $name, int $sortOrder): int
{
    return DB::table('fb_menu_categories')->insertGetId([
        'property_id' => $propertyId,
        'name' => $name,
        'sort_order' => $sortOrder,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function fbMenuItem(int $propertyId, int $categoryId, string $name, float $price, ?int $outletId = null, bool $available = true): int
{
    return DB::table('fb_menu_items')->insertGetId([
        'property_id' => $propertyId,
        'fb_menu_category_id' => $categoryId,
        'fb_outlet_id' => $outletId,
        'name' => $name,
        'price' => $price,
        'is_available' => $available,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lists the menu items with their outlet and category, plus the choices for the form', function () {
    $this->getJson("{$this->base}/items")
        ->assertOk()
        ->assertJsonPath('data.items.0.name', 'Fresh Lime Soda')
        ->assertJsonPath('data.items.0.outlet_name', 'Poolside Bar')
        ->assertJsonPath('data.items.0.category_name', 'Beverages')
        ->assertJsonPath('data.items.0.price', 120)
        ->assertJsonPath('data.items.0.station', 'Kitchen')
        ->assertJsonPath('data.items.0.is_available', true)
        ->assertJsonPath('data.outlets.0.name', 'Poolside Bar')
        ->assertJsonPath('data.categories.1.name', 'Alcohol')
        ->assertJsonPath('data.stations.0', 'Kitchen');
});

it('adds a menu item to a category and outlet', function () {
    $this->postJson("{$this->base}/items", [
        'name' => 'Butter Chicken',
        'price' => 480,
        'station' => 'Tandoor',
        'category_id' => $this->beveragesId,
        'outlet_id' => $this->terraceId,
    ])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Butter Chicken')
        ->assertJsonPath('data.outlet_name', 'The Terrace')
        ->assertJsonPath('data.station', 'Tandoor')
        ->assertJsonPath('data.is_available', true);

    expect(AuditLog::query()->where('event', 'fb.menu_item_created')->exists())->toBeTrue();
});

it('rejects a new item with a station that does not exist or an outlet from another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $foreignOutletId = fbMenuOutlet($otherHotel->id, 'Other Bar', 1);

    $this->postJson("{$this->base}/items", [
        'name' => 'Mystery Dish',
        'price' => 100,
        'station' => 'Freezer',
        'category_id' => $this->beveragesId,
    ])->assertUnprocessable()->assertJsonValidationErrors('station');

    $this->postJson("{$this->base}/items", [
        'name' => 'Mystery Dish',
        'price' => 100,
        'station' => 'Kitchen',
        'category_id' => $this->beveragesId,
        'outlet_id' => $foreignOutletId,
    ])->assertUnprocessable()->assertJsonValidationErrors('outlet_id');
});

it('changes the price and availability of an item, and audits the change', function () {
    $this->patchJson("{$this->base}/items/{$this->beerId}", ['price' => 380, 'is_available' => false])
        ->assertOk()
        ->assertJsonPath('data.price', 380)
        ->assertJsonPath('data.is_available', false);

    expect(DB::table('fb_menu_items')->where('id', $this->beerId)->value('price'))->toEqual('380.00');
    expect(AuditLog::query()->where('event', 'fb.menu_item_updated')->exists())->toBeTrue();
});

it('does not change or reveal an item from another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $foreignCategoryId = fbMenuCategory($otherHotel->id, 'Desserts', 1);
    $foreignItemId = fbMenuItem($otherHotel->id, $foreignCategoryId, 'Gulab Jamun', 160);

    $this->patchJson("{$this->base}/items/{$foreignItemId}", ['price' => 1])->assertNotFound();
});

it('does not let a user without fb.view change the menu', function () {
    $plainUser = Access::userWith([]);
    $plainUser->properties()->attach($this->hotel);
    Sanctum::actingAs($plainUser);

    $this->patchJson("{$this->base}/items/{$this->beerId}", ['price' => 1])->assertForbidden();
});
