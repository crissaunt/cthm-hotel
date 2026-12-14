<?php

namespace App\Http\Controllers\BusinessDate;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\BusinessDate;
use App\Support\NightAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BusinessDateController extends Controller
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly NightAudit $nightAudit,
    ) {}

    public function show(Property $property): JsonResponse
    {
        return response()->json(['data' => [
            'property_id' => $property->id,
            'business_date' => $this->businessDate->current($property)->toDateString(),
        ]]);
    }

    /**
     * Moves to the next business date by running the night audit, so room nights are posted and
     * guests due out are checked out first. There is no way to change the date without the audit.
     */
    public function advance(Request $request, Property $property): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $result = $this->nightAudit->close($property, $actor);

        return response()->json(['data' => [
            'property_id' => $property->id,
            'business_date' => $result['next_business_date'],
            'audit' => $result,
        ]]);
    }
}
