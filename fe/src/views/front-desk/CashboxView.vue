<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { dateTime as dateTimeIn, formatMoney } from '@/lib/reservation-detail'
import type { CashboxState } from '@/lib/cashbox'
import Alert from '@/components/Alert.vue'
import Spinner from '@/components/Spinner.vue'

const state = ref<CashboxState | null>(null)
const loadError = ref('')
const error = ref('')
const notice = ref('')
const busy = ref(false)
const openingCash = ref<number | ''>('')
const countedCash = ref<number | ''>('')
const note = ref('')

const canPost = computed(() => can('folio.post'))
const hotel = computed(() => workingProperty.list.find((property) => property.id === workingProperty.id))
const currency = computed(() => hotel.value?.currency ?? 'PHP')
// Shift times are the hotel's, whatever time zone the computer is set to.
const dateTime = (value: string) => dateTimeIn(value, hotel.value?.timezone)
const money = (amount: number) => formatMoney(amount, currency.value)
const base = () => `/properties/${workingProperty.id}/cashbox`

const session = computed(() => state.value?.open ?? null)
/** Counted less expected, or null until staff type a count. */
const difference = computed(() =>
  session.value === null || typeof countedCash.value !== 'number' ? null : Math.round((countedCash.value - session.value.expected) * 100) / 100,
)
const canClose = computed(() => difference.value !== null && (difference.value === 0 || note.value.trim() !== ''))

function differenceLabel(amount: number): string {
  if (amount === 0) return 'Matches'
  return amount < 0 ? `Short ${money(-amount)}` : `Over ${money(amount)}`
}
const differenceClass = (amount: number) => (amount === 0 ? 'text-emerald-700' : 'text-red-700')

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
const primaryButton =
  'rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50'

async function load() {
  if (workingProperty.id === null) return
  const id = workingProperty.id
  loadError.value = ''
  try {
    const res = await api.get<{ data: CashboxState }>(base())
    if (id === workingProperty.id) state.value = res.data.data
  } catch (e) {
    if (id === workingProperty.id) loadError.value = errorMessage(e)
  }
}

async function send(path: 'open' | 'close', body: object, done: string) {
  busy.value = true
  error.value = ''
  notice.value = ''
  try {
    const res = await api.post<{ data: CashboxState }>(`${base()}/${path}`, body)
    state.value = res.data.data
    openingCash.value = ''
    countedCash.value = ''
    note.value = ''
    notice.value = done
  } catch (e) {
    error.value = errorMessage(e)
    // The total may have moved while staff were counting, so show the latest one.
    await load()
  } finally {
    busy.value = false
  }
}

const openBox = () => send('open', { opening_cash: openingCash.value }, 'The cashbox is open.')

function closeBox() {
  if (session.value === null || difference.value === null) return
  void send(
    'close',
    {
      session_id: session.value.id,
      counted_cash: countedCash.value,
      expected_cash: session.value.expected,
      // A reason typed for an earlier count that did not match is not kept with one that does.
      note: difference.value === 0 ? null : note.value.trim() || null,
    },
    `The cashbox is closed. ${differenceLabel(difference.value)}.`,
  )
}

watch(
  () => workingProperty.id,
  () => {
    state.value = null
    openingCash.value = ''
    countedCash.value = ''
    note.value = ''
    error.value = ''
    notice.value = ''
    void load()
  },
  { immediate: true },
)
</script>

<template>
  <div v-if="loadError" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The cashbox did not load.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>
  <Alert class="rounded-lg!" :message="error" />
  <Alert class="rounded-lg!" :message="notice" tone="success" />

  <div>
    <div class="flex flex-wrap items-center gap-3">
      <h1 class="text-2xl font-semibold tracking-tight text-ink">Cashbox</h1>
      <PageTutorialButton lesson="fd-cashbox" />
    </div>
    <p class="mt-1 text-sm text-muted">The cash at the front desk. Card, GCash and other payments are not counted here.</p>
  </div>

  <div v-if="!state && !loadError" class="mt-10 flex justify-center"><Spinner /></div>

  <template v-if="state">
    <!-- Closed: count the starting cash. -->
    <section data-tour="fd.cash.closed" v-if="!session" class="mt-6 max-w-xl rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <h2 class="text-lg font-semibold text-ink">The cashbox is closed</h2>
      <p class="mt-1 text-sm text-muted">
        Count the cash in the box to start the shift. After that, cash payments, deposits and refunds are added for you.
      </p>
      <form v-if="canPost" class="mt-4 flex flex-wrap items-end gap-3" @submit.prevent="openBox">
        <label class="block min-w-48 flex-1 text-sm font-medium text-ink">
          Starting cash
          <input data-tour="fd.cash.opening" v-model.number="openingCash" type="number" min="0" step="0.01" required placeholder="0.00" :class="inputClass" />
        </label>
        <button data-tour="fd.cash.open" type="submit" :disabled="busy || typeof openingCash !== 'number'" :class="primaryButton">
          {{ busy ? 'Opening…' : 'Open cashbox' }}
        </button>
      </form>
      <p v-else class="mt-4 text-sm text-muted">Your account cannot open the cashbox.</p>
    </section>

    <!-- Open: what should be in the box, what moved, and the closing count. -->
    <div v-else class="mt-6 grid gap-6 xl:grid-cols-[minmax(0,1fr)_22rem] xl:items-start">
      <section data-tour="fd.cash.session" class="rounded-xl bg-white ring-1 ring-brand-line">
        <div class="p-6">
          <p class="text-sm text-muted">Opened {{ dateTime(session.opened_at) }} by {{ session.opened_by ?? 'staff' }}</p>
          <dl data-tour="fd.cash.figures" class="mt-4 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
            <div>
              <dt class="text-xs text-muted">Starting cash</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ money(session.opening_cash) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Cash in</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ money(session.cash_in) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Cash out</dt>
              <dd class="font-semibold tabular-nums text-ink">{{ money(session.cash_out) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Should be in the box</dt>
              <dd class="font-bold tabular-nums text-brand">{{ money(session.expected) }}</dd>
            </div>
          </dl>
        </div>
        <ul data-tour="fd.cash.entries" v-if="session.entries.length" class="divide-y divide-brand-line border-t border-brand-line text-sm">
          <li v-for="entry in session.entries" :key="entry.id" class="flex items-center justify-between gap-4 px-6 py-3">
            <span class="min-w-0">
              <span class="block truncate text-ink">{{ entry.what }}<template v-if="entry.guest">, {{ entry.guest }}</template></span>
              <span class="block text-xs text-muted">{{ dateTime(entry.at) }}<template v-if="entry.by"> by {{ entry.by }}</template></span>
            </span>
            <span class="font-semibold tabular-nums" :class="entry.amount < 0 ? 'text-red-700' : 'text-emerald-700'">
              {{ entry.amount < 0 ? '−' : '+' }}{{ money(Math.abs(entry.amount)) }}
            </span>
          </li>
        </ul>
        <p v-else class="border-t border-brand-line px-6 py-10 text-center text-sm text-muted">
          No cash has moved yet. Cash payments appear here when they are recorded.
        </p>
      </section>

      <form data-tour="fd.cash.close-form" v-if="canPost" class="space-y-4 rounded-xl bg-white p-5 ring-1 ring-brand-line" @submit.prevent="closeBox">
        <div>
          <h2 class="text-lg font-semibold text-ink">End the shift</h2>
          <p class="mt-1 text-sm text-muted">Count all the cash in the box, then type the total.</p>
        </div>
        <label class="block text-sm font-medium text-ink">
          Counted cash
          <input data-tour="fd.cash.counted" v-model.number="countedCash" type="number" min="0" step="0.01" required placeholder="0.00" :class="inputClass" />
        </label>
        <p data-tour="fd.cash.difference" v-if="difference !== null" role="status" class="text-sm font-semibold" :class="differenceClass(difference)">
          {{ differenceLabel(difference) }}
        </p>
        <label v-if="difference" class="block text-sm font-medium text-ink">
          Why is it {{ difference < 0 ? 'short' : 'over' }}?
          <textarea data-tour="fd.cash.note" v-model="note" rows="2" maxlength="500" required :class="inputClass" />
        </label>
        <button data-tour="fd.cash.close" type="submit" :disabled="busy || !canClose" :class="[primaryButton, 'w-full']">
          {{ busy ? 'Closing…' : 'Close cashbox' }}
        </button>
      </form>
    </div>

    <section data-tour="fd.cash.history" v-if="state.closed.length" class="mt-6 rounded-xl bg-white p-5 ring-1 ring-brand-line">
      <h2 class="text-lg font-semibold text-ink">Last shifts</h2>
      <div class="relative mt-3 overflow-x-auto">
        <table data-tour="fd.cash.table" class="w-full min-w-[44rem] text-left text-sm">
          <thead class="text-xs text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="py-3 pr-4 font-semibold">Opened</th>
              <th scope="col" class="px-4 py-3 font-semibold">Closed</th>
              <th scope="col" class="px-4 py-3 text-right font-semibold">Expected</th>
              <th scope="col" class="px-4 py-3 text-right font-semibold">Counted</th>
              <th scope="col" class="py-3 pl-4 font-semibold">Result</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="shift in state.closed" :key="shift.id" class="border-b border-brand-line align-top last:border-0">
              <td class="py-3 pr-4">{{ dateTime(shift.opened_at) }}<span class="block text-xs text-muted">{{ shift.opened_by }}</span></td>
              <td class="px-4 py-3">{{ dateTime(shift.closed_at) }}<span class="block text-xs text-muted">{{ shift.closed_by }}</span></td>
              <td class="px-4 py-3 text-right tabular-nums">{{ money(shift.expected) }}</td>
              <td class="px-4 py-3 text-right tabular-nums">{{ money(shift.counted) }}</td>
              <td class="py-3 pl-4">
                <span class="font-semibold" :class="differenceClass(shift.difference)">{{ differenceLabel(shift.difference) }}</span>
                <span v-if="shift.note" class="block text-xs text-muted">{{ shift.note }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </template>
</template>
