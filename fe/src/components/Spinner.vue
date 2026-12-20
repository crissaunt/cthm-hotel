<script setup lang="ts">
// Loading indicator: a big ring turning one way and a small ring turning the other.
// size "sm" fits inside a line of text or a tab; "lg" fills a section. Screen readers skip it,
// so the section it sits in announces the loading.
withDefaults(defineProps<{ size?: 'sm' | 'lg' }>(), { size: 'lg' })
</script>

<template>
  <span aria-hidden="true" class="relative inline-block align-middle" :class="size === 'sm' ? 'h-4 w-4' : 'h-10 w-10'">
    <span class="spinner-big absolute inset-0 rounded-full border-2 border-brand-line border-t-brand" />
    <span class="spinner-small absolute inset-[28%] rounded-full border-2 border-brand-line border-b-brand" />
  </span>
</template>

<style scoped>
.spinner-big,
.spinner-small {
  animation-timing-function: linear;
  animation-iteration-count: infinite;
}

.spinner-big {
  animation-name: spin-forward;
  animation-duration: 900ms;
}

.spinner-small {
  animation-name: spin-back;
  animation-duration: 600ms;
}

@keyframes spin-forward {
  to {
    transform: rotate(360deg);
  }
}

@keyframes spin-back {
  to {
    transform: rotate(-360deg);
  }
}

@media (prefers-reduced-motion: reduce) {
  .spinner-big,
  .spinner-small {
    animation: none;
  }
}
</style>
