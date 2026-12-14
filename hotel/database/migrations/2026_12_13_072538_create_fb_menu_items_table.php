<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A dish or drink on the menu. The price is in the property's currency.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('fb_menu_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->foreignId('fb_menu_category_id')->constrained('fb_menu_categories')->cascadeOnDelete();
            $table->string('name');
            $table->decimal('price', 18, 2);
            $table->string('image_url')->nullable();
            $table->boolean('is_available')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('fb_menu_items');
    }
};
