import type { TutorialLesson } from '@/lib/tutorial'
import { can } from '@/lib/session'
import { tourElement } from '@/lib/tutorial'
import { act, changed, columns, explain, filled, finish, gone, maybe, shown } from './helpers'

const panelOpen = () => tourElement('fd.acct.panel') !== null
const inPanel = { when: panelOpen }

export const fdBillingAccountsLesson: TutorialLesson = {
  id: 'fd-billing-accounts',
  title: 'Companies & Agents',
  summary: 'Companies and travel agents that can pay for a guest’s room.',
  startRoute: '/front-desk/billing-accounts',
  available: () => can('front_desk.view'),
  steps: [
    explain('intro', undefined, 'Companies & Agents', 'Sometimes the guest does not pay for their own room: their company does, or the travel agent who booked them. This page lists those accounts. At check-in you can bill the room to one of them; the guest still pays their own extras. At check-out the room charge moves to the account, and this page shows what each account owes.'),
    act('search', 'fd.acct.search', 'Try it: search', 'Type part of a company or agent name.', filled('fd.acct.search')),
    explain('search-clear', 'fd.acct.search', 'Clear the search', 'Delete the text, then press Next.', { keepFocus: true }),
    act('type', 'fd.acct.type', 'Try it: type', 'Show all accounts, only companies, or only travel agents and online travel agents (OTAs). Pick another choice.', changed('fd.acct.type', 'all')),
    explain('table', 'fd.acct.table', 'The accounts', 'One row per account. Each column is explained next.'),
    ...columns('fd.acct.table', [
      ['Name', 'The company or agent’s name.'],
      ['Type', 'Company, or the kind of agent: travel agent, OTA, tour operator or corporate desk.'],
      ['Contact', 'The person, phone or email to contact about payment.'],
      ['Billing', '“Approved” accounts can be chosen at check-in. “Not approved” or “Turned off” ones cannot.'],
      ['Owes', 'The total of the room charges billed to the account that it has not paid yet.'],
      ['Open', 'Opens the account to see its details and the stays billed to it.'],
    ]),
    maybe('new', 'fd.acct.new', 'New account', 'Adds a company or agent. Only staff allowed to edit accounts see this button.'),
    act('open-panel', 'fd.acct.new', 'Try it: New account', 'Press New account. A form opens; nothing is saved until you press Save.', shown('fd.acct.panel'), { optional: true }),
    act('open-row', 'fd.acct.open', 'Try it: open an account', 'Press Open on an account.', shown('fd.acct.panel'), { optional: true, when: () => !panelOpen() }),
    maybe('panel', 'fd.acct.panel', 'The account form', 'The details of the account.', inPanel),
    maybe('kind', 'fd.acct.kind', 'Account type', 'Company or travel agent. It cannot be changed after saving.', inPanel),
    maybe('agent-type', 'fd.acct.agent-type', 'Agent type', 'For agents: travel agent, OTA (online booking sites), tour operator or corporate desk.', inPanel),
    maybe('name', 'fd.acct.name', 'Name', 'Required. The name as it should appear on invoices.', inPanel),
    maybe('contact', 'fd.acct.contact', 'Contact person', 'Who to ask about payments, usually someone in accounts.', inPanel),
    maybe('phone', 'fd.acct.phone', 'Phone', 'The contact’s phone number.', inPanel),
    maybe('email', 'fd.acct.email', 'Email', 'The contact’s email address.', inPanel),
    maybe('billed', 'fd.acct.billed', 'Approved for billing', 'Tick it once the manager agrees the account may be billed. Only approved accounts appear under “Who pays” at check-in.', inPanel),
    maybe('active', 'fd.acct.active', 'Turned on', 'Untick it to stop new stays being billed here. The account and its history are kept.', inPanel),
    maybe('pay', 'fd.acct.pay', 'Record a payment', 'When the account pays the hotel, enter the amount, how it was paid and the reference here. What it owes goes down at once.', inPanel),
    maybe('stays', 'fd.acct.stays', 'Stays billed and payments', 'Each stay billed to this account, with the guest, booking, dates and amount, and each payment from it.', inPanel),
    maybe('save', 'fd.acct.save', 'Save', 'Saves the account. Do not press it now.', inPanel),
    act('cancel', 'fd.acct.cancel', 'Close the form', 'Press Cancel to close without saving.', gone('fd.acct.panel'), inPanel),
    finish('Companies & Agents'),
  ],
}
