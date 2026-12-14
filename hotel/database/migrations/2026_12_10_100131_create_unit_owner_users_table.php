<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Unit Owner User (child rows of Unit Owner).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/unit_owner_user.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('unit_owner_users', function (Blueprint $table) {
            $table->id();
            $table->foreignId('unit_owner_id')->constrained('unit_owners')->cascadeOnDelete();
            $table->unsignedInteger('idx')->default(0)->comment('row order within the parent');
            $table->foreignId('user_id')->constrained('users');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('unit_owner_users');
    }
};
