<template>
  <div class="max-w-4xl mx-auto p-4 sm:p-6 space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h1 class="text-xl font-bold text-slate-900">Attendance &amp; Capture Review</h1>
        <p class="text-xs text-slate-500">Scoped HRMS attendance records with private selfie verification</p>
      </div>
      <router-link to="/admin" class="text-sm text-[#7e57a3] font-medium">Stations</router-link>
    </div>

    <!-- Filters -->
    <form @submit.prevent="loadPage(1)" class="bg-white rounded-2xl border border-slate-200 p-4 flex flex-wrap items-end gap-3">
      <div>
        <label class="block text-xs font-medium text-slate-600 mb-1">Month</label>
        <input v-model="month" type="month" class="rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
      </div>
      <div class="flex-1 min-w-[180px]">
        <label class="block text-xs font-medium text-slate-600 mb-1">Search Employee</label>
        <input v-model.trim="search" type="text" placeholder="Name or badge ID" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
      </div>
      <button type="submit" class="rounded-lg bg-[#7e57a3] hover:bg-[#6d4894] text-white text-sm font-semibold px-4 py-1.5 cursor-pointer">
        Filter
      </button>
    </form>

    <div v-if="errorMessage" class="rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm p-3">
      {{ errorMessage }}
    </div>

    <div class="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-x-auto">
      <div v-if="loading" class="p-8 text-center text-sm text-slate-500">Loading records...</div>
      <div v-else-if="records.length === 0" class="p-8 text-center text-sm text-slate-500">No attendance records match your filter.</div>

      <table v-else class="w-full text-left text-sm">
        <thead class="bg-slate-50 border-b border-slate-200 text-xs text-slate-500">
          <tr>
            <th class="py-2.5 px-4">Date</th>
            <th class="py-2.5 px-4">Employee</th>
            <th class="py-2.5 px-4">In / Out</th>
            <th class="py-2.5 px-4">Status</th>
            <th class="py-2.5 px-4">Photos</th>
            <th v-if="isSuperAdmin" class="py-2.5 px-4 text-right">Action</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="rec in records" :key="rec.id" class="hover:bg-slate-50/70">
            <td class="py-3 px-4 whitespace-nowrap font-medium">{{ rec.business_date }}</td>
            <td class="py-3 px-4">
              <div class="font-semibold text-slate-900">{{ rec.employee?.name }}</div>
              <div class="text-xs text-slate-400">{{ rec.employee?.company }} &middot; {{ rec.employee?.department || '-' }}</div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap text-xs">
              <div>In: <strong>{{ rec.check_in_local || '--:--' }}</strong></div>
              <div>Out: <strong>{{ rec.check_out_local || '--:--' }}</strong></div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap">
              <span
                :class="rec.is_late ? 'bg-amber-100 text-amber-800' : 'bg-emerald-100 text-emerald-800'"
                class="text-[11px] font-semibold px-2 py-0.5 rounded-full"
              >
                {{ rec.is_late ? `Late +${rec.late_minutes}m` : rec.arrival_status === 'wfh' ? 'WFH' : 'On Time' }}
              </span>
              <div class="text-[11px] text-slate-400 mt-0.5">{{ rec.source }}</div>
            </td>
            <td class="py-3 px-4 whitespace-nowrap">
              <div class="flex flex-wrap gap-1.5">
                <button
                  v-for="cap in rec.captures"
                  :key="cap.id"
                  type="button"
                  :disabled="!cap.photo_url"
                  @click="openPhoto(rec, cap)"
                  class="text-xs px-2.5 py-1 rounded-lg border border-slate-200 hover:bg-slate-100 disabled:opacity-40 cursor-pointer"
                >
                  {{ cap.punch_type === 'CHECK_OUT' ? 'Out Photo' : 'In Photo' }}
                </button>
                <span v-if="!rec.captures?.length" class="text-xs text-slate-400">—</span>
              </div>
            </td>
            <td v-if="isSuperAdmin" class="py-3 px-4 whitespace-nowrap text-right">
              <div class="inline-flex items-center gap-1.5">
                <button
                  type="button"
                  @click="openEdit(rec)"
                  class="text-xs px-2.5 py-1 rounded-lg border border-slate-300 text-slate-700 hover:bg-slate-100 cursor-pointer"
                >
                  Edit
                </button>
                <button
                  type="button"
                  :disabled="deletingId === rec.id"
                  @click="deleteRecord(rec)"
                  class="text-xs px-2.5 py-1 rounded-lg border border-red-200 text-red-700 hover:bg-red-50 disabled:opacity-40 cursor-pointer"
                >
                  {{ deletingId === rec.id ? 'Deleting...' : 'Delete' }}
                </button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>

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

    <!-- Edit Attendance Record Modal (Super Admin) -->
    <div
      v-if="editModal"
      class="fixed inset-0 z-50 bg-black/65 flex items-center justify-center p-4"
      @click.self="closeEdit"
    >
      <form @submit.prevent="saveEdit" class="bg-white rounded-2xl max-w-md w-full overflow-hidden shadow-xl">
        <div class="px-5 py-3.5 border-b border-slate-200 flex items-center justify-between">
          <div>
            <div class="font-bold text-sm text-slate-900">Edit Attendance Record</div>
            <div class="text-xs text-slate-500">{{ editModal.employeeName }}</div>
          </div>
          <button type="button" @click="closeEdit" class="text-sm font-semibold text-slate-500 hover:text-slate-900 cursor-pointer">
            Close
          </button>
        </div>

        <div class="p-5 space-y-3.5">
          <div v-if="editError" class="rounded-lg bg-red-50 border border-red-200 text-red-700 text-xs px-3 py-2">
            {{ editError }}
          </div>

          <div class="grid grid-cols-2 gap-3">
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Date *</label>
              <input v-model="editForm.attendance_date" type="date" required class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Work Mode *</label>
              <select v-model="editForm.work_mode" required class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm bg-white">
                <option value="office">Office</option>
                <option value="wfh">WFH</option>
              </select>
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Check In *</label>
              <input v-model="editForm.check_in_at" type="time" required class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
            </div>
            <div>
              <label class="block text-xs font-medium text-slate-600 mb-1">Check Out</label>
              <input v-model="editForm.check_out_at" type="time" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm" />
            </div>
          </div>

          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Status</label>
            <select v-model="editForm.status" class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm bg-white">
              <option value="open">Open</option>
              <option value="closed">Closed</option>
              <option value="regularized">Regularized (Late Exempt)</option>
              <option value="cancelled">Cancelled</option>
            </select>
          </div>

          <div>
            <label class="block text-xs font-medium text-slate-600 mb-1">Edit Reason (Optional)</label>
            <input
              v-model.trim="editForm.reason"
              type="text"
              maxlength="255"
              placeholder="e.g. Forgot punch out"
              class="w-full rounded-lg border border-slate-300 px-3 py-1.5 text-sm"
            />
          </div>
        </div>

        <div class="px-5 py-3 bg-slate-50 border-t border-slate-200 flex justify-end gap-2">
          <button
            type="button"
            @click="closeEdit"
            class="rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-700 text-xs font-semibold px-3.5 py-2 cursor-pointer"
          >
            Cancel
          </button>
          <button
            type="submit"
            :disabled="savingEdit"
            class="rounded-lg bg-[#7e57a3] hover:bg-[#6d4894] disabled:opacity-50 text-white text-xs font-semibold px-4 py-2 cursor-pointer"
          >
            {{ savingEdit ? 'Saving...' : 'Save Changes' }}
          </button>
        </div>
      </form>
    </div>

    <!-- Private Photo Review Modal -->
    <div
      v-if="modalPhoto"
      class="fixed inset-0 z-50 bg-black/75 flex items-center justify-center p-4"
      @click.self="closePhoto"
    >
      <div class="bg-white rounded-2xl max-w-md w-full overflow-hidden shadow-xl">
        <div class="px-4 py-3 border-b border-slate-200 flex items-center justify-between">
          <div>
            <div class="font-semibold text-sm text-slate-900">{{ modalPhoto.employeeName }}</div>
            <div class="text-xs text-slate-500">{{ modalPhoto.date }} &middot; {{ modalPhoto.punchType }}</div>
          </div>
          <button type="button" @click="closePhoto" class="text-sm font-semibold text-slate-500 hover:text-slate-900 cursor-pointer">
            Close
          </button>
        </div>
        <div class="p-4 bg-slate-100 flex items-center justify-center min-h-[260px]">
          <img
            v-if="modalPhoto.blobUrl"
            :src="modalPhoto.blobUrl"
            alt="Employee attendance capture"
            class="max-h-[60vh] rounded-xl shadow"
          />
          <p v-else class="text-sm text-slate-500">{{ modalPhoto.error || 'Loading private photo...' }}</p>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import { apiRequest } from '../api/client';
import { authState } from '../state/auth';

const now = new Date();
const month = ref(`${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}`);
const search = ref('');
const loading = ref(true);
const errorMessage = ref('');
const records = ref([]);
const meta = ref({ current_page: 1, last_page: 1, total: 0 });
const modalPhoto = ref(null);
const deletingId = ref(null);
const editModal = ref(null);
const savingEdit = ref(false);
const editError = ref('');
const editForm = reactive({
  attendance_date: '',
  check_in_at: '',
  check_out_at: '',
  work_mode: 'office',
  status: 'open',
  reason: '',
});

const isSuperAdmin = computed(() => authState.profile?.user?.access_level === 'super_admin');

async function loadPage(page = 1) {
  loading.value = true;
  errorMessage.value = '';
  try {
    const params = new URLSearchParams({ page: String(page) });
    if (month.value) params.set('month', month.value);
    if (search.value) params.set('search', search.value);
    const res = await apiRequest(`/admin/attendance?${params.toString()}`);
    records.value = res.records || [];
    meta.value = res.meta || { current_page: 1, last_page: 1, total: 0 };
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to load attendance records.';
  } finally {
    loading.value = false;
  }
}

async function openPhoto(rec, cap) {
  closePhoto();
  modalPhoto.value = {
    employeeName: rec.employee?.name || 'Employee',
    date: rec.business_date,
    punchType: cap.punch_type,
    blobUrl: '',
    error: '',
  };

  try {
    const response = await fetch(cap.photo_url, {
      credentials: 'same-origin',
      cache: 'no-store',
    });
    if (!response.ok) {
      throw new Error('Photo could not be loaded (unauthorized or purged).');
    }
    const blob = await response.blob();
    if (modalPhoto.value) {
      modalPhoto.value.blobUrl = URL.createObjectURL(blob);
    }
  } catch (err) {
    if (modalPhoto.value) {
      modalPhoto.value.error = err?.message || 'Failed to load photo.';
    }
  }
}

function closePhoto() {
  if (modalPhoto.value?.blobUrl) {
    URL.revokeObjectURL(modalPhoto.value.blobUrl);
  }
  modalPhoto.value = null;
}

function openEdit(rec) {
  editError.value = '';
  editModal.value = {
    id: rec.id,
    employeeName: rec.employee?.name || 'Employee',
  };
  editForm.attendance_date = rec.business_date || '';
  editForm.check_in_at = rec.check_in_local || '';
  editForm.check_out_at = rec.check_out_local || '';
  editForm.work_mode = rec.work_mode || 'office';
  editForm.status = rec.status || 'open';
  editForm.reason = '';
}

function closeEdit() {
  editModal.value = null;
  editError.value = '';
}

async function saveEdit() {
  if (!editModal.value || savingEdit.value) return;
  savingEdit.value = true;
  editError.value = '';
  try {
    await apiRequest(`/admin/attendance/${editModal.value.id}`, {
      method: 'PATCH',
      body: {
        attendance_date: editForm.attendance_date,
        check_in_at: editForm.check_in_at,
        check_out_at: editForm.check_out_at || null,
        work_mode: editForm.work_mode,
        status: editForm.status,
        reason: editForm.reason || null,
      },
    });
    closeEdit();
    await loadPage(meta.value.current_page || 1);
  } catch (err) {
    editError.value = err?.message || 'Unable to update attendance record.';
  } finally {
    savingEdit.value = false;
  }
}

async function deleteRecord(rec) {
  const name = rec.employee?.name || 'this employee';
  if (!window.confirm(`Delete attendance record for ${name} on ${rec.business_date} (including any captured photos)?`)) {
    return;
  }

  deletingId.value = rec.id;
  errorMessage.value = '';
  try {
    await apiRequest(`/admin/attendance/${rec.id}`, { method: 'DELETE' });
    await loadPage(meta.value.current_page || 1);
  } catch (err) {
    errorMessage.value = err?.message || 'Unable to delete attendance record.';
  } finally {
    deletingId.value = null;
  }
}

onMounted(() => loadPage(1));
onBeforeUnmount(closePhoto);
</script>
