import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { tourElement } from '@/lib/tutorial'
import { act, changed, columns, explain, filled, finish, gone, maybe, shown } from './helpers'

const wizardOpen = () => tourElement('fd.group.wizard') !== null
const inWizard = { when: wizardOpen }
const detailOpen = () => tourElement('fd.group.detail') !== null
const roomCount = () => Number(tourElement('fd.group.total')?.textContent?.replace(/\D/g, '') || 0)

export const fdGroupBookingLesson: TutorialLesson = {
  id: 'fd-group-booking',
  title: 'Group Bookings',
  summary: 'Several rooms booked together: quotations, rooming lists and group check-in.',
  startRoute: '/front-desk/group-booking',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Group Bookings', 'A group is several rooms booked together, such as a wedding party, a tour or a company event. You first send the organiser a quotation (a price offer that holds no rooms). When they agree, you book the group, which holds the rooms. Later you add the guests’ names (the rooming list) and check everyone in together.'),
    act('search', 'fd.group.search', 'Try it: search', 'Type part of a group name or company.', filled('fd.group.search')),
    explain('search-clear', 'fd.group.search', 'Clear the search', 'Delete the text, then press Next.', { keepFocus: true }),
    act('status', 'fd.group.status', 'Try it: Status', 'Show only quoted, confirmed or cancelled groups. Pick one.', changed('fd.group.status', 'all')),
    explain('from', 'fd.group.from', 'Arrival from', 'Show only groups arriving on or after this date.'),
    explain('to', 'fd.group.to', 'Arrival to', 'Show only groups arriving on or before this date.'),
    explain('table', 'fd.group.table', 'The groups', 'One row per group. Press a row to open it.'),
    ...columns('fd.group.table', [
      ['Group', 'The group’s name, for example “Santos Wedding”.'],
      ['Code', 'The group number the system gave it.'],
      ['Company', 'The company paying, if any.'],
      ['Arrive', 'The day the group arrives.'],
      ['Depart', 'The day the group leaves.'],
      ['Status', 'Quoted: an offer only, no rooms held. Confirmed: rooms are booked. Cancelled.'],
    ]),
    act('new', 'fd.group.new', 'Try it: New group booking', 'Press New group booking. It walks you through four steps. Nothing is saved until the last step.', shown('fd.group.wizard')),
    maybe('steps', 'fd.group.steps', 'The four steps', 'Group, Rooms, Guest names, and Price and confirm. The step you are on is in purple.', inWizard),
    act('name', 'fd.group.name', 'Group name', 'Required. A name everyone will recognise, for example “Santos Wedding”. Type one now.', filled('fd.group.name'), inWizard),
    maybe('type', 'fd.group.type', 'Group type', 'Corporate, wedding, event, tour or other.', inWizard),
    act('arrival', 'fd.group.arrival', 'Arrival', 'Required. The day the group arrives. Pick a date.', filled('fd.group.arrival'), inWizard),
    act('departure', 'fd.group.departure', 'Departure', 'Required. The day the group leaves. It must be after the arrival. Pick a date.', filled('fd.group.departure'), inWizard),
    maybe('payer', 'fd.group.payer', 'Who pays', 'The main room’s guest pays for the group, or a company does.', inWizard),
    act('main', 'fd.group.main', 'Main guest or company', 'Required. The person in charge of the group, or the company’s name if a company pays. Type a name.', filled('fd.group.main'), inWizard),
    maybe('contact', 'fd.group.contact', 'Contact name', 'When a company pays: the person to talk to at the company.', inWizard),
    maybe('phone-code', 'fd.group.phone-code', 'Country code', 'The country code of the phone number, such as +63 for the Philippines.', inWizard),
    maybe('phone', 'fd.group.phone', 'Phone', 'The organiser’s mobile number.', inWizard),
    act('next-1', 'fd.group.next', 'Next step', 'Press the form’s Next button to go to Rooms. If a red message appears at the bottom, correct what it says first; you can still type in the form.', shown('fd.group.rooms'), { ...inWizard, also: ['fd.group.wizard'] }),
    maybe('rooms', 'fd.group.rooms', 'Rooms', 'Each room type with its price per night and how many adults fit. Choose how many rooms of each type the group needs.', inWizard),
    act('more', 'fd.group.more', 'Try it: add rooms', 'Press + to add a room of this type.', () => roomCount() > 0, inWizard),
    maybe('fewer', 'fd.group.fewer', 'Fewer', 'Press − to take a room away.', inWizard),
    maybe('total', 'fd.group.total', 'Total rooms', 'How many rooms the group has. Free rooms are checked when you book.', inWizard),
    act('next-2', 'fd.group.next', 'Next step', 'Press Next to go to Guest names.', shown('fd.group.paste'), { ...inWizard, also: ['fd.group.wizard'] }),
    maybe('paste', 'fd.group.paste', 'Paste from Excel', 'Organisers often send names in a spreadsheet. Copy the names (one guest per row) and paste them here to fill the rooms in one go.', inWizard),
    maybe('csv', 'fd.group.csv', 'Upload CSV', 'Or upload the names as a CSV file.', inWizard),
    maybe('template', 'fd.group.template', 'Download template', 'A spreadsheet with the right columns, to send to the organiser.', inWizard),
    act('guest-name', 'fd.group.guest-name', 'Primary guest', 'Required for every room: the guest who gets the room key at check-in. Type a name.', filled('fd.group.guest-name'), inWizard),
    maybe('adults', 'fd.group.adults', 'Adults', 'How many adults stay in this room. It cannot be more than the room holds.', inWizard),
    maybe('children', 'fd.group.children', 'Children', 'How many children stay in this room.', inWizard),
    act('occupant', 'fd.group.occupant', 'Other adults', 'Required: a name for every other adult in the room. Type a name.', filled('fd.group.occupant'), { ...inWizard, optional: true }),
    act('next-3', 'fd.group.next', 'Next step', 'Press Next to see the price.', shown('fd.group.price'), { ...inWizard, also: ['fd.group.wizard'] }),
    maybe('price', 'fd.group.price', 'Price', 'For each room type: the number of rooms, the price before tax and the total with tax, then the rooms total. Prices come from the room types.', inWizard),
    maybe('valid', 'fd.group.valid', 'Quotation valid until', 'Optional. The last day the organiser can accept this price.', inWizard),
    maybe('quote', 'fd.group.quote', 'Save as quotation', 'Saves the price offer to print or send. No rooms are held.', inWizard),
    maybe('book', 'fd.group.book', 'Book group', 'Books the rooms and the named guests now. If a red box says the dates are restricted, a manager must type a reason first. Do not press it now.', inWizard),
    maybe('back', 'fd.group.back', 'Back', 'Goes back a step without losing what you typed.', inWizard),
    act('close', 'fd.group.close', 'Close without saving', 'Press the × at the top to close the form. Nothing has been saved.', gone('fd.group.wizard'), inWizard),
    act('open', 'fd.group.row', 'Try it: open a group', 'Press a group in the list.', shown('fd.group.detail'), { optional: true }),
    maybe('detail', 'fd.group.detail', 'The group', 'The group’s name, code, type, dates and status. A quotation holds no rooms; for a booked group, a green box offers to check in every room at once or one by one, from the day they arrive.', { when: detailOpen }),
    maybe('totals', 'fd.group.totals', 'Totals', 'Rooms named so far, room charges with tax, what was paid and what is still to pay.', { when: detailOpen }),
    maybe('tabs', 'fd.group.tabs', 'Guests, Rooms and Bill', 'Guests: the rooming list, where you tick rooms to check in together. Rooms: the rooms held and a day-by-day movement sheet. Bill: charges and payments per room type.', { when: detailOpen }),
    act('detail-close', 'fd.group.detail-close', 'Close the group', 'Press the × to close it.', gone('fd.group.detail'), { when: detailOpen }),
    finish('Group Bookings'),
  ],
}
