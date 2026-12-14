import { workingProperty } from './properties'

export type StockStatus = 'negative' | 'out' | 'low' | 'ok'

export interface StockRow {
  id: number
  code: string
  name: string
  category: string | null
  unit: string
  qty_on_hand: number
  par_level: number | null
  status: StockStatus
  last_counted_at: string | null
}

export interface StockBoard {
  outlet: { id: number; name: string }
  rows: StockRow[]
  counts: { all: number; negative: number; out: number; low: number; ok: number }
}

export interface StockMovement {
  id: number
  reason: string
  qty_change: number
  balance_after: number
  cost_per_unit: number | null
  supplier: string | null
  note: string | null
  recorded_by: string
  recorded_at: string
}

/** The kitchen inventory API for the hotel the user is working in. */
export function stockUrl(path = ''): string {
  return `/properties/${workingProperty.id}/fb/inventory/stock${path}`
}

/** Labels for the status chips and badges. */
export const stockStatusLabels: Record<StockStatus | 'all', string> = {
  all: 'All',
  negative: 'Negative',
  out: 'Out',
  low: 'Low',
  ok: 'OK',
}
