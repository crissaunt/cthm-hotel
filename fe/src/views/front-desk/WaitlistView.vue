<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface WaitlistEntry {
  id: number
  code: string
  guest_name: string
  phone: string | null
  email: string | null
  room_type: string
  check_in_date: string
  check_out_date: string
  nights: number
  adults: number
  children: number
  estimated_total: number
  rooms_free_now: number
  created_at: string
}

const entries = ref<WaitlistEntry[]>([])
const loading = ref(false)
const error = ref('')
const notice = ref('')
const busyId = ref<number | null>(null)

const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')
const money = (amount: number): string => formatMoney(amount, currency.value)

function base(): string {
  return `/properties/${workingProperty.id}/waitlist`
}

async function load(): Promise<void> {
  loading.value = true
  error.value = ''

  try {
    await readPage<{ data: WaitlistEntry[] }>(base(), (body) => {
      entries.value = body.data
      loading.value = false
    })
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

async function book(entry: WaitlistEntry): Promise<void> {
  busyId.value = entry.id
  error.value = ''
  notice.value = ''

  try {
    await api.post(`${base()}/${entry.id}/book`)
    notice.value = `${entry.guest_name} is booked for ${shortDate(entry.check_in_date)}.`
    await load()
  } catch (e) {
    // The server re-checks the rooms and says why when the stay is still full.
    error.value = errorMessage(e)
  } finally {
    busyId.value = null
  }
}

async function cancel(entry: WaitlistEntry): Promise<void> {
  if (!window.confirm(`Remove ${entry.guest_name} from the waitlist?`)) return

  busyId.value = entry.id
  error.value = ''
  notice.value = ''

  try {
    await api.post(`${base()}/${entry.id}/cancel`)
    notice.value = `${entry.guest_name} is removed from the waitlist.`
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busyId.value = null
  }
}

function contactOf(entry: WaitlistEntry): string {
  return [entry.phone, entry.email].filter((value): value is string => Boolean(value)).join(' · ') || '—'
}

onMounted(load)
</script>

<template>
  <section class="space-y-4">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h1 class="text-xl font-semibold text-ink">Waitlist</h1>
        <p class="text-sm text-muted">Guests who asked for stays that were full. Book them when a room opens, or remove them.</p>
      </div>
      <p v-if="!loading" class="text-sm text-muted">{{ entries.length }} waiting</p>
    </header>

    <Alert :message="error" />
    <Alert v-if="notice" :message="notice" tone="success" />

    <p v-if="loading" class="text-sm text-muted">Loading the waitlist…</p>

    <div v-else-if="entries.length === 0" class="rounded-sm ring-1 ring-brand-line p-6 text-center text-sm text-muted">
      No one is waiting for a room.
    </div>

    <div v-else class="overflow-x-auto rounded-sm ring-1 ring-brand-line">
      <table class="min-w-full divide-y divide-brand-line text-sm">
        <thead class="bg-brand-soft text-left text-xs uppercase tracking-wide text-muted">
          <tr>
            <th class="px-3 py-2 font-medium">Guest</th>
            <th class="px-3 py-2 font-medium">Contact</th>
            <th class="px-3 py-2 font-medium">Room type</th>
            <th class="px-3 py-2 font-medium">Stay</th>
            <th class="px-3 py-2 font-medium">Party</th>
            <th class="px-3 py-2 text-right font-medium">Estimate</th>
            <th class="px-3 py-2 font-medium">Rooms free now</th>
            <th class="px-3 py-2 font-medium"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line bg-white">
          <tr v-for="entry in entries" :key="entry.id">
            <td class="px-3 py-2 font-medium text-ink">{{ entry.guest_name }}</td>
            <td class="px-3 py-2 text-muted">{{ contactOf(entry) }}</td>
            <td class="px-3 py-2 text-ink">{{ entry.room_type }}</td>
            <td class="px-3 py-2 text-ink">
              {{ shortDate(entry.check_in_date) }} – {{ shortDate(entry.check_out_date) }}
              <span class="text-muted">({{ entry.nights }} {{ entry.nights === 1 ? 'night' : 'nights' }})</span>
            </td>
            <td class="px-3 py-2 text-ink">
              {{ entry.adults }} {{ entry.adults === 1 ? 'adult' : 'adults' }}<template v-if="entry.children > 0">, {{ entry.children }} {{ entry.children === 1 ? 'child' : 'children' }}</template>
            </td>
            <td class="px-3 py-2 text-right text-ink">{{ money(entry.estimated_total) }}</td>
            <td class="px-3 py-2">
              <span
                v-if="entry.rooms_free_now > 0"
                class="inline-flex items-center gap-1 rounded-xs bg-brand-soft px-2 py-0.5 text-xs font-medium text-ink"
              >
                <Icon name="door-open" /> {{ entry.rooms_free_now }} free
              </span>
              <span v-else class="text-xs text-muted">Still full</span>
            </td>
            <td class="px-3 py-2">
              <div class="flex justify-end gap-2">
                <button
                  type="button"
                  class="rounded-xs bg-brand px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                  :disabled="busyId === entry.id"
                  @click="book(entry)"
                >
                  <Icon name="circle-check" /> Book
                </button>
                <button
                  type="button"
                  class="rounded-xs ring-1 ring-brand-line px-3 py-1.5 text-xs font-medium text-ink disabled:opacity-50"
                  :disabled="busyId === entry.id"
                  @click="cancel(entry)"
                >
                  <Icon name="xmark" /> Remove
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>
</template>
