<?php

namespace App\Support\Audit;

use App\Models\AuditLog;
use App\Models\Property;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The one way to write an audit entry. Secrets are redacted before storage.
 */
final class AuditLogger
{
    /** @var list<string> */
    private const REDACTED_KEYS = ['password', 'password_confirmation', 'remember_token', 'token'];

    /**
     * @param  array<string, mixed>  $changes  e.g. ['from' => ..., 'to' => ...]
     */
    public function record(
        string $event,
        ?Model $subject = null,
        array $changes = [],
        ?Property $property = null,
        ?User $actor = null,
    ): AuditLog {
        return AuditLog::create($this->entry($event, $subject, $changes, $property, $actor));
    }

    /**
     * One entry per set of changes, written together. For the same event on many records at once.
     *
     * @param  list<array<string, mixed>>  $changesOfEach
     */
    public function recordMany(string $event, array $changesOfEach, ?Property $property = null, ?User $actor = null): void
    {
        // Through the model, so the stored form (JSON, date format) is the same as record() writes.
        AuditLog::query()->insert(array_map(
            fn (array $changes): array => (new AuditLog)->fill($this->entry($event, null, $changes, $property, $actor))->getAttributes(),
            $changesOfEach,
        ));
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function entry(string $event, ?Model $subject, array $changes, ?Property $property, ?User $actor): array
    {
        $actor ??= auth()->user();

        return [
            'event' => $event,
            'user_id' => $actor?->getKey(),
            'property_id' => $property?->getKey(),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'changes' => $this->redact($changes),
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
            'created_at' => now(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (in_array($key, self::REDACTED_KEYS, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
