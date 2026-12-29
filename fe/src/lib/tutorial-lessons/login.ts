import type { TutorialLesson } from '@/lib/tutorial'
import { tourElement } from '@/lib/tutorial'
import { can, session } from '@/lib/session'

const looksLikeEmail = (el: HTMLInputElement) => /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(el.value.trim())

export const loginLesson: TutorialLesson = {
  id: 'login',
  title: 'Signing in',
  summary: 'Open the system with your own staff account.',
  startRoute: '/login',
  available: () => !session.user,
  exampleData: false,
  next: () => (can('front_desk.view') ? 'front-desk-shell' : null),
  steps: [
    {
      id: 'welcome',
      title: 'Welcome to the hotel system',
      body: 'This tutorial walks you through the real screens, one part at a time. Read each card, then press Next, or do what the card asks and it moves on by itself. Press Back to go over a step again, and Exit or Escape to stop at any time.',
      advance: 'next',
    },
    {
      id: 'brand',
      target: 'login.brand',
      title: 'About this system',
      body: 'This side shows the name and seal of the hotel system. It is for information only, so there is nothing to press here.',
      advance: 'next',
      optional: true,
    },
    {
      id: 'form',
      target: 'login.form',
      title: 'The sign-in form',
      body: 'Every staff member has their own account, given by your instructor or the system administrator. The system records who did what under this account, so always sign in as yourself and never with someone else’s details.',
      advance: 'next',
    },
    {
      id: 'email',
      target: 'login.email',
      title: 'Email',
      body: 'Type the email address of your staff account, for example name@hotel.com. The card moves on once it looks like a full email address.',
      advance: 'input',
      valid: looksLikeEmail,
    },
    {
      id: 'password',
      target: 'login.password',
      title: 'Password',
      body: 'Type your password. It shows as dots so people near you cannot read it. Capital and small letters must match exactly. Never write your password down at the desk or tell it to anyone, including other staff.',
      advance: 'input',
      valid: (el) => el.value.length > 0,
    },
    {
      id: 'submit',
      target: 'login.submit',
      title: 'Sign in',
      body: 'Press Sign in. The button shows “Signing in…” while the system checks your details. When they are right, the system opens the portal for your role.',
      advance: 'check',
      check: () => (session.user ? 'done' : tourElement('login.error') ? 'error' : false),
    },
    {
      id: 'error',
      target: 'login.error',
      also: ['login.form'],
      title: 'Sign-in did not work',
      body: 'The red message says what went wrong. Usually the email or password has a typing mistake, or Caps Lock is on. Correct it and press Sign in again. If it still fails, ask your instructor to check your account.',
      advance: 'check',
      check: () => (session.user ? 'done' : false),
    },
  ],
}
