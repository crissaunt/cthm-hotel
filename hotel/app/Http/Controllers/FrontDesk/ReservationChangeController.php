<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Reservations\Amendments;
use App\Support\Reservations\Cancellations;
use App\Support\Reservations\NoShows;
use App\Support\Reservations\RestrictionOverride;
use App\Support\Reservations\Unconfirmed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

/**
 * Changing a booking's stay (dates, room type, guests, rate plan), confirming it, and the no-show quote and guarantee.
 */
class ReservationChangeController extends Controller
{
    public const AMEND_REASONS = ['Guest request', 'Change of plans', 'Travel disruption', 'Booking error', 'Upgrade', 'Hotel request', 'Other'];

    public function __construct(
        private readonly Amendments $amendments,
        private readonly NoShows $noShows,
        private readonly Unconfirmed $unconfirmed,
    ) {}

    /**
     * What the change would cost, whether a room is free, and the revision and token to confirm it with.
     */
    public function amendmentQuote(Request $request, Property $property, int $reservation): JsonResponse
    {
        return response()->json(['data' => [
            ...$this->amendments->quote($property, $reservation, $this->changes($request)),
            'reasons' => self::AMEND_REASONS,
            'channels' => Cancellations::CHANNELS,
        ]]);
    }

    public function amend(Request $request, Property $property, int $reservation): JsonResponse
    {
        $changes = $this->changes($request);
        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'expected_total' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'quote_token' => ['required', 'string', 'max:128'],
            'reason' => ['required', 'string', Rule::in(self::AMEND_REASONS)],
            'note' => ['nullable', 'string', 'max:2000', Rule::requiredIf(fn (): bool => $request->input('reason') === 'Other')],
            'requested_by' => ['required', 'string', 'max:255'],
            'channel' => ['required', 'string', Rule::in(Cancellations::CHANNELS)],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
            'restriction_override_reason' => RestrictionOverride::RULES,
        ], ['note.required' => 'Say why the booking is changed.']);

        $outcome = $this->amendments->amend($property, $reservation, $changes, [
            ...$validated,
            'key' => $request->header('Idempotency-Key') ?? ($validated['idempotency_key'] ?? null),
        ], $request->user());

        return response()->json(['data' => $outcome['result']], Response::HTTP_OK);
    }

    /**
     * Confirms a booking that is Requested, Held or Pending Payment.
     */
    public function confirm(Request $request, Property $property, int $reservation): JsonResponse
    {
        $this->unconfirmed->confirm($property, $reservation, $request->user());

        return response()->json(['data' => ['id' => $reservation, 'status' => 'Confirmed']]);
    }

    /**
     * Whether a no-show now would be charged, why, and the token to confirm the charge with.
     */
    public function noShowQuote(Property $property, int $reservation): JsonResponse
    {
        return response()->json(['data' => $this->noShows->quote($property, $reservation)]);
    }

    /**
     * Records written proof of a guarantee (a pre-authorisation, a company letter, a voucher), never card details.
     */
    public function guarantee(Request $request, Property $property, int $reservation): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(NoShows::GUARANTEE_TYPES)],
            'reference' => ['required', 'string', 'min:3', 'max:120'],
        ]);

        $this->noShows->guarantee($property, $reservation, $validated['type'], trim($validated['reference']), $request->user());

        return response()->json(['data' => ['id' => $reservation, 'guarantee_type' => $validated['type'], 'guarantee_reference' => trim($validated['reference'])]]);
    }

    /**
     * @return array<string, mixed>
     */
    private function changes(Request $request): array
    {
        $validated = $request->validate([
            'check_in_date' => ['sometimes', 'date_format:Y-m-d'],
            'check_out_date' => ['sometimes', 'date_format:Y-m-d'],
            'room_type_id' => ['sometimes', 'integer'],
            'adults' => ['sometimes', 'integer', 'min:1', 'max:20'],
            'children' => ['sometimes', 'integer', 'min:0', 'max:20'],
            'rate_plan_id' => ['sometimes', 'nullable', 'integer'],
        ]);

        return $validated;
    }
}
