<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\BulkUpdate;
use App\Support\BusinessDate;
use App\Support\Cashbox;
use App\Support\Money;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The folio ledger: the only code that writes folio_charges and folio_payments.
 *
 * A folio's balance is the sum of its charge totals minus the sum of its credits, nothing else. Every amount is
 * stored signed by its effect (see the 2026_12_14_130000 migration) and summed as integer centavos, so a kind
 * never flips a sign when the balance is read.
 *
 *  - Payment and Advance: money received for the stay (positive).
 *  - Deposit Applied: part of a held security deposit put toward the bill (positive), always paired with a deposit transaction.
 *  - Billed to Account: the room, taken over by a company or travel agent at check-out (positive). Only Payers writes it.
 *  - Refund: money actually returned to the guest from an overpaid folio (negative).
 *  - Void: a same-day correction of a payment or charge entered in error; the original is marked voided.
 *  - Reversal: a correction of a payment or charge from an earlier, closed business day; the original stays as it was.
 *  - Adjustment: a partial allowance against one charge, taxed at that charge's own stored rate.
 *
 * Callers hold the property's business date lock and a database transaction. Each write locks the folio row first,
 * so two postings to one folio are serialised and the duplicate checks below cannot race.
 */
final class Ledger
{
    /** The room's cost moved to a company or travel agent at check-out. It is a credit, but no money was received. */
    public const BILLED_KIND = 'Billed to Account';

    /** Credit kinds that count toward what the guest has paid. */
    public const CREDIT_KINDS = ['Payment', 'Advance', 'Deposit Applied', self::BILLED_KIND, 'Refund', 'Void', 'Reversal'];

    /** Money received at the desk. */
    public const MONEY_IN_KINDS = ['Payment', 'Advance'];

    /**
     * Security deposits recorded as folio payments before the deposit ledger existed. They keep counting as a credit,
     * exactly as they did when they were taken, until `folios:reconcile-deposits` moves each one to the deposit ledger.
     */
    public const LEGACY_DEPOSIT_KIND = 'Security Deposit';

    /** The type of the money columns on folios and reservations. */
    private const MONEY_COLUMN = 'numeric(18, 2)';

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly TaxResolver $taxes,
    ) {}

    /**
     * Locks the folio row for the rest of the transaction. Another hotel's folio is a 404.
     */
    public function lockFolio(Property $property, int $folioId): object
    {
        $this->assertInTransaction();

        $folio = DB::table('folios')
            ->where('property_id', $property->getKey())
            ->where('id', $folioId)
            ->lockForUpdate()
            ->first();

        if ($folio === null) {
            throw new HttpException(Response::HTTP_NOT_FOUND);
        }

        return $folio;
    }

    public function lockOpenFolio(Property $property, int $folioId): object
    {
        $folio = $this->lockFolio($property, $folioId);

        if (($folio->status ?? 'Open') !== 'Open') {
            throw ValidationException::withMessages(['folio' => 'This folio is closed.']);
        }

        return $folio;
    }

    /**
     * Posts a charge. The VAT comes from the transaction code for the charge type unless the caller passes the tax
     * that was fixed when the stay was booked (room nights). A repeated idempotency key returns the first row.
     *
     * @param  array{idempotency_key?: ?string, stay_date?: ?string, auto_posted?: bool, is_alcohol?: bool, user_id?: ?int, inclusive?: bool, fixed_tax?: array{rate_micros: int, net: int, tax: int}, transaction_code_id?: ?int}  $options
     */
    public function postCharge(Property $property, object $folio, string $chargeType, string $description, int $amountCents, array $options = []): int
    {
        $this->assertInTransaction();

        // A room night at a complimentary rate is posted at zero; anything entered at the desk must be more than zero.
        if ($amountCents < 0 || ($amountCents === 0 && ! isset($options['fixed_tax']))) {
            throw ValidationException::withMessages(['amount' => 'A charge must be more than zero.']);
        }

        $key = $options['idempotency_key'] ?? null;

        if ($key !== null && ($existing = DB::table('folio_charges')->where('idempotency_key', $key)->first(['id', 'folio_id']))) {
            if ((int) $existing->folio_id !== (int) $folio->id) {
                throw ValidationException::withMessages(['idempotency_key' => 'This request key was already used on another folio.']);
            }

            return (int) $existing->id;
        }

        if (isset($options['fixed_tax'])) {
            $fixed = $options['fixed_tax'];
            $code = isset($options['transaction_code_id']) ? ['id' => $options['transaction_code_id']] : null;
            $rateMicros = $fixed['rate_micros'];
            $inclusive = false;
            $split = ['net' => $fixed['net'], 'tax' => $fixed['tax'], 'total' => $fixed['net'] + $fixed['tax']];
        } else {
            $code = $this->taxes->forChargeType($property, $chargeType);
            $rateMicros = $code['rate_micros'];
            $inclusive = $options['inclusive'] ?? $code['inclusive'];
            $split = TaxResolver::split($amountCents, $rateMicros, $inclusive);
        }

        $postingDate = $this->businessDate->current($property)->toDateString();

        $id = DB::table('folio_charges')->insertGetId([
            'folio_id' => $folio->id,
            'posting_date' => $postingDate,
            'stay_date' => $options['stay_date'] ?? $postingDate,
            'charge_type' => $chargeType,
            'entry_kind' => 'Charge',
            'transaction_code_id' => $code['id'] ?? null,
            'description' => $description,
            'qty' => 1,
            'rate' => Money::decimal($split['net']),
            'amount' => Money::decimal($split['net']),
            'gst_rate' => TaxResolver::rateText($rateMicros),
            'gst_amount' => Money::decimal($split['tax']),
            'total' => Money::decimal($split['total']),
            'tax_inclusive' => $inclusive,
            'auto_posted' => $options['auto_posted'] ?? false,
            'is_alcohol' => $options['is_alcohol'] ?? false,
            'idempotency_key' => $key,
            'reservation_id' => $folio->reservation_id,
            'posted_by_id' => $options['user_id'] ?? null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->recalculate((int) $folio->id);

        return (int) $id;
    }

    /**
     * Records money received for the stay: a Payment, or an Advance taken before arrival.
     */
    public function recordPayment(Property $property, object $folio, string $kind, string $mode, int $amountCents, ?string $reference, ?string $key, ?int $userId): int
    {
        if (! in_array($kind, self::MONEY_IN_KINDS, true)) {
            throw new LogicException("{$kind} is not money received.");
        }

        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'A payment must be more than zero.']);
        }

        return $this->insertCredit($property, $folio, $kind, $amountCents, [
            'mode' => $mode,
            'reference' => $reference,
            'idempotency_key' => $key,
            'recorded_by_id' => $userId,
        ]);
    }

    /**
     * Records money that has actually been given back to the guest from an overpaid folio. It cannot exceed the credit
     * the folio holds, so a refund never puts the guest in debt and the same overpayment cannot be refunded twice.
     */
    public function refund(Property $property, object $folio, string $mode, int $amountCents, ?string $reference, string $reason, ?string $key, ?int $userId): int
    {
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'A refund must be more than zero.']);
        }

        if ($key !== null && ($existing = $this->existingCredit($folio, $key, 'Refund', -$amountCents))) {
            return $existing;
        }

        $this->recalculate((int) $folio->id);
        $credit = -Money::cents(DB::table('folios')->where('id', $folio->id)->value('balance'));

        if ($amountCents > $credit) {
            throw ValidationException::withMessages([
                'amount' => 'The folio only holds '.Money::decimal(max($credit, 0)).' more than its charges, so no more than that can be refunded.',
            ]);
        }

        return $this->insertCredit($property, $folio, 'Refund', -$amountCents, [
            'mode' => $mode,
            'reference' => $reference,
            'reason' => $reason,
            'idempotency_key' => $key,
            'recorded_by_id' => $userId,
        ]);
    }

    /**
     * Puts part of a held security deposit toward the bill. Only the deposit ledger calls this, inside the same
     * transaction as its Apply or Withhold transaction.
     */
    public function applyDepositCredit(Property $property, object $folio, int $amountCents, string $reason, ?int $userId): int
    {
        if ($amountCents <= 0) {
            throw new LogicException('A deposit application must be positive.');
        }

        return $this->insertCredit($property, $folio, 'Deposit Applied', $amountCents, [
            'mode' => 'Security Deposit',
            'reason' => $reason,
            'recorded_by_id' => $userId,
        ]);
    }

    /**
     * Takes the account's share off the bill. Only Payers calls this, in the same transaction as the account's entry.
     */
    public function billToAccount(Property $property, object $folio, string $account, int $amountCents, ?string $reference, ?int $userId): int
    {
        if ($amountCents <= 0) {
            throw new LogicException('An amount billed to an account must be positive.');
        }

        return $this->insertCredit($property, $folio, self::BILLED_KIND, $amountCents, [
            'mode' => mb_substr($account, 0, 140),
            'reference' => $reference,
            'recorded_by_id' => $userId,
        ]);
    }

    /**
     * What has been billed to a company or travel agent from this folio, in centavos.
     */
    public function billedToAccount(int $folioId): int
    {
        $billed = 0;

        foreach (DB::table('folio_payments')->where('folio_id', $folioId)->where('payment_kind', self::BILLED_KIND)->pluck('amount') as $amount) {
            $billed += Money::cents($amount);
        }

        return $billed;
    }

    /**
     * Undoes a payment or refund entered in error. On the day it was taken it is a Void and the original is marked
     * voided; after that day has closed it is a Reversal dated today. Either way the original row is kept, and a row
     * can be undone only once.
     */
    public function reversePayment(Property $property, object $folio, int $paymentId, string $reason, ?int $userId, bool $fromDepositLedger = false): int
    {
        $payment = DB::table('folio_payments')->where('folio_id', $folio->id)->where('id', $paymentId)->lockForUpdate()->first();

        if ($payment === null) {
            throw new HttpException(Response::HTTP_NOT_FOUND);
        }

        if (in_array($payment->payment_kind, ['Void', 'Reversal'], true)) {
            throw ValidationException::withMessages(['payment' => 'A correction cannot itself be undone. Record the right amount instead.']);
        }

        if ($payment->payment_kind === 'Deposit Applied' && ! $fromDepositLedger) {
            throw ValidationException::withMessages(['payment' => 'This came from the security deposit. Undo it from the deposit, so both records stay in step.']);
        }

        if (! in_array($payment->payment_kind, ['Payment', 'Advance', 'Refund', 'Deposit Applied'], true)) {
            throw ValidationException::withMessages(['payment' => "A {$payment->payment_kind} row cannot be undone here."]);
        }

        if (DB::table('folio_payments')->where('reverses_payment_id', $payment->id)->exists()) {
            throw ValidationException::withMessages(['payment' => 'This payment has already been undone.']);
        }

        $sameDay = (string) $payment->posting_date === $this->businessDate->current($property)->toDateString();
        // The correction is the exact negation of the stored signed amount, taken once: a reversed refund adds back.
        $original = Money::cents($payment->amount);

        $id = $this->insertCredit($property, $folio, $sameDay ? 'Void' : 'Reversal', -$original, [
            'mode' => $payment->mode,
            'reference' => $payment->reference,
            'reason' => $reason,
            'reverses_payment_id' => $payment->id,
            'recorded_by_id' => $userId,
        ]);

        if ($sameDay) {
            DB::table('folio_payments')->where('id', $payment->id)->update(['voided_at' => now(), 'updated_at' => now()]);
        }

        return $id;
    }

    /**
     * Undoes a charge posted in error: a Void on the day it was posted, a Reversal after. What is undone is the charge
     * less any adjustments already made against it, at the charge's own stored tax.
     */
    public function reverseCharge(Property $property, object $folio, int $chargeId, string $reason, ?int $userId): int
    {
        $charge = $this->lockCharge($folio, $chargeId);

        if (DB::table('folio_charges')->where('reverses_charge_id', $charge->id)->exists()) {
            throw ValidationException::withMessages(['charge' => 'This charge has already been undone.']);
        }

        if (DB::table('security_deposit_transactions')->where('folio_charge_id', $charge->id)->exists()) {
            throw ValidationException::withMessages(['charge' => 'This charge was withheld from the security deposit. Undo it from the deposit.']);
        }

        $remaining = $this->remainingOfCharge($charge);

        if ($remaining['total'] <= 0) {
            throw ValidationException::withMessages(['charge' => 'Nothing is left of this charge to undo.']);
        }

        $sameDay = (string) $charge->posting_date === $this->businessDate->current($property)->toDateString();

        $id = $this->insertChargeCorrection($property, $folio, $charge, $sameDay ? 'Void' : 'Reversal', $remaining, $reason, $userId, ['reverses_charge_id' => $charge->id]);

        if ($sameDay) {
            DB::table('folio_charges')->where('id', $charge->id)->update(['voided_at' => now(), 'void_reason' => $reason, 'voided_by_id' => $userId, 'updated_at' => now()]);
        }

        return $id;
    }

    /**
     * Allows part of a charge back, entered the same way the charge was (tax included or not) and taxed at the charge's
     * own stored rate, so a later change to the tax setup never alters what was billed.
     */
    public function adjustCharge(Property $property, object $folio, int $chargeId, int $amountCents, string $reason, ?int $userId): int
    {
        if ($amountCents <= 0) {
            throw ValidationException::withMessages(['amount' => 'An adjustment must be more than zero.']);
        }

        $charge = $this->lockCharge($folio, $chargeId);

        if (DB::table('folio_charges')->where('reverses_charge_id', $charge->id)->exists()) {
            throw ValidationException::withMessages(['charge' => 'This charge has already been undone.']);
        }

        $split = TaxResolver::split($amountCents, Money::rateMicros($charge->gst_rate ?? 0), (bool) $charge->tax_inclusive);
        $remaining = $this->remainingOfCharge($charge);

        if ($split['total'] > $remaining['total']) {
            throw ValidationException::withMessages(['amount' => 'The adjustment is more than what is left of this charge ('.Money::decimal($remaining['total']).').']);
        }

        return $this->insertChargeCorrection($property, $folio, $charge, 'Adjustment', $split, $reason, $userId, ['adjusts_charge_id' => $charge->id]);
    }

    /**
     * Posts one night's room charge on many folios at once, for the night close. The caller has checked that none of the
     * keys was used before. All the folios are locked first, in one order, like lockFolio does for one.
     *
     * @param  list<array{folio_id: int, key: string, net: int, tax: int, rate_micros: int}>  $nights
     */
    public function postRoomNights(Property $property, string $date, array $nights, ?int $userId): void
    {
        $this->assertInTransaction();

        if ($nights === []) {
            return;
        }

        $folios = DB::table('folios')
            ->where('property_id', $property->getKey())
            ->whereIn('id', array_column($nights, 'folio_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->get(['id', 'reservation_id'])
            ->keyBy('id');

        $postingDate = $this->businessDate->current($property)->toDateString();
        $now = now();
        $rows = [];

        foreach ($nights as $night) {
            $folio = $folios->get($night['folio_id']) ?? throw new HttpException(Response::HTTP_NOT_FOUND);

            $rows[] = [
                'folio_id' => $folio->id,
                'posting_date' => $postingDate,
                'stay_date' => $date,
                'charge_type' => 'Room',
                'entry_kind' => 'Charge',
                'transaction_code_id' => null,
                'description' => 'Room night · '.$date,
                'qty' => 1,
                'rate' => Money::decimal($night['net']),
                'amount' => Money::decimal($night['net']),
                'gst_rate' => TaxResolver::rateText($night['rate_micros']),
                'gst_amount' => Money::decimal($night['tax']),
                'total' => Money::decimal($night['net'] + $night['tax']),
                'tax_inclusive' => false,
                'auto_posted' => true,
                'is_alcohol' => false,
                'idempotency_key' => $night['key'],
                'reservation_id' => $folio->reservation_id,
                'posted_by_id' => $userId,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('folio_charges')->insert($chunk);
        }

        $this->recalculateMany($folios->keys()->all());
    }

    /**
     * Brings the folio's totals in line with its ledger rows. Summed in centavos.
     */
    public function recalculate(int $folioId): void
    {
        $this->recalculateMany([$folioId]);
    }

    /**
     * The same for many folios, with the same few queries however many there are.
     *
     * @param  list<int>  $folioIds
     */
    public function recalculateMany(array $folioIds): void
    {
        $totals = [];

        foreach ($folioIds as $id) {
            $totals[(int) $id] = ['net' => 0, 'tax' => 0, 'total' => 0, 'paid' => 0];
        }

        foreach (DB::table('folio_charges')->whereIn('folio_id', $folioIds)->get(['folio_id', 'amount', 'gst_amount', 'total']) as $charge) {
            $sum = &$totals[(int) $charge->folio_id];
            $sum['net'] += Money::cents($charge->amount);
            $sum['tax'] += Money::cents($charge->gst_amount);
            $sum['total'] += Money::cents($charge->total ?? $charge->amount);
            unset($sum);
        }

        foreach ($this->creditRows($folioIds)->get(['folio_id', 'amount']) as $payment) {
            $totals[(int) $payment->folio_id]['paid'] += Money::cents($payment->amount);
        }

        BulkUpdate::byId('folios', [
            'charges_total' => self::MONEY_COLUMN,
            'tax_total' => self::MONEY_COLUMN,
            'grand_total' => self::MONEY_COLUMN,
            'payments_total' => self::MONEY_COLUMN,
            'balance' => self::MONEY_COLUMN,
        ], array_map(fn (array $sum): array => [
            'charges_total' => Money::decimal($sum['net']),
            'tax_total' => Money::decimal($sum['tax']),
            'grand_total' => Money::decimal($sum['total']),
            'payments_total' => Money::decimal($sum['paid']),
            'balance' => Money::decimal($sum['total'] - $sum['paid']),
        ], $totals), ['updated_at' => now()]);

        $this->syncAdvances($folioIds);
    }

    /**
     * Each stay's advance paid is always the sum of its Advance payments, less any that were voided or reversed.
     * It is never written on its own.
     *
     * @param  list<int>  $folioIds
     */
    private function syncAdvances(array $folioIds): void
    {
        // Every folio of the stays these folios belong to.
        $stays = DB::table('folios')
            ->whereIn('reservation_id', DB::table('folios')->whereIn('id', $folioIds)->whereNotNull('reservation_id')->select('reservation_id'))
            ->pluck('reservation_id', 'id');

        if ($stays->isEmpty()) {
            return;
        }

        $advances = $stays->mapWithKeys(fn (mixed $reservationId): array => [(int) $reservationId => 0])->all();
        $advanceIds = DB::table('folio_payments')->whereIn('folio_id', $stays->keys())->where('payment_kind', 'Advance')->select('id');

        foreach (DB::table('folio_payments')
            ->whereIn('folio_id', $stays->keys())
            ->where(fn ($query) => $query->where('payment_kind', 'Advance')->orWhereIn('reverses_payment_id', $advanceIds))
            ->get(['folio_id', 'amount']) as $row) {
            $advances[(int) $stays[$row->folio_id]] += Money::cents($row->amount);
        }

        BulkUpdate::byId(
            'reservations',
            ['advance_paid' => self::MONEY_COLUMN],
            array_map(fn (int $cents): array => ['advance_paid' => Money::decimal($cents)], $advances),
            ['updated_at' => now()],
        );
    }

    /**
     * The folio payments that count as credit: the ledger kinds, plus legacy deposit rows not yet reconciled.
     *
     * @param  int|list<int>  $folioIds
     */
    public function creditRows(int|array $folioIds): Builder
    {
        return DB::table('folio_payments')
            ->whereIn('folio_id', (array) $folioIds)
            ->where(fn ($query) => $query
                ->whereIn('payment_kind', self::CREDIT_KINDS)
                ->orWhere(fn ($legacy) => $legacy->where('payment_kind', self::LEGACY_DEPOSIT_KIND)->whereNull('reclassified_at')));
    }

    public function balanceCents(int $folioId): int
    {
        $this->recalculate($folioId);

        return Money::cents(DB::table('folios')->where('id', $folioId)->value('balance'));
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function insertCredit(Property $property, object $folio, string $kind, int $signedCents, array $columns): int
    {
        $this->assertInTransaction();
        $key = $columns['idempotency_key'] ?? null;

        if ($key !== null && ($existing = $this->existingCredit($folio, $key, $kind, $signedCents))) {
            return $existing;
        }

        $id = DB::table('folio_payments')->insertGetId(array_merge([
            'folio_id' => $folio->id,
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'payment_kind' => $kind,
            'amount' => Money::decimal($signedCents),
            'created_at' => now(),
            'updated_at' => now(),
        ], $columns));

        if (($columns['mode'] ?? null) === 'Cash') {
            $what = match ($kind) {
                'Void', 'Reversal' => 'Payment undone',
                'Advance' => 'Advance payment',
                default => $kind,
            };
            Cashbox::record((int) $property->getKey(), $signedCents, $what, $this->businessDate->current($property)->toDateString(), (int) $folio->id, $columns['recorded_by_id'] ?? null);
        }

        $this->recalculate((int) $folio->id);

        return (int) $id;
    }

    /**
     * The row a repeated request already wrote. A key reused for a different payment is refused, not ignored.
     */
    private function existingCredit(object $folio, string $key, string $kind, int $signedCents): ?int
    {
        $existing = DB::table('folio_payments')->where('folio_id', $folio->id)->where('idempotency_key', $key)->first(['id', 'payment_kind', 'amount']);

        if ($existing === null) {
            return null;
        }

        if ($existing->payment_kind !== $kind || Money::cents($existing->amount) !== $signedCents) {
            throw ValidationException::withMessages(['idempotency_key' => 'This request key was already used for a different entry.']);
        }

        return (int) $existing->id;
    }

    private function lockCharge(object $folio, int $chargeId): object
    {
        $charge = DB::table('folio_charges')->where('folio_id', $folio->id)->where('id', $chargeId)->lockForUpdate()->first();

        if ($charge === null) {
            throw new HttpException(Response::HTTP_NOT_FOUND);
        }

        if (($charge->entry_kind ?? 'Charge') !== 'Charge') {
            throw ValidationException::withMessages(['charge' => 'A correction cannot itself be undone or adjusted.']);
        }

        if (Money::cents($charge->total ?? $charge->amount) <= 0) {
            throw ValidationException::withMessages(['charge' => 'Only a positive charge can be undone or adjusted.']);
        }

        if (in_array($charge->charge_type, Payers::COVERED_CHARGES, true) && $this->billedToAccount((int) $folio->id) > 0) {
            throw ValidationException::withMessages(['charge' => 'This charge has been billed to a company or travel agent, so it cannot change here.']);
        }

        return $charge;
    }

    /**
     * @return array{net: int, tax: int, total: int}
     */
    private function remainingOfCharge(object $charge): array
    {
        $net = Money::cents($charge->amount);
        $tax = Money::cents($charge->gst_amount);
        $total = Money::cents($charge->total ?? $charge->amount);

        foreach (DB::table('folio_charges')->where('adjusts_charge_id', $charge->id)->get(['amount', 'gst_amount', 'total']) as $adjustment) {
            $net += Money::cents($adjustment->amount);
            $tax += Money::cents($adjustment->gst_amount);
            $total += Money::cents($adjustment->total);
        }

        return ['net' => $net, 'tax' => $tax, 'total' => $total];
    }

    /**
     * @param  array{net: int, tax: int, total: int}  $positive  what is taken back, as positive centavos
     * @param  array<string, mixed>  $link
     */
    private function insertChargeCorrection(Property $property, object $folio, object $charge, string $kind, array $positive, string $reason, ?int $userId, array $link): int
    {
        $this->assertInTransaction();

        $id = DB::table('folio_charges')->insertGetId(array_merge([
            'folio_id' => $folio->id,
            'posting_date' => $this->businessDate->current($property)->toDateString(),
            'stay_date' => $charge->stay_date,
            'charge_type' => $charge->charge_type,
            'entry_kind' => $kind,
            'transaction_code_id' => $charge->transaction_code_id,
            'description' => "{$kind}: ".($charge->description ?? $charge->charge_type),
            'qty' => 1,
            'rate' => Money::decimal(-$positive['net']),
            'amount' => Money::decimal(-$positive['net']),
            'gst_rate' => $charge->gst_rate,
            'gst_amount' => Money::decimal(-$positive['tax']),
            'total' => Money::decimal(-$positive['total']),
            'tax_inclusive' => (bool) $charge->tax_inclusive,
            'auto_posted' => false,
            'is_alcohol' => (bool) $charge->is_alcohol,
            'reservation_id' => $charge->reservation_id,
            'reason' => $reason,
            'posted_by_id' => $userId,
            'created_at' => now(),
            'updated_at' => now(),
        ], $link));

        $this->recalculate((int) $folio->id);

        return (int) $id;
    }

    private function assertInTransaction(): void
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Folio ledger writes must run inside a transaction that holds the business date lock.');
        }
    }
}
