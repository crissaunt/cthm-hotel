<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { dateTime, type SavedSignature, type SignatureDraft } from '@/lib/reservation-detail'
import { workingProperty } from '@/lib/properties'
import SignaturePad from '@/components/SignaturePad.vue'

/** The guest's signature on the registration card: drawn here, or given on the printed card. The page that holds it saves it. */
const props = defineProps<{ saved: SavedSignature | null }>()
const draft = defineModel<SignatureDraft | null>({ required: true })

const signingAgain = ref(false)
const timeZone = computed(() => workingProperty.list.find((item) => item.id === workingProperty.id)?.timezone || undefined)
const showForm = computed(() => props.saved === null || signingAgain.value || draft.value !== null)

const image = computed({
  get: () => (draft.value?.method === 'screen' ? draft.value.image : null),
  set: (value: string | null) => {
    draft.value = value === null ? null : { method: 'screen', image: value }
  },
})
const onPaper = computed({
  get: () => draft.value?.method === 'paper',
  set: (value: boolean) => {
    draft.value = value ? { method: 'paper', image: null } : null
  },
})

// A new signature is on record: show it, not the empty box.
watch(() => props.saved?.at, () => (signingAgain.value = false))

function keepSaved() {
  draft.value = null
  signingAgain.value = false
}
</script>

<template>
  <div class="space-y-3">
    <template v-if="saved && !showForm">
      <img v-if="saved.image" :src="saved.image" alt="The guest's signature" class="h-24 max-w-full rounded-lg bg-white object-contain ring-1 ring-brand-line" />
      <p class="text-sm text-ink">
        {{ saved.method === 'screen' ? 'Signed on screen' : 'Signed on the printed card' }}
        <span class="block text-xs text-muted">Recorded by {{ saved.by ?? 'staff' }}, {{ dateTime(saved.at, timeZone) }}</span>
      </p>
      <button type="button" class="text-sm font-semibold text-brand hover:underline" @click="signingAgain = true">Sign again</button>
    </template>

    <template v-else>
      <SignaturePad v-if="!onPaper" v-model="image" />
      <label class="flex items-center gap-3 text-sm text-ink">
        <input v-model="onPaper" type="checkbox" class="h-4 w-4 accent-brand" />
        The guest signed the printed card instead
      </label>
      <button v-if="saved" type="button" class="text-sm font-semibold text-brand hover:underline" @click="keepSaved">Keep the signature on record</button>
    </template>
  </div>
</template>
