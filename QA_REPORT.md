# Gyanam QA Report — Phases 1–3 (Unit, E2E & Lighthouse)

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

## 4. Phase 3 — Google Lighthouse Audits (2026-12-24)

**Tool:** Lighthouse CLI `13.9.1` with Chrome (`C:\Program Files\Google\Chrome\Application\chrome.exe`, `--headless=new --no-sandbox`, sequential runs).  
**Mode:** Read-only `GET` audits against live public pages (no logins, no mutations).  
**Raw JSON Reports:** Saved locally in `lighthouse-reports/` (8 files: mobile & desktop for each target).

### Summary Scores & Core Web Vitals

| Page | Mode | Perf | A11y | BP | SEO | FCP | LCP | TBT | CLS | SI |
| --- | --- | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| `portal.gyanamindia.com/` | Mobile | **93** | **85** | 100 | 100 | 1.1 s | 2.4 s | 230 ms | 0 | 2.1 s |
| `portal.gyanamindia.com/` | Desktop | 100 | **85** | 100 | 100 | 0.3 s | 0.6 s | 0 ms | 0.001 | 0.5 s |
| `portal.gyanamindia.com/about-us` | Mobile | 99 | 95 | 100 | 91 | 1.6 s | 1.6 s | 0 ms | 0.033 | 1.6 s |
| `portal.gyanamindia.com/about-us` | Desktop | 100 | 95 | 100 | 91 | 0.5 s | 0.5 s | 0 ms | 0.045 | 0.5 s |
| `exam.gyanamindia.com/login` | Mobile | **83** | 100 | 100 | 92 | 2.0 s | **3.5 s** | 240 ms | 0.093 | 2.2 s |
| `exam.gyanamindia.com/login` | Desktop | 98 | 100 | 100 | 92 | 0.7 s | 0.8 s | 80 ms | 0 | 1.1 s |
| `exam.gyanamindia.com/admin.html` | Mobile | **70** | 95 | 100 | **83** | 1.0 s | **3.8 s** | **770 ms** | 0 | 1.7 s |
| `exam.gyanamindia.com/admin.html` | Desktop | 99 | 96 | 100 | **83** | 0.4 s | 1.0 s | 0 ms | 0.013 | 0.5 s |

> All 4 pages scored **100 on Best Practices** across both Mobile and Desktop.

### New Findings from Phase 3 (Open — Not Fixed Yet)

#### QA-006 — `exam.gyanamindia.com/robots.txt` serves SPA HTML instead of `robots.txt` (30 syntax errors)
- **Severity:** Medium (SEO / crawler hygiene)
- **Status:** **Fixed & verified locally** (2026-12-24; upload pending)
- **Resolution:** Added [robots.txt](gyanamexam/robots.txt) (`User-agent: *\nDisallow: /`). Verified locally: `GET /robots.txt` returns `HTTP 200`, `text/plain; charset=UTF-8`, Lighthouse `robots-txt` **PASS (`score=1`, 0 syntax errors)**. *(Note: `Disallow: /` intentionally keeps the private exam portal out of search engines, so Lighthouse flags `is-crawlable` and reports local `SEO: 66` on `admin.html` — change to `Allow: /` + `Disallow: /gyanam-backend/` only if you want the login page indexed.)*

#### QA-007 — `exam.gyanamindia.com/admin.html` mobile performance bottleneck (`Perf 70`, LCP `3.8 s`, TBT `770 ms`)
- **Severity:** Medium (Performance on mobile / low-end devices)
- **Status:** **Partially fixed & verified locally** (2026-12-24; upload pending)
- **Evidence (baseline live):**
  - Main-thread work: **2.5 s** (`Script Evaluation: 937 ms`, `Other: 770 ms`, `Style & Layout: 610 ms`).
  - Unused JS on login screen: `https://cdn.jsdelivr.net/npm/chart.js` (**25.3 KiB** unused of 27.9 KiB; 7-day cache lifetime) and `https://cdn.tailwindcss.com/` (**23.9 KiB** unused of 64.5 KiB on admin; **35.9 KiB** unused of 97.8 KiB on student login).
  - Unminified assets: `src/styles/main.css?v=23` (~3 KiB savings, also render-blocking ~160 ms), `src/modules/QuestionsModule.js?v=14` (~2.5 KiB savings).
- **Quick win applied:** Removed eager `chart.js` `<script>` from `gyanamexam/admin.html` and added lazy `ensureChartJs()` loader in `gyanamexam/src/modules/ResultsModule.js` (bumped to `?v=4`, with `isConnected` guards on chart canvases). Verified locally: `chart.js loaded on login: false`, TBT dropped `770 ms → 540 ms`. *(Remaining open: replacing Tailwind Play CDN with prebuilt CSS and minifying `main.css` / JS modules; note local `php -S` does not apply gzip/brotli, so local Perf/LCP scores are artificially lower than live Hostinger.)*

#### QA-008 — Oversized PNG logos on exam portal and `/about-us`
- **Severity:** Low (Performance / bandwidth)
- **Status:** Open
- **Evidence:**
  - `exam.gyanamindia.com/assets/giit_brand_logo.png?v=2`: `255×254` rendered at `102×101`, **~67 KiB** est. savings (69 KiB / 71 KiB).
  - `exam.gyanamindia.com/assets/giit_brand_logo_160.png?v=1`: `160×160` rendered at `102×102`, **~30 KiB** est. savings.
  - `portal.gyanamindia.com/assets/logo.png`: `827×327` rendered at `60×24` on `/about-us`, **~66 KiB** est. savings.
  - `portal.gyanamindia.com/assets/logo-480.webp?v=1`: `480×190` rendered at `175×69` on portal login, **~13 KiB** est. savings.
- **Recommended Fix:** Serve WebP/AVIF variants sized for 1x/2x rendered dimensions (e.g., `logo-120.webp` for `/about-us` header, `giit_brand_logo_204.webp` for exam headers).

#### QA-009 — Portal login accessibility issues (`A11y 85`)
- **Severity:** Low–Medium (Accessibility / WCAG)
- **Status:** **Fixed** (2026-12-24; PHP lint & syntax passed; re-audit live after upload because local MySQL is not running)
- **Affected Files:** `gyanamindia/index.php`, `gyanamindia/assets/css/login.css`, `gyanamindia/assets/js/login.js`
- **Resolution:**
  1. Added `role="tab"` and `aria-selected` on the 4 `.edu-dot` carousel buttons (and updated `login.js` to toggle `aria-selected` on slide change).
  2. Expanded `.edu-dot` hit targets to `24×24 px` (`28×24 px` active) with a `::before` pseudo-element keeping the sleek dot appearance.
  3. Darkened `.login-footer` to `#475569` (>7.5:1 contrast on `#ffffff`), removed `opacity:.85`, and underlined footer links.
  4. Changed `<div class="login-right">` to `<main class="login-right">`.

#### QA-010 — Minor contrast & link-distinguishability issues on exam admin & `/about-us`
- **Severity:** Low (Accessibility)
- **Status:** **Fixed & verified locally** (2026-12-24; upload pending)
- **Affected Files:** `gyanamexam/src/styles/main.css` (`?v=24`), `gyanamexam/admin.html`, `gyanamexam/index.html`, `gyanamindia/includes/public_legal_layout.php`
- **Resolution:** Lightened `.gap-footer-note` to `#a3b3c6` (~7.1:1 on `#0f2744`) and added underline + `#312e81` color to `.card p a, .card li a` in `public_legal_layout.php`. Local Lighthouse verification: **`A11y: 100`** on both `exam/admin.html` (`color-contrast=1`) and `portal/about-us.php` (`link-in-text-block=1`).

#### QA-011 — Missing `<meta name="description">` & render-blocking Google Fonts
- **Severity:** Informational (SEO / FCP)
- **Status:** **Fixed & verified locally** (2026-12-24; upload pending)
- **Affected Files:** `gyanamexam/admin.html`, `gyanamindia/includes/public_legal_layout.php`, `gyanamindia/about-us.php`
- **Resolution:** Added `<meta name="description">` to `admin.html` and default/explicit `$pageDescription` in `public_legal_layout.php` (covers all 6 public legal pages) + `about-us.php`; switched `Sora` Google Font to non-blocking `media="print" onload="this.media='all'"` with `<noscript>` fallback. Local Lighthouse verification on `portal/about-us.php`: **`Perf: 100`, `A11y: 100`, `BP: 100`, `SEO: 100`** (LCP `0.8 s`, `render-blocking-insight=1`, `meta-description=1`); `exam/admin.html`: `meta-description=1`.

#### QA-012 — Remaining duplicate `?v=` ES module imports on `admin.html`
- **Severity:** Informational
- **Status:** Open (same pattern as `QA-005`)
- **Evidence:** Local server log during `admin.html` audit showed both versioned and unversioned loads for `src/config.js` (`?v=3` & bare), `src/services/ModalService.js` (`?v=3` & bare), `src/modules/ExamFormModule.js` (`?v=8` & bare), and `src/modules/AssignBankModule.js` (`?v=1` & bare).
- **Recommended Fix:** Standardize those 4 module import query strings across `gyanamexam/src/` in a future cleanup pass.

*(Added `lighthouse-reports/` to `.gitignore`.)*

---

## 5. Verification Matrix — Remaining Phases Not Run Yet

| Phase | Tool | Status | Reason |
| --- | --- | --- | --- |
| Phase 3 | Google Lighthouse | **Complete** | 8/8 JSON reports saved in `lighthouse-reports/` (scores & findings above) |
| Phase 4 | OWASP ZAP (baseline) | **Not run** | Not installed; requires authorized staging/local target |
| Phase 5 | Sentry (`sentry-laravel` / `sentry` / `@sentry/browser`) | **Not run** | Requires Sentry project creation and DSNs |

*(No result above was simulated or inferred — every pass/fail and score reflects actual executed output.)*
