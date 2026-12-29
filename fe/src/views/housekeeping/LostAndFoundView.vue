<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { newestLoad, readPage } from '@/lib/page-data'
import { canUpdate, hkUrl, loadBoard, shortDate, type BoardRoom, type LostItem } from '@/lib/housekeeping'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const conditions = ['Found', 'Missing', 'Damaged']
const statuses = ['In Storage', 'Returned', 'Disposed']

const items = ref<LostItem[]>([])
const rooms = ref<BoardRoom[]>([])
const statusFilter = ref('In Storage')
const conditionFilter = ref('')
const error = ref('')
const notice = ref('')
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const formOpen = ref(false)
const form = ref({ item_description: '', condition: 'Found', found_in_room_id: '' as string | number, notes: '' })

// The item whose "returned to" box is open.
const returning = ref<number | null>(null)
const returnedTo = ref('')

const startLoad = newestLoad()

async function load() {
  const isNewest = startLoad()
  try {
    await readPage<{ data: LostItem[] }>(hkUrl('lost-and-found'), (body) => {
      if (isNewest()) items.value = body.data
    }, { status: statusFilter.value || undefined, condition: conditionFilter.value || undefined })
  } catch (e) {
    error.value = errorMessage(e)
  }
}

onMounted(async () => {
  await load()
  try {
    rooms.value = (await loadBoard()).rooms
  } catch {
    rooms.value = []
  }
})
watch([statusFilter, conditionFilter], load)

async function logItem() {
  saving.value = true
  errors.value = {}
  try {
    await api.post(hkUrl('lost-and-found'), {
      ...form.value,
      found_in_room_id: form.value.found_in_room_id ? Number(form.value.found_in_room_id) : null,
      notes: form.value.notes || null,
    })
    notice.value = `Logged "${form.value.item_description}" as ${form.value.condition}, in storage.`
    form.value = { item_description: '', condition: 'Found', found_in_room_id: '', notes: '' }
    formOpen.value = false
    statusFilter.value = 'In Storage'
    await load()
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = Object.keys(errors.value).length ? '' : errorMessage(e)
  } finally {
    saving.value = false
  }
}

async function setStatus(item: LostItem, status: string) {
  error.value = ''
  try {
    await api.patch(hkUrl(`lost-and-found/${item.id}`), { status, returned_to: status === 'Returned' ? returnedTo.value : null })
    notice.value = `${item.item_description} marked ${status}.`
    returning.value = null
    returnedTo.value = ''
    await load()
  } catch (e) {
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <Alert :message="error" />
  <Alert :message="notice" tone="success" />

  <section class="flex flex-wrap items-end justify-between gap-4">
    <div>
      <h1 class="font-display text-3xl font-semibold tracking-tight text-ink">Lost &amp; Found</h1>
      <p class="mt-1 text-sm text-muted">Items found in rooms, reported missing or damaged, and what became of them.</p>
    </div>
    <button v-if="canUpdate()" type="button" class="flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white" @click="formOpen = !formOpen">
      <Icon name="plus" /> Log an item
    </button>
  </section>

  <form v-if="formOpen" class="mt-6 grid gap-3 rounded-sm bg-white p-5 ring-1 ring-brand-line md:grid-cols-4" @submit.prevent="logItem">
    <div class="md:col-span-4 flex flex-wrap gap-2" role="radiogroup" aria-label="Kind">
      <button
        v-for="condition in conditions"
        :key="condition"
        type="button"
        role="radio"
        :aria-checked="form.condition === condition"
        class="rounded-sm px-4 py-2 text-sm ring-1"
        :class="form.condition === condition ? 'bg-brand text-white ring-brand' : 'bg-white ring-brand-line'"
        @click="form.condition = condition"
      >
        {{ condition }}
      </button>
    </div>
    <label class="text-sm text-muted md:col-span-2">
      What is it?
      <input v-model="form.item_description" type="text" required placeholder="Grey hoodie, size M" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand" />
      <span v-if="errors.item_description" class="text-xs text-rose-700">{{ errors.item_description }}</span>
    </label>
    <label class="text-sm text-muted">
      Room
      <select v-model="form.found_in_room_id" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line">
        <option value="">Not in a room / unknown</option>
        <option v-for="room in rooms" :key="room.id" :value="room.id">{{ room.room_number }}</option>
      </select>
    </label>
    <label class="text-sm text-muted">
      Note
      <input v-model="form.notes" type="text" placeholder="Where it is kept" class="mt-1 w-full rounded-xs bg-white px-3 py-2 text-ink ring-1 ring-brand-line" />
    </label>
    <div class="md:col-span-4">
      <button type="submit" :disabled="saving" class="rounded-xs bg-brand px-4 py-2 text-sm font-semibold text-white disabled:opacity-60">{{ saving ? 'Saving…' : 'Log it' }}</button>
    </div>
  </form>

  <div class="mt-6 flex flex-wrap gap-2">
    <select v-model="statusFilter" aria-label="Status" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line">
      <option value="">Every status</option>
      <option v-for="status in statuses" :key="status" :value="status">{{ status }}</option>
    </select>
    <select v-model="conditionFilter" aria-label="Kind" class="rounded-xs bg-white px-3 py-2 text-sm ring-1 ring-brand-line">
      <option value="">Every kind</option>
      <option v-for="condition in conditions" :key="condition" :value="condition">{{ condition }}</option>
    </select>
  </div>

  <section class="mt-4 overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
    <table class="w-full min-w-[46rem] text-left text-sm">
      <thead class="text-xs uppercase tracking-wider text-muted">
        <tr class="border-b border-brand-line">
          <th scope="col" class="px-5 py-3 font-medium">Item</th>
          <th scope="col" class="px-5 py-3 font-medium">Kind</th>
          <th scope="col" class="px-5 py-3 font-medium">Room</th>
          <th scope="col" class="px-5 py-3 font-medium">Logged</th>
          <th scope="col" class="px-5 py-3 font-medium">Status</th>
          <th v-if="canUpdate()" scope="col" class="px-5 py-3 text-right font-medium">Actions</th>
        </tr>
      </thead>
      <tbody>
        <tr v-if="!items.length"><td colspan="6" class="px-5 py-6 text-center text-muted">Nothing here.</td></tr>
        <tr v-for="item in items" :key="item.id" class="border-b border-brand-line align-top last:border-0">
          <td class="px-5 py-3">
            <p class="font-medium text-ink">{{ item.item_description }}</p>
            <p class="text-xs text-muted">{{ item.code }}</p>
            <p v-if="item.notes" class="mt-1 whitespace-pre-line text-xs text-ink/70">{{ item.notes }}</p>
          </td>
          <td class="px-5 py-3">{{ item.condition }}</td>
          <td class="px-5 py-3">{{ item.room_number ?? '—' }}</td>
          <td class="px-5 py-3">{{ shortDate(item.found_on) }}<p class="text-xs text-muted">{{ item.found_by }}</p></td>
          <td class="px-5 py-3">
            <span class="rounded-xs px-2 py-0.5 text-xs" :class="item.status === 'In Storage' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-ink/80'">{{ item.status }}</span>
            <p v-if="item.returned_on" class="mt-1 text-xs text-muted">{{ shortDate(item.returned_on) }}</p>
          </td>
          <td v-if="canUpdate()" class="px-5 py-3 text-right">
            <template v-if="item.status === 'In Storage'">
              <form v-if="returning === item.id" class="flex justify-end gap-2" @submit.prevent="setStatus(item, 'Returned')">
                <input v-model="returnedTo" required type="text" placeholder="Returned to (guest)" class="w-44 rounded-xs px-2 py-1 text-sm ring-1 ring-brand-line" />
                <button type="submit" class="rounded-xs bg-brand px-3 py-1 text-xs font-semibold text-white">Save</button>
              </form>
              <div v-else class="flex justify-end gap-2">
                <button type="button" class="rounded-xs bg-brand px-3 py-1 text-xs font-semibold text-white" @click="returning = item.id">Returned</button>
                <button type="button" class="rounded-xs px-3 py-1 text-xs ring-1 ring-brand-line" @click="setStatus(item, 'Disposed')">Disposed</button>
              </div>
            </template>
          </td>
        </tr>
      </tbody>
    </table>
  </section>
</template>
