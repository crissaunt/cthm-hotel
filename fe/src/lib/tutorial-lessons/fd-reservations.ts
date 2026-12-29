import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, columns, explain, filled, finish, gone, maybe, shown } from './helpers'

const viewActive = (key: string) => () =>
  document.querySelector(`[data-tour="fd.res.view.${key}"]`)?.getAttribute('aria-pressed') === 'true'

export const fdReservationsLesson: TutorialLesson = {
  id: 'fd-reservations',
  title: 'Bookings',
  summary: 'Find a booking, filter the list, and open its details.',
  startRoute: '/front-desk/reservations',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Bookings', 'Every booking still to arrive, grouped by arrival date. Guests who are already staying are in Guests in Hotel, and past stays are in Guests. Use this page to find a booking, see what still needs doing before the guest arrives, and open it to make changes.'),
    explain('date', 'fd.res.date', 'Business date', 'The hotel’s working day. “Today” and “Overdue” in the list are worked out from this date.'),
    act('search', 'fd.res.search', 'Try it: search', 'Type part of a guest’s name, a booking number, a room number or a room type. The list narrows as you type. Type anything to carry on.', filled('fd.res.search')),
    explain('search-clear', 'fd.res.search', 'Clearing the search', 'Delete the text, or press the small × in the box, to see every booking again. Do that now, then press Next.', { keepFocus: true }),
    explain('from', 'fd.res.from', 'Arriving from', 'Show only bookings arriving on or after this date.'),
    explain('to', 'fd.res.to', 'Arriving to', 'Show only bookings arriving on or before this date. Together the two dates give a range, for example next week.'),
    explain('views', 'fd.res.views', 'Quick filters', 'Each tab shows one group of bookings, with how many there are. Red and orange numbers need attention.'),
    explain('view-all', 'fd.res.view.all', 'All', 'Every booking still to arrive in the dates chosen.'),
    act('view-today', 'fd.res.view.today', 'Try it: Arriving today', 'Press Arriving today to see only today’s arrivals.', viewActive('today')),
    explain('view-tomorrow', 'fd.res.view.tomorrow', 'Tomorrow', 'Tomorrow’s arrivals, so you can prepare rooms and requests the day before.'),
    explain('view-week', 'fd.res.view.week', 'Next 7 days', 'Arrivals in the coming week.'),
    explain('view-overdue', 'fd.res.view.overdue', 'Overdue', 'Guests who should have arrived on an earlier day and have not. Call them, or mark the booking a no-show.'),
    explain('view-unconfirmed', 'fd.res.view.unconfirmed', 'Not confirmed', 'Bookings still Requested, Held or Pending Payment. They hold a room but must be confirmed before the guest can check in.'),
    explain('view-no-room', 'fd.res.view.no-room', 'Needs a room', 'Bookings with no room given yet. Give each one a room before the guest arrives.'),
    explain('view-incomplete', 'fd.res.view.incomplete', 'File incomplete', 'Bookings whose booking file has steps left, such as checking the guest’s history, the payment arrangement or sending the confirmation.'),
    act('view-back', 'fd.res.view.all', 'Back to All', 'Press All to see every booking again.', viewActive('all')),
    explain('table', 'fd.res.table', 'The booking list', 'Bookings are grouped under their arrival date. Each column is explained next.'),
    maybe('group', 'fd.res.group', 'Date heading', 'Each group starts with its arrival date and how many guests arrive. Red means overdue, purple means today.'),
    ...columns('fd.res.table', [
      ['Guest', 'The main guest and the booking number. A label shows a group booking, or a booking that is not confirmed yet.'],
      ['Stay', 'Arrival → departure, then nights, adults and the planned arrival or departure time if the guest gave one.'],
      ['Room', 'The room given, and the room type under it. Orange “Needs a room” means none is given yet.'],
      ['Source', 'Where the booking came from: walk-in, phone, email, website, travel agent and so on.'],
      ['Booking file', 'The checks done before arrival. “Complete” in green, or how many steps are still to do. Point at it to see which.'],
      ['Payment', 'The price of the whole stay. Under it is what is still due, or “Nothing paid” when the guest has paid nothing yet. The green bar shows how much is paid. “Paid” means the whole stay is paid, and “Company or agent pays” means the guest owes nothing for the room.'],
    ]),
    act('open-row', 'fd.res.row', 'Try it: open a booking', 'Press a booking row to open its details.', shown('fd.detail'), { optional: true }),
    maybe('detail', 'fd.detail', 'Booking details', 'Everything about the booking: the guest, stay, room, rates, bill and history, with buttons to confirm, change, check in or cancel it. The Booking details lesson covers each part.'),
    act('detail-close', 'fd.detail.close', 'Close the details', 'Press the × to close the booking and go back to the list.', gone('fd.detail'), { optional: true, when: () => document.querySelector('[data-tour="fd.detail"]') !== null }),
    maybe('pager', 'fd.res.pager', 'Pages', 'Long lists are split into pages. Use these buttons to move between them.'),
    finish('the Bookings page'),
  ],
}
