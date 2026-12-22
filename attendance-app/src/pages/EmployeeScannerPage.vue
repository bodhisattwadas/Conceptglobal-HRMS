<template>
  <div class="max-w-xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="flex items-center justify-between">
      <div>
        <h1 class="text-lg font-bold text-slate-900">Scan Office QR</h1>
        <p class="text-xs text-slate-500">Point your rear camera at the active station QR code</p>
      </div>
      <router-link to="/employee" class="text-sm text-slate-600 hover:text-slate-900 font-medium">
        Cancel
      </router-link>
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
      <!-- Live camera preview -->
      <div class="relative bg-black aspect-[4/3] flex items-center justify-center">
        <video
          ref="videoRef"
          playsinline
          muted
          autoplay
          class="w-full h-full object-cover"
        ></video>

        <!-- Scan frame overlay -->
        <div v-if="cameraActive && !submitting" class="pointer-events-none absolute inset-0 flex items-center justify-center">
          <div class="w-56 h-56 border-2 border-white/90 rounded-2xl shadow-[0_0_0_9999px_rgba(0,0,0,0.45)]"></div>
        </div>

        <div v-if="submitting" class="absolute inset-0 bg-black/65 flex flex-col items-center justify-center text-white p-4 text-center">
          <div class="text-base font-semibold">Validating QR code...</div>
          <div class="text-xs text-slate-200 mt-1">Please face the station camera</div>
        </div>

        <div v-if="!cameraActive && !errorMessage" class="absolute inset-0 flex flex-col items-center justify-center text-white p-6 text-center bg-slate-900">
          <p class="text-sm mb-3">Allow rear camera access to scan the office QR code.</p>
          <button
            type="button"
            @click="startScanner"
            class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white font-semibold px-5 py-2.5 text-sm cursor-pointer"
          >
            Start Rear Camera
          </button>
        </div>
      </div>

      <div class="p-4 space-y-3">
        <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3.5 space-y-2">
          <p class="font-medium">{{ errorMessage }}</p>
          <div class="flex flex-wrap gap-2 pt-1">
            <button
              type="button"
              @click="retryScanner"
              class="rounded-lg bg-red-700 hover:bg-red-800 text-white text-xs font-semibold px-3 py-1.5 cursor-pointer"
            >
              Scan Again
            </button>
            <router-link
              to="/employee"
              class="rounded-lg border border-red-300 text-red-800 text-xs font-medium px-3 py-1.5"
            >
              Back to Dashboard
            </router-link>
          </div>
        </div>

        <div v-else class="text-xs text-slate-500 flex items-center justify-between gap-2">
          <span>Only official HRMS station QR codes are accepted. External links are ignored.</span>
          <button
            v-if="cameras.length > 1"
            type="button"
            @click="switchCamera"
            class="shrink-0 text-xs px-2.5 py-1.5 rounded-lg border border-slate-200 text-slate-700 hover:bg-slate-50 cursor-pointer"
          >
            Switch Camera
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { BrowserQRCodeReader } from '@zxing/browser';
import { apiRequest, createRequestId } from '../api/client';
import { humanizeCameraError, listVideoCameras, openCameraStream, stopCameraStream } from '../camera/cameraAdapter';
import { clearCaptureState, setPendingCapture } from '../state/capture';

const router = useRouter();
const videoRef = ref(null);
const cameraActive = ref(false);
const submitting = ref(false);
const errorMessage = ref('');
const cameras = ref([]);
const selectedCameraIdx = ref(0);

let activeStream = null;
let zxingControls = null;
let scanningLocked = false;
let currentRequestId = null;

function stopEverything() {
  if (zxingControls) {
    try {
      zxingControls.stop();
    } catch {
      // ignore
    }
    zxingControls = null;
  }
  if (activeStream) {
    stopCameraStream(activeStream);
    activeStream = null;
  }
  if (videoRef.value) {
    videoRef.value.srcObject = null;
  }
  cameraActive.value = false;
}

async function startScanner(deviceId = null) {
  stopEverything();
  errorMessage.value = '';
  scanningLocked = false;
  currentRequestId = createRequestId();

  try {
    activeStream = await openCameraStream({
      facingMode: 'environment',
      deviceId,
    });

    if (videoRef.value) {
      videoRef.value.srcObject = activeStream;
      await videoRef.value.play().catch(() => {});
    }

    cameraActive.value = true;
    cameras.value = await listVideoCameras();

    const reader = new BrowserQRCodeReader(undefined, { delayBetweenScanAttempts: 250 });
    zxingControls = await reader.decodeFromStream(activeStream, videoRef.value, (result) => {
      if (!result || scanningLocked) return;
      const text = result.getText()?.trim() || '';
      handleDecodedPayload(text);
    });
  } catch (err) {
    stopEverything();
    errorMessage.value = humanizeCameraError(err);
  }
}

async function handleDecodedPayload(text) {
  scanningLocked = true;

  if (!text.startsWith('hrms-att:v1:') || text.length > 128) {
    errorMessage.value = 'Not a valid HRMS attendance QR code. Please point at the station screen.';
    stopEverything();
    return;
  }

  // Stop scanner camera tracks BEFORE server round-trip / front camera handover
  stopEverything();
  submitting.value = true;
  errorMessage.value = '';

  try {
    const res = await apiRequest('/scan', {
      method: 'POST',
      body: {
        qr_payload: text,
        request_id: currentRequestId,
      },
      requestId: currentRequestId,
    });

    if (res.status === 'capture_required') {
      setPendingCapture(res);
      router.replace('/employee/capture');
      return;
    }

    errorMessage.value = 'Unexpected scan response. Please check your attendance status.';
  } catch (err) {
    errorMessage.value = err?.message || 'QR scan failed. Please scan the current code on screen.';
  } finally {
    submitting.value = false;
  }
}

function retryScanner() {
  startScanner();
}

function switchCamera() {
  if (cameras.value.length < 2) return;
  selectedCameraIdx.value = (selectedCameraIdx.value + 1) % cameras.value.length;
  startScanner(cameras.value[selectedCameraIdx.value].deviceId);
}

function handleVisibilityChange() {
  if (document.hidden) {
    stopEverything();
  }
}

onMounted(() => {
  clearCaptureState();
  document.addEventListener('visibilitychange', handleVisibilityChange);
  startScanner();
});

onBeforeUnmount(() => {
  document.removeEventListener('visibilitychange', handleVisibilityChange);
  stopEverything();
});
</script>
