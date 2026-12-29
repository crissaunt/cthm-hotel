import type { TutorialStep } from '@/lib/tutorial'
import { onPage, tourElement } from '@/lib/tutorial'

type Extra = Partial<TutorialStep>

/** A step the student reads, then presses Next. */
export function explain(id: string, target: string | undefined, title: string, body: string, extra: Extra = {}): TutorialStep {
  return { id, target, title, body, advance: 'next', ...extra }
}

/** Like explain, but skipped when the part is not on screen (an empty table, a button only some users see). */
export function maybe(id: string, target: string, title: string, body: string, extra: Extra = {}): TutorialStep {
  return explain(id, target, title, body, { optional: true, ...extra })
}

/** The student presses or types; the step moves on once `done` is true. */
export function act(id: string, target: string, title: string, body: string, done: () => boolean, extra: Extra = {}): TutorialStep {
  return { id, target, title, body, advance: 'check', check: done, ...extra }
}

/** True once the element named `name` is on screen, such as a sidebar or dialog that a press opens. */
export const shown = (name: string) => () => tourElement(name) !== null
/** True once the element named `name` has gone, such as a sidebar the student closed. */
export const gone = (name: string) => () => tourElement(name) === null
/** True once the input named `name` holds some text. */
export const filled = (name: string) => () => {
  const el = tourElement(name)
  return el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement ? el.value.trim() !== '' : false
}
/** True once the select named `name` no longer has `from` chosen. */
export const changed = (name: string, from: string) => () => {
  const el = tourElement(name)
  return el instanceof HTMLSelectElement ? el.value !== from : false
}
export { onPage }

/** One optional step per table column: [title, body] in column order. Skipped when the table has no rows. */
export function columns(table: string, list: [title: string, body: string][]): TutorialStep[] {
  return list.map(([title, body], i) => ({
    id: `${table}-col-${i + 1}`,
    target: `col:${table}:${i + 1}`,
    title: `${title} column`,
    body,
    advance: 'next',
    optional: true,
  }))
}

/** The closing card of a page lesson. */
export function finish(page: string): TutorialStep {
  return explain(
    'done',
    undefined,
    `That’s ${page}`,
    'Press Finish to end this lesson. You can replay it any time with the Page tutorial button beside the page title.',
  )
}

/** True once the text of `name` differs from what it was when the step started, such as a date after an arrow press. */
export const textChanges = (name: string) => {
  let first: string | null = null
  return () => {
    const el = tourElement(name)
    const text = el instanceof HTMLInputElement ? el.value : (el?.textContent?.trim() ?? '')
    if (first === null) {
      first = text
      return false
    }
    if (text !== first) {
      first = null
      return true
    }
    return false
  }
}

/** How long the student must stop typing before a typing step moves on. */
const SETTLE_MS = 1200

/** True once the input named `name` holds at least `min` characters and the student has stopped typing or left it. */
export const typed = (name: string, min = 2) => {
  let last = ''
  let since = 0
  return () => {
    const el = tourElement(name)
    if (!(el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement)) return false
    const value = el.value.trim()
    if (value !== last) {
      last = value
      since = performance.now()
    }
    if (value.length < min) return false
    return document.activeElement !== el || performance.now() - since > SETTLE_MS
  }
}

/** True once a checkbox or radio inside the part named `name` is on. */
export const ticked = (name: string) => () => tourElement(name)?.querySelector('input:checked') != null

// ---- "Do it for me": what the tutorial does when the student would rather not do a step themselves ----

/** Presses the part named `name`, or the first thing inside it that matches `inside`. */
export const press = (name: string, inside?: string) => () => {
  const el = tourElement(name)
  const target = inside ? el?.querySelector<HTMLElement>(inside) : el
  target?.click()
}

/** Fills the input or list named `name`, the way typing or choosing would. */
export const fill = (name: string, value: string) => () => {
  const el = tourElement(name)
  if (!(el instanceof HTMLInputElement || el instanceof HTMLTextAreaElement || el instanceof HTMLSelectElement)) return
  el.value = value
  el.dispatchEvent(new Event('input', { bubbles: true }))
  el.dispatchEvent(new Event('change', { bubbles: true }))
  el.blur()
}

/** The closing card of a side panel lesson. */
export function finishPanel(panel: string): TutorialStep {
  return explain(
    'done',
    undefined,
    `That’s ${panel}`,
    'Press Finish to end this lesson and go back to the real hotel. You can replay it any time from the Tutorial menu, or with the Panel tutorial button at the top of the panel.',
  )
}
