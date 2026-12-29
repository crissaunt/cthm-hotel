import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, columns, explain, fill, finish, gone, maybe, press, shown, typed } from './helpers'

export const fdCashboxLesson: TutorialLesson = {
  id: 'fd-cashbox',
  title: 'Cashbox',
  summary: 'Open the cash drawer at the start of a shift and count it at the end.',
  startRoute: '/front-desk/cashbox',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Cashbox', 'The cashbox is the cash drawer at the front desk. The shift opens it by counting the cash inside, the system adds every cash payment, deposit and refund as it happens, and at the end of the shift you count the cash again. Any difference must be explained. Card and e-wallet payments are not counted here.'),
    maybe('closed', 'fd.cash.closed', 'The cashbox is closed', 'No shift has opened the box yet. Cash can still be taken, but it will not be listed until the box is opened.'),
    act('opening', 'fd.cash.opening', 'Try it: Starting cash', 'Count the notes and coins in the drawer and type the total here, for example 2000.', typed('fd.cash.opening'), { optional: true, doIt: fill('fd.cash.opening', '2000') }),
    act('open', 'fd.cash.open', 'Try it: Open cashbox', 'Starts the shift with that starting cash. This is a practice cashbox, so press it.', shown('fd.cash.session'), { optional: true, doIt: press('fd.cash.open') }),
    maybe('session', 'fd.cash.session', 'The open shift', 'When the box is open, this shows who opened it and when, and every cash movement since. The example shift already has a few.'),
    maybe('figures', 'fd.cash.figures', 'The four figures', 'Starting cash: counted at the start. Cash in: payments and deposits taken. Cash out: refunds and deposits given back. Should be in the box: starting cash plus cash in minus cash out.'),
    maybe('entries', 'fd.cash.entries', 'Cash movements', 'Each cash payment, deposit or refund, with the guest, time and staff member. Green is money in, red is money out.'),
    maybe('close-form', 'fd.cash.close-form', 'End the shift', 'At the end of your shift, count all the cash in the box.'),
    act('counted', 'fd.cash.counted', 'Try it: Counted cash', 'Type the total you counted. The system compares it with what should be in the box. Try 6900.', typed('fd.cash.counted'), { optional: true, doIt: fill('fd.cash.counted', '6900') }),
    maybe('difference', 'fd.cash.difference', 'Short or over', 'Shows whether the count matches. “Short” means less cash than expected, “over” means more.'),
    act('note', 'fd.cash.note', 'Why is it short or over?', 'When the count does not match you must explain it, for example “Gave change twice to guest in 204”. Managers read these notes. Type a short reason.', typed('fd.cash.note', 3), { optional: true, doIt: fill('fd.cash.note', 'Gave change twice') }),
    act('close', 'fd.cash.close', 'Try it: Close cashbox', 'Ends the shift and saves the count. The next shift opens the box again with its own count. Press it.', gone('fd.cash.session'), { optional: true, doIt: press('fd.cash.close') }),
    maybe('history', 'fd.cash.history', 'Last shifts', 'The shifts that were closed, so a manager can check them. The one you just closed is at the top.'),
    ...columns('fd.cash.table', [
      ['Opened', 'When the shift opened the box, and who.'],
      ['Closed', 'When it was closed, and who.'],
      ['Expected', 'The cash that should have been in the box.'],
      ['Counted', 'The cash the staff member counted.'],
      ['Result', 'Whether it matched, was short or was over, with the note that explains it.'],
    ]),
    finish('the Cashbox'),
  ],
}

