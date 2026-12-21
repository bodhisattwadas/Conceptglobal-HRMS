<template>
  <div class="max-w-xl mx-auto p-4 sm:p-6 space-y-5">
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5">
      <div class="flex items-start justify-between gap-3">
        <div>
          <p class="text-xs uppercase tracking-wider text-slate-400 font-semibold">Employee Attendance</p>
          <h1 class="text-xl font-bold text-slate-900 mt-0.5">{{ employee?.name || profile?.user?.name }}</h1>
          <p class="text-sm text-slate-500">
            {{ employee?.company_name || 'Company' }}
            <span v-if="employee?.department_name"> &middot; {{ employee.department_name }}</span>
          </p>
        </div>
        <button
          type="button"
          @click="refresh"
          :disabled="refreshing"
          class="text-xs px-2.5 py-1.5 rounded-lg border border-slate-200 hover:bg-slate-50 text-slate-600 cursor-pointer"
        >
          {{ refreshing ? 'Refreshing...' : 'Refresh' }}
        </button>
      </div>

      <!-- Today status card -->
      <div v-if="today" class="mt-5 rounded-xl bg-slate-50 border border-slate-200 p-4 space-y-3">
        <div class="flex items-center justify-between">
          <span class="text-xs font-medium text-slate-500">Today ({{ today.business_date }})</span>
          <span :class="statusBadgeClass" class="text-xs font-semibold px-2.5 py-1 rounded-full">
            {{ statusLabel }}
          </span>
        </div>

        <div class="grid grid-cols-3 gap-2 text-center">
          <div class="bg-white rounded-lg p-2.5 border border-slate-100">
            <div class="text-[11px] text-slate-400">Check In</div>
            <div class="text-sm font-bold text-slate-800 mt-0.5">{{ today.check_in_local || '--:--' }}</div>
          </div>
          <div class="bg-white rounded-lg p-2.5 border border-slate-100">
            <div class="text-[11px] text-slate-400">Check Out</div>
            <div class="text-sm font-bold text-slate-800 mt-0.5">{{ today.check_out_local || '--:--' }}</div>
          </div>
          <div class="bg-white rounded-lg p-2.5 border border-slate-100">
            <div class="text-[11px] text-slate-400">Worked</div>
            <div class="text-sm font-bold text-slate-800 mt-0.5">{{ formatMinutes(today.worked_minutes) }}</div>
          </div>
        </div>

        <p class="text-xs text-slate-500">
          <span v-if="today.is_wfh_today" class="text-sky-700 font-medium">Work From Home day (late cutoff exempt).</span>
          <span v-else>Office on-time cutoff: <strong>10:30 AM</strong> ({{ today.timezone }}).</span>
        </p>
      </div>

      <!-- Primary Action -->
      <div class="mt-5 space-y-3">
        <router-link
          v-if="profile?.capabilities?.can_scan && !today?.checked_out"
          to="/employee/scan"
          class="flex items-center justify-center gap-2 w-full rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white font-semibold py-3.5 px-4 text-base shadow-sm transition"
        >
          <span>{{ today?.checked_in ? 'Scan QR to Check Out' : 'Scan QR to Check In' }}</span>
        </router-link>

        <div
          v-else-if="today?.checked_out"
          class="rounded-xl bg-emerald-50 border border-emerald-200 text-emerald-800 text-sm p-3.5 text-center font-medium"
        >
          Attendance for today is complete.
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-2.5">
          <router-link
            to="/employee/history"
            class="text-center rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 font-medium py-2.5 px-4 text-sm"
          >
            My Attendance History
          </router-link>
          <router-link
            v-if="profile?.capabilities?.can_operate_stations"
            to="/admin"
            class="text-center rounded-xl border border-[#7e57a3]/30 bg-[#7e57a3]/5 hover:bg-[#7e57a3]/10 text-[#6d4894] font-medium py-2.5 px-4 text-sm"
          >
            Open Admin QR Stations
          </router-link>
        </div>
      </div>
    </div>

    <div class="text-xs text-slate-500 bg-white rounded-xl border border-slate-200 p-4">
      Camera unavailable or having trouble scanning? You will not be automatically marked absent — please contact HR or submit a regularization request in the HRMS portal.
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue';
import { authState, loadProfile } from '../state/auth';

const refreshing = ref(false);
const profile = computed(() => authState.profile);
const employee = computed(() => authState.profile?.employee);
const today = computed(() => authState.profile?.today);

const statusLabel = computed(() => {
  if (!today.value) return 'Unavailable';
  if (today.value.checked_out) return 'Checked Out';
  if (today.value.checked_in) {
    return today.value.is_late ? `Checked In (Late +${today.value.late_minutes}m)` : 'Checked In';
  }
  return 'Not Checked In';
});

const statusBadgeClass = computed(() => {
  if (today.value?.checked_out) return 'bg-emerald-100 text-emerald-800';
  if (today.value?.checked_in) {
    return today.value.is_late ? 'bg-amber-100 text-amber-800' : 'bg-sky-100 text-sky-800';
  }
  return 'bg-slate-200 text-slate-700';
});

function formatMinutes(total) {
  const m = Math.max(0, Number(total) || 0);
  return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

async function refresh() {
  refreshing.value = true;
  try {
    await loadProfile({ force: true });
  } finally {
    refreshing.value = false;
  }
}

onMounted(() => {
  loadProfile({ force: true });
});
</script>
