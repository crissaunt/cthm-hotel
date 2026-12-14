<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { posUrl, type PosMenu } from '@/lib/restaurant-pos'
import { stockStatusLabels, stockUrl, type StockBoard, type StockRow, type StockStatus } from '@/lib/kitchen-inventory'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import StockActionSidebar, { type StockMode } from '@/components/StockActionSidebar.vue'

type Filter = 'all' | StockStatus

const outlets = ref<{ id: number; name: string }[]>([])
const outletId = ref<number | null>(null)
const filter = ref<Filter>('all')
const board = ref<StockBoard | null>(null)
const loading = ref(false)
const error = ref('')
const notice = ref('')
const sidebar = ref<{ mode: StockMode; ingredientId: number | null } | null>(null)
const parDrafts = ref<Record<number, number | null>>({})

const filters: Filter[] = ['all', 'negative', 'out', 'low', 'ok']

const statusClass: Record<StockStatus, string> = {
  negative: 'bg-red-100 text-red-800',
  out: 'bg-gray-200 text-gray-800',
  low: 'bg-amber-100 text-amber-800',
  ok: 'bg-brand-soft text-brand',
}

// The full list is loaded once; the status chips filter it on screen, so the sidebar always sees every ingredient.
const allRows = computed<StockRow[]>(() => board.value?.rows ?? [])
const rows = computed<StockRow[]>(() => allRows.value.filter((row) => filter.value === 'all' || row.status === filter.value))

async function loadOutlets() {
  const { data } = await api.get<{ data: PosMenu }>(posUrl('menu'))
  outlets.value = data.data.outlets
  outletId.value ??= data.data.outlets[0]?.id ?? null
}

async function load() {
  if (outletId.value === null) return
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get<{ data: StockBoard }>(stockUrl(), { params: { outlet_id: outletId.value } })
    board.value = data.data
    parDrafts.value = Object.fromEntries(data.data.rows.map((row) => [row.id, row.par_level]))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function openSidebar(mode: StockMode, ingredientId: number | null = null) {
  notice.value = ''
  sidebar.value = { mode, ingredientId }
}

async function onSaved() {
  const wasLedger = sidebar.value?.mode === 'ledger'
  sidebar.value = null
  if (!wasLedger) notice.value = 'Stock updated.'
  await load()
}

async function savePar(row: StockRow) {
  error.value = ''
  try {
    await api.put(stockUrl(`/${row.id}/par`), { outlet_id: outletId.value, par_level: parDrafts.value[row.id] ?? null })
    notice.value = `Par level for ${row.name} saved.`
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function lastCounted(value: string | null): string {
  return value ? value.slice(0, 10) : 'never'
}

onMounted(async () => {
  try {
    await loadOutlets()
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
})
</script>

<template>
  <section class="flex flex-col gap-4">
    <header class="flex flex-wrap items-center gap-3">
      <div class="flex items-center gap-2">
        <Icon name="box-archive" class="text-brand" />
        <h1 class="text-xl font-semibold text-ink">Kitchen inventory</h1>
      </div>

      <select
        v-model="outletId"
        aria-label="Outlet"
        class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand"
        @change="load"
      >
        <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
      </select>

      <div class="ml-auto flex flex-wrap items-center gap-2">
        <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line hover:bg-brand-soft" :disabled="outletId === null" @click="openSidebar('receive')">
          <Icon name="truck" /> Receive
        </button>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line hover:bg-brand-soft" :disabled="outletId === null" @click="openSidebar('count')">
          <Icon name="clipboard-check" /> Stock take
        </button>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line hover:bg-brand-soft" :disabled="outletId === null" @click="openSidebar('wastage')">
          <Icon name="trash" /> Wastage
        </button>
        <button type="button" class="rounded-xs bg-white p-2 text-muted ring-1 ring-brand-line hover:text-brand" aria-label="Refresh" @click="load">
          <Icon name="arrows-rotate" />
        </button>
      </div>
    </header>

    <Alert :message="error" />
    <Alert v-if="notice" :message="notice" tone="success" />

    <div class="flex flex-wrap gap-2" role="tablist" aria-label="Status">
      <button
        v-for="option in filters"
        :key="option"
        type="button"
        role="tab"
        :aria-selected="filter === option"
        class="rounded-xs px-3 py-1.5 text-sm ring-1 ring-brand-line transition-colors"
        :class="filter === option ? 'bg-brand text-white ring-brand' : 'bg-white text-ink/70 hover:bg-brand-soft'"
        @click="filter = option"
      >
        {{ stockStatusLabels[option] }} · {{ board?.counts[option] ?? 0 }}
      </button>
    </div>

    <div class="overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
      <table class="w-full min-w-3xl text-left text-sm">
        <thead class="border-b border-brand-line text-xs font-semibold tracking-wide text-muted uppercase">
          <tr>
            <th class="px-4 py-3">Ingredient</th>
            <th class="px-4 py-3">Category</th>
            <th class="px-4 py-3 text-right">On hand</th>
            <th class="px-4 py-3">Par</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Counted</th>
            <th class="px-4 py-3"><span class="sr-only">Ledger</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-if="loading && rows.length === 0">
            <td colspan="7" class="px-4 py-8 text-center text-muted">Loading…</td>
          </tr>
          <tr v-else-if="rows.length === 0">
            <td colspan="7" class="px-4 py-8 text-center text-muted">No ingredients in this status.</td>
          </tr>
          <template v-else>
            <tr v-for="row in rows" :key="row.id">
              <td class="px-4 py-3 font-medium text-ink">{{ row.name }}</td>
              <td class="px-4 py-3 text-ink/80">{{ row.category ?? '—' }}</td>
              <td class="px-4 py-3 text-right tabular-nums">
                <span class="font-semibold" :class="row.qty_on_hand < 0 ? 'text-red-700' : 'text-ink'">{{ row.qty_on_hand }}</span>
                <span class="ml-1 text-muted">{{ row.unit }}</span>
              </td>
              <td class="px-4 py-3">
                <div class="flex items-center gap-2">
                  <input
                    v-model.number="parDrafts[row.id]"
                    type="number"
                    min="0"
                    step="0.001"
                    :aria-label="`Par level for ${row.name}`"
                    class="w-24 rounded-xs bg-white px-2 py-1 text-right text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand"
                  />
                  <button type="button" class="rounded-xs px-2 py-1 text-xs ring-1 ring-brand-line hover:bg-brand-soft" @click="savePar(row)">Set</button>
                </div>
              </td>
              <td class="px-4 py-3">
                <span class="rounded-xs px-2 py-0.5 text-xs font-medium" :class="statusClass[row.status]">{{ stockStatusLabels[row.status] }}</span>
              </td>
              <td class="px-4 py-3 text-muted">{{ lastCounted(row.last_counted_at) }}</td>
              <td class="px-4 py-3 text-right">
                <button type="button" class="flex items-center gap-1 rounded-xs px-2 py-1 text-xs text-muted hover:bg-brand-soft hover:text-brand" @click="openSidebar('ledger', row.id)">
                  <Icon name="clock-rotate-left" /> Ledger
                </button>
              </td>
            </tr>
          </template>
        </tbody>
      </table>
    </div>

    <StockActionSidebar
      v-if="sidebar && outletId !== null && board"
      :mode="sidebar.mode"
      :outlet-id="outletId"
      :rows="rows"
      :ingredient-id="sidebar.ingredientId"
      @close="sidebar = null"
      @saved="onSaved"
    />
  </section>
</template>
