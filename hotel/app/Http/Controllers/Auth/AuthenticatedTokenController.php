<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Resources\UserResource;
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

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => new UserResource($user),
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
