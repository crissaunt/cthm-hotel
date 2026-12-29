<?php

namespace App\Support\Config;

use App\Models\BookingSource;
use App\Models\CancellationTier;
use App\Models\DepositPolicy;
use App\Models\Floor;
use App\Models\MarketSegment;
use App\Models\PaymentMethod;
use App\Models\RateCode;
use App\Models\RatePlan;
use App\Models\RateRestriction;
use App\Models\Room;
use App\Models\RoomFeature;
use App\Models\RoomType;
use App\Models\Season;
use App\Models\TransactionCode;
use App\Models\VipLevel;

/**
 * Every kind of hotel configuration, in menu order. The API, validation and the
 * frontend forms are all driven from these definitions.
 *
 * room_type_features is managed through the "Features" field on room types.
 * Rate seasons use Kamra's seasons table; cancellation policies use cancellation_tiers.
 */
final class ConfigRegistry
{
    /** Comma-separated weekdays, such as "Fri,Sat" or "friday, saturday". */
    private const WEEKDAYS = '/^\s*(mon(day)?|tue(sday)?|wed(nesday)?|thu(rsday)?|fri(day)?|sat(urday)?|sun(day)?)(\s*,\s*(mon(day)?|tue(sday)?|wed(nesday)?|thu(rsday)?|fri(day)?|sat(urday)?|sun(day)?))*\s*$/i';

    /** @var array<string, ConfigResource>|null */
    private static ?array $resources = null;

    /**
     * @return array<string, ConfigResource>
     */
    public static function all(): array
    {
        if (self::$resources !== null) {
            return self::$resources;
        }

        $list = [
            // Rooms
            new ConfigResource('floors', 'Floors', 'Rooms', 'Hotel floor levels.', Floor::class, 'floor_name', [
                ['name' => 'floor_name', 'label' => 'Floor name', 'type' => 'text', 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'sort_order', 'label' => 'Sort order', 'type' => 'integer', 'min' => 0, 'list' => true],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'sort_order'),

            new ConfigResource('room_features', 'Room features', 'Rooms', 'Amenities and features a room type can offer.', RoomFeature::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'name'),

            new ConfigResource('room_types', 'Room types', 'Rooms', 'Standard, Deluxe, Suite and their base pricing.', RoomType::class, 'room_type_name', [
                ['name' => 'room_type_code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'room_type_name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'room_category', 'label' => 'Category', 'type' => 'select', 'options' => ['Private', 'Shared', 'Villa'], 'list' => true],
                ['name' => 'base_price', 'label' => 'Base price', 'type' => 'decimal', 'min' => 0, 'required' => true, 'list' => true],
                ['name' => 'base_occupancy', 'label' => 'Base occupancy', 'type' => 'integer', 'min' => 1],
                ['name' => 'adults_capacity', 'label' => 'Adults capacity', 'type' => 'integer', 'min' => 1],
                ['name' => 'children_capacity', 'label' => 'Children capacity', 'type' => 'integer', 'min' => 0],
                ['name' => 'extra_adult_price', 'label' => 'Extra adult price', 'type' => 'decimal', 'min' => 0],
                ['name' => 'extra_bed_price', 'label' => 'Extra bed price', 'type' => 'decimal', 'min' => 0],
                ['name' => 'max_extra_beds', 'label' => 'Max extra beds', 'type' => 'integer', 'min' => 0],
                ['name' => 'child_price', 'label' => 'Child price', 'type' => 'decimal', 'min' => 0],
                ['name' => 'bed_type', 'label' => 'Bed type', 'type' => 'select', 'options' => ['King', 'Queen', 'Twin', 'Double', 'Single']],
                ['name' => 'room_view', 'label' => 'View', 'type' => 'text'],
                ['name' => 'air_conditioning', 'label' => 'Air conditioning', 'type' => 'select', 'options' => ['AC', 'Non AC']],
                ['name' => 'bathroom', 'label' => 'Bathroom', 'type' => 'select', 'options' => ['Attached', 'Common']],
                ['name' => 'tax_percent', 'label' => 'Tax %', 'type' => 'decimal', 'min' => 0, 'max' => 100],
                ['name' => 'smoking_allowed', 'label' => 'Smoking allowed', 'type' => 'boolean'],
                ['name' => 'kitchen', 'label' => 'Kitchen', 'type' => 'boolean'],
                ['name' => 'features', 'label' => 'Features', 'type' => 'multirelation', 'resource' => 'room_features', 'relation' => 'features'],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'room_type_name'),

            new ConfigResource('rooms', 'Rooms', 'Rooms', 'Individual hotel rooms.', Room::class, 'room_number', [
                ['name' => 'room_number', 'label' => 'Room number', 'type' => 'text', 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'room_type_id', 'label' => 'Room type', 'type' => 'relation', 'resource' => 'room_types', 'required' => true, 'list' => true],
                ['name' => 'floor', 'label' => 'Floor', 'type' => 'relation', 'resource' => 'floors', 'value' => 'floor_name', 'list' => true],
                ['name' => 'housekeeping_status', 'label' => 'Housekeeping', 'type' => 'select', 'options' => ['Clean', 'Dirty', 'Inspected', 'Ready', 'Out of Order'], 'list' => true, 'default' => 'Clean'],
                ['name' => 'occupancy_status', 'label' => 'Occupancy', 'type' => 'select', 'options' => ['Vacant', 'Occupied'], 'list' => true, 'default' => 'Vacant'],
                ['name' => 'accessible', 'label' => 'Accessible', 'type' => 'boolean'],
                ['name' => 'accessibility_features', 'label' => 'Accessibility features', 'type' => 'textarea'],
                ['name' => 'notes', 'label' => 'Notes', 'type' => 'textarea'],
            ], orderBy: 'room_number'),

            // Rates
            new ConfigResource('rate_plans', 'Rate plans', 'Rates', 'Room pricing plans and how they modify the base price.', RatePlan::class, 'rate_plan_name', [
                ['name' => 'rate_plan_name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'unique' => true, 'list' => true],
                ['name' => 'modifier_type', 'label' => 'Modifier type', 'type' => 'select', 'options' => ['Percent', 'Amount', 'Absolute'], 'list' => true],
                ['name' => 'modifier_value', 'label' => 'Modifier value', 'type' => 'decimal', 'list' => true],
                ['name' => 'billing_basis', 'label' => 'Billing basis', 'type' => 'select', 'options' => ['Nightly', 'Hourly', 'Block']],
                ['name' => 'hourly_rate', 'label' => 'Hourly rate', 'type' => 'decimal', 'min' => 0],
                ['name' => 'block_hours', 'label' => 'Block hours', 'type' => 'decimal', 'min' => 0],
                ['name' => 'block_rate', 'label' => 'Block rate', 'type' => 'decimal', 'min' => 0],
                ['name' => 'cancellation_policy', 'label' => 'Cancellation policy notes', 'type' => 'textarea'],
                ['name' => 'is_default', 'label' => 'Default plan', 'type' => 'boolean', 'list' => true],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'rate_plan_name'),

            new ConfigResource('rate_codes', 'Rate codes', 'Rates', 'Rate classifications, optionally tied to a rate plan.', RateCode::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'rate_plan_id', 'label' => 'Rate plan', 'type' => 'relation', 'resource' => 'rate_plans', 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'code'),

            new ConfigResource('seasons', 'Rate seasons', 'Rates', 'Seasonal price adjustments for a date range.', Season::class, 'season_name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'readonly' => true, 'list' => true],
                ['name' => 'season_name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'room_type_id', 'label' => 'Room type (blank = all)', 'type' => 'relation', 'resource' => 'room_types', 'list' => true],
                ['name' => 'start_date', 'label' => 'Start date', 'type' => 'date', 'required' => true, 'list' => true],
                ['name' => 'end_date', 'label' => 'End date', 'type' => 'date', 'required' => true, 'after_or_equal' => 'start_date', 'list' => true],
                ['name' => 'adjustment_type', 'label' => 'Adjustment type', 'type' => 'select', 'options' => ['Percent', 'Amount', 'Absolute']],
                ['name' => 'adjustment_value', 'label' => 'Adjustment value', 'type' => 'decimal', 'list' => true],
                ['name' => 'priority', 'label' => 'Priority', 'type' => 'integer'],
                ['name' => 'minimum_nights', 'label' => 'Minimum nights', 'type' => 'integer', 'min' => 1],
                ['name' => 'days_of_week', 'label' => 'Days of week (e.g. Fri,Sat)', 'type' => 'text'],
                ['name' => 'is_holiday', 'label' => 'Holiday', 'type' => 'boolean'],
                ['name' => 'non_refundable', 'label' => 'Non-refundable', 'type' => 'boolean'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'start_date', codePrefix: 'SEA-'),

            new ConfigResource('rate_restrictions', 'Rate restrictions', 'Rates', 'Dates that are closed for sale, arrival or departure, and the shortest and longest stay allowed.', RateRestriction::class, 'restriction_name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'readonly' => true, 'list' => true],
                ['name' => 'restriction_name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'room_type_id', 'label' => 'Room type (blank = all)', 'type' => 'relation', 'resource' => 'room_types', 'list' => true],
                ['name' => 'rate_plan_id', 'label' => 'Rate plan (blank = all)', 'type' => 'relation', 'resource' => 'rate_plans', 'list' => true],
                ['name' => 'start_date', 'label' => 'Start date', 'type' => 'date', 'required' => true, 'list' => true],
                ['name' => 'end_date', 'label' => 'End date', 'type' => 'date', 'required' => true, 'after_or_equal' => 'start_date', 'list' => true],
                ['name' => 'days_of_week', 'label' => 'Days of week (e.g. Fri,Sat)', 'type' => 'text', 'rules' => ['regex:'.self::WEEKDAYS]],
                ['name' => 'stop_sell', 'label' => 'Stop-sell', 'type' => 'boolean', 'list' => true],
                ['name' => 'closed_to_arrival', 'label' => 'Closed to arrival', 'type' => 'boolean'],
                ['name' => 'closed_to_departure', 'label' => 'Closed to departure', 'type' => 'boolean'],
                ['name' => 'min_nights', 'label' => 'Minimum nights', 'type' => 'integer', 'min' => 1, 'list' => true],
                ['name' => 'max_nights', 'label' => 'Maximum nights', 'type' => 'integer', 'min' => 1, 'list' => true],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'start_date', codePrefix: 'RR-', check: self::checkRateRestriction(...)),

            // Distribution
            new ConfigResource('market_segments', 'Market segments', 'Distribution', 'Guest market classifications, e.g. Leisure, Corporate, Group.', MarketSegment::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'name'),

            new ConfigResource('booking_sources', 'Booking sources', 'Distribution', 'Where reservations come from.', BookingSource::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'source_type', 'label' => 'Type', 'type' => 'select', 'options' => ['Direct', 'OTA', 'Travel Agent', 'Corporate', 'Walk-in', 'Phone', 'Email', 'Website'], 'required' => true, 'list' => true],
                ['name' => 'commission_percent', 'label' => 'Commission %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'name'),

            // Finance
            new ConfigResource('transaction_codes', 'Transaction codes', 'Finance', 'Financial transaction classifications for folios.', TransactionCode::class, 'code', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'required' => true, 'unique' => true, 'unique_global' => true, 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'txn_type', 'label' => 'Type', 'type' => 'select', 'options' => ['Revenue', 'Payment', 'Tax', 'Package', 'Adjustment'], 'required' => true, 'list' => true],
                ['name' => 'charge_type', 'label' => 'Charge type', 'type' => 'select', 'options' => ['Room', 'Meal Plan', 'Food & Beverage', 'Minibar', 'Laundry', 'Spa', 'Taxi', 'Early Check-in', 'Late Checkout', 'Early Departure', 'Cleaning Fee', 'Extra Guests', 'Pet Charge', 'Room Levy', 'Discount', 'Stolen / Damaged Items', 'Misc', 'Allowance', 'Rate Adjustment', 'Opening Balance', 'Cancellation Fee', 'No-show Fee']],
                ['name' => 'revenue_group', 'label' => 'Revenue group', 'type' => 'text'],
                ['name' => 'subgroup', 'label' => 'Subgroup', 'type' => 'text'],
                ['name' => 'default_tax_rate', 'label' => 'VAT %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'list' => true],
                ['name' => 'tax_inclusive', 'label' => 'Amounts include VAT', 'type' => 'boolean', 'list' => true],
                ['name' => 'gl_code', 'label' => 'GL code', 'type' => 'text'],
                ['name' => 'is_alcohol', 'label' => 'Alcohol', 'type' => 'boolean'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'code'),

            new ConfigResource('payment_methods', 'Payment methods', 'Finance', 'Cash, card, bank transfer and other ways guests pay.', PaymentMethod::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'method_type', 'label' => 'Type', 'type' => 'select', 'options' => ['Cash', 'Card', 'Bank Transfer', 'E-Wallet', 'Cheque', 'City Ledger', 'Other'], 'required' => true, 'list' => true],
                ['name' => 'transaction_code_id', 'label' => 'Transaction code', 'type' => 'relation', 'resource' => 'transaction_codes', 'list' => true],
                ['name' => 'requires_reference', 'label' => 'Requires a reference number', 'type' => 'boolean'],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'name'),

            new ConfigResource('deposit_policies', 'Deposit policies', 'Finance', 'Advance payment rules for reservations.', DepositPolicy::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'deposit_type', 'label' => 'Deposit type', 'type' => 'select', 'options' => ['Percent', 'Amount', 'First Night'], 'required' => true, 'list' => true],
                ['name' => 'deposit_value', 'label' => 'Deposit value', 'type' => 'decimal', 'min' => 0, 'list' => true],
                ['name' => 'due_days_before', 'label' => 'Due (days before arrival)', 'type' => 'integer', 'min' => 0, 'list' => true],
                ['name' => 'refundable', 'label' => 'Refundable', 'type' => 'boolean'],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'name'),

            new ConfigResource('cancellation_tiers', 'Cancellation policies', 'Finance', 'Charge applied when a reservation is cancelled a number of days before arrival.', CancellationTier::class, 'label', [
                ['name' => 'label', 'label' => 'Label', 'type' => 'text', 'list' => true],
                ['name' => 'days_before', 'label' => 'Days before arrival', 'type' => 'integer', 'min' => 0, 'required' => true, 'list' => true],
                ['name' => 'charge_pct', 'label' => 'Charge %', 'type' => 'decimal', 'min' => 0, 'max' => 100, 'required' => true, 'list' => true],
                ['name' => 'idx', 'label' => 'Order', 'type' => 'integer', 'min' => 0, 'default' => 0],
            ], orderBy: 'days_before'),

            // Guests
            new ConfigResource('vip_levels', 'VIP levels', 'Guests', 'Guest VIP classifications.', VipLevel::class, 'name', [
                ['name' => 'code', 'label' => 'Code', 'type' => 'text', 'max' => 140, 'required' => true, 'unique' => true, 'list' => true],
                ['name' => 'name', 'label' => 'Name', 'type' => 'text', 'required' => true, 'list' => true],
                ['name' => 'sort_order', 'label' => 'Sort order', 'type' => 'integer', 'min' => 0, 'list' => true, 'default' => 0],
                ['name' => 'color', 'label' => 'Colour (#RRGGBB)', 'type' => 'text', 'max' => 7, 'rules' => ['regex:/^#[0-9A-Fa-f]{6}$/'], 'list' => true],
                ['name' => 'description', 'label' => 'Description', 'type' => 'textarea'],
                ['name' => 'disabled', 'label' => 'Disabled', 'type' => 'boolean', 'list' => true],
            ], orderBy: 'sort_order'),
        ];

        $map = [];
        foreach ($list as $resource) {
            $map[$resource->key] = $resource;
        }

        return self::$resources = $map;
    }

    public static function get(string $key): ConfigResource
    {
        $resource = self::all()[$key] ?? null;

        abort_if($resource === null, 404, 'Unknown configuration type.');

        return $resource;
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, string>
     */
    private static function checkRateRestriction(array $values): array
    {
        $min = $values['min_nights'] ?? null;
        $max = $values['max_nights'] ?? null;
        $closes = ($values['stop_sell'] ?? false) || ($values['closed_to_arrival'] ?? false) || ($values['closed_to_departure'] ?? false);

        if (! $closes && $min === null && $max === null) {
            return ['stop_sell' => 'Choose at least one rule: stop-sell, closed to arrival, closed to departure, minimum nights or maximum nights.'];
        }

        if ($min !== null && $max !== null && (int) $min > (int) $max) {
            return ['min_nights' => 'Minimum nights cannot be more than maximum nights.'];
        }

        return [];
    }
}
