<script setup lang="ts">
import PageTutorialButton from '@/components/PageTutorialButton.vue'
import { computed, nextTick, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { workingProperty } from '@/lib/properties'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import StatusBadge from '@/components/StatusBadge.vue'
import { shortDate } from '@/lib/reservation-detail'

interface Room {
  id: number
  room_number: string
}

// A block as the room-blocks endpoint returns it. Its first and last nights are both blocked.
interface RoomBlock {
  id: number
  room_id: number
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
// Until the first answer is in, the list does not claim to be empty.
const loaded = ref(false)
const loadError = ref('')
const actionError = ref('')
const releasingId = ref<number | null>(null)
const search = ref('')
const reasonFilter = ref('all')
const statusFilter = ref('all')

const showForm = ref(false)
const formEl = ref<HTMLElement | null>(null)
const rooms = ref<Room[]>([])
const roomsError = ref('')
const formError = ref('')
const saving = ref(false)
const form = ref({ room_id: '', reason: '', from: '', to: '', note: '' })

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
  form.value.from && form.value.to && form.value.to < form.value.from
    ? 'The last night must be on or after the first night.'
    : '',
)

const startLoad = newestLoad()

async function loadBlocks() {
  if (workingProperty.id === null) return
  const isNewest = startLoad()
  loadError.value = ''
  try {
    await readPage<{ data: RoomBlock[] }>(`/properties/${workingProperty.id}/room-blocks`, (body) => {
      if (!isNewest()) return
      blocks.value = body.data
      loaded.value = true
    })
  } catch (e) {
    if (isNewest()) loadError.value = errorMessage(e)
  }
}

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
  form.value = { room_id: '', reason: '', from: '', to: '', note: '' }
  formError.value = ''
  showForm.value = true
  // Focus goes into the form, so Escape closes it.
  nextTick(() => formEl.value?.focus())
  loadRooms()
}

async function saveBlock() {
  if (workingProperty.id === null || dateError.value) return
  formError.value = ''
  saving.value = true
  try {
    await api.post(`/properties/${workingProperty.id}/room-blocks`, {
      room_id: Number(form.value.room_id),
      reason: form.value.reason,
      from_date: form.value.from,
      to_date: form.value.to,
      note: form.value.note.trim() || null,
    })
    showForm.value = false
    await loadBlocks()
  } catch (e) {
    formError.value = errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function releaseBlock(block: RoomBlock) {
  if (workingProperty.id === null) return
  actionError.value = ''
  releasingId.value = block.id
  try {
    await api.post(`/properties/${workingProperty.id}/room-blocks/${block.id}/release`)
    await loadBlocks()
  } catch (e) {
    actionError.value = errorMessage(e)
  } finally {
    releasingId.value = null
  }
}

// Another hotel: nothing of the last one may stay on screen while the new one loads.
watch(
  () => workingProperty.id,
  () => {
    showForm.value = false
    blocks.value = []
    rooms.value = []
    loaded.value = false
    actionError.value = ''
    loadBlocks()
  },
  { immediate: true },
)
</script>

<template>
  <section class="rounded-xl bg-white p-5 ring-1 ring-brand-line">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <div class="flex flex-wrap items-center gap-3">
          <h1 class="text-2xl font-semibold tracking-tight text-ink">Blocked Rooms</h1>
          <PageTutorialButton lesson="fd-room-blocks" />
        </div>
        <p class="mt-1 text-sm text-muted">Hold rooms out of sale for house use, VIPs, owners or maintenance. Blocked rooms don't show as available and won't sell.</p>
      </div>
      <button data-tour="fd.block.new"
        type="button"
        class="inline-flex items-center gap-2 rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white hover:bg-brand-dark"
        @click="openForm"
      >
        <Icon name="plus" /> New
      </button>
    </div>

    <div class="mt-6 flex flex-wrap items-center gap-3">
      <div class="relative w-full sm:w-72">
        <Icon name="magnifying-glass" class="pointer-events-none absolute left-3 top-1/2 -translate-y-1/2 text-muted" />
        <input data-tour="fd.block.search"
          v-model="search"
          type="search"
          placeholder="Search..."
          aria-label="Search room blocks"
          class="w-full rounded-lg bg-white py-2 pl-10 pr-3 text-sm text-ink ring-1 ring-brand-line placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-brand/30"
        />
      </div>
      <select data-tour="fd.block.reason-filter"
        v-model="reasonFilter"
        aria-label="Reason"
        class="rounded-lg bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Reason: all</option>
        <option v-for="reason in reasons" :key="reason" :value="reason">{{ reason }}</option>
      </select>
      <select data-tour="fd.block.status-filter"
        v-model="statusFilter"
        aria-label="Status"
        class="rounded-lg bg-white py-2 pl-3 pr-8 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30"
      >
        <option value="all">Status: all</option>
        <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
      </select>
      <div class="ml-auto flex gap-2">
        <button data-tour="fd.block.export"
          type="button"
          disabled
          title="Export is not built yet"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="download" /> Export
        </button>
        <button data-tour="fd.block.columns"
          type="button"
          disabled
          title="Choosing columns is not built yet"
          class="inline-flex items-center gap-2 rounded-lg bg-white px-3 py-2 text-sm text-ink/80 ring-1 ring-brand-line disabled:cursor-not-allowed disabled:opacity-60"
        >
          <Icon name="table-columns" /> Columns
        </button>
      </div>
    </div>

    <div class="mt-6">
      <div v-if="loadError" class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-red-50 p-3 text-sm text-red-800" role="alert">
      <p><span class="font-semibold">The blocked rooms did not load.</span> {{ loadError }}</p>
      <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="loadBlocks">Try again</button>
    </div>
      <Alert class="rounded-lg!" :message="actionError" />
    </div>

    <div class="relative mt-4 overflow-x-auto">
      <table data-tour="fd.block.table" class="w-full min-w-3xl text-left text-sm">
        <thead class="text-xs text-muted">
          <tr class="border-b border-brand-line">
            <th scope="col" class="sticky left-0 bg-white px-3 py-3 font-medium">Room</th>
            <th scope="col" class="px-3 py-3 font-medium">Reason</th>
            <th scope="col" class="px-3 py-3 font-medium">First night</th>
            <th scope="col" class="px-3 py-3 font-medium">Last night</th>
            <th scope="col" class="px-3 py-3 font-medium">Status</th>
            <th scope="col" class="px-3 py-3 font-medium">Note</th>
            <th scope="col" class="px-3 py-3 font-medium"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody>
          <tr v-for="block in filteredBlocks" :key="block.id" class="border-b border-brand-line last:border-0">
            <td class="sticky left-0 bg-white px-3 py-3 font-semibold whitespace-nowrap text-ink">Room {{ block.room }}</td>
            <td class="px-3 py-3 text-ink">{{ block.reason }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(block.from) }}</td>
            <td class="px-3 py-3 text-ink/80">{{ shortDate(block.to) }}</td>
            <td class="px-3 py-3"><StatusBadge :status="block.status" /></td>
            <td class="px-3 py-3 text-muted">{{ block.note ?? '—' }}</td>
            <td class="px-3 py-3 text-right">
              <button data-tour="fd.block.release"
                v-if="block.status === 'Active'"
                type="button"
                :disabled="releasingId === block.id"
                :aria-label="`Release room ${block.room}`"
                class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100 disabled:cursor-not-allowed disabled:opacity-50"
                @click="releaseBlock(block)"
              >
                {{ releasingId === block.id ? 'Releasing...' : 'Release' }}
              </button>
            </td>
          </tr>
          <tr v-if="!filteredBlocks.length && !(loadError && !loaded)">
            <td colspan="7" class="px-3 py-12 text-center text-sm text-muted">
              {{ !loaded ? 'Loading the blocked rooms…' : blocks.length ? 'No room blocks match these filters.' : 'No rooms are blocked.' }}
            </td>
          </tr>
        </tbody>
      </table>
    </div>
  </section>

  <div v-if="showForm" class="fixed inset-0 z-30 bg-ink/40" aria-hidden="true" />
  <aside data-tour="fd.block.form"
    v-if="showForm"
    ref="formEl"
    class="fixed inset-y-0 right-0 z-40 flex w-full max-w-2xl flex-col bg-white shadow-2xl ring-1 ring-brand-line outline-none"
    role="dialog"
    aria-labelledby="room-block-title"
    tabindex="-1"
    @keydown.esc="showForm = false"
  >
    <form class="flex min-h-0 flex-1 flex-col" @submit.prevent="saveBlock">
      <header class="flex items-start justify-between gap-4 border-b border-brand-line px-6 py-4">
        <div>
          <h2 id="room-block-title" class="text-lg font-semibold text-ink">New Room Block</h2>
          <p class="mt-1 text-sm text-muted">Hold rooms out of sale for house use, VIPs, owners or maintenance. Blocked rooms don't show as available and won't sell.</p>
        </div>
        <button
          type="button"
          aria-label="Close"
          class="flex h-9 w-9 items-center justify-center rounded-lg text-muted hover:bg-gray-100 hover:text-ink"
          @click="showForm = false"
        >
          <Icon name="xmark" />
        </button>
      </header>

      <div class="flex-1 space-y-6 overflow-y-auto p-6">
        <Alert class="rounded-lg!" :message="roomsError || formError" />

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            Room <span class="text-rose-600">*</span>
            <select data-tour="fd.block.room" v-model="form.room_id" required class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option value="">-</option>
              <option v-for="room in rooms" :key="room.id" :value="String(room.id)">Room {{ room.room_number }}</option>
            </select>
          </label>
          <label class="block text-sm font-medium text-ink">
            Reason <span class="text-rose-600">*</span>
            <select data-tour="fd.block.reason" v-model="form.reason" required class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30">
              <option value="">-</option>
              <option v-for="reason in reasons" :key="reason" :value="reason">{{ reason }}</option>
            </select>
          </label>
        </div>

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            First night blocked <span class="text-rose-600">*</span>
            <input data-tour="fd.block.from" v-model="form.from" type="date" required class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
          <label class="block text-sm font-medium text-ink">
            Last night blocked <span class="text-rose-600">*</span>
            <input data-tour="fd.block.to" v-model="form.to" type="date" :min="form.from || undefined" required class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
        </div>
        <p v-if="dateError" class="text-sm text-rose-700">{{ dateError }}</p>

        <div class="grid gap-6 sm:grid-cols-2">
          <label class="block text-sm font-medium text-ink">
            Note
            <input data-tour="fd.block.note" v-model="form.note" maxlength="500" class="mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm font-normal text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </label>
        </div>
      </div>

      <footer class="flex items-center justify-end gap-2 border-t border-brand-line bg-gray-50 px-6 py-4">
        <button data-tour="fd.block.cancel" type="button" class="rounded-lg bg-white px-4 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-gray-100" @click="showForm = false">
          Cancel
        </button>
        <button data-tour="fd.block.save"
          type="submit"
          :disabled="saving || !!dateError"
          class="rounded-lg bg-brand px-4 py-2 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50"
        >
          {{ saving ? 'Saving...' : 'Save' }}
        </button>
      </footer>
    </form>
  </aside>
</template>
