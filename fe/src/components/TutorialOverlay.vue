<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import '@/lib/tutorial-lessons'
import {
  activeLesson,
  activeStep,
  completeLesson,
  exitTutorial,
  goToStep,
  nextStep,
  prevStep,
  tourElement,
  tourElements,
  tutorial,
} from '@/lib/tutorial'
import Icon from '@/components/Icon.vue'
import { demoActive } from '@/lib/tutorial-demo'

interface Box {
  top: number
  left: number
  width: number
  height: number
}

const PAD = 6
const GAP = 12
const MISSING_AFTER_MS = 1500
/** Space kept free at the top for the sticky app header when scrolling a part into view. */
const HEADER_ROOM = 88

const router = useRouter()
const card = ref<HTMLElement | null>(null)
const box = ref<Box | null>(null)
const cardPos = ref({ top: 0, left: 0 })
const missing = ref(false)
/** The student came back to a step that is already done, so they press Next instead of being sent forward again. */
const alreadyDone = ref(false)
const viewport = ref({ width: window.innerWidth, height: window.innerHeight })

let frame = 0
let checkTimer: number | undefined
let stepShownAt = 0
let scrolled = false
let direction: 1 | -1 = 1
let inputTarget: HTMLInputElement | null = null

const step = activeStep
const isLast = computed(() => !!activeLesson.value && tutorial.index >= activeLesson.value.steps.length - 1)
const showNext = computed(() => step.value?.advance === 'next' || missing.value || alreadyDone.value)
const total = computed(() => activeLesson.value?.steps.length ?? 0)

function sameBox(a: Box | null, b: Box | null): boolean {
  if (!a || !b) return a === b
  return a.top === b.top && a.left === b.left && a.width === b.width && a.height === b.height
}

/** The highlighted area: the target plus any popovers named in `also`, with a little padding. */
function measure(): Box | null {
  const current = step.value
  if (!current?.target) return null
  // A column step lights the whole column; any other step lights the first match only, such as the first row's
  // Check in button rather than every row's.
  const pick = (name: string) => (name.startsWith('col:') ? tourElements(name) : [tourElement(name)].filter((el): el is HTMLElement => !!el))
  const main = pick(current.target)
  if (!main.length) return null
  const parts = [...main, ...(current.also ?? []).flatMap(pick)]
  let top = Infinity
  let left = Infinity
  let right = -Infinity
  let bottom = -Infinity
  for (const part of parts) {
    const r = part.getBoundingClientRect()
    top = Math.min(top, r.top)
    left = Math.min(left, r.left)
    right = Math.max(right, r.right)
    bottom = Math.max(bottom, r.bottom)
  }
  return {
    top: Math.round(top - PAD),
    left: Math.round(left - PAD),
    width: Math.round(right - left + PAD * 2),
    height: Math.round(bottom - top + PAD * 2),
  }
}

/** Places the card next to the highlight where it fits: to the right for the sidebar, otherwise below or above. */
function placeCard(target: Box | null) {
  const el = card.value
  if (!el) return
  const w = el.offsetWidth
  const h = el.offsetHeight
  const vw = window.innerWidth
  const vh = window.innerHeight
  const clampX = (x: number) => Math.max(GAP, Math.min(x, vw - w - GAP))
  const clampY = (y: number) => Math.max(GAP, Math.min(y, vh - h - GAP))

  if (!target) {
    cardPos.value = { top: clampY((vh - h) / 2), left: clampX((vw - w) / 2) }
    return
  }
  const right = target.left + target.width + GAP
  const below = target.top + target.height + GAP
  const above = target.top - GAP - h
  const preferRight = step.value?.placement === 'right'

  if (preferRight && right + w <= vw - GAP) {
    cardPos.value = { top: clampY(target.top), left: right }
  } else if (below + h <= vh - GAP) {
    cardPos.value = { top: below, left: clampX(target.left) }
  } else if (above >= GAP) {
    cardPos.value = { top: above, left: clampX(target.left) }
  } else if (right + w <= vw - GAP) {
    cardPos.value = { top: clampY(target.top), left: right }
  } else if (target.left - GAP - w >= GAP) {
    cardPos.value = { top: clampY(target.top), left: target.left - GAP - w }
  } else {
    // The highlight fills the screen: keep the card in the bottom corner.
    cardPos.value = { top: vh - h - GAP, left: vw - w - GAP }
  }
}

function tick() {
  frame = requestAnimationFrame(tick)
  const current = step.value
  if (!current) return
  viewport.value = { width: window.innerWidth, height: window.innerHeight }

  const next = measure()
  if (!sameBox(next, box.value)) box.value = next

  if (current.target) {
    const el = tourElement(current.target)
    if (el && !scrolled) {
      scrolled = true
      el.scrollIntoView({ block: 'nearest', inline: 'nearest' })
      // The app header (4rem) stays at the top of the screen, so a part scrolled to the top edge would sit under it.
      const top = el.getBoundingClientRect().top
      if (top < HEADER_ROOM) window.scrollBy({ top: top - HEADER_ROOM })
    }
    if (!el && performance.now() - stepShownAt > MISSING_AFTER_MS) {
      const reopen = panelStepToReopen()
      if (reopen) {
        direction = 1
        goToStep(reopen)
        return
      }
      if (current.optional) {
        move(direction)
        return
      }
      missing.value = true
    } else if (el) {
      missing.value = false
    }
  }
  placeCard(box.value)
}

/** The opening step of a side panel lesson, when the panel should be open but is not. */
function panelStepToReopen(): string | null {
  const lesson = activeLesson.value
  if (!lesson?.panel || tourElement(lesson.panel.target)) return null
  const at = (id: string) => lesson.steps.findIndex((item) => item.id === id)
  return tutorial.index > at(lesson.panel.openStep) && tutorial.index < at(lesson.panel.closeStep) ? lesson.panel.openStep : null
}

function runCheck() {
  const current = step.value
  if (current?.advance !== 'check' || !current.check || alreadyDone.value) return
  const result = current.check()
  if (result === true) move(1)
  else if (result === 'done') completeLesson()
  else if (typeof result === 'string') {
    direction = 1
    goToStep(result)
  }
}

function onInput() {
  const current = step.value
  if (current?.advance === 'input' && inputTarget && current.valid?.(inputTarget)) move(1)
}

function detachInput() {
  inputTarget?.removeEventListener('input', onInput)
  inputTarget = null
}

function move(to: 1 | -1) {
  direction = to
  if (to === 1) nextStep()
  else prevStep()
}

function onSkip() {
  // The step's own check moves on once the thing is done.
  if (step.value?.doIt) step.value.doIt()
  else move(1)
}

function onNext() {
  if (isLast.value) completeLesson()
  else move(1)
}

function onKey(event: KeyboardEvent) {
  if (event.key === 'Escape' && step.value) {
    event.stopPropagation()
    exitTutorial()
  }
}

/** Each new step: reset the timers, hook up an input step, and put focus where the student should act. */
async function onStepChange() {
  detachInput()
  missing.value = false
  alreadyDone.value = direction === -1 && step.value?.advance === 'check' && step.value.check?.() === true
  scrolled = false
  stepShownAt = performance.now()
  box.value = null
  const current = step.value
  if (!current) return
  await nextTick()
  // Look at once, so a step that waits for a change knows the value from before a quick press.
  runCheck()
  if (step.value !== current) return

  // An input step may already be filled (by the browser's saved logins, for example), and an
  // element can take a moment to appear after a page change, so wait for it briefly.
  if (current.advance === 'input' && current.target) {
    for (let tries = 0; tries < 20 && step.value === current; tries++) {
      const el = tourElement(current.target)
      if (el instanceof HTMLInputElement) {
        inputTarget = el
        el.addEventListener('input', onInput)
        el.focus()
        onInput()
        return
      }
      await new Promise((resolve) => setTimeout(resolve, 100))
    }
    return
  }

  if (current.advance === 'check' && current.target) {
    const el = tourElement(current.target)
    const focusable = el?.matches('button, a, input, select, textarea') ? el : el?.querySelector<HTMLElement>('button, a, input')
    focusable?.focus()
    return
  }

  if (!current.keepFocus) card.value?.focus()
}

/** A lesson can need a certain page, or only make sense signed out. Checked when a lesson starts or the page reloads. */
async function onLessonChange() {
  const lesson = activeLesson.value
  if (!lesson) return
  direction = 1
  await router.isReady()
  if (lesson.available && !lesson.available()) {
    exitTutorial()
    return
  }
  if (lesson.startRoute && !router.currentRoute.value.path.startsWith(lesson.startRoute)) {
    await router.push(lesson.startRoute)
  }
}

watch(() => tutorial.lessonId, onLessonChange)
watch(step, onStepChange)

onMounted(() => {
  frame = requestAnimationFrame(tick)
  checkTimer = window.setInterval(runCheck, 250)
  window.addEventListener('keydown', onKey, true)
  onLessonChange()
  onStepChange()
})

onUnmounted(() => {
  cancelAnimationFrame(frame)
  window.clearInterval(checkTimer)
  window.removeEventListener('keydown', onKey, true)
  detachInput()
})

// The dimmed area is four panels around the highlight, so the highlighted part stays clickable.
const panels = computed(() => {
  const b = box.value
  const { width: vw, height: vh } = viewport.value
  if (!b) return [{ top: 0, left: 0, width: vw, height: vh }]
  const top = Math.max(0, b.top)
  const bottom = Math.min(vh, b.top + b.height)
  return [
    { top: 0, left: 0, width: vw, height: top },
    { top: bottom, left: 0, width: vw, height: Math.max(0, vh - bottom) },
    { top, left: 0, width: Math.max(0, b.left), height: Math.max(0, bottom - top) },
    { top, left: b.left + b.width, width: Math.max(0, vw - b.left - b.width), height: Math.max(0, bottom - top) },
  ]
})

const px = (b: Box) => ({ top: `${b.top}px`, left: `${b.left}px`, width: `${b.width}px`, height: `${b.height}px` })
</script>

<template>
  <div v-if="step" class="tutorial-overlay">
    <div v-for="(panel, i) in panels" :key="i" class="fixed z-[60] bg-ink/40" :style="px(panel)" aria-hidden="true" />
    <div
      v-if="box"
      class="pointer-events-none fixed z-[60] rounded-sm ring-2 ring-brand ring-offset-2 ring-offset-white transition-all duration-150 motion-reduce:transition-none"
      :style="px(box)"
      aria-hidden="true"
    />

    <div
      ref="card"
      role="dialog"
      aria-modal="false"
      :aria-label="`Tutorial: ${activeLesson?.title}`"
      tabindex="-1"
      class="fixed z-[61] w-80 max-w-[calc(100vw-24px)] rounded-sm bg-white p-4 text-sm text-ink shadow-xl ring-1 ring-brand-line focus:outline-none"
      :style="{ top: `${cardPos.top}px`, left: `${cardPos.left}px` }"
    >
      <div class="flex items-center justify-between gap-2">
        <p class="flex items-center gap-2 text-xs font-semibold uppercase tracking-wide text-brand">
          <Icon name="graduation-cap" /> Step {{ tutorial.index + 1 }} of {{ total }}
          <span v-if="demoActive" class="rounded-xs bg-orange-50 px-1.5 py-0.5 font-medium normal-case tracking-normal text-orange-900 ring-1 ring-orange-200">Example data</span>
        </p>
        <button
          type="button"
          class="rounded-xs p-1 text-muted hover:bg-gray-100 hover:text-ink"
          aria-label="Exit tutorial"
          title="Exit tutorial (Esc)"
          @click="exitTutorial"
        >
          <Icon name="xmark" />
        </button>
      </div>

      <div aria-live="polite">
        <p class="mt-2 font-semibold">{{ step.title }}</p>
        <p class="mt-1 text-muted">{{ step.body }}</p>
        <p v-if="missing" class="mt-2 rounded-xs bg-amber-50 p-2 text-xs text-amber-800">
          This part isn’t on screen right now. Press Next to carry on.
        </p>
        <p v-else-if="!showNext" class="mt-2 flex items-center gap-2 text-xs font-semibold text-brand">
          <Icon name="hand-pointer" /> Your turn: do this on the highlighted part.
        </p>
      </div>

      <div class="mt-4 flex items-center justify-between gap-2">
        <button
          type="button"
          class="rounded-xs px-3 py-1.5 text-sm text-muted hover:bg-gray-100 hover:text-ink disabled:invisible"
          :disabled="tutorial.index === 0"
          @click="move(-1)"
        >
          <Icon name="arrow-left" /> Back
        </button>
        <button
          v-if="!showNext"
          type="button"
          class="rounded-xs px-3 py-1.5 text-sm text-muted hover:bg-gray-100 hover:text-ink"
          :title="step.doIt ? 'Let the tutorial do this step' : 'Move on without doing this step'"
          @click="onSkip"
        >
          {{ step.doIt ? 'Do it for me' : 'Skip' }} <Icon name="arrow-right" />
        </button>
        <button
          v-if="showNext"
          type="button"
          class="rounded-xs bg-brand px-3 py-1.5 text-sm font-medium text-white hover:bg-brand-dark"
          @click="onNext"
        >
          {{ isLast ? 'Finish' : 'Next' }} <Icon v-if="!isLast" name="arrow-right" />
        </button>
      </div>
    </div>
  </div>
</template>
