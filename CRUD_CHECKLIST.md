# CRUD Checklist — Login-Wise Tracker

Created: **2026-12-30**
How to use: Tick items `- [x]` as each fix is implemented and verified.
Deployment note: **Do NOT upload this `.md` file to Hostinger.** Deploy code via Hostinger File Manager **Upload → File** and include `[skip ci]` in git commits.
Related: [SECURITY_AUDIT_TODO.md](SECURITY_AUDIT_TODO.md) (security backlog tracked separately).

---

## 1. Admin Login (Head Office — `portal.gyanamindia.com/admin/`)

### High Priority
- [x] **Dispatch Complaints UI** — Wire orphaned `get_complaints` & `resolve_complaint` (`gyanamindia/admin/dispatches.php:258, 276`) into a badge/button + modal per dispatch row. *(Done 2026-12-30; upload pending check)*
- [x] **Dispatches Edit & Cancel/Delete** — Edit tracking ID, courier, date, notes, items; Cancel/Delete with stock & cert-dispatch rollback (`gyanamindia/admin/dispatches.php:37-181`). *(Done 2026-12-30; upload pending check)*
- [x] **Offline Share Payments Edit / Void / Delete** — Fix typos, unlink/change `student_ids`, or reverse offline cash/UPI/cheque entries (`gyanamindia/admin/share_payments.php`, `gyanamindia/admin/record_cash_share.php:21`). *(Done 2026-12-30 in `share_payments.php`; upload pending check)*
- [x] **DLC Share Payments Edit / Status Toggle / Delete** — Edit amount/date/mode/UTR/remarks/proof, toggle `Pending` → `Completed`, delete/void (`gyanamindia/admin/dlc_share_payments.php:14`). *(Done 2026-12-30; upload pending check)*
- [x] **Inventory Gaps** (`gyanamindia/admin/inventory.php`): *(Done 2026-12-30; upload pending check)*
  - [x] View & reactivate `Inactive` items (`WHERE status = 'Active'` hardcoded at `:161`).
  - [x] Edit / Delete inventory categories (`:75`).
  - [x] Edit / Delete / Reverse `inventory_transactions` (`:87, 114`).
- [x] **Schemes Edit & `Specific ATC` Picker** — Add Edit form (name, trigger count, benefit, dates, description) + `Specific ATC` selector + edit/revoke unlocked benefits (`gyanamindia/admin/schemes.php:26-70`). *(Done 2026-12-30; upload pending check)*
- [x] **Training Videos & Assignments Edit** — Edit video title/description/URL/replace file/status; edit assignment start date/ATC & bulk extend/revoke (`gyanamindia/admin/training_videos.php:59-156`). *(Done 2026-12-30; upload pending check)*
- [x] **Students Management for Admin** — Add student detail/view page, Edit, status/deactivate toggle, and Delete (`gyanamindia/admin/students.php`). *(Done 2026-12-30; upload pending check)*

### Medium Priority
- [x] **Issued Certificates Registry** — Page to view, edit metadata, revoke, or delete records created by `generate_course_certificate.php:365`, `generate_abacus_vedic_print_pack.php:124`, `generate_manual_certificate_pack.php:254`, `generate_manual_course_certificate.php:219`. *(Done 2026-12-30: `admin/issued_certificates.php` + sidebar link; upload pending check)*
- [x] **Clear / Reset Marks & Grades** — Add reset/clear button for IT ATC marks (`gyanamindia/admin/print_certificates.php:30`) and Abacus/Vedic grades (`gyanamindia/admin/abacus_vedic_certificates.php:89`). *(Done 2026-12-30; upload pending check)*
- [ ] **Documents Edit** — Edit description, target audience, or replace uploaded file (`gyanamindia/admin/documents.php:44-93`).
- [ ] **ATC Enquiries Quick Status** — Wire orphaned `set_status` (`gyanamindia/admin/atc_enquiries.php:180`) as inline row dropdown + add full detail/history view.
- [ ] **DLC Offices Improvements** — Add DLC detail/view page, quick status toggle, Edit/Delete linked DLC user account, and archive/dependency check before delete (`gyanamindia/admin/dlc_offices.php:57-111`).
- [ ] **Offline Share Receipts** — Void/cancel/edit link from `gyanamindia/admin/share_receipts.php` (if not handled inside `share_payments.php`).
- [ ] **Quick Status Toggles & Soft-Delete/Archive** — Inline Active/Inactive row toggles + archive options on `gyanamindia/admin/atc_centers.php:346-350` and `gyanamindia/admin/users.php`.
- [ ] **Change Requests & Duplicate Certs** — Comparison/detail modal (`change_requests.php`), manual create (`duplicate_certificates.php`), reopen/undo after review, and delete/archive.

### Low Priority / Nice-to-Have
- [ ] **Authorization Certificates** — Inline renew action, expiry edit, issuance log (`gyanamindia/admin/authorization_certificates.php`).
- [ ] **Courses** — Read-only detail modal showing assigned ATCs/materials + soft-delete (`gyanamindia/admin/courses.php`).
- [ ] **Expenses** — Detail view, bill/receipt attachment upload, archive/category management (`gyanamindia/admin/expenses.php`).
- [ ] **Notifications** — Edit/resend sent notifications + received inbox/mark-read (`gyanamindia/admin/notifications.php:24-47`).
- [ ] **Scheme Report** — Manual benefit-claim / mark-settled toggle (`gyanamindia/admin/scheme_report.php`).
- [ ] **Announcements** — Preview/detail modal (`gyanamindia/admin/announcements.php`).
- [ ] **Exam Results** — Override/reprocess sync controls if needed (`gyanamindia/admin/exam_results.php`).
- [ ] **Admin Dead-Code Cleanup** — Remove orphaned `admin/atc_centers.php:382` (`case 'get'`), `admin/atc_enquiries.php:173` (`case 'get'`), and legacy `admin/courses.php:26, 64, 124` + unused modal/`openAddModal()`/`editCourse()`.

---

## 2. ATC Login (`portal.gyanamindia.com/atc/`)

### High Priority
- [ ] **Fee Payments Edit & Delete/Void** — Add Edit payment (amount, mode, date, ref) and Delete/Void button on `gyanamindia/atc/collect_fees.php` (with `AND atc_id = ?` on `DELETE`, balance recalc, audit remark, and HO-share/receipt guard; replace/retire orphaned `atc/fees.php:286`).
- [ ] **Fix Broken Telephonic Inquiry Conversion** — Fix mismatch in `gyanamindia/atc/telephonic_inquiry.php` where JS `submitConversion()` (`:1617-1623`) posts `convert_telephonic_to_admission` instead of `convert_to_admission` (`:139`).
- [ ] **Walk-in Inquiries Edit Button** — Add Edit button on table rows (`:598-602`) & view modal calling existing `editInquiry()` (`:953`) → `case 'edit'` (`:126`) in `gyanamindia/atc/inquiries.php`.
- [ ] **Student Remarks UI** — Display, add, edit, and delete `student_remarks` on `gyanamindia/atc/view_admission_page.php` / `gyanamindia/atc/edit_student.php` (currently written to DB but never shown).
- [ ] **Student Delete Guard** — Block deleting students with paid HO share or fee payments (or require Admin approval) in `gyanamindia/atc/students.php:322-335`.

### Medium Priority
- [ ] **Completion Hall Ticket Remove Button** — Wire UI button to orphaned `remove_exam` (`gyanamindia/atc/completion_hall_ticket.php:44`).
- [ ] **Certificate Distribution Edit & Delete** — Fix typos or delete mistakenly inserted collection logs (`gyanamindia/atc/certificate_distribution.php:82-111`).
- [ ] **Clear / Reset Marks & Grades** — Revert accidentally entered marks/grades back to blank in `gyanamindia/atc/abacus_vedic_marks.php:50`, `student_marks.php:24`, `typing_marks.php:22`.
- [ ] **Photo & Logo Delete** — Delete student photo (`view_admission_page.php`, `edit_student.php`, `hall_tickets.php`) and remove center logo (`profile.php` / `update_profile.php`).
- [ ] **Discount Edit in `edit_student.php`** — Add discount editor on `gyanamindia/atc/edit_student.php` (currently only on `view_admission_page.php` and `collect_fees.php`).
- [ ] **Course Fee Override Edit** — Optional `course_fees` edit UI in `collect_fees.php` (replacing orphaned `fees.php:62` `update_fees_structure`) if ATCs should adjust base fee post-admission.
- [ ] **Dispatch Complaints Edit & Withdraw** — Edit or delete/withdraw submitted complaints (`gyanamindia/atc/dispatches.php:71`).
- [ ] **Duplicate Certificates Edit (Pending)** — Allow editing a Pending request instead of cancel & resubmit (`gyanamindia/atc/duplicate_certificates.php:26`).

### Low Priority / Cleanup
- [ ] **Hall Tickets Unschedule** — Add unschedule button directly on `gyanamindia/atc/hall_tickets.php`.
- [ ] **Custom Course Fee Deactivate/Remove** — Clear/remove button instead of saving `0` (`gyanamindia/atc/courses.php:44`).
- [ ] **Notifications Delete/Archive** — Clear read notifications (`gyanamindia/atc/notifications.php`).
- [ ] **Fix `bulk_slot` Row Count Bug** — Replace `prepare("SELECT ROW_COUNT()")->execute() ? 1 : 0` in `gyanamindia/atc/exam_schedules.php:472`.
- [ ] **ATC Dead-Code Cleanup** — Remove unused `fees_modals.html` / `fees_scripts.js`, unused `fees.php` switch cases (`search_student`, `get_student`, `record_payment`, `get_payment_history`, `update_fees_structure`, `delete_payment`, `get_remarks_history`, `add_remark` once migrated), `students.php:169` (`get_approved_requests`), dead `editStudent()`/`viewStudent()` JS, and `new_admission.php:514` (`case 'edit'`).

---

## 3. DLC Login (`portal.gyanamindia.com/dlc/`)

- [ ] **Dispatches Edit & Status Controls** — Edit forwarding remarks/ATC after forwarding; add Mark Delivered / Cancel controls (`gyanamindia/dlc/dispatches.php:23-74, 314-315`).
- [ ] **ATC User Management & Detail View** — Add ATC detail modal plus Reset Password / Edit / Deactivate for ATC logins created by DLC (`gyanamindia/dlc/atc_centers.php:29-74`).
- [ ] **Share Payout History** — List individual `dlc_share_payments` received (dates, modes, UTRs, proofs, receipts) on `gyanamindia/dlc/share_earnings.php`.
- [ ] **Bank Details Clear / Lock Status** — Allow clearing stale bank/UPI details and show verification/lock status (`gyanamindia/dlc/bank_details.php`).
- [ ] **Notifications Delete/Archive** — Clear read notifications (`gyanamindia/dlc/notifications.php`).
- [ ] **DLC Dead-Code Cleanup** — Remove orphaned `dlc/atc_centers.php:22` (`case 'get'`) and dead JS (`openAddModal`, `editATC`, `deleteATC`, `atcForm` submit `:765-918`).

---

## 4. Training Login (`portal.gyanamindia.com/training/`)

- [ ] **Profile / Change Password Page** — Add link in `gyanamindia/training/sidebar.php` (currently only `My Videos` + `Logout`) and handler page.
- [ ] **Watch Progress / Completion Tracking** — Mark-complete toggle on `gyanamindia/training/watch.php` and status indicator on `training/index.php`.
- [ ] **Search / Filter** — Simple search/filter on `gyanamindia/training/index.php` (nice-to-have).

---

## 5. Exam Portal — Admin Login (`exam.gyanamindia.com`)

- [ ] **Proctoring Events Read / Export / Cleanup** — Build API + UI to inspect & clear `proctoring_events` (`StudentExamController.php:502` is currently write-only).
- [ ] **Submission Answer Inspection & Void/Reset Attempt** — Staff endpoint + UI to view question-by-question answers and void a glitched/cheated attempt to free a retry (`ResultController.php`, `ResultsModule.js`).
- [ ] **Complete Question Flags Review UI** — Add `reviewed`/`dismissed` tabs, send `admin_note` (API already supports at `QuestionFlagController.php:85`), allow reopen & delete (`ResultsModule.js:32, 375`).
- [ ] **Live Session Force-Submit / Terminate / Cleanup** — End stuck or abandoned live sessions (`LiveMonitorController.php`, `LiveSessionService.php:133`, `LiveMonitorModule.js`).
- [ ] **Centre Exam Access Edit/Extend** — Extend hours or update student list without closing & reopening (`CentreExamAccessController.php`, `CentreAccessModule.js`).
- [ ] **Exam Admin Dead-Code Cleanup** — Remove unused `GET /api/v1/portal-centres`, unused `APIClient.importQuestions` / `importStudents` wrappers, and review stubbed `ProctorCamerasModule.js`.

---

## 6. Exam Portal — ATC Login (`exam.gyanamindia.com`)

- [ ] **Submission Answer Inspection (Own Centre)** — Allow ATCs to review question-by-question answers for their own students (if policy permits).
- [ ] **Exam Assignment `updateAttempts` UI** — Expose existing attempt-limit editor in `ATCModule.js:522-538` (Admin UI & API already have it, if policy permits).
- [ ] **Live Monitor `extendTime` UI** — Expose existing `extendTime` in `ATCModule.js:155-215` (if policy permits ATCs to add exam time).
- [ ] **Confirm Student Create/Delete Policy** — Decide whether ATCs keep managing students only via main-portal sync or need C/D in `ATCModule.js`.
