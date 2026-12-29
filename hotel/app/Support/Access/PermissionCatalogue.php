<?php

namespace App\Support\Access;

/**
 * Every action the system can authorize. Adding a key here and re-running
 * RbacSeeder makes it available to roles.
 */
final class PermissionCatalogue
{
    /**
     * @return array<string, string> key => description
     */
    public static function all(): array
    {
        return [
            'users.view' => 'View staff accounts',
            'users.manage' => 'Create and edit staff accounts, deactivate them and reset passwords',
            'users.assign_roles' => 'Assign roles, role profiles and properties to staff',
            'roles.view' => 'View roles, permissions and role profiles',
            'roles.manage' => 'Create and edit roles and role profiles',
            'properties.view' => 'View the properties a user can access',
            'properties.manage' => 'Register and edit properties',
            'properties.access_all' => 'Work in every property, not only assigned ones',
            'business_date.view' => 'See the business date',
            'business_date.advance' => 'Advance the business date',
            'business_date.backdate' => 'Post transactions dated before the business date',
            'night_audit.close' => 'Run the night audit: post room nights and close the business day',
            'audit.view' => 'View the audit log',
            'config.view' => 'View hotel configuration: rooms, rates, policies and codes',
            'config.manage' => 'Create, edit and delete hotel configuration',
            'staff.view' => 'View staff assigned to your hotels',
            'staff.manage' => 'Create staff accounts for your hotels, change their roles, reset passwords and remove access',
            'front_desk.view' => 'Open the front desk portal and its overview',
            'hotel_portal.view' => 'Open the hotel admin portal',
            'housekeeping.view' => 'Open the housekeeping portal: room board, tasks, lost and found, maintenance and the daily summary',
            'housekeeping.update' => 'Mark rooms Clean or Dirty, take and finish cleaning tasks, log lost and found items and raise maintenance requests',
            'housekeeping.supervise' => 'Mark rooms Inspected or Out of Order, pass or fail inspections, create tasks and assign them to housekeepers',
            'fb.view' => 'Open the food and beverage portal: restaurant POS, kitchen display, menu, ingredients and outlets',
            'folio.post' => 'Post charges and record payments and advances on guest folios',
            'folio.refund' => 'Record money returned to a guest from an overpaid folio',
            'folio.waive_room_charge' => 'Check a guest out with no room night charged, with a recorded reason',
            'folio.adjust' => 'Void or reverse folio payments, charges and deposit entries, and adjust charges',
            'deposits.collect' => 'Take a security deposit from a guest',
            'deposits.settle' => 'Refund a security deposit or put it toward the bill',
            'deposits.withhold' => 'Withhold security deposit money for damage',
            'reservations.cancel' => 'Cancel a booking before arrival, with the charge its cancellation policy sets',
            'reservations.amend' => 'Change a booking\'s dates, room type, guests or rate plan, and record its guarantee',
            'reservations.override_fee' => 'Change or waive a cancellation or no-show charge, with a recorded reason',
            'reservations.override_restrictions' => 'Take a booking that breaks a rate restriction, with a recorded reason',
        ];
    }

    /**
     * Permissions a key cannot work without. When RbacSeeder grants a new key to an existing role,
     * it grants these with it: a portal needs properties.view to list the user's hotels.
     *
     * @return array<string, list<string>>
     */
    public static function prerequisites(): array
    {
        return [
            'housekeeping.view' => ['properties.view'],
            'fb.view' => ['properties.view'],
        ];
    }

    /**
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_keys(self::all());
    }
}
