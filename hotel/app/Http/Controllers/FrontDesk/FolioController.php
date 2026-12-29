<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\Payers;
use App\Support\Folio\PaymentModes;
use App\Support\Folio\RoomCharges;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Guest folios: the bill for each booking, with room nights, extra charges and payments.
 */
class FolioController extends Controller
{
    private const AMOUNT = ['required', 'numeric', 'min:0.01', 'max:10000000', 'decimal:0,2'];

    /** Charge types a desk user can post by hand. Room nights are posted by the night audit. Their VAT comes from transaction codes. */
    private const CHARGE_TYPES = ['Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi', 'Early Check-in', 'Late Checkout', 'Early Departure', 'Cleaning Fee', 'Extra Guests', 'Pet Charge', 'Stolen / Damaged Items', 'Misc'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
        private readonly Ledger $ledger,
        private readonly Deposits $deposits,
        private readonly Payers $payers,
    ) {}

    /**
     * Folios of the hotel. A folio is opened for every live booking that does not have one yet.
     */
    public function index(Property $property): JsonResponse
    {
        $this->folios->openMissing($property);

        $folios = DB::table('folios')
            ->leftJoin('reservations', 'reservations.id', '=', 'folios.reservation_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->leftJoin('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->where('folios.property_id', $property->getKey())
            // A cancelled booking's folio stays listed while it is open: a cancellation charge or a refund is still due.
            ->where(fn ($query) => $query->whereNull('reservations.status')->orWhere('reservations.status', '!=', 'Cancelled')->orWhere('folios.status', 'Open'))
            ->orderBy('folios.code')
            ->get(['folios.id', 'folios.code', 'folios.guest_name', 'folios.status', 'folios.reservation_id', 'folios.grand_total', 'folios.payments_total', 'folios.balance', 'reservations.status as stay_status', 'reservations.check_in_date', 'reservations.check_out_date', 'rooms.room_number', 'room_types.room_type_name']);

        return response()->json(['data' => $folios->map(fn (object $folio): array => [
            'id' => (int) $folio->id,
            'number' => (string) $folio->code,
            'guest' => (string) ($folio->guest_name ?? ''),
            'status' => (string) ($folio->status ?? 'Open'),
            'reservation_id' => $folio->reservation_id !== null ? (int) $folio->reservation_id : null,
            'stay_status' => $folio->stay_status,
            'arrival' => $folio->check_in_date,
            'departure' => $folio->check_out_date,
            'room_number' => $folio->room_number,
            'room_type' => $folio->room_type_name,
            'total' => Money::float(Money::cents($folio->grand_total)),
            'paid' => Money::float(Money::cents($folio->payments_total)),
            'balance' => Money::float(Money::cents($folio->balance)),
        ])->values()->all()]);
    }

    public function show(Property $property, int $folio): JsonResponse
    {
        return response()->json(['data' => $this->detail($property, $this->findFolio($property, $folio))]);
    }

    /**
     * Posts one charge to an open folio. The VAT comes from the transaction code for the charge type.
     */
    public function postCharge(Request $request, Property $property, int $folio): JsonResponse
    {
        $validated = $request->validate([
            'charge_type' => ['required', 'string', Rule::in(self::CHARGE_TYPES)],
            'description' => ['required', 'string', 'max:255'],
            'amount' => self::AMOUNT,
            'is_alcohol' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ]);

        $key = $this->key($request, $validated);
        $record = $this->posting($property, $folio, function (object $open) use ($request, $property, $validated, $key): int {
            RoomCharges::assertAllowed($open, $validated['charge_type'], $key);

            return $this->ledger->postCharge($property, $open, $validated['charge_type'], $validated['description'], Money::cents($validated['amount']), [
                'is_alcohol' => (bool) ($validated['is_alcohol'] ?? false),
                'idempotency_key' => $key,
                'user_id' => $request->user()?->getKey(),
            ]);
        });

        $this->audit->record('folio.charge_posted', null, [
            'folio' => $record['folio']->code,
            'charge_id' => $record['id'],
            'charge_type' => $validated['charge_type'],
            'amount' => Money::decimal(Money::cents($validated['amount'])),
        ], $property);

        return $this->created($property, $folio);
    }

    /**
     * Records money received: a payment, or an advance before arrival. Security deposits are taken on the stay, not here.
     * More than the guest has left to pay is refused unless the desk says it is on purpose.
     */
    public function recordPayment(Request $request, Property $property, int $folio): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(PaymentModes::ALL)],
            'payment_kind' => ['sometimes', 'string', Rule::in(Ledger::MONEY_IN_KINDS)],
            'amount' => self::AMOUNT,
            'reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => in_array($request->input('mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'allow_overpayment' => ['sometimes', 'boolean'],
        ], [
            'payment_kind.in' => 'Record a payment or an advance here. A security deposit is taken on the stay, so it does not count toward the bill.',
            'reference.required' => 'Enter the reference number for this payment.',
        ]);

        $kind = $validated['payment_kind'] ?? 'Payment';
        $key = $this->key($request, $validated);
        $record = $this->posting($property, $folio, function (object $open) use ($request, $property, $validated, $kind, $key): int {
            // A repeat of a payment already recorded is answered by the ledger, whatever is left to pay by now.
            $repeat = $key !== null && DB::table('folio_payments')->where('folio_id', $open->id)->where('idempotency_key', $key)->exists();

            if (! $repeat && ! ($validated['allow_overpayment'] ?? false)) {
                $this->assertNotOverpaid($open, Money::cents($validated['amount']));
            }

            return $this->ledger->recordPayment(
                $property,
                $open,
                $kind,
                $validated['mode'],
                Money::cents($validated['amount']),
                $validated['reference'] ?? null,
                $key,
                $request->user()?->getKey(),
            );
        });

        $this->audit->record('folio.payment_recorded', null, [
            'folio' => $record['folio']->code,
            'payment_id' => $record['id'],
            'kind' => $kind,
            'mode' => $validated['mode'],
            'amount' => Money::decimal(Money::cents($validated['amount'])),
        ], $property);

        return $this->created($property, $folio);
    }

    /**
     * Records money already handed back to the guest from an overpaid folio. Nothing is recorded until the desk confirms
     * the money has actually been returned.
     */
    public function refund(Request $request, Property $property, int $folio): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(PaymentModes::ALL)],
            'amount' => self::AMOUNT,
            'reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => in_array($request->input('mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'reason' => ['required', 'string', 'max:500'],
            'money_returned' => ['accepted'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ], [
            'money_returned.accepted' => 'Record a refund only after the money has been returned to the guest.',
            'reference.required' => 'Enter the reference number of the refund.',
        ]);

        $record = $this->posting($property, $folio, fn (object $open): int => $this->ledger->refund(
            $property,
            $open,
            $validated['mode'],
            Money::cents($validated['amount']),
            $validated['reference'] ?? null,
            $validated['reason'],
            $this->key($request, $validated),
            $request->user()?->getKey(),
        ));

        $this->audit->record('folio.refund_recorded', null, [
            'folio' => $record['folio']->code,
            'payment_id' => $record['id'],
            'mode' => $validated['mode'],
            'amount' => Money::decimal(Money::cents($validated['amount'])),
            'reason' => $validated['reason'],
        ], $property);

        return $this->created($property, $folio);
    }

    /**
     * Undoes a payment or refund entered in error: a void on the same business day, a reversal after.
     */
    public function reversePayment(Request $request, Property $property, int $folio, int $payment): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $record = $this->posting($property, $folio, fn (object $open): int => $this->ledger->reversePayment(
            $property, $open, $payment, $validated['reason'], $request->user()?->getKey(),
        ));

        $this->audit->record('folio.payment_reversed', null, [
            'folio' => $record['folio']->code,
            'payment_id' => $payment,
            'correction_id' => $record['id'],
            'reason' => $validated['reason'],
        ], $property);

        return $this->created($property, $folio);
    }

    /**
     * Undoes a charge posted in error: a void on the same business day, a reversal after.
     */
    public function reverseCharge(Request $request, Property $property, int $folio, int $charge): JsonResponse
    {
        $validated = $request->validate(['reason' => ['required', 'string', 'max:500']]);

        $record = $this->posting($property, $folio, fn (object $open): int => $this->ledger->reverseCharge(
            $property, $open, $charge, $validated['reason'], $request->user()?->getKey(),
        ));

        $this->audit->record('folio.charge_reversed', null, [
            'folio' => $record['folio']->code,
            'charge_id' => $charge,
            'correction_id' => $record['id'],
            'reason' => $validated['reason'],
        ], $property);

        return $this->created($property, $folio);
    }

    /**
     * Allows part of a charge back, at that charge's own tax rate.
     */
    public function adjustCharge(Request $request, Property $property, int $folio, int $charge): JsonResponse
    {
        $validated = $request->validate([
            'amount' => self::AMOUNT,
            'reason' => ['required', 'string', 'max:500'],
        ]);

        $record = $this->posting($property, $folio, fn (object $open): int => $this->ledger->adjustCharge(
            $property, $open, $charge, Money::cents($validated['amount']), $validated['reason'], $request->user()?->getKey(),
        ));

        $this->audit->record('folio.charge_adjusted', null, [
            'folio' => $record['folio']->code,
            'charge_id' => $charge,
            'adjustment_id' => $record['id'],
            'amount' => Money::decimal(Money::cents($validated['amount'])),
            'reason' => $validated['reason'],
        ], $property);

        return $this->created($property, $folio);
    }

    private function assertNotOverpaid(object $folio, int $amountCents): void
    {
        $left = max(0, $this->payers->leftToPay($folio, $this->stay($folio)));

        if ($amountCents > $left) {
            throw ValidationException::withMessages(['amount' => 'The guest has ₱'.number_format($left / 100, 2).' left to pay for the stay. Check the amount, or confirm that the guest is paying extra on purpose.']);
        }
    }

    private function stay(object $folio): ?object
    {
        return $folio->reservation_id === null ? null : DB::table('reservations')->where('id', $folio->reservation_id)->first(['id', 'status', 'amount_after_tax', 'company_id', 'travel_agent_id']);
    }

    /**
     * Runs one ledger write under the shared business date lock and the folio row lock.
     *
     * @param  callable(object): int  $write
     * @return array{id: int, folio: object}
     */
    private function posting(Property $property, int $folio, callable $write): array
    {
        return DB::transaction(function () use ($property, $folio, $write): array {
            // Shared lock: the posting lands on the date the audit has not yet closed, and the audit waits for it.
            $this->businessDate->lockForPosting($property);
            $open = $this->ledger->lockOpenFolio($property, $folio);

            return ['id' => $write($open), 'folio' => $open];
        });
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function key(Request $request, array $validated): ?string
    {
        $key = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        return filled($key) ? mb_substr((string) $key, 0, 100) : null;
    }

    private function created(Property $property, int $folio): JsonResponse
    {
        return response()->json(['data' => $this->detail($property, $this->findFolio($property, $folio))], Response::HTTP_CREATED);
    }

    private function findFolio(Property $property, int $folio): object
    {
        $record = DB::table('folios')
            ->where('property_id', $property->getKey())
            ->where('id', $folio)
            ->first();

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Property $property, object $folio): array
    {
        $reservation = $folio->reservation_id !== null
            ? DB::table('reservations')
                ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
                ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
                ->where('reservations.property_id', $property->getKey())
                ->where('reservations.id', $folio->reservation_id)
                ->first(['reservations.code', 'reservations.status', 'reservations.check_in_date', 'reservations.check_out_date', 'reservations.nights', 'reservations.adults', 'room_types.room_type_name', 'rooms.room_number'])
            : null;

        $charges = DB::table('folio_charges')->where('folio_id', $folio->id)->orderBy('posting_date')->orderBy('id')->get();
        $payments = DB::table('folio_payments')->where('folio_id', $folio->id)->orderBy('posting_date')->orderBy('id')->get();
        $undoneCharges = $charges->pluck('reverses_charge_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $undonePayments = $payments->pluck('reverses_payment_id')->filter()->map(fn (mixed $id): int => (int) $id)->all();
        $stay = $this->stay($folio);

        return [
            'id' => (int) $folio->id,
            'number' => (string) $folio->code,
            'status' => (string) ($folio->status ?? 'Open'),
            'guest' => (string) ($folio->guest_name ?? ''),
            'reservation' => $reservation === null ? null : [
                'ref' => (string) $reservation->code,
                'status' => (string) $reservation->status,
                'room' => (string) ($reservation->room_number ?? $reservation->room_type_name),
                'arrival' => (string) $reservation->check_in_date,
                'departure' => (string) $reservation->check_out_date,
                'nights' => (int) $reservation->nights,
                'adults' => (int) $reservation->adults,
            ],
            'charges' => $charges->map(fn (object $charge): array => [
                'id' => (int) $charge->id,
                'date' => (string) $charge->posting_date,
                'type' => (string) $charge->charge_type,
                'entry' => (string) ($charge->entry_kind ?? 'Charge'),
                'description' => (string) ($charge->description ?? ''),
                'amount' => Money::float(Money::cents($charge->amount)),
                'vat_rate' => $charge->gst_rate !== null ? (float) $charge->gst_rate : null,
                'gst' => Money::float(Money::cents($charge->gst_amount)),
                'total' => Money::float(Money::cents($charge->total ?? $charge->amount)),
                'tax_inclusive' => (bool) ($charge->tax_inclusive ?? false),
                'voided' => $charge->voided_at !== null,
                'undone' => in_array((int) $charge->id, $undoneCharges, true),
                'corrects' => $charge->reverses_charge_id !== null ? (int) $charge->reverses_charge_id : ($charge->adjusts_charge_id !== null ? (int) $charge->adjusts_charge_id : null),
                'reason' => $charge->reason ?? $charge->void_reason,
            ])->values()->all(),
            'payments' => $payments->map(fn (object $payment): array => [
                'id' => (int) $payment->id,
                'date' => (string) $payment->posting_date,
                'kind' => (string) $payment->payment_kind,
                'mode' => (string) $payment->mode,
                'reference' => (string) ($payment->reference ?? ''),
                'amount' => Money::float(Money::cents($payment->amount)),
                'voided' => $payment->voided_at !== null,
                'undone' => in_array((int) $payment->id, $undonePayments, true),
                'corrects' => $payment->reverses_payment_id !== null ? (int) $payment->reverses_payment_id : null,
                'reason' => $payment->reason,
                'from_deposit' => $payment->security_deposit_transaction_id !== null,
                'legacy_deposit' => $payment->payment_kind === Ledger::LEGACY_DEPOSIT_KIND && $payment->reclassified_at === null,
                'moved_to_deposit' => $payment->reclassified_at !== null,
            ])->values()->all(),
            'totals' => [
                'charges' => Money::float(Money::cents($folio->charges_total)),
                'tax' => Money::float(Money::cents($folio->tax_total)),
                'grand_total' => Money::float(Money::cents($folio->grand_total)),
                'payments' => Money::float(Money::cents($folio->payments_total)),
                'balance' => Money::float(Money::cents($folio->balance)),
            ],
            // For the whole stay, room nights still to come included.
            'left_to_pay' => Money::float($this->payers->leftToPay($folio, $stay)),
            'payer' => $stay === null ? null : $this->payers->summary($stay),
            'deposit' => $stay === null ? null : $this->deposits->summary($property, $stay),
        ];
    }
}
