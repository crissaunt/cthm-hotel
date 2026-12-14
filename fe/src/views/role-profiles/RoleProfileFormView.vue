<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import type { Role, RoleProfile } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const route = useRoute()
const router = useRouter()
const id = computed(() => (route.params.id ? Number(route.params.id) : null))
const isEdit = computed(() => id.value !== null)

const form = reactive({ name: '', description: '' })
const roles = ref<Role[]>([])
const selectedRoleIds = ref<number[]>([])
const errors = ref<Record<string, string>>({})
const error = ref('')
const saving = ref(false)

onMounted(async () => {
  try {
    const { data } = await api.get<{ data: Role[] }>('/roles')
    roles.value = data.data

    if (isEdit.value) {
      const { data: profileData } = await api.get<{ data: RoleProfile }>(`/role-profiles/${id.value}`)
      form.name = profileData.data.name
      form.description = profileData.data.description ?? ''
      // Profiles return role names; map them back to IDs for the checkboxes.
      selectedRoleIds.value = roles.value
        .filter((role) => profileData.data.roles.includes(role.name))
        .map((role) => role.id)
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
    role_ids: selectedRoleIds.value,
  }
  try {
    if (isEdit.value) {
      await api.patch(`/role-profiles/${id.value}`, payload)
    } else {
      await api.post('/role-profiles', payload)
    }
    await router.push('/admin/role-profiles')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <PageHeader :title="isEdit ? 'Edit role profile' : 'New role profile'" subtitle="A job position and the roles it includes">
    <template #actions>
      <RouterLink to="/admin/role-profiles" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft">Cancel</RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />

  <form class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-6" @submit.prevent="submit">
    <div class="grid gap-4 md:grid-cols-2">
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="profile-name">Name</label>
        <input id="profile-name" v-model="form.name" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
      </div>
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="profile-description">Description</label>
        <input id="profile-description" v-model="form.description" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </div>
    </div>

    <div>
      <h2 class="mb-3 font-semibold text-brand">Roles</h2>
      <div class="grid gap-2 sm:grid-cols-2">
        <label v-for="role in roles" :key="role.id" class="flex items-start gap-2 rounded-xs border border-gray-200 p-3 text-sm">
          <input v-model="selectedRoleIds" type="checkbox" :value="role.id" class="mt-1 accent-brand" />
          <span>
            <span class="font-medium">{{ role.name }}</span>
            <span v-if="role.description" class="block text-gray-500">{{ role.description }}</span>
          </span>
        </label>
      </div>
    </div>

    <div class="flex justify-end">
      <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" :disabled="saving">
        <Icon name="check" />
        {{ saving ? 'Saving…' : 'Save profile' }}
      </button>
    </div>
  </form>
</template>
