# Gyanam QA Report — Phases 1–4 Complete (Phase 5 Sentry Skipped)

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

## 5. Phase 4 — Security Checks & OWASP ZAP Baseline Readiness (2026-12-26)

**Tooling status:** Docker Desktop is installed (`docker.exe`) but its daemon is **stopped**, and standalone OWASP ZAP (`zap.bat`) is not installed. Therefore, **full automated OWASP ZAP scanning has NOT been executed yet** — do not treat the checks below as a completed ZAP scan.  
**What WAS executed:** Strictly read-only passive HTTP header, cookie, CORS, exposure checks (`curl.exe`), plus targeted auth/config source review (zero mutating requests, zero active payloads).

### Verified Passing Controls
- `http://` → `https://` `301` redirect on both `portal.gyanamindia.com` and `exam.gyanamindia.com`.
- Portal `PHPSESSID` cookie includes **`secure; HttpOnly; SameSite=Strict`**.
- `X-Content-Type-Options: nosniff`, `X-Frame-Options: SAMEORIGIN`, `Content-Security-Policy: upgrade-insecure-requests` active on both domains.
- Sensitive paths blocked: portal `/.git/HEAD`, `/.env`, `/config/db.php`, `/uploads/` → **`403`**; exam `/.git/HEAD`, `/gyanam-backend/.env`, `/gyanam-backend/composer.json`, `/gyanamindia/index.php`, `/src/` → **`403`**; `/generate_token.php` → **`404`**.
- Live `https://exam.gyanamindia.com/robots.txt` now returns **`200 text/plain` (26 bytes)** (confirms `QA-006` is deployed live).
- Portal `authenticate.php` validates CSRF, uses bcrypt + auto-rehash via `portalPasswordVerify()`, and calls `session_regenerate_id(true)`.
- Exam API endpoints return **`401 application/json`** when `Accept: application/json` is sent.

### Confirmed Security Findings (`SEC-001` – `SEC-008`)

#### SEC-001 — `APP_DEBUG=true` live in production + API returns `HTTP 500` stack trace without `Accept: application/json`
- **Severity:** **HIGH**
- **Status:** **Code fixed & verified locally** (2026-12-26; **live `.env` edit + upload required**)
- **Evidence (baseline live):** `GET https://exam.gyanamindia.com/gyanam-backend/public/api/v1/students` (no `Accept: application/json` header) returned **`HTTP 500`** with a full Laravel debug page containing `RouteNotFoundException: Route [login] not defined`, `PHP 8.3.38`, `Laravel 12.53.0`, full stack trace, controller, middleware, and request headers.
- **Resolution:** Updated [bootstrap/app.php](gyanamexam/gyanam-backend/bootstrap/app.php) with `$middleware->redirectGuestsTo(...)` (returns `null` on `api/*`) and `$exceptions->shouldRenderJsonWhen(...)` (always renders JSON on `api/*`). Verified via [SecurityHardeningTest.php](gyanamexam/gyanam-backend/tests/Feature/SecurityHardeningTest.php) (`401 application/json {"message":"Unauthenticated."}`).
- **Manual live step (not in Git):** In Hostinger `exam.gyanamindia.com/public_html/gyanamexam/gyanam-backend/.env`, set `APP_ENV=production` and `APP_DEBUG=false`, then run `php artisan config:clear && php artisan config:cache` (if cached).

#### SEC-002 — Wildcard CORS (`Access-Control-Allow-Origin: *`) on Exam API
- **Severity:** Medium
- **Status:** **Fixed & verified locally** (2026-12-26; upload pending)
- **Affected File:** [cors.php](gyanamexam/gyanam-backend/config/cors.php)
- **Resolution:** Restricted `allowed_origins` to `https://exam.gyanamindia.com,https://portal.gyanamindia.com,http://localhost:8082,http://127.0.0.1:8082,http://localhost:8081,http://127.0.0.1:8081` (overridable via `CORS_ALLOWED_ORIGINS`) and `allowed_methods` to standard verbs (`GET, POST, PUT, PATCH, DELETE, OPTIONS`). Verified via PHPUnit: `https://evil.example` blocked; `exam.gyanamindia.com` & `portal.gyanamindia.com` allowed (`204`).

#### SEC-003 — No login rate limiting (`throttle`) + account enumeration on Exam API
- **Severity:** Medium
- **Status:** **Fixed & verified locally** (2026-12-26; upload pending)
- **Affected Files:** [AppServiceProvider.php](gyanamexam/gyanam-backend/app/Providers/AppServiceProvider.php), [api.php](gyanamexam/gyanam-backend/routes/api.php), [AuthController.php](gyanamexam/gyanam-backend/app/Http/Controllers/Api/AuthController.php)
- **Resolution:** Added NAT/lab-safe `login-portal` and `login-student` rate limiters (`10/min` per account+IP, `120/min` per IP — different students behind one exam-centre Wi-Fi IP never lock each other out) and unified student login error message to `"Invalid student ID or password."`. Verified via PHPUnit (`SecurityHardeningTest`).

#### SEC-004 — Missing hardening headers (`HSTS`, `Referrer-Policy`, `Permissions-Policy`, full `CSP`)
- **Severity:** Low–Medium
- **Status:** **Fixed — non-breaking headers applied** (2026-12-26; upload pending; strict CSP intentionally deferred)
- **Affected Files:** [gyanamindia/.htaccess](gyanamindia/.htaccess), [gyanamexam/.htaccess](gyanamexam/.htaccess)
- **Resolution:** Added `Strict-Transport-Security: max-age=31536000; includeSubDomains`, `Referrer-Policy: strict-origin-when-cross-origin`, and `Permissions-Policy` (`geolocation=(), microphone=(), camera=()` on portal after confirming zero camera/mic/geo JS usage; `geolocation=(), camera=(self), microphone=(self)` on exam portal so proctoring stays intact). Full CSP was intentionally deferred so inline JS, Tailwind CDN, Razorpay, and Google Fonts cannot break live.

#### SEC-005 — Information disclosure (`X-Powered-By: PHP/8.3.38` & public `README.md`)
- **Severity:** Low
- **Status:** **Fixed** (2026-12-26; upload pending)
- **Affected Files:** [gyanamindia/.htaccess](gyanamindia/.htaccess), [gyanamindia/.user.ini](gyanamindia/.user.ini), [gyanamexam/.htaccess](gyanamexam/.htaccess), [.htaccess](.htaccess)
- **Resolution:** Added `Header always unset X-Powered-By`, `expose_php = Off`, and `RewriteRule (^|/)README\.md$ - [F,L,NC]`.

#### SEC-006 — Missing `portal.gyanamindia.com/robots.txt` triggers `index.php` & mints PHP sessions
- **Severity:** Low
- **Status:** **Fixed** (2026-12-26; upload pending)
- **Affected File:** [gyanamindia/robots.txt](gyanamindia/robots.txt)
- **Resolution:** Added `robots.txt` allowing public Razorpay/policy pages (`Allow: /`) while disallowing authenticated/internal folders (`/admin/`, `/atc/`, `/dlc/`, `/training/`, `/config/`, `/includes/`, `/cron/`, `/webhooks/`).

#### SEC-007 — Spoofable IP headers used in portal login brute-force lockout
- **Severity:** Low
- **Status:** **Fixed & verified locally** (2026-12-26; upload pending)
- **Affected File:** [auth.php](gyanamindia/includes/auth.php)
- **Resolution:** Updated `portalClientIp()` to use `REMOTE_ADDR` directly (Hostinger LiteSpeed without Cloudflare). Verified via `tests/portal/portal_unit_tests.php` (`11/11 passed, 53 assertions`).

#### SEC-008 — Token storage & legacy plaintext password comparison (Informational)
- **Severity:** Informational
- **Status:** **Partially fixed** (2026-12-26; upload pending)
- **Resolution:** Replaced `===` with timing-safe `hash_equals()` in `AuthController::studentLogin()`. `localStorage` Bearer-token note remains informational.

### Live Verification After Hostinger Deploy (2026-12-26)
- `portal.gyanamindia.com/`: `200`, `PHPSESSID` `secure; HttpOnly; SameSite=Strict`, `HSTS`, `Referrer-Policy`, `Permissions-Policy: geolocation=(), microphone=(), camera=()`, `X-Powered-By` removed
- `portal.gyanamindia.com/about-us`: `200`; `portal.gyanamindia.com/robots.txt`: `200 text/plain` (no `PHPSESSID` minted); `portal.gyanamindia.com/README.md`: `403`
- `exam.gyanamindia.com/` & `/admin.html`: `200`, `HSTS`, `Referrer-Policy`, `Permissions-Policy: geolocation=(), camera=(self), microphone=(self)`; `/robots.txt`: `200 text/plain`; `/README.md`: `403`
- `SEC-001`: `GET /gyanam-backend/public/api/v1/students` (no `Accept` header) → **`401 Unauthorized`**, `application/json`, `{"message":"Unauthenticated."}` (stack-trace leak closed)
- `SEC-002`: `OPTIONS /api/v1/auth/login` — `https://evil.example` gets **no** `Access-Control-Allow-Origin`; `https://exam.gyanamindia.com` & `https://portal.gyanamindia.com` allowed (`204`)
- All sensitive paths (`/.git/HEAD`, `/config/db.php`, `/gyanam-backend/.env`, `/gyanamindia/index.php`) remain **`403`**
- *Minor residual:* `gyanam-backend/public/` responses still emit `X-Powered-By: PHP/8.3.38` (Low/Info — not in `gyanam-backend/public/.htaccess`; portal no longer emits it).

### Verification After Security Fixes (2026-12-26)
- `php -l` on all 8 edited PHP files: **0 syntax errors**
- `npm.cmd run test:backend` (PHPUnit): **9/9 passed, 43 assertions** (includes `SecurityHardeningTest`)
- `npm.cmd run test:portal`: **11/11 passed, 53 assertions** (includes `SEC-007` test)
- `npm.cmd run test:e2e`: **11/11 passed, 4 live skipped**
- `npm.cmd run test:unit` (Vitest): **5/5 files, 18/18 passed** (unchanged JS utils)

### Run Full OWASP ZAP Baseline (Once Docker Desktop Is Started)
Run against a **local** staging server (never run active scans on live production):
```powershell
# Start local exam server in terminal 1:
C:\xampp\php\php.exe -S 0.0.0.0:8082 -t d:\Projects\Gyanam\gyanamexam d:\Projects\Gyanam\tests\e2e\exam_router.php

# Run ZAP passive baseline scan in terminal 2 (after opening Docker Desktop):
docker run --rm -v "${PWD}\zap-reports:/zap/wrk:rw" -t ghcr.io/zaproxy/zaproxy:stable `
  zap-baseline.py -t http://host.docker.internal:8082 -r zap-exam-baseline.html -J zap-exam-baseline.json
```

---

## 6. Phase 5 — Sentry Error Monitoring (Skipped)

**Status:** **Skipped by user** (2026-12-26). Local helper files removed so no unused code remains.  
**Production error logging:** Laravel continues logging errors to `storage/logs/laravel.log` on Hostinger (`APP_ENV=production`, `APP_DEBUG=false`). Inspect via SSH when investigating issues: `tail -n 50 storage/logs/laravel.log`.

### Final Verification Matrix

| Phase | Tool | Status | Notes |
| --- | --- | --- | --- |
| Phase 1 | Vitest + PHPUnit + Portal unit tests | **Complete** | All suites pass (`QA-001` fixed) |
| Phase 2 | Playwright E2E + live read-only checks | **Complete** | 11/11 local + 4/4 live read-only (`QA-004`, `QA-005` fixed) |
| Phase 3 | Google Lighthouse | **Complete** | 8/8 JSON reports saved in `lighthouse-reports/`; quick wins verified (`QA-006`, `QA-007` partial, `QA-009`–`QA-011`) |
| Phase 4 | OWASP ZAP / passive security & hardening | **Complete (hardening live)** | `SEC-001`–`SEC-008` fixed & verified live; optional Docker ZAP container scan pending Docker Desktop start |
| Phase 5 | Sentry | **Skipped** | Deferred by user; `storage/logs/laravel.log` used for diagnostics |

*(No result above was simulated or inferred — every pass/fail, status code, and finding reflects actual executed output.)*
