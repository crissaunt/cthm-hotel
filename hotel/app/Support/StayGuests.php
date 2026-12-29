<?php

namespace App\Support;

use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Who is staying: the main guest's contact and ID details, and the other people in the room.
 * Saved with the check-in itself, or on their own from the registration card.
 */
final class StayGuests
{
    /** Allowed values, as documented on the guest and occupant columns. */
    private const ID_TYPES = ['Passport', 'Driver\'s License', 'National ID', 'UMID', 'PRC ID', 'Other'];

    /** Children are not asked for an ID. Keep in step with ADULT_AGE in CheckInSidebar.vue. */
    private const ADULT_AGE = 18;

    private const GENDERS = ['Male', 'Female', 'Other'];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  string  $prefix  Where the fields sit in the request, for example "identity.".
     * @return array<string, list<mixed>>
     */
    public static function identityRules(string $prefix = ''): array
    {
        return [
            $prefix.'phone' => ['nullable', 'string', 'max:50'],
            $prefix.'email' => ['nullable', 'email', 'max:255'],
            $prefix.'nationality' => ['nullable', 'string', 'max:100'],
            $prefix.'id_type' => ['nullable', 'string', Rule::in(self::ID_TYPES)],
            $prefix.'id_number' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, list<mixed>>
     */
    public static function occupantRules(string $presence): array
    {
        return [
            'occupants' => [$presence, 'array', 'max:19'],
            'occupants.*.full_name' => ['required', 'string', 'max:255'],
            'occupants.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
            'occupants.*.gender' => ['nullable', 'string', Rule::in(self::GENDERS)],
            'occupants.*.nationality' => ['nullable', 'string', 'max:100'],
            'occupants.*.id_type' => ['nullable', 'string', Rule::in(self::ID_TYPES)],
            'occupants.*.id_number' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * The other people named when a stay is booked. Every name is optional, and IDs are taken at check-in.
     *
     * @return array<string, list<mixed>>
     */
    public static function bookingRules(): array
    {
        return [
            'nationality' => ['nullable', 'string', 'max:100'],
            'occupants' => ['sometimes', 'array', 'max:19'],
            'occupants.*.full_name' => ['required', 'string', 'max:255'],
            'occupants.*.age' => ['nullable', 'integer', 'min:0', 'max:120'],
        ];
    }

    /**
     * Saves the people named with a new booking, for check-in to fill in. Call inside the booking transaction.
     *
     * @param  array<string, mixed>  $validated  Booking fields that have passed the booking validation.
     */
    public function saveBooked(int $reservationId, array $validated): void
    {
        $occupants = $validated['occupants'] ?? [];

        if ($occupants === []) {
            return;
        }

        if (count($occupants) + 1 > (int) $validated['adults'] + (int) ($validated['children'] ?? 0)) {
            throw ValidationException::withMessages(['occupants' => 'There are more names than people on this booking. Raise the number of adults or children, or remove a name.']);
        }

        $this->saveOccupants((object) ['id' => $reservationId, 'room_type_id' => (int) $validated['room_type_id']], $occupants);
    }

    /**
     * @param  object  $stay  With id, code and guest_id.
     * @param  array<string, mixed>  $identity
     */
    public function saveIdentity(Property $property, object $stay, array $identity): void
    {
        if ($stay->guest_id === null) {
            throw ValidationException::withMessages(['guest' => 'This booking has no guest record.']);
        }

        DB::table('guests')->where('id', $stay->guest_id)->update([
            'phone' => $identity['phone'] ?? null,
            'email' => isset($identity['email']) ? mb_strtolower($identity['email']) : null,
            'nationality' => $identity['nationality'] ?? null,
            'id_type' => $identity['id_type'] ?? null,
            'id_number' => $identity['id_number'] ?? null,
            'updated_at' => now(),
        ]);

        $this->audit->record('guest.identity_updated', null, ['code' => $stay->code], $property);
    }

    /** An adult booked for the room who is not on the list, or is on it without an ID. */
    public static function othersWithoutId(object $stay): bool
    {
        $others = DB::table('stay_occupants')->where('reservation_id', $stay->id)->get(['age', 'id_number']);

        $adults = $others->filter(fn (object $other): bool => $other->age === null || (int) $other->age >= self::ADULT_AGE);

        return $adults->count() + 1 < (int) $stay->adults
            || $adults->contains(fn (object $other): bool => blank($other->id_number));
    }

    /**
     * Replaces the other people in the room. Each one is a row in stay_occupants.
     *
     * @param  object  $stay  With id and room_type_id.
     * @param  list<array<string, mixed>>  $occupants
     */
    public function saveOccupants(object $stay, array $occupants): void
    {
        $capacity = RoomCapacity::of((int) $stay->room_type_id);

        // The main guest is not on this list but takes a place in the room.
        if ($capacity !== null && count($occupants) + 1 > $capacity) {
            throw ValidationException::withMessages(['occupants' => "This room holds up to {$capacity} people, counting the main guest."]);
        }

        DB::transaction(function () use ($stay, $occupants): void {
            DB::table('stay_occupants')->where('reservation_id', $stay->id)->delete();

            $occupants = array_values($occupants);
            $now = now();

            DB::table('stay_occupants')->insert(array_map(fn (array $occupant, int $index): array => [
                'reservation_id' => $stay->id,
                'idx' => $index,
                'full_name' => trim($occupant['full_name']),
                'age' => $occupant['age'] ?? null,
                'gender' => $occupant['gender'] ?? null,
                'nationality' => $occupant['nationality'] ?? null,
                'id_type' => $occupant['id_type'] ?? null,
                'id_number' => $occupant['id_number'] ?? null,
                'created_at' => $now,
                'updated_at' => $now,
            ], $occupants, array_keys($occupants)));
        });
    }
}
