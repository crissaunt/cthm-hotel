<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, useTemplateRef, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { stockUrl, type StockMovement, type StockRow } from '@/lib/kitchen-inventory'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

export type StockMode = 'receive' | 'wastage' | 'count' | 'ledger'

const props = defineProps<{
  mode: StockMode
  outletId: number
  rows: StockRow[]
  ingredientId: number | null
}>()
const emit = defineEmits<{ close: []; saved: [] }>()

const titles: Record<StockMode, string> = {
  receive: 'Receive stock',
  wastage: 'Wastage',
  count: 'Stock take',
  ledger: 'Ledger',
}

const panel = useTemplateRef<HTMLElement>('panel')
const ingredientId = ref<number | null>(props.ingredientId ?? props.rows[0]?.id ?? null)
const qty = ref<number | null>(null)
const counted = ref<number | null>(null)
const costPerUnit = ref<number | null>(null)
const supplier = ref('')
const note = ref('')
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})
const movements = ref<StockMovement[]>([])

const selected = computed(() => props.rows.find((row) => row.id === ingredientId.value) ?? null)

const reasonLabels: Record<string, string> = {
  Received: 'Received',
  Wastage: 'Wastage',
  Count: 'Stock take',
  Opening: 'Opening',
}

async function loadLedger() {
  if (ingredientId.value === null) return
  error.value = ''
  try {
    const { data } = await api.get<{ data: StockMovement[] }>(stockUrl(`/${ingredientId.value}/ledger`), {
      params: { outlet_id: props.outletId },
    })
    movements.value = data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function save() {
  if (ingredientId.value === null) return
  saving.value = true
  error.value = ''
  errors.value = {}
  const base = { outlet_id: props.outletId, note: note.value.trim() || null }
  const body =
    props.mode === 'receive'
      ? { ...base, qty: qty.value, cost_per_unit: costPerUnit.value, supplier: supplier.value.trim() || null }
      : props.mode === 'wastage'
        ? { ...base, qty: qty.value }
        : { ...base, counted_qty: counted.value }
  try {
    await api.post(stockUrl(`/${ingredientId.value}/${props.mode}`), body)
    emit('saved')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('close')
}

watch(ingredientId, () => {
  if (props.mode === 'ledger') loadLedger()
})

onMounted(() => {
  panel.value?.focus()
  document.addEventListener('keydown', onKeydown)
  if (props.mode === 'count' && selected.value) counted.value = selected.value.qty_on_hand
  if (props.mode === 'ledger') loadLedger()
})

onUnmounted(() => document.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40" @click="emit('close')"></div>

  <aside
    ref="panel"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="stock-title"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white text-ink shadow-xl outline-none"
  >
    <header class="flex items-center justify-between border-b border-brand-line p-4">
      <h2 id="stock-title" class="text-lg font-semibold">{{ titles[mode] }}</h2>
      <button type="button" class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand" aria-label="Close" @click="emit('close')">
        <Icon name="xmark" />
      </button>
    </header>

    <div class="flex-1 space-y-4 overflow-y-auto p-4">
      <Alert :message="error" />

      <label class="block">
        <span class="mb-1 block text-sm text-muted">Ingredient</span>
        <select v-model="ingredientId" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand">
          <option v-for="row in rows" :key="row.id" :value="row.id">{{ row.name }} ({{ row.qty_on_hand }} {{ row.unit }} on hand)</option>
        </select>
      </label>

      <template v-if="mode === 'ledger'">
        <p v-if="movements.length === 0" class="text-sm text-muted">No movements yet.</p>
        <table v-else class="w-full text-left text-sm">
          <thead class="text-xs font-semibold tracking-wide text-muted uppercase">
            <tr>
              <th class="py-2">When</th>
              <th class="py-2">Reason</th>
              <th class="py-2 text-right">Change</th>
              <th class="py-2 text-right">Balance</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-brand-line">
            <tr v-for="movement in movements" :key="movement.id">
              <td class="py-2 text-muted">{{ movement.recorded_at.slice(0, 16) }}</td>
              <td class="py-2">
                {{ reasonLabels[movement.reason] ?? movement.reason }}
                <p v-if="movement.note" class="text-xs text-muted">{{ movement.note }}</p>
              </td>
              <td class="py-2 text-right tabular-nums" :class="movement.qty_change < 0 ? 'text-red-700' : 'text-brand'">
                {{ movement.qty_change > 0 ? '+' : '' }}{{ movement.qty_change }}
              </td>
              <td class="py-2 text-right tabular-nums">{{ movement.balance_after }}</td>
            </tr>
          </tbody>
        </table>
      </template>

      <template v-else>
        <label v-if="mode === 'receive' || mode === 'wastage'" class="block">
          <span class="mb-1 block text-sm text-muted">Quantity{{ selected ? ` (${selected.unit})` : '' }}</span>
          <input v-model.number="qty" type="number" min="0" step="0.001" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          <span v-if="errors.qty" class="mt-1 block text-xs text-red-700">{{ errors.qty }}</span>
        </label>

        <label v-if="mode === 'count'" class="block">
          <span class="mb-1 block text-sm text-muted">Counted{{ selected ? ` (${selected.unit})` : '' }}</span>
          <input v-model.number="counted" type="number" min="0" step="0.001" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          <span v-if="errors.counted_qty" class="mt-1 block text-xs text-red-700">{{ errors.counted_qty }}</span>
        </label>

        <template v-if="mode === 'receive'">
          <label class="block">
            <span class="mb-1 block text-sm text-muted">Cost per unit (₱)</span>
            <input v-model.number="costPerUnit" type="number" min="0" step="0.01" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          </label>
          <label class="block">
            <span class="mb-1 block text-sm text-muted">Supplier</span>
            <input v-model="supplier" maxlength="120" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          </label>
        </template>

        <label class="block">
          <span class="mb-1 block text-sm text-muted">Note (optional)</span>
          <input v-model="note" maxlength="500" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
        </label>
      </template>
    </div>

    <footer v-if="mode !== 'ledger'" class="flex justify-end gap-2 border-t border-brand-line p-4">
      <button type="button" class="rounded-xs px-4 py-2 text-sm ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">Cancel</button>
      <button type="button" class="rounded-xs bg-brand px-4 py-2 text-sm font-medium text-white disabled:opacity-50" :disabled="saving || ingredientId === null" @click="save">
        {{ saving ? 'Saving…' : 'Save' }}
      </button>
    </footer>
  </aside>
</template>
