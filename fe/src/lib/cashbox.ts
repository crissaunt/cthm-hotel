/** The hotel's shared cashbox. Every amount is cash; card and e-wallet money never goes in it. */
export interface CashboxEntry {
  id: number
  at: string
  what: string
  guest: string | null
  by: string | null
  /** Positive went into the box, negative came out. */
  amount: number
}

export interface OpenCashbox {
  id: number
  opened_at: string
  opened_by: string | null
  opening_cash: number
  cash_in: number
  cash_out: number
  expected: number
  entries: CashboxEntry[]
}

export interface ClosedCashbox {
  id: number
  opened_at: string
  opened_by: string | null
  closed_at: string
  closed_by: string | null
  expected: number
  counted: number
  /** Below zero is short, above zero is over. */
  difference: number
  note: string | null
}

export interface CashboxState {
  open: OpenCashbox | null
  closed: ClosedCashbox[]
}
