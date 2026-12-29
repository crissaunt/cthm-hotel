import type { CheckOutAction, ReservationDetail } from './reservation-detail'

/**
 * Practising a check-out. The check-out window asks the server what the bill looks like after each change, so the
 * tutorial works that out here for the example guest. The rules follow App\Support\Reservations\CheckOutActions.
 */

type Sent = Pick<CheckOutAction, 'type' | 'data'>

/** A practised change is accepted with the new bill, or refused with the reason, as the server would. */
export type Practised = { data: unknown } | { refused: string }

const round = (amount: number) => Math.round(amount * 100) / 100

/** A deposit taken at check-in, so the student has one to give back. The recorded hotel holds none. */
export function holdDeposit(deposit: ReservationDetail['security_deposit'], date: string) {
  if (deposit.held > 0 || deposit.required <= 0 || deposit.transactions.length > 0) return
  deposit.held = deposit.collected = deposit.required
  deposit.status = 'Held'
  deposit.transactions = [{ id: 1, date, kind: 'Collect', amount: deposit.required, mode: 'Cash', reference: null, reason: null, reversed: false }]
}

/** The booking after these changes, or why one of them is refused. `stay` is changed in place. */
export function runCheckOut(stay: ReservationDetail, actions: Sent[], today: string, accountName: (kind: string, id: number) => string): Practised {
  const { folio, payer, security_deposit: deposit } = stay
  if (!folio) return { refused: 'This guest has no bill.' }

  const charge = (amount: number) => (folio.total = round(folio.total + amount))
  const pay = (amount: number) => (folio.paid = round(folio.paid + amount))
  const settle = () => {
    folio.balance = round(folio.total - folio.paid)
    payer.guest_owes = round(folio.balance - payer.covered)
  }
  const takeFromDeposit = (kind: string, amount: number, data: Record<string, unknown>) => {
    deposit.held = round(deposit.held - amount)
    deposit.status = deposit.held > 0 ? 'Held' : 'Settled'
    deposit.transactions.push({
      id: deposit.transactions.length + 1,
      date: today,
      kind,
      amount,
      mode: typeof data.mode === 'string' ? data.mode : null,
      reference: typeof data.reference === 'string' ? data.reference : null,
      reason: typeof data.reason === 'string' ? data.reason : null,
      reversed: false,
    })
  }

  for (const { type, data = {} } of actions) {
    const amount = round(Number(data.amount) || 0)
    if (['payment', 'deposit_refund', 'deposit_apply', 'deposit_withhold'].includes(type) && amount <= 0) return { refused: 'Enter an amount.' }
    if (type.startsWith('deposit_') && amount > deposit.held) return { refused: 'That is more than the deposit held.' }

    if (type === 'room_night') {
      charge(stay.room_night_due?.total ?? 0)
      stay.room_night_due = null
    } else if (type === 'payer') {
      payer.kind = data.kind as typeof payer.kind
      payer.name = payer.kind === 'guest' ? null : accountName(payer.kind, Number(data.account_id))
      payer.covered = payer.kind === 'guest' ? 0 : Math.min(payer.expected.room, folio.total)
    } else if (type === 'payment') {
      if (amount > payer.guest_owes) return { refused: 'That is more than the guest owes. Enter what is owed or less.' }
      pay(amount)
    } else if (type === 'deposit_refund') {
      takeFromDeposit('Refund', amount, data)
      deposit.refunded = round(deposit.refunded + amount)
    } else if (type === 'deposit_apply') {
      if (amount > payer.guest_owes) return { refused: 'That is more than the guest owes. Enter what is owed or less.' }
      takeFromDeposit('Apply', amount, data)
      deposit.applied = round(deposit.applied + amount)
      pay(amount)
    } else if (type === 'deposit_withhold') {
      takeFromDeposit('Withhold', amount, data)
      deposit.withheld = round(deposit.withheld + amount)
      charge(amount)
      pay(amount)
    } else {
      return { refused: 'Undoing a deposit entry is not part of the tutorial.' }
    }
    settle()
  }
  return { data: stay }
}

/** The bill of a guest the student checked out, with the money they took, so the receipt adds up. */
export function closeBill(
  bill: {
    status: string
    reservation: { status: string } | null
    payments: Record<string, unknown>[]
    totals: { payments: number; balance: number }
  },
  actions: Sent[],
  stay: ReservationDetail,
  today: string,
) {
  bill.status = 'Closed'
  if (bill.reservation) bill.reservation.status = 'Checked Out'
  for (const { type, data = {} } of actions) {
    if (type !== 'payment' && type !== 'deposit_apply') continue
    bill.payments.push({
      id: 100000 + bill.payments.length,
      date: today,
      kind: 'Payment',
      mode: type === 'payment' ? data.mode : 'Security deposit',
      reference: data.reference ?? '',
      amount: Number(data.amount),
      voided: false,
      undone: false,
      corrects: null,
      reason: null,
      from_deposit: type !== 'payment',
      legacy_deposit: false,
      moved_to_deposit: false,
    })
  }
  bill.totals.payments = stay.folio?.paid ?? bill.totals.payments
  bill.totals.balance = stay.folio?.balance ?? 0
}
