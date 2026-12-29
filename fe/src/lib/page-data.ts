import { reactive } from 'vue'
import axios from 'axios'
import { api, TOKEN_KEY } from './api'

/**
 * Page data that shows at once on a repeat visit.
 *
 * readPage() keeps the last answer of each address. When a page opens again it shows that answer straight away, asks
 * the server for a fresh one in the background, and shows it when it differs. A page opened for the first time waits
 * for the server as before.
 *
 * Use it for lists and overviews. Read with api.get, always fresh, what someone acts on with money: an open bill, the
 * cashbox, the end of day, a quote.
 *
 * Answers live in this tab only (sessionStorage, so a reload keeps them) and go away at sign-out or when it closes.
 */

type Params = Record<string, string | number | undefined>

interface Kept {
  /** The sign-in it belongs to, so nobody sees what the last person had open. */
  owner: string
  at: number
  body: string
}

const PREFIX = 'cthm_page:'
/** Older answers are not shown: after this long, waiting for the real one is better than a surprise. */
const MAX_AGE_MS = 60 * 60 * 1000
/** A kept answer older than this is marked by the bar while its fresh one loads. Pages that refresh themselves stay under it. */
const MARK_AGE_MS = 60 * 1000

const kept = new Map<string, Kept>()
const running = new Map<string, { writes: number; answer: Promise<string> }>()
const latest = new Map<string, number>()
let sequence = 0
let writes = 0

/** How many reads show an answer from a while ago while the fresh one is on its way. Drives the thin bar at the top of the app. */
export const refreshing = reactive({ count: 0 })

// Anything that is not a plain read may change what the next read returns, so a read already on its way when a change
// is sent, or before it is answered, must not be shared with a page that reloads after it.
function countWrite(method: string | undefined) {
  if ((method ?? 'get').toLowerCase() !== 'get') writes++
}
api.interceptors.request.use((config) => {
  countWrite(config.method)
  return config
})
api.interceptors.response.use(
  (response) => {
    countWrite(response.config.method)
    return response
  },
  (error) => {
    if (axios.isAxiosError(error)) countWrite(error.config?.method)
    return Promise.reject(error)
  },
)

/** The part of the token before "|" is its number: new at every sign-in, and no use to anyone on its own. */
function owner(): string {
  return (localStorage.getItem(TOKEN_KEY) ?? '').split('|')[0] ?? ''
}

function keyOf(url: string, params: Params): string {
  const used = Object.entries(params)
    .filter(([, value]) => value !== undefined)
    .sort(([a], [b]) => a.localeCompare(b))
  return `${url}?${used.map(([name, value]) => `${name}=${encodeURIComponent(String(value))}`).join('&')}`
}

function find(key: string): Kept | null {
  let entry = kept.get(key)
  if (!entry) {
    try {
      const saved = sessionStorage.getItem(PREFIX + key)
      if (saved) entry = JSON.parse(saved) as Kept
    } catch {
      // Storage unavailable or unreadable: the page loads as on a first visit.
    }
  }
  if (!entry || entry.owner !== owner() || Date.now() - entry.at > MAX_AGE_MS) return null
  kept.set(key, entry)
  return entry
}

function keep(key: string, body: string, asOwner: string) {
  // Signed out, or someone else signed in, while the answer was on its way.
  if (asOwner !== owner()) return
  const entry: Kept = { owner: asOwner, at: Date.now(), body }
  kept.set(key, entry)
  try {
    sessionStorage.setItem(PREFIX + key, JSON.stringify(entry))
  } catch {
    // Storage full or unavailable: the answer stays in memory and is lost on reload.
  }
}

/** Keeps an answer the server already gave with another request, so a page that reads the address shows it at once. */
export function keepPage(url: string, body: unknown, params: Params = {}) {
  keep(keyOf(url, params), JSON.stringify(body), owner())
}

/** Forgets every kept answer. Called at sign-in and sign-out. */
export function forgetPages() {
  kept.clear()
  running.clear()
  try {
    Object.keys(sessionStorage)
      .filter((name) => name.startsWith(PREFIX))
      .forEach((name) => sessionStorage.removeItem(name))
  } catch {
    // Storage unavailable: there is nothing to remove.
  }
}

/** Asks the server. Two parts of a page that want the same address at the same time share one request. */
function ask(key: string, url: string, params: Params): Promise<string> {
  const shared = running.get(key)
  if (shared && shared.writes === writes) return shared.answer

  const asOwner = owner()
  const number = ++sequence
  const answer = api.get<unknown>(url, { params }).then((response) => {
    const body = JSON.stringify(response.data)
    // An older answer that arrives late must not replace a newer one.
    if (number > (latest.get(key) ?? 0)) {
      latest.set(key, number)
      keep(key, body, asOwner)
    }
    return body
  })
  const entry = { writes, answer }
  running.set(key, entry)
  const done = () => {
    if (running.get(key) === entry) running.delete(key)
  }
  answer.then(done, done)
  return answer
}

/**
 * Reads several addresses that only make sense together. `show` gets all of the answers, in order: first the kept
 * ones, when every address has one, then the fresh ones, unless nothing changed. Rejects when a fresh read fails; what
 * was already shown can stay on screen.
 */
export async function readPages<T extends unknown[]>(reads: { url: string; params?: Params }[], show: (...bodies: T) => void): Promise<void> {
  const wanted = reads.map(({ url, params = {} }) => ({ url, params, key: keyOf(url, params) }))
  const parse = (bodies: string[]) => bodies.map((body) => JSON.parse(body)) as T

  const before = wanted.map(({ key }) => find(key))
  const complete = before.every((entry) => entry !== null)
  const marked = complete && before.some((entry) => Date.now() - (entry?.at ?? 0) > MARK_AGE_MS)

  if (complete) show(...parse(before.map((entry) => entry?.body ?? '')))
  if (marked) refreshing.count++

  try {
    const fresh = await Promise.all(wanted.map(({ key, url, params }) => ask(key, url, params)))
    if (!complete || fresh.some((body, index) => body !== before[index]?.body)) show(...parse(fresh))
  } finally {
    if (marked) refreshing.count--
  }
}

/** Reads one address: shows the kept answer at once when there is one, then the fresh one when it differs. */
export function readPage<T>(url: string, show: (body: T) => void, params: Params = {}): Promise<void> {
  return readPages<[T]>([{ url, params }], show)
}

/**
 * For a page whose filters can change while it loads. Call it at the start of each load: the function it returns is
 * true only while that load is still the newest one, so a late answer for the old filter is ignored.
 */
export function newestLoad(): () => () => boolean {
  let number = 0
  return () => {
    const mine = ++number
    return () => mine === number
  }
}
