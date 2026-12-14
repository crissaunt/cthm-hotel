<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Menu Item Modifier Group (child rows of Menu Item).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/menu_item_modifier_group.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_item_modifier_groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('modifier_group_id')->constrained('menu_modifier_groups');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('menu_item_modifier_groups');
    }
};
