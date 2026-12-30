<template>
  <div class="min-h-screen bg-slate-950 text-white flex flex-col justify-between p-4 sm:p-6 select-none relative">
    <!-- Subtle Exit Full Screen button shown only while in fullscreen -->
    <button
      v-if="isFullScreen"
      type="button"
      @click="toggleFullScreen"
      class="fixed top-4 right-4 z-30 rounded-xl bg-white/10 hover:bg-white/25 text-white/80 hover:text-white text-xs font-semibold px-3.5 py-2 backdrop-blur transition cursor-pointer"
    >
      Exit Full Screen
    </button>

    <!-- Top Kiosk Header (hidden in Full Screen mode) -->
    <div v-if="!isFullScreen" class="max-w-5xl w-full mx-auto flex flex-wrap items-center justify-between gap-3">
      <div>
        <div class="flex flex-wrap items-center gap-2">
          <span
            :class="mode === 'AUTO' ? 'bg-[#9e74c7] text-white' : mode === 'CHECK_OUT' ? 'bg-sky-500 text-slate-950' : 'bg-emerald-500 text-slate-950'"
            class="text-xs font-bold uppercase tracking-wider px-3 py-1 rounded-full"
          >
            {{ mode === 'AUTO' ? 'Entry & Exit' : mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}
          </span>
          <span
            :class="connected ? 'bg-emerald-500/20 text-emerald-300' : 'bg-amber-500/20 text-amber-300'"
            class="text-xs font-medium px-2.5 py-1 rounded-full"
          >
            {{ connected ? 'Live' : 'Reconnecting...' }}
          </span>
          <span
            :class="cameraReady ? 'bg-emerald-500/20 text-emerald-300' : 'bg-red-500/20 text-red-300'"
            class="text-xs font-medium px-2.5 py-1 rounded-full"
          >
            {{ cameraReady ? 'Station Camera Ready' : 'Station Camera Off' }}
          </span>
          <span v-if="sequence > 0" class="text-xs text-slate-400">Seq #{{ sequence }}</span>
        </div>
        <h1 class="text-2xl sm:text-3xl font-bold mt-2">{{ stationName || 'Attendance Station' }}</h1>
        <p v-if="locationLabel" class="text-sm text-slate-400">{{ locationLabel }}</p>
      </div>

      <div class="flex flex-wrap items-center gap-2">
        <button
          type="button"
          @click="toggleFullScreen"
          class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white text-xs font-semibold px-3.5 py-2.5 cursor-pointer"
        >
          Full Screen
        </button>
        <button
          v-if="cameras.length > 1"
          type="button"
          @click="switchStationCamera"
          class="rounded-xl bg-white/10 hover:bg-white/20 text-white text-xs font-semibold px-3.5 py-2.5 cursor-pointer"
        >
          Switch Camera
        </button>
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

    <!-- Main Center Stage: QR Mode OR Active Hands-Free Capture Mode OR Recorded Flash -->
    <div class="max-w-5xl w-full mx-auto my-5 flex-1 flex flex-col items-center justify-center">
      <!-- Recorded Success Flash -->
      <div
        v-if="recordedFlash"
        class="w-full max-w-lg rounded-3xl bg-emerald-950/90 border-2 border-emerald-400 p-8 text-center space-y-3 shadow-2xl"
      >
        <div class="inline-flex items-center justify-center w-16 h-16 rounded-full bg-emerald-500 text-slate-950 text-3xl font-bold">
          &#10003;
        </div>
        <h2 class="text-2xl sm:text-3xl font-bold text-white">
          {{ recordedFlash.mode === 'CHECK_OUT' ? 'Checked Out' : 'Checked In' }}, {{ recordedFlash.employee_first_name }}!
        </h2>
        <p class="text-sm text-emerald-200">
          {{ recordedFlash.effective_local }} &middot;
          <strong>{{ recordedFlash.is_late ? `Late (+${recordedFlash.late_minutes} min)` : recordedFlash.arrival_status === 'wfh' ? 'WFH' : 'On Time' }}</strong>
        </p>
        <p class="text-xs text-emerald-300/80">Ready for next employee...</p>
      </div>

      <!-- Active Capture Banner (when an employee scanned the QR) -->
      <div v-else-if="activeCapture" class="w-full max-w-2xl text-center space-y-4">
        <div class="space-y-1.5">
          <div class="flex items-center justify-center gap-2">
            <span
              :class="activeCapture.mode === 'CHECK_OUT' ? 'bg-sky-500 text-slate-950' : 'bg-emerald-500 text-slate-950'"
              class="text-xs font-extrabold uppercase tracking-wider px-3 py-0.5 rounded-full"
            >
              {{ activeCapture.mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}
            </span>
            <span class="text-xs uppercase tracking-widest text-amber-400 font-bold">Look at Station Camera</span>
          </div>
          <h2 class="text-2xl sm:text-4xl font-extrabold text-white">
            Look at the camera, {{ activeCapture.employee_first_name }}!
          </h2>
        </div>

        <div v-if="captureError" class="rounded-xl bg-red-950/80 border border-red-400 text-red-200 text-sm px-4 py-3">
          {{ captureError }}
        </div>
      </div>

      <!-- Split Stage: QR Card (hidden during active capture / success flash) + Always-Mounted Station Front Camera -->
      <div
        v-show="!recordedFlash"
        :class="activeCapture ? 'flex flex-col items-center w-full max-w-lg mt-3' : 'grid grid-cols-1 md:grid-cols-2 gap-6 items-center w-full max-w-4xl'"
      >
        <!-- Dynamic QR Panel (hidden while snapping photo) -->
        <div v-show="!activeCapture" class="flex flex-col items-center justify-center">
          <div
            v-if="qrDataUrl && connected && !sessionEnded"
            class="bg-white p-5 sm:p-7 rounded-3xl shadow-2xl"
          >
            <img
              :src="qrDataUrl"
              alt="Dynamic attendance QR code"
              class="w-60 h-60 sm:w-72 sm:h-72 block"
            />
          </div>

          <div
            v-else
            class="w-64 h-64 sm:w-72 sm:h-72 rounded-3xl border border-slate-800 bg-slate-900 flex flex-col items-center justify-center p-6 text-center space-y-3"
          >
            <p class="text-sm font-medium text-slate-200">{{ statusMessage }}</p>
            <div v-if="sessionEnded" class="flex flex-wrap items-center justify-center gap-2">
              <button
                v-if="stationId"
                type="button"
                :disabled="resumingSession"
                @click="resumeNewSession(stationId)"
                class="rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white text-xs font-semibold px-4 py-2 cursor-pointer"
              >
                {{ resumingSession ? 'Starting...' : 'Start New Session' }}
              </button>
              <router-link
                to="/admin"
                class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white text-xs font-semibold px-4 py-2"
              >
                Back to Stations
              </router-link>
            </div>
          </div>

          <p v-if="qrDataUrl && connected && !sessionEnded" class="mt-4 text-xs text-slate-400 text-center">
            Scan with your phone to mark attendance
          </p>
        </div>

        <!-- Always-Mounted Station Front Camera Preview (expands automatically on scan) -->
        <div class="flex flex-col items-center w-full">
          <div
            :class="activeCapture ? 'w-full max-w-md aspect-[4/3] ring-4 ring-amber-400' : 'w-full max-w-xs aspect-[4/3] border border-slate-800'"
            class="relative rounded-3xl overflow-hidden bg-slate-900 shadow-2xl flex items-center justify-center transition-all"
          >
            <video
              ref="stationVideoRef"
              playsinline
              muted
              autoplay
              class="w-full h-full object-cover scale-x-[-1]"
            ></video>

            <!-- Face guide + big 3-2-1 countdown during active capture -->
            <div
              v-if="activeCapture && cameraReady"
              class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center"
            >
              <div class="w-40 h-52 sm:w-48 sm:h-60 rounded-[50%] border-2 border-dashed border-white/85"></div>
              <div
                v-if="uploadingPhoto"
                class="mt-3 rounded-full bg-black/75 px-4 py-1.5 text-sm font-bold text-emerald-300"
              >
                Saving attendance...
              </div>
              <div
                v-else-if="autoCountdown > 0"
                class="absolute top-4 right-4 w-16 h-16 rounded-full bg-amber-400 text-slate-950 flex items-center justify-center text-4xl font-black shadow-lg"
              >
                {{ autoCountdown }}
              </div>
            </div>

            <!-- Prompt if station camera is not yet enabled -->
            <div
              v-if="!cameraReady"
              class="absolute inset-0 bg-slate-900/95 flex flex-col items-center justify-center p-5 text-center space-y-3"
            >
              <p class="text-xs text-slate-300">{{ cameraError || 'Enable this station\'s front camera to automatically capture employee photos after they scan.' }}</p>
              <button
                type="button"
                @click="startStationCamera()"
                class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white text-xs font-semibold px-4 py-2.5 cursor-pointer"
              >
                Enable Station Front Camera
              </button>
            </div>
          </div>

          <!-- Active Capture Controls (manual Capture Now / Retry / Cancel) -->
          <div v-if="activeCapture" class="mt-4 flex flex-wrap items-center justify-center gap-2.5">
            <button
              type="button"
              :disabled="!cameraReady || uploadingPhoto"
              @click="snapAndSubmitStationPhoto"
              class="rounded-xl bg-emerald-500 hover:bg-emerald-600 disabled:opacity-50 text-slate-950 font-bold text-sm px-5 py-2.5 cursor-pointer"
            >
              {{ uploadingPhoto ? 'Uploading...' : 'Capture Now' }}
            </button>
            <button
              type="button"
              :disabled="uploadingPhoto"
              @click="cancelPendingCapture"
              class="rounded-xl bg-white/10 hover:bg-white/20 disabled:opacity-50 text-white font-semibold text-sm px-4 py-2.5 cursor-pointer"
            >
              Cancel
            </button>
          </div>

          <p v-else class="mt-2.5 text-xs text-slate-400 text-center">
            Station Front Camera &middot; Auto-captures 3s after employee scans QR
          </p>
        </div>
      </div>
    </div>

    <!-- Separated Live Counts (hidden in Full Screen mode) -->
    <div v-if="!isFullScreen" class="max-w-3xl w-full mx-auto">
      <div class="grid grid-cols-4 gap-2 sm:gap-3 text-center">
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-white">{{ counts.accepted_scans }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Accepted Scans</div>
        </div>
        <div class="rounded-xl bg-slate-900 border border-slate-800 p-3">
          <div class="text-xl font-bold text-amber-400">{{ counts.awaiting_capture }}</div>
          <div class="text-[11px] text-slate-400 mt-0.5">Awaiting Photo</div>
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
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import QRCode from 'qrcode';
import { apiRequest, createRequestId } from '../api/client';
import {
  captureCompressedJpeg,
  humanizeCameraError,
  listVideoCameras,
  openCameraStream,
  stopCameraStream,
} from '../camera/cameraAdapter';
import { authState, loadProfile } from '../state/auth';

const route = useRoute();
const router = useRouter();
const sessionId = computed(() => route.params.sessionId);
const canRevoke = computed(() => Boolean(authState.profile?.capabilities?.can_revoke_sessions));

const stationVideoRef = ref(null);
const isFullScreen = ref(false);
const cameraReady = ref(false);
const cameraError = ref('');
const cameras = ref([]);
const selectedCameraIdx = ref(0);

const stationId = ref(null);
const stationName = ref('');
const locationLabel = ref('');
const mode = ref('AUTO');
const sequence = ref(0);
const qrDataUrl = ref('');
const connected = ref(false);
const sessionEnded = ref(false);
const resumingSession = ref(false);
const stopping = ref(false);
const statusMessage = ref('Loading active QR code...');
const counts = reactive({
  accepted_scans: 0,
  awaiting_capture: 0,
  completed: 0,
  expired: 0,
});

// Station front-camera capture state
const activeCapture = ref(null);
const autoCountdown = ref(0);
const uploadingPhoto = ref(false);
const captureError = ref('');
const recordedFlash = ref(null);

let stationStream = null;
let pollIntervalMs = 1000;
let pollTimeout = null;
let summaryTimeout = null;
let autoCaptureTimer = null;
let flashTimeout = null;
let activeController = null;
let activePollGeneration = 0;
let lastRenderedPayload = '';
let failureStreak = 0;
let destroyed = false;
let activeCaptureRequestId = '';
const handledScanIds = new Set();

function clearDisplayedQr(message) {
  qrDataUrl.value = '';
  lastRenderedPayload = '';
  statusMessage.value = message;
}

function stopAutoCaptureTimer() {
  if (autoCaptureTimer) {
    window.clearInterval(autoCaptureTimer);
    autoCaptureTimer = null;
  }
}

function stopStationCamera() {
  if (stationStream) {
    stopCameraStream(stationStream);
    stationStream = null;
  }
  if (stationVideoRef.value) {
    stationVideoRef.value.srcObject = null;
  }
  cameraReady.value = false;
}

async function startStationCamera(deviceId = null) {
  stopStationCamera();
  cameraError.value = '';
  try {
    stationStream = await openCameraStream({ facingMode: 'user', deviceId });
    if (stationVideoRef.value) {
      stationVideoRef.value.srcObject = stationStream;
      await stationVideoRef.value.play().catch(() => {});
    }
    cameraReady.value = true;
    cameras.value = await listVideoCameras();

    // If a capture was already waiting for the camera to turn on, start its 3-second countdown now
    if (activeCapture.value && !uploadingPhoto.value && !autoCaptureTimer) {
      beginAutoCountdown();
    }
  } catch (err) {
    stopStationCamera();
    cameraError.value = humanizeCameraError(err);
  }
}

function switchStationCamera() {
  if (cameras.value.length < 2) return;
  selectedCameraIdx.value = (selectedCameraIdx.value + 1) % cameras.value.length;
  startStationCamera(cameras.value[selectedCameraIdx.value].deviceId);
}

function beginAutoCountdown() {
  stopAutoCaptureTimer();
  autoCountdown.value = 3;
  autoCaptureTimer = window.setInterval(() => {
    if (destroyed || !activeCapture.value || uploadingPhoto.value) {
      stopAutoCaptureTimer();
      return;
    }
    if (autoCountdown.value <= 1) {
      autoCountdown.value = 0;
      stopAutoCaptureTimer();
      snapAndSubmitStationPhoto();
      return;
    }
    autoCountdown.value -= 1;
  }, 1000);
}

function engagePendingCapture(pending) {
  if (!pending || !pending.scan_id) return;
  if (handledScanIds.has(pending.scan_id)) return;
  if (activeCapture.value?.scan_id === pending.scan_id) return;

  activeCapture.value = pending;
  captureError.value = '';
  activeCaptureRequestId = createRequestId();

  if (cameraReady.value) {
    beginAutoCountdown();
  }
}

async function snapAndSubmitStationPhoto() {
  if (!activeCapture.value || uploadingPhoto.value) return;
  if (!cameraReady.value || !stationVideoRef.value) {
    captureError.value = 'Please enable the station front camera first.';
    return;
  }

  stopAutoCaptureTimer();
  autoCountdown.value = 0;
  uploadingPhoto.value = true;
  captureError.value = '';

  const targetScanId = activeCapture.value.scan_id;
  const targetFirstName = activeCapture.value.employee_first_name;

  try {
    const { blob } = await captureCompressedJpeg(stationVideoRef.value, { maxEdge: 720, quality: 0.82 });
    const formData = new FormData();
    formData.append('request_id', activeCaptureRequestId);
    formData.append('photo', blob, 'station-capture.jpg');

    const res = await apiRequest(`/sessions/${sessionId.value}/captures/${targetScanId}/submit`, {
      method: 'POST',
      body: formData,
      isFormData: true,
      requestId: activeCaptureRequestId,
    });

    handledScanIds.add(targetScanId);
    activeCapture.value = null;
    autoCountdown.value = 0;
    recordedFlash.value = {
      ...(res.receipt || {}),
      employee_first_name: res.receipt?.employee_first_name || targetFirstName,
    };

    refreshSummaryOnce();

    if (flashTimeout) window.clearTimeout(flashTimeout);
    flashTimeout = window.setTimeout(() => {
      recordedFlash.value = null;
    }, 2500);
  } catch (err) {
    // Only release automatically if truly expired/revoked on server; mark handled so it never loops
    if (err?.status === 410) {
      handledScanIds.add(targetScanId);
      activeCapture.value = null;
      autoCountdown.value = 0;
      captureError.value = '';
      return;
    }

    // Pause in manual mode (never auto-loop!) and display exact status/message for troubleshooting
    const statusLabel = err?.status ? ` (${err.status})` : '';
    captureError.value = `Capture upload failed${statusLabel}: ${err?.message || 'Unknown error'}. Tap Capture Now to retry or Cancel.`;
  } finally {
    uploadingPhoto.value = false;
  }
}

async function cancelPendingCapture() {
  stopAutoCaptureTimer();
  const scanId = activeCapture.value?.scan_id;
  if (scanId) {
    handledScanIds.add(scanId);
  }
  activeCapture.value = null;
  autoCountdown.value = 0;
  captureError.value = '';

  if (scanId) {
    apiRequest(`/sessions/${sessionId.value}/captures/${scanId}/cancel`, { method: 'POST' }).catch(() => {});
  }
}

function stopTimers() {
  stopAutoCaptureTimer();
  if (pollTimeout) {
    window.clearTimeout(pollTimeout);
    pollTimeout = null;
  }
  if (summaryTimeout) {
    window.clearTimeout(summaryTimeout);
    summaryTimeout = null;
  }
  if (flashTimeout) {
    window.clearTimeout(flashTimeout);
    flashTimeout = null;
  }
  if (activeController) {
    activeController.abort();
    activeController = null;
  }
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
    margin: 4,
    errorCorrectionLevel: 'M',
    color: { dark: '#000000', light: '#ffffff' },
  });
}

async function applyQrResponse(res, generation) {
  if (destroyed || generation !== activePollGeneration) return;
  if (res.sequence && res.sequence < sequence.value) return;

  stationId.value = res.station_id || stationId.value;
  stationName.value = res.station_name || stationName.value;
  locationLabel.value = res.location_label || '';
  mode.value = res.mode || mode.value;
  sequence.value = Number(res.sequence || 0);
  pollIntervalMs = Math.max(1000, Number(res.poll_interval_ms || 1000));

  connected.value = true;
  failureStreak = 0;
  await renderQrPayload(res.qr_payload);

  // Trigger hands-free station capture if an employee just scanned (never re-trigger handled scans or while paused on error)
  if (!recordedFlash.value && !activeCapture.value && res.pending_capture && !handledScanIds.has(res.pending_capture.scan_id)) {
    engagePendingCapture(res.pending_capture);
  } else if (!res.pending_capture && activeCapture.value && !uploadingPhoto.value) {
    // Employee cancelled or expired on server
    stopAutoCaptureTimer();
    activeCapture.value = null;
    autoCountdown.value = 0;
    captureError.value = '';
  }
}

async function resumeNewSession(targetStationId) {
  if (!targetStationId || resumingSession.value || destroyed) return;
  resumingSession.value = true;
  statusMessage.value = 'Starting a fresh Entry & Exit session...';
  try {
    const started = await apiRequest(`/stations/${targetStationId}/sessions`, {
      method: 'POST',
      body: { mode: 'AUTO' },
    });
    const nextSessionId = started.session_id;
    sessionEnded.value = false;
    sequence.value = 0;
    lastRenderedPayload = '';
    handledScanIds.clear();
    await router.replace(`/admin/kiosk/${nextSessionId}`);
    if (!cameraReady.value) {
      startStationCamera();
    }
    pollOnce();
    pollSummary();
  } catch (err) {
    if (err?.code === 'SESSION_ALREADY_ACTIVE' && err?.meta?.active_session_id) {
      sessionEnded.value = false;
      sequence.value = 0;
      lastRenderedPayload = '';
      await router.replace(`/admin/kiosk/${err.meta.active_session_id}`);
      if (!cameraReady.value) {
        startStationCamera();
      }
      pollOnce();
      pollSummary();
      return;
    }
    sessionEnded.value = true;
    clearDisplayedQr(err?.message || 'Unable to start a new session.');
  } finally {
    resumingSession.value = false;
  }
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

    if (err?.status === 401) {
      // Recheck /profile once so remember-me session restoration can recover cleanly before redirecting.
      const restored = await loadProfile({ force: true });
      if (restored && !destroyed) {
        scheduleNextPoll(500);
        return;
      }
      connected.value = false;
      sessionEnded.value = true;
      clearDisplayedQr('Session authorization expired. Please sign in again.');
      stopTimers();
      stopStationCamera();
      router.replace('/login');
      return;
    }

    if (err?.status === 403) {
      connected.value = false;
      sessionEnded.value = true;
      clearDisplayedQr('You are no longer authorized to operate this station.');
      stopTimers();
      stopStationCamera();
      return;
    }

    if (err?.status === 410 || err?.status === 404) {
      const targetStationId = err?.meta?.station_id || stationId.value;
      if (targetStationId) {
        stationId.value = targetStationId;
      }

      // Auto-resume seamlessly ONLY if the session timed out overnight (never override manual Stop or Security Revoke).
      if (err?.status === 410 && err?.meta?.status === 'timed_out' && targetStationId) {
        connected.value = false;
        stopTimers();
        await resumeNewSession(targetStationId);
        return;
      }

      connected.value = false;
      sessionEnded.value = true;
      clearDisplayedQr(err?.message || 'This attendance session has ended.');
      stopTimers();
      stopStationCamera();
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

async function refreshSummaryOnce() {
  try {
    const res = await apiRequest(`/sessions/${sessionId.value}/summary`);
    Object.assign(counts, res.counts || {});
  } catch {
    // non-fatal
  }
}

async function pollSummary() {
  if (destroyed || document.hidden || sessionEnded.value) return;
  await refreshSummaryOnce();
  if (!destroyed && !document.hidden && !sessionEnded.value) {
    summaryTimeout = window.setTimeout(pollSummary, 4000);
  }
}

async function handleStop(securityRevoke) {
  const promptText = securityRevoke
    ? 'SECURITY REVOKE: Stop this station AND cancel all pending captures immediately?'
    : 'Stop this station session?';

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
    stopStationCamera();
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
    stopStationCamera();
  } else if (!sessionEnded.value) {
    statusMessage.value = 'Revalidating station session...';
    startStationCamera();
    pollOnce();
    pollSummary();
  }
}

function syncFullScreenState() {
  isFullScreen.value = Boolean(document.fullscreenElement);
}

async function toggleFullScreen() {
  if (!document.documentElement?.requestFullscreen) {
    isFullScreen.value = !isFullScreen.value;
    return;
  }

  try {
    if (!document.fullscreenElement) {
      await document.documentElement.requestFullscreen();
    } else {
      await document.exitFullscreen();
    }
  } catch {
    isFullScreen.value = !isFullScreen.value;
  }
}

onMounted(() => {
  document.addEventListener('visibilitychange', handleVisibilityChange);
  document.addEventListener('fullscreenchange', syncFullScreenState);
  syncFullScreenState();
  startStationCamera();
  pollOnce();
  pollSummary();
});

onBeforeUnmount(() => {
  destroyed = true;
  document.removeEventListener('visibilitychange', handleVisibilityChange);
  document.removeEventListener('fullscreenchange', syncFullScreenState);
  stopTimers();
  stopStationCamera();
  clearDisplayedQr('');
});
</script>
