<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import RestrictionNotice from '@/components/RestrictionNotice.vue'
import { can } from '@/lib/session'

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
  /** Rate restrictions the stay breaks now. Missing from the tutorial's example answers. */
  restrictions?: string[]
  created_at: string
}

const entries = ref<WaitlistEntry[]>([])
// Until the first answer is in, nothing is said about how many are waiting.
const loaded = ref(false)
const loadError = ref('')
const error = ref('')
const notice = ref('')
const busyId = ref<number | null>(null)

const currency = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.currency ?? 'PHP')
const money = (amount: number): string => formatMoney(amount, currency.value)

function base(): string {
  return `/properties/${workingProperty.id}/waitlist`
}

const startLoad = newestLoad()

async function load(): Promise<void> {
  if (workingProperty.id === null) return
  const isNewest = startLoad()
  loadError.value = ''

  try {
    await readPage<{ data: WaitlistEntry[] }>(base(), (body) => {
      if (!isNewest()) return
      entries.value = body.data
      loaded.value = true
    })
  } catch (e) {
    if (isNewest()) loadError.value = errorMessage(e)
  }
}

const mayOverride = computed(() => can('reservations.override_restrictions'))
// The hotel's date. An entry whose arrival has passed can no longer be booked, as the server checks.
const businessDate = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.business_date ?? '')
const isPast = (entry: WaitlistEntry): boolean => businessDate.value !== '' && entry.check_in_date.slice(0, 10) < businessDate.value
const isRestricted = (entry: WaitlistEntry): boolean => (entry.restrictions ?? []).length > 0

// The entry a manager is about to book on restricted dates. The reason is asked for first.
const overriding = ref<WaitlistEntry | null>(null)
const overrideReason = ref('')
const overrideDialog = ref<HTMLElement | null>(null)

async function startBooking(entry: WaitlistEntry): Promise<void> {
  if (!isRestricted(entry)) return book(entry)
  overrideReason.value = ''
  overriding.value = entry
  await nextTick()
  overrideDialog.value?.focus()
}

async function bookWithReason(): Promise<void> {
  const entry = overriding.value
  if (entry === null || overrideReason.value.trim() === '') return
  overriding.value = null
  await book(entry, overrideReason.value.trim())
}

async function book(entry: WaitlistEntry, reason?: string): Promise<void> {
  busyId.value = entry.id
  error.value = ''
  notice.value = ''

  try {
    await api.post(`${base()}/${entry.id}/book`, { restriction_override_reason: reason })
    notice.value = `${entry.guest_name} is booked for ${shortDate(entry.check_in_date)}.`
    await load()
  } catch (e) {
    // The server re-checks the rooms and the rate restrictions, and says why the stay cannot be booked.
    const refused = fieldErrors(e).rate_restrictions
    if (refused) entry.restrictions = [refused]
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

// Another hotel: nothing of the last one may stay on screen while the new one loads.
watch(
  () => workingProperty.id,
  () => {
    entries.value = []
    loaded.value = false
    overriding.value = null
    error.value = ''
    notice.value = ''
    void load()
  },
  { immediate: true },
)
</script>

<template>
  <section class="space-y-4">
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Waitlist</h1>
          <PageTutorialButton lesson="fd-waitlist" />
        </div>
        <p class="text-sm text-muted">Guests who asked for stays that were full or restricted. Book them when the dates open up, or remove them.</p>
      </div>
      <p data-tour="fd.wait.count" v-if="loaded" class="text-sm text-muted">{{ entries.length }} waiting</p>
    </header>

    <div v-if="loadError" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The waitlist did not load.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>
    <Alert class="rounded-lg!" :message="error" />
    <Alert class="rounded-lg!" v-if="notice" :message="notice" tone="success" />

    <p v-if="!loaded && !loadError" class="text-sm text-muted">Loading the waitlist…</p>

    <div v-else-if="loaded && entries.length === 0" class="rounded-xl bg-white p-6 text-center ring-1 ring-brand-line text-sm text-muted">
      No one is waiting for a room.
    </div>

    <div v-else-if="loaded" class="relative overflow-x-auto rounded-xl ring-1 ring-brand-line">
      <table data-tour="fd.wait.table" class="min-w-full divide-y divide-brand-line text-sm">
        <thead class="bg-brand-soft text-left text-xs text-muted">
          <tr>
            <th class="sticky left-0 bg-brand-soft px-3 py-2 font-medium">Guest</th>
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
            <td class="sticky left-0 max-w-40 bg-white px-3 py-2 font-medium text-ink">{{ entry.guest_name }}</td>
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
              <span v-if="isPast(entry)" class="text-xs text-red-800">Arrival date has passed</span>
              <span
                v-else-if="entry.rooms_free_now > 0"
                class="inline-flex items-center gap-1 rounded-md bg-brand-soft px-2 py-0.5 text-xs font-medium text-ink"
              >
                <Icon name="door-open" /> {{ entry.rooms_free_now }} free
              </span>
              <span v-else class="text-xs text-muted">Still full</span>
              <ul v-if="isRestricted(entry) && !isPast(entry)" class="mt-1 space-y-0.5 text-xs text-red-800">
                <li v-for="message in entry.restrictions" :key="message"><Icon name="lock" /> {{ message }}</li>
              </ul>
            </td>
            <td class="px-3 py-2">
              <div class="flex justify-end gap-2">
                <button data-tour="fd.wait.book"
                  type="button"
                  class="rounded-lg bg-brand px-3 py-1.5 text-xs font-medium whitespace-nowrap text-white transition-colors hover:bg-brand-dark disabled:opacity-50"
                  :disabled="busyId === entry.id || isPast(entry) || (isRestricted(entry) && !mayOverride)"
                  :title="isPast(entry) ? 'Remove this entry, or make a new booking with later dates' : isRestricted(entry) && !mayOverride ? 'Only a manager can book restricted dates' : undefined"
                  @click="startBooking(entry)"
                >
                  <Icon name="circle-check" /> Book
                </button>
                <button data-tour="fd.wait.remove"
                  type="button"
                  class="rounded-lg ring-1 ring-brand-line px-3 py-1.5 text-xs font-medium whitespace-nowrap text-ink hover:bg-gray-100 disabled:opacity-50"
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

    <div
      v-if="overriding"
      ref="overrideDialog"
      tabindex="-1"
      role="dialog"
      aria-modal="true"
      aria-labelledby="waitlist-override-title"
      class="fixed inset-0 z-50 flex items-center justify-center bg-ink/40 p-4 outline-none"
      @keydown.esc.stop="overriding = null"
    >
      <form class="w-full max-w-md space-y-4 rounded-xl bg-white p-6 shadow-xl" @submit.prevent="bookWithReason">
        <h2 id="waitlist-override-title" class="font-semibold text-ink">Book {{ overriding.guest_name }}</h2>
        <RestrictionNotice v-model:reason="overrideReason" :messages="overriding.restrictions ?? []" />
        <div class="flex justify-end gap-2">
          <button type="button" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="overriding = null">Cancel</button>
          <button
            type="submit"
            :disabled="!overrideReason.trim()"
            class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
          >
            Book anyway
          </button>
        </div>
      </form>
    </div>
  </section>
</template>
