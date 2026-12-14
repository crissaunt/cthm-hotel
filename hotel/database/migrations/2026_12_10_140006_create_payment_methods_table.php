<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_methods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->string('code', 140);
            $table->string('name');
            $table->string('method_type', 140)->default('Cash')->comment('one of: Cash | Card | Bank Transfer | E-Wallet | Cheque | City Ledger | Other');
            $table->foreignId('transaction_code_id')->nullable()->constrained('transaction_codes')->nullOnDelete();
            $table->boolean('requires_reference')->default(false);
            $table->text('description')->nullable();
            $table->boolean('disabled')->default(false);
            $table->timestamps();
            $table->unique(['property_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_methods');
    }
};
