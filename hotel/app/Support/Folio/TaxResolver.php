<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Works out the VAT on a folio charge from the hotel's transaction codes. Every charge posting service uses it,
 * so the same charge type is taxed the same way everywhere. A charge type with no usable code is refused:
 * the folio never falls back to zero tax.
 */
final class TaxResolver
{
    /**
     * The enabled revenue code for a charge type: the hotel's own code first, then a code shared by all hotels.
     *
     * @return array{id: int, code: string, rate: string, rate_micros: int, inclusive: bool}
     */
    public function forChargeType(Property $property, string $chargeType): array
    {
        $codes = DB::table('transaction_codes')
            ->where('charge_type', $chargeType)
            ->where('txn_type', 'Revenue')
            ->where('disabled', false)
            ->where(fn ($query) => $query->where('property_id', $property->getKey())->orWhereNull('property_id'))
            ->get(['id', 'code', 'property_id', 'default_tax_rate', 'tax_inclusive']);

        $own = $codes->where('property_id', $property->getKey());
        $candidates = $own->isNotEmpty() ? $own : $codes;

        if ($candidates->isEmpty()) {
            throw ValidationException::withMessages([
                'charge_type' => "No transaction code is set up for \"{$chargeType}\", so its VAT is unknown. Ask an admin to add one under Config, Transaction codes.",
            ]);
        }

        if ($candidates->count() > 1) {
            throw ValidationException::withMessages([
                'charge_type' => "More than one transaction code is set up for \"{$chargeType}\" ({$candidates->pluck('code')->join(', ')}). Ask an admin to disable all but one.",
            ]);
        }

        $code = $candidates->first();

        if ($code->default_tax_rate === null) {
            throw ValidationException::withMessages([
                'charge_type' => "The transaction code {$code->code} has no tax rate. Ask an admin to set one, 0 if the charge is not taxed.",
            ]);
        }

        $micros = Money::rateMicros($code->default_tax_rate);

        if ($micros < 0 || $micros > 1_000_000) {
            throw ValidationException::withMessages(['charge_type' => "The transaction code {$code->code} has a tax rate outside 0 to 100%."]);
        }

        return [
            'id' => (int) $code->id,
            'code' => (string) $code->code,
            'rate' => self::rateText($micros),
            'rate_micros' => $micros,
            'inclusive' => (bool) $code->tax_inclusive,
        ];
    }

    /**
     * Splits an entered amount into net, tax and total centavos. An exclusive amount is the net; an inclusive one is the total.
     *
     * @return array{net: int, tax: int, total: int}
     */
    public static function split(int $amountCents, int $rateMicros, bool $inclusive): array
    {
        if ($inclusive) {
            $net = Money::divRound($amountCents * 1_000_000, 1_000_000 + $rateMicros);

            return ['net' => $net, 'tax' => $amountCents - $net, 'total' => $amountCents];
        }

        $tax = Money::divRound($amountCents * $rateMicros, 1_000_000);

        return ['net' => $amountCents, 'tax' => $tax, 'total' => $amountCents + $tax];
    }

    /** The rate as decimal text for the gst_rate column, e.g. 12.0000. */
    public static function rateText(int $micros): string
    {
        return intdiv($micros, 10_000).'.'.str_pad((string) ($micros % 10_000), 4, '0', STR_PAD_LEFT);
    }
}
