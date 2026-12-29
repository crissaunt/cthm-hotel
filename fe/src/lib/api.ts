import axios, { AxiosError, AxiosHeaders } from 'axios'
import { demoActive, demoAnswer, demoSave, isExampleRecord, loadDemo, NO_EXAMPLE_MESSAGE, SAVING_OFF_MESSAGE } from './tutorial-demo'

export const TOKEN_KEY = 'cthm_token'

// Laravel API. Set VITE_API_URL in fe/.env to point elsewhere.
export const api = axios.create({
  // The address in numbers: on Windows "localhost" is tried as IPv6 first, where the server does not listen, and that
  // can add a wait to every request.
  baseURL: import.meta.env.VITE_API_URL ?? 'http://127.0.0.1:8000/api',
  headers: { Accept: 'application/json' },
  // The server sleeps when nobody uses it and takes up to a minute to wake.
  timeout: 75000,
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem(TOKEN_KEY)
  if (token) {
    config.headers.Authorization = `Bearer ${token}`
  }
  return config
})

// During a tutorial lesson the pages read example data and nothing can be saved (see tutorial-demo.ts).
// Signing in and out still reach the server.
api.interceptors.request.use(async (config) => {
  if (!demoActive.value || (config.url ?? '').replace(/^\//, '').startsWith('auth/')) return config
  const method = (config.method ?? 'get').toLowerCase()
  const refuse = (message: string) => () => {
    const response = { data: { message }, status: 422, statusText: 'Tutorial', headers: new AxiosHeaders(), config }
    return Promise.reject(new AxiosError(message, AxiosError.ERR_BAD_REQUEST, config, null, response))
  }
  if (method !== 'get') {
    const practised = demoSave(method, config.url ?? '', config.data)
    config.adapter = practised && 'data' in practised
      ? async () => ({ data: practised, status: 201, statusText: 'Created', headers: new AxiosHeaders(), config, request: {} })
      : refuse(practised?.refused ?? SAVING_OFF_MESSAGE)
    return config
  }
  await loadDemo()
  const answer = demoAnswer(config.url ?? '', config.params as Record<string, unknown> | undefined)
  if (answer) {
    config.adapter = async () => ({ data: answer, status: 200, statusText: 'OK', headers: new AxiosHeaders(), config, request: {} })
  } else if (isExampleRecord(config.url ?? '')) {
    config.adapter = refuse(NO_EXAMPLE_MESSAGE)
  }
  return config
})

api.interceptors.response.use(
  (response) => response,
  (error) => {
    const token = localStorage.getItem(TOKEN_KEY)
    if (
      axios.isAxiosError(error) &&
      error.response?.status === 401 &&
      // A late answer to a request from before a sign-out must not end the next person's sign-in.
      error.config?.headers?.Authorization === (token ? `Bearer ${token}` : undefined) &&
      !window.location.pathname.startsWith('/login')
    ) {
      localStorage.removeItem(TOKEN_KEY)
      window.location.assign('/login')
    }
    return Promise.reject(error)
  },
)

interface ErrorBody {
  message?: string
  errors?: Record<string, string[]>
}

/** First readable message from a Laravel error response. */
export function errorMessage(error: unknown): string {
  if (axios.isAxiosError<ErrorBody>(error)) {
    const body = error.response?.data
    const first = body?.errors ? Object.values(body.errors)[0]?.[0] : undefined
    if (first) return first
    if (body?.message) return body.message
    return error.response ? `Request failed (${error.response.status}).` : 'Cannot reach the server.'
  }
  return 'Something went wrong.'
}

/** Validation messages keyed by field name, for inline form errors. */
export function fieldErrors(error: unknown): Record<string, string> {
  if (!axios.isAxiosError<ErrorBody>(error) || !error.response?.data?.errors) {
    return {}
  }
  return Object.fromEntries(
    Object.entries(error.response.data.errors).map(([field, messages]) => [field, messages[0] ?? '']),
  )
}
