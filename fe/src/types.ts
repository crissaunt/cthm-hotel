export interface PageMeta {
  current_page: number
  last_page: number
  total: number
}

export interface Permission {
  key: string
  description: string
}

export interface Role {
  id: number
  name: string
  description: string | null
  is_system: boolean
  permissions: string[]
}

export interface RoleProfile {
  id: number
  name: string
  description: string | null
  roles: string[]
}

export interface User {
  id: number
  name: string
  email: string
  is_active: boolean
  roles: string[]
  role_ids: number[]
  property_ids: number[]
  permissions: string[]
  created_at: string | null
  updated_at: string | null
}

export interface PropertyInput {
  property_name: string
  short_code: string
  legal_name: string
  property_kind: string
  phone: string
  email: string
  address_line: string
  city: string
  state: string
  country: string
  pincode: string
  timezone: string
  currency: string
  checkin_time: string
  checkout_time: string
  locale: string
}

export interface Property extends PropertyInput {
  id: number
  business_date: string | null
}

export interface AuditLog {
  id: number
  event: string
  user_id: number | null
  property_id: number | null
  subject_type: string | null
  subject_id: number | null
  changes: Record<string, unknown> | null
  ip_address: string | null
  user_agent: string | null
  created_at: string
}

export type ConfigFieldType =
  | 'text'
  | 'textarea'
  | 'integer'
  | 'decimal'
  | 'boolean'
  | 'select'
  | 'time'
  | 'date'
  | 'relation'
  | 'multirelation'

export interface ConfigField {
  name: string
  label: string
  type: ConfigFieldType
  required?: boolean
  readonly?: boolean
  list?: boolean
  options?: string[]
  min?: number
  max?: number
  resource?: string
  value?: string
  default?: string | number | boolean
}

export interface ConfigSchema {
  key: string
  label: string
  group: string
  description: string
  title: string
  fields: ConfigField[]
}

export type ConfigRecord = { id: number } & Record<string, unknown>

export interface HotelSummary {
  property: Property
  business_date: string
  counts: { rooms: number; room_types: number; staff: number }
  housekeeping: Record<string, number>
  occupancy: Record<string, number>
  recent_activity: AuditLog[] | null
}
