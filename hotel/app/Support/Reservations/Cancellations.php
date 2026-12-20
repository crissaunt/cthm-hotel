<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Cancels bookings before arrival.
 *
 * Cancelling and settling are separate. Cancelling releases the room, gives the booking its cancellation number and
 * posts the charge the policy sets. It never refunds: money the guest paid stays on the folio as a credit until a
 * refund is recorded once it has actually been returned, and the folio stays open while anything is owed either way.
 */
final class Cancellations
{
    public const CANCELLABLE = ['Inquiry', 'Quoted', 'Requested', 'Held', 'Pending Payment', 'Confirmed'];

    public const REASONS = ['Guest request', 'Change of plans', 'Duplicate booking', 'Payment failed', 'Weather / travel disruption', 'Booked elsewhere', 'Other'];

    public const CHANNELS = ['Phone', 'Email', 'In person', 'OTA', 'Travel agent', 'Company', 'Hotel'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly CancellationPolicy $policy,
        private readonly Ledger $ledger,
        private readonly Folios $folios,
        private readonly Deposits $deposits,
        private readonly History $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * What cancelling now would charge and leave on the folio, with a token that the cancel request must send back.
     *
     * @return array<string, mixed>
     */
    public function quote(Property $property, int $reservationId): array
    {
        $reservation = $this->find($property, $reservationId);
        $this->assertCancellable($reservation);

        return $this->describe($property, $reservation, $this->policy->quote($property, $reservation, $this->businessDate->current($property)));
    }

    /**
     * @param  array{quote_token: string, reason: string, note?: ?string, requested_by: string, channel: string, override_fee?: mixed, override_reason?: ?string, key?: ?string}  $input
     * @return array{result: array<string, mixed>, created: bool}
     */
    public function cancel(Property $property, int $reservationId, array $input, ?User $user): array
    {
        $outcome = DB::transaction(function () use ($property, $reservationId, $input, $user): array {
            // Exclusive lock, as bookings, check-in and the night audit take: none of them can run in between.
            $businessDate = $this->businessDate->lockForClose($property);

            $reservation = DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservationId)->lockForUpdate()->first();
            abort_if($reservation === null, Response::HTTP_NOT_FOUND);

            $key = $input['key'] ?? null;

            if ($reservation->status === 'Cancelled' && $key !== null && $reservation->cancellation_key === $key) {
                return ['created' => false, 'reservation' => $reservation, 'charge_id' => $reservation->cancellation_fee_charge_id];
            }

            $this->assertCancellable($reservation);

            // The quote is worked out again under the lock. If anything that sets the charge moved since the desk
            // was shown it, the desk must look again.
            $quote = $this->policy->quote($property, $reservation, $businessDate);

            if (! hash_equals($this->token($reservation, $quote), (string) $input['quote_token'])) {
                throw ValidationException::withMessages(['quote_token' => 'The cancellation charge has changed since it was shown. Check the new charge and confirm again.']);
            }

            $feeCents = $quote['fee_cents'];
            $overrideReason = null;

            if (array_key_exists('override_fee', $input) && $input['override_fee'] !== null && $input['override_fee'] !== '') {
                if ($user === null || ! $user->hasPermission('reservations.override_fee')) {
                    throw ValidationException::withMessages(['override_fee' => 'Only staff allowed to override cancellation charges can change it.']);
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
            $number = 'CXL-'.$reservation->code;
            $chargeId = null;
            $folio = null;

            if ($feeCents > 0) {
                $this->folios->openMissing($property, [(int) $reservation->id]);
                $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $reservation->id)->value('id'));
                $chargeId = $this->ledger->postCharge($property, $folio, CancellationPolicy::CHARGE_TYPE, "Cancellation {$number}", $feeCents, [
                    'idempotency_key' => 'cancel-fee:'.$reservation->id,
                    'user_id' => $user?->getKey(),
                ]);
            }

            DB::table('reservations')->where('id', $reservation->id)->update([
                'status' => 'Cancelled',
                'cancellation_number' => $number,
                'cancellation_fee' => Money::decimal($chargeId === null ? 0 : Money::cents(DB::table('folio_charges')->where('id', $chargeId)->value('total'))),
                'cancellation_reason' => $input['reason'],
                'cancellation_note' => $input['note'] ?? null,
                'cancellation_requested_by' => $input['requested_by'],
                'cancellation_channel' => $input['channel'],
                'cancellation_key' => $key,
                'cancellation_fee_override_reason' => $overrideReason,
                'cancellation_fee_charge_id' => $chargeId,
                'cancelled_on' => now(),
                'cancelled_by_id' => $user?->getKey(),
                'updated_at' => now(),
            ]);

            $folioRow = DB::table('folios')->where('reservation_id', $reservation->id)->first();

            if ($folioRow !== null) {
                $this->ledger->recalculate((int) $folioRow->id);
                $this->closeIfSettled($reservation, (int) $folioRow->id);
            }

            $after = DB::table('reservations')->where('id', $reservation->id)->first();

            $this->history->record($property, (int) $reservation->id, 'cancelled', $before, $after, [
                'requested_by' => $input['requested_by'],
                'channel' => $input['channel'],
                'reason' => $input['reason'],
                'note' => $input['note'] ?? null,
                'user_id' => $user?->getKey(),
                'related' => array_filter([
                    'folio_charge_id' => $chargeId,
                    'policy_version' => $quote['policy_version'],
                    'policy_source' => $quote['policy_source'],
                    'quoted_fee' => Money::decimal($quote['fee_cents']),
                    'override_reason' => $overrideReason,
                ], fn ($value): bool => $value !== null),
            ]);

            return ['created' => true, 'reservation' => $after, 'charge_id' => $chargeId, 'quote' => $quote, 'override' => $overrideReason];
        });

        $reservation = $outcome['reservation'];

        if ($outcome['created']) {
            $this->audit->record('reservation.cancelled', null, [
                'code' => $reservation->code,
                'cancellation_number' => $reservation->cancellation_number,
                'fee' => $reservation->cancellation_fee,
                'quoted_fee' => Money::decimal($outcome['quote']['fee_cents']),
                'override_reason' => $outcome['override'],
                'requested_by' => $reservation->cancellation_requested_by,
                'channel' => $reservation->cancellation_channel,
                'reason' => $reservation->cancellation_reason,
            ], $property);
        }

        return ['created' => $outcome['created'], 'result' => $this->result($property, $reservation)];
    }

    /**
     * @return array<string, mixed>
     */
    public function result(Property $property, object $reservation): array
    {
        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first(['id', 'code', 'status', 'balance']);
        $deposit = DB::table('security_deposits')->where('reservation_id', $reservation->id)->value('id');

        return [
            'id' => (int) $reservation->id,
            'status' => (string) $reservation->status,
            'cancellation_number' => $reservation->cancellation_number,
            'fee' => Money::float(Money::cents($reservation->cancellation_fee ?? 0)),
            'folio' => $folio === null ? null : [
                'id' => (int) $folio->id,
                'code' => (string) $folio->code,
                'status' => (string) $folio->status,
                'balance' => Money::float(Money::cents($folio->balance)),
            ],
            'deposit_held' => $deposit === null ? 0.0 : Money::float($this->deposits->heldCents((int) $deposit)),
        ];
    }

    /**
     * The token binds a quote to what it was worked out from. It changes when the dates, the room charge, the
     * policy, the business date or the charge change.
     *
     * @param  array<string, mixed>  $quote
     */
    public function token(object $reservation, array $quote): string
    {
        return hash_hmac('sha256', implode('|', [
            $reservation->id,
            $reservation->status,
            $reservation->check_in_date,
            $reservation->check_out_date,
            Money::cents($reservation->amount_before_tax ?? 0),
            $quote['policy_version'],
            $quote['business_date'],
            $quote['fee_cents'],
            $quote['fee_total_cents'],
        ]), (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    private function describe(Property $property, object $reservation, array $quote): array
    {
        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first(['id', 'balance', 'payments_total']);
        $balanceCents = $folio === null ? 0 : Money::cents($folio->balance);
        $deposit = DB::table('security_deposits')->where('reservation_id', $reservation->id)->value('id');
        $after = $balanceCents + $quote['fee_total_cents'];

        return [
            'reservation_id' => (int) $reservation->id,
            'code' => (string) $reservation->code,
            'arrival' => (string) $reservation->check_in_date,
            'stay_total' => Money::float(Money::cents($reservation->amount_after_tax ?? 0)),
            'policy' => [
                'version' => $quote['policy_version'],
                'source' => $quote['policy_source'],
                'rule' => $quote['rule'],
            ],
            'days_before_arrival' => $quote['days_before_arrival'],
            'basis' => $quote['basis'],
            'basis_amount' => $quote['basis_amount'],
            'percent' => $quote['percent'],
            'fee' => $quote['fee'],
            'vat_rate' => $quote['vat_rate'],
            'vat_inclusive' => $quote['vat_inclusive'],
            'paid' => $folio === null ? 0.0 : Money::float(Money::cents($folio->payments_total)),
            'balance_before' => Money::float($balanceCents),
            'balance_after' => Money::float($after),
            'refund_due' => Money::float(max(0, -$after)),
            'still_owed' => Money::float(max(0, $after)),
            'deposit_held' => $deposit === null ? 0.0 : Money::float($this->deposits->heldCents((int) $deposit)),
            'quote_token' => $this->token($reservation, $quote),
            'reasons' => self::REASONS,
            'channels' => self::CHANNELS,
        ];
    }

    private function assertCancellable(object $reservation): void
    {
        if ($reservation->status === 'Checked In') {
            throw ValidationException::withMessages(['status' => 'The guest is in the hotel. Check them out instead of cancelling.']);
        }

        if (! in_array($reservation->status, self::CANCELLABLE, true)) {
            throw ValidationException::withMessages(['status' => "A booking that is {$reservation->status} cannot be cancelled."]);
        }
    }

    /**
     * A folio with nothing owed either way, and no deposit held, closes with the booking. Otherwise it stays open
     * for the charge to be paid or the refund to be made.
     */
    private function closeIfSettled(object $reservation, int $folioId): void
    {
        $balance = Money::cents(DB::table('folios')->where('id', $folioId)->value('balance'));
        $deposit = DB::table('security_deposits')->where('reservation_id', $reservation->id)->value('id');
        $held = $deposit === null ? 0 : $this->deposits->heldCents((int) $deposit);

        if ($balance === 0 && $held === 0) {
            DB::table('folios')->where('id', $folioId)->where('status', 'Open')->update(['status' => 'Closed', 'closed_on' => now(), 'updated_at' => now()]);
        }
    }

    private function find(Property $property, int $reservationId): object
    {
        $reservation = DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservationId)->first();
        abort_if($reservation === null, Response::HTTP_NOT_FOUND);

        return $reservation;
    }
}
