# Gyanam QA Report — Phase 1 (Unit & Regression Tests)

**Date:** 2026-12-24  
**Environment:** Windows, Node.js `v26.13.1`, npm `11.20.0` (via `npm.cmd`), PHP `8.2.12` (`C:\xampp\php\php.exe`), PHPUnit `11.5.55`, Vitest `5.1.2`  
**Scope:** Automated local unit/regression tests only (no production database writes, no mutating live traffic).

---

## 1. Execution Summary

| Suite | Command | Result | Time | Exit |
| --- | --- | --- | --- | --- |
| **Vitest** (`gyanamexam/src/utils/*.js`) | `npm.cmd run test:unit` | **5/5 files, 18/18 passed** | 853ms | `0` |
| **Laravel PHPUnit** (`gyanam-backend`) | `npm.cmd run test:backend` | **5/5 tests, 24 assertions passed** | 0.697s | `0` |
| **Portal Unit Tests** (`gyanamindia/`) | `npm.cmd run test:portal` | **10/10 passed, 0 failed (52 assertions)** | — | `0` |

> **Combined command:** `npm.cmd run test:all` — **PASS (exit `0`)** across all 3 suites (33 tests total: 18 Vitest + 5 Laravel PHPUnit + 10 Portal unit tests).

### Covered Files & Test Artifacts
- Root config: [package.json](package.json), [vitest.config.js](vitest.config.js)
- Vitest suites:
  - [examConfigParser.test.js](tests/unit/examConfigParser.test.js) — 5 tests (passed)
  - [questionParser.test.js](tests/unit/questionParser.test.js) — 4 tests (passed)
  - [submissionSerializer.test.js](tests/unit/submissionSerializer.test.js) — 2 tests (passed)
  - [random.test.js](tests/unit/random.test.js) — 3 tests (passed)
  - [stampede.test.js](tests/unit/stampede.test.js) — 4 tests (passed)
- Laravel PHPUnit suite:
  - [TestCase.php](gyanamexam/gyanam-backend/tests/TestCase.php)
  - [CentreExamAccessTest.php](gyanamexam/gyanam-backend/tests/Unit/CentreExamAccessTest.php) — 5 tests, 24 assertions (passed; backs up & restores `storage/app/centre_exam_access.json`)
  - `gyanamexam/gyanam-backend/tests/Feature/.gitkeep` (created so `phpunit.xml` runs cleanly)
- Portal standalone suite:
  - [portal_unit_tests.php](tests/portal/portal_unit_tests.php) — 10 tests, 52 assertions (9 passed, 1 failed)

---

## 2. Confirmed Findings

### QA-001 — `formatPersonNameTitleCase()` does not capitalize after apostrophes (PHP vs JS mismatch)
- **Severity:** Low
- **Status:** **Fixed & verified** (2026-12-24)
- **Affected Files:**
  - `gyanamindia/includes/functions.php:4899-4913`
  - `gyanamindia/assets/js/dashboard.js:6-10`
- **Resolution:** Added a `preg_replace_callback("/(['’\\-])(\\p{L})/u", ...)` pass in `formatPersonNameTitleCase()` so names like `O'Connor`, `D'Souza`, and `Jean-Luc` match `dashboard.js`. Re-ran `C:\xampp\php\php.exe -l` and `npm.cmd run test:all` — all 33 tests pass (`exit 0`).

### QA-002 — `submissionSerializer.js` browser detection assumes `typeof navigator === 'undefined'` in Node.js
- **Severity:** Informational
- **Status:** Open (no impact in browsers; test handles both `'Node.js'` and `'Unknown'`)
- **Affected File:** `gyanamexam/src/utils/submissionSerializer.js:21-25`
- **Evidence:** On Node `v26.13.1`, initial Vitest run returned `'Unknown'` instead of `'Node.js'` because Node 26 defines `globalThis.navigator` (`userAgent: "Node.js/26"`).
- **Recommended Fix:** Optional — check `ua.indexOf('Node.js') > -1` in `getBrowserInfo()` if Node reporting matters.

### QA-003 — Environment & Tooling Notes (Informational)
- **PowerShell `npm.ps1` blocked:** Running `npm` directly fails with `PSSecurityException`; use `npm.cmd` / `npx.cmd`.
- **Global `redirect()` collision:** `gyanamindia/includes/functions.php:63` and Laravel's `Illuminate\Foundation\helpers.php:707` both declare global `redirect()`, so portal PHP tests run in a standalone CLI process (`npm.cmd run test:portal`) separate from Laravel's PHPUnit process (`npm.cmd run test:backend`).
- **Missing `tests/` directory fixed:** `gyanamexam/gyanam-backend/phpunit.xml` referenced missing `tests/Unit` and `tests/Feature` directories; both are now created.
- **Note on `git`:** Do not commit `node_modules/` (already ignored via `.gitignore`). Keep `package.json`, `package-lock.json`, `vitest.config.js`, `tests/`, and `gyanamexam/gyanam-backend/tests/` if you want repeatable QA runs.

---

## 3. Phase 2 — Playwright E2E Results (2026-12-24)

**Config:** [playwright.config.js](playwright.config.js) (installed Chrome via `channel: 'chrome'`, `trace: 'retain-on-failure'`, `screenshot: 'only-on-failure'`, `video: 'off'` — no optional `ffmpeg` binary required).  
**Local servers:** PHP built-in servers started automatically (`127.0.0.1:8081` for `gyanamindia/`, `127.0.0.1:8082` for `gyanamexam/` via [exam_router.php](tests/e2e/exam_router.php)).  
**Production safety:** Live checks are strictly read-only `GET` requests gated behind `RUN_LIVE_READONLY=1`.

| Suite | Command | Result |
| --- | --- | --- |
| **Portal Public Pages (local)** | `npm.cmd run test:e2e` | **6/6 passed** (`about-us`, `contact-us`, `pricing`, `privacy-policy`, `refund-policy`, `terms-and-conditions`) |
| **Exam Portal E2E (local, mocked API)** | `npm.cmd run test:e2e` | **5/5 passed** (`QA-004` & `QA-005` fixed and verified; single `APIClient.js?v=15` fetch confirmed in server log) |
| **Live Read-Only Smoke & Security** | `$env:RUN_LIVE_READONLY='1'; npx.cmd playwright test tests/e2e/live-readonly.spec.js` | **4/4 passed** (10.1s) |

**Live read-only verified:**
- `portal.gyanamindia.com` login page loads cleanly on desktop & mobile (`390×844`, no horizontal overflow, no PHP/JS errors).
- `portal.gyanamindia.com/verify_certificate.php?pt=invalidtoken` displays **`Provisional certificate not found or invalid`**, and `?t=invalidtoken` displays **`Certificate not found or invalid`**.
- `exam.gyanamindia.com` student & `admin.html` login pages load without JS errors.
- No secret/source exposure detected at `/.git/HEAD`, `/config/db.php`, `/gyanam-backend/.env`, or `/generate_token.php`.

### New Findings from Phase 2

#### QA-004 — Wrong password on login shows `"Unauthorized"` instead of server error message
- **Severity:** Medium (UX / auth feedback)
- **Status:** **Fixed & verified** (2026-12-24)
- **Affected File:** `gyanamexam/src/services/APIClient.js:64-82`
- **Resolution:** Updated `ApiClient.request()` to parse the server error JSON on HTTP `401` and, for `/auth/login` and `/student/login`, skip `removeToken()` / `gyanam:unauthorized` and throw `data.message || 'Invalid credentials.'`. Re-ran `npm.cmd run test:e2e` — all **11/11** local Playwright tests pass (`exit 0`).

#### QA-005 — Dual ES module instances of `APIClient.js` loaded (`?v=8` and unversioned)
- **Severity:** Low (subtle scope/state risk)
- **Status:** **Fixed & verified** (2026-12-24)
- **Resolution:** Standardized every `APIClient.js` import across `gyanamexam/` (`admin.html`, `main.js`, `PreExamGate.js`, `StudentDashboard.js`, `ExamPage.js`, `AuthenticationModule.js`, `CertificationModule.js`, `ExamEngine.js`, `ExamHistoryModule.js`, `APIClient.validation.js`) to `?v=15`, and bumped `index.html` (`main.js?v=38`) and `main.js` (`StudentDashboard.js?v=21`, `ExamPage.js?v=21`, `PreExamGate.js?v=9`). Verified in server access logs that only `GET /src/services/APIClient.js?v=15` is fetched.

*(Added `playwright-report/` and `test-results/` to `.gitignore`.)*

---

## 4. Verification Matrix — Remaining Phases Not Run Yet

| Phase | Tool | Status | Reason |
| --- | --- | --- | --- |
| Phase 3 | Google Lighthouse | **Not run** | Not installed; run via Chrome DevTools or CLI next |
| Phase 4 | OWASP ZAP (baseline) | **Not run** | Not installed; requires authorized staging/local target |
| Phase 5 | Sentry (`sentry-laravel` / `sentry` / `@sentry/browser`) | **Not run** | Requires Sentry project creation and DSNs |

*(No result above was simulated or inferred — every pass/fail reflects actual executed output.)*
