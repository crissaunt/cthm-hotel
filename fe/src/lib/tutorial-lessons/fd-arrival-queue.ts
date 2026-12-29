import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { act, explain, finish, gone, maybe, shown } from './helpers'

export const fdArrivalQueueLesson: TutorialLesson = {
  id: 'fd-arrival-queue',
  title: 'Early Arrival Queue',
  summary: 'Guests who arrived before their room is ready.',
  startRoute: '/front-desk/arrival-queue',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Early Arrival Queue', 'Sometimes a guest arrives before their room is clean, for example in the morning before check-in time. Instead of turning them away, you put them in this queue. Housekeeping then cleans their room first, and the queue shows when it is ready so you can call the guest back.'),
    explain('stats', 'fd.queue.stats', 'The queue in numbers', 'How many guests can be checked in now, how many still wait, how many of their rooms need cleaning, and who is still to come. A red note means a promised time has passed.'),
    explain('queue', 'fd.queue.queue', 'The queue', 'Guests waiting for their room, with how long each has waited. Guests whose room is ready come first.'),
    maybe('updated', 'fd.queue.updated', 'Updated', 'The queue refreshes by itself every few seconds. This shows the last time it did.'),
    explain('refresh', 'fd.queue.refresh', 'Refresh', 'Press this to refresh the queue straight away, for example right after housekeeping tells you a room is done.'),
    maybe('group-ready', 'fd.queue.group.ready', 'Ready to check in', 'Guests whose room is clean and inspected. Call them and check them in.', { optional: true }),
    maybe('entry', 'fd.queue.entry', 'A waiting guest', 'Each card is one guest. On the left is the room as a key tag (a dashed “No room” tag means none is given yet), then the guest’s name, room type and booking number.'),
    maybe('waited', 'fd.queue.waited', 'Time waited', 'How long the guest has been waiting and the time they arrived. Keep long waits short: offer a drink or a place to leave the luggage.'),
    maybe('progress', 'fd.queue.progress', 'Room progress', 'The four steps a room goes through before the guest can have it. The orange step is where the room is now.'),
    maybe('details', 'fd.queue.details', 'Details', 'The guest’s phone number to call, the room status, the planned arrival time, the cleaning task, your note and any special request.'),
    maybe('checkin', 'fd.queue.checkin', 'Check in', 'When the room is ready this button appears. It opens the check-in panel for the guest.'),
    maybe('use-room', 'fd.queue.use-room', 'Use another room', 'Another room of the right type is already clean. Press it to give the guest that room instead of waiting.'),
    maybe('room-plan', 'fd.queue.room-plan', 'Open Room Plan', 'The guest has no room and no clean room fits. Open the Room Plan to find one.'),
    maybe('rush', 'fd.queue.rush', 'Move to top', 'Puts this guest first in the queue, for example a VIP or a guest with a child. Housekeeping sees it too.'),
    maybe('edit', 'fd.queue.edit', 'Edit', 'Change the ready time you promised, the phone number or the note.'),
    maybe('remove', 'fd.queue.remove', 'Remove', 'Takes the guest out of the queue, for example if they left. The booking itself stays.'),
    explain('expected', 'fd.queue.expected', 'Expected today', 'Today’s other arrivals, by the time they said they would come. When one of them is at the desk and their room is not ready, add them to the queue from here.'),
    maybe('arrival', 'fd.queue.arrival', 'An expected guest', 'The planned arrival time, the guest’s name (a crown means VIP), the room type and room, and the booking number.'),
    act('arrived-early', 'fd.queue.arrived-early', 'Try it: Arrived early', 'Press Arrived early. A form opens; nothing is saved until you press Add to queue.', shown('fd.queue.form'), { optional: true }),
    maybe('form-ready', 'fd.queue.form.ready', 'Expected ready time', 'Optional. The time you told the guest their room would be ready. Give an honest time: when the last guest checks out is not when the room is clean. The queue shows a red message when this time passes.'),
    maybe('form-contact', 'fd.queue.form.contact', 'Guest’s mobile number', 'The number to call when the room is ready. The system does not send messages; the desk calls the guest.'),
    maybe('form-note', 'fd.queue.form.note', 'Note', 'Anything that helps find the guest or their bags, for example “Luggage tag 14, waiting at the lobby café”.'),
    maybe('form-rush', 'fd.queue.form.rush', 'Move to the top of the queue', 'Tick this to put the guest first.'),
    maybe('form-save', 'fd.queue.form.save', 'Add to queue', 'Saves the guest into the queue and makes their room an urgent clean for housekeeping. Do not press it now.'),
    act('form-cancel', 'fd.queue.form.cancel', 'Close the form', 'Press Cancel to close the form without saving.', gone('fd.queue.form'), { optional: true, when: () => document.querySelector('[data-tour="fd.queue.form"]') !== null }),
    finish('the Early Arrival Queue'),
  ],
}
