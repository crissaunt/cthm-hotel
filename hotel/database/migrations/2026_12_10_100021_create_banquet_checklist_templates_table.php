<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Banquet Checklist Template (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/banquet_checklist_template.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('banquet_checklist_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('department', 140)->comment('one of: Sales | Finance | Housekeeping | F&B | Engineering | HR');
            $table->string('event_type')->nullable();
            $table->boolean('enabled')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('banquet_checklist_templates');
    }
};
