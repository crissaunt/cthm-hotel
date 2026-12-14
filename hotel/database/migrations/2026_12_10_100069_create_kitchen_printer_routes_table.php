<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Kitchen Printer Route (child rows of Kitchen Printer).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/kitchen_printer_route.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('kitchen_printer_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('kitchen_printer_id')->constrained('kitchen_printers')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->string('prep_station', 140)->nullable()->comment('one of: Kitchen | Tandoor | Grill | Fryer | Bar');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_printer_routes');
    }
};
