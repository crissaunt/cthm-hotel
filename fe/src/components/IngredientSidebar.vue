<script setup lang="ts">
import { onMounted, onUnmounted, ref, useTemplateRef } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { ingredientsUrl, ingredientUnits, type Ingredient } from '@/lib/ingredients'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const props = defineProps<{ ingredient: Ingredient | null; categories: string[] }>()
const emit = defineEmits<{ close: []; saved: [] }>()

const panel = useTemplateRef<HTMLElement>('panel')
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})
const form = ref({
  name: props.ingredient?.name ?? '',
  category: props.ingredient?.category ?? '',
  unit: props.ingredient?.unit ?? 'kg',
  cost_per_unit: props.ingredient?.cost_per_unit ?? (null as number | null),
  is_active: props.ingredient?.is_active ?? true,
})

async function save() {
  saving.value = true
  error.value = ''
  errors.value = {}
  const body = {
    name: form.value.name.trim(),
    category: form.value.category.trim() || null,
    unit: form.value.unit.trim(),
    cost_per_unit: typeof form.value.cost_per_unit === 'number' ? form.value.cost_per_unit : null,
    is_active: form.value.is_active,
  }
  try {
    if (props.ingredient) await api.patch(ingredientsUrl(`/${props.ingredient.id}`), body)
    else await api.post(ingredientsUrl(), body)
    emit('saved')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

function onKeydown(event: KeyboardEvent) {
  if (event.key === 'Escape') emit('close')
}

onMounted(() => {
  panel.value?.focus()
  document.addEventListener('keydown', onKeydown)
})

onUnmounted(() => document.removeEventListener('keydown', onKeydown))
</script>

<template>
  <div class="fixed inset-0 z-40 bg-ink/40" @click="emit('close')"></div>

  <aside
    ref="panel"
    tabindex="-1"
    role="dialog"
    aria-modal="true"
    aria-labelledby="ingredient-title"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white text-ink shadow-xl outline-none"
  >
    <header class="flex items-center justify-between border-b border-brand-line p-4">
      <h2 id="ingredient-title" class="text-lg font-semibold">{{ ingredient ? 'Edit ingredient' : 'New ingredient' }}</h2>
      <button type="button" class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand" aria-label="Close" @click="emit('close')">
        <Icon name="xmark" />
      </button>
    </header>

    <form id="ingredient-form" class="flex-1 space-y-4 overflow-y-auto p-4" @submit.prevent="save">
      <Alert :message="error" />

      <label class="block">
        <span class="mb-1 block text-sm text-muted">Ingredient</span>
        <input v-model="form.name" required maxlength="255" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
        <span v-if="errors.name" class="mt-1 block text-xs text-red-700">{{ errors.name }}</span>
      </label>

      <label class="block">
        <span class="mb-1 block text-sm text-muted">Category</span>
        <input v-model="form.category" list="ingredient-categories" maxlength="80" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
        <datalist id="ingredient-categories">
          <option v-for="category in categories" :key="category" :value="category" />
        </datalist>
      </label>

      <div class="grid grid-cols-2 gap-4">
        <label class="block">
          <span class="mb-1 block text-sm text-muted">Unit</span>
          <input v-model="form.unit" required list="ingredient-units" maxlength="20" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          <datalist id="ingredient-units">
            <option v-for="unit in ingredientUnits" :key="unit" :value="unit" />
          </datalist>
          <span v-if="errors.unit" class="mt-1 block text-xs text-red-700">{{ errors.unit }}</span>
        </label>

        <label class="block">
          <span class="mb-1 block text-sm text-muted">Cost per unit (₱)</span>
          <input v-model.number="form.cost_per_unit" type="number" min="0" step="0.01" class="w-full rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
          <span v-if="errors.cost_per_unit" class="mt-1 block text-xs text-red-700">{{ errors.cost_per_unit }}</span>
        </label>
      </div>

      <label class="flex items-center gap-2 text-sm">
        <input v-model="form.is_active" type="checkbox" class="h-4 w-4 accent-brand" />
        Active. Inactive ingredients stay on record but are not used.
      </label>
    </form>

    <footer class="flex justify-end gap-2 border-t border-brand-line p-4">
      <button type="button" class="rounded-xs px-4 py-2 text-sm ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">Cancel</button>
      <button type="submit" form="ingredient-form" class="rounded-xs bg-brand px-4 py-2 text-sm font-medium text-white disabled:opacity-50" :disabled="saving">
        {{ saving ? 'Saving…' : 'Save' }}
      </button>
    </footer>
  </aside>
</template>
