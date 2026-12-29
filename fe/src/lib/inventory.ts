import { readPage } from '@/lib/page-data'

/** One night of one room type in the inventory grid. Free goes below zero when the type is overbooked. */
export interface InventoryNight {
  date: string
  sold: number
  blocked: number
  unassigned: number
  free: number
}

/** The nightly price of one rate plan, before tax, as a one-night stay at the room type's base occupancy. */
export interface InventoryRateRow {
  plan_id: number | null
  name: string
  code: string | null
  is_default: boolean
  /** `closed` is stop-sell for this plan; `restrictions` is every rule on the date, in words. Missing from the tutorial's example answers. */
  nights: { date: string; rate: number; season: string | null; closed?: boolean; restrictions?: string[] }[]
}

export interface InventoryRoomType {
  id: number
  name: string
  /** Rooms of the type that can be sold: out-of-order rooms are left out. */
  rooms: number
  out_of_order: number
  nights: InventoryNight[]
  rates: InventoryRateRow[]
}

export interface InventoryTotal {
  date: string
  rooms: number
  sold: number
  blocked: number
  unassigned: number
  free: number
  occupancy_pct: number | null
}

export interface InventoryGrid {
  from: string
  dates: string[]
  business_date: string
  currency: string
  totals: InventoryTotal[]
  room_types: InventoryRoomType[]
}

/** Most nights the server returns in one grid. */
export const MAX_INVENTORY_DAYS = 31

/**
 * The inventory grid of one property. With no start date it opens on the hotel's business date.
 * `show` gets the grid of the last visit at once, when there is one, and then the fresh one when it differs.
 */
export function readInventory(propertyId: number, from: string | null, days: number, show: (grid: InventoryGrid) => void): Promise<void> {
  const params: Record<string, string | number> = { days: Math.min(Math.max(days, 1), MAX_INVENTORY_DAYS) }
  if (from) params.from = from
  return readPage<{ data: InventoryGrid }>(`/properties/${propertyId}/inventory`, (body) => show(body.data), params)
}

/** A date plus a number of days, as an ISO date. Works in UTC so a time zone never shifts the day. */
export function addDays(iso: string, days: number): string {
  const date = new Date(`${iso}T00:00:00Z`)
  date.setUTCDate(date.getUTCDate() + days)
  return date.toISOString().slice(0, 10)
}

export function isWeekend(iso: string): boolean {
  const weekday = new Date(`${iso}T00:00:00Z`).getUTCDay()
  return weekday === 0 || weekday === 6
}
