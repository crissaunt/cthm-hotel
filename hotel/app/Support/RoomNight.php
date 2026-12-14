<?php

namespace App\Support;

/**
 * The nightly room rate the night audit posts. The room count report uses the same calculation so the two never disagree.
 */
final class RoomNight
{
    /**
     * A night's own rate when the stay has one for that date (seasons and rate plans set it when booked).
     * Otherwise the stay's total is spread evenly over its nights, which is how stays booked before night rates were stored are priced.
     *
     * @param  ?object  $night  A reservation_night_rates row for the date: rate and gst_rate.
     * @return array{amount: float, tax: float, total: float}
     */
    public static function nightly(object $stay, ?object $night = null): array
    {
        if ($night !== null) {
            $amount = round((float) $night->rate, 2);
            $tax = round($amount * (float) $night->gst_rate / 100, 2);

            return ['amount' => $amount, 'tax' => $tax, 'total' => round($amount + $tax, 2)];
        }

        $nights = max((int) $stay->nights, 1);
        $amount = round((float) $stay->amount_before_tax / $nights, 2);
        $tax = round((float) $stay->tax_amount / $nights, 2);

        return ['amount' => $amount, 'tax' => $tax, 'total' => round($amount + $tax, 2)];
    }
}
