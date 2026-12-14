<?php

namespace App\Support\Folio;

use App\Models\Property;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Folio bookkeeping shared by the folio screens and the night audit.
 */
final class Folios
{
    /**
     * Opens a folio for each live booking of the hotel that does not have one yet.
     * With $reservationIds, only those bookings are considered (the night audit passes its active stays).
     *
     * @param  list<int>|null  $reservationIds
     */
    public function openMissing(Property $property, ?array $reservationIds = null): void
    {
        $reservations = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('status', '!=', 'Cancelled')
            ->when($reservationIds !== null, fn (Builder $query) => $query->whereIn('id', $reservationIds ?? []))
            ->whereNotIn('id', DB::table('folios')->whereNotNull('reservation_id')->select('reservation_id'))
            ->get(['id', 'guest_id', 'guest_name']);

        foreach ($reservations as $reservation) {
            DB::transaction(function () use ($reservation, $property): void {
                $folioId = DB::table('folios')->insertGetId([
                    'code' => 'pending-'.Str::uuid(),
                    'property_id' => $property->getKey(),
                    'reservation_id' => $reservation->id,
                    'guest_id' => $reservation->guest_id,
                    'guest_name' => $reservation->guest_name,
                    'bill_to_name' => $reservation->guest_name,
                    'billed_to_guest' => true,
                    'status' => 'Open',
                    'folio_type' => 'Guest',
                    'opened_on' => now(),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                DB::table('folios')->where('id', $folioId)->update([
                    'code' => 'FOLIO-'.now()->format('Y').'-'.str_pad((string) $folioId, 5, '0', STR_PAD_LEFT),
                ]);

                $this->recalculate((int) $folioId);
            });
        }
    }

    /**
     * Brings the folio's totals in line with its ledger rows. The ledger owns the calculation.
     */
    public function recalculate(int $folioId): void
    {
        app(Ledger::class)->recalculate($folioId);
    }
}
