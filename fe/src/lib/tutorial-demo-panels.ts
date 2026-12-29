/**
 * Example answers for the side panels (New booking, Check in, Booking details). They depend on what the student types,
 * so they are worked out from the recorded example hotel in tutorial-demo-data.json instead of being recorded.
 */
export type DemoAnswers = Record<string, { data: unknown }>
type Params = Record<string, unknown> | undefined

interface RoomType {
  id: number
  name: string
  base_price: number
  tax_percent: number
  adults_capacity: number | null
  children_capacity: number | null
}
interface InventoryType {
  id: number
  nights: { free: number }[]
}
interface Stay {
  id: number
  ref: string
  room_number: string | null
  arrival: string
  departure: string
  status: string
}
interface Room {
  id: number
  room_number: string
  room_type_id: number
  housekeeping_status: string | null
}
interface Guest {
  name: string
  code: string
  phone: string | null
  email: string | null
  vip: boolean
  vip_level: string | null
  reservations: Stay[]
}

const DAY_MS = 24 * 60 * 60 * 1000
const dayNumber = (date: string) => Math.round(Date.parse(`${date}T00:00:00Z`) / DAY_MS)
const isoDay = (day: number) => new Date(day * DAY_MS).toISOString().slice(0, 10)
const round = (amount: number) => Math.round(amount * 100) / 100
const text = (value: unknown) => (typeof value === 'string' ? value.trim().toLowerCase() : '')
const digits = (value: unknown) => (typeof value === 'string' ? value.replace(/\D/g, '') : '')

const POLICY = 'Free cancellation until the day before arrival. After that, one night is charged.'
/** The example hotel's rate plans, in step with the rates recorded for its Booking Calendar. */
const RATE_PLANS = [
  { id: 1, name: 'Best available rate', code: 'BAR', modifier_type: 'Percent', modifier_value: 0, is_default: true, cancellation_policy: POLICY },
  { id: 2, name: 'Corporate rate', code: 'CORP', modifier_type: 'Percent', modifier_value: -10, is_default: false, cancellation_policy: POLICY },
  { id: 3, name: 'Early booking', code: 'EARLY', modifier_type: 'Percent', modifier_value: -15, is_default: false, cancellation_policy: POLICY },
]

const BOOKING_OPTIONS = {
  rate_plans: RATE_PLANS,
  companies: [
    { id: 1, name: 'Example Trading Company' },
    { id: 2, name: 'Sample Manufacturing Inc.' },
  ],
  travel_agents: [{ id: 1, name: 'Example Travel and Tours' }],
  // Keep in step with App\Support\BookingFile and App\Support\Folio\PaymentModes.
  payment_arrangements: ['Deposit paid', 'Pay at hotel', 'Bill to company'],
  payment_modes: ['Cash', 'Card', 'GCash', 'Maya', 'Bank Transfer', 'Company Credit', 'OTA Prepaid', 'Cheque', 'Other'],
}

const VIP_LEVELS = ['Silver', 'Gold', 'Platinum'].map((name, i) => ({ id: i + 1, name, color: null, disabled: false }))

function nightsOf(params: Params): { from: number; nights: number } | null {
  if (typeof params?.check_in_date !== 'string' || typeof params.check_out_date !== 'string') return null
  const from = dayNumber(params.check_in_date)
  const nights = dayNumber(params.check_out_date) - from
  return Number.isFinite(nights) && nights > 0 ? { from, nights } : null
}

function rateQuote(answers: DemoAnswers, params: Params) {
  const stay = nightsOf(params)
  const type = (answers['/room-types']?.data as RoomType[]).find((item) => item.id === Number(params?.room_type_id))
  if (!stay || !type) return null
  const plan = RATE_PLANS.find((item) => item.id === Number(params?.rate_plan_id)) ?? RATE_PLANS[0]!
  const rate = round(type.base_price * (1 + plan.modifier_value / 100))
  const beforeTax = round(rate * stay.nights)
  const tax = round((beforeTax * type.tax_percent) / 100)
  return {
    nights: stay.nights,
    lines: Array.from({ length: stay.nights }, (_, i) => ({ date: isoDay(stay.from + i), base: type.base_price, season: null, rate })),
    before_tax: beforeTax,
    tax_percent: type.tax_percent,
    tax,
    total: round(beforeTax + tax),
    rate_plan: { id: plan.id, name: plan.name, code: plan.code, cancellation_policy: plan.cancellation_policy },
    non_refundable: false,
    not_included: [],
  }
}

/** Free rooms follow the recorded calendar: the fewest left on any night of the stay. Dates past it start over. */
function availability(answers: DemoAnswers, params: Params) {
  const stay = nightsOf(params)
  if (!stay) return null
  const inventory = answers['/inventory?days=30']?.data as { from: string; room_types: InventoryType[] }
  const adults = Number(params?.adults) || 1
  const children = Number(params?.children) || 0
  const options = (answers['/room-types']?.data as RoomType[]).map((type) => {
    const recorded = inventory.room_types.find((item) => item.id === type.id)?.nights ?? []
    const start = Math.max(stay.from - dayNumber(inventory.from), 0)
    const free = Array.from({ length: stay.nights }, (_, i) => recorded[(start + i) % recorded.length]?.free ?? 0)
    const fits = (type.adults_capacity === null || adults <= type.adults_capacity) && (type.children_capacity === null || children <= type.children_capacity)
    const freeRooms = Math.max(Math.min(...free), 0)
    return {
      id: type.id,
      name: type.name,
      free_rooms: freeRooms,
      fits,
      available: freeRooms > 0 && fits,
      nights: stay.nights,
      total: round(type.base_price * stay.nights),
    }
  })
  const requested = options.find((option) => option.id === Number(params?.room_type_id)) ?? null
  const full = requested !== null && !requested.available
  return {
    requested,
    room_types: options,
    alternatives: full ? { room_types: options.filter((option) => option.available), dates: [] } : null,
    can_waitlist: full,
  }
}

function guestSearch(answers: DemoAnswers, params: Params) {
  const name = text(params?.name)
  const email = text(params?.email)
  const phone = digits(params?.phone)
  return (answers['/guests']?.data as Guest[])
    .filter(
      (guest) =>
        (name !== '' && guest.name.toLowerCase().includes(name)) ||
        (email !== '' && (guest.email ?? '').toLowerCase().includes(email)) ||
        (phone.length >= 4 && digits(guest.phone).includes(phone)),
    )
    .slice(0, 10)
    .map((guest) => {
      const [first, ...rest] = guest.name.split(' ')
      const latest = [...guest.reservations].sort((a, b) => b.arrival.localeCompare(a.arrival))[0]
      return {
        id: Number(guest.code.replace(/\D/g, '')),
        code: guest.code,
        name: guest.name,
        first_name: first ?? guest.name,
        last_name: rest.join(' ') || null,
        phone: guest.phone,
        email: guest.email,
        vip: guest.vip,
        vip_level: guest.vip_level,
        stays: guest.reservations.length,
        upcoming: guest.reservations.filter((stay) => stay.status === 'Confirmed').length,
        checked_out: guest.reservations.filter((stay) => stay.status === 'Checked Out').length,
        last_stay: latest ? { ref: latest.ref, status: latest.status, arrival: latest.arrival, departure: latest.departure } : null,
      }
    })
}

/** The other rooms of the booked type that nobody has for these nights. */
function freeRooms(answers: DemoAnswers, reservationId: number) {
  const stay = (answers[`/reservations/${reservationId}`]?.data ?? null) as {
    room: { type: string; number: string | null }
    stay: { arrival: string; departure: string }
  } | null
  if (!stay) return null
  const today = (answers['/business-date']?.data as { business_date: string }).business_date
  const from = stay.stay.arrival > today ? stay.stay.arrival : today
  const typeId = (answers['/room-types']?.data as RoomType[]).find((type) => type.name === stay.room.type)?.id
  const taken = new Set(
    (answers['/reservations']?.data as Stay[])
      .filter(
        (other) =>
          other.id !== reservationId &&
          ['Confirmed', 'Checked In', 'Held', 'Pending Payment', 'Requested'].includes(other.status) &&
          other.arrival < stay.stay.departure &&
          // A guest who has not left yet still has the room, also after their departure date.
          (other.departure > from || other.status === 'Checked In'),
      )
      .map((other) => other.room_number),
  )
  return (answers['/config/rooms']?.data as Room[])
    .filter((room) => room.room_type_id === typeId && room.room_number !== stay.room.number && room.housekeeping_status !== 'Out of Order' && !taken.has(room.room_number))
    .map((room) => ({ id: room.id, number: room.room_number, housekeeping: room.housekeeping_status }))
}

/** The example answer for a read made by a side panel, or null when there is none. */
export function panelAnswer(answers: DemoAnswers, path: string, params: Params): { data: unknown } | null {
  const wrap = (data: unknown) => (data === null ? null : { data })
  if (path === '/booking-options') return wrap(BOOKING_OPTIONS)
  if (path === '/config/vip_levels') return wrap(VIP_LEVELS)
  if (path === '/rate-quote') return wrap(rateQuote(answers, params))
  if (path === '/availability') return wrap(availability(answers, params))
  if (path === '/guests/search') return wrap(guestSearch(answers, params))
  if (path === '/guests/lookup') return wrap(guestSearch(answers, { phone: params?.phone }))
  const rooms = /^\/reservations\/(\d+)\/room-transfer-options$/.exec(path)
  if (rooms) return wrap(freeRooms(answers, Number(rooms[1])))
  return null
}
