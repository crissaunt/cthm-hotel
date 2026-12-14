<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lost And Found Item (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/lost_and_found_item.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lost_and_found_items', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:LF-{#####}');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('item_description');
            $table->string('condition', 140)->nullable()->default('Found')->comment('one of: Found | Missing | Damaged');
            $table->foreignId('found_in_room_id')->nullable()->constrained('rooms')->nullOnDelete();
            $table->date('found_on');
            $table->string('found_by')->nullable();
            $table->string('status', 140)->nullable()->default('In Storage')->comment('one of: In Storage | Returned | Disposed');
            $table->foreignId('guest_id')->nullable()->constrained('guests')->nullOnDelete();
            $table->date('returned_on')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('lost_and_found_items');
    }
};
