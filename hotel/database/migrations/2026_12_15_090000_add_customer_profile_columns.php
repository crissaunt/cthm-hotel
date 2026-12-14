<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer profile: title, fax and other contacts, customer type, company and the manual file location on the guest.
 * Stay details: arrival and departure times, special needs, other services and the form of settlement on the reservation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('guests', function (Blueprint $table) {
            $table->string('title', 20)->nullable()->comment('one of: Mr | Mrs | Ms | Dr | Prof | Other');
            $table->string('fax', 50)->nullable();
            $table->text('other_contacts')->nullable()->comment('other contact details, one per line');
            $table->string('customer_type', 140)->nullable()->comment('one of: Individual | Group | Corporate | Government Agency | VIP | Conference Delegate');
            $table->foreignId('company_id')->nullable()->after('customer_type')->constrained('corporate_accounts')->nullOnDelete();
            $table->string('manual_file_location', 255)->nullable()->comment('where the paper file is kept');
        });

        Schema::table('reservations', function (Blueprint $table) {
            $table->time('arrival_time')->nullable();
            $table->time('departure_time')->nullable();
            $table->text('special_needs')->nullable();
            $table->text('other_services')->nullable()->comment('other services the guest will use');
            $table->string('payment_mode', 140)->nullable()->comment('form of settlement');
        });
    }

    public function down(): void
    {
        Schema::table('reservations', function (Blueprint $table) {
            $table->dropColumn(['arrival_time', 'departure_time', 'special_needs', 'other_services', 'payment_mode']);
        });

        Schema::table('guests', function (Blueprint $table) {
            $table->dropConstrainedForeignId('company_id');
            $table->dropColumn(['title', 'fax', 'other_contacts', 'customer_type', 'manual_file_location']);
        });
    }
};
