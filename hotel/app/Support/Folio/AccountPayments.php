<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Cashbox;
use App\Support\Money;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Money a company or travel agent pays toward the stays billed to it. Each payment is one credit in the city ledger;
 * an entry is never edited or removed, so undoing a payment adds the opposite entry.
 */
final class AccountPayments
{
    /** Ways an account can pay. The other modes describe who pays for a stay, not money received. */
    public const MODES = ['Bank Transfer', 'Cheque', 'Cash', 'Card', 'GCash', 'Maya', 'Other'];

    public function __construct(private readonly BusinessDate $businessDate) {}

    /**
     * Records a payment of at most what the account owes this hotel. The mode is kept in the entry's notes.
     *
     * @return array{id: int, created: bool} created is false when the request key was already used for this payment
     */
    public function record(Property $property, string $kind, int $holderId, string $name, string $mode, int $amountCents, ?string $reference, ?string $key, ?int $userId): array
    {
        return DB::transaction(function () use ($property, $kind, $holderId, $name, $mode, $amountCents, $reference, $key, $userId): array {
            $today = $this->businessDate->lockForPosting($property)->toDateString();
            $account = $this->lockAccount($property, $kind, $holderId);

            if ($account !== null && $key !== null) {
                $existing = DB::table('city_ledger_entries')->where('account_id', $account->id)->where('idempotency_key', $key)->first();

                if ($existing !== null) {
                    if (Money::cents($existing->credit) !== $amountCents) {
                        throw ValidationException::withMessages(['idempotency_key' => 'This request key was already used for a different entry.']);
                    }

                    return ['id' => (int) $existing->id, 'created' => false];
                }
            }

            $owed = $account === null ? 0 : Payers::owedCents((int) $account->id);

            if ($amountCents > $owed) {
                throw ValidationException::withMessages(['amount' => $owed <= 0
                    ? 'This account owes nothing, so there is no payment to record.'
                    : 'This account owes ₱'.number_format($owed / 100, 2).'. Enter that amount or less.']);
            }

            $id = $this->insert($property, (int) $account->id, $today, [
                'kind' => 'Payment',
                'debit' => 0,
                'credit' => Money::decimal($amountCents),
                'reference' => $reference,
                'notes' => $mode,
                'received_on' => $today,
                'idempotency_key' => $key,
            ]);

            if ($mode === 'Cash') {
                Cashbox::record((int) $property->getKey(), $amountCents, "Payment from {$name}", $today, null, $userId);
            }

            return ['id' => $id, 'created' => true];
        });
    }

    /**
     * Undoes a payment entered in error, once. The account owes the amount again.
     *
     * @return array{id: int, amount: string}
     */
    public function reverse(Property $property, string $kind, int $holderId, string $name, int $entryId, ?int $userId): array
    {
        return DB::transaction(function () use ($property, $kind, $holderId, $name, $entryId, $userId): array {
            $today = $this->businessDate->lockForPosting($property)->toDateString();
            $account = $this->lockAccount($property, $kind, $holderId);
            $payment = $account === null ? null : DB::table('city_ledger_entries')->where('account_id', $account->id)->where('id', $entryId)->where('kind', 'Payment')->first();

            if ($payment === null) {
                throw new HttpException(Response::HTTP_NOT_FOUND);
            }

            if (DB::table('city_ledger_entries')->where('reverses_id', $payment->id)->exists()) {
                throw ValidationException::withMessages(['payment' => 'This payment has already been undone.']);
            }

            $id = $this->insert($property, (int) $account->id, $today, [
                'kind' => 'Adjustment',
                'debit' => $payment->credit,
                'credit' => 0,
                'reference' => $payment->reference,
                'notes' => $payment->notes,
                'reverses_id' => $payment->id,
            ]);

            if ($payment->notes === 'Cash') {
                Cashbox::record((int) $property->getKey(), -Money::cents($payment->credit), "Undone payment from {$name}", $today, null, $userId);
            }

            return ['id' => $id, 'amount' => Money::decimal(Money::cents($payment->credit))];
        });
    }

    private function lockAccount(Property $property, string $kind, int $holderId): ?object
    {
        return DB::table('city_ledger_accounts')
            ->where('property_id', $property->getKey())
            ->where(Payers::ACCOUNTS[$kind]['ledger'], $holderId)
            ->lockForUpdate()
            ->first();
    }

    /**
     * @param  array<string, mixed>  $columns
     */
    private function insert(Property $property, int $accountId, string $date, array $columns): int
    {
        $id = DB::table('city_ledger_entries')->insertGetId($columns + [
            'account_id' => $accountId,
            'property_id' => $property->getKey(),
            'posting_date' => $date,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('city_ledger_accounts')->where('id', $accountId)->update([
            'balance' => Money::decimal(Payers::owedCents($accountId)),
            'updated_at' => now(),
        ]);

        return (int) $id;
    }
}
