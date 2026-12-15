<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\DayReports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Guests in the hotel on the night of one date. Read only.
 */
class InHouseReportController extends Controller
{
    /**
     * The list for ?date=YYYY-MM-DD, or the business date when no date is given.
     */
    public function show(Request $request, Property $property, BusinessDate $businessDate): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $today = $businessDate->current($property)->toDateString();
        $date = $validated['date'] ?? $today;

        return response()->json(['data' => [
            'date' => $date,
            'guests' => DayReports::inHouse($property, $date, $today)->values(),
        ]]);
    }
}
