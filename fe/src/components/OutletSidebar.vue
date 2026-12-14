<script setup lang="ts">
import { onMounted, onUnmounted, reactive, ref, useTemplateRef } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { outletsUrl, type Outlet, type OutletInput } from '@/lib/outlets'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

// Adds an outlet when none is passed; edits the outlet otherwise.
const props = defineProps<{ outlet: Outlet | null; types: string[] }>()
const emit = defineEmits<{ close: []; saved: [outlet: Outlet] }>()

const panel = useTemplateRef<HTMLElement>('panel')
const form = reactive({
  name: props.outlet?.name ?? '',
  type: props.outlet?.type ?? (props.types[0] ?? 'Restaurant'),
  tax_percent: props.outlet?.tax_percent ?? (null as number | null),
})
const errors = ref<Record<string, string>>({})
const error = ref('')
const busy = ref(false)

const inputClass =
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand'
const labelClass = 'block text-xs font-semibold uppercase tracking-wide text-muted'

async function save() {
  busy.value = true
  error.value = ''
  errors.value = {}
  const body: OutletInput = {
    name: form.name.trim(),
    type: form.type,
    tax_percent: Number(form.tax_percent ?? 0),
  }
  try {
    const { data } = props.outlet
      ? await api.patch<{ data: Outlet }>(outletsUrl(String(props.outlet.id)), body)
      : await api.post<{ data: Outlet }>(outletsUrl(), body)
    emit('saved', data.data)
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('close')
}

onMounted(() => {
  document.addEventListener('keydown', onKeydown)
  panel.value?.focus()
})
onUnmounted(() => document.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40" @click="emit('close')" />
  <aside
    ref="panel"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    :aria-label="outlet ? 'Edit outlet' : 'New outlet'"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white shadow-xl outline-none"
  >
    <header class="flex items-center justify-between border-b border-brand-line px-5 py-4">
      <h2 class="text-base font-semibold text-ink">{{ outlet ? 'Edit outlet' : 'New outlet' }}</h2>
      <button type="button" class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand" aria-label="Close" @click="emit('close')">
        <Icon name="xmark" />
      </button>
    </header>

    <form id="outlet-form" class="flex-1 space-y-4 overflow-y-auto px-5 py-4" @submit.prevent="save">
      <Alert :message="error" />

      <div>
        <label for="outlet-name" :class="labelClass">Outlet</label>
        <input id="outlet-name" v-model="form.name" type="text" maxlength="120" required :class="inputClass" />
        <p v-if="errors.name" class="mt-1 text-xs text-red-700">{{ errors.name }}</p>
      </div>

      <div>
        <label for="outlet-type" :class="labelClass">Type</label>
        <select id="outlet-type" v-model="form.type" :class="inputClass">
          <option v-for="type in types" :key="type" :value="type">{{ type }}</option>
        </select>
        <p v-if="errors.type" class="mt-1 text-xs text-red-700">{{ errors.type }}</p>
      </div>

      <div>
        <label for="outlet-tax" :class="labelClass">Tax (%)</label>
        <input id="outlet-tax" v-model.number="form.tax_percent" type="number" min="0" max="100" step="0.01" required :class="inputClass" />
        <p v-if="errors.tax_percent" class="mt-1 text-xs text-red-700">{{ errors.tax_percent }}</p>
      </div>
    </form>

    <footer class="flex justify-end gap-3 border-t border-brand-line px-5 py-4">
      <button type="button" class="rounded-xs px-4 py-2 text-sm text-ink/70 ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">
        Cancel
      </button>
      <button
        type="submit"
        form="outlet-form"
        :disabled="busy"
        class="rounded-xs bg-brand px-4 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50"
      >
        {{ busy ? 'Saving…' : 'Save outlet' }}
      </button>
    </footer>
  </aside>
</template>
