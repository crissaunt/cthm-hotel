<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Travel Agent (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/travel_agent.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('travel_agents', function (Blueprint $table) {
            $table->id();
            $table->string('agent_name')->unique();
            $table->string('agent_type', 140)->nullable()->default('Travel Agent')->comment('one of: Travel Agent | OTA | Tour Operator | Corporate Desk');
            $table->decimal('commission_pct', 9, 4)->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('contact_email')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('travel_agents');
    }
};
