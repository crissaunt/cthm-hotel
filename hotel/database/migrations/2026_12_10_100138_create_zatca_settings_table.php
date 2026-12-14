<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ZATCA Settings (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/zatca_settings.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('zatca_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('property_id')->constrained('properties');
            $table->boolean('enabled')->default(true);
            $table->string('environment', 140)->nullable()->default('Sandbox')->comment('one of: Sandbox | Simulation | Production');
            $table->string('seller_name')->nullable();
            $table->string('vat_number')->nullable();
            $table->string('cr_number')->nullable();
            $table->string('building_number')->nullable();
            $table->string('street_name')->nullable();
            $table->string('district')->nullable();
            $table->string('city_name')->nullable();
            $table->string('postal_code')->nullable();
            $table->string('additional_number')->nullable();
            $table->string('onboarding_status', 140)->nullable()->default('Not onboarded')->comment('one of: Not onboarded | Compliance CSID | Production CSID');
            $table->string('egs_serial')->nullable();
            $table->longText('csid_certificate')->nullable();
            $table->text('csid_secret')->nullable()->comment('secret: store with the \'encrypted\' cast');
            $table->text('private_key')->nullable()->comment('secret: store with the \'encrypted\' cast');
            $table->integer('last_icv')->nullable()->default(0);
            $table->text('last_invoice_hash')->nullable();
            $table->timestamps();
            $table->unique(['property_id']);  // Kamra names it ZATCA-{property}
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zatca_settings');
    }
};
