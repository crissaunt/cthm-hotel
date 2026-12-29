<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The version of a property's kept page answers. Every kept answer carries the version it was read under, so a new
 * version makes all of the property's older answers unreachable at once. They then expire on their own.
 */
final class PropertyReads
{
    private const KEEP_VERSION_SECONDS = 86400;

    public static function version(int|string $propertyId): string
    {
        $version = Cache::get(self::key($propertyId));

        return is_string($version) ? $version : self::forget($propertyId);
    }

    /**
     * Drops every kept answer of the property, by starting a new version.
     */
    public static function forget(int|string $propertyId): string
    {
        $version = (string) Str::ulid();
        Cache::put(self::key($propertyId), $version, self::KEEP_VERSION_SECONDS);

        return $version;
    }

    private static function key(int|string $propertyId): string
    {
        return "property-reads:{$propertyId}:version";
    }
}
