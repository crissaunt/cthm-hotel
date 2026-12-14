<script setup lang="ts">
import { RouterLink } from 'vue-router'
</script>

<template>
  <div class="py-16 text-center">
    <h1 class="text-4xl font-semibold text-brand">Page not found</h1>
    <RouterLink to="/" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark mt-6">Back to start</RouterLink>
  </div>
</template>
