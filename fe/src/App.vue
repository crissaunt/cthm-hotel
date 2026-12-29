<script setup lang="ts">
import RefreshBar from '@/components/RefreshBar.vue'
</script>

<template>
  <div class="min-h-screen bg-white text-gray-900 antialiased">
    <RefreshBar />
    <RouterView />
  </div>
</template>
