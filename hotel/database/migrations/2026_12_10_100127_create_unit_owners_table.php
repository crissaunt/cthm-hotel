<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit Owner (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/unit_owner.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_owners', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:OWN-{#####}');
            $table->string('owner_name');
            $table->foreignId('property_id')->constrained('properties');
            $table->string('access', 140)->default('Read only')->comment('one of: Read only | Manage');
            $table->boolean('show_guest_contact')->default(false);
            $table->decimal('commission_percent', 9, 4)->nullable()->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_owners');
    }
};
