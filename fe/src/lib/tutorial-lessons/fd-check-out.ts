import type { TutorialLesson } from '@/lib/tutorial'
import { tourElement } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, finishPanel, gone, maybe, press, shown, ticked } from './helpers'

const onDepartures = () => tourElement('fd.inhouse.tab.departures')?.getAttribute('aria-pressed') === 'true'
const formClosed = () => tourElement('fd.deposit.form') === null
/** A deposit is still held while Refund deposit can be pressed. */
const canRefund = () => {
  const button = tourElement('fd.deposit.refund')
  return button instanceof HTMLButtonElement && !button.disabled
}

export const fdCheckOutLesson: TutorialLesson = {
  id: 'fd-check-out',
  title: 'Check-out',
  summary: 'Check a guest out: the bill, the deposit, the last payment and the receipt.',
  startRoute: '/front-desk/in-house',
  available: () => can('front_desk.view'),
  panel: { target: 'fd.co', openStep: 'open', closeStep: 'close' },
  depositHeld: () => can('deposits.settle'),
  steps: [
    explain('intro', undefined, 'Checking a guest out', 'A guest is leaving and comes to the desk. In this lesson you do the whole check-out with an example guest: check the bill, give back the deposit, take the last payment and finish. It is practice only: nothing is saved in the real hotel.'),
    act('tab', 'fd.inhouse.tab.departures', 'Open Departures', 'Departures lists the guests who leave today, and any who should have left already. Press it.', onDepartures, { doIt: press('fd.inhouse.tab.departures') }),
    // After a browser refresh the page is back on Arrivals, so go back a step to the list first.
    {
      ...act('open', 'fd.inhouse.checkout', 'Open Check out', 'Press Check out beside the guest. The check-out window opens.', shown('fd.co'), { doIt: press('fd.inhouse.checkout') }),
      check: () => shown('fd.co')() || (onDepartures() ? false : 'tab'),
    },
    explain('title', 'fd.co.title', 'Who is leaving', 'Check the name and the room number with the guest first. Ask for the key, and ask if they used the minibar or had breakfast this morning, so nothing is missing from the bill.'),
    explain('steps', 'fd.co.steps', 'The three steps', 'Bill, Payment and Check out. You can go back a step at any time. Nothing is saved until the last button.'),

    // 1. Bill
    maybe('night', 'fd.co.night', 'A night not charged yet', 'Room nights are added at End of Day. When a guest leaves before that, charge the night here. A supervisor can give a reason for no charge instead.', { when: () => tourElement('fd.co.night') !== null }),
    explain('summary', 'fd.co.summary', '1. Bill', 'Charges is everything on the bill, and Paid is what the guest has already paid. Guest owes is what you still collect. Read it out to the guest. If something is wrong, press Cancel and correct it on Bills & Payments first.'),
    explain('payer', 'fd.co.payer', 'Who pays', 'Usually the guest. Press Change when a company or travel agent pays for the room: the room is then billed to them, and the guest pays only the extras. It cannot be changed after check-out. Keep the guest for this lesson.'),
    explain('deposit', 'fd.co.deposit', 'Security deposit', 'The money kept since check-in. It must be settled before the guest can leave. Give it back, put it toward the bill, or, with the right permission, keep part of it for damage. First ask housekeeping if the room is in order.', { when: canRefund }),
    act('refund', 'fd.deposit.refund', 'Give the deposit back', 'The room is in order. Press Refund deposit.', shown('fd.deposit.form'), { when: canRefund, doIt: press('fd.deposit.refund') }),
    maybe('refund-form', 'fd.deposit.form', 'The refund', 'The full amount is filled in. Choose how you return it, the same way it was paid when you can. Card, GCash and transfers need a reference number.', { when: () => !formClosed() }),
    act('returned', 'fd.deposit.returned', 'Hand over the money', 'Count the money into the guest’s hand first, then tick this box.', ticked('fd.deposit.returned'), { when: () => !formClosed(), doIt: press('fd.deposit.returned', 'input') }),
    act('refund-save', 'fd.deposit.save', 'Add it to the check-out', 'Press Add to check-out.', formClosed, { when: () => !formClosed(), doIt: press('fd.deposit.save') }),
    maybe('pending', 'fd.co.pending', 'Not saved yet', 'What you have done so far is listed here. It is saved together at the end. If the guest changes their mind, press Remove.'),
    act('to-payment', 'fd.co.to-payment', 'Go to Payment', 'Press Continue.', () => tourElement('fd.co.amount') !== null || tourElement('fd.co.settled') !== null, { doIt: press('fd.co.to-payment') }),

    // 2. Payment
    maybe('amount', 'fd.co.amount', '2. Payment', 'What the guest owes is filled in. Type less when they pay in two ways, for example part cash and part card, and add each payment. You cannot take more than they owe.'),
    maybe('mode', 'fd.co.mode', 'Mode', 'How the guest pays. Cash goes into the cashbox.'),
    maybe('reference', 'fd.co.reference', 'Reference', 'The number on the card slip or transfer. It is needed for every mode except cash.'),
    act('add-payment', 'fd.co.add-payment', 'Take the payment', 'Leave the full amount and Cash, then press Add payment. This is practice, so no real money is recorded.', shown('fd.co.settled'), { when: () => tourElement('fd.co.settled') === null, doIt: press('fd.co.add-payment') }),
    explain('settled', 'fd.co.settled', 'The bill is settled', 'The guest owes nothing now. Continue stays off until the whole bill is paid.'),
    act('to-last', 'fd.co.to-last', 'Go to Check out', 'Press Continue.', shown('fd.co.last'), { doIt: press('fd.co.to-last') }),

    // 3. Check out
    explain('last', 'fd.co.last', '3. Check out', 'The last look before saving. After this the room is free and marked dirty, so housekeeping knows it can be cleaned.'),
    act('finish', 'fd.co.finish', 'Check the guest out', 'This saves the refund, the payment and the check-out together. In the tutorial it is practice, so press it.', shown('fd.co.done'), { doIt: press('fd.co.finish') }),
    act('receipt-open', 'fd.co.receipt', 'The receipt', 'Press View receipt to see the guest’s receipt.', shown('fd.receipt'), { optional: true, doIt: press('fd.co.receipt') }),
    maybe('receipt', 'fd.receipt', 'What the guest takes home', 'Every charge and payment, with a balance of zero. Print it and give it to the guest, ask how the stay was and wish them a safe trip.', { when: () => tourElement('fd.receipt') !== null }),
    act('receipt-close', 'fd.receipt.close', 'Close the receipt', 'Press Close.', gone('fd.receipt'), { when: () => tourElement('fd.receipt') !== null, doIt: press('fd.receipt.close') }),
    act('close', 'fd.co.close', 'Close the window', 'Press Close to go back to the list. The guest now shows as Checked Out.', gone('fd.co'), { doIt: press('fd.co.close') }),
    finishPanel('check-out'),
  ],
}
