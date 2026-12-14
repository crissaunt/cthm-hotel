<?php

namespace App\Http\Controllers\FoodAndBeverage;

use App\Http\Controllers\Controller;
use App\Models\Property;
use App\Support\Audit\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The kitchen pass: lines sent to the kitchen that have not been marked served yet, grouped into
 * one ticket per check, oldest first. Marking a ticket served takes all of its lines off the screen.
 */
class KitchenDisplayController extends Controller
{
    public const STATIONS = ['Kitchen', 'Tandoor', 'Grill', 'Fryer', 'Bar'];

    public function __construct(private readonly AuditLogger $audit) {}

    public function tickets(Request $request, Property $property): JsonResponse
    {
        $validated = $request->validate([
            'outlet_id' => ['nullable', 'integer', Rule::exists('fb_outlets', 'id')->where('property_id', $property->getKey())],
            'station' => ['nullable', Rule::in(self::STATIONS)],
        ]);

        $rows = DB::table('fb_check_items')
            ->join('fb_checks', 'fb_checks.id', '=', 'fb_check_items.fb_check_id')
            ->join('fb_outlets', 'fb_outlets.id', '=', 'fb_checks.fb_outlet_id')
            ->join('fb_menu_items', 'fb_menu_items.id', '=', 'fb_check_items.fb_menu_item_id')
            ->where('fb_checks.property_id', $property->getKey())
            ->whereNotNull('fb_check_items.kot_sent_at')
            ->whereNull('fb_check_items.served_at')
            ->when($validated['outlet_id'] ?? null, fn ($query, $outletId) => $query->where('fb_checks.fb_outlet_id', $outletId))
            ->when($validated['station'] ?? null, fn ($query, $station) => $query->where('fb_menu_items.station', $station))
            ->orderBy('fb_check_items.kot_sent_at')
            ->orderBy('fb_check_items.id')
            ->get([
                'fb_check_items.id',
                'fb_check_items.fb_check_id',
                'fb_check_items.item_name',
                'fb_check_items.quantity',
                'fb_check_items.kot_sent_at',
                'fb_menu_items.station',
                'fb_checks.code',
                'fb_checks.service',
                'fb_checks.table_label',
                'fb_outlets.name as outlet_name',
            ]);

        $tickets = [];
        foreach ($rows as $row) {
            $tickets[$row->fb_check_id] ??= [
                'check_id' => (int) $row->fb_check_id,
                'code' => (string) $row->code,
                'outlet' => (string) $row->outlet_name,
                'service' => (string) $row->service,
                'table_label' => $row->table_label,
                'sent_at' => (string) $row->kot_sent_at,
                'lines' => [],
            ];
            $tickets[$row->fb_check_id]['lines'][] = [
                'id' => (int) $row->id,
                'name' => (string) $row->item_name,
                'quantity' => (int) $row->quantity,
                'station' => (string) $row->station,
            ];
        }

        return response()->json(['data' => [
            'tickets' => array_values($tickets),
            'stations' => self::STATIONS,
        ]]);
    }

    /**
     * Marks every line of a ticket that the kitchen has sent and not yet served as served.
     */
    public function serve(Request $request, Property $property, int $check): JsonResponse
    {
        $record = DB::table('fb_checks')->where('property_id', $property->getKey())->where('id', $check)->first();
        abort_if($record === null, Response::HTTP_NOT_FOUND);

        $served = DB::table('fb_check_items')
            ->where('fb_check_id', $check)
            ->whereNotNull('kot_sent_at')
            ->whereNull('served_at')
            ->update(['served_at' => now(), 'updated_at' => now()]);
        abort_if($served === 0, Response::HTTP_UNPROCESSABLE_ENTITY, 'Nothing is waiting on this ticket.');

        $this->audit->record('fb.ticket_served', null, ['check' => $record->code, 'lines' => $served], $property, $request->user());

        return response()->json(['data' => ['served' => $served]]);
    }
}
