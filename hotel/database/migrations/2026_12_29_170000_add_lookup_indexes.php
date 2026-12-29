<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The columns the front desk looks rows up by. A foreign key does not create an index on PostgreSQL, so without
     * these every lookup reads the whole table, and pages get slower as the hotel's history grows.
     */
    private const INDEXES = [
        'folios' => [['reservation_id'], ['property_id']],
        'folio_charges' => [['folio_id', 'charge_type'], ['posting_date']],
        'reservations' => [['property_id', 'status', 'check_in_date'], ['room_id'], ['guest_id']],
        'reservation_night_rates' => [['reservation_id', 'stay_date']],
        'stay_occupants' => [['reservation_id']],
        'stay_instructions' => [['reservation_id']],
        'room_blocks' => [['room_id'], ['property_id', 'block_status']],
        'housekeeping_tasks' => [['room_id']],
        'city_ledger_entries' => [['account_id']],
        'group_room_blocks' => [['group_booking_id']],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes): void {
                foreach ($indexes as $columns) {
                    $blueprint->index($columns);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $indexes) {
            Schema::table($table, function (Blueprint $blueprint) use ($indexes): void {
                foreach ($indexes as $columns) {
                    $blueprint->dropIndex($columns);
                }
            });
        }
    }
};
