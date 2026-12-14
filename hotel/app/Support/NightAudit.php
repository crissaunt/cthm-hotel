<?php

namespace App\Support;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Folio\Folios;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Night audit: posts the room night of every guest in house, then rolls the business date forward.
 * This is the only way to close a business day, so no shortcut can skip the room nights or the departure check.
 */
final class NightAudit
{
    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly AuditLogger $audit,
        private readonly Folios $folios,
    ) {}

    /**
     * Closes the open business date. Refused while a guest due to leave is still checked in.
     *
     * @return array{closed_date: string, next_business_date: string, room_nights: int, room_nights_total: float, journal: list<array<string, mixed>>, totals: array{debit: float, credit: float}}
     */
    public function close(Property $property, User $user): array
    {
        return DB::transaction(function () use ($property, $user): array {
            // Serialises audits for this property, so one date cannot be closed twice.
            Property::query()->whereKey($property->getKey())->lockForUpdate()->first();

            $date = $this->businessDate->current($property)->toDateString();

            $departing = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->where('status', 'Checked In')
                ->where('check_out_date', '<=', $date)
                ->count();

            if ($departing > 0) {
                throw ValidationException::withMessages([
                    'departures' => "{$departing} departing guest(s) are still checked in. Check them out before closing the day.",
                ]);
            }

            $this->folios->openMissing($property);

            $postedNights = 0;
            $postedTotal = 0.0;

            $stays = DB::table('reservations')
                ->where('property_id', $property->getKey())
                ->where('status', 'Checked In')
                ->where('check_in_date', '<=', $date)
                ->where('check_out_date', '>', $date)
                ->get(['id', 'nights', 'check_in_date', 'check_out_date', 'amount_before_tax', 'tax_amount']);

            foreach ($stays as $stay) {
                $folio = DB::table('folios')->where('reservation_id', $stay->id)->first(['id']);
                $key = "room-night:{$stay->id}:{$date}";

                if ($folio === null || DB::table('folio_charges')->where('idempotency_key', $key)->exists()) {
                    continue;
                }

                $nights = max((int) $stay->nights, 1);
                $amount = round((float) $stay->amount_before_tax / $nights, 2);
                $tax = round((float) $stay->tax_amount / $nights, 2);
                $total = round($amount + $tax, 2);

                DB::table('folio_charges')->insert([
                    'folio_id' => $folio->id,
                    'posting_date' => $date,
                    'stay_date' => $date,
                    'charge_type' => 'Room',
                    'description' => 'Room night · '.$date,
                    'qty' => 1,
                    'rate' => $amount,
                    'amount' => $amount,
                    'gst_amount' => $tax,
                    'total' => $total,
                    'auto_posted' => true,
                    'idempotency_key' => $key,
                    'reservation_id' => $stay->id,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                $this->folios->recalculate((int) $folio->id);
                $postedNights++;
                $postedTotal += $total;
            }

            $next = $this->businessDate->advance($property, $user);

            $journal = $this->journal($property, $date);

            $this->audit->record('night_audit.closed', null, [
                'business_date' => $date,
                'next_business_date' => $next->toDateString(),
                'room_nights' => $postedNights,
                'room_nights_total' => round($postedTotal, 2),
            ], $property, $user);

            return [
                'closed_date' => $date,
                'next_business_date' => $next->toDateString(),
                'room_nights' => $postedNights,
                'room_nights_total' => round($postedTotal, 2),
                'journal' => $journal['rows'],
                'totals' => $journal['totals'],
            ];
        });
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

        $rows = [];

        foreach ($charges as $charge) {
            $rows[] = [
                'time' => substr((string) $charge->created_at, 11, 5),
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
                'time' => substr((string) $payment->created_at, 11, 5),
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
