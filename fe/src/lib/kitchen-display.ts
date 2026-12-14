import { workingProperty } from './properties'

export interface KitchenLine {
  id: number
  name: string
  quantity: number
  station: string
}

export interface KitchenTicket {
  check_id: number
  code: string
  outlet: string
  service: string
  table_label: string | null
  /** Time the kitchen received the ticket, as the server formats it (YYYY-MM-DD HH:MM:SS). */
  sent_at: string
  lines: KitchenLine[]
}

export interface KitchenBoard {
  tickets: KitchenTicket[]
  stations: string[]
}

/** The kitchen API for the hotel the user is working in. */
export function kitchenUrl(path: string): string {
  return `/properties/${workingProperty.id}/fb/kitchen/${path}`
}

/** The HH:MM part of a server timestamp, shown as the time the ticket was sent. */
export function sentTime(sentAt: string): string {
  return sentAt.slice(11, 16)
}
