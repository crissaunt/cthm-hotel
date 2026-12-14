<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Pricing\RateEngine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The price a booking would get for these dates and guests. Read only: the booking itself is priced again when saved.
 */
class RateQuoteController extends Controller
{
    public function __construct(private readonly RateEngine $rates) {}

    public function show(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'room_type_id' => ['required', 'integer'],
            'check_in_date' => ['required', 'date_format:Y-m-d'],
            'check_out_date' => ['required', 'date_format:Y-m-d', 'after:check_in_date'],
            'adults' => ['required', 'integer', 'min:1', 'max:20'],
            'children' => ['nullable', 'integer', 'min:0', 'max:10'],
            'rate_plan_id' => ['nullable', 'integer'],
        ]);

        $quote = $this->rates->quote(
            $property,
            (int) $validated['room_type_id'],
            $validated['check_in_date'],
            $validated['check_out_date'],
            (int) $validated['adults'],
            (int) ($validated['children'] ?? 0),
            isset($validated['rate_plan_id']) ? (int) $validated['rate_plan_id'] : null,
        );

        return response()->json(['data' => $quote]);
    }
}
