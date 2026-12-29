import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, changed, columns, explain, filled, finish, maybe } from './helpers'

const tabActive = (key: string) => () =>
  document.querySelector(`[data-tour="fd.guests.tab.${key}"]`)?.getAttribute('aria-pressed') === 'true'
const profileOpen = () => document.querySelector('[data-tour="fd.guests.profile"]') !== null

export const fdGuestHistoryLesson: TutorialLesson = {
  id: 'fd-guest-history',
  title: 'Guests',
  summary: 'Guest records, their stays and their value to the hotel.',
  startRoute: '/front-desk/guest-history',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Guests', 'Every guest who has booked at this hotel, with their past and future stays. Use it to recognise a returning guest, find their phone number, or book them again.'),
    act('search', 'fd.guests.search', 'Try it: search', 'Type part of a name, phone number or email. Spaces and +63 in a phone number do not matter. The list narrows as you type.', filled('fd.guests.search')),
    explain('search-clear', 'fd.guests.search', 'Clear the search', 'Delete the text to see every guest again, then press Next.', { keepFocus: true }),
    act('sort', 'fd.guests.sort', 'Try it: sort', 'Choose how the list is ordered: by lifetime value (best guests first), latest stay, or name. Pick another order.', changed('fd.guests.sort', 'value')),
    explain('tabs', 'fd.guests.tabs', 'Guest groups', 'All guests; In the hotel now; Upcoming, with a future booking; Returning, who stayed more than once; and VIP guests. The number shows how many are in each group.'),
    act('tab-returning', 'fd.guests.tab.returning', 'Try it: Returning', 'Press Returning to see guests who came back. Treat them like regulars.', tabActive('returning')),
    act('tab-all', 'fd.guests.tab.all', 'Back to All guests', 'Press All guests.', tabActive('all')),
    explain('table', 'fd.guests.table', 'The guest list', 'One row per guest. Each column is explained next.'),
    ...columns('fd.guests.table', [
      ['Guest', 'The guest’s name, with a crown for a VIP. Press the name to open the guest.'],
      ['Contact', 'Phone number and email.'],
      ['Bookings', 'One small key tag per booking, oldest on the left, coloured by what happened (see the key under the table), then the number of stays and nights.'],
      ['Last here', 'When the guest last left, or “In the hotel” with their room if they are staying now. “Next” shows a future booking.'],
      ['Lifetime value', 'What the guest has spent on rooms at this hotel, tax included. Food and extras are not counted.'],
    ]),
    maybe('legend', 'fd.guests.legend', 'Key colours', 'What each key-tag colour means: stayed, in the hotel now, upcoming, cancelled or no-show, and waitlist or quote.'),
    maybe('pager', 'fd.guests.pager', 'Pages', 'Long lists are split into pages.'),
    act('open', 'fd.guests.name', 'Try it: open a guest', 'Press a guest’s name to open their record.', profileOpen, { optional: true }),
    maybe('profile', 'fd.guests.profile', 'The guest record', 'The guest’s name, and VIP level if they have one.', { when: profileOpen }),
    maybe('contact', 'fd.guests.contact', 'Contact details', 'Phone, email and the guest number the system gave them. “Not recorded” means it was never taken: ask for it next time.', { when: profileOpen }),
    maybe('book', 'fd.guests.book', 'Book a stay', 'Opens New booking with this guest’s name, phone and email already filled in.', { when: profileOpen }),
    maybe('totals', 'fd.guests.totals', 'Totals', 'Number of stays and nights, the average spent per night, and the lifetime value.', { when: profileOpen }),
    maybe('bookings', 'fd.guests.bookings', 'Bookings', 'Every booking of this guest, grouped into upcoming, past and cancelled. Press one to open its details.', { when: profileOpen }),
    act('back', 'fd.guests.back', 'Back to the list', 'Press All guests to go back to the list.', () => !profileOpen(), { when: profileOpen }),
    finish('the Guests page'),
  ],
}

