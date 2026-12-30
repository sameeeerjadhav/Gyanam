# Security Audit Backlog (Future Fixes)

Recorded: **2026-12-30**
Status: **Pending** (read-only audit complete; **no files modified yet**).
Deployment note: **Do NOT upload this `.md` file to Hostinger.** When fixing code, deploy via Hostinger File Manager **Upload → File** (never copy-paste in browser editor), keep `APP_ENV=production` and `APP_DEBUG=false`, and include `[skip ci]` in git commits.

---

## Batch 1 — Critical Portal Uploads, IDOR & Profile XSS

- [ ] **Add `gyanamindia/uploads/.htaccess`** to block PHP execution inside web-accessible uploads (`uploads/training_videos/.htaccess` exists, root `uploads/` does not).
  - Deny `\.(php|phtml|phar|php\d)$` and disable PHP engine where supported.
- [ ] **Harden unrestricted file uploads (potential RCE):**
  - [ ] `gyanamindia/atc/dispatches.php:91-97` (`action=file_complaint`, `complaint_photo`): add `finfo(FILEINFO_MIME_TYPE)` + `getimagesize()`, strict MIME allowlist, size limit, server-side extension from MIME map, random filename.
  - [ ] `gyanamindia/atc/hall_tickets.php:238-250` (`ajax_upload_photo`): stop trusting client `$_FILES['photo']['type']` and raw extension; validate real bytes with `finfo` + `getimagesize()`, add size limit, random filename.
- [ ] **Harden other unsafe image uploads (MEDIUM):**
  - [ ] `gyanamindia/atc/view_admission_page.php:95-115`: validate real MIME via `finfo` + `getimagesize()`, verify `$admId` belongs to `$atcId` **before** moving file to disk, sanitize filename.
  - [ ] `gyanamindia/atc/students.php:88-98` (`update_student`) & `:270-280` (`direct_update`): add `finfo` + `getimagesize()` + size limit; sanitize `$baseRow['roll_no']` filename (avoid path characters).
  - [ ] `gyanamindia/atc/new_admission.php:186-195, 341-350`: add `finfo` + `getimagesize()` + size limit.
- [ ] **Fix `gyanamindia/update_profile.php` (CSRF + `.svg` XSS):**
  - [ ] Add `requireValidCsrf()` on `update_profile` (`:51`), `change_password` (`:78`), `update_mail_settings` (`:124`, Admin SMTP hijack!), and `upload_logo` (`:189`).
  - [ ] Remove `'svg'` from allowed logo extensions (`:231`) or sanitize + serve with safe headers, and validate via `finfo` + `getimagesize()`.
  - [ ] Add `csrfField()` to `atc/profile.php`, `dlc/profile.php`, and `admin/profile.php`.
- [ ] **Fix Cross-DLC & Cross-ATC IDORs:**
  - [ ] `gyanamindia/dlc/atc_centers.php:29-61` (`create_user`) & `:63-72` (`get_atc_user`): verify `SELECT id FROM atc_centers WHERE id = ? AND dlc_id = ?`; return `403` otherwise.
  - [ ] `gyanamindia/atc/provisional_certificate.php:269, 325-330, 413, 441-443`: enforce `atc.dlc_id = (int)$_SESSION['dlc_id']` for `DLC Office` role (and confirm whether HO share / 30-day window should apply to DLC).
  - [ ] `gyanamindia/dlc/dispatches.php:23-42` (`forward`): verify target `$_POST['atc_id']` belongs to `$dlcId` and require `$stmt->rowCount() > 0` before inserting `dispatch_history`.
  - [ ] `gyanamindia/dlc/dispatches.php:61-69` (`get`): return `404` before querying `dispatch_history` when the `dlc_id`-scoped dispatch lookup is empty.
  - [ ] `gyanamindia/atc/students.php:142-165` (`submit_change_request`): verify `admissions.atc_id = $atcId` before inserting `change_requests`.
  - [ ] `gyanamindia/atc/completion_hall_ticket.php:25-42` (`schedule_exam`): verify `admissions.atc_id = $atcId` before writing `exam_schedules`.
  - [ ] `gyanamindia/atc/fees.php:264-279` (`add_remark`): verify `admissions.atc_id = $atcId` before inserting `student_remarks`.
- [ ] **Fix Admin certificate/marksheet generator role & DLC scoping:**
  - [ ] `gyanamindia/admin/generate_auth_certificate.php:14, 32-35`: verify `$atc['dlc_id'] === $_SESSION['dlc_id']` for `DLC Office`.
  - [ ] `gyanamindia/admin/generate_course_certificate.php:25`, `generate_course_print_pack.php:14`, `generate_marksheet.php:17`: change `'DLC'` → `'DLC Office'` and scope student queries to `dlc_id` when role is `DLC Office`.

---

## Batch 2 — Critical Exam Backend API Access Control (`gyanamexam/gyanam-backend/`)

- [ ] **`StudentController.php:24-75, 78-81, 83-116, 130-134, 136-171, 173-177, 191-216` (`routes/api.php:51-54`):**
  - Enforce `$user->isAdmin() || ($user->centre_id && $student->centre_name === $user->centre_id)` on `store`, `show`, `update`, `destroy`, `importCsv`, `history`, `bulkUpdate`.
  - Force `centre_name = $user->centre_id` on create/import for non-admins; block `firstOrNew(['identifier' => ...])` from overwriting another centre's student; restrict destructive deletes & password resets; revoke tokens on password change.
- [ ] **`ExamConfigController.php:18-30, 32-75, 206-209, 211-286, 288-292, 294-301` (`routes/api.php:45-46`):**
  - Gate `index`, `store`, `show`, `update`, `destroy`, `toggleActive` behind `EnsureAdmin` middleware (or `authorizeAdmin()`), matching `bulkFromBanks()`.
- [ ] **`QuestionBankController.php:174-183, 185-189, 284-311, 313-331, 333-338, 345-364, 372-442, 568-577`:**
  - Separate read/export authorization from write/delete authorization. Block non-admins from modifying/importing/bulk-deleting questions or deleting admin-created/multi-centre shared banks.
- [ ] **Fix fail-open `centre_id = null` / `''` tenant bypass:**
  - [ ] `app/Http/Middleware/EnsurePortalUser.php:15-17`: enforce valid role and non-empty `centre_id` for `atc`/`dlc` (or explicit region scoping for `dlc`).
  - [ ] `app/Http/Controllers/Api/PortalUserController.php:55`: require non-empty `centre_id` for `atc`/`dlc`.
  - [ ] Check `$user->isAdmin()` explicitly (fail closed with `whereRaw('1 = 0')` / `403`) in:
    - `app/Models/QuestionBank.php:46`
    - `app/Models/Submission.php:27`
    - `app/Models/QuestionFlag.php:21`
    - `app/Http/Controllers/Api/DashboardController.php:27-28, 32, 44, 50`
    - `app/Http/Controllers/Api/ExamAssignmentController.php:20, 80, 136, 171, 202, 220`
    - `app/Http/Controllers/Api/LiveMonitorController.php:27-28` + `app/Services/LiveSessionService.php:154-156, 167-169` (cache key collision on `live_active:all`)
    - `app/Http/Controllers/Api/ResultController.php:21, 40, 83`
    - `app/Http/Controllers/Api/QuestionFlagController.php:60, 91`
- [ ] **`QuestionFlagController.php:20-46, 68`:** Verify `SubmissionAnswer::where('submission_id', $submission->id)->where('question_id', $data['question_id'])->exists()` in `store()`.
- [ ] **Remove hardcoded default passwords & strengthen minimums:**
  - `PortalUserController.php:82` (`'Admin@1234'`), `:53` (`min:4`).
  - `StudentController.php:55, 165` (`'password'`), `:34, 93` (`min:4`).
- [ ] **Explicit RBAC for `dlc` & Sanctum token abilities:**
  - `EnsurePortalUser.php:15-17`, `routes/api.php:28-103`: define explicit role middleware (`role:admin`, `role:admin,atc`, etc.) and check Sanctum abilities created in `AuthController.php:32`.

---

## Batch 3 — Systematic CSRF Protection (`gyanamindia/`)

Add `requireValidCsrf('json'|'bool')` on every state-changing `POST` handler and `csrfField()` / `csrfScriptTag()` + `assets/js/csrf.js` on corresponding forms/AJAX calls.

- [ ] **`dlc/` (3 files — start with `bank_details.php`!):**
  - [ ] `dlc/bank_details.php:80` (`save_bank` — bank/UPI hijack risk)
  - [ ] `dlc/atc_centers.php:17` (`create_user`, `get_atc_user`, `get`)
  - [ ] `dlc/dispatches.php:18` (`forward`, `get`, `get_atc_list`)
- [ ] **`atc/` (14 files):**
  - [ ] `atc/view_admission_page.php:95` (`student_photo` upload; note `update_discount` at `:28` already checks CSRF)
  - [ ] `atc/dispatches.php:23` (`file_complaint`, `get_dispatch_students`, `get_complaints`)
  - [ ] `atc/hall_tickets.php:17, 219` (`ajax_save_hall_schedule`, `ajax_save_hall_schedule_bulk`, `ajax_upload_photo`)
  - [ ] `atc/students.php:23` (all actions incl. `update_status`, `update_student`, `submit_change_request`, `upload_photo_request`, `direct_update`, `update_phones`, `delete`)
  - [ ] `atc/new_admission.php:37` (`convert_to_admission`, `convert_telephonic_to_admission`, `add`, `edit`, `delete`)
  - [ ] `atc/inquiries.php:21, 74` (`add_page`, `add`, `edit`, `delete`)
  - [ ] `atc/telephonic_inquiry.php:24, 70` (`add_page`, `add`, `edit`, `delete`, `convert_to_admission`)
  - [ ] `atc/re_admission.php:28` (`re_admit`, `search_student`, `get_enrolled_courses`)
  - [ ] `atc/courses.php:39, 44` (`set_fee`)
  - [ ] `atc/expenses.php:127` (`add`, `update`, `delete`)
  - [ ] `atc/exam_schedules.php:272` (`schedule_single`, `update_attempts`, `bulk_schedule`, `bulk_slot`, `bulk_timing`, `remove_schedule`)
  - [ ] `atc/completion_hall_ticket.php:22` (`schedule_exam`, `remove_exam`)
  - [ ] `atc/certificate_distribution.php:72` (`set_remark`, `insert_record`)
  - [ ] `atc/duplicate_certificates.php:21` (`submit_request`, `cancel_request`)
  - *(Also update `atc/edit_student.php` & `atc/convert_admission_page.php` fetch calls to send CSRF token.)*
- [ ] **`admin/` (23 files):**
  - [ ] `announcements.php`, `atc_centers.php`, `atc_enquiries.php`, `change_requests.php`, `courses.php`, `course_form.php`, `dispatches.php`, `dlc_offices.php`, `documents.php`, `duplicate_certificates.php`, `exam_credentials.php`, `expenses.php`, `generate_manual_certificate_pack.php`, `generate_manual_course_certificate.php`, `generate_manual_marksheet.php`, `generate_sample_certificate_pack.php`, `index.php`, `inventory.php`, `notifications.php`, `schemes.php`, `training_videos.php`, `users.php`, `user_form.php`.

---

## Batch 4 — Medium & Low Hardening

### Portal (`gyanamindia/`)
- [ ] **Fail closed when session `atc_id` / `dlc_id` is missing:**
  - Remove fuzzy 6-char username auto-binding & `UPDATE users SET dlc_id = ?` in `dlc/bank_details.php:31-72`.
  - Fail closed in `dlc/atc_centers.php:85-89`, `dlc/index.php:22-48`, `atc/new_admission.php:618-675`, `atc/inquiries.php:206-210, 269-273`, `atc/telephonic_inquiry.php:232-236, 289-293`.
- [ ] **Business-logic locks & fee bounds:**
  - `atc/new_admission.php:514-564` (`edit`): enforce `admissionHasHoSharePaid` lock and reject negative fees/discounts.
  - `atc/students.php:246-260` (`direct_update`): remove `'course'` from `$allowedFields`.
  - `atc/re_admission.php:88-90` & `atc/fees.php:62-84`: enforce `>= 0` & server-side course pricing bounds; abort if `$student` is null (`fees.php:71`).
- [ ] **XSS escaping:**
  - `dlc/dispatches.php:244`: escape `$_GET['status']` in hidden input.
  - `dlc/documents.php:133`: escape `$doc['file_path']` in `href`.
  - Escape DB fields before `innerHTML` in `dlc/dispatches.php`, `atc/dispatches.php`, `atc/report_receipt.php`, `atc/duplicate_certificates.php`, `atc/completion_hall_ticket.php`.
- [ ] **Complaint notification target:** `atc/dispatches.php:108`: target Admin/Head Office only instead of `'All'`.
- [ ] **Low / defense-in-depth:**
  - `training/stream.php:40-43`: append `DIRECTORY_SEPARATOR` to `$uploadRoot` in `strpos()`.
  - `atc/notifications.php:16-24` & `dlc/notifications.php:17-26`: convert GET state changes (`?mark_all=1`, `?read=`) to POST + CSRF.
  - Validate `http`/`https` scheme on `training/watch.php:63` and `training/index.php`.
  - Add `AND atc_id = ?` on follow-up writes in `atc/new_admission.php:201, 204, 355`, `atc/telephonic_inquiry.php:205`, `atc/fees.php:314`; only decrement `student_count` if `DELETE` affected a row (`atc/new_admission.php:572`).
  - Stop returning raw exception messages to clients across `atc/` and `dlc/` AJAX handlers.

### Exam Backend API (`gyanamexam/gyanam-backend/`)
- [ ] `ResultController.php:88-96`: replace raw `implode` with `fputcsv()` and neutralize formula prefixes (`=`, `+`, `-`, `@`, `\t`, `\r`).
- [ ] `StudentExamController.php:570-574, 607-617`: remove `action: 'answer'` and `role: 'viewer'` from student `proctorSignal`.
- [ ] `PortalATCController.php:37-42`: validate `centres` schema and write atomically (`LOCK_EX` or temp file + `rename`).
- [ ] `ExamAssignmentController.php:68-157`: enforce `questionBank.assignments` check in `assign()`/`bulkAssign()` for non-admins.
- [ ] `PortalUserController.php:120-139`, `PortalATCController.php:57-96`, `PortalCourseController.php:189-216`: restrict centre directory endpoints to admin (or caller's own centre).
- [ ] `config/sanctum.php:50`: set token `expiration` TTL; revoke tokens on password/role changes (`PortalUserController.php:60-68`, `StudentController.php:56-57, 96-97`).
- [ ] `AuthController.php:79-85`: run one-time hash migration and remove legacy plain-text fallback.
- [ ] `ProctorMediaService.php:48-78`, `LiveMonitorController.php:93-96`, `StudentExamController.php:555`: validate image magic bytes (`getimagesizefromstring()`/`finfo`), map `webp` properly, catch `\InvalidArgumentException` → `422`, send `X-Content-Type-Options: nosniff`.
- [ ] **Low:**
  - `AuthController.php:60-64` vs `:88-92`: unify field/message to avoid identifier enumeration.
  - `StudentExamController.php:502-538`: verify session/enrollment + cap `meta` in `logProctoringEvent`.
  - Add max length/item limits in `saveAnswers`, `proctorSignal`, `postProctorSignal`, `importCsv`, `importQuestions`.
  - Validate `photo_url` scheme (`StudentController.php:32, 91`).
  - Cap cumulative `extendTime` (`LiveMonitorController.php:44-74`).
  - Move `GET` mutation out of `ExamConfigController.php:21-23`.
  - Scope active exam count on `DashboardController.php:29`.
  - Validate `correct_answer` against allowed options (`QuestionBankController.php:293, 326`).
  - Guard empty/empty match in `ProctorMediaService.php:93`.
  - Remove localhost CORS fallback from production config (`config/cors.php:22-25`).
  - Add scalar validation on `answers.*` in `StudentExamController.php:707-710, 773`.
- [ ] Run read-only `composer audit` on Hostinger SSH (`gyanam-backend/` previously reported 148 advisories across 20 packages; also run `composer remove sentry/sentry-laravel && php artisan config:clear && php artisan config:cache` if not already done).

---

## Already Properly Protected (Verified 2026-12-30)
- **No SQL injection found** across `gyanam-backend` or `atc/`/`dlc/`/`training/`.
- **No direct student-to-student IDOR** in `StudentExamController`.
- **Receipts & payments properly scoped:** `atc/collect_fees.php`, `atc/pay_share.php`, `atc/fee_receipt.php`, `atc/print_fee_receipt.php`, `atc/print_share_receipt.php`, `atc/report_receipt.php`, `atc/dispatch_receipt.php`, `atc/completion_certificate.php`, `atc/abacus_vedic_marks.php`, `atc/student_marks.php`, `atc/typing_marks.php`, `atc/documents.php`, `training/stream.php` (`realpath`).
- **Exam API properly gated:** `CentreExamAccessController`, `PortalUserController::{index,upsert,destroyByUsername}`, `PortalCourseController::sync`, `PortalATCController::sync`, `ExamConfigController::bulkFromBanks`, `QuestionBankController::{assign,backfillUnassigned,forCentre,exportForCentre}`, `StudentController::index`, `DashboardController::centreBreakdown`, `LiveMonitorController::extendTime`.
- **Live Phase 4 hardening verified:** `APP_ENV=production`, `APP_DEBUG=false`, `401 JSON` on unauth API, CORS allowlist, security headers, `robots.txt` clean, sensitive paths `403`.

## Pending Operational Follow-Ups (Unrelated to Audit)
- [ ] Confirm `gyanamindia/atc/view_admission_page.php` is uploaded to Hostinger (earlier screenshot showed pre-edit file).
- [ ] Optional: add Edit/Delete payment buttons on `atc/collect_fees.php` (if requested).
- [ ] Commit & push post-Phase-4 edits manually with `[skip ci]` when ready.
