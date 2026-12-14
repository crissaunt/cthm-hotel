<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'
import { loadProperties, selectProperty, workingProperty } from '@/lib/properties'
import type { ConfigField, ConfigRecord, ConfigSchema } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface Option {
  value: string | number
  label: string
}

const btn =
  'inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50'
const btnPrimary = `${btn} bg-brand text-white hover:bg-brand-dark`
const btnOutline = `${btn} border border-brand text-brand hover:bg-brand-soft`
const inputClass =
  'w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30 disabled:bg-gray-100'

const route = useRoute()
const key = computed(() => String(route.params.resource))
const portal = computed(() => (route.path.startsWith('/hotel') ? '/hotel' : '/admin'))
const inHotelPortal = computed(() => portal.value === '/hotel')

const schemas = ref<ConfigSchema[]>([])
const schema = computed(() => schemas.value.find((s) => s.key === key.value) ?? null)
// The address names a list that does not exist (a typo or an old link).
const schemaMissing = computed(() => schemas.value.length > 0 && schema.value === null)
const records = ref<ConfigRecord[]>([])
const options = ref<Record<string, Option[]>>({})
const search = ref('')
const loading = ref(true)
const error = ref('')
const notice = ref('')

const canManage = computed(() => can('config.manage'))
const listFields = computed(() => schema.value?.fields.filter((f) => f.list) ?? [])
const formFields = computed(() => schema.value?.fields.filter((f) => !f.readonly) ?? [])

const filtered = computed(() => {
  const term = search.value.trim().toLowerCase()
  if (!term) return records.value
  return records.value.filter((record) =>
    listFields.value.some((field) => display(field, record).toLowerCase().includes(term)),
  )
})

const base = computed(() => `/properties/${workingProperty.id}/config`)

async function loadSchemas() {
  if (!schemas.value.length) {
    schemas.value = (await api.get<{ data: ConfigSchema[] }>('/config/resources')).data.data
  }
}

async function loadRecords() {
  if (!schema.value || workingProperty.id === null) return
  records.value = (await api.get<{ data: ConfigRecord[] }>(`${base.value}/${schema.value.key}`)).data.data
}

async function loadOptions() {
  const next: Record<string, Option[]> = {}
  for (const field of schema.value?.fields ?? []) {
    if ((field.type !== 'relation' && field.type !== 'multirelation') || !field.resource) continue
    const related = schemas.value.find((s) => s.key === field.resource)
    if (!related) continue
    const rows = (await api.get<{ data: ConfigRecord[] }>(`${base.value}/${related.key}`)).data.data
    const valueKey = field.value ?? 'id'
    next[field.name] = rows.map((row) => ({
      value: row[valueKey] as string | number,
      label: String(row[related.title] ?? row.id),
    }))
  }
  options.value = next
}

const panelOpen = ref(false)

async function load() {
  loading.value = true
  error.value = ''
  notice.value = ''
  closePanel()
  try {
    await loadSchemas()
    if (!workingProperty.loaded) await loadProperties()
    await Promise.all([loadRecords(), loadOptions()])
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

watch([key, () => workingProperty.id], load, { immediate: true })

function display(field: ConfigField, record: ConfigRecord): string {
  const value = record[field.name]
  if (value === null || value === undefined || value === '') return '—'
  if (field.type === 'boolean') return value ? 'Yes' : 'No'
  if (field.type === 'relation') {
    return options.value[field.name]?.find((o) => o.value === value)?.label ?? String(value)
  }
  if (field.type === 'multirelation' && Array.isArray(value)) {
    return value.map((id) => options.value[field.name]?.find((o) => o.value === id)?.label ?? id).join(', ') || '—'
  }
  return String(value)
}

// ---- Create / edit panel ----
const editingId = ref<number | null>(null)
const form = reactive<Record<string, unknown>>({})
const errors = ref<Record<string, string>>({})
const saving = ref(false)

function emptyValue(field: ConfigField): unknown {
  if (field.default !== undefined) return field.default
  if (field.type === 'boolean') return false
  if (field.type === 'multirelation') return []
  if (field.type === 'select' && field.required) return field.options?.[0] ?? ''
  return ''
}

function openCreate() {
  editingId.value = null
  errors.value = {}
  for (const key of Object.keys(form)) delete form[key]
  for (const field of formFields.value) form[field.name] = emptyValue(field)
  panelOpen.value = true
}

function openEdit(record: ConfigRecord) {
  editingId.value = record.id
  errors.value = {}
  for (const key of Object.keys(form)) delete form[key]
  for (const field of formFields.value) {
    const value = record[field.name]
    form[field.name] = value === null || value === undefined ? emptyValue(field) : Array.isArray(value) ? [...value] : value
  }
  panelOpen.value = true
}

function closePanel() {
  panelOpen.value = false
}

function payload(): Record<string, unknown> {
  const body: Record<string, unknown> = {}
  for (const field of formFields.value) {
    const value = form[field.name]
    if (value === '' || value === undefined) {
      body[field.name] = null
    } else if ((field.type === 'integer' || field.type === 'decimal') && typeof value === 'string') {
      body[field.name] = Number(value)
    } else {
      body[field.name] = value
    }
  }
  return body
}

async function save() {
  if (!schema.value) return
  saving.value = true
  errors.value = {}
  error.value = ''
  try {
    if (editingId.value === null) {
      await api.post(`${base.value}/${schema.value.key}`, payload())
      notice.value = `${schema.value.label}: record created.`
    } else {
      await api.patch(`${base.value}/${schema.value.key}/${editingId.value}`, payload())
      notice.value = `${schema.value.label}: changes saved.`
    }
    closePanel()
    await Promise.all([loadRecords(), loadOptions()])
  } catch (e) {
    errors.value = fieldErrors(e)
    if (!Object.keys(errors.value).length) error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function remove(record: ConfigRecord) {
  if (!schema.value) return
  const name = String(record[schema.value.title] ?? `#${record.id}`)
  if (!confirm(`Delete "${name}"? This cannot be undone.`)) return
  error.value = ''
  notice.value = ''
  try {
    await api.delete(`${base.value}/${schema.value.key}/${record.id}`)
    notice.value = `Deleted "${name}".`
    await loadRecords()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function toggleMulti(name: string, value: string | number) {
  const list = (form[name] as Array<string | number>) ?? []
  form[name] = list.includes(value) ? list.filter((v) => v !== value) : [...list, value]
}
</script>

<template>
  <div v-if="schemaMissing" class="py-16 text-center">
    <h1 class="text-4xl font-semibold text-brand">Page not found</h1>
    <p class="mt-3 text-sm text-gray-500">There is no settings list called “{{ key }}”.</p>
    <RouterLink :to="`${portal}/config`" :class="`${btnPrimary} mt-6`">
      <Icon name="chevron-left" /> Back to hotel configuration
    </RouterLink>
  </div>

  <template v-else>
    <div class="mb-2 text-sm">
      <RouterLink :to="`${portal}/config`" class="inline-flex items-center gap-1 text-gray-500 hover:text-brand">
        <Icon name="chevron-left" class="text-xs" /> Hotel configuration
      </RouterLink>
    </div>

    <PageHeader :title="schema?.label ?? 'Configuration'" :subtitle="schema?.description">
      <template #actions>
        <select
          v-if="workingProperty.list.length && !inHotelPortal"
          :value="workingProperty.id ?? undefined"
          class="rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30"
          aria-label="Property"
          @change="selectProperty(Number(($event.target as HTMLSelectElement).value))"
        >
          <option v-for="p in workingProperty.list" :key="p.id" :value="p.id">{{ p.property_name }}</option>
        </select>
        <button v-if="canManage && schema && workingProperty.id" type="button" :class="btnPrimary" @click="openCreate">
          <Icon name="plus" /> New
        </button>
      </template>
    </PageHeader>

    <Alert :message="error" />
    <Alert v-if="notice" :message="notice" tone="success" />

    <div
      v-if="workingProperty.loaded && !workingProperty.list.length"
      class="rounded-sm bg-white p-8 text-center text-sm text-gray-500 ring-1 ring-gray-200"
    >
      You have no properties yet. Register one under
      <RouterLink to="/admin/properties" class="font-medium text-brand underline">Properties</RouterLink> first.
    </div>

    <template v-else>
      <div class="mb-4">
        <input v-model="search" type="search" placeholder="Search" :class="[inputClass, 'max-w-xs']" />
      </div>

      <div class="overflow-x-auto rounded-sm bg-white ring-1 ring-gray-200">
        <table class="min-w-full divide-y divide-gray-200">
          <thead class="bg-gray-50">
            <tr>
              <th
                v-for="field in listFields"
                :key="field.name"
                class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"
              >
                {{ field.label }}
              </th>
              <th v-if="canManage" class="px-4 py-3"><span class="sr-only">Actions</span></th>
            </tr>
          </thead>
          <tbody class="divide-y divide-gray-100">
            <tr v-if="loading">
              <td :colspan="listFields.length + 1" class="px-4 py-6 text-sm text-gray-500">Loading…</td>
            </tr>
            <tr v-else-if="!filtered.length">
              <td :colspan="listFields.length + 1" class="px-4 py-10 text-center text-sm text-gray-500">
                {{ search ? 'Nothing matches your search.' : 'No records yet.' }}
              </td>
            </tr>
            <tr v-for="record in loading ? [] : filtered" :key="record.id" class="hover:bg-gray-50">
              <td v-for="field in listFields" :key="field.name" class="px-4 py-3 text-sm text-gray-700">
                <span
                  v-if="field.type === 'boolean'"
                  class="inline-flex rounded-full px-2 py-1 text-xs font-medium"
                  :class="record[field.name] ? (field.name === 'disabled' ? 'bg-red-50 text-red-700' : 'bg-green-50 text-green-700') : 'bg-gray-100 text-gray-500'"
                >
                  {{ display(field, record) }}
                </span>
                <span v-else-if="field.name === 'color' && record[field.name]" class="inline-flex items-center gap-2">
                  <span class="h-4 w-4 rounded-full ring-1 ring-gray-300" :style="{ backgroundColor: String(record[field.name]) }" />
                  {{ display(field, record) }}
                </span>
                <span v-else>{{ display(field, record) }}</span>
              </td>
              <td v-if="canManage" class="whitespace-nowrap px-4 py-3 text-right text-sm">
                <button type="button" class="rounded-xs px-2 py-1 text-brand hover:bg-brand-soft" title="Edit" @click="openEdit(record)">
                  <Icon name="pen-to-square" />
                </button>
                <button type="button" class="rounded-xs px-2 py-1 text-red-600 hover:bg-red-50" title="Delete" @click="remove(record)">
                  <Icon name="trash" />
                </button>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <p class="mt-3 text-xs text-gray-500">{{ filtered.length }} of {{ records.length }} records</p>
    </template>

    <!-- Slide-over form -->
    <div v-if="panelOpen && schema" class="fixed inset-0 z-40 flex justify-end">
      <div class="absolute inset-0 bg-black/30" @click="closePanel" />
      <form class="relative flex h-full w-full max-w-lg flex-col bg-white shadow-2xl" @submit.prevent="save">
        <header class="flex items-center justify-between border-b border-gray-200 bg-brand px-6 py-4 text-white">
          <h2 class="font-semibold">{{ editingId === null ? 'New' : 'Edit' }} {{ schema.label.toLowerCase() }}</h2>
          <button type="button" class="rounded-xs p-1 hover:bg-white/10" aria-label="Close" @click="closePanel">
            <Icon name="xmark" />
          </button>
        </header>

        <div class="flex-1 space-y-4 overflow-y-auto px-6 py-6">
          <div v-for="field in formFields" :key="field.name">
            <label v-if="field.type === 'boolean'" class="flex items-center gap-2 text-sm text-gray-700">
              <input v-model="form[field.name]" type="checkbox" class="h-4 w-4 accent-brand" />
              {{ field.label }}
            </label>

            <template v-else>
              <label :for="`f-${field.name}`" class="mb-1 block text-sm font-medium text-gray-700">
                {{ field.label }}<span v-if="field.required" class="text-red-600"> *</span>
              </label>

              <textarea
                v-if="field.type === 'textarea'"
                :id="`f-${field.name}`"
                :value="String(form[field.name] ?? '')"
                rows="3"
                :class="inputClass"
                @input="form[field.name] = ($event.target as HTMLTextAreaElement).value"
              />

              <select v-else-if="field.type === 'select'" :id="`f-${field.name}`" v-model="form[field.name]" :class="inputClass">
                <option v-if="!field.required" value="">—</option>
                <option v-for="option in field.options" :key="option" :value="option">{{ option }}</option>
              </select>

              <select v-else-if="field.type === 'relation'" :id="`f-${field.name}`" v-model="form[field.name]" :class="inputClass">
                <option value="">{{ field.required ? 'Choose…' : '—' }}</option>
                <option v-for="option in options[field.name] ?? []" :key="option.value" :value="option.value">{{ option.label }}</option>
              </select>

              <div v-else-if="field.type === 'multirelation'" class="flex flex-wrap gap-2">
                <button
                  v-for="option in options[field.name] ?? []"
                  :key="option.value"
                  type="button"
                  class="rounded-full border px-3 py-1 text-xs font-medium transition"
                  :class="(form[field.name] as Array<string | number>).includes(option.value) ? 'border-brand bg-brand text-white' : 'border-gray-300 text-gray-600 hover:border-brand hover:text-brand'"
                  @click="toggleMulti(field.name, option.value)"
                >
                  {{ option.label }}
                </button>
                <p v-if="!(options[field.name] ?? []).length" class="text-xs text-gray-500">Nothing to choose from yet.</p>
              </div>

              <input
                v-else
                :id="`f-${field.name}`"
                v-model="form[field.name]"
                :type="field.type === 'integer' || field.type === 'decimal' ? 'number' : field.type === 'date' ? 'date' : field.type === 'time' ? 'time' : 'text'"
                :step="field.type === 'decimal' ? 'any' : field.type === 'integer' ? 1 : undefined"
                :min="field.min"
                :max="field.max && field.type !== 'text' ? field.max : undefined"
                :class="inputClass"
              />
            </template>

            <p v-if="errors[field.name]" class="mt-1 text-sm text-red-600">{{ errors[field.name] }}</p>
          </div>
        </div>

        <footer class="flex justify-end gap-2 border-t border-gray-200 px-6 py-4">
          <button type="button" :class="btnOutline" @click="closePanel">Cancel</button>
          <button type="submit" :class="btnPrimary" :disabled="saving">
            <Icon name="check" /> {{ saving ? 'Saving…' : 'Save' }}
          </button>
        </footer>
      </form>
    </div>
  </template>
</template>
