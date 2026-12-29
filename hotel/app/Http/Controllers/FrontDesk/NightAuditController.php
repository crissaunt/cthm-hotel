<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\NightAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Night audit: the pre-close checks and past audits (read only), the manager's notes, and the close, which posts room nights and rolls the business date.
 */
class NightAuditController extends Controller
{
    private const NOTES_RULES = ['nullable', 'string', 'max:5000'];

    public function __construct(private readonly NightAudit $nightAudit) {}

    /**
     * The checks every department must clear before the day closes. Nothing is changed.
     */
    public function checks(Property $property): JsonResponse
    {
        return response()->json(['data' => $this->nightAudit->checks($property)]);
    }

    /**
     * The days already closed, newest first, for ?from and ?to (business dates, inclusive). Without them, the last
     * 30 days up to the open business date. A year at most, so the list stays readable.
     */
    public function history(Request $request, Property $property, BusinessDate $businessDate): JsonResponse
    {
        $validated = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $to = isset($validated['to']) ? CarbonImmutable::parse($validated['to']) : CarbonImmutable::parse($businessDate->current($property)->toDateString());
        $from = isset($validated['from']) ? CarbonImmutable::parse($validated['from']) : $to->subDays(30);

        if ($from->greaterThan($to)) {
            throw ValidationException::withMessages(['from' => 'The From date must be on or before the To date.']);
        }

        if ($from->lessThan($to->subYear())) {
            throw ValidationException::withMessages(['from' => 'Choose dates that are no more than one year apart.']);
        }

        return response()->json(['data' => [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'audits' => $this->nightAudit->history($property, $from->toDateString(), $to->toDateString()),
        ]]);
    }

    /**
     * Everything printed for one closed day. 404 for a day that is not closed.
     */
    public function pack(Property $property, string $date): JsonResponse
    {
        // PostgreSQL refuses a date that is not real, such as 2026-13-45.
        [$year, $month, $day] = array_map(intval(...), explode('-', $date));
        abort_unless(checkdate($month, $day, $year), Response::HTTP_NOT_FOUND, 'This date is not real.');

        return response()->json(['data' => $this->nightAudit->pack($property, $date)]);
    }

    /**
     * Closes the open business date. $request must name the date the screen showed, so a stale screen cannot close a later day.
     */
    public function close(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'notes' => self::NOTES_RULES,
        ]);

        // Notes typed but not saved come with the close. Without the field, the saved ones are kept.
        $notes = $request->has('notes') ? (string) ($validated['notes'] ?? '') : null;

        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->nightAudit->close($property, $user, $validated['business_date'], $notes)]);
    }

    /**
     * Saves the notes for the manager on the open business date, which the request names as the close does.
     */
    public function saveNotes(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
            'notes' => ['present', ...self::NOTES_RULES],
        ]);

        /** @var User $user */
        $user = $request->user();
        $notes = $this->nightAudit->saveNotes($property, $user, $validated['business_date'], (string) ($validated['notes'] ?? ''));

        return response()->json(['data' => ['notes' => $notes]]);
    }
}
