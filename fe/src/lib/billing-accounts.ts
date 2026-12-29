/** A company or travel agent that a stay can be billed to. Accounts are shared by all hotels; "owed" is this hotel's. */
export type AccountKind = 'company' | 'travel_agent'

export interface BillingAccount {
  kind: AccountKind
  id: number
  name: string
  agent_type: string | null
  contact_name: string | null
  contact_phone: string | null
  contact_email: string | null
  can_be_billed: boolean
  active: boolean
  owed: number
}

/** One line on an account: a stay billed to it, a payment from it, or a payment undone. */
export interface BillingAccountEntry {
  id: number
  kind?: 'Invoice' | 'Payment' | 'Adjustment'
  /** How a payment was made. */
  mode?: string | null
  /** A payment that was undone later. */
  undone?: boolean
  date: string
  guest: string | null
  booking: string | null
  folio: string | null
  arrival: string | null
  departure: string | null
  reference: string | null
  amount: number
}

/** Who pays for a stay, and how its bill splits. Keep in step with App\Support\Folio\Payers::summary. */
export interface StayPayer {
  kind: 'guest' | AccountKind
  account_id: number | null
  name: string | null
  reference: string | null
  /** True once the account's share has been moved to the account, at check-out. */
  billed: boolean
  /** The account's share of what is on the bill now. */
  covered: number
  /** What the guest still owes now; negative when the guest is owed money. */
  guest_owes: number
  /** The whole stay at the booked room price, because room nights are only posted as each day closes. */
  expected: { stay: number; room: number; account: number; paid: number; guest: number }
  /** The company or agent named on the booking, while nobody has chosen who pays. */
  suggested: { kind: AccountKind; account_id: number; name: string; can_be_billed: boolean } | null
}

export const ACCOUNT_KIND_LABELS: Record<AccountKind, string> = { company: 'Company', travel_agent: 'Travel agent or OTA' }

/** Keep in step with BillingAccountController::AGENT_TYPES. */
export const AGENT_TYPES = ['Travel Agent', 'OTA', 'Tour Operator', 'Corporate Desk']

/** Keep in step with App\Support\Folio\AccountPayments::MODES. */
export const ACCOUNT_PAYMENT_MODES = ['Bank Transfer', 'Cheque', 'Cash', 'Card', 'GCash', 'Maya', 'Other']
