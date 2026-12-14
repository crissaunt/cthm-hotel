<?php

namespace App\Http\Middleware;

use App\Models\Property;
use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For routes with a {property} parameter: refuse users not assigned to it.
 */
class EnsurePropertyAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $property = $request->route('property');
        $user = $request->user();

        if (! $property instanceof Property || ! $user instanceof User || ! $user->canAccessProperty($property)) {
            abort(403, 'You do not have access to this property.');
        }

        return $next($request);
    }
}
