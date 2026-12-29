<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rate restriction rows for tests.
 */
final class Restrictions
{
    /**
     * A rule for 30 and 31 December 2026 that does nothing until the attributes switch something on.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function rule(int $propertyId, array $attributes = []): int
    {
        return DB::table('rate_restrictions')->insertGetId([
            'code' => 'RR-'.Str::random(10),
            'property_id' => $propertyId,
            'restriction_name' => 'Rule',
            'start_date' => '2026-12-30',
            'end_date' => '2026-12-31',
            'created_at' => now(),
            'updated_at' => now(),
            ...$attributes,
        ]);
    }

    public static function plan(int $propertyId, string $code, bool $default = false): int
    {
        return DB::table('rate_plans')->insertGetId([
            'property_id' => $propertyId, 'rate_plan_name' => $code, 'code' => $code, 'is_default' => $default,
            'modifier_type' => 'Percent', 'modifier_value' => 0, 'billing_basis' => 'Nightly', 'disabled' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }
}
