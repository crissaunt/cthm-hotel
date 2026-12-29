import { reactive } from 'vue'
import axios from 'axios'
import { api, TOKEN_KEY } from './api'
import { forgetPages, keepPage, readPage } from './page-data'
import type { User } from '@/types'

interface SessionState {
  user: User | null
  ready: boolean
}

export const session = reactive<SessionState>({ user: null, ready: false })

export function hasToken(): boolean {
  return localStorage.getItem(TOKEN_KEY) !== null
}

/** UI gating only. The API enforces the same permissions on every request. */
export function can(permission: string): boolean {
  return session.user?.permissions.includes(permission) ?? false
}

/** System staff (access to every property) land in the system admin portal; everyone else in the first portal they can open. */
export function homePath(): string {
  if (can('properties.access_all')) return '/admin'
  if (can('hotel_portal.view')) return '/hotel'
  if (can('front_desk.view')) return '/front-desk'
  if (can('housekeeping.view')) return '/housekeeping'
  if (can('fb.view')) return '/food-and-beverage'
  return '/no-access'
}

export async function login(email: string, password: string): Promise<void> {
  const { data } = await api.post('/auth/login', { email, password, device_name: 'web' })
  forgetPages()
  localStorage.setItem(TOKEN_KEY, data.token)
  // The sign-in answer already names the hotels, so the first page starts without asking for them.
  if (data.properties) keepPage('/properties', { data: data.properties })
  session.user = data.user
  session.ready = true
}

export async function restoreSession(): Promise<void> {
  if (!hasToken()) {
    session.user = null
    session.ready = true
    return
  }
  // After a reload the page opens at once as the user of a moment ago, and the answer then confirms or corrects it.
  // The server checks the sign-in and the permissions on every request, whatever the page shows.
  const token = localStorage.getItem(TOKEN_KEY)
  // Signing out, or in as someone else, does not wait for this answer. A late one must not bring the old user back.
  const current = () => localStorage.getItem(TOKEN_KEY) === token
  await new Promise<void>((resolve) => {
    readPage<{ data: User }>('/auth/me', (body) => {
      if (current()) session.user = body.data
      resolve()
    }).catch((error: unknown) => {
      // Only a refused sign-in ends it. A slow or unreachable server does not sign anyone out.
      if (current() && axios.isAxiosError(error) && error.response?.status === 401) {
        localStorage.removeItem(TOKEN_KEY)
        forgetPages()
        session.user = null
      }
      resolve()
    })
  })
  session.ready = true
}

/**
 * Signs out of this browser at once, then tells the server to cancel the token in the background. The server can take a
 * minute to wake up or be unreachable, and neither may keep someone signed in on a shared computer.
 */
export async function logout(): Promise<void> {
  const token = localStorage.getItem(TOKEN_KEY)
  localStorage.removeItem(TOKEN_KEY)
  forgetPages()
  session.user = null
  if (token) {
    api.post('/auth/logout', null, { headers: { Authorization: `Bearer ${token}` } }).catch(() => {
      // This browser no longer has the token, so there is nothing left to do here.
    })
  }
}
