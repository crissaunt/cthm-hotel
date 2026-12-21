<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Who pays for a stay: the guest, or a company or travel agent that takes the room.
 *
 * An account pays for the room and its tax. Everything else on the folio, and everything the guest has paid, stays the
 * guest's. Nothing moves until check-out: then the account's share leaves the folio as one "Billed to Account" credit
 * and becomes an invoice entry in the city ledger, in the same transaction.
 */
final class Payers
{
    public const GUEST = 'guest';

    /** What differs between the two kinds of account. Both lists of accounts are shared by all hotels. */
    public const ACCOUNTS = [
        'company' => ['table' => 'corporate_accounts', 'name' => 'company_name', 'folio' => 'billed_company_id', 'ledger' => 'company_id'],
        'travel_agent' => ['table' => 'travel_agents', 'name' => 'agent_name', 'folio' => 'billed_travel_agent_id', 'ledger' => 'travel_agent_id'],
    ];

    /** Charge types an account pays for. */
    public const COVERED_CHARGES = ['Room', 'Room Levy', 'Rate Adjustment'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Sets who pays on an open, locked folio. An account must be on and approved for billing.
     *
     * @return array{from: string, to: string} the payer names, for the audit log
     */
    public function set(object $folio, string $kind, ?int $accountId, ?string $reference): array
    {
        $columns = ['billed_company_id' => null, 'billed_travel_agent_id' => null];
        $name = (string) $folio->guest_name;

        if ($kind !== self::GUEST) {
            $account = $accountId === null ? null : $this->account($kind, $accountId);

            if ($account === null || $account['disabled']) {
                throw ValidationException::withMessages(['account_id' => 'Choose a company or travel agent that is turned on.']);
            }

            if (! $account['can_be_billed']) {
                throw ValidationException::withMessages(['account_id' => "{$account['name']} is not approved for billing. Approve it on Companies & Agents first."]);
            }

            $columns[self::ACCOUNTS[$kind]['folio']] = $accountId;
            $name = $account['name'];
        }

        $from = $this->payer($folio);

        DB::table('folios')->where('id', $folio->id)->update($columns + [
            'billed_to_guest' => $kind === self::GUEST,
            'bill_to_name' => $name,
            'billing_reference' => $kind === self::GUEST ? null : $reference,
            'payer_set_at' => now(),
            'updated_at' => now(),
        ]);

        return ['from' => $from['name'] ?? 'Guest', 'to' => $kind === self::GUEST ? 'Guest' : $name];
    }

    /**
     * The account's share of what is on the folio now and has not been billed yet, in centavos.
     */
    public function dueFromAccount(object $folio): int
    {
        if ($this->payer($folio)['kind'] === self::GUEST || $this->ledger->billedToAccount((int) $folio->id) > 0) {
            return 0;
        }

        return max($this->roomCents((int) $folio->id), 0);
    }

    /**
     * What the guest still owes on the folio, in centavos. Negative when the guest is owed money.
     */
    public function dueFromGuest(object $folio): int
    {
        return Money::cents($folio->balance) - $this->dueFromAccount($folio);
    }

    /**
     * Moves the account's share off the folio and onto what the account owes this hotel. The caller holds the property's
     * business date lock and the folio row.
     *
     * @return array{account: string, amount: string}|null null when there is nothing to bill
     */
    public function bill(Property $property, object $folio, ?int $userId): ?array
    {
        $cents = $this->dueFromAccount($folio);

        if ($cents === 0) {
            return null;
        }

        $payer = $this->payer($folio);
        $today = $this->businessDate->current($property)->toDateString();
        $key = ['property_id' => $property->getKey(), self::ACCOUNTS[$payer['kind']]['ledger'] => $payer['account_id']];
        $accountId = DB::table('city_ledger_accounts')->where($key)->value('id')
            ?? DB::table('city_ledger_accounts')->insertGetId($key + ['created_at' => now(), 'updated_at' => now()]);

        $this->ledger->billToAccount($property, $folio, $payer['name'], $cents, $folio->billing_reference, $userId);

        DB::table('city_ledger_entries')->insert([
            'account_id' => $accountId,
            'property_id' => $property->getKey(),
            'posting_date' => $today,
            'kind' => 'Invoice',
            'folio_id' => $folio->id,
            'invoice_date' => $today,
            'debit' => Money::decimal($cents),
            'credit' => 0,
            'reference' => $folio->billing_reference,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('city_ledger_accounts')->where('id', $accountId)->update([
            'balance' => Money::decimal(self::owedCents((int) $accountId)),
            'updated_at' => now(),
        ]);

        return ['account' => $payer['name'], 'amount' => Money::decimal($cents)];
    }

    /**
     * What one city ledger account owes: everything billed, less everything credited.
     */
    public static function owedCents(int $accountId): int
    {
        $owed = 0;

        foreach (DB::table('city_ledger_entries')->where('account_id', $accountId)->get(['debit', 'credit']) as $entry) {
            $owed += Money::cents($entry->debit) - Money::cents($entry->credit);
        }

        return $owed;
    }

    /**
     * Who pays for a stay and how the bill splits. The expected figures use the booked room price, because room nights
     * only reach the folio when each day is closed.
     *
     * @param  object  $reservation  with id, amount_after_tax, company_id and travel_agent_id
     * @return array<string, mixed>
     */
    public function summary(object $reservation): array
    {
        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first();
        $payer = $folio === null ? ['kind' => self::GUEST, 'account_id' => null, 'name' => null] : $this->payer($folio);
        $billed = $folio === null ? 0 : $this->ledger->billedToAccount((int) $folio->id);
        $paid = $folio === null ? 0 : Money::cents($folio->payments_total) - $billed;
        $extras = $folio === null ? 0 : Money::cents($folio->grand_total) - $this->roomCents((int) $folio->id);
        $room = Money::cents($reservation->amount_after_tax);
        $account = $payer['kind'] === self::GUEST ? 0 : $room;

        return $payer + [
            'reference' => $folio?->billing_reference,
            'billed' => $billed > 0,
            'covered' => Money::float($folio === null ? 0 : ($billed > 0 ? $billed : $this->dueFromAccount($folio))),
            'guest_owes' => Money::float($folio === null ? 0 : $this->dueFromGuest($folio)),
            'expected' => [
                'stay' => Money::float($room + $extras),
                'room' => Money::float($room),
                'account' => Money::float($account),
                'paid' => Money::float($paid),
                'guest' => Money::float($room + $extras - $account - $paid),
            ],
            'suggested' => $folio?->payer_set_at === null ? $this->suggested($reservation) : null,
        ];
    }

    /**
     * @return array{kind: string, account_id: ?int, name: ?string}
     */
    public function payer(object $folio): array
    {
        foreach (self::ACCOUNTS as $kind => $map) {
            $id = $folio->{$map['folio']};

            if ($id !== null) {
                return ['kind' => $kind, 'account_id' => (int) $id, 'name' => $this->account($kind, (int) $id)['name'] ?? null];
            }
        }

        return ['kind' => self::GUEST, 'account_id' => null, 'name' => null];
    }

    /**
     * The company or agent already named on the booking, offered until staff choose who pays.
     *
     * @return array{kind: string, account_id: int, name: string, can_be_billed: bool}|null
     */
    private function suggested(object $reservation): ?array
    {
        foreach (self::ACCOUNTS as $kind => $map) {
            $id = $reservation->{$map['ledger']};
            $account = $id === null ? null : $this->account($kind, (int) $id);

            if ($account !== null) {
                return ['kind' => $kind, 'account_id' => (int) $id, 'name' => $account['name'], 'can_be_billed' => $account['can_be_billed'] && ! $account['disabled']];
            }
        }

        return null;
    }

    /**
     * @return array{name: string, can_be_billed: bool, disabled: bool}|null
     */
    private function account(string $kind, int $id): ?array
    {
        $row = DB::table(self::ACCOUNTS[$kind]['table'])->where('id', $id)->first();

        return $row === null ? null : [
            'name' => (string) $row->{self::ACCOUNTS[$kind]['name']},
            'can_be_billed' => (bool) $row->credit_allowed,
            'disabled' => (bool) $row->disabled,
        ];
    }

    private function roomCents(int $folioId): int
    {
        $total = 0;

        foreach (DB::table('folio_charges')->where('folio_id', $folioId)->whereIn('charge_type', self::COVERED_CHARGES)->get(['amount', 'total']) as $charge) {
            $total += Money::cents($charge->total ?? $charge->amount);
        }

        return $total;
    }
}
