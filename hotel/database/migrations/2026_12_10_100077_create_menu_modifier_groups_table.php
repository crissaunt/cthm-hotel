<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Modifier Group (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/menu_modifier_group.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:MMG-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('outlet_id')->constrained('pos_outlets');
            $table->string('group_name');
            $table->boolean('required')->default(false);
            $table->boolean('multi')->default(false);
            $table->integer('max_choices')->nullable();
            $table->integer('sort_order')->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_modifier_groups');
    }
};
