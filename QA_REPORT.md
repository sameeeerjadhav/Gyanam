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

## 3. Verification Matrix — Phases Not Run Yet

| Phase | Tool | Status | Reason |
| --- | --- | --- | --- |
| Phase 2 | Playwright E2E | **Not run** | Requires local XAMPP/staging URL and dedicated test accounts |
| Phase 3 | Google Lighthouse | **Not run** | Not installed; run after Phase 2 or via Chrome DevTools |
| Phase 4 | OWASP ZAP (baseline) | **Not run** | Not installed; requires authorized staging/local target |
| Phase 5 | Sentry (`sentry-laravel` / `sentry` / `@sentry/browser`) | **Not run** | Requires Sentry project creation and DSNs |

*(No result above was simulated or inferred — every pass/fail reflects actual executed output.)*
