<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import {
  canSupervise,
  canUpdate,
  floorLabel,
  hkUrl,
  loadHousekeepers,
  readBoard,
  priorities,
  priorityStyles,
  roomStatuses,
  statusStyles,
  taskTypes,
  type BoardRoom,
  type Housekeeper,
  type RoomStatus,
} from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

type Filter = 'all' | RoomStatus | 'due-out' | 'has-task'

const rooms = ref<BoardRoom[]>([])
const housekeepers = ref<Housekeeper[]>([])
const businessDate = ref('')
const loaded = ref(false)
const error = ref('')
const notice = ref('')
const panelError = ref('')
const busy = ref(false)

const filter = ref<Filter>('all')
const floor = ref('all')
const selectedId = ref<number | null>(null)

const newTask = ref({ task_type: 'Checkout Clean', priority: 'Medium', assigned_to_user_id: '' as string | number, notes: '' })

const selected = computed(() => rooms.value.find((room) => room.id === selectedId.value) ?? null)
const floors = computed(() => [...new Set(rooms.value.map((room) => room.floor ?? '—'))].sort())

const onFloor = computed(() => rooms.value.filter((room) => floor.value === 'all' || (room.floor ?? '—') === floor.value))

const filters = computed<{ key: Filter; label: string; count: number }[]>(() => [
  { key: 'all', label: 'All rooms', count: onFloor.value.length },
  ...roomStatuses.map((status) => ({ key: status as Filter, label: status, count: onFloor.value.filter((room) => room.housekeeping_status === status).length })),
  { key: 'due-out', label: 'Due out', count: onFloor.value.filter((room) => room.due_out).length },
  { key: 'has-task', label: 'Has task', count: onFloor.value.filter((room) => room.task).length },
])

const visible = computed(() =>
  onFloor.value.filter((room) => {
    if (filter.value === 'all') return true
    if (filter.value === 'due-out') return room.due_out
    if (filter.value === 'has-task') return room.task !== null
    return room.housekeeping_status === filter.value
  }),
)

const byFloor = computed(() => {
  const groups = new Map<string, BoardRoom[]>()
  for (const room of visible.value) {
    const key = room.floor ?? '—'
    groups.set(key, [...(groups.get(key) ?? []), room])
  }
  return [...groups.entries()]
})

/** Status buttons this user may press for the selected room. */
const statusActions = computed<RoomStatus[]>(() => {
  const room = selected.value
  if (!room || !canUpdate()) return []
  const allowed: RoomStatus[] = ['Clean', 'Dirty']
  if (canSupervise()) {
    if (room.housekeeping_status === 'Clean') allowed.push('Inspected')
    if (!room.occupied) allowed.push('Out of Order')
  }
  return allowed.filter((status) => status !== room.housekeeping_status)
})

async function refresh() {
  try {
    await readBoard((board) => {
      rooms.value = board.rooms
      businessDate.value = board.businessDate
      loaded.value = true
    })
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loaded.value = true
  }
}

let timer: number | undefined
onMounted(async () => {
  await refresh()
  if (canSupervise()) {
    try {
      housekeepers.value = await loadHousekeepers()
    } catch (e) {
      error.value = errorMessage(e)
    }
  }
  timer = window.setInterval(refresh, 30_000)
})
onUnmounted(() => window.clearInterval(timer))

function open(room: BoardRoom) {
  selectedId.value = room.id
  panelError.value = ''
  newTask.value = { task_type: room.occupied ? 'Stayover Clean' : 'Checkout Clean', priority: 'Medium', assigned_to_user_id: '', notes: '' }
}

async function run(action: () => Promise<unknown>, message: string) {
  busy.value = true
  panelError.value = ''
  try {
    await action()
    notice.value = message
    await refresh()
  } catch (e) {
    panelError.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function setStatus(status: RoomStatus) {
  const room = selected.value
  if (!room) return
  run(() => api.patch(hkUrl(`rooms/${room.id}/status`), { housekeeping_status: status }), `Room ${room.room_number} is now ${status}.`)
}

function assign(event: Event) {
  const room = selected.value
  if (!room?.task) return
  const value = (event.target as HTMLSelectElement).value
  run(
    () => api.patch(hkUrl(`tasks/${room.task!.id}/assign`), { assigned_to_user_id: value ? Number(value) : null }),
    `${room.task.task_type} for room ${room.room_number} ${value ? 'assigned' : 'sent back to the pool'}.`,
  )
}

function createTask() {
  const room = selected.value
  if (!room) return
  run(
    () =>
      api.post(hkUrl('tasks'), {
        room_id: room.id,
        task_type: newTask.value.task_type,
        priority: newTask.value.priority,
        notes: newTask.value.notes || null,
        assigned_to_user_id: newTask.value.assigned_to_user_id ? Number(newTask.value.assigned_to_user_id) : null,
      }),
    `${newTask.value.task_type} created for room ${room.room_number}.`,
  )
}

async function queueStayovers() {
  busy.value = true
  try {
    const { data } = await api.post<{ data: { created: number } }>(hkUrl('tasks/stayovers'))
    notice.value = data.data.created ? `Created ${data.data.created} stayover ${data.data.created === 1 ? 'clean' : 'cleans'}.` : 'Every occupied room already has a task.'
    await refresh()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Alert :message="error" />
  <Alert :message="notice" tone="success" />

  <section class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">Room Board</h1>
      <p class="mt-1 text-sm text-muted">Every room by floor, its cleaning status, the guest in it and its open task. Refreshes every 30 seconds.</p>
    </div>
    <div class="flex flex-wrap items-center gap-2">
      <select v-model="floor" aria-label="Floor" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand">
        <option value="all">All floors</option>
        <option v-for="item in floors" :key="item" :value="item">{{ floorLabel(item) }}</option>
      </select>
      <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:ring-brand" @click="refresh">
        <Icon name="arrows-rotate" /> Refresh
      </button>
      <button
        v-if="canSupervise()"
        type="button"
        :disabled="busy"
        class="flex items-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-semibold text-white disabled:opacity-60"
        title="Creates a Stayover Clean for every occupied room that has no open task"
        @click="queueStayovers"
      >
        <Icon name="plus" /> Stayover cleans
      </button>
    </div>
  </section>

  <div class="mt-6 flex flex-wrap gap-2" role="group" aria-label="Filter rooms">
    <button
      v-for="item in filters"
      :key="item.key"
      type="button"
      class="flex items-center gap-3 rounded-sm px-3 py-2 text-sm ring-1 transition"
      :class="item.key === filter ? 'bg-brand-soft text-brand ring-brand' : 'bg-white text-ink/80 ring-brand-line hover:ring-brand'"
      :aria-pressed="item.key === filter"
      @click="filter = item.key"
    >
      <span v-if="statusStyles[item.key]" class="h-2.5 w-2.5 rounded-full" :class="statusStyles[item.key]?.dot" />
      {{ item.label }}
      <span class="font-semibold">{{ item.count }}</span>
    </button>
  </div>

  <p v-if="!loaded" class="mt-6 text-sm text-muted">Loading rooms…</p>
  <p v-else-if="!rooms.length" class="mt-6 rounded-sm bg-white p-6 text-sm text-muted ring-1 ring-brand-line">This hotel has no rooms yet. A hotel admin adds them under Configuration → Rooms.</p>
  <p v-else-if="!visible.length" class="mt-6 text-sm text-muted">No rooms match this filter.</p>

  <div class="mt-6 flex flex-col gap-6 lg:flex-row lg:items-start">
    <div class="min-w-0 flex-1 space-y-6">
      <section v-for="[floorName, floorRooms] in byFloor" :key="floorName">
        <h2 class="mb-2 text-xs font-semibold uppercase tracking-wider text-muted">{{ floorLabel(floorName) }}</h2>
        <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 xl:grid-cols-5">
          <button
            v-for="room in floorRooms"
            :key="room.id"
            type="button"
            class="rounded-sm p-3 text-left ring-1 transition hover:-translate-y-0.5"
            :class="[statusStyles[room.housekeeping_status]?.tile ?? 'bg-white ring-brand-line', selectedId === room.id ? '!ring-2 !ring-brand' : '']"
            @click="open(room)"
          >
            <div class="flex items-start justify-between gap-2">
              <span class="text-lg font-semibold text-ink">{{ room.room_number }}</span>
              <span class="flex gap-1 text-xs text-ink/70">
                <Icon v-if="room.occupied" name="bed" />
                <Icon v-if="room.due_out" name="right-from-bracket" class="text-rose-700" />
                <Icon v-if="room.arriving" name="right-to-bracket" class="text-emerald-700" />
              </span>
            </div>
            <p class="text-xs text-muted">{{ room.room_type }}</p>
            <span class="mt-2 inline-block rounded-xs px-2 py-0.5 text-xs font-medium" :class="statusStyles[room.housekeeping_status]?.badge">{{ room.housekeeping_status }}</span>
            <p v-if="room.guest" class="mt-1 truncate text-xs text-ink/80">{{ room.guest }}</p>
            <p v-if="room.task" class="mt-1 truncate text-xs" :class="room.task.overdue ? 'font-medium text-rose-700' : 'text-ink/70'">
              {{ room.task.task_type }} · {{ room.task.assignee ?? 'Unassigned' }}
            </p>
          </button>
        </div>
      </section>
    </div>

    <aside v-if="selected" class="w-full shrink-0 rounded-sm bg-white p-5 ring-1 ring-brand-line lg:sticky lg:top-4 lg:w-80" aria-label="Room details">
      <div class="flex items-start justify-between">
        <div>
          <h2 class="text-xl font-semibold text-ink">Room {{ selected.room_number }}</h2>
          <p class="text-sm text-muted">{{ selected.room_type }} · {{ floorLabel(selected.floor) }}</p>
        </div>
        <button type="button" class="text-muted hover:text-brand" aria-label="Close" @click="selectedId = null"><Icon name="xmark" /></button>
      </div>

      <span class="mt-3 inline-block rounded-xs px-2 py-1 text-xs font-medium" :class="statusStyles[selected.housekeeping_status]?.badge">{{ selected.housekeeping_status }}</span>
      <p class="mt-3 text-sm text-ink/80">
        <template v-if="selected.guest">{{ selected.guest }} is in this room<template v-if="selected.due_out">, due out today</template>.</template>
        <template v-else>Vacant<template v-if="selected.arriving">, a guest arrives today</template>.</template>
      </p>
      <p v-if="selected.notes" class="mt-2 text-xs text-muted">{{ selected.notes }}</p>

      <Alert :message="panelError" />

      <div v-if="statusActions.length" class="mt-4">
        <p class="text-xs font-semibold uppercase tracking-wider text-muted">Change status</p>
        <div class="mt-2 flex flex-wrap gap-2">
          <button
            v-for="status in statusActions"
            :key="status"
            type="button"
            :disabled="busy"
            class="rounded-xs px-3 py-2 text-xs font-semibold ring-1 ring-brand-line hover:ring-brand disabled:opacity-60"
            :class="statusStyles[status]?.badge"
            @click="setStatus(status)"
          >
            Mark {{ status }}
          </button>
        </div>
        <p v-if="!canSupervise()" class="mt-2 text-xs text-muted">A supervisor marks rooms Inspected or Out of Order.</p>
      </div>
      <p v-else-if="!canUpdate()" class="mt-4 text-xs text-muted">You can view the board but not change rooms.</p>

      <div v-if="selected.task" class="mt-5 border-t border-brand-line pt-4">
        <p class="text-xs font-semibold uppercase tracking-wider text-muted">Open task</p>
        <p class="mt-1 text-sm font-medium text-ink">{{ selected.task.task_type }} <span class="text-xs text-muted">{{ selected.task.code }}</span></p>
        <p class="mt-1 flex flex-wrap gap-2 text-xs">
          <span class="rounded-xs px-2 py-0.5" :class="priorityStyles[selected.task.priority]">{{ selected.task.priority }}</span>
          <span class="rounded-xs bg-gray-100 px-2 py-0.5 text-ink/80">{{ selected.task.status }}</span>
          <span v-if="selected.task.overdue" class="rounded-xs bg-rose-100 px-2 py-0.5 text-rose-800">Overdue</span>
        </p>
        <label v-if="canSupervise()" class="mt-3 block text-xs text-muted">
          Assign {{ selected.task.task_type }} to
          <select
            :value="selected.task.assigned_to_user_id ?? ''"
            :disabled="busy"
            class="mt-1 w-full rounded-xs bg-white px-2 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand"
            @change="assign"
          >
            <option value="">Nobody (available to take)</option>
            <option v-for="person in housekeepers" :key="person.id" :value="person.id">{{ person.name }}</option>
          </select>
        </label>
        <p v-else class="mt-2 text-xs text-muted">{{ selected.task.assignee ? `With ${selected.task.assignee}` : 'Nobody has taken it yet. Take it on Tasks.' }}</p>
      </div>

      <form v-else-if="canSupervise()" class="mt-5 space-y-2 border-t border-brand-line pt-4" @submit.prevent="createTask">
        <p class="text-xs font-semibold uppercase tracking-wider text-muted">New task</p>
        <select v-model="newTask.task_type" aria-label="Task type" class="w-full rounded-xs bg-white px-2 py-2 text-sm ring-1 ring-brand-line">
          <option v-for="type in taskTypes" :key="type" :value="type">{{ type }}</option>
        </select>
        <select v-model="newTask.priority" aria-label="Priority" class="w-full rounded-xs bg-white px-2 py-2 text-sm ring-1 ring-brand-line">
          <option v-for="priority in priorities" :key="priority" :value="priority">{{ priority }} priority</option>
        </select>
        <select v-model="newTask.assigned_to_user_id" aria-label="Housekeeper" class="w-full rounded-xs bg-white px-2 py-2 text-sm ring-1 ring-brand-line">
          <option value="">Leave in the pool</option>
          <option v-for="person in housekeepers" :key="person.id" :value="person.id">{{ person.name }}</option>
        </select>
        <input v-model="newTask.notes" type="text" placeholder="Note (optional)" class="w-full rounded-xs bg-white px-2 py-2 text-sm ring-1 ring-brand-line" />
        <button type="submit" :disabled="busy" class="w-full rounded-xs bg-brand px-3 py-2 text-sm font-semibold text-white disabled:opacity-60">Create task</button>
      </form>
    </aside>
  </div>
</template>
