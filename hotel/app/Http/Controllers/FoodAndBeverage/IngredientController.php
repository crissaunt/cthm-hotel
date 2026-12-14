<?php

namespace App\Http\Controllers\FoodAndBeverage;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The kitchen store cupboard: each ingredient with its unit, category and cost per unit.
 * Stock movements and recipes are kept elsewhere; this is the list they refer to.
 */
class IngredientController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The ingredients for the property, filtered by search text and active status, with the categories in use.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['all', 'active', 'inactive'])],
        ]);

        $ingredients = $this->query($property)
            ->when($validated['q'] ?? null, fn (Builder $query, string $text) => $query->whereRaw('lower(ingredient_name) like ?', ['%'.mb_strtolower($text).'%']))
            ->when(($validated['status'] ?? 'all') === 'active', fn (Builder $query) => $query->where('is_active', true))
            ->when(($validated['status'] ?? 'all') === 'inactive', fn (Builder $query) => $query->where('is_active', false))
            ->orderBy('ingredient_name')
            ->get()
            ->map(fn (object $row): array => $this->row($row))
            ->values();

        $categories = DB::table('ingredients')
            ->where('property_id', $property->getKey())
            ->whereNotNull('category')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->values();

        return response()->json(['data' => ['ingredients' => $ingredients, 'categories' => $categories]]);
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $this->validated($request, $property);

        $id = DB::table('ingredients')->insertGetId([
            'code' => 'ING-TMP-'.str()->uuid(),
            'property_id' => $property->getKey(),
            'ingredient_name' => $validated['name'],
            'category' => $validated['category'] ?? null,
            'uom' => $validated['unit'],
            'cost_per_unit' => $validated['cost_per_unit'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('ingredients')->where('id', $id)->update(['code' => 'ING-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);

        $this->audit->record('ingredient.created', null, ['ingredient' => $validated['name']], $property, $request->user());

        return response()->json(['data' => $this->row($this->find($property, $id))], Response::HTTP_CREATED);
    }

    public function update(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $record = $this->find($property, $ingredient);
        $validated = $this->validated($request, $property, $ingredient);

        DB::table('ingredients')->where('id', $ingredient)->update([
            'ingredient_name' => $validated['name'],
            'category' => $validated['category'] ?? null,
            'uom' => $validated['unit'],
            'cost_per_unit' => $validated['cost_per_unit'] ?? null,
            'is_active' => $validated['is_active'] ?? true,
            'updated_at' => now(),
        ]);

        $this->audit->record('ingredient.updated', null, ['ingredient' => $record->code], $property, $request->user());

        return response()->json(['data' => $this->row($this->find($property, $ingredient))]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, Property $property, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('ingredients', 'ingredient_name')
                    ->where('property_id', $property->getKey())
                    ->ignore($ignoreId),
            ],
            'category' => ['nullable', 'string', 'max:80'],
            'unit' => ['required', 'string', 'max:20'],
            'cost_per_unit' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
    }

    private function query(Property $property): Builder
    {
        return DB::table('ingredients')->where('property_id', $property->getKey());
    }

    private function find(Property $property, int $ingredient): object
    {
        $record = $this->query($property)->where('id', $ingredient)->first();
        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return array{id: int, code: string, name: string, category: ?string, unit: string, cost_per_unit: ?float, is_active: bool}
     */
    private function row(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'code' => (string) $row->code,
            'name' => (string) $row->ingredient_name,
            'category' => $row->category,
            'unit' => (string) $row->uom,
            'cost_per_unit' => $row->cost_per_unit === null ? null : (float) $row->cost_per_unit,
            'is_active' => (bool) $row->is_active,
        ];
    }
}
