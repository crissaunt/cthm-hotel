<?php

namespace App\Support;

use App\Models\Property;
use App\Models\Role;
use App\Models\User;
use App\Support\Folio\Folios;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Sample data for trying the system with a busy hotel: staff of every role, guests (some returning),
 * a month of past stays, guests in house, arrivals and departures today, future bookings, groups,
 * cancellations, no-shows, overdue cases, folios with charges and payments, room states and blocks.
 *
 * Everything it writes is marked, so remove() takes it all out again and leaves real data alone:
 *   staff        email ends with @sample.hm.test
 *   rooms        notes = 'SAMPLE DATA'
 *   guests       guest_notes = 'SAMPLE DATA'
 *   reservations source_tag = 'sample-data' (their folios, charges, payments and instructions go with them)
 *   groups       notes start with 'SAMPLE DATA'
 *   room blocks  note = 'SAMPLE DATA'
 *   audit log    entries made by the sample staff
 *
 * Dates follow the property's business date, so the data looks current whenever it is seeded.
 */
final class SampleData
{
    public const MARK = 'SAMPLE DATA';

    public const TAG = 'sample-data';

    public const EMAIL_DOMAIN = 'sample.hm.test';

    public const PASSWORD = 'password';

    /** Staff accounts: name => role. */
    private const STAFF = [
        'Maria Reyes' => 'Hotel Admin',
        'Jose Bautista' => 'Front Desk',
        'Angela Cruz' => 'Front Desk',
        'Paolo Garcia' => 'Front Desk',
        'Ramon Dizon' => 'Night Auditor',
        'Bea Lim' => 'Finance',
        'Carlo Tan' => 'Revenue Manager',
        'Liza Mendoza' => 'Housekeeping Supervisor',
        'Nina Flores' => 'Housekeeping',
        'Mark Villanueva' => 'F&B Manager',
    ];

    /** Rooms added for the sample: number => [type code, floor]. Numbers already in use are skipped. */
    private const ROOMS = [
        '103' => ['STD', 'Ground floor'], '104' => ['STD', 'Ground floor'], '105' => ['STD', 'Ground floor'],
        '106' => ['STD', 'Ground floor'], '107' => ['STD', 'Ground floor'], '108' => ['STD', 'Ground floor'],
        '203' => ['DLX', 'Second floor'], '204' => ['DLX', 'Second floor'], '205' => ['DLX', 'Second floor'],
        '206' => ['DLX', 'Second floor'], '207' => ['DLX', 'Second floor'], '208' => ['DLX', 'Second floor'],
        '302' => ['STE', 'Third floor'], '303' => ['STE', 'Third floor'], '304' => ['STE', 'Third floor'],
        '109' => ['STD', 'Ground floor'], '110' => ['STD', 'Ground floor'], '209' => ['DLX', 'Second floor'],
    ];

    private const FIRST_NAMES = ['Andrea', 'Miguel', 'Sofia', 'Gabriel', 'Isabel', 'Rafael', 'Camille', 'Joshua', 'Patricia', 'Daniel',
        'Kristine', 'Adrian', 'Bianca', 'Christian', 'Danica', 'Enrico', 'Francesca', 'Gerald', 'Hannah', 'Ivan', 'Jasmine', 'Kevin',
        'Lorraine', 'Marco', 'Nicole', 'Oscar', 'Pia', 'Quentin', 'Rhea', 'Samuel', 'Trisha', 'Ulysses', 'Vanessa', 'Wesley', 'Yvonne',
        'Akira', 'Emma', 'Liam', 'Mei', 'Arjun', 'Chloe', 'Hiro', 'Lucas', 'Priya', 'Noah'];

    private const LAST_NAMES = ['Aquino', 'Bautista', 'Castillo', 'De Leon', 'Estrada', 'Fernandez', 'Gonzales', 'Hernandez', 'Ignacio',
        'Jimenez', 'Katigbak', 'Lopez', 'Manalo', 'Navarro', 'Ocampo', 'Pascual', 'Quiambao', 'Ramos', 'Santiago', 'Torres', 'Uy',
        'Valdez', 'Wong', 'Yap', 'Zamora', 'Tanaka', 'Smith', 'Chen', 'Patel', 'Kim', 'Muller'];

    private const REQUESTS = ['High floor, away from the lift.', 'Extra pillows and a baby cot.', 'Late arrival, around 23:00.',
        'Celebrating an anniversary. Flowers in the room, please.', 'Non-smoking room. Allergic to feathers.',
        'Airport pickup needed.', 'Quiet room for business calls.', 'Vegetarian breakfast.'];

    private const INSTRUCTIONS = [
        ['Housekeeping', 'Make up the room after 14:00 only.'],
        ['Front Desk', 'Collect the balance before releasing the key card on day 2.'],
        ['Concierge', 'Book a table for two at 19:30 on Saturday.'],
        ['Housekeeping', 'Replace the bathrobe, guest reported a stain.'],
        ['Transport', 'Airport drop at 06:00 on departure day.'],
        ['F&B', 'Send a complimentary fruit basket on arrival.'],
    ];

    private Property $property;

    private CarbonImmutable $today;

    /** @var array<string, object> type code => room type row */
    private array $types = [];

    /** @var list<int> */
    private array $frontDesk = [];

    /** @var array<string, int> counts for the report */
    private array $counts = [];

    /** @var list<array{event: string, user: int, at: CarbonImmutable, changes: array<string, mixed>}> */
    private array $activity = [];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly Folios $folios,
    ) {}

    /**
     * Removes any earlier sample data of the property, then adds a fresh set.
     *
     * @return array<string, int> what was added
     */
    public function seed(Property $property): array
    {
        mt_srand(20261212);

        $this->property = $property;
        $this->today = $this->businessDate->current($property);
        $this->counts = [];
        $this->activity = [];

        $this->remove($property);

        DB::transaction(function (): void {
            $this->loadRoomTypes();
            $this->seedStaff();
            $rooms = $this->seedRooms();
            $guests = $this->seedGuests();

            // A few rooms get a fixed story; the rest get a month of back-to-back stays.
            $overdueRoom = $rooms->shift();
            $outOfOrderRoom = $rooms->shift();
            $groupRooms = $rooms->splice(0, 3);

            foreach ($rooms as $room) {
                $this->fillRoomTimeline($room, $guests);
            }

            $this->seedOverdueDeparture($overdueRoom, $guests);
            $this->seedOutOfOrder($outOfOrderRoom, $rooms->last());
            $this->seedInHouseGroup($groupRooms);
            $this->seedFutureGroup();
            $this->seedUnassignedAndLost($guests);
            $this->seedActivity();
        });

        return $this->counts;
    }

    /**
     * Deletes everything seed() added for the property. Real data is not touched.
     *
     * @return array<string, int> what was removed
     */
    public function remove(Property $property): array
    {
        $removed = [];

        DB::transaction(function () use ($property, &$removed): void {
            $reservationIds = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->where('source_tag', self::TAG)
                ->pluck('id');

            $folioIds = DB::table('folios')->whereIn('reservation_id', $reservationIds)->pluck('id');

            DB::table('folio_charges')->whereIn('folio_id', $folioIds)->delete();
            DB::table('folio_payments')->whereIn('folio_id', $folioIds)->delete();
            $removed['folios'] = DB::table('folios')->whereIn('id', $folioIds)->delete();
            DB::table('stay_instructions')->whereIn('reservation_id', $reservationIds)->delete();
            DB::table('group_bookings')->whereIn('master_reservation_id', $reservationIds)->update(['master_reservation_id' => null]);
            $removed['reservations'] = DB::table('reservations')->whereIn('id', $reservationIds)->delete();

            $groupIds = DB::table('group_bookings')
                ->where('property_id', $property->getKey())
                ->where('notes', 'like', self::MARK.'%')
                ->pluck('id');
            DB::table('group_room_blocks')->whereIn('group_booking_id', $groupIds)->delete();
            $removed['group_bookings'] = DB::table('group_bookings')->whereIn('id', $groupIds)->delete();

            $removed['room_blocks'] = DB::table('room_blocks')
                ->where('property_id', $property->getKey())
                ->where('note', self::MARK)
                ->delete();

            // Guests and rooms that real bookings have started to use since seeding are kept.
            $removed['guests'] = DB::table('guests')
                ->where('guest_notes', self::MARK)
                ->whereNotIn('id', DB::table('reservations')->select('guest_id'))
                ->whereNotIn('id', DB::table('folios')->whereNotNull('guest_id')->select('guest_id'))
                ->delete();

            $roomIds = DB::table('rooms')
                ->where('property_id', $property->getKey())
                ->where('notes', self::MARK)
                ->whereNotIn('id', DB::table('reservations')->whereNotNull('room_id')->select('room_id'))
                ->whereNotIn('id', DB::table('room_blocks')->select('room_id'))
                ->pluck('id');
            $removed['rooms'] = DB::table('rooms')->whereIn('id', $roomIds)->delete();

            $userIds = DB::table('users')->where('email', 'like', '%@'.self::EMAIL_DOMAIN)->pluck('id');
            $removed['audit_entries'] = DB::table('audit_logs')->whereIn('user_id', $userIds)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', (new User)->getMorphClass())->whereIn('tokenable_id', $userIds)->delete();
            DB::table('role_user')->whereIn('user_id', $userIds)->delete();
            DB::table('property_user')->whereIn('user_id', $userIds)->delete();
            $removed['staff'] = DB::table('users')->whereIn('id', $userIds)->delete();
        });

        return $removed;
    }

    private function loadRoomTypes(): void
    {
        $rows = DB::table('room_types')->where('property_id', $this->property->getKey())->orderBy('base_price')->get();

        if ($rows->isEmpty()) {
            throw new \RuntimeException('The property has no room types. Run HospitalityConfigSeeder first.');
        }

        foreach ($rows as $row) {
            $this->types[(string) $row->room_type_code] = $row;
        }

        // Fall back to the cheapest, middle and dearest types when the usual codes are missing.
        $byPrice = $rows->values();
        $this->types['STD'] ??= $byPrice->first();
        $this->types['DLX'] ??= $byPrice->get(intdiv($byPrice->count(), 2));
        $this->types['STE'] ??= $byPrice->last();
    }

    private function seedStaff(): void
    {
        foreach (self::STAFF as $name => $roleName) {
            $email = Str::of($name)->lower()->replace(' ', '.')->append('@'.self::EMAIL_DOMAIN)->toString();

            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make(self::PASSWORD),
                'is_active' => true,
            ]);

            $role = Role::query()->where('name', $roleName)->first();
            if ($role !== null) {
                $user->roles()->attach($role);
            }
            $user->properties()->attach($this->property);

            if ($roleName === 'Front Desk') {
                $this->frontDesk[] = (int) $user->getKey();
            }
        }

        $this->counts['staff'] = count(self::STAFF);
    }

    /**
     * @return Collection<int, object>
     */
    private function seedRooms(): Collection
    {
        $taken = DB::table('rooms')->where('property_id', $this->property->getKey())->pluck('room_number')->map(fn ($n) => (string) $n)->all();
        $ids = [];

        foreach (self::ROOMS as $number => [$typeCode, $floor]) {
            if (in_array((string) $number, $taken, true)) {
                continue;
            }

            $ids[] = DB::table('rooms')->insertGetId([
                'property_id' => $this->property->getKey(),
                'room_number' => (string) $number,
                'room_type_id' => $this->types[$typeCode]->id,
                'floor' => $floor,
                'housekeeping_status' => 'Clean',
                'occupancy_status' => 'Vacant',
                'notes' => self::MARK,
                'accessible' => $number === '103',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        if (count($ids) < 8) {
            throw new \RuntimeException('Not enough free room numbers for the sample (need 8). Remove some rooms or change SampleData::ROOMS.');
        }

        $this->counts['rooms'] = count($ids);

        return DB::table('rooms')->whereIn('id', $ids)->orderBy('id')->get();
    }

    /**
     * Guests: most stay once; four come back several times; two family members share one phone.
     *
     * @return array{pool: list<array{id: int, name: string}>, returning: list<array{id: int, name: string}>}
     */
    private function seedGuests(): array
    {
        $vipLevels = DB::table('vip_levels')->where('property_id', $this->property->getKey())->where('disabled', false)->pluck('id')->all();
        $pool = [];
        $used = [];

        for ($i = 0; $i < 70; $i++) {
            do {
                $first = self::FIRST_NAMES[mt_rand(0, count(self::FIRST_NAMES) - 1)];
                $last = self::LAST_NAMES[mt_rand(0, count(self::LAST_NAMES) - 1)];
            } while (isset($used["{$first} {$last}"]));
            $used["{$first} {$last}"] = true;

            $vip = $vipLevels !== [] && mt_rand(1, 10) === 1 ? $vipLevels[array_rand($vipLevels)] : null;
            $pool[] = $this->guest($first, $last, '09'.mt_rand(10, 99).' '.mt_rand(100, 999).' '.mt_rand(1000, 9999), $vip);
        }

        // Family: same phone, different people. They must stay separate guests.
        $familyPhone = '0917 555 0101';
        $pool[] = $this->guest('Ricardo', 'Santos', $familyPhone, null);
        $pool[] = $this->guest('Elena', 'Santos', $familyPhone, null);

        $returning = array_slice($pool, 0, 4);
        $this->counts['guests'] = count($pool);

        return ['pool' => $pool, 'returning' => $returning];
    }

    /**
     * @return array{id: int, name: string}
     */
    private function guest(string $first, string $last, string $phone, ?int $vipLevelId): array
    {
        $name = "{$first} {$last}";
        $id = DB::table('guests')->insertGetId([
            'code' => 'pending-'.Str::uuid(),
            'first_name' => $first,
            'last_name' => $last,
            'full_name' => $name,
            'phone' => $phone,
            'email' => Str::of($first.'.'.$last)->lower()->replace(' ', '')->append('@example.com')->toString(),
            'vip' => $vipLevelId !== null,
            'vip_level_id' => $vipLevelId,
            'nationality' => in_array($last, ['Tanaka', 'Smith', 'Chen', 'Patel', 'Kim', 'Muller'], true) ? 'Foreign' : 'Filipino',
            'guest_notes' => self::MARK,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('guests')->where('id', $id)->update(['code' => 'G-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);

        return ['id' => $id, 'name' => $name];
    }

    /**
     * @param  array{pool: list<array{id: int, name: string}>, returning: list<array{id: int, name: string}>}  $guests
     * @return array{id: int, name: string}
     */
    private function pickGuest(array $guests): array
    {
        return mt_rand(1, 5) === 1
            ? $guests['returning'][mt_rand(0, count($guests['returning']) - 1)]
            : $guests['pool'][mt_rand(0, count($guests['pool']) - 1)];
    }

    /**
     * Back-to-back stays from 30 days ago to 30 days ahead, with short gaps between them.
     *
     * @param  array{pool: list<array{id: int, name: string}>, returning: list<array{id: int, name: string}>}  $guests
     */
    private function fillRoomTimeline(object $room, array $guests): void
    {
        $cursor = $this->today->subDays(30 + mt_rand(0, 3));
        $end = $this->today->addDays(30);
        $housekeeping = mt_rand(0, 2) === 0 ? 'Inspected' : 'Clean';
        $occupied = false;

        while ($cursor < $end) {
            $cursor = $cursor->addDays(mt_rand(0, 3) === 0 ? mt_rand(1, 3) : 0);
            $in = $cursor;
            $out = $in->addDays(mt_rand(1, 5));
            $cursor = $out;

            $status = match (true) {
                $out < $this->today => 'Checked Out',
                $out->equalTo($this->today) => mt_rand(0, 1) ? 'Checked Out' : 'Checked In',
                // While the last guest is still in the room, the next one waits: a room never has two guests checked in.
                $in->equalTo($this->today) => mt_rand(0, 1) && ! $occupied ? 'Checked In' : 'Confirmed',
                $in < $this->today => 'Checked In',
                default => 'Confirmed',
            };

            // Future bookings far ahead often have no room yet.
            $roomId = $status === 'Confirmed' && $in > $this->today->addDays(7) && mt_rand(0, 3) === 0 ? null : (int) $room->id;
            $this->stay($this->pickGuest($guests), $room, $roomId, $in, $out, $status);

            if ($status === 'Checked In') {
                $occupied = true;
                $housekeeping = mt_rand(0, 3) === 0 ? 'Dirty' : 'Clean';
            } elseif ($status === 'Checked Out' && $out->equalTo($this->today)) {
                $housekeeping = 'Dirty';
            } elseif ($status === 'Confirmed' && $in->equalTo($this->today) && ! $occupied) {
                $housekeeping = mt_rand(0, 1) ? 'Inspected' : 'Ready';
            }
        }

        DB::table('rooms')->where('id', $room->id)->update([
            'housekeeping_status' => $housekeeping,
            'occupancy_status' => $occupied ? 'Occupied' : 'Vacant',
        ]);
    }

    /**
     * One reservation, with its folio, charges and payments when the guest has arrived.
     *
     * @param  array{id: int, name: string}  $guest
     * @param  array<string, mixed>  $extra
     */
    private function stay(array $guest, object $room, ?int $roomId, CarbonImmutable $in, CarbonImmutable $out, string $status, array $extra = []): int
    {
        $type = DB::table('room_types')->where('id', $room->room_type_id)->first();
        $nights = (int) $in->diffInDays($out);
        $rate = round((float) $type->base_price, 2);
        $beforeTax = round($rate * $nights, 2);
        $taxPct = (float) ($type->tax_percent ?? 0);
        $tax = round($beforeTax * $taxPct / 100, 2);
        $sources = ['Manual', 'Phone', 'Walk-in', 'OTA', 'Website', 'Website', 'OTA'];
        $source = $extra['source'] ?? $sources[mt_rand(0, count($sources) - 1)];
        $desk = $this->frontDesk[mt_rand(0, count($this->frontDesk) - 1)];
        $arrived = in_array($status, ['Checked In', 'Checked Out'], true);

        $id = DB::table('reservations')->insertGetId(array_merge([
            'code' => 'pending-'.Str::uuid(),
            'property_id' => $this->property->getKey(),
            'guest_id' => $guest['id'],
            'guest_name' => $guest['name'],
            'status' => $status,
            'source' => $source,
            'source_tag' => self::TAG,
            'channel' => $source === 'OTA' ? ['Booking.com', 'Agoda', 'Expedia'][mt_rand(0, 2)] : null,
            'booking_type' => 'Individual',
            'room_type_id' => $room->room_type_id,
            'room_id' => $roomId,
            'check_in_date' => $in->toDateString(),
            'check_out_date' => $out->toDateString(),
            'nights' => $nights,
            'adults' => mt_rand(1, 2),
            'children' => mt_rand(0, 4) === 0 ? 1 : 0,
            'market_segment' => ['Leisure', 'Corporate', 'Leisure', 'Government', 'Long Stay'][mt_rand(0, 4)],
            'purpose' => ['Leisure', 'Business', 'Leisure'][mt_rand(0, 2)],
            'special_requests' => mt_rand(0, 3) === 0 ? self::REQUESTS[mt_rand(0, count(self::REQUESTS) - 1)] : null,
            'amount_before_tax' => $beforeTax,
            'tax_amount' => $tax,
            'amount_after_tax' => round($beforeTax + $tax, 2),
            'advance_paid' => 0,
            'actual_check_in' => $arrived ? $in->setTime(14, mt_rand(0, 59)) : null,
            'checked_in_at' => $arrived ? $in->setTime(14, mt_rand(0, 59)) : null,
            'checked_in_by_id' => $arrived ? $desk : null,
            'actual_check_out' => $status === 'Checked Out' ? $out->setTime(10, mt_rand(0, 59)) : null,
            'room_assigned_by_id' => $roomId !== null ? $desk : null,
            'room_assigned_at' => $roomId !== null ? $in->subDay()->setTime(16, 0) : null,
            'planned_check_in_time' => mt_rand(0, 2) === 0 ? sprintf('%02d:00', mt_rand(12, 20)) : null,
            'created_at' => $in->subDays(mt_rand(1, 20)),
            'updated_at' => now(),
        ], $extra));
        DB::table('reservations')->where('id', $id)->update(['code' => 'RES-'.$this->today->format('Y').'-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);

        $code = 'RES-'.$this->today->format('Y').'-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT);
        $this->activity[] = ['event' => 'reservation.created', 'user' => $desk, 'at' => $in->subDays(mt_rand(1, 20))->setTime(mt_rand(8, 20), mt_rand(0, 59)), 'changes' => ['code' => $code]];
        $this->counts['reservations'] = ($this->counts['reservations'] ?? 0) + 1;
        $this->counts[Str::snake(str_replace(' ', '', $status))] = ($this->counts[Str::snake(str_replace(' ', '', $status))] ?? 0) + 1;

        if ($arrived) {
            $this->activity[] = ['event' => 'reservation.checked_in', 'user' => $desk, 'at' => $in->setTime(14, mt_rand(0, 59)), 'changes' => ['code' => $code]];
            $this->folio($id, $guest, $in, $out, $status, $rate, $taxPct, $room);
        }

        if ($status === 'Checked In' && mt_rand(0, 2) === 0) {
            [$department, $text] = self::INSTRUCTIONS[mt_rand(0, count(self::INSTRUCTIONS) - 1)];
            DB::table('stay_instructions')->insert([
                'reservation_id' => $id, 'idx' => 0, 'department' => $department, 'instruction' => $text,
                'status' => mt_rand(0, 2) === 0 ? 'Done' : 'Open', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->counts['instructions'] = ($this->counts['instructions'] ?? 0) + 1;
        }

        return $id;
    }

    /**
     * A folio with a room charge for every night already audited, a few extras, and payments.
     * Departed guests have paid in full and their folio is closed; guests in house have paid a deposit.
     *
     * @param  array{id: int, name: string}  $guest
     */
    private function folio(int $reservationId, array $guest, CarbonImmutable $in, CarbonImmutable $out, string $status, float $rate, float $taxPct, object $room): void
    {
        $folioId = DB::table('folios')->insertGetId([
            'code' => 'pending-'.Str::uuid(),
            'property_id' => $this->property->getKey(),
            'reservation_id' => $reservationId,
            'guest_id' => $guest['id'],
            'guest_name' => $guest['name'],
            'bill_to_name' => $guest['name'],
            'billed_to_guest' => true,
            'status' => 'Open',
            'folio_type' => 'Guest',
            'opened_on' => $in->setTime(14, 0),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('folios')->where('id', $folioId)->update(['code' => 'FOLIO-'.$this->today->format('Y').'-'.str_pad((string) $folioId, 5, '0', STR_PAD_LEFT)]);

        $idx = 0;
        $lastNight = $status === 'Checked Out' ? $out : CarbonImmutable::parse(min($out->toDateString(), $this->today->toDateString()));

        for ($night = $in; $night < $lastNight; $night = $night->addDay()) {
            $tax = round($rate * $taxPct / 100, 2);
            $this->charge($folioId, $reservationId, $idx++, $night, 'Room', 'Room night · '.$night->toDateString().' · Room '.$room->room_number, $rate, $tax, true, "room-night:{$reservationId}:{$night->toDateString()}");
        }

        $extras = [['Food & Beverage', 'Restaurant dinner', 850], ['Food & Beverage', 'Room service breakfast', 420], ['Minibar', 'Minibar: soft drinks and snacks', 260], ['Laundry', 'Laundry: 4 pieces', 300]];
        for ($i = mt_rand(0, 3); $i > 0; $i--) {
            [$type, $text, $amount] = $extras[mt_rand(0, count($extras) - 1)];
            $day = $in->addDays(mt_rand(0, max(0, (int) $in->diffInDays($lastNight) - 1)));
            $this->charge($folioId, $reservationId, $idx++, $day, $type, $text, (float) $amount, round($amount * 0.12, 2), false, null);
        }

        $this->folios->recalculate($folioId);
        $total = (float) DB::table('folios')->where('id', $folioId)->value('grand_total');
        $modes = ['Cash', 'Card', 'Card', 'UPI'];

        if ($status === 'Checked Out') {
            $this->payment($folioId, 0, $out, 'Payment', $modes[mt_rand(0, 3)], $total);
            $this->folios->recalculate($folioId);
            DB::table('folios')->where('id', $folioId)->update(['status' => 'Closed', 'closed_on' => $out->setTime(10, 30)]);
        } else {
            $deposit = round((float) DB::table('reservations')->where('id', $reservationId)->value('amount_after_tax') * (mt_rand(0, 2) === 0 ? 1 : 0.5), 2);
            $this->payment($folioId, 0, $in, 'Advance', $modes[mt_rand(0, 3)], $deposit);
            DB::table('reservations')->where('id', $reservationId)->update(['advance_paid' => $deposit]);
            $this->folios->recalculate($folioId);
        }

        $this->counts['folios'] = ($this->counts['folios'] ?? 0) + 1;
    }

    private function charge(int $folioId, int $reservationId, int $idx, CarbonImmutable $day, string $type, string $text, float $amount, float $tax, bool $auto, ?string $key): void
    {
        DB::table('folio_charges')->insert([
            'folio_id' => $folioId, 'idx' => $idx, 'posting_date' => $day->toDateString(), 'stay_date' => $day->toDateString(),
            'charge_type' => $type, 'description' => $text, 'qty' => 1, 'rate' => $amount, 'amount' => $amount,
            'gst_amount' => $tax, 'total' => round($amount + $tax, 2), 'auto_posted' => $auto, 'idempotency_key' => $key,
            'reservation_id' => $reservationId, 'created_at' => $day->setTime(23, 0), 'updated_at' => now(),
        ]);
        $this->counts['charges'] = ($this->counts['charges'] ?? 0) + 1;
    }

    private function payment(int $folioId, int $idx, CarbonImmutable $day, string $kind, string $mode, float $amount): void
    {
        DB::table('folio_payments')->insert([
            'folio_id' => $folioId, 'idx' => $idx, 'posting_date' => $day->toDateString(), 'payment_kind' => $kind,
            'mode' => $mode, 'amount' => $amount, 'card_network' => $mode === 'Card' ? 'Visa' : null,
            'reference' => $mode === 'Cash' ? null : strtoupper(Str::random(8)), 'created_at' => $day->setTime(11, 0), 'updated_at' => now(),
        ]);
        $this->counts['payments'] = ($this->counts['payments'] ?? 0) + 1;
    }

    /**
     * A guest who should have left yesterday and is still checked in.
     *
     * @param  array{pool: list<array{id: int, name: string}>, returning: list<array{id: int, name: string}>}  $guests
     */
    private function seedOverdueDeparture(object $room, array $guests): void
    {
        $this->stay($guests['pool'][10], $room, (int) $room->id, $this->today->subDays(3), $this->today->subDay(), 'Checked In', ['special_requests' => 'Asked for a late check-out, not yet approved.']);
        DB::table('rooms')->where('id', $room->id)->update(['housekeeping_status' => 'Clean', 'occupancy_status' => 'Occupied']);
        $this->counts['overdue_departures'] = 1;
    }

    /**
     * One room out of order for maintenance, and a VIP hold on another room next week.
     */
    private function seedOutOfOrder(object $room, ?object $vipRoom): void
    {
        DB::table('rooms')->where('id', $room->id)->update(['housekeeping_status' => 'Out of Order', 'occupancy_status' => 'Vacant']);
        DB::table('room_blocks')->insert([
            'property_id' => $this->property->getKey(), 'room_id' => $room->id, 'reason' => 'Maintenance',
            'from_date' => $this->today->subDay()->toDateString(), 'to_date' => $this->today->addDays(3)->toDateString(),
            'block_status' => 'Active', 'note' => self::MARK, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $blocks = 1;

        if ($vipRoom !== null) {
            DB::table('room_blocks')->insert([
                'property_id' => $this->property->getKey(), 'room_id' => $vipRoom->id, 'reason' => 'VIP Hold',
                'from_date' => $this->today->addDays(40)->toDateString(), 'to_date' => $this->today->addDays(42)->toDateString(),
                'block_status' => 'Active', 'note' => self::MARK, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $blocks++;
        }

        $this->counts['room_blocks'] = $blocks;
    }

    /**
     * A company group in house now: three rooms, arrived yesterday, leaving in two days.
     *
     * @param  Collection<int, object>  $rooms
     */
    private function seedInHouseGroup(Collection $rooms): void
    {
        $in = $this->today->subDay();
        $out = $this->today->addDays(2);
        $groupId = $this->group('Acme Logistics Sales Conference', 'Corporate', 'Acme Logistics Inc.', '0917 800 1200', $in, $out, $rooms->count());

        foreach ($rooms->values() as $i => $room) {
            $guest = $this->guest(['Leo', 'Carmen', 'Dennis'][$i] ?? 'Guest', 'Acme', '0917 800 12'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), null);
            $this->stay($guest, $room, (int) $room->id, $in, $out, 'Checked In', ['source' => 'Manual', 'booking_type' => 'Group', 'group_booking_id' => $groupId, 'market_segment' => 'Group']);
            DB::table('rooms')->where('id', $room->id)->update(['housekeeping_status' => 'Clean', 'occupancy_status' => 'Occupied']);
        }
    }

    /**
     * A wedding block in ten days. Rooms are not assigned yet.
     */
    private function seedFutureGroup(): void
    {
        $in = $this->today->addDays(10);
        $out = $this->today->addDays(12);
        $groupId = $this->group('Reyes–Lim Wedding', 'Wedding', 'Katrina Reyes', '0918 222 3344', $in, $out, 4);
        $type = $this->types['DLX'];
        $room = (object) ['id' => null, 'room_type_id' => $type->id, 'room_number' => ''];

        foreach (['Katrina Reyes', 'Arnold Lim', 'Grace Reyes', 'Vincent Lim'] as $name) {
            [$first, $last] = explode(' ', $name);
            $this->stay($this->guest($first, $last, '0918 222 '.mt_rand(1000, 9999), null), $room, null, $in, $out, 'Confirmed', ['source' => 'Manual', 'booking_type' => 'Group', 'group_booking_id' => $groupId, 'market_segment' => 'Wedding']);
        }
    }

    private function group(string $name, string $type, string $contact, string $phone, CarbonImmutable $in, CarbonImmutable $out, int $rooms): int
    {
        $roomType = $this->types[$type === 'Wedding' ? 'DLX' : 'STD'];
        $id = DB::table('group_bookings')->insertGetId([
            'code' => 'pending-'.Str::uuid(),
            'property_id' => $this->property->getKey(),
            'group_name' => $name,
            'group_type' => $type,
            'main_guest_name' => $contact,
            'main_guest_phone' => $phone,
            'payer' => $type === 'Corporate' ? 'company' : 'guest',
            'payer_name' => $type === 'Corporate' ? $contact : null,
            'check_in_date' => $in->toDateString(),
            'check_out_date' => $out->toDateString(),
            'status' => 'Confirmed',
            'notes' => self::MARK,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('group_bookings')->where('id', $id)->update(['code' => 'GRP-'.$this->today->format('Y').'-'.str_pad((string) $id, 5, '0', STR_PAD_LEFT)]);
        DB::table('group_room_blocks')->insert([
            'group_booking_id' => $id, 'idx' => 0, 'room_type_id' => $roomType->id, 'rooms_blocked' => $rooms,
            'block_rate' => round((float) $roomType->base_price, 2), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->counts['group_bookings'] = ($this->counts['group_bookings'] ?? 0) + 1;

        return $id;
    }

    /**
     * Bookings without a room: one overdue arrival, cancellations, no-shows, and a request on hold.
     *
     * @param  array{pool: list<array{id: int, name: string}>, returning: list<array{id: int, name: string}>}  $guests
     */
    private function seedUnassignedAndLost(array $guests): void
    {
        $std = (object) ['id' => null, 'room_type_id' => $this->types['STD']->id, 'room_number' => ''];
        $dlx = (object) ['id' => null, 'room_type_id' => $this->types['DLX']->id, 'room_number' => ''];

        // Should have arrived yesterday; nobody has checked them in or marked them a no-show.
        $this->stay($guests['pool'][20], $std, null, $this->today->subDay(), $this->today->addDays(2), 'Confirmed', ['special_requests' => 'Flight delayed, will call.']);
        $this->counts['overdue_arrivals'] = 1;

        $reasons = ['Guest request', 'Change of plans', 'Duplicate booking'];
        foreach ([[-12, 2], [-4, 1], [5, 3], [9, 2], [16, 4]] as $i => [$offset, $nights]) {
            $in = $this->today->addDays($offset);
            $this->stay($guests['pool'][30 + $i], $i % 2 ? $dlx : $std, null, $in, $in->addDays($nights), 'Cancelled', [
                'cancellation_reason' => $reasons[$i % 3], 'cancelled_on' => $in->subDays(3)->setTime(10, 0),
            ]);
        }

        foreach ([-20, -9, -2] as $i => $offset) {
            $in = $this->today->addDays($offset);
            $this->stay($guests['pool'][40 + $i], $std, null, $in, $in->addDays(2), 'No Show', ['source' => 'OTA', 'channel' => 'Agoda']);
        }

        $in = $this->today->addDays(6);
        $this->stay($guests['pool'][50], $dlx, null, $in, $in->addDays(2), 'Pending Payment', ['source' => 'Website']);
        $this->stay($guests['pool'][51], $std, null, $in->addDays(2), $in->addDays(5), 'Held', ['source' => 'Phone', 'hold_expires_on' => $this->today->addDays(2)->setTime(18, 0)]);

        // A walk-in who arrived today.
        $free = DB::table('rooms')->where('property_id', $this->property->getKey())->where('notes', self::MARK)
            ->where('occupancy_status', 'Vacant')->where('housekeeping_status', '!=', 'Out of Order')->orderBy('room_number')->get();
        foreach ($free as $room) {
            if (RoomOccupancy::isFree((int) $room->id, $this->today->toDateString(), $this->today->addDay()->toDateString(), 0, $this->today->toDateString())) {
                $this->stay($guests['pool'][60], $room, (int) $room->id, $this->today, $this->today->addDay(), 'Checked In', ['source' => 'Walk-in', 'special_requests' => 'Walk-in, paid one night in cash.']);
                DB::table('rooms')->where('id', $room->id)->update(['occupancy_status' => 'Occupied', 'housekeeping_status' => 'Clean']);
                $this->counts['walk_ins'] = 1;
                break;
            }
        }
    }

    /**
     * Audit log entries for the bookings and check-ins above, spread over the sample staff.
     */
    private function seedActivity(): void
    {
        $rows = [];
        foreach ($this->activity as $entry) {
            if ($entry['at'] > now()) {
                continue;
            }
            $rows[] = [
                'event' => $entry['event'],
                'user_id' => $entry['user'],
                'property_id' => $this->property->getKey(),
                'changes' => json_encode($entry['changes']),
                'created_at' => $entry['at'],
            ];
        }

        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('audit_logs')->insert($chunk);
        }

        $this->counts['audit_entries'] = count($rows);
    }
}
