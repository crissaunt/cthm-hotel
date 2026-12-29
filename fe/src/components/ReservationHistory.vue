<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { dateTime } from '@/lib/reservation-detail'

/** The booking's recorded changes, newest first: what changed, who did it, and at whose request. */
const props = defineProps<{ propertyId: number; reservationId: number; refreshKey?: unknown }>()

interface Change {
  id: number
  action: string
  at: string
  by: string | null
  requested_by: string | null
  channel: string | null
  reason: string | null
  note: string | null
  /** For an override, the rate restrictions that were allowed. */
  related?: { rules?: string[] } | null
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
}

const changes = ref<Change[]>([])
const error = ref('')

async function load() {
  error.value = ''
  try {
    const res = await api.get<{ data: Change[] }>(`/properties/${props.propertyId}/reservations/${props.reservationId}/history`)
    changes.value = [...res.data.data].reverse()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

const label: Record<string, string> = { cancelled: 'Cancelled', confirmed: 'Booking confirmed', amended: 'Changed', no_show: 'Marked no-show', guaranteed: 'Guarantee recorded', id_waived: 'Checked in without ID', card_signed: 'Registration card signed', room_charge_waived: 'Checked out with no room charge', restriction_overridden: 'Rate restriction overridden' }

// What an amendment changed, in words: only the fields that differ.
const FIELDS: Record<string, string> = { check_in_date: 'arrival', check_out_date: 'departure', adults: 'adults', children: 'children', room_type: 'room type', amount_after_tax: 'total' }
// Dates are stored with a time; names are shown whole.
function shown(field: string, values: Record<string, unknown> | null): string {
  const value = String(values?.[field] ?? '–')
  return field.endsWith('_date') ? value.slice(0, 10) : value
}
function summary(change: Change): string {
  if (change.action !== 'amended' || !change.before || !change.after) return ''
  return Object.entries(FIELDS)
    .filter(([field]) => String(change.before?.[field] ?? '') !== String(change.after?.[field] ?? ''))
    .map(([field, name]) => `${name} ${shown(field, change.before)} → ${shown(field, change.after)}`)
    .join(', ')
}

onMounted(load)
watch(() => [props.reservationId, props.refreshKey], load)
</script>

<template>
  <section v-if="changes.length || error" class="rounded-xl bg-white p-4 ring-1 ring-brand-line">
    <h3 class="text-sm font-semibold text-ink">Change history</h3>
    <p v-if="error" class="mt-2 text-sm text-red-700">{{ error }}</p>
    <ul class="mt-3 divide-y divide-brand-line text-sm">
      <li v-for="change in changes" :key="change.id" class="py-2">
        <p class="text-ink">
          <span class="font-medium">{{ label[change.action] ?? change.action }}</span>
          <span v-if="change.reason" class="text-muted"> · {{ change.reason }}</span>
        </p>
        <p class="text-xs text-muted">
          {{ dateTime(change.at) }}
          <template v-if="change.by"> · by {{ change.by }}</template>
          <template v-if="change.requested_by"> · asked by {{ change.requested_by }}</template>
          <template v-if="change.channel"> via {{ change.channel }}</template>
        </p>
        <p v-if="summary(change)" class="mt-1 text-xs text-ink">{{ summary(change) }}</p>
        <p v-if="change.related?.rules?.length" class="mt-1 text-xs text-ink">{{ change.related.rules.join(' ') }}</p>
        <p v-if="change.note" class="mt-1 text-xs text-ink">{{ change.note }}</p>
      </li>
    </ul>
  </section>
</template>
