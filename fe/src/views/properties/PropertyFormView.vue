<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import type { Property, PropertyInput } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface Field {
  key: keyof PropertyInput
  label: string
  type?: string
  options?: string[]
  wide?: boolean
}

const route = useRoute()
const router = useRouter()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const isEdit = computed(() => id.value !== null)

const fields: Field[] = [
  { key: 'property_name', label: 'Property name' },
  { key: 'short_code', label: 'Short code' },
  { key: 'legal_name', label: 'Legal name' },
  { key: 'property_kind', label: 'Kind', options: ['Hotel', 'Short Term Rental'] },
  { key: 'phone', label: 'Phone' },
  { key: 'email', label: 'Email', type: 'email' },
  { key: 'address_line', label: 'Address', wide: true },
  { key: 'city', label: 'City' },
  { key: 'state', label: 'State / province' },
  { key: 'country', label: 'Country' },
  { key: 'pincode', label: 'Postal code' },
  { key: 'timezone', label: 'Timezone (e.g. Asia/Manila)' },
  { key: 'currency', label: 'Currency (3-letter code)' },
  { key: 'checkin_time', label: 'Check-in time', type: 'time' },
  { key: 'checkout_time', label: 'Check-out time', type: 'time' },
  { key: 'locale', label: 'Locale (e.g. en-PH)' },
]

const form = reactive<PropertyInput>({
  property_name: '',
  short_code: '',
  legal_name: '',
  property_kind: 'Hotel',
  phone: '',
  email: '',
  address_line: '',
  city: '',
  state: '',
  country: '',
  pincode: '',
  timezone: 'UTC',
  currency: 'USD',
  checkin_time: '14:00',
  checkout_time: '12:00',
  locale: 'en-US',
})

const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)

onMounted(async () => {
  if (!isEdit.value) return
  try {
    const { data } = await api.get<{ data: Property }>(`/properties/${id.value}`)
    for (const field of fields) {
      const value = String(data.data[field.key] ?? '')
      // Backend expects H:i, so trim seconds from stored times.
      form[field.key] = field.type === 'time' ? value.slice(0, 5) : value
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
})

async function submit() {
  saving.value = true
  errors.value = {}
  error.value = ''
  try {
    if (isEdit.value) {
      await api.patch(`/properties/${id.value}`, { ...form })
    } else {
      await api.post('/properties', { ...form })
    }
    await router.push('/admin/properties')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageHeader :title="isEdit ? 'Edit property' : 'New property'" subtitle="Hotel information used across the system">
    <template #actions>
      <RouterLink to="/admin/properties" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft">Cancel</RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />

  <form class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-6" @submit.prevent="submit">
    <div class="grid gap-4 md:grid-cols-2">
      <div v-for="field in fields" :key="field.key" :class="field.wide ? 'md:col-span-2' : ''">
        <label class="mb-1 block text-sm font-medium text-gray-700" :for="field.key">{{ field.label }}</label>
        <select v-if="field.options" :id="field.key" v-model="form[field.key]" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30">
          <option v-for="option in field.options" :key="option" :value="option">{{ option }}</option>
        </select>
        <input v-else :id="field.key" v-model="form[field.key]" :type="field.type ?? 'text'" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="errors[field.key]" class="mt-1 text-sm text-red-600">{{ errors[field.key] }}</p>
      </div>
    </div>

    <div class="flex justify-end">
      <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" :disabled="saving">
        <Icon name="check" />
        {{ saving ? 'Saving…' : 'Save property' }}
      </button>
    </div>
  </form>
</template>
