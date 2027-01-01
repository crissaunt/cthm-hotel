import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, finish, maybe, textChanges } from './helpers'

const pressed = (name: string) => () => document.querySelector(`[data-tour="${name}"]`)?.getAttribute('aria-pressed') === 'true'

export const fdCalendarLesson: TutorialLesson = {
  id: 'fd-calendar',
  title: 'Booking Calendar',
  summary: 'Rooms left to sell and prices, by room type and night.',
  startRoute: '/front-desk/calendar',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Booking Calendar', 'When a guest phones and asks “Do you have a room on these dates, and how much?”, this is the page to look at. It shows, for each room type and night, how many rooms are left to sell and the price of each rate plan. To see which guest is in which room, use Room Plan instead.'),
    explain('prev', 'fd.cal.prev', 'Earlier', 'Moves the calendar back by the number of nights shown.'),
    explain('today', 'fd.cal.today', 'Today', 'Jumps back to the business date.'),
    act('next', 'fd.cal.next', 'Try it: later', 'Press the right arrow to look further ahead.', textChanges('fd.cal.start')),
    act('back-today', 'fd.cal.today', 'And back to today', 'Press Today.', textChanges('fd.cal.start')),
    explain('start', 'fd.cal.start', 'First night shown', 'Pick a date to start the calendar there, for example the night a guest asks about.'),
    explain('days', 'fd.cal.days', 'Nights shown', 'Show 7, 14 or 30 nights at once.'),
    act('days-14', 'fd.cal.days.14', 'Try it: 14 days', 'Press 14 days.', pressed('fd.cal.days.14')),
    explain('type', 'fd.cal.type', 'Room type', 'Show all room types, or only the one the guest wants.'),
    explain('range', 'fd.cal.range', 'Dates shown', 'The first and last night on screen.'),
    explain('grid', 'fd.cal.grid', 'The calendar', 'Nights across the top, room types down the side. Scroll sideways for more nights.'),
    explain('dates', 'fd.cal.dates', 'Night of', 'Each column is one night. Green is the business date, purple is a weekend.'),
    explain('occupancy', 'fd.cal.occupancy', 'Occupancy', 'How full the whole hotel is that night, as a percentage. Point at a number to see rooms sold out of rooms in the hotel.'),
    explain('left', 'fd.cal.left', 'Rooms left, all types', 'How many rooms of any type can still be sold that night. A red negative number means the hotel is overbooked.'),
    maybe('type-row', 'fd.cal.type-row', 'A room type', 'The room type’s name, how many rooms of it can be sold and how many are out of order, then the rooms left each night.'),
    maybe('free', 'fd.cal.free', 'Rooms left', 'Green: rooms left. Orange: the last room. Red: sold out or overbooked. Pressing a number opens New booking for that room type and night, ready to fill in.'),
    maybe('sold', 'fd.cal.sold', 'Sold', 'How many rooms of this type are booked that night.'),
    maybe('blocked', 'fd.cal.blocked', 'Blocked', 'Rooms taken out of sale that night, for example for repairs.'),
    maybe('unassigned', 'fd.cal.unassigned', 'No room number yet', 'Rooms sold but not yet given a room number. Give them a room on the Room Plan.'),
    maybe('rate', 'fd.cal.rate', 'Rate plans', 'The price per night before tax for each rate plan, such as room only or with breakfast. “Default” is the plan used unless you choose another. A coloured price has a season applied, such as a holiday rate.'),
    maybe('rate-rules', 'fd.cal.rate', 'Closed dates and rules', '“Closed” means the price is not for sale that night. A small lock means there is a rule, such as a minimum stay: point at the price to read it.'),
    explain('legend', 'fd.cal.legend', 'Colour key', 'What the colours, “Closed” and the lock mean. Prices are for one night at the room’s standard number of guests.'),
    finish('the Booking Calendar'),
  ],
}
