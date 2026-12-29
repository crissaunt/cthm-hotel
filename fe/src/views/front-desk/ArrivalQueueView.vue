<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import { api, errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import type { ReservationDetail } from '@/lib/reservation-detail'
import type { IconName } from '@fortawesome/fontawesome-svg-core'

type RoomState = 'no_room' | 'occupied' | 'dirty' | 'cleaning' | 'out_of_order' | 'ready'

interface QueueEntry {
  id: number
  code: string
  guest: string
  vip: boolean
  rush: boolean
  special_requests: string | null
  room_type: string
  room_id: number | null
  room: string | null
  room_code: string | null
  room_state: RoomState
  cleaning_task: { code: string; status: string; priority: string } | null
  queue_status: string
  eta: string | null
  arrived_at: string
  waited_minutes: number
  expected_ready_at: string | null
  overdue: boolean
  contact: string | null
  note: string | null
  other_ready_rooms: { id: number; number: string }[]
}

interface ExpectedArrival {
  id: number
  code: string
  guest: string
  vip: boolean
  room_type: string
  room: string | null
  eta: string | null
}

interface QueueData {
  business_date: string
  tiles: { todays_arrivals: number; waiting: number; ready: number; being_cleaned: number }
  queue: QueueEntry[]
  expected: ExpectedArrival[]
}

const REFRESH_SECONDS = 30

const roomCodeLabels: Record<string, string> = {
  VC: 'Vacant Clean',
  VD: 'Vacant Dirty',
  OC: 'Occupied Clean',
  OD: 'Occupied Dirty',
  OOO: 'Out of Order',
}

// What a room goes through before a waiting guest can have it, in order.
const ROOM_STEPS = ['Room given', 'Last guest out', 'Cleaned', 'Ready']

// How many steps are finished, and what the unfinished one is waiting for.
const roomProgress: Record<Exclude<RoomState, 'out_of_order'>, { done: number; now: string }> = {
  no_room: { done: 0, now: 'No room given yet' },
  occupied: { done: 1, now: 'Last guest still in' },
  dirty: { done: 2, now: 'Waiting to be cleaned' },
  cleaning: { done: 2, now: 'Being cleaned' },
  ready: { done: 4, now: '' },
}

type StepState = 'done' | 'now' | 'later'

function roomSteps(state: Exclude<RoomState, 'out_of_order'>): { label: string; state: StepState }[] {
  const { done, now } = roomProgress[state]
  return ROOM_STEPS.map((label, index) => {
    if (index < done) return { label, state: 'done' }
    return index === done ? { label: now, state: 'now' } : { label, state: 'later' }
  })
}

const base = () => `/properties/${workingProperty.id}`
const property = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id))
const currency = computed(() => property.value?.currency ?? 'PHP')
// Times are the hotel's, which is how the server reads the ready time, whatever the computer is set to.
const timeZone = computed(() => property.value?.timezone || undefined)

const data = ref<QueueData | null>(null)
const loadError = ref('')
// Shown on the guest it is about, since the top of the page can be scrolled out of sight.
const actionError = ref<{ id: number; message: string } | null>(null)
const loading = ref(false)
const updatedAt = ref<Date | null>(null)
const busyId = ref<number | null>(null)

// Guests whose room is ready come first, since the desk can act on them now. The rest keep the server's order.
const readyEntries = computed(() => data.value?.queue.filter((entry) => entry.room_state === 'ready') ?? [])
const waitingEntries = computed(() => data.value?.queue.filter((entry) => entry.room_state !== 'ready') ?? [])
const queueGroups = computed(() =>
  [
    { key: 'ready', title: 'Ready to check in', hint: 'The room is clean. Call these guests first.', entries: readyEntries.value },
    { key: 'waiting', title: 'Waiting for a room', hint: 'Guests moved to the top come first, then VIPs, then by arrival time.', entries: waitingEntries.value },
  ].filter((group) => group.entries.length > 0),
)

// By the time the guest said they would come. Guests who gave no time are last.
const expected = computed(() => [...(data.value?.expected ?? [])].sort((a, b) => (a.eta ?? '99').localeCompare(b.eta ?? '99')))

// The card says how many promised times have passed, since those guests need to hear from the desk.
const stats = computed<{ label: string; value: number; icon: IconName; note: string; alert?: boolean }[]>(() => {
  const late = waitingEntries.value.filter((entry) => entry.overdue).length
  return [
    { label: 'Ready to check in', value: readyEntries.value.length, icon: 'key', note: 'Room is clean and free' },
    {
      label: 'Waiting for a room',
      value: waitingEntries.value.length,
      icon: 'hourglass-half',
      note: late ? `${late} past the promised time` : 'Guests already here',
      alert: late > 0,
    },
    { label: 'Rooms to clean', value: data.value?.tiles.being_cleaned ?? 0, icon: 'broom', note: 'For guests in the queue' },
    { label: 'Expected today', value: expected.value.length, icon: 'calendar-day', note: 'Not in the queue' },
  ]
})

function detailsOf(entry: QueueEntry): { label: string; value: string; wide?: boolean }[] {
  const task = entry.cleaning_task
  return [
    { label: 'Call', value: entry.contact },
    { label: 'Promised for', value: entry.expected_ready_at && !entry.overdue && entry.room_state !== 'ready' ? clockTime(entry.expected_ready_at) : null },
    { label: 'Planned arrival', value: entry.eta },
    { label: 'Room status', value: entry.room_code && `${roomCodeLabels[entry.room_code]} (${entry.room_code})` },
    { label: 'Cleaning task', value: task && `${task.code}, ${task.status}, ${task.priority}` },
    { label: 'Note', value: entry.note, wide: true },
    { label: 'Request', value: entry.special_requests, wide: true },
  ].filter((detail): detail is { label: string; value: string; wide?: boolean } => !!detail.value)
}

const startLoad = newestLoad()

async function load() {
  if (workingProperty.id === null) return
  const isNewest = startLoad()
  loading.value = true
  loadError.value = ''
  try {
    await readPage<{ data: QueueData }>(`${base()}/arrival-queue`, (body) => {
      if (isNewest()) data.value = body.data
    })
    if (isNewest()) updatedAt.value = new Date()
  } catch (e) {
    if (isNewest()) loadError.value = errorMessage(e)
  } finally {
    if (isNewest()) loading.value = false
  }
}

let timer: ReturnType<typeof setInterval> | null = null

onMounted(() => {
  timer = setInterval(load, REFRESH_SECONDS * 1000)
})

onUnmounted(() => {
  if (timer !== null) clearInterval(timer)
})

watch(
  () => workingProperty.id,
  () => {
    data.value = null
    updatedAt.value = null
    load()
  },
  { immediate: true },
)

function clockTime(value: string | Date | null): string {
  if (value === null) return '—'
  return new Date(value).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit', timeZone: timeZone.value })
}

function hoursAndMinutes(value: string | null): string {
  if (value === null) return ''
  return new Date(value).toLocaleTimeString('en-GB', { hour: '2-digit', minute: '2-digit', timeZone: timeZone.value })
}

function waited(minutes: number): string {
  if (minutes < 60) return `${minutes} min`
  return `${Math.floor(minutes / 60)} h ${minutes % 60} min`
}

async function runAction(id: number, action: () => Promise<unknown>) {
  busyId.value = id
  actionError.value = null
  try {
    await action()
    await load()
  } catch (e) {
    actionError.value = { id, message: errorMessage(e) }
  } finally {
    busyId.value = null
  }
}

function toggleRush(entry: QueueEntry) {
  runAction(entry.id, () => api.patch(`${base()}/reservations/${entry.id}/arrival-queue`, { rush: !entry.rush }))
}

function useRoom(entry: QueueEntry, room: { id: number; number: string }) {
  runAction(entry.id, () =>
    api.post(`${base()}/reservations/room-assignments`, { assignments: [{ reservation_id: entry.id, room_id: room.id }] }),
  )
}

function removeFromQueue(entry: QueueEntry) {
  if (!window.confirm(`Take ${entry.guest} out of the early arrival queue? The booking is not changed.`)) return
  runAction(entry.id, () => api.delete(`${base()}/reservations/${entry.id}/arrival-queue`))
}

// Check-in uses the same sidebar as the rest of the front desk.
const checkInDetail = ref<ReservationDetail | null>(null)

async function openCheckIn(entry: QueueEntry) {
  actionError.value = null
  try {
    const res = await api.get<{ data: ReservationDetail }>(`${base()}/reservations/${entry.id}`)
    checkInDetail.value = res.data.data
  } catch (e) {
    actionError.value = { id: entry.id, message: errorMessage(e) }
  }
}

async function onCheckedIn() {
  checkInDetail.value = null
  await load()
}

// Add or edit sidebar -------------------------------------------------------

const formOpen = ref(false)
const formFor = ref<{ id: number; guest: string; editing: boolean; expectedReady: string } | null>(null)
const form = ref({ expectedReady: '', contact: '', note: '', rush: false })
const formError = ref('')
const saving = ref(false)
const sidebar = ref<HTMLElement | null>(null)

async function openForm(target: { id: number; guest: string }, entry: QueueEntry | null) {
  formFor.value = { id: target.id, guest: target.guest, editing: entry !== null, expectedReady: entry ? hoursAndMinutes(entry.expected_ready_at) : '' }
  form.value = {
    expectedReady: formFor.value.expectedReady,
    contact: entry?.contact ?? '',
    note: entry?.note ?? '',
    rush: entry?.rush ?? false,
  }
  formError.value = ''
  formOpen.value = true
  await nextTick()
  sidebar.value?.focus()
}

async function saveForm() {
  if (formFor.value === null) return
  saving.value = true
  formError.value = ''
  const payload = {
    // Left out when it was not changed: the server refuses a time that has passed, which would block a new note.
    expected_ready: form.value.expectedReady === formFor.value.expectedReady ? undefined : form.value.expectedReady || null,
    contact: form.value.contact.trim() || null,
    note: form.value.note.trim() || null,
    rush: form.value.rush,
  }
  try {
    const url = `${base()}/reservations/${formFor.value.id}/arrival-queue`
    if (formFor.value.editing) {
      await api.patch(url, payload)
    } else {
      await api.post(url, payload)
    }
    formOpen.value = false
    await load()
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="space-y-4">
    <header class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Early Arrival Queue</h1>
          <PageTutorialButton lesson="fd-arrival-queue" />
        </div>
        <p class="mt-1 text-sm text-muted">Guests who are here before their room is ready.</p>
      </div>
      <div class="flex items-center gap-3 text-xs text-muted">
        <span v-if="updatedAt" data-tour="fd.queue.updated" :title="`Refreshes every ${REFRESH_SECONDS} seconds`">Updated {{ clockTime(updatedAt) }}</span>
        <button
          data-tour="fd.queue.refresh"
          type="button"
          class="inline-flex h-9 items-center gap-2 rounded-lg border border-brand-line bg-white px-3 text-sm font-medium text-ink hover:bg-gray-100 disabled:opacity-50"
          :disabled="loading"
          @click="load"
        >
          <Icon name="arrows-rotate" /> Refresh
        </button>
      </div>
    </header>

    <Alert class="rounded-lg!" :message="loadError" />
    <!-- Read out when a room becomes ready, since the list refreshes by itself. -->
    <p class="sr-only" role="status">{{ readyEntries.map((entry) => `Room ${entry.room} is ready for ${entry.guest}.`).join(' ') }}</p>

    <section data-tour="fd.queue.stats" aria-label="The queue in numbers" class="grid grid-cols-2 gap-4 lg:grid-cols-4">
      <div v-for="stat in stats" :key="stat.label" class="rounded-xl border border-brand-line bg-white p-4">
        <div class="flex items-center justify-between gap-2">
          <span class="text-sm font-medium text-muted">{{ stat.label }}</span>
          <span class="flex h-8 w-8 shrink-0 items-center justify-center rounded-lg bg-brand-soft text-sm text-brand"><Icon :name="stat.icon" /></span>
        </div>
        <p class="mt-2 text-4xl font-semibold tracking-tight" :class="data ? 'text-ink' : 'text-muted'">{{ data ? stat.value : '—' }}</p>
        <p class="mt-1 text-xs" :class="data && stat.alert ? 'font-medium text-rose-700' : 'text-muted'">{{ stat.note }}</p>
      </div>
    </section>

    <div class="grid items-start gap-4 xl:grid-cols-[minmax(0,1fr)_35rem]">
      <div data-tour="fd.queue.queue" class="min-w-0 space-y-4">
        <section v-if="!data && loading" aria-label="Queue" aria-busy="true" class="flex justify-center rounded-xl border border-brand-line bg-white py-16"><Spinner /></section>

        <section v-else-if="!data" aria-label="Queue" class="rounded-xl border border-brand-line bg-white px-5 py-16 text-center text-sm text-muted">The queue could not be loaded. Press Refresh to try again.</section>

        <section v-else-if="!data.queue.length" aria-label="Queue" class="rounded-xl border border-brand-line bg-white px-5 py-16 text-center text-sm">
          <span class="mx-auto flex h-11 w-11 items-center justify-center rounded-xl bg-brand-soft text-brand"><Icon name="hourglass-half" class="fa-lg" /></span>
          <h2 class="mt-3 text-lg font-semibold text-ink">No one is waiting for a room</h2>
          <p class="mx-auto mt-1 max-w-sm text-muted">When a guest arrives before their room is ready, find them under Expected today and press Arrived early.</p>
        </section>

        <section v-for="group in queueGroups" :key="group.key" :aria-labelledby="`queue-${group.key}`" class="rounded-xl border border-brand-line bg-white">
          <header class="border-b border-brand-line px-5 py-4">
            <h2 :id="`queue-${group.key}`" :data-tour="`fd.queue.group.${group.key}`" class="flex items-center gap-2 text-lg font-semibold text-ink">
              {{ group.title }}
              <span
                class="rounded-full px-2 py-0.5 text-xs font-medium tabular-nums ring-1"
                :class="group.key === 'ready' ? 'bg-emerald-50 text-emerald-800 ring-emerald-200' : 'bg-amber-50 text-amber-800 ring-amber-200'"
              >{{ group.entries.length }}</span>
            </h2>
            <p class="mt-0.5 text-xs text-muted">{{ group.hint }}</p>
          </header>

          <ol class="divide-y divide-brand-line">
            <li v-for="entry in group.entries" :key="entry.id" data-tour="fd.queue.entry" class="p-5">
              <div class="flex flex-wrap items-start gap-x-4 gap-y-3">
                <!-- The room as a key tag, as on Guests in Hotel. -->
                <span
                  v-if="entry.room"
                  class="inline-flex h-8 min-w-20 shrink-0 items-center gap-2.5 rounded-l-xl rounded-r-md pl-2.5 pr-3 text-sm font-semibold tabular-nums text-white"
                  :class="group.key === 'ready' ? 'bg-emerald-700' : 'bg-brand'"
                >
                  <span class="size-2 shrink-0 rounded-full bg-white" aria-hidden="true" />
                  <span class="sr-only">Room</span>{{ entry.room }}
                </span>
                <span
                  v-else
                  class="inline-flex h-8 min-w-20 shrink-0 items-center gap-2.5 whitespace-nowrap rounded-l-xl rounded-r-md border border-dashed border-amber-700 pl-2.5 pr-3 text-xs font-semibold text-amber-800"
                >
                  <span class="size-2 shrink-0 rounded-full border border-amber-700" aria-hidden="true" />
                  No room
                </span>

                <div class="min-w-36 flex-1">
                  <p class="text-lg font-semibold text-ink">
                    {{ entry.guest }}
                    <Icon v-if="entry.vip" name="crown" class="ml-1 fa-sm text-amber-600" title="VIP" />
                    <span v-if="entry.rush" class="ml-1 whitespace-nowrap rounded-md bg-brand-soft px-1.5 py-0.5 align-middle text-xs font-medium text-brand">Moved to top</span>
                  </p>
                  <p class="text-xs text-muted">{{ entry.room_type }} · {{ entry.code }}</p>
                </div>

                <div data-tour="fd.queue.waited" class="flex w-full shrink-0 items-baseline gap-2 sm:block sm:w-auto sm:text-right">
                  <p class="text-lg font-semibold tabular-nums text-ink"><span class="sr-only">Waited </span>{{ waited(entry.waited_minutes) }}</p>
                  <p class="text-xs text-muted">Arrived {{ clockTime(entry.arrived_at) }}</p>
                </div>
              </div>

              <!-- Where the room is on its way to the guest. An out-of-order room is not on its way at all. -->
              <p v-if="entry.room_state === 'out_of_order'" class="mt-4 flex items-center gap-2 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-800">
                <Icon name="triangle-exclamation" /> Room {{ entry.room }} is out of order. Give this guest another room.
              </p>
              <p v-else-if="entry.room_state === 'ready'" class="mt-4 flex items-center gap-2 rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">
                <Icon name="circle-check" /> Room {{ entry.room }} is ready. Call the guest and check them in.
              </p>
              <ol v-else data-tour="fd.queue.progress" class="isolate mt-5 grid grid-cols-4" :aria-label="`Room progress for ${entry.guest}`">
                <li v-for="(step, index) in roomSteps(entry.room_state)" :key="step.label" class="relative flex flex-col items-center px-1 text-center">
                  <span
                    v-if="index > 0"
                    class="absolute right-1/2 top-2.5 h-0.5 w-full -translate-y-1/2"
                    :class="step.state === 'later' ? 'bg-brand-line' : 'bg-brand'"
                    aria-hidden="true"
                  />
                  <span
                    class="relative z-10 flex size-5 items-center justify-center rounded-full border-2 text-xs"
                    :class="{
                      'border-brand bg-brand text-white': step.state === 'done',
                      'border-amber-600 bg-white': step.state === 'now',
                      'border-gray-300 bg-white': step.state === 'later',
                    }"
                    aria-hidden="true"
                  >
                    <Icon v-if="step.state === 'done'" name="check" class="fa-xs" />
                    <span v-else-if="step.state === 'now'" class="size-2 rounded-full bg-amber-600" />
                  </span>
                  <span
                    class="mt-1.5 text-xs"
                    :class="{
                      'text-muted': step.state === 'later',
                      'font-semibold text-amber-800': step.state === 'now',
                      'text-ink': step.state === 'done',
                    }"
                  >
                    {{ step.label }}<span class="sr-only">{{ step.state === 'done' ? ' (done)' : step.state === 'later' ? ' (not yet)' : ' (now)' }}</span>
                  </span>
                </li>
              </ol>

              <p v-if="entry.overdue" class="mt-4 flex items-center gap-2 rounded-lg bg-rose-50 px-3 py-2 text-sm text-rose-800">
                <Icon name="triangle-exclamation" /> Promised for {{ clockTime(entry.expected_ready_at) }}. Give the guest a new time.
              </p>

              <dl v-if="detailsOf(entry).length" data-tour="fd.queue.details" class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 md:grid-cols-3">
                <div v-for="detail in detailsOf(entry)" :key="detail.label" class="min-w-0" :class="{ 'col-span-full': detail.wide }">
                  <dt class="text-xs text-muted">{{ detail.label }}</dt>
                  <dd class="break-words text-sm text-ink">{{ detail.value }}</dd>
                </div>
              </dl>

              <Alert v-if="actionError?.id === entry.id" role="alert" class="mt-4 mb-0! rounded-lg!" :message="actionError.message" />

              <div class="mt-4 flex flex-wrap items-center gap-2">
                <button
                  v-if="entry.room_state === 'ready'"
                  data-tour="fd.queue.checkin"
                  type="button"
                  class="inline-flex h-9 items-center gap-2 rounded-lg bg-brand px-4 text-sm font-semibold text-white hover:bg-brand-dark"
                  @click="openCheckIn(entry)"
                >
                  <Icon name="key" /> Check in
                </button>
                <button
                  v-for="room in entry.other_ready_rooms.slice(0, 2)"
                  :key="room.id"
                  data-tour="fd.queue.use-room"
                  type="button"
                  :disabled="busyId === entry.id"
                  :title="`Room ${room.number} is clean and free for this stay`"
                  class="inline-flex h-9 items-center gap-2 rounded-lg border border-emerald-600 bg-white px-3 text-sm font-medium text-emerald-800 hover:bg-emerald-50 disabled:opacity-50"
                  @click="useRoom(entry, room)"
                >
                  Use room {{ room.number }}
                </button>
                <RouterLink
                  v-if="entry.room_state === 'no_room' && !entry.other_ready_rooms.length"
                  data-tour="fd.queue.room-plan"
                  to="/front-desk/tape-chart"
                  class="inline-flex h-9 items-center rounded-lg border border-brand-line bg-white px-3 text-sm font-medium text-ink hover:bg-gray-100"
                >
                  Open Room Plan
                </RouterLink>

                <div class="ml-auto flex items-center">
                  <button
                    v-if="entry.room_state !== 'ready' || entry.rush"
                    data-tour="fd.queue.rush"
                    type="button"
                    :disabled="busyId === entry.id"
                    class="h-9 rounded-lg px-3 text-sm text-ink hover:bg-gray-100 disabled:opacity-50"
                    @click="toggleRush(entry)"
                  >
                    {{ entry.rush ? 'Undo top' : 'Move to top' }}
                  </button>
                  <button
                    data-tour="fd.queue.edit"
                    type="button"
                    :aria-label="`Edit ${entry.guest}`"
                    class="h-9 rounded-lg px-3 text-sm text-ink hover:bg-gray-100"
                    @click="openForm({ id: entry.id, guest: entry.guest }, entry)"
                  >
                    Edit
                  </button>
                  <button
                    data-tour="fd.queue.remove"
                    type="button"
                    :aria-label="`Remove ${entry.guest} from the queue`"
                    :disabled="busyId === entry.id"
                    class="h-9 rounded-lg px-3 text-sm text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                    @click="removeFromQueue(entry)"
                  >
                    Remove
                  </button>
                </div>
              </div>
            </li>
          </ol>
        </section>
      </div>

      <!-- Arrivals that can join the queue, by the time they said they would come. -->
      <section data-tour="fd.queue.expected" aria-labelledby="expected-title" class="min-w-0 rounded-xl border border-brand-line bg-white">
        <header class="px-5 py-4" :class="{ 'border-b border-brand-line': data || loading }">
          <h2 id="expected-title" class="flex items-center gap-2 text-lg font-semibold text-ink">
            Expected today
            <span v-if="data" class="rounded-full bg-gray-50 px-2 py-0.5 text-xs font-medium tabular-nums text-ink ring-1 ring-brand-line">{{ expected.length }}</span>
          </h2>
          <p class="mt-0.5 text-xs text-muted">Guest at the desk and the room is not ready? Press Arrived early.</p>
        </header>

        <div v-if="!data && loading" class="flex justify-center py-14"><Spinner /></div>

        <p v-else-if="data && !expected.length" class="px-5 py-14 text-center text-sm text-muted">No other guests are due today.</p>

        <ul v-else-if="data" class="divide-y divide-brand-line">
          <li v-for="arrival in expected" :key="arrival.id" data-tour="fd.queue.arrival" class="flex items-center gap-3 px-5 py-3">
            <p class="w-12 shrink-0 text-sm tabular-nums" :class="arrival.eta ? 'font-semibold text-ink' : 'text-xs text-muted'">{{ arrival.eta ?? 'No time' }}</p>
            <div class="min-w-0 flex-1">
              <p class="break-words text-sm font-semibold text-ink">
                {{ arrival.guest }} <Icon v-if="arrival.vip" name="crown" class="ml-1 text-amber-600" title="VIP" />
              </p>
              <p class="text-xs text-muted">{{ arrival.room_type }}, {{ arrival.room ? `Room ${arrival.room}` : 'no room yet' }}</p>
              <p class="text-xs text-muted">{{ arrival.code }}</p>
            </div>
            <button
              data-tour="fd.queue.arrived-early"
              type="button"
              :aria-label="`Arrived early: ${arrival.guest}`"
              class="h-9 shrink-0 rounded-lg border border-brand-line bg-white px-3 text-sm font-medium text-ink hover:bg-gray-100"
              @click="openForm({ id: arrival.id, guest: arrival.guest }, null)"
            >
              Arrived early
            </button>
          </li>
        </ul>
      </section>
    </div>
  </div>

  <!-- Add or edit -->
  <div v-if="formOpen" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />
  <aside data-tour="fd.queue.form"
    v-if="formOpen && formFor"
    ref="sidebar"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none"
    role="dialog"
    aria-labelledby="arrival-queue-form-title"
    tabindex="-1"
    @keydown.esc="formOpen = false"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div>
        <h2 id="arrival-queue-form-title" class="text-lg font-semibold text-ink">
          {{ formFor.editing ? 'Update the wait' : 'Guest arrived early' }}
        </h2>
        <p class="text-sm text-muted">{{ formFor.guest }}</p>
      </div>
      <button type="button" aria-label="Close" class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink" @click="formOpen = false">
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-5 overflow-y-auto p-6">
      <Alert class="rounded-lg!" :message="formError" />

      <p v-if="!formFor.editing" class="rounded-xl bg-gray-50 p-3 text-xs text-muted">
        The arrival time is recorded now. The booking stays as it is, and housekeeping sees this guest's room as a rush clean.
        Tell the guest an honest time: the last guest's check-out time is not the time the room will be ready.
      </p>

      <label class="block text-sm font-medium text-ink">
        Expected ready time (optional)
        <input data-tour="fd.queue.form.ready" v-model="form.expectedReady" type="time" class="mt-1 block w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 sm:w-48" />
        <span class="mt-1 block text-xs font-normal text-muted">The time you told the guest. The queue flags it when it passes.</span>
      </label>

      <label class="block text-sm font-medium text-ink">
        Guest's mobile number
        <input data-tour="fd.queue.form.contact" v-model="form.contact" maxlength="50" type="tel" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>

      <label class="block text-sm font-medium text-ink">
        Note
        <input data-tour="fd.queue.form.note"
          v-model="form.note"
          maxlength="255"
          placeholder="e.g. Luggage tag 14, waiting at the lobby cafe"
          class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </label>

      <label data-tour="fd.queue.form.rush" class="flex items-center gap-2 text-sm text-ink">
        <input v-model="form.rush" type="checkbox" class="h-4 w-4 text-brand focus:ring-brand/30" />
        Move to the top of the queue
      </label>
    </div>

    <footer class="flex justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button data-tour="fd.queue.form.cancel" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="formOpen = false">Cancel</button>
      <button data-tour="fd.queue.form.save"
        type="button"
        :disabled="saving"
        class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-50"
        @click="saveForm"
      >
        {{ saving ? 'Saving…' : formFor.editing ? 'Save' : 'Add to queue' }}
      </button>
    </footer>
  </aside>

  <CheckInSidebar
    v-if="checkInDetail && workingProperty.id !== null"
    :property-id="workingProperty.id"
    :detail="checkInDetail"
    :currency="currency"
    @close="checkInDetail = null"
    @checked-in="onCheckedIn"
  />
</template>
