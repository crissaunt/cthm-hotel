<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\Money;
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
        $missing = fn (): Builder => DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('status', '!=', 'Cancelled')
            ->when($reservationIds !== null, fn (Builder $query) => $query->whereIn('id', $reservationIds ?? []))
            ->whereNotIn('id', DB::table('folios')->whereNotNull('reservation_id')->select('reservation_id'));

        $ids = $missing()->orderBy('id')->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($missing, $ids, $property): void {
            // Two people can open the bills at the same moment. The second waits here, then looks again and finds
            // the folios the first one opened, so a booking never gets two.
            DB::table('reservations')->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->pluck('id');

            $reservations = $missing()->whereIn('id', $ids)->orderBy('id')->get(['id', 'guest_id', 'guest_name']);

            if ($reservations->isEmpty()) {
                return;
            }

            $now = now();
            $nothing = Money::decimal(0);

            // A new folio has no charges or payments yet, so every total starts at zero.
            DB::table('folios')->insert($reservations->map(fn (object $reservation): array => [
                'code' => 'pending-'.Str::uuid(),
                'property_id' => $property->getKey(),
                'reservation_id' => $reservation->id,
                'guest_id' => $reservation->guest_id,
                'guest_name' => $reservation->guest_name,
                'bill_to_name' => $reservation->guest_name,
                'billed_to_guest' => true,
                'status' => 'Open',
                'folio_type' => 'Guest',
                'charges_total' => $nothing,
                'tax_total' => $nothing,
                'grand_total' => $nothing,
                'payments_total' => $nothing,
                'balance' => $nothing,
                'opened_on' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());

            // The folio number is made from the id, which only exists after the insert.
            $folioIds = DB::table('folios')
                ->whereIn('reservation_id', $reservations->pluck('id'))
                ->where('code', 'like', 'pending-%')
                ->orderBy('id')
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id);

            $codes = $folioIds->map(fn (int $id): string => "when {$id} then 'FOLIO-{$now->format('Y')}-".str_pad((string) $id, 5, '0', STR_PAD_LEFT)."'")->implode(' ');

            DB::table('folios')->whereIn('id', $folioIds)->update(['code' => DB::raw("case id {$codes} end")]);

            DB::table('reservations')->whereIn('id', $reservations->pluck('id'))->update([
                'advance_paid' => $nothing,
                'updated_at' => $now,
            ]);
        });
    }

    /**
     * Brings the folio's totals in line with its ledger rows. The ledger owns the calculation.
     */
    public function recalculate(int $folioId): void
    {
        app(Ledger::class)->recalculate($folioId);
    }
}
