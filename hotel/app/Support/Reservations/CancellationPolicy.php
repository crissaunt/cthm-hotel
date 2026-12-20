<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Support\Folio\TaxResolver;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Works out what cancelling a booking costs.
 *
 * Which policy applies: the one stored on the booking when it was made ("booking"). Bookings made before policies were
 * stored use the hotel's policy in force now ("current"), and the quote says so.
 *
 * The rules, in order:
 *  1. A non-refundable rate: the whole stay, room only, before VAT.
 *  2. Cancellation tiers (Config, Cancellation policies): days before arrival = arrival date minus the business date,
 *     in whole days, never below 0. The tier that applies is the one with the smallest "days before" that is still
 *     at least that number. Its percentage is charged on the whole stay, room only, before VAT. No tier = no charge.
 *  3. No tiers: the hotel's free cancellation days and cancellation fee setting (None, First Night or Full Stay).
 *     Cancelling with fewer days left than the free days charges the first night or the whole stay, room only.
 *
 * The charge is posted with the "Cancellation Fee" transaction code, which decides its VAT. Without that code the
 * charge cannot be worked out and nothing is cancelled.
 */
final class CancellationPolicy
{
    public const CHARGE_TYPE = 'Cancellation Fee';

    public function __construct(private readonly TaxResolver $tax) {}

    /**
     * The hotel's policy as it stands, to store on a new booking.
     *
     * @return array{version: string, source: string, non_refundable: bool, tiers: list<array{days_before: int, percent: string, label: ?string}>, free_cancel_days: int, fee_basis: string}
     */
    public function current(Property $property, bool $nonRefundable = false): array
    {
        $tiers = DB::table('cancellation_tiers')
            ->where('property_id', $property->getKey())
            ->orderBy('days_before')
            ->orderBy('idx')
            ->get(['days_before', 'charge_pct', 'label'])
            ->map(fn (object $tier): array => [
                'days_before' => (int) $tier->days_before,
                'percent' => number_format((float) $tier->charge_pct, 4, '.', ''),
                'label' => $tier->label,
            ])->values()->all();

        $settings = DB::table('properties')->where('id', $property->getKey())->first(['free_cancel_days', 'cancellation_fee']);

        $rules = [
            'non_refundable' => $nonRefundable,
            'tiers' => $tiers,
            'free_cancel_days' => (int) ($settings->free_cancel_days ?? 0),
            'fee_basis' => (string) ($settings->cancellation_fee ?? 'None'),
        ];

        return ['version' => substr(sha1((string) json_encode($rules)), 0, 12), 'source' => 'booking'] + $rules;
    }

    /**
     * The policy that applies to a booking: the one stored with it, or the current one for older bookings.
     *
     * @return array<string, mixed>
     */
    public function forReservation(Property $property, object $reservation): array
    {
        $stored = is_string($reservation->cancellation_policy ?? null) ? json_decode($reservation->cancellation_policy, true) : null;

        if (is_array($stored) && isset($stored['version'])) {
            return $stored;
        }

        return ['source' => 'current'] + $this->current($property);
    }

    /**
     * The cancellation charge for a booking on the given business date, and what it leaves on the folio.
     *
     * @return array<string, mixed>
     */
    public function quote(Property $property, object $reservation, CarbonImmutable $businessDate): array
    {
        $policy = $this->forReservation($property, $reservation);
        $daysBefore = max(0, (int) $businessDate->startOfDay()->diffInDays(CarbonImmutable::parse($reservation->check_in_date)->startOfDay(), false));
        $stayCents = $this->stayCents($reservation);

        [$percentMicros, $basis, $rule] = $this->rule($policy, $daysBefore);
        $baseCents = $basis === 'First Night' ? $this->firstNightCents($reservation) : ($basis === 'Full Stay' ? $stayCents : 0);
        $feeCents = Money::divRound($baseCents * $percentMicros, 1_000_000);

        $tax = null;
        $split = ['net' => 0, 'tax' => 0, 'total' => 0];

        if ($feeCents > 0) {
            $tax = $this->tax->forChargeType($property, self::CHARGE_TYPE);
            $split = TaxResolver::split($feeCents, $tax['rate_micros'], $tax['inclusive']);
        }

        return [
            'policy_version' => $policy['version'],
            'policy_source' => $policy['source'],
            'rule' => $rule,
            'days_before_arrival' => $daysBefore,
            'basis' => $basis,
            'basis_amount' => Money::float($baseCents),
            'percent' => number_format($percentMicros / 10_000, 4, '.', ''),
            'fee_cents' => $feeCents,
            'fee' => ['net' => Money::float($split['net']), 'vat' => Money::float($split['tax']), 'total' => Money::float($split['total'])],
            'fee_total_cents' => $split['total'],
            'vat_rate' => $tax['rate'] ?? null,
            'vat_inclusive' => $tax['inclusive'] ?? null,
            'business_date' => $businessDate->toDateString(),
        ];
    }

    /**
     * @param  array<string, mixed>  $policy
     * @return array{0: int, 1: string, 2: string} rate in millionths (100% = 1,000,000), basis, rule text
     */
    private function rule(array $policy, int $daysBefore): array
    {
        if ($policy['non_refundable'] ?? false) {
            return [1_000_000, 'Full Stay', 'Non-refundable rate: the whole stay is charged.'];
        }

        $tiers = $policy['tiers'] ?? [];

        if ($tiers !== []) {
            foreach ($tiers as $tier) {
                if ($daysBefore <= (int) $tier['days_before']) {
                    $label = $tier['label'] ?: "Within {$tier['days_before']} days of arrival";

                    return [Money::rateMicros($tier['percent']), 'Full Stay', "{$label}: {$this->percentText($tier['percent'])} of the stay."];
                }
            }

            return [0, 'None', "More than {$tiers[array_key_last($tiers)]['days_before']} days before arrival: free."];
        }

        $free = (int) ($policy['free_cancel_days'] ?? 0);
        $basis = (string) ($policy['fee_basis'] ?? 'None');

        if ($basis === 'None' || $daysBefore >= $free) {
            return [0, 'None', $basis === 'None' ? 'No cancellation charge is set.' : "{$free} or more days before arrival: free."];
        }

        return [1_000_000, $basis, "Fewer than {$free} days before arrival: ".($basis === 'First Night' ? 'the first night' : 'the whole stay').' is charged.'];
    }

    private function percentText(string $percent): string
    {
        return rtrim(rtrim($percent, '0'), '.').'%';
    }

    /**
     * The room charge for the whole stay before VAT, as booked.
     */
    private function stayCents(object $reservation): int
    {
        return Money::cents($reservation->amount_before_tax ?? 0);
    }

    /**
     * The first night's room rate before VAT: the stored night rate, else the stay spread evenly over the nights.
     */
    private function firstNightCents(object $reservation): int
    {
        $rate = DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->orderBy('stay_date')->orderBy('idx')->value('rate');

        if ($rate !== null) {
            return min(Money::cents($rate), $this->stayCents($reservation));
        }

        return Money::divRound($this->stayCents($reservation), max(1, (int) ($reservation->nights ?? 1)));
    }
}
