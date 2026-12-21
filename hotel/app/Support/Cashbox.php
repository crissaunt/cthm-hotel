<?php

namespace App\Support;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The front desk's cashbox: one per hotel, shared by the shift. Staff count the starting cash to open it, every cash
 * payment, deposit, refund and correction is added as it is posted, and staff count the box again to close it.
 *
 * Cash posted while the cashbox is closed is not refused and not listed: the count that opens the next shift includes it.
 * Postings hold the shared property lock and opening or closing takes the exclusive one, so no cash slips past a count.
 */
final class Cashbox
{
    public function __construct(private readonly BusinessDate $businessDate, private readonly AuditLogger $audit) {}

    public static function current(int $propertyId): ?object
    {
        return DB::table('cashier_sessions')->where('property_id', $propertyId)->where('status', 'Open')->orderByDesc('id')->first();
    }

    /**
     * Adds a cash movement to the open cashbox. Called by the folio and deposit ledgers inside their own transaction.
     *
     * @param  int  $signedCents  Positive puts cash in the box, negative takes it out.
     */
    public static function record(int $propertyId, int $signedCents, string $what, string $businessDate, ?int $folioId, ?int $userId): void
    {
        $session = $signedCents === 0 ? null : self::current($propertyId);

        if ($session === null) {
            return;
        }

        DB::table('cashier_transactions')->insert([
            'session_id' => $session->id,
            'property_id' => $propertyId,
            'kind' => $signedCents > 0 ? 'Payment' : 'Refund',
            'mode' => 'Cash',
            'amount' => Money::decimal($signedCents),
            'business_date' => $businessDate,
            'folio_id' => $folioId,
            'posted_by_id' => $userId ?? $session->user_id,
            'posted_at' => now(),
            'notes' => $what,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function open(Property $property, int $startingCents, User $user): void
    {
        DB::transaction(function () use ($property, $startingCents, $user): void {
            $date = $this->businessDate->lockForClose($property)->toDateString();

            if (self::current((int) $property->getKey()) !== null) {
                throw ValidationException::withMessages(['opening_cash' => 'The cashbox is already open.']);
            }

            DB::table('cashier_sessions')->insert([
                'property_id' => $property->getKey(),
                'cashier_id' => $this->cashierFor($property, $user),
                'user_id' => $user->getKey(),
                'business_date' => $date,
                'status' => 'Open',
                'opening_float' => Money::decimal($startingCents),
                'opened_at' => now(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record('cashbox.opened', null, ['opening_cash' => Money::decimal($startingCents)], $property);
        });
    }

    /**
     * @param  int  $expectedCents  What the screen showed when staff counted. Cash posted since then refuses the close.
     */
    public function close(Property $property, int $sessionId, int $countedCents, int $expectedCents, ?string $note, User $user): void
    {
        DB::transaction(function () use ($property, $sessionId, $countedCents, $expectedCents, $note, $user): void {
            $this->businessDate->lockForClose($property);
            $session = self::current((int) $property->getKey());

            if ($session === null || (int) $session->id !== $sessionId) {
                throw ValidationException::withMessages(['counted_cash' => 'This cashbox is already closed. Reload the page.']);
            }

            $totals = $this->totals($session);

            if ($totals['expected'] !== $expectedCents) {
                throw ValidationException::withMessages(['counted_cash' => 'Cash was added or taken out while you were counting. Check the new total and count again.']);
            }

            $difference = $countedCents - $totals['expected'];

            if ($difference !== 0 && blank($note)) {
                throw ValidationException::withMessages(['note' => 'Say why the count is '.($difference < 0 ? 'short' : 'over').'.']);
            }

            DB::table('cashier_sessions')->where('id', $session->id)->update([
                'status' => 'Closed',
                'system_cash' => Money::decimal($totals['in'] - $totals['out']),
                'expected_cash' => Money::decimal($totals['expected']),
                'counted_cash' => Money::decimal($countedCents),
                'variance' => Money::decimal($difference),
                'close_notes' => $note,
                'closed_at' => now(),
                'closed_by_id' => $user->getKey(),
                'updated_at' => now(),
            ]);
            $this->audit->record('cashbox.closed', null, [
                'expected' => Money::decimal($totals['expected']),
                'counted' => Money::decimal($countedCents),
                'difference' => Money::decimal($difference),
                'note' => $note,
            ], $property);
        });
    }

    /**
     * @return array{in: int, out: int, expected: int} In centavos.
     */
    public function totals(object $session): array
    {
        $in = 0;
        $out = 0;

        foreach (DB::table('cashier_transactions')->where('session_id', $session->id)->pluck('amount') as $amount) {
            $cents = Money::cents($amount);
            $in += max($cents, 0);
            $out += max(-$cents, 0);
        }

        return ['in' => $in, 'out' => $out, 'expected' => Money::cents($session->opening_float ?? 0) + $in - $out];
    }

    /** The sessions table needs a cashier record, so staff get one the first time they open the cashbox. */
    private function cashierFor(Property $property, User $user): int
    {
        $id = DB::table('cashiers')->where('property_id', $property->getKey())->where('user_id', $user->getKey())->value('id');

        return (int) ($id ?? DB::table('cashiers')->insertGetId([
            'cashier_id' => 'CSH-'.Str::uuid(),
            'user_id' => $user->getKey(),
            'property_id' => $property->getKey(),
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }
}
