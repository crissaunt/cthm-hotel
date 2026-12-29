<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, logout, session } from '@/lib/session'
import { loadProperties, selectProperty, workingProperty } from '@/lib/properties'
import { api, errorMessage } from '@/lib/api'
import { frontDeskModules } from '@/lib/front-desk'
import Icon from '@/components/Icon.vue'
import NewBookingPanel from '@/components/NewBookingPanel.vue'
import ReservationDetailPanel from '@/components/ReservationDetailPanel.vue'
import NotificationsBell from '@/components/NotificationsBell.vue'
import BusinessDateCalendar from '@/components/BusinessDateCalendar.vue'
import { bookingForm, closeNewBooking, notifyBookingCreated, openNewBooking } from '@/lib/booking-form'
import { isCompleted, railOpen, startLesson } from '@/lib/tutorial'
import { lessonList } from '@/lib/tutorial-lessons'
import { demoActive } from '@/lib/tutorial-demo'
import { forgetPages } from '@/lib/page-data'
import { shortDate } from '@/lib/reservation-detail'

interface NavEntry {
  to: string
  label: string
  icon: IconName
  tour: string
  group: string
}

const router = useRouter()
const route = useRoute()
const error = ref('')

// When a lesson starts or ends the page switches between the real hotel and the tutorial's example data.
// Forget the kept answers so neither shows in place of the other, and the RouterView key below opens the page again.
// An open New booking panel closes too, so example rooms and prices can never end up in a real booking.
watch(
  demoActive,
  () => {
    forgetPages()
    closeNewBooking()
    openStayId.value = null
  },
  { flush: 'sync' },
)
const menuOpen = ref(false)
// The stay opened from the search. Its panel opens over whatever page is showing.
const openStayId = ref<number | null>(null)
const calendarOpen = ref(false)
const lessonsOpen = ref(false)

// Lessons a signed-in user can start from the Tutorial menu (the sign-in lesson needs a signed-out screen).
const menuLessons = computed(() => lessonList.filter((lesson) => !lesson.available || lesson.available()))
// Start tutorial always begins with the sidebar and the header. Continue opens the next lesson not yet finished.
const firstLesson = computed(() => menuLessons.value.find((lesson) => lesson.id === 'front-desk-shell') ?? menuLessons.value[0] ?? null)
const nextLesson = computed(() =>
  firstLesson.value && isCompleted(firstLesson.value.id) ? (menuLessons.value.find((lesson) => !isCompleted(lesson.id)) ?? null) : null,
)

function openLesson(id: string) {
  lessonsOpen.value = false
  startLesson(id)
}

const navItems: NavEntry[] = [
  { to: '/front-desk', label: 'Today', icon: 'calendar-day', tour: 'fd.nav.today', group: '' },
  ...frontDeskModules.map((module) => ({
    to: `/front-desk/${module.path}`,
    label: module.label,
    icon: module.icon,
    tour: `fd.nav.${module.path}`,
    group: module.group,
  })),
]

// The menu in its groups, in the order they are listed. Today comes first and has no heading.
const navGroups = computed(() => {
  const groups: { name: string; items: NavEntry[] }[] = []
  for (const item of navItems) {
    const group = groups.find((entry) => entry.name === item.group)
    if (group) group.items.push(item)
    else groups.push({ name: item.group, items: [item] })
  }
  return groups
})
const pageLabel = computed(() => navItems.find((item) => item.to === route.path)?.label ?? 'Front desk')

// Desktop: the sidebar shows names, or only icons when collapsed. The choice is kept in this browser; until one is made,
// a narrow window starts collapsed. The tutorial opens the sidebar while it points at it.
const SIDEBAR_KEY = 'cthm_sidebar_collapsed'
function savedCollapsed(): boolean {
  try {
    const saved = localStorage.getItem(SIDEBAR_KEY)
    if (saved !== null) return saved === '1'
  } catch {
    // Storage unavailable; use the window width.
  }
  return window.innerWidth < 1280
}
const collapsedChoice = ref(savedCollapsed())
const collapsed = computed(() => collapsedChoice.value && !railOpen.value)

function toggleSidebar() {
  collapsedChoice.value = !collapsedChoice.value
  try {
    localStorage.setItem(SIDEBAR_KEY, collapsedChoice.value ? '1' : '0')
  } catch {
    // Storage unavailable; the choice lasts for this visit only.
  }
}

const link =
  'flex h-9 shrink-0 items-center gap-3 rounded-lg px-3 md:h-8 text-sm font-medium text-muted transition-colors duration-150 hover:bg-gray-100 hover:text-ink'
const activeLink = '!bg-brand-soft !text-brand font-semibold'
// Below the md breakpoint the menu is a strip along the top that always shows the names.
const linkLabel = computed(() => (collapsed.value ? 'whitespace-nowrap md:sr-only' : 'truncate whitespace-nowrap'))
const linkShape = computed(() => (collapsed.value ? 'md:justify-center md:px-0' : ''))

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

interface StayMatch {
  id: number
  ref: string
  guest: string
  room_number: string | null
  status: string
  arrival: string
  departure: string
}

// Guests and bookings that match the text, whatever their status: in the hotel first, then arrivals, then past stays.
const stayMatches = ref<StayMatch[]>([])
const staysState = ref<'idle' | 'loading' | 'ready' | 'error'>('idle')
let stayTimer: ReturnType<typeof setTimeout> | undefined
let staySearchId = 0

watch(headerSearch, (text) => {
  clearTimeout(stayTimer)
  const id = ++staySearchId
  const term = text.trim()
  stayMatches.value = []
  // The tutorial's example hotel has no answer for this search, and real guests must not show in it.
  if (term.length < 2 || demoActive.value || workingProperty.id === null) {
    staysState.value = 'idle'
    return
  }
  staysState.value = 'loading'
  stayTimer = setTimeout(async () => {
    try {
      const res = await api.get<{ data: StayMatch[] }>(`/properties/${workingProperty.id}/reservations`, { params: { search: term, limit: 6 } })
      if (id !== staySearchId) return
      stayMatches.value = res.data.data
      staysState.value = 'ready'
    } catch {
      if (id === staySearchId) staysState.value = 'error'
    }
  }, 250)
})

function stayLine(stay: StayMatch): string {
  const place = stay.status === 'Checked In' ? `In the hotel, room ${stay.room_number ?? '–'}` : stay.status
  return `${place} · ${shortDate(stay.arrival)} to ${shortDate(stay.departure)} · ${stay.ref}`
}

function openStay(stay: StayMatch) {
  headerSearch.value = ''
  searchOpen.value = false
  openStayId.value = stay.id
}

// Opens the Bookings list, which holds the stays still to arrive, with the same text.
function searchReservations() {
  const term = headerSearch.value.trim()
  searchOpen.value = false
  router.push({ path: '/front-desk/reservations', query: term ? { search: term } : {} })
}

// Enter opens the first matching page, then the first matching guest, and otherwise searches the Bookings list.
function submitSearch() {
  const first = navMatches.value[0]
  const stay = stayMatches.value[0]
  if (first) goTo(first.to)
  else if (stay) openStay(stay)
  else searchReservations()
}

async function signOut() {
  await logout()
  await router.push('/login')
}
</script>

<template>
  <div class="flex min-h-screen flex-col accent-brand md:flex-row">
    <aside
      class="flex flex-col border-b border-brand-line bg-white text-ink print:hidden transition-[width] duration-200 ease-out motion-reduce:transition-none md:sticky md:top-0 md:z-40 md:h-screen md:shrink-0 md:border-r md:border-b-0"
      :class="collapsed ? 'md:w-18' : 'md:w-60'"
    >
      <!-- Same height as the page header, so the two line up. -->
      <div class="flex h-16 shrink-0 items-center border-b border-brand-line px-4" :class="{ 'md:justify-center md:px-0': collapsed }">
        <RouterLink to="/front-desk" data-tour="fd.brand" class="flex min-w-0 items-center gap-3 rounded-lg" :title="current?.property_name ?? 'Front desk'">
          <img src="/cthm_seal.svg" alt="" class="h-10 w-8 shrink-0 object-contain" />
          <span class="min-w-0" :class="{ 'md:sr-only': collapsed }">
            <span class="line-clamp-2 text-base leading-tight font-semibold break-words text-ink">{{ current?.property_name ?? 'Front desk' }}</span>
          </span>
        </RouterLink>
      </div>

      <nav
        aria-label="Front desk"
        data-tour="fd.nav"
        class="flex gap-1 overflow-x-auto px-3 py-2 md:min-h-0 md:gap-0 md:flex-1 md:flex-col md:overflow-x-hidden md:overflow-y-auto md:[scrollbar-width:thin]"
      >
        <div v-for="group in navGroups" :key="group.name || 'today'" role="group" :aria-label="group.name || undefined" class="flex shrink-0 gap-1 md:flex-col md:gap-0">
          <template v-if="group.name">
            <p v-if="!collapsed" aria-hidden="true" class="hidden px-3 pt-2 pb-0.5 text-xs font-medium text-muted md:block">{{ group.name }}</p>
            <div v-else aria-hidden="true" class="mx-2 my-1.5 hidden border-t border-brand-line md:block" />
          </template>
          <RouterLink
            v-for="item in group.items"
            :key="item.to"
            :to="item.to"
            :data-tour="item.tour"
            :title="collapsed ? item.label : undefined"
            :class="[link, linkShape]"
            :exact-active-class="activeLink"
          >
            <Icon :name="item.icon" class="shrink-0" />
            <span :class="linkLabel">{{ item.label }}</span>
          </RouterLink>
        </div>
      </nav>

      <div v-if="can('housekeeping.view') || can('hotel_portal.view')" class="hidden shrink-0 flex-col border-t border-brand-line px-3 py-1.5 md:flex">
        <RouterLink v-if="can('housekeeping.view')" to="/housekeeping" data-tour="fd.housekeeping" :title="collapsed ? 'Housekeeping' : undefined" :class="[link, linkShape]">
          <Icon name="broom" class="shrink-0" />
          <span :class="linkLabel">Housekeeping</span>
        </RouterLink>
        <RouterLink v-if="can('hotel_portal.view')" to="/hotel" data-tour="fd.hotel" :title="collapsed ? 'Hotel portal' : undefined" :class="[link, linkShape]">
          <Icon name="hotel" class="shrink-0" />
          <span :class="linkLabel">Hotel portal</span>
        </RouterLink>
      </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="sticky top-0 z-30 flex h-16 shrink-0 items-center gap-3 border-b border-brand-line bg-white px-4 text-ink print:hidden">
        <button
          type="button"
          data-tour="fd.sidebar-toggle"
          class="hidden h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted transition hover:bg-gray-100 hover:text-ink md:flex"
          :aria-label="collapsedChoice ? 'Show the menu names' : 'Show only the menu icons'"
          :title="collapsedChoice ? 'Show the menu names' : 'Show only the menu icons'"
          :aria-expanded="!collapsed"
          @click="toggleSidebar"
        >
          <Icon name="table-columns" />
        </button>
        <p class="hidden shrink-0 text-base font-semibold whitespace-nowrap xl:block">{{ pageLabel }}</p>

        <form role="search" data-tour="fd.search" class="relative min-w-0 max-w-sm flex-1 xl:ml-3" @submit.prevent="submitSearch">
          <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-sm text-muted" />
          <input
            v-model="headerSearch"
            type="search"
            placeholder="Search pages and guests…"
            aria-label="Search pages and guests"
            aria-autocomplete="list"
            class="h-9 w-full rounded-lg bg-canvas pr-3 pl-9 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:bg-white focus:ring-2 focus:ring-brand/40 focus:outline-none"
            @focus="searchOpen = true"
            @input="searchOpen = true"
            @keydown.esc="searchOpen = false"
            @blur="searchOpen = false"
          />

          <ul
            v-if="searchOpen && headerSearch.trim()"
            role="listbox"
            data-tour="fd.search.list"
            class="absolute left-0 right-0 top-full z-50 mt-1 overflow-hidden rounded-xl bg-white text-ink shadow-lg ring-1 ring-brand-line"
          >
            <li v-for="item in navMatches" :key="item.to" role="option" :aria-selected="false">
              <button
                type="button"
                class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm hover:bg-gray-200"
                @mousedown.prevent="goTo(item.to)"
              >
                <Icon :name="item.icon" class="w-5 text-center text-brand" />
                {{ item.label }}
              </button>
            </li>
            <li v-for="stay in stayMatches" :key="stay.id" role="option" :aria-selected="false">
              <button
                type="button"
                class="flex w-full items-start gap-2 px-4 py-2 text-left text-sm hover:bg-gray-200"
                @mousedown.prevent="openStay(stay)"
              >
                <Icon name="users" class="mt-0.5 w-5 text-center text-brand" />
                <span class="min-w-0">
                  <span class="block font-medium">{{ stay.guest || 'No name' }}</span>
                  <span class="block text-xs text-muted">{{ stayLine(stay) }}</span>
                </span>
              </button>
            </li>
            <li v-if="staysState === 'loading'" class="px-4 py-2 text-sm text-muted">Searching guests…</li>
            <li v-else-if="staysState === 'error'" class="px-4 py-2 text-sm text-muted">Guests could not be searched. Try again.</li>
            <li v-else-if="!navMatches.length && !stayMatches.length" class="px-4 py-2 text-sm text-muted">{{ staysState === 'ready' ? 'No pages or guests match.' : 'No pages match.' }}</li>
            <li>
              <button
                type="button"
                class="flex w-full items-center gap-2 border-t border-brand-line px-4 py-2 text-left text-sm text-muted hover:bg-gray-200"
                @mousedown.prevent="searchReservations"
              >
                <Icon name="magnifying-glass" class="w-5 text-center" />
                Search bookings still to arrive for "{{ headerSearch.trim() }}"
              </button>
            </li>
          </ul>
        </form>

        <div class="ml-auto flex shrink-0 items-center gap-2">
          <div class="relative" @keydown.esc="lessonsOpen = false">
            <button
              type="button"
              data-tour="fd.tutorial"
              class="flex h-9 items-center bg-orange-700 gap-2 rounded-lg px-2.5 text-sm font-medium text-white transition hover:bg-orange-700/80 "
              aria-label="Tutorial"
              title="Tutorial"
              :aria-expanded="lessonsOpen"
              aria-haspopup="menu"
              @click="lessonsOpen = !lessonsOpen"
            >
              <Icon name="graduation-cap" />
              <span class="hidden 2xl:inline">Tutorial</span>
            </button>
            <template v-if="lessonsOpen">
              <div class="fixed inset-0 z-40" aria-hidden="true" @click="lessonsOpen = false" />
              <div
                role="menu"
                aria-label="Tutorial lessons"
                class="absolute right-0 z-50 mt-2 w-72 overflow-hidden rounded-xl bg-white text-ink shadow-lg ring-1 ring-brand-line"
              >
                <p class="border-b border-brand-line px-4 py-3 text-sm font-semibold">Tutorial lessons</p>
                <div class="max-h-80 overflow-y-auto">
                <div v-for="lesson in menuLessons" :key="lesson.id" class="flex items-start gap-3 px-4 py-3">
                  <Icon
                    :name="isCompleted(lesson.id) ? 'circle-check' : 'graduation-cap'"
                    :class="isCompleted(lesson.id) ? 'mt-0.5 text-green-700' : 'mt-0.5 text-brand'"
                  />
                  <span class="min-w-0 flex-1">
                    <span class="block text-sm font-medium">{{ lesson.title }}</span>
                    <span class="block text-xs text-muted">{{ lesson.summary }}</span>
                    <span v-if="isCompleted(lesson.id)" class="sr-only">(finished)</span>
                  </span>
                  <button
                    type="button"
                    role="menuitem"
                    class="shrink-0 rounded-xs px-2 py-1 text-xs font-medium text-brand ring-1 ring-brand-line hover:bg-brand-soft"
                    :aria-label="`${isCompleted(lesson.id) ? 'Start again' : 'Start'}: ${lesson.title}`"
                    @click="openLesson(lesson.id)"
                  >
                    {{ isCompleted(lesson.id) ? 'Again' : 'Start' }}
                  </button>
                </div>
                </div>
                <div class="border-t border-brand-line p-3">
                  <button
                    type="button"
                    role="menuitem"
                    class="flex w-full items-center justify-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white hover:bg-brand-dark"
                    :disabled="!firstLesson"
                    @click="firstLesson && openLesson(firstLesson.id)"
                  >
                    <Icon name="play" /> Start tutorial
                  </button>
                  <p class="mt-1 text-center text-xs text-muted">Begins with the sidebar and the header</p>
                  <button
                    v-if="nextLesson"
                    type="button"
                    role="menuitem"
                    class="mt-3 w-full rounded-lg bg-white px-3 py-2 text-sm font-medium text-brand ring-1 ring-brand-line hover:bg-brand-soft"
                    @click="openLesson(nextLesson.id)"
                  >
                    Continue: {{ nextLesson.title }}
                  </button>
                </div>
              </div>
            </template>
          </div>

          <NotificationsBell />
          <div class="relative hidden lg:block">
            <button
              type="button"
              class="flex h-9 shrink-0 items-center gap-2 rounded-lg px-3 text-ink ring-1 ring-brand-line transition hover:bg-gray-100"
              data-tour="fd.date"
              :title="timeZone ? `Hotel time · ${timeZone}` : 'Hotel time'"
              :aria-expanded="calendarOpen"
              aria-haspopup="dialog"
              @click="calendarOpen = !calendarOpen"
            >
              <Icon name="calendar-day" class="text-brand" />
              <span class="text-sm font-medium whitespace-nowrap">{{ businessDateLabel }} <span class="font-normal text-muted">· {{ localTimeLabel }}</span></span>
            </button>
            <template v-if="calendarOpen && current?.business_date">
              <div class="fixed inset-0 z-40" aria-hidden="true" @click="calendarOpen = false" />
              <BusinessDateCalendar data-tour="fd.date.calendar" :date="current.business_date" @close="calendarOpen = false" />
            </template>
          </div>

          <button
            type="button"
            class="flex h-9 items-center gap-2 rounded-lg bg-brand px-3.5 text-sm font-medium whitespace-nowrap text-white transition hover:bg-brand-dark"
            aria-label="New booking"
            data-tour="fd.new-booking"
            @click="openNewBooking()"
          >
            <Icon name="plus" />
            <span class="hidden sm:inline">New booking</span>
          </button>

          <div class="relative" @keydown.esc="menuOpen = false">
            <button
              type="button"
              data-tour="fd.user"
              class="flex items-center gap-2 rounded-lg p-1 transition hover:bg-gray-100"
              :aria-label="`Your account, ${session.user?.name ?? ''}`"
              :aria-expanded="menuOpen"
              @click="menuOpen = !menuOpen"
            >
              <span class="flex h-8 w-8 items-center justify-center rounded-full bg-brand-soft text-xs font-semibold text-brand">
                {{ initials }}
              </span>
              <span class="hidden text-sm font-medium 2xl:block">{{ session.user?.name }}</span>
              <Icon name="chevron-down" class="text-xs text-muted transition-transform" :class="{ 'rotate-180': menuOpen }" />
            </button>
            <div v-if="menuOpen" class="fixed inset-0 z-40" aria-hidden="true" @click="menuOpen = false" />
            <div
              v-if="menuOpen"
              data-tour="fd.user.menu"
              class="absolute right-0 z-50 bg-white mt-2 w-60 overflow-hidden rounded-xl text-ink shadow-lg ring-1 ring-brand-line"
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
        </div>
      </header>

      <main class="flex-1 bg-canvas p-4 print:bg-white print:p-0">
        <div class="mx-auto">
          <p v-if="error" class="mb-4 rounded-xs  p-3 text-sm text-red-700">{{ error }}</p>
          <p
            v-if="demoActive"
            role="status"
            class="mb-4 flex items-center gap-2 rounded-xs bg-orange-50 px-3 py-2 text-sm text-orange-900 ring-1 ring-orange-200"
          >
            <Icon name="graduation-cap" />
            <span><span class="font-semibold">Example data.</span> The guests, bookings and bills on screen are made up for the tutorial. Nothing you do is saved.</span>
          </p>

          <div
            v-if="workingProperty.loaded && !workingProperty.list.length"
            class="max-w-md rounded-sm  p-6 text-center ring-1 ring-brand-line"
          >
            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand">
              <Icon name="hotel" />
            </span>
            <h1 class="mt-4 text-xl font-semibold text-ink">No hotel assigned yet</h1>
            <p class="mt-1 text-sm text-muted">Ask the system administrator to give your account access to a hotel.</p>
          </div>

          <RouterView v-else-if="workingProperty.loaded" :key="`${workingProperty.id ?? 0}-${demoActive ? 'example' : 'real'}`" />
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

    <ReservationDetailPanel
      :property-id="workingProperty.id"
      :reservation-id="openStayId"
      :currency="bookingCurrency"
      @close="openStayId = null"
      @changed="notifyBookingCreated"
    />
  </div>
</template>
