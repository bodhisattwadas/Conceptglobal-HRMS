<template>
  <div class="min-h-screen bg-slate-950 text-white flex flex-col justify-between p-4 sm:p-8 select-none">
    <!-- Top Kiosk Header -->
    <div class="max-w-4xl w-full mx-auto flex flex-wrap items-center justify-between gap-3">
      <div>
        <div class="flex items-center gap-2.5">
          <span
            :class="mode === 'CHECK_OUT' ? 'bg-sky-500' : 'bg-emerald-500'"
            class="text-xs font-bold uppercase tracking-wider px-3 py-1 rounded-full text-slate-950"
          >
            {{ mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}
          </span>
          <span
            :class="connected ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300'"
            class="text-xs font-medium px-2.5 py-1 rounded-full"
          >
            {{ connected ? 'Live' : 'Reconnecting...' }}
          </span>
          <span v-if="sequence > 0" class="text-xs text-slate-400">Seq #{{ sequence }}</span>
        </div>
        <h1 class="text-2xl sm:text-3xl font-bold mt-2">{{ stationName || 'Attendance Station' }}</h1>
        <p v-if="locationLabel" class="text-sm text-slate-400">{{ locationLabel }}</p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          @click="handleStop(false)"
          :disabled="stopping"
          class="rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs font-semibold px-4 py-2.5 cursor-pointer"
        >
          Stop Session
        </button>
        <button
          v-if="canRevoke"
          type="button"
          @click="handleStop(true)"
          :disabled="stopping"
          class="rounded-xl bg-red-600 hover:bg-red-700 text-white text-xs font-semibold px-4 py-2.5 cursor-pointer"
        >
          Security Revoke
        </button>
      </div>
    </div>

    <!-- Center QR Display (No employee PII ever displayed here) -->
    <div class="my-6 flex flex-col items-center justify-center">
      <div
        v-if="qrDataUrl && connected && !sessionEnded"
        class="bg-white p-6 sm:p-8 rounded-3xl shadow-2xl"
      >
        <img
          :src="qrDataUrl"
          alt="Dynamic attendance QR code"
          class="w-64 h-64 sm:w-80 sm:h-80 block"
        />
      </div>

      <div
        v-else
        class="w-72 h-72 sm:w-80 sm:h-80 rounded-3xl border border-slate-800 bg-slate-900 flex flex-col items-center justify-center p-6 text-center space-y-3"
      >
        <p class="text-sm font-medium text-slate-200">{{ statusMessage }}</p>
        <router-link
          v-if="sessionEnded"
          to="/admin"
          class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white text-xs font-semibold px-4 py-2"
        >
          Back to Stations
        </router-link>
      </div>

      <!-- Server-synced countdown -->
      <div v-if="qrDataUrl && connected && !sessionEnded" class="mt-5 w-64 sm:w-80 space-y-1.5 text-center">
        <div class="h-2 w-full bg-slate-800 rounded-full overflow-hidden">
          <div
            class="h-full bg-[#9e74c7] transition-all duration-300"
            :style="{ width: `${progressPercent}%` }"
          ></div>
        </div>
        <p class="text-xs text-slate-400">
          Rotates automatically after every scan or in <strong>{{ secondsRemaining }}s</strong>
        </p>
      </div>
    </div>

    <!-- Separated Live Counts -->
    <div class="max-w-3xl w-full mx-auto">
      <div class="grid grid-cols-4 gap-2 sm:gap-3 text-center">
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-white">{{ counts.accepted_scans }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Accepted Scans</div>
        </div>
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-amber-400">{{ counts.awaiting_capture }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Awaiting Selfie</div>
        </div>
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-emerald-400">{{ counts.completed }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Recorded</div>
        </div>
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-slate-400">{{ counts.expired }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Expired</div>
        </div>
      </div>
      <p class="text-[11px] text-slate-500 text-center mt-2">
        Normal Stop lets already-scanned employees finish their selfie within their 60s window. Security Revoke cancels all pending selfies immediately.
      </p>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import QRCode from 'qrcode';
import { apiRequest } from '../api/client';
import { authState } from '../state/auth';

const route = useRoute();
const router = useRouter();
const sessionId = computed(() => route.params.sessionId);
const canRevoke = computed(() => Boolean(authState.profile?.capabilities?.can_revoke_sessions));

const stationName = ref('');
const locationLabel = ref('');
const mode = ref('CHECK_IN');
const sequence = ref(0);
const qrDataUrl = ref('');
const connected = ref(false);
const sessionEnded = ref(false);
const stopping = ref(false);
const statusMessage = ref('Loading active QR code...');
const secondsRemaining = ref(0);
const ttlSeconds = ref(20);
const counts = reactive({
  accepted_scans: 0,
  awaiting_capture: 0,
  completed: 0,
  expired: 0,
});

let expiresAtMs = 0;
let serverOffsetMs = 0;
let pollIntervalMs = 1000;
let pollTimeout = null;
let summaryTimeout = null;
let countdownTimer = null;
let activeController = null;
let activePollGeneration = 0;
let lastRenderedPayload = '';
let failureStreak = 0;
let destroyed = false;

const progressPercent = computed(() => {
  if (ttlSeconds.value <= 0) return 0;
  return Math.max(0, Math.min(100, Math.round((secondsRemaining.value / ttlSeconds.value) * 100)));
});

function clearDisplayedQr(message) {
  qrDataUrl.value = '';
  lastRenderedPayload = '';
  statusMessage.value = message;
}

function stopTimers() {
  if (pollTimeout) {
    window.clearTimeout(pollTimeout);
    pollTimeout = null;
  }
  if (summaryTimeout) {
    window.clearTimeout(summaryTimeout);
    summaryTimeout = null;
  }
  if (countdownTimer) {
    window.clearInterval(countdownTimer);
    countdownTimer = null;
  }
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
}

function updateCountdown() {
  if (!expiresAtMs || sessionEnded.value) {
    secondsRemaining.value = 0;
    return;
  }
  const serverNow = Date.now() + serverOffsetMs;
  secondsRemaining.value = Math.max(0, Math.ceil((expiresAtMs - serverNow) / 1000));
}

async function renderQrPayload(payload) {
  if (!payload) {
    qrDataUrl.value = '';
    lastRenderedPayload = '';
    return;
  }
  if (payload === lastRenderedPayload && qrDataUrl.value) return;

  lastRenderedPayload = payload;
  qrDataUrl.value = await QRCode.toDataURL(payload, {
    width: 360,
    margin: 4, // Quiet zone
    errorCorrectionLevel: 'M',
    color: { dark: '#000000', light: '#ffffff' },
  });
}

async function applyQrResponse(res, generation) {
  // Ignore stale/out-of-order responses
  if (destroyed || generation !== activePollGeneration) return;
  if (res.sequence && res.sequence < sequence.value) return;

  stationName.value = res.station_name || stationName.value;
  locationLabel.value = res.location_label || '';
  mode.value = res.mode || mode.value;
  sequence.value = Number(res.sequence || 0);
  pollIntervalMs = Math.max(1000, Number(res.poll_interval_ms || 1000));

  if (res.server_time) {
    const srv = Date.parse(res.server_time);
    if (!Number.isNaN(srv)) {
      serverOffsetMs = srv - Date.now();
    }
  }
  if (res.expires_at) {
    const exp = Date.parse(res.expires_at);
    if (!Number.isNaN(exp)) {
      expiresAtMs = exp;
    }
  }

  connected.value = true;
  failureStreak = 0;
  updateCountdown();
  await renderQrPayload(res.qr_payload);
}

async function pollOnce() {
  if (destroyed || document.hidden || sessionEnded.value) return;

  if (activeController) {
    activeController.abort();
  }
  activeController = new AbortController();
  const generation = ++activePollGeneration;

  try {
    let res = await apiRequest(`/sessions/${sessionId.value}/current-qr`, {
      signal: activeController.signal,
    });

    if (res.needs_refresh) {
      res = await apiRequest(`/sessions/${sessionId.value}/refresh`, {
        method: 'POST',
        signal: activeController.signal,
      });
    }

    await applyQrResponse(res, generation);
    scheduleNextPoll(pollIntervalMs);
  } catch (err) {
    if (err?.name === 'AbortError' || destroyed) return;

    if (err?.status === 401 || err?.status === 403) {
      connected.value = false;
      sessionEnded.value = true;
      clearDisplayedQr('Session authorization expired. Please sign in again.');
      stopTimers();
      if (err.status === 401) {
        router.replace('/login');
      }
      return;
    }

    if (err?.status === 410 || err?.status === 404) {
      connected.value = false;
      sessionEnded.value = true;
      clearDisplayedQr(err?.message || 'This attendance session has ended.');
      stopTimers();
      return;
    }

    connected.value = false;
    clearDisplayedQr('Connection lost — QR hidden until server reconnects.');
    failureStreak = Math.min(failureStreak + 1, 5);
    const backoff = err?.status === 429 && err?.retryAfter
      ? err.retryAfter * 1000
      : Math.min(15000, 1500 * Math.pow(2, failureStreak - 1));
    scheduleNextPoll(backoff);
  }
}

function scheduleNextPoll(delayMs) {
  if (destroyed || document.hidden || sessionEnded.value) return;
  pollTimeout = window.setTimeout(pollOnce, delayMs);
}

async function pollSummary() {
  if (destroyed || document.hidden || sessionEnded.value) return;
  try {
    const res = await apiRequest(`/sessions/${sessionId.value}/summary`);
    Object.assign(counts, res.counts || {});
  } catch {
    // Non-fatal
  } finally {
    if (!destroyed && !document.hidden && !sessionEnded.value) {
      summaryTimeout = window.setTimeout(pollSummary, 4000);
    }
  }
}

async function handleStop(securityRevoke) {
  const promptText = securityRevoke
    ? 'SECURITY REVOKE: Stop this station AND cancel all pending employee selfies immediately?'
    : 'Stop this station session? (Employees who already scanned can still finish their selfie within 60s.)';

  if (!window.confirm(promptText)) return;

  stopping.value = true;
  try {
    const endpoint = securityRevoke
      ? `/sessions/${sessionId.value}/revoke`
      : `/sessions/${sessionId.value}/stop`;
    await apiRequest(endpoint, { method: 'POST' });
    sessionEnded.value = true;
    clearDisplayedQr(securityRevoke ? 'Session security-revoked.' : 'Session stopped.');
    stopTimers();
    router.replace('/admin');
  } catch (err) {
    window.alert(err?.message || 'Failed to stop session.');
  } finally {
    stopping.value = false;
  }
}

function handleVisibilityChange() {
  if (document.hidden) {
    connected.value = false;
    clearDisplayedQr('Display paused while screen is hidden.');
    stopTimers();
  } else if (!sessionEnded.value) {
    statusMessage.value = 'Revalidating station session...';
    countdownTimer = window.setInterval(updateCountdown, 500);
    pollOnce();
    pollSummary();
  }
}

onMounted(() => {
  ttlSeconds.value = Number(authState.profile?.config?.qr_ttl_seconds || 20);
  document.addEventListener('visibilitychange', handleVisibilityChange);
  countdownTimer = window.setInterval(updateCountdown, 500);
  pollOnce();
  pollSummary();
});

onBeforeUnmount(() => {
  destroyed = true;
  document.removeEventListener('visibilitychange', handleVisibilityChange);
  stopTimers();
  clearDisplayedQr('');
});
</script>
