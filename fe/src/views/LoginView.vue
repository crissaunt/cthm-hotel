<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { login } from '@/lib/session'
import { errorMessage } from '@/lib/api'
import Icon from '@/components/Icon.vue'
import Alert from '@/components/Alert.vue'

const router = useRouter()
const route = useRoute()
const email = ref('')
const password = ref('')
const error = ref('')
const submitting = ref(false)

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
    <div class="hidden flex-col justify-between bg-brand p-12 text-white lg:flex">
      <div class="flex items-center gap-3 text-lg font-semibold tracking-tight">
        <span class="flex h-10 w-10 items-center justify-center rounded-xs bg-white text-brand">
          <Icon name="house" />
        </span>
        cthm-hotel
      </div>
      <div>
        <p class="max-w-md text-4xl font-semibold leading-tight tracking-tight">
          Run every property from one calm, well-ordered desk.
        </p>
        <p class="mt-4 max-w-md text-white/70">
          Properties, staff access and the business date, with a full audit trail behind every change.
        </p>
      </div>
      <p class="text-sm text-white/40">Property management system</p>
    </div>

    <div class="flex items-center justify-center bg-white p-6">
      <div class="w-full max-w-sm">
        <div class="mb-8 lg:hidden">
          <span class="flex h-10 w-10 items-center justify-center rounded-xs bg-brand text-white">
            <Icon name="house" />
          </span>
          <p class="mt-3 text-lg font-semibold tracking-tight text-ink">cthm-hotel</p>
        </div>
        <h1 class="text-2xl font-semibold tracking-tight text-ink">Sign in</h1>
        <p class="mb-8 mt-1 text-sm text-muted">Use your staff account to continue.</p>

        <form class="space-y-6" @submit.prevent="submit">
          <div>
            <label class="mb-1 block text-sm font-medium text-gray-700" for="email">Email</label>
            <input id="email" v-model="email" type="email" autocomplete="username" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </div>
          <div>
            <label class="mb-1 block text-sm font-medium text-gray-700" for="password">Password</label>
            <input id="password" v-model="password" type="password" autocomplete="current-password" required class="w-full rounded-xs border border-gray-300 bg-white px-3 py-2 text-sm focus:border-brand focus:outline-none focus:ring-2 focus:ring-brand/30" />
          </div>
          <Alert :message="error" />
          <button type="submit" class="inline-flex items-center gap-2 rounded-xs px-4 py-2 text-sm font-medium transition disabled:cursor-not-allowed disabled:opacity-50 bg-brand text-white hover:bg-brand-dark w-full justify-center py-2" :disabled="submitting">
            <Icon name="right-to-bracket" />
            {{ submitting ? 'Signing in…' : 'Sign in' }}
          </button>
        </form>
      </div>
    </div>
  </div>
</template>
