import { createRouter, createWebHistory, type RouteComponent, type RouteRecordRaw } from 'vue-router'
import AppLayout from '@/layouts/AppLayout.vue'
import HotelLayout from '@/layouts/HotelLayout.vue'
import FrontDeskLayout from '@/layouts/FrontDeskLayout.vue'
import HousekeepingLayout from '@/layouts/HousekeepingLayout.vue'
import FbLayout from '@/layouts/FbLayout.vue'
import { frontDeskModules } from '@/lib/front-desk'
import { fbModules } from '@/lib/fb'
import { can, homePath, restoreSession, session } from '@/lib/session'

const configView = () => import('@/views/config/ConfigIndexView.vue')
const configResourceView = () => import('@/views/config/ConfigResourceView.vue')
const auditView = () => import('@/views/AuditLogView.vue')

// Front desk modules that have a built screen. Any other module shows the placeholder.
const frontDeskScreens: Record<string, RouteComponent> = {
  'in-house': () => import('@/views/front-desk/InHouseView.vue'),
  'arrival-queue': () => import('@/views/front-desk/ArrivalQueueView.vue'),
  reservations: () => import('@/views/front-desk/ReservationsView.vue'),
  'tape-chart': () => import('@/views/front-desk/TapeChartView.vue'),
  waitlist: () => import('@/views/front-desk/WaitlistView.vue'),
  'guest-history': () => import('@/views/front-desk/GuestHistoryView.vue'),
  billing: () => import('@/views/front-desk/BillingView.vue'),
  cashbox: () => import('@/views/front-desk/CashboxView.vue'),
  'billing-accounts': () => import('@/views/front-desk/BillingAccountsView.vue'),
  'night-audit': () => import('@/views/front-desk/NightAuditView.vue'),
  calendar: () => import('@/views/front-desk/CalendarView.vue'),
  'room-blocks': () => import('@/views/front-desk/RoomBlocksView.vue'),
  'group-booking': () => import('@/views/front-desk/GroupBookingView.vue'),
  reports: () => import('@/views/front-desk/DayReportsView.vue'),
}

// Food and beverage modules that have a real screen. The rest show the placeholder.
const fbScreens: Record<string, RouteComponent> = {
  'restaurant-pos': () => import('@/views/fb/RestaurantPosView.vue'),
  menu: () => import('@/views/fb/MenuView.vue'),
  outlets: () => import('@/views/fb/OutletsView.vue'),
  ingredients: () => import('@/views/fb/IngredientsView.vue'),
  'kitchen-display': () => import('@/views/fb/KitchenDisplayView.vue'),
  'kitchen-inventory': () => import('@/views/fb/KitchenInventoryView.vue'),
}

const routes: RouteRecordRaw[] = [
  {
    path: '/login',
    name: 'login',
    component: () => import('@/views/LoginView.vue'),
    meta: { guest: true },
  },

  // Sends each user to their portal.
  { path: '/', name: 'home', component: () => import('@/views/NotFoundView.vue'), meta: { requiresAuth: true } },

  // System admin portal: staff with access to every property.
  {
    path: '/admin',
    component: AppLayout,
    meta: { requiresAuth: true, portal: 'system' },
    children: [
      { path: '', name: 'dashboard', component: () => import('@/views/DashboardView.vue') },

      { path: 'properties', name: 'properties', component: () => import('@/views/properties/PropertiesView.vue'), meta: { permission: 'properties.view' } },
      { path: 'properties/new', name: 'property-create', component: () => import('@/views/properties/PropertyFormView.vue'), meta: { permission: 'properties.manage' } },
      { path: 'properties/:id/edit', name: 'property-edit', component: () => import('@/views/properties/PropertyFormView.vue'), meta: { permission: 'properties.manage' } },

      { path: 'config', name: 'config', component: configView, meta: { permission: 'config.view' } },
      { path: 'config/:resource', name: 'config-resource', component: configResourceView, meta: { permission: 'config.view' } },

      { path: 'business-date', name: 'business-date', component: () => import('@/views/business-date/BusinessDateView.vue'), meta: { permission: 'business_date.view' } },

      { path: 'users', name: 'users', component: () => import('@/views/users/UsersView.vue'), meta: { permission: 'users.view' } },
      { path: 'users/:id', name: 'user-detail', component: () => import('@/views/users/UserDetailView.vue'), meta: { permission: 'users.view' } },

      { path: 'roles', name: 'roles', component: () => import('@/views/roles/RolesView.vue'), meta: { permission: 'roles.view' } },
      { path: 'roles/new', name: 'role-create', component: () => import('@/views/roles/RoleFormView.vue'), meta: { permission: 'roles.manage' } },
      { path: 'roles/:id/edit', name: 'role-edit', component: () => import('@/views/roles/RoleFormView.vue'), meta: { permission: 'roles.manage' } },

      { path: 'role-profiles', name: 'role-profiles', component: () => import('@/views/role-profiles/RoleProfilesView.vue'), meta: { permission: 'roles.view' } },
      { path: 'role-profiles/new', name: 'role-profile-create', component: () => import('@/views/role-profiles/RoleProfileFormView.vue'), meta: { permission: 'roles.manage' } },
      { path: 'role-profiles/:id/edit', name: 'role-profile-edit', component: () => import('@/views/role-profiles/RoleProfileFormView.vue'), meta: { permission: 'roles.manage' } },

      { path: 'audit-log', name: 'audit-log', component: auditView, meta: { permission: 'audit.view' } },
    ],
  },

  // Front desk portal: the operational modules and the Today overview.
  {
    path: '/front-desk',
    component: FrontDeskLayout,
    meta: { requiresAuth: true, portal: 'front-desk', permission: 'front_desk.view' },
    children: [
      { path: '', name: 'front-desk-today', component: () => import('@/views/front-desk/FrontDeskTodayView.vue'), meta: { label: 'Today' } },
      {
        path: 'registration/:id(\\d+)',
        name: 'front-desk-registration',
        component: () => import('@/views/front-desk/RegistrationCardView.vue'),
        meta: { label: 'Registration card' },
      },
      ...frontDeskModules.map((module) => ({
        path: module.path,
        name: `front-desk-${module.path}`,
        component: frontDeskScreens[module.path] ?? (() => import('@/views/front-desk/FrontDeskModuleView.vue')),
        meta: { label: module.label },
      })),
    ],
  },

  // Hotel portal: one hotel at a time, limited to the hotels the user is assigned to.
  {
    path: '/hotel',
    component: HotelLayout,
    meta: { requiresAuth: true, portal: 'hotel', permission: 'hotel_portal.view' },
    children: [
      { path: '', name: 'hotel-dashboard', component: () => import('@/views/hotel/HotelDashboardView.vue') },
      { path: 'config', name: 'hotel-config', component: configView, meta: { permission: 'config.view' } },
      { path: 'config/:resource', name: 'hotel-config-resource', component: configResourceView, meta: { permission: 'config.view' } },
      { path: 'staff', name: 'hotel-staff', component: () => import('@/views/hotel/HotelStaffView.vue'), meta: { permission: 'staff.view' } },
      { path: 'audit-log', name: 'hotel-audit-log', component: auditView, meta: { permission: 'audit.view' } },
    ],
  },

  // Housekeeping portal: room board, tasks, lost and found, maintenance and the daily summary.
  // Changing anything also needs housekeeping.update (and housekeeping.supervise for supervisor actions); the screens hide what the user can't do.
  {
    path: '/housekeeping',
    component: HousekeepingLayout,
    meta: { requiresAuth: true, portal: 'housekeeping', permission: 'housekeeping.view' },
    children: [
      { path: '', name: 'housekeeping-board', component: () => import('@/views/housekeeping/HousekeepingBoardView.vue'), meta: { label: 'Room Board' } },
      { path: 'tasks', name: 'housekeeping-tasks', component: () => import('@/views/housekeeping/HousekeepingTasksView.vue'), meta: { label: 'Tasks' } },
      { path: 'queue-rooms', name: 'housekeeping-queue-rooms', component: () => import('@/views/housekeeping/QueueRoomsView.vue'), meta: { label: 'Queue Rooms' } },
      { path: 'lost-and-found', name: 'housekeeping-lost-and-found', component: () => import('@/views/housekeeping/LostAndFoundView.vue'), meta: { label: 'Lost & Found' } },
      { path: 'laundry', name: 'housekeeping-laundry', component: () => import('@/views/housekeeping/LaundryView.vue'), meta: { label: 'Laundry' } },
      { path: 'maintenance', name: 'housekeeping-maintenance', component: () => import('@/views/housekeeping/MaintenanceView.vue'), meta: { label: 'Maintenance' } },
      { path: 'summary', name: 'housekeeping-summary', component: () => import('@/views/housekeeping/HousekeepingSummaryView.vue'), meta: { label: 'Daily Summary' } },
    ],
  },

  // Food and beverage portal: restaurant, bar and kitchen. Every module is a placeholder until it is built.
  {
    path: '/food-and-beverage',
    component: FbLayout,
    meta: { requiresAuth: true, portal: 'food-and-beverage', permission: 'fb.view' },
    children: fbModules.map((module) => ({
      path: module.path,
      name: module.path ? `fb-${module.path}` : 'fb-dashboard',
      component: fbScreens[module.path] ?? (() => import('@/views/fb/FbModuleView.vue')),
      meta: { label: module.label },
    })),
  },

  { path: '/no-access', name: 'no-access', component: () => import('@/views/NoAccessView.vue') },

  {
    path: '/:pathMatch(.*)*',
    name: 'not-found',
    component: () => import('@/views/NotFoundView.vue'),
  },
]

const router = createRouter({
  history: createWebHistory(),
  routes,
})

router.beforeEach(async (to) => {
  if (!session.ready) {
    await restoreSession()
  }

  if (to.meta.guest) {
    return session.user ? homePath() : true
  }

  if (to.matched.some((record) => record.meta.requiresAuth) && !session.user) {
    return { name: 'login', query: { redirect: to.fullPath } }
  }

  if (to.name === 'home') {
    return homePath()
  }

  if (to.matched.some((record) => record.meta.portal === 'system') && !can('properties.access_all')) {
    return homePath()
  }

  // Every level counts: a page inside a portal needs the portal's own permission as well as the page's.
  if (to.matched.some((record) => typeof record.meta.permission === 'string' && !can(record.meta.permission))) {
    return homePath()
  }

  return true
})

export default router
