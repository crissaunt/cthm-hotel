import type { IconName } from '@fortawesome/fontawesome-svg-core'
import { api } from './api'
import { readPage } from './page-data'
import { workingProperty } from './properties'
import { can } from './session'

export interface HousekeepingModule {
  path: string
  label: string
  icon: IconName
}

// Sidebar order of the housekeeping portal, after the Room Board at /housekeeping.
export const housekeepingModules: HousekeepingModule[] = [
  { path: 'tasks', label: 'Tasks', icon: 'list-check' },
  { path: 'queue-rooms', label: 'Queue Rooms', icon: 'broom' },
  { path: 'lost-and-found', label: 'Lost & Found', icon: 'box-open' },
  { path: 'laundry', label: 'Laundry', icon: 'shirt' },
  { path: 'maintenance', label: 'Maintenance', icon: 'screwdriver-wrench' },
  { path: 'summary', label: 'Daily Summary', icon: 'chart-line' },
]

export type RoomStatus = 'Dirty' | 'Clean' | 'Inspected' | 'Ready' | 'Out of Order'

export const roomStatuses: RoomStatus[] = ['Dirty', 'Clean', 'Inspected', 'Out of Order']

/** Tile and badge colours per room status. */
export const statusStyles: Record<string, { tile: string; badge: string; dot: string }> = {
  Dirty: { tile: 'bg-amber-50 ring-amber-300', badge: 'bg-amber-100 text-amber-800', dot: 'bg-amber-500' },
  Clean: { tile: 'bg-sky-50 ring-sky-300', badge: 'bg-sky-100 text-sky-800', dot: 'bg-sky-500' },
  Inspected: { tile: 'bg-emerald-50 ring-emerald-300', badge: 'bg-emerald-100 text-emerald-800', dot: 'bg-emerald-500' },
  Ready: { tile: 'bg-emerald-50 ring-emerald-300', badge: 'bg-emerald-100 text-emerald-800', dot: 'bg-emerald-500' },
  'Out of Order': { tile: 'bg-gray-100 ring-gray-400', badge: 'bg-gray-200 text-gray-800', dot: 'bg-gray-500' },
}

export const taskTypes = ['Checkout Clean', 'Stayover Clean', 'Deep Clean', 'Inspection', 'Maintenance'] as const
export const priorities = ['Low', 'Medium', 'High', 'Urgent'] as const

export const priorityStyles: Record<string, string> = {
  Urgent: 'bg-rose-100 text-rose-800',
  High: 'bg-amber-100 text-amber-800',
  Medium: 'bg-brand-soft text-brand',
  Low: 'bg-gray-100 text-muted',
}

export interface BoardTask {
  id: number
  code: string
  task_type: string
  priority: string
  status: string
  assignment_status: string
  assigned_to_user_id: number | null
  assignee: string | null
  overdue: boolean
}

export interface BoardRoom {
  id: number
  room_number: string
  floor: string | null
  room_type: string
  housekeeping_status: RoomStatus
  occupied: boolean
  guest: string | null
  due_out: boolean
  arriving: boolean
  notes: string | null
  task: BoardTask | null
}

export interface HousekeepingTask {
  id: number
  code: string
  room_id: number
  room_number: string
  floor: string | null
  room_status: string | null
  task_type: string
  priority: string
  status: string
  assignment_status: string
  assigned_to_user_id: number | null
  assignee: string | null
  guest: string | null
  notes: string | null
  reject_reason: string | null
  inspection_result: string | null
  fail_reason: string | null
  due_by: string | null
  overdue: boolean
  breached: boolean
  completed_on: string | null
  created_at: string
}

export interface Housekeeper {
  id: number
  name: string
  email: string
}

export interface LostItem {
  id: number
  code: string
  item_description: string
  condition: string
  room_id: number | null
  room_number: string | null
  found_on: string
  found_by: string | null
  status: string
  returned_on: string | null
  notes: string | null
}

export interface MaintenanceRequest {
  id: number
  code: string
  subject: string
  description: string | null
  priority: string
  status: string
  room_id: number | null
  room_number: string | null
  room_status: string | null
  reported_by: string | null
  resolution_note: string | null
  overdue: boolean
  created_at: string
  resolved_on: string | null
}

export interface HousekeepingSummary {
  date: string
  rooms: Record<string, number>
  departures: number
  arrivals: number
  tasks: { created: number; done: number; open: number; overdue: number; unassigned: number }
  inspections: { passed: number; failed: number }
  by_housekeeper: { name: string; done: number; late: number }[]
  maintenance_open: number
  lost_and_found_logged: number
  lost_and_found_in_storage: number
}

/** API path of the working property's housekeeping endpoints. */
export function hkUrl(path: string): string {
  return `/properties/${workingProperty.id}/housekeeping/${path}`
}

export async function loadBoard(): Promise<{ rooms: BoardRoom[]; businessDate: string }> {
  const { data } = await api.get<{ data: BoardRoom[]; meta: { business_date: string } }>(hkUrl('board'))
  return { rooms: data.data, businessDate: data.meta.business_date }
}

/** The room board for the page that shows it: the board of the last visit at once, then the fresh one when it differs. */
export function readBoard(show: (board: { rooms: BoardRoom[]; businessDate: string }) => void): Promise<void> {
  return readPage<{ data: BoardRoom[]; meta: { business_date: string } }>(hkUrl('board'), ({ data, meta }) =>
    show({ rooms: data, businessDate: meta.business_date }),
  )
}

export async function loadHousekeepers(): Promise<Housekeeper[]> {
  const { data } = await api.get<{ data: Housekeeper[] }>(hkUrl('housekeepers'))
  return data.data
}

/** UI gating only. The API checks the same permissions. */
export const canUpdate = () => can('housekeeping.update')
export const canSupervise = () => can('housekeeping.supervise')

export function shortDateTime(value: string | null): string {
  if (!value) return ''
  const date = new Date(value.replace(' ', 'T'))
  return date.toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })
}

export function shortDate(value: string | null): string {
  if (!value) return ''
  return new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}

/** "Ground floor" stays as it is; a bare "2" reads "Floor 2". */
export function floorLabel(floor: string | null): string {
  if (!floor || floor === '—') return 'No floor'
  return /floor/i.test(floor) ? floor : `Floor ${floor}`
}
