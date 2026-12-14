<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Folios;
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

    /** Same list the folio payment endpoint accepts. */
    private const PAYMENT_MODES = ['Cash', 'Foreign Cash', 'Card', 'UPI', 'QRIS', 'Alipay', 'WeChat Pay', 'Bank Transfer', 'OTA Prepaid', 'Company Credit', 'Payment Link', 'Cheque', 'Other'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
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
     * Takes the security deposit onto the guest's folio as a Security Deposit payment.
     */
    public function recordSecurityDeposit(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'mode' => ['required', 'string', Rule::in(self::PAYMENT_MODES)],
            'amount' => ['required', 'numeric', 'min:0.01', 'max:10000000'],
            'reference' => ['nullable', 'string', 'max:255'],
        ]);

        $folioId = DB::transaction(function () use ($validated, $property, $reservation): int {
            // Serialises money postings for this property, as the folio endpoints do.
            Property::query()->whereKey($property->getKey())->lockForUpdate()->first();

            $record = $this->findStay($property, $reservation);

            if (in_array($record->status, ['Cancelled', 'Checked Out', 'No Show'], true)) {
                throw ValidationException::withMessages(['status' => 'This stay is closed, so no deposit can be taken.']);
            }

            $this->folios->openMissing($property);

            $folio = DB::table('folios')->where('reservation_id', $record->id)->first(['id', 'status']);

            if ($folio === null) {
                throw ValidationException::withMessages(['folio' => 'This stay has no folio to post the deposit to.']);
            }

            if (($folio->status ?? 'Open') !== 'Open') {
                throw ValidationException::withMessages(['folio' => 'This folio is closed.']);
            }

            DB::table('folio_payments')->insert([
                'folio_id' => $folio->id,
                'posting_date' => $this->businessDate->current($property)->toDateString(),
                'payment_kind' => 'Security Deposit',
                'mode' => $validated['mode'],
                'amount' => round((float) $validated['amount'], 2),
                'reference' => $validated['reference'] ?? null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->folios->recalculate((int) $folio->id);

            return (int) $folio->id;
        });

        $this->audit->record('security_deposit.collected', null, [
            'folio_id' => $folioId,
            'amount' => round((float) $validated['amount'], 2),
            'mode' => $validated['mode'],
        ], $property);

        return response()->json(['data' => ['folio_id' => $folioId]], Response::HTTP_CREATED);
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
