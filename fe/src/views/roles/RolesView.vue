<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import type { Role } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const roles = ref<Role[]>([])
const error = ref('')
const notice = ref('')

async function load() {
  try {
    const { data } = await api.get<{ data: Role[] }>('/roles')
    roles.value = data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function remove(role: Role) {
  if (!confirm(`Delete the role "${role.name}"?`)) return
  error.value = ''
  notice.value = ''
  try {
    await api.delete(`/roles/${role.id}`)
    notice.value = `Deleted ${role.name}.`
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(load)
</script>

<template>
  <PageHeader title="Roles" subtitle="Groups of permissions that are assigned to staff">
    <template #actions>
      <RouterLink v-if="can('roles.manage')" to="/admin/roles/new" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">
        <Icon name="plus" />
        New role
      </RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />
  <Alert v-if="notice" :message="notice" tone="success" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
      <thead class="bg-gray-50">
        <tr>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Name</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Description</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Permissions</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><span class="sr-only">Actions</span></th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 bg-white">
        <tr v-for="role in roles" :key="role.id">
          <td class="px-4 py-3 text-sm text-gray-700 font-medium text-gray-900">
            {{ role.name }}
            <span v-if="role.is_system" class="mr-1 inline-flex items-center rounded-full bg-brand-soft px-2 py-1 text-xs font-medium text-brand ml-2">System</span>
          </td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ role.description ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ role.permissions.length }}</td>
          <td class="px-4 py-3 text-sm text-gray-700 space-x-1 text-right">
            <RouterLink v-if="can('roles.manage') && !role.is_system" :to="`/admin/roles/${role.id}/edit`" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 text-brand hover:bg-brand-soft">
              <Icon name="pen-to-square" /> Edit
            </RouterLink>
            <button
              v-if="can('roles.manage') && !role.is_system"
              type="button"
              class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-red-600 text-white hover:bg-red-700"
              @click="remove(role)"
            >
              <Icon name="trash" /> Delete
            </button>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
