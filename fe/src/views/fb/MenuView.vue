<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { menuUrl, type MenuItem, type MenuList } from '@/lib/menu'
import { pesos } from '@/lib/restaurant-pos'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import MenuItemSidebar from '@/components/MenuItemSidebar.vue'

const list = ref<MenuList | null>(null)
const search = ref('')
const error = ref('')
const notice = ref('')
const sidebarOpen = ref(false)
const editing = ref<MenuItem | null>(null)
const togglingId = ref<number | null>(null)

const visibleItems = computed<MenuItem[]>(() => {
  const items = list.value?.items ?? []
  const term = search.value.trim().toLowerCase()
  if (!term) return items
  return items.filter((item) =>
    [item.name, item.outlet_name ?? 'All outlets', item.category_name].some((text) => text.toLowerCase().includes(term)),
  )
})

async function load() {
  error.value = ''
  try {
    await readPage<{ data: MenuList }>(menuUrl('items'), (body) => {
      list.value = body.data
    })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

function openNew() {
  editing.value = null
  notice.value = ''
  sidebarOpen.value = true
}

function openEdit(item: MenuItem) {
  editing.value = item
  notice.value = ''
  sidebarOpen.value = true
}

/** Puts a saved item in the list, adding it if it is new. */
function onSaved(saved: MenuItem) {
  sidebarOpen.value = false
  notice.value = `${saved.name} saved.`
  if (!list.value) return
  const index = list.value.items.findIndex((item) => item.id === saved.id)
  if (index === -1) {
    list.value.items.push(saved)
    list.value.items.sort((a, b) => a.name.localeCompare(b.name))
  } else {
    list.value.items[index] = saved
  }
  // Reload so the category and outlet names come from the server, as they would on a fresh visit.
  void load()
}

async function toggleAvailable(item: MenuItem) {
  togglingId.value = item.id
  error.value = ''
  notice.value = ''
  try {
    const { data } = await api.patch<{ data: MenuItem }>(menuUrl(`items/${item.id}`), { is_available: !item.is_available })
    const index = list.value?.items.findIndex((row) => row.id === item.id) ?? -1
    if (list.value && index !== -1) list.value.items[index] = data.data
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    togglingId.value = null
  }
}

/** Downloads the rows on screen as a CSV file. */
function exportCsv() {
  const header = ['Item', 'Outlet', 'Category', 'Station', 'Price', 'Available']
  const rows = visibleItems.value.map((item) => [
    item.name,
    item.outlet_name ?? 'All outlets',
    item.category_name,
    item.station,
    item.price.toFixed(2),
    item.is_available ? 'Yes' : 'No',
  ])
  const csv = [header, ...rows]
    .map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(','))
    .join('\r\n')
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = 'menu.csv'
  anchor.click()
  URL.revokeObjectURL(url)
}

onMounted(load)
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Menu</h1>
        <p class="mt-1 text-sm text-muted">Dishes and drinks across your outlets: price, category, station and availability.</p>
      </div>
      <div class="flex flex-wrap gap-2">
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs px-3 py-2 text-sm text-ink/70 ring-1 ring-brand-line hover:bg-brand-soft hover:text-brand disabled:opacity-50"
          :disabled="visibleItems.length === 0"
          @click="exportCsv"
        >
          <Icon name="download" /> Export
        </button>
        <button
          type="button"
          class="inline-flex items-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white hover:opacity-90"
          @click="openNew"
        >
          <Icon name="plus" /> New
        </button>
      </div>
    </header>

    <div class="mt-4">
      <label class="relative block max-w-sm">
        <span class="sr-only">Search the menu</span>
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Search items, outlets or categories"
          class="w-full rounded-xs bg-white py-2 pl-9 pr-3 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand"
        />
      </label>
    </div>

    <div class="mt-4">
      <Alert :message="error" />
      <Alert :message="notice" tone="success" />
    </div>

    <p v-if="list === null && !error" class="py-10 text-center text-sm text-muted">Loading the menu…</p>
    <p v-else-if="list && visibleItems.length === 0" class="py-10 text-center text-sm text-muted">
      {{ list.items.length === 0 ? 'No menu items yet. Add the first one with New.' : 'No items match that search.' }}
    </p>

    <div v-else-if="list" class="mt-4 overflow-x-auto">
      <table class="w-full min-w-[640px] text-left text-sm">
        <thead>
          <tr class="border-b border-brand-line text-xs font-semibold uppercase tracking-wide text-muted">
            <th scope="col" class="py-2 pr-4 font-semibold">Item</th>
            <th scope="col" class="py-2 pr-4 font-semibold">Outlet</th>
            <th scope="col" class="py-2 pr-4 font-semibold">Category</th>
            <th scope="col" class="py-2 pr-4 text-right font-semibold">Price</th>
            <th scope="col" class="py-2 pr-4 font-semibold">Available</th>
            <th scope="col" class="py-2 font-semibold"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="item in visibleItems" :key="item.id" class="border-b border-brand-line last:border-0 hover:bg-brand-soft/40">
            <td class="py-3 pr-4 font-medium text-ink">{{ item.name }}</td>
            <td class="py-3 pr-4 text-ink/80">{{ item.outlet_name ?? 'All outlets' }}</td>
            <td class="py-3 pr-4 text-ink/80">{{ item.category_name }}</td>
            <td class="py-3 pr-4 text-right tabular-nums text-ink">{{ pesos(item.price) }}</td>
            <td class="py-3 pr-4">
              <button
                type="button"
                :aria-pressed="item.is_available"
                :disabled="togglingId === item.id"
                class="rounded-xs px-2 py-0.5 text-xs font-medium ring-1 disabled:opacity-50"
                :class="item.is_available ? 'bg-brand-soft text-brand ring-brand-line' : 'bg-gray-50 text-muted ring-brand-line'"
                @click="toggleAvailable(item)"
              >
                {{ item.is_available ? 'Yes' : 'No' }}
              </button>
            </td>
            <td class="py-3 text-right">
              <button
                type="button"
                class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand"
                :aria-label="`Edit ${item.name}`"
                @click="openEdit(item)"
              >
                <Icon name="pen-to-square" />
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <MenuItemSidebar v-if="sidebarOpen && list" :item="editing" :options="list" @close="sidebarOpen = false" @saved="onSaved" />
  </section>
</template>
