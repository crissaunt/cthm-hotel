import { workingProperty } from './properties'

export const posServices = ['Dine In', 'Room Service', 'Takeaway', 'Delivery'] as const
export const posPaymentMethods = ['Cash', 'Card', 'E-Wallet', 'Charge to room'] as const

export interface PosOutlet {
  id: number
  name: string
}

export interface PosMenuItem {
  id: number
  name: string
  price: number
  image_url: string | null
  is_available: boolean
}

export interface PosCategory {
  id: number
  name: string
  items: PosMenuItem[]
}

export interface PosMenu {
  outlets: PosOutlet[]
  categories: PosCategory[]
  services: string[]
  payment_methods: string[]
  business_date: string
}

export interface PosCheckSummary {
  id: number
  code: string
  service: string
  table_label: string | null
  room_number: string | null
  guests: number | null
  waiter: string | null
  customer_name: string | null
  customer_phone: string | null
  delivery_address: string | null
  status: string
  business_date: string
  total: number
  payment_method: string | null
  opened_by: string
  settled_at: string | null
}

export interface PosCheckLine {
  id: number
  menu_item_id: number
  name: string
  unit_price: number
  quantity: number
  line_total: number
  sent_to_kitchen: boolean
}

export interface PosCheck extends PosCheckSummary {
  outlet: PosOutlet
  items: PosCheckLine[]
}

/** The restaurant POS API for the hotel the user is working in. */
export function posUrl(path: string): string {
  return `/properties/${workingProperty.id}/fb/pos/${path}`
}

/** Peso amount, the same format the laundry screens use. */
export function pesos(amount: number): string {
  return `₱${amount.toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`
}
