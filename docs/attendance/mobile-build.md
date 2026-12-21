# Mobile Packaging Guide (Phase 8 — Capacitor Android & iOS)

> **Status:** Web/PWA MVP, stateless native Bearer token API (`/api/attendance-app/v1/native/*`), strict `config/cors.php`, and `attendance-app/capacitor.config.json` are implemented and verified. Native Android/iOS binary compilation & store signing remain deferred until after Web/PWA acceptance on cPanel.

## 1. Prerequisites & Platform Constraints
- **Android (APK / AAB):** Can be built on **Windows** using Node 20+, JDK 17+, and Android Studio / Android SDK.
- **iOS (IPA / TestFlight / App Store):** Strictly requires **macOS + Xcode** (or a macOS CI runner such as GitHub Actions `macos-15` / Codemagic) plus an active Apple Developer Program account. Cannot be signed or compiled directly on Windows.
- **Native API Auth (Already Implemented):** Stateless multi-device Bearer tokens in `attendance_app_tokens` (`POST /api/attendance-app/v1/native/login` and `/logout`), completely isolated from `users.desktop_api_token_hash`, with `config/cors.php` locked to `ATTENDANCE_APP_NATIVE_ORIGINS` (`supports_credentials = false`). Store tokens in OS secure storage (`@capacitor-community/secure-storage`) on native devices.

## 2. Recommended Pinned Capacitor Setup (Inside `attendance-app/`)

```bash
cd attendance-app
npm install @capacitor/core@^7.0.0 @capacitor/android@^7.0.0 @capacitor/ios@^7.0.0 @capacitor/camera@^7.0.0
npm install -D @capacitor/cli@^7.0.0
npx cap init "HRMS Attendance" "com.conceptglobal.hrms.attendance" --web-dir ../public/attendance-app
```

Configure `attendance-app/capacitor.config.json` to bundle local web assets (never point a release build at a dev server URL) and set the production HTTPS API base URL via `.env.production` (`VITE_API_BASE_URL=https://attendance.yourdomain.com/api/attendance-app/v1`).

## 3. Permissions Policy
- **Android (`AndroidManifest.xml`):** Request `android.permission.CAMERA` only. Do **not** add microphone, location, or gallery write permissions; set `saveToGallery: false` in the native camera adapter.
- **iOS (`Info.plist`):** Add `NSCameraUsageDescription` explaining live QR scanning and attendance selfie capture. Do not request microphone or photo-library permissions unless required by a chosen plugin.

## 4. Build & Signing
- **Android Debug:** `npm run build && npx cap sync android && cd android && ./gradlew assembleDebug`
- **Android Release:** Sign AAB/APK using an owner-controlled keystore stored outside git (never commit `.jks` or passwords).
- **iOS:** Open `npx cap open ios` on macOS Xcode, configure Bundle ID, Team Signing, and archive for TestFlight / enterprise distribution only after owner approval.
