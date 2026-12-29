<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\BookingFile;
use App\Support\BulkUpdate;
use App\Support\BusinessDate;
use App\Support\Folio\Payers;
use App\Support\Money;
use App\Support\Pricing\RateEngine;
use App\Support\Pricing\RateRestrictions;
use App\Support\RoomAvailability;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Changes the stay of a booking: dates, room type, guests or rate plan.
 *
 * The desk first asks for a quote, which names the booking's revision, the new total and a token. The change is saved
 * only if, under the exclusive lock, the revision is unchanged, the room is still free and the recomputed quote matches.
 * Payments and deposits are never touched: a higher total leaves a balance, a lower one leaves a credit that is refunded
 * only by recording a refund. For a guest already in house, nights already posted keep their posted price; only the
 * nights not yet posted are priced again. Any change to what the guest was told needs the guest to be told again.
 */
final class Amendments
{
    public const BEFORE_ARRIVAL = ['Requested', 'Held', 'Pending Payment', 'Confirmed'];

    public function __construct(
        private readonly BusinessDate $businessDate,
        private readonly RateEngine $rates,
        private readonly RoomAvailability $availability,
        private readonly DepositRequirement $deposits,
        private readonly History $history,
        private readonly AuditLogger $audit,
        private readonly Payers $payers,
        private readonly RateRestrictions $restrictions,
        private readonly RestrictionOverride $restrictionOverride,
    ) {}

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public function quote(Property $property, int $reservationId, array $changes): array
    {
        $reservation = $this->find($property, $reservationId, false);

        return $this->work($property, $reservation, $changes, $this->businessDate->current($property))['public'];
    }

    /**
     * @param  array<string, mixed>  $changes
     * @param  array{revision: int, expected_total: mixed, quote_token: string, reason: string, requested_by: string, channel: string, note?: ?string, key?: ?string, restriction_override_reason?: ?string}  $input
     * @return array{created: bool, result: array<string, mixed>}
     */
    public function amend(Property $property, int $reservationId, array $changes, array $input, ?User $user): array
    {
        $outcome = DB::transaction(function () use ($property, $reservationId, $changes, $input, $user): array {
            $businessDate = $this->businessDate->lockForClose($property);
            $reservation = $this->find($property, $reservationId, true);
            $key = $input['key'] ?? null;

            if ($key !== null) {
                $done = DB::table('reservation_changes')->where('reservation_id', $reservation->id)->where('action', 'amended')
                    ->whereRaw('CAST(related AS TEXT) LIKE ?', ['%"key":'.json_encode($key).'%'])->first(['id']);

                if ($done !== null) {
                    return ['created' => false, 'reservation' => $reservation, 'work' => null];
                }
            }

            if ((int) $reservation->revision !== (int) $input['revision']) {
                throw ValidationException::withMessages(['revision' => 'Someone else changed this booking after you opened it. Reload it and make the change again.']);
            }

            $work = $this->work($property, $reservation, $changes, $businessDate);
            $public = $work['public'];

            if (! hash_equals($public['quote_token'], (string) $input['quote_token'])
                || Money::cents($input['expected_total']) !== Money::cents($public['proposed']['total'])) {
                throw ValidationException::withMessages(['quote_token' => 'The price or the booking changed since the quote was shown. Check the new quote and confirm again.']);
            }

            if (! $public['available']) {
                throw ValidationException::withMessages(['room_type_id' => 'No room is free for the new dates.']);
            }

            $overrideReason = $input['restriction_override_reason'] ?? null;
            $overridden = $this->restrictionOverride->authorise($work['broken'], $overrideReason, $user);

            $before = clone $reservation;
            $new = $work['new'];

            DB::table('reservations')->where('id', $reservation->id)->update([
                'check_in_date' => $new['check_in_date'],
                'check_out_date' => $new['check_out_date'],
                'room_type_id' => $new['room_type_id'],
                'adults' => $new['adults'],
                'children' => $new['children'],
                'rate_plan_id' => $new['rate_plan_id'],
                'nights' => count($work['nights']),
                'amount_before_tax' => Money::decimal($work['net']),
                'tax_amount' => Money::decimal($work['tax']),
                'amount_after_tax' => Money::decimal($work['net'] + $work['tax']),
                'room_id' => $public['room_unassigned'] ? null : $reservation->room_id,
                'revision' => (int) $reservation->revision + 1,
                'updated_at' => now(),
            ]);

            // Nights already posted keep their rows; every other night takes its new price.
            DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->whereNotIn('stay_date', $work['posted'])->delete();
            DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->where('stay_date', '>=', $new['check_out_date'])->delete();

            $postedIndex = [];
            $newNights = [];

            foreach ($work['nights'] as $index => $night) {
                if ($night['posted']) {
                    $postedIndex[$night['date']] = $index;

                    continue;
                }

                $newNights[] = [
                    'reservation_id' => $reservation->id,
                    'idx' => $index,
                    'stay_date' => $night['date'],
                    'rate' => Money::decimal($night['net']),
                    'gst_rate' => $night['rate'],
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }

            if ($postedIndex !== []) {
                $kept = DB::table('reservation_night_rates')
                    ->where('reservation_id', $reservation->id)
                    ->whereIn('stay_date', array_keys($postedIndex))
                    ->pluck('stay_date', 'id')
                    ->map(fn (mixed $date): array => ['idx' => $postedIndex[substr((string) $date, 0, 10)]])
                    ->all();
                BulkUpdate::byId('reservation_night_rates', ['idx' => 'integer'], $kept);
            }

            DB::table('reservation_night_rates')->insert($newNights);

            $after = DB::table('reservations')->where('id', $reservation->id)->first();

            $this->history->record($property, (int) $reservation->id, 'amended', $before, $after, [
                'requested_by' => $input['requested_by'],
                'channel' => $input['channel'],
                'reason' => $input['reason'],
                'note' => $input['note'] ?? null,
                'user_id' => $user?->getKey(),
                'related' => array_filter([
                    'key' => $key,
                    'revision' => (int) $reservation->revision + 1,
                    'room_unassigned' => $public['room_unassigned'] ?: null,
                    'reconfirmation_required' => $public['reconfirmation_required'] ?: null,
                ], fn ($value): bool => $value !== null),
            ]);

            if ($overridden) {
                $this->restrictionOverride->record($property, (int) $reservation->id, $work['broken'], (string) $overrideReason, $user);
            }

            return ['created' => true, 'reservation' => $after, 'work' => $public, 'before' => $before];
        });

        $reservation = $outcome['reservation'];

        if ($outcome['created']) {
            $this->audit->record('reservation.amended', null, [
                'code' => $reservation->code,
                'before' => History::snapshot($outcome['before']),
                'after' => History::snapshot($reservation),
                'requested_by' => $input['requested_by'],
                'channel' => $input['channel'],
                'reason' => $input['reason'],
            ], $property, $user);
        }

        $folio = DB::table('folios')->where('reservation_id', $reservation->id)->first();

        return ['created' => $outcome['created'], 'result' => [
            'id' => (int) $reservation->id,
            'revision' => (int) $reservation->revision,
            'check_in_date' => (string) $reservation->check_in_date,
            'check_out_date' => (string) $reservation->check_out_date,
            'total' => Money::float(Money::cents($reservation->amount_after_tax)),
            'advance_paid' => Money::float(Money::cents($reservation->advance_paid)),
            'folio_balance' => $folio === null ? null : Money::float(Money::cents($folio->balance)),
            // Money is owed back only when the guest has paid more than the changed stay costs, not merely more than is on the folio.
            'owed_to_guest' => $folio === null ? 0.0 : Money::float(max(0, -$this->payers->leftToPay($folio, $reservation))),
            'reconfirmation_required' => $outcome['work']['reconfirmation_required'] ?? null,
            'room_unassigned' => $outcome['work']['room_unassigned'] ?? null,
        ]];
    }

    /**
     * Works out the amended stay. Shared by the quote and the locked amendment so both reach the same figures.
     *
     * @param  array<string, mixed>  $changes
     * @return array{public: array<string, mixed>, new: array<string, mixed>, nights: list<array{date: string, net: int, tax: int, rate: string, posted: bool, kept: bool}>, posted: list<string>, net: int, tax: int, broken: list<array{rule_id: int, rule: string, type: string, date: string, message: string}>}
     */
    private function work(Property $property, object $reservation, array $changes, CarbonImmutable $businessDate): array
    {
        $inHouse = $reservation->status === 'Checked In';

        if (! $inHouse && ! in_array($reservation->status, self::BEFORE_ARRIVAL, true)) {
            throw ValidationException::withMessages(['status' => "A booking that is {$reservation->status} cannot be changed."]);
        }

        $new = [
            'check_in_date' => (string) ($changes['check_in_date'] ?? $reservation->check_in_date),
            'check_out_date' => (string) ($changes['check_out_date'] ?? $reservation->check_out_date),
            'room_type_id' => (int) ($changes['room_type_id'] ?? $reservation->room_type_id),
            'adults' => (int) ($changes['adults'] ?? $reservation->adults),
            'children' => (int) ($changes['children'] ?? $reservation->children ?? 0),
            'rate_plan_id' => array_key_exists('rate_plan_id', $changes) ? ($changes['rate_plan_id'] === null ? null : (int) $changes['rate_plan_id']) : ($reservation->rate_plan_id === null ? null : (int) $reservation->rate_plan_id),
        ];
        $today = $businessDate->toDateString();

        if ($inHouse) {
            foreach (['check_in_date', 'room_type_id', 'rate_plan_id'] as $field) {
                if ((string) $new[$field] !== (string) ($field === 'check_in_date' ? $reservation->check_in_date : $reservation->{$field})) {
                    throw ValidationException::withMessages([$field => 'The guest is in house: change the departure or the guests here, and the room with a room move.']);
                }
            }
        } elseif ($new['check_in_date'] < $today) {
            throw ValidationException::withMessages(['check_in_date' => 'The arrival cannot be before the business date.']);
        }

        if ($new['check_out_date'] <= $new['check_in_date']) {
            throw ValidationException::withMessages(['check_out_date' => 'The departure must be after the arrival.']);
        }

        $postedRows = $inHouse ? $this->postedNights((int) $reservation->id) : [];
        $posted = array_keys($postedRows);

        if ($inHouse && ($new['check_out_date'] < $today || ($posted !== [] && $new['check_out_date'] <= max($posted)))) {
            throw ValidationException::withMessages(['check_out_date' => 'The departure cannot be before nights already posted or before the business date.']);
        }

        $roomType = DB::table('room_types')->where('property_id', $property->getKey())->where('id', $new['room_type_id'])->first(['id', 'adults_capacity', 'children_capacity']);

        if ($roomType === null) {
            throw ValidationException::withMessages(['room_type_id' => 'Choose a room type of this hotel.']);
        }

        if ($roomType->adults_capacity !== null && $new['adults'] > $roomType->adults_capacity) {
            throw ValidationException::withMessages(['adults' => "This room holds up to {$roomType->adults_capacity} adults."]);
        }

        if ($roomType->children_capacity !== null && $new['children'] > $roomType->children_capacity) {
            throw ValidationException::withMessages(['children' => "This room holds up to {$roomType->children_capacity} children."]);
        }

        $quote = $this->rates->quote($property, $new['room_type_id'], $new['check_in_date'], $new['check_out_date'], max(1, $new['adults']), $new['children'], $new['rate_plan_id']);

        // Nights already posted keep their posted price. When the room type, rate plan and guests are unchanged, nights the
        // guest already booked keep their booked price too, and only added nights take today's price. Any other change
        // prices every night not yet posted again, as a new booking would be.
        $samePricing = $new['room_type_id'] === (int) $reservation->room_type_id
            && $new['rate_plan_id'] === ($reservation->rate_plan_id === null ? null : (int) $reservation->rate_plan_id)
            && $new['adults'] === (int) $reservation->adults
            && $new['children'] === (int) ($reservation->children ?? 0);
        $nights = [];
        $bookedNet = Money::cents($reservation->amount_before_tax ?? 0);
        $evenly = (object) [
            'rate' => Money::decimal(Money::divRound($bookedNet, max(1, (int) $reservation->nights))),
            'gst_rate' => $bookedNet > 0 ? number_format(Money::cents($reservation->tax_amount ?? 0) * 100 / $bookedNet, 4, '.', '') : '0',
        ];
        $stored = DB::table('reservation_night_rates')->where('reservation_id', $reservation->id)->get(['stay_date', 'rate', 'gst_rate'])
            ->keyBy(fn (object $row): string => substr((string) $row->stay_date, 0, 10));

        foreach ($quote['lines'] as $line) {
            $isPosted = isset($postedRows[$line['date']]);
            $booked = isset($stored[$line['date']]) && $stored[$line['date']]->rate !== null ? $stored[$line['date']] : null;

            // Stays booked before nightly rates were stored: a booked night is the stay's total spread evenly, which is
            // also what the night audit posts for them.
            if ($booked === null && $stored->isEmpty() && $line['date'] >= substr((string) $reservation->check_in_date, 0, 10) && $line['date'] < substr((string) $reservation->check_out_date, 0, 10)) {
                $booked = $evenly;
            }

            if ($isPosted) {
                [$net, $rate, $keep] = [$postedRows[$line['date']]['net'], $postedRows[$line['date']]['rate'], true];
            } elseif ($samePricing && $booked !== null) {
                [$net, $rate, $keep] = [Money::cents($booked->rate), (string) ($booked->gst_rate ?? 0), true];
            } else {
                [$net, $rate, $keep] = [Money::cents($line['rate']), (string) $quote['tax_percent'], false];
            }

            $nights[] = ['date' => $line['date'], 'net' => $net, 'tax' => Money::divRound($net * Money::rateMicros($rate), 1_000_000), 'rate' => $rate, 'posted' => $isPosted, 'kept' => $keep];
        }

        $anyKept = in_array(true, array_column($nights, 'kept'), true);

        if ($inHouse || $anyKept) {
            $net = array_sum(array_column($nights, 'net'));
            $tax = array_sum(array_column($nights, 'tax'));
        } else {
            // A stay priced again in full takes the engine's quote exactly, as a new booking does.
            $net = Money::cents($quote['before_tax']);
            $tax = Money::cents($quote['tax']);
        }

        $available = $this->availability->freeRooms($property, $new['room_type_id'], $new['check_in_date'], $new['check_out_date'], (int) $reservation->id) > 0;
        $roomClash = $reservation->room_id !== null && DB::table('reservations')
            ->where('property_id', $property->getKey())
            ->where('room_id', $reservation->room_id)
            ->where('id', '!=', $reservation->id)
            ->whereNotIn('status', RoomAvailability::NOT_HOLDING)
            ->where('check_in_date', '<', $new['check_out_date'])
            ->where('check_out_date', '>', $new['check_in_date'])
            ->exists();

        if ($inHouse && $roomClash) {
            // An in-house guest keeps their room; if it is booked for the new nights the change cannot be made here.
            $available = false;
        }

        // A group is booked with no rate plan, so its rooms follow only the rules for every plan, until one is given a plan.
        $planId = $reservation->group_booking_id === null ? ($quote['rate_plan']['id'] ?? null) : $new['rate_plan_id'];
        $broken = $this->restrictions->brokenByChange($property, $reservation, $new, $planId, $inHouse);

        $roomUnassigned = ! $inHouse && $reservation->room_id !== null && ($roomClash || $new['room_type_id'] !== (int) $reservation->room_type_id);
        $totalCents = $net + $tax;
        $advanceCents = Money::cents($reservation->advance_paid ?? 0);
        $firstNight = $nights === [] ? 0 : $nights[0]['net'] + $nights[0]['tax'];
        $requirement = $this->deposits->for($property, $totalCents, $firstNight);
        $proposedRow = (object) [...(array) $reservation, ...$new, 'amount_after_tax' => Money::decimal($totalCents)];

        $public = [
            'reservation_id' => (int) $reservation->id,
            'revision' => (int) $reservation->revision,
            'status' => (string) $reservation->status,
            'current' => [
                'check_in_date' => (string) $reservation->check_in_date,
                'check_out_date' => (string) $reservation->check_out_date,
                'room_type_id' => (int) $reservation->room_type_id,
                'adults' => (int) $reservation->adults,
                'children' => (int) ($reservation->children ?? 0),
                'rate_plan_id' => $reservation->rate_plan_id === null ? null : (int) $reservation->rate_plan_id,
                'total' => Money::float(Money::cents($reservation->amount_after_tax ?? 0)),
            ],
            'proposed' => [...$new, 'nights' => count($nights), 'before_tax' => Money::float($net), 'tax' => Money::float($tax), 'total' => Money::float($totalCents)],
            'difference' => Money::float($totalCents - Money::cents($reservation->amount_after_tax ?? 0)),
            'nights_kept' => count($posted),
            'nights_at_booked_rate' => count(array_filter($nights, fn (array $night): bool => $night['kept'] && ! $night['posted'])),
            'nights_repriced' => count(array_filter($nights, fn (array $night): bool => ! $night['kept'])),
            'available' => $available,
            'restrictions' => array_column($broken, 'message'),
            'room_unassigned' => $roomUnassigned,
            'advance_paid' => Money::float($advanceCents),
            'deposit_required' => $requirement['required'],
            'deposit_policy' => $requirement['policy'],
            'deposit_note' => $requirement['note'],
            'deposit_shortfall' => $requirement['required'] === null ? null : Money::float(max(0, Money::cents($requirement['required']) - $advanceCents)),
            'overpaid' => Money::float(max(0, $advanceCents - $totalCents)),
            'reconfirmation_required' => BookingFile::signature($proposedRow) !== BookingFile::signature($reservation),
            'business_date' => $businessDate->toDateString(),
        ];
        $public['quote_token'] = hash_hmac('sha256', implode('|', [
            $reservation->id, $reservation->revision, $reservation->status, json_encode($new), $net, $tax, $public['business_date'], $available ? 1 : 0,
        ]), (string) config('app.key'));

        return ['public' => $public, 'new' => $new, 'nights' => $nights, 'posted' => $posted, 'net' => $net, 'tax' => $tax, 'broken' => $broken];
    }

    /**
     * Room nights on the folio that still stand (not voided or reversed), by stay date: the posted price before VAT and
     * the VAT rate it was posted at. These are what the guest was charged, so they are kept as they are.
     *
     * @return array<string, array{net: int, rate: string}>
     */
    private function postedNights(int $reservationId): array
    {
        $folioIds = DB::table('folios')->where('reservation_id', $reservationId)->pluck('id');
        $posted = [];

        $rows = DB::table('folio_charges')
            ->whereIn('folio_id', $folioIds)
            ->where('charge_type', 'Room')
            ->whereNotNull('stay_date')
            ->where(fn ($query) => $query->whereNull('entry_kind')->orWhere('entry_kind', 'Charge'))
            ->whereNull('voided_at')
            ->whereNotExists(fn ($query) => $query->from('folio_charges as undo')->whereColumn('undo.reverses_charge_id', 'folio_charges.id'))
            ->orderBy('id')
            ->get(['stay_date', 'amount', 'gst_rate']);

        foreach ($rows as $row) {
            $date = substr((string) $row->stay_date, 0, 10);
            $posted[$date] = ['net' => ($posted[$date]['net'] ?? 0) + Money::cents($row->amount), 'rate' => (string) ($row->gst_rate ?? 0)];
        }

        ksort($posted);

        return $posted;
    }

    private function find(Property $property, int $reservationId, bool $lock): object
    {
        $query = DB::table('reservations')->where('property_id', $property->getKey())->where('id', $reservationId);
        $reservation = $lock ? $query->lockForUpdate()->first() : $query->first();
        abort_if($reservation === null, Response::HTTP_NOT_FOUND);

        return $reservation;
    }
}
