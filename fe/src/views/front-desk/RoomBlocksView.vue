<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

interface Room {
  id: number
  room_number: string
}

// A block as the backend will return it. No room blocks endpoint exists yet, so the list starts empty.
interface RoomBlock {
  id: number
  room: string
  reason: string
  from: string
  to: string
  status: string
  note: string | null
}

const reasons = ['House Use', 'VIP Hold', 'Owner', 'Maintenance', 'Other']
const statuses = ['Active', 'Released']

const blocks = ref<RoomBlock[]>([])
const search = ref('')
const reasonFilter = ref('all')
const statusFilter = ref('all')

const showForm = ref(false)
const rooms = ref<Room[]>([])
const roomsError = ref('')
const form = ref({ room_id: '', reason: '', from: '', to: '', status: '', note: '' })

const filteredBlocks = computed(() => {
  const term = search.value.trim().toLowerCase()
  return blocks.value.filter((block) => {
    if (reasonFilter.value !== 'all' && block.reason !== reasonFilter.value) return false
    if (statusFilter.value !== 'all' && block.status !== statusFilter.value) return false
    if (term && !block.room.toLowerCase().includes(term) && !(block.note ?? '').toLowerCase().includes(term)) return false
    return true
  })
})

const dateError = computed(() =>
  form.value.from && form.value.to && form.value.to <= form.value.from ? 'The end date must be after the start date.' : '',
)

async function loadRooms() {
  if (workingProperty.id === null) return
  roomsError.value = ''
  try {
    const res = await api.get<{ data: Room[] }>(`/properties/${workingProperty.id}/config/rooms`)
    rooms.value = res.data.data
  } catch (e) {
    roomsError.value = errorMessage(e)
  }
}

function openForm() {
  form.value = { room_id: '', reason: '', from: '', to: '', status: '', note: '' }
  showForm.value = true
  loadRooms()
}

watch(
  () => workingProperty.id,
  () => {
    showForm.value = false
  },
)
</script>

<template>
  <section class="rounded-sm bg-white p-6 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-lg font-semibold text-ink">Room Blocks</h1>
        <p class="mt-1 text-sm text-muted">Hold rooms out of sale for house use, VIPs, owners or maintenance. Blocked rooms don't show as available and won't sell.</p>
      </div>
      <button
        type="button"
        class="inline-flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openForm"
      >
        <Icon name="plus" /> New
      </button>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input
          v-model="search"
          type="search"
          placeholder="Search..."
          aria-label="Search room blocks"
          class="w-full rounded-xs bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select
        v-model="reasonFilter"
        aria-label="Reason"
        class="rounded-xs bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Reason: all</option>
        <option v-for="reason in reasons" :key="reason" :value="reason">{{ reason }}</option>
      </select>
      <select
        v-model="statusFilter"
        aria-label="Status"
        class="rounded-xs bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Status: all</option>
        <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
      </select>
      <div class="ml-auto flex gap-2">
        <button
          type="button"
          disabled
          title="Export is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="download" /> Export
        </button>
        <button
          type="button"
          disabled
          title="Choosing columns is not built yet"
          class="inline-flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="table-columns" /> Columns
        </button>
      </div>
    </div>

    <div class="mt-6 overflow-x-auto">
      <table class="w-full min-w-[48rem] text-left text-sm">
        <thead class="text-xs uppercase tracking-wider text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="px-3 py-3 font-medium">Room</th>
            <th scope="col" class="px-3 py-3 font-medium">Reason</th>
            <th scope="col" class="px-3 py-3 font-medium">From</th>
            <th scope="col" class="px-3 py-3 font-medium">To</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
            <th scope="col" class="px-3 py-3 font-medium">Note</th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="block in filteredBlocks" :key="block.id" class="border-b border-brand-line last:border-0">
            <td class="px-3 py-3 font-semibold text-ink">Room {{ block.room }}</td>
            <td class="px-3 py-3 text-ink">{{ block.reason }}</td>
            <td class="px-3 py-3 text-ink/80">{{ block.from }}</td>
            <td class="px-3 py-3 text-ink/80">{{ block.to }}</td>
            <td class="px-3 py-3 text-ink/80">{{ block.status }}</td>
            <td class="px-3 py-3 text-muted">{{ block.note ?? '—' }}</td>
          </tr>
          <tr v-if="!filteredBlocks.length">
            <td colspan="6" class="px-3 py-12 text-center text-sm text-muted">
              {{ blocks.length ? 'No room blocks match these filters.' : 'Nothing here yet.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <div v-if="showForm" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" @click="showForm = false" />
  <aside
    v-if="showForm"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line"
    role="dialog"
    aria-labelledby="room-block-title"
    @keydown.esc="showForm = false"
  >
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent>
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="room-block-title" class="text-lg font-semibold text-ink">New Room Block</h2>
          <p class="mt-1 text-sm text-muted">Hold rooms out of sale for house use, VIPs, owners or maintenance. Blocked rooms don't show as available and won't sell.</p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-xs text-muted hover:bg-brand-soft hover:text-ink"
          @click="showForm = false"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="flex-1 space-y-6 overflow-y-auto p-6">
        <Alert :message="roomsError" />

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            Room <span class="text-rose-600">*</span>
            <select v-model="form.room_id" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option value="">-</option>
              <option v-for="room in rooms" :key="room.id" :value="String(room.id)">Room {{ room.room_number }}</option>
            </select>
          </label>
          <label class="block text-sm font-medium text-ink">
            Reason <span class="text-rose-600">*</span>
            <select v-model="form.reason" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option value="">-</option>
              <option v-for="reason in reasons" :key="reason" :value="reason">{{ reason }}</option>
            </select>
          </label>
        </div>

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            From date <span class="text-rose-600">*</span>
            <input v-model="form.from" type="date" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
          <label class="block text-sm font-medium text-ink">
            To date (exclusive) <span class="text-rose-600">*</span>
            <input v-model="form.to" type="date" required class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
        </div>
        <p v-if="dateError" class="text-sm text-rose-700">{{ dateError }}</p>

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            Status
            <select v-model="form.status" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option value="">-</option>
              <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
            </select>
          </label>
          <label class="block text-sm font-medium text-ink">
            Note
            <input v-model="form.note" maxlength="500" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
        </div>
      </div>

      <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
        <button type="button" class="rounded-xs bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="showForm = false">
          Cancel
        </button>
        <button
          type="submit"
          disabled
          title="Saving room blocks is not built yet"
          class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:cursor-not-allowed disabled:opacity-50"
        >
          Save
        </button>
      </footer>
    </form>
  </aside>
</template>
