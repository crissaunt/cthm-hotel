<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, session } from '@/lib/session'
import PageHeader from '@/components/PageHeader.vue'
import Icon from '@/components/Icon.vue'

interface Tile {
  to: string
  label: string
  icon: IconName
  text: string
  permission: string
}

const tiles: Tile[] = [
  { to: '/admin/properties', label: 'Properties', icon: 'building', text: 'Hotels and rentals you can work in', permission: 'properties.view' },
  { to: '/admin/config', label: 'Hotel configuration', icon: 'gear', text: 'Rooms, rates, policies and codes', permission: 'config.view' },
  { to: '/admin/business-date', label: 'Business date', icon: 'calendar-day', text: 'See and advance the operational date', permission: 'business_date.view' },
  { to: '/admin/users', label: 'Users', icon: 'users', text: 'Staff accounts, roles and property access', permission: 'users.view' },
  { to: '/admin/roles', label: 'Roles', icon: 'shield-halved', text: 'Permissions grouped into roles', permission: 'roles.view' },
  { to: '/admin/role-profiles', label: 'Role profiles', icon: 'layer-group', text: 'Job positions that bundle roles', permission: 'roles.view' },
  { to: '/admin/audit-log', label: 'Audit log', icon: 'clipboard-list', text: 'Who did what, and when', permission: 'audit.view' },
]

const visible = computed(() => tiles.filter((tile) => can(tile.permission)))
</script>

<template>
  <PageHeader title="Dashboard" :subtitle="`Welcome back, ${session.user?.name ?? ''}`" />

  <div v-if="visible.length" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
    <RouterLink
      v-for="tile in visible"
      :key="tile.to"
      :to="tile.to"
      class="rounded-xs bg-white ring-1 ring-gray-200 p-6 group flex items-center gap-4 p-6 transition hover:-translate-y-0.5 hover:border-brand"
    >
      <span class="flex h-11 w-11 flex-shrink-0 items-center justify-center rounded-sm bg-brand text-white">
        <Icon :name="tile.icon" />
      </span>
      <span class="min-w-0 flex-1">
        <span class="block font-semibold text-ink">{{ tile.label }}</span>
        <span class="block truncate text-sm text-muted">{{ tile.text }}</span>
      </span>
      <Icon name="chevron-right" class="text-muted transition group-hover:translate-x-0.5 group-hover:text-brand" />
    </RouterLink>
  </div>
  <p v-else class="rounded-xs bg-white ring-1 ring-gray-200 p-6 p-6 text-sm text-muted">
    Your account has no permissions yet. Ask an administrator to assign you a role.
  </p>
</template>
