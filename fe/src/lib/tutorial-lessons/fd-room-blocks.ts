import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { tourElement } from '@/lib/tutorial'
import { act, changed, columns, explain, filled, finish, gone, maybe, shown } from './helpers'

const formOpen = { when: () => tourElement('fd.block.form') !== null }

export const fdRoomBlocksLesson: TutorialLesson = {
  id: 'fd-room-blocks',
  title: 'Blocked Rooms',
  summary: 'Take rooms out of sale for repairs, VIPs, owners or house use.',
  startRoute: '/front-desk/room-blocks',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Blocked Rooms', 'A blocked room cannot be sold for the nights you choose. Hotels block rooms for repairs, to hold a room for a VIP, for the owner, or for staff use. Blocked rooms show as striped on the Room Plan and are not counted as rooms left.'),
    act('search', 'fd.block.search', 'Try it: search', 'Type a room number or a word from a note.', filled('fd.block.search')),
    explain('search-clear', 'fd.block.search', 'Clear the search', 'Delete the text, then press Next.', { keepFocus: true }),
    act('reason-filter', 'fd.block.reason-filter', 'Try it: Reason', 'Show only one reason: house use, VIP hold, owner, maintenance or other. Pick one.', changed('fd.block.reason-filter', 'all')),
    explain('status-filter', 'fd.block.status-filter', 'Status', 'Active blocks have not been released: the room cannot be sold from the first night to the last. Released ones were ended early.'),
    explain('export', 'fd.block.export', 'Export and Columns', 'Downloading the list and choosing columns are not available yet.'),
    explain('table', 'fd.block.table', 'The blocks', 'One row per block. Each column is explained next.'),
    ...columns('fd.block.table', [
      ['Room', 'The blocked room.'],
      ['Reason', 'Why it is blocked.'],
      ['First night', 'The first night the room cannot be sold.'],
      ['Last night', 'The last night it cannot be sold. The room is free again the night after.'],
      ['Status', 'Active or Released.'],
      ['Note', 'Details, for example “Shower leaking, plumber booked”.'],
      ['Release', 'Ends an active block early so the room can be sold again.'],
    ]),
    maybe('release', 'fd.block.release', 'Release', 'Ends the block straight away, for example when the repair is finished early.'),
    act('new', 'fd.block.new', 'Try it: New', 'Press New to open the form. Nothing is saved until you press Save.', shown('fd.block.form')),
    maybe('room', 'fd.block.room', 'Room', 'Required. The room to take out of sale.', formOpen),
    maybe('reason', 'fd.block.reason', 'Reason', 'Required. House use, VIP hold, owner, maintenance or other.', formOpen),
    maybe('from', 'fd.block.from', 'First night blocked', 'Required. The first night the room is out of sale.', formOpen),
    maybe('to', 'fd.block.to', 'Last night blocked', 'Required. The last night it is out of sale. It cannot be before the first night.', formOpen),
    maybe('note', 'fd.block.note', 'Note', 'Optional. Anything the next shift should know.', formOpen),
    maybe('save', 'fd.block.save', 'Save', 'Blocks the room for those nights. Do not press it now.', formOpen),
    act('cancel', 'fd.block.cancel', 'Close the form', 'Press Cancel to close without saving.', gone('fd.block.form'), formOpen),
    finish('Blocked Rooms'),
  ],
}
