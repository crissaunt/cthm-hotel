import { clockTime, shortDate } from '@/lib/reservation-detail'

/** One closed day, as the audit history and the audit pack show it. */
export interface PastAudit {
  business_date: string
  status: string
  trigger: string
  room_nights: number
  amount_posted: number
  no_shows: number
  exceptions: number
  closed_by: string | null
  /** The hotel's own clock, with its offset. */
  closed_at: string
}

/** A charge (debit) or payment (credit) posted on a business date. */
export interface AuditJournalRow {
  time: string
  room: string
  guest: string
  code: string
  description: string
  debit: number
  credit: number
}

export const auditStatus = (audit: PastAudit) => (audit.status === 'Completed with Warnings' ? 'Closed with warnings' : 'Closed')
export const auditClosedAt = (audit: PastAudit) => `${shortDate(audit.closed_at.slice(0, 10))}, ${clockTime(audit.closed_at.slice(11, 16))}`
