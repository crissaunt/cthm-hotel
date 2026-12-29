<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\Folio\Payers;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Companies and travel agents a stay can be billed to. All hotels share the accounts; what each one owes is per hotel.
 */
class BillingAccountController extends Controller
{
    /** Allowed values, as documented on the travel_agents table. */
    private const AGENT_TYPES = ['Travel Agent', 'OTA', 'Tour Operator', 'Corporate Desk'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function index(Property $property): JsonResponse
    {
        $accounts = [];

        foreach (Payers::ACCOUNTS as $kind => $map) {
            $owed = $this->owed($property, $kind);

            foreach (DB::table($map['table'])->orderBy($map['name'])->get() as $row) {
                $accounts[] = $this->row($kind, $row, $owed[(int) $row->id] ?? 0);
            }
        }

        return response()->json(['data' => $accounts]);
    }

    /**
     * One account with the stays billed to it at this hotel, newest first.
     */
    public function show(Property $property, string $kind, int $account): JsonResponse
    {
        $row = $this->find($kind, $account);

        $entries = DB::table('city_ledger_entries')
            ->join('city_ledger_accounts', 'city_ledger_accounts.id', '=', 'city_ledger_entries.account_id')
            ->leftJoin('folios', 'folios.id', '=', 'city_ledger_entries.folio_id')
            ->leftJoin('reservations', 'reservations.id', '=', 'folios.reservation_id')
            ->where('city_ledger_accounts.property_id', $property->getKey())
            ->where('city_ledger_accounts.'.Payers::ACCOUNTS[$kind]['ledger'], $account)
            ->orderByDesc('city_ledger_entries.id')
            ->get([
                'city_ledger_entries.id', 'city_ledger_entries.posting_date', 'city_ledger_entries.reference',
                'city_ledger_entries.debit', 'city_ledger_entries.credit', 'folios.code as folio', 'folios.guest_name',
                'reservations.code as booking', 'reservations.check_in_date', 'reservations.check_out_date',
            ]);

        return response()->json(['data' => $this->row($kind, $row, $this->owed($property, $kind)[$account] ?? 0) + [
            'entries' => $entries->map(fn (object $entry): array => [
                'id' => (int) $entry->id,
                'date' => (string) $entry->posting_date,
                'guest' => $entry->guest_name,
                'booking' => $entry->booking,
                'folio' => $entry->folio,
                'arrival' => $entry->check_in_date,
                'departure' => $entry->check_out_date,
                'reference' => $entry->reference,
                'amount' => Money::float(Money::cents($entry->debit) - Money::cents($entry->credit)),
            ])->values()->all(),
        ]]);
    }

    public function store(Request $request, Property $property): JsonResponse
    {
        $kind = $request->validate(['kind' => ['required', Rule::in(array_keys(Payers::ACCOUNTS))]])['kind'];
        $columns = $this->columns($request, $kind);

        $id = DB::table(Payers::ACCOUNTS[$kind]['table'])->insertGetId($columns + ['created_at' => now(), 'updated_at' => now()]);
        $this->audit->record('billing_account.created', null, ['kind' => $kind, 'id' => $id, ...$columns], $property);

        return response()->json(['data' => $this->row($kind, $this->find($kind, $id), 0)], Response::HTTP_CREATED);
    }

    public function update(Request $request, Property $property, string $kind, int $account): JsonResponse
    {
        $before = (array) $this->find($kind, $account);
        $columns = $this->columns($request, $kind, $account);

        DB::table(Payers::ACCOUNTS[$kind]['table'])->where('id', $account)->update($columns + ['updated_at' => now()]);
        $this->audit->record('billing_account.updated', null, [
            'kind' => $kind,
            'id' => $account,
            'from' => array_intersect_key($before, $columns),
            'to' => $columns,
        ], $property);

        return response()->json(['data' => $this->row($kind, $this->find($kind, $account), $this->owed($property, $kind)[$account] ?? 0)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function columns(Request $request, string $kind, ?int $ignore = null): array
    {
        $map = Payers::ACCOUNTS[$kind];

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255', Rule::unique($map['table'], $map['name'])->ignore($ignore)],
            'agent_type' => ['nullable', Rule::in(self::AGENT_TYPES)],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'can_be_billed' => ['sometimes', 'boolean'],
            'active' => ['sometimes', 'boolean'],
        ], ['name.unique' => 'An account with this name already exists.']);

        return [
            $map['name'] => $validated['name'],
            'contact_name' => $validated['contact_name'] ?? null,
            'contact_phone' => $validated['contact_phone'] ?? null,
            'contact_email' => $validated['contact_email'] ?? null,
            'credit_allowed' => (bool) ($validated['can_be_billed'] ?? false),
            'disabled' => ! ($validated['active'] ?? true),
        ] + ($kind === 'travel_agent' ? ['agent_type' => $validated['agent_type'] ?? 'Travel Agent'] : []);
    }

    private function find(string $kind, int $id): object
    {
        $row = DB::table(Payers::ACCOUNTS[$kind]['table'])->where('id', $id)->first();

        abort_if($row === null, Response::HTTP_NOT_FOUND);

        return $row;
    }

    /**
     * What each account owes this hotel, in centavos, by company or agent id.
     *
     * @return array<int, int>
     */
    private function owed(Property $property, string $kind): array
    {
        $column = Payers::ACCOUNTS[$kind]['ledger'];
        $owed = [];

        // Every entry of every account in one read. Added up in centavos, as Payers::owedCents does for one account.
        $entries = DB::table('city_ledger_entries')
            ->join('city_ledger_accounts', 'city_ledger_accounts.id', '=', 'city_ledger_entries.account_id')
            ->where('city_ledger_accounts.property_id', $property->getKey())
            ->whereNotNull("city_ledger_accounts.{$column}")
            ->get(["city_ledger_accounts.{$column} as holder", 'city_ledger_entries.debit', 'city_ledger_entries.credit']);

        foreach ($entries as $entry) {
            $owed[(int) $entry->holder] = ($owed[(int) $entry->holder] ?? 0) + Money::cents($entry->debit) - Money::cents($entry->credit);
        }

        return $owed;
    }

    /**
     * @return array<string, mixed>
     */
    private function row(string $kind, object $row, int $owedCents): array
    {
        return [
            'kind' => $kind,
            'id' => (int) $row->id,
            'name' => (string) $row->{Payers::ACCOUNTS[$kind]['name']},
            'agent_type' => $row->agent_type ?? null,
            'contact_name' => $row->contact_name,
            'contact_phone' => $row->contact_phone,
            'contact_email' => $row->contact_email,
            'can_be_billed' => (bool) $row->credit_allowed,
            'active' => ! $row->disabled,
            'owed' => Money::float($owedCents),
        ];
    }
}
