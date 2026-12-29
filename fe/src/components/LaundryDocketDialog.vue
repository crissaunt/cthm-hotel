<script setup lang="ts">
import { computed } from 'vue'
import { piecesOf, type LaundryOrder } from '@/lib/laundry'
import Icon from '@/components/Icon.vue'

const props = defineProps<{ order: LaundryOrder }>()
const emit = defineEmits<{ close: [] }>()

const place = computed(() =>
  props.order.order_type === 'Guest' ? `Room ${props.order.room_number ?? '?'}` : props.order.house_label ?? 'House',
)
const pieces = computed(() => piecesOf(props.order))
const money = (amount: number) => `₱${amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`

function print() {
  window.print()
}
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40 print:hidden" aria-hidden="true" @click="emit('close')" />

  <div
    class="fixed inset-0 z-50 flex items-center justify-center p-4 print:static print:block print:p-0"
    role="dialog"
    aria-modal="true"
    aria-labelledby="docket-title"
    @keydown.esc="emit('close')"
  >
    <article class="laundry-docket w-full max-w-md space-y-4 rounded-sm bg-white p-6 text-sm text-ink shadow-xl print:max-w-none print:rounded-none print:shadow-none">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line pb-3">
        <div>
          <h2 id="docket-title" class="text-lg font-semibold">Laundry docket</h2>
          <p class="text-muted">{{ order.code }} · logged {{ order.created_at }}</p>
        </div>
        <p class="text-right font-semibold">{{ place }}<br /><span v-if="order.guest_name" class="font-normal">{{ order.guest_name }}</span></p>
      </header>

      <p v-if="order.ready_by" class="text-muted">Ready by <span class="font-medium text-ink">{{ order.ready_by }}</span></p>
      <p class="text-muted">{{ pieces.sent }} piece{{ pieces.sent === 1 ? '' : 's' }}{{ order.express ? ' · express' : '' }}</p>

      <table class="w-full text-left">
        <thead class="text-xs uppercase text-muted">
          <tr>
            <th class="py-1 font-medium">Item</th>
            <th class="py-1 font-medium">Service</th>
            <th class="py-1 text-right font-medium">Qty</th>
            <th class="py-1 text-right font-medium">Amount</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-for="item in order.items" :key="item.id">
            <td class="py-2">{{ item.item_name }}</td>
            <td class="py-2">{{ item.service_type }}</td>
            <td class="py-2 text-right">{{ item.qty }}</td>
            <td class="py-2 text-right">{{ money(item.amount) }}</td>
          </tr>
        </tbody>
      </table>

      <p class="flex justify-between border-t border-brand-line pt-3 text-base font-semibold">
        <span>Total</span>
        <span>{{ order.complimentary ? 'Complimentary' : money(order.total) }}</span>
      </p>
      <p v-if="order.notes" class="text-muted">Notes: {{ order.notes }}</p>

      <footer class="flex justify-end gap-2 pt-2 print:hidden">
        <button type="button" class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" @click="emit('close')">Close</button>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white" @click="print">
          <Icon name="print" /> Print
        </button>
      </footer>
    </article>
  </div>
</template>

<style>
/* Only while a docket is open: this style stays loaded, and other pages must still print. */
@media print {
  body:has(.laundry-docket) * {
    visibility: hidden !important;
  }
  body .laundry-docket,
  body .laundry-docket * {
    visibility: visible !important;
  }
  .laundry-docket {
    position: absolute;
    left: 0;
    top: 0;
    width: 100%;
  }
}
</style>
