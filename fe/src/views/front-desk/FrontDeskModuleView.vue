<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import Icon from '@/components/Icon.vue'

const route = useRoute()
const label = computed(() => String(route.meta.label ?? 'Front desk'))
</script>

<template>
  <section class="rounded-sm border border-dashed border-brand-line p-10 text-center">
    <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand">
      <Icon name="clipboard-list" />
    </span>
    <h1 class="mt-4 text-2xl font-semibold text-ink">{{ label }}</h1>
    <p class="mx-auto mt-2 max-w-md text-sm text-muted">
      This screen is not built yet. It is here so the front desk navigation is complete.
    </p>
  </section>
</template>
