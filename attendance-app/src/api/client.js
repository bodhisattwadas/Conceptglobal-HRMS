const API_BASE = (import.meta.env.VITE_API_BASE_URL || '/api/attendance-app/v1').replace(/\/$/, '');

let csrfToken = null;
let nativeBearerToken = null;

export function setCsrfToken(token) {
  if (typeof token === 'string' && token.length > 0) {
    csrfToken = token;
  }
}

export function setNativeBearerToken(token) {
  nativeBearerToken = typeof token === 'string' && token.length > 0 ? token : null;
}

function readXsrfCookie() {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);
  return match ? decodeURIComponent(match[1]) : null;
}

export function createRequestId() {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
    return crypto.randomUUID();
  }
  return 'req-' + Date.now() + '-' + Math.random().toString(36).slice(2, 12);
}

export class ApiError extends Error {
  constructor(message, { status = 0, code = 'NETWORK_ERROR', fields = null, meta = null, retryAfter = null } = {}) {
    super(message);
    this.name = 'ApiError';
    this.status = status;
    this.code = code;
    this.fields = fields;
    this.meta = meta;
    this.retryAfter = retryAfter;
  }
}

export async function apiRequest(
  path,
  { method = 'GET', body = null, isFormData = false, signal = null, requestId = null, _csrfRetried = false } = {}
) {
  const headers = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-Request-Id': requestId || createRequestId(),
  };

  if (nativeBearerToken) {
    headers.Authorization = `Bearer ${nativeBearerToken}`;
  } else if (method !== 'GET' && method !== 'HEAD') {
    // Prefer Laravel's live XSRF-TOKEN cookie so overnight session restores are never overridden by a stale in-memory token.
    const xsrf = readXsrfCookie();
    if (xsrf) {
      headers['X-XSRF-TOKEN'] = xsrf;
    } else if (csrfToken) {
      headers['X-CSRF-TOKEN'] = csrfToken;
    }
  }

  let fetchBody = body;
  if (body !== null && !isFormData) {
    headers['Content-Type'] = 'application/json';
    fetchBody = JSON.stringify(body);
  }

  let response;
  try {
    response = await fetch(`${API_BASE}${path}`, {
      method,
      headers,
      body: fetchBody,
      credentials: 'same-origin',
      cache: 'no-store',
      signal,
    });
  } catch (err) {
    if (err && err.name === 'AbortError') {
      throw err;
    }
    throw new ApiError('Unable to reach server. Check your internet connection.', {
      status: 0,
      code: 'NETWORK_ERROR',
    });
  }

  const retryAfterHeader = response.headers.get('Retry-After');
  const retryAfter = retryAfterHeader ? Number(retryAfterHeader) : null;

  let data = null;
  const contentType = response.headers.get('content-type') || '';
  if (contentType.includes('application/json')) {
    try {
      data = await response.json();
    } catch {
      data = null;
    }
  }

  if (data?.csrf_token) {
    setCsrfToken(data.csrf_token);
  }

  if (!response.ok) {
    // Auto-recover once from HTTP 419 (expired CSRF after overnight sleep) when remember-me restores the session.
    if (response.status === 419 && !_csrfRetried && !nativeBearerToken && method !== 'GET' && method !== 'HEAD') {
      try {
        await fetch(`${API_BASE}/${path === '/login' ? 'health' : 'profile'}`, {
          method: 'GET',
          headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
          credentials: 'same-origin',
          cache: 'no-store',
          signal,
        });
      } catch {
        // Proceed to retry or surface original error
      }
      return apiRequest(path, { method, body, isFormData, signal, requestId, _csrfRetried: true });
    }

    const errObj = data?.error || {};
    const message = errObj.message || data?.message || `Request failed (${response.status})`;
    const code = errObj.code || (response.status === 401 ? 'AUTH_REQUIRED' : response.status === 419 ? 'SESSION_EXPIRED' : 'SERVER_ERROR');
    throw new ApiError(message, {
      status: response.status,
      code,
      fields: errObj.fields || null,
      meta: errObj.meta || null,
      retryAfter,
    });
  }

  return data;
}
