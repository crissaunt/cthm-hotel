<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\ApplyRoleProfileRequest;
use App\Http\Requests\Users\SyncUserRolesRequest;
use App\Http\Resources\UserResource;
use App\Models\RoleProfile;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class UserRoleController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Replace the user's roles with the given set.
     */
    public function sync(SyncUserRolesRequest $request, User $user): UserResource|JsonResponse
    {
        if ($user->is($request->user())) {
            return $this->cannotChangeOwnAccess();
        }

        $before = $user->roles()->pluck('name')->sort()->values()->all();

        $user->roles()->sync($request->validated('role_ids'));

        $this->audit->record('user.roles_changed', $user, [
            'before' => $before,
            'after' => $user->roles()->pluck('name')->sort()->values()->all(),
        ]);

        return new UserResource($user->refresh());
    }

    /**
     * Give the user a job position: their roles become exactly the profile's roles.
     */
    public function applyProfile(ApplyRoleProfileRequest $request, User $user): UserResource|JsonResponse
    {
        if ($user->is($request->user())) {
            return $this->cannotChangeOwnAccess();
        }

        $profile = RoleProfile::query()->with('roles')->findOrFail($request->integer('role_profile_id'));

        $before = $user->roles()->pluck('name')->sort()->values()->all();

        $user->roles()->sync($profile->roles->pluck('id'));

        $this->audit->record('user.role_profile_applied', $user, [
            'profile' => $profile->name,
            'before' => $before,
            'after' => $user->roles()->pluck('name')->sort()->values()->all(),
        ]);

        return new UserResource($user->refresh());
    }

    private function cannotChangeOwnAccess(): JsonResponse
    {
        return response()->json([
            'message' => 'You cannot change your own roles or property access.',
        ], Response::HTTP_UNPROCESSABLE_ENTITY);
    }
}
