<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Reservations\Cancellations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Cancelling a booking before arrival, and the booking's change history.
 */
class ReservationCancellationController extends Controller
{
    public function __construct(private readonly Cancellations $cancellations) {}

    /**
     * What cancelling now would charge, under which policy, and what it leaves on the folio.
     */
    public function quote(Property $property, int $reservation): JsonResponse
    {
        return response()->json(['data' => $this->cancellations->quote($property, $reservation)]);
    }

    public function cancel(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'quote_token' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', Rule::in(Cancellations::REASONS)],
            'note' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn (): bool => $request->input('reason') === 'Other')],
            'requested_by' => ['required', 'string', 'max:255'],
            'channel' => ['required', 'string', Rule::in(Cancellations::CHANNELS)],
            'override_fee' => ['nullable', 'numeric', 'min:0', 'max:10000000', 'decimal:0,2'],
            'override_reason' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ], ['note.required' => 'Say why the booking is cancelled.']);

        $outcome = $this->cancellations->cancel($property, $reservation, [
            ...$validated,
            'key' => $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null),
        ], $request->user());

        return response()->json(['data' => $outcome['result']], $outcome['created'] ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Every recorded change to the booking, oldest first.
     */
    public function history(Property $property, int $reservation): JsonResponse
    {
        abort_unless(DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservation)->exists(), Response::HTTP_NOT_FOUND);

        $rows = DB::table('reservation_changes')
            ->leftJoin('users', 'users.id', '=', 'reservation_changes.user_id')
            ->where('reservation_changes.property_id', $property->getKey())
            ->where('reservation_changes.reservation_id', $reservation)
            ->orderBy('reservation_changes.id')
            ->get(['reservation_changes.*', 'users.name as user_name']);

        $roomTypes = DB::table('room_types')->where('property_id', $property->getKey())->pluck('room_type_name', 'id');
        $snapshot = function (?string $json) use ($roomTypes): ?array {
            $values = $json === null ? null : json_decode($json, true);

            return isset($values['room_type_id']) ? $values + ['room_type' => $roomTypes->get($values['room_type_id'])] : $values;
        };

        return response()->json(['data' => $rows->map(fn (object $row): array => [
            'id' => (int) $row->id,
            'action' => (string) $row->action,
            'at' => (string) $row->created_at,
            'by' => $row->user_name,
            'requested_by' => $row->requested_by,
            'channel' => $row->channel,
            'reason' => $row->reason,
            'note' => $row->note,
            'before' => $snapshot($row->before),
            'after' => $snapshot($row->after),
            'related' => $row->related === null ? null : json_decode($row->related, true),
        ])->values()->all()]);
    }
}
