<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import type { DayReportRow } from '@/lib/day-reports'
import { auditClosedAt, auditStatus, type AuditJournalRow, type PastAudit } from '@/lib/night-audit'
import { clockTime, formatMoney, readableText, shortDate } from '@/lib/reservation-detail'
import DayReportTable from '@/components/DayReportTable.vue'
import Icon from '@/components/Icon.vue'

const props = defineProps<{ propertyId: number; propertyName: string; date: string; currency: string }>()
const emit = defineEmits<{ close: [] }>()

interface AuditPack {
  audit: PastAudit
  notes: string
  journal: { rows: AuditJournalRow[]; totals: { debit: number; credit: number } }
  payments: { kind: string; mode: string; count: number; amount: number }[]
  arrivals: DayReportRow[]
  departures: DayReportRow[]
  in_house: DayReportRow[]
  no_shows: DayReportRow[]
  cancellations: DayReportRow[]
}

const pack = ref<AuditPack | null>(null)
const error = ref('')
const money = (amount: number) => formatMoney(amount, props.currency)
const printPack = () => window.print()

const lists = computed(() =>
  pack.value
    ? [
        { title: 'Arrivals', rows: pack.value.arrivals, empty: 'No arrivals.' },
        { title: 'Departures', rows: pack.value.departures, empty: 'No departures.' },
        { title: 'Guests staying the night', rows: pack.value.in_house, empty: 'No guests stayed the night.' },
        { title: 'No-shows', rows: pack.value.no_shows, empty: 'No no-shows.' },
        { title: 'Cancellations', rows: pack.value.cancellations, empty: 'No cancellations.', showReason: true },
      ]
    : [],
)

async function load() {
  error.value = ''
  try {
    pack.value = (await api.get<{ data: AuditPack }>(`/properties/${props.propertyId}/night-audit/packs/${props.date}`)).data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

// Takes focus when opened so Escape works, and gives it back to the button that opened it.
const dialogEl = ref<HTMLElement | null>(null)
const opener = document.activeElement
onMounted(() => {
  dialogEl.value?.focus()
  void load()
})
onBeforeUnmount(() => {
  if (opener instanceof HTMLElement) opener.focus()
})
</script>

<template>
  <!-- Outside the page, so printing can leave the page out and run over as many sheets as it needs. -->
  <Teleport to="body">
    <div
      ref="dialogEl"
      class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none print:static print:block print:bg-white print:p-0"
      tabindex="-1"
      role="dialog"
      aria-modal="true"
      aria-labelledby="audit-pack-title"
      @keydown.esc.stop="emit('close')"
    >
      <div class="flex max-h-full w-full max-w-5xl flex-col overflow-hidden rounded-xl bg-white shadow-xl print:block print:max-w-none print:overflow-visible print:rounded-none print:shadow-none">
        <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4 print:hidden">
          <div>
            <h2 id="audit-pack-title" class="text-lg font-semibold text-ink">Audit pack</h2>
            <p class="text-sm text-muted">{{ shortDate(date) }}</p>
          </div>
          <button type="button" aria-label="Close" class="flex h-9 w-9 shrink-0 cursor-pointer items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink" @click="emit('close')">
            <Icon name="xmark" />
          </button>
        </header>

        <div class="flex-1 overflow-y-auto p-6 print:overflow-visible print:p-0">
          <div v-if="error" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
            <p><span class="font-semibold">The audit pack did not load.</span> {{ error }}</p>
            <button type="button" class="cursor-pointer rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
          </div>
          <p v-else-if="!pack" class="py-12 text-center text-sm text-muted">Loading the audit pack…</p>

          <div v-if="pack" id="audit-pack" class="space-y-8 text-sm text-ink">
            <section>
              <h3 class="text-xl font-semibold">{{ propertyName }}</h3>
              <p class="mt-1 text-muted">Audit pack for {{ shortDate(pack.audit.business_date) }} · {{ auditStatus(pack.audit) }}</p>
              <dl class="mt-4 grid grid-cols-2 gap-4 sm:grid-cols-3 print:grid-cols-3">
                <div>
                  <dt class="text-xs text-muted">Closed by</dt>
                  <dd>{{ pack.audit.closed_by ?? 'Not recorded' }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Closed at</dt>
                  <dd>{{ auditClosedAt(pack.audit) }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Warnings when closed</dt>
                  <dd>{{ pack.audit.exceptions }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Room nights posted</dt>
                  <dd>{{ pack.audit.room_nights }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Room nights amount</dt>
                  <dd>{{ money(pack.audit.amount_posted) }}</dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">No-shows</dt>
                  <dd>{{ pack.audit.no_shows }}</dd>
                </div>
              </dl>
            </section>

            <section>
              <h3 class="text-lg font-semibold">Notes for the manager</h3>
              <p class="mt-2 whitespace-pre-line break-words" :class="{ 'text-muted': !pack.notes }">{{ pack.notes || 'No notes were written for this day.' }}</p>
            </section>

            <section>
              <h3 class="text-lg font-semibold">Payments and credits by type</h3>
              <table class="mt-2 w-full text-left">
                <thead class="text-xs text-muted">
                  <tr class="border-b border-brand-line">
                    <th scope="col" class="py-2 pr-3 font-medium">Type</th>
                    <th scope="col" class="py-2 pr-3 font-medium">Method</th>
                    <th scope="col" class="py-2 pr-3 text-right font-medium">Entries</th>
                    <th scope="col" class="py-2 text-right font-medium">Amount</th>
                  </tr>
                </thead>
                <tbody>
                  <tr v-for="row in pack.payments" :key="`${row.kind}:${row.mode}`" class="border-b border-brand-line last:border-0">
                    <td class="py-2 pr-3">{{ row.kind }}</td>
                    <td class="py-2 pr-3">{{ row.mode }}</td>
                    <td class="py-2 pr-3 text-right">{{ row.count }}</td>
                    <td class="whitespace-nowrap py-2 text-right">{{ money(row.amount) }}</td>
                  </tr>
                  <tr v-if="!pack.payments.length">
                    <td colspan="4" class="py-4 text-center text-muted">No payments were posted.</td>
                  </tr>
                </tbody>
              </table>
            </section>

            <section>
              <h3 class="text-lg font-semibold">Journal</h3>
              <div class="relative mt-2 overflow-x-auto print:overflow-visible">
                <table class="w-full min-w-160 text-left print:min-w-0 print:text-xs">
                  <thead class="text-xs text-muted">
                    <tr class="border-b border-brand-line">
                      <th scope="col" class="py-2 pr-3 font-medium">Time</th>
                      <th scope="col" class="py-2 pr-3 font-medium">Room</th>
                      <th scope="col" class="py-2 pr-3 font-medium">Guest</th>
                      <th scope="col" class="py-2 pr-3 font-medium">Code</th>
                      <th scope="col" class="py-2 pr-3 font-medium">Description</th>
                      <th scope="col" class="py-2 pr-3 text-right font-medium">Debit</th>
                      <th scope="col" class="py-2 text-right font-medium">Credit</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr v-for="(row, index) in pack.journal.rows" :key="index" class="border-b border-brand-line">
                      <td class="whitespace-nowrap py-2 pr-3 text-muted">{{ clockTime(row.time) }}</td>
                      <td class="py-2 pr-3">{{ row.room }}</td>
                      <td class="py-2 pr-3">{{ row.guest }}</td>
                      <td class="py-2 pr-3">{{ row.code }}</td>
                      <td class="py-2 pr-3 text-muted">{{ readableText(row.description) }}</td>
                      <td class="whitespace-nowrap py-2 pr-3 text-right">{{ row.debit ? money(row.debit) : '' }}</td>
                      <td class="whitespace-nowrap py-2 text-right">{{ row.credit ? money(row.credit) : '' }}</td>
                    </tr>
                    <tr v-if="!pack.journal.rows.length">
                      <td colspan="7" class="py-4 text-center text-muted">Nothing was posted on this date.</td>
                    </tr>
                    <!-- In the body, not the foot: a table foot is printed again on every sheet. -->
                    <tr class="font-semibold">
                      <td colspan="5" class="py-2 pr-3 text-right">Total</td>
                      <td class="whitespace-nowrap py-2 pr-3 text-right">{{ money(pack.journal.totals.debit) }}</td>
                      <td class="whitespace-nowrap py-2 text-right">{{ money(pack.journal.totals.credit) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
            </section>

            <section v-for="list in lists" :key="list.title">
              <h3 class="text-lg font-semibold">{{ list.title }} ({{ list.rows.length }})</h3>
              <DayReportTable :rows="list.rows" :empty="list.empty" :show-reason="list.showReason" />
            </section>

            <p class="text-xs text-muted">Guest lists and statuses are read from the bookings as they are now, so a later change to a booking shows here.</p>
          </div>
        </div>

        <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4 print:hidden">
          <button
            type="button"
            :disabled="!pack"
            class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
            @click="printPack"
          >
            <Icon name="print" /> Print
          </button>
          <button type="button" class="cursor-pointer rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark" @click="emit('close')">Close</button>
        </footer>
      </div>
    </div>
  </Teleport>
</template>

<style>
/* Only while a pack is open: this style stays loaded, and other pages must still print. */
@media print {
  body:has(#audit-pack) > :not(:has(#audit-pack)) {
    display: none;
  }

  #audit-pack tr,
  #audit-pack h3 {
    break-inside: avoid;
  }

  #audit-pack h3 {
    break-after: avoid;
  }
}
</style>
