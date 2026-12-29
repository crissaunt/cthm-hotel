<script setup lang="ts">
import type { InventoryTotal } from '@/lib/inventory'

/** Share of the hotel's rooms booked for each of the coming nights, one column a night. */
defineProps<{ nights: InventoryTotal[]; businessDate: string }>()

function dayPart(iso: string, options: Intl.DateTimeFormatOptions): string {
  return new Date(`${iso}T00:00:00`).toLocaleDateString('en-GB', options)
}

function percent(night: InventoryTotal): string {
  return night.occupancy_pct === null ? '—' : `${Math.round(night.occupancy_pct)}%`
}

function freeLabel(night: InventoryTotal): string {
  return night.free < 0 ? `${-night.free} over` : `${night.free} free`
}

function details(night: InventoryTotal): string {
  return `${dayPart(night.date, { weekday: 'long', day: 'numeric', month: 'long' })}: ${percent(night)} booked, ${night.sold} of ${night.rooms} rooms, ${night.blocked} blocked, ${freeLabel(night)}`
}
</script>

<template>
  <div class="mt-4 flex gap-2" role="group" aria-label="Rooms booked, by night">
    <div
      v-for="night in nights"
      :key="night.date"
      class="group relative min-w-0 flex-1 rounded-lg text-center"
      role="img"
      tabindex="0"
      :aria-label="details(night)"
    >
      <div class="flex h-54 flex-col items-center justify-end border-b border-brand-line pt-5">
        <span class="mb-1 text-xs font-medium text-ink">{{ percent(night) }}</span>
        <!-- The column takes its share of the height left under the label. -->
        <div
          class="w-6 rounded-t bg-brand transition-colors group-hover:bg-brand-dark"
          :style="{ height: `${Math.min(night.occupancy_pct ?? 0, 100) * 0.85}%` }"
        />
      </div>
      <p class="mt-2 text-xs" :class="night.date === businessDate ? 'font-semibold text-brand' : 'text-ink'">
        {{ night.date === businessDate ? 'Tonight' : dayPart(night.date, { weekday: 'short', day: 'numeric' }) }}
      </p>
      <p class="text-xs" :class="night.free <= 0 ? 'font-medium text-rose-700' : 'text-muted'">{{ freeLabel(night) }}</p>

      <div
        aria-hidden="true"
        class="pointer-events-none absolute top-0 left-1/2 z-10 hidden -translate-x-1/2 rounded-lg bg-white px-3 py-2 text-left text-xs whitespace-nowrap text-muted shadow-lg ring-1 ring-brand-line group-hover:block group-focus-visible:block"
      >
        <p class="font-semibold text-ink">{{ night.sold }} of {{ night.rooms }} rooms</p>
        <p>{{ night.unassigned }} without a room number</p>
        <p>{{ night.blocked }} blocked</p>
      </div>
    </div>
  </div>
</template>
