<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BusinessDate;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\Payers;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who pays for a stay. It can change until the guest checks out.
 */
class ReservationPayerController extends Controller
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
        private readonly Ledger $ledger,
        private readonly Payers $payers,
    ) {}

    public function update(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in([Payers::GUEST, ...array_keys(Payers::ACCOUNTS)])],
            'account_id' => ['nullable', 'integer', 'required_unless:kind,'.Payers::GUEST],
            'reference' => ['nullable', 'string', 'max:255'],
        ], ['account_id.required_unless' => 'Choose which company or travel agent pays.']);

        $summary = DB::transaction(function () use ($property, $reservation, $validated): array {
            // Shared lock: check-out takes the exclusive one, so the payer cannot change while the bill is being split.
            $this->businessDate->lockForPosting($property);

            $record = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->where('id', $reservation)
                ->lockForUpdate()
                ->first(['id', 'code', 'status', 'amount_after_tax', 'company_id', 'travel_agent_id']);

            abort_if($record === null, Response::HTTP_NOT_FOUND);

            if (! in_array($record->status, ['Confirmed', 'Checked In'], true)) {
                throw ValidationException::withMessages(['status' => 'Who pays can only change before check-out, on a confirmed or checked-in stay.']);
            }

            $this->folios->openMissing($property, [(int) $record->id]);
            $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $record->id)->value('id'));
            $change = $this->payers->set(
                $folio,
                $validated['kind'],
                isset($validated['account_id']) ? (int) $validated['account_id'] : null,
                $validated['reference'] ?? null,
            );

            $this->audit->record('reservation.payer_changed', null, ['code' => $record->code, ...$change, 'reference' => $validated['reference'] ?? null], $property);

            return $this->payers->summary($record);
        });

        return response()->json(['data' => $summary]);
    }
}
