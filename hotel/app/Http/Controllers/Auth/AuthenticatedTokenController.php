<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\PropertyResource;
use App\Http\Resources\UserResource;
use App\Models\Property;
use App\Models\Role;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

class AuthenticatedTokenController extends Controller
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Log in: check the credentials and issue a new API token.
     */
    public function store(LoginRequest $request): JsonResponse
    {
        $user = $request->authenticate();

        $token = $user->createToken($request->deviceName());

        $this->audit->record('auth.login', $user, ['device' => $request->deviceName()], null, $user);

        // Read once here for the answer below, and remembered for the permission checks it needs.
        $user->loadMissing('roles.permissions', 'properties');
        $user->rememberAccess(
            $user->roles->flatMap(fn (Role $role) => $role->permissions->pluck('key'))->unique()->values()->all(),
            $user->properties->modelKeys(),
        );

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
            // The hotels the user can open, so the first page does not wait for another request to learn them.
            'properties' => $user->hasPermission('properties.view') ? PropertyResource::collection(Property::visibleTo($user)->limit((new Property)->getPerPage())->get()) : null,
        ], Response::HTTP_CREATED);
    }

    /**
     * Log out: revoke the token that made this request.
     */
    public function destroy(Request $request): Response
    {
        $token = $request->user()->currentAccessToken();

        $this->audit->record('auth.logout', $request->user(), ['device' => $token instanceof PersonalAccessToken ? $token->name : null]);

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->noContent();
    }
}
