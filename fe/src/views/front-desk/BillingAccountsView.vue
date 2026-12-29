<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { can } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { formatMoney, MODES_NEEDING_REFERENCE, requestKey, shortDate } from '@/lib/reservation-detail'
import { ACCOUNT_KIND_LABELS, ACCOUNT_PAYMENT_MODES, AGENT_TYPES, type AccountKind, type BillingAccount, type BillingAccountEntry } from '@/lib/billing-accounts'
import CashboxNotice from '@/components/CashboxNotice.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const accounts = ref<BillingAccount[]>([])
const loadError = ref('')
// Until the first answer is in, the list does not claim to be empty.
const loaded = ref(false)
const search = ref('')
const kindFilter = ref<'all' | AccountKind>('all')

const open = ref(false)
const editing = ref<BillingAccount | null>(null)
const entries = ref<BillingAccountEntry[]>([])
const entriesLoading = ref(false)
const entriesError = ref('')
const formError = ref('')
const saving = ref(false)
const panelEl = ref<HTMLElement | null>(null)
const form = ref(blank())

function blank() {
  return {
    kind: 'company' as AccountKind,
    name: '',
    agent_type: AGENT_TYPES[0] ?? 'Travel Agent',
    contact_name: '',
    contact_phone: '',
    contact_email: '',
    can_be_billed: false,
    active: true,
  }
}

const canEdit = computed(() => can('folio.post'))
const currency = computed(() => workingProperty.list.find((property) => property.id === workingProperty.id)?.currency ?? 'PHP')
const money = (amount: number) => formatMoney(amount, currency.value)
const typeLabel = (account: BillingAccount) => (account.kind === 'company' ? 'Company' : (account.agent_type ?? 'Travel Agent'))

const filtered = computed(() => {
  const term = search.value.trim().toLowerCase()
  return accounts.value.filter(
    (account) => (kindFilter.value === 'all' || account.kind === kindFilter.value) && (term === '' || account.name.toLowerCase().includes(term)),
  )
})

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-50'

const startLoad = newestLoad()

async function load() {
  if (workingProperty.id === null) return
  const isNewest = startLoad()
  loadError.value = ''
  try {
    await readPage<{ data: BillingAccount[] }>(`/properties/${workingProperty.id}/billing-accounts`, (body) => {
      if (!isNewest()) return
      accounts.value = body.data
      loaded.value = true
    })
  } catch (e) {
    if (isNewest()) loadError.value = errorMessage(e)
  }
}

function openPanel(account: BillingAccount | null) {
  editing.value = account
  entries.value = []
  payment.value = blankPayment()
  undoing.value = null
  paymentError.value = ''
  paymentNotice.value = ''
  entriesError.value = ''
  formError.value = ''
  form.value = account
    ? {
        kind: account.kind,
        name: account.name,
        agent_type: account.agent_type ?? 'Travel Agent',
        contact_name: account.contact_name ?? '',
        contact_phone: account.contact_phone ?? '',
        contact_email: account.contact_email ?? '',
        can_be_billed: account.can_be_billed,
        active: account.active,
      }
    : blank()
  open.value = true
  void nextTick(() => panelEl.value?.focus())
  if (account) void loadEntries(account)
}

const startEntriesLoad = newestLoad()

async function loadEntries(account: BillingAccount) {
  // A slow reply for an account that is no longer open is dropped.
  const isNewest = startEntriesLoad()
  entriesLoading.value = true
  entriesError.value = ''
  try {
    const res = await api.get<{ data: { entries: BillingAccountEntry[] } }>(
      `/properties/${workingProperty.id}/billing-accounts/${account.kind}/${account.id}`,
    )
    if (isNewest()) entries.value = res.data.data.entries
  } catch (e) {
    if (isNewest()) entriesError.value = errorMessage(e)
  } finally {
    if (isNewest()) entriesLoading.value = false
  }
}

// Money the account pays toward what it owes. Saved on its own, apart from the details in the form.
const blankPayment = () => ({ amount: '' as number | '', mode: ACCOUNT_PAYMENT_MODES[0] ?? 'Cash', reference: '', key: requestKey() })
const payment = ref(blankPayment())
const paymentError = ref('')
const paymentNotice = ref('')
const paying = ref(false)
const paymentNeedsReference = computed(() => MODES_NEEDING_REFERENCE.includes(payment.value.mode))
const canPay = computed(() => {
  const amount = Number(payment.value.amount)
  return !paying.value && amount > 0 && amount <= (editing.value?.owed ?? 0) && (!paymentNeedsReference.value || payment.value.reference.trim() !== '')
})
const canUndo = computed(() => can('folio.adjust'))
const undoing = ref<{ id: number; reason: string } | null>(null)

// The answer to a payment is the account as it is now, so the panel and the list both show the new amount.
async function changeLedger(path: string, body: object, headers: Record<string, string>, done: string) {
  const account = editing.value
  if (!account || paying.value) return
  paying.value = true
  paymentError.value = ''
  paymentNotice.value = ''
  try {
    const res = await api.post<{ data: BillingAccount & { entries: BillingAccountEntry[] } }>(
      `/properties/${workingProperty.id}/billing-accounts/${account.kind}/${account.id}/payments${path}`,
      body,
      { headers },
    )
    if (editing.value?.id === account.id && editing.value.kind === account.kind) {
      const { entries: lines, ...saved } = res.data.data
      editing.value = saved
      entries.value = lines
      payment.value = blankPayment()
      undoing.value = null
      paymentNotice.value = done
    }
    await load()
  } catch (e) {
    paymentError.value = errorMessage(e)
  } finally {
    paying.value = false
  }
}

function recordPayment() {
  if (!canPay.value) return
  const { amount, mode, reference, key } = payment.value
  void changeLedger('', { amount: Number(amount), mode, reference: reference.trim() || null }, { 'Idempotency-Key': key }, `${money(Number(amount))} recorded.`)
}

function undoPayment() {
  if (undoing.value === null || undoing.value.reason.trim() === '') return
  void changeLedger(`/${undoing.value.id}/reverse`, { reason: undoing.value.reason.trim() }, {}, 'Payment undone. The account owes it again.')
}

function entryTitle(entry: BillingAccountEntry): string {
  if (entry.kind === 'Payment') return `Payment${entry.mode ? `, ${entry.mode}` : ''}${entry.undone ? ' (undone)' : ''}`
  if (entry.kind === 'Adjustment') return 'Payment undone'
  return entry.guest ?? 'Guest'
}

async function save() {
  saving.value = true
  formError.value = ''
  const base = `/properties/${workingProperty.id}/billing-accounts`
  const body = {
    ...form.value,
    agent_type: form.value.kind === 'travel_agent' ? form.value.agent_type : null,
    contact_name: form.value.contact_name.trim() || null,
    contact_phone: form.value.contact_phone.trim() || null,
    contact_email: form.value.contact_email.trim() || null,
  }
  try {
    if (editing.value) await api.patch(`${base}/${editing.value.kind}/${editing.value.id}`, body)
    else await api.post(base, body)
    open.value = false
    await load()
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

// Another hotel: what each account owes is per hotel, so the last one's list goes while the new one loads.
watch(
  () => workingProperty.id,
  () => {
    open.value = false
    accounts.value = []
    loaded.value = false
    void load()
  },
  { immediate: true },
)
</script>

<template>
  <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Companies &amp; Agents</h1>
          <PageTutorialButton lesson="fd-billing-accounts" />
        </div>
        <p class="mt-1 text-sm text-muted">Accounts that can pay for a guest's room, and what each one owes this hotel.</p>
      </div>
      <button data-tour="fd.acct.new"
        v-if="canEdit"
        type="button"
        class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openPanel(null)"
      >
        <Icon name="plus" /> New account
      </button>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input data-tour="fd.acct.search"
          v-model="search"
          type="search"
          placeholder="Search by name"
          aria-label="Search accounts"
          class="w-full rounded-lg bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select data-tour="fd.acct.type" v-model="kindFilter" aria-label="Type" class="rounded-lg bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
        <option value="all">Type: all</option>
        <option value="company">Companies</option>
        <option value="travel_agent">Travel agents and OTAs</option>
      </select>
    </div>

    <div v-if="loadError" class="mt-6 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The accounts did not load.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="load">Try again</button>
    </div>

    <div class="relative mt-4 overflow-x-auto">
      <table data-tour="fd.acct.table" class="w-full min-w-2xl text-left text-sm">
        <thead class="text-xs text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="sticky left-0 bg-white px-3 py-3 font-medium">Name</th>
            <th scope="col" class="px-3 py-3 font-medium">Type</th>
            <th scope="col" class="px-3 py-3 font-medium">Contact</th>
            <th scope="col" class="px-3 py-3 font-medium">Billing</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Owes</th>
            <th scope="col" class="px-3 py-3 font-medium"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="account in filtered" :key="`${account.kind}-${account.id}`" class="border-b border-brand-line last:border-0">
            <td class="sticky left-0 max-w-44 bg-white px-3 py-3 font-semibold text-ink sm:max-w-none">{{ account.name }}</td>
            <td class="px-3 py-3 text-ink/80">{{ typeLabel(account) }}</td>
            <td class="px-3 py-3 text-muted">{{ account.contact_name ?? account.contact_phone ?? account.contact_email ?? '—' }}</td>
            <td class="px-3 py-3 text-ink/80">{{ !account.active ? 'Turned off' : account.can_be_billed ? 'Approved' : 'Not approved' }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ money(account.owed) }}</td>
            <td class="px-3 py-3 text-right">
              <button data-tour="fd.acct.open" type="button" :aria-label="`Open ${account.name}`" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="openPanel(account)">
                Open
              </button>
            </td>
          </tr>
          <tr v-if="!filtered.length && !(loadError && !loaded)">
            <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
              {{ !loaded ? 'Loading…' : accounts.length ? 'No accounts match.' : 'No companies or travel agents yet. Add one so a stay can be billed to it.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <template v-if="open">
    <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />
    <aside data-tour="fd.acct.panel"
      ref="panelEl"
      class="fixed inset-y-0 right-0 z-50 flex w-full max-w-2xl flex-col bg-white shadow-xl outline-none"
      role="dialog"
      aria-modal="true"
      aria-labelledby="billing-account-title"
      tabindex="-1"
      @keydown.esc="open = false"
    >
      <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="save">
        <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
          <div>
            <h2 id="billing-account-title" class="text-lg font-semibold text-ink">{{ editing ? editing.name : 'New account' }}</h2>
            <p v-if="editing" class="mt-1 text-sm text-muted">{{ typeLabel(editing) }} · owes {{ money(editing.owed) }}</p>
          </div>
          <button type="button" aria-label="Close" class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink" @click="open = false">
            <Icon name="xmark" />
          </button>
        </header>

        <div class="flex-1 space-y-6 overflow-y-auto p-6">
          <Alert class="rounded-lg!" :message="formError" />

          <fieldset :disabled="!canEdit" class="grid gap-4 sm:grid-cols-2">
            <label v-if="!editing" class="block text-sm font-medium text-ink">
              Account type
              <select data-tour="fd.acct.kind" v-model="form.kind" :class="inputClass">
                <option v-for="(label, key) in ACCOUNT_KIND_LABELS" :key="key" :value="key">{{ label }}</option>
              </select>
            </label>
            <label v-if="form.kind === 'travel_agent'" class="block text-sm font-medium text-ink">
              Agent type
              <select data-tour="fd.acct.agent-type" v-model="form.agent_type" :class="inputClass">
                <option v-for="type in AGENT_TYPES" :key="type">{{ type }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Name <span class="text-rose-600">*</span>
              <input data-tour="fd.acct.name" v-model="form.name" required maxlength="255" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Contact person
              <input data-tour="fd.acct.contact" v-model="form.contact_name" maxlength="255" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Phone
              <input data-tour="fd.acct.phone" v-model="form.contact_phone" maxlength="50" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Email
              <input data-tour="fd.acct.email" v-model="form.contact_email" type="email" maxlength="255" :class="inputClass" />
            </label>
            <label class="flex items-start gap-3 text-sm text-ink sm:col-span-2">
              <input data-tour="fd.acct.billed" v-model="form.can_be_billed" type="checkbox" class="mt-1 accent-brand" />
              <span>Approved for billing<span class="block text-xs text-muted">Staff can choose this account under "Who pays" at check-in.</span></span>
            </label>
            <label class="flex items-start gap-3 text-sm text-ink sm:col-span-2">
              <input data-tour="fd.acct.active" v-model="form.active" type="checkbox" class="mt-1 accent-brand" />
              <span>Turned on<span class="block text-xs text-muted">A turned-off account is kept, but cannot be chosen for new stays.</span></span>
            </label>
          </fieldset>

          <section v-if="editing && canEdit && editing.owed > 0" data-tour="fd.acct.pay" class="rounded-xl bg-canvas p-4 ring-1 ring-brand-line">
            <h3 class="text-sm font-semibold text-ink">Record a payment from this account</h3>
            <div class="mt-3 grid gap-3 sm:grid-cols-3" @keydown.enter.prevent="recordPayment">
              <label class="block text-sm font-medium text-ink">
                Amount
                <input v-model="payment.amount" type="number" min="0.01" step="0.01" :max="editing.owed" placeholder="0.00" :class="inputClass" />
                <button type="button" class="mt-1 text-xs font-normal text-brand underline underline-offset-2 hover:no-underline" @click="payment.amount = editing.owed">Use the full {{ money(editing.owed) }}</button>
              </label>
              <label class="block text-sm font-medium text-ink">
                Paid by
                <select v-model="payment.mode" :class="inputClass">
                  <option v-for="mode in ACCOUNT_PAYMENT_MODES" :key="mode">{{ mode }}</option>
                </select>
              </label>
              <label class="block text-sm font-medium text-ink">
                Reference {{ paymentNeedsReference ? '' : '(optional)' }}<span v-if="paymentNeedsReference" class="text-rose-600">*</span>
                <input v-model="payment.reference" maxlength="255" :class="inputClass" />
              </label>
            </div>
            <CashboxNotice v-if="payment.mode === 'Cash' && workingProperty.id !== null" class="mt-3" :property-id="workingProperty.id" />
            <p v-if="Number(payment.amount) > editing.owed" class="mt-3 text-sm text-amber-800">That is more than the {{ money(editing.owed) }} this account owes.</p>
            <button type="button" :disabled="!canPay" class="mt-3 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50" @click="recordPayment">
              {{ paying ? 'Recording…' : 'Record payment' }}
            </button>
          </section>
          <p v-if="paymentError" role="alert" class="rounded-lg bg-rose-50 p-3 text-sm text-rose-800">{{ paymentError }}</p>
          <p v-if="paymentNotice" role="status" class="rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">{{ paymentNotice }}</p>

          <section data-tour="fd.acct.stays" v-if="editing">
            <h3 class="text-sm font-semibold text-ink">Stays billed and payments</h3>
            <ul v-if="entries.length" class="mt-2 divide-y divide-brand-line text-sm">
              <li v-for="entry in entries" :key="entry.id" class="py-3">
                <div class="flex items-start justify-between gap-4">
                  <span>
                    <span class="block text-ink">{{ entryTitle(entry) }}<span v-if="entry.booking" class="text-muted"> · {{ entry.booking }}</span></span>
                    <span class="block text-xs text-muted">
                      {{ !entry.kind || entry.kind === 'Invoice' ? 'Billed ' : '' }}{{ shortDate(entry.date) }}<template v-if="entry.arrival && entry.departure"> · stayed {{ shortDate(entry.arrival) }} to {{ shortDate(entry.departure) }}</template><template v-if="entry.reference"> · ref {{ entry.reference }}</template>
                    </span>
                    <button
                      v-if="canUndo && entry.kind === 'Payment' && !entry.undone && undoing?.id !== entry.id"
                      type="button"
                      class="mt-1 text-xs text-brand underline underline-offset-2 hover:no-underline"
                      @click="undoing = { id: entry.id, reason: '' }"
                    >
                      Undo this payment
                    </button>
                  </span>
                  <span class="font-semibold" :class="entry.amount < 0 ? 'text-emerald-700' : 'text-ink'">{{ money(entry.amount) }}</span>
                </div>
                <div v-if="undoing && undoing.id === entry.id" class="mt-2 flex flex-wrap items-end gap-2">
                  <label class="min-w-48 flex-1 text-sm font-medium text-ink">
                    Reason
                    <input v-model="undoing.reason" maxlength="500" :class="inputClass" @keydown.enter.prevent="undoPayment" />
                  </label>
                  <button type="button" class="rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="undoing = null">Keep it</button>
                  <button type="button" :disabled="paying || undoing.reason.trim() === ''" class="rounded-lg bg-red-700 px-3 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50" @click="undoPayment">Undo payment</button>
                </div>
              </li>
            </ul>
            <div v-else-if="entriesError" class="mt-2 flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The stays did not load.</span> {{ entriesError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="loadEntries(editing)">Try again</button>
    </div>
            <p v-else class="mt-2 text-sm text-muted">{{ entriesLoading ? 'Loading…' : 'Nothing billed yet. A stay appears here after check-out.' }}</p>
          </section>
        </div>

        <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
          <button data-tour="fd.acct.cancel" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="open = false">
            {{ canEdit ? 'Cancel' : 'Close' }}
          </button>
          <button data-tour="fd.acct.save" v-if="canEdit" type="submit" :disabled="saving" class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50">
            {{ saving ? 'Saving…' : 'Save' }}
          </button>
        </footer>
      </form>
    </aside>
  </template>
</template>
