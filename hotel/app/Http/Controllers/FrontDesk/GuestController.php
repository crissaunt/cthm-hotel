<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\GuestIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Guest history for one property. Stays are joined when the name matches and so does the email, else the phone.
 * People who only share a phone or an email (family, colleagues) stay apart.
 */
class GuestController extends Controller
{
    /** Statuses of stays that have not happened yet. */
    private const UPCOMING = ['Confirmed', 'Pending Payment', 'Held', 'Requested'];

    /** Most guests a single search returns. */
    private const SEARCH_LIMIT = 20;

    public function index(Property $property): JsonResponse
    {
        $rows = DB::table('reservations')
            ->join('guests', 'guests.id', '=', 'reservations.guest_id')
            ->join('room_types', 'room_types.id', '=', 'reservations.room_type_id')
            ->leftJoin('rooms', 'rooms.id', '=', 'reservations.room_id')
            ->leftJoin('vip_levels', 'vip_levels.id', '=', 'guests.vip_level_id')
            ->where('reservations.property_id', $property->getKey())
            ->orderBy('reservations.check_in_date')
            ->orderBy('reservations.id')
            ->get([
                'reservations.id',
                'reservations.code as ref',
                'reservations.guest_name',
                'reservations.status',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.check_out_business_date',
                'reservations.amount_after_tax',
                'reservations.advance_paid',
                'guests.code as guest_code',
                'guests.phone',
                'guests.email',
                'guests.vip',
                'vip_levels.name as vip_level',
                'room_types.room_type_name',
                'rooms.room_number',
            ]);

        $guests = [];

        foreach ($rows as $row) {
            $key = $this->identify($row);

            $guests[$key] ??= [
                'key' => $key,
                'name' => '',
                'code' => (string) $row->guest_code,
                'phone' => null,
                'email' => null,
                'vip' => false,
                'vip_level' => null,
                'reservations' => [],
            ];

            // Rows come oldest first, so the newest name, phone and email are kept.
            $guests[$key]['name'] = (string) $row->guest_name;
            $guests[$key]['phone'] = $row->phone ?: $guests[$key]['phone'];
            $guests[$key]['email'] = $row->email ?: $guests[$key]['email'];
            $guests[$key]['vip'] = $guests[$key]['vip'] || (bool) $row->vip;
            $guests[$key]['vip_level'] = $row->vip_level ?: $guests[$key]['vip_level'];
            $guests[$key]['reservations'][] = $this->stay($row);
        }

        return response()->json(['data' => array_values($guests)]);
    }

    /**
     * Earlier guests of this property with the given phone number, so the front desk can pick the right one.
     */
    public function lookup(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate(['phone' => ['required', 'string', 'max:50']]);

        return response()->json(['data' => GuestIdentity::byPhone($property, $validated['phone'])]);
    }

    /**
     * Guests who have stayed at this property, found by name, phone or email, with a short stay summary so the
     * front desk can tell whether the person is already booked. Any one of the three fields is enough.
     */
    public function search(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => ['nullable', 'string', 'max:255'],
        ]);

        $name = mb_strtolower(trim((string) ($validated['name'] ?? '')));
        $email = mb_strtolower(trim((string) ($validated['email'] ?? '')));
        $digits = GuestIdentity::digits($validated['phone'] ?? null);

        if ($name === '' && $email === '' && strlen($digits) < 4) {
            throw ValidationException::withMessages(['name' => 'Type a name, phone or email to search.']);
        }

        // Guests with at least one stay here, so other hotels never show up.
        $propertyGuests = DB::table('guests')
            ->whereIn('guests.id', DB::table('reservations')->where('property_id', $property->getKey())->select('guest_id'));

        $ids = collect();

        if ($name !== '') {
            $term = '%'.str_replace(['%', '_'], '', $name).'%';
            $ids = $ids->merge((clone $propertyGuests)
                ->where(fn ($query) => $query->whereRaw('LOWER(full_name) LIKE ?', [$term])->orWhereRaw('LOWER(first_name) LIKE ?', [$term]))
                ->pluck('guests.id'));
        }

        if ($email !== '') {
            $term = '%'.str_replace(['%', '_'], '', $email).'%';
            $ids = $ids->merge((clone $propertyGuests)->whereRaw('LOWER(email) LIKE ?', [$term])->pluck('guests.id'));
        }

        // Phones are stored with spaces and dashes, so compare digits in PHP, as GuestIdentity::byPhone does.
        if (strlen($digits) >= 4) {
            $ids = $ids->merge((clone $propertyGuests)
                ->whereNotNull('guests.phone')
                ->get(['guests.id', 'guests.phone'])
                ->filter(fn ($guest) => str_contains(GuestIdentity::digits($guest->phone), $digits))
                ->pluck('id'));
        }

        $ids = $ids->unique()->sort()->values()->take(self::SEARCH_LIMIT);

        if ($ids->isEmpty()) {
            return response()->json(['data' => []]);
        }

        $guests = DB::table('guests')
            ->leftJoin('vip_levels', 'vip_levels.id', '=', 'guests.vip_level_id')
            ->whereIn('guests.id', $ids)
            ->orderBy('guests.full_name')
            ->get([
                'guests.id',
                'guests.code',
                'guests.full_name',
                'guests.first_name',
                'guests.last_name',
                'guests.phone',
                'guests.email',
                'guests.vip',
                'vip_levels.name as vip_level',
            ]);

        $stays = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->whereIn('guest_id', $ids)
            ->orderByDesc('check_in_date')
            ->orderByDesc('id')
            ->get(['guest_id', 'code', 'status', 'check_in_date', 'check_out_date', 'check_out_business_date'])
            ->groupBy('guest_id');

        $data = $guests->map(function ($guest) use ($stays) {
            $own = $stays->get($guest->id, collect());
            $latest = $own->first();

            return [
                'id' => (int) $guest->id,
                'code' => (string) $guest->code,
                'name' => (string) ($guest->full_name ?: $guest->first_name),
                'first_name' => (string) $guest->first_name,
                'last_name' => $guest->last_name,
                'phone' => $guest->phone,
                'email' => $guest->email,
                'vip' => (bool) $guest->vip,
                'vip_level' => $guest->vip_level,
                'stays' => $own->count(),
                'upcoming' => $own->whereIn('status', self::UPCOMING)->count(),
                'checked_out' => $own->where('status', 'Checked Out')->count(),
                'last_stay' => $latest === null ? null : [
                    'ref' => (string) $latest->code,
                    'status' => (string) $latest->status,
                    'arrival' => (string) $latest->check_in_date,
                    // The day the guest really left, which can be before the booked departure.
                    'departure' => (string) ($latest->check_out_business_date ?? $latest->check_out_date),
                ],
            ];
        });

        return response()->json(['data' => $data->values()]);
    }

    /**
     * What staff may see of a returning guest before they pick them for a booking: stay counts, the last completed
     * stay and recent special requests. Contact details and amounts are left out on purpose.
     *
     * Only stays at this property count. A guest with no stay here is not found.
     */
    public function bookingHistory(Property $property, int $guest): JsonResponse
    {
        $stays = DB::table('reservations')
            ->join('guests', 'guests.id', '=', 'reservations.guest_id')
            ->where('reservations.property_id', $property->getKey())
            ->where('reservations.guest_id', $guest)
            ->orderByDesc('reservations.check_in_date')
            ->orderByDesc('reservations.id')
            ->get([
                'guests.code as guest_code',
                'guests.vip',
                'reservations.guest_name',
                'reservations.status',
                'reservations.check_in_date',
                'reservations.special_requests',
            ]);

        abort_if($stays->isEmpty(), Response::HTTP_NOT_FOUND);

        $latest = $stays->first();

        $requests = $stays
            ->pluck('special_requests')
            ->filter(fn (?string $text): bool => trim((string) $text) !== '')
            ->unique(fn (string $text): string => mb_strtolower(trim($text)))
            ->take(3)
            ->values()
            ->all();

        $vipLevel = DB::table('guests')
            ->leftJoin('vip_levels', 'vip_levels.id', '=', 'guests.vip_level_id')
            ->where('guests.id', $guest)
            ->value('vip_levels.name');

        return response()->json(['data' => [
            'code' => (string) $latest->guest_code,
            'name' => (string) $latest->guest_name,
            'vip' => (bool) $latest->vip,
            'vip_level' => $vipLevel,
            'counts' => [
                'completed_stays' => $stays->where('status', 'Checked Out')->count(),
                'upcoming' => $stays->whereIn('status', self::UPCOMING)->count(),
                'cancelled' => $stays->where('status', 'Cancelled')->count(),
                'no_show' => $stays->where('status', 'No Show')->count(),
            ],
            'last_completed_stay' => optional($stays->firstWhere('status', 'Checked Out'))->check_in_date,
            'recent_special_requests' => $requests,
        ]]);
    }

    /**
     * The identity a guest's stays are grouped under: the name, plus the email, else the phone digits.
     */
    private function identify(object $row): string
    {
        $name = 'name:'.GuestIdentity::name($row->guest_name);

        $email = mb_strtolower(trim((string) $row->email));
        if ($email !== '') {
            return 'email:'.$email.'|'.$name;
        }

        $phone = GuestIdentity::digits($row->phone);
        if ($phone !== '') {
            return 'phone:'.$phone.'|'.$name;
        }

        return $name;
    }

    /**
     * @return array{id: int, ref: string, guest: string, room: string, arrival: string, departure: string, status: string, total: float, advance: float}
     */
    private function stay(object $row): array
    {
        return [
            'id' => (int) $row->id,
            'ref' => (string) $row->ref,
            'guest' => (string) $row->guest_name,
            'room' => (string) ($row->room_number ?? $row->room_type_name),
            'room_number' => $row->room_number !== null ? (string) $row->room_number : null,
            'arrival' => (string) $row->check_in_date,
            'departure' => (string) $row->check_out_date,
            // The day the guest really left, which can be before the booked departure.
            'left_on' => $row->check_out_business_date ?? null,
            'status' => (string) $row->status,
            'total' => (float) ($row->amount_after_tax ?? 0),
            'advance' => (float) ($row->advance_paid ?? 0),
        ];
    }
}
