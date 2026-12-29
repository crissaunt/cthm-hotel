import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { columns, explain, finish, maybe } from './helpers'

export const fdWaitlistLesson: TutorialLesson = {
  id: 'fd-waitlist',
  title: 'Waitlist',
  summary: 'Guests waiting for dates that were full or restricted.',
  startRoute: '/front-desk/waitlist',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Waitlist', 'When a guest asks for dates that are full or restricted, you can put them on the waitlist instead of saying no. A waitlisted guest holds no room. When a room opens, book them from here, or remove them if they no longer want it. The system tells nobody by itself: the desk calls the guest.'),
    maybe('count', 'fd.wait.count', 'Waiting', 'How many guests are on the waitlist.'),
    maybe('table', 'fd.wait.table', 'The waitlist', 'One row per waiting guest. Each column is explained next.'),
    ...columns('fd.wait.table', [
      ['Guest', 'The guest’s name.'],
      ['Contact', 'The phone number or email to call the guest on when a room opens.'],
      ['Room type', 'The type of room the guest asked for.'],
      ['Stay', 'The dates wanted and the number of nights.'],
      ['Party', 'How many adults and children.'],
      ['Estimate', 'What the stay would cost at today’s prices.'],
      ['Rooms free now', 'How many rooms of that type are free for those dates right now. When it says “free”, call the guest and book them. A lock with a message means the dates are restricted: only a manager can book them, with a reason.'],
      ['Actions', 'Book turns the entry into a real booking with a room. Remove takes the guest off the list.'],
    ]),
    maybe('book', 'fd.wait.book', 'Book', 'Turns the waitlist entry into a confirmed booking. Only press it after the guest agrees on the phone. Do not press it now.'),
    maybe('remove', 'fd.wait.remove', 'Remove', 'Takes the guest off the waitlist, for example when they booked elsewhere.'),
    explain('add', 'fd.new-booking', 'Adding someone to the waitlist', 'Guests are added from New booking: when the dates are full or restricted, the booking panel offers to put the guest on the waitlist.'),
    finish('the Waitlist'),
  ],
}
