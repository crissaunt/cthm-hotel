<?php

namespace App\Http\Controllers\RoleProfiles;

use App\Http\Controllers\Controller;
use App\Http\Requests\RoleProfiles\RoleProfileRequest;
use App\Http\Resources\RoleProfileResource;
use App\Models\RoleProfile;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RoleProfileController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): AnonymousResourceCollection
    {
        return RoleProfileResource::collection(RoleProfile::query()->with('roles')->orderBy('name')->get());
    }

    public function show(RoleProfile $roleProfile): RoleProfileResource
    {
        return new RoleProfileResource($roleProfile->load('roles'));
    }

    public function store(RoleProfileRequest $request): JsonResponse
    {
        $profile = DB::transaction(function () use ($request): RoleProfile {
            $profile = RoleProfile::create($request->safe()->only(['name', 'description']));
            $profile->roles()->sync($request->validated('role_ids', []));

            return $profile;
        });

        $this->audit->record('role_profile.created', $profile, ['attributes' => $profile->getAttributes()]);

        return (new RoleProfileResource($profile->load('roles')))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(RoleProfileRequest $request, RoleProfile $roleProfile): RoleProfileResource
    {
        DB::transaction(function () use ($request, $roleProfile): void {
            $roleProfile->update($request->safe()->only(['name', 'description']));

            if ($request->has('role_ids')) {
                $roleProfile->roles()->sync($request->validated('role_ids'));
            }
        });

        $this->audit->record('role_profile.updated', $roleProfile, ['changes' => $roleProfile->getChanges()]);

        return new RoleProfileResource($roleProfile->load('roles'));
    }
}
