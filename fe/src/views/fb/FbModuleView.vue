<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { fbModules, fbUrl, type FbModule } from '@/lib/fb'
import Icon from '@/components/Icon.vue'

// Placeholder for a food and beverage module that is not built yet. The module is looked up by its URL.
const route = useRoute()
const module = computed<FbModule>(
  () =>
    fbModules.find((item) => fbUrl(item.path) === route.path) ?? {
      path: '',
      label: 'Food & Beverage',
      icon: 'utensils',
      description: 'Food and beverage portal.',
    },
)
</script>

<template>
  <section class="max-w-2xl rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <span class="flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand"><Icon :name="module.icon" /></span>
    <h1 class="mt-4 text-xl font-semibold text-ink">{{ module.label }}</h1>
    <p class="mt-1 text-sm text-muted">{{ module.description }}</p>
    <p class="mt-6 rounded-xs bg-gray-50 p-3 text-sm text-muted">This screen is not built yet.</p>
  </section>
</template>
