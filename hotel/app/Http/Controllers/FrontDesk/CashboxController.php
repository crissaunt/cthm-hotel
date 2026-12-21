<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Cashbox;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The front desk's cashbox: open it with a count, see what should be in it, and close it with a count.
 */
class CashboxController extends Controller
{
    private const CASH = ['required', 'numeric', 'min:0', 'max:10000000', 'decimal:0,2'];

    /** Closed shifts shown under the open one. */
    private const HISTORY = 10;

    public function __construct(private readonly Cashbox $cashbox) {}

    public function show(Property $property): JsonResponse
    {
        $session = Cashbox::current((int) $property->getKey());

        return response()->json(['data' => [
            'open' => $session === null ? null : $this->openSession($session),
            'closed' => DB::table('cashier_sessions')
                ->leftJoin('users as opener', 'opener.id', '=', 'cashier_sessions.user_id')
                ->leftJoin('users as closer', 'closer.id', '=', 'cashier_sessions.closed_by_id')
                ->where('cashier_sessions.property_id', $property->getKey())
                ->where('cashier_sessions.status', 'Closed')
                ->orderByDesc('cashier_sessions.id')
                ->limit(self::HISTORY)
                ->get(['cashier_sessions.*', 'opener.name as opened_by', 'closer.name as closed_by'])
                ->map(fn (object $row): array => [
                    'id' => (int) $row->id,
                    'opened_at' => (string) $row->opened_at,
                    'opened_by' => $row->opened_by,
                    'closed_at' => (string) $row->closed_at,
                    'closed_by' => $row->closed_by,
                    'expected' => (float) $row->expected_cash,
                    'counted' => (float) $row->counted_cash,
                    'difference' => (float) $row->variance,
                    'note' => $row->close_notes,
                ])->values()->all(),
        ]]);
    }

    public function open(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate(['opening_cash' => self::CASH]);
        $this->cashbox->open($property, Money::cents($validated['opening_cash']), $request->user());

        return $this->show($property)->setStatusCode(Response::HTTP_CREATED);
    }

    public function close(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'session_id' => ['required', 'integer'],
            'counted_cash' => self::CASH,
            // More cash can leave the box than was recorded coming in, so what is expected may be below zero.
            'expected_cash' => ['required', 'numeric', 'decimal:0,2'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        $this->cashbox->close(
            $property,
            (int) $validated['session_id'],
            Money::cents($validated['counted_cash']),
            Money::cents($validated['expected_cash']),
            $validated['note'] ?? null,
            $request->user(),
        );

        return $this->show($property);
    }

    /**
     * @return array<string, mixed>
     */
    private function openSession(object $session): array
    {
        $totals = $this->cashbox->totals($session);

        return [
            'id' => (int) $session->id,
            'opened_at' => (string) $session->opened_at,
            'opened_by' => DB::table('users')->where('id', $session->user_id)->value('name'),
            'opening_cash' => (float) $session->opening_float,
            'cash_in' => Money::float($totals['in']),
            'cash_out' => Money::float($totals['out']),
            'expected' => Money::float($totals['expected']),
            'entries' => DB::table('cashier_transactions')
                ->leftJoin('folios', 'folios.id', '=', 'cashier_transactions.folio_id')
                ->leftJoin('users', 'users.id', '=', 'cashier_transactions.posted_by_id')
                ->where('cashier_transactions.session_id', $session->id)
                ->orderByDesc('cashier_transactions.id')
                ->get(['cashier_transactions.id', 'cashier_transactions.amount', 'cashier_transactions.notes', 'cashier_transactions.posted_at', 'folios.guest_name', 'users.name as by'])
                ->map(fn (object $row): array => [
                    'id' => (int) $row->id,
                    'at' => (string) $row->posted_at,
                    'what' => (string) $row->notes,
                    'guest' => $row->guest_name,
                    'by' => $row->by,
                    'amount' => (float) $row->amount,
                ])->values()->all(),
        ];
    }
}
