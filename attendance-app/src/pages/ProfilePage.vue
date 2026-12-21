<template>
  <div class="max-w-xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm p-6 space-y-4">
      <div>
        <p class="text-xs uppercase tracking-wider text-slate-400 font-semibold">Account Profile</p>
        <h1 class="text-xl font-bold text-slate-900 mt-0.5">{{ profile?.user?.name }}</h1>
        <p class="text-sm text-slate-500">{{ profile?.user?.email }}</p>
      </div>

      <div class="rounded-xl bg-slate-50 border border-slate-200 p-4 text-sm space-y-2">
        <div class="flex justify-between">
          <span class="text-slate-500">Access Level</span>
          <span class="font-semibold text-slate-800">{{ profile?.user?.access_level === 'super_admin' ? 'HR / Super Admin' : 'Employee' }}</span>
        </div>
        <div v-if="employee" class="flex justify-between">
          <span class="text-slate-500">Company</span>
          <span class="font-semibold text-slate-800">{{ employee.company_name || '-' }}</span>
        </div>
        <div v-if="employee" class="flex justify-between">
          <span class="text-slate-500">Department</span>
          <span class="font-semibold text-slate-800">{{ employee.department_name || '-' }}</span>
        </div>
        <div v-if="employee?.badge_id" class="flex justify-between">
          <span class="text-slate-500">Badge ID</span>
          <span class="font-semibold text-slate-800">{{ employee.badge_id }}</span>
        </div>
      </div>

      <div class="space-y-1.5">
        <p class="text-xs font-semibold text-slate-500 uppercase tracking-wider">Permissions</p>
        <div class="flex flex-wrap gap-1.5 text-xs">
          <span v-if="caps.can_scan" class="px-2.5 py-1 rounded-full bg-emerald-100 text-emerald-800 font-medium">QR Check-In / Out</span>
          <span v-if="caps.can_operate_stations" class="px-2.5 py-1 rounded-full bg-purple-100 text-purple-800 font-medium">Station Operator</span>
          <span v-if="caps.can_manage_stations" class="px-2.5 py-1 rounded-full bg-indigo-100 text-indigo-800 font-medium">Manage Stations</span>
          <span v-if="caps.can_revoke_sessions" class="px-2.5 py-1 rounded-full bg-red-100 text-red-800 font-medium">Security Revoke</span>
          <span v-if="caps.can_view_captures" class="px-2.5 py-1 rounded-full bg-sky-100 text-sky-800 font-medium">Capture Review</span>
        </div>
      </div>

      <div class="pt-2 border-t border-slate-100 flex flex-wrap gap-2.5">
        <a
          href="/account/password"
          class="rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 text-xs font-semibold px-4 py-2.5"
        >
          Change Password in HRMS
        </a>
        <a
          href="/attendance/records"
          class="rounded-xl border border-slate-200 hover:bg-slate-50 text-slate-700 text-xs font-semibold px-4 py-2.5"
        >
          Open Main HRMS Portal
        </a>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue';
import { authState } from '../state/auth';

const profile = computed(() => authState.profile);
const employee = computed(() => authState.profile?.employee);
const caps = computed(() => authState.profile?.capabilities || {});
</script>
