<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { canSupervise, canUpdate, hkUrl } from '@/lib/housekeeping'
import {
  laundryNextStep,
  laundryServices,
  piecesOf,
  type LaundryBoard,
  type LaundryOrder,
  type LaundryRate,
} from '@/lib/laundry'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import LaundryLogSidebar from '@/components/LaundryLogSidebar.vue'
import LaundryDocketDialog from '@/components/LaundryDocketDialog.vue'

type Tab = 'board' | 'prices' | 'billing'

const tabs = computed<{ key: Tab; label: string }[]>(() => [
  { key: 'board', label: 'Board' },
  { key: 'prices', label: 'Price menu' },
  { key: 'billing', label: 'Billing' },
])

const IN_HAND_STATUSES = ['Collected', 'In Process', 'Ready']
const statusChipClass: Record<string, string> = {
  Requested: 'bg-gray-100 text-ink/70',
  Collected: 'bg-amber-50 text-amber-800',
  'In Process': 'bg-sky-50 text-sky-800',
  Ready: 'bg-emerald-50 text-emerald-700',
  Delivered: 'bg-gray-100 text-muted',
  Cancelled: 'bg-gray-100 text-muted',
}

const tab = ref<Tab>('board')
const board = ref<LaundryBoard>({ requests: [], in_hand: [], recent: [] })
const rates = ref<LaundryRate[]>([])
const loading = ref(false)
const error = ref('')
const notice = ref('')
const busyId = ref<number | null>(null)
const logOpen = ref<{ collectNow: boolean } | null>(null)
const docketOrder = ref<LaundryOrder | null>(null)

// The card whose Return & deliver panel is open, and how many pieces came back for each item.
const returningId = ref<number | null>(null)
const returnLines = ref<Record<number, number>>({})

const newRate = ref({ item_name: '', service_type: laundryServices[0] as string, rate: 0, express_rate: null as number | null })
const drafts = ref<Record<number, { rate: number; express_rate: number | null }>>({})

const billable = computed(() => board.value.recent.filter((order) => order.status === 'Delivered'))

async function load() {
  loading.value = true
  try {
    const [boardRes, rateRes] = await Promise.all([
      api.get<{ data: LaundryBoard }>(hkUrl('laundry')),
      api.get<{ data: LaundryRate[] }>(hkUrl('laundry/rates')),
    ])
    board.value = boardRes.data.data
    rates.value = rateRes.data.data
    drafts.value = Object.fromEntries(rates.value.map((rate) => [rate.id, { rate: rate.rate, express_rate: rate.express_rate }]))
    error.value = ''
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

let timer: number | undefined
onMounted(() => {
  load()
  timer = window.setInterval(load, 20_000)
})
onUnmounted(() => window.clearInterval(timer))
watch(tab, () => {
  notice.value = ''
})

async function run(id: number, action: () => Promise<unknown>, done: string) {
  busyId.value = id
  error.value = ''
  notice.value = ''
  try {
    await action()
    notice.value = done
    await load()
  } catch (e) {
    error.value = errorMessage(e)
    await load()
  } finally {
    busyId.value = null
  }
}

function move(order: LaundryOrder) {
  const next = laundryNextStep[order.status]
  if (!next) return
  return run(order.id, () => api.post(hkUrl(`laundry/${order.id}/advance`)), `${order.code} is now ${next.status.toLowerCase()}.`)
}

function cancel(order: LaundryOrder) {
  return run(order.id, () => api.post(hkUrl(`laundry/${order.id}/cancel`)), `${order.code} cancelled.`)
}

function openReturn(order: LaundryOrder) {
  returningId.value = order.id
  returnLines.value = Object.fromEntries(order.items.map((item) => [item.id, item.qty]))
}

async function confirmReturn(order: LaundryOrder) {
  const returned = order.items.map((item) => ({
    item_id: item.id,
    returned_qty: Number(returnLines.value[item.id] ?? item.qty),
  }))
  await run(order.id, () => api.post(hkUrl(`laundry/${order.id}/deliver`), { returned }), `${order.code} returned and delivered.`)
  returningId.value = null
}

function onLogged(code: string) {
  logOpen.value = null
  notice.value = `${code} logged.`
  load()
}

function saveRate(rate: LaundryRate) {
  const draft = drafts.value[rate.id]
  if (!draft) return
  return run(rate.id, () => api.patch(hkUrl(`laundry/rates/${rate.id}`), { rate: draft.rate, express_rate: draft.express_rate, disabled: rate.disabled }), `${rate.item_name} (${rate.service_type}) price saved.`)
}

function toggleRate(rate: LaundryRate) {
  return run(
    rate.id,
    () => api.patch(hkUrl(`laundry/rates/${rate.id}`), { rate: rate.rate, express_rate: rate.express_rate, disabled: !rate.disabled }),
    `${rate.item_name} (${rate.service_type}) ${rate.disabled ? 'back on the menu' : 'taken off the menu'}.`,
  )
}

async function addRate() {
  error.value = ''
  notice.value = ''
  try {
    await api.post(hkUrl('laundry/rates'), {
      item_name: newRate.value.item_name.trim(),
      service_type: newRate.value.service_type,
      rate: Number(newRate.value.rate),
      express_rate: newRate.value.express_rate === null || newRate.value.express_rate === undefined ? null : Number(newRate.value.express_rate),
    })
    notice.value = `${newRate.value.item_name} added to the price menu.`
    newRate.value = { item_name: '', service_type: laundryServices[0], rate: 0, express_rate: null }
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const placeOf = (order: LaundryOrder) => (order.order_type === 'Guest' ? order.room_number ?? '?' : order.house_label ?? 'House')
const itemSummary = (order: LaundryOrder) => order.items.map((item) => `${item.qty} × ${item.item_name}`).join(', ')
const money = (amount: number) => `₱${amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
const isOpen = (order: LaundryOrder) => ['Requested', ...IN_HAND_STATUSES].includes(order.status)

const columns = computed(() => [
  { key: 'requests', title: 'Pickup requests', rows: board.value.requests, empty: 'No pickups waiting.' },
  { key: 'in_hand', title: 'In hand', rows: board.value.in_hand, empty: 'No laundry out right now.' },
  { key: 'recent', title: 'Recent', rows: board.value.recent, empty: 'Nothing recent.' },
])
</script>

<template>
  <Alert :message="error" />
  <Alert :message="notice" tone="success" />

  <section class="flex flex-wrap items-start justify-between gap-4">
    <div>
      <h1 class="flex items-center gap-3 font-display text-3xl font-semibold tracking-tight text-ink">
        <Icon name="shirt" class="text-brand" />
        Laundry
      </h1>
      <p class="mt-1 text-sm text-muted">Guest laundry and house laundry: pickup, processing, return and billing.</p>
    </div>
    <div v-if="canUpdate()" class="flex flex-wrap gap-2">
      <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line" @click="logOpen = { collectNow: false }">
        Log pickup request
      </button>
      <button type="button" class="flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white" @click="logOpen = { collectNow: true }">
        <Icon name="shirt" /> Collect now
      </button>
    </div>
  </section>

  <div class="mt-6 flex w-fit gap-1 rounded-sm bg-brand-soft p-1" role="tablist" aria-label="Laundry sections">
    <button
      v-for="item in tabs"
      :key="item.key"
      type="button"
      role="tab"
      class="rounded-xs px-4 py-2 text-sm"
      :class="item.key === tab ? 'bg-white font-semibold text-ink shadow-sm' : 'text-muted hover:text-ink'"
      :aria-selected="item.key === tab"
      @click="tab = item.key"
    >
      {{ item.label }}
    </button>
  </div>

  <!-- Board -->
  <div v-if="tab === 'board'" class="mt-6 grid gap-4 lg:grid-cols-3">
    <section v-for="column in columns" :key="column.key" class="space-y-3">
      <h2 class="text-sm font-semibold text-ink">{{ column.title }} ({{ column.rows.length }})</h2>
      <p v-if="!column.rows.length && !loading" class="rounded-sm border border-dashed border-brand-line p-6 text-center text-sm text-muted">
        {{ column.empty }}
      </p>

      <article v-for="order in column.rows" :key="order.id" class="space-y-3 rounded-sm bg-white p-4 ring-1 ring-brand-line">
        <div class="flex items-start justify-between gap-3">
          <div class="flex min-w-0 items-center gap-3">
            <p class="shrink-0 text-3xl font-semibold leading-none text-ink">{{ placeOf(order) }}</p>
            <div class="min-w-0">
              <p class="truncate font-medium text-ink">{{ order.guest_name || (order.order_type === 'House' ? 'House laundry' : 'Guest') }}</p>
              <p class="text-xs text-muted">{{ order.code }}</p>
            </div>
          </div>
          <p class="shrink-0 font-semibold text-ink">{{ order.complimentary ? 'Complimentary' : money(order.total) }}</p>
        </div>

        <div class="flex flex-wrap items-center gap-2 text-xs">
          <span class="rounded-xs px-2 py-0.5 font-semibold" :class="statusChipClass[order.status]">{{ order.status }}</span>
          <span class="rounded-xs bg-gray-100 px-2 py-0.5 text-ink/70">{{ piecesOf(order).sent }} pc</span>
          <span v-if="piecesOf(order).pending > 0" class="rounded-xs bg-rose-50 px-2 py-0.5 font-semibold text-rose-700">
            {{ piecesOf(order).pending }} pending
          </span>
          <span v-if="order.express" class="rounded-xs bg-brand-soft px-2 py-0.5 font-semibold text-brand">Express</span>
        </div>

        <p v-if="order.ready_by" class="text-xs text-muted">Ready by {{ order.ready_by }}</p>
        <p v-if="order.shortage_note" class="text-xs font-medium text-rose-700">Short: {{ order.shortage_note }}</p>
        <p v-else-if="order.status === 'Delivered' && !order.shortage_note" class="text-xs text-muted">Delivered in full · {{ itemSummary(order) }}</p>
        <p v-else class="text-xs text-ink/70">{{ itemSummary(order) }}</p>

        <!-- Return & deliver panel -->
        <div v-if="returningId === order.id" class="space-y-2 rounded-xs bg-brand-soft p-3">
          <p class="text-xs font-semibold text-brand">How many came back?</p>
          <div v-for="item in order.items" :key="item.id" class="flex items-center justify-between gap-3 text-sm text-ink">
            <span>{{ item.item_name }} · {{ item.qty }} sent</span>
            <input
              v-model.number="returnLines[item.id]"
              type="number"
              min="0"
              :max="item.qty"
              class="w-20 rounded-xs bg-white px-2 py-1 ring-1 ring-brand-line"
            />
          </div>
          <div class="flex gap-2 pt-1">
            <button
              type="button"
              :disabled="busyId === order.id"
              class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
              @click="confirmReturn(order)"
            >
              Confirm return
            </button>
            <button type="button" class="rounded-xs px-3 py-2 text-xs text-muted ring-1 ring-brand-line" @click="returningId = null">Keep</button>
          </div>
        </div>

        <div v-else class="flex flex-wrap items-center gap-2 pt-1">
          <button
            v-if="canUpdate() && laundryNextStep[order.status]"
            type="button"
            :disabled="busyId === order.id"
            class="rounded-xs bg-brand px-3 py-2 text-xs font-semibold text-white disabled:opacity-60"
            @click="move(order)"
          >
            {{ laundryNextStep[order.status]?.label }}
          </button>
          <button
            v-if="canUpdate() && IN_HAND_STATUSES.includes(order.status)"
            type="button"
            :disabled="busyId === order.id"
            class="rounded-xs px-3 py-2 text-xs text-ink ring-1 ring-brand-line disabled:opacity-60"
            @click="openReturn(order)"
          >
            Return &amp; deliver
          </button>
          <button
            v-if="canUpdate() && isOpen(order)"
            type="button"
            :disabled="busyId === order.id"
            class="px-2 py-2 text-xs text-muted hover:text-rose-700 disabled:opacity-60"
            @click="cancel(order)"
          >
            Cancel
          </button>
          <button type="button" class="ml-auto flex items-center gap-1 px-2 py-2 text-xs text-ink/80 hover:text-brand" @click="docketOrder = order">
            <Icon name="print" /> Docket
          </button>
        </div>
      </article>
    </section>
  </div>

  <!-- Price menu -->
  <section v-else-if="tab === 'prices'" class="mt-6 space-y-4">
    <div class="overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
      <table class="w-full min-w-[40rem] text-left text-sm">
        <thead class="bg-gray-50 text-xs uppercase text-muted">
          <tr>
            <th class="px-4 py-3 font-medium">Item</th>
            <th class="px-4 py-3 font-medium">Service</th>
            <th class="px-4 py-3 font-medium">Rate</th>
            <th class="px-4 py-3 font-medium">Express rate</th>
            <th class="px-4 py-3 font-medium">Status</th>
            <th class="px-4 py-3"></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-for="rate in rates" :key="rate.id" :class="rate.disabled ? 'text-muted' : ''">
            <td class="px-4 py-3">{{ rate.item_name }}</td>
            <td class="px-4 py-3">{{ rate.service_type }}</td>
            <td class="px-4 py-3">
              <input
                v-if="canSupervise() && drafts[rate.id]"
                v-model.number="drafts[rate.id]!.rate"
                type="number"
                min="0"
                step="0.01"
                class="w-28 rounded-xs bg-white px-2 py-1 ring-1 ring-brand-line"
              />
              <span v-else>{{ money(rate.rate) }}</span>
            </td>
            <td class="px-4 py-3">
              <input
                v-if="canSupervise() && drafts[rate.id]"
                v-model.number="drafts[rate.id]!.express_rate"
                type="number"
                min="0"
                step="0.01"
                class="w-28 rounded-xs bg-white px-2 py-1 ring-1 ring-brand-line"
              />
              <span v-else>{{ rate.express_rate === null ? '-' : money(rate.express_rate) }}</span>
            </td>
            <td class="px-4 py-3">{{ rate.disabled ? 'Off the menu' : 'On the menu' }}</td>
            <td class="px-4 py-3 text-right">
              <div v-if="canSupervise()" class="flex justify-end gap-2">
                <button type="button" :disabled="busyId === rate.id" class="rounded-xs px-3 py-1 text-xs text-ink ring-1 ring-brand-line disabled:opacity-60" @click="saveRate(rate)">Save</button>
                <button type="button" :disabled="busyId === rate.id" class="rounded-xs px-3 py-1 text-xs text-ink ring-1 ring-brand-line disabled:opacity-60" @click="toggleRate(rate)">
                  {{ rate.disabled ? 'Put back' : 'Take off' }}
                </button>
              </div>
            </td>
          </tr>
          <tr v-if="!rates.length">
            <td colspan="6" class="px-4 py-6 text-center text-muted">No items on the price menu yet.</td>
          </tr>
        </tbody>
      </table>
    </div>

    <form v-if="canSupervise()" class="grid gap-3 rounded-sm bg-white p-4 ring-1 ring-brand-line sm:grid-cols-5" @submit.prevent="addRate">
      <label class="block text-xs text-muted sm:col-span-2">
        Item
        <input v-model="newRate.item_name" type="text" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" />
      </label>
      <label class="block text-xs text-muted">
        Service
        <select v-model="newRate.service_type" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line">
          <option v-for="service in laundryServices" :key="service" :value="service">{{ service }}</option>
        </select>
      </label>
      <label class="block text-xs text-muted">
        Rate
        <input v-model.number="newRate.rate" type="number" min="0" step="0.01" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" />
      </label>
      <div class="flex items-end">
        <button type="submit" class="w-full rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white">Add to menu</button>
      </div>
    </form>
    <p v-else class="text-sm text-muted">Only a housekeeping supervisor can change the price menu.</p>
  </section>

  <!-- Billing -->
  <section v-else class="mt-6 space-y-4">
    <p class="rounded-xs bg-amber-50 p-3 text-sm text-amber-800">
      Posting laundry to a guest folio is not built yet. Delivered orders are listed here with their totals.
    </p>
    <div class="overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
      <table class="w-full min-w-[40rem] text-left text-sm">
        <thead class="bg-gray-50 text-xs uppercase text-muted">
          <tr>
            <th class="px-4 py-3 font-medium">Order</th>
            <th class="px-4 py-3 font-medium">Charged to</th>
            <th class="px-4 py-3 font-medium">Items</th>
            <th class="px-4 py-3 text-right font-medium">Total</th>
            <th class="px-4 py-3 font-medium">Folio</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-for="order in billable" :key="order.id">
            <td class="px-4 py-3 font-medium text-ink">{{ order.code }}</td>
            <td class="px-4 py-3">{{ placeOf(order) }}</td>
            <td class="px-4 py-3">{{ itemSummary(order) }}</td>
            <td class="px-4 py-3 text-right">{{ order.complimentary ? 'Complimentary' : money(order.total) }}</td>
            <td class="px-4 py-3">{{ order.posted_to_folio ? 'Posted' : 'Not posted' }}</td>
          </tr>
          <tr v-if="!billable.length">
            <td colspan="5" class="px-4 py-6 text-center text-muted">No delivered laundry to bill yet.</td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <LaundryLogSidebar v-if="logOpen" :collect-now="logOpen.collectNow" @close="logOpen = null" @saved="onLogged" />
  <LaundryDocketDialog v-if="docketOrder" :order="docketOrder" @close="docketOrder = null" />
</template>
