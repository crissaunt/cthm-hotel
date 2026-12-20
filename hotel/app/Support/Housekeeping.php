<?php

namespace App\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Housekeeping rules shared by the housekeeping portal and the front desk.
 * Names and defaults follow Kamra's Housekeeping module.
 */
final class Housekeeping
{
    public const TASK_TYPES = ['Checkout Clean', 'Stayover Clean', 'Deep Clean', 'Inspection', 'Maintenance'];

    /** Task types whose completion leaves the room Clean. */
    public const CLEANING_TYPES = ['Checkout Clean', 'Stayover Clean', 'Deep Clean'];

    public const PRIORITIES = ['Low', 'Medium', 'High', 'Urgent'];

    /** Open task statuses: the task still needs someone. */
    public const OPEN_STATUSES = ['Pending', 'In Progress'];

    /** Room statuses anyone with housekeeping.update may set. */
    public const ATTENDANT_STATUSES = ['Clean', 'Dirty'];

    /** Room statuses that need housekeeping.supervise: passing a room, or taking it out of service. */
    public const SUPERVISOR_STATUSES = ['Inspected', 'Out of Order'];

    /** Minutes from creation until a task of each priority is overdue (Kamra's default task deadlines). */
    public const DEADLINE_MINUTES = ['Urgent' => 20, 'High' => 45, 'Medium' => 90, 'Low' => 180];

    /**
     * A stored date-time as ISO 8601 with its offset, so the browser shows it in the viewer's local time.
     */
    public static function iso(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value)->toIso8601String();
    }

    public static function dueBy(string $priority, ?CarbonInterface $from = null): CarbonInterface
    {
        return ($from ?? now())->copy()->addMinutes(self::DEADLINE_MINUTES[$priority] ?? self::DEADLINE_MINUTES['Medium']);
    }

    /**
     * Creates a task and gives it its HK-##### number and deadline.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createTask(int $propertyId, int $roomId, string $type, string $priority = 'Medium', array $attributes = []): int
    {
        $assignee = $attributes['assigned_to_user_id'] ?? null;

        $id = DB::table('housekeeping_tasks')->insertGetId(array_merge([
            'code' => 'HK-TMP-'.str()->uuid(),
            'property_id' => $propertyId,
            'room_id' => $roomId,
            'task_type' => $type,
            'priority' => $priority,
            'status' => 'Pending',
            'assignment_status' => $assignee ? 'Assigned' : 'Unassigned',
            'due_by' => self::dueBy($priority),
            'created_at' => now(),
            'updated_at' => now(),
        ], $attributes));

        DB::table('housekeeping_tasks')->where('id', $id)->update([
            'code' => 'HK-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT),
        ]);

        return $id;
    }

    /**
     * After check-out: the room's Checkout Clean, unless the room is out of service or already has one open.
     */
    public static function queueCheckoutClean(int $propertyId, int $roomId, ?int $reservationId = null): ?int
    {
        $room = DB::table('rooms')->where('id', $roomId)->first(['housekeeping_status']);

        if ($room === null || $room->housekeeping_status === 'Out of Order') {
            return null;
        }

        $open = DB::table('housekeeping_tasks')
            ->where('room_id', $roomId)
            ->where('task_type', 'Checkout Clean')
            ->whereIn('status', self::OPEN_STATUSES)
            ->exists();

        if ($open) {
            return null;
        }

        // A guest in the early arrival queue for this room makes its clean urgent.
        $priority = ArrivalQueue::guestQueuedFor($roomId) ? 'Urgent' : 'High';

        return self::createTask($propertyId, $roomId, 'Checkout Clean', $priority, ['reservation_id' => $reservationId]);
    }
}
