import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { tourElement } from '@/lib/tutorial'
import { act, columns, explain, finish, maybe } from './helpers'

const reviewing = () => tourElement('fd.audit.close') !== null
const inReview = { when: reviewing }

export const fdNightAuditLesson: TutorialLesson = {
  id: 'fd-night-audit',
  title: 'End of Day',
  summary: 'The night audit: check the day, then close it.',
  startRoute: '/front-desk/night-audit',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'End of Day (night audit)', 'Every hotel closes its day once, usually late at night. The night audit checks that nothing is left open (guests who never arrived, guests who should have left, unpaid restaurant checks), adds each staying guest’s room charge for the night, and moves the business date to the next day. Nothing closes by itself: someone closes it from here.'),
    maybe('card', 'fd.audit.card', 'Your hotel', 'Each hotel you work in has a card with its business date and whether anything must be fixed first. Red “to resolve” means the day cannot be closed yet; green “Ready” means it can.'),
    maybe('counts', 'fd.audit.counts', 'What is still open', 'Arrivals pending: guests due today who have not checked in. Departures pending: guests due out who are still checked in. Open F&B checks: unpaid restaurant bills. Warnings: things to look at that do not stop the close.'),
    act('open', 'fd.audit.card', 'Try it: review the day', 'Press the card to open the checks. Opening it changes nothing.', reviewing, { optional: true }),
    maybe('timing', 'fd.audit.timing', 'Dates and time', 'The business date being closed, the date it will become, the hotel’s time now, and the recommended time to run the audit. Closing much earlier asks you to confirm.', inReview),
    maybe('close', 'fd.audit.close', 'Close the day', 'Closes the business date once nothing blocks it. Only staff with the night audit permission can press it. Never press it in class unless your instructor says so: it posts room charges for every guest.', inReview),
    maybe('summary', 'fd.audit.summary', 'Summary', 'Whether anything blocks the close, and how many records block it and how many warnings there are.', inReview),
    maybe('group', 'fd.audit.group', 'Checks by department', 'The checks are grouped by the department that must fix them.', inReview),
    maybe('check', 'fd.audit.check', 'One check', 'Its name and a label: Blocks the close (must be fixed first), Warning (look at it), Opened when you close (the system fixes it for you), or Clear. Under it are the bookings or bills it found.', inReview),
    maybe('checkin', 'fd.audit.checkin', 'Check in', 'For a guest who arrived but was not checked in yet. Opens the usual check-in steps.', inReview),
    maybe('noshow', 'fd.audit.noshow', 'Mark no-show', 'For a guest who never came. The system shows the no-show charge from the booking’s rules before you confirm, and whether money is still owed or owed back.', inReview),
    maybe('resolve', 'fd.audit.resolve', 'Go and fix it', 'Opens the page where this problem is fixed, such as Guests in Hotel for a late departure.', inReview),
    maybe('notes', 'fd.audit.notes', 'Notes for the manager', 'Write weather, incidents and hand-over here, then press Save notes. They print on the audit pack. After the day is closed they cannot be changed.', inReview),
    act('back', 'fd.audit.back', 'Back', 'Press End of Day to go back to the hotel list.', () => !reviewing(), inReview),
    maybe('history', 'fd.audit.history', 'Audit history', 'Every day that was closed, newest first, so managers can check them. A day appears here as soon as it is closed.'),
    maybe('filters', 'fd.audit.filters', 'Choose what to see', 'Pick the hotel and the dates. It starts with the last 30 days, and can show up to a year. Export CSV saves the list as a file for a spreadsheet.'),
    ...columns('fd.audit.table', [
      ['Business date', 'The day that was closed.'],
      ['Status', 'Closed, or Closed with warnings when something was still open but did not stop the close.'],
      ['Closed by', 'Who closed the day, and when by the hotel’s clock.'],
      ['Trigger', 'How the close was started. Manual means a person pressed the button.'],
      ['Room nights', 'How many room nights were charged.'],
      ['Posted', 'The total amount added to guests’ bills.'],
      ['No-shows', 'Guests due that day who are marked as no-shows. The same count as the No-shows report.'],
      ['Exceptions', 'How many warnings there were when the day was closed.'],
      ['Audit pack', 'The report of that night: the notes, the journal, the payments and the guest lists. Open it to read or print it.'],
    ]),
    finish('End of Day'),
  ],
}
