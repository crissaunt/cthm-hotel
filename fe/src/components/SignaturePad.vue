<script setup lang="ts">
import { onMounted, ref, watch } from 'vue'

/** A box the guest signs in with a finger, a pen or the mouse. The model is the drawing as a PNG data URL, or null while empty. */
const model = defineModel<string | null>({ required: true })

// The drawing keeps this size whatever the screen, so it looks the same on the card.
const WIDTH = 900
const HEIGHT = 240
/** A stray tap is not a signature: the pen has to travel this far. */
const MIN_LENGTH = 60

const canvas = ref<HTMLCanvasElement | null>(null)
let drawing = false
let length = 0
let last = { x: 0, y: 0 }

function pen(): CanvasRenderingContext2D | null {
  const context = canvas.value?.getContext('2d') ?? null
  if (context) {
    context.lineWidth = 4
    context.lineCap = 'round'
    context.lineJoin = 'round'
    context.strokeStyle = '#1c1023'
  }
  return context
}

function point(event: PointerEvent) {
  const box = canvas.value!.getBoundingClientRect()
  return { x: ((event.clientX - box.left) / box.width) * WIDTH, y: ((event.clientY - box.top) / box.height) * HEIGHT }
}

function start(event: PointerEvent) {
  if (event.button !== 0) return
  drawing = true
  last = point(event)
  canvas.value?.setPointerCapture(event.pointerId)
}

function move(event: PointerEvent) {
  const context = drawing ? pen() : null
  if (!context) return
  const next = point(event)
  context.beginPath()
  context.moveTo(last.x, last.y)
  context.lineTo(next.x, next.y)
  context.stroke()
  length += Math.hypot(next.x - last.x, next.y - last.y)
  last = next
}

function stop() {
  if (!drawing) return
  drawing = false
  if (length >= MIN_LENGTH) model.value = canvas.value?.toDataURL('image/png') ?? null
}

function wipe() {
  length = 0
  pen()?.clearRect(0, 0, WIDTH, HEIGHT)
}

function clear() {
  wipe()
  model.value = null
}

// Cleared from outside, for example when the details changed after signing.
watch(model, (value) => {
  if (value === null) wipe()
})

// Coming back to the step shows what was signed.
onMounted(() => {
  if (model.value === null) return
  const image = new Image()
  image.onload = () => pen()?.drawImage(image, 0, 0)
  image.src = model.value
  length = MIN_LENGTH
})
</script>

<template>
  <div>
    <div class="relative">
      <canvas
        ref="canvas"
        :width="WIDTH"
        :height="HEIGHT"
        role="img"
        :aria-label="model ? 'The guest has signed' : 'Signature box, empty'"
        class="block aspect-[15/4] w-full max-w-2xl cursor-crosshair touch-none rounded-xs bg-white ring-1 ring-gray-400"
        @pointerdown="start"
        @pointermove="move"
        @pointerup="stop"
        @pointercancel="stop"
      />
    </div>
    <div class="mt-2 flex max-w-2xl items-center justify-between gap-4 text-sm">
      <p class="text-muted">Sign with a finger, a pen or the mouse.</p>
      <button type="button" class="font-semibold text-brand hover:underline" @click="clear">Clear</button>
    </div>
  </div>
</template>
