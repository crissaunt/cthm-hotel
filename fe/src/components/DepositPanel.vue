<script setup lang="ts">
import { computed, ref } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'
import {
  MODES_NEEDING_REFERENCE,
  PAYMENT_MODES,
  formatMoney,
  requestKey,
  shortDate,
  type CheckOutAction,
  type DepositSummary,
} from '@/lib/reservation-detail'
import Alert from '@/components/Alert.vue'
import CashboxNotice from '@/components/CashboxNotice.vue'

/**
 * A stay's security deposit: what is held apart from the bill, its history, and the actions the user may take on it.
 * Every action is recorded as its own deposit entry; nothing here changes the bill except "Put toward the bill"
 * and "Withhold for damage".
 *
 * With hold set, an action is handed to the parent instead of being saved. Only entries in savedIds can then be undone.
 */
const props = defineProps<{
  propertyId: number
  reservationId: number
  currency: string
  deposit: DepositSummary
  folioBalance: number | null
  canCollect?: boolean
  hold?: (action: CheckOutAction) => Promise<void>
  savedIds?: number[]
}>()
const emit = defineEmits<{ changed: [] }>()

type Action = 'collect' | 'refund' | 'apply' | 'withhold' | 'undo'

const action = ref<Action | null>(null)
const amount = ref('')
const mode = ref(PAYMENT_MODES[0] ?? 'Cash')
const reference = ref('')
const reason = ref('')
const moneyReturned = ref(false)
const undoId = ref<number | null>(null)
const key = ref(requestKey())
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
const buttonClass = 'rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50'

const held = computed(() => props.deposit.held)
const due = computed(() => Math.max(props.folioBalance ?? 0, 0))
const needsReference = computed(() => (action.value === 'collect' || action.value === 'refund') && MODES_NEEDING_REFERENCE.includes(mode.value))

const kindLabel: Record<string, string> = {
  Collect: 'Collected',
  Refund: 'Refunded',
  Apply: 'Put toward the bill',
  Withhold: 'Withheld for damage',
  Reversal: 'Correction',
}

function money(value: number): string {
  return formatMoney(value, props.currency)
}

function open(next: Action, transactionId: number | null = null) {
  action.value = next
  undoId.value = transactionId
  amount.value = next === 'refund' ? String(held.value) : next === 'apply' ? String(Math.min(held.value, due.value)) : ''
  reference.value = ''
  reason.value = ''
  moneyReturned.value = false
  error.value = ''
  errors.value = {}
  key.value = requestKey()
}

function cancel() {
  action.value = null
}

function heldAction(kind: Exclude<Action, 'collect'>): CheckOutAction {
  const sum = money(Number(amount.value))
  const data = { amount: amount.value, reason: reason.value.trim() || null, idempotency_key: key.value }
  if (kind === 'refund') {
    return {
      type: 'deposit_refund',
      data: { ...data, mode: mode.value, reference: reference.value.trim() || null, money_returned: moneyReturned.value },
      label: `Refund ${sum} of the deposit (${mode.value})`,
    }
  }
  if (kind === 'apply') return { type: 'deposit_apply', data, label: `Put ${sum} of the deposit toward the bill` }
  if (kind === 'withhold') return { type: 'deposit_withhold', data, label: `Keep ${sum} of the deposit for damage` }
  const entry = props.deposit.transactions.find((item) => item.id === undoId.value)
  return {
    type: 'deposit_undo',
    data: { transaction: undoId.value, reason: reason.value.trim() },
    label: `Undo a deposit entry of ${money(entry?.amount ?? 0)}`,
  }
}

async function submit() {
  if (!action.value) return
  saving.value = true
  error.value = ''
  errors.value = {}
  const base = `/properties/${props.propertyId}/reservations/${props.reservationId}/security-deposit`
  const headers = { 'Idempotency-Key': key.value }

  try {
    if (props.hold && action.value !== 'collect') {
      await props.hold(heldAction(action.value))
      action.value = null
      return
    }
    if (action.value === 'collect') {
      await api.post(base, { amount: amount.value, mode: mode.value, reference: reference.value.trim() || null }, { headers })
    } else if (action.value === 'refund') {
      await api.post(`${base}/refund`, { amount: amount.value, mode: mode.value, reference: reference.value.trim() || null, reason: reason.value.trim() || null, money_returned: moneyReturned.value }, { headers })
    } else if (action.value === 'apply') {
      await api.post(`${base}/apply`, { amount: amount.value, reason: reason.value.trim() || null }, { headers })
    } else if (action.value === 'withhold') {
      await api.post(`${base}/withhold`, { amount: amount.value, reason: reason.value.trim() }, { headers })
    } else if (action.value === 'undo' && undoId.value !== null) {
      await api.post(`${base}/transactions/${undoId.value}/reverse`, { reason: reason.value.trim() })
    }
    action.value = null
    emit('changed')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <section class="rounded-xl bg-white p-4 ring-1 ring-amber-300">
    <div class="flex items-center justify-between">
      <h3 class="text-sm font-semibold text-ink">Security deposit</h3>
      <span class="text-sm text-muted">Held {{ money(deposit.held) }} · {{ deposit.status }}</span>
    </div>
    <p class="mt-1 text-xs text-muted">Held apart from the bill. It is not a payment until it is put toward the bill.</p>

    <p v-if="deposit.legacy_unreconciled > 0" class="mt-3 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
      {{ money(deposit.legacy_unreconciled) }} was recorded on the bill as a payment before deposits were kept apart. It still counts
      toward the bill until an admin reconciles it.
    </p>

    <ul v-if="deposit.transactions.length" class="mt-3 divide-y divide-brand-line text-sm">
      <li v-for="entry in deposit.transactions" :key="entry.id" class="flex items-center justify-between gap-3 py-2">
        <span class="text-muted" :class="{ 'line-through': entry.reversed }">
          {{ shortDate(entry.date) }} · {{ kindLabel[entry.kind] ?? entry.kind }}<template v-if="entry.mode"> · {{ entry.mode }}</template>
          <template v-if="entry.reason"> · {{ entry.reason }}</template>
        </span>
        <span class="flex items-center gap-3">
          <span class="text-ink" :class="{ 'line-through': entry.reversed }">{{ money(entry.amount) }}</span>
          <button
            v-if="can('folio.adjust') && entry.kind !== 'Reversal' && !entry.reversed && (!savedIds || savedIds.includes(entry.id))"
            type="button"
            class="text-xs text-brand hover:underline"
            @click="open('undo', entry.id)"
          >
            Undo
          </button>
        </span>
      </li>
    </ul>
    <p v-else class="mt-3 text-sm text-muted">No deposit collected yet.</p>

    <div v-if="!action" class="mt-4 flex flex-wrap gap-2">
      <button v-if="canCollect !== false && can('deposits.collect')" type="button" :class="buttonClass" @click="open('collect')">
        {{ deposit.held > 0 ? 'Collect more' : 'Collect deposit' }}
      </button>
      <button data-tour="fd.deposit.refund" v-if="can('deposits.settle')" type="button" :class="buttonClass" :disabled="held <= 0" @click="open('refund')">Refund deposit</button>
      <button v-if="can('deposits.settle')" type="button" :class="buttonClass" :disabled="held <= 0 || due <= 0" @click="open('apply')">
        Put toward the bill
      </button>
      <button v-if="can('deposits.withhold')" type="button" :class="buttonClass" :disabled="held <= 0" @click="open('withhold')">Withhold for damage</button>
    </div>

    <form data-tour="fd.deposit.form" v-else class="mt-4 grid gap-3 rounded-lg bg-brand-soft/40 p-3 sm:grid-cols-2" @submit.prevent="submit">
      <Alert :message="error" class="rounded-lg! sm:col-span-2" />
      <p class="text-sm font-semibold text-ink sm:col-span-2">
        {{
          {
            collect: 'Collect a deposit',
            refund: 'Refund the deposit',
            apply: 'Put the deposit toward the bill',
            withhold: 'Withhold for damage',
            undo: 'Undo this deposit entry',
          }[action]
        }}
      </p>

      <label v-if="action !== 'undo'" class="block text-sm font-medium text-ink">
        Amount
        <input v-model="amount" type="number" min="0.01" step="0.01" required :class="inputClass" />
        <span v-if="errors.amount" class="mt-1 block text-xs text-red-700">{{ errors.amount }}</span>
        <span v-else-if="action === 'apply'" class="mt-1 block text-xs text-muted">Up to {{ money(Math.min(held, due)) }}: what is held or owed, whichever is less.</span>
        <span v-else-if="action === 'withhold'" class="mt-1 block text-xs text-muted">The amount kept, VAT included. It is added to the bill as a damage charge and paid from the deposit.</span>
      </label>

      <label v-if="action === 'collect' || action === 'refund'" class="block text-sm font-medium text-ink">
        Mode
        <select v-model="mode" :class="inputClass">
          <option v-for="m in PAYMENT_MODES" :key="m" :value="m">{{ m }}</option>
        </select>
      </label>

      <label v-if="action === 'collect' || action === 'refund'" class="block text-sm font-medium text-ink">
        Reference{{ needsReference ? '' : ' (optional)' }}
        <input v-model="reference" maxlength="255" :required="needsReference" :class="inputClass" />
        <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
      </label>

      <label v-if="action !== 'collect'" class="block text-sm font-medium text-ink sm:col-span-2">
        Reason{{ action === 'withhold' || action === 'undo' ? '' : ' (optional)' }}
        <input v-model="reason" maxlength="500" :required="action === 'withhold' || action === 'undo'" :class="inputClass" />
        <span v-if="errors.reason" class="mt-1 block text-xs text-red-700">{{ errors.reason }}</span>
      </label>

      <CashboxNotice
        v-if="(action === 'collect' || action === 'refund') && mode === 'Cash'"
        :key="action"
        class="sm:col-span-2"
        :property-id="propertyId"
        :taking-out="action === 'refund'"
      />

      <label data-tour="fd.deposit.returned" v-if="action === 'refund'" class="flex items-start gap-2 text-sm text-ink sm:col-span-2">
        <input v-model="moneyReturned" type="checkbox" class="mt-0.5 h-4 w-4 rounded border-brand-line text-brand focus:ring-brand/30" />
        The money has been handed back to the guest.
      </label>
      <span v-if="errors.money_returned" class="text-xs text-red-700 sm:col-span-2">{{ errors.money_returned }}</span>

      <div class="flex gap-2 sm:col-span-2">
        <button
          data-tour="fd.deposit.save"
          type="submit"
          :disabled="saving || (action === 'refund' && !moneyReturned)"
          class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
        >
          {{ saving ? (hold ? 'Checking…' : 'Saving…') : hold ? 'Add to check-out' : 'Confirm' }}
        </button>
        <button type="button" :class="buttonClass" :disabled="saving" @click="cancel">Cancel</button>
      </div>
    </form>
  </section>
</template>
