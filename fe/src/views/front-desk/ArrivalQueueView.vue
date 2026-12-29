<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import { api, errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import type { ReservationDetail } from '@/lib/reservation-detail'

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
const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')

const data = ref<QueueData | null>(null)
const loadError = ref('')
const actionError = ref('')
const loading = ref(false)
const updatedAt = ref<Date | null>(null)
const busyId = ref<number | null>(null)

// Guests whose room is ready come first, since the desk can act on them now. The rest keep the server's order.
const readyEntries = computed(() => data.value?.queue.filter((entry) => entry.room_state === 'ready') ?? [])
const waitingEntries = computed(() => data.value?.queue.filter((entry) => entry.room_state !== 'ready') ?? [])
const queueGroups = computed(() =>
  [
    { key: 'ready', title: 'Ready to check in', hint: '', entries: readyEntries.value },
    { key: 'waiting', title: 'Waiting for a room', hint: 'Guests moved to the top come first, then VIPs, then by arrival time.', entries: waitingEntries.value },
  ].filter((group) => group.entries.length > 0),
)

// By the time the guest said they would come. Guests who gave no time are last.
const expected = computed(() => [...(data.value?.expected ?? [])].sort((a, b) => (a.eta ?? '99').localeCompare(b.eta ?? '99')))

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  loadError.value = ''
  try {
    await readPage<{ data: QueueData }>(`${base()}/arrival-queue`, (body) => {
      data.value = body.data
    })
    updatedAt.value = new Date()
  } catch (e) {
    loadError.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

let timer: ReturnType<typeof setInterval> | null = null

onMounted(() => {
  timer = setInterval(load, REFRESH_SECONDS * 1000)
})

onUnmounted(() => {
  if (timer !== null) clearInterval(timer)
})

watch(() => workingProperty.id, load, { immediate: true })

function clockTime(value: string | Date | null): string {
  if (value === null) return '—'
  return new Date(value).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}

function hoursAndMinutes(value: string | null): string {
  if (value === null) return ''
  const date = new Date(value)
  return `${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
}

function waited(minutes: number): string {
  if (minutes < 60) return `${minutes} min`
  return `${Math.floor(minutes / 60)} h ${minutes % 60} min`
}

async function runAction(id: number, action: () => Promise<unknown>) {
  busyId.value = id
  actionError.value = ''
  try {
    await action()
    await load()
  } catch (e) {
    actionError.value = errorMessage(e)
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
  actionError.value = ''
  try {
    const res = await api.get<{ data: ReservationDetail }>(`${base()}/reservations/${entry.id}`)
    checkInDetail.value = res.data.data
  } catch (e) {
    actionError.value = errorMessage(e)
  }
}

async function onCheckedIn() {
  checkInDetail.value = null
  await load()
}

// Add or edit sidebar -------------------------------------------------------

const formOpen = ref(false)
const formFor = ref<{ id: number; guest: string; editing: boolean } | null>(null)
const form = ref({ expectedReady: '', contact: '', note: '', rush: false })
const formError = ref('')
const saving = ref(false)
const sidebar = ref<HTMLElement | null>(null)

async function openForm(target: { id: number; guest: string }, entry: QueueEntry | null) {
  formFor.value = { id: target.id, guest: target.guest, editing: entry !== null }
  form.value = {
    expectedReady: entry ? hoursAndMinutes(entry.expected_ready_at) : '',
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
    expected_ready: form.value.expectedReady || null,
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
  <h1 class="sr-only">Early Arrival Queue</h1>
  <Alert :message="loadError" />
  <Alert :message="actionError" />
  <!-- Read out when a room becomes ready, since the list refreshes by itself. -->
  <p class="sr-only" role="status">{{ readyEntries.map((entry) => `Room ${entry.room} is ready for ${entry.guest}.`).join(' ') }}</p>

  <div class="grid gap-4 xl:min-h-[calc(100dvh-6rem)] xl:grid-cols-2">
    <section aria-labelledby="queue-title" class="min-w-0 rounded-sm bg-white ring-1 ring-brand-line">
      <header class="flex min-h-16 flex-wrap items-center justify-between gap-x-4 gap-y-1 border-b border-brand-line px-5 py-3">
        <h2 id="queue-title" class="font-semibold text-ink">
          Queue <span v-if="data" class="ml-1 font-normal tabular-nums text-muted">{{ data.queue.length }}</span>
        </h2>
        <div class="flex items-center gap-2 text-xs text-muted">
          <span v-if="updatedAt" :title="`Refreshes every ${REFRESH_SECONDS} seconds`">Updated {{ clockTime(updatedAt) }}</span>
          <button
            type="button"
            aria-label="Refresh"
            title="Refresh"
            class="flex h-9 w-9 items-center justify-center rounded-xs text-ink hover:bg-gray-200 disabled:opacity-50"
            :disabled="loading"
            @click="load"
          >
            <Icon name="arrows-rotate" />
          </button>
        </div>
      </header>

      <div v-if="!data && loading" class="flex justify-center py-14"><Spinner /></div>

      <div v-else-if="data && !data.queue.length" class="px-5 py-14 text-center text-sm">
        <p class="font-semibold text-ink">No one is waiting for a room.</p>
        <p class="mx-auto mt-1 max-w-sm text-muted">When a guest arrives before their room is ready, find them under Expected today and press Guest arrived early.</p>
      </div>

      <div v-for="group in queueGroups" :key="group.key" class="border-b border-brand-line last:border-0">
        <div class="px-5 pt-4">
          <h3 class="text-sm font-semibold" :class="group.key === 'ready' ? 'text-emerald-800' : 'text-ink'">{{ group.title }}</h3>
          <p v-if="group.hint" class="text-xs text-muted">{{ group.hint }}</p>
        </div>

        <ol class="divide-y divide-brand-line">
          <li v-for="entry in group.entries" :key="entry.id" class="px-5 py-4">
            <div class="flex items-start gap-4">
              <!-- The room as a key tag, as on Guests in Hotel. -->
              <span
                v-if="entry.room"
                class="inline-flex h-7 min-w-18 shrink-0 items-center gap-2.5 rounded-l-full rounded-r-xs pl-2.5 pr-3 text-sm font-semibold tabular-nums text-white"
                :class="group.key === 'ready' ? 'bg-emerald-700' : 'bg-brand'"
              >
                <span class="size-2 shrink-0 rounded-full bg-white" aria-hidden="true" />
                <span class="sr-only">Room</span>{{ entry.room }}
              </span>
              <span
                v-else
                class="inline-flex h-7 min-w-18 shrink-0 items-center gap-2.5 whitespace-nowrap rounded-l-full rounded-r-xs border border-dashed border-amber-700 pl-2.5 pr-3 text-xs font-semibold text-amber-800"
              >
                <span class="size-2 shrink-0 rounded-full border border-amber-700" aria-hidden="true" />
                No room
              </span>

              <div class="min-w-0 flex-1">
                <p class="font-semibold text-ink">
                  {{ entry.guest }}
                  <Icon v-if="entry.vip" name="crown" class="ml-1 text-amber-600" title="VIP" />
                  <span v-if="entry.rush" class="ml-1 whitespace-nowrap rounded-xs bg-brand-soft px-1.5 py-0.5 text-xs font-medium text-brand">Moved to top</span>
                </p>
                <p class="text-xs text-muted">{{ entry.room_type }}, {{ entry.code }}</p>
              </div>

              <div class="shrink-0 text-right">
                <p class="text-sm font-semibold tabular-nums text-ink">{{ waited(entry.waited_minutes) }}</p>
                <p class="text-xs text-muted">since {{ clockTime(entry.arrived_at) }}</p>
              </div>
            </div>

            <!-- Where the room is on its way to the guest. An out-of-order room is not on its way at all. -->
            <p v-if="entry.room_state === 'out_of_order'" class="mt-4 rounded-xs bg-rose-50 px-3 py-2 text-sm text-rose-800">
              Room {{ entry.room }} is out of order. Give this guest another room.
            </p>
            <ol v-else class="mt-4 grid grid-cols-4 gap-1" :aria-label="`Room progress for ${entry.guest}`">
              <li v-for="step in roomSteps(entry.room_state)" :key="step.label">
                <span class="block h-1.5 overflow-hidden rounded-full" :class="{ 'bg-gray-200': step.state === 'later', 'bg-amber-200': step.state === 'now' }">
                  <span
                    v-if="step.state === 'done' || (step.state === 'now' && entry.room_state === 'cleaning')"
                    class="block h-full"
                    :class="step.state === 'now' ? 'w-1/2 bg-amber-600' : group.key === 'ready' ? 'bg-emerald-600' : 'bg-brand'"
                  />
                </span>
                <span
                  class="mt-1.5 block pr-1 text-xs"
                  :class="{
                    'text-muted': step.state === 'later',
                    'font-semibold text-amber-800': step.state === 'now',
                    'text-ink': step.state === 'done',
                  }"
                >
                  {{ step.label }}<span class="sr-only">{{ step.state === 'done' ? ' (done)' : step.state === 'later' ? ' (not yet)' : '' }}</span>
                </span>
              </li>
            </ol>

            <p v-if="entry.expected_ready_at && entry.room_state !== 'ready'" class="mt-3 text-sm" :class="entry.overdue ? 'font-semibold text-rose-700' : 'text-ink'">
              <template v-if="entry.overdue">Promised for {{ clockTime(entry.expected_ready_at) }}. Give the guest a new time.</template>
              <template v-else>Promised for {{ clockTime(entry.expected_ready_at) }}</template>
            </p>

            <dl class="mt-3 grid gap-x-6 gap-y-1 text-xs sm:grid-cols-2">
              <div v-if="entry.contact" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Call</dt>
                <dd class="min-w-0 break-words text-ink">{{ entry.contact }}</dd>
              </div>
              <div v-if="entry.room_code" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Room status</dt>
                <dd class="min-w-0 break-words text-ink">{{ roomCodeLabels[entry.room_code] }} ({{ entry.room_code }})</dd>
              </div>
              <div v-if="entry.eta" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Planned arrival</dt>
                <dd class="min-w-0 break-words text-ink">{{ entry.eta }}</dd>
              </div>
              <div v-if="entry.cleaning_task" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Cleaning task</dt>
                <dd class="min-w-0 break-words text-ink">{{ entry.cleaning_task.code }}, {{ entry.cleaning_task.status }}, {{ entry.cleaning_task.priority }}</dd>
              </div>
              <div v-if="entry.note" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Note</dt>
                <dd class="min-w-0 break-words text-ink">{{ entry.note }}</dd>
              </div>
              <div v-if="entry.special_requests" class="flex gap-2">
                <dt class="w-24 shrink-0 text-muted">Request</dt>
                <dd class="min-w-0 break-words text-ink">{{ entry.special_requests }}</dd>
              </div>
            </dl>

            <div class="mt-3 flex flex-wrap items-center gap-2">
              <button
                v-if="entry.room_state === 'ready'"
                type="button"
                class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-1.5 text-sm font-semibold text-white hover:bg-brand-dark"
                @click="openCheckIn(entry)"
              >
                <Icon name="key" /> Check in
              </button>
              <button
                v-for="room in entry.other_ready_rooms.slice(0, 2)"
                :key="room.id"
                type="button"
                :disabled="busyId === entry.id"
                :title="`Room ${room.number} is clean and free for this stay`"
                class="rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-emerald-600 hover:bg-emerald-50 disabled:opacity-50"
                @click="useRoom(entry, room)"
              >
                Use room {{ room.number }}
              </button>
              <RouterLink
                v-if="entry.room_state === 'no_room' && !entry.other_ready_rooms.length"
                to="/front-desk/tape-chart"
                class="rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200"
              >
                Open Room Plan
              </RouterLink>

              <div class="ml-auto flex items-center">
                <button v-if="entry.room_state !== 'ready' || entry.rush" type="button" :disabled="busyId === entry.id" class="rounded-xs px-2 py-1.5 text-sm text-ink hover:bg-gray-200 disabled:opacity-50" @click="toggleRush(entry)">
                  {{ entry.rush ? 'Undo top' : 'Move to top' }}
                </button>
                <button type="button" :aria-label="`Edit ${entry.guest}`" class="rounded-xs px-2 py-1.5 text-sm text-ink hover:bg-gray-200 disabled:opacity-50" @click="openForm({ id: entry.id, guest: entry.guest }, entry)">
                  Edit
                </button>
                <button
                  type="button"
                  :aria-label="`Remove ${entry.guest} from the queue`"
                  :disabled="busyId === entry.id"
                  class="rounded-xs px-2 py-1.5 text-sm text-rose-700 hover:bg-rose-50 disabled:opacity-50"
                  @click="removeFromQueue(entry)"
                >
                  Remove
                </button>
              </div>
            </div>
          </li>
        </ol>
      </div>
    </section>

    <!-- Arrivals that can join the queue, by the time they said they would come. -->
    <section aria-labelledby="expected-title" class="min-w-0 rounded-sm bg-white ring-1 ring-brand-line">
      <header class="flex min-h-16 items-center border-b border-brand-line px-5 py-3">
        <h2 id="expected-title" class="font-semibold text-ink">
          Expected today <span v-if="data" class="ml-1 font-normal tabular-nums text-muted">{{ expected.length }}</span>
        </h2>
      </header>

      <div v-if="!data && loading" class="flex justify-center py-14"><Spinner /></div>

      <p v-else-if="data && !expected.length" class="px-5 py-14 text-center text-sm text-muted">No other guests are due today.</p>

      <template v-else-if="data">
        <p class="px-5 pt-4 text-xs text-muted">If a guest is at the desk and the room is not ready, press Guest arrived early.</p>
        <ul class="divide-y divide-brand-line">
          <li v-for="arrival in expected" :key="arrival.id" class="flex flex-wrap items-center gap-x-4 gap-y-2 px-5 py-3">
            <p class="w-14 shrink-0 text-sm tabular-nums" :class="arrival.eta ? 'font-semibold text-ink' : 'text-muted'">{{ arrival.eta ?? 'No time' }}</p>
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-ink">
                {{ arrival.guest }} <Icon v-if="arrival.vip" name="crown" class="ml-1 text-amber-600" title="VIP" />
              </p>
              <p class="text-xs text-muted">{{ arrival.room_type }}, {{ arrival.room ? `Room ${arrival.room}` : 'no room yet' }}</p>
              <p class="text-xs text-muted">{{ arrival.code }}</p>
            </div>
            <button
              type="button"
              class="rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200"
              @click="openForm({ id: arrival.id, guest: arrival.guest }, null)"
            >
              Guest arrived early
            </button>
          </li>
        </ul>
      </template>
    </section>
  </div>

  <!-- Add or edit -->
  <div v-if="formOpen" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />
  <aside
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
      <button type="button" aria-label="Close" class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-gray-200 hover:text-ink" @click="formOpen = false">
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-5 overflow-y-auto p-6">
      <Alert :message="formError" />

      <p v-if="!formFor.editing" class="rounded-sm bg-gray-50 p-3 text-xs text-muted">
        The arrival time is recorded now. The booking stays as it is, and housekeeping sees this guest's room as a rush clean.
        Tell the guest an honest time: the last guest's check-out time is not the time the room will be ready.
      </p>

      <label class="block text-sm font-medium text-ink">
        Expected ready time (optional)
        <input v-model="form.expectedReady" type="time" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 sm:w-48" />
        <span class="mt-1 block text-xs font-normal text-muted">The time you told the guest. The queue flags it when it passes.</span>
      </label>

      <label class="block text-sm font-medium text-ink">
        Guest's mobile number
        <input v-model="form.contact" maxlength="50" type="tel" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </label>

      <label class="block text-sm font-medium text-ink">
        Note
        <input
          v-model="form.note"
          maxlength="255"
          placeholder="e.g. Luggage tag 14, waiting at the lobby cafe"
          class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </label>

      <label class="flex items-center gap-2 text-sm text-ink">
        <input v-model="form.rush" type="checkbox" class="h-4 w-4 text-brand focus:ring-brand/30" />
        Move to the top of the queue
      </label>
    </div>

    <footer class="flex justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="formOpen = false">Cancel</button>
      <button
        type="button"
        :disabled="saving"
        class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:opacity-50"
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
