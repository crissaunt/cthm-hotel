<script setup lang="ts">
import { onMounted, onUnmounted, reactive, ref, useTemplateRef } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { menuUrl, type MenuItem, type MenuItemInput, type MenuList } from '@/lib/menu'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

// Adds a dish or drink when no item is passed; edits the item otherwise.
const props = defineProps<{ item: MenuItem | null; options: Pick<MenuList, 'outlets' | 'categories' | 'stations'> }>()
const emit = defineEmits<{ close: []; saved: [item: MenuItem] }>()

const panel = useTemplateRef<HTMLElement>('panel')
const form = reactive({
  name: props.item?.name ?? '',
  price: props.item?.price ?? (null as number | null),
  station: props.item?.station ?? 'Kitchen',
  category_id: props.item?.category_id ?? (props.options.categories[0]?.id ?? null) as number | null,
  outlet_id: props.item?.outlet_id ?? null as number | null,
  is_available: props.item?.is_available ?? true,
})
const errors = ref<Record<string, string>>({})
const error = ref('')
const busy = ref(false)

const inputClass =
  'mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand'
const labelClass = 'block text-xs font-semibold uppercase tracking-wide text-muted'

/** Builds the request body from the form. Blank outlet means the item is sold at every outlet. */
function payload(): MenuItemInput {
  return {
    name: form.name.trim(),
    price: Number(form.price ?? 0),
    station: form.station,
    category_id: Number(form.category_id),
    outlet_id: form.outlet_id,
    is_available: form.is_available,
  }
}

async function save() {
  busy.value = true
  error.value = ''
  errors.value = {}
  try {
    const { data } = props.item
      ? await api.patch<{ data: MenuItem }>(menuUrl(`items/${props.item.id}`), payload())
      : await api.post<{ data: MenuItem }>(menuUrl('items'), payload())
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
    :aria-label="item ? 'Edit menu item' : 'New menu item'"
    class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col bg-white shadow-xl outline-none"
  >
    <header class="flex items-center justify-between border-b border-brand-line px-5 py-4">
      <h2 class="text-base font-semibold text-ink">{{ item ? 'Edit menu item' : 'New menu item' }}</h2>
      <button type="button" class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand" aria-label="Close" @click="emit('close')">
        <Icon name="xmark" />
      </button>
    </header>

    <form id="menu-item-form" class="flex-1 space-y-4 overflow-y-auto px-5 py-4" @submit.prevent="save">
      <Alert :message="error" />

      <div>
        <label for="menu-name" :class="labelClass">Item</label>
        <input id="menu-name" v-model="form.name" type="text" maxlength="120" required :class="inputClass" />
        <p v-if="errors.name" class="mt-1 text-xs text-red-700">{{ errors.name }}</p>
      </div>

      <div class="grid grid-cols-2 gap-4">
        <div>
          <label for="menu-price" :class="labelClass">Price (₱)</label>
          <input id="menu-price" v-model.number="form.price" type="number" min="0" step="0.01" required :class="inputClass" />
          <p v-if="errors.price" class="mt-1 text-xs text-red-700">{{ errors.price }}</p>
        </div>
        <div>
          <label for="menu-station" :class="labelClass">Station</label>
          <select id="menu-station" v-model="form.station" :class="inputClass">
            <option v-for="station in options.stations" :key="station" :value="station">{{ station }}</option>
          </select>
          <p v-if="errors.station" class="mt-1 text-xs text-red-700">{{ errors.station }}</p>
        </div>
      </div>

      <div>
        <label for="menu-category" :class="labelClass">Category</label>
        <select id="menu-category" v-model="form.category_id" required :class="inputClass">
          <option v-for="category in options.categories" :key="category.id" :value="category.id">{{ category.name }}</option>
        </select>
        <p v-if="errors.category_id" class="mt-1 text-xs text-red-700">{{ errors.category_id }}</p>
      </div>

      <div>
        <label for="menu-outlet" :class="labelClass">Outlet</label>
        <select id="menu-outlet" v-model="form.outlet_id" :class="inputClass">
          <option :value="null">All outlets</option>
          <option v-for="outlet in options.outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
        </select>
        <p v-if="errors.outlet_id" class="mt-1 text-xs text-red-700">{{ errors.outlet_id }}</p>
      </div>

      <label class="flex items-center gap-2 text-sm text-ink">
        <input v-model="form.is_available" type="checkbox" class="h-4 w-4 accent-brand" />
        Available to order
      </label>
    </form>

    <footer class="flex justify-end gap-3 border-t border-brand-line px-5 py-4">
      <button type="button" class="rounded-xs px-4 py-2 text-sm text-ink/70 ring-1 ring-brand-line hover:bg-brand-soft" @click="emit('close')">
        Cancel
      </button>
      <button
        type="submit"
        form="menu-item-form"
        :disabled="busy"
        class="rounded-xs bg-brand px-4 py-2 text-sm font-medium text-white hover:opacity-90 disabled:opacity-50"
      >
        {{ busy ? 'Saving…' : 'Save item' }}
      </button>
    </footer>
  </aside>
</template>
