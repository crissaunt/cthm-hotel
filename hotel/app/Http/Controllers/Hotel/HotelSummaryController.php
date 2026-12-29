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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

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

        // One query for the rooms and one for the other counts: each query is a trip to the database.
        $rooms = Room::query()->toBase()
            ->where('property_id', $property->getKey())
            ->groupBy('housekeeping_status', 'occupancy_status')
            ->get(['housekeeping_status', 'occupancy_status', DB::raw('count(*) as total')]);

        $counts = DB::query()
            ->selectSub(RoomType::query()->where('property_id', $property->getKey())->selectRaw('count(*)'), 'room_types')
            ->selectSub($property->users()->selectRaw('count(*)'), 'staff')
            ->first();

        $recent = $user->hasPermission('audit.view')
            ? AuditLogResource::collection(
                AuditLog::query()->where('property_id', $property->getKey())->latest('id')->limit(8)->get()
            )
            : null;

        return response()->json(['data' => [
            'property' => new PropertyResource($property),
            'business_date' => $this->businessDate->current($property)->toDateString(),
            'counts' => [
                'rooms' => (int) $rooms->sum('total'),
                'room_types' => (int) $counts->room_types,
                'staff' => (int) $counts->staff,
            ],
            'housekeeping' => $this->totals($rooms, 'housekeeping_status'),
            'occupancy' => $this->totals($rooms, 'occupancy_status'),
            'recent_activity' => $recent,
        ]]);
    }

    /**
     * How many rooms are in each state of one status column.
     *
     * @param  Collection<int, object>  $rooms
     * @return Collection<string, int>
     */
    private function totals(Collection $rooms, string $column): Collection
    {
        return $rooms->groupBy(fn (object $row): string => (string) $row->{$column})
            ->map(fn (Collection $rows): int => (int) $rows->sum('total'));
    }
}
