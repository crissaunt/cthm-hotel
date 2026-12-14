<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_profile_role', function (Blueprint $table) {
            $table->foreignId('role_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('role_id')->constrained()->cascadeOnDelete();
            $table->primary(['role_profile_id', 'role_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_profile_role');
    }
};
