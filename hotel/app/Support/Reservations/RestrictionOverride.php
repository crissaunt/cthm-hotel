<?php

namespace App\Support\Reservations;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Decides whether a stay that breaks rate restrictions may be saved, and keeps who allowed it and why.
 * It covers rate restrictions only: it never gives a room that is not free.
 */
final class RestrictionOverride
{
    /** Validation of restriction_override_reason, wherever a booking is saved. */
    public const RULES = ['nullable', 'string', 'max:255'];

    public function __construct(
        private readonly History $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * True when an override is in use, so the caller records it once the booking is saved.
     *
     * @param  list<array{rule_id: int, rule: string, type: string, date: string, message: string}>  $broken
     */
    public function authorise(array $broken, ?string $reason, ?User $user): bool
    {
        $given = trim((string) $reason) !== '';

        abort_if(
            $given && ! $user?->hasPermission('reservations.override_restrictions'),
            Response::HTTP_FORBIDDEN,
            'Only a manager can take a booking that breaks a rate restriction.',
        );

        if ($broken !== [] && ! $given) {
            throw ValidationException::withMessages(['rate_restrictions' => implode(' ', array_column($broken, 'message'))]);
        }

        return $broken !== [];
    }

    /**
     * Call inside the transaction that saves the booking.
     *
     * @param  list<array{rule_id: int, rule: string, type: string, date: string, message: string}>  $broken
     */
    public function record(Property $property, int $reservationId, array $broken, string $reason, ?User $user): void
    {
        $this->recordMany($property, [$reservationId => $broken], $reason, $user);
    }

    /**
     * The same for every room of a group, written together.
     *
     * @param  array<int, list<array{rule_id: int, rule: string, type: string, date: string, message: string}>>  $brokenById  by reservation id
     */
    public function recordMany(Property $property, array $brokenById, string $reason, ?User $user): void
    {
        $messages = array_map(fn (array $broken): array => array_column($broken, 'message'), $brokenById);
        $codes = DB::table('reservations')->whereIn('id', array_keys($brokenById))->pluck('code', 'id');

        $this->history->recordMany($property, 'restriction_overridden', array_map(fn (array $rules): array => [
            'reason' => trim($reason),
            'user_id' => $user?->getKey(),
            'related' => ['rules' => $rules],
        ], $messages));

        $this->audit->recordMany('reservation.restriction_overridden', array_map(fn (int $id): array => [
            'code' => $codes->get($id),
            'reason' => trim($reason),
            'rules' => $messages[$id],
        ], array_keys($messages)), $property, $user);
    }
}
