<?php

namespace App\Http\Controllers\Hotel;

use App\Http\Controllers\Controller;
use App\Http\Resources\RoleResource;
use App\Http\Resources\UserResource;
use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * Staff of one hotel, managed from the hotel portal.
 *
 * A hotel admin can only manage accounts assigned to the hotel, never their own
 * account and never system-level accounts (those with properties.access_all).
 * They can only hand out roles whose permissions they hold themselves.
 */
class StaffController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Property $property): AnonymousResourceCollection
    {
        return UserResource::collection(
            $property->users()->with('roles.permissions', 'properties')->orderBy('name')->get()
        );
    }

    /**
     * Roles the current user may give to staff.
     */
    public function assignableRoles(Request $request, Property $property): AnonymousResourceCollection
    {
        return RoleResource::collection($this->assignable($this->actor($request)));
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        $actor = $this->actor($request);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'confirmed', Password::defaults()],
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['integer', Rule::in($this->assignable($actor)->modelKeys())],
        ]);

        $user = DB::transaction(function () use ($validated, $property): User {
            $user = User::create([
                'name' => $validated['name'],
                'email' => mb_strtolower($validated['email']),
                'password' => $validated['password'],
            ]);
            $user->roles()->sync($validated['role_ids']);
            $user->properties()->attach($property);

            return $user;
        });

        $this->audit->record('staff.created', $user, [
            'name' => $user->name,
            'email' => $user->email,
            'roles' => $user->roles()->pluck('name')->sort()->values()->all(),
        ], $property);

        return (new UserResource($user->load('roles.permissions', 'properties')))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function update(Request $request, Property $property, User $user): UserResource|JsonResponse
    {
        if ($refusal = $this->refuse($request, $property, $user)) {
            return $refusal;
        }

        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:255', Rule::unique(User::class)->ignore($user)],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if (isset($validated['email'])) {
            $validated['email'] = mb_strtolower($validated['email']);
        }

        $user->update($validated);

        if ($user->wasChanged()) {
            $this->audit->record('staff.updated', $user, ['changes' => $user->getChanges()], $property);
        }

        if ($user->wasChanged('is_active') && ! $user->is_active) {
            $user->tokens()->delete();
        }

        return new UserResource($user->load('roles.permissions', 'properties'));
    }

    /**
     * Replace the roles this actor can hand out. Roles the actor cannot assign are kept.
     */
    public function syncRoles(Request $request, Property $property, User $user): UserResource|JsonResponse
    {
        if ($refusal = $this->refuse($request, $property, $user)) {
            return $refusal;
        }

        $assignable = $this->assignable($this->actor($request))->modelKeys();

        $validated = $request->validate([
            'role_ids' => ['present', 'array'],
            'role_ids.*' => ['integer', Rule::in($assignable)],
        ]);

        $before = $user->roles()->pluck('name')->sort()->values()->all();
        $kept = $user->roles()->whereKeyNot($assignable)->pluck('roles.id')->all();

        $user->roles()->sync([...$kept, ...$validated['role_ids']]);

        $this->audit->record('staff.roles_changed', $user, [
            'before' => $before,
            'after' => $user->roles()->pluck('name')->sort()->values()->all(),
        ], $property);

        return new UserResource($user->load('roles.permissions', 'properties'));
    }

    public function resetPassword(Request $request, Property $property, User $user): JsonResponse
    {
        if ($refusal = $this->refuse($request, $property, $user)) {
            return $refusal;
        }

        $validated = $request->validate([
            'password' => ['required', 'confirmed', Password::defaults()],
        ]);

        $user->update(['password' => $validated['password']]);
        $user->tokens()->delete();

        $this->audit->record('staff.password_reset', $user, [], $property);

        return response()->json(['message' => 'Password reset. The user has been signed out on all devices.']);
    }

    /**
     * Remove the user's access to this hotel. The account itself is kept.
     */
    public function destroy(Request $request, Property $property, User $user): JsonResponse|Response
    {
        if ($refusal = $this->refuse($request, $property, $user)) {
            return $refusal;
        }

        $user->properties()->detach($property);

        $this->audit->record('staff.removed', $user, ['email' => $user->email], $property);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        /** @var User $actor */
        $actor = $request->user();

        return $actor;
    }

    /**
     * Non-system roles whose every permission the actor holds.
     *
     * @return Collection<int, Role>
     */
    private function assignable(User $actor): Collection
    {
        $held = $actor->roles()->with('permissions')->get()
            ->flatMap(fn (Role $role) => $role->permissions->pluck('key'))
            ->unique();

        return Role::query()
            ->where('is_system', false)
            ->with('permissions')
            ->orderBy('name')
            ->get()
            ->filter(fn (Role $role) => $role->permissions->pluck('key')->diff($held)->isEmpty())
            ->values();
    }

    private function refuse(Request $request, Property $property, User $user): ?JsonResponse
    {
        abort_unless($property->users()->whereKey($user->getKey())->exists(), 404);

        if ($user->is($request->user())) {
            return response()->json(['message' => 'You cannot change your own account here.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($user->hasPermission('properties.access_all')) {
            return response()->json(['message' => 'This account is managed by the system administrator.'], Response::HTTP_FORBIDDEN);
        }

        return null;
    }
}
