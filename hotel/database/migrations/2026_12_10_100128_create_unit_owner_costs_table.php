<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit Owner Cost (child rows of Unit Owner).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/unit_owner_cost.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_owner_costs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_owner_id')->constrained('unit_owners')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->date('posting_date');
            $table->foreignId('room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->string('description');
            $table->decimal('amount', 18, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_owner_costs');
    }
};
