<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { session } from '@/lib/session'
import { canSupervise, canUpdate, hkUrl, priorityStyles, shortDateTime, statusStyles, type HousekeepingTask } from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import NewHousekeepingTaskSidebar from '@/components/NewHousekeepingTaskSidebar.vue'

type Scope = 'mine' | 'available' | 'open' | 'all'

const scopes = computed<{ key: Scope; label: string }[]>(() => [
  ...(canUpdate() ? [{ key: 'mine' as Scope, label: 'My tasks' }] : []),
  { key: 'available', label: 'Available' },
  { key: 'open', label: 'All open' },
  { key: 'all', label: 'History' },
])

const scope = ref<Scope>(canUpdate() ? 'mine' : 'open')
const tasks = ref<HousekeepingTask[]>([])
const loading = ref(false)
const error = ref('')
const notice = ref('')
const busyId = ref<number | null>(null)
// The card whose decline or fail reason box is open.
const reasonFor = ref<{ id: number; kind: 'decline' | 'fail' } | null>(null)
const reason = ref('')

const me = computed(() => session.user?.id ?? null)
const newTaskOpen = ref(false)

function onTaskCreated(room: string) {
  newTaskOpen.value = false
  notice.value = room ? `Task added for room ${room}.` : 'Task added.'
  load()
}

const startLoad = newestLoad()

async function load() {
  const isNewest = startLoad()
  loading.value = true
  try {
    await readPage<{ data: HousekeepingTask[] }>(hkUrl('tasks'), (body) => {
      if (!isNewest()) return
      tasks.value = body.data
      loading.value = false
    }, { scope: scope.value })
    if (isNewest()) error.value = ''
  } catch (e) {
    if (isNewest()) error.value = errorMessage(e)
  } finally {
    if (isNewest()) loading.value = false
  }
}

let timer: number | undefined
onMounted(() => {
  load()
  timer = window.setInterval(load, 20_000)
})
onUnmounted(() => window.clearInterval(timer))
watch(scope, () => {
  reasonFor.value = null
  load()
})

const isOpen = (task: HousekeepingTask) => task.status === 'Pending' || task.status === 'In Progress'
const isMine = (task: HousekeepingTask) => task.assigned_to_user_id === me.value
const canWork = (task: HousekeepingTask) => canUpdate() && isOpen(task) && (isMine(task) || canSupervise())

async function act(task: HousekeepingTask, path: string, message: string, body: Record<string, unknown> = {}) {
  busyId.value = task.id
  error.value = ''
  notice.value = ''
  try {
    await api.post(hkUrl(`tasks/${task.id}/${path}`), body)
    notice.value = message
    reasonFor.value = null
    reason.value = ''
    await load()
  } catch (e) {
    error.value = errorMessage(e)
    await load()
  } finally {
    busyId.value = null
  }
}

function openReason(task: HousekeepingTask, kind: 'decline' | 'fail') {
  reasonFor.value = { id: task.id, kind }
  reason.value = ''
}

function sendReason(task: HousekeepingTask) {
  if (reasonFor.value?.kind === 'fail') {
    act(task, 'fail', `Inspection of room ${task.room_number} failed. A re-clean was created.`, { reason: reason.value })
  } else {
    act(task, 'decline', `Room ${task.room_number} went back to Available.`, { reason: reason.value || null })
  }
}

const emptyText = computed(() => {
  if (loading.value && !tasks.value.length) return 'Loading tasks…'
  if (scope.value === 'mine') return 'Nothing assigned to you. Take a room from Available.'
  if (scope.value === 'available') return 'No rooms waiting to be taken.'
  return 'No tasks.'
})
</script>

<template>
  <Alert :message="error" />
  <Alert :message="notice" tone="success" />

  <section class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">Tasks</h1>
      <p class="mt-1 text-sm text-muted">Urgent first. Take a room, start it, and mark it done when the room is clean.</p>
    </div>
    <button
      v-if="canSupervise()"
      type="button"
      class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white"
      @click="newTaskOpen = true"
    >
      New task
    </button>
  </section>

  <NewHousekeepingTaskSidebar v-if="newTaskOpen" @close="newTaskOpen = false" @created="onTaskCreated" />

  <div class="mt-6 flex flex-wrap gap-2" role="tablist" aria-label="Task lists">
    <button
      v-for="item in scopes"
      :key="item.key"
      type="button"
      role="tab"
      class="rounded-sm px-4 py-2 text-sm ring-1 transition"
      :class="item.key === scope ? 'bg-brand text-white ring-brand' : 'bg-white text-ink/80 ring-brand-line hover:ring-brand'"
      :aria-selected="item.key === scope"
      @click="scope = item.key"
    >
      {{ item.label }}
    </button>
  </div>

  <p v-if="!tasks.length" class="mt-6 rounded-sm bg-white p-6 text-sm text-muted ring-1 ring-brand-line">{{ emptyText }}</p>

  <div class="mt-6 grid gap-3 md:grid-cols-2 xl:grid-cols-3">
    <article v-for="task in tasks" :key="task.id" class="flex flex-col rounded-sm bg-white p-4 ring-1" :class="task.overdue ? 'ring-rose-300' : 'ring-brand-line'">
      <div class="flex items-start justify-between gap-3">
        <div>
          <p class="text-2xl font-semibold text-ink">{{ task.room_number }}</p>
          <p class="text-sm font-medium text-ink/80">{{ task.task_type }}</p>
        </div>
        <div class="flex flex-col items-end gap-1 text-xs">
          <span class="rounded-xs px-2 py-0.5" :class="priorityStyles[task.priority]">{{ task.priority }}</span>
          <span v-if="task.room_status" class="rounded-xs px-2 py-0.5" :class="statusStyles[task.room_status]?.badge">{{ task.room_status }}</span>
        </div>
      </div>

      <ul class="mt-3 space-y-1 text-xs text-ink/70">
        <li v-if="task.guest"><Icon name="bed" class="mr-1" />{{ task.guest }}</li>
        <li>
          <span class="font-medium">{{ task.status }}</span>
          <template v-if="task.assignee"> · {{ isMine(task) ? 'you' : task.assignee }}<template v-if="task.assignment_status === 'Assigned'"> (not accepted yet)</template></template>
          <template v-else> · nobody yet</template>
        </li>
        <li v-if="task.overdue" class="font-medium text-rose-700">Overdue since {{ shortDateTime(task.due_by) }}</li>
        <li v-else-if="isOpen(task) && task.due_by">Due {{ shortDateTime(task.due_by) }}</li>
        <li v-if="task.completed_on">Finished {{ shortDateTime(task.completed_on) }}<template v-if="task.breached"> (late)</template></li>
        <li v-if="task.notes" class="text-ink">{{ task.notes }}</li>
        <li v-if="task.reject_reason" class="text-amber-800">Declined: {{ task.reject_reason }}</li>
        <li v-if="task.inspection_result" :class="task.inspection_result === 'Failed' ? 'text-rose-700' : 'text-emerald-700'">
          Inspection {{ task.inspection_result.toLowerCase() }}<template v-if="task.fail_reason">: {{ task.fail_reason }}</template>
        </li>
      </ul>

      <div v-if="reasonFor?.id === task.id" class="mt-3 space-y-2">
        <input
          v-model="reason"
          type="text"
          :placeholder="reasonFor.kind === 'fail' ? 'What failed? (required)' : 'Reason (optional)'"
          class="w-full rounded-xs bg-white px-2 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand"
        />
        <div class="flex gap-2">
          <button
            type="button"
            :disabled="busyId === task.id || (reasonFor.kind === 'fail' && !reason.trim())"
            class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
            @click="sendReason(task)"
          >
            {{ reasonFor.kind === 'fail' ? 'Fail inspection' : 'Send back' }}
          </button>
          <button type="button" class="rounded-xs px-3 py-2 text-xs text-muted ring-1 ring-brand-line" @click="reasonFor = null">Keep</button>
        </div>
      </div>

      <div v-else-if="canUpdate() && isOpen(task)" class="mt-auto flex flex-wrap gap-2 pt-4">
        <button
          v-if="!task.assigned_to_user_id"
          type="button"
          :disabled="busyId === task.id"
          class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
          @click="act(task, 'take', `Room ${task.room_number} is yours.`)"
        >
          Take this room
        </button>

        <template v-if="isMine(task) && task.assignment_status === 'Assigned'">
          <button type="button" :disabled="busyId === task.id" class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60" @click="act(task, 'take', `You accepted room ${task.room_number}.`)">Accept</button>
          <button type="button" class="rounded-xs px-3 py-2 text-xs text-ink ring-1 ring-brand-line" @click="openReason(task, 'decline')">Decline</button>
        </template>

        <template v-else-if="canWork(task) && task.assigned_to_user_id">
          <button
            v-if="task.status === 'Pending' && task.task_type !== 'Inspection'"
            type="button"
            :disabled="busyId === task.id"
            class="flex items-center gap-1 rounded-xs px-3 py-2 text-xs font-semibold text-brand ring-1 ring-brand"
            @click="act(task, 'start', `Started room ${task.room_number}.`)"
          >
            <Icon name="play" /> Start
          </button>
          <button
            v-if="task.task_type !== 'Inspection'"
            type="button"
            :disabled="busyId === task.id"
            class="flex items-center gap-1 rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
            @click="act(task, 'complete', `Room ${task.room_number} is done.`)"
          >
            <Icon name="check" /> Done
          </button>
          <button v-if="isMine(task)" type="button" class="rounded-xs px-3 py-2 text-xs text-ink ring-1 ring-brand-line" @click="openReason(task, 'decline')">Give back</button>
        </template>

        <template v-if="task.task_type === 'Inspection'">
          <template v-if="canSupervise()">
            <button
              type="button"
              :disabled="busyId === task.id"
              class="flex items-center gap-1 rounded-xs bg-emerald-700 px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
              @click="act(task, 'complete', `Room ${task.room_number} passed inspection.`)"
            >
              <Icon name="clipboard-check" /> Pass inspection
            </button>
            <button type="button" class="rounded-xs px-3 py-2 text-xs text-rose-700 ring-1 ring-rose-300" @click="openReason(task, 'fail')">Fail</button>
          </template>
          <span v-else class="rounded-xs bg-gray-100 px-3 py-2 text-xs text-muted">Supervisor passes</span>
        </template>
      </div>
    </article>
  </div>
</template>
