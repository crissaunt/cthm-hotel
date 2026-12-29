<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\ResetUserPasswordRequest;
use App\Http\Requests\Users\StoreUserRequest;
use App\Http\Requests\Users\UpdateUserRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

/**
 * Staff accounts. Accounts are deactivated rather than deleted, so records
 * that point at a user keep their history.
 */
class UserController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $users = User::query()
            ->with('roles.permissions', 'properties')
            ->when($request->filled('search'), function (Builder $query) use ($request): void {
                // PostgreSQL tells capitals apart in "like", so both sides are compared in lower case.
                $term = '%'.$request->string('search')->trim()->lower()->toString().'%';

                $query->where(fn (Builder $q) => $q->whereRaw('lower(name) like ?', [$term])->orWhereRaw('lower(email) like ?', [$term]));
            })
            ->orderBy('name')
            ->paginate(15);

        return UserResource::collection($users);
    }

    public function store(StoreUserRequest $request): JsonResponse
    {
        $user = User::create($request->safe()->only(['name', 'email', 'password', 'is_active']));

        $this->audit->record('user.created', $user, ['attributes' => $user->getAttributes()]);

        return (new UserResource($user))
            ->response()
            ->setStatusCode(Response::HTTP_CREATED);
    }

    public function show(User $user): UserResource
    {
        return new UserResource($user);
    }

    /**
     * Update details or active status. Deactivating signs the account out everywhere.
     * An actor cannot deactivate their own account.
     */
    public function update(UpdateUserRequest $request, User $user): UserResource|JsonResponse
    {
        $deactivates = $request->has('is_active') && ! $request->boolean('is_active');

        if ($deactivates && $user->is($request->user())) {
            return response()->json([
                'message' => 'You cannot deactivate your own account.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $user->update($request->validated());

        $this->audit->record('user.updated', $user, ['changes' => $user->getChanges()]);

        if ($deactivates) {
            $user->tokens()->delete();
        }

        return new UserResource($user);
    }

    /**
     * Set a new password and sign the user out everywhere.
     */
    public function resetPassword(ResetUserPasswordRequest $request, User $user): JsonResponse
    {
        $user->update(['password' => $request->validated('password')]);
        $user->tokens()->delete();

        $this->audit->record('user.password_reset', $user);

        return response()->json([
            'message' => 'Password reset. The user has been signed out on all devices.',
        ]);
    }
}
