<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Cashbox;
use App\Support\Money;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The security deposit ledger. A deposit is the hotel holding the guest's money, not a payment for the stay,
 * so it never changes the folio balance on its own. Each movement is one security_deposit_transactions row:
 *
 *  - Collect (+): money taken from the guest as a deposit.
 *  - Refund (−): money actually handed back to the guest.
 *  - Apply (−): money put toward the bill, written with a matching "Deposit Applied" folio credit.
 *  - Withhold (−): money kept for damage, written with a damage charge and a matching folio credit.
 *  - Reversal (±): a movement entered in error, undone once, with its folio rows.
 *
 * The amount held is the sum of the rows. The security_deposits row is a summary kept in step with them, and it is
 * locked for every movement, so two refunds or applications cannot both spend the same money.
 */
final class Deposits
{
    /** Stays that can still take a deposit. */
    private const COLLECTABLE = ['Confirmed', 'Checked In'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly Ledger $ledger,
        private readonly Payers $payers,
    ) {}

    /**
     * Locks the stay's deposit summary, creating it on first use.
     */
    public function lockHeader(Property $property, object $reservation): object
    {
        $this->assertInTransaction();

        DB::table('security_deposits')->insertOrIgnore([
            'code' => 'pending-'.$reservation->id,
            'reservation_id' => $reservation->id,
            'property_id' => $property->getKey(),
            'guest_id' => $reservation->guest_id ?? null,
            'status' => 'Required',
            'method' => 'payment',
            'required_amount' => Money::decimal(Money::cents($property->security_deposit_amount ?? 0)),
            'collected_amount' => '0.00',
            'withheld_amount' => '0.00',
            'refunded_amount' => '0.00',
            'balance' => '0.00',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $header = DB::table('security_deposits')->where('reservation_id', $reservation->id)->lockForUpdate()->first();

        if (str_starts_with((string) $header->code, 'pending-')) {
            DB::table('security_deposits')->where('id', $header->id)->update(['code' => 'DEP-'.str_pad((string) $header->id, 5, '0', STR_PAD_LEFT)]);
        }

        return $header;
    }

    /**
     * The deposit entry an earlier request with this key already wrote, if any. Locks the summary row, so a
     * concurrent request with the same key waits and then sees the first one's entry.
     */
    public function replayed(Property $property, object $reservation, ?string $key): ?int
    {
        if ($key === null) {
            return null;
        }

        $header = $this->lockHeader($property, $reservation);
        $id = DB::table('security_deposit_transactions')->where('security_deposit_id', $header->id)->where('idempotency_key', $key)->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  array{mode: string, reference?: ?string, key?: ?string, user_id?: ?int}  $details
     */
    public function collect(Property $property, object $reservation, int $amountCents, array $details): int
    {
        $this->positive($amountCents);
        $header = $this->lockHeader($property, $reservation);

        // A repeated request returns the entry the first one wrote, even if the stay has closed since.
        if (($existing = $this->existing($header, $details['key'] ?? null, 'Collect', $amountCents)) !== null) {
            return $existing;
        }

        if (! in_array($reservation->status, self::COLLECTABLE, true)) {
            throw ValidationException::withMessages(['status' => 'This stay is closed, so no deposit can be taken.']);
        }

        return $this->write($property, $header, 'Collect', $amountCents, [
            'mode' => $details['mode'],
            'reference' => $details['reference'] ?? null,
            'idempotency_key' => $details['key'] ?? null,
            'recorded_by_id' => $details['user_id'] ?? null,
        ]);
    }

    /**
     * Records deposit money that has been handed back. It cannot exceed what is held.
     *
     * @param  array{mode: string, reference?: ?string, reason: string, key?: ?string, user_id?: ?int}  $details
     */
    public function refund(Property $property, object $reservation, int $amountCents, array $details): int
    {
        $this->positive($amountCents);
        $header = $this->lockHeader($property, $reservation);

        if (($existing = $this->existing($header, $details['key'] ?? null, 'Refund', -$amountCents)) !== null) {
            return $existing;
        }

        $this->assertHeld($header, $amountCents);

        return $this->write($property, $header, 'Refund', -$amountCents, [
            'mode' => $details['mode'],
            'reference' => $details['reference'] ?? null,
            'reason' => $details['reason'],
            'idempotency_key' => $details['key'] ?? null,
            'recorded_by_id' => $details['user_id'] ?? null,
        ]);
    }

    /**
     * Puts held deposit money toward the bill. It cannot exceed what is held or what the guest still owes.
     *
     * @param  array{reason: string, key?: ?string, user_id?: ?int}  $details
     */
    public function apply(Property $property, object $reservation, int $amountCents, array $details): int
    {
        $this->positive($amountCents);
        $header = $this->lockHeader($property, $reservation);

        if (($existing = $this->existing($header, $details['key'] ?? null, 'Apply', -$amountCents)) !== null) {
            return $existing;
        }

        $folio = $this->lockStayFolio($property, $reservation);
        $this->assertHeld($header, $amountCents);
        $due = $this->ledger->balanceCents((int) $folio->id) - $this->payers->dueFromAccount($folio);

        if ($amountCents > $due) {
            throw ValidationException::withMessages([
                'amount' => 'The guest only owes '.Money::decimal(max($due, 0)).', so no more than that can come from the deposit.',
            ]);
        }

        $paymentId = $this->ledger->applyDepositCredit($property, $folio, $amountCents, $details['reason'], $details['user_id'] ?? null);

        return $this->write($property, $header, 'Apply', -$amountCents, [
            'reason' => $details['reason'],
            'folio_payment_id' => $paymentId,
            'idempotency_key' => $details['key'] ?? null,
            'recorded_by_id' => $details['user_id'] ?? null,
        ], $paymentId);
    }

    /**
     * Keeps held deposit money for damage: posts the damage charge (the amount kept is the charge total, VAT included)
     * and pays it from the deposit, in one step.
     *
     * @param  array{reason: string, key?: ?string, user_id?: ?int}  $details
     */
    public function withhold(Property $property, object $reservation, int $amountCents, array $details): int
    {
        $this->positive($amountCents);
        $header = $this->lockHeader($property, $reservation);

        if (($existing = $this->existing($header, $details['key'] ?? null, 'Withhold', -$amountCents)) !== null) {
            return $existing;
        }

        $folio = $this->lockStayFolio($property, $reservation);
        $this->assertHeld($header, $amountCents);

        $chargeId = $this->ledger->postCharge($property, $folio, 'Stolen / Damaged Items', 'Withheld from deposit: '.$details['reason'], $amountCents, [
            'inclusive' => true,
            'user_id' => $details['user_id'] ?? null,
        ]);
        $paymentId = $this->ledger->applyDepositCredit($property, $folio, $amountCents, 'Withheld for damage: '.$details['reason'], $details['user_id'] ?? null);

        return $this->write($property, $header, 'Withhold', -$amountCents, [
            'reason' => $details['reason'],
            'folio_charge_id' => $chargeId,
            'folio_payment_id' => $paymentId,
            'idempotency_key' => $details['key'] ?? null,
            'recorded_by_id' => $details['user_id'] ?? null,
        ], $paymentId);
    }

    /**
     * Undoes one deposit movement entered in error, with its folio rows. A movement is undone at most once, and undoing
     * a collection is refused when that money has already gone out again.
     */
    public function reverse(Property $property, object $reservation, int $transactionId, string $reason, ?int $userId): int
    {
        $header = $this->lockHeader($property, $reservation);

        $original = DB::table('security_deposit_transactions')
            ->where('security_deposit_id', $header->id)
            ->where('id', $transactionId)
            ->first();

        if ($original === null) {
            throw new HttpException(Response::HTTP_NOT_FOUND);
        }

        if ($original->kind === 'Reversal') {
            throw ValidationException::withMessages(['transaction' => 'A correction cannot itself be undone.']);
        }

        if (DB::table('security_deposit_transactions')->where('reverses_transaction_id', $original->id)->exists()) {
            throw ValidationException::withMessages(['transaction' => 'This deposit entry has already been undone.']);
        }

        $amount = Money::cents($original->amount);

        if ($amount > 0) {
            $this->assertHeld($header, $amount);
        }

        if ($original->folio_payment_id !== null || $original->folio_charge_id !== null) {
            $folio = $this->lockStayFolio($property, $reservation);

            if ($original->folio_payment_id !== null) {
                $this->ledger->reversePayment($property, $folio, (int) $original->folio_payment_id, $reason, $userId, fromDepositLedger: true);
            }

            if ($original->folio_charge_id !== null) {
                $this->reverseWithheldCharge($property, $folio, (int) $original->folio_charge_id, $reason, $userId);
            }
        }

        return $this->write($property, $header, 'Reversal', -$amount, [
            'reason' => $reason,
            'reverses_transaction_id' => $original->id,
            'recorded_by_id' => $userId,
        ]);
    }

    /**
     * Moves one legacy "Security Deposit" folio payment into this ledger as a collection on its original date.
     * Only the reconciliation command calls this, row by row.
     */
    public function adoptLegacyPayment(Property $property, object $reservation, object $payment, ?int $userId): int
    {
        $header = $this->lockHeader($property, $reservation);

        if (DB::table('security_deposit_transactions')->where('legacy_folio_payment_id', $payment->id)->exists()) {
            throw new LogicException("Folio payment {$payment->id} was already moved to the deposit ledger.");
        }

        $id = $this->write($property, $header, 'Collect', Money::cents($payment->amount), [
            'posting_date' => $payment->posting_date,
            'mode' => $payment->mode,
            'reference' => $payment->reference,
            'reason' => 'Moved from the folio, where it had been recorded as a payment.',
            'legacy_folio_payment_id' => $payment->id,
            'recorded_by_id' => $userId,
        ]);

        DB::table('folio_payments')->where('id', $payment->id)->update([
            'reclassified_at' => now(),
            'reclassified_by_id' => $userId,
            'updated_at' => now(),
        ]);
        $this->ledger->recalculate((int) $payment->folio_id);

        return $id;
    }

    public function heldCents(int $headerId): int
    {
        $held = 0;

        foreach (DB::table('security_deposit_transactions')->where('security_deposit_id', $headerId)->pluck('amount') as $amount) {
            $held += Money::cents($amount);
        }

        return $held;
    }

    /**
     * The deposit as the desk sees it. Reads only; creates nothing.
     *
     * @return array{held: float, required: float, status: string, collected: float, refunded: float, applied: float, withheld: float, transactions: list<array<string, mixed>>, legacy_unreconciled: float}
     */
    public function summary(Property $property, object $reservation): array
    {
        $header = DB::table('security_deposits')->where('reservation_id', $reservation->id)->first();
        $rows = $header === null ? collect() : DB::table('security_deposit_transactions')
            ->where('security_deposit_id', $header->id)
            ->orderBy('id')
            ->get();

        $reversed = $rows->pluck('reverses_transaction_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $totals = ['Collect' => 0, 'Refund' => 0, 'Apply' => 0, 'Withhold' => 0];

        foreach ($rows as $row) {
            if ($row->kind !== 'Reversal' && ! in_array((int) $row->id, $reversed, true)) {
                $totals[$row->kind] += abs(Money::cents($row->amount));
            }
        }

        $legacy = 0;
        $folioId = DB::table('folios')->where('reservation_id', $reservation->id)->value('id');

        if ($folioId !== null) {
            foreach (DB::table('folio_payments')->where('folio_id', $folioId)->where('payment_kind', Ledger::LEGACY_DEPOSIT_KIND)->whereNull('reclassified_at')->pluck('amount') as $amount) {
                $legacy += Money::cents($amount);
            }
        }

        return [
            'held' => Money::float($header === null ? 0 : $this->heldCents((int) $header->id)),
            'required' => Money::float(Money::cents($header->required_amount ?? $property->security_deposit_amount ?? 0)),
            'status' => (string) ($header->status ?? 'Required'),
            'collected' => Money::float($totals['Collect']),
            'refunded' => Money::float($totals['Refund']),
            'applied' => Money::float($totals['Apply']),
            'withheld' => Money::float($totals['Withhold']),
            'legacy_unreconciled' => Money::float($legacy),
            'transactions' => $rows->map(fn (object $row): array => [
                'id' => (int) $row->id,
                'date' => (string) $row->posting_date,
                'kind' => (string) $row->kind,
                'amount' => Money::float(Money::cents($row->amount)),
                'mode' => $row->mode,
                'reference' => $row->reference,
                'reason' => $row->reason,
                'reversed' => in_array((int) $row->id, $reversed, true),
            ])->values()->all(),
        ];
    }

    private function reverseWithheldCharge(Property $property, object $folio, int $chargeId, string $reason, ?int $userId): void
    {
        // The damage charge belongs to the deposit entry, so the ledger's own guard against undoing it directly is bypassed here only.
        $charge = DB::table('folio_charges')->where('folio_id', $folio->id)->where('id', $chargeId)->first();

        if ($charge === null || DB::table('folio_charges')->where('reverses_charge_id', $chargeId)->exists()) {
            throw ValidationException::withMessages(['transaction' => 'The damage charge for this entry is missing or already undone.']);
        }

        $sameDay = (string) $charge->posting_date === $this->businessDate->current($property)->toDateString();

        DB::table('folio_charges')->insert([
            'folio_id' => $folio->id,
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'stay_date' => $charge->stay_date,
            'charge_type' => $charge->charge_type,
            'entry_kind' => $sameDay ? 'Void' : 'Reversal',
            'transaction_code_id' => $charge->transaction_code_id,
            'description' => ($sameDay ? 'Void' : 'Reversal').': '.$charge->description,
            'qty' => 1,
            'rate' => Money::decimal(-Money::cents($charge->amount)),
            'amount' => Money::decimal(-Money::cents($charge->amount)),
            'gst_rate' => $charge->gst_rate,
            'gst_amount' => Money::decimal(-Money::cents($charge->gst_amount)),
            'total' => Money::decimal(-Money::cents($charge->total)),
            'tax_inclusive' => (bool) $charge->tax_inclusive,
            'reverses_charge_id' => $charge->id,
            'reservation_id' => $charge->reservation_id,
            'reason' => $reason,
            'posted_by_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($sameDay) {
            DB::table('folio_charges')->where('id', $chargeId)->update(['voided_at' => now(), 'void_reason' => $reason, 'voided_by_id' => $userId, 'updated_at' => now()]);
        }

        $this->ledger->recalculate((int) $folio->id);
    }

    private function lockStayFolio(Property $property, object $reservation): object
    {
        $folioId = DB::table('folios')->where('reservation_id', $reservation->id)->value('id');

        if ($folioId === null) {
            throw ValidationException::withMessages(['folio' => 'This stay has no folio yet.']);
        }

        return $this->ledger->lockOpenFolio($property, (int) $folioId);
    }

    private function assertHeld(object $header, int $amountCents): void
    {
        $held = $this->heldCents((int) $header->id);

        if ($amountCents > $held) {
            throw ValidationException::withMessages([
                'amount' => 'Only '.Money::decimal($held).' of the deposit is held, so no more than that can be used.',
            ]);
        }
    }

    private function existing(object $header, ?string $key, string $kind, int $signedCents): ?int
    {
        if ($key === null) {
            return null;
        }

        $row = DB::table('security_deposit_transactions')->where('security_deposit_id', $header->id)->where('idempotency_key', $key)->first(['id', 'kind', 'amount']);

        if ($row === null) {
            return null;
        }

        if ($row->kind !== $kind || Money::cents($row->amount) !== $signedCents) {
            throw ValidationException::withMessages(['idempotency_key' => 'This request key was already used for a different deposit entry.']);
        }

        return (int) $row->id;
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function write(Property $property, object $header, string $kind, int $signedCents, array $columns, ?int $linkedPaymentId = null): int
    {
        $key = $columns['idempotency_key'] ?? null;

        if (($existing = $this->existing($header, $key, $kind, $signedCents)) !== null) {
            return $existing;
        }

        $id = DB::table('security_deposit_transactions')->insertGetId(array_merge([
            'security_deposit_id' => $header->id,
            'property_id' => $property->getKey(),
            'kind' => $kind,
            'amount' => Money::decimal($signedCents),
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'created_at' => now(),
            'updated_at' => now(),
        ], $columns));

        if ($linkedPaymentId !== null) {
            DB::table('folio_payments')->where('id', $linkedPaymentId)->update(['security_deposit_transaction_id' => $id]);
        }

        $this->recordCash($property, $header, $kind, $signedCents, $columns);
        $this->syncHeader((int) $header->id);

        return (int) $id;
    }

    /**
     * Tells the cashbox about deposit money that moved in cash. Applying or withholding moves no cash, and a legacy
     * payment moved into this ledger was taken long before.
     *
     * @param  array<string, mixed>  $columns
     */
    private function recordCash(Property $property, object $header, string $kind, int $signedCents, array $columns): void
    {
        $mode = $kind === 'Reversal'
            ? DB::table('security_deposit_transactions')->where('id', $columns['reverses_transaction_id'])->value('mode')
            : ($columns['mode'] ?? null);

        if ($mode !== 'Cash' || isset($columns['legacy_folio_payment_id'])) {
            return;
        }

        $folioId = DB::table('folios')->where('reservation_id', $header->reservation_id)->value('id');
        $what = match ($kind) {
            'Collect' => 'Security deposit',
            'Refund' => 'Security deposit returned',
            default => 'Security deposit entry undone',
        };
        Cashbox::record((int) $property->getKey(), $signedCents, $what, $this->businessDate->current($property)->toDateString(), $folioId === null ? null : (int) $folioId, $columns['recorded_by_id'] ?? null);
    }

    /**
     * Keeps the summary row in step with the transactions. Reversed entries and their reversals cancel out.
     */
    private function syncHeader(int $headerId): void
    {
        $rows = DB::table('security_deposit_transactions')->where('security_deposit_id', $headerId)->get(['id', 'kind', 'amount', 'reverses_transaction_id']);
        $reversed = $rows->pluck('reverses_transaction_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $totals = ['Collect' => 0, 'Refund' => 0, 'Apply' => 0, 'Withhold' => 0];
        $held = 0;

        foreach ($rows as $row) {
            $cents = Money::cents($row->amount);
            $held += $cents;

            if ($row->kind !== 'Reversal' && ! in_array((int) $row->id, $reversed, true)) {
                $totals[$row->kind] += abs($cents);
            }
        }

        $out = array_filter(['Refunded' => $totals['Refund'], 'Applied' => $totals['Apply'], 'Withheld' => $totals['Withhold']]);
        $status = match (true) {
            $held > 0 => 'Held',
            $totals['Collect'] === 0 => 'Required',
            count($out) === 1 => (string) array_key_first($out),
            default => 'Settled',
        };

        DB::table('security_deposits')->where('id', $headerId)->update([
            'status' => $status,
            'collected_amount' => Money::decimal($totals['Collect']),
            'refunded_amount' => Money::decimal($totals['Refund']),
            'withheld_amount' => Money::decimal($totals['Withhold'] + $totals['Apply']),
            'balance' => Money::decimal($held),
            'updated_at' => now(),
        ]);
    }

    private function positive(int $amountCents): void
    {
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'The amount must be more than zero.']);
        }
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Deposit ledger writes must run inside a transaction that holds the business date lock.');
        }
    }
}
