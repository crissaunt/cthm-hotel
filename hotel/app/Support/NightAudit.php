<?php

namespace App\Support;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Folio\Folios;
use App\Support\Folio\Ledger;
use App\Support\Folio\TaxResolver;
use App\Support\Folio\UnchargedStay;
use App\Support\Reservations\Unconfirmed;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

/**
 * Night audit: checks every department's records for the business date, posts the room night of every guest
 * in house, then rolls the business date forward. This is the only way to close a business day.
 *
 * The checks() list is the single source of truth: the screen shows it and close() runs it again under the lock.
 */
final class NightAudit
{
    /** Most items listed under one check. The count always shows the full number. */
    private const ITEM_LIMIT = 20;

    /**
     * The recommended audit time, 02:00 in the property's timezone, on the calendar day after the business date.
     * Advisory only: closing earlier is allowed, and the screen warns about it.
     */
    private const RECOMMENDED_AUDIT_HOUR = 2;

    /**
     * A business date still open this many hours after its recommended audit time is overdue.
     */
    private const OVERDUE_AFTER_HOURS = 24;

    /** A run row that only holds the notes of the open day. The close replaces it with the finished run. */
    private const DRAFT = 'Draft';

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
        private readonly Ledger $ledger,
    ) {}

    /**
     * The tax percent of a night spread evenly from the stay total (stays booked before night rates were stored).
     */
    private static function rateOf(float $amount, float $tax): string
    {
        $net = Money::cents($amount);

        return $net === 0 ? '0' : TaxResolver::rateText(Money::divRound(Money::cents($tax) * 1_000_000, $net));
    }

    /**
     * The pre-close checks for the open business date. Read only: nothing is opened, posted or recorded.
     *
     * @return array{business_date: string, next_business_date: string, can_close: bool, summary: array{blocking_categories: int, blocking_records: int, warnings: int}, timing: array{timezone: string, current_time: string, recommended_at: string, overdue_at: string, is_early: bool, is_overdue: bool, warnings: list<string>}, notes: string, checks: list<array<string, mixed>>}
     */
    public function checks(Property $property): array
    {
        return $this->report($property, $this->businessDate->current($property)->toDateString());
    }

    /**
     * The closed days between two business dates, newest first. No-shows are counted from the bookings due that day,
     * as the no-show report does, because the run itself does not record them.
     *
     * @return list<array{business_date: string, status: string, trigger: string, room_nights: int, amount_posted: float, no_shows: int, exceptions: int, closed_by: string|null, closed_at: string}>
     */
    public function history(Property $property, string $from, string $to): array
    {
        $noShows = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('status', 'No Show')
            ->whereBetween('check_in_date', [$from, $to])
            ->groupBy('check_in_date')
            ->selectRaw('check_in_date, COUNT(*) as total')
            ->get()
            ->mapWithKeys(fn (object $day): array => [substr((string) $day->check_in_date, 0, 10) => (int) $day->total]);

        return DB::table('night_audit_runs')
            ->leftJoin('users', 'users.id', '=', 'night_audit_runs.run_by_id')
            ->where('night_audit_runs.property_id', $property->getKey())
            ->whereIn('night_audit_runs.status', ['Completed', 'Completed with Warnings'])
            ->whereBetween('night_audit_runs.business_date', [$from, $to])
            ->orderByDesc('night_audit_runs.business_date')
            ->get(['night_audit_runs.*', 'users.name as closed_by'])
            ->map(function (object $run) use ($noShows, $property): array {
                $date = substr((string) $run->business_date, 0, 10);

                return [
                    'business_date' => $date,
                    'status' => (string) $run->status,
                    'trigger' => (string) $run->run_trigger,
                    'room_nights' => (int) $run->room_charges_posted,
                    'amount_posted' => round((float) $run->amount_posted, 2),
                    'no_shows' => $noShows[$date] ?? 0,
                    'exceptions' => (int) $run->exceptions,
                    'closed_by' => $run->closed_by,
                    // Stored in UTC, shown by the hotel's clock.
                    'closed_at' => CarbonImmutable::parse((string) $run->created_at, 'UTC')->setTimezone($property->timezone ?: 'UTC')->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Everything printed for one closed day: the audit's figures, the notes, the journal, what was taken by type,
     * and the guest lists. Read from the records, so a booking changed later shows as it is now.
     *
     * @return array<string, mixed>
     */
    public function pack(Property $property, string $date): array
    {
        $audit = $this->history($property, $date, $date)[0] ?? null;
        abort_if($audit === null, Response::HTTP_NOT_FOUND, 'This day has not been closed, so it has no audit pack.');

        $notes = DB::table('night_audit_runs')->where('property_id', $property->getKey())->where('business_date', $date)->value('auditor_notes');
        $journal = $this->journal($property, $date);

        $payments = DB::table('folio_payments')
            ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_payments.posting_date', $date)
            ->groupBy('folio_payments.payment_kind', 'folio_payments.mode')
            ->orderBy('folio_payments.payment_kind')
            ->orderBy('folio_payments.mode')
            ->selectRaw('folio_payments.payment_kind, folio_payments.mode, COUNT(*) as entries, SUM(folio_payments.amount) as amount')
            ->get()
            ->map(fn (object $row): array => [
                'kind' => (string) $row->payment_kind,
                'mode' => (string) $row->mode,
                'count' => (int) $row->entries,
                'amount' => round((float) $row->amount, 2),
            ])
            ->all();

        return [
            'audit' => $audit,
            'notes' => (string) $notes,
            'journal' => $journal,
            'payments' => $payments,
            'arrivals' => DayReports::arrivals($property, $date)->values()->all(),
            'departures' => DayReports::departures($property, $date)->values()->all(),
            'in_house' => DayReports::inHouse($property, $date, $date)->values()->all(),
            'no_shows' => DayReports::noShows($property, $date)->values()->all(),
            'cancellations' => DayReports::cancellations($property, $date)->values()->all(),
        ];
    }

    /**
     * Saves the notes for the manager on the open day. $expectedDate is the date the caller saw, as in close().
     */
    public function saveNotes(Property $property, User $user, string $expectedDate, string $notes): string
    {
        return DB::transaction(function () use ($property, $user, $expectedDate, $notes): string {
            $date = $this->businessDate->lockForClose($property)->toDateString();
            abort_unless($date === $expectedDate, Response::HTTP_CONFLICT, 'The business date has changed. Reload the night audit.');

            $before = $this->draftNotes($property, $date);
            $saved = $this->draftQuery($property, $date)->update(['auditor_notes' => $notes, 'run_by_id' => $user->getKey(), 'updated_at' => now()]);

            if ($saved === 0) {
                DB::table('night_audit_runs')->insert([
                    'property_id' => $property->getKey(),
                    'business_date' => $date,
                    'status' => self::DRAFT,
                    'auditor_notes' => $notes,
                    'run_by_id' => $user->getKey(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->audit->record('night_audit.notes_saved', null, ['business_date' => $date, 'from' => $before, 'to' => $notes], $property, $user);

            return $notes;
        });
    }

    private function draftQuery(Property $property, string $date): Builder
    {
        return DB::table('night_audit_runs')
            ->where('property_id', $property->getKey())
            ->where('business_date', $date)
            ->where('status', self::DRAFT);
    }

    private function draftNotes(Property $property, string $date): string
    {
        return (string) $this->draftQuery($property, $date)->value('auditor_notes');
    }

    /**
     * Closes the business day. $expectedDate is the date the caller saw; if the day has moved, nothing changes.
     * $notes are the notes for the manager; null keeps the ones already saved.
     *
     * @return array{closed_date: string, next_business_date: string, room_nights: int, room_nights_total: float, exceptions: int, journal: list<array<string, mixed>>, totals: array{debit: float, credit: float}}
     */
    public function close(Property $property, User $user, string $expectedDate, ?string $notes = null): array
    {
        $startedAt = now();

        try {
            return DB::transaction(fn (): array => $this->closeLocked($property, $user, $expectedDate, $startedAt, $notes));
        } catch (HttpException $exception) {
            // A stale date changes nothing and is not an audit attempt.
            throw $exception;
        } catch (ValidationException $exception) {
            $this->recordAttempt($property, $user, $expectedDate, $startedAt, 'Held', $this->messagesOf($exception));

            throw $exception;
        } catch (Throwable $exception) {
            $this->recordAttempt($property, $user, $expectedDate, $startedAt, 'Failed', $exception->getMessage());

            throw $exception;
        }
    }

    /**
     * @return array{closed_date: string, next_business_date: string, room_nights: int, room_nights_total: float, exceptions: int, journal: list<array<string, mixed>>, totals: array{debit: float, credit: float}}
     */
    private function closeLocked(Property $property, User $user, string $expectedDate, \DateTimeInterface $startedAt, ?string $notes): array
    {
        $date = $this->businessDate->lockForClose($property)->toDateString();

        abort_unless($date === $expectedDate, Response::HTTP_CONFLICT, 'The business date has changed. Reload the night audit.');

        $checks = $this->evaluate($property, $date);
        $this->throwIfBlocked($checks);

        $activeStayIds = $this->activeStaysQuery($property, $date)->pluck('reservations.id')->map(fn (mixed $id): int => (int) $id)->all();
        $foliosOpened = $this->countOf($checks, 'folios_missing');
        $this->folios->openMissing($property, $activeStayIds);

        $this->verifyFolios($property, $date);

        $postedNights = 0;
        $postedTotal = 0.0;

        // Everything the nights need is read once, then all of them are posted together.
        $stays = $this->activeStays($property, $date);
        $stayIds = $stays->pluck('id')->map(fn (mixed $id): int => (int) $id)->all();
        $chargedAtDesk = UnchargedStay::chargedAtDesk($stayIds, $date);
        $keyOf = fn (object $stay): string => "room-night:{$stay->id}:{$date}";
        $used = DB::table('folio_charges')->whereIn('idempotency_key', $stays->map($keyOf))->pluck('idempotency_key')->flip()->all();
        $nightRates = DB::table('reservation_night_rates')
            ->whereIn('reservation_id', $stayIds)
            ->where('stay_date', $date)
            ->get(['reservation_id', 'rate', 'gst_rate'])
            ->keyBy('reservation_id');
        $nights = [];

        foreach ($stays as $stay) {
            // The desk charged this night at check-out and the guest then stayed: it is already on the bill.
            if (isset($chargedAtDesk[(int) $stay->id])) {
                continue;
            }

            $key = $keyOf($stay);

            if (isset($used[$key])) {
                // The night is already on the folio for this date, so the day cannot close on a second posting.
                throw ValidationException::withMessages([
                    'room_nights' => "The room night for {$stay->code} is already posted for {$date}. Check the folio before closing the day.",
                ]);
            }

            $used[$key] = true;
            $night = $nightRates->get($stay->id);
            $nightly = RoomNight::nightly($stay, $night);

            // The night's tax was fixed when the stay was booked, so it is posted as booked, not re-read from today's setup.
            $nights[] = [
                'folio_id' => (int) $stay->folio_id,
                'key' => $key,
                'net' => Money::cents($nightly['amount']),
                'tax' => Money::cents($nightly['tax']),
                'rate_micros' => Money::rateMicros($night->gst_rate ?? self::rateOf($nightly['amount'], $nightly['tax'])),
            ];

            $postedNights++;
            $postedTotal += $nightly['total'];
        }

        $this->ledger->postRoomNights($property, $date, $nights, $user->getKey());

        $postedTotal = round($postedTotal, 2);
        $exceptions = $this->countOf($checks, 'warnings');

        $next = $this->businessDate->advance($property, $user);
        $journal = $this->journal($property, $date);

        $notes ??= $this->draftNotes($property, $date);
        $this->draftQuery($property, $date)->delete();

        $runId = DB::table('night_audit_runs')->insertGetId([
            'property_id' => $property->getKey(),
            'business_date' => $date,
            'status' => $exceptions > 0 ? 'Completed with Warnings' : 'Completed',
            'room_charges_posted' => $postedNights,
            'amount_posted' => $postedTotal,
            'no_shows_flagged' => 0,
            'folios_opened' => $foliosOpened,
            'run_trigger' => 'Manual',
            'run_by_id' => $user->getKey(),
            'exceptions' => $exceptions,
            'auditor_notes' => $notes === '' ? null : $notes,
            'log' => "Closed {$date}: {$postedNights} room night(s), {$exceptions} warning(s).",
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('night_audit_logs')->insert([
            'property_id' => $property->getKey(),
            'business_date' => $date,
            'status' => 'Closed',
            'run_trigger' => 'Manual',
            'user_id' => $user->getKey(),
            'started_at' => $startedAt,
            'finished_at' => now(),
            'audit_id' => $runId,
            'message' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->audit->record('night_audit.closed', null, [
            'business_date' => $date,
            'next_business_date' => $next->toDateString(),
            'room_nights' => $postedNights,
            'room_nights_total' => $postedTotal,
            'exceptions' => $exceptions,
            'audit_id' => $runId,
        ], $property, $user);

        return [
            'closed_date' => $date,
            'next_business_date' => $next->toDateString(),
            'room_nights' => $postedNights,
            'room_nights_total' => $postedTotal,
            'exceptions' => $exceptions,
            'journal' => $journal['rows'],
            'totals' => $journal['totals'],
        ];
    }

    /**
     * @return array{business_date: string, next_business_date: string, can_close: bool, summary: array{blocking_categories: int, blocking_records: int, warnings: int}, timing: array{timezone: string, current_time: string, recommended_at: string, overdue_at: string, is_early: bool, is_overdue: bool, warnings: list<string>}, notes: string, checks: list<array<string, mixed>>}
     */
    private function report(Property $property, string $date): array
    {
        $checks = $this->evaluate($property, $date);

        $blocking = array_filter($checks, fn (array $check): bool => $check['severity'] === 'blocker');

        return [
            'business_date' => $date,
            'next_business_date' => CarbonImmutable::parse($date)->addDay()->toDateString(),
            'can_close' => $blocking === [],
            'summary' => [
                'blocking_categories' => count(array_filter($checks, fn (array $check): bool => $check['kind'] === 'blocker' && $check['count'] > 0)),
                'blocking_records' => array_sum(array_map(fn (array $check): int => $check['kind'] === 'blocker' ? $check['count'] : 0, $checks)),
                'warnings' => $this->countOf($checks, 'warnings'),
            ],
            'timing' => $this->timing($property, $date),
            'notes' => $this->draftNotes($property, $date),
            'checks' => $checks,
        ];
    }

    /**
     * Advisory timing against the recommended audit time. It never changes can_close.
     * Overdue means the business date is still open at or after its recommended time plus OVERDUE_AFTER_HOURS.
     *
     * @return array{timezone: string, current_time: string, recommended_at: string, overdue_at: string, is_early: bool, is_overdue: bool, warnings: list<string>}
     */
    private function timing(Property $property, string $date): array
    {
        $timezone = $property->timezone ?: 'UTC';
        $now = CarbonImmutable::now($timezone);
        $recommended = CarbonImmutable::parse($date, $timezone)->addDay()->setTime(self::RECOMMENDED_AUDIT_HOUR, 0);
        $overdueAt = $recommended->addHours(self::OVERDUE_AFTER_HOURS);

        $isEarly = $now->lessThan($recommended);
        $isOverdue = $now->greaterThanOrEqualTo($overdueAt);

        $warnings = [];

        if ($isEarly) {
            $warnings[] = "It is before the recommended audit time of {$recommended->format('Y-m-d g:i A')} ({$timezone}). You can still close the day, but the usual time is after it.";
        }

        if ($isOverdue) {
            $warnings[] = "This business date was due to be closed by {$overdueAt->format('Y-m-d g:i A')} ({$timezone}). Close it as soon as the checks allow.";
        }

        return [
            'timezone' => $timezone,
            'current_time' => $now->toIso8601String(),
            'recommended_at' => $recommended->toIso8601String(),
            'overdue_at' => $overdueAt->toIso8601String(),
            'is_early' => $isEarly,
            'is_overdue' => $isOverdue,
            'warnings' => $warnings,
        ];
    }

    /**
     * Every check for one business date, in the order the screen shows them.
     *
     * @return list<array<string, mixed>>
     */
    private function evaluate(Property $property, string $date): array
    {
        return [
            $this->departures($property, $date),
            $this->arrivals($property, $date),
            $this->unconfirmedArrivals($property, $date),
            $this->occupancy($property),
            $this->housekeepingTasks($property),
            $this->openChecks($property, $date),
            $this->roomChargesPosted($property, $date),
            $this->closedFolios($property, $date),
            $this->missingFolios($property, $date),
            $this->openCashbox($property),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  array{label: string, route?: string, action?: string}|null  $resolve
     * @return array<string, mixed>
     */
    private function check(string $key, string $department, string $label, string $kind, string $message, array $items, ?array $resolve): array
    {
        $count = count($items);

        return [
            'key' => $key,
            'department' => $department,
            'label' => $label,
            'kind' => $kind,
            'severity' => $count === 0 ? 'passed' : $kind,
            'count' => $count,
            'items' => array_slice($items, 0, self::ITEM_LIMIT),
            'resolve' => $resolve,
            'message' => $count === 0 ? null : "{$count} {$message}",
        ];
    }

    /**
     * An open cashbox is reported, not blocking: the night shift may still be using it.
     *
     * @return array<string, mixed>
     */
    private function openCashbox(Property $property): array
    {
        $session = Cashbox::current((int) $property->getKey());

        return $this->check(
            'cashier_tills',
            'Cashiering',
            'Cashbox counted and closed',
            'warning',
            'cashbox is still open. Count the cash and close it if the shift is over.',
            $session === null ? [] : [['issue' => 'Opened on '.substr((string) $session->business_date, 0, 10)]],
            ['label' => 'Open Cashbox', 'route' => '/front-desk/cashbox'],
        );
    }

    /** @return array<string, mixed> */
    private function departures(Property $property, string $date): array
    {
        $rows = $this->staysQuery($property)
            ->select(['reservations.id', 'reservations.code', 'reservations.guest_name', 'rooms.room_number'])
            ->where('reservations.status', 'Checked In')
            ->where('reservations.check_out_date', '<=', $date)
            ->orderBy('reservations.check_out_date')
            ->orderBy('reservations.id')
            ->get();

        return $this->check(
            'departures',
            'Front Desk',
            'Guests due out still in house',
            'blocker',
            'departing guest(s) are still checked in. Check them out before closing the day.',
            $this->stayItems($rows),
            ['label' => 'Check out in Guests in Hotel', 'route' => '/front-desk/in-house'],
        );
    }

    /** @return array<string, mixed> */
    private function arrivals(Property $property, string $date): array
    {
        $rows = $this->staysQuery($property)
            ->select(['reservations.id', 'reservations.code', 'reservations.guest_name', 'rooms.room_number'])
            ->where('reservations.status', 'Confirmed')
            ->where('reservations.check_in_date', '<=', $date)
            ->orderBy('reservations.check_in_date')
            ->orderBy('reservations.id')
            ->get();

        return $this->check(
            'arrivals',
            'Front Desk',
            'Arrivals due but not checked in',
            'blocker',
            'arrival(s) are due and not checked in. Check them in or mark them no-show before closing the day.',
            $this->stayItems($rows),
            ['label' => 'Check in or mark no-show', 'route' => '/front-desk/reservations'],
        );
    }

    /**
     * Bookings due to arrive that nobody confirmed. They are reported, not blocking: they still hold a room, so the
     * desk should confirm or cancel them.
     *
     * @return array<string, mixed>
     */
    private function unconfirmedArrivals(Property $property, string $date): array
    {
        $rows = $this->staysQuery($property)
            ->select(['reservations.id', 'reservations.code', 'reservations.guest_name', 'rooms.room_number'])
            ->whereIn('reservations.status', Unconfirmed::STATUSES)
            ->where('reservations.check_in_date', '<=', $date)
            ->orderBy('reservations.check_in_date')
            ->orderBy('reservations.id')
            ->get();

        return $this->check(
            'unconfirmed_arrivals',
            'Front Desk',
            'Arrivals due but not confirmed',
            'warning',
            'booking(s) due to arrive are not confirmed and still hold a room. Confirm or cancel them.',
            $this->stayItems($rows),
            ['label' => 'Confirm or cancel in Bookings', 'route' => '/front-desk/reservations'],
        );
    }

    /**
     * Rooms and stays must agree: an occupied room needs a guest in house, a guest in house needs an occupied
     * room, and no room may hold two guests at once.
     *
     * @return array<string, mixed>
     */
    private function occupancy(Property $property): array
    {
        $occupiedWithoutStay = DB::table('rooms')
            ->where('rooms.property_id', $property->getKey())
            ->where('rooms.occupancy_status', 'Occupied')
            ->whereNotExists(fn ($query) => $query->from('reservations')
                ->whereColumn('reservations.room_id', 'rooms.id')
                ->where('reservations.status', 'Checked In'))
            ->orderBy('rooms.room_number')
            ->get(['rooms.room_number'])
            ->map(fn (object $room): array => ['room' => (string) $room->room_number, 'issue' => 'Occupied with no guest checked in']);

        $stayInWrongRoom = $this->staysQuery($property)
            ->where('reservations.status', 'Checked In')
            ->where(fn ($query) => $query->whereNull('reservations.room_id')->orWhere('rooms.occupancy_status', '!=', 'Occupied'))
            ->get()
            ->map(fn (object $stay): array => [
                'ref' => (string) $stay->code,
                'guest' => (string) $stay->guest_name,
                'room' => (string) ($stay->room_number ?? ''),
                'issue' => $stay->room_number === null ? 'Checked in with no room' : 'Checked in, but the room is not marked occupied',
            ]);

        $doubleBooked = DB::table('reservations')
            ->join('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.status', 'Checked In')
            ->groupBy('rooms.room_number')
            ->havingRaw('COUNT(*) > 1')
            ->get(['rooms.room_number'])
            ->map(fn (object $room): array => ['room' => (string) $room->room_number, 'issue' => 'More than one guest checked in']);

        $items = $occupiedWithoutStay->concat($stayInWrongRoom)->concat($doubleBooked)->values()->all();

        return $this->check(
            'occupancy',
            'Housekeeping',
            'Room occupancy matches the guests in house',
            'blocker',
            'room(s) do not match the guests in house. Fix the room or the stay before closing the day.',
            $items,
            ['label' => 'Check Room Plan', 'route' => '/front-desk/tape-chart'],
        );
    }

    /**
     * Pending and in-progress housekeeping tasks. They are reported, not blocking.
     *
     * @return array<string, mixed>
     */
    private function housekeepingTasks(Property $property): array
    {
        $rows = DB::table('housekeeping_tasks')
            ->leftJoin('rooms', 'rooms.id', '=', 'housekeeping_tasks.room_id')
            ->where('housekeeping_tasks.property_id', $property->getKey())
            ->whereIn('housekeeping_tasks.status', ['Pending', 'In Progress'])
            ->orderBy('housekeeping_tasks.code')
            ->get(['housekeeping_tasks.code', 'housekeeping_tasks.status', 'housekeeping_tasks.task_type', 'rooms.room_number']);

        $items = $rows->map(fn (object $task): array => [
            'ref' => (string) $task->code,
            'room' => (string) ($task->room_number ?? ''),
            'issue' => "{$task->task_type} · {$task->status}",
        ])->values()->all();

        return $this->check(
            'housekeeping_tasks',
            'Housekeeping',
            'Housekeeping tasks still open',
            'warning',
            'housekeeping task(s) are still open. They do not stop the close.',
            $items,
            ['label' => 'Open Housekeeping tasks', 'route' => '/housekeeping/tasks'],
        );
    }

    /**
     * Food and beverage checks still open on or before the business date.
     *
     * @return array<string, mixed>
     */
    private function openChecks(Property $property, string $date): array
    {
        $rows = DB::table('fb_checks')
            ->where('property_id', $property->getKey())
            ->where('status', 'Open')
            ->where('business_date', '<=', $date)
            ->orderBy('business_date')
            ->orderBy('id')
            ->get(['code', 'business_date', 'room_number', 'table_label', 'total']);

        $items = $rows->map(fn (object $check): array => [
            'ref' => (string) $check->code,
            'room' => (string) ($check->room_number ?? $check->table_label ?? ''),
            'issue' => 'Open since '.substr((string) $check->business_date, 0, 10).' · '.number_format((float) $check->total, 2),
        ])->values()->all();

        return $this->check(
            'fb_checks',
            'Food & Beverage',
            'Open food and beverage checks',
            'blocker',
            'open check(s) are not settled. Settle them before closing the day.',
            $items,
            ['label' => 'Open Restaurant POS', 'route' => '/food-and-beverage/restaurant-pos'],
        );
    }

    /**
     * A check settled to a room on the business date must have its charge on that folio.
     *
     * @return array<string, mixed>
     */
    private function roomChargesPosted(Property $property, string $date): array
    {
        $items = DB::table('fb_checks')
            ->where('property_id', $property->getKey())
            ->where('status', 'Settled')
            ->where('business_date', $date)
            ->whereNotNull('folio_id')
            ->whereNotExists(fn (Builder $query) => $query->from('folio_charges')
                ->whereColumn('folio_charges.folio_id', 'fb_checks.folio_id')
                ->whereRaw("folio_charges.description = 'Restaurant POS ' || fb_checks.code"))
            ->orderBy('id')
            ->get(['code'])
            ->map(fn (object $check): array => [
                'ref' => (string) $check->code,
                'room' => '',
                'issue' => 'Settled to a room but the charge is not on the folio',
            ])
            ->values()
            ->all();

        return $this->check(
            'fb_room_charges',
            'Food & Beverage',
            'Restaurant charges to rooms are on the folio',
            'blocker',
            'restaurant check(s) charged to a room are missing from the folio. Check them on Restaurant POS.',
            $items,
            ['label' => 'Open Restaurant POS', 'route' => '/food-and-beverage/restaurant-pos'],
        );
    }

    /**
     * An active stay whose folio is closed cannot take its room night, and nothing reopens a folio.
     *
     * @return array<string, mixed>
     */
    private function closedFolios(Property $property, string $date): array
    {
        $rows = $this->activeStaysQuery($property, $date)
            ->join('folios', 'folios.reservation_id', '=', 'reservations.id')
            ->where('folios.status', 'Closed')
            ->get(['reservations.id', 'reservations.code', 'reservations.guest_name', 'rooms.room_number']);

        return $this->check(
            'folios_closed',
            'Cashiering',
            'Guests in house with a closed folio',
            'blocker',
            'guest(s) in house have a closed folio. The night cannot be posted to it.',
            $this->stayItems($rows),
            ['label' => 'Open Bills & Payments', 'route' => '/front-desk/billing'],
        );
    }

    /**
     * An active stay with no folio. The close opens it, so this is recoverable and does not block.
     *
     * @return array<string, mixed>
     */
    private function missingFolios(Property $property, string $date): array
    {
        $rows = $this->activeStaysQuery($property, $date)
            ->leftJoin('folios', 'folios.reservation_id', '=', 'reservations.id')
            ->whereNull('folios.id')
            ->get(['reservations.id', 'reservations.code', 'reservations.guest_name', 'rooms.room_number']);

        return $this->check(
            'folios_missing',
            'Cashiering',
            'Guests in house with no folio',
            'recoverable',
            'guest(s) in house have no folio. Closing the day opens one for each.',
            $this->stayItems($rows),
            null,
        );
    }

    /**
     * Stays in house whose room night is due on the business date.
     */
    private function activeStays(Property $property, string $date): Collection
    {
        return $this->activeStaysQuery($property, $date)
            ->join('folios', 'folios.reservation_id', '=', 'reservations.id')
            ->where('folios.status', 'Open')
            ->get(['reservations.id', 'reservations.code', 'reservations.nights', 'reservations.amount_before_tax', 'reservations.tax_amount', 'folios.id as folio_id']);
    }

    /**
     * Stops the close if an active stay still has no open folio after recovery.
     */
    private function verifyFolios(Property $property, string $date): void
    {
        $unposted = $this->activeStaysQuery($property, $date)
            ->leftJoin('folios', function ($join): void {
                $join->on('folios.reservation_id', '=', 'reservations.id')->where('folios.status', '=', 'Open');
            })
            ->whereNull('folios.id')
            ->get(['reservations.code']);

        if ($unposted->isNotEmpty()) {
            throw ValidationException::withMessages([
                'folios' => "{$unposted->count()} guest(s) in house have no open folio, so their room night cannot be posted. Nothing was closed.",
            ]);
        }
    }

    private function staysQuery(Property $property): Builder
    {
        return DB::table('reservations')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('reservations.property_id', $property->getKey());
    }

    private function activeStaysQuery(Property $property, string $date): Builder
    {
        return $this->staysQuery($property)
            ->where('reservations.status', 'Checked In')
            ->where('reservations.check_in_date', '<=', $date)
            ->where('reservations.check_out_date', '>', $date);
    }

    /**
     * @param  iterable<object>  $rows
     * @return list<array{id: int, ref: string, guest: string, room: string, issue: string}>
     */
    private function stayItems(iterable $rows): array
    {
        $items = [];

        foreach ($rows as $row) {
            $items[] = [
                'id' => (int) $row->id,
                'ref' => (string) $row->code,
                'guest' => (string) ($row->guest_name ?? ''),
                'room' => (string) ($row->room_number ?? ''),
                'issue' => '',
            ];
        }

        return $items;
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     */
    private function throwIfBlocked(array $checks): void
    {
        $errors = [];

        foreach ($checks as $check) {
            if ($check['kind'] === 'blocker' && $check['count'] > 0) {
                $errors[$check['key']] = $check['message'];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $checks
     */
    private function countOf(array $checks, string $kind): int
    {
        return array_sum(array_map(
            fn (array $check): int => match ($kind) {
                'warnings' => $check['kind'] === 'warning' ? $check['count'] : 0,
                'folios_missing' => $check['key'] === 'folios_missing' ? $check['count'] : 0,
                default => 0,
            },
            $checks,
        ));
    }

    /**
     * @return list<string>
     */
    private function messagesOf(ValidationException $exception): array
    {
        return array_values(array_merge(...array_values($exception->errors())));
    }

    /**
     * Writes a Held or Failed attempt. It runs after the rollback, so it survives. A logging failure is reported
     * and never replaces the error that stopped the close.
     *
     * @param  list<string>|string  $reason
     */
    private function recordAttempt(Property $property, User $user, string $date, \DateTimeInterface $startedAt, string $status, array|string $reason): void
    {
        try {
            DB::table('night_audit_logs')->insert([
                'property_id' => $property->getKey(),
                'business_date' => $date,
                'status' => $status,
                'run_trigger' => 'Manual',
                'user_id' => $user->getKey(),
                'started_at' => $startedAt,
                'finished_at' => now(),
                'audit_id' => null,
                'message' => is_array($reason) ? implode(' ', $reason) : $reason,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $loggingError) {
            report($loggingError);
        }
    }

    /**
     * Charges (debit) and payments (credit) posted on the closed date, in the order they were made.
     *
     * @return array{rows: list<array{time: string, room: string, guest: string, code: string, description: string, debit: float, credit: float}>, totals: array{debit: float, credit: float}}
     */
    private function journal(Property $property, string $date): array
    {
        $charges = DB::table('folio_charges')
            ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
            ->leftJoin('reservations', 'reservations.id', '=', 'folio_charges.reservation_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_charges.posting_date', $date)
            ->orderBy('folio_charges.id')
            ->get(['folio_charges.created_at', 'folio_charges.charge_type', 'folio_charges.description', 'folio_charges.total', 'folios.guest_name', 'rooms.room_number']);

        $payments = DB::table('folio_payments')
            ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
            ->where('folios.property_id', $property->getKey())
            ->where('folio_payments.posting_date', $date)
            ->orderBy('folio_payments.id')
            ->get(['folio_payments.created_at', 'folio_payments.payment_kind', 'folio_payments.mode', 'folio_payments.amount', 'folios.guest_name']);

        // Stored in UTC, shown by the hotel's clock.
        $clock = fn (mixed $at): string => CarbonImmutable::parse((string) $at, 'UTC')->setTimezone($property->timezone ?: 'UTC')->format('H:i');
        $rows = [];

        foreach ($charges as $charge) {
            $rows[] = [
                'time' => $clock($charge->created_at),
                'room' => (string) ($charge->room_number ?? ''),
                'guest' => (string) ($charge->guest_name ?? ''),
                'code' => (string) $charge->charge_type,
                'description' => (string) ($charge->description ?? ''),
                'debit' => round((float) $charge->total, 2),
                'credit' => 0.0,
            ];
        }

        foreach ($payments as $payment) {
            $rows[] = [
                'time' => $clock($payment->created_at),
                'room' => '',
                'guest' => (string) ($payment->guest_name ?? ''),
                'code' => (string) $payment->payment_kind,
                'description' => (string) $payment->mode,
                'debit' => 0.0,
                'credit' => round((float) $payment->amount, 2),
            ];
        }

        $debit = round(array_sum(array_column($rows, 'debit')), 2);
        $credit = round(array_sum(array_column($rows, 'credit')), 2);

        return ['rows' => $rows, 'totals' => ['debit' => $debit, 'credit' => $credit]];
    }
}
