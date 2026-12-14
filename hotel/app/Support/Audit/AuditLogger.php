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
        $actor ??= auth()->user();

        return AuditLog::create([
            'event' => $event,
            'user_id' => $actor?->getKey(),
            'property_id' => $property?->getKey(),
            'subject_type' => $subject?->getMorphClass(),
            'subject_id' => $subject?->getKey(),
            'changes' => $this->redact($changes),
            'ip_address' => request()->ip(),
            'user_agent' => mb_substr((string) request()->userAgent(), 0, 255),
            'created_at' => now(),
        ]);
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
