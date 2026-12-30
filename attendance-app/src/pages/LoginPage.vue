<template>
  <div class="min-h-screen flex items-center justify-center p-4 bg-gradient-to-b from-[#7e57a3]/10 to-slate-50">
    <div class="w-full max-w-md bg-white rounded-2xl shadow-sm border border-slate-200 p-6 sm:p-8">
      <div class="text-center mb-6">
        <div class="inline-flex items-center justify-center w-12 h-12 rounded-xl bg-[#7e57a3] text-white font-bold text-lg mb-3">
          QR
        </div>
        <h1 class="text-xl font-bold text-slate-900">HRMS QR Attendance</h1>
        <p class="text-sm text-slate-500 mt-1">Sign in with your existing HRMS email and password</p>
      </div>

      <div v-if="errorMessage" class="mb-4 rounded-lg bg-red-50 border border-red-200 text-red-700 text-sm px-3.5 py-2.5">
        {{ errorMessage }}
      </div>

      <form @submit.prevent="submit" class="space-y-4">
        <div>
          <label for="email" class="block text-sm font-medium text-slate-700 mb-1">Work Email</label>
          <input
            id="email"
            v-model.trim="email"
            type="email"
            required
            autocomplete="username"
            placeholder="name@company.com"
            class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-[#7e57a3] focus:outline-none focus:ring-2 focus:ring-[#7e57a3]/20"
          />
        </div>

        <div>
          <label for="password" class="block text-sm font-medium text-slate-700 mb-1">Password</label>
          <input
            id="password"
            v-model="password"
            type="password"
            required
            autocomplete="current-password"
            class="w-full rounded-lg border border-slate-300 px-3.5 py-2.5 text-sm focus:border-[#7e57a3] focus:outline-none focus:ring-2 focus:ring-[#7e57a3]/20"
          />
        </div>

        <label class="flex items-center gap-2.5 text-xs text-slate-600 select-none cursor-pointer">
          <input
            v-model="remember"
            type="checkbox"
            class="rounded border-slate-300 text-[#7e57a3] focus:ring-[#7e57a3]"
          />
          <span>Keep this device signed in (recommended for office kiosk)</span>
        </label>

        <button
          type="submit"
          :disabled="submitting || !authState.online"
          class="w-full rounded-lg bg-[#7e57a3] hover:bg-[#6d4894] disabled:opacity-50 text-white font-semibold py-2.5 px-4 text-sm transition cursor-pointer"
        >
          {{ submitting ? 'Signing in...' : 'Sign In' }}
        </button>
      </form>

      <div class="mt-6 pt-4 border-t border-slate-100 text-xs text-slate-500 space-y-1.5">
        <p><strong>Camera &amp; Privacy Notice:</strong> Your device camera is used only when you actively scan an office QR code and take a live attendance photo. Photos are stored privately in HRMS and automatically purged after the retention period.</p>
        <p>Need a password change? Update it in the main HRMS portal.</p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref } from 'vue';
import { useRouter } from 'vue-router';
import { authState, defaultHomePath, loginWithCredentials } from '../state/auth';

const router = useRouter();
const email = ref('');
const password = ref('');
const remember = ref(true);
const submitting = ref(false);
const errorMessage = ref('');

async function submit() {
  errorMessage.value = '';
  submitting.value = true;
  try {
    const profile = await loginWithCredentials(email.value, password.value, remember.value);
    router.replace(defaultHomePath(profile));
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to sign in.';
  } finally {
    submitting.value = false;
  }
}
</script>
