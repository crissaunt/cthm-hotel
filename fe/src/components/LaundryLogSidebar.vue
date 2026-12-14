<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { hkUrl, loadBoard, type BoardRoom } from '@/lib/housekeeping'
import { laundryServices, type LaundryRate } from '@/lib/laundry'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ collectNow: boolean }>()
const emit = defineEmits<{ close: []; saved: [code: string] }>()

interface LineDraft {
  item_name: string
  service_type: string
  qty: number
}

const rooms = ref<BoardRoom[]>([])
const rates = ref<LaundryRate[]>([])
const loading = ref(true)
const saving = ref(false)
const error = ref('')
const root = ref<HTMLElement | null>(null)

const form = ref({
  order_type: 'Guest' as 'Guest' | 'House',
  room_id: '',
  house_label: '',
  guest_name: '',
  express: false,
  complimentary: false,
  ready_by: defaultReadyBy(),
  notes: '',
})
const lines = ref<LineDraft[]>([{ item_name: '', service_type: '', qty: 1 }])

/** Two days from now at 20:00, in the format a datetime-local field uses. */
function defaultReadyBy(): string {
  const date = new Date()
  date.setDate(date.getDate() + 2)
  const pad = (value: number) => String(value).padStart(2, '0')
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T20:00`
}

const activeRates = computed(() => rates.value.filter((rate) => !rate.disabled))
const itemNames = computed(() => [...new Set(activeRates.value.map((rate) => rate.item_name))].sort())
const servicesFor = (item: string) =>
  activeRates.value.filter((rate) => rate.item_name === item).map((rate) => rate.service_type)

const inputClass = 'w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand'
const primaryButton =
  'rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50'
const secondaryButton =
  'rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-50'

const title = computed(() => (props.collectNow ? 'Collect laundry now' : 'Log pickup request'))
const submitLabel = computed(() => (props.collectNow ? 'Collect now' : 'Log pickup request'))

onMounted(async () => {
  root.value?.focus()
  try {
    const [board, rateRes] = await Promise.all([
      loadBoard(),
      api.get<{ data: LaundryRate[] }>(hkUrl('laundry/rates')),
    ])
    rooms.value = board.rooms
    rates.value = rateRes.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})

function addLine() {
  lines.value.push({ item_name: '', service_type: '', qty: 1 })
}

function removeLine(index: number) {
  lines.value.splice(index, 1)
}

async function save() {
  error.value = ''
  if (form.value.order_type === 'Guest' && form.value.room_id === '') {
    error.value = 'Choose the guest room for this laundry.'
    return
  }
  if (form.value.order_type === 'House' && form.value.house_label.trim() === '') {
    error.value = 'Say which house laundry this is, such as Linen or Towels.'
    return
  }
  if (lines.value.some((line) => line.item_name === '' || line.service_type === '')) {
    error.value = 'Pick an item and a service for every line, or remove the empty line.'
    return
  }

  saving.value = true
  try {
    const res = await api.post<{ data: { code: string } }>(hkUrl('laundry'), {
      order_type: form.value.order_type,
      room_id: form.value.order_type === 'Guest' ? Number(form.value.room_id) : null,
      house_label: form.value.order_type === 'House' ? form.value.house_label.trim() : null,
      guest_name: form.value.order_type === 'Guest' ? form.value.guest_name.trim() || null : null,
      express: form.value.express,
      complimentary: form.value.complimentary,
      collect_now: props.collectNow,
      ready_by: form.value.ready_by ? form.value.ready_by.replace('T', ' ') : null,
      notes: form.value.notes.trim() || null,
      items: lines.value.map((line) => ({ item_name: line.item_name, service_type: line.service_type, qty: Number(line.qty) })),
    })
    emit('saved', res.data.data.code)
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
    aria-labelledby="laundry-log-title"
    @keydown.esc="emit('close')"
  >
    <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
      <div class="min-w-0">
        <h2 id="laundry-log-title" class="text-lg font-semibold text-ink">{{ title }}</h2>
        <p class="text-sm text-muted">
          {{ collectNow ? 'The laundry is taken away now and starts processing.' : 'Logged as a request. Collect it when the attendant comes by.' }}
        </p>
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

    <form id="laundry-log-form" class="flex-1 space-y-5 overflow-y-auto p-6" @submit.prevent="save">
      <Alert :message="error" />

      <fieldset class="space-y-2">
        <legend class="text-sm font-medium text-ink">Whose laundry</legend>
        <div class="flex gap-2">
          <label
            v-for="kind in ['Guest', 'House'] as const"
            :key="kind"
            class="flex-1 cursor-pointer rounded-xs px-3 py-2 text-center text-sm ring-1"
            :class="form.order_type === kind ? 'bg-brand text-white ring-brand' : 'bg-white text-ink ring-brand-line'"
          >
            <input v-model="form.order_type" type="radio" :value="kind" class="sr-only" />
            {{ kind === 'Guest' ? 'Guest' : 'House (linen, towels)' }}
          </label>
        </div>
      </fieldset>

      <template v-if="form.order_type === 'Guest'">
        <label class="block text-sm">
          <span class="font-medium text-ink">Room <span class="text-rose-600">*</span></span>
          <select v-model="form.room_id" :disabled="loading" :class="inputClass" class="mt-1">
            <option value="">{{ loading ? 'Loading rooms…' : 'Choose a room' }}</option>
            <option v-for="room in rooms" :key="room.id" :value="String(room.id)">
              {{ room.room_number }} · {{ room.room_type }}{{ room.guest ? ` · ${room.guest}` : '' }}
            </option>
          </select>
        </label>
        <label class="block text-sm">
          <span class="font-medium text-ink">Guest name</span>
          <input v-model="form.guest_name" type="text" :class="inputClass" class="mt-1" />
        </label>
      </template>

      <label v-else class="block text-sm">
        <span class="font-medium text-ink">Which house laundry <span class="text-rose-600">*</span></span>
        <input v-model="form.house_label" type="text" placeholder="Linen, Towels, Staff uniforms" :class="inputClass" class="mt-1" />
      </label>

      <section class="space-y-3">
        <div class="flex items-center justify-between">
          <h3 class="text-sm font-medium text-ink">Items</h3>
          <button type="button" :class="secondaryButton" @click="addLine">Add item</button>
        </div>
        <p v-if="!itemNames.length && !loading" class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
          The price menu is empty. A supervisor adds items on the Price menu tab first.
        </p>
        <div v-for="(line, index) in lines" :key="index" class="grid grid-cols-12 items-end gap-2">
          <label class="col-span-5 block text-xs text-muted">
            Item
            <select
              v-model="line.item_name"
              :class="inputClass"
              class="mt-1"
              @change="line.service_type = servicesFor(line.item_name)[0] ?? ''"
            >
              <option value="">Choose</option>
              <option v-for="item in itemNames" :key="item" :value="item">{{ item }}</option>
            </select>
          </label>
          <label class="col-span-4 block text-xs text-muted">
            Service
            <select v-model="line.service_type" :class="inputClass" class="mt-1" :disabled="!line.item_name">
              <option value="">Choose</option>
              <option v-for="service in servicesFor(line.item_name)" :key="service" :value="service">{{ service }}</option>
            </select>
          </label>
          <label class="col-span-2 block text-xs text-muted">
            Qty
            <input v-model.number="line.qty" type="number" min="1" max="999" :class="inputClass" class="mt-1" />
          </label>
          <button
            type="button"
            :aria-label="`Remove item ${index + 1}`"
            class="col-span-1 flex h-9 items-center justify-center text-muted hover:text-rose-700 disabled:opacity-40"
            :disabled="lines.length === 1"
            @click="removeLine(index)"
          >
            <Icon name="xmark" />
          </button>
        </div>
      </section>

      <div class="space-y-2 text-sm">
        <label class="flex items-center gap-3"><input v-model="form.express" type="checkbox" class="accent-brand" /> Express service (express rate)</label>
        <label class="flex items-center gap-3"><input v-model="form.complimentary" type="checkbox" class="accent-brand" /> Complimentary (no charge)</label>
      </div>

      <label class="block text-sm">
        <span class="font-medium text-ink">Ready by</span>
        <input v-model="form.ready_by" type="datetime-local" :class="inputClass" class="mt-1" />
      </label>

      <label class="block text-sm">
        <span class="font-medium text-ink">Notes</span>
        <textarea v-model="form.notes" rows="3" maxlength="1000" :class="inputClass" class="mt-1"></textarea>
      </label>
    </form>

    <footer class="flex items-center justify-between gap-3 border-t border-brand-line bg-gray-50 px-6 py-4">
      <button type="button" :class="secondaryButton" @click="emit('close')">Cancel</button>
      <button type="submit" form="laundry-log-form" :disabled="saving || loading" :class="primaryButton">
        {{ saving ? 'Saving…' : submitLabel }}
      </button>
    </footer>
  </aside>
</template>
