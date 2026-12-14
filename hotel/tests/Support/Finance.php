<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Transaction codes for feature tests, so charges have a VAT setup to resolve.
 */
final class Finance
{
    /**
     * @param  array<string, array{0: string, 1: float|int, 2?: bool}>  $codes  code => [charge type, VAT %, amounts include VAT]
     */
    public static function taxCodes(int $propertyId, array $codes = []): void
    {
        $codes = $codes ?: [
            'T-ROOM' => ['Room', 12],
            'T-FNB' => ['Food & Beverage', 12],
            'T-MINI' => ['Minibar', 12],
            'T-MISC' => ['Misc', 12],
            'T-LAUNDRY' => ['Laundry', 12],
            'T-DAMAGE' => ['Stolen / Damaged Items', 12],
        ];

        foreach ($codes as $code => $setup) {
            DB::table('transaction_codes')->insert([
                'code' => $code.'-'.$propertyId,
                'description' => $setup[0],
                'property_id' => $propertyId,
                'txn_type' => 'Revenue',
                'charge_type' => $setup[0],
                'default_tax_rate' => $setup[1],
                'tax_inclusive' => $setup[2] ?? false,
                'is_alcohol' => false,
                'disabled' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}
