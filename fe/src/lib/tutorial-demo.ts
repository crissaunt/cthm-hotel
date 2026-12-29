import { computed, watch } from 'vue'
import { activeLesson, tutorial } from './tutorial'
import { closeBill, holdDeposit, runCheckOut, type Practised } from './tutorial-demo-check-out'
import { listAnswer, practiseCashbox, resetLists } from './tutorial-demo-lists'
import { panelAnswer, type DemoAnswers } from './tutorial-demo-panels'
import type { CheckOutAction, ReservationDetail } from './reservation-detail'

/**
 * Example data for the live tutorial.
 *
 * While a lesson runs, the front desk pages show a fixed, made-up hotel instead of the real one, so every table and
 * card has something to point at. The answers in tutorial-demo-data.json were recorded from the API on a throwaway
 * copy of the sample hotel (App\Support\SampleData). Nothing is saved while a lesson runs: every change is refused.
 * The real data comes back as soon as the lesson ends.
 */

/** True while a lesson that uses example data is running. The sign-in lesson uses the real sign-in. */
export const demoActive = computed(() => !!activeLesson.value && activeLesson.value.exampleData !== false)

type Answers = DemoAnswers
let answers: Answers | null = null
let loading: Promise<Answers> | null = null

/** The recorded answers, fetched once on first use so the app does not carry them until a lesson starts. */
export function loadDemo(): Promise<Answers> {
  if (answers) return Promise.resolve(answers)
  loading ??= import('./tutorial-demo-data.json').then((module) => (answers = module.default as unknown as Answers))
  return loading
}

/** Query values the recordings were made with. Other query values (dates, filters) get the plain answer. */
const RECORDED_PARAMS = ['arriving', 'days']

/**
 * The example answer for a read, or null to let it go to the server (sign-in, the hotel list and anything the
 * tutorial has no example for). The property number is ignored, so the example works in any hotel.
 */
export function demoAnswer(url: string, params: Record<string, unknown> | undefined): { data: unknown } | null {
  if (!answers) return null
  const match = /^\/?properties\/\d+(\/.*)$/.exec(url.split('?')[0] ?? '')
  if (!match?.[1]) return null
  const path = match[1]
  const listed = listAnswer(path)
  if (listed) return listed
  const recorded = Object.entries(params ?? {})
    .filter(([name, value]) => RECORDED_PARAMS.includes(name) && value !== undefined)
    .sort(([a], [b]) => a.localeCompare(b))
    .map(([name, value]) => `${name}=${encodeURIComponent(String(value))}`)
    .join('&')
  const found = answers[recorded ? `${path}?${recorded}` : path] ?? answers[path]
  if (!found) return panelAnswer(answers, path, params)
  const body = structuredClone(found)
  followDates(path, body, params)
  addPractice(path, body.data)
  // Searches are done by the server, so filter the example list here: a row stays when any of its text matches.
  const search = typeof params?.search === 'string' ? params.search.trim().toLowerCase() : ''
  if (search && Array.isArray(body.data)) {
    body.data = body.data.filter((row) => JSON.stringify(row).toLowerCase().includes(search))
  }
  return body
}

const DAY_MS = 24 * 60 * 60 * 1000
const dayNumber = (date: string) => Math.round(Date.parse(`${date}T00:00:00Z`) / DAY_MS)
const isoDay = (day: number) => new Date(day * DAY_MS).toISOString().slice(0, 10)

/**
 * The recordings are for one day, so the date arrows would seem to do nothing. Make the answers follow the date asked
 * for: Guests in Hotel shows the day asked for, and the calendar grid moves to start on the night asked for (its
 * business date stays put).
 */
function followDates(path: string, body: { data: unknown }, params: Record<string, unknown> | undefined) {
  const data = body.data as Record<string, unknown> | null
  if (!data || typeof data !== 'object') return
  if (path === '/in-house' && typeof params?.date === 'string') {
    data.date = params.date
  }
  if (path === '/inventory' && typeof params?.from === 'string' && typeof data.from === 'string') {
    const offset = dayNumber(params.from) - dayNumber(data.from)
    if (!offset) return
    const businessDate = data.business_date
    const shifted = JSON.parse(
      JSON.stringify(data).replace(/"(\d{4}-\d{2}-\d{2})"/g, (_, date: string) => `"${isoDay(dayNumber(date) + offset)}"`),
    ) as Record<string, unknown>
    shifted.business_date = businessDate
    body.data = shifted
  }
}

/**
 * Money taken while practising a check-in, by booking number. The check-in cannot go past its deposit step until the
 * deposit is recorded, so these two saves are accepted in the browser only. They never reach the server and are
 * forgotten when the lesson ends.
 */
const practice = new Map<string, { deposit: number; advance: number }>()
/** Guests checked out while practising: the changes made on the way and the booking as it was left, by booking number. */
const checkedOut = new Map<string, { actions: CheckOutAction[]; stay: ReservationDetail }>()

// Watches the id, not activeLesson: this file loads before the lessons are registered.
watch(
  () => tutorial.lessonId,
  (id) => {
    resetLists(id)
    practice.clear()
    checkedOut.clear()
  },
  { flush: 'sync', immediate: true },
)

const today = () => (answers?.['/business-date']?.data as { business_date: string } | undefined)?.business_date ?? ''

const accountName = (kind: string, id: number) =>
  (listAnswer('/billing-accounts')?.data as { id: number; kind: string; name: string }[]).find((account) => account.kind === kind && account.id === id)?.name ??
  'The account'

/** Works out the bill during a check-out, and remembers it once the student checks the guest out. */
function practiseCheckOut(id: string, last: boolean, actions: CheckOutAction[]): Practised | null {
  const found = demoAnswer(`properties/1/reservations/${id}`, undefined)
  if (!found) return null
  const stay = found.data as ReservationDetail
  const result = runCheckOut(stay, actions, today(), accountName)
  if (last && 'data' in result) {
    stay.status = 'Checked Out'
    checkedOut.set(id, { actions, stay })
  }
  return result
}

/** The answer to a save the tutorial lets the student practise, or null when saving is refused. */
export function demoSave(method: string, url: string, body: unknown): Practised | null {
  const till = /^\/?properties\/\d+\/cashbox\/(open|close)$/.exec(url)
  if (method === 'post' && till?.[1]) return practiseCashbox(till[1], (typeof body === 'string' ? JSON.parse(body) : body) ?? {})
  const leaving = /^\/?properties\/\d+\/reservations\/(\d+)\/(check-out|check-out-preview)$/.exec(url)
  if (method === 'post' && leaving?.[1]) {
    const sent = (typeof body === 'string' ? JSON.parse(body) : body) as { actions?: CheckOutAction[] } | null
    return practiseCheckOut(leaving[1], leaving[2] === 'check-out', sent?.actions ?? [])
  }
  const match = /^\/?properties\/\d+\/reservations\/(\d+)\/(security-deposit|advance)$/.exec(url)
  if (method !== 'post' || !match?.[1]) return null
  const sent = (typeof body === 'string' ? JSON.parse(body) : body) as { amount?: number } | null
  const taken = practice.get(match[1]) ?? { deposit: 0, advance: 0 }
  taken[match[2] === 'advance' ? 'advance' : 'deposit'] += Number(sent?.amount) || 0
  practice.set(match[1], taken)
  return { data: { transaction_id: 1 } }
}

/** Shows the money practised with on the booking, as the server would after saving it. */
function addPractice(path: string, data: unknown) {
  addCheckOut(path, data)
  const taken = practice.get(/^\/reservations\/(\d+)$/.exec(path)?.[1] ?? '')
  if (!taken) return
  const stay = data as {
    security_deposit: { held: number; collected: number }
    payment: { advance: number }
    payer: { expected: { paid: number; guest: number } }
  }
  stay.security_deposit.held += taken.deposit
  stay.security_deposit.collected += taken.deposit
  stay.payment.advance += taken.advance
  stay.payer.expected.paid += taken.advance
  stay.payer.expected.guest -= taken.advance
}

/** What the check-out lesson needs on the example hotel: a deposit to give back, and the guests already checked out. */
function addCheckOut(path: string, data: unknown) {
  const [, kind, id] = /^\/(reservations|folios)\/(\d+)$/.exec(path) ?? []
  if (kind === 'reservations' && id) {
    const stay = data as ReservationDetail
    const done = checkedOut.get(id)
    if (done) Object.assign(stay, structuredClone(done.stay))
    else if (stay.status === 'Checked In' && activeLesson.value?.depositHeld?.()) holdDeposit(stay.security_deposit, stay.stay.arrival)
  }
  if (kind === 'folios') {
    const bill = data as Parameters<typeof closeBill>[0] & { id: number }
    for (const { actions, stay } of checkedOut.values()) {
      if (stay.folio?.id === bill.id) closeBill(bill, actions, stay, today())
    }
  }
  if (path === '/in-house') {
    for (const list of Object.values(data as Record<string, unknown>)) {
      if (!Array.isArray(list)) continue
      for (const row of list as { id: number; status: string; balance: number }[]) {
        const done = checkedOut.get(String(row.id))
        if (done) Object.assign(row, { status: 'Checked Out', balance: done.stay.payer.guest_owes })
      }
    }
  }
  if (/^\/folios\/\d+$/.test(path)) {
    // Recorded before the bill showed it: what is left to pay for the whole stay, to notice a payment that is too big.
    const bill = data as { left_to_pay?: number; payer?: { expected: { guest: number } } | null; totals: { balance: number } }
    bill.left_to_pay ??= bill.payer?.expected.guest ?? bill.totals.balance
  }
}

export const NO_EXAMPLE_MESSAGE = 'The tutorial has no example for this part.'

/** Example bookings and bills do not exist on the server, so a read about one of them must never be sent there. */
export const isExampleRecord = (url: string) => /^\/?properties\/\d+\/(reservations|folios|group-bookings)\/\d+/.test(url)

export const SAVING_OFF_MESSAGE = 'Saving is turned off during the tutorial. The data on screen is example data. Exit the tutorial to work for real.'
