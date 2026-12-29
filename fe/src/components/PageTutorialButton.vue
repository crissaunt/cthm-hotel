<script setup lang="ts">
import { computed } from 'vue'
import '@/lib/tutorial-lessons'
import { activeLesson, allLessons, isCompleted, startLesson } from '@/lib/tutorial'
import Icon from '@/components/Icon.vue'

/** Starts the tutorial lesson for the page it sits on. Placed beside the page title, or at the top of a side panel. */
const props = defineProps<{ lesson: string; label?: string }>()

const title = computed(() => allLessons().find((lesson) => lesson.id === props.lesson)?.title ?? 'this page')
const done = computed(() => isCompleted(props.lesson))
</script>

<template>
  <button
    v-if="!activeLesson"
    type="button"
    class="inline-flex items-center gap-2 rounded-lg bg-orange-700 px-3 py-1.5 text-sm font-medium text-white transition hover:bg-orange-800"
    :aria-label="`${done ? 'Replay' : 'Start'} the tutorial for ${title}`"
    @click="startLesson(lesson)"
  >
    <Icon :name="done ? 'circle-check' : 'graduation-cap'" />
    {{ label ?? 'Page tutorial' }}
  </button>
</template>
