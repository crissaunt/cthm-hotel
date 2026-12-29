<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { can, session } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { clockTime } from '@/lib/reservation-detail'
import type { HotelSummary } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const summary = ref<HotelSummary | null>(null)
const error = ref('')

const housekeepingStates = [
  { key: 'Clean', color: 'bg-green-500' },
  { key: 'Inspected', color: 'bg-teal-500' },
  { key: 'Ready', color: 'bg-sky-500' },
  { key: 'Dirty', color: 'bg-amber-500' },
  { key: 'Out of Order', color: 'bg-red-500' },
]

const occupied = computed(() => summary.value?.occupancy.Occupied ?? 0)
const occupancyPct = computed(() => {
  const rooms = summary.value?.counts.rooms ?? 0
  return rooms ? Math.round((occupied.value / rooms) * 100) : 0
})

const stats = computed<{ label: string; value: number | string; icon: IconName; to?: string }[]>(() => [
  { label: 'Rooms', value: summary.value?.counts.rooms ?? 0, icon: 'door-open', to: can('config.view') ? '/hotel/config/rooms' : undefined },
  { label: 'Room types', value: summary.value?.counts.room_types ?? 0, icon: 'bed', to: can('config.view') ? '/hotel/config/room_types' : undefined },
  { label: 'Staff', value: summary.value?.counts.staff ?? 0, icon: 'users', to: can('staff.view') ? '/hotel/staff' : undefined },
  { label: 'Occupancy', value: `${occupancyPct.value}%`, icon: 'key' },
])

const greeting = computed(() => {
  const hour = new Date().getHours()
  return hour < 12 ? 'Good morning' : hour < 18 ? 'Good afternoon' : 'Good evening'
})

function formatDate(value: string, withWeekday = false): string {
  return new Date(`${value}T00:00:00`).toLocaleDateString(undefined, {
    weekday: withWeekday ? 'long' : undefined,
    day: 'numeric',
    month: 'long',
    year: 'numeric',
  })
}

function timeAgo(value: string): string {
  const minutes = Math.round((Date.now() - new Date(value).getTime()) / 60000)
  if (minutes < 1) return 'just now'
  if (minutes < 60) return `${minutes} min ago`
  const hours = Math.round(minutes / 60)
  if (hours < 24) return `${hours} h ago`
  return new Date(value).toLocaleDateString()
}

function describe(event: string): string {
  return event.replace(/[._]/g, ' ').replace(/^\w/, (c) => c.toUpperCase())
}

async function load() {
  if (workingProperty.id === null) return
  error.value = ''
  try {
    await readPage<{ data: HotelSummary }>(`/properties/${workingProperty.id}/summary`, (body) => {
      summary.value = body.data
    })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <p v-if="!summary && !error" class="text-sm text-gray-500">Loading…</p>

  <template v-if="summary">
    <!-- Hero -->
    <section class="relative overflow-hidden rounded-sm bg-brand p-6 text-white sm:p-8">
      <div class="absolute -right-16 -top-16 h-56 w-56 rounded-full bg-white/5" />
      <div class="absolute -bottom-20 right-24 h-40 w-40 rounded-full bg-white/5" />
      <div class="relative flex flex-wrap items-end justify-between gap-6">
        <div>
          <p class="text-sm text-white/60">{{ greeting }}, {{ session.user?.name?.split(' ')[0] }}</p>
          <h1 class="mt-1 text-3xl font-semibold tracking-tight">{{ summary.property.property_name }}</h1>
          <p class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-sm text-white/70">
            <span>{{ summary.property.property_kind ?? 'Hotel' }}</span>
            <span v-if="summary.property.city">{{ summary.property.city }}, {{ summary.property.country }}</span>
            <span>Check-in {{ clockTime(summary.property.checkin_time) }} · Check-out {{ clockTime(summary.property.checkout_time) }}</span>
          </p>
        </div>

        <div class="rounded-sm bg-white/10 p-4 backdrop-blur-sm">
          <p class="text-xs uppercase tracking-wider text-white/60">Business date</p>
          <p class="mt-1 text-xl font-semibold">{{ formatDate(summary.business_date, true) }}</p>
          <RouterLink
            v-if="can('night_audit.close') && can('front_desk.view')"
            to="/front-desk/night-audit"
            class="mt-3 inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm font-medium text-brand transition hover:bg-brand-soft"
          >
            <Icon name="chevron-right" /> Close the day
          </RouterLink>
          <p v-if="can('night_audit.close') && can('front_desk.view')" class="mt-2 max-w-56 text-xs text-white/60">Opens End of Day, where the night audit checks departures and posts room nights.</p>
        </div>
      </div>
    </section>

    <!-- Stats -->
    <section class="mt-6 grid grid-cols-2 gap-4 lg:grid-cols-4">
      <component
        :is="stat.to ? RouterLink : 'div'"
        v-for="stat in stats"
        :key="stat.label"
        :to="stat.to"
        class="rounded-sm bg-white p-6 ring-1 ring-gray-200 transition"
        :class="stat.to ? 'hover:-translate-y-0.5 hover:ring-brand' : ''"
      >
        <div class="flex items-center justify-between">
          <p class="text-sm text-gray-500">{{ stat.label }}</p>
          <span class="flex h-8 w-8 items-center justify-center rounded-xs bg-brand-soft text-sm text-brand">
            <Icon :name="stat.icon" />
          </span>
        </div>
        <p class="mt-3 text-3xl font-semibold tracking-tight text-gray-900">{{ stat.value }}</p>
      </component>
    </section>

    <div class="mt-6 grid gap-6 lg:grid-cols-3">
      <!-- Housekeeping -->
      <section class="rounded-sm bg-white p-6 ring-1 ring-gray-200 lg:col-span-1">
        <h2 class="flex items-center gap-2 font-semibold text-gray-900">
          <Icon name="broom" class="text-brand" /> Housekeeping
        </h2>
        <p v-if="!summary.counts.rooms" class="mt-4 text-sm text-gray-500">
          No rooms yet.
          <RouterLink v-if="can('config.manage')" to="/hotel/config/rooms" class="font-medium text-brand underline">Add rooms</RouterLink>
        </p>
        <template v-else>
          <div class="mt-4 flex h-3 overflow-hidden rounded-full bg-gray-100">
            <div
              v-for="state in housekeepingStates"
              :key="state.key"
              :class="state.color"
              :style="{ width: `${((summary.housekeeping[state.key] ?? 0) / summary.counts.rooms) * 100}%` }"
            />
          </div>
          <ul class="mt-4 space-y-2">
            <li v-for="state in housekeepingStates" :key="state.key" class="flex items-center justify-between text-sm">
              <span class="flex items-center gap-2 text-gray-600">
                <span class="h-2.5 w-2.5 rounded-full" :class="state.color" />{{ state.key }}
              </span>
              <span class="font-medium text-gray-900">{{ summary.housekeeping[state.key] ?? 0 }}</span>
            </li>
          </ul>
          <p class="mt-4 border-t border-gray-100 pt-4 text-sm text-gray-500">
            {{ occupied }} occupied · {{ summary.occupancy.Vacant ?? 0 }} vacant
          </p>
        </template>
      </section>

      <!-- Recent activity -->
      <section class="rounded-sm bg-white p-6 ring-1 ring-gray-200 lg:col-span-2">
        <div class="flex items-center justify-between">
          <h2 class="flex items-center gap-2 font-semibold text-gray-900">
            <Icon name="clipboard-list" class="text-brand" /> Recent activity
          </h2>
          <RouterLink v-if="summary.recent_activity" to="/hotel/audit-log" class="text-sm font-medium text-brand hover:underline">View all</RouterLink>
        </div>

        <p v-if="summary.recent_activity === null" class="mt-4 text-sm text-gray-500">You don't have access to the audit log.</p>
        <p v-else-if="!summary.recent_activity.length" class="mt-4 text-sm text-gray-500">Nothing recorded for this hotel yet.</p>
        <ol v-else class="mt-4 divide-y divide-gray-100">
          <li v-for="entry in summary.recent_activity" :key="entry.id" class="flex items-center justify-between gap-4 py-3">
            <div class="flex min-w-0 items-center gap-3">
              <span class="h-2 w-2 flex-shrink-0 rounded-full bg-brand" />
              <div class="min-w-0">
                <p class="truncate text-sm font-medium text-gray-900">{{ describe(entry.event) }}</p>
                <p class="truncate text-xs text-gray-500">
                  <template v-if="entry.subject_type">{{ entry.subject_type.split('\\').pop() }} #{{ entry.subject_id }}</template>
                  <template v-if="entry.user_id"> · by user #{{ entry.user_id }}</template>
                </p>
              </div>
            </div>
            <span class="whitespace-nowrap text-xs text-gray-400">{{ timeAgo(entry.created_at) }}</span>
          </li>
        </ol>
      </section>
    </div>

    <!-- Quick links -->
    <section v-if="can('config.view')" class="mt-6">
      <h2 class="mb-3 text-xs font-semibold uppercase tracking-wider text-gray-500">Set up your hotel</h2>
      <div class="flex flex-wrap gap-2">
        <RouterLink
          v-for="link in [
            { to: 'room_types', label: 'Room types' },
            { to: 'rooms', label: 'Rooms' },
            { to: 'rate_plans', label: 'Rate plans' },
            { to: 'seasons', label: 'Rate seasons' },
            { to: 'rate_restrictions', label: 'Rate restrictions' },
            { to: 'payment_methods', label: 'Payment methods' },
            { to: 'cancellation_tiers', label: 'Cancellation policies' },
          ]"
          :key="link.to"
          :to="`/hotel/config/${link.to}`"
          class="rounded-full bg-white px-4 py-2 text-sm text-gray-700 shadow-sm ring-1 ring-gray-200 transition hover:text-brand hover:ring-brand"
        >
          {{ link.label }}
        </RouterLink>
        <RouterLink to="/hotel/config" class="rounded-full px-4 py-2 text-sm font-medium text-brand hover:bg-brand-soft">All settings →</RouterLink>
      </div>
    </section>
  </template>
</template>
