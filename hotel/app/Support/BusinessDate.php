<?php

namespace App\Support;

use App\Models\Property;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The hotel's operating date. Only the night audit (App\Support\NightAudit) calls advance(),
 * so a day cannot be closed without posting its room nights.
 */
final class BusinessDate
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * The open business date. Seeded to today in the property's timezone if unset.
     */
    public function current(Property $property): CarbonImmutable
    {
        if ($property->business_date === null) {
            $property->forceFill([
                'business_date' => CarbonImmutable::now($property->timezone ?: 'UTC')->toDateString(),
            ])->save();
        }

        return CarbonImmutable::instance($property->business_date);
    }

    /**
     * Roll the business date forward one day and audit the change.
     */
    public function advance(Property $property, User $actor): CarbonImmutable
    {
        $from = $this->current($property);
        $to = $from->addDay();

        $property->forceFill(['business_date' => $to->toDateString()])->save();

        $this->audit->record(
            'business_date.advanced',
            $property,
            ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            $property,
            $actor,
        );

        return $to;
    }

    /**
     * The date a transaction should carry. Dates before the business date need business_date.backdate.
     *
     * @throws ValidationException
     */
    public function assertTransactionDate(Property $property, ?string $date, User $user): CarbonImmutable
    {
        $open = $this->current($property);
        $target = $date !== null ? CarbonImmutable::parse($date) : $open;

        if ($target->toDateString() < $open->toDateString() && ! $user->hasPermission('business_date.backdate')) {
            throw ValidationException::withMessages([
                'date' => "Transactions cannot be dated before the business date ({$open->toDateString()}).",
            ]);
        }

        return $target;
    }
}
