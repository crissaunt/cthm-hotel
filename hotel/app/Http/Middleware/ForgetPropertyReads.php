<?php

namespace App\Http\Middleware;

use App\Models\Property;
use App\Support\PropertyReads;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * After any request that may change a property, drops the property's kept page answers (CachePropertyRead), so the
 * next read shows the change. A refused request drops them too: that costs one fresh read and can never hide a change.
 */
class ForgetPropertyReads
{
    public function handle(Request $request, Closure $next): Response
    {
        try {
            return $next($request);
        } finally {
            $property = $request->route('property');

            if ((int) config('cache.page_seconds') > 0 && $property !== null && ! $request->isMethodSafe()) {
                PropertyReads::forget($property instanceof Property ? $property->getKey() : (string) $property);
            }
        }
    }
}
