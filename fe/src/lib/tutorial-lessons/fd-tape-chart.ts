import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, finish, gone, maybe, shown, textChanges } from './helpers'

const pressed = (name: string) => () => document.querySelector(`[data-tour="${name}"]`)?.getAttribute('aria-pressed') === 'true'
const isOpen = (name: string) => () => document.querySelector(`[data-tour="${name}"]`) !== null

export const fdTapeChartLesson: TutorialLesson = {
  id: 'fd-tape-chart',
  title: 'Room Plan',
  summary: 'The chart of every room against the days ahead.',
  startRoute: '/front-desk/tape-chart',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Room Plan', 'Hotels call this a tape chart. Each row is a room, each column is a day, and each coloured bar is a guest’s stay. At a glance you can see which rooms are free on which days.'),
    explain('type', 'fd.plan.type', 'Room type', 'Show every room type, or only one, for example only Deluxe rooms when a guest asks for one.'),
    explain('days', 'fd.plan.days', 'Days shown', 'How many days the chart shows at once: 1, 3, 7, 15 or 30.'),
    act('days-7', 'fd.plan.days.7', 'Try it: 7 days', 'Press 7 days to see a whole week.', pressed('fd.plan.days.7')),
    explain('auto', 'fd.plan.auto', 'Auto-assign arrivals', 'Suggests a room for each of the day’s arrivals that has none, and on the business date for overdue guests too, matching the room type. Check special requests yourself. You see the suggestions before anything is saved.'),
    explain('window', 'fd.plan.window', 'Moving through the dates', 'The arrows and the date move the chart earlier or later.'),
    act('forward', 'fd.plan.forward', 'Try it: forward', 'Press the right arrow to move the chart forward by the number of days shown.', textChanges('fd.plan.start')),
    act('back', 'fd.plan.back', 'And back', 'Press the left arrow to move back again.', textChanges('fd.plan.start')),
    explain('start', 'fd.plan.start', 'Start date', 'Or pick the first day of the chart here, to jump straight to a date.'),
    explain('chart', 'fd.plan.chart', 'The chart', 'Rooms down the left, days across the top. Scroll sideways when many days are shown.'),
    explain('header', 'fd.plan.header', 'Days', 'One column per day. Weekends are in purple, because the hotel is often busier then.'),
    maybe('group', 'fd.plan.group', 'Room type heading', 'Rooms are grouped by type. The heading shows how many rooms of the type there are and how many are in use.'),
    maybe('rate', 'fd.plan.rate', 'Rate', 'The price per night before tax for this room type on each day. A purple price is a season price, such as a holiday rate.'),
    maybe('unassigned', 'fd.plan.unassigned', 'Unassigned', 'How many bookings of this type have no room number yet on each day. Give them rooms before the guests arrive.'),
    maybe('room', 'fd.plan.room', 'A room', 'The room number and its cleaning state, then its days. An empty day means the room is free that night.'),
    maybe('booking', 'fd.plan.booking', 'A stay', 'A bar is one guest’s stay, from arrival to departure, with the guest’s name. Its colour shows the status (see the key below).'),
    maybe('block', 'fd.plan.block', 'Blocked', 'A striped bar is a room taken out of sale, with the reason, for example repairs.'),
    explain('legend', 'fd.plan.legend', 'Colour key', 'Purple: confirmed. Light orange: not confirmed yet. Green: checked in. Grey: checked out. Striped: blocked.'),
    act('open-auto', 'fd.plan.auto', 'Try it: Auto-assign', 'Press Auto-assign arrivals to see the suggested rooms.', shown('fd.plan.auto.panel')),
    explain('auto-panel', 'fd.plan.auto.panel', 'Suggested rooms', 'Each arrival with the room suggested for them. “Overdue” means the guest was due on an earlier day. “No free room of this type” means you must find one yourself. “Review” means the room is dirty and must be cleaned before check-in. Bookings not confirmed yet are listed apart: confirm them in Bookings first.'),
    maybe('auto-assign', 'fd.plan.auto.assign', 'Assign suggested rooms', 'Gives every arrival its suggested room in one go. Do not press it now.'),
    act('auto-close', 'fd.plan.auto.close', 'Close', 'Press Close to shut the panel without assigning.', gone('fd.plan.auto.panel'), { when: isOpen('fd.plan.auto.panel') }),
    act('open-stay', 'fd.plan.booking', 'Try it: open a stay', 'Press a coloured bar to see that stay.', shown('fd.plan.stay'), { optional: true }),
    maybe('stay-summary', 'fd.plan.stay.summary', 'The stay', 'The guest’s room and check-in and check-out dates.'),
    maybe('stay-move', 'fd.plan.stay.move', 'Move room', 'Moves a guest who is staying to another room, for example if their air conditioning breaks. It only works for checked-in guests.'),
    maybe('stay-dates', 'fd.plan.stay.dates', 'Change dates', 'Not available yet. Change dates from the booking in Bookings.'),
    maybe('stay-checkout', 'fd.plan.stay.checkout', 'Check out', 'Not available here yet. Check guests out from Guests in Hotel.'),
    maybe('stay-arrival', 'fd.plan.stay.arrival', 'Arrival time', 'The time the guest said they will arrive.'),
    maybe('stay-departure', 'fd.plan.stay.departure', 'Departure time', 'The time the guest plans to leave. Leave a time empty to clear it.'),
    maybe('stay-set', 'fd.plan.stay.set', 'Set', 'Saves the two times on the booking.'),
    maybe('stay-open', 'fd.plan.stay.open', 'Open reservation', 'Not available yet. Find the booking in Bookings to open it.'),
    act('stay-close', 'fd.plan.stay.close', 'Close', 'Press Close to go back to the chart.', gone('fd.plan.stay'), { when: isOpen('fd.plan.stay') }),
    finish('the Room Plan'),
  ],
}
