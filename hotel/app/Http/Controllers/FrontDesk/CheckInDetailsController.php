<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\PaymentModes;
use App\Support\Money;
use App\Support\Reservations\CardSignature;
use App\Support\StayGuests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The steps of check-in that record details: guest identity, the other guests in the room,
 * whether the room can charge to the bill, the security deposit and an advance payment.
 */
class CheckInDetailsController extends Controller
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Deposits $deposits,
        private readonly StayGuests $guests,
        private readonly Folios $folios,
        private readonly Ledger $ledger,
    ) {}

    /**
     * Saves the main guest's contact and ID details.
     */
    public function updateIdentity(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate(StayGuests::identityRules());
        $this->guests->saveIdentity($property, $this->findStay($property, $reservation), $validated);

        return response()->json(['data' => ['id_on_file' => filled($validated['id_number'] ?? null)]]);
    }

    /**
     * Replaces the other guests staying in the room. Each one is a row in stay_occupants.
     */
    public function syncOccupants(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate(StayGuests::occupantRules('present'));
        $this->guests->saveOccupants($this->findStay($property, $reservation), $validated['occupants']);

        return response()->json(['data' => ['count' => count($validated['occupants'])]]);
    }

    /**
     * Records the guest's signature on the registration card outside check-in, for a card signed later.
     */
    public function signCard(Request $request, Property $property, int $reservation, CardSignature $cardSignature): JsonResponse
    {
        $validated = $request->validate(CardSignature::rules('required'));
        $record = $this->findStay($property, $reservation);

        if (! in_array($record->status, ['Confirmed', 'Checked In'], true)) {
            throw ValidationException::withMessages(['signature' => 'Only a confirmed booking or a guest in house can sign the card.']);
        }

        DB::transaction(fn () => $cardSignature->save($property, $record, $validated['signature'], $request->user()?->getKey()));

        return response()->json(['data' => CardSignature::latest((int) $record->id)]);
    }

    /**
     * Sets whether restaurant, laundry and minibar charges can go to this room.
     */
    public function updateChargesAllowed(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'allowed' => ['required', 'boolean'],
        ]);

        $record = $this->findStay($property, $reservation);

        DB::table('reservations')->where('id', $record->id)->update([
            'room_charges_allowed' => $validated['allowed'],
            'updated_at' => now(),
        ]);

        $this->audit->record('reservation.charges_changed', null, [
            'code' => $record->code,
            'allowed' => $validated['allowed'],
        ], $property);

        return response()->json(['data' => ['allowed' => (bool) $validated['allowed']]]);
    }

    /**
     * Takes a security deposit for the stay. It goes to the deposit ledger, not the folio, so it does not lower the bill.
     */
    public function recordSecurityDeposit(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $this->validatedMoney($request, 'Enter the reference number for this deposit.');

        $key = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        [$transactionId, $created] = DB::transaction(function () use ($request, $validated, $property, $reservation, $key): array {
            // Shared lock, as every money posting: the audit cannot close the day under it.
            $this->businessDate->lockForPosting($property);

            $record = $this->findStay($property, $reservation);

            // A retry of the same request (a double click or a lost reply) returns the first entry and takes no money.
            // collect() still checks that the retry matches the first request's amount.
            $replay = $this->deposits->replayed($property, $record, $key) !== null;

            $id = $this->deposits->collect($property, $record, Money::cents($validated['amount']), [
                'mode' => $validated['mode'],
                'reference' => $validated['reference'] ?? null,
                'key' => $key,
                'user_id' => $request->user()?->getKey(),
            ]);

            return [$id, ! $replay];
        });

        if ($created) {
            $this->audit->record('security_deposit.collected', null, [
                'reservation_id' => $reservation,
                'transaction_id' => $transactionId,
                'amount' => Money::decimal(Money::cents($validated['amount'])),
                'mode' => $validated['mode'],
            ], $property);
        }

        return response()->json(['data' => ['transaction_id' => $transactionId]], $created ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Takes money toward the stay before the bill is due. It is an Advance on the folio, which is opened here when the
     * booking has none yet, so it lowers what the guest owes.
     */
    public function recordAdvance(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $this->validatedMoney($request, 'Enter the reference number for this payment.');
        $key = $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null);

        $paymentId = DB::transaction(function () use ($request, $validated, $property, $reservation, $key): int {
            $this->businessDate->lockForPosting($property);
            $record = $this->findStay($property, $reservation);

            if (! in_array($record->status, ['Confirmed', 'Checked In'], true)) {
                throw ValidationException::withMessages(['status' => 'An advance can only be taken for a confirmed booking or a guest in house.']);
            }

            $this->folios->openMissing($property, [(int) $record->id]);
            $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $record->id)->value('id'));

            return $this->ledger->recordPayment($property, $folio, 'Advance', $validated['mode'], Money::cents($validated['amount']), $validated['reference'] ?? null, $key, $request->user()?->getKey());
        });

        $this->audit->record('folio.payment_recorded', null, [
            'reservation_id' => $reservation,
            'payment_id' => $paymentId,
            'kind' => 'Advance',
            'mode' => $validated['mode'],
            'amount' => Money::decimal(Money::cents($validated['amount'])),
        ], $property);

        return response()->json(['data' => ['payment_id' => $paymentId]], Response::HTTP_CREATED);
    }

    /**
     * @return array{mode: string, amount: mixed, reference?: ?string, idempotency_key?: ?string}
     */
    private function validatedMoney(Request $request, string $referenceMissing): array
    {
        return $request->validate([
            'mode' => ['required', 'string', Rule::in(PaymentModes::ALL)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000', 'decimal:0,2'],
            'reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => in_array($request->input('mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ], ['reference.required' => $referenceMissing]);
    }

    private function findStay(Property $property, int $reservation): object
    {
        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'code', 'status', 'guest_id', 'room_type_id']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);

        return $record;
    }
}
