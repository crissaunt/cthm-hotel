import type { IconName } from '@fortawesome/fontawesome-svg-core'

export interface FrontDeskModule {
  path: string
  label: string
  icon: IconName
}

// Sidebar order of the front desk portal. Modules without a screen yet show a placeholder.
export const frontDeskModules: FrontDeskModule[] = [
  { path: 'in-house', label: 'Guests in Hotel', icon: 'bed' },
  { path: 'arrival-queue', label: 'Early Arrival Queue', icon: 'mug-hot' },
  { path: 'reservations', label: 'Bookings', icon: 'clipboard-list' },
  { path: 'tape-chart', label: 'Room Plan', icon: 'table-cells' },
  { path: 'room-board', label: 'Room Status', icon: 'door-open' },
  { path: 'guest-history', label: 'Guests', icon: 'users' },
  { path: 'billing', label: 'Bills & Payments', icon: 'money-bill-wave' },
  { path: 'night-audit', label: 'End of Day', icon: 'moon' },
  { path: 'calendar', label: 'Booking Calendar', icon: 'calendar-days' },
  { path: 'central-reservations', label: 'Phone Bookings', icon: 'phone' },
  { path: 'waitlist', label: 'Waitlist', icon: 'hourglass-half' },
  { path: 'room-blocks', label: 'Blocked Rooms', icon: 'lock' },
  { path: 'group-booking', label: 'Group Bookings', icon: 'people-group' },
  { path: 'reports', label: 'Reports', icon: 'chart-line' },
]
