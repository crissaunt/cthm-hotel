import { reactive } from 'vue'
import { readPage } from './page-data'
import type { Property } from '@/types'

const KEY = 'cthm_property'

/** The property the user is working in, remembered between visits. */
export const workingProperty = reactive<{ list: Property[]; id: number | null; loaded: boolean }>({
  list: [],
  id: null,
  loaded: false,
})

export async function loadProperties(): Promise<void> {
  // A reload shows the page at once with the hotels of the last visit, and corrects them when the answer arrives.
  await readPage<{ data: Property[] }>('/properties', (body) => useProperties(body.data))
}

function useProperties(list: Property[]): void {
  workingProperty.list = list
  let saved: number | null = null
  try {
    saved = Number(localStorage.getItem(KEY)) || null
  } catch {
    saved = null
  }
  const exists = workingProperty.list.some((p) => p.id === saved)
  workingProperty.id = exists ? saved : (workingProperty.list[0]?.id ?? null)
  workingProperty.loaded = true
}

export function selectProperty(id: number): void {
  workingProperty.id = id
  try {
    localStorage.setItem(KEY, String(id))
  } catch {
    // Storage unavailable; the choice lasts for this visit only.
  }
}
