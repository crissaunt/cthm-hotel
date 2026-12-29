<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { canSupervise, canUpdate, hkUrl, loadBoard, priorities, priorityStyles, shortDateTime, type BoardRoom, type MaintenanceRequest } from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const requests = ref<MaintenanceRequest[]>([])
const rooms = ref<BoardRoom[]>([])
const show = ref<'open' | 'closed' | 'all'>('open')
const error = ref('')
const notice = ref('')
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const formOpen = ref(false)
const form = ref({ subject: '', room_id: '' as string | number, priority: 'Medium', description: '', out_of_order: false })

// The request whose resolution box is open.
const resolving = ref<number | null>(null)
const resolution = ref('')

const startLoad = newestLoad()

async function load() {
  const isNewest = startLoad()
  try {
    await readPage<{ data: MaintenanceRequest[] }>(hkUrl('maintenance'), (body) => {
      if (isNewest()) requests.value = body.data
    }, { status: show.value })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(async () => {
  await load()
  try {
    rooms.value = (await loadBoard()).rooms
  } catch {
    rooms.value = []
  }
})
watch(show, load)

async function raise() {
  saving.value = true
  errors.value = {}
  error.value = ''
  try {
    await api.post(hkUrl('maintenance'), {
      ...form.value,
      room_id: form.value.room_id ? Number(form.value.room_id) : null,
      description: form.value.description || null,
    })
    notice.value = `Maintenance request "${form.value.subject}" raised.`
    form.value = { subject: '', room_id: '', priority: 'Medium', description: '', out_of_order: false }
    formOpen.value = false
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = Object.keys(errors.value).length ? '' : errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function setStatus(request: MaintenanceRequest, status: string) {
  error.value = ''
  try {
    await api.patch(hkUrl(`maintenance/${request.id}`), { status, resolution_note: status === 'Resolved' ? resolution.value : null })
    notice.value = `${request.code} is ${status}.${status === 'Resolved' && request.room_status === 'Out of Order' ? ' Room ' + request.room_number + ' is still Out of Order: put it back on the Room Board.' : ''}`
    resolving.value = null
    resolution.value = ''
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <Alert :message="error" />
  <Alert :message="notice" tone="success" />

  <section class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">Maintenance</h1>
      <p class="mt-1 text-sm text-muted">Repairs housekeeping has found in rooms and public areas.</p>
    </div>
    <button v-if="canUpdate()" type="button" class="flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white" @click="formOpen = !formOpen">
      <Icon name="plus" /> New request
    </button>
  </section>

  <form v-if="formOpen" class="mt-6 grid gap-3 rounded-sm bg-white p-5 ring-1 ring-brand-line md:grid-cols-4" @submit.prevent="raise">
    <label class="text-sm text-muted md:col-span-2">
      What needs fixing?
      <input v-model="form.subject" type="text" required placeholder="Air conditioning leaking" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
      <span v-if="errors.subject" class="text-xs text-rose-700">{{ errors.subject }}</span>
    </label>
    <label class="text-sm text-muted">
      Room
      <select v-model="form.room_id" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line">
        <option value="">No room (public area)</option>
        <option v-for="room in rooms" :key="room.id" :value="room.id">{{ room.room_number }}</option>
      </select>
      <span v-if="errors.room_id" class="text-xs text-rose-700">{{ errors.room_id }}</span>
    </label>
    <label class="text-sm text-muted">
      Priority
      <select v-model="form.priority" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line">
        <option v-for="priority in priorities" :key="priority" :value="priority">{{ priority }}</option>
      </select>
    </label>
    <label class="text-sm text-muted md:col-span-3">
      Details
      <input v-model="form.description" type="text" placeholder="Water dripping onto the carpet under the unit" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line" />
    </label>
    <label v-if="canSupervise()" class="flex items-center gap-2 self-end pb-2 text-sm text-ink">
      <input v-model="form.out_of_order" type="checkbox" class="accent-brand" />
      Take the room out of order
    </label>
    <p v-if="errors.out_of_order" class="text-xs text-rose-700 md:col-span-4">{{ errors.out_of_order }}</p>
    <div class="md:col-span-4">
      <button type="submit" :disabled="saving" class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">{{ saving ? 'Saving…' : 'Raise request' }}</button>
    </div>
  </form>

  <div class="mt-6 flex gap-2" role="tablist" aria-label="Requests">
    <button
      v-for="item in [{ key: 'open', label: 'Open' }, { key: 'closed', label: 'Done' }, { key: 'all', label: 'All' }] as const"
      :key="item.key"
      type="button"
      role="tab"
      class="rounded-sm px-4 py-2 text-sm ring-1"
      :class="show === item.key ? 'bg-brand text-white ring-brand' : 'bg-white text-ink/80 ring-brand-line hover:ring-brand'"
      :aria-selected="show === item.key"
      @click="show = item.key"
    >
      {{ item.label }}
    </button>
  </div>

  <p v-if="!requests.length" class="mt-4 rounded-sm bg-white p-6 text-sm text-muted ring-1 ring-brand-line">No requests here.</p>

  <div class="mt-4 space-y-3">
    <article v-for="request in requests" :key="request.id" class="rounded-sm bg-white p-4 ring-1" :class="request.overdue ? 'ring-rose-300' : 'ring-brand-line'">
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div>
          <p class="font-medium text-ink">{{ request.subject }}</p>
          <p class="text-xs text-muted">
            {{ request.code }} · {{ request.room_number ? `Room ${request.room_number}` : 'No room' }}
            <template v-if="request.room_status === 'Out of Order'"> (Out of Order)</template>
            · raised {{ shortDateTime(request.created_at) }}<template v-if="request.reported_by"> by {{ request.reported_by }}</template>
          </p>
          <p v-if="request.description" class="mt-1 text-sm text-ink/80">{{ request.description }}</p>
          <p v-if="request.resolution_note" class="mt-1 text-sm text-emerald-800">Fixed: {{ request.resolution_note }}</p>
        </div>
        <div class="flex flex-wrap items-center gap-2 text-xs">
          <span class="rounded-xs px-2 py-0.5" :class="priorityStyles[request.priority]">{{ request.priority }}</span>
          <span class="rounded-xs bg-gray-100 px-2 py-0.5 text-ink/80">{{ request.status }}</span>
          <span v-if="request.overdue" class="rounded-xs bg-rose-100 px-2 py-0.5 text-rose-800">Overdue</span>
        </div>
      </div>

      <div v-if="canUpdate() && (request.status === 'Open' || request.status === 'In Progress')" class="mt-3">
        <form v-if="resolving === request.id" class="flex flex-wrap gap-2" @submit.prevent="setStatus(request, 'Resolved')">
          <input v-model="resolution" required type="text" placeholder="What was done?" class="min-w-64 flex-1 rounded-xs px-3 py-2 text-sm ring-1 ring-brand-line" />
          <button type="submit" class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white">Mark resolved</button>
          <button type="button" class="rounded-xs px-3 py-2 text-xs ring-1 ring-brand-line" @click="resolving = null">Cancel</button>
        </form>
        <div v-else class="flex flex-wrap gap-2">
          <button v-if="request.status === 'Open'" type="button" class="rounded-xs px-3 py-2 text-xs font-semibold text-brand ring-1 ring-brand" @click="setStatus(request, 'In Progress')">Start work</button>
          <button type="button" class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white" @click="resolving = request.id">Resolve</button>
          <button type="button" class="rounded-xs px-3 py-2 text-xs text-muted ring-1 ring-brand-line" @click="setStatus(request, 'Cancelled')">Cancel request</button>
        </div>
      </div>
    </article>
  </div>
</template>
