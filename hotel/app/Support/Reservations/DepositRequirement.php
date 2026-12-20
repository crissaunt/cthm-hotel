<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * The advance a booking should carry under the hotel's deposit policy (Config, Deposit policies). It applies only when
 * the hotel has exactly one enabled policy; with none or several, no requirement is worked out and the answer says why.
 * A requirement is shown, never collected or refunded by itself.
 */
final class DepositRequirement
{
    /**
     * @return array{required: ?float, policy: ?string, note: ?string}
     */
    public function for(Property $property, int $totalCents, int $firstNightCents): array
    {
        $policies = DB::table('deposit_policies')->where('property_id', $property->getKey())->where('disabled', false)->get(['name', 'deposit_type', 'deposit_value']);

        if ($policies->count() !== 1) {
            return ['required' => null, 'policy' => null, 'note' => $policies->isEmpty() ? 'No deposit policy is set up.' : 'More than one deposit policy is enabled, so none is applied.'];
        }

        $policy = $policies->first();
        $cents = match ($policy->deposit_type) {
            'Percent' => Money::divRound($totalCents * Money::rateMicros($policy->deposit_value ?? 0), 1_000_000),
            'Amount' => min($totalCents, Money::cents($policy->deposit_value ?? 0)),
            'First Night' => $firstNightCents,
            default => null,
        };

        return ['required' => $cents === null ? null : Money::float($cents), 'policy' => (string) $policy->name, 'note' => null];
    }
}
