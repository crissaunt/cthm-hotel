<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { api, errorMessage } from '@/lib/api'
import { posUrl, type PosMenu } from '@/lib/restaurant-pos'
import { kitchenUrl, sentTime, type KitchenBoard, type KitchenTicket } from '@/lib/kitchen-display'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const REFRESH_MS = 10_000

const router = useRouter()
const board = ref<KitchenBoard>({ tickets: [], stations: [] })
const outlets = ref<{ id: number; name: string }[]>([])
const outletId = ref<number | null>(null)
const station = ref<string>('all')
const soundOn = ref(true)
const error = ref('')
const busy = ref(false)
const knownTicketIds = new Set<number>()
let timer: number | undefined
let audio: AudioContext | null = null

const ticketCount = computed(() => board.value.tickets.length)

async function load() {
  try {
    const params: Record<string, string | number> = {}
    if (outletId.value !== null) params.outlet_id = outletId.value
    if (station.value !== 'all') params.station = station.value
    const { data } = await api.get<{ data: KitchenBoard }>(kitchenUrl('tickets'), { params })
    board.value = data.data
    error.value = ''
    announceNewTickets()
  } catch (e) {
    error.value = errorMessage(e)
  }
}

/** Plays a short tone when a ticket appears that was not on the screen before. */
function announceNewTickets() {
  const incoming = board.value.tickets.filter((ticket) => !knownTicketIds.has(ticket.check_id))
  const isFirstLoad = knownTicketIds.size === 0
  board.value.tickets.forEach((ticket) => knownTicketIds.add(ticket.check_id))
  if (incoming.length && !isFirstLoad && soundOn.value) beep()
}

function beep() {
  try {
    audio ??= new AudioContext()
    const oscillator = audio.createOscillator()
    const gain = audio.createGain()
    oscillator.frequency.value = 880
    gain.gain.value = 0.08
    oscillator.connect(gain).connect(audio.destination)
    oscillator.start()
    oscillator.stop(audio.currentTime + 0.25)
  } catch {
    // Audio can be blocked until the user interacts with the page; the screen still updates.
  }
}

async function loadOutlets() {
  const { data } = await api.get<{ data: PosMenu }>(posUrl('menu'))
  outlets.value = data.data.outlets
}

async function serve(ticket: KitchenTicket) {
  busy.value = true
  error.value = ''
  try {
    await api.post(kitchenUrl(`tickets/${ticket.check_id}/serve`))
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}

function changeStation(next: string) {
  station.value = next
  load()
}

function changeOutlet() {
  load()
}

function toggleFullscreen() {
  if (document.fullscreenElement) document.exitFullscreen()
  else document.documentElement.requestFullscreen?.()
}

function exitPass() {
  if (document.fullscreenElement) document.exitFullscreen()
  router.push('/food-and-beverage/restaurant-pos')
}

const tabClass = (active: boolean) => (active ? 'bg-brand text-white' : 'text-ink/70 hover:bg-brand-soft hover:text-brand')

onMounted(async () => {
  try {
    await loadOutlets()
  } catch (e) {
    error.value = errorMessage(e)
  }
  await load()
  timer = window.setInterval(load, REFRESH_MS)
})

onUnmounted(() => {
  if (timer !== undefined) window.clearInterval(timer)
  audio?.close()
})
</script>

<template>
  <section class="flex min-h-[70vh] flex-col gap-4">
    <header class="flex flex-wrap items-center gap-3">
      <div class="flex items-center gap-2">
        <Icon name="bell-concierge" class="text-brand" />
        <h1 class="text-xl font-semibold text-ink">Kitchen pass</h1>
        <span class="text-sm text-muted">{{ ticketCount }} {{ ticketCount === 1 ? 'ticket' : 'tickets' }}</span>
      </div>

      <select
        v-model="outletId"
        aria-label="Outlet"
        class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand"
        @change="changeOutlet"
      >
        <option :value="null">All outlets</option>
        <option v-for="outlet in outlets" :key="outlet.id" :value="outlet.id">{{ outlet.name }}</option>
      </select>

      <div class="flex flex-wrap rounded-sm bg-white p-1 ring-1 ring-brand-line" role="tablist" aria-label="Station">
        <button type="button" role="tab" :aria-selected="station === 'all'" class="rounded-xs px-3 py-1.5 text-sm transition-colors" :class="tabClass(station === 'all')" @click="changeStation('all')">
          All
        </button>
        <button
          v-for="name in board.stations"
          :key="name"
          type="button"
          role="tab"
          :aria-selected="station === name"
          class="rounded-xs px-3 py-1.5 text-sm transition-colors"
          :class="tabClass(station === name)"
          @click="changeStation(name)"
        >
          {{ name }}
        </button>
      </div>

      <div class="ml-auto flex items-center gap-2">
        <button
          type="button"
          class="flex items-center gap-2 rounded-xs px-3 py-2 text-sm ring-1 transition-colors"
          :class="soundOn ? 'bg-amber-50 text-amber-700 ring-amber-300' : 'bg-white text-muted ring-brand-line'"
          :aria-pressed="soundOn"
          @click="soundOn = !soundOn"
        >
          <Icon :name="soundOn ? 'bell' : 'bell-slash'" /> Sound {{ soundOn ? 'on' : 'off' }}
        </button>
        <button type="button" class="rounded-xs bg-white p-2 text-muted ring-1 ring-brand-line hover:text-brand" aria-label="Full screen" @click="toggleFullscreen">
          <Icon name="expand" />
        </button>
        <button type="button" class="rounded-xs bg-white p-2 text-muted ring-1 ring-brand-line hover:text-brand" aria-label="Refresh" @click="load">
          <Icon name="arrows-rotate" />
        </button>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line hover:bg-brand-soft" @click="exitPass">
          <Icon name="right-from-bracket" /> Exit
        </button>
      </div>
    </header>

    <Alert :message="error" />

    <div v-if="ticketCount === 0" class="flex flex-1 items-center justify-center rounded-sm border border-dashed border-brand-line bg-white p-10 text-sm text-muted">
      No open tickets. The kitchen is clear.
    </div>

    <div v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
      <article v-for="ticket in board.tickets" :key="ticket.check_id" class="flex flex-col rounded-sm bg-white ring-1 ring-brand-line">
        <header class="flex items-start justify-between gap-2 border-b border-brand-line p-3">
          <div class="min-w-0">
            <p class="text-base font-semibold text-ink">
              {{ ticket.table_label ? `Table ${ticket.table_label}` : ticket.service }}
            </p>
            <p class="truncate text-xs text-muted">{{ ticket.code }} · {{ ticket.outlet }} · {{ ticket.service }}</p>
          </div>
          <span class="shrink-0 rounded-xs bg-brand-soft px-2 py-1 text-xs font-medium text-brand">{{ sentTime(ticket.sent_at) }}</span>
        </header>

        <ul class="flex-1 divide-y divide-brand-line">
          <li v-for="line in ticket.lines" :key="line.id" class="flex items-center gap-3 p-3">
            <span class="w-8 text-center text-base font-semibold text-ink">{{ line.quantity }}×</span>
            <span class="min-w-0 flex-1 truncate text-sm text-ink">{{ line.name }}</span>
            <span class="shrink-0 rounded-xs bg-gray-100 px-2 py-0.5 text-xs text-muted">{{ line.station }}</span>
          </li>
        </ul>

        <div class="border-t border-brand-line p-3">
          <button
            type="button"
            class="flex w-full items-center justify-center gap-2 rounded-xs bg-brand px-3 py-2 text-sm font-medium text-white disabled:opacity-50"
            :disabled="busy"
            @click="serve(ticket)"
          >
            <Icon name="check" /> Served
          </button>
        </div>
      </article>
    </div>
  </section>
</template>
