<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Modifier Option (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/menu_modifier_option.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_modifier_options', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:MMO-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('modifier_group_id')->constrained('menu_modifier_groups');
            $table->string('option_name');
            $table->decimal('price', 18, 2)->nullable()->default(0);
            $table->integer('sort_order')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_modifier_options');
    }
};
