-- One-time cleanup for missing space typo: "EntryTyping" -> "Entry Typing"
-- Run in phpMyAdmin AFTER taking a quick backup (do NOT upload this file to public_html).

-- ============================================================
-- 1) MAIN PORTAL DATABASE (portal.gyanamindia.com)
-- ============================================================

-- Preview affected row counts first
SELECT 'courses' AS tbl, COUNT(*) AS rows_affected FROM courses WHERE course_name LIKE '%EntryTyping%'
UNION ALL
SELECT 'admissions', COUNT(*) FROM admissions WHERE course LIKE '%EntryTyping%'
UNION ALL
SELECT 'inquiries', COUNT(*) FROM inquiries WHERE interested_course LIKE '%EntryTyping%'
UNION ALL
SELECT 'telephonic_inquiries', COUNT(*) FROM telephonic_inquiries WHERE interested_course LIKE '%EntryTyping%'
UNION ALL
SELECT 'exam_schedules', COUNT(*) FROM exam_schedules WHERE exam_name LIKE '%EntryTyping%';

-- Apply cleanup (safe to run multiple times)
UPDATE courses
SET course_name = REPLACE(course_name, 'EntryTyping', 'Entry Typing')
WHERE course_name LIKE '%EntryTyping%';

UPDATE admissions
SET course = REPLACE(course, 'EntryTyping', 'Entry Typing')
WHERE course LIKE '%EntryTyping%';

UPDATE inquiries
SET interested_course = REPLACE(interested_course, 'EntryTyping', 'Entry Typing')
WHERE interested_course LIKE '%EntryTyping%';

UPDATE telephonic_inquiries
SET interested_course = REPLACE(interested_course, 'EntryTyping', 'Entry Typing')
WHERE interested_course LIKE '%EntryTyping%';

UPDATE exam_schedules
SET exam_name = REPLACE(exam_name, 'EntryTyping', 'Entry Typing')
WHERE exam_name LIKE '%EntryTyping%';

-- ============================================================
-- 2) EXAM PORTAL DATABASE (exam.gyanamindia.com) — run separately
-- ============================================================
-- Preview:
-- SELECT 'exam_configs' AS tbl, COUNT(*) AS rows_affected FROM exam_configs WHERE title LIKE '%EntryTyping%' OR subject LIKE '%EntryTyping%'
-- UNION ALL
-- SELECT 'question_banks', COUNT(*) FROM question_banks WHERE title LIKE '%EntryTyping%' OR subject LIKE '%EntryTyping%'
-- UNION ALL
-- SELECT 'students', COUNT(*) FROM students WHERE course LIKE '%EntryTyping%';
--
-- Update:
-- UPDATE exam_configs
-- SET title = REPLACE(title, 'EntryTyping', 'Entry Typing'),
--     subject = REPLACE(subject, 'EntryTyping', 'Entry Typing')
-- WHERE title LIKE '%EntryTyping%' OR subject LIKE '%EntryTyping%';
--
-- UPDATE question_banks
-- SET title = REPLACE(title, 'EntryTyping', 'Entry Typing'),
--     subject = REPLACE(subject, 'EntryTyping', 'Entry Typing')
-- WHERE title LIKE '%EntryTyping%' OR subject LIKE '%EntryTyping%';
--
-- UPDATE students
-- SET course = REPLACE(course, 'EntryTyping', 'Entry Typing')
-- WHERE course LIKE '%EntryTyping%';
