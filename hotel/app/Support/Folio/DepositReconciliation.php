<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Support\Facades\DB;

/**
 * Finds security deposits that were recorded as folio payments before the deposit ledger existed, and sorts each one:
 *
 *  - move: the folio is open and the stay is still live, so the row can safely become a deposit collection.
 *    Moving it takes it out of the folio's payments, so the balance due goes up by the deposit.
 *  - review: anything else (a closed folio, a stay that ended, a refund or correction on the folio, an odd amount).
 *    These are left exactly as they are; a person decides what each one was.
 *
 * Nothing is changed unless apply() is called, and apply() only ever moves rows sorted as "move".
 */
final class DepositReconciliation
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly Deposits $deposits,
        private readonly Ledger $ledger,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return list<array{payment_id: int, property: string, folio: string, reservation: ?string, status: ?string, folio_status: string, date: string, mode: string, amount: string, balance: string, balance_after: ?string, action: string, why: string}>
     */
    public function inspect(?Property $only = null): array
    {
        $rows = DB::table('folio_payments')
            ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
            ->leftJoin('reservations', 'reservations.id', '=', 'folios.reservation_id')
            ->leftJoin('properties', 'properties.id', '=', 'folios.property_id')
            ->where('folio_payments.payment_kind', Ledger::LEGACY_DEPOSIT_KIND)
            ->whereNull('folio_payments.reclassified_at')
            ->when($only !== null, fn ($query) => $query->where('folios.property_id', $only->getKey()))
            ->orderBy('folio_payments.id')
            ->get([
                'folio_payments.id', 'folio_payments.folio_id', 'folio_payments.posting_date', 'folio_payments.mode', 'folio_payments.amount',
                'folios.code as folio_code', 'folios.status as folio_status', 'folios.balance', 'folios.property_id',
                'reservations.id as reservation_id', 'reservations.code as reservation_code', 'reservations.status as reservation_status',
                'properties.short_code',
            ]);

        $report = [];

        foreach ($rows as $row) {
            [$action, $why] = $this->classify($row);
            $balance = Money::cents($row->balance);

            $report[] = [
                'payment_id' => (int) $row->id,
                'property' => (string) ($row->short_code ?? $row->property_id),
                'folio' => (string) $row->folio_code,
                'reservation' => $row->reservation_code,
                'status' => $row->reservation_status,
                'folio_status' => (string) ($row->folio_status ?? 'Open'),
                'date' => (string) $row->posting_date,
                'mode' => (string) $row->mode,
                'amount' => Money::decimal(Money::cents($row->amount)),
                'balance' => Money::decimal($balance),
                'balance_after' => $action === 'move' ? Money::decimal($balance + Money::cents($row->amount)) : null,
                'action' => $action,
                'why' => $why,
            ];
        }

        return $report;
    }

    /**
     * Moves the rows sorted as "move", one transaction per hotel under its business date lock. With $paymentIds, only those.
     *
     * @param  list<int>|null  $paymentIds
     * @return list<int> the folio payment ids moved
     */
    public function apply(?Property $only = null, ?array $paymentIds = null): array
    {
        $moved = [];
        $candidates = collect($this->inspect($only))
            ->where('action', 'move')
            ->when($paymentIds !== null, fn ($rows) => $rows->whereIn('payment_id', $paymentIds));

        foreach ($candidates->groupBy('property') as $rows) {
            $propertyId = DB::table('folios')->join('folio_payments', 'folio_payments.folio_id', '=', 'folios.id')
                ->where('folio_payments.id', $rows->first()['payment_id'])->value('folios.property_id');
            $property = Property::query()->findOrFail($propertyId);

            DB::transaction(function () use ($property, $rows, &$moved): void {
                $this->businessDate->lockForClose($property);

                foreach ($rows as $item) {
                    $payment = DB::table('folio_payments')->where('id', $item['payment_id'])->lockForUpdate()->first();
                    $folio = $this->ledger->lockFolio($property, (int) $payment->folio_id);
                    $reservation = DB::table('reservations')->where('id', $folio->reservation_id)->first();

                    // Sorted again under the locks: anything that changed since the report is left alone.
                    $row = (object) [
                        'id' => $payment->id, 'amount' => $payment->amount, 'folio_status' => $folio->status, 'folio_id' => $folio->id,
                        'reservation_id' => $reservation?->id, 'reservation_status' => $reservation?->status,
                    ];

                    if ($payment->reclassified_at !== null || $this->classify($row)[0] !== 'move') {
                        continue;
                    }

                    $before = Money::cents($folio->balance);
                    $this->deposits->adoptLegacyPayment($property, $reservation, $payment, null);
                    $after = $this->ledger->balanceCents((int) $folio->id);
                    $moved[] = (int) $payment->id;

                    $this->audit->record('security_deposit.reconciled', null, [
                        'folio' => $folio->code,
                        'folio_payment_id' => (int) $payment->id,
                        'amount' => Money::decimal(Money::cents($payment->amount)),
                        'balance_before' => Money::decimal($before),
                        'balance_after' => Money::decimal($after),
                    ], $property);
                }
            });
        }

        return $moved;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function classify(object $row): array
    {
        if ($row->reservation_id === null) {
            return ['review', 'The folio has no booking.'];
        }

        if (Money::cents($row->amount) <= 0) {
            return ['review', 'The amount is not positive.'];
        }

        if (($row->folio_status ?? 'Open') !== 'Open') {
            return ['review', 'The folio is closed, so the deposit may already have been settled as payment. Check with the cashier.'];
        }

        if (! in_array($row->reservation_status, ['Confirmed', 'Checked In'], true)) {
            return ['review', "The stay is {$row->reservation_status}, so the deposit may have been kept or returned outside the system."];
        }

        $corrections = DB::table('folio_payments')
            ->where('folio_id', $row->folio_id)
            ->where('id', '!=', $row->id)
            ->whereNotIn('payment_kind', ['Payment', 'Advance', Ledger::LEGACY_DEPOSIT_KIND])
            ->exists();

        if ($corrections) {
            return ['review', 'The folio has refunds or corrections, so part of the deposit may already have been returned.'];
        }

        if (DB::table('security_deposits')->join('security_deposit_transactions', 'security_deposit_transactions.security_deposit_id', '=', 'security_deposits.id')
            ->where('security_deposits.reservation_id', $row->reservation_id)
            ->whereNull('security_deposit_transactions.legacy_folio_payment_id')
            ->exists()) {
            return ['review', 'The stay already has deposit entries in the new ledger, so this could be counted twice.'];
        }

        return ['move', 'Open folio on a live stay: a deposit taken at check-in.'];
    }
}
