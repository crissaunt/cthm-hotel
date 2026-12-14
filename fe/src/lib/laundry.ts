/** Keep in step with LaundryController::SERVICES. */
export const laundryServices = ['Wash & Iron', 'Dry Clean', 'Iron Only'] as const

export interface LaundryItem {
  id: number
  item_name: string
  service_type: string | null
  qty: number
  returned_qty: number | null
  rate: number
  amount: number
}

export interface LaundryOrder {
  id: number
  code: string
  order_type: 'Guest' | 'House'
  room_id: number | null
  room_number: string | null
  house_label: string | null
  guest_name: string | null
  status: 'Requested' | 'Collected' | 'In Process' | 'Ready' | 'Delivered' | 'Cancelled'
  express: boolean
  complimentary: boolean
  notes: string | null
  total: number
  posted_to_folio: boolean
  shortage_note: string | null
  ready_by: string | null
  created_at: string
  items: LaundryItem[]
}

/** Pieces sent to the laundry, and how many are still out (not yet returned). */
export function piecesOf(order: LaundryOrder): { sent: number; pending: number } {
  const sent = order.items.reduce((total, item) => total + item.qty, 0)
  const back = order.items.reduce((total, item) => total + (item.returned_qty ?? 0), 0)
  const open = ['Requested', 'Collected', 'In Process', 'Ready'].includes(order.status)

  return { sent, pending: open ? sent - back : 0 }
}

export interface LaundryBoard {
  requests: LaundryOrder[]
  in_hand: LaundryOrder[]
  recent: LaundryOrder[]
}

export interface LaundryRate {
  id: number
  item_name: string
  service_type: (typeof laundryServices)[number]
  rate: number
  express_rate: number | null
  disabled: boolean
}

/** Where an order goes next, and the button that moves it. Ready orders are returned with Return & deliver. */
export const laundryNextStep: Record<string, { status: string; label: string } | undefined> = {
  Requested: { status: 'Collected', label: 'Collect' },
  Collected: { status: 'In Process', label: 'Start processing' },
  'In Process': { status: 'Ready', label: 'Mark ready' },
}
