<?php
/**
 * Shared Utility Functions — Gyanam Portal
 */

// PHP 7.4 polyfills (Hostinger may still be < 8.0 on some vhosts)
if (!function_exists('str_contains')) {
    function str_contains(string $haystack, string $needle): bool
    {
        return $needle === '' || strpos($haystack, $needle) !== false;
    }
}
if (!function_exists('str_starts_with')) {
    function str_starts_with(string $haystack, string $needle): bool
    {
        return $needle === '' || strncmp($haystack, $needle, strlen($needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with(string $haystack, string $needle): bool
    {
        if ($needle === '') {
            return true;
        }
        $len = strlen($needle);
        return $len === 0 || substr($haystack, -$len) === $needle;
    }
}

/** India Standard Time for all portal dates/times (PHP + MySQL session). */
function ensureIndiaTimezone(?PDO $pdo = null): void {
    static $phpDone = false;
    static $pdoDone = false;
    if (!$phpDone) {
        date_default_timezone_set('Asia/Kolkata');
        $phpDone = true;
    }
    if ($pdo !== null && !$pdoDone) {
        try {
            $pdo->exec("SET time_zone = '+05:30'");
        } catch (Throwable $e) {
            // Host may not allow SET time_zone; PHP timestamps still use IST
        }
        $pdoDone = true;
    }
}

ensureIndiaTimezone();

function sanitize(?string $str): string {
    return htmlspecialchars($str ?? '', ENT_QUOTES, 'UTF-8');
}

function redirect(string $url): void {
    if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://') || str_starts_with($url, '/')) {
        header('Location: ' . $url);
        exit;
    }
    $scheme   = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host     = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\');
    header('Location: ' . $scheme . '://' . $host . $basePath . '/' . $url);
    exit;
}

function getGreeting(): string {
    $hour = (int) date('G');
    if ($hour < 12) return 'Good Morning';
    if ($hour < 17) return 'Good Afternoon';
    return 'Good Evening';
}

function formatDate(?string $date, string $format = 'd M Y'): string {
    if (!$date) return '—';
    return date($format, strtotime($date));
}

/**
 * 12-hour exam-time picker (hour / minute / AM-PM).
 * JS helpers in assets/js/time12-picker.js read HH:MM via Time12.get(prefix).
 *
 * @param string $prefix      Id prefix → {$prefix}Hour, {$prefix}Min, {$prefix}AmPm
 * @param string $value24     Default time as HH:MM (24-hour)
 * @param string $selectClass Extra class on each select
 * @param string $extraStyle  Inline style on the wrapper
 */
function renderTime12Picker(
    string $prefix,
    string $value24 = '10:00',
    string $selectClass = '',
    string $extraStyle = ''
): string {
    $parts = preg_split('/[:.]/', trim($value24));
    $h24 = isset($parts[0]) ? (int)$parts[0] : 10;
    $m = isset($parts[1]) ? (int)$parts[1] : 0;
    if ($h24 < 0 || $h24 > 23) {
        $h24 = 10;
    }
    if ($m < 0 || $m > 59) {
        $m = 0;
    }
    $ampm = $h24 >= 12 ? 'PM' : 'AM';
    $h12 = $h24 % 12;
    if ($h12 === 0) {
        $h12 = 12;
    }
    $cls = trim($selectClass);
    $clsAttr = $cls !== '' ? ' class="' . htmlspecialchars($cls, ENT_QUOTES, 'UTF-8') . '"' : '';
    $baseStyle = $cls !== ''
        ? 'flex:1;min-width:0;box-sizing:border-box'
        : 'height:42px;border:1.5px solid #e5e7eb;border-radius:10px;padding:0 .45rem;font-size:.9rem;font-family:inherit;outline:none;box-sizing:border-box;background:#fff;flex:1;min-width:0';
    $ampmStyle = $cls !== ''
        ? 'flex:0 0 72px;width:72px;box-sizing:border-box'
        : 'height:42px;border:1.5px solid #e5e7eb;border-radius:10px;padding:0 .45rem;font-size:.9rem;font-family:inherit;outline:none;box-sizing:border-box;background:#fff;width:72px;flex:0 0 72px';
    $wrapStyle = 'display:flex;gap:.4rem;align-items:stretch;width:100%;' . $extraStyle;
    $pfx = htmlspecialchars($prefix, ENT_QUOTES, 'UTF-8');
    $html = '<div class="time12-picker" data-prefix="' . $pfx . '" style="' . htmlspecialchars($wrapStyle, ENT_QUOTES, 'UTF-8') . '">';
    $html .= '<select id="' . $pfx . 'Hour"' . $clsAttr . ' style="' . $baseStyle . '" aria-label="Hour">';
    for ($h = 1; $h <= 12; $h++) {
        $sel = $h === $h12 ? ' selected' : '';
        $html .= '<option value="' . $h . '"' . $sel . '>' . sprintf('%02d', $h) . '</option>';
    }
    $html .= '</select>';
    $html .= '<select id="' . $pfx . 'Min"' . $clsAttr . ' style="' . $baseStyle . '" aria-label="Minute">';
    for ($i = 0; $i < 60; $i++) {
        $val = sprintf('%02d', $i);
        $sel = $i === $m ? ' selected' : '';
        $html .= '<option value="' . $val . '"' . $sel . '>' . $val . '</option>';
    }
    $html .= '</select>';
    $html .= '<select id="' . $pfx . 'AmPm"' . $clsAttr . ' style="' . $ampmStyle . '" aria-label="AM or PM">';
    foreach (['AM', 'PM'] as $ap) {
        $sel = $ap === $ampm ? ' selected' : '';
        $html .= '<option value="' . $ap . '"' . $sel . '>' . $ap . '</option>';
    }
    $html .= '</select></div>';
    return $html;
}

function baseURL(): string {
    return '';
}

// ─────────────────────────────────────────────────────────────────────────────
// STUDENT IDENTIFIER GENERATION
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Generate the next globally unique Registration ID.
 * GYANAM series: GYANAM1, GYANAM2, …
 * GIIT (IT) series: GIIT20261, GIIT20262, … (year + sequence)
 */

/**
 * Look up courses.course_type by course name.
 */
function lookupCourseTypeByName(PDO $pdo, string $courseName): string {
    $courseName = trim($courseName);
    if ($courseName === '') {
        return '';
    }
    try {
        $st = $pdo->prepare("SELECT course_type FROM courses WHERE course_name = ? LIMIT 1");
        $st->execute([$courseName]);
        return trim((string)($st->fetchColumn() ?: ''));
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Student ID prefix by course brand:
 * - Abacus / Vedic Maths → GYANAM
 * - IT → GIIT
 */
function studentIdPrefixForCourse(?string $courseType = null, ?string $courseName = null, ?string $centerType = null): string {
    $brand = admissionFormBrandVariant($centerType, $courseName, $courseType);
    return $brand === 'it' ? 'GIIT' : 'GYANAM';
}

/**
 * Calendar year used in GIIT student registration IDs (GIIT20261, …).
 */
function giitRegistrationYear(?int $year = null): int {
    $year = $year ?: (int)date('Y');
    if ($year < 2000 || $year > 2100) {
        $year = (int)date('Y');
    }
    return $year;
}

/**
 * Parse GIIT registration id.
 * Year format: GIIT20261 → ['year'=>2026,'seq'=>1]
 * Legacy:     GIIT1     → ['year'=>null,'seq'=>1]
 *
 * @return array{year:?int,seq:int}|null
 */
function parseGiitRegistrationId(string $regId): ?array {
    $regId = strtoupper(preg_replace('/\s+/', '', trim($regId)) ?? '');
    if (preg_match('/^GIIT(20\d{2})(\d+)$/', $regId, $m)) {
        return ['year' => (int)$m[1], 'seq' => (int)$m[2]];
    }
    if (preg_match('/^GIIT(\d+)$/', $regId, $m)) {
        return ['year' => null, 'seq' => (int)$m[1]];
    }
    return null;
}

function isLegacyGiitRegistrationId(string $regId): bool {
    $p = parseGiitRegistrationId($regId);
    return $p !== null && $p['year'] === null;
}

function formatGiitRegistrationId(int $seq, ?int $year = null): string {
    $seq = max(1, $seq);
    return 'GIIT' . giitRegistrationYear($year) . $seq;
}

/**
 * Next global registration / roll ID for a course brand.
 * Abacus/Vedic → GYANAM1, GYANAM2, …
 * IT → GIIT20261, GIIT20262, … (year + sequence within that year)
 *
 * Sequences are separate per prefix. GYANAM continues from legacy GIES/gi* IDs.
 */
function generateRegistrationId(
    PDO $pdo,
    string $centerType = '',
    string $courseName = '',
    string $courseType = ''
): string {
    if ($courseType === '' && $courseName !== '') {
        $courseType = lookupCourseTypeByName($pdo, $courseName);
    }
    $prefix = studentIdPrefixForCourse($courseType, $courseName, $centerType);

    if ($prefix === 'GIIT') {
        $year = giitRegistrationYear();
        $yearPrefix = 'GIIT' . $year;
        // Prefer year-format max; if none yet, continue from legacy GIIT# so migrate stays contiguous
        $stmt = $pdo->query(
            "SELECT COALESCE(MAX(
                CAST(REGEXP_REPLACE(registration_id, '^GIIT{$year}', '') AS UNSIGNED)
            ), 0)
            FROM admissions
            WHERE registration_id REGEXP '^GIIT{$year}[0-9]+$'"
        );
        $maxSeq = (int)($stmt ? $stmt->fetchColumn() : 0);
        if ($maxSeq === 0) {
            $legacy = $pdo->query(
                "SELECT COALESCE(MAX(
                    CAST(REGEXP_REPLACE(registration_id, '^GIIT', '') AS UNSIGNED)
                ), 0)
                FROM admissions
                WHERE registration_id REGEXP '^GIIT[0-9]+$'
                  AND registration_id NOT REGEXP '^GIIT20[0-9]{2}[0-9]+$'"
            );
            $maxSeq = (int)($legacy ? $legacy->fetchColumn() : 0);
        }
        return $yearPrefix . ($maxSeq + 1);
    }

    // GYANAM series (includes legacy GIES / gi* so numbering stays continuous)
    $stmt = $pdo->query(
        "SELECT COALESCE(MAX(
            CAST(
                CASE
                    WHEN registration_id REGEXP '^GYANAM[0-9]+$' THEN REGEXP_REPLACE(registration_id, '^GYANAM', '')
                    WHEN registration_id REGEXP '^GIES[0-9]+$'   THEN REGEXP_REPLACE(registration_id, '^GIES', '')
                    WHEN registration_id REGEXP '^gi[a-z]+[0-9]+$' THEN REGEXP_REPLACE(registration_id, '^gi[a-z]+', '')
                    ELSE '0'
                END
            AS UNSIGNED)
        ), 0)
        FROM admissions
        WHERE registration_id REGEXP '^(GYANAM|GIES|gi[a-z]+)[0-9]+$'"
    );
    $maxSeq = (int)($stmt ? $stmt->fetchColumn() : 0);
    return $prefix . ($maxSeq + 1);
}

/**
 * Rename legacy GIIT1 / GIIT2 → GIIT20261 / GIIT20262 (and matching roll_no).
 *
 * @return array{updated:int,skipped:int,rows:list<array<string,mixed>>,error?:string}
 */
function migrateLegacyGiitRegistrationIds(PDO $pdo, ?int $year = null, bool $dryRun = true): array {
    $year = giitRegistrationYear($year);
    $out = ['updated' => 0, 'skipped' => 0, 'rows' => []];

    try {
        // Broad fetch — filter legacy (no year) in PHP so older MySQL/MariaDB still works
        $rows = $pdo->query(
            "SELECT id, registration_id, roll_no, first_name, last_name, course
             FROM admissions
             WHERE registration_id LIKE 'GIIT%'
             ORDER BY id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return ['updated' => 0, 'skipped' => 0, 'rows' => [], 'error' => $e->getMessage()];
    }

    $legacy = [];
    foreach ($rows as $row) {
        $old = trim((string)($row['registration_id'] ?? ''));
        if (isLegacyGiitRegistrationId($old)) {
            $legacy[] = $row;
        }
    }
    usort($legacy, static function ($a, $b) {
        $pa = parseGiitRegistrationId(trim((string)$a['registration_id']));
        $pb = parseGiitRegistrationId(trim((string)$b['registration_id']));
        $sa = $pa['seq'] ?? 0;
        $sb = $pb['seq'] ?? 0;
        if ($sa === $sb) {
            return ((int)$a['id']) <=> ((int)$b['id']);
        }
        return $sa <=> $sb;
    });

    $takenStmt = $pdo->prepare(
        "SELECT id FROM admissions WHERE (registration_id = ? OR roll_no = ?) AND id <> ? LIMIT 1"
    );
    $upd = $pdo->prepare(
        "UPDATE admissions SET registration_id = ?, roll_no = CASE
            WHEN roll_no = ? OR roll_no = '' OR roll_no IS NULL THEN ?
            ELSE roll_no
         END
         WHERE id = ?"
    );

    foreach ($legacy as $row) {
        $old = trim((string)$row['registration_id']);
        $parsed = parseGiitRegistrationId($old);
        if ($parsed === null || $parsed['year'] !== null) {
            $out['skipped']++;
            continue;
        }
        $new = formatGiitRegistrationId($parsed['seq'], $year);
        $oldRoll = trim((string)($row['roll_no'] ?? ''));
        $newRoll = ($oldRoll === '' || $oldRoll === $old) ? $new : $oldRoll;

        $conflict = false;
        $takenStmt->execute([$new, $new, (int)$row['id']]);
        if ($takenStmt->fetchColumn()) {
            $conflict = true;
        }

        $entry = [
            'id' => (int)$row['id'],
            'name' => trim(($row['first_name'] ?? '') . ' ' . ($row['last_name'] ?? '')),
            'course' => (string)($row['course'] ?? ''),
            'old' => $old,
            'new' => $new,
            'roll_old' => $oldRoll,
            'roll_new' => $newRoll,
            'status' => $conflict ? 'conflict' : 'ok',
        ];

        if ($conflict) {
            $out['skipped']++;
            $out['rows'][] = $entry;
            continue;
        }

        if (!$dryRun) {
            try {
                $upd->execute([$new, $old, $newRoll, (int)$row['id']]);
                $out['updated']++;
                $entry['status'] = 'updated';
            } catch (Throwable $e) {
                $entry['status'] = 'conflict';
                $entry['error'] = $e->getMessage();
                $out['skipped']++;
            }
        } else {
            $entry['status'] = 'pending';
        }
        $out['rows'][] = $entry;
    }

    return $out;
}

/**
 * Next roll number — same branded series as registration_id (GYANAM# / GIIT{year}#).
 * $atcId kept for backward-compatible call signatures.
 */
function generateNextRollNoSimple(
    PDO $pdo,
    int $atcId,
    string $centerType = '',
    string $courseName = '',
    string $courseType = ''
): string {
    return generateRegistrationId($pdo, $centerType, $courseName, $courseType);
}

/**
 * Display / deep-link registration id for an admission row.
 * Prefers stored registration_id, then roll_no, then branded fallback (GYANAM# / GIIT#).
 *
 * @param array<string,mixed> $row
 */
function admissionDisplayRegistrationId(array $row): string {
    $reg = trim((string)($row['registration_id'] ?? ''));
    if ($reg !== '') {
        return $reg;
    }
    $roll = trim((string)($row['roll_no'] ?? ''));
    if ($roll !== '') {
        return $roll;
    }
    $prefix = studentIdPrefixForCourse(
        isset($row['course_type']) ? (string)$row['course_type'] : null,
        isset($row['course']) ? (string)$row['course'] : null,
        isset($row['center_type']) ? (string)$row['center_type'] : null
    );
    return $prefix . (int)($row['id'] ?? 0);
}

/**
 * Allow one student (same roll/registration) to hold multiple course admission rows.
 */
function ensureAdmissionsAllowMultiCourse(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    foreach (['uk_roll_no', 'uq_registration_id', 'uk_registration_id', 'registration_id'] as $idx) {
        try {
            $chk = $pdo->query("SHOW INDEX FROM admissions WHERE Key_name = " . $pdo->quote($idx))->fetch();
            if ($chk && (int)($chk['Non_unique'] ?? 1) === 0) {
                // Only drop unique indexes that would block multi-course rows
                if (in_array($idx, ['uk_roll_no', 'uq_registration_id', 'uk_registration_id'], true)) {
                    $pdo->exec("ALTER TABLE admissions DROP INDEX `{$idx}`");
                }
            }
        } catch (Throwable $e) { /* ignore */ }
    }
}

/**
 * Resolve roll_no + registration_id when admitting a course.
 * If the same mobile already has an Active admission at this ATC, reuse identity
 * (re-enrollment / 2nd course). Otherwise mint new IDs.
 *
 * @return array{ok:bool,message?:string,roll_no?:string,registration_id?:string,is_re_enrollment?:bool,source?:?array}
 */
function resolveAdmissionIdentityForCourse(
    PDO $pdo,
    int $atcId,
    string $mobile,
    string $course,
    string $centerType = 'Other'
): array {
    $mobile = preg_replace('/\D+/', '', trim($mobile)) ?? '';
    $course = trim($course);
    if ($atcId <= 0 || $course === '') {
        return ['ok' => false, 'message' => 'ATC and course are required.'];
    }

    $source = null;
    if ($mobile !== '') {
        $st = $pdo->prepare("
            SELECT * FROM admissions
            WHERE atc_id = ? AND REPLACE(REPLACE(mobile,' ',''),'-','') = ?
              AND status = 'Active'
            ORDER BY id ASC
            LIMIT 1
        ");
        $st->execute([$atcId, $mobile]);
        $source = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($source) {
        $dup = $pdo->prepare("
            SELECT id FROM admissions
            WHERE atc_id = ? AND registration_id = ? AND course = ? AND status = 'Active'
            LIMIT 1
        ");
        $dup->execute([$atcId, $source['registration_id'], $course]);
        if ($dup->fetchColumn()) {
            return [
                'ok' => false,
                'message' => 'This student is already enrolled in "' . $course . '". Use Re-Admission only for a different course.',
            ];
        }
        ensureAdmissionsAllowMultiCourse($pdo);
        return [
            'ok' => true,
            'roll_no' => (string)$source['roll_no'],
            'registration_id' => (string)$source['registration_id'],
            'is_re_enrollment' => true,
            'source' => $source,
        ];
    }

    $courseType = lookupCourseTypeByName($pdo, $course);
    $registrationId = generateRegistrationId($pdo, $centerType, $course, $courseType);

    return [
        'ok' => true,
        // Roll No uses the same branded series as Registration ID (GYANAM# / GIIT{year}#)
        'roll_no' => $registrationId,
        'registration_id' => $registrationId,
        'is_re_enrollment' => false,
        'source' => null,
    ];
}

/**
 * Converted inquiries that have no matching Active admission (mobile + course).
 * Used to repair cases where inquiry was marked Converted without a 2nd-course row.
 *
 * @return list<array{source:string,inquiry_id:int,first_name:string,last_name:string,mobile:string,course:string,created_at:?string}>
 */
function findConvertedInquiriesMissingAdmission(PDO $pdo, int $atcId): array {
    $out = [];
    $queries = [
        ['walkin', "SELECT id, first_name, middle_name, last_name, mobile, interested_course AS course, created_at
                    FROM inquiries WHERE atc_id = ? AND status = 'Converted'"],
        ['telephonic', "SELECT id, first_name, middle_name, last_name, mobile, interested_course AS course, created_at
                        FROM telephonic_inquiries WHERE atc_id = ? AND status = 'Converted'"],
    ];
    foreach ($queries as [$source, $sql]) {
        try {
            $st = $pdo->prepare($sql);
            $st->execute([$atcId]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $mobile = preg_replace('/\D+/', '', (string)($row['mobile'] ?? '')) ?? '';
                $course = trim((string)($row['course'] ?? ''));
                if ($mobile === '' || $course === '') {
                    continue;
                }
                $chk = $pdo->prepare("
                    SELECT COUNT(*) FROM admissions
                    WHERE atc_id = ?
                      AND REPLACE(REPLACE(mobile,' ',''),'-','') = ?
                      AND course = ?
                      AND status = 'Active'
                ");
                $chk->execute([$atcId, $mobile, $course]);
                if ((int)$chk->fetchColumn() > 0) {
                    continue;
                }
                $out[] = [
                    'source' => $source,
                    'inquiry_id' => (int)$row['id'],
                    'first_name' => (string)($row['first_name'] ?? ''),
                    'middle_name' => (string)($row['middle_name'] ?? ''),
                    'last_name' => (string)($row['last_name'] ?? ''),
                    'mobile' => $mobile,
                    'course' => $course,
                    'created_at' => $row['created_at'] ?? null,
                ];
            }
        } catch (Throwable $e) { /* table may not exist */ }
    }
    return $out;
}

/**
 * Create the missing Active admission for a converted inquiry (2nd course repair).
 *
 * @return array{success:bool,message:string,admission_id?:int}
 */
function createMissingAdmissionFromConvertedInquiry(
    PDO $pdo,
    int $atcId,
    int $inquiryId,
    string $source = 'walkin'
): array {
    ensureDualMaterialCourseSchema($pdo);
    $source = $source === 'telephonic' ? 'telephonic' : 'walkin';

    if ($source === 'telephonic') {
        $st = $pdo->prepare("SELECT * FROM telephonic_inquiries WHERE id = ? AND atc_id = ? AND status = 'Converted'");
    } else {
        $st = $pdo->prepare("SELECT * FROM inquiries WHERE id = ? AND atc_id = ? AND status = 'Converted'");
    }
    $st->execute([$inquiryId, $atcId]);
    $inq = $st->fetch(PDO::FETCH_ASSOC);
    if (!$inq) {
        return ['success' => false, 'message' => 'Converted inquiry not found.'];
    }

    $mobile = preg_replace('/\D+/', '', (string)($inq['mobile'] ?? '')) ?? '';
    $course = trim((string)($inq['interested_course'] ?? ''));
    if ($mobile === '' || $course === '') {
        return ['success' => false, 'message' => 'Inquiry is missing mobile or course.'];
    }

    $atcStmt = $pdo->prepare("SELECT center_type FROM atc_centers WHERE id = ?");
    $atcStmt->execute([$atcId]);
    $centerType = (string)($atcStmt->fetchColumn() ?: 'Other');

    $ident = resolveAdmissionIdentityForCourse($pdo, $atcId, $mobile, $course, $centerType);
    if (empty($ident['ok'])) {
        return ['success' => false, 'message' => $ident['message'] ?? 'Could not resolve student identity.'];
    }

    $src = $ident['source'] ?? null;
    $matType = 'Without Material';
    if ($src && !empty($src['material_type'])) {
        $matType = (string)$src['material_type'];
    }
    $hoSnap = getHoShareForCourse($pdo, $course, $matType);
    $dlcSnap = function_exists('getDlcShareForCourse') ? getDlcShareForCourse($pdo, $course, $matType) : null;

    $fees = 0.0;
    try {
        // Prefer ATC fee for this course if configured
        $feeSt = $pdo->prepare("
            SELECT COALESCE(NULLIF(acf.fee_without_material,0), NULLIF(acf.final_fee,0), 0)
            FROM courses c
            INNER JOIN atc_course_fees acf ON acf.course_id = c.id AND acf.atc_id = ?
            WHERE c.course_name = ? AND c.status = 'Active'
            LIMIT 1
        ");
        $feeSt->execute([$atcId, $course]);
        $fees = (float)$feeSt->fetchColumn();
    } catch (Throwable $e) {}

    $fkInquiryId = ($source === 'telephonic') ? null : $inquiryId;

    $fn = formatPersonNameTitleCase((string)($src['first_name'] ?? $inq['first_name'] ?? ''));
    $mnRaw = $src['middle_name'] ?? ($inq['middle_name'] ?? null);
    $mn = ($mnRaw === null || trim((string)$mnRaw) === '') ? null : formatPersonNameTitleCase((string)$mnRaw);
    $ln = formatPersonNameTitleCase((string)($src['last_name'] ?? $inq['last_name'] ?? ''));

    $stmt = $pdo->prepare("
        INSERT INTO admissions (
            atc_id, inquiry_id, roll_no, registration_id,
            first_name, middle_name, last_name,
            gender, dob, qualification, course, photo, address, state, pin_code, city,
            mobile, phone, email, referenced_by, comment, admission_date,
            course_fees, discount_amount, installments, net_payable, fees_total, fees_pending,
            father_name, mother_name, material_type, material_language,
            ho_share_snapshot, dlc_share_snapshot, status
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'Active')
    ");
    $stmt->execute([
        $atcId,
        $fkInquiryId,
        $ident['roll_no'],
        $ident['registration_id'],
        $fn,
        $mn,
        $ln,
        $src['gender'] ?? ($inq['gender'] ?? null),
        $src['dob'] ?? ($inq['dob'] ?? null),
        $src['qualification'] ?? ($inq['qualification'] ?? null),
        $course,
        $src['photo'] ?? null,
        $src['address'] ?? ($inq['address'] ?? null),
        $src['state'] ?? ($inq['state'] ?? null),
        $src['pin_code'] ?? ($inq['pin_code'] ?? null),
        $src['city'] ?? ($inq['city'] ?? null),
        $mobile,
        $src['phone'] ?? ($inq['phone'] ?? null),
        $src['email'] ?? ($inq['email'] ?? null),
        !empty($ident['is_re_enrollment']) ? ('Re-Admission via converted inquiry #' . $inquiryId) : ($inq['referenced_by'] ?? null),
        'Auto-created missing course admission from converted inquiry',
        date('Y-m-d'),
        $fees,
        0,
        1,
        $fees,
        $fees,
        $fees,
        $src['father_name'] ?? '',
        $src['mother_name'] ?? '',
        $matType,
        $src['material_language'] ?? 'English',
        $hoSnap,
        $dlcSnap,
    ]);

    $admissionId = (int)$pdo->lastInsertId();
    try {
        $pdo->prepare("UPDATE atc_centers SET student_count = student_count + 1 WHERE id = ?")->execute([$atcId]);
    } catch (Throwable $e) {}

    return [
        'success' => true,
        'message' => (!empty($ident['is_re_enrollment']) ? 'Added 2nd course admission' : 'Created admission')
            . ' for ' . $course . ' (#' . $admissionId . ').',
        'admission_id' => $admissionId,
        'roll_no' => $ident['roll_no'],
        'registration_id' => $ident['registration_id'],
    ];
}

// ─────────────────────────────────────────────────────────────────────────────
// DUAL MATERIAL COURSE FEES (With Material / Without Material)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Ensure courses + atc_course_fees have dual HO-share / fee columns.
 * Uses a file flag after first successful migrate so later requests skip SHOW/UPDATE.
 */
function ensureDualMaterialCourseSchema(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    $flagFile = __DIR__ . '/../config/.schema_dual_material_ok';
    if (is_file($flagFile)) {
        return;
    }

    $needsMigrate = false;
    try {
        $courseCols = $pdo->query("SHOW COLUMNS FROM courses")->fetchAll(PDO::FETCH_COLUMN);
        foreach (['ho_share_with_material', 'ho_share_without_material', 'dlc_share_with_material', 'dlc_share_without_material'] as $col) {
            if (!in_array($col, $courseCols, true)) {
                $needsMigrate = true;
                if ($col === 'ho_share_with_material') {
                    $pdo->exec("ALTER TABLE courses ADD COLUMN ho_share_with_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'HO share when student takes course WITH material'");
                } elseif ($col === 'ho_share_without_material') {
                    $pdo->exec("ALTER TABLE courses ADD COLUMN ho_share_without_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'HO share when student takes course WITHOUT material'");
                } elseif ($col === 'dlc_share_with_material') {
                    $pdo->exec("ALTER TABLE courses ADD COLUMN dlc_share_with_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'DLC share when student takes course WITH material'");
                } else {
                    $pdo->exec("ALTER TABLE courses ADD COLUMN dlc_share_without_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'DLC share when student takes course WITHOUT material'");
                }
            }
        }

        // One-time migrate from legacy single ho_share + material_type (only if still needed)
        $pendingLegacy = (int)$pdo->query("
            SELECT COUNT(*) FROM courses
            WHERE COALESCE(ho_share, 0) > 0
              AND COALESCE(ho_share_with_material, 0) = 0
              AND COALESCE(ho_share_without_material, 0) = 0
        ")->fetchColumn();
        if ($pendingLegacy > 0) {
            $needsMigrate = true;
            $pdo->exec("
                UPDATE courses
                SET
                    ho_share_with_material = CASE
                        WHEN COALESCE(material_type, '') = 'With Material' THEN COALESCE(ho_share, 0)
                        ELSE ho_share_with_material
                    END,
                    ho_share_without_material = CASE
                        WHEN COALESCE(material_type, '') <> 'With Material' THEN COALESCE(ho_share, 0)
                        ELSE ho_share_without_material
                    END
                WHERE COALESCE(ho_share, 0) > 0
                  AND COALESCE(ho_share_with_material, 0) = 0
                  AND COALESCE(ho_share_without_material, 0) = 0
            ");
        }
    } catch (Exception $e) {
        error_log('[DualMaterial] courses schema: ' . $e->getMessage());
        return;
    }

    try {
        $admCols = $pdo->query("SHOW COLUMNS FROM admissions")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('dlc_share_snapshot', $admCols, true)) {
            $needsMigrate = true;
            $pdo->exec("ALTER TABLE admissions ADD COLUMN dlc_share_snapshot DECIMAL(10,2) DEFAULT NULL COMMENT 'DLC share locked at admission time'");
        }
    } catch (Exception $e) {
        error_log('[DualMaterial] admissions schema: ' . $e->getMessage());
    }

    try {
        $feeCols = $pdo->query("SHOW COLUMNS FROM atc_course_fees")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('fee_with_material', $feeCols, true)) {
            $needsMigrate = true;
            $pdo->exec("ALTER TABLE atc_course_fees ADD COLUMN fee_with_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'ATC selling fee WITH material'");
        }
        if (!in_array('fee_without_material', $feeCols, true)) {
            $needsMigrate = true;
            $pdo->exec("ALTER TABLE atc_course_fees ADD COLUMN fee_without_material DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT 'ATC selling fee WITHOUT material'");
        }

        $pendingFees = (int)$pdo->query("
            SELECT COUNT(*) FROM atc_course_fees
            WHERE COALESCE(final_fee, 0) > 0
              AND COALESCE(fee_with_material, 0) = 0
              AND COALESCE(fee_without_material, 0) = 0
        ")->fetchColumn();
        if ($pendingFees > 0) {
            $needsMigrate = true;
            $pdo->exec("
                UPDATE atc_course_fees acf
                INNER JOIN courses c ON c.id = acf.course_id
                SET
                    acf.fee_with_material = CASE
                        WHEN COALESCE(c.material_type, '') = 'With Material' THEN COALESCE(acf.final_fee, 0)
                        ELSE acf.fee_with_material
                    END,
                    acf.fee_without_material = CASE
                        WHEN COALESCE(c.material_type, '') <> 'With Material' THEN COALESCE(acf.final_fee, 0)
                        ELSE acf.fee_without_material
                    END
                WHERE COALESCE(acf.final_fee, 0) > 0
                  AND COALESCE(acf.fee_with_material, 0) = 0
                  AND COALESCE(acf.fee_without_material, 0) = 0
            ");
        }
    } catch (Exception $e) {
        error_log('[DualMaterial] atc_course_fees schema: ' . $e->getMessage());
        return;
    }

    // Mark done so future requests skip all of the above
    @file_put_contents($flagFile, date('c') . ($needsMigrate ? " migrated\n" : " ok\n"));
}

/**
 * HO share for a course + material choice.
 * Prefers dedicated columns; falls back to legacy ho_share.
 */
function getHoShareForCourse(PDO $pdo, string $courseName, string $materialType = 'Without Material'): ?float {
    try {
        ensureDualMaterialCourseSchema($pdo);
        $s = $pdo->prepare("
            SELECT ho_share, ho_share_with_material, ho_share_without_material
            FROM courses
            WHERE course_name = ? AND status = 'Active'
            LIMIT 1
        ");
        $s->execute([trim($courseName)]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }

        $with    = (float)($row['ho_share_with_material'] ?? 0);
        $without = (float)($row['ho_share_without_material'] ?? 0);
        $legacy  = (float)($row['ho_share'] ?? 0);

        // Do not cross-fallback between With / Without — a ₹0 option must stay unavailable.
        if ($materialType === 'With Material') {
            if ($with > 0) {
                return $with;
            }
            // Legacy only when dual columns were never set
            if ($with <= 0 && $without <= 0 && $legacy > 0) {
                return $legacy;
            }
            return null;
        }

        if ($without > 0) {
            return $without;
        }
        if ($with <= 0 && $without <= 0 && $legacy > 0) {
            return $legacy;
        }
        return null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * DLC share for a course + material choice (Admin → DLC, per student).
 */
function getDlcShareForCourse(PDO $pdo, string $courseName, string $materialType = 'Without Material'): ?float {
    try {
        ensureDualMaterialCourseSchema($pdo);
        $s = $pdo->prepare("
            SELECT dlc_share_with_material, dlc_share_without_material
            FROM courses
            WHERE course_name = ? AND status = 'Active'
            LIMIT 1
        ");
        $s->execute([trim($courseName)]);
        $row = $s->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $with    = (float)($row['dlc_share_with_material'] ?? 0);
        $without = (float)($row['dlc_share_without_material'] ?? 0);
        // No cross-fallback: DLC amount is per material choice
        if ($materialType === 'With Material') {
            return $with > 0 ? $with : null;
        }
        return $without > 0 ? $without : null;
    } catch (Exception $e) {
        return null;
    }
}

/**
 * Resolve a student's locked DLC share (snapshot preferred).
 */
function resolveStudentDlcShare(array $admission, PDO $pdo): float {
    $snap = isset($admission['dlc_share_snapshot']) ? (float)$admission['dlc_share_snapshot'] : 0;
    if ($snap > 0) {
        return $snap;
    }
    $course = trim((string)($admission['course'] ?? ''));
    if ($course === '') {
        return 0.0;
    }
    $mat = $admission['material_type'] ?? 'Without Material';
    return (float)(getDlcShareForCourse($pdo, $course, $mat) ?? 0);
}

/**
 * Build set of admission IDs whose HO share is paid (Completed share_payments).
 *
 * @return array<int,true>
 */
/**
 * Single “HO share paid” map used everywhere (Abacus grades/certs, hall tickets, pay share, DLC, etc.).
 * Union of:
 *   1) Completed share_payments.student_ids (Razorpay online + Admin cash/UPI receipts)
 *   2) admissions.ho_share_paid = 1 (flag set when those payments complete)
 *
 * @return array<int,true> admission_id => true
 */
function getHoSharePaidAdmissionIds(PDO $pdo, ?int $atcId = null): array {
    ensureSharePaymentSchema($pdo);
    $paid = [];

    // 1) Completed payment receipts (online Razorpay + Admin cash / offline)
    try {
        if ($atcId) {
            $sp = $pdo->prepare("SELECT student_ids FROM share_payments WHERE atc_id = ? AND status = 'Completed'");
            $sp->execute([(int)$atcId]);
        } else {
            $sp = $pdo->query("SELECT student_ids FROM share_payments WHERE status = 'Completed'");
        }
        foreach ($sp->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $ids = json_decode((string)$json, true);
            if (!is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                $id = (int)$id;
                if ($id > 0) {
                    $paid[$id] = true;
                }
            }
        }
    } catch (Exception $e) {}

    // 2) Admissions flag (same unlock if receipt JSON and flag ever diverge)
    try {
        if ($atcId) {
            $st = $pdo->prepare("SELECT id FROM admissions WHERE atc_id = ? AND COALESCE(ho_share_paid, 0) = 1");
            $st->execute([(int)$atcId]);
        } else {
            $st = $pdo->query("SELECT id FROM admissions WHERE COALESCE(ho_share_paid, 0) = 1");
        }
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $paid[$id] = true;
            }
        }
    } catch (Exception $e) {}

    return $paid;
}

/**
 * Calculate DLC earnings summary for one DLC office.
 * Due = sum of DLC share for HO-share-paid students under this DLC's ATCs.
 *
 * @param bool $includeStudents When false (dashboards), skip building the full student list.
 * @return array{due:float,paid:float,pending:float,student_count:int,students:list<array>}
 */
function calculateDlcShareSummary(PDO $pdo, int $dlcId, bool $includeStudents = true): array {
    ensureDualMaterialCourseSchema($pdo);
    $summary = ['due' => 0.0, 'paid' => 0.0, 'pending' => 0.0, 'student_count' => 0, 'students' => []];

    try {
        $paidStmt = $pdo->prepare("
            SELECT COALESCE(SUM(CASE WHEN status='Completed' THEN amount ELSE 0 END),0)
            FROM dlc_share_payments WHERE dlc_id = ?
        ");
        $paidStmt->execute([$dlcId]);
        $summary['paid'] = (float)$paidStmt->fetchColumn();
    } catch (Exception $e) {}

    try {
        $stmt = $pdo->prepare("
            SELECT a.id, a.roll_no, a.registration_id, a.course, a.material_type,
                   a.dlc_share_snapshot, a.admission_date, a.atc_id,
                   TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
                   atc.name AS atc_name
            FROM admissions a
            INNER JOIN atc_centers atc ON atc.id = a.atc_id
            WHERE atc.dlc_id = ? AND a.status = 'Active'
            ORDER BY a.admission_date DESC, a.id DESC
        ");
        $stmt->execute([$dlcId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        return $summary;
    }

    $paidMap = getHoSharePaidAdmissionIds($pdo);

    // Prefetch course DLC shares once (avoids N+1 getDlcShareForCourse)
    $courseShareCache = [];
    try {
        foreach ($pdo->query("SELECT course_name, dlc_share_with_material, dlc_share_without_material FROM courses WHERE status = 'Active'") as $cRow) {
            $ck = mb_strtolower(trim((string)$cRow['course_name']));
            $courseShareCache[$ck . '|with material']    = (float)($cRow['dlc_share_with_material'] ?? 0);
            $courseShareCache[$ck . '|without material'] = (float)($cRow['dlc_share_without_material'] ?? 0);
        }
    } catch (Exception $e) {}

    foreach ($rows as $row) {
        if (!isset($paidMap[(int)$row['id']])) {
            continue;
        }
        $share = isset($row['dlc_share_snapshot']) ? (float)$row['dlc_share_snapshot'] : 0.0;
        if ($share <= 0) {
            $ck = mb_strtolower(trim((string)($row['course'] ?? '')));
            $mat = mb_strtolower(trim((string)($row['material_type'] ?? 'Without Material')));
            $key = $ck . '|' . (($mat === 'with material') ? 'with material' : 'without material');
            $share = (float)($courseShareCache[$key] ?? 0);
        }
        if ($share <= 0) {
            continue;
        }
        $summary['due'] += $share;
        $summary['student_count']++;
        if ($includeStudents) {
            $summary['students'][] = [
                'id'            => (int)$row['id'],
                'roll_no'       => $row['roll_no'],
                'registration_id' => $row['registration_id'] ?? '',
                'student_name'  => trim(preg_replace('/\s+/', ' ', $row['student_name'] ?? '')),
                'course'        => $row['course'],
                'material_type' => $row['material_type'] ?? '',
                'atc_name'      => $row['atc_name'] ?? '',
                'dlc_share'     => $share,
                'admission_date'=> $row['admission_date'] ?? '',
            ];
        }
    }

    $summary['pending'] = max(0, $summary['due'] - $summary['paid']);
    return $summary;
}

/**
 * DLC ops snapshot: unpaid HO shares, pending material/legacy dispatches, ATC performance.
 *
 * @return array{
 *   atcs:list<array>, unpaid_students:list<array>, pending_dispatches:list<array>,
 *   legacy_pending:list<array>, totals:array
 * }
 */
function buildDlcOpsSnapshot(PDO $pdo, int $dlcId): array
{
    ensureSharePaymentSchema($pdo);
    ensureDispatchTables($pdo);

    $empty = [
        'atcs' => [],
        'unpaid_students' => [],
        'pending_dispatches' => [],
        'legacy_pending' => [],
        'totals' => [
            'atc_count' => 0,
            'active_students' => 0,
            'share_paid' => 0,
            'share_unpaid' => 0,
            'unpaid_ho_amount' => 0.0,
            'pending_shipments' => 0,
            'pending_items' => 0,
            'legacy_sent_to_dlc' => 0,
        ],
    ];
    if ($dlcId <= 0) {
        return $empty;
    }

    $atcs = [];
    try {
        $st = $pdo->prepare("
            SELECT id, name, atc_code, city, district, status, contact_person, mobile, email
            FROM atc_centers
            WHERE dlc_id = ?
            ORDER BY name ASC
        ");
        $st->execute([$dlcId]);
        $atcs = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        return $empty;
    }

    $atcIds = array_values(array_filter(array_map(static fn($a) => (int)$a['id'], $atcs), static fn($id) => $id > 0));
    $byAtc = [];
    foreach ($atcs as $a) {
        $aid = (int)$a['id'];
        $byAtc[$aid] = [
            'id' => $aid,
            'name' => (string)($a['name'] ?? ''),
            'atc_code' => (string)($a['atc_code'] ?? ''),
            'city' => (string)($a['city'] ?? ''),
            'district' => (string)($a['district'] ?? ''),
            'status' => (string)($a['status'] ?? ''),
            'active_students' => 0,
            'share_paid' => 0,
            'share_unpaid' => 0,
            'unpaid_ho_amount' => 0.0,
            'pending_shipments' => 0,
            'pending_items' => 0,
            'paid_pct' => 0.0,
        ];
    }

    $unpaidStudents = [];
    $totals = $empty['totals'];
    $totals['atc_count'] = count($atcIds);

    if ($atcIds !== []) {
        $ph = implode(',', array_fill(0, count($atcIds), '?'));
        $admissions = [];
        try {
            $st = $pdo->prepare("
                SELECT a.id, a.atc_id, a.roll_no, a.registration_id, a.course, a.material_type,
                       a.first_name, a.middle_name, a.last_name,
                       COALESCE(a.ho_share_snapshot, 0) AS ho_share_snapshot,
                       COALESCE(a.ho_share_paid, 0) AS ho_share_paid
                FROM admissions a
                WHERE a.atc_id IN ($ph) AND a.status = 'Active'
                ORDER BY a.atc_id ASC, a.first_name ASC, a.id ASC
            ");
            $st->execute($atcIds);
            $admissions = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            $admissions = [];
        }

        // Paid maps per ATC (Razorpay + Admin cash + flag)
        $paidGlobal = [];
        foreach ($atcIds as $aid) {
            foreach (getHoSharePaidAdmissionIds($pdo, $aid) as $sid => $_t) {
                $paidGlobal[(int)$sid] = true;
            }
        }

        $sharePackCache = [];
        foreach ($admissions as $row) {
            $aid = (int)$row['atc_id'];
            $sid = (int)$row['id'];
            if (!isset($byAtc[$aid])) {
                continue;
            }
            $byAtc[$aid]['active_students']++;
            $totals['active_students']++;
            $isPaid = isset($paidGlobal[$sid]);
            if ($isPaid) {
                $byAtc[$aid]['share_paid']++;
                $totals['share_paid']++;
                continue;
            }
            $byAtc[$aid]['share_unpaid']++;
            $totals['share_unpaid']++;

            if (!isset($sharePackCache[$aid])) {
                $sharePackCache[$aid] = buildHoShareAmountMap($pdo, $aid);
            }
            $pack = $sharePackCache[$aid];
            $snap = ((float)$row['ho_share_snapshot'] > 0) ? (float)$row['ho_share_snapshot'] : null;
            $amt = resolveAdmissionHoShareAmount(
                (string)$row['course'],
                $pack['map'],
                (float)$pack['default'],
                $snap,
                $row['material_type'] ?? null
            );
            $byAtc[$aid]['unpaid_ho_amount'] += $amt;
            $totals['unpaid_ho_amount'] += $amt;

            $name = function_exists('studentDisplayNameFrom')
                ? studentDisplayNameFrom($row)
                : trim(trim((string)($row['first_name'] ?? '')) . ' ' . trim((string)($row['last_name'] ?? '')));
            $unpaidStudents[] = [
                'admission_id' => $sid,
                'atc_id' => $aid,
                'atc_name' => $byAtc[$aid]['name'],
                'student_name' => $name,
                'reg_id' => trim((string)($row['registration_id'] ?? '')) ?: trim((string)($row['roll_no'] ?? '')),
                'course' => (string)($row['course'] ?? ''),
                'ho_share' => $amt,
            ];
        }

        // Pending material shipments for DLC ATCs
        $pendingDispatches = [];
        try {
            $st = $pdo->prepare("
                SELECT md.id, md.dispatch_id, md.atc_id, md.dispatch_date, md.status, md.tracking_id, md.postal_service,
                       atc.name AS atc_name,
                       (SELECT COUNT(*) FROM dispatch_items di WHERE di.dispatch_id = md.id) AS item_count,
                       (SELECT COUNT(*) FROM dispatch_items di WHERE di.dispatch_id = md.id AND di.status = 'Pending') AS pending_item_count
                FROM material_dispatches md
                INNER JOIN atc_centers atc ON atc.id = md.atc_id
                WHERE md.atc_id IN ($ph)
                  AND (
                        md.status IN ('Pending', 'Dispatched')
                     OR EXISTS (
                            SELECT 1 FROM dispatch_items di
                            WHERE di.dispatch_id = md.id AND di.status = 'Pending'
                        )
                  )
                ORDER BY md.dispatch_date DESC, md.id DESC
                LIMIT 200
            ");
            $st->execute($atcIds);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
                $aid = (int)$row['atc_id'];
                $pendingItems = (int)($row['pending_item_count'] ?? 0);
                if (isset($byAtc[$aid])) {
                    $byAtc[$aid]['pending_shipments']++;
                    $byAtc[$aid]['pending_items'] += $pendingItems;
                }
                $totals['pending_shipments']++;
                $totals['pending_items'] += $pendingItems;
                $pendingDispatches[] = [
                    'id' => (int)$row['id'],
                    'dispatch_id' => (string)($row['dispatch_id'] ?? ''),
                    'atc_id' => $aid,
                    'atc_name' => (string)($row['atc_name'] ?? ''),
                    'dispatch_date' => (string)($row['dispatch_date'] ?? ''),
                    'status' => (string)($row['status'] ?? ''),
                    'tracking_id' => (string)($row['tracking_id'] ?? ''),
                    'postal_service' => (string)($row['postal_service'] ?? ''),
                    'item_count' => (int)($row['item_count'] ?? 0),
                    'pending_item_count' => $pendingItems,
                ];
            }
        } catch (Exception $e) {
            $pendingDispatches = [];
        }
    } else {
        $pendingDispatches = [];
    }

    // Legacy courier dispatches awaiting DLC forward
    $legacyPending = [];
    try {
        $st = $pdo->prepare("
            SELECT d.id, d.dispatch_no, d.status, d.tracking_number, d.created_at,
                   atc.name AS atc_name, atc.id AS atc_id
            FROM dispatches d
            LEFT JOIN atc_centers atc ON atc.id = d.atc_id
            WHERE d.dlc_id = ? AND d.status = 'Sent to DLC'
            ORDER BY d.created_at DESC
            LIMIT 100
        ");
        $st->execute([$dlcId]);
        $legacyPending = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $totals['legacy_sent_to_dlc'] = count($legacyPending);
    } catch (Exception $e) {
        $legacyPending = [];
    }

    foreach ($byAtc as &$row) {
        $active = (int)$row['active_students'];
        $row['paid_pct'] = $active > 0
            ? round(((int)$row['share_paid'] / $active) * 100, 1)
            : 0.0;
    }
    unset($row);

    // Sort ATC performance: most unpaid first, then name
    $atcList = array_values($byAtc);
    usort($atcList, static function ($a, $b) {
        if ((int)$b['share_unpaid'] !== (int)$a['share_unpaid']) {
            return (int)$b['share_unpaid'] <=> (int)$a['share_unpaid'];
        }
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });

    // Cap unpaid list for UI
    if (count($unpaidStudents) > 150) {
        $unpaidStudents = array_slice($unpaidStudents, 0, 150);
    }

    return [
        'atcs' => $atcList,
        'unpaid_students' => $unpaidStudents,
        'pending_dispatches' => $pendingDispatches,
        'legacy_pending' => $legacyPending,
        'totals' => $totals,
    ];
}

/**
 * Master course types — also used as ATC center-type visibility.
 * Combo centers (e.g. "Abacus + IT") see every listed type they include.
 *
 * @return list<string>
 */
function masterCourseTypes(): array {
    return ['Abacus', 'Vedic Maths', 'IT', 'Typing'];
}

/**
 * Full ATC center_type dropdown values (master types + common combos).
 *
 * @return list<string>
 */
function atcCenterTypeOptions(): array {
    return [
        'Abacus',
        'Vedic Maths',
        'IT',
        'Typing',
        'Abacus + IT',
        'Abacus + Vedic Maths',
        'Vedic Maths + IT',
        'Abacus + Vedic Maths + IT',
        'Typing + IT',
    ];
}

function getAtcCenterType(PDO $pdo, ?int $atcId): string {
    if (!$atcId) {
        return '';
    }
    static $cache = [];
    if (array_key_exists($atcId, $cache)) {
        return $cache[$atcId];
    }
    $st = $pdo->prepare('SELECT center_type FROM atc_centers WHERE id = ? LIMIT 1');
    $st->execute([$atcId]);
    $cache[$atcId] = (string)($st->fetchColumn() ?: '');
    return $cache[$atcId];
}

/**
 * Course types an ATC of this center_type is allowed to see.
 *
 * @return list<string>
 */
function courseTypesForCenter(?string $centerType): array {
    $raw = strtolower(trim((string)$centerType));
    if ($raw === '') {
        return [];
    }
    $types = [];
    if (str_contains($raw, 'abacus')) {
        $types[] = 'Abacus';
    }
    if (str_contains($raw, 'vedic')) {
        $types[] = 'Vedic Maths';
    }
    if (str_contains($raw, 'typing')) {
        $types[] = 'Typing';
    }
    // Word-boundary IT so "Typing" alone does not count as IT
    if (preg_match('/(^|[^a-z])it([^a-z]|$)/', $raw) || str_contains($raw, 'all three')) {
        $types[] = 'IT';
    }
    return $types;
}

/**
 * SQL fragment so ATCs only see courses for their center type.
 * Never falls back to showing every course.
 *
 * @return array{0:string,1:list<string>}
 */
function courseVisibilitySql(?string $centerType, string $column = 'c.course_type', ?int $atcId = null, ?PDO $pdo = null): array {
    $types = courseTypesForCenter($centerType);
    if ($types === []) {
        return [' AND 1=0', []];
    }
    $ph = implode(',', array_fill(0, count($types), '?'));
    $sql = " AND {$column} IN ($ph)";
    $params = $types;

    if ($atcId !== null && $atcId > 0) {
        if ($pdo instanceof PDO) {
            ensureCourseAtcVisibilitySchema($pdo);
        }
        // all (default) = every ATC of that center type; specific = only mapped ATCs
        $sql .= " AND (
            COALESCE(c.visibility_scope, 'all') <> 'specific'
            OR EXISTS (
                SELECT 1 FROM course_atc_visibility cav
                WHERE cav.course_id = c.id AND cav.atc_id = ?
            )
        )";
        $params[] = $atcId;
    }

    return [$sql, $params];
}

/**
 * Normalize course name for storage (keeps intentional line breaks for typing titles).
 */
function normalizeCourseNameInput(string $name): string
{
    $name = str_replace(["\r\n", "\r"], "\n", $name);
    $name = preg_replace('/[^\S\n]+/u', ' ', $name) ?? $name;
    $name = preg_replace("/\n{3,}/", "\n\n", $name) ?? $name;
    return trim($name);
}

/** Encode course name for HTML option/input value (preserves line breaks). */
function courseNameForHtmlAttr(string $name): string
{
    return str_replace(["\r\n", "\r", "\n"], '&#10;', htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
}

/** Single-line label for dropdowns / compact UI. */
function courseNameForHtmlText(string $name): string
{
    return htmlspecialchars(trim(preg_replace('/\s+/u', ' ', $name) ?? $name), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Widen course name columns so long typing titles fit
 * (e.g. course + "Typing Speed - 30 WPM … 9000 KPH").
 */
function ensureCourseNameColumnWidth(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $widen = static function (PDO $pdo, string $table, string $column) {
            $st = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
            $col = $st ? $st->fetch(PDO::FETCH_ASSOC) : null;
            if (!$col) {
                return;
            }
            $type = strtolower((string)($col['Type'] ?? ''));
            if (preg_match('/^varchar\((\d+)\)$/', $type, $m) && (int)$m[1] >= 500) {
                return;
            }
            if (str_starts_with($type, 'text') || str_starts_with($type, 'mediumtext') || str_starts_with($type, 'longtext')) {
                return;
            }
            $pdo->exec("ALTER TABLE `{$table}` MODIFY COLUMN `{$column}` VARCHAR(500) NOT NULL DEFAULT ''");
        };
        $widen($pdo, 'courses', 'course_name');
        try {
            $widen($pdo, 'admissions', 'course');
        } catch (Throwable $e) {
            // admissions.course may already be TEXT / different nullability
            try {
                $pdo->exec("ALTER TABLE admissions MODIFY COLUMN course VARCHAR(500) NULL");
            } catch (Throwable $e2) {
            }
        }
        foreach (['inquiries', 'telephonic_inquiries'] as $inqTbl) {
            try {
                $widen($pdo, $inqTbl, 'interested_course');
            } catch (Throwable $e3) {
            }
        }
    } catch (Throwable $e) {
        // non-fatal
    }
}

/**
 * Normalize a course title for reliable matching across enquiries, admissions,
 * and course dropdowns (decodes HTML entities, collapses CR/LF/whitespace,
 * normalizes dashes, trims, lowercases).
 */
function normalizeCourseNameForMatch(string $value): string
{
    $value = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $value = str_replace(["\xE2\x80\x93", "\xE2\x80\x94", "\xC2\xA0", "\r", "\n", "\t"], ['-', '-', ' ', ' ', ' ', ' '], $value);
    $value = preg_replace('/\s+/u', ' ', trim($value)) ?? trim($value);
    return mb_strtolower($value, 'UTF-8');
}

/**
 * Pick the best matching option index from buildCourseMaterialOptions() rows.
 * Handles With-Material-only courses, multiline/entity/dash differences, and
 * previously truncated enquiry course names (only when uniquely matched).
 * Returns -1 when no safe match exists.
 */
function matchCourseOptionIndex(array $options, string $targetCourse): int
{
    $target = normalizeCourseNameForMatch($targetCourse);
    if ($target === '' || empty($options)) {
        return -1;
    }

    // 1. Exact normalized match preferring Without Material
    foreach ($options as $idx => $opt) {
        $name = (string)($opt['course_name'] ?? $opt['value'] ?? '');
        if (normalizeCourseNameForMatch($name) === $target && ($opt['material_type'] ?? '') === 'Without Material') {
            return (int)$idx;
        }
    }
    // 2. Exact normalized match with any material type (e.g. With Material-only courses)
    foreach ($options as $idx => $opt) {
        $name = (string)($opt['course_name'] ?? $opt['value'] ?? '');
        if (normalizeCourseNameForMatch($name) === $target) {
            return (int)$idx;
        }
    }
    // 3. Unique substring / truncated-prefix fallback (never picks an ambiguous course like ENG 30 vs ENG 40)
    $matches = [];
    $matchedNames = [];
    foreach ($options as $idx => $opt) {
        $optNorm = normalizeCourseNameForMatch((string)($opt['course_name'] ?? $opt['value'] ?? ''));
        if ($optNorm !== '' && (str_contains($optNorm, $target) || str_contains($target, $optNorm))) {
            $matches[(int)$idx] = $opt;
            $matchedNames[$optNorm] = true;
        }
    }
    if (count($matchedNames) === 1) {
        foreach ($matches as $idx => $opt) {
            if (($opt['material_type'] ?? '') === 'Without Material') {
                return (int)$idx;
            }
        }
        return (int)array_key_first($matches);
    }
    return -1;
}

/**
 * Ensure courses.visibility_scope + course_atc_visibility mapping table.
 */
function ensureCourseAtcVisibilitySchema(PDO $pdo): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $cols = $pdo->query('SHOW COLUMNS FROM courses')->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('visibility_scope', $cols, true)) {
            $pdo->exec("ALTER TABLE courses ADD COLUMN visibility_scope VARCHAR(20) NOT NULL DEFAULT 'all' COMMENT 'all=all centers of type; specific=only mapped ATCs'");
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS course_atc_visibility (
                id INT AUTO_INCREMENT PRIMARY KEY,
                course_id INT NOT NULL,
                atc_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_course_atc (course_id, atc_id),
                KEY idx_cav_atc (atc_id),
                KEY idx_cav_course (course_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (Exception $e) {
        error_log('[CourseAtcVis] ' . $e->getMessage());
    }
}

/**
 * Whether a course row is visible to a given ATC (center type + optional specific list).
 */
function courseIsVisibleToAtc(PDO $pdo, array $course, int $atcId, ?string $centerType = null): bool {
    ensureCourseAtcVisibilitySchema($pdo);
    if ($atcId <= 0) {
        return false;
    }
    if ($centerType === null) {
        $centerType = getAtcCenterType($pdo, $atcId);
    }
    if (!courseIsVisibleToCenter($course['course_type'] ?? '', $centerType)) {
        return false;
    }
    $scope = strtolower(trim((string)($course['visibility_scope'] ?? '')));
    $courseId = (int)($course['id'] ?? 0);
    if ($scope === '' && $courseId > 0) {
        try {
            $st = $pdo->prepare('SELECT visibility_scope FROM courses WHERE id = ? LIMIT 1');
            $st->execute([$courseId]);
            $scope = strtolower(trim((string)($st->fetchColumn() ?: 'all')));
        } catch (Exception $e) {
            $scope = 'all';
        }
    }
    if ($scope === '') {
        $scope = 'all';
    }
    if ($scope !== 'specific') {
        return true;
    }
    if ($courseId <= 0) {
        return false;
    }
    $st = $pdo->prepare('SELECT 1 FROM course_atc_visibility WHERE course_id = ? AND atc_id = ? LIMIT 1');
    $st->execute([$courseId, $atcId]);
    return (bool)$st->fetchColumn();
}

function courseIsVisibleToCenter(?string $courseType, ?string $centerType): bool {
    $type = trim((string)$courseType);
    return $type !== '' && in_array($type, courseTypesForCenter($centerType), true);
}

/**
 * Build With/Without course dropdown options from an ATC fee row.
 * Only includes variants where the ATC fee is > 0.
 *
 * @return list<array{label:string,course_name:string,material_type:string,fee:float,language:?string,course_type:?string,duration:?string}>
 */
function buildCourseMaterialOptions(array $course): array {
    $name     = (string)($course['course_name'] ?? '');
    $duration = (string)($course['duration'] ?? '');
    $lang     = $course['material_language'] ?? 'English';
    $type     = $course['course_type'] ?? '';
    $feeWith  = (float)($course['fee_with_material'] ?? 0);
    $feeWithout = (float)($course['fee_without_material'] ?? 0);
    $legacyFee  = (float)($course['fees'] ?? $course['final_fee'] ?? 0);
    $hoWith     = (float)($course['ho_share_with_material'] ?? 0);
    $hoWithout  = (float)($course['ho_share_without_material'] ?? 0);
    $legacyHo   = (float)($course['ho_share'] ?? 0);

    // Legacy fallback: single final_fee mapped by old material_type
    if ($feeWith <= 0 && $feeWithout <= 0 && $legacyFee > 0) {
        if (($course['material_type'] ?? '') === 'With Material') {
            $feeWith = $legacyFee;
        } else {
            $feeWithout = $legacyFee;
        }
    }

    // Legacy HO share: only when dual HO columns were never set
    if ($hoWith <= 0 && $hoWithout <= 0 && $legacyHo > 0) {
        if (($course['material_type'] ?? '') === 'With Material') {
            $hoWith = $legacyHo;
        } else {
            $hoWithout = $legacyHo;
        }
    }

    $options = [];
    $suffix  = $duration !== '' ? " ({$duration})" : '';

    // Offer With Material only when ATC fee AND HO share for that option are both set (> 0)
    if ($feeWith > 0 && $hoWith > 0) {
        $options[] = [
            'label'         => $name . $suffix . ' — With Material (₹' . number_format($feeWith, 0) . ')',
            'course_name'   => $name,
            'material_type' => 'With Material',
            'fee'           => $feeWith,
            'language'      => $lang ?: 'English',
            'course_type'   => $type,
            'duration'      => $duration,
        ];
    }
    // Offer Without Material only when ATC fee AND HO share for that option are both set (> 0)
    if ($feeWithout > 0 && $hoWithout > 0) {
        $options[] = [
            'label'         => $name . $suffix . ' — Without Material (₹' . number_format($feeWithout, 0) . ')',
            'course_name'   => $name,
            'material_type' => 'Without Material',
            'fee'           => $feeWithout,
            'language'      => $lang ?: 'English',
            'course_type'   => $type,
            'duration'      => $duration,
        ];
    }

    return $options;
}

// ─────────────────────────────────────────────────────────────────────────────
// PAGINATION (server-side)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Read page/per_page from the query string.
 *
 * @param string $pageKey Query key for page number (use different keys when
 *                        multiple pagers share one page, e.g. atc_page / page).
 * @return array{page:int,per_page:int,offset:int,page_key:string}
 */
function paginationParams(int $defaultPerPage = 25, int $maxPerPage = 100, string $pageKey = 'page'): array {
    $page    = max(1, (int)($_GET[$pageKey] ?? 1));
    $perPage = (int)($_GET['per_page'] ?? $defaultPerPage);
    if ($perPage < 5) {
        $perPage = $defaultPerPage;
    }
    if ($perPage > $maxPerPage) {
        $perPage = $maxPerPage;
    }
    return [
        'page'     => $page,
        'per_page' => $perPage,
        'offset'   => ($page - 1) * $perPage,
        'page_key' => $pageKey,
    ];
}

/**
 * Build pagination meta from a total row count.
 *
 * @return array{page:int,per_page:int,offset:int,total:int,total_pages:int,from:int,to:int,page_key:string}
 */
function paginationMeta(int $total, ?array $params = null): array {
    $params = $params ?? paginationParams();
    $totalPages = max(1, (int)ceil($total / max(1, $params['per_page'])));
    $page = min($params['page'], $totalPages);
    $offset = ($page - 1) * $params['per_page'];
    $from = $total === 0 ? 0 : $offset + 1;
    $to   = min($total, $offset + $params['per_page']);

    return [
        'page'        => $page,
        'per_page'    => $params['per_page'],
        'offset'      => $offset,
        'total'       => $total,
        'total_pages' => $totalPages,
        'from'        => $from,
        'to'          => $to,
        'page_key'    => $params['page_key'] ?? 'page',
    ];
}

/**
 * Build a page URL while preserving current query params.
 */
function paginationUrl(int $page, array $extra = [], string $pageKey = 'page'): string {
    $query = array_merge($_GET, $extra, [$pageKey => $page]);
    // Drop empty noise
    foreach ($query as $k => $v) {
        if ($v === '' || $v === null) {
            unset($query[$k]);
        }
    }
    $qs = http_build_query($query);
    $path = strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '';
    return $path . ($qs !== '' ? '?' . $qs : '');
}

/**
 * Render a compact pagination bar. Safe to echo directly.
 * Styles are injected once inline so every page looks correct
 * even if CSS files are cached or missing on the host.
 */
function renderPagination(array $meta, string $itemLabel = 'records'): string {
    if (($meta['total'] ?? 0) <= 0) {
        return '';
    }

    $page       = (int)$meta['page'];
    $totalPages = (int)$meta['total_pages'];
    $from       = (int)$meta['from'];
    $to         = (int)$meta['to'];
    $total      = (int)$meta['total'];
    $pageKey    = (string)($meta['page_key'] ?? 'page');

    static $pagerCssPrinted = false;
    $html = '';
    if (!$pagerCssPrinted) {
        $pagerCssPrinted = true;
        $html .= <<<'CSS'
<style id="gyanam-pager-css">
.pager{display:flex;align-items:center;justify-content:space-between;gap:1rem;flex-wrap:wrap;margin-top:1rem;padding:.9rem 1.1rem;background:#fff;border:1.5px solid #e5e7eb;border-radius:12px;box-sizing:border-box}
.pager-info{font-size:.8rem;color:#6b7280;font-weight:600;line-height:1.4}
.pager-info strong{color:#1f2937;font-weight:800}
.pager-controls{display:flex;align-items:center;gap:.4rem;flex-wrap:wrap;margin-left:auto}
.pager .pager-btn,a.pager-btn,span.pager-btn{display:inline-flex!important;align-items:center;justify-content:center;min-width:36px;height:36px;padding:0 .75rem;border-radius:9px;border:1.5px solid #e5e7eb;background:#fff;color:#374151!important;font-size:.78rem;font-weight:700;text-decoration:none!important;font-family:inherit;line-height:1;box-sizing:border-box;cursor:pointer;transition:border-color .15s,background .15s,color .15s,box-shadow .15s}
a.pager-btn:hover{border-color:#a5b4fc!important;background:#eef2ff!important;color:#3730a3!important}
.pager .pager-btn.active,span.pager-btn.active{background:linear-gradient(135deg,#4361ee,#3730a3)!important;border-color:#3730a3!important;color:#fff!important;box-shadow:0 3px 10px rgba(67,97,238,.25);cursor:default}
.pager .pager-btn.disabled,span.pager-btn.disabled{opacity:.42;cursor:not-allowed;pointer-events:none;background:#f8fafc!important;color:#9ca3af!important;border-color:#e5e7eb!important}
.pager-ellipsis{color:#9ca3af;font-weight:700;padding:0 .15rem;user-select:none}
@media (max-width:640px){.pager{justify-content:center}.pager-info{width:100%;text-align:center}.pager-controls{margin-left:0;justify-content:center}}
</style>
CSS;
    }

    $html .= '<div class="pager" role="navigation" aria-label="Pagination">';
    $html .= '<div class="pager-info">Showing <strong>' . $from . '–' . $to . '</strong> of <strong>' . number_format($total) . '</strong> ' . htmlspecialchars($itemLabel) . '</div>';
    $html .= '<div class="pager-controls">';

    // Prev
    if ($page <= 1) {
        $html .= '<span class="pager-btn disabled" aria-disabled="true">‹ Prev</span>';
    } else {
        $html .= '<a class="pager-btn" href="' . htmlspecialchars(paginationUrl($page - 1, [], $pageKey)) . '">‹ Prev</a>';
    }

    // Page window (max ~7 numbers)
    $window = 2;
    $start  = max(1, $page - $window);
    $end    = min($totalPages, $page + $window);
    if ($start > 1) {
        $html .= '<a class="pager-btn" href="' . htmlspecialchars(paginationUrl(1, [], $pageKey)) . '">1</a>';
        if ($start > 2) {
            $html .= '<span class="pager-ellipsis">…</span>';
        }
    }
    for ($i = $start; $i <= $end; $i++) {
        if ($i === $page) {
            $html .= '<span class="pager-btn active" aria-current="page">' . $i . '</span>';
        } else {
            $html .= '<a class="pager-btn" href="' . htmlspecialchars(paginationUrl($i, [], $pageKey)) . '">' . $i . '</a>';
        }
    }
    if ($end < $totalPages) {
        if ($end < $totalPages - 1) {
            $html .= '<span class="pager-ellipsis">…</span>';
        }
        $html .= '<a class="pager-btn" href="' . htmlspecialchars(paginationUrl($totalPages, [], $pageKey)) . '">' . $totalPages . '</a>';
    }

    // Next
    if ($page >= $totalPages) {
        $html .= '<span class="pager-btn disabled" aria-disabled="true">Next ›</span>';
    } else {
        $html .= '<a class="pager-btn" href="' . htmlspecialchars(paginationUrl($page + 1, [], $pageKey)) . '">Next ›</a>';
    }

    $html .= '</div></div>';
    return $html;
}

// ─────────────────────────────────────────────────────────────────────────────
// AUTH CERTIFICATES (Abacus/Vedic vs IT by ATC center_type)
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Which authorization certificate variants an ATC should receive.
 *
 * Rules:
 *  - Abacus and/or Vedic Maths only → Abacus (Gyanam) cert
 *  - IT and/or Typing only → IT (GIIT) cert
 *  - Any mix that includes IT + (Abacus|Vedic) → both certs
 *
 * @return list<array{variant:string,label:string,brand:string,course_line:string,code_prefix:string}>
 */
function atcAuthCertificateVariants(?string $centerType): array {
    $t = strtolower(trim((string)$centerType));
    $t = str_replace(['_', '/'], ['+', '+'], $t);
    $t = preg_replace('/\s+/', ' ', $t) ?? $t;

    $hasAbacus = str_contains($t, 'abacus');
    $hasVedic  = str_contains($t, 'vedic');
    $hasTyping = str_contains($t, 'typing');
    $hasIt     = (bool)preg_match('/(?<![a-z])it(?![a-z])/', $t) || $hasTyping;

    // Normalize common labels
    if ($t === 'it' || $t === 'i.t' || $t === 'i.t.') {
        $hasIt = true;
    }

    $variants = [];

    if ($hasAbacus || $hasVedic) {
        $variants[] = [
            'variant'     => 'abacus',
            'label'       => $hasVedic ? 'Vedic Maths Authorization' : 'Abacus Authorization',
            'brand'       => $hasVedic ? 'Gyanam Vedic Maths' : 'Gyanam Abacus',
            'course_line' => $hasVedic
                ? 'Conducting our Gyanam Vedic Maths Academy'
                : 'Conducting our Gyanam Abacus Academy',
            'code_prefix' => 'Gyanam ATC-',
        ];
    }

    if ($hasIt) {
        $variants[] = [
            'variant'     => 'it',
            'label'       => 'IT Authorization',
            'brand'       => 'GIIT',
            'course_line' => 'Conducting our IT Courses',
            'code_prefix' => 'GIIT ATC-',
        ];
    }

    // Unknown type → default IT (legacy behaviour)
    if (!$variants) {
        $variants[] = [
            'variant'     => 'it',
            'label'       => 'IT Authorization',
            'brand'       => 'GIIT',
            'course_line' => 'Conducting our IT Courses',
            'code_prefix' => 'GIIT ATC-',
        ];
    }

    return $variants;
}

/** Absolute path to PDF template for a cert variant, or null if missing. */
function atcAuthCertificateTemplatePath(string $variant): ?string {
    $base = __DIR__ . '/../assets/templates/';
    if ($variant === 'abacus') {
        foreach (['gyanam_abacus_auth_certificate.pdf', 'abacus_auth_certificate.pdf'] as $f) {
            if (is_file($base . $f)) {
                return $base . $f;
            }
        }
        return null;
    }
    // IT / GIIT
    $it = $base . 'giit_auth_certificate.pdf';
    return is_file($it) ? $it : null;
}

/**
 * Brand logo variant for printed forms (admission form, etc.).
 *
 * - Prefer course_type / course name when it clearly signals Abacus/Vedic vs IT
 * - Otherwise: Abacus/Vedic-only → abacus; IT-only → it; both → course then IT default
 *
 * @return 'it'|'abacus'
 */
function admissionFormBrandVariant(?string $centerType, ?string $courseName = null, ?string $courseType = null): string {
    $variants = atcAuthCertificateVariants($centerType);
    $codes = array_column($variants, 'variant');
    $hasIt = in_array('it', $codes, true);
    $hasAbacus = in_array('abacus', $codes, true);

    $hint = strtolower(trim((string)$courseType));
    if ($hint === '' && $courseName !== null && $courseName !== '') {
        $hint = strtolower($courseName);
    }

    $courseIsAbacus = $hint !== '' && (str_contains($hint, 'abacus') || str_contains($hint, 'vedic'));
    $courseIsIt = $hint !== '' && (
        $hint === 'it'
        || (bool)preg_match('/(?<![a-z])it(?![a-z])/', $hint)
        || (bool)preg_match('/\b(ccc|cccp|dca|ms\-?cit|tally|programming|computer|software|hardware|typing|excel|wordpress|python|java|c\+\+|html|css)\b/i', $hint)
    );

    // Dual center (or unknown): follow the course when we can tell
    if ($hasIt && $hasAbacus) {
        if ($courseIsAbacus) {
            return 'abacus';
        }
        if ($courseIsIt) {
            return 'it';
        }
        return 'it';
    }

    // Single-type centers still respect an obvious opposite course signal when both brands exist in variants list
    if ($courseIsAbacus && $hasAbacus) {
        return 'abacus';
    }
    if ($courseIsIt && $hasIt) {
        return 'it';
    }

    if ($hasAbacus && !$hasIt) {
        return 'abacus';
    }

    return 'it';
}

/**
 * Absolute filesystem path to GIIT or Gyanam Abacus logo (for embedding / print).
 */
function admissionFormBrandLogoPath(string $variant): string {
    $baseFs = __DIR__ . '/../assets/';
    $candidates = $variant === 'abacus'
        ? ['gyanam_abacus_logo.png', 'abacus_logo.png', 'logo.png']
        // Prefer cache-busted brand filename first, then legacy name
        : ['giit_brand_logo.png', 'giit_logo.png', 'logo.png'];

    foreach ($candidates as $file) {
        $path = $baseFs . $file;
        if (is_file($path)) {
            return $path;
        }
    }

    return $baseFs . 'logo.png';
}

/**
 * Web-relative path (from atc/ pages) to GIIT or Gyanam Abacus logo.
 * Prefers brand-specific assets; falls back to assets/logo.png.
 * Adds filemtime cache-buster so logo updates show immediately.
 */
function admissionFormBrandLogoUrl(string $variant, string $fromDir = 'atc'): string {
    $prefix = $fromDir === 'atc' ? '../assets/' : ($fromDir === 'admin' ? '../assets/' : 'assets/');
    $path = admissionFormBrandLogoPath($variant);
    $file = basename($path);
    $ver = @filemtime($path) ?: time();
    return $prefix . $file . '?v=' . $ver;
}

/**
 * data: URI for brand logo — reliable in print/PDF (no relative-path fetch).
 */
function admissionFormBrandLogoDataUri(string $variant): string {
    $path = admissionFormBrandLogoPath($variant);
    $raw = @file_get_contents($path);
    if ($raw === false) {
        return admissionFormBrandLogoUrl($variant);
    }
    $mime = 'image/png';
    if (function_exists('mime_content_type')) {
        $detected = @mime_content_type($path);
        if (is_string($detected) && $detected !== '') {
            $mime = $detected;
        }
    }
    return 'data:' . $mime . ';base64,' . base64_encode($raw);
}

// ─────────────────────────────────────────────────────────────────────────────
// PERFORMANCE HELPERS (schema flags, image optimize, indexes)
// ─────────────────────────────────────────────────────────────────────────────

function schemaFlagPath(string $name): string {
    return __DIR__ . '/../config/.' . ltrim($name, '.');
}

function isSchemaFlagSet(string $name): bool {
    return is_file(schemaFlagPath($name));
}

function markSchemaFlag(string $name): void {
    @file_put_contents(schemaFlagPath($name), date('c') . "\n");
}

/** Short shared cache so dashboards do not repeat the same queries for every login. */
function portalCacheDir(): string {
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gyanam_portal_cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function portalCacheGet(string $key, int $ttlSeconds) {
    $path = portalCacheDir() . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $bucket = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($bucket) || ($bucket['key'] ?? '') !== $key || !array_key_exists('data', $bucket)) {
        return null;
    }
    if ((time() - (int)($bucket['at'] ?? 0)) > $ttlSeconds) {
        return null;
    }
    return $bucket['data'];
}

function portalCacheSet(string $key, $data): void {
    $json = json_encode(['at' => time(), 'key' => $key, 'data' => $data]);
    if ($json === false) {
        return;
    }
    $path = portalCacheDir() . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
    @file_put_contents($path, $json, LOCK_EX);
}

/** Allowed franchise payment modes on ATC create/edit. */
function atcFranchisePaymentModes(): array {
    return ['Cash', 'UPI', 'Cheque', 'Bank Transfer', 'Other'];
}

function parseOptionalMoney($raw): ?float {
    if ($raw === '' || $raw === null) {
        return null;
    }
    return (float)$raw;
}

/**
 * Ensure ATC franchise + DLC share columns exist (once via flag).
 */
function ensureAtcFranchisePaymentSchema(PDO $pdo): void {
    if (isSchemaFlagSet('schema_atc_franchise_pay_v2')) {
        return;
    }
    $cols = [
        'franchise_fees'             => 'DECIMAL(12,2) DEFAULT NULL',
        'franchise_amount_received'  => 'DECIMAL(12,2) DEFAULT NULL',
        'franchise_payment_mode'     => 'VARCHAR(30) DEFAULT NULL',
        'franchise_paid_date'        => 'DATE DEFAULT NULL',
        'franchise_payment_ref'      => 'VARCHAR(80) DEFAULT NULL',
        'dlc_share_amount'           => 'DECIMAL(12,2) DEFAULT NULL',
    ];
    try {
        $existing = $pdo->query('SHOW COLUMNS FROM atc_centers')->fetchAll(PDO::FETCH_COLUMN);
        foreach ($cols as $col => $def) {
            if (!in_array($col, $existing, true)) {
                $pdo->exec("ALTER TABLE atc_centers ADD COLUMN `$col` $def");
            }
        }
        markSchemaFlag('schema_atc_franchise_pay_v2');
    } catch (Exception $e) {
        error_log('[ATC franchise schema] ' . $e->getMessage());
    }
}

/**
 * Admin ATC onboarding enquiries (convert → ATC center), similar to student inquiries.
 */
function ensureAtcOnboardingEnquirySchema(PDO $pdo): void {
    if (isSchemaFlagSet('schema_atc_onboarding_enq_v1')) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS atc_onboarding_enquiries (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                center_name VARCHAR(150) NOT NULL,
                contact_person VARCHAR(100) DEFAULT NULL,
                mobile VARCHAR(15) DEFAULT NULL,
                alternate_mobile VARCHAR(15) DEFAULT NULL,
                email VARCHAR(100) DEFAULT NULL,
                interested_center_type VARCHAR(80) DEFAULT NULL,
                preferred_dlc_id INT DEFAULT NULL,
                address TEXT DEFAULT NULL,
                district VARCHAR(100) DEFAULT NULL,
                taluka VARCHAR(100) DEFAULT NULL,
                city VARCHAR(100) DEFAULT NULL,
                state VARCHAR(80) DEFAULT 'Maharashtra',
                pin_code VARCHAR(10) DEFAULT NULL,
                enquiry_source VARCHAR(40) DEFAULT 'Phone',
                enquiry_date DATE DEFAULT NULL,
                next_followup_date DATE DEFAULT NULL,
                next_followup_time VARCHAR(20) DEFAULT NULL,
                referenced_by VARCHAR(120) DEFAULT NULL,
                comment TEXT DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'New',
                converted_atc_id INT DEFAULT NULL,
                converted_at DATETIME DEFAULT NULL,
                created_by VARCHAR(100) DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_atc_enq_status (status),
                INDEX idx_atc_enq_mobile (mobile),
                INDEX idx_atc_enq_followup (next_followup_date)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_atc_onboarding_enq_v1');
    } catch (Exception $e) {
        error_log('[ATC onboarding enquiry schema] ' . $e->getMessage());
    }
}

/**
 * Resize/compress an uploaded image in place (or to $destPath).
 * Max edge 1280px; JPEG quality 72. Returns final path on success.
 */
function optimizeUploadedImage(string $srcPath, ?string $destPath = null, int $maxEdge = 1280, int $quality = 72): ?string {
    $destPath = $destPath ?? $srcPath;
    if (!is_file($srcPath) || !function_exists('imagecreatefromjpeg')) {
        return is_file($srcPath) ? $destPath : null;
    }
    $info = @getimagesize($srcPath);
    if (!$info) {
        return $destPath;
    }
    [$w, $h] = $info;
    $type = $info[2] ?? 0;
    $src = null;
    if ($type === IMAGETYPE_JPEG) {
        $src = @imagecreatefromjpeg($srcPath);
    } elseif ($type === IMAGETYPE_PNG) {
        $src = @imagecreatefrompng($srcPath);
    } elseif ($type === IMAGETYPE_WEBP && function_exists('imagecreatefromwebp')) {
        $src = @imagecreatefromwebp($srcPath);
    } elseif ($type === IMAGETYPE_GIF) {
        $src = @imagecreatefromgif($srcPath);
    }
    if (!$src) {
        return $destPath;
    }

    $scale = 1.0;
    if ($w > $maxEdge || $h > $maxEdge) {
        $scale = min($maxEdge / max(1, $w), $maxEdge / max(1, $h));
    }
    $nw = max(1, (int)round($w * $scale));
    $nh = max(1, (int)round($h * $scale));
    $dst = imagecreatetruecolor($nw, $nh);
    if ($type === IMAGETYPE_PNG || $type === IMAGETYPE_GIF) {
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        $transparent = imagecolorallocatealpha($dst, 0, 0, 0, 127);
        imagefilledrectangle($dst, 0, 0, $nw, $nh, $transparent);
    }
    imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);

    $ext = strtolower(pathinfo($destPath, PATHINFO_EXTENSION));
    $ok = false;
    if ($ext === 'png' && $type === IMAGETYPE_PNG && ($nw * $nh) < 400000) {
        // Keep small transparent PNGs; large PNGs become JPEG for dashboard weight
        $ok = imagepng($dst, $destPath, 6);
    } elseif ($ext === 'webp' && function_exists('imagewebp')) {
        $ok = imagewebp($dst, $destPath, $quality);
    } else {
        // Prefer JPEG for photos / large banners
        if ($ext !== 'jpg' && $ext !== 'jpeg') {
            $destPath = preg_replace('/\.[^.]+$/', '.jpg', $destPath) ?: ($destPath . '.jpg');
        }
        $ok = imagejpeg($dst, $destPath, $quality);
    }
    imagedestroy($dst);
    return $ok ? $destPath : null;
}

/**
 * Lightweight image URL for dashboard carousel (max ~1280px JPEG under _dash/).
 * Falls back to original when GD is unavailable or media is video.
 *
 * @param string $imagePath  Filename only (e.g. banner_….jpg)
 * @param string $webPrefix  Relative URL prefix ending with / (e.g. ../uploads/announcements/)
 */
function announcementDashboardMediaSrc(string $imagePath, string $webPrefix = '../uploads/announcements/'): string {
    $imagePath = ltrim(str_replace(['\\', '..'], ['/', ''], $imagePath), '/');
    if ($imagePath === '') {
        return $webPrefix;
    }
    $ext = strtolower(pathinfo($imagePath, PATHINFO_EXTENSION));
    if (in_array($ext, ['mp4', 'webm', 'ogg'], true)) {
        return $webPrefix . $imagePath;
    }

    $uploadsFs = dirname(__DIR__) . '/uploads/announcements/';
    $srcFs = $uploadsFs . $imagePath;
    $dashDir = $uploadsFs . '_dash/';
    $dashName = pathinfo($imagePath, PATHINFO_FILENAME) . '.jpg';
    $dashFs = $dashDir . $dashName;
    $dashUrl = $webPrefix . '_dash/' . $dashName;

    if (is_file($dashFs)) {
        // Rebuild if source is newer
        if (!is_file($srcFs) || filemtime($dashFs) >= filemtime($srcFs)) {
            return $dashUrl . '?v=' . filemtime($dashFs);
        }
    }

    if (is_file($srcFs) && function_exists('imagecreatefromjpeg')) {
        if (!is_dir($dashDir)) {
            @mkdir($dashDir, 0755, true);
        }
        $made = optimizeUploadedImage($srcFs, $dashFs, 1280, 72);
        if ($made && is_file($made)) {
            if (@realpath($made) && @realpath($dashFs) && realpath($made) !== realpath($dashFs)) {
                @rename($made, $dashFs);
            } elseif (!is_file($dashFs) && is_file($made)) {
                @rename($made, $dashFs);
            }
            if (is_file($dashFs)) {
                return $dashUrl . '?v=' . filemtime($dashFs);
            }
        }
    }

    // Fallback: original (still cache-bust)
    $v = is_file($srcFs) ? filemtime($srcFs) : time();
    return $webPrefix . $imagePath . '?v=' . $v;
}

/** Cached: does fee_payments have atc_id? */
function feePaymentsHasAtcId(PDO $pdo): bool {
    static $cached = null;
    if ($cached !== null) {
        return $cached;
    }
    if (isSchemaFlagSet('schema_fee_payments_atc_id')) {
        $cached = true;
        return true;
    }
    try {
        $has = $pdo->query("SHOW COLUMNS FROM fee_payments LIKE 'atc_id'")->rowCount() > 0;
        if ($has) {
            markSchemaFlag('schema_fee_payments_atc_id');
        }
        $cached = $has;
        return $has;
    } catch (Exception $e) {
        $cached = false;
        return false;
    }
}

function ensureHoShareSnapshotColumn(PDO $pdo): void {
    if (isSchemaFlagSet('schema_ho_share_snapshot')) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE admissions ADD COLUMN IF NOT EXISTS ho_share_snapshot DECIMAL(10,2) DEFAULT NULL COMMENT 'HO share rate locked at time of admission'");
        markSchemaFlag('schema_ho_share_snapshot');
    } catch (Exception $e) {
        // Column may already exist without IF NOT EXISTS support
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM admissions LIKE 'ho_share_snapshot'")->fetch();
            if ($cols) {
                markSchemaFlag('schema_ho_share_snapshot');
            }
        } catch (Exception $e2) {}
    }
}

/**
 * Ensure share payment schema: Failed/Cancelled statuses + admissions.ho_share_paid flag.
 */
function ensureSharePaymentSchema(PDO $pdo): void {
    ensureIndiaTimezone($pdo);
    if (isSchemaFlagSet('schema_share_payment_flow_v2')) {
        return;
    }
    try {
        // Widen status to include Failed / Cancelled (idempotent-ish)
        try {
            $pdo->exec("ALTER TABLE share_payments MODIFY COLUMN status ENUM('Pending','Completed','Failed','Cancelled') NOT NULL DEFAULT 'Pending'");
        } catch (Exception $e) {
            // Table may use VARCHAR already
        }

        // Optional notes / failure reason
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM share_payments LIKE 'failure_reason'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE share_payments ADD COLUMN failure_reason VARCHAR(255) DEFAULT NULL AFTER status");
            }
        } catch (Exception $e) {}

        // Offline / cash recording fields
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM share_payments LIKE 'payment_mode'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE share_payments ADD COLUMN payment_mode VARCHAR(32) NOT NULL DEFAULT 'Online' AFTER status");
            }
        } catch (Exception $e) {}
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM share_payments LIKE 'remarks'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE share_payments ADD COLUMN remarks VARCHAR(500) DEFAULT NULL AFTER failure_reason");
            }
        } catch (Exception $e) {}

        // Denormalized paid flag on admissions
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM admissions LIKE 'ho_share_paid'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE admissions ADD COLUMN ho_share_paid TINYINT(1) NOT NULL DEFAULT 0");
            }
        } catch (Exception $e) {}
        try {
            $cols = $pdo->query("SHOW COLUMNS FROM admissions LIKE 'share_payment_date'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE admissions ADD COLUMN share_payment_date DATETIME DEFAULT NULL");
            }
        } catch (Exception $e) {}

        markSchemaFlag('schema_share_payment_flow_v1');
        markSchemaFlag('schema_share_payment_flow_v2');
        // Clear conflicting "missing" probe flags from older code
        @unlink(schemaFlagPath('schema_ho_share_paid_missing'));
        markSchemaFlag('schema_ho_share_paid_col');
    } catch (Exception $e) {
        error_log('ensureSharePaymentSchema: ' . $e->getMessage());
    }
}

/**
 * Build course → HO share amount map (with/without material keys).
 * @return array{map: array<string,float>, default: float}
 */
function buildHoShareAmountMap(PDO $pdo, ?int $atcId = null): array {
    ensureDualMaterialCourseSchema($pdo);
    $normalizedShareMap = [];
    $defaultShareAmount = 0.0;

    $rows = [];
    try {
        if ($atcId) {
            $shareStmt = $pdo->prepare("
                SELECT DISTINCT c.course_name,
                       c.ho_share, c.ho_share_with_material, c.ho_share_without_material, c.material_type
                FROM courses c
                WHERE c.status = 'Active'
                  AND EXISTS (
                      SELECT 1 FROM atc_course_fees acf
                      WHERE acf.course_id = c.id AND acf.atc_id = ?
                  )
                ORDER BY c.course_name ASC
            ");
            $shareStmt->execute([$atcId]);
            $rows = $shareStmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if (empty($rows)) {
            $rows = $pdo->query("
                SELECT course_name, ho_share, ho_share_with_material, ho_share_without_material, material_type
                FROM courses WHERE status = 'Active' ORDER BY course_name ASC
            ")->fetchAll(PDO::FETCH_ASSOC);
        }
    } catch (Exception $e) {
        try {
            $rows = $pdo->query("SELECT course_name, ho_share FROM courses WHERE status = 'Active'")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Exception $e2) {
            $rows = [];
        }
    }

    foreach ($rows as $row) {
        $name = trim((string)($row['course_name'] ?? ''));
        if ($name === '') continue;
        $with    = max(0, (float)($row['ho_share_with_material'] ?? 0));
        $without = max(0, (float)($row['ho_share_without_material'] ?? 0));
        $legacy  = max(0, (float)($row['ho_share'] ?? 0));
        if ($with <= 0 && $without <= 0 && $legacy > 0) {
            if (($row['material_type'] ?? '') === 'With Material') $with = $legacy;
            else $without = $legacy;
        }
        $displayShare = $without > 0 ? $without : $with;
        $key = mb_strtolower($name);
        $normalizedShareMap[$key] = $displayShare;
        $normalizedShareMap[$key . '|with material']    = $with > 0 ? $with : $displayShare;
        $normalizedShareMap[$key . '|without material'] = $without > 0 ? $without : $displayShare;
        if ($key === 'other') {
            $defaultShareAmount = $displayShare;
        }
    }

    return ['map' => $normalizedShareMap, 'default' => $defaultShareAmount];
}

/**
 * Tokenize a course title into normalized short codes and bare name
 * so reordered titles like "CCCP (Certificate Course in C Programming)"
 * match "Certificate Course in C Programming (CCCP)".
 *
 * @return string[]
 */
function hoShareCourseTokens(string $name): array {
    $codes = [];
    if (preg_match_all('/\(([^)]+)\)/u', $name, $matches)) {
        foreach ($matches[1] as $inner) {
            $inner = mb_strtolower(trim((string)$inner));
            if ($inner !== '') {
                $codes[] = $inner;
            }
        }
    }
    if (preg_match('/^([A-Za-z0-9+\-]{2,16})\s*\(/u', $name, $lead)) {
        $codes[] = mb_strtolower($lead[1]);
    }
    $bare = mb_strtolower(trim((string)preg_replace('/\([^)]*\)/u', ' ', $name)));
    $bare = trim((string)preg_replace('/\s+/', ' ', $bare));
    if ($bare !== '') {
        $codes[] = $bare;
    }
    return array_values(array_unique($codes));
}

/**
 * True when an admission course string matches an active catalog course name
 * by exact code or stripped title.
 */
function hoShareCoursesMatch(string $admissionCourse, string $catalogCourse): bool {
    $a = hoShareCourseTokens($admissionCourse);
    $b = hoShareCourseTokens($catalogCourse);
    if ($a === [] || $b === []) {
        return false;
    }
    return count(array_intersect($a, $b)) > 0;
}

/**
 * Resolve HO share for one admission using the latest live course rate
 * (matching the rate card and Razorpay checkout). Falls back to
 * ho_share_snapshot only when the course is no longer in the active catalog.
 */
function resolveAdmissionHoShareAmount(
    string $courseName,
    array $normalizedShareMap,
    float $defaultShareAmount,
    $snapshot = null,
    ?string $materialType = null
): float {
    $key = mb_strtolower(trim($courseName));
    if ($key !== '' && array_key_exists($key, $normalizedShareMap) && (float)$normalizedShareMap[$key] > 0) {
        return (float)$normalizedShareMap[$key];
    }
    if ($key !== '') {
        foreach ($normalizedShareMap as $mapKey => $mapVal) {
            if (strpos((string)$mapKey, '|') !== false) {
                continue;
            }
            if ((float)$mapVal > 0 && hoShareCoursesMatch($courseName, (string)$mapKey)) {
                return (float)$mapVal;
            }
        }
    }
    if ($materialType) {
        $matKey = $key . '|' . mb_strtolower(trim($materialType));
        if ($matKey !== '' && array_key_exists($matKey, $normalizedShareMap) && (float)$normalizedShareMap[$matKey] > 0) {
            return (float)$normalizedShareMap[$matKey];
        }
    }
    if ($snapshot !== null && (float)$snapshot > 0) {
        return (float)$snapshot;
    }
    return (float)$defaultShareAmount;
}

/**
 * Admin: record an offline (cash/bank/UPI) HO share payment for selected admissions.
 *
 * @param int[] $admissionIds
 * @return array{success:bool,message:string,payment_id?:int}
 */
function recordOfflineSharePayment(
    PDO $pdo,
    int $atcId,
    array $admissionIds,
    string $paymentMode = 'Cash',
    ?string $referenceNo = null,
    ?string $remarks = null,
    ?string $paidAt = null,
    float $transactionFee = 0.0
): array {
    ensureSharePaymentSchema($pdo);
    ensureIndiaTimezone($pdo);

    $allowedModes = ['Cash', 'Bank Transfer', 'UPI', 'Cheque', 'Razorpay'];
    if (!in_array($paymentMode, $allowedModes, true)) {
        $paymentMode = 'Cash';
    }
    $transactionFee = max(0, round($transactionFee, 2));

    $nowIst = date('Y-m-d H:i:s');
    // Form sends date only (Y-m-d). Keep that calendar day, attach current IST clock time
    // so receipts don't show 12:00 AM and match when HO recorded the payment.
    $paidAtSql = $nowIst;
    if ($paidAt && preg_match('/^(\d{4}-\d{2}-\d{2})/', trim((string)$paidAt), $m)) {
        $paidAtSql = $m[1] . ' ' . date('H:i:s');
    }

    $admissionIds = array_values(array_unique(array_map('intval', $admissionIds)));
    $admissionIds = array_values(array_filter($admissionIds, fn($id) => $id > 0));
    if ($atcId <= 0 || empty($admissionIds)) {
        return ['success' => false, 'message' => 'Select an ATC and at least one unpaid student.'];
    }

    // Already-paid admissions for this ATC (Completed receipts + ho_share_paid flag)
    $paidMap = getHoSharePaidAdmissionIds($pdo, $atcId);

    $sharePack = buildHoShareAmountMap($pdo, $atcId);
    $map = $sharePack['map'];
    $defaultShare = $sharePack['default'];

    $placeholders = implode(',', array_fill(0, count($admissionIds), '?'));
    $stmt = $pdo->prepare("
        SELECT id, course, material_type, COALESCE(ho_share_snapshot, 0) AS ho_share_snapshot
        FROM admissions
        WHERE atc_id = ? AND status = 'Active' AND id IN ($placeholders)
    ");
    $stmt->execute(array_merge([$atcId], $admissionIds));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (count($rows) !== count($admissionIds)) {
        return ['success' => false, 'message' => 'One or more students are invalid for this ATC.'];
    }

    $validIds = [];
    $totalShare = 0.0;
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        if (isset($paidMap[$id])) {
            return ['success' => false, 'message' => 'Student admission #' . $id . ' is already share-paid.'];
        }
        $snap = ((float)$row['ho_share_snapshot'] > 0) ? (float)$row['ho_share_snapshot'] : null;
        $amt = resolveAdmissionHoShareAmount(
            (string)$row['course'],
            $map,
            $defaultShare,
            $snap,
            $row['material_type'] ?? null
        );
        $totalShare += $amt;
        $validIds[] = $id;
    }

    if ($totalShare <= 0) {
        return ['success' => false, 'message' => 'Total share amount must be greater than zero.'];
    }

    $totalAmount = $totalShare + $transactionFee;

    $refNote = trim((string)$referenceNo);
    $remarkText = trim((string)$remarks);
    $modeLabel = $paymentMode === 'Razorpay'
        ? 'Razorpay (recorded)'
        : ($paymentMode . ($transactionFee > 0 ? ' + txn fee' : ' (offline)'));
    $parts = array_filter([
        $modeLabel,
        $transactionFee > 0 ? ('Txn fee: ₹' . number_format($transactionFee, 2)) : null,
        $refNote !== '' ? 'Ref: ' . $refNote : null,
        $remarkText !== '' ? $remarkText : null,
    ]);
    $combinedRemarks = implode(' · ', $parts);

    try {
        $pdo->beginTransaction();
        $ins = $pdo->prepare("
            INSERT INTO share_payments
                (atc_id, student_ids, total_share_amount, transaction_fee, total_amount, status, payment_mode, remarks, created_at)
            VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?, ?)
        ");
        $ins->execute([
            $atcId,
            json_encode($validIds),
            $totalShare,
            $transactionFee,
            $totalAmount,
            $paymentMode,
            $combinedRemarks !== '' ? $combinedRemarks : null,
            $nowIst,
        ]);
        $paymentId = (int)$pdo->lastInsertId();
        $cashRef = ($paymentMode === 'Razorpay' ? 'RZP-' : 'CASH-') . $paymentId
            . ($refNote !== '' ? '-' . preg_replace('/[^A-Za-z0-9_-]/', '', substr($refNote, 0, 20)) : '');
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Retry without payment_mode/remarks if columns missing on old DB
        try {
            $ins = $pdo->prepare("
                INSERT INTO share_payments
                    (atc_id, student_ids, total_share_amount, transaction_fee, total_amount, status, failure_reason, created_at)
                VALUES (?, ?, ?, ?, ?, 'Pending', ?, ?)
            ");
            $ins->execute([
                $atcId,
                json_encode($validIds),
                $totalShare,
                $transactionFee,
                $totalAmount,
                $combinedRemarks !== '' ? $combinedRemarks : null,
                $nowIst,
            ]);
            $paymentId = (int)$pdo->lastInsertId();
            $cashRef = 'CASH-' . $paymentId;
        } catch (Exception $e2) {
            return ['success' => false, 'message' => $e2->getMessage()];
        }
    }

    $done = completeSharePayment($pdo, $paymentId, $cashRef, null, null);
    if (!$done['success']) {
        return ['success' => false, 'message' => $done['message'] ?? 'Could not complete payment.'];
    }

    try {
        $pdo->prepare("UPDATE share_payments SET paid_at = ?, created_at = COALESCE(created_at, ?) WHERE id = ?")
            ->execute([$paidAtSql, $nowIst, $paymentId]);
        $pdo->prepare("
            UPDATE admissions SET share_payment_date = ?
            WHERE atc_id = ? AND id IN ($placeholders)
        ")->execute(array_merge([$paidAtSql, $atcId], $validIds));
    } catch (Exception $e) {}

    return [
        'success' => true,
        'message' => 'Share payment recorded for ' . count($validIds) . ' student(s)'
            . ($transactionFee > 0 ? ' (incl. ₹' . number_format($transactionFee, 0) . ' txn fee).' : '.'),
        'payment_id' => $paymentId,
        'total_share_amount' => $totalShare,
        'transaction_fee' => $transactionFee,
        'total_amount' => $totalAmount,
    ];
}

/**
 * Mark a share_payment Completed and set ho_share_paid on linked admissions.
 * Idempotent: safe if already Completed.
 *
 * @return array{success:bool,message:string,already_done?:bool}
 */
function completeSharePayment(
    PDO $pdo,
    int $paymentId,
    ?string $razorpayPaymentId = null,
    ?string $razorpayOrderId = null,
    ?string $razorpaySignature = null
): array {
    ensureSharePaymentSchema($pdo);
    ensureIndiaTimezone($pdo);
    $nowIst = date('Y-m-d H:i:s');

    $stmt = $pdo->prepare("SELECT * FROM share_payments WHERE id = ? LIMIT 1");
    $stmt->execute([$paymentId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'message' => 'Payment record not found'];
    }

    if (($row['status'] ?? '') === 'Completed') {
        // Still ensure admissions flags in case of partial prior write
        applyHoSharePaidForPayment($pdo, $row);
        return ['success' => true, 'message' => 'Already completed', 'already_done' => true];
    }

    $pdo->beginTransaction();
    try {
        $upd = $pdo->prepare("
            UPDATE share_payments
            SET status = 'Completed',
                razorpay_payment_id = COALESCE(?, razorpay_payment_id),
                razorpay_order_id   = COALESCE(?, razorpay_order_id),
                razorpay_signature  = COALESCE(?, razorpay_signature),
                paid_at = COALESCE(paid_at, ?),
                failure_reason = NULL
            WHERE id = ? AND status IN ('Pending','Failed','Cancelled')
        ");
        $upd->execute([
            $razorpayPaymentId ?: null,
            $razorpayOrderId ?: null,
            $razorpaySignature ?: null,
            $nowIst,
            $paymentId,
        ]);

        $row['status'] = 'Completed';
        applyHoSharePaidForPayment($pdo, $row);
        $pdo->commit();
        return ['success' => true, 'message' => 'Payment verified and recorded successfully'];
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['success' => false, 'message' => $e->getMessage()];
    }
}

/**
 * Set admissions.ho_share_paid from share_payments.student_ids JSON.
 */
function applyHoSharePaidForPayment(PDO $pdo, array $paymentRow): void {
    $ids = json_decode((string)($paymentRow['student_ids'] ?? '[]'), true);
    if (!is_array($ids) || empty($ids)) {
        return;
    }
    $ids = array_values(array_unique(array_map('intval', $ids)));
    $ids = array_filter($ids, fn($id) => $id > 0);
    if (empty($ids)) {
        return;
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $params = $ids;
    // Scope to ATC when available
    $sql = "UPDATE admissions SET ho_share_paid = 1, share_payment_date = COALESCE(share_payment_date, NOW()) WHERE id IN ($placeholders)";
    if (!empty($paymentRow['atc_id'])) {
        $sql .= ' AND atc_id = ?';
        $params[] = (int)$paymentRow['atc_id'];
    }
    try {
        $pdo->prepare($sql)->execute($params);
    } catch (Exception $e) {
        // Column may not exist yet on very old DBs
        error_log('applyHoSharePaidForPayment: ' . $e->getMessage());
    }
}

/**
 * Mark share payment Failed or Cancelled (only from Pending).
 */
function markSharePaymentStatus(PDO $pdo, int $paymentId, string $status, ?int $atcId = null, ?string $reason = null): array {
    ensureSharePaymentSchema($pdo);
    $status = in_array($status, ['Failed', 'Cancelled'], true) ? $status : 'Failed';

    $sql = "UPDATE share_payments SET status = ?, failure_reason = ? WHERE id = ? AND status = 'Pending'";
    $params = [$status, $reason, $paymentId];
    if ($atcId) {
        $sql .= ' AND atc_id = ?';
        $params[] = $atcId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return [
        'success' => true,
        'message' => $stmt->rowCount() ? "Marked $status" : 'No pending payment to update',
        'updated' => $stmt->rowCount() > 0,
    ];
}

/**
 * Call Razorpay REST API (GET).
 * @return array{ok:bool,http:int,data:?array,error:?string}
 */
function razorpayApiRequest(string $method, string $path, ?array $body = null): array {
    if (!defined('RAZORPAY_KEY_ID') || !defined('RAZORPAY_KEY_SECRET')) {
        $rzpFile = __DIR__ . '/../config/razorpay.php';
        if (is_file($rzpFile)) {
            require_once $rzpFile;
        }
    }
    if (!defined('RAZORPAY_KEY_ID') || !defined('RAZORPAY_KEY_SECRET')) {
        return ['ok' => false, 'http' => 0, 'data' => null, 'error' => 'Razorpay keys not configured'];
    }
    $url = 'https://api.razorpay.com/v1/' . ltrim($path, '/');
    $ch = curl_init($url);
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => RAZORPAY_KEY_ID . ':' . RAZORPAY_KEY_SECRET,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 8,
    ];
    $method = strtoupper($method);
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($body ?? []);
    } elseif ($method !== 'GET') {
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = json_encode($body);
        }
    }
    curl_setopt_array($ch, $opts);
    $resp = curl_exec($ch);
    $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err  = curl_error($ch);
    curl_close($ch);
    if ($err) {
        return ['ok' => false, 'http' => 0, 'data' => null, 'error' => $err];
    }
    $data = json_decode((string)$resp, true);
    return [
        'ok'    => $http >= 200 && $http < 300,
        'http'  => $http,
        'data'  => is_array($data) ? $data : null,
        'error' => ($http >= 200 && $http < 300) ? null : (($data['error']['description'] ?? null) ?: "HTTP $http"),
    ];
}

/**
 * If Razorpay already captured money for this share_payment order, mark it Completed.
 * Use after checkout dismiss / failed verify / admin sync.
 *
 * @return array{success:bool,completed:bool,message:string,razorpay_status?:string}
 */
function reconcileSharePaymentFromRazorpay(PDO $pdo, int $paymentId, ?int $atcId = null): array {
    ensureSharePaymentSchema($pdo);

    $sql = 'SELECT * FROM share_payments WHERE id = ?';
    $params = [$paymentId];
    if ($atcId) {
        $sql .= ' AND atc_id = ?';
        $params[] = $atcId;
    }
    $sql .= ' LIMIT 1';
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return ['success' => false, 'completed' => false, 'message' => 'Payment record not found'];
    }

    if (($row['status'] ?? '') === 'Completed') {
        applyHoSharePaidForPayment($pdo, $row);
        return ['success' => true, 'completed' => true, 'message' => 'Already completed', 'razorpay_status' => 'completed'];
    }

    $orderId = trim((string)($row['razorpay_order_id'] ?? ''));
    $captured = null;

    if ($orderId !== '') {
        $api = razorpayApiRequest('GET', 'orders/' . rawurlencode($orderId) . '/payments');
        if (!$api['ok']) {
            // Still try notes-based fallback below
            $api = ['ok' => false, 'data' => null, 'error' => $api['error'] ?? 'unknown'];
        } else {
            $items = $api['data']['items'] ?? [];
            if (is_array($items)) {
                foreach ($items as $p) {
                    $stt = strtolower((string)($p['status'] ?? ''));
                    if (in_array($stt, ['captured', 'authorized'], true)) {
                        $captured = $p;
                        break;
                    }
                }
            }
        }
    }

    // Fallback: UPI may capture under a linked payment that notes our local payment_id
    if (!$captured) {
        $captured = findCapturedRazorpayPaymentForLocalId($paymentId);
    }

    if (!$captured) {
        if ($orderId === '') {
            return [
                'success' => true,
                'completed' => false,
                'message' => 'No Razorpay order linked — payment was never started at the gateway.',
                'razorpay_status' => 'no_order',
            ];
        }
        return [
            'success' => true,
            'completed' => false,
            'message' => 'No Razorpay payment found for this order (checkout was closed without paying).',
            'razorpay_status' => 'no_payment',
        ];
    }

    $rzpPayId = (string)($captured['id'] ?? '');
    $orderFromPay = (string)($captured['order_id'] ?? $orderId);
    $result = completeSharePayment($pdo, $paymentId, $rzpPayId !== '' ? $rzpPayId : null, $orderFromPay !== '' ? $orderFromPay : null, null);
    return [
        'success'   => (bool)($result['success'] ?? false),
        'completed' => (bool)($result['success'] ?? false),
        'message'   => $result['success']
            ? 'Payment found on Razorpay and marked Completed.'
            : ($result['message'] ?? 'Failed to complete payment'),
        'razorpay_status' => (string)($captured['status'] ?? 'captured'),
    ];
}

/**
 * Scan recent Razorpay payments for notes.payment_id = local share_payments.id
 */
function findCapturedRazorpayPaymentForLocalId(int $localPaymentId): ?array {
    if ($localPaymentId <= 0) {
        return null;
    }
    $api = razorpayApiRequest('GET', 'payments?count=50');
    if (!$api['ok'] || !is_array($api['data']['items'] ?? null)) {
        return null;
    }
    foreach ($api['data']['items'] as $p) {
        if (!is_array($p)) {
            continue;
        }
        $noteId = (int)($p['notes']['payment_id'] ?? 0);
        $stt = strtolower((string)($p['status'] ?? ''));
        if ($noteId === $localPaymentId && in_array($stt, ['captured', 'authorized'], true)) {
            return $p;
        }
    }
    return null;
}

/**
 * Admin/ATC recovery: complete a share payment using a Razorpay payment id (pay_xxx)
 * or by matching a recent captured payment to a local Pending/Cancelled row.
 *
 * @return array{success:bool,completed:bool,message:string,payment_id?:int}
 */
function completeSharePaymentFromRazorpayPaymentId(PDO $pdo, string $razorpayPaymentId, ?int $preferLocalId = null): array {
    ensureSharePaymentSchema($pdo);
    $razorpayPaymentId = trim($razorpayPaymentId);
    if ($razorpayPaymentId === '' || !preg_match('/^pay_[A-Za-z0-9]+$/', $razorpayPaymentId)) {
        return ['success' => false, 'completed' => false, 'message' => 'Enter a valid Razorpay payment id (starts with pay_).'];
    }

    // Already linked?
    $dup = $pdo->prepare("SELECT id, status FROM share_payments WHERE razorpay_payment_id = ? LIMIT 1");
    $dup->execute([$razorpayPaymentId]);
    $existing = $dup->fetch(PDO::FETCH_ASSOC);
    if ($existing && ($existing['status'] ?? '') === 'Completed') {
        return [
            'success' => true,
            'completed' => true,
            'message' => 'Already recorded as Completed (payment #' . $existing['id'] . ').',
            'payment_id' => (int)$existing['id'],
        ];
    }

    $api = razorpayApiRequest('GET', 'payments/' . rawurlencode($razorpayPaymentId));
    if (!$api['ok'] || !is_array($api['data'])) {
        return [
            'success' => false,
            'completed' => false,
            'message' => 'Razorpay lookup failed: ' . ($api['error'] ?? 'not found'),
        ];
    }
    $p = $api['data'];
    $stt = strtolower((string)($p['status'] ?? ''));
    if (!in_array($stt, ['captured', 'authorized'], true)) {
        return [
            'success' => false,
            'completed' => false,
            'message' => 'Razorpay payment status is "' . ($p['status'] ?? 'unknown') . '", not captured.',
        ];
    }

    $orderId = (string)($p['order_id'] ?? '');
    $noteLocalId = (int)($p['notes']['payment_id'] ?? 0);
    $localId = $preferLocalId ?: $noteLocalId;

    $row = null;
    if ($localId > 0) {
        $st = $pdo->prepare('SELECT * FROM share_payments WHERE id = ? LIMIT 1');
        $st->execute([$localId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$row && $orderId !== '') {
        $st = $pdo->prepare('SELECT * FROM share_payments WHERE razorpay_order_id = ? ORDER BY id DESC LIMIT 1');
        $st->execute([$orderId]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if (!$row && $existing) {
        $st = $pdo->prepare('SELECT * FROM share_payments WHERE id = ? LIMIT 1');
        $st->execute([(int)$existing['id']]);
        $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if (!$row) {
        return [
            'success' => false,
            'completed' => false,
            'message' => 'Found captured Razorpay payment, but no matching share_payments row. Use Record Cash Share with UTR instead.',
        ];
    }

    $result = completeSharePayment(
        $pdo,
        (int)$row['id'],
        $razorpayPaymentId,
        $orderId !== '' ? $orderId : null,
        null
    );
    return [
        'success' => (bool)($result['success'] ?? false),
        'completed' => (bool)($result['success'] ?? false),
        'message' => $result['success']
            ? ('Marked payment #' . (int)$row['id'] . ' as Completed from Razorpay.')
            : ($result['message'] ?? 'Failed'),
        'payment_id' => (int)$row['id'],
    ];
}

/**
 * Scan last N Razorpay captures and complete any matching local Pending/Cancelled rows.
 * @return array{success:bool,message:string,completed_ids:int[]}
 */
function healRecentSharePaymentsFromRazorpay(PDO $pdo, ?int $atcId = null, int $limit = 12): array {
    ensureSharePaymentSchema($pdo);
    $completedIds = [];

    $sql = "
        SELECT id FROM share_payments
        WHERE status IN ('Pending','Cancelled','Failed')
          AND created_at >= (NOW() - INTERVAL 14 DAY)
    ";
    $params = [];
    if ($atcId) {
        $sql .= ' AND atc_id = ?';
        $params[] = $atcId;
    }
    $sql .= ' ORDER BY id DESC LIMIT ' . max(1, min(30, $limit));
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);

    foreach ($ids as $id) {
        $r = reconcileSharePaymentFromRazorpay($pdo, $id, $atcId);
        if (!empty($r['completed'])) {
            $completedIds[] = $id;
        }
    }

    // Also walk recent Razorpay payments → local notes
    $api = razorpayApiRequest('GET', 'payments?count=40');
    if ($api['ok'] && is_array($api['data']['items'] ?? null)) {
        foreach ($api['data']['items'] as $p) {
            if (!is_array($p)) continue;
            $stt = strtolower((string)($p['status'] ?? ''));
            if (!in_array($stt, ['captured', 'authorized'], true)) continue;
            $noteId = (int)($p['notes']['payment_id'] ?? 0);
            $payId = (string)($p['id'] ?? '');
            if ($noteId > 0 && $payId !== '') {
                $r = completeSharePaymentFromRazorpayPaymentId($pdo, $payId, $noteId);
                if (!empty($r['completed']) && !empty($r['payment_id'])) {
                    $completedIds[] = (int)$r['payment_id'];
                }
            }
        }
    }

    $completedIds = array_values(array_unique($completedIds));
    return [
        'success' => true,
        'completed_ids' => $completedIds,
        'message' => $completedIds
            ? ('Completed ' . count($completedIds) . ' payment(s): #' . implode(', #', $completedIds))
            : 'No captured Razorpay payments found to link.',
    ];
}

/**
 * Course completion exam grade from score (0–100).
 * Matches GIIT course certificate footer: A++ 90+, A+ 80–89, A 66–79, B 55–65, C 40–54.
 */
function courseExamGradeFromScore(int $score): string {
    if ($score >= 90) {
        return 'A++';
    }
    if ($score >= 80) {
        return 'A+';
    }
    if ($score >= 66) {
        return 'A';
    }
    if ($score >= 55) {
        return 'B';
    }
    if ($score >= 40) {
        return 'C';
    }
    return 'Fail';
}

/** Grades shown on the Abacus / Vedic Maths ATC student certificate blank. */
function abacusVedicCertificateGrades(): array
{
    return ['A++', 'A+', 'A', 'B', 'C'];
}

/** Miss / Master prefix from admission gender. */
function studentCertificateHonorific(?string $gender): string
{
    $g = strtolower(trim((string)$gender));
    if ($g === 'female') {
        return 'Miss';
    }
    if ($g === 'male') {
        return 'Master';
    }
    return 'Miss/Master';
}

/** Whether a course is Abacus or Vedic Maths (ATC landscape certificate stream). */
function isAbacusOrVedicCourse(?string $courseType, ?string $courseName = null): bool
{
    $ct = strtolower(trim((string)$courseType));
    if (str_contains($ct, 'abacus') || str_contains($ct, 'vedic')) {
        return true;
    }
    $cn = strtolower(trim((string)$courseName));
    return str_contains($cn, 'abacus') || str_contains($cn, 'vedic');
}

/**
 * Stream label printed on the Abacus / Vedic certificate body
 * (Abacus / Phonics / Vedic Maths).
 */
function abacusVedicStreamLabel(?string $courseType, ?string $courseName = null): string
{
    $ct = strtolower(trim((string)$courseType));
    if (str_contains($ct, 'vedic')) {
        return 'Vedic Maths';
    }
    if (str_contains($ct, 'phonic')) {
        return 'Phonics';
    }
    if ($ct === 'abacus') {
        return 'Abacus';
    }
    $cn = strtolower(trim((string)$courseName));
    if (str_contains($cn, 'vedic')) {
        return 'Vedic Maths';
    }
    if (str_contains($cn, 'phonic')) {
        return 'Phonics';
    }
    return 'Abacus';
}

/**
 * Certificate level from course name only (e.g. Abacus Level-2 → 2nd).
 * Empty when the course name has no Level-1…8.
 */
function abacusVedicLevelFromCourseName(?string $courseName): string
{
    $level = guessAbacusVedicLevelFromCourse($courseName);
    if ($level !== '') {
        $level = normalizeAbacusCertificateLevel($level);
    }
    if ($level !== '' && preg_match('/^[1-8](st|nd|rd|th)$/i', $level)) {
        return $level;
    }
    return '';
}

/** Guess a level string from a course name (ATC may edit before print). */
function guessAbacusVedicLevelFromCourse(?string $courseName): string
{
    $name = trim((string)$courseName);
    if ($name === '') {
        return '';
    }
    if (preg_match('/\blevel[-\s]*([0-9]+)(?:st|nd|rd|th)?\b/i', $name, $m)) {
        $n = (int)$m[1];
        return ($n >= 1 && $n <= 8) ? abacusCertificateLevelOrdinal($n) : (string)$n;
    }
    if (preg_match('/\b([1-8])(?:st|nd|rd|th)\b/i', $name, $m)) {
        return abacusCertificateLevelOrdinal((int)$m[1]);
    }
    if (preg_match('/\b(junior|senior|basic|advanced|foundation|beginner|intermediate)\b/i', $name, $m)) {
        return ucfirst(strtolower($m[1]));
    }
    // Strip common stream words; leftover may be the level label.
    $stripped = trim(preg_replace('/\b(abacus|vedic|maths?|phonics|course|training)\b/i', '', $name) ?? '');
    $stripped = trim(preg_replace('/\s+/', ' ', $stripped) ?? '');
    return $stripped;
}

/**
 * Landscape Abacus / Vedic student certificate blank.
 * Official source: student_certificate_blank_fields.pdf (clean artwork, no form lines).
 * PNG extract is preferred on Hostinger because free FPDI often cannot import PDF 1.7.
 *
 * @return array{type:string,path:string}|null
 */
function abacusVedicStudentCertificateTemplate(): ?array
{
    $root = __DIR__ . '/../';
    $base = $root . 'assets/templates/';
    $candidates = [
        ['type' => 'png', 'path' => $base . 'gyanam_abacus_vedic_student_certificate.png'],
        ['type' => 'pdf', 'path' => $base . 'gyanam_abacus_vedic_student_certificate.pdf'],
        ['type' => 'pdf', 'path' => $root . 'student_certificate_blank_fields.pdf'],
    ];
    foreach ($candidates as $c) {
        if (is_file($c['path'])) {
            return $c;
        }
    }
    return null;
}

/** @deprecated Use abacusVedicStudentCertificateTemplate() */
function abacusVedicStudentCertificateTemplatePath(): ?string
{
    $t = abacusVedicStudentCertificateTemplate();
    return $t['path'] ?? null;
}

/**
 * Ordinal for Abacus/Vedic levels 1–8 (1st … 8th).
 */
function abacusCertificateLevelOrdinal(int $n): string
{
    if ($n < 1) {
        return (string)$n;
    }
    $suffixes = [1 => 'st', 2 => 'nd', 3 => 'rd'];
    // 11–13 are always "th"
    $mod100 = $n % 100;
    if ($mod100 >= 11 && $mod100 <= 13) {
        return $n . 'th';
    }
    $mod10 = $n % 10;
    return $n . ($suffixes[$mod10] ?? 'th');
}

/**
 * Normalize level text for the Abacus blank:
 * numeric 1–8 → 1st…8th; already-ordinal values kept; other labels unchanged.
 */
function normalizeAbacusCertificateLevel(string $level): string
{
    $level = trim($level);
    if ($level === '') {
        return '';
    }
    if (preg_match('/level[-\s]*([0-9]+)(?:st|nd|rd|th)?/i', $level, $m)) {
        $n = (int)$m[1];
        return ($n >= 1 && $n <= 8) ? abacusCertificateLevelOrdinal($n) : (string)$n;
    }
    if (preg_match('/^([0-9]+)(st|nd|rd|th)?$/i', $level, $m)) {
        $n = (int)$m[1];
        if ($n >= 1 && $n <= 8) {
            return abacusCertificateLevelOrdinal($n);
        }
        return isset($m[2]) && $m[2] !== '' ? $n . strtolower($m[2]) : (string)$n;
    }
    $stripped = trim(preg_replace('/\s*levels?\s*/i', ' ', $level));
    return $stripped !== '' ? $stripped : $level;
}

/**
 * Build the landscape Abacus / Vedic Maths student certificate.
 * Background = student_certificate_blank_fields.pdf artwork (clean — no form lines).
 * Text is written in PDF points on the 862×609 page (same unit as the blank).
 *
 *   This is to certify that
 *   {Miss/Master} {Name}
 *   has successfully completed {level} level of Abacus / Phonics / Vedic Maths
 *   training and secured {grade} Grade.
 *   Gyanam ATC : {ATC}
 *   Date / Place  (left of Authorized Signatory)
 *
 * @param array{
 *   full_name:string,
 *   honorific?:string,
 *   level:string,
 *   stream?:string,
 *   grade:string,
 *   atc_name:string,
 *   place?:string,
 *   print_date?:string,
 *   verify_url?:string
 * } $data
 * @return string PDF bytes
 */
function buildAbacusVedicLandscapeCertificatePdf(array $data): string
{
    if (!class_exists(\setasign\Fpdi\Fpdi::class, false)) {
        $autoload = __DIR__ . '/../assets/fpdi/fpdi_autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
    }

    $root = __DIR__ . '/../';
    $tplBase = $root . 'assets/templates/';
    $pngPath = $tplBase . 'gyanam_abacus_vedic_student_certificate.png';
    $pdfPaths = [
        $root . 'student_certificate_blank_fields.pdf',
        $tplBase . 'gyanam_abacus_vedic_student_certificate.pdf',
    ];
    $pdfPath = null;
    foreach ($pdfPaths as $p) {
        if (is_file($p)) {
            $pdfPath = $p;
            break;
        }
    }
    if (!is_file($pngPath) && $pdfPath === null) {
        throw new RuntimeException('student_certificate_blank_fields.pdf (or PNG extract) missing.');
    }

    $fullName = trim((string)($data['full_name'] ?? ''));
    $honorific = trim((string)($data['honorific'] ?? 'Miss/Master'));
    if ($honorific === '') {
        $honorific = 'Miss/Master';
    }
    // Prefer Miss or Master only (not the combined blank label).
    if (!preg_match('/^(Miss|Master)$/i', $honorific)) {
        $honorific = 'Miss/Master';
    } else {
        $honorific = ucfirst(strtolower($honorific));
    }
    $level = normalizeAbacusCertificateLevel((string)($data['level'] ?? ''));
    $grade = trim((string)($data['grade'] ?? ''));
    $atcName = trim((string)($data['atc_name'] ?? ''));
    $place = trim((string)($data['place'] ?? ''));
    $printDate = trim((string)($data['print_date'] ?? date('d/m/Y')));
    $verifyUrl = trim((string)($data['verify_url'] ?? ''));
    // Single stream only: Abacus or Vedic Maths (never the full slash list).
    $course = trim((string)($data['stream'] ?? ''));
    if ($course === '' || str_contains($course, '/')) {
        $course = abacusVedicStreamLabel(null, $course !== '' ? $course : null);
    }
    if (!preg_match('/^(Abacus|Vedic Maths|Phonics)$/i', $course)) {
        $cn = strtolower($course);
        if (str_contains($cn, 'vedic')) {
            $course = 'Vedic Maths';
        } elseif (str_contains($cn, 'phonic')) {
            $course = 'Phonics';
        } else {
            $course = 'Abacus';
        }
    }
    if ($fullName === '' || $level === '' || $grade === '') {
        throw new InvalidArgumentException('full_name, level and grade are required for the certificate.');
    }

    // Blank page is 862 × 609 pt — use pt so SetXY matches the artwork 1:1.
    $W = 862.0;
    $H = 609.0;
    $pdf = new \setasign\Fpdi\Fpdi('L', 'pt', [$W, $H]);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);

    $placed = false;
    if ($pdfPath !== null) {
        try {
            $pageCount = $pdf->setSourceFile($pdfPath);
            if ($pageCount >= 1) {
                $tplId = $pdf->importPage(1);
                $size = $pdf->getTemplateSize($tplId);
                $W = (float)$size['width'];
                $H = (float)$size['height'];
                $pdf->AddPage($W > $H ? 'L' : 'P', [$W, $H]);
                $pdf->useTemplate($tplId, 0, 0, $W, $H);
                $placed = true;
            }
        } catch (Throwable $e) {
            // PDF 1.7 often fails on free FPDI — fall through to PNG extract.
            $placed = false;
        }
    }
    if (!$placed) {
        if (!is_file($pngPath)) {
            throw new RuntimeException(
                'Could not import student_certificate_blank_fields.pdf and PNG fallback is missing.'
            );
        }
        $pdf->AddPage('L', [$W, $H]);
        $pdf->Image($pngPath, 0, 0, $W, $H, 'PNG');
    }

    /*
     * Body shifted up (~22pt); Date/Place stay by Authorized Signatory.
     * Larger body font. QR top-right above signatures (page unit = pt).
     */
    $left = 92.0;
    $fs = 15.0;
    $pad = 0.40 * $fs;
    $up = 42.0; // body block higher under "Certificate"
    $ink = [40, 40, 40];
    $blue = [25, 70, 160];

    $yCertify = 324.0 - $up + $pad;
    $yName = 358.0 - $up + $pad;
    $yDone = 393.0 - $up + $pad;
    $yGrade = 428.0 - $up + $pad;
    $yAtc = 463.0 - $up + $pad;
    // Date / Place left of Authorized Signatory — not shifted
    $yDate = 508.0 + $pad;
    $yPlace = 532.0 + $pad;

    $put = static function (
        string $text,
        float $x,
        float $y,
        string $style = '',
        array $rgb = [40, 40, 40]
    ) use ($pdf, $fs): float {
        $pdf->SetTextColor($rgb[0], $rgb[1], $rgb[2]);
        $pdf->SetFont('Helvetica', $style, $fs);
        $pdf->SetXY($x, $y);
        $w = $pdf->GetStringWidth($text);
        $pdf->Cell($w + 1.0, 0, $text, 0, 0, 'L');
        return $w;
    };

    // Thin underline like image.png blank fields (just under the fill value).
    $underline = static function (float $x1, float $x2, float $textY) use ($pdf, $fs): void {
        if ($x2 <= $x1 + 2.0) {
            $x2 = $x1 + 40.0;
        }
        $y = $textY + ($fs * 0.85);
        $pdf->SetDrawColor(40, 40, 40);
        $pdf->SetLineWidth(0.6);
        $pdf->Line($x1, $y, $x2, $y);
    };

    $put('This is to certify that', $left, $yCertify, '', $ink);

    $putCentered = static function (
        string $text,
        float $ulX,
        float $ulLen,
        float $y
    ) use ($pdf, $fs, $ink): void {
        $pdf->SetTextColor($ink[0], $ink[1], $ink[2]);
        $pdf->SetFont('Helvetica', '', $fs);
        $tw = $pdf->GetStringWidth($text);
        $x = $ulX + max(0.0, ($ulLen - $tw) / 2.0);
        $pdf->SetXY($x, $y);
        $pdf->Cell($tw + 0.5, 0, $text, 0, 0, 'L');
    };

    /*
     * Underlines: name ends at end of course label (Abacus / Vedic Maths);
     * level / grade — medium blanks; values centered.
     */
    $ulLevelLen = 170.0;
    $ulGradeLen = 170.0;

    $prefix1 = 'has successfully completed ';
    $mid1 = ' level of ';

    $pdf->SetFont('Helvetica', '', $fs);
    $honW = $pdf->GetStringWidth($honorific . '  ');
    $nameUlX = $left + $honW;
    $wPrefix1 = $pdf->GetStringWidth($prefix1);
    $lvlUlX = $left + $wPrefix1;
    $wMid1 = $pdf->GetStringWidth($mid1);
    $courseX = $lvlUlX + $ulLevelLen + 4.0 + $wMid1;
    $pdf->SetFont('Helvetica', 'B', $fs);
    $courseEndX = $courseX + $pdf->GetStringWidth($course);
    $pdf->SetFont('Helvetica', '', $fs);
    $nameUlEnd = $courseEndX;
    $ulNameLen = max(120.0, $nameUlEnd - $nameUlX);

    // Miss or Master _______________ (value centered on underline)
    $put($honorific . '  ', $left, $yName, '', $ink);
    $underline($nameUlX, $nameUlEnd, $yName);
    $putCentered($fullName, $nameUlX, $ulNameLen, $yName);

    // completed ________ level of Abacus|Vedic Maths
    $put($prefix1, $left, $yDone, '', $ink);
    $underline($lvlUlX, $lvlUlX + $ulLevelLen, $yDone);
    $putCentered($level, $lvlUlX, $ulLevelLen, $yDone);
    $xAfterLvl = $lvlUlX + $ulLevelLen + 4.0;
    $wMid = $put($mid1, $xAfterLvl, $yDone, '', $ink);
    $put($course, $xAfterLvl + $wMid, $yDone, 'B', $blue);

    // secured ________ Grade.
    $prefix2 = 'training and secured ';
    $suffix2 = ' Grade.';
    $w2 = $put($prefix2, $left, $yGrade, '', $ink);
    $grX = $left + $w2;
    $underline($grX, $grX + $ulGradeLen, $yGrade);
    $putCentered($grade, $grX, $ulGradeLen, $yGrade);
    $put($suffix2, $grX + $ulGradeLen + 4.0, $yGrade, '', $ink);

    // Gyanam ATC :  (no underline on the blank)
    if ($atcName !== '') {
        $put('Gyanam ATC :  ' . $atcName, $left, $yAtc, '', $ink);
    }

    $put('Date :  ' . $printDate, $left, $yDate, '', $ink);
    $put('Place :  ' . ($place !== '' ? $place : '—'), $left, $yPlace, '', $ink);

    // Verify QR (same helper as other certificates). Page unit is pt → size in pt (~18mm).
    if ($verifyUrl !== '') {
        try {
            // Above signature block, shifted left (page unit = pt)
            embedCertificateVerifyQr($pdf, $verifyUrl, 655.0, 375.0, 85.0);
        } catch (Throwable $e) {
            // Non-fatal
        }
    }

    return $pdf->Output('S');
}

/** Whether admission row has a usable passport photo on file. */
function admissionHasPhoto(array $student): bool
{
    return !empty($student['photo']) && trim((string)$student['photo']) !== '';
}

/**
 * HO share paid via the same map everywhere (Razorpay + Admin cash + admissions flag).
 */
function admissionHasHoSharePaid(PDO $pdo, int $admissionId, ?int $atcId = null, ?array $studentRow = null): bool
{
    if ($admissionId <= 0) {
        return false;
    }
    // Fast path when caller already loaded the flag
    if ($studentRow !== null && !empty($studentRow['ho_share_paid'])) {
        return true;
    }
    $paidMap = getHoSharePaidAdmissionIds($pdo, $atcId);
    return isset($paidMap[$admissionId]);
}

/**
 * Map admission_id => true for Active students at an ATC who passed the main exam.
 * Prefers Exam Portal results; falls back to exam_schedules.exam_status = Passed.
 *
 * @return array<int,true>
 */
function atcMainExamPassAdmissionMap(PDO $pdo, int $atcId, string $atcCode = ''): array
{
    $map = [];
    $byReg = [];
    try {
        $st = $pdo->prepare("
            SELECT a.id, a.registration_id, a.roll_no, COALESCE(es.exam_status, '') AS exam_status
            FROM admissions a
            LEFT JOIN exam_schedules es ON es.admission_id = a.id AND es.atc_id = a.atc_id
            WHERE a.atc_id = ? AND a.status = 'Active'
        ");
        $st->execute([$atcId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $admId = (int)$row['id'];
            $reg = trim((string)($row['registration_id'] ?? ''));
            if ($reg === '') {
                $reg = trim((string)($row['roll_no'] ?? ''));
            }
            if ($reg !== '') {
                $byReg[strtoupper($reg)] = $admId;
            }
            if (($row['exam_status'] ?? '') === 'Passed') {
                $map[$admId] = true;
            }
        }
    } catch (Exception $e) {
        return $map;
    }

    if ($atcCode === '') {
        try {
            $c = $pdo->prepare('SELECT atc_code FROM atc_centers WHERE id = ? LIMIT 1');
            $c->execute([$atcId]);
            $atcCode = trim((string)($c->fetchColumn() ?: ''));
        } catch (Exception $e) {}
    }

    if ($atcCode !== '' && function_exists('examIntegrationReady') && examIntegrationReady()
        && function_exists('examSubmissionPassRecord')) {
        try {
            if (function_exists('fetchExamSubmissionsForCentre')) {
                $subs = fetchExamSubmissionsForCentre($atcCode);
            } else {
                $res = function_exists('fetchAllExamResultsComplete') ? fetchAllExamResultsComplete() : ['success' => false];
                $subs = (!empty($res['success']) && !empty($res['data']['submissions']) && is_array($res['data']['submissions']))
                    ? $res['data']['submissions'] : [];
            }
            foreach ($subs as $sub) {
                if (!is_array($sub)) {
                    continue;
                }
                $centre = trim((string)($sub['centre_name'] ?? ''));
                if ($centre !== '' && strcasecmp($centre, $atcCode) !== 0) {
                    continue;
                }
                $rec = examSubmissionPassRecord($sub);
                if (!$rec) {
                    continue;
                }
                $key = strtoupper(trim((string)($rec['identifier'] ?? '')));
                if ($key !== '' && isset($byReg[$key])) {
                    $map[$byReg[$key]] = true;
                }
            }
        } catch (Throwable $e) {
            error_log('atcMainExamPassAdmissionMap exam API: ' . $e->getMessage());
        }
    }

    return $map;
}

/**
 * Physical certificate status for ATC (no soft-copy).
 * received = Certificate line dispatched AND shipment marked Delivered.
 *
 * @return 'received'|'not_received'|'awaiting_exam'
 */
function admissionPhysicalCertificateStatus(PDO $pdo, int $admissionId, bool $examPassed): string
{
    if ($admissionId <= 0) {
        return 'awaiting_exam';
    }
    if (!$examPassed) {
        return 'awaiting_exam';
    }
    ensureDispatchTables($pdo);
    try {
        $st = $pdo->prepare("
            SELECT di.status AS item_status, md.status AS dispatch_status
            FROM dispatch_items di
            INNER JOIN material_dispatches md ON md.id = di.dispatch_id
            WHERE di.admission_id = ? AND di.item_type = 'Certificate'
            ORDER BY
                CASE WHEN di.status = 'Dispatched' AND md.status = 'Delivered' THEN 0
                     WHEN di.status = 'Dispatched' THEN 1
                     ELSE 2 END,
                di.id DESC
            LIMIT 1
        ");
        $st->execute([$admissionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if ($row && ($row['item_status'] ?? '') === 'Dispatched' && ($row['dispatch_status'] ?? '') === 'Delivered') {
            return 'received';
        }
    } catch (Exception $e) {}
    return 'not_received';
}

/**
 * Batch physical certificate statuses for many admissions.
 *
 * @param list<int> $admissionIds
 * @param array<int,bool> $examPassByAdmission
 * @return array<int,'received'|'not_received'|'awaiting_exam'>
 */
function admissionPhysicalCertificateStatusMap(PDO $pdo, array $admissionIds, array $examPassByAdmission = []): array
{
    $out = [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $admissionIds))));
    foreach ($ids as $id) {
        $passed = !empty($examPassByAdmission[$id]);
        $out[$id] = $passed ? 'not_received' : 'awaiting_exam';
    }
    if ($ids === []) {
        return $out;
    }
    ensureDispatchTables($pdo);
    try {
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("
            SELECT di.admission_id, di.status AS item_status, md.status AS dispatch_status
            FROM dispatch_items di
            INNER JOIN material_dispatches md ON md.id = di.dispatch_id
            WHERE di.admission_id IN ($ph) AND di.item_type = 'Certificate'
        ");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $admId = (int)$row['admission_id'];
            if (empty($examPassByAdmission[$admId]) && ($out[$admId] ?? '') === 'awaiting_exam') {
                continue;
            }
            if (($row['item_status'] ?? '') === 'Dispatched' && ($row['dispatch_status'] ?? '') === 'Delivered') {
                $out[$admId] = 'received';
            } elseif (($out[$admId] ?? '') !== 'received') {
                $out[$admId] = 'not_received';
            }
        }
    } catch (Exception $e) {}
    return $out;
}

/**
 * Validate local + exam-portal requirements before issuing a GIIT course certificate.
 *
 * @return array{eligible:bool,message:string,exam:?array}
 */
function validateCourseCertificateRequest(PDO $pdo, array $student, string $role): array
{
    // Soft-copy PDFs are Admin/DLC only — ATCs receive physical certificates via dispatch.
    if ($role === 'ATC CENTER') {
        return [
            'eligible' => false,
            'message'  => 'Soft-copy certificates are not available to ATC centres. Physical certificates are sent by Head Office; check Received / Not Received status on Completion Certificate.',
            'exam'     => null,
        ];
    }

    if (!function_exists('examIntegrationReady')) {
        $examFile = __DIR__ . '/exam_integration.php';
        if (is_file($examFile)) {
            require_once $examFile;
        }
    }

    $atcRole = ($role === 'ATC CENTER');
    $admissionId = (int)($student['id'] ?? 0);
    $atcId = (int)($student['atc_id'] ?? 0);

    if ($atcRole && !admissionHasHoSharePaid($pdo, $admissionId, $atcId ?: null, $student)) {
        return [
            'eligible' => false,
            'message'  => 'HO share payment is required before a certificate can be issued. Complete Pay Share first.',
            'exam'     => null,
        ];
    }

    if ($atcRole && !admissionHasPhoto($student)) {
        return [
            'eligible' => false,
            'message'  => 'Upload the student photo before generating the certificate.',
            'exam'     => null,
        ];
    }

    $courseName = trim((string)($student['course'] ?? ''));
    $courseType = $student['course_type'] ?? null;
    if ($courseType === null && $courseName !== '') {
        try {
            $ctSt = $pdo->prepare("SELECT course_type FROM courses WHERE status = 'Active' AND course_name = ? LIMIT 1");
            $ctSt->execute([$courseName]);
            $courseType = $ctSt->fetchColumn() ?: null;
        } catch (Exception $e) {
        }
    }

    // Typing: ATC-entered particulars (sum /100) — no exam portal required
    if (isTypingCourse($courseType, $courseName)) {
        $speeds = typingMarksheetSpeedDefaults($courseName);
        $typing = getAdmissionTypingMarks($pdo, $admissionId, $speeds['wpm'], $speeds['kph']);
        if ($typing === null) {
            return [
                'eligible' => false,
                'message'  => 'Typing particulars marks are required before a certificate can be issued.',
                'exam'     => null,
            ];
        }
        if ($typing['grade'] === 'Fail' || (int)$typing['total'] < 40) {
            return [
                'eligible' => false,
                'message'  => 'Typing total marks are below the minimum passing grade (40).',
                'exam'     => null,
            ];
        }
        return [
            'eligible' => true,
            'message'  => 'OK',
            'exam'     => [
                'identifier' => trim((string)($student['registration_id'] ?? $student['roll_no'] ?? '')),
                'score' => (int)$typing['total'],
                'exam_date' => date('Y-m-d'),
                'exam_title' => 'Typing Assessment',
                'submitted_at' => $typing['updated_at'] ?? null,
                'composed_total' => (int)$typing['total'],
                'typing_marks' => $typing,
            ],
        ];
    }

    if (!function_exists('examIntegrationReady') || !examIntegrationReady()) {
        return [
            'eligible' => false,
            'message'  => 'Exam portal is not connected. Certificate cannot be verified against exam results.',
            'exam'     => null,
        ];
    }

    $regId = trim((string)($student['registration_id'] ?? ''));
    if ($regId === '') {
        $regId = trim((string)($student['roll_no'] ?? ''));
    }
    if ($regId === '') {
        return [
            'eligible' => false,
            'message'  => 'Student registration ID is missing.',
            'exam'     => null,
        ];
    }

    $examPass = fetchStudentPassingExamResult($regId);
    if (!$examPass) {
        return [
            'eligible' => false,
            'message'  => 'No passing main exam result found in the Exam Portal for this student.',
            'exam'     => null,
        ];
    }

    if ($examPass['score'] < 40) {
        return [
            'eligible' => false,
            'message'  => 'Exam score is below the minimum passing grade (40%).',
            'exam'     => null,
        ];
    }

    if (function_exists('isGiitItCourse') && isGiitItCourse($courseType, $courseName)) {
        $atcRow = getAdmissionAtcMarks($pdo, $admissionId);
        if ($atcRow === null) {
            return [
                'eligible' => false,
                'message'  => 'ATC internal marks (out of 60) are required before an IT certificate can be issued.',
                'exam'     => $examPass,
            ];
        }
        $composed = composeItCertificateScores($examPass, (int)$atcRow['atc_marks']);
        if (!$composed['complete'] || $composed['grade'] === 'Fail') {
            return [
                'eligible' => false,
                'message'  => 'Combined IT marks (Exam/40 + ATC/60) are incomplete or below passing grade.',
                'exam'     => $examPass,
            ];
        }
        $examPass['it_scores'] = $composed;
        $examPass['composed_total'] = (int)$composed['total'];
    }

    return ['eligible' => true, 'message' => 'OK', 'exam' => $examPass];
}

/**
 * Course completion certificate brand: IT → GIIT, Abacus/Vedic → Gyanam Abacus.
 * Prefers the master course type; falls back to ATC center type / course name.
 *
 * @return 'it'|'abacus'
 */
function courseCertificateBrand(?string $courseType, ?string $centerType = null, ?string $courseName = null): string {
    $ct = strtolower(trim((string)$courseType));
    if ($ct === 'abacus' || str_contains($ct, 'vedic')) {
        return 'abacus';
    }
    if ($ct === 'it' || $ct === 'typing') {
        return 'it';
    }
    return admissionFormBrandVariant($centerType, $courseName, $courseType);
}

/**
 * Probe a PDF (FPDI) or PNG raster as the certificate background.
 *
 * @return array{type:'pdf'|'png', path:string, width:float, height:float}|null
 */
function courseCertificateTemplateFromFiles(string $pdfPath, string $pngPath): ?array {
    if (is_file($pdfPath)) {
        if (!class_exists(\setasign\Fpdi\Fpdi::class, false)) {
            $autoload = __DIR__ . '/../assets/fpdi/fpdi_autoload.php';
            if (is_file($autoload)) {
                require_once $autoload;
            }
        }
        if (class_exists(\setasign\Fpdi\Fpdi::class)) {
            try {
                $probe = new \setasign\Fpdi\Fpdi();
                $probe->setSourceFile($pdfPath);
                $tplId = $probe->importPage(1);
                $size  = $probe->getTemplateSize($tplId);
                return [
                    'type'   => 'pdf',
                    'path'   => $pdfPath,
                    'width'  => (float)$size['width'],
                    'height' => (float)$size['height'],
                ];
            } catch (\Throwable $e) {
                // PDF 1.5+ / compressed xref — fall back to PNG
            }
        }
    }

    if (is_file($pngPath)) {
        return ['type' => 'png', 'path' => $pngPath, 'width' => 210.0, 'height' => 298.0];
    }

    return is_file($pdfPath) ? ['type' => 'pdf', 'path' => $pdfPath, 'width' => 210.0, 'height' => 298.0] : null;
}

/**
 * Resolve course certificate background for GIIT (IT) or Gyanam Abacus.
 *
 * @param 'it'|'abacus' $variant
 * @return array{type:'pdf'|'png', path:string, width:float, height:float}|null
 */
function courseCertificateTemplateBackground(string $variant = 'it'): ?array {
    $base = __DIR__ . '/../assets/templates/';
    if ($variant === 'abacus') {
        foreach ([
            ['gyanam_abacus_course_certificate.pdf', 'gyanam_abacus_course_certificate.png'],
            ['gyanam_course_certificate.pdf', 'gyanam_course_certificate.png'],
        ] as [$pdf, $png]) {
            $found = courseCertificateTemplateFromFiles($base . $pdf, $base . $png);
            if ($found) {
                return $found;
            }
        }
        return null;
    }

    return courseCertificateTemplateFromFiles(
        $base . 'giit_course_certificate.pdf',
        $base . 'giit_course_certificate.png'
    );
}

/**
 * Temporary: ATC codes allowed to issue course certificates without an exam result.
 * Edit this list to enable/disable centers. Empty = nobody.
 */
function manualCourseCertificateAllowedAtcCodes(): array
{
    return [
        '202600002', // Netview EduNxt — temp manual certificate (no exam)
    ];
}

function atcCanUseManualCourseCertificate(?int $atcId, ?string $atcCode = null): bool
{
    $codes = manualCourseCertificateAllowedAtcCodes();
    if (empty($codes)) {
        return false;
    }
    $code = trim((string)$atcCode);
    if ($code !== '' && in_array($code, $codes, true)) {
        return true;
    }
    // Resolve code from id when session code is missing
    if ($atcId && $atcId > 0) {
        try {
            $pdo = function_exists('getDBConnection') ? getDBConnection() : null;
            if ($pdo) {
                $st = $pdo->prepare('SELECT atc_code FROM atc_centers WHERE id = ? LIMIT 1');
                $st->execute([$atcId]);
                $dbCode = trim((string)($st->fetchColumn() ?: ''));
                if ($dbCode !== '' && in_array($dbCode, $codes, true)) {
                    return true;
                }
            }
        } catch (Exception $e) {
            // ignore
        }
    }
    return false;
}

/**
 * Allocate / peek IT (GIIT) certificate numbers: GIIT20261, GIIT20262, …
 * (year + sequence, no hyphen)
 * When $allocate is false (preview), returns the next number without consuming it.
 */
function nextGiitCertificateNumber(PDO $pdo, ?int $year = null, bool $allocate = true): string
{
    $year = $year ?: (int)date('Y');
    if ($year < 2000 || $year > 2100) {
        $year = (int)date('Y');
    }

    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS giit_cert_series (
            series_year INT NOT NULL PRIMARY KEY,
            last_no INT NOT NULL DEFAULT 0,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )");

        if ($allocate) {
            $pdo->beginTransaction();
            $pdo->prepare('INSERT INTO giit_cert_series (series_year, last_no) VALUES (?, 0)
                           ON DUPLICATE KEY UPDATE series_year = series_year')->execute([$year]);
            $st = $pdo->prepare('SELECT last_no FROM giit_cert_series WHERE series_year = ? FOR UPDATE');
            $st->execute([$year]);
            $next = (int)$st->fetchColumn() + 1;
            $pdo->prepare('UPDATE giit_cert_series SET last_no = ? WHERE series_year = ?')->execute([$next, $year]);
            $pdo->commit();
            return 'GIIT' . $year . $next;
        }

        $pdo->prepare('INSERT IGNORE INTO giit_cert_series (series_year, last_no) VALUES (?, 0)')->execute([$year]);
        $st = $pdo->prepare('SELECT last_no FROM giit_cert_series WHERE series_year = ?');
        $st->execute([$year]);
        $next = (int)$st->fetchColumn() + 1;
        return 'GIIT' . $year . $next;
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return 'GIIT' . $year . '1';
    }
}

/**
 * Build certificate number for a course brand.
 * IT → GIIT{year}{n}; Abacus/other → courseAbbrev-regId-### (legacy).
 */
function buildCourseCertificateNumber(
    PDO $pdo,
    string $brand,
    string $regId,
    string $courseName,
    ?int $issueYear = null,
    bool $allocate = true
): string {
    if ($brand === 'it' || $brand === '') {
        return nextGiitCertificateNumber($pdo, $issueYear, $allocate);
    }

    $courseAbv = strtoupper(preg_replace('/[^A-Z0-9]/i', '', substr($courseName, 0, 6)));
    $certBase = $courseAbv . '-' . strtoupper(preg_replace('/\s+/', '', $regId));
    $counter = 1;
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS cert_counters (
            id INT AUTO_INCREMENT PRIMARY KEY,
            reg_id VARCHAR(50) NOT NULL,
            course VARCHAR(200) NOT NULL,
            counter INT NOT NULL DEFAULT 1,
            issued_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_reg_course (reg_id, course)
        )");
        if ($allocate) {
            $pdo->prepare("INSERT INTO cert_counters (reg_id, course, counter)
                           VALUES (?, ?, 1)
                           ON DUPLICATE KEY UPDATE counter = counter + 1")->execute([$regId, $courseName]);
        } else {
            $pdo->prepare("INSERT IGNORE INTO cert_counters (reg_id, course, counter) VALUES (?, ?, 1)")
                ->execute([$regId, $courseName]);
        }
        $cRow = $pdo->prepare('SELECT counter FROM cert_counters WHERE reg_id=? AND course=?');
        $cRow->execute([$regId, $courseName]);
        $counter = (int)($cRow->fetchColumn() ?: 1);
    } catch (Exception $e) {
        $counter = 1;
    }
    return $certBase . '-' . str_pad((string)$counter, 3, '0', STR_PAD_LEFT);
}

/** Public site base URL (parent of admin/atc/dlc) for certificate verify links. */
function certificatePublicBaseUrl(): string
{
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    // Honor reverse-proxy HTTPS
    if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
        $scheme = 'https';
    }
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(dirname($script), '/');
    if (preg_match('#/(admin|atc|dlc)$#i', $dir)) {
        $dir = dirname($dir);
    }
    if ($dir === '/' || $dir === '\\' || $dir === '.' || $dir === '') {
        $dir = '';
    }
    return $scheme . '://' . $host . $dir;
}

function ensureIssuedCertificatesTable(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    if (!isSchemaFlagSet('schema_issued_certificates_v1')) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS issued_certificates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                verify_token VARCHAR(64) NOT NULL,
                cert_no VARCHAR(80) NOT NULL,
                student_name VARCHAR(200) NOT NULL,
                reg_id VARCHAR(80) NOT NULL DEFAULT '',
                course VARCHAR(200) NOT NULL,
                atc_name VARCHAR(200) NOT NULL DEFAULT '',
                atc_code VARCHAR(50) NOT NULL DEFAULT '',
                score INT NOT NULL DEFAULT 0,
                grade VARCHAR(20) NOT NULL DEFAULT '',
                duration VARCHAR(80) NOT NULL DEFAULT '',
                issue_date DATE NOT NULL,
                brand VARCHAR(20) NOT NULL DEFAULT 'it',
                photo_path VARCHAR(255) NULL,
                admission_id INT NULL,
                issued_by_atc_id INT NULL,
                source VARCHAR(20) NOT NULL DEFAULT 'exam',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_verify_token (verify_token),
                KEY idx_cert_no (cert_no)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            $cols = $pdo->query("SHOW COLUMNS FROM issued_certificates LIKE 'photo_path'")->fetch();
            if (!$cols) {
                $pdo->exec("ALTER TABLE issued_certificates ADD COLUMN photo_path VARCHAR(255) NULL AFTER brand");
            }
            markSchemaFlag('schema_issued_certificates_v1');
        } catch (Throwable $e) {
            // retry next request
            return;
        }
    }

    if (!isSchemaFlagSet('schema_issued_certificates_v2')) {
        try {
            $addCol = static function (PDO $pdo, string $col, string $ddl): void {
                $cols = $pdo->query("SHOW COLUMNS FROM issued_certificates LIKE " . $pdo->quote($col))->fetch();
                if (!$cols) {
                    $pdo->exec("ALTER TABLE issued_certificates ADD COLUMN $ddl");
                }
            };
            $addCol($pdo, 'lifecycle_status', "lifecycle_status VARCHAR(20) NOT NULL DEFAULT 'printed' AFTER source");
            $addCol($pdo, 'printed_at', 'printed_at DATETIME NULL AFTER lifecycle_status');
            $addCol($pdo, 'printed_by_user_id', 'printed_by_user_id INT NULL AFTER printed_at');
            $addCol($pdo, 'dispatch_item_id', 'dispatch_item_id INT NULL AFTER printed_by_user_id');
            $addCol($pdo, 'dispatched_at', 'dispatched_at DATETIME NULL AFTER dispatch_item_id');
            $addCol($pdo, 'dispatched_by_user_id', 'dispatched_by_user_id INT NULL AFTER dispatched_at');
            $addCol($pdo, 'template_key', 'template_key VARCHAR(40) NULL AFTER dispatched_by_user_id');

            try {
                $pdo->exec('UPDATE issued_certificates SET lifecycle_status = \'printed\' WHERE lifecycle_status IS NULL OR lifecycle_status = \'\'');
                $pdo->exec('UPDATE issued_certificates SET printed_at = COALESCE(printed_at, created_at) WHERE printed_at IS NULL');
            } catch (Throwable $e) {
                // ignore backfill
            }

            try {
                $idx = $pdo->query("
                    SELECT 1 FROM information_schema.statistics
                    WHERE table_schema = DATABASE()
                      AND table_name = 'issued_certificates'
                      AND index_name = 'idx_ic_admission_brand'
                    LIMIT 1
                ")->fetchColumn();
                if (!$idx) {
                    $pdo->exec('ALTER TABLE issued_certificates ADD INDEX idx_ic_admission_brand (admission_id, brand)');
                }
            } catch (Throwable $e) { /* index optional */ }
            try {
                $idx2 = $pdo->query("
                    SELECT 1 FROM information_schema.statistics
                    WHERE table_schema = DATABASE()
                      AND table_name = 'issued_certificates'
                      AND index_name = 'idx_ic_dispatch_item'
                    LIMIT 1
                ")->fetchColumn();
                if (!$idx2) {
                    $pdo->exec('ALTER TABLE issued_certificates ADD INDEX idx_ic_dispatch_item (dispatch_item_id)');
                }
            } catch (Throwable $e) { /* index optional */ }

            markSchemaFlag('schema_issued_certificates_v2');
        } catch (Throwable $e) {
            // retry next request
            return;
        }
    }

    $done = true;
}

/** Normalize brand used for lifecycle rows (it / abacus). */
function certificateIssuanceBrand(string $brand): string
{
    $brand = strtolower(trim($brand));
    if ($brand === 'abacus' || $brand === 'vedic' || $brand === 'abacus_vedic') {
        return 'abacus';
    }
    if ($brand === '' || $brand === 'it' || $brand === 'giit') {
        return 'it';
    }
    return $brand;
}

function certificateIssuanceTemplateKey(string $brand): string
{
    return certificateIssuanceBrand($brand) === 'abacus' ? 'abacus_vedic' : 'it_course';
}

/** Human label for lifecycle_status. */
function certificateLifecycleLabel(?string $status): string
{
    switch (strtolower(trim((string)$status))) {
        case 'graded':
            return 'Graded';
        case 'print_ready':
            return 'Print-ready';
        case 'printed':
            return 'Printed';
        case 'dispatched':
            return 'Dispatched';
        default:
            return '—';
    }
}

function certificateLifecycleRank(?string $status): int
{
    switch (strtolower(trim((string)$status))) {
        case 'graded':
            return 1;
        case 'print_ready':
            return 2;
        case 'printed':
            return 3;
        case 'dispatched':
            return 4;
        default:
            return 0;
    }
}

function normalizeCertificateIssueDate(string $issueDate): string
{
    $issueDate = trim($issueDate);
    if ($issueDate === '') {
        return date('Y-m-d');
    }
    if (preg_match('#^\d{2}/\d{2}/\d{4}$#', $issueDate)) {
        $ts = DateTime::createFromFormat('d/m/Y', $issueDate);
        return $ts ? $ts->format('Y-m-d') : date('Y-m-d');
    }
    if (strtotime($issueDate) !== false) {
        return date('Y-m-d', strtotime($issueDate));
    }
    return date('Y-m-d');
}

/**
 * Find the latest issuance row for an admission + brand.
 */
function findCertificateIssuance(PDO $pdo, int $admissionId, string $brand = 'it'): ?array
{
    if ($admissionId <= 0) {
        return null;
    }
    ensureIssuedCertificatesTable($pdo);
    $brand = certificateIssuanceBrand($brand);
    try {
        $st = $pdo->prepare("
            SELECT * FROM issued_certificates
            WHERE admission_id = ? AND brand = ?
            ORDER BY id DESC
            LIMIT 1
        ");
        $st->execute([$admissionId, $brand]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Ensure a lifecycle row exists for graded / print-ready (no serial allocation).
 *
 * @param array{
 *   student_name?:string, reg_id?:string, course?:string, grade?:string, score?:int,
 *   atc_name?:string, atc_code?:string, issued_by_atc_id?:?int, photo_path?:string,
 *   print_ready?:bool, source?:string, issue_date?:string
 * } $meta
 */
function ensureCertificateIssuance(PDO $pdo, int $admissionId, string $brand, array $meta = []): ?array
{
    if ($admissionId <= 0) {
        return null;
    }
    ensureIssuedCertificatesTable($pdo);
    $brand = certificateIssuanceBrand($brand);
    $templateKey = certificateIssuanceTemplateKey($brand);
    $desired = !empty($meta['print_ready']) ? 'print_ready' : 'graded';
    $existing = findCertificateIssuance($pdo, $admissionId, $brand);

    $studentName = trim((string)($meta['student_name'] ?? ($existing['student_name'] ?? '')));
    $regId = trim((string)($meta['reg_id'] ?? ($existing['reg_id'] ?? '')));
    $course = trim((string)($meta['course'] ?? ($existing['course'] ?? '')));
    $grade = trim((string)($meta['grade'] ?? ($existing['grade'] ?? '')));
    $score = (int)($meta['score'] ?? ($existing['score'] ?? 0));
    $atcName = trim((string)($meta['atc_name'] ?? ($existing['atc_name'] ?? '')));
    $atcCode = trim((string)($meta['atc_code'] ?? ($existing['atc_code'] ?? '')));
    $photoPath = trim((string)($meta['photo_path'] ?? ($existing['photo_path'] ?? '')));
    $source = trim((string)($meta['source'] ?? ($existing['source'] ?? ($brand === 'abacus' ? 'abacus_vedic' : 'exam'))));
    $issueDate = normalizeCertificateIssueDate((string)($meta['issue_date'] ?? ($existing['issue_date'] ?? date('Y-m-d'))));
    $atcId = isset($meta['issued_by_atc_id'])
        ? ((int)$meta['issued_by_atc_id'] ?: null)
        : (isset($existing['issued_by_atc_id']) ? (int)$existing['issued_by_atc_id'] : null);

    if ($studentName === '' || $course === '') {
        try {
            $st = $pdo->prepare("
                SELECT a.first_name, a.middle_name, a.last_name, a.registration_id, a.roll_no, a.course, a.photo, a.atc_id,
                       atc.name AS atc_name, atc.atc_code
                FROM admissions a
                LEFT JOIN atc_centers atc ON atc.id = a.atc_id
                WHERE a.id = ?
                LIMIT 1
            ");
            $st->execute([$admissionId]);
            $adm = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            if ($studentName === '') {
                $studentName = function_exists('studentDisplayNameFrom')
                    ? studentDisplayNameFrom($adm)
                    : trim(trim((string)($adm['first_name'] ?? '')) . ' ' . trim((string)($adm['last_name'] ?? '')));
            }
            if ($regId === '') {
                $regId = trim((string)($adm['registration_id'] ?? ''));
                if ($regId === '') {
                    $regId = trim((string)($adm['roll_no'] ?? ''));
                }
            }
            if ($course === '') {
                $course = trim((string)($adm['course'] ?? ''));
            }
            if ($photoPath === '') {
                $photoPath = trim((string)($adm['photo'] ?? ''));
            }
            if ($atcName === '') {
                $atcName = trim((string)($adm['atc_name'] ?? ''));
            }
            if ($atcCode === '') {
                $atcCode = trim((string)($adm['atc_code'] ?? ''));
            }
            if (!$atcId && !empty($adm['atc_id'])) {
                $atcId = (int)$adm['atc_id'];
            }
        } catch (Throwable $e) {
            // keep defaults
        }
    }
    if ($studentName === '') {
        $studentName = 'Student';
    }
    if ($course === '') {
        $course = $brand === 'abacus' ? 'Abacus / Vedic Maths' : 'Course';
    }

    try {
        if ($existing) {
            $currentStatus = (string)($existing['lifecycle_status'] ?? 'printed');
            $newStatus = $currentStatus;
            // Never downgrade past print_ready once printed/dispatched
            if (certificateLifecycleRank($currentStatus) < certificateLifecycleRank('printed')) {
                $newStatus = certificateLifecycleRank($desired) > certificateLifecycleRank($currentStatus)
                    ? $desired
                    : $currentStatus;
                if (certificateLifecycleRank($desired) >= 2 && certificateLifecycleRank($currentStatus) < 2) {
                    $newStatus = 'print_ready';
                } elseif (certificateLifecycleRank($currentStatus) < 1) {
                    $newStatus = $desired;
                }
            }

            $pdo->prepare("
                UPDATE issued_certificates SET
                    student_name = ?, reg_id = ?, course = ?, grade = ?, score = ?,
                    atc_name = ?, atc_code = ?, photo_path = ?, issued_by_atc_id = ?,
                    source = ?, template_key = ?, issue_date = ?,
                    lifecycle_status = ?
                WHERE id = ?
            ")->execute([
                $studentName,
                $regId,
                $course,
                $grade,
                $score,
                $atcName,
                $atcCode,
                $photoPath !== '' ? $photoPath : null,
                $atcId,
                $source !== '' ? $source : 'exam',
                $templateKey,
                $issueDate,
                $newStatus,
                (int)$existing['id'],
            ]);
            return findCertificateIssuance($pdo, $admissionId, $brand);
        }

        $token = bin2hex(random_bytes(16));
        $certNo = 'PENDING-' . $admissionId . '-' . strtoupper($brand);
        $pdo->prepare("INSERT INTO issued_certificates
            (verify_token, cert_no, student_name, reg_id, course, atc_name, atc_code,
             score, grade, duration, issue_date, brand, photo_path, admission_id, issued_by_atc_id, source,
             lifecycle_status, template_key)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)")->execute([
            $token,
            $certNo,
            $studentName,
            $regId,
            $course,
            $atcName,
            $atcCode,
            $score,
            $grade,
            '',
            $issueDate,
            $brand,
            $photoPath !== '' ? $photoPath : null,
            $admissionId,
            $atcId,
            $source !== '' ? $source : 'exam',
            $desired,
            $templateKey,
        ]);
        return findCertificateIssuance($pdo, $admissionId, $brand);
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Mark final print: allocate/reuse serial, set printed + operator. Idempotent.
 *
 * @return array{token:string, verify_url:string, cert_no:string, id:int}
 */
function markCertificatePrinted(PDO $pdo, array $data): array
{
    ensureIssuedCertificatesTable($pdo);

    if (!empty($data['preview'])) {
        $peek = trim((string)($data['cert_no'] ?? 'PREVIEW'));
        return [
            'token' => '',
            'verify_url' => rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?sample=1',
            'cert_no' => $peek,
            'id' => 0,
        ];
    }

    $admissionId = (int)($data['admission_id'] ?? 0);
    $brand = certificateIssuanceBrand((string)($data['brand'] ?? 'it'));
    $templateKey = certificateIssuanceTemplateKey($brand);
    $forceNewSerial = !empty($data['force_new_serial']);
    $userId = isset($data['printed_by_user_id']) ? (int)$data['printed_by_user_id'] : (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        $userId = null;
    }

    $issueDate = normalizeCertificateIssueDate((string)($data['issue_date'] ?? date('Y-m-d')));
    $studentName = trim((string)($data['student_name'] ?? ''));
    $regId = trim((string)($data['reg_id'] ?? ''));
    $course = trim((string)($data['course'] ?? ''));
    $grade = trim((string)($data['grade'] ?? ''));
    $score = (int)($data['score'] ?? 0);
    $duration = trim((string)($data['duration'] ?? ''));
    $atcName = trim((string)($data['atc_name'] ?? ''));
    $atcCode = trim((string)($data['atc_code'] ?? ''));
    $photoPath = trim((string)($data['photo_path'] ?? ''));
    $source = trim((string)($data['source'] ?? ($brand === 'abacus' ? 'abacus_vedic' : 'exam'))) ?: 'exam';
    $atcId = isset($data['issued_by_atc_id']) && $data['issued_by_atc_id'] ? (int)$data['issued_by_atc_id'] : null;

    if ($photoPath === '' && $admissionId > 0) {
        try {
            $ps = $pdo->prepare('SELECT photo FROM admissions WHERE id = ? LIMIT 1');
            $ps->execute([$admissionId]);
            $photoPath = trim((string)($ps->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $photoPath = '';
        }
    }

    $existing = $admissionId > 0 ? findCertificateIssuance($pdo, $admissionId, $brand) : null;
    $alreadyPrinted = $existing && certificateLifecycleRank($existing['lifecycle_status'] ?? '') >= 3;
    $reuseSerial = $alreadyPrinted && !$forceNewSerial && trim((string)($existing['cert_no'] ?? '')) !== ''
        && !str_starts_with((string)$existing['cert_no'], 'PENDING-');

    $certNo = $reuseSerial
        ? trim((string)$existing['cert_no'])
        : trim((string)($data['cert_no'] ?? ''));
    if ($certNo === '' || str_starts_with($certNo, 'PENDING-')) {
        $certNo = buildCourseCertificateNumber($pdo, $brand === 'abacus' ? 'abacus' : 'it', $regId, $course, (int)date('Y', strtotime($issueDate)), true);
    }

    $token = $existing && !empty($existing['verify_token'])
        ? (string)$existing['verify_token']
        : bin2hex(random_bytes(16));

    $keepDispatched = $existing && certificateLifecycleRank($existing['lifecycle_status'] ?? '') >= 4;
    $status = $keepDispatched ? 'dispatched' : 'printed';

    if ($existing) {
        $pdo->prepare("
            UPDATE issued_certificates SET
                verify_token = ?, cert_no = ?, student_name = ?, reg_id = ?, course = ?,
                atc_name = ?, atc_code = ?, score = ?, grade = ?, duration = ?, issue_date = ?,
                brand = ?, photo_path = ?, issued_by_atc_id = ?, source = ?,
                lifecycle_status = ?, printed_at = COALESCE(printed_at, NOW()),
                printed_by_user_id = COALESCE(?, printed_by_user_id),
                template_key = ?
            WHERE id = ?
        ")->execute([
            $token,
            $certNo,
            $studentName !== '' ? $studentName : (string)($existing['student_name'] ?? 'Student'),
            $regId,
            $course !== '' ? $course : (string)($existing['course'] ?? ''),
            $atcName,
            $atcCode,
            $score,
            $grade,
            $duration,
            $issueDate,
            $brand,
            $photoPath !== '' ? $photoPath : null,
            $atcId,
            $source,
            $status,
            $userId,
            $templateKey,
            (int)$existing['id'],
        ]);
        $id = (int)$existing['id'];
    } else {
        $pdo->prepare("INSERT INTO issued_certificates
            (verify_token, cert_no, student_name, reg_id, course, atc_name, atc_code,
             score, grade, duration, issue_date, brand, photo_path, admission_id, issued_by_atc_id, source,
             lifecycle_status, printed_at, printed_by_user_id, template_key)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?)")->execute([
            $token,
            $certNo,
            $studentName !== '' ? $studentName : 'Student',
            $regId,
            $course,
            $atcName,
            $atcCode,
            $score,
            $grade,
            $duration,
            $issueDate,
            $brand,
            $photoPath !== '' ? $photoPath : null,
            $admissionId > 0 ? $admissionId : null,
            $atcId,
            $source,
            'printed',
            $userId,
            $templateKey,
        ]);
        $id = (int)$pdo->lastInsertId();
    }

    if ($source === 'manual' && empty($data['preview'])) {
        $scheduleAtcId = (int)($atcId ?? 0);
        if ($scheduleAtcId <= 0 && $admissionId > 0) {
            try {
                $atcLookup = $pdo->prepare('SELECT atc_id FROM admissions WHERE id = ? LIMIT 1');
                $atcLookup->execute([$admissionId]);
                $scheduleAtcId = (int)($atcLookup->fetchColumn() ?: 0);
            } catch (Exception $e) {
                $scheduleAtcId = 0;
            }
        }
        recordManualCertificateExamStatus($pdo, $admissionId, $scheduleAtcId, $score, $issueDate, $course);
    }

    return [
        'token' => $token,
        'verify_url' => rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?t=' . urlencode($token),
        'cert_no' => $certNo,
        'id' => $id,
    ];
}

/**
 * Link a Certificate dispatch line and advance lifecycle to dispatched.
 */
function markCertificateDispatched(PDO $pdo, int $admissionId, int $dispatchItemId, ?int $userId = null, ?string $brand = null): bool
{
    if ($admissionId <= 0 || $dispatchItemId <= 0) {
        return false;
    }
    ensureIssuedCertificatesTable($pdo);
    if (!($userId && $userId > 0)) {
        $sessionUid = (int)($_SESSION['user_id'] ?? 0);
        $userId = $sessionUid > 0 ? $sessionUid : null;
    }

    try {
        $row = null;
        if ($brand !== null && $brand !== '') {
            $row = findCertificateIssuance($pdo, $admissionId, $brand);
        }
        if (!$row) {
            // Prefer printed IT/abacus rows for this admission
            $st = $pdo->prepare("
                SELECT * FROM issued_certificates
                WHERE admission_id = ?
                ORDER BY
                    CASE brand WHEN 'it' THEN 0 WHEN 'abacus' THEN 1 ELSE 2 END,
                    id DESC
                LIMIT 1
            ");
            $st->execute([$admissionId]);
            $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if (!$row) {
            // Create a minimal printed→dispatched placeholder so ATC can still show linkage later
            ensureCertificateIssuance($pdo, $admissionId, $brand ?: 'it', ['print_ready' => true]);
            $row = findCertificateIssuance($pdo, $admissionId, $brand ?: 'it');
        }
        if (!$row) {
            return false;
        }

        $pdo->prepare("
            UPDATE issued_certificates SET
                lifecycle_status = 'dispatched',
                dispatch_item_id = ?,
                dispatched_at = COALESCE(dispatched_at, NOW()),
                dispatched_by_user_id = COALESCE(?, dispatched_by_user_id),
                printed_at = COALESCE(printed_at, NOW())
            WHERE id = ?
        ")->execute([$dispatchItemId, $userId, (int)$row['id']]);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Map admission_id => [brand => row] for listed admissions.
 *
 * @param list<int> $admissionIds
 * @return array<int, array<string, array>>
 */
function getCertificateIssuanceMap(PDO $pdo, array $admissionIds): array
{
    $admissionIds = array_values(array_unique(array_filter(array_map('intval', $admissionIds), static fn($id) => $id > 0)));
    if ($admissionIds === []) {
        return [];
    }
    ensureIssuedCertificatesTable($pdo);
    $ph = implode(',', array_fill(0, count($admissionIds), '?'));
    $map = [];
    try {
        $st = $pdo->prepare("SELECT * FROM issued_certificates WHERE admission_id IN ($ph) ORDER BY id ASC");
        $st->execute($admissionIds);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            $aid = (int)($row['admission_id'] ?? 0);
            $brand = certificateIssuanceBrand((string)($row['brand'] ?? 'it'));
            if ($aid <= 0) {
                continue;
            }
            // Keep latest per brand
            $map[$aid][$brand] = $row;
        }
    } catch (Throwable $e) {
        return [];
    }
    return $map;
}

/**
 * Persist a certificate issuance snapshot and return verify token + URL.
 *
 * @param array{
 *   cert_no:string, student_name:string, reg_id?:string, course:string,
 *   atc_name?:string, atc_code?:string, score:int, grade:string,
 *   duration?:string, issue_date:string, brand?:string, photo_path?:string,
 *   admission_id?:?int, issued_by_atc_id?:?int, source?:string
 * } $data
 * @return array{token:string, verify_url:string, cert_no:string, id:int}
 */
function issueCertificateRecord(PDO $pdo, array $data): array
{
    // Preview / sample must never write a lifecycle row or consume serials.
    if (!empty($data['preview']) || !empty($data['sample'])) {
        $certNo = trim((string)($data['cert_no'] ?? 'PREVIEW'));
        return [
            'token' => '',
            'verify_url' => rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?' . http_build_query([
                'sample' => '1',
                'cert_no' => $certNo,
                'name' => trim((string)($data['student_name'] ?? '')),
                'reg_id' => trim((string)($data['reg_id'] ?? '')),
                'course' => trim((string)($data['course'] ?? '')),
                'atc' => trim((string)($data['atc_name'] ?? '')),
                'grade' => trim((string)($data['grade'] ?? '')),
                'brand' => certificateIssuanceBrand((string)($data['brand'] ?? 'it')),
            ]),
            'cert_no' => $certNo,
            'id' => 0,
        ];
    }

    // Prefer lifecycle-aware print path when admission is known (IT / Abacus / manual).
    if (!empty($data['admission_id'])) {
        return markCertificatePrinted($pdo, $data);
    }

    ensureIssuedCertificatesTable($pdo);
    $token = bin2hex(random_bytes(16));
    $certNo = trim((string)($data['cert_no'] ?? ''));
    $issueDate = normalizeCertificateIssueDate((string)($data['issue_date'] ?? date('Y-m-d')));
    $brand = certificateIssuanceBrand((string)($data['brand'] ?? 'it'));

    $photoPath = trim((string)($data['photo_path'] ?? ''));
    $userId = isset($data['printed_by_user_id']) ? (int)$data['printed_by_user_id'] : (int)($_SESSION['user_id'] ?? 0);
    if ($userId <= 0) {
        $userId = null;
    }

    $stmt = $pdo->prepare("INSERT INTO issued_certificates
        (verify_token, cert_no, student_name, reg_id, course, atc_name, atc_code,
         score, grade, duration, issue_date, brand, photo_path, admission_id, issued_by_atc_id, source,
         lifecycle_status, printed_at, printed_by_user_id, template_key)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,NOW(),?,?)");
    $stmt->execute([
        $token,
        $certNo,
        trim((string)($data['student_name'] ?? '')),
        trim((string)($data['reg_id'] ?? '')),
        trim((string)($data['course'] ?? '')),
        trim((string)($data['atc_name'] ?? '')),
        trim((string)($data['atc_code'] ?? '')),
        (int)($data['score'] ?? 0),
        trim((string)($data['grade'] ?? '')),
        trim((string)($data['duration'] ?? '')),
        $issueDate,
        $brand,
        $photoPath !== '' ? $photoPath : null,
        null,
        isset($data['issued_by_atc_id']) && $data['issued_by_atc_id'] ? (int)$data['issued_by_atc_id'] : null,
        trim((string)($data['source'] ?? 'exam')) ?: 'exam',
        'printed',
        $userId,
        certificateIssuanceTemplateKey($brand),
    ]);

    $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?t=' . urlencode($token);
    return [
        'token' => $token,
        'verify_url' => $verifyUrl,
        'cert_no' => $certNo,
        'id' => (int)$pdo->lastInsertId(),
    ];
}

/**
 * Resolve a public web URL for an issued-certificate photo (relative uploads path).
 */
function issuedCertificatePhotoUrl(?array $record, PDO $pdo): string
{
    if (!$record) {
        return '';
    }
    $rel = trim((string)($record['photo_path'] ?? ''));
    if ($rel === '' && !empty($record['admission_id'])) {
        try {
            $st = $pdo->prepare('SELECT photo FROM admissions WHERE id = ? LIMIT 1');
            $st->execute([(int)$record['admission_id']]);
            $rel = trim((string)($st->fetchColumn() ?: ''));
        } catch (Throwable $e) {
            $rel = '';
        }
    }
    if ($rel === '') {
        return '';
    }
    $fs = __DIR__ . '/../' . ltrim(str_replace('\\', '/', $rel), '/');
    if (!is_file($fs)) {
        return '';
    }
    $ver = @filemtime($fs) ?: time();
    return rtrim(certificatePublicBaseUrl(), '/') . '/' . ltrim(str_replace('\\', '/', $rel), '/') . '?v=' . $ver;
}

function findIssuedCertificateByToken(PDO $pdo, string $token): ?array
{
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{32}$/i', $token)) {
        return null;
    }
    ensureIssuedCertificatesTable($pdo);
    $st = $pdo->prepare('SELECT * FROM issued_certificates WHERE verify_token = ? LIMIT 1');
    $st->execute([$token]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function findIssuedCertificateByCertNo(PDO $pdo, string $certNo): ?array
{
    $certNo = trim($certNo);
    if ($certNo === '') {
        return null;
    }
    ensureIssuedCertificatesTable($pdo);

    $candidates = [$certNo];
    // Accept both GIIT2026-3 and GIIT20263
    if (preg_match('/^(GIIT)(20\d{2})-(\d+)$/i', $certNo, $m)) {
        $candidates[] = strtoupper($m[1]) . $m[2] . $m[3];
    } elseif (preg_match('/^(GIIT)(20\d{2})(\d+)$/i', $certNo, $m)) {
        $candidates[] = strtoupper($m[1]) . $m[2] . '-' . $m[3];
    }
    $candidates = array_values(array_unique($candidates));
    $ph = implode(',', array_fill(0, count($candidates), '?'));
    $st = $pdo->prepare("SELECT * FROM issued_certificates WHERE cert_no IN ($ph) ORDER BY id DESC LIMIT 1");
    $st->execute($candidates);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Ensure the separate provisional_certificates table exists.
 * Kept strictly separate from issued_certificates so provisional downloads
 * never consume official serial numbers or affect HO certified counts.
 */
function ensureProvisionalCertificatesTable(PDO $pdo): void
{
    static $done = false;
    if ($done) {
        return;
    }

    if (!isSchemaFlagSet('schema_provisional_certificates_v1')) {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS provisional_certificates (
                id INT AUTO_INCREMENT PRIMARY KEY,
                verify_token VARCHAR(64) NOT NULL,
                admission_id INT NULL,
                reg_id VARCHAR(80) NOT NULL DEFAULT '',
                student_name VARCHAR(200) NOT NULL,
                course VARCHAR(200) NOT NULL,
                atc_name VARCHAR(200) NOT NULL DEFAULT '',
                atc_code VARCHAR(50) NOT NULL DEFAULT '',
                score INT NULL DEFAULT NULL,
                grade VARCHAR(20) NOT NULL DEFAULT '',
                duration VARCHAR(80) NOT NULL DEFAULT '',
                issue_date DATE NOT NULL,
                valid_till DATE NOT NULL,
                brand VARCHAR(20) NOT NULL DEFAULT 'it',
                photo_path VARCHAR(255) NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_prov_verify_token (verify_token),
                UNIQUE KEY uniq_prov_adm_brand (admission_id, brand),
                KEY idx_prov_reg_id (reg_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
            markSchemaFlag('schema_provisional_certificates_v1');
        } catch (Throwable $e) {
            return;
        }
    }

    $done = true;
}

/**
 * Create or reuse a persistent verification record for a provisional certificate.
 * Reuses the same token per (admission_id, brand) so previously printed PDFs keep
 * resolving cleanly and reflect expiry after 1 month.
 *
 * @param array{
 *   admission_id?:?int, reg_id?:string, student_name:string, course:string,
 *   atc_name?:string, atc_code?:string, score?:?int, grade?:string,
 *   duration?:string, issue_date:string, valid_till?:string, brand?:string,
 *   photo_path?:string
 * } $data
 * @return array{token:string, verify_url:string, valid_till:string, id:int}
 */
function issueProvisionalCertificateRecord(PDO $pdo, array $data): array
{
    ensureProvisionalCertificatesTable($pdo);

    $admissionId = isset($data['admission_id']) && (int)$data['admission_id'] > 0
        ? (int)$data['admission_id']
        : null;
    $brand = certificateIssuanceBrand((string)($data['brand'] ?? 'it'));
    $issueDate = normalizeCertificateIssueDate((string)($data['issue_date'] ?? date('Y-m-d')));
    $issueTs = strtotime($issueDate . ' 00:00:00');
    if ($issueTs === false) {
        $issueTs = strtotime(date('Y-m-d') . ' 00:00:00');
        $issueDate = date('Y-m-d', $issueTs);
    }
    $validTillRaw = trim((string)($data['valid_till'] ?? ''));
    $validTillTs = $validTillRaw !== '' ? strtotime($validTillRaw . ' 00:00:00') : false;
    if ($validTillTs === false) {
        $validTillTs = strtotime('+1 month', $issueTs);
    }
    $validTill = date('Y-m-d', $validTillTs);

    $scoreVal = (array_key_exists('score', $data) && $data['score'] !== null)
        ? (int)$data['score']
        : null;
    $photoPath = trim((string)($data['photo_path'] ?? ''));
    $regId = trim((string)($data['reg_id'] ?? ''));
    $studentName = trim((string)($data['student_name'] ?? ''));
    $course = trim((string)($data['course'] ?? ''));
    $atcName = trim((string)($data['atc_name'] ?? ''));
    $atcCode = trim((string)($data['atc_code'] ?? ''));
    $grade = trim((string)($data['grade'] ?? ''));
    $duration = trim((string)($data['duration'] ?? ''));

    $existing = null;
    if ($admissionId !== null) {
        $st = $pdo->prepare('SELECT id, verify_token FROM provisional_certificates WHERE admission_id = ? AND brand = ? LIMIT 1');
        $st->execute([$admissionId, $brand]);
        $existing = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($existing && !empty($existing['verify_token'])) {
        $token = (string)$existing['verify_token'];
        $id = (int)$existing['id'];
        $upd = $pdo->prepare("UPDATE provisional_certificates
            SET reg_id = ?, student_name = ?, course = ?, atc_name = ?, atc_code = ?,
                score = ?, grade = ?, duration = ?, issue_date = ?, valid_till = ?,
                photo_path = ?, updated_at = NOW()
            WHERE id = ?");
        $upd->execute([
            $regId,
            $studentName,
            $course,
            $atcName,
            $atcCode,
            $scoreVal,
            $grade,
            $duration,
            $issueDate,
            $validTill,
            $photoPath !== '' ? $photoPath : null,
            $id,
        ]);
    } else {
        $token = bin2hex(random_bytes(16));
        $ins = $pdo->prepare("INSERT INTO provisional_certificates
            (verify_token, admission_id, reg_id, student_name, course, atc_name, atc_code,
             score, grade, duration, issue_date, valid_till, brand, photo_path)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $ins->execute([
            $token,
            $admissionId,
            $regId,
            $studentName,
            $course,
            $atcName,
            $atcCode,
            $scoreVal,
            $grade,
            $duration,
            $issueDate,
            $validTill,
            $brand,
            $photoPath !== '' ? $photoPath : null,
        ]);
        $id = (int)$pdo->lastInsertId();
    }

    $verifyUrl = rtrim(certificatePublicBaseUrl(), '/') . '/verify_certificate.php?pt=' . urlencode($token);
    return [
        'token' => $token,
        'verify_url' => $verifyUrl,
        'valid_till' => $validTill,
        'id' => $id,
    ];
}

function findProvisionalCertificateByToken(PDO $pdo, string $token): ?array
{
    $token = trim($token);
    if ($token === '' || !preg_match('/^[a-f0-9]{32}$/i', $token)) {
        return null;
    }
    ensureProvisionalCertificatesTable($pdo);
    $st = $pdo->prepare('SELECT * FROM provisional_certificates WHERE verify_token = ? LIMIT 1');
    $st->execute([$token]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

/**
 * Person name display: First Letter Of Each Word Capital, rest small.
 * Collapses whitespace; empty → ''.
 */
function formatPersonNameTitleCase(string $name): string
{
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if ($name === '') {
        return '';
    }
    if (function_exists('mb_convert_case')) {
        $titled = mb_convert_case(mb_strtolower($name, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    } else {
        $titled = ucwords(strtolower($name));
    }
    return preg_replace_callback("/(['’\\-])(\\p{L})/u", static function (array $m): string {
        return $m[1] . (function_exists('mb_strtoupper') ? mb_strtoupper($m[2], 'UTF-8') : strtoupper($m[2]));
    }, $titled) ?? $titled;
}

/** Join first / middle / last into a title-cased display name. */
function studentDisplayName(?string $first, ?string $middle = null, ?string $last = null): string
{
    $parts = [];
    foreach ([$first, $middle, $last] as $part) {
        $t = trim((string)$part);
        if ($t !== '') {
            $parts[] = $t;
        }
    }
    return formatPersonNameTitleCase(implode(' ', $parts));
}

/**
 * Title-case a student name from a DB/API row.
 * Prefers first/middle/last; falls back to student_name / full_name / name.
 */
function studentDisplayNameFrom(array $row, string $fallbackKey = 'student_name'): string
{
    if (isset($row['first_name']) || isset($row['last_name'])) {
        return studentDisplayName(
            $row['first_name'] ?? '',
            $row['middle_name'] ?? null,
            $row['last_name'] ?? ''
        );
    }
    foreach ([$fallbackKey, 'full_name', 'name', 'student_name'] as $key) {
        if (!empty($row[$key]) && is_string($row[$key])) {
            return formatPersonNameTitleCase($row[$key]);
        }
    }
    return '';
}

/** Title-case common name keys on a POST/row array (mutates in place). */
function applyTitleCaseToNameFields(array &$data, array $keys = [
    'first_name', 'middle_name', 'last_name',
    'cvt_first_name', 'cvt_middle_name', 'cvt_last_name',
    'father_name', 'mother_name',
]): void {
    foreach ($keys as $key) {
        if (!array_key_exists($key, $data) || !is_string($data[$key])) {
            continue;
        }
        $data[$key] = formatPersonNameTitleCase($data[$key]);
    }
}

/**
 * One-time backfill: store admission names in title case so every list/receipt shows correctly.
 */
function ensureAdmissionNamesTitleCased(PDO $pdo): void
{
    if (isSchemaFlagSet('schema_admission_names_titlecase_v1')) {
        return;
    }
    try {
        $pdo->query('SELECT first_name FROM admissions LIMIT 1');
    } catch (Throwable $e) {
        return;
    }
    try {
        $stmt = $pdo->query('SELECT id, first_name, middle_name, last_name FROM admissions');
        $upd = $pdo->prepare('UPDATE admissions SET first_name=?, middle_name=?, last_name=? WHERE id=?');
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $f = formatPersonNameTitleCase((string)($row['first_name'] ?? ''));
            $mRaw = $row['middle_name'];
            $m = ($mRaw === null || trim((string)$mRaw) === '')
                ? $mRaw
                : formatPersonNameTitleCase((string)$mRaw);
            $l = formatPersonNameTitleCase((string)($row['last_name'] ?? ''));
            if ($f === (string)($row['first_name'] ?? '')
                && (string)$m === (string)($row['middle_name'] ?? '')
                && $l === (string)($row['last_name'] ?? '')) {
                continue;
            }
            $upd->execute([$f, $m, $l, (int)$row['id']]);
        }
        markSchemaFlag('schema_admission_names_titlecase_v1');
    } catch (Throwable $e) {
        // Leave flag unset so a later request can retry
    }
}

/** Whether a course should use the typing Statement of Marks particulars table. */
function isTypingCourse(?string $courseType, ?string $courseName = null): bool
{
    $ct = strtolower(trim((string)$courseType));
    if ($ct === 'typing' || str_contains($ct, 'typing')) {
        return true;
    }
    $name = strtolower(trim((string)$courseName));
    return $name !== '' && (bool)preg_match('/\btyping\b/i', $name);
}

/**
 * GIIT IT courses use Exam(/40) + ATC(/60) = 100. Typing / Abacus excluded.
 */
function isGiitItCourse(?string $courseType, ?string $courseName = null): bool
{
    if (isTypingCourse($courseType, $courseName)) {
        return false;
    }
    return strtoupper(trim((string)$courseType)) === 'IT';
}

/** Scale exam correct/total into marks out of 40. */
function scaleExamMarksTo40(int $correct, int $total): int
{
    $correct = max(0, $correct);
    $total = max(0, $total);
    if ($total <= 0) {
        return 0;
    }
    if ($total === 40) {
        return max(0, min(40, $correct));
    }
    return max(0, min(40, (int)round(($correct / $total) * 40)));
}

function ensureAdmissionAtcMarksSchema(PDO $pdo): void
{
    if (!isSchemaFlagSet('schema_admission_atc_marks_v1')) {
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS admission_atc_marks (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    admission_id INT NOT NULL,
                    atc_id INT NULL,
                    atc_marks TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    exam_marks TINYINT UNSIGNED NULL DEFAULT NULL,
                    updated_by_user_id INT NULL,
                    updated_by_role VARCHAR(40) NULL,
                    updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_admission (admission_id),
                    KEY idx_atc (atc_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
            markSchemaFlag('schema_admission_atc_marks_v1');
            markSchemaFlag('schema_admission_atc_marks_v2');
        } catch (Exception $e) {
            // leave unset so next request retries
        }
    }
    if (!isSchemaFlagSet('schema_admission_atc_marks_v2')) {
        try {
            $pdo->exec('ALTER TABLE admission_atc_marks ADD COLUMN exam_marks TINYINT UNSIGNED NULL DEFAULT NULL AFTER atc_marks');
            markSchemaFlag('schema_admission_atc_marks_v2');
        } catch (Exception $e) {
            try {
                $col = $pdo->query("SHOW COLUMNS FROM admission_atc_marks LIKE 'exam_marks'")->fetch(PDO::FETCH_ASSOC);
                if ($col) {
                    markSchemaFlag('schema_admission_atc_marks_v2');
                }
            } catch (Exception $e2) {
            }
        }
    }
}

/**
 * @return array{admission_id:int,atc_id:?int,atc_marks:int,exam_marks:?int,updated_at:?string}|null
 */
function getAdmissionAtcMarks(PDO $pdo, int $admissionId): ?array
{
    if ($admissionId <= 0) {
        return null;
    }
    ensureAdmissionAtcMarksSchema($pdo);
    try {
        $st = $pdo->prepare('SELECT admission_id, atc_id, atc_marks, exam_marks, updated_at FROM admission_atc_marks WHERE admission_id = ? LIMIT 1');
        $st->execute([$admissionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return [
            'admission_id' => (int)$row['admission_id'],
            'atc_id' => isset($row['atc_id']) ? (int)$row['atc_id'] : null,
            'atc_marks' => (int)$row['atc_marks'],
            'exam_marks' => isset($row['exam_marks']) && $row['exam_marks'] !== null ? (int)$row['exam_marks'] : null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    } catch (Exception $e) {
        return null;
    }
}

/**
 * @return array<int,array{atc_marks:int,exam_marks:?int}> admission_id => marks row
 */
function getAdmissionAtcMarksMap(PDO $pdo, array $admissionIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $admissionIds))));
    if ($ids === []) {
        return [];
    }
    ensureAdmissionAtcMarksSchema($pdo);
    $map = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT admission_id, atc_marks, exam_marks FROM admission_atc_marks WHERE admission_id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int)$row['admission_id']] = [
                'atc_marks' => (int)$row['atc_marks'],
                'exam_marks' => isset($row['exam_marks']) && $row['exam_marks'] !== null ? (int)$row['exam_marks'] : null,
            ];
        }
    } catch (Exception $e) {
    }
    return $map;
}

/**
 * @param int|null $examMarks null = leave exam_marks unchanged on update; insert as NULL
 */
function upsertAdmissionAtcMarks(
    PDO $pdo,
    int $admissionId,
    int $atcMarks,
    ?int $atcId = null,
    ?int $updatedByUserId = null,
    ?string $updatedByRole = null,
    ?int $examMarks = null
): bool {
    if ($admissionId <= 0) {
        return false;
    }
    $atcMarks = max(0, min(60, $atcMarks));
    $examVal = $examMarks !== null ? max(0, min(40, $examMarks)) : null;
    ensureAdmissionAtcMarksSchema($pdo);
    try {
        $st = $pdo->prepare("
            INSERT INTO admission_atc_marks (admission_id, atc_id, atc_marks, exam_marks, updated_by_user_id, updated_by_role)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                atc_id = VALUES(atc_id),
                atc_marks = VALUES(atc_marks),
                exam_marks = IF(VALUES(exam_marks) IS NULL, exam_marks, VALUES(exam_marks)),
                updated_by_user_id = VALUES(updated_by_user_id),
                updated_by_role = VALUES(updated_by_role),
                updated_at = CURRENT_TIMESTAMP
        ");
        $st->execute([
            $admissionId,
            $atcId,
            $atcMarks,
            $examVal,
            $updatedByUserId,
            $updatedByRole !== null ? substr($updatedByRole, 0, 40) : null,
        ]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Store Passed or Failed for a manual certificate so Student Marks and exam status match the score.
 */
function recordManualCertificateExamStatus(
    PDO $pdo,
    int $admissionId,
    int $atcId,
    int $score,
    string $examDate,
    string $courseName
): void {
    if ($admissionId <= 0 || $atcId <= 0) {
        return;
    }
    $status = ($score >= 40 && courseExamGradeFromScore($score) !== 'Fail') ? 'Passed' : 'Failed';
    $examDate = trim($examDate) !== '' ? $examDate : date('Y-m-d');
    $courseName = trim($courseName);
    $examTime = '10:00:00';
    $examSlot = 'Morning';
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS exam_schedules (
            id INT AUTO_INCREMENT PRIMARY KEY,
            admission_id INT NOT NULL,
            atc_id INT NOT NULL,
            exam_date DATE DEFAULT NULL,
            exam_time TIME NOT NULL DEFAULT '10:00:00',
            exam_slot ENUM('Morning','Afternoon','Evening') NOT NULL DEFAULT 'Morning',
            exam_hall VARCHAR(100) DEFAULT NULL,
            exam_name VARCHAR(255) DEFAULT NULL,
            exam_portal_id INT DEFAULT NULL,
            allowed_attempts TINYINT UNSIGNED NOT NULL DEFAULT 1,
            exam_status ENUM('Scheduled','Appeared','Passed','Failed','Absent') NOT NULL DEFAULT 'Scheduled',
            notes TEXT DEFAULT NULL,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_atc_id (atc_id),
            INDEX idx_admission_id (admission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $ex = $pdo->prepare('SELECT id, exam_status, exam_date, exam_time, exam_slot, exam_name FROM exam_schedules WHERE admission_id = ? AND atc_id = ? ORDER BY id DESC LIMIT 1');
        $ex->execute([$admissionId, $atcId]);
        $row = $ex->fetch(PDO::FETCH_ASSOC);
        if ($row && ($row['exam_status'] ?? '') === 'Passed' && $status === 'Failed') {
            return;
        }
        if ($row) {
            $date = trim((string)($row['exam_date'] ?? ''));
            if ($date === '' || $date === '0000-00-00') {
                $date = $examDate;
            }
            $time = trim((string)($row['exam_time'] ?? ''));
            if ($time === '' || $time === '00:00:00') {
                $time = $examTime;
            }
            $slot = trim((string)($row['exam_slot'] ?? ''));
            if (!in_array($slot, ['Morning', 'Afternoon', 'Evening'], true)) {
                $slot = $examSlot;
            }
            $name = trim((string)($row['exam_name'] ?? ''));
            if ($name === '') {
                $name = $courseName;
            }
            $pdo->prepare('UPDATE exam_schedules SET exam_status = ?, exam_date = ?, exam_time = ?, exam_slot = ?, exam_name = ? WHERE id = ?')
                ->execute([$status, $date, $time, $slot, $name !== '' ? $name : null, (int)$row['id']]);
            return;
        }
        $pdo->prepare('INSERT INTO exam_schedules (admission_id, atc_id, exam_date, exam_time, exam_slot, exam_name, exam_status, notes) VALUES (?,?,?,?,?,?,?,?)')
            ->execute([
                $admissionId,
                $atcId,
                $examDate,
                $examTime,
                $examSlot,
                $courseName !== '' ? $courseName : null,
                $status,
                'Recorded from manual certificate',
            ]);
    } catch (Exception $e) {
    }
}

/**
 * Fill exam date, time, and slot for students who already have a manual certificate.
 */
function syncManualCertificateExamSchedules(PDO $pdo, int $atcId): void
{
    if ($atcId <= 0) {
        return;
    }
    try {
        ensureIssuedCertificatesTable($pdo);
        $st = $pdo->prepare("SELECT ic.admission_id, ic.score, ic.issue_date, ic.course
                             FROM issued_certificates ic
                             INNER JOIN admissions a ON a.id = ic.admission_id
                             WHERE ic.source = 'manual' AND a.atc_id = ?");
        $st->execute([$atcId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
            recordManualCertificateExamStatus(
                $pdo,
                (int)$row['admission_id'],
                $atcId,
                (int)$row['score'],
                (string)$row['issue_date'],
                (string)$row['course']
            );
        }
    } catch (Exception $e) {
    }
}

/**
 * Compose IT certificate scores from exam(/40) + ATC(/60).
 *
 * @param array|null $examPass from examSubmissionPassRecord / fetchStudentPassingExamResult
 * @return array{exam_40:int,atc_60:?int,total:?int,grade:string,complete:bool,exam_pct:int}
 */
function composeItCertificateScores(?array $examPass, ?int $atcMarks): array
{
    $examPct = (int)($examPass['score'] ?? 0);
    $exam40 = isset($examPass['exam_40'])
        ? max(0, min(40, (int)$examPass['exam_40']))
        : scaleExamMarksTo40(
            (int)($examPass['correct_answers'] ?? 0),
            (int)($examPass['total_questions'] ?? 0)
        );
    $hasAtc = $atcMarks !== null;
    $atc60 = $hasAtc ? max(0, min(60, (int)$atcMarks)) : null;
    $complete = $examPass !== null && $hasAtc;
    $total = $complete ? ($exam40 + (int)$atc60) : null;
    $grade = ($total !== null) ? courseExamGradeFromScore((int)$total) : '';
    return [
        'exam_40' => $exam40,
        'atc_60' => $atc60,
        'total' => $total,
        'grade' => $grade,
        'complete' => $complete,
        'exam_pct' => $examPct,
    ];
}

/**
 * @return array{wpm:int,kph:int}
 */
function typingMarksheetSpeedDefaults(?string $courseName = null): array
{
    $wpm = 30;
    $kph = 9000;
    if (preg_match('/(\d+)\s*wpm/i', (string)$courseName, $m)) {
        $wpm = max(1, (int)$m[1]);
    }
    if (preg_match('/(\d+)\s*kph/i', (string)$courseName, $m)) {
        $kph = max(1, (int)$m[1]);
    }
    return ['wpm' => $wpm, 'kph' => $kph];
}

/**
 * Detect typing course language from course name (defaults to 'English').
 */
function typingCourseLanguage(string $courseName): string
{
    $hasEn = (bool)preg_match('/\benglish\b/i', $courseName);
    $hasMr = (bool)preg_match('/\bmarathi\b/i', $courseName);
    $hasHi = (bool)preg_match('/\bhindi\b/i', $courseName);
    $langs = array_values(array_filter([
        $hasEn ? 'English' : null,
        $hasMr ? 'Marathi' : null,
        $hasHi ? 'Hindi' : null,
    ]));
    return $langs !== [] ? implode(' & ', $langs) : 'English';
}

/**
 * Typing marksheet particular rows (max marks sum to 100), MCCE-style.
 *
 * @return list<array{key:string,label:string,max:int}>
 */
function typingMarksheetParticulars(int $wpm = 30, int $kph = 9000, string $language = 'English'): array
{
    $lang = trim($language) !== '' ? trim($language) : 'English';
    return [
        ['key' => 'typing_speed', 'label' => "Computer Typing Speed @ {$wpm} WPM {$lang}", 'max' => 20],
        ['key' => 'data_entry', 'label' => "Data Entry Speed (Key depressed per hour) {$kph} KPH", 'max' => 30],
        ['key' => 'email', 'label' => 'E-Mail', 'max' => 5],
        ['key' => 'letter', 'label' => 'Letter', 'max' => 15],
        ['key' => 'statement', 'label' => 'Statement', 'max' => 10],
        ['key' => 'basics', 'label' => 'Computer Basics & Fundamentals', 'max' => 20],
    ];
}

function typingMarksheetDefaultContents(int $wpm = 30, string $language = 'English'): string
{
    $lang = trim($language) !== '' ? trim($language) : 'English';
    return "Introduction of Computers & Windows, Internet & its uses, Practice of {$lang} Keyboard & Typing with {$wpm} WPM";
}

function ensureAdmissionTypingMarksSchema(PDO $pdo): void
{
    if (isSchemaFlagSet('schema_admission_typing_marks_v1')) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admission_typing_marks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                admission_id INT NOT NULL,
                atc_id INT NULL,
                marks_json TEXT NOT NULL,
                total_marks TINYINT UNSIGNED NOT NULL DEFAULT 0,
                updated_by_user_id INT NULL,
                updated_by_role VARCHAR(40) NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_admission (admission_id),
                KEY idx_atc (atc_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_admission_typing_marks_v1');
    } catch (Exception $e) {
    }
}

/**
 * Normalize typing particular marks from request/DB.
 *
 * @param array<string,mixed> $raw keyed by particular key or numeric index
 * @return array{obtained:list<int>,by_key:array<string,int>,total:int,complete:bool,grade:string}|null null if invalid
 */
function normalizeTypingParticularMarks(array $raw, int $wpm = 30, int $kph = 9000): ?array
{
    $parts = typingMarksheetParticulars($wpm, $kph);
    $byKey = [];
    $obtained = [];
    foreach ($parts as $i => $p) {
        $key = (string)$p['key'];
        $max = (int)$p['max'];
        $val = null;
        if (array_key_exists($key, $raw)) {
            $val = $raw[$key];
        } elseif (array_key_exists((string)$i, $raw)) {
            $val = $raw[(string)$i];
        } elseif (array_key_exists($i, $raw)) {
            $val = $raw[$i];
        }
        if ($val === null || $val === '') {
            return null;
        }
        $n = (int)$val;
        if ($n < 0 || $n > $max) {
            return null;
        }
        $byKey[$key] = $n;
        $obtained[] = $n;
    }
    $total = array_sum($obtained);
    return [
        'obtained' => $obtained,
        'by_key' => $byKey,
        'total' => $total,
        'complete' => true,
        'grade' => courseExamGradeFromScore($total),
    ];
}

/**
 * @return array{admission_id:int,atc_id:?int,by_key:array<string,int>,obtained:list<int>,total:int,grade:string,updated_at:?string}|null
 */
function getAdmissionTypingMarks(PDO $pdo, int $admissionId, int $wpm = 30, int $kph = 9000): ?array
{
    if ($admissionId <= 0) {
        return null;
    }
    ensureAdmissionTypingMarksSchema($pdo);
    try {
        $st = $pdo->prepare('SELECT admission_id, atc_id, marks_json, total_marks, updated_at FROM admission_typing_marks WHERE admission_id = ? LIMIT 1');
        $st->execute([$admissionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $decoded = json_decode((string)($row['marks_json'] ?? ''), true);
        if (!is_array($decoded)) {
            return null;
        }
        $norm = normalizeTypingParticularMarks($decoded, $wpm, $kph);
        if ($norm === null) {
            return null;
        }
        return [
            'admission_id' => (int)$row['admission_id'],
            'atc_id' => isset($row['atc_id']) ? (int)$row['atc_id'] : null,
            'by_key' => $norm['by_key'],
            'obtained' => $norm['obtained'],
            'total' => (int)$norm['total'],
            'grade' => $norm['grade'],
            'updated_at' => $row['updated_at'] ?? null,
        ];
    } catch (Exception $e) {
        return null;
    }
}

/**
 * @return array<int,array{total:int,by_key:array<string,int>,obtained:list<int>,grade:string}>
 */
function getAdmissionTypingMarksMap(PDO $pdo, array $admissionIds, int $wpm = 30, int $kph = 9000): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $admissionIds))));
    if ($ids === []) {
        return [];
    }
    ensureAdmissionTypingMarksSchema($pdo);
    $map = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("SELECT admission_id, marks_json, total_marks FROM admission_typing_marks WHERE admission_id IN ($placeholders)");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $decoded = json_decode((string)($row['marks_json'] ?? ''), true);
            if (!is_array($decoded)) {
                continue;
            }
            $norm = normalizeTypingParticularMarks($decoded, $wpm, $kph);
            if ($norm === null) {
                continue;
            }
            $map[(int)$row['admission_id']] = [
                'total' => (int)$norm['total'],
                'by_key' => $norm['by_key'],
                'obtained' => $norm['obtained'],
                'grade' => $norm['grade'],
            ];
        }
    } catch (Exception $e) {
    }
    return $map;
}

function upsertAdmissionTypingMarks(
    PDO $pdo,
    int $admissionId,
    array $rawMarks,
    ?int $atcId = null,
    ?int $updatedByUserId = null,
    ?string $updatedByRole = null,
    int $wpm = 30,
    int $kph = 9000
): bool {
    if ($admissionId <= 0) {
        return false;
    }
    $norm = normalizeTypingParticularMarks($rawMarks, $wpm, $kph);
    if ($norm === null) {
        return false;
    }
    ensureAdmissionTypingMarksSchema($pdo);
    try {
        $st = $pdo->prepare("
            INSERT INTO admission_typing_marks (admission_id, atc_id, marks_json, total_marks, updated_by_user_id, updated_by_role)
            VALUES (?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                atc_id = VALUES(atc_id),
                marks_json = VALUES(marks_json),
                total_marks = VALUES(total_marks),
                updated_by_user_id = VALUES(updated_by_user_id),
                updated_by_role = VALUES(updated_by_role),
                updated_at = CURRENT_TIMESTAMP
        ");
        $st->execute([
            $admissionId,
            $atcId,
            json_encode($norm['by_key'], JSON_UNESCAPED_UNICODE),
            (int)$norm['total'],
            $updatedByUserId,
            $updatedByRole !== null ? substr($updatedByRole, 0, 40) : null,
        ]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Physical Abacus / Vedic Maths centre exam results (not from the online exam portal).
 * ATC enters level + grade (+ optional score) after the exam at the centre.
 */
function ensureAdmissionAbacusMarksSchema(PDO $pdo): void
{
    if (isSchemaFlagSet('schema_admission_abacus_marks_v1')) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS admission_abacus_marks (
                id INT AUTO_INCREMENT PRIMARY KEY,
                admission_id INT NOT NULL,
                atc_id INT NULL,
                level VARCHAR(16) NOT NULL,
                grade VARCHAR(8) NOT NULL,
                score TINYINT UNSIGNED NULL,
                exam_date DATE NULL,
                updated_by_user_id INT NULL,
                updated_by_role VARCHAR(40) NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_admission (admission_id),
                KEY idx_atc (atc_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_admission_abacus_marks_v1');
    } catch (Exception $e) {
    }
}

/**
 * @return array{level:string,grade:string,score:?int}|null
 */
function normalizeAbacusVedicMarks(string $level, string $grade, $score = null): ?array
{
    $level = normalizeAbacusCertificateLevel($level);
    if ($level === '' || !preg_match('/^([1-8])(st|nd|rd|th)$/i', $level, $lm)) {
        return null;
    }
    $level = abacusCertificateLevelOrdinal((int)$lm[1]);
    $grade = trim($grade);
    $allowed = abacusVedicCertificateGrades();
    $scoreInt = null;
    if ($score !== null && $score !== '') {
        if (!is_numeric($score)) {
            return null;
        }
        $scoreInt = (int)$score;
        if ($scoreInt < 0 || $scoreInt > 100) {
            return null;
        }
    }
    if ($grade === '' && $scoreInt !== null) {
        $grade = courseExamGradeFromScore($scoreInt);
    }
    if (!in_array($grade, $allowed, true)) {
        return null;
    }
    return [
        'level' => $level,
        'grade' => $grade,
        'score' => $scoreInt,
    ];
}

/**
 * @return array{admission_id:int,atc_id:?int,level:string,grade:string,score:?int,exam_date:?string,updated_at:?string}|null
 */
function getAdmissionAbacusMarks(PDO $pdo, int $admissionId): ?array
{
    if ($admissionId <= 0) {
        return null;
    }
    ensureAdmissionAbacusMarksSchema($pdo);
    try {
        $st = $pdo->prepare('
            SELECT admission_id, atc_id, level, grade, score, exam_date, updated_at
            FROM admission_abacus_marks
            WHERE admission_id = ?
            LIMIT 1
        ');
        $st->execute([$admissionId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        $norm = normalizeAbacusVedicMarks(
            (string)($row['level'] ?? ''),
            (string)($row['grade'] ?? ''),
            $row['score'] ?? null
        );
        if ($norm === null) {
            return null;
        }
        return [
            'admission_id' => (int)$row['admission_id'],
            'atc_id' => isset($row['atc_id']) ? (int)$row['atc_id'] : null,
            'level' => $norm['level'],
            'grade' => $norm['grade'],
            'score' => $norm['score'],
            'exam_date' => $row['exam_date'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    } catch (Exception $e) {
        return null;
    }
}

/**
 * @param list<int> $admissionIds
 * @return array<int,array{level:string,grade:string,score:?int,exam_date:?string}>
 */
function getAdmissionAbacusMarksMap(PDO $pdo, array $admissionIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $admissionIds))));
    if ($ids === []) {
        return [];
    }
    ensureAdmissionAbacusMarksSchema($pdo);
    $map = [];
    try {
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $st = $pdo->prepare("
            SELECT admission_id, level, grade, score, exam_date
            FROM admission_abacus_marks
            WHERE admission_id IN ($placeholders)
        ");
        $st->execute($ids);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $norm = normalizeAbacusVedicMarks(
                (string)($row['level'] ?? ''),
                (string)($row['grade'] ?? ''),
                $row['score'] ?? null
            );
            if ($norm === null) {
                continue;
            }
            $map[(int)$row['admission_id']] = [
                'level' => $norm['level'],
                'grade' => $norm['grade'],
                'score' => $norm['score'],
                'exam_date' => $row['exam_date'] ?? null,
            ];
        }
    } catch (Exception $e) {
    }
    return $map;
}

function upsertAdmissionAbacusMarks(
    PDO $pdo,
    int $admissionId,
    string $level,
    string $grade,
    $score = null,
    ?int $atcId = null,
    ?int $updatedByUserId = null,
    ?string $updatedByRole = null,
    ?string $examDate = null
): bool {
    if ($admissionId <= 0) {
        return false;
    }
    $norm = normalizeAbacusVedicMarks($level, $grade, $score);
    if ($norm === null) {
        return false;
    }
    $examDateSql = null;
    if ($examDate !== null && trim($examDate) !== '') {
        $ts = strtotime(trim($examDate));
        if ($ts !== false) {
            $examDateSql = date('Y-m-d', $ts);
        }
    }
    ensureAdmissionAbacusMarksSchema($pdo);
    try {
        $st = $pdo->prepare("
            INSERT INTO admission_abacus_marks
                (admission_id, atc_id, level, grade, score, exam_date, updated_by_user_id, updated_by_role)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                atc_id = VALUES(atc_id),
                level = VALUES(level),
                grade = VALUES(grade),
                score = VALUES(score),
                exam_date = VALUES(exam_date),
                updated_by_user_id = VALUES(updated_by_user_id),
                updated_by_role = VALUES(updated_by_role),
                updated_at = CURRENT_TIMESTAMP
        ");
        $st->execute([
            $admissionId,
            $atcId,
            $norm['level'],
            $norm['grade'],
            $norm['score'],
            $examDateSql,
            $updatedByUserId,
            $updatedByRole !== null ? substr($updatedByRole, 0, 40) : null,
        ]);
        return true;
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Spread an overall score (0–100) across component maxes so the parts sum to $totalScore.
 *
 * @param list<int> $maxes
 * @return list<int>
 */
function allocateScoreAcrossMaxes(int $totalScore, array $maxes): array
{
    $n = count($maxes);
    if ($n === 0) {
        return [];
    }
    $totalMax = array_sum($maxes);
    if ($totalMax <= 0) {
        return array_fill(0, $n, 0);
    }
    $totalScore = max(0, min($totalMax, $totalScore));
    $raw = [];
    $fracs = [];
    foreach ($maxes as $i => $max) {
        $exact = $totalScore * ($max / $totalMax);
        $raw[$i] = (int)floor($exact);
        $fracs[$i] = $exact - $raw[$i];
    }
    $remain = $totalScore - array_sum($raw);
    arsort($fracs);
    foreach (array_keys($fracs) as $i) {
        if ($remain <= 0) {
            break;
        }
        if ($raw[$i] < (int)$maxes[$i]) {
            $raw[$i]++;
            $remain--;
        }
    }
    return array_values($raw);
}

/**
 * Generate a QR for $url and draw it on the PDF as black modules only
 * (no white background card). Returns null (no temp file to clean).
 */
function embedCertificateVerifyQr($pdf, string $url, float $x = 168.0, float $y = 242.0, float $sizeMm = 24.0): ?string
{
    $url = trim($url);
    if ($url === '') {
        return null;
    }

    $qrLib = __DIR__ . '/../assets/phpqrcode/qrcode.php';
    if (!is_file($qrLib)) {
        return null;
    }
    if (!class_exists('QRCode', false)) {
        require_once $qrLib;
    }

    try {
        $generator = new QRCode($url, ['s' => 'qrl']);
        $ref = new ReflectionClass($generator);
        $method = $ref->getMethod('dispatch_encode');
        $method->setAccessible(true);
        $code = $method->invoke($generator, $url, ['s' => 'qrl']);
        $matrix = $code['b'] ?? null;
        if (!is_array($matrix) || $matrix === []) {
            return null;
        }

        $rows = count($matrix);
        $cols = count($matrix[0]);
        if ($rows < 1 || $cols < 1) {
            return null;
        }

        $module = $sizeMm / max($rows, $cols);
        $drawW = $cols * $module;
        $drawH = $rows * $module;
        $ox = $x + ($sizeMm - $drawW) / 2;
        $oy = $y + ($sizeMm - $drawH) / 2;

        $pdf->SetFillColor(15, 15, 15);
        $pdf->SetDrawColor(15, 15, 15);
        $pdf->SetLineWidth(0);
        foreach ($matrix as $ry => $row) {
            if (!is_array($row)) {
                continue;
            }
            foreach ($row as $rx => $dark) {
                if (!$dark) {
                    continue;
                }
                $pdf->Rect(
                    $ox + ((int)$rx) * $module,
                    $oy + ((int)$ry) * $module,
                    $module + 0.02,
                    $module + 0.02,
                    'F'
                );
            }
        }

        $pdf->SetTextColor(50, 50, 50);
        $pdf->SetFont('Helvetica', '', 5.5);
        $pdf->SetXY($x, $y + $sizeMm + 0.3);
        $pdf->Cell($sizeMm, 2.8, 'Scan to verify', 0, 0, 'C');
        return null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Start a one-page A4 FPDI document for course certificates.
 * Forces A4 + disables auto page-break so Corel blanks (~185×275mm MediaBox)
 * cannot spill photo/QR/footer onto extra pages.
 *
 * @param array{type?:string,path?:string}|null $template
 * @return array{0:\setasign\Fpdi\Fpdi,1:float,2:float}
 */
function beginCourseCertificatePdf(?array $template): array
{
    if (!class_exists(\setasign\Fpdi\Fpdi::class, false)) {
        $autoload = __DIR__ . '/../assets/fpdi/fpdi_autoload.php';
        if (is_file($autoload)) {
            require_once $autoload;
        }
    }

    $pdf = new \setasign\Fpdi\Fpdi();
    $W = 210.0;
    $H = 297.0;
    $pdf->SetAutoPageBreak(false);
    $pdf->SetMargins(0, 0, 0);
    $pdf->AddPage('P', [$W, $H]);

    if ($template && ($template['type'] ?? '') === 'pdf' && !empty($template['path']) && is_file($template['path'])) {
        $pdf->setSourceFile($template['path']);
        $tplId = $pdf->importPage(1);
        // Stretch blank to A4 so overlay coords stay consistent
        $pdf->useTemplate($tplId, 0, 0, $W, $H);
    } elseif ($template && ($template['type'] ?? '') === 'png' && !empty($template['path']) && is_file($template['path'])) {
        $pdf->Image($template['path'], 0, 0, $W, $H, 'PNG');
    }

    return [$pdf, $W, $H];
}

/**
 * Overlay layout + typography for GIIT blank course certificate (A4 mm).
 * Full body block matches official sample line order.
 *
 * @return array<string,float|string>
 */
function courseCertificateOverlayLayout(): array
{
    return [
        // Body lines (top → bottom)
        'certify_y' => 128.0,
        'name_y' => 140.0,
        'completed_y' => 152.0,
        'course_y' => 164.0,
        'conducted_label_y' => 176.0,
        'atc_y' => 186.0,
        'duration_y' => 198.0,
        'grade_y' => 208.0,
        // Footer — keep above signature band; QR shares this row
        'cert_x' => 28.0,
        'cert_y' => 226.0,
        'date_y' => 234.0,
        'photo_x' => 162.0,
        'photo_y' => 118.0,
        'photo_w' => 28.0,
        'photo_h' => 34.0,
        'qr_x' => 168.0,
        'qr_y' => 224.0,
        'qr_size' => 20.0,
        // Typography (Times) — labels match ATC/duration/grade (navy bold)
        'label_size' => 13.0,
        'label_style' => 'B',
        'label_color' => '0,0,128',
        'name_size' => 20.0,
        'name_style' => 'B',
        'name_color' => '192,0,0',
        'course_size' => 15.0,
        'course_style' => 'B',
        'course_color' => '192,0,0',
        'meta_size' => 13.0,
        'meta_style' => 'B',
        'meta_color' => '0,0,128',
        'footer_size' => 11.0,
        'footer_style' => 'B',
        'footer_color' => '30,30,30',
    ];
}

/** Grade line text matching GIIT sample wording/quotes. */
function courseCertificateGradeLine(string $grade): string
{
    return 'and has passed the examination with "' . $grade . '" grade';
}

/**
 * Word-wrap text to fit a max width using the current FPDF/FPDI font metrics.
 *
 * @param object $pdf FPDF/FPDI instance with GetStringWidth()
 * @return list<string>
 */
function wrapPdfTextLines($pdf, string $text, float $maxWidthMm): array
{
    $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
    if ($text === '') {
        return [''];
    }
    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    if ($words === []) {
        return [''];
    }
    $lines = [];
    $current = '';
    foreach ($words as $word) {
        $trial = $current === '' ? $word : ($current . ' ' . $word);
        if ($pdf->GetStringWidth($trial) <= $maxWidthMm) {
            $current = $trial;
            continue;
        }
        if ($current !== '') {
            $lines[] = $current;
        }
        // Extremely long single token: hard-split by characters
        if ($pdf->GetStringWidth($word) > $maxWidthMm) {
            $chunk = '';
            $chars = preg_split('//u', $word, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            foreach ($chars as $ch) {
                $t2 = $chunk . $ch;
                if ($chunk !== '' && $pdf->GetStringWidth($t2) > $maxWidthMm) {
                    $lines[] = $chunk;
                    $chunk = $ch;
                } else {
                    $chunk = $t2;
                }
            }
            $current = $chunk;
        } else {
            $current = $word;
        }
    }
    if ($current !== '') {
        $lines[] = $current;
    }
    return $lines !== [] ? $lines : [''];
}

/**
 * Prefer certificate layout for typing-style titles:
 * Line 1 — course title before "Typing Speed"
 * Line 2 — starts with "Typing Speed … WPM/KPH"
 *
 * @return list<string>|null Forced lines, or null if no Typing Speed clause
 */
function splitCertificateCourseNameAtSpeed(string $courseName): ?array
{
    $normalized = trim(preg_replace('/\s+/u', ' ', str_replace(["\r\n", "\r", "\n"], ' ', $courseName)) ?? $courseName);
    if ($normalized === '') {
        return null;
    }
    // Break immediately before "Typing Speed" (2nd line always starts with those words)
    if (preg_match('/^(.*?)\s+(Typing\s+Speed\b.*)$/iu', $normalized, $m)) {
        $before = trim($m[1]);
        $after = trim($m[2]);
        if ($before !== '' && $after !== '') {
            return [$before, $after];
        }
    }
    // Fallback: bare "Speed …" → normalize line 2 to start with "Typing Speed"
    if (preg_match('/^(.*?)\s+(Speed\b.*)$/iu', $normalized, $m)) {
        $before = trim($m[1]);
        $after = trim($m[2]);
        if ($before !== '' && $after !== '') {
            if (!preg_match('/^Typing\s+/iu', $after)) {
                $after = 'Typing ' . $after;
            }
            return [$before, $after];
        }
    }
    return null;
}

/**
 * Fit course title into at most $maxLines by wrapping and shrinking font if needed.
 * Typing courses force a break so line 2 starts with "Typing Speed".
 *
 * @param object $pdf
 * @return array{0:list<string>,1:float} [lines, fontSize]
 */
function fitCertificateCourseNameLines(
    $pdf,
    string $courseName,
    float $maxWidthMm,
    float $preferredSize,
    string $style,
    int $maxLines = 3
): array {
    $maxLines = max(1, min(3, $maxLines));
    $sizes = array_values(array_unique(array_filter([
        $preferredSize,
        $preferredSize - 1.5,
        $preferredSize - 3.0,
        12.0,
        11.0,
        10.0,
    ], static fn($s) => $s >= 9.5)));

    $forced = splitCertificateCourseNameAtSpeed($courseName);
    $bestLines = [$courseName];
    $bestSize = $preferredSize;

    foreach ($sizes as $sz) {
        $pdf->SetFont('Times', $style, $sz);

        if ($forced !== null) {
            $lines = [];
            foreach ($forced as $part) {
                foreach (wrapPdfTextLines($pdf, $part, $maxWidthMm) as $ln) {
                    $lines[] = $ln;
                }
            }
        } else {
            $lines = wrapPdfTextLines($pdf, $courseName, $maxWidthMm);
        }

        $bestLines = $lines;
        $bestSize = $sz;
        if (count($lines) <= $maxLines) {
            return [$lines, $sz];
        }
    }

    // Still too many lines at smallest size — keep first (maxLines-1), merge rest into last
    $pdf->SetFont('Times', $style, $bestSize);
    $head = array_slice($bestLines, 0, $maxLines - 1);
    $tail = trim(implode(' ', array_slice($bestLines, $maxLines - 1)));
    while ($tail !== '' && $pdf->GetStringWidth($tail) > $maxWidthMm && $bestSize > 9.5) {
        $bestSize -= 0.5;
        $pdf->SetFont('Times', $style, $bestSize);
    }
    if ($tail !== '' && $pdf->GetStringWidth($tail) > $maxWidthMm) {
        // Ellipsize last line as last resort
        while (mb_strlen($tail) > 8 && $pdf->GetStringWidth($tail . '…') > $maxWidthMm) {
            $tail = mb_substr($tail, 0, -1);
        }
        $tail .= '…';
    }
    $head[] = $tail;
    return [$head, $bestSize];
}

/**
 * Paint the centered certificate body text (labels + dynamic values) onto an FPDI page.
 * Long course names wrap onto 2–3 lines and push following lines down.
 *
 * @param callable(string,float,float,string,string):void $put Centered text helper
 * @param object|null $pdf Optional FPDI instance for width-aware wrapping
 */
function paintCourseCertificateBodyText(
    callable $put,
    string $fullName,
    string $courseName,
    string $conductedAt,
    string $durationLine,
    string $gradeLine,
    ?array $layout = null,
    $pdf = null,
    ?float $pageW = null
): void {
    $L = $layout ?? courseCertificateOverlayLayout();
    $put('This is to certify That', (float)$L['certify_y'], (float)$L['label_size'], (string)$L['label_style'], (string)$L['label_color']);
    $put($fullName, (float)$L['name_y'], (float)$L['name_size'], (string)$L['name_style'], (string)$L['name_color']);
    $put('Has Successfully completed', (float)$L['completed_y'], (float)$L['label_size'], (string)$L['label_style'], (string)$L['label_color']);

    $courseY = (float)$L['course_y'];
    $courseSize = (float)$L['course_size'];
    $courseStyle = (string)$L['course_style'];
    $courseColor = (string)$L['course_color'];
    $lineGap = 6.4;
    $extraShift = 0.0;

    if ($pdf !== null && $pageW !== null && $pageW > 0) {
        $maxWidth = max(100.0, $pageW - 44.0); // side margins; stay clear of edges
        [$courseLines, $courseSize] = fitCertificateCourseNameLines(
            $pdf,
            $courseName,
            $maxWidth,
            (float)$L['course_size'],
            $courseStyle,
            3
        );
        $y = $courseY;
        foreach ($courseLines as $i => $line) {
            $put($line, $y, $courseSize, $courseStyle, $courseColor);
            if ($i < count($courseLines) - 1) {
                $y += $lineGap;
            }
        }
        $used = max(0, count($courseLines) - 1);
        $extraShift = $used * $lineGap;
        // Keep a little air before "Conducted at" when course grew
        if ($used > 0) {
            $extraShift += 1.5;
        }
    } else {
        $put($courseName, $courseY, $courseSize, $courseStyle, $courseColor);
    }

    $put('Conducted at', (float)$L['conducted_label_y'] + $extraShift, (float)$L['label_size'], (string)$L['label_style'], (string)$L['label_color']);
    $put($conductedAt, (float)$L['atc_y'] + $extraShift, (float)$L['meta_size'], (string)$L['meta_style'], (string)$L['meta_color']);
    $put($durationLine, (float)$L['duration_y'] + $extraShift, (float)$L['meta_size'], (string)$L['meta_style'], (string)$L['meta_color']);
    $put($gradeLine, (float)$L['grade_y'] + $extraShift, (float)$L['meta_size'], (string)$L['meta_style'], (string)$L['meta_color']);
}

/**
 * Drawn Gyanam Abacus completion certificate frame (used when no official PDF/PNG is uploaded).
 * Field positions match GIIT overlay coordinates in generate_course_certificate.php.
 */
function gyanamAbacusCourseCertificateDrawFrame($pdf, float $W, float $H): void {
    $red   = [196, 30, 58];
    $green = [22, 140, 62];
    $navy  = [30, 40, 70];
    $muted = [90, 90, 90];

    $pdf->SetFillColor(255, 255, 255);
    $pdf->Rect(0, 0, $W, $H, 'F');

    $pdf->SetDrawColor($red[0], $red[1], $red[2]);
    $pdf->SetLineWidth(1.4);
    $pdf->Rect(8, 8, $W - 16, $H - 16);
    $pdf->SetDrawColor($green[0], $green[1], $green[2]);
    $pdf->SetLineWidth(0.45);
    $pdf->Rect(11, 11, $W - 22, $H - 22);

    $logo = admissionFormBrandLogoPath('abacus');
    if (is_file($logo)) {
        try {
            $pdf->Image($logo, ($W - 62) / 2, 16, 62);
        } catch (\Throwable $e) {
            // skip logo
        }
    }

    $pdf->SetTextColor($muted[0], $muted[1], $muted[2]);
    $pdf->SetFont('Helvetica', '', 8);
    $pdf->SetXY(0, 38);
    $pdf->Cell($W, 4, 'Reg. under Udyam (MSME) No. MH-14-0160225', 0, 0, 'C');

    $pdf->SetTextColor($navy[0], $navy[1], $navy[2]);
    $pdf->SetFont('Helvetica', 'B', 11);
    $pdf->SetXY(0, 44);
    $pdf->Cell($W, 5, 'GYANAM INDIA EDUCATIONAL SERVICES', 0, 0, 'C');

    $pdf->SetTextColor($red[0], $red[1], $red[2]);
    $pdf->SetFont('Times', 'B', 20);
    $pdf->SetXY(0, 51);
    $pdf->Cell($W, 8, 'Gyanam Abacus Academy', 0, 0, 'C');

    $pdf->SetTextColor($green[0], $green[1], $green[2]);
    $pdf->SetFont('Helvetica', 'B', 11);
    $pdf->SetXY(0, 59);
    $pdf->Cell($W, 5, 'Abacus & Vedic Maths', 0, 0, 'C');

    $pdf->SetFillColor($red[0], $red[1], $red[2]);
    $pdf->Rect(28, 70, $W - 56, 16, 'F');
    $pdf->SetTextColor(255, 255, 255);
    $pdf->SetFont('Times', 'BI', 22);
    $pdf->SetXY(0, 73);
    $pdf->Cell($W, 10, 'Certificate', 0, 0, 'C');

    // Body labels/values are painted once by paintCourseCertificateBodyText()
    // using courseCertificateOverlayLayout() — do not draw them here or they overlap.

    $L = courseCertificateOverlayLayout();
    $pdf->SetDrawColor(40, 40, 40);
    $pdf->SetLineWidth(0.35);
    $pdf->Rect(
        (float)$L['photo_x'] - 1.0,
        (float)$L['photo_y'] - 1.0,
        (float)$L['photo_w'] + 2.0,
        (float)$L['photo_h'] + 2.0
    );

    $pdf->SetDrawColor(180, 180, 180);
    $pdf->SetLineWidth(0.3);
    $pdf->Line(48, 248, 90, 248);
    $pdf->Line($W - 90, 248, $W - 48, 248);

    $pdf->SetTextColor($red[0], $red[1], $red[2]);
    $pdf->SetFont('Helvetica', 'B', 8);
    $pdf->SetXY(48, 250);
    $pdf->Cell(42, 4, 'Authorized Signatory', 0, 0, 'C');
    $pdf->SetXY($W - 90, 250);
    $pdf->Cell(42, 4, 'Authorized Signatory', 0, 0, 'C');
    $pdf->SetTextColor(40, 40, 40);
    $pdf->SetFont('Helvetica', '', 7);
    $pdf->SetXY(0, 255);
    $pdf->Cell($W, 4, 'for GYANAM INDIA EDUCATIONAL SERVICES', 0, 0, 'C');

    $pdf->SetFont('Helvetica', '', 8);
    $pdf->SetXY(0, 280);
    $pdf->Cell($W, 4, '(Grade : A++: 90 & above, A+ : 80 to 89, A : 66 to 79, B : 55 to 65, C : 40 to 54)', 0, 0, 'C');
}

/**
 * Allowed announcement audiences.
 *
 * @return list<string>
 */
function announcementAudienceOptions(): array {
    return ['All', 'Admin', 'ATC', 'DLC'];
}

/**
 * Normalize a posted/stored audience value to a known option.
 */
function normalizeAnnouncementAudience(?string $audience): string {
    $audience = trim((string)$audience);
    foreach (announcementAudienceOptions() as $opt) {
        if (strcasecmp($audience, $opt) === 0) {
            return $opt;
        }
    }
    return 'All';
}

/**
 * Ensure announcements columns support Admin audience + ATC visibility mapping.
 * Old ENUM(target_audience) without 'Admin' silently stored '' and hid banners everywhere.
 */
function ensureAnnouncementAtcVisibilitySchema(PDO $pdo): void {
    static $done = false;
    if ($done || isSchemaFlagSet('schema_announcements_visibility_v1')) {
        $done = true;
        return;
    }
    $done = true;
    try {
        $colMeta = $pdo->query('SHOW COLUMNS FROM announcements')->fetchAll(PDO::FETCH_ASSOC);
        $cols = array_column($colMeta, 'Field');
        $typeByField = [];
        foreach ($colMeta as $c) {
            $typeByField[$c['Field']] = strtolower((string)($c['Type'] ?? ''));
        }

        // Widen target_audience so Admin (and future values) can be stored
        $audType = $typeByField['target_audience'] ?? '';
        $needsWiden = $audType === ''
            || str_contains($audType, 'enum')
            || (str_contains($audType, 'varchar') && preg_match('/varchar\((\d+)\)/', $audType, $m) && (int)$m[1] < 20);
        if ($needsWiden || !in_array('target_audience', $cols, true)) {
            if (!in_array('target_audience', $cols, true)) {
                $pdo->exec("ALTER TABLE announcements ADD COLUMN target_audience VARCHAR(20) NOT NULL DEFAULT 'All'");
            } else {
                $pdo->exec("ALTER TABLE announcements MODIFY COLUMN target_audience VARCHAR(20) NOT NULL DEFAULT 'All'");
            }
        }

        if (!in_array('orientation', $cols, true)) {
            $pdo->exec("ALTER TABLE announcements ADD COLUMN orientation VARCHAR(20) NOT NULL DEFAULT 'horizontal'");
        }
        if (!in_array('visibility_scope', $cols, true)) {
            $pdo->exec("ALTER TABLE announcements ADD COLUMN visibility_scope VARCHAR(20) NOT NULL DEFAULT 'all' COMMENT 'all|type|specific'");
        }
        if (!in_array('center_types', $cols, true)) {
            $pdo->exec("ALTER TABLE announcements ADD COLUMN center_types TEXT NULL COMMENT 'JSON list of master types when visibility_scope=type'");
        } else {
            $ctType = $typeByField['center_types'] ?? '';
            if ($ctType !== '' && !str_contains($ctType, 'text') && !str_contains($ctType, 'blob')) {
                $pdo->exec("ALTER TABLE announcements MODIFY COLUMN center_types TEXT NULL COMMENT 'JSON list of master types when visibility_scope=type'");
            }
        }

        // Repair rows corrupted by old ENUM (empty / unknown audience)
        $pdo->exec("
            UPDATE announcements
            SET target_audience = 'All'
            WHERE target_audience IS NULL
               OR TRIM(target_audience) = ''
               OR target_audience NOT IN ('All', 'Admin', 'ATC', 'DLC')
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS announcement_atc_visibility (
                id INT AUTO_INCREMENT PRIMARY KEY,
                announcement_id INT NOT NULL,
                atc_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_ann_atc (announcement_id, atc_id),
                KEY idx_aav_atc (atc_id),
                KEY idx_aav_ann (announcement_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_announcements_visibility_v1');
    } catch (Exception $e) {
        error_log('[AnnAtcVis] ' . $e->getMessage());
        // Allow retry on next request if migration partially failed
        $done = false;
    }
}

/**
 * Normalize visibility scope: all | type | specific
 */
function normalizeAnnouncementVisibilityScope(?string $scope): string {
    $scope = strtolower(trim((string)$scope));
    if ($scope === 'specific' || $scope === 'type') {
        return $scope;
    }
    return 'all';
}

/**
 * Normalize posted/stored center type list to master types only.
 *
 * @param mixed $raw
 * @return list<string>
 */
function normalizeAnnouncementCenterTypes($raw): array {
    $allowed = masterCourseTypes();
    $items = [];
    if (is_string($raw)) {
        $trim = trim($raw);
        if ($trim !== '' && ($trim[0] === '[' || $trim[0] === '{')) {
            $decoded = json_decode($trim, true);
            $items = is_array($decoded) ? $decoded : [];
        } else {
            $items = preg_split('/\s*,\s*/', $trim) ?: [];
        }
    } elseif (is_array($raw)) {
        $items = $raw;
    }
    $out = [];
    foreach ($items as $item) {
        $item = trim((string)$item);
        foreach ($allowed as $opt) {
            if (strcasecmp($item, $opt) === 0) {
                $out[$opt] = $opt;
                break;
            }
        }
    }
    return array_values($out);
}

/**
 * Encode center types for DB storage.
 *
 * @param list<string> $types
 */
function encodeAnnouncementCenterTypes(array $types): string {
    $types = normalizeAnnouncementCenterTypes($types);
    if ($types === []) {
        return '';
    }
    $json = json_encode(array_values($types), JSON_UNESCAPED_UNICODE);
    return is_string($json) ? $json : '';
}

/**
 * Decode center_types column.
 *
 * @return list<string>
 */
function decodeAnnouncementCenterTypes(?string $raw): array {
    return normalizeAnnouncementCenterTypes($raw);
}

/**
 * Whether an ATC center_type matches any selected banner center types.
 *
 * @param list<string> $selectedTypes
 */
function announcementMatchesCenterTypes(array $selectedTypes, ?string $atcCenterType): bool {
    $selectedTypes = normalizeAnnouncementCenterTypes($selectedTypes);
    if ($selectedTypes === []) {
        return false;
    }
    foreach ($selectedTypes as $t) {
        if (courseIsVisibleToCenter($t, $atcCenterType)) {
            return true;
        }
    }
    return false;
}

/**
 * Active dashboard banners — lean columns, capped.
 * $audience = Admin|ATC|DLC
 *  - All → every dashboard
 *  - Admin → Admin only
 *  - ATC → ATC (+ Admin HO overview)
 *  - DLC → DLC (+ Admin HO overview)
 *
 * ATC visibility_scope:
 *  - all = every ATC
 *  - type = ATCs matching center_types
 *  - specific = mapped ATCs only
 */
function getActiveAnnouncements(PDO $pdo, string $audience, int $limit = 8, ?int $atcId = null): array {
    $audience = normalizeAnnouncementAudience($audience);
    if ($audience === 'All') {
        $audience = 'Admin'; // treat unknown/All callers as HO overview
    }
    ensureAnnouncementAtcVisibilitySchema($pdo);
    $limit = max(1, min(20, (int)$limit));

    try {
        if ($audience === 'Admin') {
            // Head office sees every active banner (including Admin-only)
            $sql = "
                SELECT id, title, image_path, orientation, target_audience, visibility_scope, center_types, created_at
                FROM announcements
                WHERE status = 'Active'
                  AND target_audience IN ('All', 'Admin', 'ATC', 'DLC')
                ORDER BY created_at DESC
                LIMIT {$limit}
            ";
            return $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }

        $sql = "
            SELECT id, title, image_path, orientation, target_audience, visibility_scope, center_types, created_at
            FROM announcements
            WHERE status = 'Active' AND target_audience IN ('All', ?)
        ";
        $params = [$audience];

        // Pre-filter specific mappings in SQL; type matching done in PHP
        if ($audience === 'ATC' && $atcId !== null && $atcId > 0) {
            $sql .= "
                AND (
                    COALESCE(visibility_scope, 'all') IN ('all', 'type')
                    OR EXISTS (
                        SELECT 1 FROM announcement_atc_visibility aav
                        WHERE aav.announcement_id = announcements.id AND aav.atc_id = ?
                    )
                )
            ";
            $params[] = (int)$atcId;
        }

        $fetchLimit = ($audience === 'ATC' && $atcId) ? max($limit * 4, 24) : $limit;
        $sql .= " ORDER BY created_at DESC LIMIT {$fetchLimit}";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        if ($audience === 'ATC' && $atcId !== null && $atcId > 0) {
            $centerType = getAtcCenterType($pdo, (int)$atcId);
            $filtered = [];
            foreach ($rows as $row) {
                $scope = normalizeAnnouncementVisibilityScope($row['visibility_scope'] ?? 'all');
                if ($scope === 'type') {
                    $types = decodeAnnouncementCenterTypes($row['center_types'] ?? '');
                    if (!announcementMatchesCenterTypes($types, $centerType)) {
                        continue;
                    }
                }
                $filtered[] = $row;
                if (count($filtered) >= $limit) {
                    break;
                }
            }
            return $filtered;
        }

        return array_slice($rows, 0, $limit);
    } catch (Exception $e) {
        error_log('[getActiveAnnouncements] ' . $e->getMessage());
        return [];
    }
}

/**
 * Save ATC assignment for a banner. Ignored when audience is DLC/Admin-only.
 *
 * @param list<int> $atcIds
 * @param list<string> $centerTypes
 */
function saveAnnouncementAtcVisibility(
    PDO $pdo,
    int $announcementId,
    string $scope,
    array $atcIds,
    string $targetAudience = 'All',
    array $centerTypes = []
): void {
    ensureAnnouncementAtcVisibilitySchema($pdo);
    if ($announcementId <= 0) {
        return;
    }
    $audience = normalizeAnnouncementAudience($targetAudience);
    $scope = normalizeAnnouncementVisibilityScope($scope);
    $centerTypes = normalizeAnnouncementCenterTypes($centerTypes);

    // DLC / Admin-only banners do not use ATC mapping
    if ($audience === 'DLC' || $audience === 'Admin') {
        $scope = 'all';
        $atcIds = [];
        $centerTypes = [];
    }

    if ($scope === 'type') {
        $atcIds = [];
        if ($centerTypes === []) {
            $scope = 'all';
        }
    } elseif ($scope === 'specific') {
        $centerTypes = [];
        if ($atcIds === []) {
            $scope = 'all';
        }
    } else {
        $scope = 'all';
        $atcIds = [];
        $centerTypes = [];
    }

    $pdo->prepare('UPDATE announcements SET visibility_scope = ?, center_types = ? WHERE id = ?')
        ->execute([$scope, encodeAnnouncementCenterTypes($centerTypes), $announcementId]);
    $pdo->prepare('DELETE FROM announcement_atc_visibility WHERE announcement_id = ?')->execute([$announcementId]);

    if ($scope !== 'specific') {
        return;
    }
    $ids = array_values(array_unique(array_filter(array_map('intval', $atcIds), static fn($id) => $id > 0)));
    if ($ids === []) {
        return;
    }
    $ins = $pdo->prepare('INSERT IGNORE INTO announcement_atc_visibility (announcement_id, atc_id) VALUES (?, ?)');
    foreach ($ids as $atcId) {
        $ins->execute([$announcementId, $atcId]);
    }
}

/**
 * @return list<int>
 */
function getAnnouncementAssignedAtcIds(PDO $pdo, int $announcementId): array {
    ensureAnnouncementAtcVisibilitySchema($pdo);
    if ($announcementId <= 0) {
        return [];
    }
    try {
        $st = $pdo->prepare('SELECT atc_id FROM announcement_atc_visibility WHERE announcement_id = ?');
        $st->execute([$announcementId]);
        return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Active banners an ATC may download from Downloads.
 *
 * @return list<array>
 */
function getDownloadableBannersForAtc(PDO $pdo, int $atcId): array {
    if ($atcId <= 0) {
        return [];
    }
    ensureAnnouncementAtcVisibilitySchema($pdo);
    try {
        $stmt = $pdo->prepare("
            SELECT id, title, image_path, orientation, target_audience, visibility_scope, center_types, created_at, status
            FROM announcements
            WHERE status = 'Active'
              AND target_audience IN ('All', 'ATC')
              AND (
                  COALESCE(visibility_scope, 'all') IN ('all', 'type')
                  OR EXISTS (
                      SELECT 1 FROM announcement_atc_visibility aav
                      WHERE aav.announcement_id = announcements.id AND aav.atc_id = ?
                  )
              )
            ORDER BY created_at DESC
        ");
        $stmt->execute([$atcId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $centerType = getAtcCenterType($pdo, $atcId);
        $out = [];
        foreach ($rows as $row) {
            $scope = normalizeAnnouncementVisibilityScope($row['visibility_scope'] ?? 'all');
            if ($scope === 'type') {
                $types = decodeAnnouncementCenterTypes($row['center_types'] ?? '');
                if (!announcementMatchesCenterTypes($types, $centerType)) {
                    continue;
                }
            }
            $out[] = $row;
        }
        return $out;
    } catch (Exception $e) {
        return [];
    }
}

/**
 * One-time helpful indexes for hot filters. Safe to call from dashboards.
 */
function ensurePerformanceIndexes(PDO $pdo): void {
    if (isSchemaFlagSet('schema_perf_indexes_v1')) {
        return;
    }
    $indexes = [
        ['admissions', 'idx_adm_atc_status', 'atc_id, status'],
        ['admissions', 'idx_adm_status', 'status'],
        ['notification_reads', 'idx_nr_user_notif', 'user_id, notification_id'],
        ['notifications', 'idx_notif_target', 'target_type, target_id'],
        ['share_payments', 'idx_sp_atc_status', 'atc_id, status'],
        ['fee_payments', 'idx_fp_adm', 'admission_id'],
        ['announcements', 'idx_ann_status_aud', 'status, target_audience'],
        ['atc_centers', 'idx_atc_dlc', 'dlc_id'],
    ];
    try {
        foreach ($indexes as [$table, $name, $cols]) {
            $exists = $pdo->prepare("
                SELECT 1 FROM information_schema.statistics
                WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?
                LIMIT 1
            ");
            $exists->execute([$table, $name]);
            if ($exists->fetchColumn()) {
                continue;
            }
            try {
                $pdo->exec("CREATE INDEX `{$name}` ON `{$table}` ({$cols})");
            } catch (Exception $e) {
                // ignore duplicate / permission
            }
        }
        markSchemaFlag('schema_perf_indexes_v1');
    } catch (Exception $e) {
        error_log('[PerfIndexes] ' . $e->getMessage());
    }
}

function ensureDuplicateCertTable(PDO $pdo): void {
    if (isSchemaFlagSet('schema_duplicate_cert_v1')) {
        return;
    }
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS `duplicate_cert_requests` (
            `id`           INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            `atc_id`       INT NOT NULL,
            `admission_id` INT NOT NULL,
            `student_name` VARCHAR(200) NOT NULL,
            `roll_no`      VARCHAR(50) DEFAULT NULL,
            `course`       VARCHAR(200) DEFAULT NULL,
            `cert_type`    ENUM('Course Completion Certificate','Exam Certificate') NOT NULL,
            `reason`       ENUM('Name Correction','Misplaced by Student','Damaged') NOT NULL,
            `remarks`      TEXT DEFAULT NULL,
            `status`       ENUM('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
            `admin_note`   TEXT DEFAULT NULL,
            `requested_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `reviewed_at`  DATETIME DEFAULT NULL,
            `reviewed_by`  INT DEFAULT NULL,
            INDEX `idx_atc` (`atc_id`),
            INDEX `idx_admission` (`admission_id`),
            INDEX `idx_status` (`status`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        markSchemaFlag('schema_duplicate_cert_v1');
    } catch (Exception $e) {
        error_log('[DupCertSchema] ' . $e->getMessage());
    }
}

function ensureDispatchTables(PDO $pdo): void {
    if (isSchemaFlagSet('schema_dispatch_tables_v1')) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS material_dispatches (
                id INT AUTO_INCREMENT PRIMARY KEY,
                dispatch_id VARCHAR(50) NOT NULL,
                atc_id INT NOT NULL,
                postal_service VARCHAR(100),
                tracking_id VARCHAR(100),
                dispatch_date DATE,
                notes TEXT,
                status ENUM('Pending','Dispatched','Delivered') DEFAULT 'Dispatched',
                created_by INT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS material_dispatch_students (
                id INT AUTO_INCREMENT PRIMARY KEY,
                dispatch_id INT NOT NULL,
                admission_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS dispatch_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                dispatch_id INT NOT NULL,
                admission_id INT NOT NULL,
                item_type VARCHAR(50) NOT NULL,
                item_detail VARCHAR(100),
                inventory_item_id INT DEFAULT NULL,
                quantity INT DEFAULT 1,
                status ENUM('Dispatched','Pending') DEFAULT 'Pending',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS dispatch_complaints (
                id INT AUTO_INCREMENT PRIMARY KEY,
                dispatch_id INT NOT NULL,
                atc_id INT NOT NULL,
                complaint_type ENUM('Wrong Materials','Damaged','Missing Items','Wrong Quantity','Other') DEFAULT 'Other',
                description TEXT,
                photo VARCHAR(255),
                status ENUM('Pending','Resolved','Rejected') DEFAULT 'Pending',
                admin_response TEXT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                resolved_at TIMESTAMP NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_dispatch_tables_v1');
    } catch (Exception $e) {
        error_log('[DispatchSchema] ' . $e->getMessage());
    }
}

function ensureInventoryTables(PDO $pdo): void {
    // Always ensure category column can hold custom names + categories table
    if (!isSchemaFlagSet('schema_inventory_categories_v1')) {
        try {
            $pdo->query("SELECT 1 FROM inventory_items LIMIT 1");
            try {
                $col = $pdo->query("SHOW COLUMNS FROM inventory_items LIKE 'category'")->fetch(PDO::FETCH_ASSOC);
                if ($col && stripos((string)($col['Type'] ?? ''), 'enum(') === 0) {
                    $pdo->exec("ALTER TABLE inventory_items MODIFY COLUMN category VARCHAR(100) NOT NULL DEFAULT 'Books'");
                }
            } catch (Exception $e) {}
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS inventory_categories (
                        id INT AUTO_INCREMENT PRIMARY KEY,
                        name VARCHAR(100) NOT NULL UNIQUE,
                        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
                ");
            } catch (Exception $e) {}
            // Seed defaults + sync from existing items
            $defaults = ['Books', 'T-Shirts', 'Certificates', 'Stationery', 'Other'];
            $insCat = $pdo->prepare("INSERT IGNORE INTO inventory_categories (name) VALUES (?)");
            foreach ($defaults as $d) { $insCat->execute([$d]); }
            try {
                $existing = $pdo->query("SELECT DISTINCT category FROM inventory_items WHERE category IS NOT NULL AND category <> ''")->fetchAll(PDO::FETCH_COLUMN);
                foreach ($existing as $c) { $insCat->execute([trim($c)]); }
            } catch (Exception $e) {}
            markSchemaFlag('schema_inventory_categories_v1');
        } catch (Exception $e) {
            // inventory_items may not exist yet — created below
        }
    }

    if (isSchemaFlagSet('schema_inventory_tables_v1')) {
        return;
    }
    try {
        $pdo->query("SELECT 1 FROM inventory_items LIMIT 1");
        // Tables exist — still ensure optional columns once
        try { $pdo->exec("ALTER TABLE inventory_transactions ADD COLUMN IF NOT EXISTS rate_per_item DECIMAL(10,2) DEFAULT NULL AFTER quantity"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE inventory_transactions ADD COLUMN IF NOT EXISTS total_amount DECIMAL(12,2) DEFAULT NULL AFTER rate_per_item"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE inventory_transactions ADD COLUMN IF NOT EXISTS purchase_date DATE DEFAULT NULL AFTER supplier"); } catch (Exception $e) {}
        try { $pdo->exec("ALTER TABLE inventory_items ADD COLUMN IF NOT EXISTS cost DECIMAL(10,2) DEFAULT NULL AFTER unit"); } catch (Exception $e) {}
        // Allow custom categories (ENUM → VARCHAR)
        try {
            $col = $pdo->query("SHOW COLUMNS FROM inventory_items LIKE 'category'")->fetch(PDO::FETCH_ASSOC);
            if ($col && stripos((string)($col['Type'] ?? ''), 'enum(') === 0) {
                $pdo->exec("ALTER TABLE inventory_items MODIFY COLUMN category VARCHAR(100) NOT NULL DEFAULT 'Books'");
            }
        } catch (Exception $e) {}
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS inventory_categories (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(100) NOT NULL UNIQUE,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");
        } catch (Exception $e) {}
        markSchemaFlag('schema_inventory_tables_v1');
        return;
    } catch (Exception $e) {
        // create below
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inventory_items (
                id INT AUTO_INCREMENT PRIMARY KEY,
                item_name VARCHAR(150) NOT NULL,
                category VARCHAR(100) NOT NULL DEFAULT 'Books',
                unit VARCHAR(30) DEFAULT 'pcs',
                cost DECIMAL(10,2) DEFAULT NULL,
                current_stock INT DEFAULT 0,
                min_stock_level INT DEFAULT 10,
                description TEXT,
                status ENUM('Active','Inactive') DEFAULT 'Active',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inventory_transactions (
                id INT AUTO_INCREMENT PRIMARY KEY,
                item_id INT NOT NULL,
                type ENUM('Stock In','Stock Out','Adjustment','Dispatch','Return') NOT NULL,
                quantity INT NOT NULL,
                rate_per_item DECIMAL(10,2) DEFAULT NULL,
                total_amount DECIMAL(12,2) DEFAULT NULL,
                running_balance INT DEFAULT 0,
                reference_no VARCHAR(100),
                supplier VARCHAR(200),
                dispatch_id INT DEFAULT NULL,
                atc_id INT DEFAULT NULL,
                notes TEXT,
                created_by INT,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (item_id) REFERENCES inventory_items(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS inventory_categories (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL UNIQUE,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
        markSchemaFlag('schema_inventory_tables_v1');
    } catch (Exception $e) {
        error_log('[InventorySchema] ' . $e->getMessage());
    }
}

/**
 * Ensure course -> material inventory mapping schema exists.
 *
 * When a course is created with "With Material", admins can explicitly select
 * which inventory items (T-Shirts / Books) belong to that course.
 *
 * This lets dispatching match the course configuration instead of using only
 * student attributes (uniform_size / material_language).
 */
function ensureCourseMaterialItemsSchema(PDO $pdo): void {
    if (!isSchemaFlagSet('schema_course_material_items_v1')) {
        try {
            // Ensure FK target exists
            ensureInventoryTables($pdo);

            // Courses table flag: when 1 => use course_material_items mapping.
            // When 0 => legacy behavior (derive items from student attributes).
            try {
                $pdo->exec("ALTER TABLE courses ADD COLUMN with_material_configured TINYINT NOT NULL DEFAULT 0");
            } catch (Exception $e) {}

            $pdo->exec("
                CREATE TABLE IF NOT EXISTS course_material_items (
                    id INT AUTO_INCREMENT PRIMARY KEY,
                    course_id INT NOT NULL,
                    material_variant ENUM('With Material','Without Material') NOT NULL DEFAULT 'With Material',
                    inventory_item_id INT NOT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    UNIQUE KEY uniq_course_variant_item (course_id, material_variant, inventory_item_id),
                    FOREIGN KEY (inventory_item_id) REFERENCES inventory_items(id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
            ");

            markSchemaFlag('schema_course_material_items_v1');
        } catch (Exception $e) {
            error_log('[CourseMaterialSchema] ' . $e->getMessage());
        }
    }
}

/** Display name for the course-kit T-shirt option (all sizes). */
function globalTshirtCourseMarkerName(): string {
    return 'Tshirts';
}

/**
 * System inventory row used on courses to mean "include a T-shirt (size per student)".
 */
function ensureGlobalTshirtCourseMarkerItem(PDO $pdo): int {
    ensureInventoryTables($pdo);
    $name = globalTshirtCourseMarkerName();
    try {
        $stmt = $pdo->prepare("
            SELECT id FROM inventory_items
            WHERE category = 'T-Shirts' AND LOWER(TRIM(item_name)) = LOWER(?)
            LIMIT 1
        ");
        $stmt->execute([$name]);
        $id = (int)$stmt->fetchColumn();
        if ($id > 0) {
            return $id;
        }

        $ins = $pdo->prepare("
            INSERT INTO inventory_items
                (item_name, category, unit, current_stock, min_stock_level, description, status)
            VALUES (?, 'T-Shirts', 'pcs', 0, 0, ?, 'Active')
        ");
        $ins->execute([
            $name,
            'System marker: course kit includes T-shirts; student size is chosen at dispatch.',
        ]);
        return (int)$pdo->lastInsertId();
    } catch (Exception $e) {
        error_log('[GlobalTshirtMarker] ' . $e->getMessage());
        return 0;
    }
}

function isGlobalTshirtCourseMarkerItem(array $item): bool {
    if ((string)($item['category'] ?? '') !== 'T-Shirts') {
        return false;
    }
    return strcasecmp(trim((string)($item['item_name'] ?? '')), globalTshirtCourseMarkerName()) === 0;
}

function isSizeSpecificTshirtInventoryItem(array $item): bool {
    return (string)($item['category'] ?? '') === 'T-Shirts' && !isGlobalTshirtCourseMarkerItem($item);
}

/**
 * Pick the stocked inventory row for a student's T-shirt size.
 */
function resolveStudentTshirtInventoryItem(array $student, array $inventoryItems): ?array {
    $size = trim((string)($student['uniform_size'] ?? ''));
    if ($size === '') {
        return null;
    }

    foreach ($inventoryItems as $inv) {
        if (!isSizeSpecificTshirtInventoryItem($inv)) {
            continue;
        }
        if (stripos((string)($inv['item_name'] ?? ''), $size) !== false) {
            return $inv;
        }
    }

    return null;
}

/**
 * Resolve a mapped course item to the inventory row used for stock/dispatch.
 */
function resolveMappedInventoryItemForStudent(array $mappedItem, array $student, array $allInventoryItems): ?array {
    if (!courseMappedItemAppliesToStudent($mappedItem, $student)) {
        return null;
    }

    if (!isGlobalTshirtCourseMarkerItem($mappedItem)) {
        return $mappedItem;
    }

    $resolved = resolveStudentTshirtInventoryItem($student, $allInventoryItems);
    if ($resolved) {
        return array_merge($mappedItem, [
            'id' => (int)$resolved['id'],
            'item_name' => (string)$resolved['item_name'],
            'current_stock' => (int)($resolved['current_stock'] ?? 0),
        ]);
    }

    return array_merge($mappedItem, [
        'id' => null,
        'current_stock' => 0,
    ]);
}

/**
 * Whether a mapped inventory item belongs on this student's kit.
 */
function courseMappedItemAppliesToStudent(array $item, array $student): bool {
    $cat  = (string)($item['category'] ?? '');
    $name = (string)($item['item_name'] ?? '');

    if ($cat === 'T-Shirts') {
        if (isGlobalTshirtCourseMarkerItem($item)) {
            return trim((string)($student['uniform_size'] ?? '')) !== '';
        }
        $size = trim((string)($student['uniform_size'] ?? ''));
        return $size !== '' && stripos($name, $size) !== false;
    }

    if ($cat === 'Books') {
        $lang = trim((string)($student['material_language'] ?? ''));
        $namedLang = (stripos($name, 'English') !== false || stripos($name, 'Marathi') !== false);
        if ($namedLang) {
            return $lang !== '' && stripos($name, $lang) !== false;
        }
        // Course kit book (e.g. "Level 1 Book A & B") — one per With-Material student.
        return true;
    }

    return true;
}

function dispatchMaterialTypeForCategory(string $category): string {
    if ($category === 'T-Shirts') return 'T-Shirt';
    if ($category === 'Books') return 'Book';
    if ($category === 'Certificates') return 'Certificate';
    return $category !== '' ? $category : 'Other';
}

function dispatchItemDetailForMappedItem(array $item, array $student): string {
    $cat = (string)($item['category'] ?? '');
    if ($cat === 'T-Shirts') {
        $size = trim((string)($student['uniform_size'] ?? ''));
        return $size !== '' ? ('Size ' . $size) : (string)$item['item_name'];
    }
    if ($cat === 'Certificates') {
        return (string)($student['course'] ?? $item['item_name'] ?? 'General');
    }
    return (string)($item['item_name'] ?? '');
}

/**
 * Pending kit lines for With-Material students.
 *
 * @return array{students:list<array>, totals:list<array>}
 */
function collectPendingAtcMaterials(PDO $pdo, int $atcId): array {
    ensureCourseMaterialItemsSchema($pdo);
    ensureInventoryTables($pdo);
    ensureDispatchTables($pdo);

    if (!function_exists('examIntegrationReady')) {
        $examFile = __DIR__ . '/exam_integration.php';
        if (is_file($examFile)) {
            require_once $examFile;
        }
    }

    $atcCode = '';
    try {
        $c = $pdo->prepare('SELECT atc_code FROM atc_centers WHERE id = ? LIMIT 1');
        $c->execute([$atcId]);
        $atcCode = trim((string)($c->fetchColumn() ?: ''));
    } catch (Exception $e) {}

    $examPassMap = atcMainExamPassAdmissionMap($pdo, $atcId, $atcCode);

    $stmt = $pdo->prepare("
        SELECT a.id, a.roll_no, a.registration_id,
               TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
               a.course, a.uniform_size, a.material_language, a.material_type,
               a.admission_date
        FROM admissions a
        WHERE a.atc_id = ? AND a.status = 'Active' AND a.material_type = 'With Material'
        ORDER BY a.first_name ASC
    ");
    $stmt->execute([$atcId]);
    $students = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $invItemsLegacy = [];
    try {
        $invItemsLegacy = $pdo->query("SELECT id, item_name, category, current_stock FROM inventory_items WHERE status='Active'")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {}

    $courseNames = array_values(array_unique(array_filter(array_map(
        fn($x) => trim((string)($x['course'] ?? '')),
        $students
    ))));

    $courseMap = [];
    if (!empty($courseNames)) {
        $ph = implode(',', array_fill(0, count($courseNames), '?'));
        $cStmt = $pdo->prepare("SELECT id, course_name, with_material_configured FROM courses WHERE course_name IN ($ph)");
        $cStmt->execute($courseNames);
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $courseMap[(string)$c['course_name']] = [
                'course_id' => (int)$c['id'],
                'with_material_configured' => (int)($c['with_material_configured'] ?? 0),
            ];
        }
    }

    $configuredCourseIds = [];
    foreach ($courseMap as $row) {
        if (!empty($row['with_material_configured'])) {
            $configuredCourseIds[] = (int)$row['course_id'];
        }
    }
    $configuredCourseIds = array_values(array_unique($configuredCourseIds));

    $mappedInvItemsByCourseId = [];
    if (!empty($configuredCourseIds)) {
        $ph = implode(',', array_fill(0, count($configuredCourseIds), '?'));
        $mStmt = $pdo->prepare("
            SELECT cmi.course_id, ii.id as inventory_item_id, ii.item_name, ii.category, ii.current_stock
            FROM course_material_items cmi
            INNER JOIN inventory_items ii ON ii.id = cmi.inventory_item_id
            WHERE cmi.material_variant = 'With Material'
              AND cmi.course_id IN ($ph)
              AND ii.status = 'Active'
        ");
        $mStmt->execute($configuredCourseIds);
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $cid = (int)$m['course_id'];
            $mappedInvItemsByCourseId[$cid][] = [
                'id' => (int)$m['inventory_item_id'],
                'item_name' => $m['item_name'],
                'category' => $m['category'],
                'current_stock' => $m['current_stock'],
            ];
        }
    }

    $dispatchedMap = [];
    $dispatchedInv = [];
    $admIds = array_column($students, 'id');
    try {
        if (!empty($admIds)) {
            $placeholders = implode(',', array_fill(0, count($admIds), '?'));
            $diStmt = $pdo->prepare("SELECT admission_id, item_type, item_detail, inventory_item_id, status FROM dispatch_items WHERE admission_id IN ($placeholders)");
            $diStmt->execute($admIds);
            foreach ($diStmt->fetchAll(PDO::FETCH_ASSOC) as $di) {
                $key = $di['admission_id'] . '_' . $di['item_type'] . '_' . $di['item_detail'];
                $dispatchedMap[$key] = $di['status'];
                $iid = (int)($di['inventory_item_id'] ?? 0);
                if ($iid > 0 && $di['status'] === 'Dispatched') {
                    $dispatchedInv[(int)$di['admission_id']][$iid] = true;
                }
            }
        }
    } catch (Exception $e) {}

    $legacyDispatched = [];
    try {
        if (!empty($admIds)) {
            $placeholders = implode(',', array_fill(0, count($admIds), '?'));
            $legStmt = $pdo->prepare("SELECT DISTINCT admission_id FROM material_dispatch_students WHERE admission_id IN ($placeholders)");
            $legStmt->execute($admIds);
            $legacyDispatched = array_map('intval', $legStmt->fetchAll(PDO::FETCH_COLUMN));
        }
    } catch (Exception $e) {}

    $isLineDispatched = static function (
        array $s,
        string $type,
        string $detail,
        ?int $invId
    ) use (&$dispatchedMap, &$dispatchedInv, &$legacyDispatched): bool {
        $admId = (int)$s['id'];
        $already = $dispatchedMap[$admId . '_' . $type . '_' . $detail] ?? null;
        if ($already === 'Dispatched') {
            return true;
        }
        if ($invId && !empty($dispatchedInv[$admId][$invId])) {
            return true;
        }
        if ($type === 'Book') {
            $lang = trim((string)($s['material_language'] ?? ''));
            if ($lang !== '' && ($dispatchedMap[$admId . '_Book_' . $lang] ?? null) === 'Dispatched') {
                $itemName = $detail;
                if (stripos($itemName, $lang) !== false) {
                    return true;
                }
            }
        }
        $isLegacy = in_array($admId, $legacyDispatched, true);
        if ($isLegacy && $already === null && !$invId) {
            return true;
        }
        if ($isLegacy && $already === null && $type === 'Certificate') {
            return true;
        }
        return false;
    };

    $lineStatus = static function (?string $alreadyStatus, int $stock): string {
        if ($alreadyStatus === 'Pending') {
            return 'pending_dispatch';
        }
        return $stock > 0 ? 'available' : 'out_of_stock';
    };

    $result = [];
    $totals = []; // invId => row

    foreach ($students as $s) {
        $courseName = (string)($s['course'] ?? '');
        $courseRow  = $courseMap[$courseName] ?? null;
        $isCourseConfigured = !empty($courseRow) && ((int)$courseRow['with_material_configured'] === 1);
        $courseIdForMapping  = !empty($courseRow) ? (int)$courseRow['course_id'] : 0;
        $mappedItems = $isCourseConfigured ? ($mappedInvItemsByCourseId[$courseIdForMapping] ?? []) : [];
        $materials = [];

        if ($isCourseConfigured) {
            foreach ($mappedItems as $inv) {
                $resolvedInv = resolveMappedInventoryItemForStudent($inv, $s, $invItemsLegacy);
                if ($resolvedInv === null) {
                    continue;
                }

                $type = dispatchMaterialTypeForCategory((string)$inv['category']);
                // Certificates are exam-driven — never from kit mapping alone
                if ($type === 'Certificate') {
                    continue;
                }
                $detail = dispatchItemDetailForMappedItem($inv, $s);
                $invId = !empty($resolvedInv['id']) ? (int)$resolvedInv['id'] : null;
                $already = $dispatchedMap[$s['id'] . '_' . $type . '_' . $detail] ?? null;
                if ($isLineDispatched($s, $type, $detail, $invId)) {
                    continue;
                }
                $stock = (int)($resolvedInv['current_stock'] ?? 0);
                $materials[] = [
                    'type' => $type,
                    'detail' => $detail,
                    'inventory_item_id' => $invId,
                    'inventory_item_name' => (string)($resolvedInv['item_name'] ?? $inv['item_name'] ?? ''),
                    'stock' => $stock,
                    'status' => $lineStatus($already, $stock),
                    'pending_dispatch_id' => $already === 'Pending',
                ];
            }
        } else {
            if (!empty($s['uniform_size'])) {
                $size = $s['uniform_size'];
                $tKey = $s['id'] . '_T-Shirt_Size ' . $size;
                $alreadyStatus = $dispatchedMap[$tKey] ?? null;
                if (!$isLineDispatched($s, 'T-Shirt', 'Size ' . $size, null)) {
                    $matchedItem = null;
                    $matchedStock = 0;
                    foreach ($invItemsLegacy as $inv) {
                        if ($inv['category'] === 'T-Shirts' && stripos($inv['item_name'], $size) !== false) {
                            $matchedItem = $inv;
                            $matchedStock = (int)$inv['current_stock'];
                            break;
                        }
                    }
                    $materials[] = [
                        'type' => 'T-Shirt',
                        'detail' => 'Size ' . $size,
                        'inventory_item_id' => $matchedItem ? (int)$matchedItem['id'] : null,
                        'inventory_item_name' => $matchedItem['item_name'] ?? null,
                        'stock' => $matchedStock,
                        'status' => $lineStatus($alreadyStatus, $matchedStock),
                        'pending_dispatch_id' => $alreadyStatus === 'Pending',
                    ];
                }
            }

            if (!empty($s['material_language'])) {
                $lang = $s['material_language'];
                $bKey = $s['id'] . '_Book_' . $lang;
                $alreadyStatus = $dispatchedMap[$bKey] ?? null;
                if (!$isLineDispatched($s, 'Book', $lang, null)) {
                    $matchedItem = null;
                    $matchedStock = 0;
                    foreach ($invItemsLegacy as $inv) {
                        if ($inv['category'] === 'Books' && stripos($inv['item_name'], $lang) !== false) {
                            $matchedItem = $inv;
                            $matchedStock = (int)$inv['current_stock'];
                            break;
                        }
                    }
                    $materials[] = [
                        'type' => 'Book',
                        'detail' => $lang,
                        'inventory_item_id' => $matchedItem ? (int)$matchedItem['id'] : null,
                        'inventory_item_name' => $matchedItem['item_name'] ?? null,
                        'stock' => $matchedStock,
                        'status' => $lineStatus($alreadyStatus, $matchedStock),
                        'pending_dispatch_id' => $alreadyStatus === 'Pending',
                    ];
                }
            }
        }

        if (empty($materials)) {
            continue;
        }

        $result[] = [
            'id' => $s['id'],
            'student_name' => $s['student_name'],
            'roll_no' => $s['roll_no'],
            'registration_id' => $s['registration_id'],
            'course' => $s['course'],
            'admission_date' => $s['admission_date'],
            'materials' => $materials,
        ];

        foreach ($materials as $m) {
            $label = (string)($m['inventory_item_name'] ?: ($m['type'] . ' — ' . $m['detail']));
            $tid = $m['inventory_item_id'] ? ('id:' . $m['inventory_item_id']) : ('name:' . $label);
            if (!isset($totals[$tid])) {
                $totals[$tid] = [
                    'inventory_item_id' => $m['inventory_item_id'],
                    'item_name' => $label,
                    'category' => $m['type'],
                    'qty' => 0,
                    'stock' => (int)$m['stock'],
                ];
            }
            $totals[$tid]['qty']++;
        }
    }

    // ── Exam-pass → pending Course Completion Certificate (physical print/dispatch) ──
    $resultById = [];
    foreach ($result as $idx => $row) {
        $resultById[(int)$row['id']] = $idx;
    }

    $passIds = array_keys($examPassMap);
    $passStudents = [];
    if (!empty($passIds)) {
        try {
            $ph = implode(',', array_fill(0, count($passIds), '?'));
            $ps = $pdo->prepare("
                SELECT a.id, a.roll_no, a.registration_id,
                       TRIM(CONCAT(a.first_name,' ',COALESCE(a.middle_name,''),' ',a.last_name)) AS student_name,
                       a.course, a.admission_date
                FROM admissions a
                WHERE a.atc_id = ? AND a.status = 'Active' AND a.id IN ($ph)
            ");
            $ps->execute(array_merge([$atcId], $passIds));
            $passStudents = $ps->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Exception $e) {
            $passStudents = [];
        }
    }

    // Refresh dispatched map for pass students not already in With Material set
    $extraIds = [];
    foreach ($passStudents as $psRow) {
        if (!isset($dispatchedMap[$psRow['id'] . '_Certificate_' . ($psRow['course'] ?? 'General')])) {
            $extraIds[] = (int)$psRow['id'];
        }
    }
    if (!empty($extraIds)) {
        try {
            $ph = implode(',', array_fill(0, count($extraIds), '?'));
            $diStmt = $pdo->prepare("SELECT admission_id, item_type, item_detail, inventory_item_id, status FROM dispatch_items WHERE admission_id IN ($ph) AND item_type = 'Certificate'");
            $diStmt->execute($extraIds);
            foreach ($diStmt->fetchAll(PDO::FETCH_ASSOC) as $di) {
                $key = $di['admission_id'] . '_' . $di['item_type'] . '_' . $di['item_detail'];
                $dispatchedMap[$key] = $di['status'];
                $iid = (int)($di['inventory_item_id'] ?? 0);
                if ($iid > 0 && $di['status'] === 'Dispatched') {
                    $dispatchedInv[(int)$di['admission_id']][$iid] = true;
                }
            }
        } catch (Exception $e) {}
    }

    $matchedCert = null;
    $matchedCertStock = 0;
    foreach ($invItemsLegacy as $inv) {
        if (($inv['category'] ?? '') === 'Certificates' && stripos((string)$inv['item_name'], 'Course Completion') !== false) {
            $matchedCert = $inv;
            $matchedCertStock = (int)$inv['current_stock'];
            break;
        }
    }

    foreach ($passStudents as $psRow) {
        $detail = (string)($psRow['course'] ?? 'General');
        $sStub = ['id' => (int)$psRow['id']];
        if ($isLineDispatched($sStub, 'Certificate', $detail, $matchedCert ? (int)$matchedCert['id'] : null)) {
            continue;
        }
        $certKey = $psRow['id'] . '_Certificate_' . $detail;
        $certStatus = $dispatchedMap[$certKey] ?? null;
        $certMaterial = [
            'type' => 'Certificate',
            'detail' => $detail,
            'inventory_item_id' => $matchedCert ? (int)$matchedCert['id'] : null,
            'inventory_item_name' => $matchedCert['item_name'] ?? 'Course Completion Certificate',
            'stock' => $matchedCertStock,
            'status' => $lineStatus($certStatus, $matchedCertStock),
            'pending_dispatch_id' => $certStatus === 'Pending',
            'reason' => 'exam_pass',
        ];

        $admId = (int)$psRow['id'];
        if (isset($resultById[$admId])) {
            $idx = $resultById[$admId];
            $result[$idx]['materials'][] = $certMaterial;
        } else {
            $resultById[$admId] = count($result);
            $result[] = [
                'id' => $admId,
                'student_name' => $psRow['student_name'],
                'roll_no' => $psRow['roll_no'],
                'registration_id' => $psRow['registration_id'],
                'course' => $psRow['course'],
                'admission_date' => $psRow['admission_date'],
                'materials' => [$certMaterial],
            ];
        }

        $label = (string)($certMaterial['inventory_item_name'] ?: ('Certificate — ' . $detail));
        $tid = $certMaterial['inventory_item_id'] ? ('id:' . $certMaterial['inventory_item_id']) : ('name:' . $label);
        if (!isset($totals[$tid])) {
            $totals[$tid] = [
                'inventory_item_id' => $certMaterial['inventory_item_id'],
                'item_name' => $label,
                'category' => 'Certificate',
                'qty' => 0,
                'stock' => (int)$certMaterial['stock'],
            ];
        }
        $totals[$tid]['qty']++;
    }

    // Duplicate certificate requests must show as a certificate still to dispatch.
    $dupRows = [];
    try {
        ensureDuplicateCertTable($pdo);
        $dq = $pdo->prepare("
            SELECT dcr.id, dcr.admission_id, dcr.student_name, dcr.roll_no, dcr.course,
                   dcr.cert_type, dcr.reason,
                   a.registration_id, a.admission_date
            FROM duplicate_cert_requests dcr
            LEFT JOIN admissions a ON a.id = dcr.admission_id
            WHERE dcr.atc_id = ? AND dcr.status IN ('Pending', 'Approved')
            ORDER BY dcr.requested_at ASC
        ");
        $dq->execute([$atcId]);
        $dupRows = $dq->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Exception $e) {
        $dupRows = [];
    }

    if (!empty($dupRows)) {
        $dupAdmIds = array_values(array_unique(array_map(static fn($r) => (int)$r['admission_id'], $dupRows)));
        try {
            $ph = implode(',', array_fill(0, count($dupAdmIds), '?'));
            $diStmt = $pdo->prepare("
                SELECT admission_id, item_type, item_detail, status
                FROM dispatch_items
                WHERE admission_id IN ($ph)
                  AND item_type = 'Certificate'
                  AND item_detail LIKE 'Duplicate #%'
            ");
            $diStmt->execute($dupAdmIds);
            foreach ($diStmt->fetchAll(PDO::FETCH_ASSOC) as $di) {
                $dispatchedMap[$di['admission_id'] . '_' . $di['item_type'] . '_' . $di['item_detail']] = $di['status'];
            }
        } catch (Exception $e) {}

        foreach ($dupRows as $dup) {
            $reqId = (int)$dup['id'];
            $detail = 'Duplicate #' . $reqId . ': ' . $dup['cert_type'] . ' — ' . $dup['reason'];
            $admId = (int)$dup['admission_id'];
            $certKey = $admId . '_Certificate_' . $detail;
            if (($dispatchedMap[$certKey] ?? null) === 'Dispatched') {
                continue;
            }

            $matched = null;
            $matchedStock = 0;
            $needle = stripos((string)$dup['cert_type'], 'Exam') !== false ? 'Exam' : 'Course Completion';
            foreach ($invItemsLegacy as $inv) {
                if (($inv['category'] ?? '') === 'Certificates' && stripos((string)$inv['item_name'], $needle) !== false) {
                    $matched = $inv;
                    $matchedStock = (int)$inv['current_stock'];
                    break;
                }
            }
            $useInv = ($matched && $matchedStock > 0) ? $matched : null;
            $already = $dispatchedMap[$certKey] ?? null;
            $shortType = stripos((string)$dup['cert_type'], 'Exam') !== false ? 'Exam certificate' : 'Completion certificate';
            $who = trim((string)$dup['student_name']);
            if (function_exists('mb_strlen') && mb_strlen($who) > 28) {
                $who = mb_substr($who, 0, 26) . '…';
            }
            $display = 'Duplicate certificate · ' . $who;
            $sub = $shortType . ' · ' . $dup['reason'];
            $certMaterial = [
                'type' => 'Certificate',
                'detail' => $detail,
                'display' => $display,
                'sub' => $sub,
                'inventory_item_id' => $useInv ? (int)$useInv['id'] : null,
                'inventory_item_name' => $display,
                'stock' => $useInv ? $matchedStock : 0,
                'status' => $already === 'Pending' ? 'pending_dispatch' : 'available',
                'pending_dispatch_id' => $already === 'Pending',
                'reason' => 'duplicate_request',
                'printable' => true,
                'dup_request_id' => $reqId,
            ];

            if (isset($resultById[$admId])) {
                $result[$resultById[$admId]]['materials'][] = $certMaterial;
            } else {
                $resultById[$admId] = count($result);
                $result[] = [
                    'id' => $admId,
                    'student_name' => $dup['student_name'],
                    'roll_no' => $dup['roll_no'],
                    'registration_id' => $dup['registration_id'] ?? '',
                    'course' => $dup['course'],
                    'admission_date' => $dup['admission_date'] ?? '',
                    'materials' => [$certMaterial],
                ];
            }

            $tid = 'dup:' . $reqId;
            if (!isset($totals[$tid])) {
                $totals[$tid] = [
                    'inventory_item_id' => $certMaterial['inventory_item_id'],
                    'item_name' => $display . ' · ' . $sub,
                    'category' => 'Certificate',
                    'kind' => 'duplicate',
                    'qty' => 0,
                    'stock' => (int)$certMaterial['stock'],
                ];
            }
            $totals[$tid]['qty']++;
        }
    }

    $totalsList = array_values($totals);
    usort($totalsList, fn($a, $b) => strcasecmp($a['item_name'], $b['item_name']));

    return ['students' => $result, 'totals' => $totalsList];
}

/**
 * ATC-wise pending material quantities for the dispatch report.
 *
 * @return list<array{atc_id:int,atc_name:string,student_count:int,item_count:int,items:list<array>}>
 */
function buildAtcMaterialRequirementReport(PDO $pdo, ?int $filterAtcId = null): array {
    $sql = "SELECT id, name FROM atc_centers WHERE status='Active'";
    $params = [];
    if ($filterAtcId) {
        $sql .= " AND id = ?";
        $params[] = $filterAtcId;
    }
    $sql .= " ORDER BY name ASC";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $atcs = $st->fetchAll(PDO::FETCH_ASSOC);

    $report = [];
    foreach ($atcs as $atc) {
        $pack = collectPendingAtcMaterials($pdo, (int)$atc['id']);
        if (empty($pack['totals'])) {
            continue;
        }
        $itemCount = 0;
        foreach ($pack['totals'] as $t) {
            $itemCount += (int)$t['qty'];
        }
        $report[] = [
            'atc_id' => (int)$atc['id'],
            'atc_name' => (string)$atc['name'],
            'student_count' => count($pack['students']),
            'item_count' => $itemCount,
            'items' => $pack['totals'],
        ];
    }
    return $report;
}

