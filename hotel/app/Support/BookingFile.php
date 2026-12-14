<?php

namespace App\Support;

use App\Models\Property;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The administrative file of a booking: whether the details, guest history review, special request review,
 * payment arrangement and guest confirmation are all on record. Completeness is computed from persisted rows only,
 * and an incomplete file is shown to staff, never used to block a stay.
 */
final class BookingFile
{
    public const PAYMENT_ARRANGEMENTS = ['Deposit paid', 'Pay at hotel', 'Bill to company'];

    public const CONFIRMATION_METHODS = ['Phone', 'Email sent by staff', 'In person', 'Printed and handed over'];

    /** Shown on the confirmation document until the property has its own booking conditions. */
    public const DEFAULT_CONDITIONS = 'Rates are per room per night and include the taxes shown. Special requests are subject to availability unless confirmed in writing. Check-in and check-out times apply to all guests.';

    /** Stays that have ended without a guest, so their file is not chased. */
    private const CLOSED_STATUSES = ['Cancelled', 'No Show'];

    /**
     * Collapses spaces and drops blank and repeated lines, so the same request is not written twice.
     */
    public static function normaliseRequests(mixed $text): ?string
    {
        if (! is_string($text)) {
            return null;
        }

        $kept = [];
        $seen = [];

        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $clean = trim((string) preg_replace('/\s+/', ' ', $line));

            if ($clean === '' || isset($seen[mb_strtolower($clean)])) {
                continue;
            }

            $seen[mb_strtolower($clean)] = true;
            $kept[] = $clean;
        }

        return $kept === [] ? null : mb_substr(implode("\n", $kept), 0, 2000);
    }

    /**
     * The reservation rows with the guest's contact and the file fields, for the given ids of one property.
     *
     * @param  list<int>  $reservationIds
     * @return Collection<int, object>
     */
    public static function rows(Property $property, array $reservationIds): Collection
    {
        return DB::table('reservations')
            ->leftJoin('guests', 'guests.id', '=', 'reservations.guest_id')
            ->where('reservations.property_id', $property->getKey())
            ->whereIn('reservations.id', $reservationIds)
            ->get([
                'reservations.id',
                'reservations.code',
                'reservations.status',
                'reservations.check_in_date',
                'reservations.check_out_date',
                'reservations.room_type_id',
                'reservations.rate_plan_id',
                'reservations.adults',
                'reservations.children',
                'reservations.amount_after_tax',
                'reservations.advance_paid',
                'reservations.special_requests',
                'reservations.special_requests_guaranteed',
                'reservations.special_requests_reviewed_at',
                'reservations.guest_history_reviewed_at',
                'reservations.payment_arrangement',
                'guests.phone as guest_phone',
                'guests.email as guest_email',
            ]);
    }

    /**
     * A hash of the booking details the guest was told. A change to any of them needs a new confirmation.
     */
    public static function signature(object $row): string
    {
        return hash('sha256', json_encode([
            'check_in' => (string) $row->check_in_date,
            'check_out' => (string) $row->check_out_date,
            'room_type_id' => (int) $row->room_type_id,
            'rate_plan_id' => $row->rate_plan_id === null ? null : (int) $row->rate_plan_id,
            'adults' => (int) $row->adults,
            'children' => (int) $row->children,
            'amount' => number_format((float) $row->amount_after_tax, 2, '.', ''),
            'special_requests' => self::normaliseRequests($row->special_requests),
            'guaranteed' => (bool) $row->special_requests_guaranteed,
        ], JSON_THROW_ON_ERROR));
    }

    /**
     * Completeness of each reservation's file, keyed by reservation id.
     *
     * @param  list<int>  $reservationIds
     * @return array<int, array{complete: bool, missing: list<string>}>
     */
    public static function forReservations(Property $property, array $reservationIds): array
    {
        if ($reservationIds === []) {
            return [];
        }

        $rows = self::rows($property, $reservationIds);

        $advances = DB::table('folio_payments')
            ->join('folios', 'folios.id', '=', 'folio_payments.folio_id')
            ->whereIn('folios.reservation_id', $reservationIds)
            ->where('folio_payments.payment_kind', 'Advance')
            ->groupBy('folios.reservation_id')
            ->selectRaw('folios.reservation_id, SUM(folio_payments.amount) as paid')
            ->pluck('paid', 'reservation_id');

        $latest = DB::table('reservation_confirmations')
            ->whereIn('reservation_id', $reservationIds)
            ->orderByDesc('confirmed_at')
            ->orderByDesc('id')
            ->get(['reservation_id', 'signature'])
            ->unique('reservation_id')
            ->keyBy('reservation_id');

        $files = [];

        foreach ($rows as $row) {
            $id = (int) $row->id;

            if (in_array($row->status, self::CLOSED_STATUSES, true)) {
                $files[$id] = ['complete' => true, 'missing' => []];

                continue;
            }

            $files[$id] = ['complete' => false, 'missing' => self::missing($row, (float) ($advances[$id] ?? 0), $latest->get($id))];
            $files[$id]['complete'] = $files[$id]['missing'] === [];
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private static function missing(object $row, float $advancePaid, ?object $confirmation): array
    {
        $missing = [];

        if (blank($row->guest_phone) && blank($row->guest_email)) {
            $missing[] = 'contact';
        }

        if ($row->check_in_date === null || $row->check_out_date === null || $row->room_type_id === null || $row->amount_after_tax === null) {
            $missing[] = 'reservation_details';
        }

        if ($row->guest_history_reviewed_at === null) {
            $missing[] = 'guest_history';
        }

        if ($row->special_requests_reviewed_at === null) {
            $missing[] = 'special_requests';
        }

        $paymentRecorded = abs($advancePaid - (float) $row->advance_paid) < 0.01;
        $depositMissing = $row->payment_arrangement === 'Deposit paid' && $advancePaid <= 0;

        if ($row->payment_arrangement === null || $depositMissing || ! $paymentRecorded) {
            $missing[] = 'payment';
        }

        if ($confirmation === null) {
            $missing[] = 'guest_confirmation';
        } elseif ($confirmation->signature !== self::signature($row)) {
            $missing[] = 'reconfirmation';
        }

        return $missing;
    }
}
