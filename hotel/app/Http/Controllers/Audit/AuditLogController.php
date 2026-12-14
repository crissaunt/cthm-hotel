<?php

namespace App\Http\Controllers\Audit;

use App\Http\Controllers\Controller;
use App\Http\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AuditLogController extends Controller
{
    /**
     * Newest first. Filters: event, user_id, property_id, from, to (dates, inclusive).
     * Users without properties.access_all only see entries for their assigned properties.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'event' => ['sometimes', 'string', 'max:100'],
            'user_id' => ['sometimes', 'integer', 'exists:users,id'],
            'property_id' => ['sometimes', 'integer', 'exists:properties,id'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $scoped = ! $user->hasPermission('properties.access_all');

        $logs = AuditLog::query()
            ->when($scoped, fn ($q) => $q->whereIn('property_id', $user->properties()->pluck('properties.id')))
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->string('event')->toString()))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->when($request->filled('property_id'), fn ($q) => $q->where('property_id', $request->integer('property_id')))
            ->when($request->filled('from'), fn ($q) => $q->where('created_at', '>=', $request->date('from')->startOfDay()))
            ->when($request->filled('to'), fn ($q) => $q->where('created_at', '<=', $request->date('to')->endOfDay()))
            ->latest('id')
            ->paginate(50);

        return AuditLogResource::collection($logs);
    }
}
