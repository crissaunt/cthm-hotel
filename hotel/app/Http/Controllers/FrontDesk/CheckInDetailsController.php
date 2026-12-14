<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Deposits;
use App\Support\Folio\PaymentModes;
use App\Support\Money;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The steps of check-in that record details: guest identity, the other guests in the room,
 * whether the room can charge to the bill, and the security deposit.
 */
class CheckInDetailsController extends Controller
{
    /** Allowed values, as documented on the guest and occupant columns. */
    private const ID_TYPES = ['Passport', 'Driver\'s License', 'National ID', 'UMID', 'PRC ID', 'Other'];

    private const GENDERS = ['Male', 'Female', 'Other'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Deposits $deposits,
    ) {}

    /**
     * Saves the main guest's contact and ID details.
     */
    public function updateIdentity(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'email', 'max:255'],
            'nationality' => ['nullable', 'string', 'max:100'],
            'id_type' => ['nullable', 'string', Rule::in(self::ID_TYPES)],
            'id_number' => ['nullable', 'string', 'max:100'],
        ]);

        $record = $this->findStay($property, $reservation);

        if ($record->guest_id === null) {
            throw ValidationException::withMessages(['guest' => 'This booking has no guest record.']);
        }

        DB::table('guests')->where('id', $record->guest_id)->update([
            'phone' => $validated['phone'] ?? null,
            'email' => isset($validated['email']) ? mb_strtolower($validated['email']) : null,
            'nationality' => $validated['nationality'] ?? null,
            'id_type' => $validated['id_type'] ?? null,
            'id_number' => $validated['id_number'] ?? null,
            'updated_at' => now(),
        ]);

        $this->audit->record('guest.identity_updated', null, ['code' => $record->code], $property);

        return response()->json(['data' => ['id_on_file' => filled($validated['id_number'] ?? null)]]);
    }

    /**
     * Replaces the other guests staying in the room. Each one is a row in stay_occupants.
     */
    public function syncOccupants(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'occupants' => ['present', 'array', 'max:19'],
            'occupants.*.full_name' => ['required', 'string', 'max:255'],
            'occupants.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'occupants.*.gender' => ['nullable', 'string', Rule::in(self::GENDERS)],
            'occupants.*.nationality' => ['nullable', 'string', 'max:100'],
            'occupants.*.id_type' => ['nullable', 'string', Rule::in(self::ID_TYPES)],
            'occupants.*.id_number' => ['nullable', 'string', 'max:100'],
        ]);

        $record = $this->findStay($property, $reservation);

        DB::transaction(function () use ($record, $validated): void {
            DB::table('stay_occupants')->where('reservation_id', $record->id)->delete();

            foreach (array_values($validated['occupants']) as $index => $occupant) {
                DB::table('stay_occupants')->insert([
                    'reservation_id' => $record->id,
                    'idx' => $index,
                    'full_name' => trim($occupant['full_name']),
                    'age' => $occupant['age'] ?? null,
                    'gender' => $occupant['gender'] ?? null,
                    'nationality' => $occupant['nationality'] ?? null,
                    'id_type' => $occupant['id_type'] ?? null,
                    'id_number' => $occupant['id_number'] ?? null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return response()->json(['data' => ['count' => count($validated['occupants'])]]);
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
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(PaymentModes::ALL)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000', 'decimal:0,2'],
            'reference' => ['nullable', 'string', 'max:255', Rule::requiredIf(fn (): bool => in_array($request->input('mode'), PaymentModes::NEEDS_REFERENCE, true))],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ], ['reference.required' => 'Enter the reference number for this deposit.']);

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
