<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { formatMoney, requestKey, shortDate, type ReservationDetail } from '@/lib/reservation-detail'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import RestrictionNotice from '@/components/RestrictionNotice.vue'

/**
 * Changes a booking's dates, room type or guests. The desk checks the new price first; the server saves the change only
 * if the booking and the price are still as quoted. Payments stay as they are: a higher total leaves a balance, a lower
 * one leaves a credit to refund on the bill. For a guest in house only the departure and guests can change, and nights
 * already on the bill keep their price.
 */
const props = defineProps<{
  propertyId: number
  detail: ReservationDetail
  currency: string
}>()
const emit = defineEmits<{ close: []; amended: [] }>()

interface RoomTypeOption {
  id: number
  name: string
}

interface Quote {
  revision: number
  status: string
  current: {
    check_in_date: string
    check_out_date: string
    room_type_id: number
    adults: number
    children: number
    total: number
  }
  proposed: {
    check_in_date: string
    check_out_date: string
    room_type_id: number
    adults: number
    children: number
    nights: number
    before_tax: number
    tax: number
    total: number
  }
  difference: number
  nights_kept: number
  nights_at_booked_rate: number
  nights_repriced: number
  available: boolean
  /** Rate restrictions the change breaks. Missing from the tutorial's example answers. */
  restrictions?: string[]
  room_unassigned: boolean
  advance_paid: number
  deposit_required: number | null
  deposit_policy: string | null
  deposit_note: string | null
  deposit_shortfall: number | null
  overpaid: number
  reconfirmation_required: boolean
  quote_token: string
  reasons: string[]
  channels: string[]
}

interface Result {
  revision: number
  total: number
  advance_paid: number
  folio_balance: number | null
  /** Paid beyond what the changed stay costs. */
  owed_to_guest: number
  reconfirmation_required: boolean | null
  room_unassigned: boolean | null
}

const inHouse = computed(() => props.detail.status === 'Checked In')
const roomTypes = ref<RoomTypeOption[]>([])
const change = ref({
  check_in_date: props.detail.stay.arrival.slice(0, 10),
  check_out_date: props.detail.stay.departure.slice(0, 10),
  room_type_id: props.detail.room_type_id ?? 0,
  adults: props.detail.stay.adults,
  children: props.detail.stay.children,
})
const form = ref({
  reason: '',
  note: '',
  requested_by: props.detail.guest.name,
  channel: 'Phone',
})
const quote = ref<Quote | null>(null)
const quotedFor = ref('')
const overrideReason = ref('')
const restrictions = computed(() => quote.value?.restrictions ?? [])
const result = ref<Result | null>(null)
const quoting = ref(false)
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})
const key = ref(requestKey())

const money = (amount: number) => formatMoney(amount, props.currency)

/** Only the fields that differ from the booking are sent, so an in-house stay never sends its arrival or room type. */
const changes = computed(() => {
  const out: Record<string, string | number> = {}
  if (!inHouse.value && change.value.check_in_date !== props.detail.stay.arrival.slice(0, 10)) out.check_in_date = change.value.check_in_date
  if (change.value.check_out_date !== props.detail.stay.departure.slice(0, 10)) out.check_out_date = change.value.check_out_date
  if (!inHouse.value && change.value.room_type_id !== props.detail.room_type_id) out.room_type_id = change.value.room_type_id
  if (change.value.adults !== props.detail.stay.adults) out.adults = change.value.adults
  if (change.value.children !== props.detail.stay.children) out.children = change.value.children
  return out
})
const changesKey = computed(() => JSON.stringify(changes.value))
const quoteCurrent = computed(() => quote.value !== null && quotedFor.value === changesKey.value)
const ready = computed(
  () =>
    quoteCurrent.value &&
    quote.value!.available &&
    (restrictions.value.length === 0 || overrideReason.value.trim() !== '') &&
    form.value.reason !== '' &&
    form.value.requested_by.trim() !== '' &&
    (form.value.reason !== 'Other' || form.value.note.trim() !== ''),
)
const roomTypeName = (id: number) => roomTypes.value.find((type) => type.id === id)?.name ?? props.detail.room.type

async function loadRoomTypes() {
  try {
    const res = await api.get<{ data: RoomTypeOption[] }>(`/properties/${props.propertyId}/room-types`)
    roomTypes.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function check() {
  if (Object.keys(changes.value).length === 0) {
    error.value = 'Change the dates, room type or guests first.'
    return
  }
  quoting.value = true
  error.value = ''
  errors.value = {}
  try {
    const sent = changesKey.value
    const res = await api.post<{ data: Quote }>(`/properties/${props.propertyId}/reservations/${props.detail.id}/amendment-quote`, changes.value)
    quote.value = res.data.data
    quotedFor.value = sent
    overrideReason.value = ''
    key.value = requestKey()
  } catch (e) {
    quote.value = null
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    quoting.value = false
  }
}

async function save() {
  if (!ready.value || quote.value === null) return
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    const res = await api.post<{ data: Result }>(
      `/properties/${props.propertyId}/reservations/${props.detail.id}/amend`,
      {
        ...changes.value,
        revision: quote.value.revision,
        expected_total: quote.value.proposed.total,
        quote_token: quote.value.quote_token,
        reason: form.value.reason,
        note: form.value.note.trim() || null,
        requested_by: form.value.requested_by.trim(),
        channel: form.value.channel,
        restriction_override_reason: restrictions.value.length > 0 ? overrideReason.value.trim() : undefined,
      },
      { headers: { 'Idempotency-Key': key.value } },
    )
    result.value = res.data.data
    emit('amended')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
    // The booking or the price moved on: show the new quote and let the desk confirm again.
    if (errors.value.quote_token || errors.value.revision || errors.value.rate_restrictions) {
      quote.value = null
    }
  } finally {
    saving.value = false
  }
}

const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => {
  dialogEl.value?.focus()
  if (!inHouse.value) loadRoomTypes()
})

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-50 disabled:text-muted'
</script>

<template>
  <div
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="amend-booking-title"
    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 outline-none"
    @keydown.esc.stop="emit('close')"
  >
    <div data-tour="fd.amend" class="my-4 w-full max-w-2xl rounded-xl bg-white shadow-xl">
      <header class="flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="amend-booking-title" class="text-lg font-semibold text-ink">Change booking</h2>
          <p class="text-sm text-muted">{{ detail.ref }} · {{ detail.guest.name }}</p>
        </div>
        <button data-tour="fd.amend.close"
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="emit('close')"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="space-y-4 px-6 py-5">
        <Alert class="rounded-lg!" :message="error" />

        <template v-if="result">
          <p class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">The booking is changed. New total {{ money(result.total) }}.</p>
          <p v-if="result.owed_to_guest > 0" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            {{ money(result.owed_to_guest) }} is now owed back to the guest. Nothing was refunded: record the refund on the bill once the money is
            returned.
          </p>
          <p v-if="result.room_unassigned" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            The room was released. Assign a room for the new stay.
          </p>
          <p v-if="result.reconfirmation_required" class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">
            The guest must be told the new details. Send the booking confirmation again.
          </p>
          <div class="flex justify-end">
            <button type="button" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark" @click="emit('close')">Done</button>
          </div>
        </template>

        <template v-else>
          <p v-if="inHouse" class="rounded-lg bg-gray-50 p-3 text-xs text-muted ring-1 ring-brand-line">
            The guest is in house: change the departure or the guests here. Use Change room to move rooms.
          </p>
          <div class="grid gap-4 sm:grid-cols-2">
            <label class="block text-sm font-medium text-ink">
              Arrival
              <input v-model="change.check_in_date" type="date" :disabled="inHouse" :class="inputClass" />
              <span v-if="errors.check_in_date" class="mt-1 block text-xs text-red-700">{{ errors.check_in_date }}</span>
            </label>
            <label class="block text-sm font-medium text-ink">
              Departure
              <input v-model="change.check_out_date" type="date" :class="inputClass" />
              <span v-if="errors.check_out_date" class="mt-1 block text-xs text-red-700">{{ errors.check_out_date }}</span>
            </label>
            <label class="block text-sm font-medium text-ink">
              Room type
              <select v-model.number="change.room_type_id" :disabled="inHouse" :class="inputClass">
                <option v-if="roomTypes.length === 0" :value="change.room_type_id">
                  {{ detail.room.type }}
                </option>
                <option v-for="type in roomTypes" :key="type.id" :value="type.id">
                  {{ type.name }}
                </option>
              </select>
              <span v-if="errors.room_type_id" class="mt-1 block text-xs text-red-700">{{ errors.room_type_id }}</span>
            </label>
            <div class="grid grid-cols-2 gap-3">
              <label class="block text-sm font-medium text-ink">
                Adults
                <input v-model.number="change.adults" type="number" min="1" max="20" :class="inputClass" />
                <span v-if="errors.adults" class="mt-1 block text-xs text-red-700">{{ errors.adults }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Children
                <input v-model.number="change.children" type="number" min="0" max="20" :class="inputClass" />
                <span v-if="errors.children" class="mt-1 block text-xs text-red-700">{{ errors.children }}</span>
              </label>
            </div>
          </div>
          <div class="flex justify-end">
            <button
              type="button"
              :disabled="quoting"
              class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:opacity-50"
              @click="check"
            >
              {{ quoting ? 'Checking…' : quoteCurrent ? 'Check again' : 'Check price and rooms' }}
            </button>
          </div>

          <template v-if="quote && quoteCurrent">
            <section class="rounded-lg bg-gray-50 p-4 text-sm ring-1 ring-brand-line">
              <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <div>
                  <dt class="text-xs text-muted">Now</dt>
                  <dd class="text-ink">
                    {{ shortDate(quote.current.check_in_date) }} – {{ shortDate(quote.current.check_out_date) }} ·
                    {{ roomTypeName(quote.current.room_type_id) }}
                  </dd>
                  <dd class="font-semibold text-ink">
                    {{ money(quote.current.total) }}
                  </dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">After the change</dt>
                  <dd class="text-ink">
                    {{ shortDate(quote.proposed.check_in_date) }} – {{ shortDate(quote.proposed.check_out_date) }} ·
                    {{ roomTypeName(quote.proposed.room_type_id) }}
                  </dd>
                  <dd class="font-semibold text-ink">
                    {{ money(quote.proposed.total) }}
                  </dd>
                </div>
                <div>
                  <dt class="text-xs text-muted">Difference</dt>
                  <dd :class="['font-semibold', quote.difference > 0 ? 'text-red-700' : 'text-emerald-700']">
                    {{ quote.difference > 0 ? '+' : '' }}{{ money(quote.difference) }}
                  </dd>
                  <dd class="text-xs text-muted">
                    {{ quote.proposed.nights }} night{{ quote.proposed.nights === 1 ? '' : 's' }} · VAT {{ money(quote.proposed.tax) }}
                  </dd>
                </div>
              </dl>
              <p v-if="quote.nights_kept > 0 || quote.nights_at_booked_rate > 0" class="mt-3 text-xs text-muted">
                <template v-if="quote.nights_kept > 0"
                  >{{ quote.nights_kept }} night{{ quote.nights_kept === 1 ? '' : 's' }}
                  already on the bill keep their price.
                </template>
                <template v-if="quote.nights_at_booked_rate > 0"
                  >{{ quote.nights_at_booked_rate }} booked night{{ quote.nights_at_booked_rate === 1 ? '' : 's' }}
                  keep the booked price.
                </template>
                {{ quote.nights_repriced }} priced at today's rate.
              </p>
              <p v-if="!quote.available" class="mt-3 rounded-lg bg-red-50 p-2 text-sm text-red-800">
                No room is free for these dates. Choose other dates or another room type.
              </p>
              <RestrictionNotice v-if="quote.available" v-model:reason="overrideReason" :messages="restrictions" class="mt-3" />
              <p v-if="quote.room_unassigned" class="mt-3 text-xs text-amber-800">
                The assigned room is not kept; assign one again after the change.
              </p>
              <p class="mt-3 text-xs text-muted">
                Paid so far {{ money(quote.advance_paid) }}.
                <template v-if="quote.deposit_required !== null">
                  {{ quote.deposit_policy }} asks for {{ money(quote.deposit_required)
                  }}<template v-if="quote.deposit_shortfall">, {{ money(quote.deposit_shortfall) }} still to collect</template>.
                </template>
                <template v-else-if="quote.deposit_note">{{ quote.deposit_note }}</template>
              </p>
              <p v-if="quote.overpaid > 0" class="mt-2 text-xs text-amber-800">
                The guest will have paid {{ money(quote.overpaid) }} more than the new total. Nothing is refunded automatically.
              </p>
              <p v-if="quote.reconfirmation_required" class="mt-2 text-xs text-amber-800">
                The guest must be sent the booking confirmation again after this change.
              </p>
            </section>

            <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="save">
              <label class="block text-sm font-medium text-ink">
                Reason
                <select v-model="form.reason" :class="inputClass">
                  <option value="" disabled>Choose a reason</option>
                  <option v-for="reason in quote.reasons" :key="reason">
                    {{ reason }}
                  </option>
                </select>
                <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
              </label>
              <label class="block text-sm font-medium text-ink">
                Received by
                <select v-model="form.channel" :class="inputClass">
                  <option v-for="channel in quote.channels" :key="channel">
                    {{ channel }}
                  </option>
                </select>
              </label>
              <label class="block text-sm font-medium text-ink sm:col-span-2">
                Requested by
                <input v-model="form.requested_by" maxlength="255" placeholder="Who asked for the change" :class="inputClass" />
                <span v-if="errors.requested_by" class="mt-1 block text-xs text-red-700">{{ errors.requested_by }}</span>
              </label>
              <label class="block text-sm font-medium text-ink sm:col-span-2">
                Note{{ form.reason === 'Other' ? '' : ' (optional)' }}
                <textarea v-model="form.note" rows="2" maxlength="2000" :class="inputClass" />
                <span v-if="errors.note" class="mt-1 block text-xs text-red-700">{{ errors.note }}</span>
              </label>
              <div class="flex justify-end gap-2 sm:col-span-2">
                <button type="button" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line" @click="emit('close')">
                  Keep as is
                </button>
                <button
                  type="submit"
                  :disabled="saving || !ready"
                  class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
                >
                  {{ saving ? 'Saving…' : `Change booking · ${money(quote.proposed.total)}` }}
                </button>
              </div>
            </form>
          </template>
        </template>
      </div>
    </div>
  </div>
</template>
