import axios from 'axios'

export const TOKEN_KEY = 'cthm_token'

// Laravel API. Set VITE_API_URL in fe/.env to point elsewhere.
export const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL ?? 'http://localhost:8000/api',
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

api.interceptors.response.use(
  (response) => response,
  (error) => {
    if (
      axios.isAxiosError(error) &&
      error.response?.status === 401 &&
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
