<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { errorMessage } from '@/lib/api'
import { readPage } from '@/lib/page-data'
import { outletsUrl, type Outlet, type OutletList } from '@/lib/outlets'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import OutletSidebar from '@/components/OutletSidebar.vue'

const list = ref<OutletList | null>(null)
const error = ref('')
const notice = ref('')
const sidebarOpen = ref(false)
const editing = ref<Outlet | null>(null)

async function load() {
  error.value = ''
  try {
    await readPage<{ data: OutletList }>(outletsUrl(), (body) => {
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

function openEdit(outlet: Outlet) {
  editing.value = outlet
  notice.value = ''
  sidebarOpen.value = true
}

/** Closes the sidebar and reloads, so the list is in the order the server keeps. */
async function onSaved(saved: Outlet) {
  sidebarOpen.value = false
  notice.value = `${saved.name} saved.`
  await load()
}

/** Downloads the outlets on screen as a CSV file. */
function exportCsv() {
  const header = ['Outlet', 'Type', 'Tax %']
  const rows = (list.value?.outlets ?? []).map((outlet) => [outlet.name, outlet.type, outlet.tax_percent.toFixed(2)])
  const csv = [header, ...rows]
    .map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(','))
    .join('\r\n')
  const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }))
  const anchor = document.createElement('a')
  anchor.href = url
  anchor.download = 'outlets.csv'
  anchor.click()
  URL.revokeObjectURL(url)
}

onMounted(load)
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <header class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Outlets</h1>
        <p class="mt-1 text-sm text-muted">Restaurants, bars and other points of sale, with the tax each one charges.</p>
      </div>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white hover:opacity-90"
        @click="openNew"
      >
        <Icon name="plus" /> New
      </button>
    </header>

    <div class="mt-4 flex justify-end">
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xs px-3 py-2 text-sm text-ink/70 ring-1 ring-brand-line hover:bg-brand-soft hover:text-brand disabled:opacity-50"
        :disabled="!list || list.outlets.length === 0"
        @click="exportCsv"
      >
        <Icon name="download" /> Export
      </button>
    </div>

    <div class="mt-4">
      <Alert :message="error" />
      <Alert :message="notice" tone="success" />
    </div>

    <p v-if="list === null && !error" class="py-10 text-center text-sm text-muted">Loading the outlets…</p>
    <p v-else-if="list && list.outlets.length === 0" class="py-10 text-center text-sm text-muted">
      No outlets yet. Add the first one with New.
    </p>

    <div v-else-if="list" class="mt-4 overflow-x-auto">
      <table class="w-full min-w-[480px] text-left text-sm">
        <thead>
          <tr class="border-b border-brand-line text-xs font-semibold uppercase tracking-wide text-muted">
            <th scope="col" class="py-2 pr-4 font-semibold">Outlet</th>
            <th scope="col" class="py-2 pr-4 font-semibold">Type</th>
            <th scope="col" class="py-2 pr-4 text-right font-semibold">Tax %</th>
            <th scope="col" class="py-2 font-semibold"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="outlet in list.outlets" :key="outlet.id" class="border-b border-brand-line last:border-0 hover:bg-brand-soft/40">
            <td class="py-3 pr-4 font-medium text-ink">{{ outlet.name }}</td>
            <td class="py-3 pr-4">
              <span class="rounded-xs bg-gray-50 px-2 py-0.5 text-xs text-ink/80 ring-1 ring-brand-line">{{ outlet.type }}</span>
            </td>
            <td class="py-3 pr-4 text-right tabular-nums text-ink">{{ outlet.tax_percent.toFixed(2) }}</td>
            <td class="py-3 text-right">
              <button
                type="button"
                class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand"
                :aria-label="`Edit ${outlet.name}`"
                @click="openEdit(outlet)"
              >
                <Icon name="pen-to-square" />
              </button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <OutletSidebar v-if="sidebarOpen && list" :outlet="editing" :types="list.types" @close="sidebarOpen = false" @saved="onSaved" />
  </section>
</template>
