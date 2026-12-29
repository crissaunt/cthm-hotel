<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '@/lib/api'
import type { CashboxState } from '@/lib/cashbox'

/** Shown beside a cash amount: put the cash in the cashbox, or a warning that the cashbox is not open yet. */
const props = defineProps<{ propertyId: number; takingOut?: boolean }>()

const isOpen = ref<boolean | null>(null)

onMounted(async () => {
  try {
    const res = await api.get<{ data: CashboxState }>(`/properties/${props.propertyId}/cashbox`)
    isOpen.value = res.data.data.open !== null
  } catch {
    // Only a reminder: the payment itself does not depend on it.
    isOpen.value = null
  }
})
</script>

<template>
  <p v-if="isOpen === false" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
    The cashbox is closed, so this cash will not be listed in it.
    <!-- A new tab, so nothing typed here is lost. -->
    <RouterLink to="/front-desk/cashbox" target="_blank" class="font-semibold underline">Open the cashbox in a new tab</RouterLink>
  </p>
  <p v-else-if="isOpen" class="text-sm text-muted">
    {{ takingOut ? 'Take the cash from the cashbox. It is subtracted from the total.' : 'Put the cash in the cashbox. It is added to the total.' }}
  </p>
</template>
