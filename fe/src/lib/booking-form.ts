import { reactive, ref } from 'vue'

/** Values a booking can start with: the room type and the arrival day picked on a page. */
export interface BookingPrefill {
  roomTypeId?: string
  checkIn?: string
  /** A returning guest's details, when booking from their profile. */
  guestName?: string
  phone?: string
  email?: string
}

/**
 * The New booking panel is opened from anywhere in the front desk. Its state lives here, so opening it
 * does not change the page's URL.
 */
export const bookingForm = reactive<{ open: boolean; prefill: BookingPrefill }>({ open: false, prefill: {} })

/** Goes up each time a booking is saved, so open lists can reload. */
export const bookingsChanged = ref(0)

export function openNewBooking(prefill: BookingPrefill = {}) {
  bookingForm.prefill = prefill
  bookingForm.open = true
}

export function closeNewBooking() {
  bookingForm.open = false
}

export function notifyBookingCreated() {
  bookingsChanged.value++
}
