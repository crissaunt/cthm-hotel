<?php

namespace Database\Seeders;

use App\Models\Property;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Sample food and beverage data for the demo hotel: one bar outlet, its menu, the kitchen
 * ingredients and opening stock. Not run by DatabaseSeeder; run it by hand when the demo needs it:
 *   php artisan db:seed --class=Database\Seeders\FoodAndBeverageSampleSeeder
 * Safe to run twice: anything already present by name is left alone.
 */
class FoodAndBeverageSampleSeeder extends Seeder
{
    public function run(): void
    {
        $property = Property::query()->where('short_code', 'HM')->first();
        if ($property === null) {
            $this->command?->warn('No property with short code HM. Nothing seeded.');

            return;
        }

        $propertyId = $property->getKey();
        $outletId = $this->firstOrInsert('fb_outlets', ['property_id' => $propertyId, 'name' => 'Poolside Bar'], [
            'type' => 'Bar',
            'sort_order' => 1,
        ]);

        $alcohol = $this->firstOrInsert('fb_menu_categories', ['property_id' => $propertyId, 'name' => 'Alcohol'], ['sort_order' => 1]);
        $beverages = $this->firstOrInsert('fb_menu_categories', ['property_id' => $propertyId, 'name' => 'Beverages'], ['sort_order' => 2]);

        $menu = [
            ['Kingfisher Beer', $alcohol, 350],
            ['Cold Coffee', $beverages, 180],
            ['Fresh Lime Soda', $beverages, 120],
        ];
        foreach ($menu as [$name, $categoryId, $price]) {
            $this->firstOrInsert('fb_menu_items', ['property_id' => $propertyId, 'name' => $name], [
                'fb_menu_category_id' => $categoryId,
                'fb_outlet_id' => $outletId,
                'price' => $price,
                'station' => 'Bar',
                'is_available' => true,
            ]);
        }

        // name, category, unit, cost per unit, opening on hand, par level
        $stock = [
            ['Coffee Powder', 'Dry Goods', 'kg', 900, 2, 0.5],
            ['Kingfisher Bottle', 'Bar', 'bottle', 130, 72, 24],
            ['Lime', 'Bar', 'pc', 4, 60, 20],
            ['Milk', 'Dairy', 'L', 60, 10, 4],
            ['Soda', 'Bar', 'bottle', 25, 48, 12],
            ['Sugar', 'Dry Goods', 'kg', 50, 5, 2],
        ];
        foreach ($stock as [$name, $category, $unit, $cost, $onHand, $par]) {
            $ingredientId = $this->firstOrInsert('ingredients', ['property_id' => $propertyId, 'ingredient_name' => $name], [
                'code' => 'ING-SEED-'.str()->slug($name),
                'category' => $category,
                'uom' => $unit,
                'cost_per_unit' => $cost,
                'is_active' => true,
            ]);

            $stockRowId = DB::table('fb_ingredient_stocks')->where('fb_outlet_id', $outletId)->where('ingredient_id', $ingredientId)->value('id');
            if ($stockRowId === null) {
                DB::table('fb_ingredient_stocks')->insert([
                    'property_id' => $propertyId,
                    'fb_outlet_id' => $outletId,
                    'ingredient_id' => $ingredientId,
                    'qty_on_hand' => $onHand,
                    'par_level' => $par,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
                DB::table('fb_stock_movements')->insert([
                    'property_id' => $propertyId,
                    'fb_outlet_id' => $outletId,
                    'ingredient_id' => $ingredientId,
                    'reason' => 'Opening',
                    'qty_change' => $onHand,
                    'balance_after' => $onHand,
                    'cost_per_unit' => $cost,
                    'recorded_by' => 'Sample data',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }
    }

    /**
     * Returns the id of the row matching $where, inserting it with $extra values when it is missing.
     *
     * @param  array<string, mixed>  $where
     * @param  array<string, mixed>  $extra
     */
    private function firstOrInsert(string $table, array $where, array $extra): int
    {
        $existing = DB::table($table)->where($where)->value('id');
        if ($existing !== null) {
            return (int) $existing;
        }

        return (int) DB::table($table)->insertGetId(array_merge($where, $extra, ['created_at' => now(), 'updated_at' => now()]));
    }
}
