<?php

namespace App\Http\Controllers\FoodAndBeverage;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The menu: every dish and drink with its outlet, category, kitchen station, price and availability.
 * Changes are made here; the restaurant POS reads the same items.
 */
class MenuController extends Controller
{
    private const STATIONS = ['Kitchen', 'Tandoor', 'Grill', 'Fryer', 'Bar'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Every menu item with its outlet and category, plus the outlets, categories and stations to pick from.
     */
    public function index(Property $property): JsonResponse
    {
        $items = DB::table('fb_menu_items as item')
            ->leftJoin('fb_outlets as outlet', 'outlet.id', '=', 'item.fb_outlet_id')
            ->join('fb_menu_categories as category', 'category.id', '=', 'item.fb_menu_category_id')
            ->where('item.property_id', $property->getKey())
            ->orderBy('item.name')
            ->get([
                'item.id', 'item.name', 'item.price', 'item.station', 'item.is_available',
                'item.fb_outlet_id', 'outlet.name as outlet_name',
                'item.fb_menu_category_id', 'category.name as category_name',
            ])
            ->map(fn (object $item): array => $this->present($item))
            ->values();

        $outlets = $this->outlets($property);
        $categories = DB::table('fb_menu_categories')
            ->where('property_id', $property->getKey())
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (object $category): array => ['id' => (int) $category->id, 'name' => (string) $category->name])
            ->values();

        return response()->json(['data' => [
            'items' => $items,
            'outlets' => $outlets,
            'categories' => $categories,
            'stations' => self::STATIONS,
        ]]);
    }

    /**
     * Adds a dish or drink to the menu.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $this->validated($request, $property, required: true);

        $id = DB::table('fb_menu_items')->insertGetId([
            'property_id' => $property->getKey(),
            'fb_outlet_id' => $validated['outlet_id'] ?? null,
            'fb_menu_category_id' => $validated['category_id'],
            'name' => $validated['name'],
            'price' => $validated['price'],
            'station' => $validated['station'],
            'is_available' => $validated['is_available'] ?? true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('fb.menu_item_created', null, ['item' => $validated['name']], $property, $request->user());

        return response()->json(['data' => $this->find($property, $id)], Response::HTTP_CREATED);
    }

    /**
     * Changes a menu item. Prices change only for checks opened after the change: a check copies its lines.
     */
    public function update(Request $request, Property $property, int $item): JsonResponse
    {
        $record = $this->find($property, $item, raw: true);
        $validated = $this->validated($request, $property, required: false);

        $changes = [];
        $map = [
            'name' => 'name',
            'price' => 'price',
            'station' => 'station',
            'is_available' => 'is_available',
            'outlet_id' => 'fb_outlet_id',
            'category_id' => 'fb_menu_category_id',
        ];
        foreach ($map as $input => $column) {
            if (array_key_exists($input, $validated) && $validated[$input] !== $record->{$column}) {
                $changes[$input] = $validated[$input];
            }
        }

        if ($changes !== []) {
            DB::table('fb_menu_items')->where('id', $item)->update($changes + ['updated_at' => now()]);
            $this->audit->record('fb.menu_item_updated', null, ['item' => $record->name, 'changes' => $changes], $property, $request->user());
        }

        return response()->json(['data' => $this->find($property, $item)]);
    }

    /**
     * The outlets of the property, in the order they are set up.
     *
     * @return list<array{id: int, name: string}>
     */
    private function outlets(Property $property): array
    {
        return DB::table('fb_outlets')
            ->where('property_id', $property->getKey())
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (object $outlet): array => ['id' => (int) $outlet->id, 'name' => (string) $outlet->name])
            ->values()
            ->all();
    }

    /**
     * Validates a menu item. On create every field is required except the outlet and availability; on update each is optional.
     */
    private function validated(Request $request, Property $property, bool $required): array
    {
        $field = fn (array $rules): array => $required ? [...$rules, 'required'] : [...$rules, 'sometimes'];

        return $request->validate([
            'name' => $field(['string', 'max:120']),
            'price' => $field(['numeric', 'min:0', 'max:9999999.99']),
            'station' => $field([Rule::in(self::STATIONS)]),
            'category_id' => $field(['integer', Rule::exists('fb_menu_categories', 'id')->where('property_id', $property->getKey())]),
            'outlet_id' => ['nullable', 'integer', Rule::exists('fb_outlets', 'id')->where('property_id', $property->getKey())],
            'is_available' => ['sometimes', 'boolean'],
        ]);
    }

    /**
     * One menu item as the screens show it, or the raw row when $raw is set.
     */
    private function find(Property $property, int $id, bool $raw = false): object|array
    {
        $row = DB::table('fb_menu_items')->where('property_id', $property->getKey())->where('id', $id)->first();
        abort_if($row === null, Response::HTTP_NOT_FOUND);

        if ($raw) {
            return $row;
        }

        $joined = DB::table('fb_menu_items as item')
            ->leftJoin('fb_outlets as outlet', 'outlet.id', '=', 'item.fb_outlet_id')
            ->join('fb_menu_categories as category', 'category.id', '=', 'item.fb_menu_category_id')
            ->where('item.id', $id)
            ->first([
                'item.id', 'item.name', 'item.price', 'item.station', 'item.is_available',
                'item.fb_outlet_id', 'outlet.name as outlet_name',
                'item.fb_menu_category_id', 'category.name as category_name',
            ]);

        return $this->present($joined);
    }

    /**
     * The fields the menu screen shows for one item.
     */
    private function present(object $item): array
    {
        return [
            'id' => (int) $item->id,
            'name' => (string) $item->name,
            'price' => (float) $item->price,
            'station' => (string) $item->station,
            'is_available' => (bool) $item->is_available,
            'outlet_id' => $item->fb_outlet_id === null ? null : (int) $item->fb_outlet_id,
            'outlet_name' => $item->outlet_name,
            'category_id' => (int) $item->fb_menu_category_id,
            'category_name' => (string) $item->category_name,
        ];
    }
}
