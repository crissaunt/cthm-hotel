<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { clockTime, formatMoney, shortDate, type ReservationDetail } from '@/lib/reservation-detail'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'

const props = defineProps<{ detail: ReservationDetail; currency: string }>()
const emit = defineEmits<{ close: [] }>()

const propertyName = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.property_name ?? '')
const money = (amount: number) => formatMoney(amount, props.currency)
const balance = computed(() => props.detail.folio?.balance ?? 0)
const guestCount = computed(() => {
  const { adults, children } = props.detail.stay
  return `${adults} adult${adults === 1 ? '' : 's'}${children ? `, ${children} child${children === 1 ? '' : 'ren'}` : ''}`
})
// Other guests registered for the stay, then blank lines for the rest of the card (at least three, as on the card page).
const CARD_OCCUPANT_LINES = 3
const savedOccupants = computed(() => props.detail.occupants ?? [])
const expectedOccupants = computed(() => Math.max(props.detail.stay.adults + props.detail.stay.children - 1, 0))
const blankLines = computed(() => Array.from({ length: Math.max(Math.max(CARD_OCCUPANT_LINES, expectedOccupants.value) - savedOccupants.value.length, 0) }, (_, index) => index))

function printCard() {
  window.print()
}

// Take focus when opened, so Esc closes this dialog and not the panel behind it.
const dialogEl = ref<HTMLElement | null>(null)
onMounted(() => dialogEl.value?.focus())
</script>

<template>
  <div
    class="fixed inset-0 z-50 flex items-start justify-center overflow-y-auto bg-ink/40 p-4 outline-none"
    ref="dialogEl"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="registration-card-title"
    @keydown.esc.stop="emit('close')"
  >
    <div data-tour="fd.regcard" class="my-4 w-full max-w-3xl rounded-xl bg-white shadow-xl">
      <header class="print:hidden flex items-center justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="registration-card-title" class="text-lg font-semibold text-ink">Registration card</h2>
          <p class="text-sm text-muted">{{ detail.ref }} · {{ detail.status }}</p>
        </div>
        <div class="flex items-center gap-2">
          <button
            type="button"
            class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark"
            @click="printCard"
          >
            <Icon name="print" /> Print GRC
          </button>
          <button data-tour="fd.regcard.close"
            type="button"
            aria-label="Close"
            class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
            @click="emit('close')"
          >
            <Icon name="xmark" />
          </button>
        </div>
      </header>

      <div class="grc-print p-6 sm:p-8">
        <div class="flex items-start justify-between gap-4 border-b border-brand-line pb-4">
          <div>
            <p class="font-display text-lg font-semibold text-ink">{{ propertyName || 'Hotel' }}</p>
            <p class="text-xs text-muted">Guest registration card</p>
          </div>
          <p class="text-sm text-muted">{{ detail.ref }}</p>
        </div>

        <div class="mt-6 grid gap-6 sm:grid-cols-2">
          <section>
            <h3 class="text-xs font-semibold text-muted">Guest</h3>
            <dl class="mt-3 space-y-2 text-sm">
              <div class="flex justify-between gap-4"><dt class="text-muted">Name</dt><dd class="text-ink">{{ detail.guest.name }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Phone</dt><dd class="text-ink">{{ detail.guest.phone || '-' }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Email</dt><dd class="text-ink">{{ detail.guest.email || '-' }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">ID</dt><dd class="text-ink">{{ detail.id_on_file ? 'On file' : 'Not on file' }}</dd></div>
              <div v-if="detail.guest.vip_level" class="flex justify-between gap-4"><dt class="text-muted">VIP</dt><dd class="text-ink">{{ detail.guest.vip_level }}</dd></div>
            </dl>
          </section>

          <section>
            <h3 class="text-xs font-semibold text-muted">Stay</h3>
            <dl class="mt-3 space-y-2 text-sm">
              <div class="flex justify-between gap-4">
                <dt class="text-muted">Room</dt>
                <dd class="text-right text-ink">{{ detail.room.type }}{{ detail.room.number ? ` · Room ${detail.room.number}` : ' · not assigned' }}</dd>
              </div>
              <div class="flex justify-between gap-4">
                <dt class="text-muted">Check-in</dt>
                <dd class="text-ink">{{ shortDate(detail.stay.arrival) }}{{ detail.stay.planned_check_in ? ` (${clockTime(detail.stay.planned_check_in)})` : '' }}</dd>
              </div>
              <div class="flex justify-between gap-4">
                <dt class="text-muted">Check-out</dt>
                <dd class="text-ink">{{ shortDate(detail.stay.departure) }}{{ detail.stay.planned_check_out ? ` (${clockTime(detail.stay.planned_check_out)})` : '' }}</dd>
              </div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Nights</dt><dd class="text-ink">{{ detail.stay.nights }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Guests</dt><dd class="text-ink">{{ guestCount }}</dd></div>
              <div class="flex justify-between gap-4"><dt class="text-muted">Source</dt><dd class="text-ink">{{ detail.source }}</dd></div>
            </dl>
          </section>
        </div>

        <section class="mt-6">
          <h3 class="text-xs font-semibold text-muted">Money</h3>
          <dl class="mt-3 grid grid-cols-2 gap-4 text-sm sm:grid-cols-4">
            <div>
              <dt class="text-xs text-muted">Charges</dt>
              <dd class="text-ink">{{ money(detail.folio?.total ?? 0) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Paid</dt>
              <dd class="text-ink">{{ money(detail.folio?.paid ?? 0) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">Deposit held</dt>
              <dd class="text-ink">{{ money(detail.security_deposit.held) }}</dd>
            </div>
            <div>
              <dt class="text-xs text-muted">{{ balance < 0 ? 'Credit' : 'Balance' }}</dt>
              <dd class="text-ink">{{ money(Math.abs(balance)) }}</dd>
            </div>
          </dl>
        </section>

        <section v-if="detail.special_requests" class="mt-6">
          <h3 class="text-xs font-semibold text-muted">Special requests</h3>
          <p class="mt-2 text-sm text-ink">{{ detail.special_requests }}</p>
        </section>

        <section class="mt-6">
          <h3 class="text-xs font-semibold text-muted">Occupants</h3>
          <table class="mt-3 w-full text-left text-sm">
            <thead class="text-xs text-muted">
              <tr>
                <th class="py-2 font-medium">Name</th>
                <th class="py-2 font-medium">Age</th>
                <th class="py-2 font-medium">Gender</th>
                <th class="py-2 font-medium">Nationality</th>
                <th class="py-2 font-medium">ID</th>
              </tr>
            </thead>
            <tbody>
              <tr v-for="(occupant, index) in savedOccupants" :key="`saved-${index}`" class="border-t border-brand-line">
                <td class="py-3 text-ink">{{ occupant.full_name }}</td>
                <td class="py-3 tabular-nums text-ink">{{ occupant.age ?? '' }}</td>
                <td class="py-3 text-ink">{{ occupant.gender ?? '' }}</td>
                <td class="py-3 text-ink">{{ occupant.nationality ?? '' }}</td>
                <td class="py-3 text-ink">{{ [occupant.id_type, occupant.id_number].filter(Boolean).join(' ') }}</td>
              </tr>
              <tr v-for="row in blankLines" :key="`blank-${row}`" class="border-t border-brand-line">
                <td class="py-3">&nbsp;</td>
                <td />
                <td />
                <td />
                <td />
              </tr>
            </tbody>
          </table>
          <p v-if="savedOccupants.length < expectedOccupants" class="mt-2 text-xs text-muted">
            {{ savedOccupants.length }} of {{ expectedOccupants }} other guests registered. Add the rest on the check-in screen.
          </p>
        </section>

        <p class="mt-8 text-xs text-muted">
          I certify the details above are correct and agree to the hotel's policies on check-out time, damage to property and applicable taxes.
        </p>
        <div class="mt-8 grid grid-cols-2 gap-8 text-center text-xs text-muted">
          <div class="flex flex-col justify-end">
            <img v-if="detail.card_signature?.image" :src="detail.card_signature.image" alt="The guest's signature" class="mx-auto h-16 max-w-full object-contain" />
            <div class="border-t border-ink/40 pt-2">Guest signature</div>
          </div>
          <div class="flex flex-col justify-end"><div class="border-t border-ink/40 pt-2">Front desk (name and sign)</div></div>
        </div>
      </div>
    </div>
  </div>
</template>

<style>
/* Only while a card is on screen: this style stays loaded, and other pages must still print. */
@media print {
  body:has(.grc-print) * {
    visibility: hidden;
  }
  body .grc-print,
  body .grc-print * {
    visibility: visible;
  }
  .grc-print {
    position: absolute;
    inset: 0;
  }
}
</style>
