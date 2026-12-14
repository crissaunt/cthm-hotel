<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Models\User;
use App\Support\NightAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Night audit: posts the room night of every guest in house, then rolls the business date forward.
 */
class NightAuditController extends Controller
{
    public function __construct(private readonly NightAudit $nightAudit) {}

    /**
     * Closes the open business date. Refused while a guest due to leave is still checked in.
     */
    public function close(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json(['data' => $this->nightAudit->close($property, $user)]);
    }
}
