<?php

namespace App\Http\Controllers\Config;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\Config\ConfigRegistry;
use App\Support\Config\ConfigResource;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Hotel configuration for one property: room types, rooms, rates, policies and codes.
 * Which fields exist and how they validate comes from ConfigRegistry.
 */
class ConfigController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function resources(): JsonResponse
    {
        return response()->json([
            'data' => array_values(array_map(fn (ConfigResource $r) => $r->schema(), ConfigRegistry::all())),
        ]);
    }

    public function index(Property $property, string $resource): JsonResponse
    {
        $definition = ConfigRegistry::get($resource);

        return response()->json([
            'data' => $definition->query($property)->get()->map(fn (Model $record) => $definition->serialize($record))->values(),
        ]);
    }

    public function show(Property $property, string $resource, int $record): JsonResponse
    {
        $definition = ConfigRegistry::get($resource);

        return response()->json(['data' => $definition->serialize($definition->find($property, $record))]);
    }

    public function store(Request $request, Property $property, string $resource): JsonResponse
    {
        $definition = ConfigRegistry::get($resource);
        $validated = $definition->withDefaults($request->validate($definition->rules($property, null)), creating: true);
        $definition->assertValid($validated);

        try {
            $record = DB::transaction(function () use ($definition, $property, $validated): Model {
                $record = new $definition->model;
                $record->forceFill(Arr::except($validated, array_keys($definition->multiRelations())));
                $record->setAttribute('property_id', $property->getKey());

                if ($code = $definition->nextCode()) {
                    $record->setAttribute('code', $code);
                }

                $record->save();
                $this->syncRelations($definition, $record, $validated);

                return $record;
            });
        } catch (QueryException $e) {
            return $this->notSaved($e);
        }

        $data = $definition->serialize($definition->find($property, (int) $record->getKey()));

        $this->audit->record('config.created', $record, ['resource' => $resource, 'attributes' => $data], $property);

        return response()->json(['data' => $data], Response::HTTP_CREATED);
    }

    public function update(Request $request, Property $property, string $resource, int $record): JsonResponse
    {
        $definition = ConfigRegistry::get($resource);
        $model = $definition->find($property, $record);
        $validated = $definition->withDefaults($request->validate($definition->rules($property, $model)), creating: false);
        $before = $definition->serialize($model);
        $definition->assertValid([...$before, ...$validated]);

        try {
            DB::transaction(function () use ($definition, $model, $validated): void {
                $model->forceFill(Arr::except($validated, array_keys($definition->multiRelations())));
                $model->save();
                $this->syncRelations($definition, $model, $validated);
            });
        } catch (QueryException $e) {
            return $this->notSaved($e);
        }

        $after = $definition->serialize($definition->find($property, $record));

        $changes = [];
        foreach ($after as $field => $value) {
            if (($before[$field] ?? null) !== $value) {
                $changes[$field] = ['from' => $before[$field] ?? null, 'to' => $value];
            }
        }

        if ($changes !== []) {
            $this->audit->record('config.updated', $model, ['resource' => $resource, 'changes' => $changes], $property);
        }

        return response()->json(['data' => $after]);
    }

    public function destroy(Property $property, string $resource, int $record): JsonResponse|Response
    {
        $definition = ConfigRegistry::get($resource);
        $model = $definition->find($property, $record);
        $snapshot = $definition->serialize($model);

        try {
            DB::transaction(fn () => $model->delete());
        } catch (QueryException) {
            return response()->json([
                'message' => 'This record is in use and cannot be deleted. Disable it instead.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->audit->record('config.deleted', $model, ['resource' => $resource, 'attributes' => $snapshot], $property);

        return response()->noContent();
    }

    /**
     * A database refusal (a missing value, a duplicate) as a message the user can act on, not raw SQL.
     */
    private function notSaved(QueryException $e): JsonResponse
    {
        report($e);

        return response()->json([
            'message' => 'This record could not be saved. Check that every value is filled in and not already used, then try again.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function syncRelations(ConfigResource $definition, Model $record, array $validated): void
    {
        foreach ($definition->multiRelations() as $input => $relation) {
            if (array_key_exists($input, $validated)) {
                $record->{$relation}()->sync($validated[$input] ?? []);
            }
        }
    }
}
