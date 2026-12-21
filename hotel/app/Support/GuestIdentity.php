<?php

namespace App\Support;

use App\Models\Property;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * How a returning guest is recognised. A phone number alone is not enough, since family members and
 * colleagues share one: the same guest needs the same phone (or email) and the same name.
 */
final class GuestIdentity
{
    public static function digits(?string $phone): string
    {
        return (string) preg_replace('/\D+/', '', (string) $phone);
    }

    public static function name(?string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/', ' ', trim((string) $name)));
    }

    /**
     * The name fields of a booking request, tidied. The desk sends a first and a last name, and the full name is made from
     * them. A caller that sends only guest_name keeps working.
     *
     * @return array{first_name: ?string, last_name: ?string, guest_name: ?string}
     */
    public static function nameFields(Request $request): array
    {
        $tidy = fn (string $field): ?string => is_string($request->input($field))
            ? (trim((string) preg_replace('/\s+/', ' ', $request->input($field))) ?: null)
            : null;
        $first = $tidy('first_name');
        $last = $tidy('last_name');

        return [
            'first_name' => $first,
            'last_name' => $last,
            'guest_name' => $first === null ? $tidy('guest_name') : trim($first.' '.$last),
        ];
    }

    /**
     * Guests who stayed at this property under the given phone number, newest first, one row per name.
     *
     * @return list<array{id: int, code: string, name: string, first_name: string, last_name: ?string, phone: string, email: ?string}>
     */
    public static function byPhone(Property $property, ?string $phone): array
    {
        $digits = self::digits($phone);

        if (strlen($digits) < 6) {
            return [];
        }

        $found = [];

        $rows = DB::table('guests')
            ->join('reservations', 'reservations.guest_id', '=', 'guests.id')
            ->where('reservations.property_id', $property->getKey())
            ->whereNotNull('guests.phone')
            ->orderByDesc('guests.id')
            ->distinct()
            ->get(['guests.id', 'guests.code', 'guests.full_name', 'guests.first_name', 'guests.last_name', 'guests.phone', 'guests.email']);

        foreach ($rows as $row) {
            if (self::digits($row->phone) !== $digits) {
                continue;
            }

            $name = (string) ($row->full_name ?: $row->first_name);
            $found[self::name($name)] ??= [
                'id' => (int) $row->id,
                'code' => (string) $row->code,
                'name' => $name,
                'first_name' => (string) $row->first_name,
                'last_name' => $row->last_name,
                'phone' => (string) $row->phone,
                'email' => $row->email,
            ];
        }

        return array_values($found);
    }

    /**
     * The existing guest with this phone and this name, if there is one.
     */
    public static function match(Property $property, ?string $phone, string $name): ?int
    {
        $wanted = self::name($name);

        foreach (self::byPhone($property, $phone) as $guest) {
            if (self::name($guest['name']) === $wanted) {
                return $guest['id'];
            }
        }

        return null;
    }
}
