<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { api, errorMessage } from '@/lib/api'
import { ingredientsUrl, type Ingredient, type IngredientList } from '@/lib/ingredients'
import { pesos } from '@/lib/restaurant-pos'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import IngredientSidebar from '@/components/IngredientSidebar.vue'

const ingredients = ref<Ingredient[]>([])
const categories = ref<string[]>([])
const search = ref('')
const status = ref<'all' | 'active' | 'inactive'>('all')
const loading = ref(false)
const error = ref('')
const notice = ref('')
// null = sidebar closed; an empty object = a new ingredient; an ingredient = editing it.
const editing = ref<Ingredient | null | undefined>(undefined)
const sidebarOpen = computed(() => editing.value !== undefined)

const countLabel = computed(() => `${ingredients.value.length} ${ingredients.value.length === 1 ? 'ingredient' : 'ingredients'}`)

async function load() {
  loading.value = true
  error.value = ''
  try {
    const { data } = await api.get<{ data: IngredientList }>(ingredientsUrl(), {
      params: { q: search.value.trim() || undefined, status: status.value },
    })
    ingredients.value = data.data.ingredients
    categories.value = data.data.categories
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}

function openNew() {
  notice.value = ''
  editing.value = null
}

function openEdit(ingredient: Ingredient) {
  notice.value = ''
  editing.value = ingredient
}

function closeSidebar() {
  editing.value = undefined
}

async function onSaved() {
  const wasNew = editing.value === null
  closeSidebar()
  notice.value = wasNew ? 'Ingredient added.' : 'Ingredient saved.'
  await load()
}

let searchTimer: number | undefined
watch(search, () => {
  window.clearTimeout(searchTimer)
  searchTimer = window.setTimeout(load, 250)
})

onMounted(load)
</script>

<template>
  <section class="flex flex-col gap-4">
    <div class="rounded-sm bg-white p-5 ring-1 ring-brand-line">
      <header class="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 class="text-lg font-semibold text-ink">Ingredients</h1>
          <p class="mt-1 text-sm text-muted">The kitchen store cupboard: name, unit, category and cost per unit. {{ countLabel }}.</p>
        </div>
        <button type="button" class="flex items-center gap-2 rounded-xs bg-brand px-4 py-2 text-sm font-medium text-white" @click="openNew">
          <Icon name="plus" /> New
        </button>
      </header>

      <div class="mt-4 flex flex-wrap items-center gap-3">
        <label class="relative w-full sm:w-72">
          <span class="sr-only">Search ingredients</span>
          <Icon name="magnifying-glass" class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-muted" />
          <input
            v-model="search"
            type="search"
            placeholder="Search…"
            class="w-full rounded-xs bg-white py-2 pr-3 pl-9 text-sm ring-1 ring-brand-line focus:outline-none focus:ring-brand"
          />
        </label>

        <select
          v-model="status"
          aria-label="Status"
          class="rounded-xs bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-brand"
          @change="load"
        >
          <option value="all">Active: all</option>
          <option value="active">Active only</option>
          <option value="inactive">Inactive only</option>
        </select>
      </div>
    </div>

    <Alert :message="error" />
    <Alert v-if="notice" :message="notice" tone="success" />

    <div class="overflow-x-auto rounded-sm bg-white ring-1 ring-brand-line">
      <table class="w-full min-w-[40rem] text-left text-sm">
        <thead class="border-b border-brand-line text-xs font-semibold tracking-wide text-muted uppercase">
          <tr>
            <th class="px-4 py-3">Ingredient</th>
            <th class="px-4 py-3">Category</th>
            <th class="px-4 py-3">Unit</th>
            <th class="px-4 py-3 text-right">Cost / unit</th>
            <th class="px-4 py-3">Active</th>
            <th class="px-4 py-3"><span class="sr-only">Actions</span></th>
          </tr>
        </thead>
        <tbody class="divide-y divide-brand-line">
          <tr v-if="loading && ingredients.length === 0">
            <td colspan="6" class="px-4 py-8 text-center text-muted">Loading…</td>
          </tr>
          <tr v-else-if="ingredients.length === 0">
            <td colspan="6" class="px-4 py-8 text-center text-muted">No ingredients match.</td>
          </tr>
          <template v-else>
          <tr v-for="ingredient in ingredients" :key="ingredient.id" class="cursor-pointer hover:bg-brand-soft/40" @click="openEdit(ingredient)">
            <td class="px-4 py-3 font-medium text-ink">{{ ingredient.name }}</td>
            <td class="px-4 py-3 text-ink/80">{{ ingredient.category ?? '—' }}</td>
            <td class="px-4 py-3">
              <span class="rounded-xs bg-gray-100 px-2 py-0.5 text-xs text-muted">{{ ingredient.unit }}</span>
            </td>
            <td class="px-4 py-3 text-right tabular-nums">{{ ingredient.cost_per_unit === null ? '—' : pesos(ingredient.cost_per_unit) }}</td>
            <td class="px-4 py-3">
              <span
                class="rounded-xs px-2 py-0.5 text-xs"
                :class="ingredient.is_active ? 'bg-brand-soft text-brand' : 'bg-gray-100 text-muted'"
              >
                {{ ingredient.is_active ? 'Active' : 'Inactive' }}
              </span>
            </td>
            <td class="px-4 py-3 text-right">
              <button
                type="button"
                class="rounded-xs p-2 text-muted hover:bg-brand-soft hover:text-brand"
                :aria-label="`Edit ${ingredient.name}`"
                @click.stop="openEdit(ingredient)"
              >
                <Icon name="pen-to-square" />
              </button>
            </td>
          </tr>
          </template>
        </tbody>
      </table>
    </div>

    <IngredientSidebar
      v-if="sidebarOpen"
      :ingredient="editing ?? null"
      :categories="categories"
      @close="closeSidebar"
      @saved="onSaved"
    />
  </section>
</template>
