<template>
  <div class="max-w-md mx-auto p-4 sm:p-6">
    <div v-if="receipt" class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 text-center space-y-4">
      <div class="inline-flex items-center justify-center w-14 h-14 rounded-full bg-emerald-100 text-emerald-700 text-2xl font-bold">
        &#10003;
      </div>

      <div>
        <h1 class="text-xl font-bold text-slate-900">
          {{ receipt.mode === 'CHECK_OUT' ? 'Checked Out' : 'Checked In' }}
        </h1>
        <p class="text-sm text-slate-500 mt-0.5">Attendance recorded in HRMS</p>
      </div>

      <div class="rounded-xl bg-slate-50 border border-slate-200 p-4 text-left text-sm space-y-2">
        <div class="flex justify-between">
          <span class="text-slate-500">Station</span>
          <span class="font-semibold text-slate-800">{{ receipt.station_name }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-slate-500">Business Date</span>
          <span class="font-semibold text-slate-800">{{ receipt.business_date }}</span>
        </div>
        <div class="flex justify-between">
          <span class="text-slate-500">Effective Time</span>
          <span class="font-semibold text-slate-800">{{ receipt.effective_local }} ({{ receipt.timezone }})</span>
        </div>
        <div class="flex justify-between">
          <span class="text-slate-500">Arrival Status</span>
          <span
            :class="receipt.is_late ? 'text-amber-700 font-semibold' : 'text-emerald-700 font-semibold'"
          >
            {{ receipt.is_late ? `Late (+${receipt.late_minutes} min)` : receipt.arrival_status === 'wfh' ? 'WFH' : 'On Time' }}
          </span>
        </div>
        <div v-if="receipt.mode === 'CHECK_OUT'" class="flex justify-between">
          <span class="text-slate-500">Worked Hours</span>
          <span class="font-semibold text-slate-800">{{ formatMinutes(receipt.worked_minutes) }}</span>
        </div>
      </div>

      <div class="flex flex-col gap-2 pt-2">
        <router-link
          to="/employee"
          class="w-full rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white font-semibold py-2.5 text-sm"
        >
          Back to Dashboard
        </router-link>
        <router-link
          to="/employee/history"
          class="w-full rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 font-medium py-2.5 text-sm"
        >
          View Attendance History
        </router-link>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted } from 'vue';
import { useRouter } from 'vue-router';
import { captureState } from '../state/capture';

const router = useRouter();
const receipt = computed(() => captureState.receipt);

function formatMinutes(total) {
  const m = Math.max(0, Number(total) || 0);
  return `${String(Math.floor(m / 60)).padStart(2, '0')}:${String(m % 60).padStart(2, '0')}`;
}

onMounted(() => {
  if (!captureState.receipt) {
    router.replace('/employee');
  }
});
</script>
