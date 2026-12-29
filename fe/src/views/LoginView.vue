<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { login } from '@/lib/session'
import { errorMessage } from '@/lib/api'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'
import { isCompleted, startLesson } from '@/lib/tutorial'

const router = useRouter()
const route = useRoute()
const email = ref('')
const password = ref('')
const error = ref('')
const submitting = ref(false)

// The front desk's first page loads while the person types, so it opens as soon as they are in.
onMounted(() => {
  import('@/views/front-desk/FrontDeskTodayView.vue').catch(() => {
    // Offline or an old address: the page is fetched again when it opens.
  })
})

async function submit() {
  error.value = ''
  submitting.value = true
  try {
    await login(email.value, password.value)
    const redirect = typeof route.query.redirect === 'string' ? route.query.redirect : '/'
    await router.push(redirect)
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <div class="grid min-h-screen lg:grid-cols-2">
    <div data-tour="login.brand" class="hidden flex-col justify-between bg-brand p-12 text-white lg:flex">
      <div class="flex items-center gap-3 text-lg font-semibold tracking-tight">
        <img src="/cthm_seal.svg" alt="" class="h-12 w-auto object-contain" />
        cthm-hotel
      </div>
      <div>
        <p class="max-w-md text-4xl font-semibold tracking-tight">
          Run every property from one calm, well-ordered desk.
        </p>
        <p class="mt-4 max-w-md text-white/80">
          Properties, staff access and the business date, with a full audit trail behind every change.
        </p>
      </div>
      <p class="text-sm text-white/70">Property management system</p>
    </div>

    <div class="flex items-center justify-center bg-canvas p-6">
      <div class="w-full max-w-md rounded-xl border border-brand-line bg-white p-6 sm:p-8">
        <div class="mb-6 flex items-center gap-3 lg:hidden">
          <img src="/cthm_seal.svg" alt="" class="h-12 w-auto object-contain" />
          <p class="text-lg font-semibold tracking-tight text-ink">cthm-hotel</p>
        </div>
        <h1 class="text-2xl font-semibold tracking-tight text-ink">Sign in</h1>
        <p class="mb-6 mt-1 text-sm text-muted">Use your staff account to continue.</p>

        <form data-tour="login.form" class="space-y-4" @submit.prevent="submit">
          <div>
            <label class="mb-1.5 block text-sm font-medium text-ink" for="email">Email</label>
            <input id="email" data-tour="login.email" v-model="email" type="email" autocomplete="username" required class="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-ink transition hover:border-gray-400 focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </div>
          <div>
            <label class="mb-1.5 block text-sm font-medium text-ink" for="password">Password</label>
            <input id="password" data-tour="login.password" v-model="password" type="password" autocomplete="current-password" required class="h-10 w-full rounded-lg border border-gray-300 bg-white px-3 text-base text-ink transition hover:border-gray-400 focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </div>
          <Alert data-tour="login.error" role="alert" class="rounded-lg!" :message="error" />
          <button type="submit" data-tour="login.submit" class="inline-flex h-10 w-full items-center justify-center gap-2 rounded-lg bg-brand px-4 text-base font-medium text-white transition hover:bg-brand-dark disabled:cursor-not-allowed disabled:opacity-50" :disabled="submitting">
            <Icon name="right-to-bracket" />
            {{ submitting ? 'Signing in…' : 'Sign in' }}
          </button>
        </form>

        <button
          type="button"
          class="mt-4 flex h-10 w-full items-center justify-center gap-2 rounded-lg px-3 text-sm font-medium text-brand hover:bg-brand-soft"
          @click="startLesson('login')"
        >
          <Icon name="graduation-cap" />
          {{ isCompleted('login') ? 'Take the sign-in tutorial again' : 'New here? Take the tutorial' }}
        </button>
      </div>
    </div>
  </div>
</template>
