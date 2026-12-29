<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface RoomOption {
  id: number
  number: string
  housekeeping: string | null
}

const props = defineProps<{ propertyId: number; reservationId: number; currentRoom: string | null }>()
const emit = defineEmits<{ close: []; transferred: [room: string] }>()

const options = ref<RoomOption[]>([])
const selected = ref<number | null>(null)
const loading = ref(true)
const saving = ref(false)
const error = ref('')

const base = () => `/properties/${props.propertyId}/reservations/${props.reservationId}`

onMounted(async () => {
  try {
    const res = await api.get<{ data: RoomOption[] }>(`${base()}/room-transfer-options`)
    options.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})

async function transfer() {
  if (selected.value === null) return
  saving.value = true
  error.value = ''
  try {
    const res = await api.post<{ data: { room: string } }>(`${base()}/room-transfer`, { room_id: selected.value })
    emit('transferred', res.data.data.room)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

// Take focus when opened, so Esc closes this dialog and not the panel behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => dialogEl.value?.focus())
</script>

<template>
  <div class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none" ref="dialogEl" tabindex="-1" role="dialog" aria-modal="true" aria-labelledby="room-transfer-title" @keydown.esc.stop="emit('close')">
    <div class="flex max-h-full w-full max-w-md flex-col overflow-hidden rounded-xl bg-white">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="room-transfer-title" class="text-lg font-semibold text-ink">Change room</h2>
          <p class="text-sm text-muted">Currently in {{ currentRoom ? `Room ${currentRoom}` : 'no room' }}. Only rooms of the same type are offered.</p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 shrink-0 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="flex-1 overflow-y-auto p-6">
        <Alert class="rounded-lg!" :message="error" />
        <p v-if="loading" class="text-sm text-muted">Loading free rooms…</p>
        <p v-else-if="!options.length" class="text-sm text-muted">No other free room of this type for the rest of the stay.</p>
        <ul v-else class="divide-y divide-brand-line rounded-xl ring-1 ring-brand-line">
          <li v-for="room in options" :key="room.id">
            <label class="flex cursor-pointer items-center justify-between gap-4 px-4 py-3 text-sm">
              <span class="flex items-center gap-3">
                <input v-model="selected" type="radio" name="room" :value="room.id" class="h-4 w-4 text-brand focus:ring-brand/30" />
                <span class="font-semibold text-ink">Room {{ room.number }}</span>
              </span>
              <span class="text-xs text-muted">{{ room.housekeeping ?? 'No status' }}</span>
            </label>
          </li>
        </ul>
      </div>

      <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
        <button type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="emit('close')">Cancel</button>
        <button
          type="button"
          :disabled="selected === null || saving"
          class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          @click="transfer"
        >
          {{ saving ? 'Moving…' : 'Move guest' }}
        </button>
      </footer>
    </div>
  </div>
</template>
