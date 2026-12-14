<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { can } from '@/lib/session'
import type { RoleProfile } from '@/types'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const profiles = ref<RoleProfile[]>([])
const error = ref('')

onMounted(async () => {
  try {
    const { data } = await api.get<{ data: RoleProfile[] }>('/role-profiles')
    profiles.value = data.data
  } catch (e) {
    error.value = errorMessage(e)
  }
})
</script>

<template>
  <PageHeader title="Role profiles" subtitle="Job positions that bundle roles. Apply one to a user to set their roles.">
    <template #actions>
      <RouterLink v-if="can('roles.manage')" to="/admin/role-profiles/new" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark">
        <Icon name="plus" />
        New profile
      </RouterLink>
    </template>
  </PageHeader>

  <Alert :message="error" />

  <div class="rounded-xs bg-white ring-1 ring-gray-200 overflow-x-auto">
    <table class="min-w-full divide-y divide-gray-200">
      <thead class="bg-gray-50">
        <tr>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Name</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Description</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500">Roles</th>
          <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500"><span class="sr-only">Actions</span></th>
        </tr>
      </thead>
      <tbody class="divide-y divide-gray-100 bg-white">
        <tr v-if="!profiles.length">
          <td class="px-4 py-3 text-sm text-gray-700 text-gray-500" colspan="4">No role profiles yet.</td>
        </tr>
        <tr v-for="profile in profiles" :key="profile.id">
          <td class="px-4 py-3 text-sm text-gray-700 font-medium text-gray-900">{{ profile.name }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">{{ profile.description ?? '—' }}</td>
          <td class="px-4 py-3 text-sm text-gray-700">
            <span v-for="role in profile.roles" :key="role" class="mr-1 inline-flex items-center rounded-full bg-brand-soft px-2 py-1 text-xs font-medium text-brand">{{ role }}</span>
          </td>
          <td class="px-4 py-3 text-sm text-gray-700 text-right">
            <RouterLink v-if="can('roles.manage')" :to="`/admin/role-profiles/${profile.id}/edit`" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 text-brand hover:bg-brand-soft">
              <Icon name="pen-to-square" /> Edit
            </RouterLink>
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>
