<script setup lang="ts">
import { ref } from 'vue'
import { api, errorMessage, fieldErrors } from '@/lib/api'
import { can } from '@/lib/session'

/**
 * How the booking is guaranteed, which decides whether a no-show is charged. Money paid or a deposit held count on
 * their own; otherwise the desk records written proof here. A payment method or a company name is not a guarantee.
 */
const props = defineProps<{
  propertyId: number
  reservationId: number
  guarantee: { type: string; reference: string | null } | null
  advance: number
  editable: boolean
}>()
const emit = defineEmits<{ saved: [] }>()

const TYPES = ['Card pre-authorisation', 'Company guarantee letter', 'Travel agent voucher', 'Other written guarantee']
const open = ref(false)
const form = ref({ type: TYPES[0], reference: '' })
const saving = ref(false)
const error = ref('')
const errors = ref<Record<string, string>>({})

async function save() {
  saving.value = true
  error.value = ''
  errors.value = {}
  try {
    await api.post(`/properties/${props.propertyId}/reservations/${props.reservationId}/guarantee`, {
      type: form.value.type,
      reference: form.value.reference.trim(),
    })
    open.value = false
    form.value.reference = ''
    emit('saved')
  } catch (e) {
    errors.value = fieldErrors(e)
    error.value = errors.value.reference ? '' : errorMessage(e)
  } finally {
    saving.value = false
  }
}

const inputClass =
  'mt-1 w-full rounded-lg bg-white px-3 py-2 text-sm text-ink ring-1 ring-brand-line focus:outline-none focus:ring-2 focus:ring-brand/30'
</script>

<template>
  <section class="rounded-xl bg-white p-4 text-sm ring-1 ring-brand-line">
    <div class="flex items-center justify-between gap-3">
      <h3 class="font-semibold text-ink">Guarantee</h3>
      <button v-if="editable && can('reservations.amend') && !open" type="button" class="text-sm text-brand hover:underline" @click="open = true">
        {{ guarantee ? 'Change' : 'Record guarantee' }}
      </button>
    </div>
    <p v-if="guarantee" class="mt-1 text-ink">
      {{ guarantee.type }}<span v-if="guarantee.reference" class="text-muted"> · {{ guarantee.reference }}</span>
    </p>
    <p v-else-if="advance > 0" class="mt-1 text-ink">Advance paid</p>
    <p v-else class="mt-1 text-muted">Not guaranteed. A no-show would not be charged.</p>

    <form v-if="open" class="mt-3 grid gap-3 sm:grid-cols-2" @submit.prevent="save">
      <label class="block text-xs font-medium text-ink">
        Proof
        <select v-model="form.type" :class="inputClass">
          <option v-for="type in TYPES" :key="type">{{ type }}</option>
        </select>
      </label>
      <label class="block text-xs font-medium text-ink">
        Reference
        <input v-model="form.reference" maxlength="120" placeholder="Authorisation or letter number" :class="inputClass" />
        <span v-if="errors.reference" class="mt-1 block text-xs text-red-700">{{ errors.reference }}</span>
      </label>
      <p class="text-xs text-muted sm:col-span-2">Never enter a card number. Use the authorisation code or the letter's reference.</p>
      <p v-if="error" class="text-xs text-red-700 sm:col-span-2">{{ error }}</p>
      <div class="flex justify-end gap-2 sm:col-span-2">
        <button type="button" class="rounded-lg bg-white px-3 py-1.5 text-sm text-ink ring-1 ring-brand-line" @click="open = false">Cancel</button>
        <button
          type="submit"
          :disabled="saving || form.reference.trim().length < 3"
          class="rounded-lg bg-brand px-3 py-1.5 text-sm font-semibold text-white transition-colors hover:bg-brand-dark disabled:opacity-50"
        >
          {{ saving ? 'Saving…' : 'Save' }}
        </button>
      </div>
    </form>
  </section>
</template>
