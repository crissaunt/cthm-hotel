<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Guest (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/guest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('guests', function (Blueprint $table) {
            $table->id();
            $table->string('code', 140)->unique()->comment('document number, Kamra naming: format:G-{#####}');
            $table->string('first_name');
            $table->string('last_name')->nullable();
            $table->string('full_name')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->boolean('vip')->default(false);
            $table->string('id_type')->nullable();
            $table->string('id_number')->nullable();
            $table->string('id_place_of_issue')->nullable();
            $table->date('id_issue_date')->nullable();
            $table->date('id_expiry_date')->nullable();
            $table->string('nationality')->nullable();
            $table->text('guest_notes')->nullable();
            $table->boolean('blacklisted')->default(false);
            $table->text('blacklist_reason')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city')->nullable();
            $table->string('id_file', 2048)->nullable()->comment('file path');
            $table->string('address_proof_file', 2048)->nullable()->comment('file path');
            $table->string('photo', 2048)->nullable()->comment('file path');
            $table->string('visa_type')->nullable();
            $table->string('visa_number')->nullable();
            $table->date('visa_expiry_date')->nullable();
            $table->string('visa_file', 2048)->nullable()->comment('file path');
            $table->string('guest_category', 140)->nullable()->default('Standard')->comment('one of: Standard | VIP | Corporate | Complimentary | Crew');
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 140)->nullable()->comment('one of: Male | Female | Other | Prefer not to say');
            $table->boolean('marketing_consent')->default(false);
            $table->dateTime('marketing_consent_date')->nullable();
            $table->string('marketing_consent_source', 140)->nullable()->comment('one of: Booking Page | Desk | WhatsApp Keyword');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('guests');
    }
};
