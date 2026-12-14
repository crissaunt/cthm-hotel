<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Money as integer centavos. Amounts are parsed from their decimal text, never through a float,
 * and converted back to two-decimal text once, at the edge.
 */
final class Money
{
    /**
     * Parses a decimal amount ("1234.5", 1234.5, "-12.345") into centavos, rounding half away from zero
     * on the third decimal. Floats are formatted first, so 0.1 + 0.2 style noise never reaches the sum.
     */
    public static function cents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value)) {
            return $value * 100;
        }

        $text = is_float($value) ? number_format($value, 6, '.', '') : trim((string) $value);

        if (! preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $parts) || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            throw new InvalidArgumentException("Not a money amount: {$text}");
        }

        $negative = ($parts[1] ?? '') === '-';
        $whole = (int) ($parts[2] === '' ? '0' : $parts[2]);
        $fraction = str_pad($parts[3] ?? '', 3, '0');
        $cents = $whole * 100 + (int) substr($fraction, 0, 2);

        if ((int) $fraction[2] >= 5) {
            $cents++;
        }

        return $negative ? -$cents : $cents;
    }

    /** Two-decimal text for a database column. */
    public static function decimal(int $cents): string
    {
        $sign = $cents < 0 ? '-' : '';
        $cents = abs($cents);

        return $sign.intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** A float for JSON responses. Only ever built from exact centavos. */
    public static function float(int $cents): float
    {
        return (float) self::decimal($cents);
    }

    /**
     * A tax percent with up to four decimals as an exact integer: percent × 10,000 (12% = 120000).
     * Tax on a net amount in centavos is then net × rate / 1,000,000.
     */
    public static function rateMicros(mixed $percent): int
    {
        return self::scaled($percent, 4);
    }

    /**
     * Integer division of $numerator by $denominator, rounding half away from zero.
     */
    public static function divRound(int $numerator, int $denominator): int
    {
        if ($denominator === 0) {
            throw new InvalidArgumentException('Division by zero.');
        }

        $negative = ($numerator < 0) !== ($denominator < 0);
        $numerator = abs($numerator);
        $denominator = abs($denominator);
        $quotient = intdiv($numerator, $denominator);

        if (($numerator % $denominator) * 2 >= $denominator) {
            $quotient++;
        }

        return $negative ? -$quotient : $quotient;
    }

    private static function scaled(mixed $value, int $places): int
    {
        $text = is_float($value) ? number_format($value, $places + 2, '.', '') : trim((string) ($value ?? '0'));

        if (! preg_match('/^([+-])?(\d*)(?:\.(\d*))?$/', $text, $parts) || ($parts[2] === '' && ($parts[3] ?? '') === '')) {
            throw new InvalidArgumentException("Not a number: {$text}");
        }

        $fraction = str_pad($parts[3] ?? '', $places, '0');
        $scaled = (int) ($parts[2] === '' ? '0' : $parts[2]) * (10 ** $places) + (int) substr($fraction, 0, $places);

        return ($parts[1] ?? '') === '-' ? -$scaled : $scaled;
    }
}
