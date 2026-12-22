<template>
  <div class="max-w-3xl mx-auto p-4 sm:p-6 space-y-5">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <div>
        <h1 class="text-xl font-bold text-slate-900">QR Attendance Stations</h1>
        <p class="text-xs text-slate-500">Start or resume a rotating QR kiosk session</p>
      </div>
      <div class="flex items-center gap-2">
        <router-link
          to="/admin/sessions"
          class="rounded-xl border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-sm font-medium px-3.5 py-2"
        >
          Session History
        </router-link>
        <button
          v-if="canManage"
          type="button"
          @click="showCreate = !showCreate"
          class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] text-white text-sm font-semibold px-4 py-2 cursor-pointer"
        >
          {{ showCreate ? 'Close Form' : '+ Add Station' }}
        </button>
      </div>
    </div>

    <!-- Today's Scoped Summary Counts -->
    <div v-if="todaySummary" class="grid grid-cols-2 sm:grid-cols-4 gap-3">
      <div class="bg-white rounded-xl border border-slate-200 p-3.5">
        <div class="text-xs text-slate-500">Checked In Today</div>
        <div class="text-xl font-bold text-slate-900 mt-1">{{ todaySummary.checked_in_today }}</div>
      </div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5">
        <div class="text-xs text-slate-500">Still Checked In</div>
        <div class="text-xl font-bold text-sky-700 mt-1">{{ todaySummary.open_today }}</div>
      </div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5">
        <div class="text-xs text-slate-500">Late Today</div>
        <div class="text-xl font-bold text-amber-700 mt-1">{{ todaySummary.late_today }}</div>
      </div>
      <div class="bg-white rounded-xl border border-slate-200 p-3.5">
        <div class="text-xs text-slate-500">Active Kiosks</div>
        <div class="text-xl font-bold text-emerald-700 mt-1">{{ todaySummary.active_sessions }}</div>
      </div>
    </div>

    <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3.5">
      {{ errorMessage }}
    </div>

    <!-- Simple inline station creator -->
    <form
      v-if="showCreate && canManage"
      @submit.prevent="createStation"
      class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-3"
    >
      <h2 class="font-semibold text-sm text-slate-900">New Attendance Station</h2>
      <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Station Name *</label>
          <input
            v-model.trim="newStation.name"
            required
            placeholder="Main Entrance"
            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
          />
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Location Label</label>
          <input
            v-model.trim="newStation.location_label"
            placeholder="Ground Floor Reception"
            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
          />
        </div>
        <div>
          <label class="block text-xs font-medium text-slate-600 mb-1">Station Code (Optional)</label>
          <input
            v-model.trim="newStation.code"
            placeholder="HQ-GATE-1"
            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm"
          />
        </div>
        <div v-if="companies.length > 0">
          <label class="block text-xs font-medium text-slate-600 mb-1">Company *</label>
          <select
            v-model="newStation.company_id"
            required
            class="w-full rounded-lg border border-slate-300 px-3 py-2 text-sm bg-white"
          >
            <option v-for="c in companies" :key="c.id" :value="c.id">{{ c.name }}</option>
          </select>
        </div>
      </div>

      <div class="flex justify-end gap-2 pt-1">
        <button
          type="submit"
          :disabled="creating"
          class="rounded-lg bg-[#7e57a3] hover:bg-[#6d4894] disabled:opacity-50 text-white text-sm font-semibold px-4 py-2 cursor-pointer"
        >
          {{ creating ? 'Saving...' : 'Create Station' }}
        </button>
      </div>
    </form>

    <!-- Station cards -->
    <div v-if="loading" class="bg-white rounded-2xl border border-slate-200 p-8 text-center text-sm text-slate-500">
      Loading stations...
    </div>
    <div v-else-if="stations.length === 0" class="bg-white rounded-2xl border border-slate-200 p-8 text-center text-sm text-slate-500">
      No stations configured yet. Click <strong>+ Add Station</strong> to create your first entrance QR station.
    </div>

    <div v-else class="grid grid-cols-1 gap-4">
      <div
        v-for="station in stations"
        :key="station.id"
        class="bg-white rounded-2xl border border-slate-200 shadow-sm p-5 space-y-4"
      >
        <div class="flex flex-wrap items-start justify-between gap-2">
          <div>
            <div class="flex items-center gap-2">
              <h2 class="text-base font-bold text-slate-900">{{ station.name }}</h2>
              <span
                :class="station.is_active ? 'bg-emerald-100 text-emerald-800' : 'bg-slate-200 text-slate-600'"
                class="text-[11px] font-semibold px-2 py-0.5 rounded-full"
              >
                {{ station.is_active ? 'Active' : 'Disabled' }}
              </span>
            </div>
            <p class="text-xs text-slate-500 mt-0.5">
              {{ station.company_name }}
              <span v-if="station.location_label"> &middot; {{ station.location_label }}</span>
              <span v-if="station.code"> &middot; {{ station.code }}</span>
            </p>
          </div>

          <button
            v-if="canManage"
            type="button"
            @click="toggleActive(station)"
            class="text-xs px-2.5 py-1 rounded-lg border border-slate-200 text-slate-600 hover:bg-slate-50 cursor-pointer"
          >
            {{ station.is_active ? 'Disable' : 'Enable' }}
          </button>
        </div>

        <!-- Existing live session OR single unified kiosk launcher -->
        <div v-if="station.active_session" class="rounded-xl bg-emerald-50 border border-emerald-200 p-3.5 flex flex-wrap items-center justify-between gap-3">
          <div class="text-xs text-emerald-900">
            <div class="font-bold">Live Session Running ({{ modeLabel(station.active_session.mode) }})</div>
            <div class="text-emerald-700 mt-0.5">QR Sequence #{{ station.active_session.sequence }}</div>
          </div>
          <router-link
            :to="`/admin/kiosk/${station.active_session.id}`"
            class="rounded-lg bg-emerald-700 hover:bg-emerald-800 text-white text-xs font-semibold px-4 py-2"
          >
            Open Attendance Kiosk
          </router-link>
        </div>

        <div v-else class="flex flex-wrap items-center gap-2.5">
          <button
            type="button"
            :disabled="!station.is_active || startingStationId === station.id"
            @click="startSession(station, 'AUTO')"
            class="rounded-xl bg-[#7e57a3] hover:bg-[#6d4894] disabled:opacity-40 text-white text-xs font-semibold px-5 py-2.5 cursor-pointer"
          >
            {{ startingStationId === station.id ? 'Starting...' : 'Start Attendance Kiosk' }}
          </button>
          <span class="text-xs text-slate-400">1st scan checks in, 2nd scan checks out automatically</span>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue';
import { useRouter } from 'vue-router';
import { apiRequest } from '../api/client';
import { authState } from '../state/auth';

const router = useRouter();
const loading = ref(true);
const errorMessage = ref('');
const stations = ref([]);
const companies = ref([]);
const todaySummary = ref(null);
const showCreate = ref(false);
const creating = ref(false);
const startingStationId = ref(null);

const canManage = computed(() => Boolean(authState.profile?.capabilities?.can_manage_stations));

const newStation = reactive({
  name: '',
  code: '',
  location_label: '',
  company_id: '',
});

function modeLabel(mode) {
  if (mode === 'AUTO') return 'Entry & Exit';
  if (mode === 'CHECK_OUT') return 'Check Out';
  return 'Check In';
}

async function loadStations() {
  loading.value = true;
  errorMessage.value = '';
  try {
    const [res, summary] = await Promise.all([
      apiRequest('/stations'),
      apiRequest('/admin/summary').catch(() => null),
    ]);
    stations.value = res.stations || [];
    companies.value = res.companies || [];
    todaySummary.value = summary;
    if (!newStation.company_id) {
      newStation.company_id = companies.value[0]?.id || authState.profile?.employee?.company_id || '';
    }
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to load stations.';
  } finally {
    loading.value = false;
  }
}

async function createStation() {
  creating.value = true;
  errorMessage.value = '';
  try {
    const payload = {
      name: newStation.name,
      code: newStation.code || null,
      location_label: newStation.location_label || null,
    };
    if (newStation.company_id) {
      payload.company_id = Number(newStation.company_id);
    }

    await apiRequest('/stations', {
      method: 'POST',
      body: payload,
    });
    newStation.name = '';
    newStation.code = '';
    newStation.location_label = '';
    showCreate.value = false;
    await loadStations();
  } catch (err) {
    errorMessage.value = err?.message || 'Could not create station.';
  } finally {
    creating.value = false;
  }
}

async function toggleActive(station) {
  errorMessage.value = '';
  try {
    await apiRequest(`/stations/${station.id}`, {
      method: 'PATCH',
      body: { is_active: !station.is_active },
    });
    await loadStations();
  } catch (err) {
    errorMessage.value = err?.message || 'Could not update station.';
  }
}

async function startSession(station, mode) {
  startingStationId.value = station.id;
  errorMessage.value = '';
  try {
    const res = await apiRequest(`/stations/${station.id}/sessions`, {
      method: 'POST',
      body: { mode },
    });
    router.push(`/admin/kiosk/${res.session_id}`);
  } catch (err) {
    if (err?.code === 'SESSION_ALREADY_ACTIVE' && err?.meta?.active_session_id) {
      router.push(`/admin/kiosk/${err.meta.active_session_id}`);
      return;
    }
    errorMessage.value = err?.message || 'Could not start session.';
  } finally {
    startingStationId.value = null;
  }
}

onMounted(loadStations);
</script>
