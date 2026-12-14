<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Property (table).
 * Ported from Kamra PMS doctype kamra/kamra/doctype/property.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('properties', function (Blueprint $table) {
            $table->id();
            $table->string('property_name')->unique();
            $table->string('legal_name')->nullable();
            $table->string('short_code')->nullable()->unique();
            $table->string('property_kind', 140)->nullable()->default('Hotel')->comment('one of: Hotel | Short Term Rental');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('website')->nullable();
            $table->string('address_line')->nullable();
            $table->string('city')->nullable();
            $table->string('state')->nullable();
            $table->string('country')->nullable()->default('India');
            $table->string('pincode')->nullable();
            $table->string('timezone')->nullable()->default('Asia/Kolkata');
            $table->string('currency', 3)->nullable()->default('INR')->comment('Currency name');
            $table->time('checkin_time')->nullable()->default('14:00:00');
            $table->time('checkout_time')->nullable()->default('11:00:00');
            $table->boolean('auto_check_in')->default(false);
            $table->boolean('auto_check_out')->default(false);
            $table->integer('minimum_nights')->nullable()->default(1);
            $table->string('booking_mode', 140)->nullable()->default('Instant')->comment('one of: Instant | Request to Book');
            $table->integer('hold_minutes')->nullable()->default(120);
            $table->decimal('security_deposit_amount', 18, 2)->nullable()->default(5000);
            $table->decimal('cleaning_fee', 18, 2)->nullable()->default(0);
            $table->boolean('cleaning_fee_taxable')->default(true);
            $table->string('room_levy_label')->nullable();
            $table->decimal('room_levy_percent', 9, 4)->nullable()->default(0);
            $table->string('room_levy_basis', 140)->nullable()->default('Percent of room rate')->comment('one of: Percent of room rate | Per person per night | Per night');
            $table->decimal('room_levy_amount', 18, 2)->nullable();
            $table->integer('room_levy_max_nights')->nullable();
            $table->boolean('room_levy_children_exempt')->default(false);
            $table->integer('room_levy_child_exempt_age')->nullable()->default(0);
            $table->boolean('room_levy_taxable')->default(true);
            $table->boolean('rates_include_levy')->default(false);
            $table->boolean('levy_room_only')->default(true);
            $table->boolean('whole_price_follows_dates')->default(true);
            $table->string('default_company_billing', 140)->nullable()->default('Room and F&B (liquor to guest)')->comment('one of: Room and F&B (liquor to guest) | Room only | Everything except liquor | Nothing (guest pays unless rules say so)');
            $table->text('access_instructions')->nullable();
            $table->boolean('require_precheckin_for_access')->default(false);
            $table->time('hourly_view_start')->nullable()->default('06:00:00');
            $table->time('hourly_view_end')->nullable()->default('23:00:00');
            $table->boolean('auto_send_checkin_links')->default(false);
            $table->string('gstin')->nullable();
            $table->string('permit_id')->nullable();
            $table->text('invoice_footer')->nullable();
            $table->boolean('disabled')->default(false);
            $table->string('locale')->nullable()->default('en-IN');
            $table->string('gst_mode', 140)->nullable()->default('Slab')->comment('one of: Slab | Fixed');
            $table->decimal('gst_slab_threshold', 18, 2)->nullable()->default(7500);
            $table->decimal('gst_rate_low', 9, 4)->nullable()->default(5);
            $table->decimal('gst_rate_high', 9, 4)->nullable()->default(18);
            $table->boolean('rates_include_tax')->default(false);
            $table->text('enabled_modules')->nullable();
            $table->boolean('booking_engine_enabled')->default(true);
            $table->string('booking_payment_mode', 140)->nullable()->default('Pay at hotel')->comment('one of: Pay at hotel | Advance percent | Registration fee | Full online');
            $table->decimal('advance_percent', 9, 4)->nullable();
            $table->decimal('registration_fee', 18, 2)->nullable();
            $table->boolean('require_cashier_pin')->default(false);
            $table->decimal('petty_cash_float', 18, 2)->nullable()->default(0);
            $table->date('business_date')->nullable();
            $table->text('showcase_description')->nullable();
            $table->string('hero_image', 2048)->nullable()->comment('file path');
            $table->string('star_category', 140)->nullable()->comment('one of: 1 Star | 2 Star | 3 Star | 4 Star | 5 Star | Boutique | Homestay');
            $table->string('google_reviews_url')->nullable();
            $table->string('tripadvisor_url')->nullable();
            $table->text('property_amenities')->nullable();
            $table->string('logo_url', 2048)->nullable()->comment('file path');
            $table->string('brand_accent')->nullable()->default('#0f6b54');
            $table->string('id_retention', 140)->nullable()->default('Verify & Discard')->comment('one of: Store | Verify & Discard');
            $table->integer('guest_retention_months')->nullable()->default(36);
            $table->integer('message_retention_days')->nullable()->default(90);
            $table->string('privacy_contact')->nullable();
            $table->text('sell_message')->nullable();
            $table->integer('free_cancel_days')->nullable()->default(1);
            $table->string('cancellation_fee', 140)->nullable()->default('First Night')->comment('one of: None | First Night | Full Stay');
            $table->string('no_show_charge', 140)->nullable()->default('First Night')->comment('one of: None | First Night | Full Stay');
            $table->string('no_show_timing', 140)->nullable()->default('At audit for arrival date')->comment('one of: At audit for arrival date | One day later');
            $table->boolean('protect_late_arrivals')->default(true);
            $table->boolean('waive_no_show_fee_for_ota')->default(true);
            $table->string('no_show_credit_default', 140)->nullable()->default('Refund')->comment('one of: Refund | Keep as forfeited deposit');
            $table->time('non_guaranteed_release_time')->nullable();
            $table->decimal('deposit_pct', 9, 4)->nullable()->default(0);
            $table->text('driving_directions')->nullable();
            $table->decimal('latitude', 18, 6)->nullable();
            $table->decimal('longitude', 18, 6)->nullable();
            $table->text('house_rules')->nullable();
            $table->text('pets_policy')->nullable();
            $table->boolean('pets_allowed')->default(false);
            $table->decimal('pet_charge', 18, 2)->nullable()->default(0);
            $table->string('pet_charge_basis', 140)->nullable()->default('Per stay')->comment('one of: Per stay | Per night');
            $table->text('children_policy')->nullable();
            $table->text('extra_bed_policy')->nullable();
            $table->string('meta_title')->nullable();
            $table->text('meta_description')->nullable();
            $table->string('booking_language')->nullable();
            $table->string('og_image', 2048)->nullable()->comment('file path');
            $table->string('page_slug')->nullable();
            $table->string('ga4_measurement_id')->nullable();
            $table->string('meta_pixel_id')->nullable();
            $table->decimal('overbooking_pct', 9, 4)->nullable();
            $table->text('setup_wants')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('properties');
    }
};
