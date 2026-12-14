<?php

namespace App\Support\Folio;

use App\Models\Property;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Folio bookkeeping shared by the folio screens and the night audit.
 */
final class Folios
{
    /**
     * Opens a folio for each live booking of the hotel that does not have one yet.
     */
    public function openMissing(Property $property): void
    {
        $reservations = DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('status', '!=', 'Cancelled')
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
     * Brings the folio's totals in line with its charges and payments.
     */
    public function recalculate(int $folioId): void
    {
        $charges = DB::table('folio_charges')
            ->where('folio_id', $folioId)
            ->selectRaw('COALESCE(SUM(amount), 0) as amount, COALESCE(SUM(gst_amount), 0) as tax, COALESCE(SUM(total), 0) as total')
            ->first();

        $paid = (float) DB::table('folio_payments')->where('folio_id', $folioId)->sum('amount');
        $grandTotal = round((float) $charges->total, 2);

        DB::table('folios')->where('id', $folioId)->update([
            'charges_total' => round((float) $charges->amount, 2),
            'tax_total' => round((float) $charges->tax, 2),
            'grand_total' => $grandTotal,
            'payments_total' => round($paid, 2),
            'balance' => round($grandTotal - $paid, 2),
            'updated_at' => now(),
        ]);
    }
}
