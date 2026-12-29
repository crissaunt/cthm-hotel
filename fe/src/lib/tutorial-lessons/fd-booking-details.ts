import type { TutorialLesson } from '@/lib/tutorial'
import { tourElement } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, fill, finishPanel, gone, maybe, press, shown, typed } from './helpers'

export const fdBookingDetailsLesson: TutorialLesson = {
  id: 'fd-booking-details',
  title: 'Booking details',
  summary: 'Read a booking and use every part of its panel.',
  startRoute: '/front-desk/reservations',
  available: () => can('front_desk.view'),
  panel: { target: 'fd.detail', openStep: 'open', closeStep: 'close' },
  steps: [
    explain('intro', undefined, 'Booking details', 'Everything about one booking is in one panel: the guest, the money, the requests and the buttons to change it. Use it when a guest calls about their booking, and to prepare before they arrive.'),
    act('open', 'fd.res.row', 'Open a booking', 'Press a booking in the list. Its panel opens on the right.', shown('fd.detail.chips'), { doIt: press('fd.res.row') }),
    explain('chips', 'fd.detail.chips', 'At a glance', 'The guest’s name, what is left to pay, the booking’s status and where it came from. The number at the top of the panel is the booking number: ask the guest for it when they call.'),
    maybe('unconfirmed', 'fd.detail.unconfirmed', 'Not confirmed yet', 'The booking holds a room but is not certain. Confirm it before giving it a room number or checking the guest in.'),
    explain('billing', 'fd.detail.billing', 'Billing', 'What the stay costs, what is paid and what is left. Open folio takes you to the full bill.'),
    maybe('guarantee', 'fd.detail.guarantee', 'Guarantee', 'Proof that the guest will pay even if they do not come, such as a card authorisation or a company letter. Without it a no-show cannot be charged. Never write a card number here.'),
    maybe('history', 'fd.detail.history', 'Change history', 'Every change to the booking, with who made it, when and why.'),
    maybe('deposit', 'fd.detail.deposit', 'Security deposit', 'Money held in case of damage. Collect it here or at check-in. At check-out, refund it, put it toward the bill, or withhold it for damage.'),
    explain('stay', 'fd.detail.stay', 'Stay', 'The dates, planned times, nights, guests and the price of a night before tax.'),
    explain('room', 'fd.detail.room', 'Room and guest', 'The room type and room number, or “Not assigned yet”. Under it are the guest’s contact details, how often they have stayed and their VIP level.'),
    act('requests', 'fd.detail.requests-text', 'Try it: Special requests', 'A guest calls and asks for something, for example “Baby cot”. Type it here.', typed('fd.detail.requests-text', 3), { doIt: fill('fd.detail.requests-text', 'Baby cot') }),
    explain('requests-review', 'fd.detail.requests', 'Checked or guaranteed', 'Tick the first box when you have gone through the requests with the guest. Tick Guaranteed only when the hotel has promised it, because the guest will count on it.'),
    maybe('requests-save', 'fd.detail.requests-save', 'Save requests', 'Saves the text and both ticks. Saving is off in the tutorial, so do not press it now.'),
    explain('identity', 'fd.detail.identity', 'Identity', 'Shows if the guest’s ID is on file. If they checked in without one, the reason is here too.'),
    maybe('charges', 'fd.detail.charges', 'Charges to the room', 'Whether the guest can put food, minibar and laundry on their bill. It is set at check-in and can be changed here during the stay.'),
    explain('instructions', 'fd.detail.instructions', 'Instructions', 'Messages for other departments about this stay. Choose the department, type what is needed and press Add, for example “Housekeeping: extra pillows before 3 PM”. Tick it when it is done.'),
    explain('file', 'fd.detail.file', 'Booking file', 'The checks before arrival: history looked at, requests checked, payment arranged, confirmation sent. The list shows what is still missing.'),
    explain('card', 'fd.detail.card', 'Registration card', 'Print it before the guest arrives, so check-in goes faster.'),
    maybe('change-room', 'fd.detail.change-room', 'Change room', 'Moves a guest who is already staying to another room, for example when something breaks.'),
    act('amend-open', 'fd.detail.amend', 'Try it: Change booking', 'Press Change booking to see how dates, room type or number of guests are changed.', shown('fd.amend'), { optional: true, when: () => can('reservations.amend'), doIt: press('fd.detail.amend') }),
    maybe('amend', 'fd.amend', 'Change booking', 'Change what the guest asks for here. Check price and rooms then shows if a room is free, with the old and the new price. It works outside the tutorial. If the new dates are restricted, only a manager can save them, with a reason. Tell the guest the new price before you save. The change and its reason go in the history.', { when: () => can('reservations.amend') }),
    act('amend-close', 'fd.amend.close', 'Close the change', 'Press the × to leave the booking as it is.', gone('fd.amend'), { when: () => tourElement('fd.amend') !== null, doIt: press('fd.amend.close') }),
    maybe('cancel', 'fd.detail.cancel', 'Cancel booking', 'Opens the cancellation. It shows any charge from the cancellation rule and asks for a reason. Do not press it now.', { when: () => can('reservations.cancel') }),
    explain('confirmation', 'fd.detail.confirmation', 'Booking confirmation', 'The letter with the guest’s dates, room, price and conditions. Print it or send it, then record how you gave it to the guest.'),
    maybe('confirm', 'fd.detail.confirm', 'Confirm booking', 'Turns a held or requested booking into a confirmed one. Only a confirmed guest can check in.', { when: () => can('reservations.amend') }),
    maybe('check-in', 'fd.detail.check-in', 'Check in', 'Opens the check-in panel for this guest. It works from the day they arrive. The Check-in lesson goes through it.'),
    maybe('check-out', 'fd.detail.check-out', 'Check out', 'Opens the check-out steps when the guest leaves. The Check-out lesson goes through them.'),
    act('close', 'fd.detail.close', 'Close the panel', 'Press the × to go back to the list.', gone('fd.detail'), { doIt: press('fd.detail.close') }),
    finishPanel('a booking’s details'),
  ],
}
