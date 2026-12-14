<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can, session } from '@/lib/session'
import type { Property, Role, RoleProfile, User } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Alert from '@/components/Alert.vue'

const route = useRoute()
const userId = Number(route.params.id)

const user = ref<User | null>(null)
const roles = ref<Role[]>([])
const profiles = ref<RoleProfile[]>([])
const properties = ref<Property[]>([])
const loadError = ref('')
const notice = ref('')
const error = ref('')
const errors = ref<Record<string, string>>({})

const details = reactive({ name: '', email: '', is_active: true })
const passwords = reactive({ password: '', password_confirmation: '' })
const selectedRoleIds = ref<number[]>([])
const selectedPropertyIds = ref<number[]>([])
const profileId = ref<number | null>(null)

const isSelf = computed(() => user.value?.id === session.user?.id)
const canManage = computed(() => can('users.manage') && !isSelf.value)
const canAssign = computed(() => can('users.assign_roles') && !isSelf.value)

function fillFrom(u: User) {
  user.value = u
  details.name = u.name
  details.email = u.email
  details.is_active = u.is_active
  selectedRoleIds.value = [...u.role_ids]
  selectedPropertyIds.value = [...u.property_ids]
}

async function loadUser() {
  const { data } = await api.get(`/users/${userId}`)
  fillFrom(data.data)
}

async function loadOptions() {
  if (can('roles.view')) {
    roles.value = (await api.get('/roles')).data.data
    profiles.value = (await api.get('/role-profiles')).data.data
  }
  if (can('properties.view')) {
    properties.value = (await api.get('/properties')).data.data
  }
}

onMounted(async () => {
  try {
    await Promise.all([loadUser(), loadOptions()])
  } catch (e) {
    loadError.value = errorMessage(e)
  }
})

async function run(action: () => Promise<unknown>, success: string) {
  notice.value = ''
  error.value = ''
  errors.value = {}
  try {
    await action()
    await loadUser()
    notice.value = success
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errorMessage(e)
  }
}

const saveDetails = () =>
  run(() => api.patch(`/users/${userId}`, { ...details }), 'Details saved.')

const resetPassword = () =>
  run(async () => {
    await api.post(`/users/${userId}/password`, { ...passwords })
    passwords.password = ''
    passwords.password_confirmation = ''
  }, 'Password reset. All existing sessions were signed out.')

const saveRoles = () =>
  run(() => api.put(`/users/${userId}/roles`, { role_ids: selectedRoleIds.value }), 'Roles saved.')

const applyProfile = () => {
  if (profileId.value === null) return
  if (!confirm('Applying a profile replaces all current roles. Continue?')) return
  return run(
    () => api.post(`/users/${userId}/role-profile`, { role_profile_id: profileId.value }),
    'Role profile applied.',
  )
}

const saveProperties = () =>
  run(
    () => api.put(`/users/${userId}/properties`, { property_ids: selectedPropertyIds.value }),
    'Property access saved.',
  )

async function toggleActive() {
  if (!user.value) return
  const next = !user.value.is_active
  if (!confirm(next ? 'Reactivate this account?' : 'Deactivate this account? The user will be signed out everywhere.')) return
  details.is_active = next
  await run(() => api.patch(`/users/${userId}`, { is_active: next }), next ? 'Account reactivated.' : 'Account deactivated.')
}
</script>

<template>
  <PageHeader :title="user?.name ?? 'User'" :subtitle="user?.email">
    <template #actions>
      <RouterLink to="/admin/users" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft">Back to users</RouterLink>
    </template>
  </PageHeader>

  <Alert :message="loadError" />
  <Alert :message="error" />
  <Alert v-if="notice" :message="notice" tone="success" />
  <Alert v-if="isSelf" message="This is your own account. Other users must change your roles and property access." tone="success" />

  <div v-if="user" class="grid gap-6 xl:grid-cols-2">
    <!-- Details -->
    <section class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-4">
      <h2 class="font-semibold text-brand">Details</h2>
      <form class="space-y-4" @submit.prevent="saveDetails">
        <div>
          <label class="mb-1 block text-sm font-medium text-gray-700" for="d-name">Name</label>
          <input id="d-name" v-model="details.name" :disabled="!canManage" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
        </div>
        <div>
          <label class="mb-1 block text-sm font-medium text-gray-700" for="d-email">Email</label>
          <input id="d-email" v-model="details.email" type="email" :disabled="!canManage" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <p v-if="errors.email" class="mt-1 text-sm text-red-600">{{ errors.email }}</p>
        </div>
        <label class="flex items-center gap-2 text-sm">
          <input v-model="details.is_active" type="checkbox" :disabled="!canManage" class="accent-brand" />
          Account is active
        </label>
        <div class="flex flex-wrap justify-between gap-2">
          <button v-if="canManage" type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-red-600 text-white hover:bg-red-700" @click="toggleActive">
            {{ user.is_active ? 'Deactivate' : 'Reactivate' }}
          </button>
          <button v-if="canManage" type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">Save details</button>
        </div>
      </form>
    </section>

    <!-- Password -->
    <section v-if="canManage" class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-4">
      <h2 class="font-semibold text-brand">Reset password</h2>
      <form class="space-y-4" @submit.prevent="resetPassword">
        <div>
          <label class="mb-1 block text-sm font-medium text-gray-700" for="p-new">New password</label>
          <input id="p-new" v-model="passwords.password" type="password" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          <p v-if="errors.password" class="mt-1 text-sm text-red-600">{{ errors.password }}</p>
        </div>
        <div>
          <label class="mb-1 block text-sm font-medium text-gray-700" for="p-confirm">Confirm new password</label>
          <input id="p-confirm" v-model="passwords.password_confirmation" type="password" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        </div>
        <div class="flex justify-end">
          <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">Reset password</button>
        </div>
      </form>
    </section>

    <!-- Roles -->
    <section v-if="can('users.assign_roles')" class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-4">
      <h2 class="font-semibold text-brand">Roles</h2>
      <p v-if="!roles.length" class="text-sm text-gray-500">You need roles.view to see the role list.</p>
      <div v-else class="grid gap-2 sm:grid-cols-2">
        <label v-for="role in roles" :key="role.id" class="flex items-start gap-2 rounded-xs border border-gray-200 p-3 text-sm">
          <input v-model="selectedRoleIds" type="checkbox" :value="role.id" :disabled="!canAssign" class="mt-1 accent-brand" />
          <span>
            <span class="font-medium">{{ role.name }}</span>
            <span v-if="role.description" class="block text-gray-500">{{ role.description }}</span>
          </span>
        </label>
      </div>
      <div class="flex justify-end">
        <button v-if="canAssign && roles.length" type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" @click="saveRoles">Save roles</button>
      </div>

      <div v-if="canAssign && profiles.length" class="border-t border-gray-200 pt-4">
        <label class="mb-1 block text-sm font-medium text-gray-700" for="profile">Apply a role profile</label>
        <div class="flex gap-2">
          <select id="profile" v-model="profileId" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30">
            <option :value="null" disabled>Choose a profile</option>
            <option v-for="profile in profiles" :key="profile.id" :value="profile.id">{{ profile.name }}</option>
          </select>
          <button type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" :disabled="profileId === null" @click="applyProfile">Apply</button>
        </div>
        <p class="mt-1 text-xs text-gray-500">Applying a profile replaces the current roles.</p>
      </div>
    </section>

    <!-- Property access -->
    <section v-if="can('users.assign_roles')" class="rounded-xs bg-white ring-1 ring-gray-200 p-6 space-y-4">
      <h2 class="font-semibold text-brand">Property access</h2>
      <p v-if="!properties.length" class="text-sm text-gray-500">You need properties.view to see the property list.</p>
      <div v-else class="grid gap-2 sm:grid-cols-2">
        <label v-for="property in properties" :key="property.id" class="flex items-center gap-2 rounded-xs border border-gray-200 p-3 text-sm">
          <input v-model="selectedPropertyIds" type="checkbox" :value="property.id" :disabled="!canAssign" class="accent-brand" />
          {{ property.property_name }}
        </label>
      </div>
      <div class="flex justify-end">
        <button v-if="canAssign && properties.length" type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" @click="saveProperties">Save property access</button>
      </div>
    </section>
  </div>
</template>
