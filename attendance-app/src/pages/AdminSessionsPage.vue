<template>
  <div class="max-w-4xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Station Session History</h1>
        <p class="text-xs text-slate-500">Audit started/stopped QR sessions and inspect per-session scan stages</p>
      </div>
      <router-link to="/admin" class="text-sm text-[#7e57a3] font-medium">Back to Stations</router-link>
    </div>

    <form @submit.prevent="loadSessions(1)" class="bg-white rounded-2xl border border-slate-200 p-4 flex flex-wrap items-end gap-3">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Date</label>
        <input v-model="dateFilter" type="date" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
      </div>
      <button type="submit" class="rounded-lg bg-[#7e57a3] hover:bg-[#6d4894] text-white text-sm font-semibold px-4 py-1.5 cursor-pointer">
        Filter
      </button>
      <button
        v-if="dateFilter"
        type="button"
        @click="dateFilter = ''; loadSessions(1)"
        class="rounded-lg border border-slate-200 text-slate-600 text-sm px-3 py-1.5 cursor-pointer"
      >
        Reset
      </button>
    </form>

    <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3">
      {{ errorMessage }}
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-x-auto">
      <div v-if="loading" class="p-8 text-center text-sm text-slate-500">Loading session history...</div>
      <div v-else-if="sessions.length === 0" class="p-8 text-center text-sm text-slate-500">No sessions recorded yet.</div>

      <table v-else class="w-full text-left text-sm">
        <thead class="bg-slate-50 border-b border-slate-200 text-xs text-slate-500">
          <tr>
            <th class="py-2.5 px-4">Station</th>
            <th class="py-2.5 px-4">Mode &amp; Status</th>
            <th class="py-2.5 px-4">Started / Ended</th>
            <th class="py-2.5 px-4">Scans / Recorded</th>
            <th class="py-2.5 px-4">Activity</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="s in sessions" :key="s.id" class="hover:bg-slate-50/70">
            <td class="py-3 px-4">
              <div class="font-semibold text-slate-900">{{ s.station_name }}</div>
              <div class="text-xs text-slate-400">{{ s.company_name }} &middot; By {{ s.initiated_by || '-' }}</div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap text-xs space-y-1">
              <div><span class="font-semibold">{{ s.mode === 'AUTO' ? 'Entry & Exit' : s.mode === 'CHECK_OUT' ? 'Check Out' : 'Check In' }}</span></div>
              <span :class="statusClass(s.status)" class="inline-block px-2 py-0.5 rounded-full text-[11px] font-semibold">
                {{ s.status }}
              </span>
            </td>
            <td class="py-3 px-4 whitespace-nowrap text-xs text-slate-600">
              <div>Start: {{ formatIso(s.started_at) }}</div>
              <div>End: {{ s.ended_at ? formatIso(s.ended_at) : 'Running' }}</div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap text-xs">
              <div>Accepted: <strong>{{ s.accepted_scans_count }}</strong></div>
              <div>Recorded: <strong class="text-emerald-700">{{ s.completed_captures_count }}</strong></div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap">
              <button
                type="button"
                @click="inspectScans(s)"
                class="text-xs px-3 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-100 cursor-pointer"
              >
                View Scans
              </button>
            </td>
          </tr>
        </tbody>
      </table>

      <div v-if="meta.last_page > 1" class="p-3 bg-slate-50 border-t border-slate-100 flex items-center justify-between text-xs">
        <button type="button" :disabled="meta.current_page <= 1" @click="loadSessions(meta.current_page - 1)" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer">Previous</button>
        <span class="text-slate-500">Page {{ meta.current_page }} of {{ meta.last_page }}</span>
        <button type="button" :disabled="meta.current_page >= meta.last_page" @click="loadSessions(meta.current_page + 1)" class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer">Next</button>
      </div>
    </div>

    <!-- Session Live Scan Stages Modal -->
    <div v-if="selectedSession" class="fixed inset-0 z-50 bg-black/60 flex items-center justify-center p-4" @click.self="selectedSession = null">
      <div class="bg-white rounded-2xl max-w-2xl w-full max-h-[80vh] flex flex-col overflow-hidden shadow-xl">
        <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between">
          <div>
            <div class="font-semibold text-sm text-slate-900">{{ selectedSession.station_name }} &middot; Session #{{ selectedSession.id }}</div>
            <div class="text-xs text-slate-500">Scan stage breakdown (Awaiting Selfie vs Recorded)</div>
          </div>
          <div class="flex items-center gap-2">
            <button type="button" @click="inspectScans(selectedSession)" class="text-xs px-2.5 py-1 rounded-lg border border-slate-200 hover:bg-slate-50 cursor-pointer">Refresh</button>
            <button type="button" @click="selectedSession = null" class="text-sm font-semibold text-slate-500 hover:text-slate-900 cursor-pointer">Close</button>
          </div>
        </div>
        <div class="overflow-y-auto p-4">
          <div v-if="scansLoading" class="text-center text-sm text-slate-500 py-6">Loading scans...</div>
          <div v-else-if="scans.length === 0" class="text-center text-sm text-slate-500 py-6">No scans recorded for this session.</div>
          <div v-else class="divide-y divide-slate-100">
            <div v-for="scan in scans" :key="scan.scan_id" class="py-2.5 flex items-center justify-between gap-2 text-sm">
              <div>
                <div class="font-semibold text-slate-900">{{ scan.employee_name }}</div>
                <div class="text-xs text-slate-400">Scanned: {{ formatIso(scan.accepted_at) }}</div>
              </div>
              <span :class="stageClass(scan.stage)" class="text-[11px] font-semibold px-2.5 py-1 rounded-full">
                {{ stageLabel(scan.stage) }}
              </span>
            </div>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { apiRequest } from '../api/client';

const dateFilter = ref('');
const loading = ref(true);
const errorMessage = ref('');
const sessions = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const selectedSession = ref(null);
const scans = ref([]);
const scansLoading = ref(false);

function formatIso(iso) {
  if (!iso) return '-';
  const d = new Date(iso);
  return Number.isNaN(d.getTime()) ? iso : d.toLocaleString();
}

function statusClass(status) {
  if (status === 'active') return 'bg-emerald-100 text-emerald-800';
  if (status === 'security_revoked') return 'bg-red-100 text-red-800';
  return 'bg-slate-200 text-slate-700';
}

function stageLabel(stage) {
  return {
    awaiting_capture: 'Awaiting Selfie',
    completed: 'Recorded',
    expired: 'Expired',
    cancelled: 'Cancelled',
    revoked: 'Revoked',
  }[stage] || stage;
}

function stageClass(stage) {
  if (stage === 'completed') return 'bg-emerald-100 text-emerald-800';
  if (stage === 'awaiting_capture') return 'bg-amber-100 text-amber-800';
  if (stage === 'revoked') return 'bg-red-100 text-red-800';
  return 'bg-slate-200 text-slate-700';
}

async function loadSessions(page = 1) {
  loading.value = true;
  errorMessage.value = '';
  try {
    const params = new URLSearchParams({ page: String(page) });
    if (dateFilter.value) params.set('date', dateFilter.value);
    const res = await apiRequest(`/sessions?${params.toString()}`);
    sessions.value = res.sessions || [];
    meta.value = res.meta || { current_page: 1, last_page: 1, total: 0 };
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to load session history.';
  } finally {
    loading.value = false;
  }
}

async function inspectScans(session) {
  selectedSession.value = session;
  scansLoading.value = true;
  try {
    const res = await apiRequest(`/sessions/${session.id}/scans`);
    scans.value = res.scans || [];
  } catch {
    scans.value = [];
  } finally {
    scansLoading.value = false;
  }
}

onMounted(() => loadSessions(1));
</script>
