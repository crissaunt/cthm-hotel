<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import { can } from '@/lib/session'
import type { Property } from '@/types'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface Reservation {
  id: number
  ref: string
  guest: string
  room: string
  status: string
  arrival: string
  departure: string
}

interface PropertyAudit {
  id: number
  name: string
  businessDate: string | null
  arrivals: Reservation[]
  departures: Reservation[]
  // Cashier and POS data are not available yet, so these stay null and are not counted as checks.
  openCashiers: number | null
  openPosBills: number | null
  error: string | null
}

const route = useRoute()
const router = useRouter()

const audits = ref<PropertyAudit[]>([])
const loaded = ref(false)
const loading = ref(false)
const error = ref('')

const selectedAudit = computed(() => {
  if (typeof route.query.property !== 'string') return null
  const id = Number(route.query.property)
  return audits.value.find((audit) => audit.id === id) ?? null
})

function formatDate(iso: string | null): string {
  if (!iso) return 'unavailable'
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

function blockerCount(audit: PropertyAudit): number {
  return [audit.departures.length, audit.openCashiers, audit.openPosBills].filter((count) => (count ?? 0) > 0).length
}

function openAudit(audit: PropertyAudit) {
  router.push({ query: { property: String(audit.id) } })
}

function closeAudit() {
  router.push({ query: {} })
}

async function loadProperty(property: Property): Promise<PropertyAudit> {
  const base = `/properties/${property.id}`
  const empty: PropertyAudit = {
    id: property.id,
    name: property.property_name,
    businessDate: null,
    arrivals: [],
    departures: [],
    openCashiers: null,
    openPosBills: null,
    error: null,
  }

  try {
    const [dateRes, reservationRes] = await Promise.all([
      api.get<{ data: { business_date: string } }>(`${base}/business-date`),
      api.get<{ data: Reservation[] }>(`${base}/reservations`),
    ])
    const date = dateRes.data.data.business_date
    const reservations = reservationRes.data.data

    return {
      ...empty,
      businessDate: date,
      arrivals: reservations.filter((reservation) => reservation.status === 'Confirmed' && reservation.arrival <= date),
      departures: reservations.filter((reservation) => reservation.status === 'Checked In' && reservation.departure <= date),
    }
  } catch (e) {
    return { ...empty, error: errorMessage(e) }
  }
}

async function load() {
  if (!workingProperty.list.length) {
    loaded.value = true
    return
  }
  loading.value = true
  error.value = ''

  try {
    audits.value = await Promise.all(workingProperty.list.map(loadProperty))
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
    loaded.value = true
  }
}

// Checks we can read from the data available. Cashier tills and POS bills are excluded until they exist.
function checksFor(audit: PropertyAudit) {
  return [
    { label: 'Departures still in house', count: audit.departures.length },
    ...(audit.openCashiers === null ? [] : [{ label: 'Open cashier tills', count: audit.openCashiers }]),
    ...(audit.openPosBills === null ? [] : [{ label: 'Open POS bills', count: audit.openPosBills }]),
  ]
}

const unreadableChecks = ['Open cashier tills', 'Open POS bills']

interface JournalRow {
  time: string
  room: string
  guest: string
  code: string
  description: string
  debit: number
  credit: number
}

interface CloseResult {
  closed_date: string
  next_business_date: string
  room_nights: number
  room_nights_total: number
  journal: JournalRow[]
  totals: { debit: number; credit: number }
}

const closing = ref(false)
const closeResult = ref<CloseResult | null>(null)

function money(amount: number): string {
  const currency = workingProperty.list.find((property) => property.id === selectedAudit.value?.id)?.currency ?? 'PHP'
  return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount)
}

// Posts the room nights and rolls the business date forward. The journal shows what was posted.
async function closeDay() {
  if (!selectedAudit.value) return
  closing.value = true
  error.value = ''
  try {
    const res = await api.post<{ data: CloseResult }>(`/properties/${selectedAudit.value.id}/night-audit/close`)
    closeResult.value = res.data.data
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    closing.value = false
  }
}

async function checkIn(stay: Reservation) {
  if (!selectedAudit.value) return
  error.value = ''
  try {
    await api.post(`/properties/${selectedAudit.value.id}/reservations/${stay.id}/check-in`)
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

watch(() => route.query.property, () => (closeResult.value = null))

// Closing the day needs its own permission; staff without it can still review the checks.
const canClose = computed(() => can('night_audit.close'))

watch(() => workingProperty.list.length, load)
onMounted(load)
</script>

<template>
  <Alert :message="error" />

  <!-- Close the day for one property -->
  <template v-if="selectedAudit">
    <button type="button" class="mb-4 inline-flex items-center gap-2 text-sm text-muted hover:text-ink" @click="closeAudit">
      <Icon name="chevron-left" /> Night Audit
    </button>

    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">
          {{ closeResult ? `${formatDate(closeResult.closed_date)} closed` : `Close ${formatDate(selectedAudit.businessDate)}` }}
        </h1>
        <p class="mt-1 text-sm text-muted">{{ selectedAudit.name }}</p>
      </div>
      <div class="flex items-center gap-3">
        <span
          v-if="blockerCount(selectedAudit) > 0"
          class="inline-flex items-center gap-2 rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
        >
          <Icon name="triangle-exclamation" /> {{ blockerCount(selectedAudit) }} to look at
        </span>
        <button
          type="button"
          :disabled="!canClose || closing || closeResult !== null || blockerCount(selectedAudit) > 0"
          :title="!canClose ? 'You need permission to run the night audit' : blockerCount(selectedAudit) > 0 ? 'Resolve the items below first' : undefined"
          class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
          @click="closeDay"
        >
          <Icon name="moon" /> {{ closing ? 'Closing…' : `Close ${formatDate(selectedAudit.businessDate)}` }}
        </button>
      </div>
    </div>

    <p v-if="!canClose && !closeResult" class="mt-4 rounded-xs bg-amber-50 p-3 text-sm text-amber-800 ring-1 ring-amber-200">
      You can review these checks, but closing the day needs the night audit permission. Ask a manager to close it.
    </p>

    <section v-if="closeResult" class="mt-6 rounded-sm bg-emerald-50 p-4 text-sm text-emerald-800 ring-1 ring-emerald-200">
      Posted {{ closeResult.room_nights }} room {{ closeResult.room_nights === 1 ? 'night' : 'nights' }}
      ({{ money(closeResult.room_nights_total) }}). The business date is now {{ formatDate(closeResult.next_business_date) }}.
    </section>

    <section v-if="closeResult" class="mt-4 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-baseline justify-between gap-4">
        <h2 class="text-sm font-semibold text-ink">Journal for {{ formatDate(closeResult.closed_date) }}</h2>
        <span class="text-xs text-muted">Charges and payments posted on this date</span>
      </div>
      <div class="mt-4 overflow-x-auto">
        <table class="w-full min-w-[40rem] text-left text-sm">
          <thead class="text-xs uppercase tracking-wider text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="px-3 py-2 font-medium">Time</th>
              <th scope="col" class="px-3 py-2 font-medium">Room</th>
              <th scope="col" class="px-3 py-2 font-medium">Guest</th>
              <th scope="col" class="px-3 py-2 font-medium">Code</th>
              <th scope="col" class="px-3 py-2 font-medium">Description</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">Debit</th>
              <th scope="col" class="px-3 py-2 text-right font-medium">Credit</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="(row, index) in closeResult.journal" :key="index" class="border-b border-brand-line last:border-0">
              <td class="px-3 py-2 text-muted">{{ row.time }}</td>
              <td class="px-3 py-2 text-ink">{{ row.room }}</td>
              <td class="px-3 py-2 text-ink">{{ row.guest }}</td>
              <td class="px-3 py-2 text-ink">{{ row.code }}</td>
              <td class="px-3 py-2 text-muted">{{ row.description }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ row.debit ? money(row.debit) : '' }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ row.credit ? money(row.credit) : '' }}</td>
            </tr>
            <tr v-if="!closeResult.journal.length">
              <td colspan="7" class="px-3 py-8 text-center text-sm text-muted">Nothing was posted on this date.</td>
            </tr>
          </tbody>
          <tfoot>
            <tr class="font-semibold text-ink">
              <td colspan="5" class="px-3 pt-3 text-right">Total</td>
              <td class="px-3 pt-3 text-right">{{ money(closeResult.totals.debit) }}</td>
              <td class="px-3 pt-3 text-right">{{ money(closeResult.totals.credit) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </section>

    <template v-if="!closeResult">
    <section class="mt-6 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-baseline justify-between gap-2 text-sm">
        <span class="font-semibold text-ink">
          {{ checksFor(selectedAudit).filter((check) => check.count === 0).length }} of {{ checksFor(selectedAudit).length }} checks clear
        </span>
        <span class="text-muted">{{ unreadableChecks.join(' and ') }} can't be read yet, so they aren't counted.</span>
      </div>
      <div class="mt-3 h-2 overflow-hidden rounded-full bg-gray-100">
        <div
          class="h-2 rounded-full bg-emerald-700"
          :style="{
            width: `${(checksFor(selectedAudit).filter((check) => check.count === 0).length / checksFor(selectedAudit).length) * 100}%`,
          }"
        />
      </div>
    </section>

    <h2 class="mt-6 text-sm font-semibold text-ink">Needs you</h2>

    <section v-if="selectedAudit.departures.length" class="mt-3 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold text-ink">Departures still in house</h3>
        <span class="rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200">
          {{ selectedAudit.departures.length }}
        </span>
      </div>
      <p class="mt-1 text-xs text-muted">These guests are checked in and due to leave on or before this date. Check them out before closing the day.</p>
      <ul class="mt-4 divide-y divide-brand-line">
        <li v-for="stay in selectedAudit.departures" :key="stay.id" class="flex items-center justify-between gap-4 py-3 text-sm">
          <div>
            <p class="font-medium text-ink">{{ stay.guest }}</p>
            <p class="text-xs text-muted">
              {{ stay.ref }} · {{ stay.room }}
              <span v-if="selectedAudit.businessDate && stay.departure < selectedAudit.businessDate" class="font-medium text-rose-700">· Overdue since {{ stay.departure }}</span>
            </p>
          </div>
          <RouterLink to="/front-desk/in-house" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:ring-brand">
            Check out
          </RouterLink>
        </li>
      </ul>
    </section>

    <section v-else class="mt-3 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <p class="flex items-center gap-2 text-sm font-medium text-emerald-700">
        <Icon name="circle-check" /> No departures still in house.
      </p>
    </section>

    <section class="mt-3 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold text-ink">Open cashier tills</h3>
        <span class="rounded-full bg-gray-100 px-2 py-1 text-xs text-muted ring-1 ring-brand-line">Not built yet</span>
      </div>
      <p class="mt-1 text-xs text-muted">Till data is not available yet, so this check can't run. Close each till under Finance → Cashier.</p>
    </section>

    <section class="mt-3 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex items-center justify-between">
        <h3 class="text-sm font-semibold text-ink">Open POS bills</h3>
        <span class="rounded-full bg-gray-100 px-2 py-1 text-xs text-muted ring-1 ring-brand-line">Not built yet</span>
      </div>
      <p class="mt-1 text-xs text-muted">POS bill data is not available yet, so this check can't run.</p>
    </section>

    <details class="group mt-3 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <summary class="flex cursor-pointer list-none items-center justify-between text-sm font-semibold text-ink">
        For information · {{ selectedAudit.arrivals.length }}
        <Icon name="chevron-down" class="text-muted transition group-open:rotate-180" />
      </summary>
      <ul v-if="selectedAudit.arrivals.length" class="mt-4 divide-y divide-brand-line">
        <li v-for="stay in selectedAudit.arrivals" :key="stay.id" class="py-3 text-sm">
          <div class="flex items-center justify-between gap-4">
            <div>
              <p class="font-medium text-ink">{{ stay.guest }}</p>
              <p class="text-xs text-muted">{{ stay.ref }} · {{ stay.room }} · arriving today, not yet checked in</p>
            </div>
            <button type="button" class="shrink-0 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="checkIn(stay)">
              Check in
            </button>
          </div>
        </li>
      </ul>
      <p v-else class="mt-4 text-sm text-muted">No arrivals pending for this date.</p>
    </details>

    <section class="mt-6 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <h2 class="text-sm font-semibold text-ink">Notes for the manager</h2>
      <p class="mt-1 text-xs text-muted">Weather, incidents, hand-over. They print on the audit pack.</p>
      <textarea disabled rows="4" class="mt-4 w-full rounded-xs bg-gray-50 px-3 py-2 text-sm text-ink ring-1 ring-brand-line" />
      <p class="mt-2 text-xs text-muted">Saving notes is not built yet.</p>
    </section>
    </template>
  </template>

  <!-- Property list -->
  <template v-else>
    <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <h1 class="text-lg font-semibold text-ink">Night Audit</h1>
      <p class="mt-1 text-sm text-muted">Close each property's business date. The automatic audit does the same at the time set in Settings, Front Desk.</p>

      <div class="mt-6 grid gap-4 md:grid-cols-2">
        <article
          v-for="audit in audits"
          :key="audit.id"
          class="cursor-pointer rounded-sm p-6 ring-1 ring-brand-line hover:ring-brand"
          role="button"
          tabindex="0"
          @click="openAudit(audit)"
          @keydown.enter="openAudit(audit)"
        >
          <div class="flex items-start justify-between gap-4">
            <div>
              <h2 class="text-sm font-semibold text-ink">{{ audit.name }}</h2>
              <p class="mt-1 text-xs text-muted">
                <template v-if="audit.businessDate">Business date {{ formatDate(audit.businessDate) }}</template>
                <template v-else-if="audit.error">{{ audit.error }}</template>
                <template v-else>Business date unavailable</template>
              </p>
            </div>
            <span
              v-if="blockerCount(audit) > 0"
              class="inline-flex shrink-0 items-center gap-2 rounded-full bg-rose-50 px-2 py-1 text-xs font-medium text-rose-700 ring-1 ring-rose-200"
            >
              <Icon name="triangle-exclamation" /> {{ blockerCount(audit) }} blocker(s)
            </span>
            <span
              v-else
              class="inline-flex shrink-0 items-center gap-2 rounded-full bg-emerald-50 px-2 py-1 text-xs font-medium text-emerald-700 ring-1 ring-emerald-200"
            >
              <Icon name="circle-check" /> Ready
            </span>
          </div>

          <div class="mt-4 grid grid-cols-2 gap-3 sm:grid-cols-4">
            <div class="rounded-xs p-3 ring-1 ring-brand-line">
              <p class="text-[0.65rem] font-semibold uppercase tracking-wide text-muted">Arrivals pending</p>
              <p class="mt-1 text-lg font-semibold text-ink">{{ audit.arrivals.length }}</p>
            </div>
            <div class="rounded-xs p-3 ring-1 ring-brand-line">
              <p class="text-[0.65rem] font-semibold uppercase tracking-wide text-muted">Departures pending</p>
              <p class="mt-1 text-lg font-semibold" :class="audit.departures.length ? 'text-rose-600' : 'text-ink'">
                {{ audit.departures.length }}
              </p>
            </div>
            <div class="rounded-xs p-3 ring-1 ring-brand-line">
              <p class="text-[0.65rem] font-semibold uppercase tracking-wide text-muted">Open cashiers</p>
              <p class="mt-1 text-lg font-semibold text-ink">{{ audit.openCashiers ?? '—' }}</p>
            </div>
            <div class="rounded-xs p-3 ring-1 ring-brand-line">
              <p class="text-[0.65rem] font-semibold uppercase tracking-wide text-muted">Open POS bills</p>
              <p class="mt-1 text-lg font-semibold text-ink">{{ audit.openPosBills ?? '—' }}</p>
            </div>
          </div>

          <div class="mt-4 flex items-center justify-between gap-3">
            <p class="text-xs text-muted">No audit run yet</p>
            <span class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white">
              <Icon name="moon" /> {{ blockerCount(audit) > 0 ? 'Review and close' : 'Close the day' }}
            </span>
          </div>
        </article>

        <p v-if="!audits.length" class="py-10 text-center text-sm text-muted md:col-span-2">
          {{ !loaded || loading ? 'Loading properties…' : 'No properties yet. Add one under Hotel configuration first.' }}
        </p>
      </div>
    </section>

    <section class="mt-6 rounded-sm bg-white p-6 ring-1 ring-brand-line">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <h2 class="text-sm font-semibold text-ink">Audit history</h2>
        <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
          <select disabled title="Audit history is not built yet" class="rounded-xs bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed">
            <option v-for="audit in audits" :key="audit.id">{{ audit.name }}</option>
          </select>
          <span>From</span>
          <input type="date" disabled class="rounded-xs bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed" />
          <span>To</span>
          <input type="date" disabled class="rounded-xs bg-gray-50 px-3 py-2 text-ink ring-1 ring-brand-line disabled:cursor-not-allowed" />
          <button
            type="button"
            disabled
            title="Export is not built yet"
            class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
          >
            <Icon name="download" /> Export CSV
          </button>
        </div>
      </div>

      <div class="mt-6 overflow-x-auto">
        <table class="w-full min-w-4xl text-left text-sm">
          <thead class="text-xs uppercase tracking-wider text-muted">
            <tr class="border-b border-brand-line">
              <th scope="col" class="px-3 py-3 font-medium">Business date</th>
              <th scope="col" class="px-3 py-3 font-medium">Status</th>
              <th scope="col" class="px-3 py-3 font-medium">Trigger</th>
              <th scope="col" class="px-3 py-3 font-medium">Room nights</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Posted</th>
              <th scope="col" class="px-3 py-3 font-medium">No-shows</th>
              <th scope="col" class="px-3 py-3 font-medium">Exceptions</th>
              <th scope="col" class="px-3 py-3 text-right font-medium">Audit pack</th>
            </tr>
          </thead>
          <tbody>
            <tr>
              <td colspan="8" class="px-3 py-12 text-center text-sm text-muted">No audits found.</td>
            </tr>
          </tbody>
        </table>
      </div>
    </section>
  </template>
</template>
