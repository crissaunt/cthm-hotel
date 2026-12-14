<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\RoomCountReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Room count and sales for one business date. Read only.
 */
class RoomCountReportController extends Controller
{
    /**
     * The report for ?date=YYYY-MM-DD, or the open business date when no date is given. A future date is refused.
     */
    public function show(Request $request, Property $property, RoomCountReport $report): JsonResponse
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        $openDate = RoomCountReport::openDate($property);
        $date = $validated['date'] ?? $openDate;

        if ($date > $openDate) {
            throw ValidationException::withMessages([
                'date' => "The report date cannot be after the business date ({$openDate}).",
            ]);
        }

        return response()->json(['data' => $report->build($property, $date)]);
    }
}
