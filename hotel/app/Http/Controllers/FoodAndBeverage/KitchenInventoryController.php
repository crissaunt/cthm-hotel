<?php

namespace App\Http\Controllers\FoodAndBeverage;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Exists;

/**
 * Kitchen stock per outlet: what is on hand, the par level, and the ledger of every receipt,
 * wastage and stock take. Changes go through here so that on-hand and the ledger always agree.
 */
class KitchenInventoryController extends Controller
{
    private const STATUSES = ['all', 'negative', 'out', 'low', 'ok'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Every active ingredient at the outlet with its stock, status and count date, plus how many are in each status.
     */
    public function index(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'outlet_id' => ['required', 'integer', $this->outletRule($property)],
            'status' => ['nullable', Rule::in(self::STATUSES)],
        ]);

        $all = $this->stockRows($property, (int) $validated['outlet_id']);
        $status = $validated['status'] ?? 'all';

        return response()->json(['data' => [
            'outlet' => $this->outlet($property, (int) $validated['outlet_id']),
            'rows' => $all->filter(fn (array $row) => $status === 'all' || $row['status'] === $status)->values(),
            'counts' => [
                'all' => $all->count(),
                'negative' => $all->where('status', 'negative')->count(),
                'out' => $all->where('status', 'out')->count(),
                'low' => $all->where('status', 'low')->count(),
                'ok' => $all->where('status', 'ok')->count(),
            ],
        ]]);
    }

    /**
     * Adds stock that has been delivered.
     */
    public function receive(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $validated = $this->validated($request, $property, [
            'qty' => ['required', 'numeric', 'gt:0', 'max:999999.999'],
            'cost_per_unit' => ['nullable', 'numeric', 'min:0', 'max:9999999999999999.99'],
            'supplier' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $name = $this->ingredientName($property, $ingredient);

        $this->change($property, $validated, $ingredient, 'Received', function (float $onHand) use ($validated): float {
            return $onHand + (float) $validated['qty'];
        }, $request);

        $this->audit->record('stock.received', null, ['ingredient' => $name, 'qty' => (float) $validated['qty']], $property, $request->user());

        return response()->json(['data' => $this->rowFor($property, (int) $validated['outlet_id'], $ingredient)]);
    }

    /**
     * Takes out stock that has spoilt, been dropped or is otherwise lost. Stock cannot go below zero.
     */
    public function wastage(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $validated = $this->validated($request, $property, [
            'qty' => ['required', 'numeric', 'gt:0', 'max:999999.999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $name = $this->ingredientName($property, $ingredient);

        $this->change($property, $validated, $ingredient, 'Wastage', function (float $onHand) use ($validated): float {
            abort_if((float) $validated['qty'] > $onHand, Response::HTTP_UNPROCESSABLE_ENTITY, "Only {$onHand} on hand to write off.");

            return $onHand - (float) $validated['qty'];
        }, $request);

        $this->audit->record('stock.wasted', null, ['ingredient' => $name, 'qty' => (float) $validated['qty']], $property, $request->user());

        return response()->json(['data' => $this->rowFor($property, (int) $validated['outlet_id'], $ingredient)]);
    }

    /**
     * Sets on-hand to the quantity actually counted, and records the difference.
     */
    public function count(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $validated = $this->validated($request, $property, [
            'counted_qty' => ['required', 'numeric', 'min:0', 'max:999999.999'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $name = $this->ingredientName($property, $ingredient);

        $this->change($property, $validated, $ingredient, 'Count', function () use ($validated): float {
            return (float) $validated['counted_qty'];
        }, $request, countedAt: true);

        $this->audit->record('stock.counted', null, ['ingredient' => $name, 'counted' => (float) $validated['counted_qty']], $property, $request->user());

        return response()->json(['data' => $this->rowFor($property, (int) $validated['outlet_id'], $ingredient)]);
    }

    /**
     * Sets the par level: the amount the outlet should keep on hand. Empty clears it.
     */
    public function par(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $validated = $this->validated($request, $property, [
            'par_level' => ['nullable', 'numeric', 'min:0', 'max:999999.999'],
        ]);
        $this->ingredientName($property, $ingredient);

        DB::transaction(function () use ($property, $validated, $ingredient) {
            $this->ensureStockRow($property, (int) $validated['outlet_id'], $ingredient);
            DB::table('fb_ingredient_stocks')
                ->where('fb_outlet_id', $validated['outlet_id'])
                ->where('ingredient_id', $ingredient)
                ->update(['par_level' => $validated['par_level'] ?? null, 'updated_at' => now()]);
        });

        return response()->json(['data' => $this->rowFor($property, (int) $validated['outlet_id'], $ingredient)]);
    }

    /**
     * The most recent movements of one ingredient at the outlet, newest first.
     */
    public function ledger(Request $request, Property $property, int $ingredient): JsonResponse
    {
        $validated = $request->validate(['outlet_id' => ['required', 'integer', $this->outletRule($property)]]);
        $this->ingredientName($property, $ingredient);

        $movements = DB::table('fb_stock_movements')
            ->where('property_id', $property->getKey())
            ->where('fb_outlet_id', $validated['outlet_id'])
            ->where('ingredient_id', $ingredient)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (object $movement): array => [
                'id' => (int) $movement->id,
                'reason' => (string) $movement->reason,
                'qty_change' => (float) $movement->qty_change,
                'balance_after' => (float) $movement->balance_after,
                'cost_per_unit' => $movement->cost_per_unit === null ? null : (float) $movement->cost_per_unit,
                'supplier' => $movement->supplier,
                'note' => $movement->note,
                'recorded_by' => (string) $movement->recorded_by,
                'recorded_at' => (string) $movement->created_at,
            ])
            ->values();

        return response()->json(['data' => $movements]);
    }

    /**
     * Applies one stock change inside a transaction, locking the stock row so two changes cannot overlap.
     *
     * @param  array<string, mixed>  $validated
     * @param  callable(float): float  $newOnHand
     */
    private function change(Property $property, array $validated, int $ingredient, string $reason, callable $newOnHand, Request $request, bool $countedAt = false): void
    {
        DB::transaction(function () use ($property, $validated, $ingredient, $reason, $newOnHand, $request, $countedAt) {
            $outletId = (int) $validated['outlet_id'];
            $this->ensureStockRow($property, $outletId, $ingredient);

            $stock = DB::table('fb_ingredient_stocks')
                ->where('fb_outlet_id', $outletId)
                ->where('ingredient_id', $ingredient)
                ->lockForUpdate()
                ->first();

            $before = (float) $stock->qty_on_hand;
            $after = round($newOnHand($before), 3);

            DB::table('fb_ingredient_stocks')->where('id', $stock->id)->update([
                'qty_on_hand' => $after,
                'last_counted_at' => $countedAt ? now() : $stock->last_counted_at,
                'updated_at' => now(),
            ]);

            DB::table('fb_stock_movements')->insert([
                'property_id' => $property->getKey(),
                'fb_outlet_id' => $outletId,
                'ingredient_id' => $ingredient,
                'reason' => $reason,
                'qty_change' => round($after - $before, 3),
                'balance_after' => $after,
                'cost_per_unit' => $validated['cost_per_unit'] ?? null,
                'supplier' => $validated['supplier'] ?? null,
                'note' => $validated['note'] ?? null,
                'recorded_by' => $request->user()->name,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        });
    }

    private function ensureStockRow(Property $property, int $outletId, int $ingredient): void
    {
        DB::table('fb_ingredient_stocks')->insertOrIgnore([
            'property_id' => $property->getKey(),
            'fb_outlet_id' => $outletId,
            'ingredient_id' => $ingredient,
            'qty_on_hand' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private function validated(Request $request, Property $property, array $rules): array
    {
        return $request->validate(array_merge(
            ['outlet_id' => ['required', 'integer', $this->outletRule($property)]],
            $rules,
        ));
    }

    private function outletRule(Property $property): Exists
    {
        return Rule::exists('fb_outlets', 'id')->where('property_id', $property->getKey());
    }

    private function ingredientName(Property $property, int $ingredient): string
    {
        $name = DB::table('ingredients')
            ->where('property_id', $property->getKey())
            ->where('id', $ingredient)
            ->value('ingredient_name');
        abort_if($name === null, Response::HTTP_NOT_FOUND);

        return (string) $name;
    }

    /**
     * @return array{id: int, code: string, name: string, category: ?string, unit: string, qty_on_hand: float, par_level: ?float, status: string, last_counted_at: ?string}
     */
    private function rowFor(Property $property, int $outletId, int $ingredient): array
    {
        return $this->stockRows($property, $outletId)->firstWhere('id', $ingredient)
            ?? abort(Response::HTTP_NOT_FOUND);
    }

    private function outlet(Property $property, int $outletId): array
    {
        $outlet = DB::table('fb_outlets')->where('property_id', $property->getKey())->where('id', $outletId)->first(['id', 'name']);

        return ['id' => (int) $outlet->id, 'name' => (string) $outlet->name];
    }

    /**
     * Every active ingredient with its stock at the outlet. An ingredient with no stock row yet holds zero.
     *
     * @return Collection<int, array<string, mixed>>
     */
    private function stockRows(Property $property, int $outletId)
    {
        return DB::table('ingredients')
            ->leftJoin('fb_ingredient_stocks as stock', function ($join) use ($outletId) {
                $join->on('stock.ingredient_id', '=', 'ingredients.id')->where('stock.fb_outlet_id', '=', $outletId);
            })
            ->where('ingredients.property_id', $property->getKey())
            ->where('ingredients.is_active', true)
            ->orderBy('ingredients.ingredient_name')
            ->get([
                'ingredients.id',
                'ingredients.code',
                'ingredients.ingredient_name',
                'ingredients.category',
                'ingredients.uom',
                'stock.qty_on_hand',
                'stock.par_level',
                'stock.last_counted_at',
            ])
            ->map(function (object $row): array {
                $onHand = (float) ($row->qty_on_hand ?? 0);
                $par = $row->par_level === null ? null : (float) $row->par_level;

                return [
                    'id' => (int) $row->id,
                    'code' => (string) $row->code,
                    'name' => (string) $row->ingredient_name,
                    'category' => $row->category,
                    'unit' => (string) $row->uom,
                    'qty_on_hand' => $onHand,
                    'par_level' => $par,
                    'status' => match (true) {
                        $onHand < 0 => 'negative',
                        $onHand == 0.0 => 'out',
                        $par !== null && $onHand < $par => 'low',
                        default => 'ok',
                    },
                    'last_counted_at' => $row->last_counted_at,
                ];
            })
            ->values()
            ->toBase();
    }
}
