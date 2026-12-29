import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, fill, finishPanel, gone, maybe, press, shown, textChanges, ticked, typed } from './helpers'

export const fdNewBookingLesson: TutorialLesson = {
  id: 'fd-new-booking',
  title: 'New booking',
  summary: 'Fill in the New booking panel, from the dates to the deposit.',
  startRoute: '/front-desk',
  available: () => can('front_desk.view'),
  panel: { target: 'fd.nb', openStep: 'open', closeStep: 'close' },
  steps: [
    explain('intro', undefined, 'Taking a booking', 'A guest calls and wants a room. In this lesson you fill in the whole booking with example data. Nothing is saved, so try anything you like.'),
    act('open', 'fd.new-booking', 'Open New booking', 'This button is on every front desk page. Press it to open the booking panel on the right.', shown('fd.nb'), { doIt: press('fd.new-booking') }),
    explain('panel', 'fd.nb.slip', 'The booking slip', 'The form is on the left, in the order of a phone call: when, which room, who, what they need, how they pay. This slip on the right fills in as you go, so you can read it back to the guest.'),

    // Stay
    explain('check-in', 'fd.nb.check-in', 'Check-in', 'The day the guest arrives. It starts on the hotel’s business date. For a later stay, pick that day here.'),
    explain('check-out', 'fd.nb.check-out', 'Check-out', 'The day the guest leaves. It must be after check-in. The guest does not pay for this night.'),
    act('nights', 'fd.nb.nights', 'Try it: Nights', 'Guests often say “for two nights” instead of a date. Press + to add a night: check-out moves by itself.', textChanges('fd.nb.nights'), { doIt: press('fd.nb.nights', 'button:last-of-type') }),
    explain('arrival-time', 'fd.nb.arrival-time', 'Arrival time', 'When the guest expects to arrive. It starts at the hotel’s check-in time. Ask for it: housekeeping uses it to decide which rooms to clean first.'),
    explain('departure-time', 'fd.nb.departure-time', 'Departure time', 'When the guest plans to leave. It starts at the hotel’s check-out time.'),
    act('adults', 'fd.nb.adults', 'Try it: Adults', 'Count everyone who will sleep in the room, not only the caller. Press + to make it two adults.', textChanges('fd.nb.adults'), { doIt: press('fd.nb.adults', 'button:last-of-type') }),
    explain('children', 'fd.nb.children', 'Children', 'Count children apart from adults. Room types that are too small for the group cannot be picked.'),

    // Room
    explain('rooms', 'fd.nb.rooms', 'Room types', 'Each line is one room type. The tag shows how many rooms are free for all the nights you chose, then who fits in it and the base price for a night. “Restricted” means the hotel does not sell that room for these dates, for example because guests must stay longer.'),
    act('pick-room', 'fd.nb.rooms', 'Try it: choose a room', 'Press the room type the guest wants. Its price appears on the slip. A type marked Full can only go on the waitlist. For a Restricted one, a manager can give a reason and book it. Otherwise offer other dates or the waitlist.', ticked('fd.nb.rooms'), { doIt: press('fd.nb.rooms', 'input:not(:disabled)') }),
    maybe('rate-plan', 'fd.nb.rate-plan', 'Rate plan', 'The price list for this guest. Keep the normal rate unless the guest has a right to another one, such as a company rate. Read the cancellation rule under it to the guest.'),

    // Guest
    act('first-name', 'fd.nb.first-name', 'First name', 'Type the guest’s first name, for example Maria. Ask how it is spelled and check it against their ID when they arrive.', typed('fd.nb.first-name'), { doIt: fill('fd.nb.first-name', 'Maria') }),
    act('last-name', 'fd.nb.last-name', 'Last name', 'Type the last name, for example Santos. Leave it empty only for a guest who has one name.', typed('fd.nb.last-name'), { doIt: fill('fd.nb.last-name', 'Santos') }),
    act('phone', 'fd.nb.phone', 'Phone', 'Type a mobile number, for example 0917 123 4567. A phone or an email is needed, so the desk can reach the guest. If the number is already on file, the panel says whose it is.', typed('fd.nb.phone', 7), { doIt: fill('fd.nb.phone', '0917 123 4567') }),
    explain('email', 'fd.nb.email', 'Email', 'Used for the booking confirmation. Read it back letter by letter.'),
    explain('nationality', 'fd.nb.nationality', 'Nationality', 'Optional now. It is needed at check-in, so filling it in here saves time later.'),
    act('search', 'fd.nb.search', 'Try it: Search past guests', 'Always check if the guest has stayed before, so they do not get a second record. The search uses the name, phone and email you typed. Press it.', shown('fd.nb.search-results'), { doIt: press('fd.nb.search') }),
    maybe('search-results', 'fd.nb.search-results', 'What the search finds', 'Past guests that match, with their stays. Press Use this guest to book the same person again. If nobody matches, keep what you typed and a new guest record is made.'),
    act('history', 'fd.nb.history', 'I checked the guest’s history', 'Tick this once you have searched. The booking cannot be confirmed without it.', ticked('fd.nb.history'), { doIt: press('fd.nb.history', 'input') }),
    maybe('others', 'fd.nb.others', 'Others staying', 'You booked more than one person, so there is a place for each name. It is optional: names given here are already filled in at check-in.'),

    // Requests
    act('requests', 'fd.nb.requests', 'Special requests', 'Ask “Is there anything you need for your stay?” and type the answer, for example “High floor, quiet room”.', typed('fd.nb.requests', 3), { doIt: fill('fd.nb.requests', 'High floor, quiet room') }),
    explain('needs', 'fd.nb.needs', 'Special needs', 'Things the hotel must know for the guest’s safety or access, such as a wheelchair or an allergy.'),
    explain('services', 'fd.nb.services', 'Other services', 'Services to arrange before the guest comes, such as an airport pickup.'),
    explain('extras', 'fd.nb.extras', 'Early, late and parking', 'Tick these when the guest asks to come before check-in time, leave after check-out time, or leave a car with the hotel.'),
    act('requests-reviewed', 'fd.nb.requests-reviewed', 'Requests are not promises', 'Tell the guest that requests depend on what is free that day, then tick this. The booking cannot be confirmed without it.', ticked('fd.nb.requests-reviewed'), { doIt: press('fd.nb.requests-reviewed', 'input') }),

    // Payment
    act('arrangement', 'fd.nb.arrangement', 'Payment arrangement', 'How the stay will be paid. Pay at hotel takes no money now. Bill to company needs a company. Choose Deposit paid to practise taking a deposit.', shown('fd.nb.deposit'), { doIt: fill('fd.nb.arrangement', 'Deposit paid') }),
    explain('company', 'fd.nb.company', 'Company', 'The company the guest works for. It is required when the arrangement is Bill to company.'),
    act('deposit', 'fd.nb.deposit', 'Deposit amount', 'Type how much the guest pays now. The line under the box shows 20% to 30% of the stay as a guide. Try 1000.', typed('fd.nb.deposit', 3), { doIt: fill('fd.nb.deposit', '1000') }),
    maybe('payment-mode', 'fd.nb.payment-mode', 'Paid by', 'How the deposit was paid. Card, GCash, Maya, bank transfer and cheque also need a reference number.'),
    maybe('reference', 'fd.nb.reference', 'Reference', 'The number on the receipt or transfer, so the money can be traced. Never type a card number here.'),

    // More details
    act('more', 'fd.nb.more', 'Try it: More details', 'Press this line to open the optional fields.', shown('fd.nb.more-fields'), { doIt: press('fd.nb.more') }),
    maybe('more-fields', 'fd.nb.more-fields', 'More details', 'The guest’s title, address and other contacts, the travel agent, and what kind of stay it is. All optional: fill in what you know.'),
    maybe('vip', 'fd.nb.vip', 'VIP level', 'Set this for guests who get special care. The desk and housekeeping see it before they arrive.'),
    maybe('booked-via', 'fd.nb.booked-via', 'Booked via', 'How the booking reached the hotel, such as Phone or Walk-in. Managers use it to see where guests come from.'),

    // Finish
    explain('slip', 'fd.nb.slip', 'Read it back', 'Before you confirm, read the slip to the guest: name, dates, number of people, room and total. This is the best moment to catch a mistake.'),
    explain('finish', 'fd.nb.finish', 'Still needed', 'While something is missing, it is listed here. Press a line to jump to that field. When nothing is missing it says “Ready to confirm”.'),
    maybe('confirm', 'fd.nb.confirm', 'Confirm booking', 'Saves the booking. Then a Booking confirmation button appears here: give the confirmation to the guest and record how you sent it. Saving is off in the tutorial, so do not press it now.'),
    act('close', 'fd.nb.cancel', 'Close the panel', 'Press Cancel to close the panel without saving.', gone('fd.nb'), { doIt: press('fd.nb.cancel') }),
    finishPanel('a new booking'),
  ],
}
