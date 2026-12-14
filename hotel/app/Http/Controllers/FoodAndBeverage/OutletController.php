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
 * The outlets: the restaurants, bars and room-service points where food and drink is sold,
 * each with the tax its sales carry.
 */
class OutletController extends Controller
{
    private const TYPES = ['Restaurant', 'Bar', 'Room Service', 'Cafe'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Every outlet of the property, in the order they are set up, with the types to pick from.
     */
    public function index(Property $property): JsonResponse
    {
        $outlets = DB::table('fb_outlets')
            ->where('property_id', $property->getKey())
            ->orderBy('sort_order')->orderBy('name')
            ->get()
            ->map(fn (object $outlet): array => $this->present($outlet))
            ->values();

        return response()->json(['data' => ['outlets' => $outlets, 'types' => self::TYPES]]);
    }

    /**
     * Adds an outlet to the property.
     */
    public function store(Request $request, Property $property): JsonResponse
    {
        $validated = $this->validated($request, $property, required: true);

        $id = DB::table('fb_outlets')->insertGetId([
            'property_id' => $property->getKey(),
            'name' => $validated['name'],
            'type' => $validated['type'],
            'tax_percent' => $validated['tax_percent'],
            'sort_order' => DB::table('fb_outlets')->where('property_id', $property->getKey())->max('sort_order') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('fb.outlet_created', null, ['outlet' => $validated['name']], $property, $request->user());

        return response()->json(['data' => $this->find($property, $id)], Response::HTTP_CREATED);
    }

    /**
     * Changes an outlet's name, type or tax. Menu items and open checks keep their outlet.
     */
    public function update(Request $request, Property $property, int $outlet): JsonResponse
    {
        $record = $this->find($property, $outlet, raw: true);
        $validated = $this->validated($request, $property, required: false, ignoreId: $outlet);

        $changes = [];
        foreach (['name', 'type', 'tax_percent'] as $field) {
            if (array_key_exists($field, $validated) && (string) $validated[$field] !== (string) $record->{$field}) {
                $changes[$field] = $validated[$field];
            }
        }

        if ($changes !== []) {
            DB::table('fb_outlets')->where('id', $outlet)->update($changes + ['updated_at' => now()]);
            $this->audit->record('fb.outlet_updated', null, ['outlet' => $record->name, 'changes' => $changes], $property, $request->user());
        }

        return response()->json(['data' => $this->find($property, $outlet)]);
    }

    /**
     * Validates an outlet. Names are unique within the property. On update each field is optional.
     */
    private function validated(Request $request, Property $property, bool $required, ?int $ignoreId = null): array
    {
        $field = fn (array $rules): array => $required ? [...$rules, 'required'] : [...$rules, 'sometimes'];

        $uniqueName = Rule::unique('fb_outlets', 'name')
            ->where('property_id', $property->getKey())
            ->ignore($ignoreId);

        return $request->validate([
            'name' => $field(['string', 'max:120', $uniqueName]),
            'type' => $field([Rule::in(self::TYPES)]),
            'tax_percent' => $field(['numeric', 'min:0', 'max:100']),
        ]);
    }

    /**
     * One outlet as the screens show it, or the raw row when $raw is set.
     */
    private function find(Property $property, int $id, bool $raw = false): object|array
    {
        $row = DB::table('fb_outlets')->where('property_id', $property->getKey())->where('id', $id)->first();
        abort_if($row === null, Response::HTTP_NOT_FOUND);

        return $raw ? $row : $this->present($row);
    }

    /**
     * The fields the outlets screen shows for one outlet.
     */
    private function present(object $outlet): array
    {
        return [
            'id' => (int) $outlet->id,
            'name' => (string) $outlet->name,
            'type' => (string) $outlet->type,
            'tax_percent' => (float) $outlet->tax_percent,
        ];
    }
}
