<script setup lang="ts">
import { onMounted, reactive, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'
import type { PageMeta, User } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const users = ref<User[]>([])
const meta = ref<PageMeta>({ current_page: 1, last_page: 1, total: 0 })
const search = ref('')
const page = ref(1)
const error = ref('')
const loading = ref(true)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get('/users', {
      params: { search: search.value || undefined, page: page.value },
    })
    users.value = data.data
    meta.value = data.meta
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

let searchTimer: ReturnType<typeof setTimeout> | undefined
watch(search, () => {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    page.value = 1
    load()
  }, 300)
})

function goTo(target: number) {
  page.value = target
  load()
}

// Create-account panel
const showCreate = ref(false)
const createError = ref('')
const createErrors = ref<Record<string, string>>({})
const creating = ref(false)
const createForm = reactive({
  name: '',
  email: '',
  password: '',
  password_confirmation: '',
  is_active: true,
})

function resetCreateForm() {
  Object.assign(createForm, { name: '', email: '', password: '', password_confirmation: '', is_active: true })
  createErrors.value = {}
  createError.value = ''
}

async function createUser() {
  creating.value = true
  createErrors.value = {}
  createError.value = ''
  try {
    await api.post('/users', { ...createForm })
    resetCreateForm()
    showCreate.value = false
    await load()
  } catch (e) {
    createErrors.value = fieldErrors(e)
    createError.value = errorMessage(e)
  } finally {
    creating.value = false
  }
}

onMounted(load)
</script>

<template>
  <PageHeader title="Users" subtitle="Staff accounts. Deactivate rather than delete to keep history.">
    <template #actions>
      <button
        v-if="can('users.manage')"
        type="button"
        class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark"
        @click="showCreate = !showCreate"
      >
        <Icon name="plus" />
        New user
      </button>
    </template>
  </PageHeader>

  <div v-if="showCreate" class="rounded-xs bg-white ring-1 ring-gray-200 p-6 mb-6 space-y-4">
    <h2 class="font-semibold text-brand">Create account</h2>
    <Alert :message="createError" />
    <form class="grid gap-4 md:grid-cols-2" @submit.prevent="createUser">
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="new-name">Name</label>
        <input id="new-name" v-model="createForm.name" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="createErrors.name" class="mt-1 text-sm text-red-600">{{ createErrors.name }}</p>
      </div>
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="new-email">Email</label>
        <input id="new-email" v-model="createForm.email" type="email" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="createErrors.email" class="mt-1 text-sm text-red-600">{{ createErrors.email }}</p>
      </div>
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="new-password">Password</label>
        <input id="new-password" v-model="createForm.password" type="password" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
        <p v-if="createErrors.password" class="mt-1 text-sm text-red-600">{{ createErrors.password }}</p>
      </div>
      <div>
        <label class="mb-1 block text-sm font-medium text-gray-700" for="new-password-confirm">Confirm password</label>
        <input id="new-password-confirm" v-model="createForm.password_confirmation" type="password" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
      </div>
      <label class="flex items-center gap-2 text-sm md:col-span-2">
        <input v-model="createForm.is_active" type="checkbox" class="accent-brand" />
        Account is active
      </label>
      <div class="flex justify-end gap-2 md:col-span-2">
        <button type="button" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" @click="showCreate = false">Cancel</button>
        <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark" :disabled="creating">
          {{ creating ? 'Creating…' : 'Create user' }}
        </button>
      </div>
    </form>
  </div>

  <div class="mb-4">
    <input v-model="search" type="search" placeholder="Search name or email" class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30 max-w-sm" />
  </div>

  <Alert :message="error" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
      <thead class="bg-gray-50">
        <tr>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Name</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Email</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Roles</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Status</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><span class="sr-only">Actions</span></th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 bg-white">
        <tr v-if="loading">
          <td class="px-4 py-3 text-sm text-gray-700" colspan="5">Loading…</td>
        </tr>
        <tr v-else-if="!users.length">
          <td class="px-4 py-3 text-sm text-gray-700 text-gray-500" colspan="5">No users found.</td>
        </tr>
        <tr v-for="u in users" :key="u.id">
          <td class="px-4 py-3 text-sm text-gray-700 font-medium text-gray-900">{{ u.name }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ u.email }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">
            <span v-for="role in u.roles" :key="role" class="mr-1 inline-flex items-center rounded-full bg-brand-soft px-2 py-1 text-xs font-medium text-brand">{{ role }}</span>
            <span v-if="!u.roles.length" class="text-gray-400">None</span>
          </td>
          <td class="px-4 py-3 text-sm text-gray-700">
            <span v-if="u.is_active" class="text-green-700">Active</span>
            <span v-else class="text-red-600">Inactive</span>
          </td>
          <td class="px-4 py-3 text-sm text-gray-700 text-right">
            <RouterLink :to="`/admin/users/${u.id}`" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 text-brand hover:bg-brand-soft">Manage</RouterLink>
          </td>
        </tr>
      </tbody>
    </table>
  </div>

  <div class="mt-4 flex items-center justify-between text-sm text-gray-600">
    <span>{{ meta.total }} users</span>
    <div class="flex items-center gap-2">
      <button class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" :disabled="meta.current_page <= 1" @click="goTo(meta.current_page - 1)">
        <Icon name="chevron-left" /> Previous
      </button>
      <span>Page {{ meta.current_page }} of {{ meta.last_page }}</span>
      <button class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 border border-brand text-brand hover:bg-brand-soft" :disabled="meta.current_page >= meta.last_page" @click="goTo(meta.current_page + 1)">
        Next <Icon name="chevron-right" />
      </button>
    </div>
  </div>
</template>
