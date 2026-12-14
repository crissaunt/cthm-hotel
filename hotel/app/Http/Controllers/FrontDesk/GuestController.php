<?php

namespace App\Http\Controllers\FrontDesk;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\GuestIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Guest history for one property. Stays are joined when the name matches and so does the email, else the phone.
 * People who only share a phone or an email (family, colleagues) stay apart.
 */
class GuestController extends Controller
{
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
            'arrival' => (string) $row->check_in_date,
            'departure' => (string) $row->check_out_date,
            'status' => (string) $row->status,
            'total' => (float) ($row->amount_after_tax ?? 0),
            'advance' => (float) ($row->advance_paid ?? 0),
        ];
    }
}
