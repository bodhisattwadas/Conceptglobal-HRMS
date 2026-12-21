import { createRouter, createWebHashHistory } from 'vue-router';
import { authState, defaultHomePath, loadProfile } from '../state/auth';
import LoginPage from '../pages/LoginPage.vue';
import EmployeeDashboard from '../pages/EmployeeDashboard.vue';
import EmployeeScannerPage from '../pages/EmployeeScannerPage.vue';
import EmployeeCapturePage from '../pages/EmployeeCapturePage.vue';
import EmployeeReceiptPage from '../pages/EmployeeReceiptPage.vue';
import EmployeeHistoryPage from '../pages/EmployeeHistoryPage.vue';
import AdminDashboardPage from '../pages/AdminDashboardPage.vue';
import AdminKioskPage from '../pages/AdminKioskPage.vue';
import AdminAttendancePage from '../pages/AdminAttendancePage.vue';
import AdminSessionsPage from '../pages/AdminSessionsPage.vue';
import ProfilePage from '../pages/ProfilePage.vue';

const routes = [
  { path: '/', redirect: () => defaultHomePath(authState.profile) },
  { path: '/login', name: 'login', component: LoginPage, meta: { guestOnly: true } },
  { path: '/profile', name: 'profile', component: ProfilePage, meta: { auth: true } },
  { path: '/employee', name: 'employee.dashboard', component: EmployeeDashboard, meta: { auth: true } },
  { path: '/employee/scan', name: 'employee.scan', component: EmployeeScannerPage, meta: { auth: true } },
  { path: '/employee/capture', name: 'employee.capture', component: EmployeeCapturePage, meta: { auth: true } },
  { path: '/employee/receipt', name: 'employee.receipt', component: EmployeeReceiptPage, meta: { auth: true } },
  { path: '/employee/history', name: 'employee.history', component: EmployeeHistoryPage, meta: { auth: true } },
  { path: '/admin', name: 'admin.dashboard', component: AdminDashboardPage, meta: { auth: true, operator: true } },
  { path: '/admin/sessions', name: 'admin.sessions', component: AdminSessionsPage, meta: { auth: true, operator: true } },
  { path: '/admin/kiosk/:sessionId', name: 'admin.kiosk', component: AdminKioskPage, meta: { auth: true, operator: true, fullscreen: true } },
  { path: '/admin/attendance', name: 'admin.attendance', component: AdminAttendancePage, meta: { auth: true, hr: true } },
  { path: '/:pathMatch(.*)*', redirect: '/' },
];

const router = createRouter({
  history: createWebHashHistory(),
  routes,
});

router.beforeEach(async (to) => {
  const profile = await loadProfile();

  if (to.meta.guestOnly) {
    return profile ? defaultHomePath(profile) : true;
  }

  if (to.meta.auth && !profile) {
    return { name: 'login' };
  }

  if (to.meta.operator && !profile?.capabilities?.can_operate_stations) {
    return defaultHomePath(profile);
  }

  if (to.meta.hr && !profile?.capabilities?.can_view_captures) {
    return defaultHomePath(profile);
  }

  return true;
});

export default router;
