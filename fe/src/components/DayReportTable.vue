<script setup lang="ts">
import type { DayReportRow } from '@/lib/day-reports'
import { shortDate } from '@/lib/reservation-detail'
import StatusBadge from '@/components/StatusBadge.vue'

defineProps<{ rows: DayReportRow[]; empty: string; showReason?: boolean }>()
</script>

<template>
  <div class="relative overflow-x-auto print:overflow-visible">
    <table class="w-full min-w-3xl print:min-w-0 text-left text-sm">
      <thead class="text-xs text-muted">
        <tr class="border-b border-brand-line">
          <th scope="col" class="px-3 py-3 font-medium">Booking</th>
          <th scope="col" class="sticky left-0 bg-white print:static print:bg-transparent px-3 py-3 font-medium">Guest</th>
          <th scope="col" class="px-3 py-3 font-medium">Room</th>
          <th scope="col" class="px-3 py-3 font-medium">Stay</th>
          <th scope="col" class="px-3 py-3 font-medium">Status</th>
          <th v-if="showReason" scope="col" class="px-3 py-3 font-medium">Reason</th>
        </tr>
      </thead>
      <tbody>
        <tr v-for="row in rows" :key="row.id" class="border-b border-brand-line last:border-0">
          <td class="px-3 py-3 font-semibold text-ink">{{ row.ref }}</td>
          <td class="sticky left-0 bg-white print:static print:bg-transparent px-3 py-3 text-ink">{{ row.guest }}</td>
          <td class="px-3 py-3 text-ink/80">{{ row.room ? `Room ${row.room}` : `Unassigned · ${row.room_type}` }}</td>
          <td class="px-3 py-3 text-ink/80">
            {{ shortDate(row.arrival) }} to {{ shortDate(row.departure) }}
            <span class="text-muted">· {{ row.nights }} {{ row.nights === 1 ? 'night' : 'nights' }}</span>
          </td>
          <td class="px-3 py-3"><StatusBadge :status="row.status" /></td>
          <td v-if="showReason" class="px-3 py-3 text-muted">{{ row.cancellation_reason ?? '—' }}</td>
        </tr>
        <tr v-if="!rows.length">
          <td :colspan="showReason ? 6 : 5" class="px-3 py-10 text-center text-sm text-muted">{{ empty }}</td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
