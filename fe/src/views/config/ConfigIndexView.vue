<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api, errorMessage } from '@/lib/api'
import type { ConfigSchema } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const groupIcons: Record<string, IconName> = {
  Rooms: 'bed',
  Rates: 'tags',
  Distribution: 'share-nodes',
  Finance: 'money-bill-wave',
  Guests: 'crown',
}

const route = useRoute()
const portal = computed(() => (route.path.startsWith('/hotel') ? '/hotel' : '/admin'))
const resources = ref<ConfigSchema[]>([])
const error = ref('')
const loading = ref(true)

const groups = computed(() => {
  const map = new Map<string, ConfigSchema[]>()
  for (const resource of resources.value) {
    const list = map.get(resource.group) ?? []
    list.push(resource)
    map.set(resource.group, list)
  }
  return [...map.entries()]
})

onMounted(async () => {
  try {
    resources.value = (await api.get<{ data: ConfigSchema[] }>('/config/resources')).data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <PageHeader title="Hotel configuration" subtitle="Rooms, rates, distribution, finance and guest settings for each property" />

  <Alert :message="error" />
  <p v-if="loading" class="text-sm text-gray-500">Loading…</p>

  <div class="space-y-8">
    <section v-for="[group, items] in groups" :key="group">
      <h2 class="mb-3 flex items-center gap-2 text-xs font-semibold uppercase tracking-wider text-gray-500">
        <Icon :name="groupIcons[group] ?? 'gear'" class="text-brand" />
        {{ group }}
      </h2>
      <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        <RouterLink
          v-for="item in items"
          :key="item.key"
          :to="`${portal}/config/${item.key}`"
          class="group rounded-sm bg-white p-6 ring-1 ring-gray-200 transition hover:-translate-y-0.5 hover:ring-brand"
        >
          <p class="flex items-center justify-between font-semibold text-gray-900 group-hover:text-brand">
            {{ item.label }}
            <Icon name="chevron-right" class="text-xs text-gray-300 transition group-hover:text-brand" />
          </p>
          <p class="mt-1 text-sm text-gray-500">{{ item.description }}</p>
        </RouterLink>
      </div>
    </section>
  </div>
</template>
