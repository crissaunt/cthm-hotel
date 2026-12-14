export interface Instruction {
  id: number
  department: string
  instruction: string
  done: boolean
}

export interface ReservationDetail {
  id: number
  ref: string
  status: string
  source: string
  channel: string | null
  booking_type: string
  guest: { name: string; phone: string | null; email: string | null; vip_level: string | null; stays: number }
  room: { type: string; number: string | null; housekeeping: string | null }
  stay: {
    arrival: string
    departure: string
    nights: number
    adults: number
    children: number
    rate_per_night: number
    planned_check_in: string | null
    planned_check_out: string | null
  }
  special_requests: string | null
  folio: { id: number; number: string; total: number; paid: number; balance: number } | null
  security_deposit: { held: number; payments: { date: string; mode: string; amount: number }[] }
  id_on_file: boolean
  identity: { nationality: string | null; id_type: string | null; id_number: string | null }
  occupants: Occupant[]
  room_charges_allowed: boolean
  required_deposit: number
  instructions: Instruction[]
}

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

/** Payment modes the folio endpoint accepts. Keep in step with FolioController::PAYMENT_MODES. */
export const PAYMENT_MODES = [
  'Cash',
  'Foreign Cash',
  'Card',
  'UPI',
  'QRIS',
  'Alipay',
  'WeChat Pay',
  'Bank Transfer',
  'OTA Prepaid',
  'Company Credit',
  'Payment Link',
  'Cheque',
  'Other',
]

export function formatMoney(amount: number, currency: string): string {
  return new Intl.NumberFormat('en-US', { style: 'currency', currency }).format(amount)
}

export function shortDate(iso: string): string {
  return new Date(`${iso}T00:00:00Z`).toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' })
}
