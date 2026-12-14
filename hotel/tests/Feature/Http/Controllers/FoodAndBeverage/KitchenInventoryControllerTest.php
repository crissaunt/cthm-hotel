<?php

use App\Models\AuditLog;
use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Access;

beforeEach(function () {
    $this->hotel = Property::create(Access::propertyPayload());

    $this->storekeeper = Access::userWith(['fb.view']);
    $this->storekeeper->properties()->attach($this->hotel);
    Sanctum::actingAs($this->storekeeper);

    $this->outlet = DB::table('fb_outlets')->insertGetId([
        'property_id' => $this->hotel->id,
        'name' => 'Poolside Bar',
        'sort_order' => 0,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->milk = invIngredient($this->hotel->id, 'Milk', 'L');
    $this->lime = invIngredient($this->hotel->id, 'Lime', 'pc');
    $this->oil = invIngredient($this->hotel->id, 'Cooking Oil', 'L');
    invStock($this->hotel->id, $this->outlet, $this->milk, 10, par: 4);
    invStock($this->hotel->id, $this->outlet, $this->oil, 2, par: 5);

    $this->base = "/api/properties/{$this->hotel->id}/fb/inventory";
});

function invIngredient(int $propertyId, string $name, string $unit): int
{
    return DB::table('ingredients')->insertGetId([
        'code' => 'ING-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
        'property_id' => $propertyId,
        'ingredient_name' => $name,
        'category' => 'Bar',
        'uom' => $unit,
        'is_active' => true,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function invStock(int $propertyId, int $outletId, int $ingredientId, float $qty, ?float $par = null): void
{
    DB::table('fb_ingredient_stocks')->insert([
        'property_id' => $propertyId,
        'fb_outlet_id' => $outletId,
        'ingredient_id' => $ingredientId,
        'qty_on_hand' => $qty,
        'par_level' => $par,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lists every active ingredient with its status and the counts for each status', function () {
    $response = $this->getJson("{$this->base}/stock?outlet_id={$this->outlet}")->assertOk();

    expect(collect($response->json('data.rows'))->pluck('name')->all())->toBe(['Cooking Oil', 'Lime', 'Milk'])
        ->and(collect($response->json('data.rows'))->pluck('status', 'name')->all())->toBe([
            'Cooking Oil' => 'low',
            'Lime' => 'out',
            'Milk' => 'ok',
        ])
        ->and($response->json('data.counts'))->toBe(['all' => 3, 'negative' => 0, 'out' => 1, 'low' => 1, 'ok' => 1])
        ->and($response->json('data.outlet.name'))->toBe('Poolside Bar');
});

it('filters the list by status', function () {
    $this->getJson("{$this->base}/stock?outlet_id={$this->outlet}&status=low")
        ->assertJsonCount(1, 'data.rows')
        ->assertJsonPath('data.rows.0.name', 'Cooking Oil');
});

it('adds received stock and records the receipt in the ledger', function () {
    $this->postJson("{$this->base}/stock/{$this->lime}/receive", [
        'outlet_id' => $this->outlet,
        'qty' => 30,
        'cost_per_unit' => 4,
        'supplier' => 'Green Market',
    ])
        ->assertOk()
        ->assertJsonPath('data.qty_on_hand', 30)
        ->assertJsonPath('data.status', 'ok');

    $movement = DB::table('fb_stock_movements')->where('ingredient_id', $this->lime)->first();
    expect($movement->reason)->toBe('Received')
        ->and((float) $movement->qty_change)->toBe(30.0)
        ->and((float) $movement->balance_after)->toBe(30.0)
        ->and($movement->supplier)->toBe('Green Market');

    expect(AuditLog::query()->where('event', 'stock.received')->count())->toBe(1);
});

it('writes off wastage but not more than is on hand', function () {
    $this->postJson("{$this->base}/stock/{$this->milk}/wastage", ['outlet_id' => $this->outlet, 'qty' => 3, 'note' => 'Spilt'])
        ->assertOk()
        ->assertJsonPath('data.qty_on_hand', 7);

    $this->postJson("{$this->base}/stock/{$this->milk}/wastage", ['outlet_id' => $this->outlet, 'qty' => 50])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Only 7 on hand to write off.');

    $movement = DB::table('fb_stock_movements')->where('ingredient_id', $this->milk)->orderByDesc('id')->first();
    expect($movement->reason)->toBe('Wastage')
        ->and((float) $movement->qty_change)->toBe(-3.0);
});

it('sets on hand to the counted quantity and records the difference', function () {
    $this->postJson("{$this->base}/stock/{$this->milk}/count", ['outlet_id' => $this->outlet, 'counted_qty' => 8])
        ->assertOk()
        ->assertJsonPath('data.qty_on_hand', 8);

    $movement = DB::table('fb_stock_movements')->where('ingredient_id', $this->milk)->orderByDesc('id')->first();
    expect($movement->reason)->toBe('Count')
        ->and((float) $movement->qty_change)->toBe(-2.0)
        ->and(DB::table('fb_ingredient_stocks')->where('ingredient_id', $this->milk)->value('last_counted_at'))->not->toBeNull();

    expect(AuditLog::query()->where('event', 'stock.counted')->count())->toBe(1);
});

it('sets and clears the par level', function () {
    $this->putJson("{$this->base}/stock/{$this->lime}/par", ['outlet_id' => $this->outlet, 'par_level' => 20])
        ->assertOk()
        ->assertJsonPath('data.par_level', 20)
        ->assertJsonPath('data.status', 'out');

    $this->putJson("{$this->base}/stock/{$this->lime}/par", ['outlet_id' => $this->outlet, 'par_level' => null])
        ->assertOk()
        ->assertJsonPath('data.par_level', null);
});

it('returns the movements for one ingredient, newest first', function () {
    $this->postJson("{$this->base}/stock/{$this->milk}/wastage", ['outlet_id' => $this->outlet, 'qty' => 1]);
    $this->postJson("{$this->base}/stock/{$this->milk}/count", ['outlet_id' => $this->outlet, 'counted_qty' => 5]);

    $this->getJson("{$this->base}/stock/{$this->milk}/ledger?outlet_id={$this->outlet}")
        ->assertOk()
        ->assertJsonPath('data.0.reason', 'Count')
        ->assertJsonPath('data.1.reason', 'Wastage')
        ->assertJsonCount(2, 'data');
});

it('will not change stock for an ingredient that belongs to another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $otherIngredient = invIngredient($otherHotel->id, 'Flour', 'kg');

    $this->postJson("{$this->base}/stock/{$otherIngredient}/receive", ['outlet_id' => $this->outlet, 'qty' => 5])
        ->assertNotFound();
});

it('refuses the stock list without fb.view', function () {
    $outsider = Access::userWith(['housekeeping.view']);
    $outsider->properties()->attach($this->hotel);
    Sanctum::actingAs($outsider);

    $this->getJson("{$this->base}/stock?outlet_id={$this->outlet}")->assertForbidden();
});
