<?php

namespace App\Http\Controllers\Hotel;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Http\Resources\PropertyResource;
use App\Models\AuditLog;
use App\Models\Property;
use App\Models\Room;
use App\Models\RoomType;
use App\Models\User;
use App\Support\BusinessDate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The hotel portal's dashboard: one property at a glance.
 */
class HotelSummaryController extends Controller
{
    public function __construct(private readonly BusinessDate $businessDate) {}

    public function __invoke(Request $request, Property $property): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $rooms = Room::query()->where('property_id', $property->getKey());

        $recent = $user->hasPermission('audit.view')
            ? AuditLogResource::collection(
                AuditLog::query()->where('property_id', $property->getKey())->latest('id')->limit(8)->get()
            )
            : null;

        return response()->json(['data' => [
            'property' => new PropertyResource($property),
            'business_date' => $this->businessDate->current($property)->toDateString(),
            'counts' => [
                'rooms' => (clone $rooms)->count(),
                'room_types' => RoomType::query()->where('property_id', $property->getKey())->count(),
                'staff' => $property->users()->count(),
            ],
            'housekeeping' => (clone $rooms)->selectRaw('housekeeping_status as status, count(*) as total')
                ->groupBy('housekeeping_status')->pluck('total', 'status'),
            'occupancy' => (clone $rooms)->selectRaw('occupancy_status as status, count(*) as total')
                ->groupBy('occupancy_status')->pluck('total', 'status'),
            'recent_activity' => $recent,
        ]]);
    }
}
