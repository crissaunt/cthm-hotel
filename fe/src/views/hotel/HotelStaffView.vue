<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can, session } from '@/lib/session'
import { workingProperty } from '@/lib/properties'
import type { Role, User } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const btn =
  'inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50'
const btnPrimary = `${btn} bg-brand text-white hover:bg-brand-dark`
const btnOutline = `${btn} border border-brand text-brand hover:bg-brand-soft`
const inputClass =
  'w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30'
const labelClass = 'mb-1 block text-sm font-medium text-gray-700'

const staff = ref<User[]>([])
const roles = ref<Role[]>([])
const search = ref('')
const loading = ref(true)
const error = ref('')
const notice = ref('')
const canManage = computed(() => can('staff.manage'))
const base = computed(() => `/properties/${workingProperty.id}`)

const filtered = computed(() => {
  const term = search.value.trim().toLowerCase()
  return term
    ? staff.value.filter((u) => `${u.name} ${u.email} ${u.roles.join(' ')}`.toLowerCase().includes(term))
    : staff.value
})

const activeCount = computed(() => staff.value.filter((u) => u.is_active).length)

function isSystem(user: User): boolean {
  return user.permissions.includes('properties.access_all')
}

function isSelf(user: User): boolean {
  return user.id === session.user?.id
}

function initials(name: string): string {
  return name.split(' ').map((p) => p.charAt(0)).slice(0, 2).join('').toUpperCase()
}

async function load() {
  loading.value = true
  error.value = ''
  try {
    const [staffRes, rolesRes] = await Promise.all([
      api.get<{ data: User[] }>(`${base.value}/staff`),
      api.get<{ data: Role[] }>(`${base.value}/assignable-roles`),
    ])
    staff.value = staffRes.data.data
    roles.value = rolesRes.data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

onMounted(load)

// ---- Panel: add or edit staff ----
const panel = ref<'create' | 'edit' | null>(null)
const editing = ref<User | null>(null)
const errors = ref<Record<string, string>>({})
const panelError = ref('')
const saving = ref(false)
const form = reactive({
  name: '',
  email: '',
  password: '',
  password_confirmation: '',
  is_active: true,
  role_ids: [] as number[],
})
const passwords = reactive({ password: '', password_confirmation: '' })

function openCreate() {
  Object.assign(form, { name: '', email: '', password: '', password_confirmation: '', is_active: true, role_ids: [] })
  editing.value = null
  errors.value = {}
  panelError.value = ''
  panel.value = 'create'
}

function openEdit(user: User) {
  const assignable = roles.value.map((r) => r.id)
  Object.assign(form, {
    name: user.name,
    email: user.email,
    is_active: user.is_active,
    role_ids: user.role_ids.filter((id) => assignable.includes(id)),
  })
  Object.assign(passwords, { password: '', password_confirmation: '' })
  editing.value = user
  errors.value = {}
  panelError.value = ''
  panel.value = 'edit'
}

function closePanel() {
  panel.value = null
}

function toggleRole(id: number) {
  form.role_ids = form.role_ids.includes(id) ? form.role_ids.filter((r) => r !== id) : [...form.role_ids, id]
}

function otherRoles(user: User): string[] {
  const names = roles.value.map((r) => r.name)
  return user.roles.filter((name) => !names.includes(name))
}

async function run(action: () => Promise<unknown>, success: string, close = true) {
  saving.value = true
  errors.value = {}
  panelError.value = ''
  try {
    await action()
    notice.value = success
    if (close) closePanel()
    await load()
    if (!close && editing.value) {
      editing.value = staff.value.find((u) => u.id === editing.value?.id) ?? null
    }
  } catch (e) {
    errors.value = fieldErrors(e)
    panelError.value = Object.keys(errors.value).length ? '' : errorMessage(e)
  } finally {
    saving.value = false
  }
}

function saveCreate() {
  return run(
    () => api.post(`${base.value}/staff`, {
      name: form.name,
      email: form.email,
      password: form.password,
      password_confirmation: form.password_confirmation,
      role_ids: form.role_ids,
    }),
    `${form.name} was added to the hotel.`,
  )
}

function saveEdit() {
  const user = editing.value
  if (!user) return
  return run(async () => {
    await api.patch(`${base.value}/staff/${user.id}`, { name: form.name, email: form.email, is_active: form.is_active })
    await api.put(`${base.value}/staff/${user.id}/roles`, { role_ids: form.role_ids })
  }, `${form.name} was updated.`)
}

function resetPassword() {
  const user = editing.value
  if (!user) return
  return run(async () => {
    await api.post(`${base.value}/staff/${user.id}/password`, { ...passwords })
    Object.assign(passwords, { password: '', password_confirmation: '' })
  }, `Password reset for ${user.name}. They were signed out everywhere.`, false)
}

async function removeAccess(user: User) {
  if (!confirm(`Remove ${user.name}'s access to this hotel? Their account is kept.`)) return
  error.value = ''
  notice.value = ''
  try {
    await api.delete(`${base.value}/staff/${user.id}`)
    notice.value = `${user.name} no longer has access to this hotel.`
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <PageHeader title="Staff" subtitle="People who can work in this hotel, and what they can do.">
    <template #actions>
      <button v-if="canManage" type="button" :class="btnPrimary" @click="openCreate">
        <Icon name="user-plus" /> Add staff
      </button>
    </template>
  </PageHeader>

  <Alert :message="error" />
  <Alert v-if="notice" :message="notice" tone="success" />

  <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
    <input v-model="search" type="search" placeholder="Search name, email or role" :class="[inputClass, 'max-w-xs']" />
    <p class="text-sm text-gray-500">{{ activeCount }} active · {{ staff.length }} total</p>
  </div>

  <div class="overflow-hidden rounded-sm bg-white ring-1 ring-gray-200">
    <p v-if="loading" class="px-6 py-8 text-sm text-gray-500">Loading…</p>
    <p v-else-if="!filtered.length" class="px-6 py-12 text-center text-sm text-gray-500">
      {{ search ? 'Nobody matches your search.' : 'No staff assigned to this hotel yet.' }}
    </p>
    <ul v-else class="divide-y divide-gray-100">
      <li v-for="user in filtered" :key="user.id" class="flex flex-wrap items-center gap-4 px-6 py-4">
        <span
          class="flex h-10 w-10 flex-shrink-0 items-center justify-center rounded-full text-sm font-semibold"
          :class="user.is_active ? 'bg-brand-soft text-brand' : 'bg-gray-100 text-gray-400'"
        >
          {{ initials(user.name) }}
        </span>

        <div class="min-w-0 flex-1">
          <p class="flex flex-wrap items-center gap-2 font-medium" :class="user.is_active ? 'text-gray-900' : 'text-gray-400'">
            {{ user.name }}
            <span v-if="isSelf(user)" class="rounded-full bg-gray-100 px-2 py-1 text-xs font-medium text-gray-600">You</span>
            <span v-if="!user.is_active" class="rounded-full bg-red-50 px-2 py-1 text-xs font-medium text-red-700">Inactive</span>
            <span v-if="isSystem(user)" class="rounded-full bg-gray-900 px-2 py-1 text-xs font-medium text-white">System admin</span>
          </p>
          <p class="truncate text-sm text-gray-500">{{ user.email }}</p>
        </div>

        <div class="flex flex-wrap gap-1 sm:w-64">
          <span
            v-for="role in user.roles"
            :key="role"
            class="inline-flex rounded-full bg-brand-soft px-2 py-1 text-xs font-medium text-brand"
          >
            {{ role }}
          </span>
          <span v-if="!user.roles.length" class="text-xs text-gray-400">No roles</span>
        </div>

        <div class="flex gap-1">
          <template v-if="canManage && !isSelf(user) && !isSystem(user)">
            <button type="button" class="rounded-xs px-2 py-2 text-brand hover:bg-brand-soft" title="Edit" @click="openEdit(user)">
              <Icon name="pen-to-square" />
            </button>
            <button type="button" class="rounded-xs px-2 py-2 text-red-600 hover:bg-red-50" title="Remove from hotel" @click="removeAccess(user)">
              <Icon name="user-slash" />
            </button>
          </template>
        </div>
      </li>
    </ul>
  </div>

  <!-- Slide-over -->
  <div v-if="panel" class="fixed inset-0 z-40 flex justify-end">
    <div class="absolute inset-0 bg-black/30" @click="closePanel" />
    <div class="relative flex h-full w-full max-w-lg flex-col bg-white shadow-2xl">
      <header class="flex items-center justify-between bg-brand px-6 py-4 text-white">
        <h2 class="font-semibold">{{ panel === 'create' ? 'Add staff' : `Edit ${editing?.name}` }}</h2>
        <button type="button" class="rounded-xs p-1 hover:bg-white/10" aria-label="Close" @click="closePanel">
          <Icon name="xmark" />
        </button>
      </header>

      <form
        id="staff-form"
        class="flex-1 space-y-6 overflow-y-auto px-6 py-6"
        @submit.prevent="panel === 'create' ? saveCreate() : saveEdit()"
      >
        <Alert :message="panelError" />

        <div>
          <label for="s-name" :class="labelClass">Full name <span class="text-red-600">*</span></label>
          <input id="s-name" v-model="form.name" required :class="inputClass" />
          <p v-if="errors.name" class="mt-1 text-sm text-red-600">{{ errors.name }}</p>
        </div>
        <div>
          <label for="s-email" :class="labelClass">Email <span class="text-red-600">*</span></label>
          <input id="s-email" v-model="form.email" type="email" required :class="inputClass" />
          <p v-if="errors.email" class="mt-1 text-sm text-red-600">{{ errors.email }}</p>
        </div>

        <div v-if="panel === 'create'" class="grid gap-4 sm:grid-cols-2">
          <div>
            <label for="s-password" :class="labelClass">Password <span class="text-red-600">*</span></label>
            <input id="s-password" v-model="form.password" type="password" autocomplete="new-password" required :class="inputClass" />
            <p v-if="errors.password" class="mt-1 text-sm text-red-600">{{ errors.password }}</p>
          </div>
          <div>
            <label for="s-password2" :class="labelClass">Confirm password <span class="text-red-600">*</span></label>
            <input id="s-password2" v-model="form.password_confirmation" type="password" autocomplete="new-password" required :class="inputClass" />
          </div>
        </div>

        <label v-else class="flex items-center gap-2 text-sm text-gray-700">
          <input v-model="form.is_active" type="checkbox" class="h-4 w-4 accent-brand" />
          Account is active <span class="text-gray-400">(turning this off signs them out)</span>
        </label>

        <div>
          <p :class="labelClass">Roles</p>
          <div class="space-y-2">
            <button
              v-for="role in roles"
              :key="role.id"
              type="button"
              class="flex w-full items-start gap-3 rounded-xs border p-3 text-left text-sm transition"
              :class="form.role_ids.includes(role.id) ? 'border-brand bg-brand-soft' : 'border-gray-200 hover:border-brand'"
              @click="toggleRole(role.id)"
            >
              <span
                class="mt-1 flex h-4 w-4 flex-shrink-0 items-center justify-center rounded border text-[10px]"
                :class="form.role_ids.includes(role.id) ? 'border-brand bg-brand text-white' : 'border-gray-300'"
              >
                <Icon v-if="form.role_ids.includes(role.id)" name="check" />
              </span>
              <span>
                <span class="font-medium text-gray-900">{{ role.name }}</span>
                <span v-if="role.description" class="block text-gray-500">{{ role.description }}</span>
              </span>
            </button>
            <p v-if="!roles.length" class="text-sm text-gray-500">There are no roles you can assign.</p>
          </div>
          <p v-if="errors.role_ids || errors['role_ids.0']" class="mt-1 text-sm text-red-600">{{ errors.role_ids || errors['role_ids.0'] }}</p>
          <p v-if="editing && otherRoles(editing).length" class="mt-2 text-xs text-gray-500">
            Also has {{ otherRoles(editing).join(', ') }}, which only the system administrator can change.
          </p>
        </div>
      </form>

      <section v-if="panel === 'edit'" class="border-t border-gray-200 px-6 py-6">
        <h3 class="mb-3 flex items-center gap-2 text-sm font-semibold text-gray-900">
          <Icon name="key" class="text-brand" /> Reset password
        </h3>
        <form class="grid gap-3 sm:grid-cols-[1fr_1fr_auto]" @submit.prevent="resetPassword">
          <input v-model="passwords.password" type="password" placeholder="New password" autocomplete="new-password" required :class="inputClass" />
          <input v-model="passwords.password_confirmation" type="password" placeholder="Confirm" autocomplete="new-password" required :class="inputClass" />
          <button type="submit" :class="btnOutline" :disabled="saving">Reset</button>
        </form>
        <p v-if="errors.password && panel === 'edit'" class="mt-1 text-sm text-red-600">{{ errors.password }}</p>
      </section>

      <footer class="flex justify-end gap-2 border-t border-gray-200 px-6 py-4">
        <button type="button" :class="btnOutline" @click="closePanel">Cancel</button>
        <button type="submit" form="staff-form" :class="btnPrimary" :disabled="saving">
          <Icon name="check" /> {{ saving ? 'Saving…' : panel === 'create' ? 'Add to hotel' : 'Save changes' }}
        </button>
      </footer>
    </div>
  </div>
</template>
