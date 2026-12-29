<script setup lang="ts">
import { refreshing } from '@/lib/page-data'
</script>

<template>
  <!-- What is on screen is from the last visit and the fresh data is on its way. It waits a moment, so a quick refresh shows nothing. -->
  <div v-if="refreshing.count > 0" class="refresh-bar" aria-hidden="true"><span /></div>
</template>

<style scoped>
.refresh-bar {
  position: fixed;
  inset: 0 0 auto;
  z-index: 60;
  height: 3px;
  overflow: hidden;
  pointer-events: none;
  opacity: 0;
  animation: refresh-bar-in 150ms ease-out 250ms forwards;
}
.refresh-bar span {
  position: absolute;
  inset: 0 auto 0 0;
  width: 35%;
  background: #f5b301;
  animation: refresh-bar-run 1.1s ease-in-out infinite;
}
@keyframes refresh-bar-in {
  to {
    opacity: 1;
  }
}
@keyframes refresh-bar-run {
  from {
    transform: translateX(-100%);
  }
  to {
    transform: translateX(300%);
  }
}
@media (prefers-reduced-motion: reduce) {
  .refresh-bar span {
    width: 100%;
    animation: none;
  }
}
</style>
