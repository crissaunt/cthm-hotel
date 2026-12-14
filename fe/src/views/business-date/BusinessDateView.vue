<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import type { Property } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const properties = ref<Property[]>([])
const selectedId = ref<number | null>(null)
const businessDate = ref<string | null>(null)
const busy = ref(false)
const error = ref('')
const notice = ref('')

onMounted(async () => {
  try {
    const { data } = await api.get<{ data: Property[] }>('/properties')
    properties.value = data.data
    selectedId.value = properties.value[0]?.id ?? null
  } catch (e) {
    error.value = errorMessage(e)
  }
})

watch(selectedId, () => loadDate())

async function loadDate() {
  notice.value = ''
  error.value = ''
  businessDate.value = null
  if (selectedId.value === null) return
  try {
    const { data } = await api.get(`/properties/${selectedId.value}/business-date`)
    businessDate.value = data.data.business_date
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function advance() {
  if (selectedId.value === null) return
  if (!confirm('Run the night audit and advance the business date by one day? Room nights are posted for guests in house, and it is refused while a guest due out is still checked in.')) return
  busy.value = true
  error.value = ''
  try {
    // Send the date on screen so a day that has already moved on is refused instead of closed by mistake.
    const { data } = await api.post(`/properties/${selectedId.value}/business-date/advance`, { business_date: businessDate.value })
    businessDate.value = data.data.business_date
    notice.value = `Night audit done: ${data.data.audit.room_nights} room night(s) posted. Business date advanced.`
  } catch (e) {
    const message = errorMessage(e)
    await loadDate()
    error.value = message
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <PageHeader title="Business date" subtitle="The hotel's operational date. Advancing it runs the night audit and closes the day." />

  <Alert :message="error" />
  <Alert v-if="notice" :message="notice" tone="success" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 p-6 max-w-xl space-y-6">
    <div>
      <label class="mb-1 block text-sm font-medium text-gray-700" for="property">Property</label>
      <select id="property" v-model="selectedId" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30">
        <option v-for="p in properties" :key="p.id" :value="p.id">{{ p.property_name }}</option>
      </select>
    </div>

    <div class="flex items-center gap-4 rounded-xs bg-brand-soft p-6">
      <span class="flex h-12 w-12 items-center justify-center rounded-full bg-brand text-white">
        <Icon name="calendar-day" />
      </span>
      <div>
        <p class="text-sm text-gray-600">Current business date</p>
        <p class="text-2xl font-semibold text-brand">{{ businessDate ?? '—' }}</p>
      </div>
    </div>

    <div v-if="can('business_date.advance')">
      <button type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" :disabled="busy || !businessDate" @click="advance">
        <Icon name="chevron-right" />
        {{ busy ? 'Running night audit…' : 'Run night audit and advance' }}
      </button>
    </div>
  </div>
</template>
