import type { TutorialLesson, TutorialStep } from '@/lib/tutorial'
import { tourElement } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, changed, explain, fill, finishPanel, gone, maybe, press, shown, ticked, typed } from './helpers'

/** Pressing Continue. It is done once a part of the next step is on screen. */
const onward = (id: string, title: string, body: string, next: string): TutorialStep =>
  act(id, 'fd.ci.next', title, body, shown(next), { also: ['fd.ci.footer'], doIt: press('fd.ci.next') })

const signed = () =>
  tourElement('fd.ci.signature')?.querySelector('input:checked') != null ||
  tourElement('fd.ci.signature')?.querySelector('canvas')?.getAttribute('aria-label') === 'The guest has signed'

export const fdCheckInLesson: TutorialLesson = {
  id: 'fd-check-in',
  title: 'Check-in',
  summary: 'Check a guest in, through all seven steps of the Check in panel.',
  startRoute: '/front-desk/in-house',
  available: () => can('front_desk.view'),
  panel: { target: 'fd.ci', openStep: 'open', closeStep: 'close' },
  steps: [
    explain('intro', undefined, 'Checking a guest in', 'A guest with a booking is at the desk. In this lesson you go through the whole check-in with an example guest. Nothing is saved, and no real money is recorded.'),
    act('open', 'fd.inhouse.checkin', 'Open Check in', 'On the Arrivals list, press Check in beside the guest. The check-in panel opens on the right.', shown('fd.ci'), { doIt: press('fd.inhouse.checkin') }),
    explain('header', 'fd.ci.header', 'Who you are checking in', 'The guest’s name, room type, dates and number of adults. Greet the guest by name and check these with them first.'),
    explain('steps', 'fd.ci.steps', 'The seven steps', 'Check-in goes through these steps in order. The filled one is where you are. You can press an earlier step to go back to it.'),

    // 1. Guest and IDs
    explain('guest', 'fd.ci.guest', '1. Guest and IDs', 'The guest’s own details. Ask for a valid ID and compare the name and the photo. The label in the corner shows if an ID is entered.'),
    explain('phone', 'fd.ci.phone', 'Phone', 'Taken from the booking. Ask if it is still right, so you can reach the guest during the stay.'),
    explain('email', 'fd.ci.email', 'Email', 'At least a phone or an email must be there.'),
    act('nationality', 'fd.ci.nationality', 'Nationality', 'Needed for every guest. Correct it from the ID if the booking has it wrong.', typed('fd.ci.nationality'), { doIt: fill('fd.ci.nationality', 'Filipino') }),
    maybe('reason', 'fd.ci.reason', 'When there is no ID', 'This box shows who still has no ID. If someone really cannot show one, type the reason here. It stays on the booking with your name.'),
    act('id-type', 'fd.ci.id-type', 'ID type', 'Choose the kind of ID the guest gives you, for example Passport.', changed('fd.ci.id-type', ''), { doIt: fill('fd.ci.id-type', 'Passport') }),
    act('id-number', 'fd.ci.id-number', 'ID number', 'Copy the number from the ID. In this lesson, type any number, for example P1234567.', typed('fd.ci.id-number', 4), { doIt: fill('fd.ci.id-number', 'P1234567') }),
    explain('everyone', 'fd.ci.everyone', 'Everyone staying', 'Every person who sleeps in the room is recorded, not only the one who booked. There is one card for each person on the booking.'),
    maybe('other-guest', 'fd.ci.other-guest', 'Another guest', 'Fill in the name, age and ID of each other adult. A child needs a name and an age, but no ID. Leave the card empty if they have not arrived yet.'),
    maybe('add-guest', 'fd.ci.add-guest', 'Add a guest', 'Adds a card when more people came than were booked. It stops at the number the room can hold.'),
    onward('to-pays', 'Go to the next step', 'If something is still missing, it is listed beside this button. Press Continue.', 'fd.ci.pays'),

    // 2. Who pays
    explain('pays', 'fd.ci.pays', '2. Who pays', 'Choose who pays for the stay. When a company or travel agent pays, they pay for the room and the guest pays for extras such as food. The figures below show how the cost is split. Keep Guest pays for this lesson.'),
    onward('to-room', 'Go to the next step', 'Press Continue.', 'fd.ci.rooms-refresh'),

    // 3. Room
    explain('rooms', 'fd.ci.rooms', '3. Room', 'The rooms of the booked type that are free for the whole stay, with their cleaning state. A dirty room is shown but cannot be given. “Still occupied” means the last guest has not checked out: check them out first, or choose another room.'),
    act('pick-room', 'fd.ci.rooms', 'Choose the room', 'Press a room that is Clean, Inspected or Ready. If the booking already has a room, it is chosen for you.', ticked('fd.ci.rooms'), { doIt: press('fd.ci.rooms', 'input:not(:disabled)') }),
    maybe('refresh', 'fd.ci.rooms-refresh', 'Refresh the list', 'Press this after housekeeping tells you a room is clean.'),
    onward('to-deposit', 'Go to the next step', 'Press Continue.', 'fd.ci.deposit'),

    // 4. Deposit and advance
    explain('deposit-figures', 'fd.ci.deposit-figures', '4. Deposit and advance', 'How much security deposit the hotel asks for, and how much it is holding now.'),
    explain('deposit', 'fd.ci.deposit', 'Security deposit', 'Money the hotel keeps safe in case of damage or unpaid extras. It is not a payment: the guest gets it back at check-out. The amount still needed is filled in. Choose how it is paid, and type a reference for card, GCash or a transfer.'),
    explain('advance', 'fd.ci.advance', 'Advance payment', 'Optional. Money toward the bill itself, paid before check-out. It lowers what the guest still has to pay. Leave it empty for now.'),
    onward('to-card', 'Record the money', 'This button records the money and opens the next step. In real work, count the money first. Here it is only practice, so press it.', 'fd.ci.card-open'),

    // 5. Registration card
    act('card-open', 'fd.ci.card-open', '5. Registration card', 'The form the guest reads and signs. Press the button to open it.', shown('fd.regcard'), { doIt: press('fd.ci.card-open') }),
    maybe('card', 'fd.regcard', 'The registration card', 'It shows the guest’s details, the stay and the hotel’s rules. Turn the screen to the guest or print the card, and ask them to read it.'),
    act('card-close', 'fd.regcard.close', 'Close the card', 'Press the × to go back to the check-in.', gone('fd.regcard'), { when: () => tourElement('fd.regcard') !== null, doIt: press('fd.regcard.close') }),
    act('signature', 'fd.ci.signature', 'The guest signs', 'Draw a signature in the box with the mouse or a finger. If the guest signed on paper, tick the box under it instead. If a guest detail or the room changes later, they must sign again.', signed, { doIt: press('fd.ci.signature', 'input[type="checkbox"]') }),
    onward('to-charges', 'Go to the next step', 'Press Continue.', 'fd.ci.charges'),

    // 6. Charges to the room
    explain('charges', 'fd.ci.charges', '6. Charges to the room', 'Allow lets the guest sign for food, minibar and laundry and pay at check-out. Block means they pay for those straight away. You can change this after the guest signs, and the signature stays. Keep Allow for this lesson.'),
    onward('to-summary', 'Go to the last step', 'Press Continue.', 'fd.ci.summary'),

    // 7. Summary
    explain('summary', 'fd.ci.summary', '7. Check-in summary', 'Every step with a tick when it is done. An orange dot needs another look: press Go to step to fix it.'),
    maybe('check-in', 'fd.ci.check-in', 'Check in', 'Saves everything and marks the guest as in the hotel. Then hand over the key and tell them their room number quietly, the breakfast time and the Wi-Fi. Saving is off in the tutorial, so do not press it now.'),
    act('close', 'fd.ci.close', 'Close the panel', 'Press the ×. Because you filled things in, the panel warns you before it closes.', () => tourElement('fd.ci.warning') !== null || tourElement('fd.ci') === null, { doIt: press('fd.ci.close') }),
    act('discard', 'fd.ci.discard', 'Close without saving', 'In real work, press Keep going so you lose nothing. This was practice, so press Close without saving.', gone('fd.ci'), {
      also: ['fd.ci.warning'],
      when: () => tourElement('fd.ci.warning') !== null,
      doIt: press('fd.ci.discard'),
    }),
    finishPanel('check-in'),
  ],
}
