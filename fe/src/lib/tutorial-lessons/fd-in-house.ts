import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, columns, explain, finish, maybe, textChanges } from './helpers'

const tabActive = (key: string) => () =>
  document.querySelector(`[data-tour="fd.inhouse.tab.${key}"]`)?.getAttribute('aria-pressed') === 'true'

export const fdInHouseLesson: TutorialLesson = {
  id: 'fd-in-house',
  title: 'Guests in Hotel',
  summary: 'Arrivals, guests staying and departures, with check-in and check-out.',
  startRoute: '/front-desk/in-house',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Guests in Hotel', 'This page lists the guests arriving, staying and leaving on a day. It is where the desk checks guests in, adds charges to their bill and checks them out.'),
    explain('dates', 'fd.inhouse.dates', 'Which day you are looking at', 'This bar picks the day the lists are for. It starts on the business date.'),
    explain('date', 'fd.inhouse.date', 'The day shown', 'The day the three lists below are for.'),
    act('next-day', 'fd.inhouse.next', 'Try it: the next day', 'The right arrow moves one day ahead, to see who arrives and leaves tomorrow. Press it.', textChanges('fd.inhouse.date')),
    act('prev-day', 'fd.inhouse.prev', 'Back a day', 'The left arrow moves one day back. Press it to return to the day you started on.', textChanges('fd.inhouse.date')),
    explain('until', 'fd.inhouse.until', 'Until', 'Pick a later date here to see a range of days at once, for example every arrival up to the weekend. Clear it to go back to one day.'),
    explain('tabs', 'fd.inhouse.tabs', 'The three lists', 'Arrivals: guests due to check in. In house: guests staying now. Departures: guests due to leave. The number shows how many guests are in each list.'),
    act('tab-inhouse', 'fd.inhouse.tab.inhouse', 'Try it: In house', 'Press In house to see the guests staying in the hotel now.', tabActive('inhouse')),
    act('tab-departures', 'fd.inhouse.tab.departures', 'Try it: Departures', 'Press Departures to see who is leaving.', tabActive('departures')),
    act('tab-arrivals', 'fd.inhouse.tab.arrivals', 'Back to Arrivals', 'Press Arrivals to go back to the guests checking in.', tabActive('arrivals')),
    explain('table', 'fd.inhouse.table', 'The guest table', 'One row per booking in the list you picked. Each column is explained next.'),
    ...columns('fd.inhouse.table', [
      ['Room', 'The room number, shown like a key tag. A dashed “No room yet” tag means the booking has no room: one must be given before check-in. Under it is the room type.'],
      ['Guest', 'The main guest’s name and the booking number. Pressing the name opens the guest’s registration card.'],
      ['Stay', 'The arrival and departure dates and the number of nights. A red line means the guest is late to arrive or late to leave.'],
      ['Source', 'Where the booking came from, such as walk-in, phone or a travel agent.'],
      ['Balance', 'What the guest still has to pay for the whole stay, in orange, or what they paid too much, in green (“in credit”). “Paid” means nothing is left to pay. “Company or agent pays” means the room is billed to someone else.'],
      ['Action', 'The buttons for the next thing to do with this guest. They change with the list you are on.'],
    ]),
    maybe('guest-link', 'fd.inhouse.guest-link', 'Registration card', 'Pressing a guest’s name opens their registration card: the form with their details, ID and signature that the guest fills in at check-in.'),
    maybe('checkin', 'fd.inhouse.checkin', 'Check in', 'On the Arrivals list, Check in opens the check-in panel: you confirm the guest’s ID, room and payment there. The button is off until the day the guest arrives. The Check-in lesson walks through it, so leave it for now.'),
    maybe('charge', 'fd.inhouse.charge', 'Add charge', 'On In house, Add charge opens the guest’s bill to add something they used, such as food or laundry.'),
    maybe('checkout', 'fd.inhouse.checkout', 'Check out', 'Check out opens the check-out steps: the last night, who pays, payments and the receipt. Nothing is saved until the last step. The Check-out lesson walks through it, so leave it for now.'),
    maybe('pager', 'fd.inhouse.pager', 'Pages', 'When a list is long it is split into pages. Use these buttons to move between them.'),
    finish('Guests in Hotel'),
  ],
}

