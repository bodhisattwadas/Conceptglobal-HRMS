import { reactive } from 'vue';
import { apiRequest } from '../api/client';
import { clearCaptureState } from './capture';

export const authState = reactive({
  initialized: false,
  loading: false,
  profile: null,
  online: typeof navigator !== 'undefined' ? navigator.onLine : true,
});

if (typeof window !== 'undefined') {
  window.addEventListener('online', () => {
    authState.online = true;
  });
  window.addEventListener('offline', () => {
    authState.online = false;
  });
}

export async function loadProfile({ force = false } = {}) {
  if (authState.initialized && !force) {
    return authState.profile;
  }

  authState.loading = true;
  try {
    const res = await apiRequest('/profile');
    authState.profile = res.profile || null;
  } catch {
    authState.profile = null;
  } finally {
    authState.initialized = true;
    authState.loading = false;
  }

  return authState.profile;
}

export async function loginWithCredentials(email, password, remember = true) {
  // Ensure XSRF cookie exists before login POST
  await apiRequest('/health').catch(() => {});
  const res = await apiRequest('/login', {
    method: 'POST',
    body: { email, password, remember: Boolean(remember) },
  });
  authState.profile = res.profile;
  authState.initialized = true;
  return res.profile;
}

export async function logoutSession() {
  clearCaptureState();
  try {
    await apiRequest('/logout', { method: 'POST' });
  } catch {
    // Clear local state regardless of network result
  }
  authState.profile = null;
  authState.initialized = true;
}

export function defaultHomePath(profile) {
  if (!profile) return '/login';
  if (profile.capabilities?.can_operate_stations && !profile.capabilities?.can_scan) {
    return '/admin';
  }
  return '/employee';
}
