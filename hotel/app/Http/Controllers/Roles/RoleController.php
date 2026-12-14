<?php

namespace App\Http\Controllers\Roles;

use App\Http\Controllers\Controller;
use App\Http\Requests\Roles\RoleRequest;
use App\Http\Resources\RoleResource;
use App\Models\Permission;
use App\Models\Role;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class RoleController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(): AnonymousResourceCollection
    {
        return RoleResource::collection(Role::query()->with('permissions')->orderBy('name')->get());
    }

    public function show(Role $role): RoleResource
    {
        return new RoleResource($role->load('permissions'));
    }

    public function store(RoleRequest $request): JsonResponse
    {
        $role = DB::transaction(function () use ($request): Role {
            $role = Role::create($request->safe()->only(['name', 'description']));
            $role->permissions()->sync($this->permissionIds($request->validated('permissions', [])));

            return $role;
        });

        $this->audit->record('role.created', $role, ['attributes' => $role->getAttributes()]);

        return (new RoleResource($role->load('permissions')))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(RoleRequest $request, Role $role): RoleResource|JsonResponse
    {
        if ($role->is_system) {
            return $this->systemRoleIsProtected();
        }

        DB::transaction(function () use ($request, $role): void {
            $role->update($request->safe()->only(['name', 'description']));

            if ($request->has('permissions')) {
                $role->permissions()->sync($this->permissionIds($request->validated('permissions')));
            }
        });

        $this->audit->record('role.updated', $role, ['changes' => $role->getChanges()]);

        return new RoleResource($role->load('permissions'));
    }

    public function destroy(Role $role): Response|JsonResponse
    {
        if ($role->is_system) {
            return $this->systemRoleIsProtected();
        }

        if ($role->users()->exists()) {
            return response()->json([
                'message' => 'Remove this role from all users before deleting it.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $this->audit->record('role.deleted', $role, ['name' => $role->name]);

        $role->delete();

        return response()->noContent();
    }

    /**
     * @param  array<int, string>  $keys
     * @return list<int>
     */
    private function permissionIds(array $keys): array
    {
        return Permission::query()->whereIn('key', $keys)->pluck('id')->all();
    }

    private function systemRoleIsProtected(): JsonResponse
    {
        return response()->json([
            'message' => 'This is a system role and cannot be changed or deleted.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
