import type { BillingAccount, BillingAccountEntry } from './billing-accounts'
import type { CashboxState, OpenCashbox } from './cashbox'
import type { Practised } from './tutorial-demo-check-out'

/**
 * Examples for the pages the recorded hotel had nothing on: companies and agents, the waitlist, the cashbox and past audits.
 * Dates are for the recorded business date, 29 December 2026.
 */

const ACCOUNTS: BillingAccount[] = [
  { kind: 'company', id: 1, name: 'Example Trading Company', agent_type: null, contact_name: 'Rosa Dizon', contact_phone: '0917 555 0101', contact_email: 'accounts@example.com', can_be_billed: true, active: true, owed: 14000 },
  { kind: 'company', id: 2, name: 'Sample Manufacturing Inc.', agent_type: null, contact_name: 'Paolo Cruz', contact_phone: '0917 555 0102', contact_email: 'billing@example.org', can_be_billed: false, active: true, owed: 0 },
  { kind: 'travel_agent', id: 1, name: 'Example Travel and Tours', agent_type: 'Travel Agent', contact_name: 'Lea Ramos', contact_phone: '0917 555 0103', contact_email: 'desk@example.net', can_be_billed: true, active: true, owed: 7000 },
]

const ENTRIES: Record<string, BillingAccountEntry[]> = {
  'company/1': [
    { id: 1, date: '2026-12-20', guest: 'Miguel Torres', booking: 'RES-2026-00901', folio: 'FOLIO-2026-00901', arrival: '2026-12-16', departure: '2026-12-20', reference: 'PO 4471', amount: 14000 },
  ],
  'travel_agent/1': [
    { id: 2, date: '2026-12-22', guest: 'Grace Lee', booking: 'RES-2026-00902', folio: 'FOLIO-2026-00902', arrival: '2026-12-20', departure: '2026-12-22', reference: 'Voucher 118', amount: 7000 },
  ],
}

const WAITLIST = [
  { id: 1, code: 'WL-0001', guest_name: 'Teresa Navarro', phone: '0917 555 0111', email: null, room_type: 'Deluxe', check_in_date: '2026-12-30', check_out_date: '2027-01-01', nights: 2, adults: 2, children: 0, estimated_total: 7000, rooms_free_now: 2, created_at: '2026-12-26 03:10:00' },
  { id: 2, code: 'WL-0002', guest_name: 'Carlo Mendoza', phone: null, email: 'carlo@example.com', room_type: 'Suite', check_in_date: '2026-12-31', check_out_date: '2027-01-01', nights: 1, adults: 2, children: 1, estimated_total: 5000, rooms_free_now: 0, created_at: '2026-12-27 06:40:00' },
  { id: 3, code: 'WL-0003', guest_name: 'Bianca Uy', phone: '0917 555 0113', email: null, room_type: 'Standard', check_in_date: '2026-12-31', check_out_date: '2027-01-02', nights: 2, adults: 1, children: 0, estimated_total: 4000, rooms_free_now: 1, restrictions: ['Guests cannot arrive on 31 Dec 2026.'], created_at: '2026-12-28 01:25:00' },
]

const PAST_AUDITS = {
  from: '2026-11-29',
  to: '2026-12-29',
  audits: [
    { business_date: '2026-12-28', status: 'Completed with Warnings', trigger: 'Manual', room_nights: 2, amount_posted: 7840, no_shows: 1, exceptions: 2, closed_by: 'Ana Reyes', closed_at: '2026-12-29T02:10:00+08:00' },
    { business_date: '2026-12-27', status: 'Completed', trigger: 'Manual', room_nights: 0, amount_posted: 0, no_shows: 0, exceptions: 0, closed_by: 'Maria Reyes', closed_at: '2026-12-28T02:05:00+08:00' },
  ],
}

const packStay = (id: number, guest: string, room: string, status: string, arrival: string, departure: string, nights: number) =>
  ({ id, ref: `RES-2026-0090${id}`, guest, room, room_type: 'Deluxe', status, arrival, departure, nights, adults: 2, cancellation_reason: null, cancelled_on: null })
const roomNight = (room: string, guest: string) => ({ time: '02:10', room, guest, code: 'Room', description: 'Room night 2026-12-28', debit: 3920, credit: 0 })

/** The pack of an example closed day. Its figures match the row in the list. */
function auditPack(date: string) {
  const audit = PAST_AUDITS.audits.find((item) => item.business_date === date) ?? PAST_AUDITS.audits[0]
  if (audit?.business_date !== '2026-12-28') {
    return { audit, notes: '', journal: { rows: [], totals: { debit: 0, credit: 0 } }, payments: [], arrivals: [], departures: [], in_house: [], no_shows: [], cancellations: [] }
  }
  const staying = [packStay(4, 'Marco Fernandez', '204', 'Checked In', '2026-12-28', '2026-12-30', 2), packStay(5, 'Vanessa Chen', '206', 'Checked In', '2026-12-27', '2026-12-30', 3)]
  const noShow = packStay(6, 'Paolo Santos', '208', 'No Show', '2026-12-28', '2026-12-29', 1)
  return {
    audit,
    notes: 'Heavy rain from 9 PM. The lift stopped for ten minutes; maintenance has checked it.',
    journal: {
      rows: [roomNight('204', 'Marco Fernandez'), roomNight('206', 'Vanessa Chen'), { time: '15:20', room: '', guest: 'Marco Fernandez', code: 'Payment', description: 'Cash', debit: 0, credit: 4000 }],
      totals: { debit: 7840, credit: 4000 },
    },
    payments: [{ kind: 'Payment', mode: 'Cash', count: 1, amount: 4000 }],
    arrivals: [staying[0], noShow],
    departures: [],
    in_house: staying,
    no_shows: [noShow],
    cancellations: [],
  }
}

const openBox = (openingCash: number): OpenCashbox => ({
  id: 3,
  opened_at: '2026-12-28 22:00:00',
  opened_by: 'Ana Reyes',
  opening_cash: openingCash,
  cash_in: 6000,
  cash_out: 1000,
  expected: openingCash + 5000,
  entries: [
    { id: 3, at: '2026-12-29 02:40:00', what: 'Refund', guest: 'Marco Fernandez', by: 'Ana Reyes', amount: -1000 },
    { id: 2, at: '2026-12-29 01:15:00', what: 'Security deposit', guest: 'Vanessa Chen', by: 'Ana Reyes', amount: 2000 },
    { id: 1, at: '2026-12-28 23:05:00', what: 'Payment', guest: 'Christian Hernandez', by: 'Ana Reyes', amount: 4000 },
  ],
})

const PAST_SHIFTS: CashboxState['closed'] = [
  { id: 2, opened_at: '2026-12-28 14:00:00', opened_by: 'Maria Reyes', closed_at: '2026-12-28 21:55:00', closed_by: 'Maria Reyes', expected: 8500, counted: 8400, difference: -100, note: 'Gave change twice to the guest in 204' },
  { id: 1, opened_at: '2026-12-28 06:00:00', opened_by: 'Ana Reyes', closed_at: '2026-12-28 13:50:00', closed_by: 'Ana Reyes', expected: 6200, counted: 6200, difference: 0, note: null },
]

/** The cashbox lesson opens and closes the box itself, so it starts closed there and open everywhere else. */
let box: CashboxState = { open: openBox(2000), closed: PAST_SHIFTS }

export function resetLists(lessonId: string | null) {
  box = { open: lessonId === 'fd-cashbox' ? null : openBox(2000), closed: PAST_SHIFTS }
}

/** The example for one of these pages, or null when the path is another one. */
export function listAnswer(path: string): { data: unknown } | null {
  if (path === '/billing-accounts') return { data: structuredClone(ACCOUNTS) }
  if (path === '/waitlist') return { data: structuredClone(WAITLIST) }
  const packDate = /^\/night-audit\/packs\/([\d-]+)$/.exec(path)?.[1]
  if (packDate) return { data: auditPack(packDate) }
  if (path === '/night-audit/history') return { data: structuredClone(PAST_AUDITS) }
  if (path === '/cashbox') return { data: structuredClone(box) }
  const [, kind, id] = /^\/billing-accounts\/(company|travel_agent)\/(\d+)$/.exec(path) ?? []
  if (!kind) return null
  const account = ACCOUNTS.find((item) => item.kind === kind && item.id === Number(id))
  return { data: { ...account, entries: ENTRIES[`${kind}/${id}`] ?? [] } }
}

/** Opening and closing the example cashbox. */
export function practiseCashbox(action: string, sent: { opening_cash?: number; counted_cash?: number; note?: string | null }): Practised {
  if (action === 'open') box = { ...box, open: openBox(Number(sent.opening_cash) || 0) }
  else if (box.open) {
    const counted = Number(sent.counted_cash) || 0
    const { id, opened_at, opened_by, expected } = box.open
    const difference = Math.round((counted - expected) * 100) / 100
    box = { open: null, closed: [{ id, opened_at, opened_by, closed_at: '2026-12-29 06:00:00', closed_by: opened_by, expected, counted, difference, note: sent.note ?? null }, ...box.closed] }
  }
  return { data: structuredClone(box) }
}
