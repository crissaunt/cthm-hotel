<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, logout, session } from '@/lib/session'
import { loadProperties, selectProperty, workingProperty } from '@/lib/properties'
import { api, errorMessage } from '@/lib/api'
import type { ConfigSchema } from '@/types'
import Icon from '@/components/Icon.vue'

interface NavItem {
  to: string
  label: string
  icon: IconName
  permission: string | null
}

const nav: NavItem[] = [
  { to: '/hotel', label: 'Dashboard', icon: 'house', permission: null },
  { to: '/front-desk', label: 'Front desk', icon: 'door-open', permission: 'front_desk.view' },
  { to: '/housekeeping', label: 'Housekeeping', icon: 'broom', permission: 'housekeeping.view' },
  { to: '/food-and-beverage', label: 'Food & beverage', icon: 'utensils', permission: 'fb.view' },
  { to: '/hotel/config', label: 'Configuration', icon: 'gear', permission: 'config.view' },
  { to: '/hotel/staff', label: 'Staff', icon: 'users', permission: 'staff.view' },
  { to: '/hotel/audit-log', label: 'Audit log', icon: 'clipboard-list', permission: 'audit.view' },
]

const groupIcons: Record<string, IconName> = {
  Rooms: 'bed',
  Rates: 'tags',
  Distribution: 'share-nodes',
  Finance: 'money-bill-wave',
  Guests: 'crown',
}

const router = useRouter()
const items = computed(() => nav.filter((item) => item.permission === null || can(item.permission)))
const configResources = ref<ConfigSchema[]>([])
const configGroups = computed(() => {
  const map = new Map<string, ConfigSchema[]>()
  for (const resource of configResources.value) {
    const list = map.get(resource.group) ?? []
    list.push(resource)
    map.set(resource.group, list)
  }
  return [...map.entries()]
})
const current = computed(() => workingProperty.list.find((p) => p.id === workingProperty.id) ?? null)
const isSystemStaff = computed(() => can('properties.access_all'))
const error = ref('')
const menuOpen = ref(false)

const initials = computed(() =>
  (session.user?.name ?? '')
    .split(' ')
    .map((part) => part.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase(),
)

onMounted(async () => {
  try {
    await loadProperties()
    if (can('config.view')) {
      configResources.value = (await api.get<{ data: ConfigSchema[] }>('/config/resources')).data.data
    }
  } catch (e) {
    error.value = errorMessage(e)
  }
})

async function signOut() {
  await logout()
  await router.push('/login')
}
</script>

<template>
  <div class="flex min-h-screen flex-col bg-white md:flex-row">
    <aside class="border-r border-brand-line bg-white text-ink md:sticky md:top-0 md:flex md:h-screen md:w-64 md:shrink-0 md:flex-col">
      <RouterLink to="/hotel" class="block px-6 pb-6 pt-8">
        <span class="block font-display text-2xl font-semibold tracking-tight text-brand">cthm-hotel</span>
      </RouterLink>

      <nav class="flex gap-1 overflow-x-auto px-3 pb-3 md:flex-none md:flex-col md:overflow-visible md:pb-0">
        <RouterLink
          v-for="item in items"
          :key="item.to"
          :to="item.to"
          class="flex items-center gap-3 whitespace-nowrap rounded-full px-4 py-2 text-sm text-ink/75 transition hover:bg-brand-soft hover:text-brand"
          exact-active-class="bg-brand font-semibold text-white hover:bg-brand hover:text-white"
          :active-class="item.to === '/hotel' ? '' : 'bg-brand font-semibold text-white hover:bg-brand hover:text-white'"
        >
          <Icon :name="item.icon" class="w-5 text-center" />
          {{ item.label }}
        </RouterLink>
      </nav>

      <div v-if="configGroups.length" class="hidden min-h-0 overflow-y-auto px-3 pb-4 md:block md:flex-1">
        <section v-for="[group, resources] in configGroups" :key="group" class="mt-4">
          <p class="flex items-center gap-2 px-4 pb-1 text-xs font-medium text-muted">
            <Icon :name="groupIcons[group] ?? 'gear'" class="text-brand" />
            {{ group }}
          </p>
          <RouterLink
            v-for="resource in resources"
            :key="resource.key"
            :to="`/hotel/config/${resource.key}`"
            class="block whitespace-nowrap rounded-full px-4 py-2 text-sm text-ink/75 transition hover:bg-brand-soft hover:text-brand"
            active-class="bg-brand font-semibold text-white hover:bg-brand hover:text-white"
          >
            {{ resource.label }}
          </RouterLink>
        </section>
      </div>

      <div v-if="isSystemStaff" class="hidden p-3 md:block">
        <RouterLink
          to="/admin"
          class="flex items-center gap-3 rounded-full px-4 py-2 text-sm text-ink/75 transition hover:bg-brand-soft hover:text-brand"
        >
          <Icon name="arrow-right-arrow-left" class="w-5 text-center" />
          System admin
        </RouterLink>
      </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="flex items-center gap-4 bg-brand px-6 py-3 text-white lg:px-10">
        <div
          v-if="workingProperty.list.length"
          class="flex min-w-0 items-center gap-2 rounded-full bg-white/10 px-4 py-2"
        >
          <Icon name="building" />
          <select
            v-if="workingProperty.list.length > 1"
            :value="workingProperty.id ?? undefined"
            class="min-w-0 truncate bg-transparent text-sm font-medium text-white focus:outline-none [&>option]:text-ink"
            aria-label="Hotel"
            @change="selectProperty(Number(($event.target as HTMLSelectElement).value))"
          >
            <option v-for="p in workingProperty.list" :key="p.id" :value="p.id">{{ p.property_name }}</option>
          </select>
          <span v-else class="truncate text-sm font-medium">{{ current?.property_name }}</span>
        </div>

        <div class="relative ml-auto">
          <button
            type="button"
            class="flex items-center gap-3 rounded-full py-1 pl-1 pr-3 transition hover:bg-white/10"
            @click="menuOpen = !menuOpen"
          >
            <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-sm font-semibold text-brand">
              {{ initials }}
            </span>
            <span class="hidden text-sm font-medium sm:block">{{ session.user?.name }}</span>
          </button>
          <div
            v-if="menuOpen"
            class="absolute right-0 z-30 mt-2 w-60 overflow-hidden rounded-sm bg-white text-ink shadow-lg ring-1 ring-brand-line"
          >
            <div class="border-b border-brand-line px-4 py-3">
              <p class="text-sm font-medium">{{ session.user?.name }}</p>
              <p class="truncate text-xs text-muted">{{ session.user?.email }}</p>
            </div>
            <RouterLink
              v-if="isSystemStaff"
              to="/admin"
              class="flex items-center gap-2 px-4 py-2 text-sm hover:bg-brand-soft md:hidden"
            >
              <Icon name="arrow-right-arrow-left" /> System admin
            </RouterLink>
            <button
              type="button"
              class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm text-red-700 hover:bg-red-50"
              @click="signOut"
            >
              <Icon name="right-from-bracket" /> Sign out
            </button>
          </div>
        </div>
      </header>

      <main class="flex-1 bg-white px-6 py-8 lg:px-10">
        <div class="mx-auto max-w-6xl">
          <p v-if="error" class="mb-4 rounded-xs bg-red-50 p-3 text-sm text-red-700">{{ error }}</p>

          <div
            v-if="workingProperty.loaded && !workingProperty.list.length"
            class="max-w-md rounded-sm bg-white p-10 text-center ring-1 ring-brand-line"
          >
            <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand">
              <Icon name="hotel" />
            </span>
            <h1 class="mt-4 text-xl font-semibold text-ink">No hotel assigned yet</h1>
            <p class="mt-1 text-sm text-muted">Ask the system administrator to give your account access to a hotel.</p>
          </div>

          <RouterView v-else-if="workingProperty.loaded" :key="workingProperty.id ?? 0" />
          <p v-else class="text-sm text-muted">Loading…</p>
        </div>
      </main>
    </div>
  </div>
</template>
