import type { StayPayer } from '@/lib/billing-accounts'

export interface Instruction {
  id: number
  department: string
  instruction: string
  done: boolean
}

/** A signature not saved yet: drawn on screen, or given on the printed card. */
export type SignatureDraft = { method: 'screen'; image: string } | { method: 'paper'; image: null }

export interface SavedSignature {
  method: 'screen' | 'paper'
  image: string | null
  by: string | null
  at: string
}

export interface ReservationDetail {
  id: number
  ref: string
  status: string
  /** Goes up by one with every amendment; an amendment names the revision it was quoted on. */
  revision?: number
  room_type_id?: number
  rate_plan_id?: number | null
  guarantee?: { type: string; reference: string | null } | null
  no_show_fee?: number | null
  source: string
  channel: string | null
  booking_type: string
  guest: { name: string; phone: string | null; email: string | null; vip_level: string | null; stays: number }
  /** capacity counts everyone in the room, the main guest included. Null when the room type has no limit set. */
  room: {
    type: string
    number: string | null
    housekeeping: string | null
    capacity: number | null
    /** Another guest is still checked in to the assigned room. */
    occupied?: boolean
  }
  stay: {
    arrival: string
    departure: string
    /** The arrival is after the hotel's business date, so check-in is not open yet. */
    arrives_later?: boolean
    nights: number
    adults: number
    children: number
    rate_per_night: number
    planned_check_in: string | null
    planned_check_out: string | null
  }
  special_requests: string | null
  special_requests_guaranteed: boolean
  special_requests_reviewed: boolean
  guest_history_reviewed: boolean
  payment: { arrangement: string | null; advance: number; balance: number }
  booking_file: BookingFileState | null
  confirmations: BookingConfirmation[]
  document: BookingConfirmationDocument
  folio: { id: number; number: string; total: number; paid: number; balance: number } | null
  /** Who pays, and how the bill splits. The folio balance is the whole bill; the guest owes payer.guest_owes. */
  payer: StayPayer
  security_deposit: DepositSummary
  id_on_file: boolean
  /** Why the guest was checked in without an ID. It stays on record after the ID is added. */
  id_waiver: { reason: string; main_guest: boolean; by: string | null; at: string } | null
  /** The guest's signature on the registration card. */
  card_signature: SavedSignature | null
  /** The first night, when a guest in house has no room night on the bill. Check-out needs it charged or waived. */
  room_night_due: { date: string; total: number } | null
  identity: { nationality: string | null; id_type: string | null; id_number: string | null }
  occupants: Occupant[]
  room_charges_allowed: boolean
  required_deposit: number
  instructions: Instruction[]
}

/** Whether a booking file has everything on record. An incomplete file never blocks a stay. */
export interface BookingFileState {
  complete: boolean
  missing: string[]
}

/** One time the booking details were given to the guest. Rows are never edited. */
export interface BookingConfirmation {
  method: string
  confirmed_at: string
  by: string | null
  note: string | null
}

/** The booking confirmation document, as the server builds it from the stored booking. */
export interface BookingConfirmationDocument {
  property: { name: string; address: string }
  confirmation_number: string
  guest: { name: string; phone: string | null; email: string | null }
  arrival: string
  departure: string
  check_in_time: string
  check_out_time: string
  room: { type: string; quantity: number; adults: number; children: number }
  nightly_rates: { date: string; rate: number }[]
  taxes: number
  discount: number
  total: number
  advance_paid: number
  balance: number
  special_requests: string | null
  special_requests_note: string
  conditions: string
  issued_by: string | null
  issued_on: string
}

/** Why a booking file is incomplete, in words the desk uses. Keys match BookingFile::missing(). */
export const BOOKING_FILE_LABELS: Record<string, string> = {
  contact: 'Guest phone or email',
  reservation_details: 'Reservation details',
  guest_history: 'Guest history reviewed',
  special_requests: 'Special requests reviewed',
  payment: 'Payment arrangement and deposit',
  guest_confirmation: 'Booking given to the guest',
  reconfirmation: 'Guest needs the changed booking',
}

/** Keep in step with BookingFile::CONFIRMATION_METHODS. */
export const CONFIRMATION_METHODS = ['Phone', 'Email sent by staff', 'In person', 'Printed and handed over']

/** Another guest staying in the room, as the check-in form records them. */
export interface Occupant {
  full_name: string
  age: number | null
  gender: string | null
  nationality: string | null
  id_type: string | null
  id_number: string | null
}

/** Keep in step with CheckInDetailsController::ID_TYPES. */
export const ID_TYPES = ['Passport', "Driver's License", 'National ID', 'UMID', 'PRC ID', 'Other']

/** Keep in step with CheckInDetailsController::GENDERS. */
export const GENDERS = ['Male', 'Female', 'Other']

/** Payment modes the server accepts. Keep in step with App\\Support\\Folio\\PaymentModes. */
export const PAYMENT_MODES = ['Cash', 'Card', 'GCash', 'Maya', 'Bank Transfer', 'Company Credit', 'OTA Prepaid', 'Cheque', 'Other']

/** Modes that need a reference number to trace the money. Keep in step with PaymentModes::NEEDS_REFERENCE. */
export const MODES_NEEDING_REFERENCE = ['Card', 'GCash', 'Maya', 'Bank Transfer', 'Cheque', 'OTA Prepaid']

/** Money typed in but not recorded yet. An empty amount means nothing is being taken. */
export interface MoneyDraft {
  amount: number | ''
  mode: string
  reference: string
}

/**
 * One thing done to the bill during a check-out. It is held in the dialog and saved with the check-out itself.
 * Types and data match App\\Support\\Reservations\\CheckOutActions.
 */
export interface CheckOutAction {
  type: 'room_night' | 'payer' | 'payment' | 'deposit_refund' | 'deposit_apply' | 'deposit_withhold' | 'deposit_undo'
  data?: Record<string, unknown>
  /** What staff see in the list of unsaved changes. */
  label: string
}

/** A fresh key for one money request, so a retried click is recorded once. */
export function requestKey(): string {
  return typeof crypto !== 'undefined' && 'randomUUID' in crypto ? crypto.randomUUID() : `${Date.now()}-${Math.random().toString(36).slice(2)}`
}

/** A stay's security deposit, held apart from the bill. */
export interface DepositSummary {
  held: number
  required: number
  status: string
  collected: number
  refunded: number
  applied: number
  withheld: number
  legacy_unreconciled: number
  transactions: { id: number; date: string; kind: string; amount: number; mode: string | null; reference: string | null; reason: string | null; reversed: boolean }[]
}

export function formatMoney(amount: number, currency: string): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount)
}

/** A server timestamp (UTC, with or without a zone) in the reader's own time, or in the hotel's when its time zone is given. */
export function dateTime(value: string, timeZone?: string): string {
  return new Date(value.replace(' ', 'T') + (value.endsWith('Z') ? '' : 'Z')).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short', hour12: true, timeZone })
}

/** A stored time of day such as 15:30 or 15:30:00, as staff read it: 3:30 PM. */
export function clockTime(time: string | null | undefined): string {
  const [hour, minute] = (time ?? '').split(':').map(Number)
  if (hour === undefined || minute === undefined || Number.isNaN(hour) || Number.isNaN(minute)) return ''
  return `${hour % 12 || 12}:${String(minute).padStart(2, '0')} ${hour < 12 ? 'AM' : 'PM'}`
}

/** Text from the server with its dates written as staff read them: 2026-12-29 becomes 29 Dec 2026. */
export function readableText(text: string): string {
  return text.replace(/\d{4}-\d{2}-\d{2}/g, (date) => shortDate(date))
}

export function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}

/** Bookings that hold a room and still need confirming. Only a confirmed booking can be given a room or checked in. */
export const UNCONFIRMED_STATUSES = ['Requested', 'Held', 'Pending Payment']

export function isUnconfirmed(status: string): boolean {
  return UNCONFIRMED_STATUSES.includes(status)
}
