<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\PaymentModes;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * A stay's security deposit: what is held, and refunding it, putting it toward the bill, withholding it for damage,
 * or undoing an entry made in error. Taking a deposit is on CheckInDetailsController.
 */
class SecurityDepositController extends Controller
{
    private const AMOUNT = ['required', 'numeric', 'min:0.01', 'max:10000000', 'decimal:0,2'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Deposits $deposits,
        private readonly Folios $folios,
    ) {}

    public function show(Property $property, int $reservation): JsonResponse
    {
        return response()->json(['data' => $this->deposits->summary($property, $this->findStay($property, $reservation))]);
    }

    /**
     * Records deposit money that has been handed back to the guest.
     */
    public function refund(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'amount' => self::AMOUNT,
            'mode' => ['required', 'string', Rule::in(PaymentModes::ALL)],
            'reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => in_array($request->input('mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'reason' => ['nullable', 'string', 'max:500'],
            'money_returned' => ['accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ], [
            'money_returned.accepted' => 'Record a refund only after the money has been returned to the guest.',
            'reference.required' => 'Enter the reference number of the refund.',
        ]);

        return $this->move($request, $property, $reservation, 'refund', $validated, fn (object $stay, array $details): int => $this->deposits->refund(
            $property, $stay, Money::cents($validated['amount']), $details + [
                'mode' => $validated['mode'],
                'reference' => $validated['reference'] ?? null,
                'reason' => $validated['reason'] ?? 'Deposit returned',
            ],
        ));
    }

    /**
     * Puts held deposit money toward the bill.
     */
    public function apply(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'amount' => self::AMOUNT,
            'reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->move($request, $property, $reservation, 'apply', $validated, function (object $stay, array $details) use ($property, $validated): int {
            $this->folios->openMissing($property, [(int) $stay->id]);

            return $this->deposits->apply($property, $stay, Money::cents($validated['amount']), $details + [
                'reason' => $validated['reason'] ?? 'Guest asked to pay from the deposit',
            ]);
        });
    }

    /**
     * Keeps deposit money for damage: a damage charge on the folio, paid from the deposit.
     */
    public function withhold(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'amount' => self::AMOUNT,
            'reason' => ['required', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        return $this->move($request, $property, $reservation, 'withhold', $validated, function (object $stay, array $details) use ($property, $validated): int {
            $this->folios->openMissing($property, [(int) $stay->id]);

            return $this->deposits->withhold($property, $stay, Money::cents($validated['amount']), $details + ['reason' => $validated['reason']]);
        });
    }

    /**
     * Undoes a deposit entry made in error, with its folio rows.
     */
    public function reverse(Request $request, Property $property, int $reservation, int $transaction): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        return $this->move($request, $property, $reservation, 'reverse', $validated, fn (object $stay, array $details): int => $this->deposits->reverse(
            $property, $stay, $transaction, $validated['reason'], $details['user_id'],
        ));
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  callable(object, array{key: ?string, user_id: ?int}): int  $write
     */
    private function move(Request $request, Property $property, int $reservation, string $action, array $validated, callable $write): JsonResponse
    {
        $transactionId = DB::transaction(function () use ($request, $property, $reservation, $validated, $write): int {
            $this->businessDate->lockForPosting($property);
            $stay = $this->findStay($property, $reservation);
            $key = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

            return $write($stay, ['key' => filled($key) ? (string) $key : null, 'user_id' => $request->user()?->getKey()]);
        });

        $this->audit->record("security_deposit.{$action}", null, [
            'reservation_id' => $reservation,
            'transaction_id' => $transactionId,
            'amount' => isset($validated['amount']) ? Money::decimal(Money::cents($validated['amount'])) : null,
            'reason' => $validated['reason'] ?? null,
        ], $property);

        $stay = $this->findStay($property, $reservation);

        return response()->json(['data' => $this->deposits->summary($property, $stay) + ['transaction_id' => $transactionId]], Response::HTTP_CREATED);
    }

    private function findStay(Property $property, int $reservation): object
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'guest_id']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }
}
