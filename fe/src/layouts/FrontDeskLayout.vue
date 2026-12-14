<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, logout, session } from '@/lib/session'
import { loadProperties, selectProperty, workingProperty } from '@/lib/properties'
import { errorMessage } from '@/lib/api'
import { frontDeskModules } from '@/lib/front-desk'
import Icon from '@/components/Icon.vue'
import NewBookingPanel from '@/components/NewBookingPanel.vue'
import NotificationsBell from '@/components/NotificationsBell.vue'
import BusinessDateCalendar from '@/components/BusinessDateCalendar.vue'
import { bookingForm, closeNewBooking, notifyBookingCreated, openNewBooking } from '@/lib/booking-form'

interface NavEntry {
  to: string
  label: string
  icon: IconName
}

const router = useRouter()
const error = ref('')
const menuOpen = ref(false)
const calendarOpen = ref(false)

const navItems: NavEntry[] = [
  { to: '/front-desk', label: 'Today', icon: 'calendar-day' },
  ...frontDeskModules.map((module) => ({ to: `/front-desk/${module.path}`, label: module.label, icon: module.icon })),
]

// Desktop: a 5rem icon rail that opens over the page on hover or keyboard focus.
// The icons never move while it opens. The panel waits a moment before growing, so passing the
// pointer over it doesn't flash it open, and the labels fade in once there is room for them.
const label =
  'truncate transition-[opacity,translate] duration-200 ease-out motion-reduce:transition-none md:-translate-x-1 md:opacity-0 md:group-hover:translate-x-0 md:group-hover:opacity-100 md:group-hover:delay-150 md:group-focus-within:translate-x-0 md:group-focus-within:opacity-100'
// The property name may wrap onto two lines, so it drops the single-line truncate from the shared label.
const brandLabel = label.replace('truncate ', '')
const link =
  'flex h-9 shrink-0 items-center gap-3 rounded-sm pl-2 pr-3 text-sm text-ink/70 transition-colors duration-150 hover:bg-brand-soft hover:text-brand'
const iconBox = 'flex h-9 w-10 shrink-0 items-center justify-center'

const current = computed(() => workingProperty.list.find((p) => p.id === workingProperty.id) ?? null)
const bookingCurrency = computed(() => current.value?.currency ?? 'PHP')

// A saved booking closes the panel and tells the open list to reload. The page stays where it is.
function onBookingCreated() {
  closeNewBooking()
  notifyBookingCreated()
}
const initials = computed(() =>
  (session.user?.name ?? '')
    .split(' ')
    .map((part) => part.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase(),
)

// The hotel's business date and its local time, shown in the header. The clock refreshes every 30 seconds.
const clock = ref(new Date())
let clockTimer: number | undefined
const timeZone = computed(() => current.value?.timezone || undefined)
const businessDateLabel = computed(() => {
  const iso = current.value?.business_date
  if (!iso) return 'Not set'
  return new Date(`${iso}T00:00:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
})
const localTimeLabel = computed(() =>
  clock.value.toLocaleTimeString('en-US', { hour: '2-digit', minute: '2-digit', timeZone: timeZone.value }),
)

onMounted(async () => {
  clockTimer = window.setInterval(() => (clock.value = new Date()), 30_000)
  try {
    await loadProperties()
  } catch (e) {
    error.value = errorMessage(e)
  }
})

onUnmounted(() => window.clearInterval(clockTimer))

const headerSearch = ref('')
const searchOpen = ref(false)

// Pages whose name matches what is typed in the header search.
const navMatches = computed(() => {
  const term = headerSearch.value.trim().toLowerCase()
  if (!term) return []
  return navItems.filter((item) => item.label.toLowerCase().includes(term))
})

function goTo(to: string) {
  headerSearch.value = ''
  searchOpen.value = false
  router.push(to)
}

// There is no global search yet, so this opens the reservations list with the same text.
function searchReservations() {
  const term = headerSearch.value.trim()
  searchOpen.value = false
  router.push({ path: '/front-desk/reservations', query: term ? { search: term } : {} })
}

// Enter opens the first matching page, or searches reservations when no page matches.
function submitSearch() {
  const first = navMatches.value[0]
  if (first) goTo(first.to)
  else searchReservations()
}

// A clicked link keeps keyboard focus, and the rail stays open while anything inside it has focus. Drop it so the rail can close.
function leaveRail(event: MouseEvent) {
  ;(event.currentTarget as HTMLElement | null)?.blur()
}

async function signOut() {
  await logout()
  await router.push('/login')
}
</script>

<template>
  <div class="flex min-h-screen flex-col bg-white md:flex-row">
    <!-- On desktop this column keeps its 5rem width; the panel inside grows over the page. -->
    <aside class="group border-b border-brand-line bg-white text-ink md:sticky md:top-0 md:z-30 md:h-screen md:w-20 md:shrink-0 md:border-b-0">
      <div
        class="flex flex-col bg-white md:absolute md:inset-y-0 md:left-0 md:w-20 md:overflow-hidden md:border-r md:border-brand-line md:transition-[width,box-shadow] md:duration-300 md:ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none md:group-hover:w-64 md:group-hover:delay-100 md:group-hover:shadow-[12px_0_32px_-16px_rgba(53,0,75,0.35)] md:group-focus-within:w-64 md:group-focus-within:shadow-[12px_0_32px_-16px_rgba(53,0,75,0.35)]"
      >
        <!-- Same height as the page header, so the two line up. -->
        <div class="flex h-16 shrink-0 items-center border-b border-white/10 bg-brand px-3">
          <RouterLink to="/front-desk" class="flex min-w-0 items-center gap-3 rounded-sm px-2" :title="current?.property_name ?? 'Front desk'" @click="leaveRail">
            <img src="/cthm_seal.svg" alt="" class="h-10 w-10 shrink-0 object-contain" />
            <span :class="`${brandLabel} line-clamp-2 min-w-0 break-words font-display text-lg leading-tight text-white font-semibold tracking-tight`">{{ current?.property_name ?? 'Front desk' }}</span>
          </RouterLink>
        </div>

        <nav
          aria-label="Front desk"
          class="flex gap-1 overflow-x-auto px-3 pb-3 [scrollbar-width:none] md:flex-1 md:flex-col md:gap-1 md:overflow-x-hidden md:overflow-y-auto md:pt-3 md:group-hover:[scrollbar-width:thin]"
        >
          <RouterLink
            v-for="item in navItems"
            :key="item.to"
            :to="item.to"
            :class="link"
            exact-active-class="!bg-brand font-medium !text-white"
            @click="leaveRail"
          >
            <span :class="iconBox">
              <Icon :name="item.icon" />
            </span>
            <span :class="label">{{ item.label }}</span>
          </RouterLink>
        </nav>

        <div v-if="can('housekeeping.view')" class="hidden shrink-0 border-t border-brand-line px-3 pt-3 md:block">
          <RouterLink to="/housekeeping" :class="link" @click="leaveRail">
            <span :class="iconBox">
              <Icon name="broom" />
            </span>
            <span :class="label">Housekeeping</span>
          </RouterLink>
        </div>

        <div v-if="can('hotel_portal.view')" class="hidden shrink-0 border-t border-brand-line px-3 py-3 md:block">
          <RouterLink to="/hotel" :class="link" @click="leaveRail">
            <span :class="iconBox">
              <Icon name="hotel" />
            </span>
            <span :class="label">Hotel portal</span>
          </RouterLink>
        </div>
      </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="flex h-16 shrink-0 items-center justify-between gap-4 border-b border-white/10 bg-brand px-4 text-white md:px-6">
        <form role="search" class="relative w-full max-w-md" @submit.prevent="submitSearch">
          <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-white/70" />
          <input
            v-model="headerSearch"
            type="search"
            placeholder="Search pages and reservations…"
            aria-label="Search pages and reservations"
            aria-autocomplete="list"
            class="w-full rounded-xs bg-white/10 py-2 pl-10 pr-3 text-sm text-white ring-1 ring-white/20 placeholder:text-white/60 focus:bg-white/15 focus:outline-none focus:ring-2 focus:ring-white/40"
            @focus="searchOpen = true"
            @input="searchOpen = true"
            @keydown.esc="searchOpen = false"
            @blur="searchOpen = false"
          />

          <ul
            v-if="searchOpen && headerSearch.trim()"
            role="listbox"
            class="absolute left-0 right-0 top-full z-50 mt-1 overflow-hidden rounded-sm bg-white text-ink shadow-lg ring-1 ring-brand-line"
          >
            <li v-for="item in navMatches" :key="item.to" role="option" :aria-selected="false">
              <button
                type="button"
                class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm hover:bg-brand-soft"
                @mousedown.prevent="goTo(item.to)"
              >
                <Icon :name="item.icon" class="w-5 text-center text-brand" />
                {{ item.label }}
              </button>
            </li>
            <li v-if="!navMatches.length" class="px-4 py-2 text-sm text-muted">No pages match.</li>
            <li>
              <button
                type="button"
                class="flex w-full items-center gap-2 border-t border-brand-line px-4 py-2 text-left text-sm text-muted hover:bg-brand-soft"
                @mousedown.prevent="searchReservations"
              >
                <Icon name="magnifying-glass" class="w-5 text-center" />
                Search reservations for "{{ headerSearch.trim() }}"
              </button>
            </li>
          </ul>
        </form>


        <div class="flex flex-row gap-4 items-center">
            
          <NotificationsBell />
          <div class="relative hidden lg:block">
            <button
              type="button"
              class="flex shrink-0 items-center gap-2 rounded-xs px-2 py-1 text-white transition hover:bg-white/10"
              :title="timeZone ? `Hotel time · ${timeZone}` : 'Hotel time'"
              :aria-expanded="calendarOpen"
              aria-haspopup="dialog"
              @click="calendarOpen = !calendarOpen"
            >
              <p class="text-sm font-semibold whitespace-nowrap">{{ businessDateLabel }} · {{ localTimeLabel }}</p>
            </button>
            <template v-if="calendarOpen && current?.business_date">
              <div class="fixed inset-0 z-40" aria-hidden="true" @click="calendarOpen = false" />
              <BusinessDateCalendar :date="current.business_date" @close="calendarOpen = false" />
            </template>
          </div>

          <div class="relative">
            <button
              type="button"
              class="flex items-center gap-3 rounded-full py-1 pl-1 pr-3 transition hover:bg-white/10"
              :aria-expanded="menuOpen"
              @click="menuOpen = !menuOpen"
            >
              <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-sm font-semibold text-brand">
                {{ initials }}
              </span>
              <span class="hidden text-sm font-medium sm:block">{{ session.user?.name }}</span>
              <Icon name="chevron-down" class="text-xs text-white/70 transition-transform" :class="{ 'rotate-180': menuOpen }" />
            </button>
            <div
              v-if="menuOpen"
              class="absolute right-0 z-40 mt-2 w-60 overflow-hidden rounded-sm bg-white text-ink shadow-lg ring-1 ring-brand-line"
            >
              <div class="border-b border-brand-line px-4 py-3">
                <p class="text-sm font-medium">{{ session.user?.name }}</p>
                <p class="truncate text-xs text-muted">{{ session.user?.email }}</p>
              </div>
              <button
                type="button"
                class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm text-red-700 hover:bg-red-50"
                @click="signOut"
              >
                <Icon name="right-from-bracket" /> Sign out
              </button>
            </div>
          </div>

          <button
            type="button"
            class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm font-semibold text-brand shadow-sm transition hover:bg-brand-soft"
            @click="openNewBooking()"
          >
            <Icon name="plus" />
            <span class="hidden sm:inline">New booking</span>
          </button>
        </div>
      </header>

      <main class="flex-1 bg-gray-50 p-4 ">
        <div class="mx-auto">
          <p v-if="error" class="mb-4 rounded-xs bg-red-50 p-3 text-sm text-red-700">{{ error }}</p>

          <div
            v-if="workingProperty.loaded && !workingProperty.list.length"
            class="max-w-md rounded-sm bg-white p-6 text-center ring-1 ring-brand-line"
          >
            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand">
              <Icon name="hotel" />
            </span>
            <h1 class="mt-4 text-xl font-semibold text-ink">No hotel assigned yet</h1>
            <p class="mt-1 text-sm text-muted">Ask the system administrator to give your account access to a hotel.</p>
          </div>

          <RouterView v-else-if="workingProperty.loaded" :key="workingProperty.id ?? 0" />
          <p v-else class="text-sm text-muted">Loading…</p>
        </div>
      </main>
    </div>

    <NewBookingPanel
      :open="bookingForm.open"
      :currency="bookingCurrency"
      :prefill="bookingForm.prefill"
      @close="closeNewBooking"
      @created="onBookingCreated"
    />
  </div>
</template>
