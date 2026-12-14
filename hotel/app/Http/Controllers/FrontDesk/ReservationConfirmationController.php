<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use App\Support\BookingFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Records that the booking details were given to the guest. Each record is appended, never edited, so earlier
 * confirmations stay on record. A record stores the signature of the details it covered, so a later change to those
 * details needs a new confirmation.
 */
class ReservationConfirmationController extends Controller
{
    /** Stays that have ended without a guest, so no confirmation is recorded for them. */
    private const CLOSED_STATUSES = ['Cancelled', 'No Show'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Records one confirmation of a booking to the guest, by the method staff used.
     */
    public function store(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', 'string', Rule::in(BookingFile::CONFIRMATION_METHODS)],
            'issued' => ['required', 'accepted'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $record = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('id', $reservation)
            ->first(['id', 'status']);

        abort_if($record === null, Response::HTTP_NOT_FOUND);
        abort_if(in_array($record->status, self::CLOSED_STATUSES, true), Response::HTTP_UNPROCESSABLE_ENTITY, 'A cancelled or no-show booking cannot be confirmed.');

        $details = BookingFile::rows($property, [(int) $record->id])->first();

        $previous = DB::table('reservation_confirmations')
            ->where('reservation_id', $record->id)
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->value('signature');

        $now = now();

        DB::table('reservation_confirmations')->insert([
            'reservation_id' => $record->id,
            'method' => $validated['method'],
            'signature' => BookingFile::signature($details),
            'confirmed_by_id' => $request->user()?->getKey(),
            'confirmed_at' => $now,
            'note' => $validated['note'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record('reservation.confirmation_recorded', null, [
            'reservation_id' => (int) $record->id,
            'method' => $validated['method'],
            'reconfirmation' => $previous !== null,
        ], $property);

        return response()->json(['data' => [
            'method' => $validated['method'],
            'confirmed_at' => $now->toDateTimeString(),
            'booking_file' => BookingFile::forReservations($property, [(int) $record->id])[(int) $record->id] ?? null,
        ]], Response::HTTP_CREATED);
    }
}
