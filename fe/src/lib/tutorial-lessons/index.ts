import { registerLessons } from '@/lib/tutorial'
import { loginLesson } from './login'
import { frontDeskShellLesson } from './front-desk-shell'
import { fdTodayLesson } from './fd-today'
import { fdInHouseLesson } from './fd-in-house'
import { fdCheckInLesson } from './fd-check-in'
import { fdCheckOutLesson } from './fd-check-out'
import { fdArrivalQueueLesson } from './fd-arrival-queue'
import { fdReservationsLesson } from './fd-reservations'
import { fdNewBookingLesson } from './fd-new-booking'
import { fdBookingDetailsLesson } from './fd-booking-details'
import { fdTapeChartLesson } from './fd-tape-chart'
import { fdGuestHistoryLesson } from './fd-guest-history'
import { fdBillingLesson } from './fd-billing'
import { fdCashboxLesson } from './fd-cashbox'
import { fdBillingAccountsLesson } from './fd-billing-accounts'
import { fdNightAuditLesson } from './fd-night-audit'
import { fdCalendarLesson } from './fd-calendar'
import { fdWaitlistLesson } from './fd-waitlist'
import { fdRoomBlocksLesson } from './fd-room-blocks'
import { fdGroupBookingLesson } from './fd-group-booking'
import { fdReportsLesson } from './fd-reports'

/** Every lesson, in the order the Tutorial menu lists them: sign-in, the front desk shell, then each page in sidebar order, with a page's side panels right after it. */
export const lessonList = [
  loginLesson,
  frontDeskShellLesson,
  fdTodayLesson,
  fdInHouseLesson,
  fdCheckInLesson,
  fdCheckOutLesson,
  fdArrivalQueueLesson,
  fdGuestHistoryLesson,
  fdReservationsLesson,
  fdNewBookingLesson,
  fdBookingDetailsLesson,
  fdTapeChartLesson,
  fdCalendarLesson,
  fdWaitlistLesson,
  fdGroupBookingLesson,
  fdRoomBlocksLesson,
  fdBillingLesson,
  fdCashboxLesson,
  fdBillingAccountsLesson,
  fdNightAuditLesson,
  fdReportsLesson,
]

registerLessons(lessonList)
