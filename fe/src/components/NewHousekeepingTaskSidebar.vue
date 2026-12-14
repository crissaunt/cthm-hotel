<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import {
  hkUrl,
  loadBoard,
  loadHousekeepers,
  priorities,
  taskTypes,
  type BoardRoom,
  type Housekeeper,
} from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const emit = defineEmits<{ close: []; created: [room: string] }>()

const rooms = ref<BoardRoom[]>([])
const housekeepers = ref<Housekeeper[]>([])
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const root = ref<HTMLElement | null>(null)

const form = ref({
  room_id: '',
  task_type: taskTypes[0] as string,
  priority: 'Medium',
  assigned_to_user_id: '',
  notes: '',
})

const inputClass = 'w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand'
const primaryButton =
  'rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

onMounted(async () => {
  root.value?.focus()
  try {
    const [board, staff] = await Promise.all([loadBoard(), loadHousekeepers()])
    rooms.value = board.rooms
    housekeepers.value = staff
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})

async function save() {
  error.value = ''
  if (form.value.room_id === '') {
    error.value = 'Choose a room for this task.'
    return
  }
  saving.value = true
  try {
    const room = rooms.value.find((item) => String(item.id) === form.value.room_id)
    await api.post(hkUrl('tasks'), {
      room_id: Number(form.value.room_id),
      task_type: form.value.task_type,
      priority: form.value.priority,
      notes: form.value.notes.trim() || null,
      assigned_to_user_id: form.value.assigned_to_user_id ? Number(form.value.assigned_to_user_id) : null,
    })
    emit('created', room?.room_number ?? '')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" @click="emit('close')" />

  <aside
    ref="root"
    tabindex="-1"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-lg flex-col bg-white shadow-xl focus:outline-none"
    role="dialog"
    aria-modal="true"
    aria-labelledby="new-task-title"
    @keydown.esc="emit('close')"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div class="min-w-0">
        <h2 id="new-task-title" class="text-lg font-semibold text-ink">New housekeeping task</h2>
        <p class="text-sm text-muted">Cleans and inspections. Completing a task updates the room's live status.</p>
      </div>
      <button
        type="button"
        aria-label="Close"
        class="flex h-9 w-9 shrink-0 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
        @click="emit('close')"
      >
        <Icon name="xmark" />
      </button>
    </header>

    <form id="new-task-form" class="flex-1 space-y-4 overflow-y-auto p-6" @submit.prevent="save">
      <Alert :message="error" />

      <label class="block text-sm">
        <span class="font-medium text-ink">Room <span class="text-rose-600">*</span></span>
        <select v-model="form.room_id" required :disabled="loading" :class="inputClass" class="mt-1">
          <option value="">{{ loading ? 'Loading rooms…' : 'Choose a room' }}</option>
          <option v-for="room in rooms" :key="room.id" :value="String(room.id)">
            {{ room.room_number }} · {{ room.room_type }} · {{ room.housekeeping_status }}
          </option>
        </select>
      </label>

      <div class="grid gap-4 sm:grid-cols-2">
        <label class="block text-sm">
          <span class="font-medium text-ink">Type</span>
          <select v-model="form.task_type" :class="inputClass" class="mt-1">
            <option v-for="type in taskTypes" :key="type" :value="type">{{ type }}</option>
          </select>
        </label>
        <label class="block text-sm">
          <span class="font-medium text-ink">Priority</span>
          <select v-model="form.priority" :class="inputClass" class="mt-1">
            <option v-for="priority in priorities" :key="priority" :value="priority">{{ priority }}</option>
          </select>
        </label>
      </div>

      <label class="block text-sm">
        <span class="font-medium text-ink">Assign to</span>
        <select v-model="form.assigned_to_user_id" :class="inputClass" class="mt-1">
          <option value="">Nobody yet (anyone can take it)</option>
          <option v-for="person in housekeepers" :key="person.id" :value="String(person.id)">{{ person.name }}</option>
        </select>
      </label>

      <label class="block text-sm">
        <span class="font-medium text-ink">Notes</span>
        <textarea v-model="form.notes" rows="4" maxlength="1000" :class="inputClass" class="mt-1" placeholder="Anything the housekeeper should know"></textarea>
      </label>
    </form>

    <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button type="button" :class="secondaryButton" @click="emit('close')">Cancel</button>
      <button type="submit" form="new-task-form" :disabled="saving || loading" :class="primaryButton">
        {{ saving ? 'Saving…' : 'Save task' }}
      </button>
    </footer>
  </aside>
</template>
