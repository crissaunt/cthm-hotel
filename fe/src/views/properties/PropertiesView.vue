<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import type { Property } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const properties = ref<Property[]>([])
const loading = ref(true)
const error = ref('')

onMounted(async () => {
  try {
    const { data } = await api.get<{ data: Property[] }>('/properties')
    properties.value = data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <PageHeader title="Properties" subtitle="Hotels and rentals registered in the system">
    <template #actions>
      <RouterLink v-if="can('properties.manage')" to="/admin/properties/new" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">
        <Icon name="plus" />
        New property
      </RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
      <thead class="bg-gray-50">
        <tr>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Name</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Code</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Kind</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Location</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Business date</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><span class="sr-only">Actions</span></th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 bg-white">
        <tr v-if="loading">
          <td class="px-4 py-3 text-sm text-gray-700" colspan="6">Loading…</td>
        </tr>
        <tr v-else-if="!properties.length">
          <td class="px-4 py-3 text-sm text-gray-700 text-gray-500" colspan="6">No properties yet.</td>
        </tr>
        <tr v-for="p in properties" :key="p.id">
          <td class="px-4 py-3 text-sm text-gray-700 font-medium text-gray-900">{{ p.property_name }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ p.short_code }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ p.property_kind }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ p.city }}, {{ p.country }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ p.business_date ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700 text-right">
            <RouterLink
              v-if="can('properties.manage')"
              :to="`/admin/properties/${p.id}/edit`"
              class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 text-brand hover:bg-brand-soft"
            >
              <Icon name="pen-to-square" />
              Edit
            </RouterLink>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
