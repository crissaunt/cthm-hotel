<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { newestLoad } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { auditClosedAt, auditStatus, type PastAudit } from '@/lib/night-audit'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import AuditPackDialog from '@/components/AuditPackDialog.vue'
import Icon from '@/components/Icon.vue'

// The days already closed at one hotel, read from the record each close leaves. Read only.
const propertyId = ref<number | null>(null)
const from = ref('')
const to = ref('')
// Until staff choose dates, the server gives the last 30 days of the hotel shown.
const datesChosen = ref(false)

const audits = ref<PastAudit[]>([])
const loaded = ref(false)
const error = ref('')

const property = computed(() => workingProperty.list.find((item) => item.id === propertyId.value) ?? null)
const currency = computed(() => property.value?.currency ?? 'PHP')

const emptyText = computed(() => {
  if (error.value) return 'The past audits did not load.'
  if (!loaded.value) return 'Loading past audits…'
  return `No day was closed from ${shortDate(from.value)} to ${shortDate(to.value)}.`
})

/** The closed day whose pack is open. */
const packDate = ref<string | null>(null)

const start = newestLoad()

async function load() {
  if (propertyId.value === null) return
  const isNewest = start()
  audits.value = []
  loaded.value = false
  error.value = ''
  const params = datesChosen.value ? { from: from.value || undefined, to: to.value || undefined } : {}
  try {
    const { data } = (await api.get<{ data: { from: string; to: string; audits: PastAudit[] } }>(`/properties/${propertyId.value}/night-audit/history`, { params })).data
    if (!isNewest()) return
    audits.value = data.audits
    from.value = data.from
    to.value = data.to
    loaded.value = true
  } catch (e) {
    if (isNewest()) error.value = errorMessage(e)
  }
}

function onDates() {
  datesChosen.value = true
  void load()
}

function exportCsv() {
  const header = ['Business date', 'Status', 'Closed by', 'Closed at', 'Trigger', 'Room nights', `Posted (${currency.value})`, 'No-shows', 'Exceptions']
  const rows = audits.value.map((audit) => [
    audit.business_date,
    auditStatus(audit),
    // A name that starts like a formula must stay text when a spreadsheet opens the file.
    (audit.closed_by ?? '').replace(/^(?=[=+\-@\t\r])/, "'"),
    audit.closed_at.slice(0, 16).replace('T', ' '),
    audit.trigger,
    audit.room_nights,
    audit.amount_posted.toFixed(2),
    audit.no_shows,
    audit.exceptions,
  ])
  const csv = [header, ...rows].map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(',')).join('\r\n')
  // The mark at the start lets Excel read accented names.
  const url = URL.createObjectURL(new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8' }))
  const link = document.createElement('a')
  link.href = url
  link.download = `past-audits-${property.value?.short_code ?? propertyId.value}-${from.value}-to-${to.value}.csv`
  link.click()
  URL.revokeObjectURL(url)
}

// Starts on the hotel staff are working in, once the hotels are known.
watch(
  () => workingProperty.list.map((item) => item.id).join(),
  () => {
    if (property.value) return
    propertyId.value = workingProperty.id
    void load()
  },
  { immediate: true },
)
</script>

<template>
  <section class="mt-6 rounded-xl bg-white p-5 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <h2 data-tour="fd.audit.history" class="text-lg font-semibold text-ink">Audit history</h2>
      <div data-tour="fd.audit.filters" class="flex flex-wrap items-center gap-2 text-sm text-muted">
        <select
          v-model="propertyId"
          aria-label="Hotel"
          class="max-w-full cursor-pointer rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line"
          @change="load"
        >
          <option v-for="item in workingProperty.list" :key="item.id" :value="item.id">{{ item.property_name }}</option>
        </select>
        <label class="inline-flex items-center gap-2">
          From
          <input v-model.lazy="from" type="date" :max="to || undefined" class="cursor-pointer rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line" @change="onDates" />
        </label>
        <label class="inline-flex items-center gap-2">
          To
          <input v-model.lazy="to" type="date" :min="from || undefined" class="cursor-pointer rounded-lg bg-white px-3 py-2 text-ink ring-1 ring-brand-line" @change="onDates" />
        </label>
        <button
          type="button"
          :disabled="!audits.length"
          class="inline-flex cursor-pointer items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
          @click="exportCsv"
        >
          <Icon name="download" /> Export CSV
        </button>
      </div>
    </div>

    <div v-if="error" class="mt-4 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The past audits did not load.</span> {{ error }}</p>
      <button type="button" class="cursor-pointer rounded-lg bg-white px-3 py-2 font-medium text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>

    <div class="relative mt-6 overflow-x-auto">
      <table data-tour="fd.audit.table" class="w-full min-w-4xl text-left text-sm">
        <thead class="text-xs text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="sticky left-0 bg-white px-3 py-3 font-medium">Business date</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
            <th scope="col" class="px-3 py-3 font-medium">Closed by</th>
            <th scope="col" class="px-3 py-3 font-medium">Trigger</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Room nights</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Posted</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">No-shows</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Exceptions</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Audit pack</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="audit in audits" :key="audit.business_date" class="border-b border-brand-line last:border-0">
            <td class="sticky left-0 whitespace-nowrap bg-white px-3 py-3 font-medium text-ink">{{ shortDate(audit.business_date) }}</td>
            <td class="px-3 py-3">
              <span
                :class="['whitespace-nowrap rounded-full px-2 py-1 text-xs font-medium ring-1', audit.status === 'Completed with Warnings' ? 'bg-amber-50 text-amber-800 ring-amber-200' : 'bg-emerald-50 text-emerald-700 ring-emerald-200']"
              >
                {{ auditStatus(audit) }}
              </span>
            </td>
            <td class="px-3 py-3 text-ink">
              {{ audit.closed_by ?? 'Not recorded' }}
              <span class="block whitespace-nowrap text-xs text-muted">{{ auditClosedAt(audit) }}</span>
            </td>
            <td class="px-3 py-3 text-ink">{{ audit.trigger }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ audit.room_nights }}</td>
            <td class="whitespace-nowrap px-3 py-3 text-right text-ink">{{ formatMoney(audit.amount_posted, currency) }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ audit.no_shows }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ audit.exceptions }}</td>
            <td class="px-3 py-3 text-right">
              <button
                type="button"
                :aria-label="`Open the audit pack for ${shortDate(audit.business_date)}`"
                class="inline-flex cursor-pointer items-center gap-2 whitespace-nowrap rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100"
                @click="packDate = audit.business_date"
              >
                <Icon name="print" /> Open pack
              </button>
            </td>
          </tr>
          <tr v-if="!audits.length">
            <td colspan="9" class="px-3 py-12 text-center text-sm text-muted">{{ emptyText }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <AuditPackDialog
      v-if="packDate && property"
      :property-id="property.id"
      :property-name="property.property_name"
      :date="packDate"
      :currency="currency"
      @close="packDate = null"
    />
  </section>
</template>
