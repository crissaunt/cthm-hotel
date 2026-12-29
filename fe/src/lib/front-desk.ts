import type { IconName } from '@fortawesome/fontawesome-svg-core'

export type FrontDeskGroup = 'Guests' | 'Bookings' | 'Money' | 'Day end'

export interface FrontDeskModule {
  path: string
  label: string
  icon: IconName
  group: FrontDeskGroup
}

// Sidebar order of the front desk portal, one heading per group. Modules without a screen yet show a placeholder.
export const frontDeskModules: FrontDeskModule[] = [
  { path: 'in-house', label: 'Guests in Hotel', icon: 'bed', group: 'Guests' },
  { path: 'arrival-queue', label: 'Early Arrival Queue', icon: 'mug-hot', group: 'Guests' },
  { path: 'guest-history', label: 'Guests', icon: 'users', group: 'Guests' },
  { path: 'reservations', label: 'Bookings', icon: 'clipboard-list', group: 'Bookings' },
  { path: 'tape-chart', label: 'Room Plan', icon: 'table-cells', group: 'Bookings' },
  { path: 'calendar', label: 'Booking Calendar', icon: 'calendar-days', group: 'Bookings' },
  { path: 'waitlist', label: 'Waitlist', icon: 'hourglass-half', group: 'Bookings' },
  { path: 'group-booking', label: 'Group Bookings', icon: 'people-group', group: 'Bookings' },
  { path: 'room-blocks', label: 'Blocked Rooms', icon: 'lock', group: 'Bookings' },
  { path: 'billing', label: 'Bills & Payments', icon: 'money-bill-wave', group: 'Money' },
  { path: 'cashbox', label: 'Cashbox', icon: 'cash-register', group: 'Money' },
  { path: 'billing-accounts', label: 'Companies & Agents', icon: 'building', group: 'Money' },
  { path: 'night-audit', label: 'End of Day', icon: 'moon', group: 'Day end' },
  { path: 'reports', label: 'Reports', icon: 'chart-line', group: 'Day end' },
]
