<template>
  <div class="max-w-md mx-auto p-4 sm:p-6">
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 text-center space-y-5">
      <div class="flex items-center justify-between text-xs">
        <span class="font-semibold text-slate-500">
          {{ captureState.stationName }} &middot; {{ captureState.mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}
        </span>
        <span
          :class="remainingSeconds <= 15 ? 'bg-red-100 text-red-700' : 'bg-[#7e57a3]/10 text-[#6d4894]'"
          class="font-bold px-2.5 py-1 rounded-full"
        >
          {{ remainingSeconds }}s left
        </span>
      </div>

      <div v-if="!terminalMessage" class="py-4 space-y-4">
        <div class="mx-auto w-20 h-20 rounded-full bg-[#7e57a3]/10 text-[#7e57a3] flex items-center justify-center animate-pulse">
          <svg xmlns="http://www.w3.org/2000/svg" class="w-10 h-10" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.8">
            <path stroke-linecap="round" stroke-linejoin="round" d="M3 9a2 2 0 012-2h2l1.5-2h7L17 7h2a2 2 0 012 2v9a2 2 0 01-2 2H5a2 2 0 01-2-2V9z" />
            <circle cx="12" cy="13" r="3.5" />
          </svg>
        </div>

        <div class="space-y-1.5">
          <h1 class="text-xl font-bold text-slate-900">Look at the Station Camera</h1>
          <p class="text-sm text-slate-600">
            Your QR scan was accepted! Please stand in front of the <strong>{{ captureState.stationName }}</strong> screen so the station camera can take your photo automatically.
          </p>
        </div>

        <div class="rounded-xl bg-slate-50 border border-slate-200 px-4 py-3 text-xs text-slate-500">
          Waiting for station camera capture... Your receipt will appear here automatically.
        </div>

        <button
          type="button"
          @click="cancelCapture"
          class="w-full rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-600 font-medium py-2.5 text-sm cursor-pointer"
        >
          Cancel
        </button>
      </div>

      <div v-else class="py-4 space-y-4">
        <div class="rounded-xl bg-amber-50 border border-amber-200 text-amber-900 text-sm p-4">
          {{ terminalMessage }}
        </div>
        <div class="flex flex-col gap-2">
          <router-link
            to="/employee/scan"
            class="w-full rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white font-semibold py-2.5 text-sm"
          >
            Scan New QR Code
          </router-link>
          <router-link
            to="/employee"
            class="w-full rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-medium py-2.5 text-sm"
          >
            Back to Dashboard
          </router-link>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { apiRequest } from '../api/client';
import { loadProfile } from '../state/auth';
import { captureState, clearCaptureState, setCompletedReceipt } from '../state/capture';

const router = useRouter();
const remainingSeconds = ref(60);
const terminalMessage = ref('');

let countdownTimer = null;
let statusTimer = null;
let destroyed = false;

function stopTimers() {
  if (countdownTimer) {
    window.clearInterval(countdownTimer);
    countdownTimer = null;
  }
  if (statusTimer) {
    window.clearTimeout(statusTimer);
    statusTimer = null;
  }
}

function updateCountdown() {
  if (!captureState.expiresAt) {
    remainingSeconds.value = 0;
    return;
  }
  const serverNow = Date.now() + captureState.serverTimeOffsetMs;
  const diff = Math.max(0, Math.ceil((Date.parse(captureState.expiresAt) - serverNow) / 1000));
  remainingSeconds.value = diff;

  if (diff <= 0 && !terminalMessage.value) {
    terminalMessage.value = 'Your capture window expired before the station photo completed. Please scan the new QR code.';
    stopTimers();
  }
}

async function pollCaptureStatus() {
  if (destroyed || !captureState.scanId || terminalMessage.value) return;

  try {
    const res = await apiRequest(`/captures/${captureState.scanId}/status`);

    if (res.status === 'completed' && res.receipt) {
      stopTimers();
      setCompletedReceipt(res.receipt);
      await loadProfile({ force: true });
      router.replace('/employee/receipt');
      return;
    }

    if (res.status === 'cancelled') {
      stopTimers();
      terminalMessage.value = 'This capture was cancelled. Please scan the QR code again when ready.';
      return;
    }

    if (res.status === 'revoked') {
      stopTimers();
      terminalMessage.value = 'This station session was stopped/revoked. Please scan a new QR code.';
      return;
    }

    if (res.status === 'expired') {
      stopTimers();
      terminalMessage.value = 'Your capture window expired. Please scan a fresh QR code.';
      return;
    }
  } catch {
    // Keep polling on brief transient network glitches while grant is active
  }

  if (!destroyed && !terminalMessage.value) {
    statusTimer = window.setTimeout(pollCaptureStatus, 1000);
  }
}

async function cancelCapture() {
  stopTimers();
  const scanId = captureState.scanId;
  clearCaptureState();
  if (scanId) {
    apiRequest(`/captures/${scanId}/cancel`, { method: 'POST' }).catch(() => {});
  }
  router.replace('/employee');
}

onMounted(() => {
  if (!captureState.scanId) {
    router.replace('/employee');
    return;
  }

  updateCountdown();
  countdownTimer = window.setInterval(updateCountdown, 500);
  pollCaptureStatus();
});

onBeforeUnmount(() => {
  destroyed = true;
  stopTimers();
});
</script>
