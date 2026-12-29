<?php

namespace App\Support\Access;

/**
 * Starting roles and role profiles. Seeded once; after that, edit them in the app.
 * Role names and profile bundles follow Kamra's install.py.
 */
final class RoleDefinitions
{
    public const SYSTEM_ROLE = 'Administrator';

    /**
     * @return array<string, array{description: string, permissions: list<string>}>
     */
    public static function roles(): array
    {
        return [
            'Administrator' => [
                'description' => 'Full access to everything. Cannot be edited or deleted.',
                'permissions' => [], // every permission, see PermissionCatalogue
            ],
            'Hotel Admin' => [
                'description' => 'Runs their assigned hotels from the hotel portal: staff, configuration, business date and audit trail.',
                'permissions' => [
                    'staff.view', 'staff.manage',
                    'properties.view',
                    'business_date.view', 'business_date.advance', 'business_date.backdate', 'night_audit.close',
                    'audit.view', 'config.view', 'config.manage', 'front_desk.view', 'hotel_portal.view',
                    'housekeeping.view', 'housekeeping.update', 'housekeeping.supervise',
                    'fb.view',
                    'folio.post', 'folio.refund', 'folio.adjust', 'folio.waive_room_charge', 'deposits.collect', 'deposits.settle', 'deposits.withhold',
                    'reservations.cancel', 'reservations.amend', 'reservations.override_fee', 'reservations.override_restrictions',
                ],
            ],
            'Front Desk' => [
                'description' => 'Front desk staff.',
                'permissions' => ['properties.view', 'business_date.view', 'config.view', 'front_desk.view', 'folio.post', 'folio.refund', 'deposits.collect', 'deposits.settle', 'reservations.cancel', 'reservations.amend'],
            ],
            'Night Auditor' => [
                'description' => 'Runs the night audit.',
                'permissions' => ['business_date.view', 'night_audit.close', 'audit.view', 'config.view', 'folio.adjust', 'folio.waive_room_charge', 'deposits.withhold'],
            ],
            'Finance' => [
                'description' => 'Finance staff. May post to earlier dates.',
                'permissions' => ['business_date.view', 'business_date.backdate', 'config.view', 'folio.refund', 'folio.adjust'],
            ],
            'Revenue Manager' => [
                'description' => 'Rates and revenue.',
                'permissions' => ['business_date.view', 'config.view'],
            ],
            'Housekeeping' => [
                'description' => 'Room attendants: work from the housekeeping portal, take and clean rooms, log lost and found and raise maintenance requests.',
                'permissions' => ['properties.view', 'business_date.view', 'config.view', 'housekeeping.view', 'housekeeping.update'],
            ],
            'Housekeeping Supervisor' => [
                'description' => 'Supervises housekeeping: everything Housekeeping can do, plus inspections, Out of Order and assigning rooms.',
                'permissions' => ['properties.view', 'business_date.view', 'config.view', 'housekeeping.view', 'housekeeping.update', 'housekeeping.supervise'],
            ],
            'F&B Manager' => [
                'description' => 'Restaurant and bar: works from the food and beverage portal.',
                'permissions' => ['properties.view', 'business_date.view', 'config.view', 'fb.view'],
            ],
        ];
    }

    /**
     * Role profiles (job positions) and the role names each one bundles.
     *
     * @return array<string, list<string>>
     */
    public static function profiles(): array
    {
        return [
            'Receptionist' => ['Front Desk'],
            'Front Office Manager' => ['Front Desk', 'Night Auditor', 'Revenue Manager'],
            'Duty Manager' => ['Front Desk', 'Night Auditor', 'Housekeeping Supervisor'],
            'Night Auditor' => ['Night Auditor', 'Front Desk'],
            'F&B Manager' => ['F&B Manager'],
            'Finance Manager' => ['Finance', 'Night Auditor'],
            'General Manager' => ['Hotel Admin', 'Finance'],
        ];
    }
}
