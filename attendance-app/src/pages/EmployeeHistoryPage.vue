<template>
  <div class="max-w-2xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="flex items-center justify-between">
      <h1 class="text-lg font-bold text-slate-900">My Attendance History</h1>
      <router-link to="/employee" class="text-sm text-[#7e57a3] font-medium">Back</router-link>
    </div>

    <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3">
      {{ errorMessage }}
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
      <div v-if="loading" class="p-8 text-center text-sm text-slate-500">Loading attendance records...</div>
      <div v-else-if="records.length === 0" class="p-8 text-center text-sm text-slate-500">No attendance records found.</div>

      <div v-else class="divide-y divide-slate-100">
        <div v-for="rec in records" :key="rec.id" class="p-4 flex items-center justify-between gap-3">
          <div>
            <div class="font-semibold text-sm text-slate-900">{{ rec.business_date }}</div>
            <div class="text-xs text-slate-500 mt-0.5">
              In: <strong>{{ rec.check_in_local || '--:--' }}</strong>
              &middot; Out: <strong>{{ rec.check_out_local || '--:--' }}</strong>
              &middot; Worked: {{ formatMinutes(rec.worked_minutes) }}
            </div>
          </div>
          <div class="text-right space-y-1">
            <span
              :class="rec.is_late ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'"
              class="inline-block text-[11px] font-semibold px-2 py-0.5 rounded-full"
            >
              {{ rec.is_late ? `Late +${rec.late_minutes}m` : rec.arrival_status === 'wfh' ? 'WFH' : 'On Time' }}
            </span>
            <div class="text-[11px] text-slate-400">
              {{ rec.source }}<span v-if="rec.captures?.length"> &middot; {{ rec.captures.length }} photo(s)</span>
            </div>
          </div>
        </div>
      </div>

      <div v-if="meta.last_page > 1" class="p-3 bg-slate-50 border-t border-slate-100 flex items-center justify-between text-xs">
        <button
          type="button"
          :disabled="meta.current_page <= 1"
          @click="loadPage(meta.current_page - 1)"
          class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
        >
          Previous
        </button>
        <span class="text-slate-500">Page {{ meta.current_page }} of {{ meta.last_page }}</span>
        <button
          type="button"
          :disabled="meta.current_page >= meta.last_page"
          @click="loadPage(meta.current_page + 1)"
          class="px-3 py-1.5 rounded-lg border border-slate-200 bg-white disabled:opacity-40 cursor-pointer"
        >
          Next
        </button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue';
import { apiRequest } from '../api/client';

const loading = ref(true);
const errorMessage = ref('');
const records = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });

function formatMinutes(total) {
  const m = Math.max(0, Number(total) || 0);
  return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

async function loadPage(page = 1) {
  loading.value = true;
  errorMessage.value = '';
  try {
    const res = await apiRequest(`/attendance/history?page=${page}`);
    records.value = res.records || [];
    meta.value = res.meta || { current_page: 1, last_page: 1, total: 0 };
  } catch (err) {
    errorMessage.value = err?.message || 'Failed to load history.';
  } finally {
    loading.value = false;
  }
}

onMounted(() => loadPage(1));
</script>
