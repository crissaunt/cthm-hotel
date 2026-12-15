<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\DayReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Arrivals and departures for one date. Read only.
 */
class ArrivalsDeparturesReportController extends Controller
{
    /**
     * The lists for ?date=YYYY-MM-DD, or the business date when no date is given.
     */
    public function show(Request $request, Property $property, BusinessDate $businessDate): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $date = $validated['date'] ?? $businessDate->current($property)->toDateString();

        return response()->json(['data' => [
            'date' => $date,
            'arrivals' => DayReports::arrivals($property, $date)->values(),
            'departures' => DayReports::departures($property, $date)->values(),
        ]]);
    }
}
