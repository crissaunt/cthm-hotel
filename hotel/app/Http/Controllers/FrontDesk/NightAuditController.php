<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\NightAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
