<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import type { Permission, Role } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const route = useRoute()
const router = useRouter()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const isEdit = computed(() => id.value !== null)

const form = reactive({ name: '', description: '' })
const isSystem = ref(false)
const selected = ref<string[]>([])
const catalogue = ref<Permission[]>([])
const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)

// Group permission keys by their prefix (users, roles, properties, ...).
const groups = computed(() => {
  const map: Record<string, Permission[]> = {}
  for (const permission of catalogue.value) {
    const group = permission.key.split('.')[0] ?? permission.key
    const list = (map[group] ??= [])
    list.push(permission)
  }
  return Object.entries(map)
})

onMounted(async () => {
  try {
    const { data } = await api.get<{ data: Permission[] }>('/permissions')
    catalogue.value = data.data
    if (isEdit.value) {
      const { data: roleData } = await api.get<{ data: Role }>(`/roles/${id.value}`)
      form.name = roleData.data.name
      form.description = roleData.data.description ?? ''
      isSystem.value = roleData.data.is_system
      selected.value = [...roleData.data.permissions]
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
})

async function submit() {
  saving.value = true
  errors.value = {}
  error.value = ''
  const payload = {
    name: form.name,
    description: form.description || null,
    permissions: selected.value,
  }
  try {
    if (isEdit.value) {
      await api.patch(`/roles/${id.value}`, payload)
    } else {
      await api.post('/roles', payload)
    }
    await router.push('/admin/roles')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageHeader :title="isEdit ? 'Edit role' : 'New role'" subtitle="Choose what people with this role can do">
    <template #actions>
      <RouterLink to="/admin/roles" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft">Cancel</RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />
  <Alert v-if="isSystem" message="System roles cannot be changed." />

  <form class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-6" @submit.prevent="submit">
    <div class="grid gap-4 md:grid-cols-2">
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="role-name">Name</label>
        <input id="role-name" v-model="form.name" required :disabled="isSystem" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
      </div>
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="role-description">Description</label>
        <input id="role-description" v-model="form.description" :disabled="isSystem" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </div>
    </div>

    <div>
      <h2 class="mb-3 font-semibold text-brand">Permissions</h2>
      <div class="grid gap-4 md:grid-cols-2">
        <div v-for="[group, permissions] in groups" :key="group" class="rounded-xs border border-gray-200 p-4">
          <h3 class="mb-2 text-sm font-semibold capitalize text-brand">{{ group.replace('_', ' ') }}</h3>
          <label v-for="permission in permissions" :key="permission.key" class="flex items-start gap-2 py-1 text-sm">
            <input
              v-model="selected"
              type="checkbox"
              :value="permission.key"
              :disabled="isSystem"
              class="mt-1 accent-brand"
            />
            <span>
              <span class="font-mono text-xs">{{ permission.key }}</span>
              <span class="block text-gray-500">{{ permission.description }}</span>
            </span>
          </label>
        </div>
      </div>
      <p v-if="errors.permissions" class="mt-2 text-sm text-red-600">{{ errors.permissions }}</p>
    </div>

    <div class="flex justify-end">
      <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" :disabled="saving || isSystem">
        <Icon name="check" />
        {{ saving ? 'Saving…' : 'Save role' }}
      </button>
    </div>
  </form>
</template>
