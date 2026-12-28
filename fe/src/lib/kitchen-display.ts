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

/** When the ticket was sent, by the hotel's clock. The server stores it in UTC. */
export function sentTime(sentAt: string): string {
  const timeZone = workingProperty.list.find((property) => property.id === workingProperty.id)?.timezone || undefined
  return new Date(`${sentAt.slice(0, 19).replace(' ', 'T')}Z`).toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone })
}
