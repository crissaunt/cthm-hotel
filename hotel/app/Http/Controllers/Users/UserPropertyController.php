<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Http\Requests\Users\SyncUserPropertiesRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class UserPropertyController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Replace the properties this user may work in.
     */
    public function sync(SyncUserPropertiesRequest $request, User $user): UserResource|JsonResponse
    {
        if ($user->is($request->user())) {
            return response()->json([
                'message' => 'You cannot change your own roles or property access.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $before = $user->properties()->pluck('property_name')->sort()->values()->all();

        $user->properties()->sync($request->validated('property_ids'));

        $this->audit->record('user.properties_changed', $user, [
            'before' => $before,
            'after' => $user->properties()->pluck('property_name')->sort()->values()->all(),
        ]);

        return new UserResource($user->refresh());
    }
}
