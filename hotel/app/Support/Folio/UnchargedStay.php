<?php

namespace App\Support\Folio;

use App\Models\Property;
use App\Support\BusinessDate;
use App\Support\Money;
use App\Support\RoomNight;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A stay that would leave with no room night on its bill. Room nights post when the day is closed, so a guest who
 * checks in and out before that has none. The desk charges the first night here, or a supervisor records why not.
 */
final class UnchargedStay
{
    private const KEY_PREFIX = 'check-out-night:';

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly Ledger $ledger,
        private readonly Folios $folios,
    ) {}

    /**
     * The first night, when the stay has a room price and no room night stands on its bill. Otherwise null.
     *
     * @return array{date: string, amount: float, tax: float, total: float, tax_rate: ?string}|null
     */
    public function nightDue(int $reservationId): ?array
    {
        $stay = DB::table('reservations')->where('id', $reservationId)->first(['id', 'status', 'check_in_date', 'nights', 'amount_before_tax', 'tax_amount']);

        if ($stay === null || $stay->status !== 'Checked In' || self::standing([$reservationId])->exists()) {
            return null;
        }

        $date = substr((string) $stay->check_in_date, 0, 10);
        $night = DB::table('reservation_night_rates')->where('reservation_id', $reservationId)->where('stay_date', $date)->first(['rate', 'gst_rate']);
        $price = RoomNight::nightly($stay, $night);

        // A complimentary stay has no room price, so there is nothing to charge or explain.
        return $price['total'] > 0 ? ['date' => $date, ...$price, 'tax_rate' => $night?->gst_rate] : null;
    }

    /**
     * Posts the first night at its booked price. Call inside a transaction.
     */
    public function charge(Property $property, int $reservationId, ?int $userId): int
    {
        $this->businessDate->lockForPosting($property);
        $this->folios->openMissing($property, [$reservationId]);
        $folio = $this->ledger->lockOpenFolio($property, (int) DB::table('folios')->where('reservation_id', $reservationId)->value('id'));

        // Read after the folio lock, so two clicks cannot both find the night missing.
        $night = $this->nightDue($reservationId);

        if ($night === null) {
            throw ValidationException::withMessages(['room_night' => 'This stay already has a room night on its bill, or has no room price.']);
        }

        // An undone night can be charged again, so each posting has its own key.
        $earlier = DB::table('folio_charges')->where('reservation_id', $reservationId)->where('charge_type', 'Room')->count();
        $net = Money::cents($night['amount']);
        $tax = Money::cents($night['tax']);

        return $this->ledger->postCharge($property, $folio, 'Room', 'Room night · '.$night['date'], $net + $tax, [
            'stay_date' => $night['date'],
            'idempotency_key' => self::KEY_PREFIX.$reservationId.':'.$earlier,
            'user_id' => $userId,
            'fixed_tax' => [
                'rate_micros' => Money::rateMicros($night['tax_rate'] ?? ($net > 0 ? number_format($tax * 100 / $net, 4, '.', '') : '0')),
                'net' => $net,
                'tax' => $tax,
            ],
        ]);
    }

    /**
     * Which of these stays the desk already charged for this night, for guests who then stayed. The night audit must not
     * charge them again.
     *
     * @param  list<int>  $reservationIds
     * @return array<int, true> by reservation id
     */
    public static function chargedAtDesk(array $reservationIds, string $date): array
    {
        return self::standing($reservationIds)
            ->join('folios', 'folios.id', '=', 'folio_charges.folio_id')
            ->where('folio_charges.stay_date', $date)
            ->where('folio_charges.idempotency_key', 'like', self::KEY_PREFIX.'%')
            ->pluck('folios.reservation_id')
            ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
            ->all();
    }

    /**
     * Room nights on the bills of these stays that have not been undone.
     *
     * @param  list<int>  $reservationIds
     */
    private static function standing(array $reservationIds): Builder
    {
        return DB::table('folio_charges')
            ->whereIn('folio_charges.folio_id', DB::table('folios')->whereIn('reservation_id', $reservationIds)->select('id'))
            ->where('folio_charges.charge_type', 'Room')
            ->where(fn (Builder $query) => $query->whereNull('folio_charges.entry_kind')->orWhere('folio_charges.entry_kind', 'Charge'))
            ->whereNull('folio_charges.voided_at')
            ->whereNotExists(fn (Builder $query) => $query->from('folio_charges as undo')->whereColumn('undo.reverses_charge_id', 'folio_charges.id'));
    }
}
