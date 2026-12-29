<?php

namespace App\Http\Middleware;

use App\Models\Property;
use App\Support\PropertyReads;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps the answer of a read-only property page in the cache for a short time, per user and per query.
 *
 * It runs after the sign-in, permission and property checks, so those are made on every request. Any change made in
 * the property (ForgetPropertyReads) drops the kept answers. The version is read before the page is built: a change
 * that lands while it is being built starts a new version, and the outdated answer is never served.
 */
class CachePropertyRead
{
    public function handle(Request $request, Closure $next): Response
    {
        $seconds = (int) config('cache.page_seconds');
        $property = $request->route('property');

        if ($seconds <= 0 || ! $request->isMethod('GET') || ! $property instanceof Property) {
            return $next($request);
        }

        $query = $request->query();
        ksort($query);

        $key = 'property-reads:'.$property->getKey().':'.PropertyReads::version($property->getKey())
            .':'.$request->user()?->getAuthIdentifier()
            .':'.sha1($request->path().'?'.http_build_query($query));

        $kept = Cache::get($key);

        if (is_string($kept)) {
            $response = JsonResponse::fromJsonString($kept);
            $response->headers->set('X-Page-Cache', 'hit');

            return $response;
        }

        $response = $next($request);

        if ($response instanceof JsonResponse && $response->getStatusCode() === Response::HTTP_OK) {
            Cache::put($key, (string) $response->getContent(), $seconds);
            $response->headers->set('X-Page-Cache', 'miss');
        }

        return $response;
    }
}
