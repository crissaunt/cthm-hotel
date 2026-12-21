<script setup lang="ts">
import { computed } from 'vue'
import { MODES_NEEDING_REFERENCE, PAYMENT_MODES, type MoneyDraft } from '@/lib/reservation-detail'
import CashboxNotice from '@/components/CashboxNotice.vue'

/** An amount a guest is paying, how it is paid, and a reference when that needs one. The step that holds it does the saving. */
defineProps<{ propertyId: number; amountLabel: string }>()
const draft = defineModel<MoneyDraft>({ required: true })

const needsReference = computed(() => MODES_NEEDING_REFERENCE.includes(draft.value.mode))
const hasAmount = computed(() => Number(draft.value.amount) > 0)

const inputClass = 'w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line'
</script>

<template>
  <div class="space-y-3">
    <div class="grid gap-3 sm:grid-cols-3">
      <label class="block text-sm">
        <span class="text-muted">{{ amountLabel }}</span>
        <input v-model.number="draft.amount" type="number" min="0" step="0.01" placeholder="0.00" :class="inputClass" />
      </label>
      <label class="block text-sm">
        <span class="text-muted">Paid by</span>
        <select v-model="draft.mode" :class="inputClass">
          <option v-for="option in PAYMENT_MODES" :key="option" :value="option">{{ option }}</option>
        </select>
      </label>
      <label class="block text-sm">
        <span class="text-muted">Reference<span v-if="needsReference" class="text-red-700"> (required for {{ draft.mode }})</span></span>
        <input v-model="draft.reference" type="text" maxlength="255" :class="inputClass" />
      </label>
    </div>
    <CashboxNotice v-if="hasAmount && draft.mode === 'Cash'" :property-id="propertyId" />
  </div>
</template>
