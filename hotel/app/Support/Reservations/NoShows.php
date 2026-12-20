<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\TaxResolver;
use App\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marks a confirmed booking whose guest never arrived as a no-show, and charges it only when the booking was guaranteed.
 *
 * Guaranteed means money or written proof is on record: an advance paid, a security deposit held, or a guarantee the
 * desk recorded with its reference (a card pre-authorisation, a company letter or a travel agent voucher). A payment
 * method chosen at booking, or a company name on the booking, is not a guarantee.
 *
 * Cutoff: the hotel's no-show timing. "At audit for arrival date" allows it from the arrival date's business day; "One
 * day later" only from the day after. The charge is the hotel's no-show setting (None, First Night or Full Stay) at the
 * booking's own nightly rate, room only, with VAT from the "No-show Fee" transaction code. OTA bookings are not charged
 * when the hotel waives OTA no-show fees. The room is released; anything still owed or owed back stays on an open folio.
 */
final class NoShows
{
    public const CHARGE_TYPE = 'No-show Fee';

    public const GUARANTEE_TYPES = ['Card pre-authorisation', 'Company guarantee letter', 'Travel agent voucher', 'Other written guarantee'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly TaxResolver $taxes,
        private readonly Ledger $ledger,
        private readonly Folios $folios,
        private readonly Deposits $deposits,
        private readonly History $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function quote(Property $property, int $reservationId): array
    {
        $reservation = $this->find($property, $reservationId, false);

        return $this->work($property, $reservation, $this->businessDate->current($property));
    }

    /**
     * @param  array{quote_token?: ?string, override_fee?: mixed, override_reason?: ?string, note?: ?string, key?: ?string}  $input
     * @return array<string, mixed>
     */
    public function mark(Property $property, int $reservationId, array $input, ?User $user): array
    {
        $outcome = DB::transaction(function () use ($property, $reservationId, $input, $user): array {
            $businessDate = $this->businessDate->lockForClose($property);
            $reservation = $this->find($property, $reservationId, true);
            $key = $input['key'] ?? null;

            if ($reservation->status === 'No Show' && $key !== null && $reservation->no_show_key === $key) {
                return ['created' => false, 'reservation' => $reservation];
            }

            $quote = $this->work($property, $reservation, $businessDate);
            $feeCents = $quote['fee_cents'];

            // A charge is only posted against the figure the desk was shown.
            if ($feeCents > 0 && ! hash_equals($quote['quote_token'], (string) ($input['quote_token'] ?? ''))) {
                throw ValidationException::withMessages(['quote_token' => "This no-show carries a charge of {$quote['fee']['total']}. Review the charge and confirm it."]);
            }

            $overrideReason = null;

            if (($input['override_fee'] ?? null) !== null && $input['override_fee'] !== '') {
                if ($user === null || ! $user->hasPermission('reservations.override_fee')) {
                    throw ValidationException::withMessages(['override_fee' => 'Only staff allowed to override charges can change it.']);
                }

                $overrideReason = trim((string) ($input['override_reason'] ?? ''));

                if ($overrideReason === '') {
                    throw ValidationException::withMessages(['override_reason' => 'Give the reason for changing the charge.']);
                }

                $feeCents = Money::cents($input['override_fee']);

                if ($feeCents < 0 || $feeCents > Money::cents($reservation->amount_before_tax ?? 0)) {
                    throw ValidationException::withMessages(['override_fee' => 'The charge must be between zero and the room charge for the stay.']);
                }
            }

            $before = clone $reservation;
            $chargeId = null;

            if ($feeCents > 0) {
                $this->folios->openMissing($property, [(int) $reservation->id]);
                $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $reservation->id)->value('id'));
                $chargeId = $this->ledger->postCharge($property, $folio, self::CHARGE_TYPE, "No-show {$reservation->code} · {$reservation->check_in_date}", $feeCents, [
                    'idempotency_key' => 'no-show-fee:'.$reservation->id,
                    'user_id' => $user?->getKey(),
                ]);
            }

            DB::table('reservations')->where('id', $reservation->id)->update([
                'status' => 'No Show',
                'no_show_on' => now(),
                'no_show_by_id' => $user?->getKey(),
                'no_show_fee' => Money::decimal($chargeId === null ? 0 : Money::cents(DB::table('folio_charges')->where('id', $chargeId)->value('total'))),
                'no_show_key' => $key,
                'no_show_fee_override_reason' => $overrideReason,
                'no_show_fee_charge_id' => $chargeId,
                'updated_at' => now(),
            ]);

            $folioId = DB::table('folios')->where('reservation_id', $reservation->id)->value('id');

            if ($folioId !== null) {
                $this->ledger->recalculate((int) $folioId);
                $held = ($depositId = DB::table('security_deposits')->where('reservation_id', $reservation->id)->value('id')) === null ? 0 : $this->deposits->heldCents((int) $depositId);

                if ($held === 0 && Money::cents(DB::table('folios')->where('id', $folioId)->value('balance')) === 0) {
                    DB::table('folios')->where('id', $folioId)->where('status', 'Open')->update(['status' => 'Closed', 'closed_on' => now(), 'updated_at' => now()]);
                }
            }

            $after = DB::table('reservations')->where('id', $reservation->id)->first();

            $this->history->record($property, (int) $reservation->id, 'no_show', $before, $after, [
                'reason' => $quote['rule'],
                'note' => $input['note'] ?? null,
                'user_id' => $user?->getKey(),
                'related' => array_filter([
                    'folio_charge_id' => $chargeId,
                    'guarantee' => $quote['guarantee'],
                    'quoted_fee' => Money::decimal($quote['fee_cents']),
                    'override_reason' => $overrideReason,
                ], fn ($value): bool => $value !== null),
            ]);

            return ['created' => true, 'reservation' => $after, 'quote' => $quote, 'override' => $overrideReason];
        });

        $reservation = $outcome['reservation'];

        if ($outcome['created']) {
            $this->audit->record('reservation.no_show', null, [
                'code' => $reservation->code,
                'fee' => $reservation->no_show_fee,
                'quoted_fee' => Money::decimal($outcome['quote']['fee_cents']),
                'guarantee' => $outcome['quote']['guarantee'],
                'override_reason' => $outcome['override'],
            ], $property, $user);
        }

        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first(['id', 'code', 'status', 'balance']);

        return [
            'id' => (int) $reservation->id,
            'status' => (string) $reservation->status,
            'fee' => Money::float(Money::cents($reservation->no_show_fee ?? 0)),
            'folio' => $folio === null ? null : ['id' => (int) $folio->id, 'code' => (string) $folio->code, 'status' => (string) $folio->status, 'balance' => Money::float(Money::cents($folio->balance))],
        ];
    }

    /**
     * Records written proof that a booking is guaranteed. The reference names the proof; it must never be a card number.
     */
    public function guarantee(Property $property, int $reservationId, string $type, string $reference, ?User $user): void
    {
        if (preg_match('/\d[\d \-]{11,}\d/', $reference) && strlen((string) preg_replace('/\D/', '', $reference)) >= 13) {
            throw ValidationException::withMessages(['reference' => 'Enter the authorisation or letter reference, never a card number.']);
        }

        DB::transaction(function () use ($property, $reservationId, $type, $reference, $user): void {
            $this->businessDate->lockForPosting($property);
            $reservation = $this->find($property, $reservationId, true);

            if (! in_array($reservation->status, Amendments::BEFORE_ARRIVAL, true)) {
                throw ValidationException::withMessages(['status' => 'Only bookings not yet arrived can be guaranteed.']);
            }

            $before = clone $reservation;
            DB::table('reservations')->where('id', $reservationId)->update([
                'guarantee_type' => $type,
                'guarantee_reference' => $reference,
                'guaranteed_at' => now(),
                'guaranteed_by_id' => $user?->getKey(),
                'updated_at' => now(),
            ]);

            $this->history->record($property, $reservationId, 'guaranteed', $before, DB::table('reservations')->where('id', $reservationId)->first(), [
                'reason' => $type,
                'user_id' => $user?->getKey(),
            ]);
        });

        $this->audit->record('reservation.guaranteed', null, ['reservation_id' => $reservationId, 'type' => $type], $property, $user);
    }

    /**
     * @return array<string, mixed>
     */
    private function work(Property $property, object $reservation, CarbonImmutable $businessDate): array
    {
        if ($reservation->status !== 'Confirmed') {
            throw ValidationException::withMessages(['status' => 'Only confirmed bookings can be marked no-show.']);
        }

        $settings = DB::table('properties')->where('id', $property->getKey())->first(['no_show_charge', 'no_show_timing', 'waive_no_show_fee_for_ota']);
        $today = $businessDate->toDateString();
        $arrival = substr((string) $reservation->check_in_date, 0, 10);
        $oneDayLater = ($settings->no_show_timing ?? null) === 'One day later';

        if ($arrival > $today || ($oneDayLater && $arrival === $today)) {
            throw ValidationException::withMessages(['check_in_date' => $oneDayLater
                ? "The hotel marks no-shows one day after arrival, so {$reservation->code} cannot be a no-show before the day after {$arrival}."
                : "This stay arrives on {$arrival}, after the business date, so it cannot be a no-show yet."]);
        }

        $guarantee = $this->guaranteeOf($reservation);
        $basis = (string) ($settings->no_show_charge ?? 'None');
        $ota = ($reservation->source ?? null) === 'OTA' && (bool) ($settings->waive_no_show_fee_for_ota ?? false);

        [$feeCents, $rule] = match (true) {
            $guarantee === null => [0, 'Not guaranteed: no charge.'],
            $ota => [0, 'OTA booking and the hotel waives OTA no-show charges: no charge.'],
            $basis === 'First Night' => [$this->firstNight($reservation), "Guaranteed ({$guarantee}): the first night is charged."],
            $basis === 'Full Stay' => [Money::cents($reservation->amount_before_tax ?? 0), "Guaranteed ({$guarantee}): the whole stay is charged."],
            default => [0, 'The hotel charges no no-show fee.'],
        };

        $split = ['net' => 0, 'tax' => 0, 'total' => 0];
        $tax = null;

        if ($feeCents > 0) {
            $tax = $this->taxes->forChargeType($property, self::CHARGE_TYPE);
            $split = TaxResolver::split($feeCents, $tax['rate_micros'], $tax['inclusive']);
        }

        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first(['balance']);
        $after = ($folio === null ? 0 : Money::cents($folio->balance)) + $split['total'];

        return [
            'reservation_id' => (int) $reservation->id,
            'guarantee' => $guarantee,
            'rule' => $rule,
            'fee_cents' => $feeCents,
            'fee' => ['net' => Money::float($split['net']), 'vat' => Money::float($split['tax']), 'total' => Money::float($split['total'])],
            'vat_rate' => $tax['rate'] ?? null,
            'still_owed' => Money::float(max(0, $after)),
            'refund_due' => Money::float(max(0, -$after)),
            'quote_token' => hash_hmac('sha256', implode('|', [$reservation->id, $reservation->status, $today, $feeCents, $split['total'], $guarantee]), (string) config('app.key')),
        ];
    }

    private function guaranteeOf(object $reservation): ?string
    {
        if (Money::cents($reservation->advance_paid ?? 0) > 0) {
            return 'advance paid';
        }

        $depositId = DB::table('security_deposits')->where('reservation_id', $reservation->id)->value('id');

        if ($depositId !== null && $this->deposits->heldCents((int) $depositId) > 0) {
            return 'deposit held';
        }

        if ($reservation->guarantee_type !== null && trim((string) $reservation->guarantee_reference) !== '') {
            return (string) $reservation->guarantee_type;
        }

        return null;
    }

    /** The booking's own first-night rate before VAT. */
    private function firstNight(object $reservation): int
    {
        $rate = DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->orderBy('stay_date')->orderBy('idx')->value('rate');

        return $rate !== null
            ? Money::cents($rate)
            : Money::divRound(Money::cents($reservation->amount_before_tax ?? 0), max(1, (int) ($reservation->nights ?? 1)));
    }

    private function find(Property $property, int $reservationId, bool $lock): object
    {
        $query = DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservationId);
        $reservation = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_if($reservation === null, Response::HTTP_NOT_FOUND);

        return $reservation;
    }
}
