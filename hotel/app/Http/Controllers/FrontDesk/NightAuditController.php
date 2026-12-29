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

/**
 * Night audit: the pre-close checks (read only) and the close, which posts room nights and rolls the business date.
 */
class NightAuditController extends Controller
{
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
     * Closes the open business date. $request must name the date the screen showed, so a stale screen cannot close a later day.
     */
    public function close(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'business_date' => ['required', 'date_format:Y-m-d'],
        ]);

        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->nightAudit->close($property, $user, $validated['business_date'])]);
    }
}
