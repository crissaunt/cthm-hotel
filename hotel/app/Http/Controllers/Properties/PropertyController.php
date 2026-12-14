<?php

namespace App\Http\Controllers\Properties;

use App\Http\Controllers\Controller;
use App\Http\Requests\Properties\PropertyRequest;
use App\Http\Resources\PropertyResource;
use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class PropertyController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly BusinessDate $businessDate,
    ) {}

    /**
     * Properties the user can see: all with properties.access_all, otherwise assigned ones.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        /** @var User $user */
        $user = $request->user();

        $query = Property::query()->orderBy('property_name');

        if (! $user->hasPermission('properties.access_all')) {
            $query->whereIn('id', $user->properties()->select('properties.id'));
        }

        return PropertyResource::collection($query->paginate(15));
    }

    public function store(PropertyRequest $request): JsonResponse
    {
        $property = Property::create($request->validated());

        $this->businessDate->current($property);

        $this->audit->record('property.created', $property, ['attributes' => $property->getAttributes()], $property);

        return (new PropertyResource($property))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(Property $property): PropertyResource
    {
        return new PropertyResource($property);
    }

    public function update(PropertyRequest $request, Property $property): PropertyResource
    {
        $property->update($request->validated());

        $this->audit->record('property.updated', $property, ['changes' => $property->getChanges()], $property);

        return new PropertyResource($property);
    }
}
