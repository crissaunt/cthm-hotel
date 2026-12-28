<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useRoute } from 'vue-router'
import { workingProperty } from '@/lib/properties'
import { api, errorMessage } from '@/lib/api'
import type { AuditLog, PageMeta } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const route = useRoute()
// In the hotel portal the log is fixed to the hotel chosen in the header.
const inHotelPortal = computed(() => route.path.startsWith('/hotel'))
const logs = ref<AuditLog[]>([])
const meta = ref<PageMeta>({ current_page: 1, last_page: 1, total: 0 })
const page = ref(1)
const loading = ref(true)
const error = ref('')
const filters = reactive({ event: '', user_id: '', property_id: '', from: '', to: '' })

async function load() {
  loading.value = true
  error.value = ''
  const params: Record<string, string | number> = { page: page.value }
  for (const [key, value] of Object.entries(filters)) {
    if (value !== '') params[key] = value
  }
  if (inHotelPortal.value && workingProperty.id !== null) {
    params.property_id = workingProperty.id
  }
  try {
    const { data } = await api.get('/audit-logs', { params })
    logs.value = data.data
    meta.value = data.meta
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function applyFilters() {
  page.value = 1
  load()
}

function clearFilters() {
  Object.assign(filters, { event: '', user_id: '', property_id: '', from: '', to: '' })
  applyFilters()
}

function goTo(target: number) {
  page.value = target
  load()
}

function formatDate(value: string): string {
  return new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'medium', hour12: true })
}

onMounted(load)
</script>

<template>
  <PageHeader title="Audit log" :subtitle="inHotelPortal ? 'Everything recorded for this hotel. Newest first.' : 'Append-only record of important activity. Newest first.'" />

  <form class="rounded-xs bg-white ring-1 ring-gray-200 p-6 mb-6 grid gap-4 md:grid-cols-5" @submit.prevent="applyFilters">
    <div>
      <label class="mb-1 block text-sm font-medium text-gray-700" for="f-event">Event</label>
      <input id="f-event" v-model="filters.event" placeholder="e.g. user.created" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
    </div>
    <div>
      <label class="mb-1 block text-sm font-medium text-gray-700" for="f-user">User ID</label>
      <input id="f-user" v-model="filters.user_id" type="number" min="1" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
    </div>
    <div v-if="!inHotelPortal">
      <label class="mb-1 block text-sm font-medium text-gray-700" for="f-property">Property ID</label>
      <input id="f-property" v-model="filters.property_id" type="number" min="1" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
    </div>
    <div>
      <label class="mb-1 block text-sm font-medium text-gray-700" for="f-from">From</label>
      <input id="f-from" v-model="filters.from" type="date" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
    </div>
    <div>
      <label class="mb-1 block text-sm font-medium text-gray-700" for="f-to">To</label>
      <input id="f-to" v-model="filters.to" type="date" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
    </div>
    <div class="flex gap-2 md:col-span-5 md:justify-end">
      <button type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" @click="clearFilters">Clear</button>
      <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">Apply filters</button>
    </div>
  </form>

  <Alert :message="error" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
      <thead class="bg-gray-50">
        <tr>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">When</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Event</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">User</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Property</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Subject</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Changes</th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 bg-white">
        <tr v-if="loading">
          <td class="px-4 py-3 text-sm text-gray-700" colspan="6">Loading…</td>
        </tr>
        <tr v-else-if="!logs.length">
          <td class="px-4 py-3 text-sm text-gray-700 text-gray-500" colspan="6">No activity matches these filters.</td>
        </tr>
        <tr v-for="log in logs" :key="log.id" class="align-top">
          <td class="px-4 py-3 text-sm text-gray-700 whitespace-nowrap">{{ formatDate(log.created_at) }}</td>
          <td class="px-4 py-3 text-sm text-gray-700 font-mono text-xs">{{ log.event }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ log.user_id ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ log.property_id ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ log.subject_type ? `${log.subject_type.split('\\').pop()} #${log.subject_id}` : '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">
            <details v-if="log.changes">
              <summary class="cursor-pointer text-brand">View</summary>
              <pre class="mt-2 max-w-md overflow-x-auto rounded bg-gray-50 p-2 text-xs">{{ JSON.stringify(log.changes, null, 2) }}</pre>
            </details>
            <span v-else class="text-gray-400">—</span>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <div class="mt-4 flex items-center justify-between text-sm text-gray-600">
    <span>{{ meta.total }} entries</span>
    <div class="flex items-center gap-2">
      <button class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" :disabled="meta.current_page <= 1" @click="goTo(meta.current_page - 1)">
        <Icon name="chevron-left" /> Previous
      </button>
      <span>Page {{ meta.current_page }} of {{ meta.last_page }}</span>
      <button class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" :disabled="meta.current_page >= meta.last_page" @click="goTo(meta.current_page + 1)">
        Next <Icon name="chevron-right" />
      </button>
    </div>
  </div>
</template>
