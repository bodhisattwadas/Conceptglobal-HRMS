<template>
  <div class="max-w-xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="flex items-center justify-between">
      <div>
        <h1 class="text-lg font-bold text-slate-900">Live Selfie Capture</h1>
        <p class="text-xs text-slate-500">
          {{ captureState.stationName }} &middot;
          <span class="font-semibold">{{ captureState.mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}</span>
        </p>
      </div>
      <div
        :class="remainingSeconds <= 15 ? 'bg-red-100 text-red-700' : 'bg-[#7e57a3]/10 text-[#6d4894]'"
        class="text-xs font-bold px-3 py-1.5 rounded-full"
      >
        {{ remainingSeconds }}s left
      </div>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
      <!-- Live front camera preview OR captured preview -->
      <div class="relative bg-black aspect-[3/4] max-h-[60vh] mx-auto flex items-center justify-center">
        <video
          v-show="!previewUrl"
          ref="videoRef"
          playsinline
          muted
          autoplay
          class="w-full h-full object-cover scale-x-[-1]"
        ></video>

        <img
          v-if="previewUrl"
          :src="previewUrl"
          alt="Captured selfie preview"
          class="w-full h-full object-cover scale-x-[-1]"
        />

        <!-- Simple face alignment oval -->
        <div v-if="cameraActive && !previewUrl" class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center">
          <div class="w-48 h-64 rounded-[50%] border-2 border-dashed border-white/80"></div>
          <p class="mt-3 text-xs text-white bg-black/50 px-3 py-1 rounded-full">
            Center your face inside the guide
          </p>
        </div>

        <div v-if="!cameraActive && !previewUrl" class="absolute inset-0 bg-slate-900 text-white flex flex-col items-center justify-center p-6 text-center">
          <p class="text-sm mb-3">{{ cameraError || 'Tap below to start the front camera.' }}</p>
          <button
            type="button"
            @click="startFrontCamera"
            class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white font-semibold px-5 py-2.5 text-sm cursor-pointer"
          >
            Start Front Camera
          </button>
        </div>
      </div>

      <div class="p-4 space-y-3">
        <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3 space-y-2">
          <p>{{ errorMessage }}</p>
          <div class="flex flex-wrap gap-2">
            <button
              v-if="statusUncertain"
              type="button"
              @click="checkServerStatus"
              :disabled="checkingStatus"
              class="rounded-lg bg-slate-800 text-white text-xs font-semibold px-3 py-1.5 cursor-pointer"
            >
              {{ checkingStatus ? 'Checking...' : 'Check Attendance Status' }}
            </button>
            <router-link
              v-if="expired"
              to="/employee/scan"
              class="rounded-lg bg-[#7e57a3] text-white text-xs font-semibold px-3 py-1.5"
            >
              Scan New QR
            </router-link>
          </div>
        </div>

        <!-- Live capture actions -->
        <div v-if="!previewUrl" class="flex gap-2.5">
          <button
            type="button"
            @click="takeSnapshot"
            :disabled="!cameraActive || expired"
            class="flex-1 rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] disabled:opacity-50 text-white font-semibold py-3 px-4 text-sm cursor-pointer"
          >
            Capture Photo
          </button>
          <button
            type="button"
            @click="cancelCapture"
            :disabled="submitting"
            class="rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-medium py-3 px-4 text-sm cursor-pointer"
          >
            Cancel
          </button>
        </div>

        <!-- Review & submit actions -->
        <div v-else class="flex gap-2.5">
          <button
            type="button"
            @click="retake"
            :disabled="submitting || expired"
            class="rounded-xl border border-slate-300 hover:bg-slate-50 disabled:opacity-50 text-slate-700 font-medium py-3 px-4 text-sm cursor-pointer"
          >
            Retake
          </button>
          <button
            type="button"
            @click="submitPhoto"
            :disabled="submitting || expired || !authState.online"
            class="flex-1 rounded-xl bg-emerald-600 hover:bg-emerald-700 disabled:opacity-50 text-white font-semibold py-3 px-4 text-sm cursor-pointer"
          >
            {{ submitting ? 'Recording Attendance...' : 'Confirm & Submit' }}
          </button>
        </div>

        <p class="text-[11px] text-slate-400 text-center">
          Live camera capture only &middot; Attendance is saved only after the server accepts your photo.
        </p>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { apiRequest, createRequestId } from '../api/client';
import { captureCompressedJpeg, humanizeCameraError, openCameraStream, stopCameraStream } from '../camera/cameraAdapter';
import { authState, loadProfile } from '../state/auth';
import { captureState, clearCaptureState, setCompletedReceipt } from '../state/capture';

const router = useRouter();
const videoRef = ref(null);
const cameraActive = ref(false);
const cameraError = ref('');
const errorMessage = ref('');
const previewUrl = ref('');
const capturedBlob = ref(null);
const submitRequestId = ref('');
const submitting = ref(false);
const checkingStatus = ref(false);
const statusUncertain = ref(false);
const remainingSeconds = ref(60);

let activeStream = null;
let countdownTimer = null;

const expired = computed(() => remainingSeconds.value <= 0);

function stopStream() {
  if (activeStream) {
    stopCameraStream(activeStream);
    activeStream = null;
  }
  if (videoRef.value) {
    videoRef.value.srcObject = null;
  }
  cameraActive.value = false;
}

function revokePreview() {
  if (previewUrl.value) {
    URL.revokeObjectURL(previewUrl.value);
    previewUrl.value = '';
  }
  capturedBlob.value = null;
  submitRequestId.value = '';
}

function updateCountdown() {
  if (!captureState.expiresAt) {
    remainingSeconds.value = 0;
    return;
  }
  const serverNow = Date.now() + captureState.serverTimeOffsetMs;
  const diff = Math.max(0, Math.ceil((Date.parse(captureState.expiresAt) - serverNow) / 1000));
  remainingSeconds.value = diff;

  if (diff <= 0) {
    stopStream();
    errorMessage.value = 'Your capture window expired. Please scan a fresh QR code.';
  }
}

async function startFrontCamera() {
  if (expired.value) return;
  stopStream();
  cameraError.value = '';
  errorMessage.value = '';

  try {
    activeStream = await openCameraStream({ facingMode: 'user' });
    if (videoRef.value) {
      videoRef.value.srcObject = activeStream;
      await videoRef.value.play().catch(() => {});
    }
    cameraActive.value = true;
  } catch (err) {
    stopStream();
    cameraError.value = humanizeCameraError(err);
  }
}

async function takeSnapshot() {
  errorMessage.value = '';
  try {
    const { blob } = await captureCompressedJpeg(videoRef.value, { maxEdge: 720, quality: 0.82 });
    stopStream();
    revokePreview();
    capturedBlob.value = blob;
    previewUrl.value = URL.createObjectURL(blob);
    // Stable idempotency key for this exact captured photo so network retries never duplicate
    submitRequestId.value = createRequestId();
  } catch (err) {
    errorMessage.value = err?.message || 'Could not capture photo. Please try again.';
  }
}

function retake() {
  revokePreview();
  errorMessage.value = '';
  statusUncertain.value = false;
  startFrontCamera();
}

async function submitPhoto() {
  if (!capturedBlob.value || !captureState.scanId || !captureState.captureGrant) return;

  submitting.value = true;
  errorMessage.value = '';
  statusUncertain.value = false;

  const formData = new FormData();
  formData.append('capture_grant', captureState.captureGrant);
  formData.append('request_id', submitRequestId.value);
  formData.append('photo', capturedBlob.value, 'selfie.jpg');

  try {
    const res = await apiRequest(`/captures/${captureState.scanId}/submit`, {
      method: 'POST',
      body: formData,
      isFormData: true,
      requestId: submitRequestId.value,
    });

    revokePreview();
    setCompletedReceipt(res.receipt);
    await loadProfile({ force: true });
    router.replace('/employee/receipt');
  } catch (err) {
    errorMessage.value = err?.message || 'Upload failed. You can retry or check status.';
    if (err?.code === 'NETWORK_ERROR' || err?.status >= 500) {
      statusUncertain.value = true;
    }
  } finally {
    submitting.value = false;
  }
}

async function checkServerStatus() {
  if (!captureState.scanId) return;
  checkingStatus.value = true;
  try {
    const res = await apiRequest(`/captures/${captureState.scanId}/status`);
    if (res.status === 'completed' && res.receipt) {
      revokePreview();
      setCompletedReceipt(res.receipt);
      await loadProfile({ force: true });
      router.replace('/employee/receipt');
      return;
    }
    errorMessage.value = `Current status: ${res.status}. ${res.status === 'issued' ? 'You can tap Confirm & Submit to retry.' : 'Please scan a new QR code.'}`;
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to verify status right now.';
  } finally {
    checkingStatus.value = false;
  }
}

async function cancelCapture() {
  stopStream();
  revokePreview();
  const scanId = captureState.scanId;
  clearCaptureState();
  if (scanId) {
    apiRequest(`/captures/${scanId}/cancel`, { method: 'POST' }).catch(() => {});
  }
  router.replace('/employee');
}

function handleVisibilityChange() {
  if (document.hidden) {
    stopStream();
  }
}

onMounted(() => {
  if (!captureState.scanId || !captureState.captureGrant) {
    router.replace('/employee');
    return;
  }

  document.addEventListener('visibilitychange', handleVisibilityChange);
  updateCountdown();
  countdownTimer = window.setInterval(updateCountdown, 500);
  startFrontCamera();
});

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', handleVisibilityChange);
  if (countdownTimer) {
    window.clearInterval(countdownTimer);
    countdownTimer = null;
  }
  stopStream();
  revokePreview();
});
</script>
