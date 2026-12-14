<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Append-only: rows are created, never changed or removed.
 */
class AuditLog extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'event', 'user_id', 'property_id', 'subject_type', 'subject_id',
        'changes', 'ip_address', 'user_agent', 'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Audit logs are append-only.'));
        static::deleting(fn () => throw new LogicException('Audit logs are append-only.'));
    }
}
