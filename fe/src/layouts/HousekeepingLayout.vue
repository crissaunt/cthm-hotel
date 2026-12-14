<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { can, logout, session } from '@/lib/session'
import { loadProperties, selectProperty, workingProperty } from '@/lib/properties'
import { errorMessage } from '@/lib/api'
import { housekeepingModules } from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'

interface NavEntry {
  to: string
  label: string
  icon: IconName
}

const router = useRouter()
const error = ref('')
const menuOpen = ref(false)

const navItems: NavEntry[] = [
  { to: '/housekeeping', label: 'Room Board', icon: 'broom' },
  ...housekeepingModules.map((module) => ({ to: `/housekeeping/${module.path}`, label: module.label, icon: module.icon })),
]

// Other portals this user can open, shown at the foot of the rail.
const portals = computed(() =>
  [
    { to: '/front-desk', label: 'Front desk', icon: 'door-open' as IconName, permission: 'front_desk.view' },
    { to: '/hotel', label: 'Hotel portal', icon: 'hotel' as IconName, permission: 'hotel_portal.view' },
  ].filter((portal) => can(portal.permission)),
)

// Same rail as the front desk: 5rem of icons that opens over the page on hover or keyboard focus.
const label =
  'truncate transition-[opacity,translate] duration-200 ease-out motion-reduce:transition-none md:-translate-x-1 md:opacity-0 md:group-hover:translate-x-0 md:group-hover:opacity-100 md:group-hover:delay-150 md:group-focus-within:translate-x-0 md:group-focus-within:opacity-100'
const brandLabel = label.replace('truncate ', '')
const link =
  'flex h-9 shrink-0 items-center gap-3 rounded-sm pl-2 pr-3 text-sm text-ink/70 transition-colors duration-150 hover:bg-brand-soft hover:text-brand'
const iconBox = 'flex h-9 w-10 shrink-0 items-center justify-center'

const current = computed(() => workingProperty.list.find((p) => p.id === workingProperty.id) ?? null)
const roleLabel = computed(() => (can('housekeeping.supervise') ? 'Supervisor' : can('housekeeping.update') ? 'Housekeeping' : 'View only'))
const initials = computed(() =>
  (session.user?.name ?? '')
    .split(' ')
    .map((part) => part.charAt(0))
    .slice(0, 2)
    .join('')
    .toUpperCase(),
)
const businessDateLabel = computed(() => {
  const iso = current.value?.business_date
  if (!iso) return 'Not set'
  return new Date(`${iso}T00:00:00`).toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })
})

onMounted(async () => {
  try {
    await loadProperties()
  } catch (e) {
    error.value = errorMessage(e)
  }
})

function leaveRail(event: MouseEvent) {
  ;(event.currentTarget as HTMLElement | null)?.blur()
}

function onPropertyChange(event: Event) {
  selectProperty(Number((event.target as HTMLSelectElement).value))
}

async function signOut() {
  await logout()
  await router.push('/login')
}
</script>

<template>
  <div class="flex min-h-screen flex-col bg-white md:flex-row">
    <aside class="group border-b border-brand-line bg-white text-ink print:hidden md:sticky md:top-0 md:z-30 md:h-screen md:w-20 md:shrink-0 md:border-b-0">
      <div
        class="flex flex-col bg-white md:absolute md:inset-y-0 md:left-0 md:w-20 md:overflow-hidden md:border-r md:border-brand-line md:transition-[width,box-shadow] md:duration-300 md:ease-[cubic-bezier(0.22,1,0.36,1)] motion-reduce:transition-none md:group-hover:w-64 md:group-hover:delay-100 md:group-hover:shadow-[12px_0_32px_-16px_rgba(53,0,75,0.35)] md:group-focus-within:w-64 md:group-focus-within:shadow-[12px_0_32px_-16px_rgba(53,0,75,0.35)]"
      >
        <div class="flex h-16 shrink-0 items-center border-b border-white/10 bg-brand px-3">
          <RouterLink to="/housekeeping" class="flex min-w-0 items-center gap-3 rounded-sm px-2" :title="current?.property_name ?? 'Housekeeping'" @click="leaveRail">
            <img src="/cthm_seal.svg" alt="" class="h-10 w-10 shrink-0 object-contain" />
            <span :class="`${brandLabel} line-clamp-2 min-w-0 break-words font-display text-lg leading-tight font-semibold tracking-tight text-white`">{{ current?.property_name ?? 'Housekeeping' }}</span>
          </RouterLink>
        </div>

        <nav
          aria-label="Housekeeping"
          class="flex gap-1 overflow-x-auto px-3 pb-3 [scrollbar-width:none] md:flex-1 md:flex-col md:gap-1 md:overflow-x-hidden md:overflow-y-auto md:pt-3"
        >
          <RouterLink
            v-for="item in navItems"
            :key="item.to"
            :to="item.to"
            :class="link"
            exact-active-class="!bg-brand font-medium !text-white"
            @click="leaveRail"
          >
            <span :class="iconBox"><Icon :name="item.icon" /></span>
            <span :class="label">{{ item.label }}</span>
          </RouterLink>
        </nav>

        <div v-if="portals.length" class="hidden shrink-0 space-y-1 border-t border-brand-line px-3 py-3 md:block">
          <RouterLink v-for="portal in portals" :key="portal.to" :to="portal.to" :class="link" @click="leaveRail">
            <span :class="iconBox"><Icon :name="portal.icon" /></span>
            <span :class="label">{{ portal.label }}</span>
          </RouterLink>
        </div>
      </div>
    </aside>

    <div class="flex min-w-0 flex-1 flex-col">
      <header class="flex h-16 shrink-0 items-center justify-between gap-4 border-b border-white/10 bg-brand px-4 text-white print:hidden md:px-6">
        <div class="flex min-w-0 items-center gap-3">
          <Icon name="broom" class="text-white/70" />
          <p class="truncate text-sm font-semibold">Housekeeping</p>
          <select
            v-if="workingProperty.list.length > 1"
            :value="workingProperty.id ?? undefined"
            aria-label="Hotel"
            class="rounded-xs bg-white/10 px-2 py-1 text-sm text-white ring-1 ring-white/20 focus:outline-none"
            @change="onPropertyChange"
          >
            <option v-for="property in workingProperty.list" :key="property.id" :value="property.id" class="text-ink">{{ property.property_name }}</option>
          </select>
        </div>

        <div class="flex items-center gap-4">
          <p class="hidden text-sm font-semibold whitespace-nowrap lg:block">{{ businessDateLabel }}</p>
          <div class="relative">
            <button
              type="button"
              class="flex items-center gap-3 rounded-full py-1 pl-1 pr-3 transition hover:bg-white/10"
              :aria-expanded="menuOpen"
              @click="menuOpen = !menuOpen"
            >
              <span class="flex h-9 w-9 items-center justify-center rounded-full bg-white text-sm font-semibold text-brand">{{ initials }}</span>
              <span class="hidden text-left sm:block">
                <span class="block text-sm font-medium leading-tight">{{ session.user?.name }}</span>
                <span class="block text-xs leading-tight text-white/60">{{ roleLabel }}</span>
              </span>
              <Icon name="chevron-down" class="text-xs text-white/70 transition-transform" :class="{ 'rotate-180': menuOpen }" />
            </button>
            <div v-if="menuOpen" class="absolute right-0 z-40 mt-2 w-60 overflow-hidden rounded-sm bg-white text-ink shadow-lg ring-1 ring-brand-line">
              <div class="border-b border-brand-line px-4 py-3">
                <p class="text-sm font-medium">{{ session.user?.name }}</p>
                <p class="truncate text-xs text-muted">{{ session.user?.email }}</p>
              </div>
              <button type="button" class="flex w-full items-center gap-2 px-4 py-2 text-left text-sm text-red-700 hover:bg-red-50" @click="signOut">
                <Icon name="right-from-bracket" /> Sign out
              </button>
            </div>
          </div>
        </div>
      </header>

      <main class="flex-1 bg-gray-50 p-4 md:p-6 print:bg-white print:p-0">
        <p v-if="error" class="mb-4 rounded-xs bg-red-50 p-3 text-sm text-red-700">{{ error }}</p>

        <div v-if="workingProperty.loaded && !workingProperty.list.length" class="max-w-md rounded-sm bg-white p-6 text-center ring-1 ring-brand-line">
          <span class="mx-auto flex h-12 w-12 items-center justify-center rounded-full bg-brand-soft text-brand"><Icon name="hotel" /></span>
          <h1 class="mt-4 text-xl font-semibold text-ink">No hotel assigned yet</h1>
          <p class="mt-1 text-sm text-muted">Ask your hotel admin to give your account access to a hotel.</p>
        </div>

        <RouterView v-else-if="workingProperty.loaded" :key="workingProperty.id ?? 0" />
        <p v-else class="text-sm text-muted">Loading…</p>
      </main>
    </div>
  </div>
</template>
