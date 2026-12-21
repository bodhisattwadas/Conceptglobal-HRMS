import { reactive } from 'vue';

// In-memory transient capture state only — never persisted to localStorage.
export const captureState = reactive({
  scanId: null,
  captureGrant: null,
  expiresAt: null,
  serverTimeOffsetMs: 0,
  stationName: '',
  mode: '',
  receipt: null,
});

export function setPendingCapture(scanResponse) {
  captureState.scanId = scanResponse.scan_id;
  captureState.captureGrant = scanResponse.capture_grant;
  captureState.expiresAt = scanResponse.expires_at;
  captureState.stationName = scanResponse.station_name || '';
  captureState.mode = scanResponse.mode || '';
  captureState.receipt = null;

  if (scanResponse.server_time) {
    const serverMs = Date.parse(scanResponse.server_time);
    if (!Number.isNaN(serverMs)) {
      captureState.serverTimeOffsetMs = serverMs - Date.now();
    }
  }
}

export function setCompletedReceipt(receipt) {
  captureState.receipt = receipt;
  captureState.captureGrant = null;
}

export function clearCaptureState() {
  captureState.scanId = null;
  captureState.captureGrant = null;
  captureState.expiresAt = null;
  captureState.serverTimeOffsetMs = 0;
  captureState.stationName = '';
  captureState.mode = '';
  captureState.receipt = null;
}
