<template>
  <div class="min-h-screen flex flex-col bg-slate-50 text-slate-900">
    <!-- Offline warning banner -->
    <div
      v-if="!authState.online"
      class="bg-amber-600 text-white text-center text-xs font-medium py-2 px-4"
    >
      You are offline. Attendance requires an active internet connection and cannot be saved offline.
    </div>

    <!-- Top bar (hidden in fullscreen kiosk mode) -->
    <header
      v-if="authState.profile && !$route.meta.fullscreen"
      class="bg-[#7e57a3] text-white shadow-sm sticky top-0 z-20"
    >
      <div class="max-w-3xl mx-auto px-4 h-14 flex items-center justify-between gap-2">
        <router-link :to="homeRoute" class="font-semibold tracking-tight text-base flex items-center gap-2">
          <span class="inline-flex items-center justify-center w-7 h-7 rounded-md bg-white/15 text-xs font-bold">QR</span>
          <span>HRMS Attendance</span>
        </router-link>

        <div class="flex items-center gap-2 text-xs sm:text-sm">
          <router-link
            v-if="authState.profile.capabilities?.can_scan"
            to="/employee"
            class="px-2.5 py-1.5 rounded-md hover:bg-white/15"
            active-class="bg-white/20 font-semibold"
          >
            Employee
          </router-link>
          <router-link
            v-if="authState.profile.capabilities?.can_operate_stations"
            to="/admin"
            class="px-2.5 py-1.5 rounded-md hover:bg-white/15"
            active-class="bg-white/20 font-semibold"
          >
            Stations
          </router-link>
          <router-link
            v-if="authState.profile.capabilities?.can_view_captures"
            to="/admin/attendance"
            class="px-2.5 py-1.5 rounded-md hover:bg-white/15"
            active-class="bg-white/20 font-semibold"
          >
            Records
          </router-link>
          <router-link
            to="/profile"
            class="px-2.5 py-1.5 rounded-md hover:bg-white/15"
            active-class="bg-white/20 font-semibold"
          >
            Profile
          </router-link>
          <button
            type="button"
            @click="handleLogout"
            class="px-2.5 py-1.5 rounded-md bg-white/15 hover:bg-white/25 cursor-pointer"
          >
            Logout
          </button>
        </div>
      </div>
    </header>

    <main class="flex-1">
      <router-view />
    </main>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { authState, defaultHomePath, logoutSession } from './state/auth';
import { captureState } from './state/capture';

const router = useRouter();
const homeRoute = computed(() => defaultHomePath(authState.profile));

async function handleLogout() {
  if (captureState.scanId && captureState.captureGrant) {
    const ok = window.confirm('You have a pending selfie capture. Logging out will cancel it. Continue?');
    if (!ok) return;
  }
  await logoutSession();
  router.replace('/login');
}
</script>
