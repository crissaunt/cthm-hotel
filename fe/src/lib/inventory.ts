import { api } from '@/lib/api'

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
  nights: { date: string; rate: number; season: string | null }[]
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

/** The inventory grid of one property. With no start date it opens on the hotel's business date. */
export async function fetchInventory(propertyId: number, from: string | null, days: number): Promise<InventoryGrid> {
  const params: Record<string, string | number> = { days: Math.min(Math.max(days, 1), MAX_INVENTORY_DAYS) }
  if (from) params.from = from
  const res = await api.get<{ data: InventoryGrid }>(`/properties/${propertyId}/inventory`, { params })
  return res.data.data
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
