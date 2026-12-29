<script setup lang="ts">
import { computed, useId } from 'vue'
import { can } from '@/lib/session'
import Icon from '@/components/Icon.vue'

/**
 * The rate restrictions a stay breaks, in words. A user who may override gives the reason here; anyone else is told what
 * to do. The server checks the same rules and the same permission when the booking is saved.
 */
defineProps<{ messages: string[]; fieldId?: string }>()
const reason = defineModel<string>('reason', { default: '' })

const ownId = useId()
const mayOverride = computed(() => can('reservations.override_restrictions'))
</script>

<template>
  <div v-if="messages.length" role="alert" class="rounded-xl bg-red-50 p-4 text-sm text-red-900 ring-1 ring-red-200">
    <p class="flex items-center gap-2 font-semibold"><Icon name="triangle-exclamation" /> These dates are restricted</p>
    <ul class="mt-2 list-disc space-y-1 pl-6">
      <li v-for="message in messages" :key="message">{{ message }}</li>
    </ul>
    <template v-if="mayOverride">
      <label :for="fieldId ?? ownId" class="mt-3 block font-medium">Reason for the exception</label>
      <input
        :id="fieldId ?? ownId"
        v-model="reason"
        maxlength="255"
        class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      />
      <p class="mt-1 text-xs">Kept with the booking and in the audit log.</p>
    </template>
    <p v-else class="mt-3">Ask a manager to approve an exception, or choose other dates.</p>
  </div>
</template>
