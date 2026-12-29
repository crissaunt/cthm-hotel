<script setup lang="ts">
import { onMounted, onUnmounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { hkUrl } from '@/lib/housekeeping'

interface QueueRoom {
  room_id: number
  room: string
  room_type: string
  room_code: string | null
  room_state: string
  housekeeping_status: string | null
  cleaning_task: { code: string; status: string; priority: string } | null
  priority: 'Waiting' | 'Rush' | 'Ready'
  guest: string
  vip: boolean
  rush: boolean
  waited_minutes: number
  expected_ready_at: string | null
  overdue: boolean
}

const REFRESH_SECONDS = 30

const priorityStyles: Record<QueueRoom['priority'], string> = {
  Rush: 'bg-rose-50 text-rose-700',
  Waiting: 'bg-amber-50 text-amber-800',
  Ready: 'bg-emerald-50 text-emerald-800',
}

const priorityNotes: Record<QueueRoom['priority'], string> = {
  Rush: 'Clean this room first: the guest is in the hotel.',
  Waiting: 'The last guest has not checked out yet. Clean it as soon as they leave.',
  Ready: 'Done. The front desk can check the guest in.',
}

const rooms = ref<QueueRoom[]>([])
const withoutRoom = ref(0)
const loadError = ref('')
const loading = ref(false)

async function load() {
  if (workingProperty.id === null) return
  loading.value = true
  loadError.value = ''
  try {
    await readPage<{ data: { rooms: QueueRoom[]; without_room: number } }>(hkUrl('queue-rooms'), (body) => {
      rooms.value = body.data.rooms
      withoutRoom.value = body.data.without_room
    })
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

function waited(minutes: number): string {
  if (minutes < 60) return `${minutes} min`
  return `${Math.floor(minutes / 60)} h ${minutes % 60} min`
}

function clockTime(value: string | null): string {
  if (value === null) return '—'
  return new Date(value).toLocaleTimeString('en-PH', { hour: 'numeric', minute: '2-digit' })
}
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Queue Rooms</h1>
        <p class="mt-1 max-w-2xl text-sm text-muted">
          Rooms that guests are already waiting for at the front desk. Clean the Rush rooms first, then mark them Clean or Inspected on the
          Room Board. The front desk sees the room as ready straight away.
        </p>
      </div>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft disabled:opacity-50"
        :disabled="loading"
        @click="load"
      >
        <Icon name="arrows-rotate" /> Refresh
      </button>
    </div>

    <Alert :message="loadError" />

    <p v-if="withoutRoom" class="mt-4 rounded-sm bg-gray-50 p-3 text-sm text-muted">
      {{ withoutRoom }} waiting guest(s) have no room assigned yet. The front desk will assign one.
    </p>

    <div class="mt-6 overflow-x-auto">
      <table class="w-full min-w-[48rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Room</th>
            <th scope="col" class="px-3 py-3 font-medium">Condition</th>
            <th scope="col" class="px-3 py-3 font-medium">Priority</th>
            <th scope="col" class="px-3 py-3 font-medium">Cleaning task</th>
            <th scope="col" class="px-3 py-3 font-medium">Guest waiting</th>
            <th scope="col" class="px-3 py-3 font-medium">Promised by</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="room in rooms" :key="room.room_id" class="border-b border-brand-line align-top last:border-0">
            <td class="px-3 py-3">
              <p class="font-semibold text-ink">{{ room.room }}</p>
              <p class="text-xs text-muted">{{ room.room_type }}</p>
            </td>
            <td class="px-3 py-3">
              <span v-if="room.room_code" class="rounded-xs bg-gray-100 px-1.5 py-0.5 text-xs font-semibold text-ink">{{ room.room_code }}</span>
              <p class="mt-1 text-xs text-muted">{{ room.housekeeping_status ?? '—' }}</p>
            </td>
            <td class="px-3 py-3">
              <span class="rounded-xs px-2 py-1 text-xs font-medium" :class="priorityStyles[room.priority]">{{ room.priority }}</span>
              <p class="mt-1 max-w-56 text-xs text-muted">{{ priorityNotes[room.priority] }}</p>
            </td>
            <td class="px-3 py-3 text-ink">
              <template v-if="room.cleaning_task">
                {{ room.cleaning_task.code }}
                <p class="text-xs text-muted">{{ room.cleaning_task.status }} · {{ room.cleaning_task.priority }}</p>
              </template>
              <span v-else class="text-muted">—</span>
            </td>
            <td class="px-3 py-3">
              <p class="text-ink">
                {{ room.guest }} <Icon v-if="room.vip" name="crown" class="text-amber-600" />
              </p>
              <p class="text-xs text-muted">Waiting {{ waited(room.waited_minutes) }}</p>
            </td>
            <td class="whitespace-nowrap px-3 py-3" :class="room.overdue ? 'font-semibold text-rose-700' : 'text-ink'">
              {{ clockTime(room.expected_ready_at) }}
              <p v-if="room.overdue" class="text-xs font-normal">Past the promised time</p>
            </td>
          </tr>
          <tr v-if="!rooms.length && !loading">
            <td colspan="6" class="px-3 py-10 text-center text-sm text-muted">No guests are waiting for a room.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <p class="mt-4 text-xs text-muted">
      Open the cleaning task on <RouterLink to="/housekeeping/tasks" class="font-semibold text-brand hover:text-brand-dark">Tasks</RouterLink> to start or finish it.
    </p>
  </section>
</template>
