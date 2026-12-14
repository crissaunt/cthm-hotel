<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The night audit posts one room night per stay per date under this key. The unique index is the database
     * backstop for that check. Nullable keys stay allowed: PostgreSQL and SQLite both let several NULLs coexist.
     */
    public function up(): void
    {
        Schema::table('folio_charges', function (Blueprint $table) {
            $table->unique('idempotency_key');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('folio_charges', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
        });
    }
};
