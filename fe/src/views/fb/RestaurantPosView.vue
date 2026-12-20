<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import {
  pesos,
  posPaymentMethods,
  posServices,
  posUrl,
  type PosCheck,
  type PosCheckLine,
  type PosCheckSummary,
  type PosMenu,
  type PosMenuItem,
} from '@/lib/restaurant-pos'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const menu = ref<PosMenu | null>(null)
const outletId = ref<number | null>(null)
const service = ref<string>('Dine In')
const categoryId = ref<number | 'all'>('all')
const search = ref('')
const openChecks = ref<PosCheckSummary[]>([])
const check = ref<PosCheck | null>(null)
const tableLabel = ref('')
const roomNumber = ref('')
const rooms = ref<string[]>([])
const guests = ref<number | null>(null)
const waiter = ref('')
const customerName = ref('')
const customerPhone = ref('')
const deliveryAddress = ref('')
const payment = ref<string>('Cash')
const error = ref('')
const notice = ref('')
const busy = ref(false)

const categories = computed(() => menu.value?.categories ?? [])

const visibleItems = computed<PosMenuItem[]>(() => {
  const term = search.value.trim().toLowerCase()
  const pool =
    categoryId.value === 'all'
      ? categories.value.flatMap((category) => category.items)
      : (categories.value.find((category) => category.id === categoryId.value)?.items ?? [])
  return term ? pool.filter((item) => item.name.toLowerCase().includes(term)) : pool
})

/** Takeaway and delivery orders have no table or room: the customer is who the order is for. */
const isCounterService = computed(() => service.value === 'Takeaway' || service.value === 'Delivery')
const isDelivery = computed(() => service.value === 'Delivery')

const isOpen = computed(() => check.value?.status === 'Open')
const unsentCount = computed(() => check.value?.items.filter((line) => !line.sent_to_kitchen).length ?? 0)
const hasLines = computed(() => (check.value?.items.length ?? 0) > 0)

const tabClass = (active: boolean) =>
  active ? 'bg-brand text-white' : 'text-ink/70 hover:bg-brand-soft hover:text-brand'

/** Runs one action, showing its error message if it fails. */
async function run(action: () => Promise<void>, success = '') {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    await action()
    // The success message shows only once the server has accepted the change.
    notice.value = success
  } catch (e) {
    error.value = errorMessage(e)
    notice.value = ''
  } finally {
    busy.value = false
  }
}

async function loadMenu() {
  const { data } = await api.get<{ data: PosMenu }>(posUrl('menu'))
  menu.value = data.data
  outletId.value ??= data.data.outlets[0]?.id ?? null
  const roomList = await api.get<{ data: string[] }>(posUrl('rooms'))
  rooms.value = roomList.data.data
}

async function loadOpenChecks() {
  if (outletId.value === null) {
    openChecks.value = []
    return
  }
  const { data } = await api.get<{ data: PosCheckSummary[] }>(posUrl('checks'), { params: { outlet_id: outletId.value } })
  openChecks.value = data.data
}

function applyCheck(next: PosCheck) {
  check.value = next
}

async function openExisting(summary: PosCheckSummary) {
  await run(async () => {
    const { data } = await api.get<{ data: PosCheck }>(posUrl(`checks/${summary.id}`))
    applyCheck(data.data)
  })
}

async function openNewCheck(): Promise<PosCheck | null> {
  if (outletId.value === null) return null
  const { data } = await api.post<{ data: PosCheck }>(posUrl('checks'), {
    outlet_id: outletId.value,
    service: service.value,
    table_label: service.value === 'Room Service' ? null : tableLabel.value.trim() || null,
    room_number: service.value === 'Room Service' ? roomNumber.value || null : null,
    guests: isCounterService.value ? null : guests.value,
    waiter: waiter.value.trim() || null,
    customer_name: isCounterService.value ? customerName.value.trim() || null : null,
    customer_phone: isCounterService.value ? customerPhone.value.trim() || null : null,
    delivery_address: isDelivery.value ? deliveryAddress.value.trim() || null : null,
  })
  applyCheck(data.data)
  tableLabel.value = ''
  roomNumber.value = ''
  guests.value = null
  waiter.value = ''
  customerName.value = ''
  customerPhone.value = ''
  deliveryAddress.value = ''
  await loadOpenChecks()
  return data.data
}

/** Adds one of an item to the open check, opening a check first when none is open. */
function addItem(item: PosMenuItem) {
  if (!item.is_available) return
  run(async () => {
    let current = isOpen.value ? check.value : null
    current ??= await openNewCheck()
    if (current === null) return
    const { data } = await api.post<{ data: PosCheck }>(posUrl(`checks/${current.id}/items`), { menu_item_id: item.id, quantity: 1 })
    applyCheck(data.data)
  })
}

function changeQuantity(line: PosCheckLine, delta: number) {
  if (!check.value || line.sent_to_kitchen) return
  const next = line.quantity + delta
  if (next < 1) return removeLine(line)
  run(async () => {
    const { data } = await api.patch<{ data: PosCheck }>(posUrl(`checks/${check.value?.id}/items/${line.id}`), { quantity: next })
    applyCheck(data.data)
  })
}

function removeLine(line: PosCheckLine) {
  if (!check.value || line.sent_to_kitchen) return
  run(async () => {
    const { data } = await api.delete<{ data: PosCheck }>(posUrl(`checks/${check.value?.id}/items/${line.id}`))
    applyCheck(data.data)
  })
}

function sendKot() {
  if (!check.value) return
  const lines = unsentCount.value
  run(async () => {
    const { data } = await api.post<{ data: PosCheck }>(posUrl(`checks/${check.value?.id}/kot`))
    applyCheck(data.data)
  }, `Sent ${lines} ${lines === 1 ? 'line' : 'lines'} to the kitchen.`)
}

function settle() {
  if (!check.value) return
  const code = check.value.code
  run(async () => {
    const { data } = await api.post<{ data: PosCheck }>(posUrl(`checks/${check.value?.id}/settle`), { payment_method: payment.value })
    applyCheck(data.data)
    await loadOpenChecks()
  }, `${code} settled, paid by ${payment.value}.`)
}

// Only a check with no items can be voided. Voiding is not undone, so the cashier confirms first.
function voidCheck() {
  if (!check.value || hasLines.value) return
  const code = check.value.code
  if (!window.confirm(`Void ${code}? It has no items and cannot be reopened.`)) return
  run(async () => {
    const { data } = await api.post<{ data: PosCheck }>(posUrl(`checks/${check.value?.id}/void`))
    applyCheck(data.data)
    await loadOpenChecks()
  }, `${code} voided.`)
}

function closeCheck() {
  check.value = null
  notice.value = ''
  error.value = ''
}

function changeOutlet() {
  closeCheck()
  run(loadOpenChecks)
}

/** Clears the open check so the form starts a new bill. */
function startNewBill() {
  closeCheck()
}

const allItemCount = computed(() => categories.value.reduce((total, category) => total + category.items.length, 0))

onMounted(() => {
  run(async () => {
    await loadMenu()
    await loadOpenChecks()
  })
})
</script>

<template>
  <section class="flex flex-col gap-3">
    <header class="flex flex-wrap items-center gap-3">
      <div class="flex items-center gap-2">
        <Icon name="utensils" class="text-brand" />
        <h1 class="text-xl font-semibold text-ink">Restaurant POS</h1>
      </div>

      <select
        v-model="outletId"
        aria-label="Outlet"
        class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand"
        @change="changeOutlet"
      >
        <option v-for="outlet in menu?.outlets ?? []" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
      </select>

      <div class="flex rounded-sm bg-white p-1 ring-1 ring-brand-line" role="tablist" aria-label="Service">
        <button
          v-for="option in posServices"
          :key="option"
          type="button"
          role="tab"
          :aria-selected="service === option"
          class="rounded-xs px-3 py-1.5 text-sm transition-colors"
          :class="tabClass(service === option)"
          @click="service = option"
        >
          {{ option }}
        </button>
      </div>

      <div class="ml-auto flex flex-wrap items-center gap-2">
        <button type="button" disabled title="Coming soon" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-muted ring-1 ring-brand-line disabled:opacity-60">
          <Icon name="table-cells" /> Tables
        </button>
        <button type="button" disabled title="Coming soon" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-muted ring-1 ring-brand-line disabled:opacity-60">
          <Icon name="list" /> Orders
        </button>
        <button type="button" disabled title="Coming soon" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-muted ring-1 ring-brand-line disabled:opacity-60">
          <Icon name="clock-rotate-left" /> Order history
        </button>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white disabled:opacity-50" :disabled="busy" @click="startNewBill">
          <Icon name="plus" /> New Bill
        </button>
        <button type="button" disabled title="Coming soon" class="rounded-xs bg-white px-3 py-2 text-sm text-muted ring-1 ring-brand-line disabled:opacity-60">
          More
        </button>
      </div>
    </header>

    <p class="text-sm text-muted">
      <span v-if="menu">Business date {{ menu.business_date }}</span>
    </p>

    <!-- Open checks -->
    <div v-if="openChecks.length" class="flex flex-wrap gap-2">
      <button
        v-for="summary in openChecks"
        :key="summary.id"
        type="button"
        class="flex items-center gap-2 rounded-xs bg-white px-3 py-1.5 text-sm ring-1 hover:bg-brand-soft"
        :class="check?.id === summary.id ? 'ring-brand bg-brand-soft text-brand' : 'ring-brand-line text-ink/80'"
        @click="openExisting(summary)"
      >
        <span>{{ summary.code.slice(-4) }}{{ summary.room_number ? ` · Rm ${summary.room_number}` : summary.table_label ? ` · T${summary.table_label}` : summary.customer_name ? ` · ${summary.customer_name}` : '' }}</span>
        <span class="text-xs text-muted">{{ pesos(summary.total) }}</span>
      </button>
    </div>

    <Alert :message="error" />
    <Alert v-if="notice" :message="notice" tone="success" />

    <div class="grid gap-4 xl:grid-cols-[minmax(0,1fr)_24rem]">
      <!-- Menu -->
      <div class="grid min-w-0 gap-0 overflow-hidden rounded-sm bg-white ring-1 ring-brand-line md:grid-cols-[12rem_minmax(0,1fr)]">
        <nav class="border-b border-brand-line bg-gray-50 md:border-r md:border-b-0" aria-label="Menu categories">
          <p class="px-4 pt-4 pb-2 text-xs font-semibold tracking-wide text-muted uppercase">Menu</p>
          <ul>
            <li>
              <button type="button" class="flex w-full items-center justify-between px-4 py-3 text-sm transition-colors" :class="categoryId === 'all' ? 'bg-brand text-white' : 'text-ink/80 hover:bg-brand-soft'" @click="categoryId = 'all'">
                <span>All</span>
                <span class="text-xs opacity-80">{{ allItemCount }}</span>
              </button>
            </li>
            <li v-for="category in categories" :key="category.id">
              <button type="button" class="flex w-full items-center justify-between px-4 py-3 text-sm transition-colors" :class="categoryId === category.id ? 'bg-brand text-white' : 'text-ink/80 hover:bg-brand-soft'" @click="categoryId = category.id">
                <span>{{ category.name }}</span>
                <span class="text-xs opacity-80">{{ category.items.length }}</span>
              </button>
            </li>
          </ul>
        </nav>

        <div class="min-w-0">
          <div class="border-b border-brand-line p-3">
            <label class="relative block">
              <span class="sr-only">Search menu items</span>
              <Icon name="magnifying-glass" class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
              <input
                v-model="search"
                type="search"
                placeholder="Search menu items…"
                class="w-full rounded-xs bg-white py-2 pr-3 pl-9 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand"
              />
            </label>
          </div>

          <p v-if="menu && visibleItems.length === 0" class="p-6 text-center text-sm text-muted">No menu items match.</p>

          <div class="grid grid-cols-2 gap-3 p-3 sm:grid-cols-3 2xl:grid-cols-4">
            <button
              v-for="item in visibleItems"
              :key="item.id"
              type="button"
              class="flex flex-col overflow-hidden rounded-sm bg-white text-left ring-1 ring-brand-line transition hover:ring-brand disabled:opacity-50"
              :disabled="!item.is_available || busy"
              @click="addItem(item)"
            >
              <span class="flex h-28 items-center justify-center bg-gray-50 text-muted">
                <img v-if="item.image_url" :src="item.image_url" :alt="item.name" class="h-full w-full object-cover" />
                <Icon v-else name="utensils" class="fa-xl" />
              </span>
              <span class="flex flex-1 flex-col gap-2 p-3">
                <span class="text-sm font-medium text-ink">{{ item.name }}</span>
                <span class="mt-auto flex items-center justify-between">
                  <span class="text-sm font-semibold text-ink">{{ pesos(item.price) }}</span>
                  <span v-if="!item.is_available" class="text-xs text-muted">Unavailable</span>
                  <span v-else class="flex h-7 w-7 items-center justify-center rounded-full bg-brand text-white"><Icon name="plus" /></span>
                </span>
              </span>
            </button>
          </div>
        </div>
      </div>

      <!-- Check -->
      <aside class="flex min-w-0 flex-col rounded-sm bg-white ring-1 ring-brand-line">
        <template v-if="check">
          <div class="flex items-start justify-between gap-3 border-b border-brand-line p-4">
            <div class="min-w-0">
              <p class="text-xs text-muted">{{ check.code }} · {{ check.outlet.name }}</p>
              <p class="truncate text-sm font-medium text-ink">
                {{ check.service }}<span v-if="check.room_number"> · Room {{ check.room_number }}</span><span v-else-if="check.table_label"> · Table {{ check.table_label }}</span><span v-if="check.guests"> · {{ check.guests }} guests</span>
              </p>
              <p v-if="check.customer_name" class="truncate text-xs text-muted">
                {{ check.customer_name }}<span v-if="check.customer_phone"> · {{ check.customer_phone }}</span>
              </p>
              <p v-if="check.delivery_address" class="truncate text-xs text-muted">{{ check.delivery_address }}</p>
              <p v-if="check.waiter" class="text-xs text-muted">Waiter {{ check.waiter }}</p>
            </div>
            <button type="button" class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand" aria-label="Close check" @click="closeCheck">
              <Icon name="xmark" />
            </button>
          </div>

          <p v-if="!isOpen" class="border-b border-brand-line bg-gray-50 px-4 py-2 text-sm text-muted">{{ check.status === 'Voided' ? 'This check was voided.' : 'This check is settled.' }}</p>
        </template>

        <template v-else>
          <div class="space-y-3 border-b border-brand-line p-4">
            <p class="text-sm font-medium text-ink">New check</p>
            <template v-if="isCounterService">
              <div class="grid grid-cols-2 gap-2">
                <input v-model="customerName" aria-label="Customer name" placeholder="Customer name" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
                <input v-model="customerPhone" type="tel" aria-label="Phone" placeholder="Phone" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
              </div>
              <input v-if="isDelivery" v-model="deliveryAddress" aria-label="Delivery address" placeholder="Delivery address" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
            </template>
            <div v-else class="grid grid-cols-2 gap-2">
              <select v-if="service === 'Room Service'" v-model="roomNumber" aria-label="Room" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand">
                <option value="">Room…</option>
                <option v-for="room in rooms" :key="room" :value="room">{{ room }}</option>
              </select>
              <input v-else v-model="tableLabel" aria-label="Table" placeholder="Table" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
              <input v-model.number="guests" type="number" min="1" max="99" aria-label="Guests" placeholder="Guests" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
            </div>
            <input v-model="waiter" aria-label="Waiter" placeholder="Waiter (optional)" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
            <button type="button" class="w-full rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white disabled:opacity-50" :disabled="busy || outletId === null" @click="run(() => openNewCheck().then(() => undefined))">
              Open check
            </button>
          </div>
        </template>

        <!-- Items -->
        <div class="flex items-center justify-between border-b border-brand-line px-4 py-2.5">
          <p class="text-xs font-semibold tracking-wide text-muted uppercase">Items · {{ check ? check.items.length : 0 }}</p>
        </div>

        <div class="min-h-40 flex-1 overflow-y-auto bg-gray-50 p-3">
          <div v-if="!check || !hasLines" class="flex h-full flex-col items-center justify-center gap-2 p-8 text-center text-muted">
            <Icon name="utensils" class="fa-xl" />
            <p class="text-sm">{{ check ? 'No items yet' : 'Pick an item to open a check' }}</p>
          </div>

          <ul v-else class="space-y-2">
            <li v-for="line in check.items" :key="line.id" class="rounded-xs bg-white p-3 ring-1 ring-brand-line">
              <div class="flex items-start justify-between gap-2">
                <div class="min-w-0">
                  <p class="truncate font-semibold text-ink">{{ line.name }}</p>
                  <p class="text-sm text-brand">{{ pesos(line.unit_price) }} × {{ line.quantity }} = {{ pesos(line.line_total) }}</p>
                </div>
                <button
                  v-if="!line.sent_to_kitchen && isOpen"
                  type="button"
                  class="rounded-xs p-1.5 text-red-600 hover:bg-red-50"
                  :aria-label="`Remove ${line.name}`"
                  :disabled="busy"
                  @click="removeLine(line)"
                >
                  <Icon name="trash" />
                </button>
              </div>

              <div v-if="!line.sent_to_kitchen && isOpen" class="mt-2 flex items-center gap-3">
                <button type="button" class="flex h-9 w-9 items-center justify-center rounded-xs ring-1 ring-brand-line hover:bg-brand-soft" :aria-label="`Less ${line.name}`" :disabled="busy" @click="changeQuantity(line, -1)">
                  <Icon name="minus" />
                </button>
                <span class="w-6 text-center text-base font-semibold text-ink" data-testid="line-qty">{{ line.quantity }}</span>
                <button type="button" class="flex h-9 w-9 items-center justify-center rounded-xs bg-brand text-white hover:opacity-90" :aria-label="`More ${line.name}`" :disabled="busy" @click="changeQuantity(line, 1)">
                  <Icon name="plus" />
                </button>
              </div>
              <p v-else class="mt-2 text-xs text-muted">
                <span class="rounded-xs bg-brand-soft px-1.5 py-0.5 text-brand">Sent to kitchen</span>
              </p>
            </li>
          </ul>
        </div>

        <!-- Totals and actions -->
        <div v-if="check" class="space-y-3 border-t border-brand-line p-4">
          <div class="flex items-end justify-between">
            <p class="text-xs text-muted">Subtotal {{ pesos(check.total) }}</p>
            <div class="text-right">
              <p class="text-xs font-semibold tracking-wide text-muted uppercase">Total</p>
              <p class="text-2xl font-bold text-ink" data-testid="check-total">{{ pesos(check.total) }}</p>
            </div>
          </div>

          <div class="flex gap-2" role="radiogroup" aria-label="Payment method">
            <button
              v-for="method in posPaymentMethods"
              :key="method"
              type="button"
              role="radio"
              :aria-checked="payment === method"
              class="flex-1 rounded-xs px-2 py-1.5 text-sm ring-1 ring-brand-line transition-colors disabled:opacity-50"
              :class="payment === method ? 'bg-brand text-white' : 'text-ink/70 hover:bg-brand-soft'"
              :disabled="!isOpen"
              @click="payment = method"
            >
              {{ method }}
            </button>
          </div>

          <button
            v-if="isOpen && !hasLines"
            type="button"
            class="mb-2 flex w-full items-center justify-center gap-2 rounded-xs px-3 py-2 text-sm text-red-700 ring-1 ring-red-200 hover:bg-red-50 disabled:opacity-50"
            :disabled="busy"
            @click="voidCheck"
          >
            <Icon name="xmark" /> Void empty check
          </button>

          <div class="flex gap-2">
            <button
              type="button"
              class="flex flex-1 items-center justify-center gap-2 rounded-xs bg-brand-soft px-3 py-3 text-sm font-semibold text-brand disabled:opacity-50"
              aria-label="Send to kitchen"
              :disabled="busy || !isOpen || unsentCount === 0"
              @click="sendKot"
            >
              <Icon name="paper-plane" /> KOT{{ unsentCount ? ` (${unsentCount})` : '' }}
            </button>
            <button
              type="button"
              class="flex flex-[2] items-center justify-center gap-2 rounded-xs bg-brand px-3 py-3 text-sm font-semibold text-white disabled:opacity-50"
              :disabled="busy || !isOpen || !hasLines"
              @click="settle"
            >
              <Icon name="wallet" /> Settle {{ pesos(check.total) }}
            </button>
          </div>
        </div>
      </aside>
    </div>
  </section>
</template>
