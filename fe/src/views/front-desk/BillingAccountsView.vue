<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { can } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import { formatMoney, shortDate } from '@/lib/reservation-detail'
import { ACCOUNT_KIND_LABELS, AGENT_TYPES, type AccountKind, type BillingAccount, type BillingAccountEntry } from '@/lib/billing-accounts'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const accounts = ref<BillingAccount[]>([])
const loadError = ref('')
const loading = ref(true)
const search = ref('')
const kindFilter = ref<'all' | AccountKind>('all')

const open = ref(false)
const editing = ref<BillingAccount | null>(null)
const entries = ref<BillingAccountEntry[]>([])
const entriesLoading = ref(false)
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
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-50'

async function load() {
  if (workingProperty.id === null) return
  loadError.value = ''
  loading.value = true
  try {
    await readPage<{ data: BillingAccount[] }>(`/properties/${workingProperty.id}/billing-accounts`, (body) => {
      accounts.value = body.data
      loading.value = false
    })
  } catch (e) {
    loadError.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function openPanel(account: BillingAccount | null) {
  editing.value = account
  entries.value = []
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

async function loadEntries(account: BillingAccount) {
  entriesLoading.value = true
  try {
    const res = await api.get<{ data: { entries: BillingAccountEntry[] } }>(
      `/properties/${workingProperty.id}/billing-accounts/${account.kind}/${account.id}`,
    )
    // A slow reply for an account that is no longer open is dropped.
    if (editing.value?.id === account.id && editing.value.kind === account.kind) entries.value = res.data.data.entries
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    entriesLoading.value = false
  }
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

onMounted(load)
watch(
  () => workingProperty.id,
  () => {
    open.value = false
    void load()
  },
)
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Companies &amp; Agents</h1>
        <p class="mt-1 text-sm text-muted">Accounts that can pay for a guest's room, and what each one owes this hotel.</p>
      </div>
      <button
        v-if="canEdit"
        type="button"
        class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openPanel(null)"
      >
        <Icon name="plus" /> New account
      </button>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Search by name"
          aria-label="Search accounts"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select v-model="kindFilter" aria-label="Type" class="rounded-xs bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
        <option value="all">Type: all</option>
        <option value="company">Companies</option>
        <option value="travel_agent">Travel agents and OTAs</option>
      </select>
    </div>

    <div class="mt-6"><Alert :message="loadError" /></div>

    <div class="mt-4 overflow-x-auto">
      <table class="w-full min-w-2xl text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Name</th>
            <th scope="col" class="px-3 py-3 font-medium">Type</th>
            <th scope="col" class="px-3 py-3 font-medium">Contact</th>
            <th scope="col" class="px-3 py-3 font-medium">Billing</th>
            <th scope="col" class="px-3 py-3 text-right font-medium">Owes</th>
            <th scope="col" class="px-3 py-3 font-medium"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="account in filtered" :key="`${account.kind}-${account.id}`" class="border-b border-brand-line last:border-0">
            <td class="px-3 py-3 font-semibold text-ink">{{ account.name }}</td>
            <td class="px-3 py-3 text-ink/80">{{ typeLabel(account) }}</td>
            <td class="px-3 py-3 text-muted">{{ account.contact_name ?? account.contact_phone ?? account.contact_email ?? '—' }}</td>
            <td class="px-3 py-3 text-ink/80">{{ !account.active ? 'Turned off' : account.can_be_billed ? 'Approved' : 'Not approved' }}</td>
            <td class="px-3 py-3 text-right text-ink">{{ money(account.owed) }}</td>
            <td class="px-3 py-3 text-right">
              <button type="button" :aria-label="`Open ${account.name}`" class="rounded-xs bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="openPanel(account)">
                Open
              </button>
            </td>
          </tr>
          <tr v-if="!filtered.length">
            <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
              {{ loading ? 'Loading…' : accounts.length ? 'No accounts match.' : 'No companies or travel agents yet. Add one so a stay can be billed to it.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <template v-if="open">
    <div class="fixed inset-0 z-40 bg-ink/40" aria-hidden="true" />
    <aside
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
          <button type="button" aria-label="Close" class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-gray-200 hover:text-ink" @click="open = false">
            <Icon name="xmark" />
          </button>
        </header>

        <div class="flex-1 space-y-6 overflow-y-auto p-6">
          <Alert :message="formError" />

          <fieldset :disabled="!canEdit" class="grid gap-4 sm:grid-cols-2">
            <label v-if="!editing" class="block text-sm font-medium text-ink">
              Account type
              <select v-model="form.kind" :class="inputClass">
                <option v-for="(label, key) in ACCOUNT_KIND_LABELS" :key="key" :value="key">{{ label }}</option>
              </select>
            </label>
            <label v-if="form.kind === 'travel_agent'" class="block text-sm font-medium text-ink">
              Agent type
              <select v-model="form.agent_type" :class="inputClass">
                <option v-for="type in AGENT_TYPES" :key="type">{{ type }}</option>
              </select>
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Name <span class="text-rose-600">*</span>
              <input v-model="form.name" required maxlength="255" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Contact person
              <input v-model="form.contact_name" maxlength="255" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink">
              Phone
              <input v-model="form.contact_phone" maxlength="50" :class="inputClass" />
            </label>
            <label class="block text-sm font-medium text-ink sm:col-span-2">
              Email
              <input v-model="form.contact_email" type="email" maxlength="255" :class="inputClass" />
            </label>
            <label class="flex items-start gap-3 text-sm text-ink sm:col-span-2">
              <input v-model="form.can_be_billed" type="checkbox" class="mt-1 accent-brand" />
              <span>Approved for billing<span class="block text-xs text-muted">Staff can choose this account under "Who pays" at check-in.</span></span>
            </label>
            <label class="flex items-start gap-3 text-sm text-ink sm:col-span-2">
              <input v-model="form.active" type="checkbox" class="mt-1 accent-brand" />
              <span>Turned on<span class="block text-xs text-muted">A turned-off account is kept, but cannot be chosen for new stays.</span></span>
            </label>
          </fieldset>

          <section v-if="editing">
            <h3 class="text-sm font-semibold text-ink">Stays billed to this account</h3>
            <ul v-if="entries.length" class="mt-2 divide-y divide-brand-line text-sm">
              <li v-for="entry in entries" :key="entry.id" class="flex items-start justify-between gap-4 py-3">
                <span>
                  <span class="block text-ink">{{ entry.guest ?? 'Guest' }}<span v-if="entry.booking" class="text-muted"> · {{ entry.booking }}</span></span>
                  <span class="block text-xs text-muted">
                    Billed {{ shortDate(entry.date) }}<template v-if="entry.arrival && entry.departure"> · stayed {{ shortDate(entry.arrival) }} to {{ shortDate(entry.departure) }}</template><template v-if="entry.reference"> · ref {{ entry.reference }}</template>
                  </span>
                </span>
                <span class="font-semibold text-ink">{{ money(entry.amount) }}</span>
              </li>
            </ul>
            <p v-else class="mt-2 text-sm text-muted">{{ entriesLoading ? 'Loading…' : 'Nothing billed yet. A stay appears here after check-out.' }}</p>
          </section>
        </div>

        <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
          <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-200" @click="open = false">
            {{ canEdit ? 'Cancel' : 'Close' }}
          </button>
          <button v-if="canEdit" type="submit" :disabled="saving" class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50">
            {{ saving ? 'Saving…' : 'Save' }}
          </button>
        </footer>
      </form>
    </aside>
  </template>
</template>
