import type { TutorialLesson, TutorialStep } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { tourElement } from '@/lib/tutorial'
import { act, columns, explain, finish, maybe } from './helpers'

const current = (key: string) => () => tourElement(`fd.rep.tab.${key}`)?.getAttribute('aria-current') === 'page'

/** The same five columns appear in every day list. */
const dayColumns = (table: string): TutorialStep[] =>
  columns(table, [
    ['Booking', 'The booking number.'],
    ['Guest', 'The main guest’s name.'],
    ['Room', 'The room given to the booking.'],
    ['Stay', 'Arrival and departure dates.'],
    ['Status', 'Where the booking stands: confirmed, checked in, checked out, no-show or cancelled.'],
  ])

export const fdReportsLesson: TutorialLesson = {
  id: 'fd-reports',
  title: 'Reports',
  summary: 'Day lists and the room count and sales report.',
  startRoute: '/front-desk/reports',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Reports', 'Printable lists of the day for the date you choose: arrivals and departures, no-shows and cancellations, guests in the hotel, and the room count and sales report managers read every morning. Reports only show information; they change nothing.'),
    explain('date', 'fd.rep.date', 'Date', 'The day the lists are for. It starts on the business date; pick another day to look back or ahead.'),
    explain('tabs', 'fd.rep.tabs', 'The reports', 'Each button opens one report.'),
    maybe('arrivals', 'fd.rep.arrivals', 'Arrivals', 'Everyone due to arrive on this date. Print it in the morning so the desk is ready.'),
    ...dayColumns('fd.rep.arrivals'),
    maybe('departures', 'fd.rep.departures', 'Departures', 'Everyone due to leave on this date, with the same columns.'),
    act('tab-noshows', 'fd.rep.tab.no-shows', 'Try it: No-shows & cancellations', 'Press No-shows & cancellations.', current('no-shows')),
    maybe('noshows', 'fd.rep.noshows', 'No-shows', 'Bookings due on this date that were marked as no-shows: the guest never came.'),
    maybe('cancellations', 'fd.rep.cancellations', 'Cancellations', 'Bookings cancelled on this date, with the reason given. The extra Reason column says why.'),
    act('tab-inhouse', 'fd.rep.tab.in-house', 'Try it: In house', 'Press In house.', current('in-house')),
    maybe('inhouse', 'fd.rep.inhouse', 'Guests in the hotel', 'Everyone who has a room on the night of this date. Checked In means the guest is in the hotel; Confirmed means the guest has not arrived yet.'),
    act('tab-room-count', 'fd.rep.tab.room-count', 'Try it: Room count & sales', 'Press Room count & sales.', current('room-count')),
    maybe('rc-date', 'fd.rc.date', 'Business date', 'The day of the report. It cannot be after the hotel’s open business date.'),
    maybe('rc-print', 'fd.rc.print', 'Print', 'Prints the report for the manager’s morning meeting.'),
    maybe('rc-status', 'fd.rc.status', 'Open or closed', 'An open day shows projections (what will be charged tonight). A closed day shows only what End of Day actually posted.'),
    maybe('rc-revenue', 'fd.rc.revenue', 'Room revenue', 'Room money before tax: posted (already on bills), projected (still to be charged tonight), and the estimated total. Also the tax and any corrections.'),
    maybe('rc-rooms', 'fd.rc.rooms', 'Rooms', 'How the hotel’s rooms are used: occupied by guests, house use, blocked, out of order, vacant, and how many could still be sold.'),
    maybe('rc-performance', 'fd.rc.performance', 'Performance', 'Occupancy: the share of rooms sold. ADR (average daily rate): room revenue divided by rooms sold. RevPAR (revenue per available room): room revenue divided by all rooms. Managers use these three numbers to judge a day.'),
    maybe('rc-activity', 'fd.rc.activity', 'Arrivals and departures', 'How many guests were due to arrive and did, and how many were due to leave and did.'),
    maybe('rc-table', 'fd.rc.table', 'Room by room', 'Every room for the night.'),
    ...columns('fd.rc.table', [
      ['Room', 'The room number.'],
      ['Type', 'The room type.'],
      ['Guest', 'The guest in the room.'],
      ['PAX', 'The number of people in the room (hotels say “pax”).'],
      ['Stay', 'Arrival and departure dates.'],
      ['Rate', 'The room price for the night.'],
      ['Posted', 'What End of Day has already charged.'],
      ['Projected', 'What will be charged when the day is closed.'],
      ['Status', 'The room’s status that night.'],
      ['Remarks', 'Anything unusual about the room that night.'],
    ]),
    maybe('rc-availability', 'fd.rc.availability', 'Availability by room type', 'For each room type: how many rooms, how many are occupied, and how many can still be sold.'),
    maybe('rc-discrepancies', 'fd.rc.discrepancies', 'Discrepancies', 'Rooms where the records disagree, for example a room shown occupied with no guest. Report these to the manager.'),
    maybe('rc-reconciliation', 'fd.rc.reconciliation', 'Reconciliation', 'Checks that this report matches what the night audit posted.'),
    maybe('rc-howto', 'fd.rc.howto', 'How to read this report', 'A short guide to the report, on the page itself.'),
    finish('Reports'),
  ],
}
