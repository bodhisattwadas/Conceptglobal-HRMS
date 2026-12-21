/**
 * Platform camera adapter (Web getUserMedia; drop-in replacement point for Capacitor native later).
 * Always enforces video-only (audio: false) and clean track release.
 */

export function isCameraSupported() {
  return typeof navigator !== 'undefined' && Boolean(navigator.mediaDevices?.getUserMedia);
}

export async function openCameraStream({ facingMode = 'user', deviceId = null } = {}) {
  if (!isCameraSupported()) {
    throw new Error('Camera access is not supported in this browser or requires HTTPS.');
  }

  const videoConstraints = deviceId
    ? { deviceId: { exact: deviceId }, width: { ideal: 1280 }, height: { ideal: 960 } }
    : { facingMode: { ideal: facingMode }, width: { ideal: 1280 }, height: { ideal: 960 } };

  try {
    return await navigator.mediaDevices.getUserMedia({
      video: videoConstraints,
      audio: false,
    });
  } catch (err) {
    // Fallback to any available video camera if ideal facingMode fails
    if (!deviceId && err?.name === 'OverconstrainedError') {
      return await navigator.mediaDevices.getUserMedia({ video: true, audio: false });
    }
    throw err;
  }
}

export async function listVideoCameras() {
  if (!navigator.mediaDevices?.enumerateDevices) return [];
  const devices = await navigator.mediaDevices.enumerateDevices();
  return devices.filter((d) => d.kind === 'videoinput');
}

export function stopCameraStream(stream) {
  if (!stream) return;
  for (const track of stream.getTracks()) {
    try {
      track.stop();
    } catch {
      // Ignore already stopped track
    }
  }
}

/**
 * Capture a frame from a live <video> element and compress to JPEG (~720px longest edge).
 */
export function captureCompressedJpeg(videoEl, { maxEdge = 720, quality = 0.82 } = {}) {
  return new Promise((resolve, reject) => {
    if (!videoEl || videoEl.videoWidth === 0 || videoEl.videoHeight === 0) {
      reject(new Error('Camera preview is not ready yet.'));
      return;
    }

    const srcW = videoEl.videoWidth;
    const srcH = videoEl.videoHeight;
    const scale = Math.min(1, maxEdge / Math.max(srcW, srcH));
    const dstW = Math.max(1, Math.round(srcW * scale));
    const dstH = Math.max(1, Math.round(srcH * scale));

    const canvas = document.createElement('canvas');
    canvas.width = dstW;
    canvas.height = dstH;

    const ctx = canvas.getContext('2d');
    if (!ctx) {
      reject(new Error('Unable to initialize image canvas.'));
      return;
    }

    ctx.drawImage(videoEl, 0, 0, dstW, dstH);

    canvas.toBlob(
      (blob) => {
        if (!blob) {
          reject(new Error('Failed to capture image from camera.'));
          return;
        }
        resolve({ blob, width: dstW, height: dstH });
      },
      'image/jpeg',
      quality
    );
  });
}

export function humanizeCameraError(err) {
  const name = err?.name || '';
  if (name === 'NotAllowedError' || name === 'PermissionDeniedError') {
    return 'Camera permission was denied. Enable camera access in your browser settings and reload, or contact HR for manual attendance.';
  }
  if (name === 'NotFoundError' || name === 'DevicesNotFoundError') {
    return 'No camera was detected on this device. Please use a phone with a camera or contact HR for manual attendance.';
  }
  if (name === 'NotReadableError' || name === 'TrackStartError') {
    return 'Your camera is currently busy in another app or browser tab. Close other camera apps and tap Retry.';
  }
  return err?.message || 'Unable to start camera. Ensure you are using HTTPS.';
}
