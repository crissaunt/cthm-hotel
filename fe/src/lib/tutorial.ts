import { computed, reactive } from 'vue'

/**
 * Live tutorial: a lesson is a list of steps. Each step highlights one part of the real screen
 * (found by its data-tour="…" attribute) and explains it. The student either presses Next or does
 * the thing the step asks, and the step moves on by itself.
 */
export interface TutorialStep {
  id: string
  /** data-tour value of the part to highlight. No target shows the card in the middle of the screen. */
  target?: string
  /** Other data-tour parts to include in the highlight, such as a popover that opened from the target. */
  also?: string[]
  title: string
  body: string
  /**
   * next: the student presses Next.
   * input: moves on once `valid` passes for the highlighted input.
   * check: `check` is tested a few times a second. true moves to the next step, a step id jumps
   * to that step, 'done' finishes the lesson, false keeps waiting.
   */
  advance: 'next' | 'input' | 'check'
  valid?: (el: HTMLInputElement) => boolean
  check?: () => boolean | string
  /** Does the step for the student when they press "Do it for me", for steps the next ones depend on. */
  doIt?: () => void
  /** Skipped without notice when the target is not on screen (hidden on small screens, for example). */
  optional?: boolean
  /** Skipped when this returns false, such as a link the user has no permission for. */
  when?: () => boolean
  /** Keep keyboard focus where it is on a Next step, so an open list does not close. */
  keepFocus?: boolean
  /** Keep the front desk sidebar open, so its labels can be read. */
  rail?: boolean
  placement?: 'auto' | 'right'
}

export interface TutorialLesson {
  id: string
  title: string
  summary: string
  /** The page the lesson runs on. The overlay opens it first when the student is elsewhere. */
  startRoute?: string
  /** Lessons that can only start from a certain state (signed out, for the sign-in lesson). */
  available?: () => boolean
  steps: TutorialStep[]
  /** Whether the pages show example data while it runs (default true). The sign-in lesson uses the real sign-in. */
  exampleData?: boolean
  /**
   * For a lesson about a side panel: its data-tour name, the step that opens it and the step that closes it. When the
   * panel is gone in between (closed by accident, or the browser was refreshed) the lesson goes back to the opening step.
   */
  panel?: { target: string; openStep: string; closeStep: string }
  /** Shows guests in the hotel with a security deposit still held, for a lesson that gives one back. */
  depositHeld?: () => boolean
  /** Lesson to start when this one ends, if any. */
  next?: () => string | null
}

interface TutorialState {
  lessonId: string | null
  index: number
  completed: string[]
}

const STORAGE_KEY = 'cthm_tutorial'

function restore(): TutorialState {
  try {
    const saved = JSON.parse(localStorage.getItem(STORAGE_KEY) ?? 'null') as Partial<TutorialState> | null
    return {
      lessonId: typeof saved?.lessonId === 'string' ? saved.lessonId : null,
      index: typeof saved?.index === 'number' ? saved.index : 0,
      completed: Array.isArray(saved?.completed) ? saved.completed.filter((id) => typeof id === 'string') : [],
    }
  } catch {
    return { lessonId: null, index: 0, completed: [] }
  }
}

export const tutorial = reactive<TutorialState>(restore())

const lessons = new Map<string, TutorialLesson>()

export function registerLessons(list: TutorialLesson[]): void {
  for (const lesson of list) lessons.set(lesson.id, lesson)
}

export function allLessons(): TutorialLesson[] {
  return [...lessons.values()]
}

function save(): void {
  localStorage.setItem(STORAGE_KEY, JSON.stringify(tutorial))
}

export const activeLesson = computed(() => (tutorial.lessonId ? (lessons.get(tutorial.lessonId) ?? null) : null))
export const activeStep = computed(() => activeLesson.value?.steps[tutorial.index] ?? null)

/** True while a step asks for the front desk sidebar to stay open. */
export const railOpen = computed(() => activeStep.value?.rail === true)

export function startLesson(id: string): void {
  if (!lessons.has(id)) return
  tutorial.lessonId = id
  tutorial.index = 0
  skipUnwanted(1)
  save()
}

/** Moves past steps whose `when` says no, in the direction of travel. */
function skipUnwanted(direction: 1 | -1): void {
  const steps = activeLesson.value?.steps ?? []
  while (steps[tutorial.index]?.when && !steps[tutorial.index]!.when!()) {
    tutorial.index += direction
  }
  if (tutorial.index < 0) tutorial.index = 0
}

export function nextStep(): void {
  const lesson = activeLesson.value
  if (!lesson) return
  tutorial.index += 1
  skipUnwanted(1)
  if (tutorial.index >= lesson.steps.length) completeLesson()
  else save()
}

export function prevStep(): void {
  if (!activeLesson.value || tutorial.index === 0) return
  const from = tutorial.index
  tutorial.index -= 1
  skipUnwanted(-1)
  // Nothing wanted before this step: stay put.
  if (activeLesson.value.steps[tutorial.index]?.when?.() === false) tutorial.index = from
  save()
}

export function goToStep(id: string): void {
  const index = activeLesson.value?.steps.findIndex((step) => step.id === id) ?? -1
  if (index < 0) return
  tutorial.index = index
  save()
}

export function completeLesson(): void {
  const lesson = activeLesson.value
  if (!lesson) return
  if (!tutorial.completed.includes(lesson.id)) tutorial.completed.push(lesson.id)
  const following = lesson.next?.() ?? null
  tutorial.lessonId = null
  tutorial.index = 0
  save()
  if (following) startLesson(following)
}

export function exitTutorial(): void {
  tutorial.lessonId = null
  tutorial.index = 0
  save()
}

export function isCompleted(id: string): boolean {
  return tutorial.completed.includes(id)
}

/** Every element marked data-tour="name" that is on screen, such as all the cells of a table column. */
export function tourElements(name: string): HTMLElement[] {
  return findTour(name).filter((el) => {
    const rect = el.getBoundingClientRect()
    return rect.width > 0 || rect.height > 0
  })
}

/**
 * Elements for a tour name. "col:<table>:<n>" names column n (from 1) of the table marked
 * data-tour="<table>": its header cell and every cell under it, so a step can explain one column.
 */
function findTour(name: string): HTMLElement[] {
  const column = /^col:(.+):(\d+)$/.exec(name)
  if (column) {
    const table = document.querySelector<HTMLElement>(`[data-tour="${column[1]}"]`)
    const n = column[2]
    if (!table) return []
    return [...table.querySelectorAll<HTMLElement>(`thead tr > :nth-child(${n}), tbody tr > :nth-child(${n})`)]
  }
  return [...document.querySelectorAll<HTMLElement>(`[data-tour="${name}"]`)]
}

/** The element marked data-tour="name", when it is on screen. */
export function tourElement(name: string): HTMLElement | null {
  const el = findTour(name)[0]
  // The fields inside a closed "More details" still have a size, so ask the browser if they are really shown.
  if (!el || !el.checkVisibility()) return null
  const rect = el.getBoundingClientRect()
  return rect.width > 0 || rect.height > 0 ? el : null
}

/** For a check step: true once the browser is on this path. */
export const onPage = (path: string) => () => window.location.pathname.replace(/\/$/, '') === path
