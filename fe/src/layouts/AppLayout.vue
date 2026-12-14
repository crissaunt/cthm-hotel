<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, logout, session } from '@/lib/session'
import Icon from '@/components/Icon.vue'

interface NavItem {
  to: string
  label: string
  icon: IconName
  permission: string | null
}

const nav: NavItem[] = [
  { to: '/admin', label: 'Dashboard', icon: 'house', permission: null },
  { to: '/admin/properties', label: 'Properties', icon: 'building', permission: 'properties.view' },
  { to: '/admin/config', label: 'Hotel configuration', icon: 'gear', permission: 'config.view' },
  { to: '/admin/business-date', label: 'Business date', icon: 'calendar-day', permission: 'business_date.view' },
  { to: '/admin/users', label: 'Users', icon: 'users', permission: 'users.view' },
  { to: '/admin/roles', label: 'Roles', icon: 'shield-halved', permission: 'roles.view' },
  { to: '/admin/role-profiles', label: 'Role profiles', icon: 'layer-group', permission: 'roles.view' },
  { to: '/admin/audit-log', label: 'Audit log', icon: 'clipboard-list', permission: 'audit.view' },
]

const router = useRouter()
const items = computed(() => nav.filter((item) => item.permission === null || can(item.permission)))
const initials = computed(() =>
  (session.user?.name ?? '')
    .split(' ')
    .map((part) => part.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase(),
)

async function signOut() {
  await logout()
  await router.push('/login')
}
</script>

<template>
  <div class="flex min-h-screen flex-col md:flex-row">
    <aside class="bg-brand text-white md:sticky md:top-0 md:flex md:h-screen md:w-64 md:flex-shrink-0 md:flex-col">
      <div class="px-6 pb-6 pt-8">
        <p class="font-display text-2xl font-semibold tracking-tight">cthm-hotel</p>
        <p class="mt-1 text-sm text-white/60">System administration</p>
      </div>

      <nav class="flex gap-1 overflow-x-auto px-3 pb-3 md:flex-1 md:flex-col md:overflow-visible md:pb-0">
        <RouterLink
          v-for="item in items"
          :key="item.to"
          :to="item.to"
          class="flex items-center gap-3 whitespace-nowrap rounded-full px-4 py-2 text-sm text-white/80 transition hover:bg-white/10 hover:text-white"
          exact-active-class="bg-white font-semibold text-brand hover:bg-white hover:text-brand"
          :active-class="item.to === '/admin' ? '' : 'bg-white font-semibold text-brand hover:bg-white hover:text-brand'"
        >
          <Icon :name="item.icon" class="w-5 text-center" />
          {{ item.label }}
        </RouterLink>
      </nav>

      <div class="hidden p-3 md:block">
        <RouterLink
          to="/hotel"
          class="flex items-center gap-3 rounded-full px-4 py-2 text-sm text-white/80 transition hover:bg-white/10 hover:text-white"
        >
          <Icon name="hotel" class="w-5 text-center" />
          Hotel portal
        </RouterLink>
      </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="flex items-center justify-between gap-4 bg-brand px-6 py-4 text-white lg:px-10">
        <div class="flex items-center gap-3">
          <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-sm font-semibold text-brand">
            {{ initials }}
          </span>
          <div class="leading-tight">
            <p class="text-sm font-medium">{{ session.user?.name }}</p>
            <p class="text-xs text-white/60">{{ session.user?.email }}</p>
          </div>
        </div>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-full border border-white/40 px-4 py-2 text-sm font-medium transition hover:bg-white hover:text-brand"
          @click="signOut"
        >
          <Icon name="right-from-bracket" />
          Sign out
        </button>
      </header>

      <main class="flex-1 bg-white px-6 py-8 lg:px-10">
        <div class="mx-auto max-w-6xl">
          <RouterView />
        </div>
      </main>
    </div>
  </div>
</template>
