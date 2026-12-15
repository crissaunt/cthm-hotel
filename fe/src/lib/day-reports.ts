// One booking in a front desk day list (arrivals, departures, no-shows, cancellations, in house).
export interface DayReportRow {
  id: number
  ref: string
  guest: string
  room: string | null
  room_type: string
  status: string
  arrival: string
  departure: string
  nights: number
  adults: number
  cancellation_reason: string | null
  cancelled_on: string | null
}
