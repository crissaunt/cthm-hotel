<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import CheckInSidebar from '@/components/CheckInSidebar.vue'
import { api, errorMessage } from '@/lib/api'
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

const roomStateLabels: Record<RoomState, string> = {
  no_room: 'No room assigned yet',
  occupied: 'Last guest still in the room',
  dirty: 'Waiting for housekeeping',
  cleaning: 'Being cleaned',
  out_of_order: 'Out of order: give another room',
  ready: 'Ready',
}

const queueStatusStyles: Record<string, string> = {
  'Arrived – Waiting': 'bg-gray-100 text-ink/80',
  'Room Pending': 'bg-amber-50 text-amber-800',
  'Ready for Check-in': 'bg-emerald-50 text-emerald-800',
}

const base = () => `/properties/${workingProperty.id}`
const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')

const data = ref<QueueData | null>(null)
const loadError = ref('')
const actionError = ref('')
const loading = ref(false)
const updatedAt = ref<Date | null>(null)
const busyId = ref<number | null>(null)

const readyEntries = computed(() => data.value?.queue.filter((entry) => entry.queue_status === 'Ready for Check-in') ?? [])

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  loadError.value = ''
  try {
    const res = await api.get<{ data: QueueData }>(`${base()}/arrival-queue`)
    data.value = res.data.data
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
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Early Arrival Queue</h1>
        <p class="mt-1 max-w-2xl text-sm text-muted">
          Guests with a booking for today who have arrived before their room is ready. Record their arrival, keep them informed,
          and check them in when the room shows Ready. This is not the booking Waitlist.
        </p>
      </div>
      <div class="flex items-center gap-3 text-xs text-muted">
        <span v-if="updatedAt">Updated {{ clockTime(updatedAt) }} · refreshes every {{ REFRESH_SECONDS }} s</span>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:opacity-50"
          :disabled="loading"
          @click="load"
        >
          <Icon name="arrows-rotate" /> Refresh
        </button>
      </div>
    </div>

    <Alert :message="loadError" />
    <Alert :message="actionError" />

    <dl v-if="data" class="mt-6 grid grid-cols-2 gap-3 lg:grid-cols-4">
      <div class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
        <dt class="text-xs text-muted">Today's arrivals</dt>
        <dd class="mt-1 text-lg font-bold text-ink">{{ data.tiles.todays_arrivals }}</dd>
      </div>
      <div class="rounded-sm bg-white p-4 ring-1 ring-brand-line">
        <dt class="text-xs text-muted">Early arrivals waiting</dt>
        <dd class="mt-1 text-lg font-bold text-ink">{{ data.tiles.waiting }}</dd>
      </div>
      <div class="rounded-sm bg-emerald-50 p-4 ring-1 ring-emerald-200">
        <dt class="text-xs text-emerald-800">Ready for check-in</dt>
        <dd class="mt-1 text-lg font-bold text-emerald-900">{{ data.tiles.ready }}</dd>
      </div>
      <div class="rounded-sm bg-amber-50 p-4 ring-1 ring-amber-200">
        <dt class="text-xs text-amber-800">Rooms being cleaned</dt>
        <dd class="mt-1 text-lg font-bold text-amber-900">{{ data.tiles.being_cleaned }}</dd>
      </div>
    </dl>

    <!-- Ready notification for the front desk -->
    <ul v-if="readyEntries.length" class="mt-4 space-y-2" aria-live="polite">
      <li v-for="entry in readyEntries" :key="entry.id" class="flex flex-wrap items-center justify-between gap-3 rounded-sm bg-emerald-50 p-3 ring-1 ring-emerald-200">
        <p class="text-sm text-emerald-900">
          <Icon name="bell-concierge" /> Room {{ entry.room }} is ready for <span class="font-semibold">{{ entry.guest }}</span>.
          <template v-if="entry.contact"> Call {{ entry.contact }}.</template>
          <template v-if="entry.note"> ({{ entry.note }})</template>
        </p>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs bg-brand px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-dark"
          @click="openCheckIn(entry)"
        >
          <Icon name="key" /> Check in
        </button>
      </li>
    </ul>

    <!-- Queue -->
    <h2 class="mt-8 font-semibold text-ink">
      Queue <span v-if="data" class="text-sm font-normal text-muted">· {{ data.queue.length }} waiting</span>
    </h2>
    <p class="text-xs text-muted">Order: moved to the top first, then VIP guests, then by arrival time.</p>

    <div class="mt-3 overflow-x-auto">
      <table class="w-full min-w-[64rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">#</th>
            <th scope="col" class="px-3 py-3 font-medium">Guest</th>
            <th scope="col" class="px-3 py-3 font-medium">Arrived</th>
            <th scope="col" class="px-3 py-3 font-medium">Room</th>
            <th scope="col" class="px-3 py-3 font-medium">Room status</th>
            <th scope="col" class="px-3 py-3 font-medium">Queue status</th>
            <th scope="col" class="px-3 py-3 font-medium">Waiting</th>
            <th scope="col" class="px-3 py-3 font-medium">Expected ready</th>
            <th scope="col" class="px-3 py-3 font-medium"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="(entry, index) in data?.queue ?? []" :key="entry.id" class="border-b border-brand-line align-top last:border-0">
            <td class="px-3 py-3 text-muted">{{ index + 1 }}</td>
            <td class="px-3 py-3">
              <p class="font-semibold text-ink">
                {{ entry.guest }}
                <Icon v-if="entry.vip" name="crown" class="text-amber-600" :title="'VIP'" />
                <span v-if="entry.rush" class="ml-1 rounded-xs bg-rose-50 px-1.5 py-0.5 text-xs font-medium text-rose-700">Top</span>
              </p>
              <p class="text-xs text-muted">{{ entry.code }}</p>
              <p v-if="entry.contact" class="text-xs text-muted"><Icon name="phone" /> {{ entry.contact }}</p>
              <p v-if="entry.note" class="text-xs text-muted">{{ entry.note }}</p>
              <p v-if="entry.special_requests" class="text-xs text-amber-700">Request: {{ entry.special_requests }}</p>
            </td>
            <td class="whitespace-nowrap px-3 py-3 text-ink">
              {{ clockTime(entry.arrived_at) }}
              <p v-if="entry.eta" class="text-xs text-muted">ETA {{ entry.eta }}</p>
            </td>
            <td class="px-3 py-3 text-ink">
              {{ entry.room ?? '—' }}
              <p class="text-xs text-muted">{{ entry.room_type }}</p>
            </td>
            <td class="px-3 py-3">
              <span v-if="entry.room_code" class="rounded-xs bg-gray-100 px-1.5 py-0.5 text-xs font-semibold text-ink" :title="roomCodeLabels[entry.room_code]">
                {{ entry.room_code }}
              </span>
              <p class="mt-1 text-xs" :class="entry.room_state === 'ready' ? 'text-emerald-700' : 'text-muted'">{{ roomStateLabels[entry.room_state] }}</p>
              <p v-if="entry.cleaning_task" class="text-xs text-muted">
                {{ entry.cleaning_task.code }} · {{ entry.cleaning_task.status }} · {{ entry.cleaning_task.priority }}
              </p>
            </td>
            <td class="px-3 py-3">
              <span class="whitespace-nowrap rounded-xs px-2 py-1 text-xs font-medium" :class="queueStatusStyles[entry.queue_status]">
                {{ entry.queue_status }}
              </span>
            </td>
            <td class="whitespace-nowrap px-3 py-3 text-ink">{{ waited(entry.waited_minutes) }}</td>
            <td class="whitespace-nowrap px-3 py-3">
              <span :class="entry.overdue ? 'font-semibold text-rose-700' : 'text-ink'">{{ clockTime(entry.expected_ready_at) }}</span>
              <p v-if="entry.overdue" class="text-xs text-rose-700">Overdue: update the guest</p>
            </td>
            <td class="px-3 py-3">
              <div class="flex flex-wrap justify-end gap-2">
                <button
                  v-if="entry.room_state === 'ready'"
                  type="button"
                  class="inline-flex items-center gap-1 rounded-xs bg-brand px-3 py-1.5 text-sm font-semibold text-white hover:bg-brand-dark"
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
                  class="rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-emerald-300 hover:bg-emerald-50 disabled:opacity-50"
                  @click="useRoom(entry, room)"
                >
                  Use room {{ room.number }}
                </button>
                <button
                  type="button"
                  :disabled="busyId === entry.id"
                  class="inline-flex items-center gap-1 rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:opacity-50"
                  @click="toggleRush(entry)"
                >
                  <Icon name="arrow-up" /> {{ entry.rush ? 'Undo top' : 'Move to top' }}
                </button>
                <button
                  type="button"
                  :aria-label="`Edit ${entry.guest}`"
                  class="rounded-xs bg-white px-2 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft"
                  @click="openForm({ id: entry.id, guest: entry.guest }, entry)"
                >
                  <Icon name="pen-to-square" />
                </button>
                <button
                  type="button"
                  :aria-label="`Take ${entry.guest} out of the queue`"
                  :disabled="busyId === entry.id"
                  class="rounded-xs bg-white px-2 py-1.5 text-sm text-rose-700 ring-1 ring-brand-line hover:bg-rose-50 disabled:opacity-50"
                  @click="removeFromQueue(entry)"
                >
                  <Icon name="xmark" />
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="data && !data.queue.length">
            <td colspan="9" class="px-3 py-10 text-center text-sm text-muted">No guests are waiting for a room.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Expected arrivals that can join the queue -->
    <h2 class="mt-8 font-semibold text-ink">Expected today</h2>
    <p class="text-xs text-muted">Bookings arriving today that have not checked in. When the guest is at the desk and the room is not ready, record the arrival.</p>
    <ul class="mt-3 divide-y divide-brand-line rounded-sm ring-1 ring-brand-line">
      <li v-for="arrival in data?.expected ?? []" :key="arrival.id" class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-sm">
        <div>
          <p class="font-semibold text-ink">
            {{ arrival.guest }} <Icon v-if="arrival.vip" name="crown" class="text-amber-600" />
          </p>
          <p class="text-xs text-muted">
            {{ arrival.code }} · {{ arrival.room_type }} · {{ arrival.room ? `Room ${arrival.room}` : 'No room yet' }}
            <template v-if="arrival.eta"> · ETA {{ arrival.eta }}</template>
          </p>
        </div>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft"
          @click="openForm({ id: arrival.id, guest: arrival.guest }, null)"
        >
          <Icon name="mug-hot" /> Guest arrived early
        </button>
      </li>
      <li v-if="data && !data.expected.length" class="px-4 py-6 text-center text-sm text-muted">No other arrivals expected today.</li>
    </ul>
  </section>

  <!-- Add or edit -->
  <div v-if="formOpen" class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" @click="formOpen = false" />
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
      <button type="button" aria-label="Close" class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink" @click="formOpen = false">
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
      <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="formOpen = false">Cancel</button>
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
