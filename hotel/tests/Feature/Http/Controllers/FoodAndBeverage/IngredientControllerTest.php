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

    $this->milk = ingredientRow($this->hotel->id, 'Milk', 'Dairy', 'L', 60, true);
    $this->lime = ingredientRow($this->hotel->id, 'Lime', 'Bar', 'pc', 4, true);
    $this->oldOil = ingredientRow($this->hotel->id, 'Cooking Oil', 'Dry Goods', 'L', 140, false);

    $this->base = "/api/properties/{$this->hotel->id}/fb/ingredients";
});

/**
 * Inserts an ingredient straight into the table, the way the rest of the suite sets up data.
 */
function ingredientRow(int $propertyId, string $name, string $category, string $unit, float $cost, bool $active): int
{
    return DB::table('ingredients')->insertGetId([
        'code' => 'ING-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
        'property_id' => $propertyId,
        'ingredient_name' => $name,
        'category' => $category,
        'uom' => $unit,
        'cost_per_unit' => $cost,
        'is_active' => $active,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

it('lists the ingredients by name with the categories in use', function () {
    $this->getJson($this->base)
        ->assertOk()
        ->assertJsonPath('data.ingredients.0.name', 'Cooking Oil')
        ->assertJsonPath('data.ingredients.1.name', 'Lime')
        ->assertJsonPath('data.ingredients.2.cost_per_unit', 60)
        ->assertJsonPath('data.categories', ['Bar', 'Dairy', 'Dry Goods']);
});

it('filters by search text and by active status', function () {
    $this->getJson("{$this->base}?q=MIL")
        ->assertJsonCount(1, 'data.ingredients')
        ->assertJsonPath('data.ingredients.0.name', 'Milk');

    $this->getJson("{$this->base}?status=inactive")
        ->assertJsonCount(1, 'data.ingredients')
        ->assertJsonPath('data.ingredients.0.name', 'Cooking Oil');

    $this->getJson("{$this->base}?status=active")
        ->assertJsonCount(2, 'data.ingredients');
});

it('creates an ingredient with a code, dated audit entry and active by default', function () {
    $response = $this->postJson($this->base, [
        'name' => 'Paneer',
        'category' => 'Dairy',
        'unit' => 'kg',
        'cost_per_unit' => 400,
    ])->assertCreated();

    expect($response->json('data.code'))->toStartWith('ING-')
        ->and($response->json('data.is_active'))->toBeTrue()
        ->and(AuditLog::query()->where('event', 'ingredient.created')->count())->toBe(1);
});

it('refuses a duplicate name and a negative cost', function () {
    $this->postJson($this->base, ['name' => 'Milk', 'unit' => 'L'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('name');

    $this->postJson($this->base, ['name' => 'Ghee', 'unit' => 'kg', 'cost_per_unit' => -5])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('cost_per_unit');
});

it('edits an ingredient, keeping its own name as valid', function () {
    $this->patchJson("{$this->base}/{$this->milk}", [
        'name' => 'Milk',
        'category' => 'Dairy',
        'unit' => 'L',
        'cost_per_unit' => 65,
        'is_active' => false,
    ])
        ->assertOk()
        ->assertJsonPath('data.cost_per_unit', 65)
        ->assertJsonPath('data.is_active', false);

    expect(AuditLog::query()->where('event', 'ingredient.updated')->count())->toBe(1);
});

it('will not edit an ingredient that belongs to another hotel', function () {
    $otherHotel = Property::create(Access::propertyPayload(['property_name' => 'Davao Inn', 'short_code' => 'DVO']));
    $otherIngredient = ingredientRow($otherHotel->id, 'Flour', 'Dry Goods', 'kg', 50, true);

    $this->patchJson("{$this->base}/{$otherIngredient}", ['name' => 'Flour', 'unit' => 'kg'])->assertNotFound();
});

it('refuses the ingredient list without fb.view', function () {
    $outsider = Access::userWith(['housekeeping.view']);
    $outsider->properties()->attach($this->hotel);
    Sanctum::actingAs($outsider);

    $this->getJson($this->base)->assertForbidden();
});
