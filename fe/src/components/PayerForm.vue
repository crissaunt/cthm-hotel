<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import { formatMoney, type CheckOutAction } from '@/lib/reservation-detail'
import type { BillingAccount, StayPayer } from '@/lib/billing-accounts'
import Alert from '@/components/Alert.vue'

/**
 * Chooses who pays for a stay. The parent reloads the reservation on "saved", or after calling save() itself.
 * With hold set, the choice is handed to the parent instead of being saved.
 */
const props = defineProps<{ propertyId: number; reservationId: number; payer: StayPayer; currency: string; hideExpected?: boolean; hold?: (action: CheckOutAction) => Promise<void> }>()
const emit = defineEmits<{ saved: [] }>()

const options: { kind: StayPayer['kind']; label: string; hint: string }[] = [
  { kind: 'guest', label: 'Guest pays', hint: 'The guest settles the whole bill.' },
  { kind: 'company', label: 'Company pays', hint: 'The company pays for the room. The guest pays for extras.' },
  { kind: 'travel_agent', label: 'Travel agent or OTA pays', hint: 'The agent pays for the room. The guest pays for extras.' },
]

const accounts = ref<BillingAccount[]>([])
const loading = ref(true)
const saving = ref(false)
const error = ref('')

const kind = ref<StayPayer['kind']>('guest')
const accountId = ref<number | null>(null)
const reference = ref('')

/** Starts from the saved choice, or from the company or agent on the booking while nobody has chosen. */
function sync() {
  const { payer } = props
  const start = payer.suggested?.can_be_billed ? payer.suggested : payer
  kind.value = start.kind
  accountId.value = start.account_id
  reference.value = payer.reference ?? ''
}
watch(() => props.payer, sync)
sync()

const choices = computed(() => accounts.value.filter((account) => account.kind === kind.value && account.active))
// The saved account stays visible while the list loads, and after it has been turned off.
const currentName = computed(() => {
  if (accountId.value === null || choices.value.some((account) => account.id === accountId.value)) return null
  return props.payer.name ?? props.payer.suggested?.name ?? null
})
const noneApproved = computed(() => !loading.value && kind.value !== 'guest' && !choices.value.some((account) => account.can_be_billed))
const canSave = computed(() => can('folio.post'))
const dirty = computed(
  () =>
    canSave.value &&
    (kind.value !== props.payer.kind ||
      (kind.value !== 'guest' && (accountId.value !== props.payer.account_id || reference.value.trim() !== (props.payer.reference ?? '')))),
)
const ready = computed(() => kind.value === 'guest' || accountId.value !== null)
const money = (amount: number) => formatMoney(amount, props.currency)

// The split on screen follows the selection, before it is saved.
const split = computed(() => {
  const { expected } = props.payer
  const account = kind.value === 'guest' ? 0 : expected.room
  return { account, guest: expected.stay - account - expected.paid }
})

function choose(next: StayPayer['kind']) {
  if (kind.value === next) return
  kind.value = next
  accountId.value = next === props.payer.kind ? props.payer.account_id : null
  error.value = ''
}

/** Saves the choice. Returns false when it could not be saved, so a wizard stays on this step. */
async function save(): Promise<boolean> {
  if (!ready.value) {
    error.value = 'Choose which company or travel agent pays.'
    return false
  }
  saving.value = true
  error.value = ''
  const data = {
    kind: kind.value,
    account_id: kind.value === 'guest' ? null : accountId.value,
    reference: kind.value === 'guest' ? null : reference.value.trim() || null,
  }
  try {
    if (props.hold) {
      const name = choices.value.find((account) => account.id === accountId.value)?.name ?? currentName.value
      await props.hold({ type: 'payer', data, label: kind.value === 'guest' ? 'The guest pays the whole bill' : `${name} pays for the room` })
    } else {
      await api.put(`/properties/${props.propertyId}/reservations/${props.reservationId}/payer`, data)
    }
    return true
  } catch (e) {
    error.value = errorMessage(e)
    return false
  } finally {
    saving.value = false
  }
}

async function saveAndTell() {
  if (await save()) emit('saved')
}

onMounted(async () => {
  try {
    const res = await api.get<{ data: BillingAccount[] }>(`/properties/${props.propertyId}/billing-accounts`)
    accounts.value = res.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
})

defineExpose({ dirty, save })
</script>

<template>
  <div class="space-y-4 text-sm">
    <Alert class="rounded-lg!" :message="error" />
    <p v-if="payer.suggested && !payer.suggested.can_be_billed" class="rounded-lg bg-amber-50 p-3 text-amber-800">
      This booking names {{ payer.suggested.name }}, but that account is not approved for billing.
    </p>

    <fieldset class="space-y-2" :disabled="saving || !canSave">
      <legend class="sr-only">Who pays</legend>
      <div v-for="option in options" :key="option.kind" class="rounded-xl bg-white p-3 ring-1" :class="kind === option.kind ? 'ring-brand' : 'ring-brand-line'">
        <label class="flex cursor-pointer items-start gap-3">
          <input type="radio" name="payer" :value="option.kind" :checked="kind === option.kind" class="mt-1 accent-brand" @change="choose(option.kind)" />
          <span>
            <span class="block text-ink">{{ option.label }}</span>
            <span class="block text-xs text-muted">{{ option.hint }}</span>
          </span>
        </label>

        <div v-if="kind === option.kind && option.kind !== 'guest'" class="mt-3 grid gap-3 pl-7 sm:grid-cols-2">
          <label class="block font-medium text-ink">
            {{ option.kind === 'company' ? 'Company' : 'Travel agent or OTA' }}
            <select v-model="accountId" class="mt-1 w-full rounded-lg bg-white px-3 py-2 font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option :value="null">{{ loading ? 'Loading…' : 'Choose one' }}</option>
              <option v-if="currentName" :value="accountId">{{ currentName }}</option>
              <option v-for="account in choices" :key="account.id" :value="account.id" :disabled="!account.can_be_billed">
                {{ account.name }}{{ account.can_be_billed ? '' : ' (not approved for billing)' }}
              </option>
            </select>
          </label>
          <label class="block font-medium text-ink">
            PO or voucher number (optional)
            <input v-model="reference" maxlength="255" class="mt-1 w-full rounded-lg bg-white px-3 py-2 font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
          <p v-if="noneApproved" class="text-muted sm:col-span-2">
            No account here is approved for billing yet. Add or approve one on
            <RouterLink to="/front-desk/billing-accounts" class="text-brand hover:underline">Companies &amp; Agents</RouterLink>.
          </p>
        </div>
      </div>
    </fieldset>

    <dl v-if="!hideExpected" class="grid grid-cols-2 gap-4 rounded-xl bg-white p-4 ring-1 ring-brand-line sm:grid-cols-4">
      <div>
        <dt class="text-xs text-muted">Expected stay cost</dt>
        <dd class="font-semibold text-ink">{{ money(payer.expected.stay) }}</dd>
      </div>
      <div>
        <dt class="text-xs text-muted">{{ kind === 'travel_agent' ? 'Agent pays' : 'Company pays' }}</dt>
        <dd class="font-semibold text-ink">{{ money(split.account) }}</dd>
      </div>
      <div>
        <dt class="text-xs text-muted">Guest paid so far</dt>
        <dd class="font-semibold text-ink">{{ money(payer.expected.paid) }}</dd>
      </div>
      <div>
        <dt class="text-xs text-muted">{{ split.guest < 0 ? 'Guest credit' : 'Guest left to pay' }}</dt>
        <dd class="font-semibold" :class="split.guest > 0 ? 'text-red-700' : 'text-ink'">{{ money(Math.abs(split.guest)) }}</dd>
      </div>
    </dl>
    <p v-if="!hideExpected" class="text-xs text-muted">
      Room nights are added to the bill at each End of Day, so this uses the booked room price plus extras already on the bill.
    </p>

    <button
      v-if="canSave"
      type="button"
      :disabled="saving || !dirty || !ready"
      class="rounded-lg bg-brand px-4 py-2 font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
      @click="saveAndTell"
    >
      {{ saving ? (hold ? 'Checking…' : 'Saving…') : hold ? 'Add to check-out' : 'Save who pays' }}
    </button>
  </div>
</template>
