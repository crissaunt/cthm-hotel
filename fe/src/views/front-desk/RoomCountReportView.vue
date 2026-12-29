<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { formatMoney, readableText, shortDate } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'

type RoomStatus = 'posted' | 'projected' | 'missing' | 'none'
type Settlement = 'paid' | 'partial' | 'unpaid' | 'none'

interface ReportRow {
  room: string | null
  room_type: string
  reservation: string
  guest: string
  market_segment: string | null
  pax: number
  check_in: string | null
  check_out: string | null
  departed: boolean
  departs_on_date: boolean
  rate: number | null
  posted: number
  posted_total: number
  projected: number
  status: RoomStatus
  payments: { mode: string; amount: number }[]
  paid: number
  settlement: Settlement
  billed_to: string | null
}

interface Discrepancy {
  type: string
  message: string
  room: string | null
}

interface Report {
  business_date: string
  business_date_state: 'open' | 'closed'
  open_business_date: string
  rows: ReportRow[]
  revenue: {
    posted: number
    projected: number
    estimated_total: number
    posted_tax: number
    posted_total: number
    adjustments: number
  }
  inventory: {
    total_rooms: number
    occupied: number
    vacant: number
    house_use: number
    blocked: number
    out_of_order: number | null
    sellable: number
    vacant_includes_out_of_order: boolean
  }
  availability: { room_type: string; inventory: number; occupied: number; sellable: number }[]
  activity: { arrivals_due: number; arrived: number; departures_due: number; departed: number }
  metrics: { occupancy_pct: number | null; adr: number | null; revpar: number | null; adr_partial: boolean }
  reconciliation: {
    available: boolean
    note?: string
    audit_run?: boolean
    audit_amount?: number | null
    auto_posted?: number
    later_changes?: number
    difference?: number | null
  }
  discrepancies: Discrepancy[]
  limitations: string[]
}

const report = ref<Report | null>(null)
const date = ref('')
const loading = ref(false)
const error = ref('')

let requestId = 0

const currency = computed(() => workingProperty.list.find((p) => p.id === workingProperty.id)?.currency ?? 'PHP')

// A missing figure is shown as a dash, never as zero.
function money(value: number | null | undefined): string {
  return value === null || value === undefined ? '—' : formatMoney(value, currency.value)
}

const statusLabel: Record<RoomStatus, string> = {
  posted: 'Posted',
  projected: 'Projected',
  missing: 'Missing',
  none: 'No night',
}

const statusClass: Record<RoomStatus, string> = {
  posted: 'bg-emerald-50 text-emerald-700 ring-emerald-200',
  projected: 'bg-brand-soft text-brand ring-brand-line',
  missing: 'bg-rose-50 text-rose-700 ring-rose-200',
  none: 'bg-gray-100 text-muted ring-brand-line',
}

const settlementLabel: Record<Settlement, string> = {
  paid: 'Paid',
  partial: 'Partial',
  unpaid: 'Unpaid',
  none: 'No charges',
}

const isOpen = computed(() => report.value?.business_date_state === 'open')

// Each call gets an id, so an older response that arrives late cannot replace a newer date.
async function load() {
  if (workingProperty.id === null) return
  const id = ++requestId
  loading.value = true
  error.value = ''

  const params: Record<string, string> = {}
  if (date.value) params.date = date.value

  try {
    await readPage<{ data: Report }>(`/properties/${workingProperty.id}/reports/room-count`, (body) => {
      if (id !== requestId) return
      report.value = body.data
      date.value = body.data.business_date
      loading.value = false
    }, params)
  } catch (e) {
    if (id !== requestId) return
    error.value = errorMessage(e)
  } finally {
    if (id === requestId) loading.value = false
  }
}

function printReport() {
  window.print()
}

watch(
  () => workingProperty.id,
  () => {
    date.value = ''
    report.value = null
    load()
  },
)

onMounted(load)

// The page size cannot be scoped to one page, so it is there only while this report is open. Other pages print upright.
const pageStyle = document.createElement('style')
pageStyle.textContent = '@page { size: landscape; margin: 12mm; }'
onMounted(() => document.head.append(pageStyle))
onUnmounted(() => pageStyle.remove())

const propertyName = computed(() => workingProperty.list.find((p) => p.id === workingProperty.id)?.property_name ?? '')
</script>

<template>
  <div v-if="error" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800 print:hidden" role="alert">
    <p><span class="font-semibold">The room count did not load.</span> {{ error }}</p>
    <button type="button" class="rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
  </div>

  <section class="flex flex-wrap items-start justify-between gap-6 print:hidden">
    <div>
      <h2 class="text-xl font-semibold text-ink">Room Count &amp; Sales</h2>
      <p class="mt-1 text-sm text-muted">Rooms, guests and room revenue for one business date. Read only.</p>
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <label data-tour="fd.rc.date" class="flex items-center gap-2 text-sm text-muted">
        Business date
        <input
          v-model="date"
          type="date"
          :max="report?.open_business_date"
          class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
          @change="load"
        />
      </label>
      <button data-tour="fd.rc.print"
        type="button"
        class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:opacity-50"
        :disabled="!report"
        @click="printReport"
      >
        <Icon name="print" /> Print
      </button>
    </div>
  </section>

  <p v-if="report" class="hidden text-lg font-semibold text-ink print:block">{{ propertyName }} · Room Count &amp; Sales</p>
  <div data-tour="fd.rc.status" v-if="report" class="mt-4 flex flex-wrap items-center gap-3 text-sm">
    <span class="font-semibold text-ink">{{ shortDate(report.business_date) }}</span>
    <span
      class="rounded-md px-2 py-0.5 text-xs font-medium ring-1"
      :class="isOpen ? 'bg-brand-soft text-brand ring-brand-line' : 'bg-gray-100 text-ink ring-brand-line'"
    >
      {{ isOpen ? 'Open business date · projections shown' : 'Closed business date · posted figures only' }}
    </span>
  </div>

  <p v-if="loading && !report" class="mt-6 text-sm text-muted">Loading the room count…</p>
  <p v-else-if="!report && !error" class="mt-6 text-sm text-muted">Pick a property to see its room count.</p>

  <template v-if="report">
    <section class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
      <div data-tour="fd.rc.revenue" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
        <h2 class="text-xs font-semibold text-muted">Room revenue (before tax)</h2>
        <dl class="mt-2 space-y-1 text-sm">
          <div class="flex justify-between"><dt class="text-muted">Posted</dt><dd class="text-ink">{{ money(report.revenue.posted) }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Projected (not yet posted)</dt><dd class="text-ink">{{ money(report.revenue.projected) }}</dd></div>
          <div class="flex justify-between border-t border-brand-line pt-1 font-semibold"><dt>Estimated total</dt><dd>{{ money(report.revenue.estimated_total) }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Tax on posted</dt><dd class="text-ink">{{ money(report.revenue.posted_tax) }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Adjustments (not in revenue)</dt><dd class="text-ink">{{ money(report.revenue.adjustments) }}</dd></div>
        </dl>
      </div>

      <div data-tour="fd.rc.rooms" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
        <h2 class="text-xs font-semibold text-muted">Rooms</h2>
        <dl class="mt-2 space-y-1 text-sm">
          <div class="flex justify-between"><dt class="text-muted">Total rooms</dt><dd class="text-ink">{{ report.inventory.total_rooms }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Occupied (guests)</dt><dd class="text-ink">{{ report.inventory.occupied }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">House use</dt><dd class="text-ink">{{ report.inventory.house_use }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Blocked</dt><dd class="text-ink">{{ report.inventory.blocked }}</dd></div>
          <div class="flex justify-between">
            <dt class="text-muted">Out of order</dt>
            <dd class="text-ink">{{ report.inventory.out_of_order ?? 'Not known for a closed date' }}</dd>
          </div>
          <div class="flex justify-between">
            <dt class="text-muted">Vacant{{ report.inventory.vacant_includes_out_of_order ? ' (incl. out of order)' : '' }}</dt>
            <dd class="text-ink">{{ report.inventory.vacant }}</dd>
          </div>
          <div class="flex justify-between border-t border-brand-line pt-1 font-semibold"><dt>Sellable</dt><dd>{{ report.inventory.sellable }}</dd></div>
        </dl>
      </div>

      <div data-tour="fd.rc.performance" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
        <h2 class="text-xs font-semibold text-muted">Performance</h2>
        <dl class="mt-2 space-y-1 text-sm">
          <div class="flex justify-between"><dt class="text-muted">Occupancy</dt><dd class="text-ink">{{ report.metrics.occupancy_pct === null ? '—' : `${report.metrics.occupancy_pct}%` }}</dd></div>
          <div class="flex justify-between">
            <dt class="text-muted">ADR{{ report.metrics.adr_partial ? ' (partial, some rooms unposted)' : '' }}</dt>
            <dd class="text-ink">{{ money(report.metrics.adr) }}</dd>
          </div>
          <div class="flex justify-between"><dt class="text-muted">RevPAR</dt><dd class="text-ink">{{ money(report.metrics.revpar) }}</dd></div>
        </dl>
      </div>

      <div data-tour="fd.rc.activity" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
        <h2 class="text-xs font-semibold text-muted">Arrivals and departures</h2>
        <dl class="mt-2 space-y-1 text-sm">
          <div class="flex justify-between"><dt class="text-muted">Arrivals due</dt><dd class="text-ink">{{ report.activity.arrivals_due }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Arrived</dt><dd class="text-ink">{{ report.activity.arrived }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Departures still due</dt><dd class="text-ink">{{ report.activity.departures_due }}</dd></div>
          <div class="flex justify-between"><dt class="text-muted">Departed</dt><dd class="text-ink">{{ report.activity.departed }}</dd></div>
        </dl>
      </div>
    </section>

    <section class="mt-6 rounded-xl bg-white ring-1 ring-brand-line">
      <div class="relative overflow-x-auto print:overflow-visible">
        <table data-tour="fd.rc.table" class="print-table min-w-full text-sm print:text-xs">
          <thead class="table-header-group bg-canvas text-left text-xs font-semibold text-muted">
            <tr>
              <th class="sticky left-0 bg-canvas px-3 py-2">Room</th>
              <th class="px-3 py-2">Type</th>
              <th class="px-3 py-2">Guest</th>
              <th class="px-3 py-2 text-right">PAX</th>
              <th class="px-3 py-2">Stay</th>
              <th class="px-3 py-2 text-right">Rate</th>
              <th class="px-3 py-2 text-right">Posted</th>
              <th class="px-3 py-2 text-right">Projected</th>
              <th class="px-3 py-2">Status</th>
              <th class="px-3 py-2">Remarks</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-brand-line">
            <tr v-if="report.rows.length === 0">
              <td colspan="10" class="px-3 py-6 text-center text-muted">No rooms were occupied on this date.</td>
            </tr>
            <tr v-for="row in report.rows" :key="row.reservation" class="align-top">
              <td class="sticky left-0 bg-white px-3 py-2 font-medium text-ink">{{ row.room ?? '—' }}</td>
              <td class="px-3 py-2 text-muted">{{ row.room_type }}</td>
              <td class="px-3 py-2">
                <div class="text-ink">{{ row.guest }}</div>
                <div class="text-xs text-muted">
                  {{ row.reservation }}<template v-if="row.market_segment"> · {{ row.market_segment }}</template>
                </div>
              </td>
              <td class="px-3 py-2 text-right text-ink">{{ row.pax }}</td>
              <td class="px-3 py-2 text-muted">
                {{ row.check_in ? shortDate(row.check_in) : '—' }} – {{ row.check_out ? shortDate(row.check_out) : '—' }}
                <div v-if="row.departed" class="text-xs">Checked out</div>
                <div v-else-if="row.departs_on_date" class="text-xs">Departing</div>
              </td>
              <td class="px-3 py-2 text-right text-ink">{{ money(row.rate) }}</td>
              <td class="px-3 py-2 text-right text-ink">{{ money(row.posted) }}</td>
              <td class="px-3 py-2 text-right text-brand">{{ row.status === 'projected' ? money(row.projected) : '—' }}</td>
              <td class="px-3 py-2">
                <span class="rounded-md px-2 py-0.5 text-xs font-medium ring-1" :class="statusClass[row.status]">
                  {{ statusLabel[row.status] }}
                </span>
              </td>
              <td class="px-3 py-2 text-xs">
                <div v-for="payment in row.payments" :key="payment.mode" class="text-ink">
                  {{ payment.mode }} {{ money(payment.amount) }}
                </div>
                <div v-if="row.payments.length === 0" class="text-muted">No payment</div>
                <div class="text-muted">
                  {{ settlementLabel[row.settlement] }}<template v-if="row.billed_to"> · {{ row.billed_to }}</template>
                </div>
              </td>
            </tr>
          </tbody>
          <tfoot class="border-t border-brand-line font-semibold text-ink">
            <tr>
              <td colspan="6" class="px-3 py-2 text-right">Totals (before tax)</td>
              <td class="px-3 py-2 text-right">{{ money(report.revenue.posted) }}</td>
              <td class="px-3 py-2 text-right">{{ money(report.revenue.projected) }}</td>
              <td colspan="2" class="px-3 py-2 text-xs font-normal text-muted">Estimated total {{ money(report.revenue.estimated_total) }}</td>
            </tr>
          </tfoot>
        </table>
      </div>
    </section>

    <section data-tour="fd.rc.availability" v-if="report.availability.length" class="mt-6 rounded-xl bg-white p-4 ring-1 ring-brand-line">
      <h2 class="text-lg font-semibold text-ink">Availability by room type</h2>
      <table class="mt-3 min-w-full text-sm">
        <thead class="text-left text-xs font-semibold text-muted">
          <tr>
            <th class="py-1">Room type</th>
            <th class="py-1 text-right">Rooms</th>
            <th class="py-1 text-right">Occupied</th>
            <th class="py-1 text-right">Sellable</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-for="type in report.availability" :key="type.room_type">
            <td class="py-1.5 text-ink">{{ type.room_type }}</td>
            <td class="py-1.5 text-right">{{ type.inventory }}</td>
            <td class="py-1.5 text-right">{{ type.occupied }}</td>
            <td class="py-1.5 text-right">{{ type.sellable }}</td>
          </tr>
        </tbody>
      </table>
    </section>

    <section data-tour="fd.rc.discrepancies" v-if="report.discrepancies.length" class="mt-6 rounded-xl bg-rose-50 p-4 ring-1 ring-rose-200">
      <h2 class="flex items-center gap-2 text-lg font-semibold text-rose-700">
        <Icon name="triangle-exclamation" /> Discrepancies to review
      </h2>
      <ul class="mt-2 list-disc space-y-1 pl-5 text-sm text-rose-800">
        <li v-for="(item, index) in report.discrepancies" :key="index">{{ readableText(item.message) }}</li>
      </ul>
    </section>

    <section class="mt-6 rounded-xl bg-white p-4 ring-1 ring-brand-line">
      <h2 data-tour="fd.rc.reconciliation" class="text-lg font-semibold text-ink">Reconciliation to the night audit</h2>
      <p v-if="!report.reconciliation.available" class="mt-2 text-sm text-muted">{{ report.reconciliation.note }}</p>
      <dl v-else class="mt-2 grid gap-2 text-sm sm:grid-cols-4">
        <div><dt class="text-muted">Night audit run</dt><dd class="text-ink">{{ report.reconciliation.audit_run ? 'Recorded' : 'Missing' }}</dd></div>
        <div><dt class="text-muted">Audit posted total</dt><dd class="text-ink">{{ money(report.reconciliation.audit_amount ?? null) }}</dd></div>
        <div><dt class="text-muted">Room nights posted (incl. tax)</dt><dd class="text-ink">{{ money(report.reconciliation.auto_posted) }}</dd></div>
        <div><dt class="text-muted">Changed since the close</dt><dd class="text-ink">{{ money(report.reconciliation.later_changes) }}</dd></div>
      </dl>
    </section>

    <section class="mt-6 rounded-xl bg-white p-4 ring-1 ring-brand-line">
      <h2 data-tour="fd.rc.howto" class="text-lg font-semibold text-ink">How to read this report</h2>
      <ul class="mt-2 list-disc space-y-1 pl-5 text-xs text-muted">
        <li v-for="note in report.limitations" :key="note">{{ note }}</li>
      </ul>
    </section>
  </template>
</template>

<style scoped>
@media print {
  .print-table thead {
    display: table-header-group;
  }

  .print-table tr {
    break-inside: avoid;
  }
}
</style>
