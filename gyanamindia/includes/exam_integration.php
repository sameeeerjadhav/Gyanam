<?php
/**
 * Exam Portal Integration â€” Gyanam India
 *
 * Helper functions for communicating with the Laravel-based Exam Portal API
 * at exam.gyanamindia.com via server-to-server cURL requests.
 *
 * Results endpoints support pagination (?page=&per_page=&q=). Prefer paginated
 * fetches for large centres. See gyanamexam/docs/PRODUCTION_CAPACITY.md before
 * scheduling ~1000 concurrent examinees.
 */

/**
 * Generic authenticated request to the Exam Portal API.
 *
 * @param  string $method   HTTP method (GET, POST, PUT, DELETE)
 * @param  string $endpoint API endpoint (e.g. '/students')
 * @param  array  $data     Request body (for POST/PUT) or query params (for GET)
 * @return array  ['success' => bool, 'data' => mixed, 'error' => string|null, 'http_code' => int]
 */
/**
 * Shared file cache for GET Exam API responses.
 * One copy serves every login, and it does not sit inside the PHP session.
 */
function examApi_cacheDir(): string
{
    $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gyanam_exam_api';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

function examApi_cachePath(string $key): string
{
    return examApi_cacheDir() . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
}

function examApi_cacheGet(string $key, int $ttlSeconds = 90): ?array
{
    $path = examApi_cachePath($key);
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    $bucket = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($bucket) || ($bucket['key'] ?? '') !== $key || !is_array($bucket['data'] ?? null)) {
        return null;
    }
    if ((time() - (int)($bucket['at'] ?? 0)) > $ttlSeconds) {
        return null;
    }
    return $bucket['data'];
}

function examApi_cacheSet(string $key, array $payload): void
{
    $dir = examApi_cacheDir();
    $path = examApi_cachePath($key);
    $json = json_encode(['at' => time(), 'key' => $key, 'data' => $payload]);
    if ($json === false) {
        return;
    }
    @file_put_contents($path, $json, LOCK_EX);
    $files = glob($dir . DIRECTORY_SEPARATOR . '*.json') ?: [];
    if (count($files) <= 40) {
        return;
    }
    usort($files, static function ($a, $b) {
        return filemtime($a) <=> filemtime($b);
    });
    foreach (array_slice($files, 0, count($files) - 40) as $old) {
        @unlink($old);
    }
}

function examApi_cacheForget(string $prefix = ''): void
{
    foreach (glob(examApi_cacheDir() . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
        $raw = @file_get_contents($file);
        $bucket = is_string($raw) ? json_decode($raw, true) : null;
        $key = is_array($bucket) ? (string)($bucket['key'] ?? '') : '';
        if ($prefix === '' || ($key !== '' && str_starts_with($key, $prefix))) {
            @unlink($file);
        }
    }
}

/** Drop the session lock around a slow exam API call so other tabs can load. */
function examApi_withoutSessionLock(callable $run)
{
    $restore = session_status() === PHP_SESSION_ACTIVE;
    if ($restore) {
        session_write_close();
    }
    try {
        return $run();
    } finally {
        if ($restore && session_status() !== PHP_SESSION_ACTIVE) {
            @session_start();
        }
    }
}

function examApi_request(string $method, string $endpoint, array $data = [], bool $useCache = true, int $timeout = 8): array
{
    $method = strtoupper($method);
    $cacheKey = null;
    $timeout = max(3, $timeout);

    if ($method === 'GET' && $useCache) {
        $cacheKey = $method . ':' . $endpoint . ':' . md5(json_encode($data));
        $cached = examApi_cacheGet($cacheKey, 90);
        if ($cached !== null) {
            return $cached;
        }
    }

    $url = EXAM_API_URL . $endpoint;

    // For GET requests, append data as query params
    if ($method === 'GET' && !empty($data)) {
        $url .= '?' . http_build_query($data);
    }

    $ch = curl_init();
    $curlOpts = [
        CURLOPT_URL            => $url,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_CONNECTTIMEOUT => min(5, $timeout),
        CURLOPT_HTTPHEADER     => [
            'Content-Type: application/json',
            'Accept: application/json',
            'Authorization: Bearer ' . EXAM_API_TOKEN,
        ],
        CURLOPT_SSL_VERIFYPEER => true,
    ];

    if ($method === 'POST') {
        $curlOpts[CURLOPT_POST] = true;
        $curlOpts[CURLOPT_POSTFIELDS] = json_encode($data);
    } elseif ($method === 'PUT') {
        $curlOpts[CURLOPT_CUSTOMREQUEST] = 'PUT';
        $curlOpts[CURLOPT_POSTFIELDS] = json_encode($data);
    } elseif ($method === 'DELETE') {
        $curlOpts[CURLOPT_CUSTOMREQUEST] = 'DELETE';
    }

    $response = examApi_withoutSessionLock(static function () use ($ch, $curlOpts) {
        curl_setopt_array($ch, $curlOpts);
        $body = curl_exec($ch);
        $meta = [
            'body' => $body,
            'http' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE),
            'err'  => curl_error($ch),
        ];
        curl_close($ch);
        return $meta;
    });
    $httpCode = (int) ($response['http'] ?? 0);
    $curlErr  = (string) ($response['err'] ?? '');
    $response = $response['body'] ?? false;

    if ($curlErr) {
        error_log("[ExamAPI] cURL error on {$method} {$endpoint}: {$curlErr}");
        return ['success' => false, 'data' => null, 'error' => 'Connection failed: ' . $curlErr, 'http_code' => 0];
    }

    $decoded = json_decode(is_string($response) ? $response : '', true);

    if ($httpCode >= 200 && $httpCode < 300) {
        $ok = ['success' => true, 'data' => $decoded, 'error' => null, 'http_code' => $httpCode];
        if ($cacheKey !== null) {
            examApi_cacheSet($cacheKey, $ok);
        }
        // Mutating calls invalidate related GET caches
        if (in_array($method, ['POST', 'PUT', 'DELETE'], true)) {
            examApi_cacheForget('GET:');
            examApi_cacheForget('complete:');
        }
        return $ok;
    }

    $errMsg = $decoded['message'] ?? $decoded['error'] ?? "HTTP {$httpCode}";
    error_log("[ExamAPI] Error on {$method} {$endpoint}: {$errMsg} (HTTP {$httpCode})");
    return ['success' => false, 'data' => $decoded, 'error' => $errMsg, 'http_code' => $httpCode];
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// STUDENT SYNC
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Build absolute public URL for an admission photo path (uploads/â€¦).
 */
function examPortalAbsolutePhotoUrl(?string $relativePhoto): ?string
{
    $rel = trim((string) $relativePhoto);
    if ($rel === '') {
        return null;
    }
    if (preg_match('#^https?://#i', $rel)) {
        return $rel;
    }
    if (!function_exists('certificatePublicBaseUrl')) {
        return null;
    }
    return rtrim(certificatePublicBaseUrl(), '/') . '/' . ltrim(str_replace('\\', '/', $rel), '/');
}

/**
 * Register (or update) a student in the Exam Portal.
 *
 * @param  string      $registrationId  The globally unique GIES ID (e.g. "GIES15")
 * @param  string      $fullName        Student full name
 * @param  string      $atcCode         ATC centre code (e.g. "ATC1") â†’ maps to centre_name
 * @param  string      $examSlot        SLOT1 | SLOT2 | SLOT3
 * @param  string      $timeWindow      MORNING | AFTERNOON | EVENING
 * @param  string|null $photoUrl       Absolute photo URL (optional)
 * @param  string|null $course         Course name (optional)
 * @return array  API result
 */
function syncStudentToExamPortal(
    string $registrationId,
    string $fullName,
    string $atcCode,
    string $examSlot = 'SLOT1',
    string $timeWindow = 'MORNING',
    ?string $photoUrl = null,
    ?string $course = null
): array {
    $payload = [
        'identifier'  => $registrationId,
        'name'        => $fullName,
        'centre_name' => $atcCode,
        'exam_slot'   => $examSlot,
        'time_window' => $timeWindow,
    ];
    if ($photoUrl) {
        $payload['photo_url'] = $photoUrl;
    }
    if ($course) {
        $payload['course'] = $course;
    }
    return examApi_request('POST', '/students', $payload);
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// RESULTS
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Fetch exam results for a specific student from the Exam Portal.
 *
 * @param  string $registrationId  The GIES identifier
 * @return array  API result â€” ['success' => bool, 'data' => [...submissions...]]
 */
function fetchStudentExamResults(string $registrationId): array
{
    return examApi_request('GET', '/results', [
        'student_identifier' => $registrationId,
    ]);
}

/**
 * Fetch ALL exam results from the Exam Portal (admin sees all, ATC sees own centre).
 * The Exam Portal scopes results automatically based on the authenticated user's centre_id.
 *
 * @return array  API result â€” ['success' => bool, 'data' => ['submissions' => [...], 'stats' => [...]]]
 */
function fetchAllExamResults(int $page = 1, int $perPage = 100): array
{
    return examApi_request('GET', '/results', [
        'page'     => max(1, $page),
        'per_page' => max(1, min(200, $perPage)),
    ]);
}

/**
 * Whether Exam Portal API is configured for server-to-server calls.
 */
function examIntegrationReady(): bool
{
    return defined('EXAM_API_TOKEN')
        && EXAM_API_TOKEN !== 'PASTE_YOUR_TOKEN_HERE'
        && defined('EXAM_API_URL')
        && EXAM_API_URL !== '';
}

/** Demo/practice exams must not count toward official certificates. */
function examSubmissionIsDemo(array $sub): bool
{
    $examTitle = strtolower((string)($sub['exam_title'] ?? ($sub['exam']['title'] ?? '')));
    return str_contains($examTitle, 'demo');
}

/**
 * Normalize a passing, non-demo submission for certificate use.
 *
 * @return array{identifier:string,score:int,exam_date:string,exam_title:string,submitted_at:?string,correct_answers:int,total_questions:int,exam_40:int}|null
 */
function examSubmissionPassRecord(array $sub): ?array
{
    if (examSubmissionIsDemo($sub)) {
        return null;
    }
    if (strtolower((string)($sub['result'] ?? '')) !== 'pass') {
        return null;
    }
    $id = trim((string)($sub['student']['identifier'] ?? ''));
    if ($id === '') {
        return null;
    }
    $score = (int)($sub['score'] ?? 0);
    $correct = (int)($sub['correct_answers'] ?? $sub['correct'] ?? 0);
    $total = (int)($sub['total_questions'] ?? $sub['total'] ?? 0);
    if ($total <= 0 && isset($sub['exam']['total_questions'])) {
        $total = (int)$sub['exam']['total_questions'];
    }
    // If API omitted correct/total but score is a %, approximate out of 40 from percentage
    if ($total <= 0 && $score >= 0) {
        $correct = $score;
        $total = 100;
    }
    if (function_exists('scaleExamMarksTo40')) {
        $exam40 = scaleExamMarksTo40($correct, $total);
    } else {
        $exam40 = ($total === 40)
            ? max(0, min(40, $correct))
            : ($total > 0 ? max(0, min(40, (int)round(($correct / $total) * 40))) : 0);
    }
    return [
        'identifier'       => $id,
        'score'            => $score,
        'exam_date'        => date('Y-m-d', strtotime((string)($sub['submitted_at'] ?? 'now'))),
        'exam_title'       => (string)($sub['exam_title'] ?? ($sub['exam']['title'] ?? '')),
        'submitted_at'     => $sub['submitted_at'] ?? null,
        'correct_answers'  => $correct,
        'total_questions'  => $total,
        'exam_40'          => $exam40,
    ];
}

/**
 * Fetch all exam results across paginated API pages (for certificates / dashboards).
 *
 * @return array Same shape as examApi_request â€” data.submissions holds every page merged.
 */
function fetchAllExamResultsComplete(int $perPage = 100): array
{
    if (!examIntegrationReady()) {
        return ['success' => false, 'data' => null, 'error' => 'Exam portal not configured', 'http_code' => 0];
    }

    $completeKey = 'complete:' . $perPage;
    $cachedComplete = examApi_cacheGet($completeKey, 180);
    if ($cachedComplete !== null) {
        return $cachedComplete;
    }

    $allSubs = [];
    $stats   = [];
    $page    = 1;
    $lastPage = 1;

    do {
        $res = fetchAllExamResults($page, $perPage);
        if (!$res['success']) {
            if ($page === 1) {
                return $res;
            }
            break;
        }
        $data = $res['data'] ?? [];
        $batch = $data['submissions'] ?? [];
        if (is_array($batch)) {
            $allSubs = array_merge($allSubs, $batch);
        }
        if (!empty($data['stats']) && is_array($data['stats'])) {
            $stats = $data['stats'];
        }
        $lastPage = max(1, (int)($data['pagination']['last_page'] ?? 1));
        $page++;
    } while ($page <= $lastPage && $page <= 100);

    $complete = [
        'success'   => true,
        'data'      => [
            'submissions' => $allSubs,
            'stats'       => $stats,
            'pagination'  => [
                'page'      => 1,
                'per_page'  => count($allSubs),
                'total'     => count($allSubs),
                'last_page' => 1,
            ],
        ],
        'error'     => null,
        'http_code' => 200,
    ];
    examApi_cacheSet($completeKey, $complete);
    return $complete;
}

/**
 * Exam submissions for one ATC centre only (cached separately so list pages
 * do not re-scan the full portal dump on every request).
 *
 * @return list<array<string,mixed>>
 */
function fetchExamSubmissionsForCentre(string $atcCode, string $atcName = '', int $ttlSeconds = 300): array
{
    $atcCode = trim($atcCode);
    $atcName = trim($atcName);
    if ($atcCode === '' && $atcName === '') {
        return [];
    }
    if (!examIntegrationReady()) {
        return [];
    }

    $cacheKey = 'centre_subs:v1:' . strtoupper($atcCode) . '|' . strtoupper($atcName);
    $cached = examApi_cacheGet($cacheKey, $ttlSeconds);
    if (is_array($cached) && array_key_exists('submissions', $cached) && is_array($cached['submissions'])) {
        return $cached['submissions'];
    }

    $res = fetchAllExamResultsComplete();
    $all = (!empty($res['success']) && !empty($res['data']['submissions']) && is_array($res['data']['submissions']))
        ? $res['data']['submissions']
        : [];

    $filtered = [];
    foreach ($all as $sub) {
        if (!is_array($sub)) {
            continue;
        }
        $centre = trim((string)($sub['centre_name'] ?? ''));
        if ($centre === '') {
            continue;
        }
        if ($atcCode !== '' && strcasecmp($centre, $atcCode) === 0) {
            $filtered[] = $sub;
            continue;
        }
        if ($atcName !== '' && strcasecmp($centre, $atcName) === 0) {
            $filtered[] = $sub;
        }
    }

    examApi_cacheSet($cacheKey, ['submissions' => $filtered]);
    return $filtered;
}

/**
 * Pass index for one ATC centre (wrapper around fetchExamSubmissionsForCentre).
 *
 * @return array<string, array{identifier:string,score:int,exam_date:string,exam_title:string,submitted_at:?string}>
 */
function buildExamPassIndexForCentre(string $atcCode, string $atcName = ''): array
{
    if (!function_exists('buildExamPassIndex')) {
        return [];
    }
    return buildExamPassIndex(fetchExamSubmissionsForCentre($atcCode, $atcName));
}

/**
 * Index best passing main-exam result per student identifier.
 *
 * @return array<string, array{identifier:string,score:int,exam_date:string,exam_title:string,submitted_at:?string}>
 */
function buildExamPassIndex(array $submissions): array
{
    $index = [];
    foreach ($submissions as $sub) {
        if (!is_array($sub)) {
            continue;
        }
        $rec = examSubmissionPassRecord($sub);
        if (!$rec) {
            continue;
        }
        $id = $rec['identifier'];
        if (!isset($index[$id]) || $rec['score'] > $index[$id]['score']) {
            $index[$id] = $rec;
        }
    }
    return $index;
}

/**
 * Authoritative pass record for one student from the Exam Portal (non-demo, passed).
 */
function fetchStudentPassingExamResult(string $registrationId): ?array
{
    if (!examIntegrationReady()) {
        return null;
    }
    $registrationId = trim($registrationId);
    if ($registrationId === '') {
        return null;
    }

    $res = fetchStudentExamResults($registrationId);
    if (!$res['success']) {
        return null;
    }

    $subs = $res['data']['submissions'] ?? [];
    if (!is_array($subs)) {
        return null;
    }

    $best = null;
    foreach ($subs as $sub) {
        if (!is_array($sub)) {
            continue;
        }
        $rec = examSubmissionPassRecord($sub);
        if (!$rec) {
            continue;
        }
        if ($best === null || $rec['score'] > $best['score']) {
            $best = $rec;
        }
    }
    return $best;
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// EXAM ASSIGNMENTS
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Fetch all active exams available from the Exam Portal.
 *
 * @return array API result â€” list of exam configs
 */
function fetchAvailableExams(): array
{
    return examApi_request('GET', '/assignments/exams');
}

/**
 * Fetch all students synced in the Exam Portal along with their assignments.
 *
 * @return array API result â€” list of students with assignments
 */
function fetchExamStudents(bool $fresh = false): array
{
    return examApi_request('GET', '/assignments/students', [], !$fresh, $fresh ? 15 : 8);
}

/**
 * Assign an exam to a student in the Exam Portal.
 *
 * @param  int $examPortalStudentId  The student's internal ID in the Exam Portal
 * @param  int $examId              The exam config ID
 * @param  int $maxAttempts          Number of allowed attempts
 * @return array API result
 */
function assignExamToStudent(int $examPortalStudentId, int $examId, int $maxAttempts = 1): array
{
    return examApi_request('POST', '/assignments/assign', [
        'student_id'   => $examPortalStudentId,
        'exam_id'      => $examId,
        'max_attempts' => $maxAttempts,
    ]);
}

/**
 * Update allowed attempt limit for an already-assigned exam on the Exam Portal.
 */
function updateExamAttemptsOnPortal(int $examPortalStudentId, int $examId, int $maxAttempts): array
{
    return examApi_request('PUT', "/assignments/{$examPortalStudentId}/exams/{$examId}/attempts", [
        'max_attempts' => max(1, min(10, $maxAttempts)),
    ], false, 15);
}

/**
 * Remove an exam assignment from a student.
 *
 * @param  int $examPortalStudentId  The student's internal ID in the Exam Portal
 * @param  int $examId              The exam config ID
 * @return array API result
 */
function unassignExamFromStudent(int $examPortalStudentId, int $examId): array
{
    return examApi_request('DELETE', "/assignments/{$examPortalStudentId}/exams/{$examId}");
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// PORTAL USER SYNC (ATC / DLC login accounts)
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Create or update an ATC/DLC user account in the Exam Portal.
 * Called whenever a user is added, edited, or has their password reset
 * in the Gyanam India admin panel.
 *
 * @param  string      $username   Portal username (must match main portal)
 * @param  string      $name       Full display name
 * @param  string|null $email      Email address (optional)
 * @param  string|null $password   Plain-text password (only passed when set/reset)
 * @param  string      $role       Main portal role: 'ATC CENTER' | 'DLC Office' | 'Admin'
 * @param  string|null $centreId   ATC code e.g. 'ATC1', or 'DLC{id}' for DLC users
 * @return array  API result
 */
function syncPortalUserToExam(
    string  $username,
    string  $name,
    ?string $email,
    ?string $password,
    string  $role,
    ?string $centreId = null
): array {
    // Map main portal roles â†’ exam portal roles
    $examRole = match ($role) {
        'ATC CENTER' => 'atc',
        'DLC Office' => 'dlc',
        'Admin'      => 'admin',
        default      => 'atc',
    };

    $payload = [
        'username'  => $username,
        'name'      => $name,
        'email'     => $email,
        'role'      => $examRole,
        'centre_id' => $centreId,
    ];

    // Only include password if one was actually provided (avoid overwriting with null)
    if (!empty($password)) {
        $payload['password'] = $password;
    }

    return examApi_request('POST', '/portal-users', $payload);
}

/**
 * Remove an ATC/DLC user account from the Exam Portal when deleted from main portal.
 *
 * @param  string $username  The username to delete
 * @return array  API result
 */
function deletePortalUserFromExam(string $username): array
{
    return examApi_request('DELETE', '/portal-users/' . urlencode($username));
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// COURSE SYNC
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Push courses from the main portal to the Exam Portal.
 * Includes Active and Inactive so exam QBs can target every course name.
 *
 * @param  PDO $pdo  Database connection to the main portal
 * @return array  API result
 */
function syncCoursesToExamPortal(PDO $pdo): array
{
    // Exam portal QB/exams use Active IT + Typing courses
    try {
        $stmt = $pdo->query("
            SELECT id, course_name, course_type, duration, status
            FROM courses
            WHERE status = 'Active'
              AND UPPER(TRIM(COALESCE(course_type, ''))) IN ('IT', 'TYPING')
            ORDER BY course_type ASC, course_name ASC
        ");
    } catch (Throwable $e) {
        // Older DBs may lack status / course_type
        try {
            $stmt = $pdo->query("
                SELECT id, course_name, course_type, duration, 'Active' AS status
                FROM courses
                WHERE UPPER(TRIM(COALESCE(course_type, ''))) IN ('IT', 'TYPING')
                ORDER BY course_type ASC, course_name ASC
            ");
        } catch (Throwable $e2) {
            $stmt = $pdo->query("SELECT id, course_name, course_type, duration FROM courses ORDER BY course_name ASC");
        }
    }
    $courses = $stmt->fetchAll(PDO::FETCH_ASSOC);

    // Normalize + keep only IT / Typing Active (in case of fallback query)
    $normalized = [];
    foreach ($courses as $c) {
        $status = trim((string)($c['status'] ?? 'Active'));
        if ($status === '') {
            $status = 'Active';
        }
        $type = strtoupper(trim((string)($c['course_type'] ?? '')));
        if (!in_array($type, ['IT', 'TYPING'], true)) {
            continue;
        }
        if (strcasecmp($status, 'Active') !== 0) {
            continue;
        }
        $name = trim((string)($c['course_name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $normalized[] = [
            'id'          => $c['id'] ?? null,
            'course_name' => $name,
            'course_type' => $c['course_type'] ?? $type,
            'duration'    => $c['duration'] ?? null,
            'status'      => 'Active',
        ];
    }
    $courses = $normalized;

    $sourceCount = count($courses);
    if ($sourceCount === 0) {
        return [
            'success'   => false,
            'data'      => ['source_count' => 0, 'count' => 0],
            'error'     => 'No Active IT/Typing courses found in the main portal database to sync.',
            'http_code' => 0,
        ];
    }

    // Longer timeout: course payloads can be large; skip GET response cache
    $result = examApi_request('POST', '/portal-courses', [
        'courses' => $courses,
    ], false, 45);

    if (empty($result['success'])) {
        $err = $result['error'] ?? 'Sync failed';
        $result['error'] = $err . " (tried to push {$sourceCount} Active IT/Typing course(s) from main portal DB)";
        $result['data'] = array_merge(is_array($result['data'] ?? null) ? $result['data'] : [], [
            'source_count' => $sourceCount,
        ]);
        return $result;
    }

    // Confirm the exam API actually stored the full list (catches silent write failures)
    $verify = examApi_request('GET', '/portal-courses?fresh=1', [], false, 20);
    $verifiedCount = null;
    if (!empty($verify['success']) && is_array($verify['data']['courses'] ?? null)) {
        $verifiedCount = count($verify['data']['courses']);
    }

    $data = is_array($result['data'] ?? null) ? $result['data'] : [];
    $data['source_count'] = $sourceCount;
    $data['count'] = $sourceCount;
    $data['verified_count'] = $verifiedCount;
    $data['message'] = "{$sourceCount} Active IT/Typing course(s) pushed to Exam Portal.";

    if ($verifiedCount === null) {
        $result['success'] = false;
        $result['error'] = "Pushed {$sourceCount} Active IT/Typing course(s), but could not verify exam portal storage. Check EXAM_API_URL / token.";
        $result['data'] = $data;
        return $result;
    }

    if ($verifiedCount < $sourceCount) {
        $result['success'] = false;
        $result['error'] = "Pushed {$sourceCount} Active IT/Typing course(s), but exam portal still has only {$verifiedCount}. "
            . 'Check write permissions on gyanam-backend/storage/app (portal_courses.json).';
        $result['data'] = $data;
        return $result;
    }

    $data['message'] = "{$verifiedCount} Active IT/Typing course(s) synced and verified on Exam Portal.";
    $result['data'] = $data;
    return $result;
}

/**
 * Fetch the list of courses synced in the Exam Portal.
 *
 * @return array  API result â€” ['success' => bool, 'data' => ['courses' => [...]]]
 */
function fetchPortalCourses(): array
{
    return examApi_request('GET', '/portal-courses');
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// ATC CENTRE METADATA SYNC
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Push all active ATC centre metadata (code, name, center_type, district, state)
 * to the Exam Portal so QB assignment can filter by centre type.
 * Called automatically on ATC center create / update / delete.
 *
 * @param  PDO $pdo  Database connection to the main portal
 * @return array  API result
 */
function syncATCCentresToExamPortal(PDO $pdo): array
{
    $stmt = $pdo->query("
        SELECT id, atc_code AS code, name, center_type AS centre_type, district, state
        FROM atc_centers
        WHERE status = 'Active' AND atc_code IS NOT NULL AND atc_code != ''
        ORDER BY name
    ");
    $centres = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $atcId = (int)($row['id'] ?? 0);
        unset($row['id']);
        $row['active_courses'] = getAtcActiveCourseNames($pdo, $atcId, false);
        $centres[] = $row;
    }

    return examApi_request('POST', '/portal-atc-centres', [
        'centres' => $centres,
    ]);
}

/**
 * Push ATC active courses to the exam portal at most once every few minutes.
 */
function syncATCCentresToExamPortalIfDue(PDO $pdo, int $minSeconds = 120): void
{
    if (!examIntegrationReady()) {
        return;
    }
    $last = (int)($_SESSION['exam_atc_course_sync_at'] ?? 0);
    if ($last > 0 && (time() - $last) < $minSeconds) {
        return;
    }
    $_SESSION['exam_atc_course_sync_at'] = time();
    try {
        syncATCCentresToExamPortal($pdo);
    } catch (Throwable $e) {
        error_log('[exam] ATC course sync: ' . $e->getMessage());
    }
}

// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
// QUESTION BANKS (ATC PDF downloads)
// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€

/**
 * Resolve ATC code for the logged-in ATC session.
 */
function examPortalAtcCodeFromSession(?PDO $pdo = null): string
{
    $code = trim((string)($_SESSION['atc_code'] ?? ''));
    if ($code !== '') {
        return $code;
    }
    $atcId = (int)($_SESSION['atc_id'] ?? 0);
    if ($atcId <= 0) {
        return '';
    }
    try {
        $db = $pdo ?? (function_exists('getDBConnection') ? getDBConnection() : null);
        if (!$db) {
            return '';
        }
        $st = $db->prepare('SELECT atc_code FROM atc_centers WHERE id = ? LIMIT 1');
        $st->execute([$atcId]);
        $code = trim((string)($st->fetchColumn() ?: ''));
        if ($code !== '') {
            $_SESSION['atc_code'] = $code;
        }
        return $code;
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * Course names this ATC has activated (fee set with matching HO share), for QB downloads etc.
 *
 * @return list<string>
 */
function getAtcActiveCourseNames(PDO $pdo, int $atcId, bool $requireHoShare = true): array
{
    if ($atcId <= 0) {
        return [];
    }
    try {
        ensureDualMaterialCourseSchema($pdo);
    } catch (Throwable $e) {
    }
    try {
        $st = $pdo->prepare("
            SELECT c.course_name,
                   c.material_type,
                   c.ho_share, c.ho_share_with_material, c.ho_share_without_material,
                   acf.final_fee AS my_fee,
                   acf.fee_with_material, acf.fee_without_material
            FROM atc_course_fees acf
            INNER JOIN courses c ON c.id = acf.course_id AND c.status = 'Active'
            WHERE acf.atc_id = ?
        ");
        $st->execute([$atcId]);
        $names = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $c) {
            $feeWith = (float)($c['fee_with_material'] ?? 0);
            $feeWithout = (float)($c['fee_without_material'] ?? 0);
            $legacyFee = (float)($c['my_fee'] ?? 0);
            $hoWith = (float)($c['ho_share_with_material'] ?? 0);
            $hoWithout = (float)($c['ho_share_without_material'] ?? 0);
            $legacyHo = (float)($c['ho_share'] ?? 0);
            if ($feeWith <= 0 && $feeWithout <= 0 && $legacyFee > 0) {
                if (($c['material_type'] ?? '') === 'With Material') {
                    $feeWith = $legacyFee;
                } else {
                    $feeWithout = $legacyFee;
                }
            }
            if ($hoWith <= 0 && $hoWithout <= 0 && $legacyHo > 0) {
                if (($c['material_type'] ?? '') === 'With Material') {
                    $hoWith = $legacyHo;
                } else {
                    $hoWithout = $legacyHo;
                }
            }
            $feeActive = ($feeWith > 0) || ($feeWithout > 0) || ($legacyFee > 0);
            $shareActive = ($feeWith > 0 && $hoWith > 0) || ($feeWithout > 0 && $hoWithout > 0);
            $active = $requireHoShare ? $shareActive : $feeActive;
            if (!$active) {
                continue;
            }
            $name = trim((string)($c['course_name'] ?? ''));
            if ($name !== '') {
                $names[$name] = $name;
            }
        }
        return array_values($names);
    } catch (Exception $e) {
        return [];
    }
}

/**
 * Keep only question banks whose subject matches an ATC-active course name.
 *
 * @param list<array> $banks
 * @param list<string> $activeCourseNames
 * @return list<array>
 */
function filterQuestionBanksByAtcActiveCourses(array $banks, array $activeCourseNames): array
{
    $norm = static function (?string $v): string {
        $v = html_entity_decode(trim((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($v === '') {
            return '';
        }
        $v = str_replace(["\xE2\x80\x93", "\xE2\x80\x94", "\xC2\xA0", "\r", "\n", "\t"], ['-', '-', ' ', ' ', ' ', ' '], $v);
        $v = preg_replace('/\s+/u', ' ', $v) ?? $v;
        return function_exists('mb_strtolower') ? mb_strtolower(trim($v), 'UTF-8') : strtolower(trim($v));
    };
    $compact = static function (string $n): string {
        return preg_replace('/[\s\-]+/u', '', $n) ?? $n;
    };
    $allowed = [];
    $allowedCompact = [];
    foreach ($activeCourseNames as $name) {
        $key = $norm($name);
        if ($key !== '') {
            $allowed[$key] = true;
            $ck = $compact($key);
            if ($ck !== '') {
                $allowedCompact[$ck] = true;
            }
        }
    }
    if ($allowed === []) {
        return [];
    }
    $out = [];
    foreach ($banks as $b) {
        if (!is_array($b)) {
            continue;
        }
        $subj = $norm($b['subject'] ?? '');
        if ($subj === '') {
            continue;
        }
        $subjCompact = $compact($subj);
        if (isset($allowed[$subj]) || ($subjCompact !== '' && isset($allowedCompact[$subjCompact]))) {
            $out[] = $b;
        }
    }
    return $out;
}

/**
 * List question banks assigned to an ATC centre code.
 *
 * @return array{success:bool,banks:list<array>,error:?string}
 */
function fetchAssignedQuestionBanks(string $atcCode): array
{
    $atcCode = trim($atcCode);
    if ($atcCode === '') {
        return ['success' => false, 'banks' => [], 'error' => 'ATC code missing'];
    }
    if (!examIntegrationReady()) {
        return ['success' => false, 'banks' => [], 'error' => 'Exam portal API is not configured'];
    }

    $res = examApi_request('GET', '/question-banks/for-centre', [
        'centre_id' => $atcCode,
    ], true, 15);

    if (!$res['success']) {
        return [
            'success' => false,
            'banks'   => [],
            'error'   => $res['error'] ?? 'Failed to load question banks',
        ];
    }

    $banks = $res['data']['banks'] ?? [];
    if (!is_array($banks)) {
        $banks = [];
    }

    return ['success' => true, 'banks' => $banks, 'error' => null];
}

/**
 * Fetch full question bank export for PDF generation.
 *
 * @return array{success:bool,data:?array,error:?string}
 */
function fetchQuestionBankExport(string $atcCode, int $bankId, bool $includeAnswers = true): array
{
    $atcCode = trim($atcCode);
    if ($atcCode === '' || $bankId <= 0) {
        return ['success' => false, 'data' => null, 'error' => 'Invalid request'];
    }
    if (!examIntegrationReady()) {
        return ['success' => false, 'data' => null, 'error' => 'Exam portal API is not configured'];
    }

    $res = examApi_request('GET', '/question-banks/' . $bankId . '/export', [
        'centre_id'        => $atcCode,
        'include_answers'  => $includeAnswers ? '1' : '0',
    ], false, 30);

    if (!$res['success'] || !is_array($res['data'] ?? null)) {
        return [
            'success' => false,
            'data'    => null,
            'error'   => $res['error'] ?? 'Failed to export question bank',
        ];
    }

    return ['success' => true, 'data' => $res['data'], 'error' => null];
}

/**
 * Sanitize text for FPDF (Latin-1).
 */
function questionBankPdfText(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace("/\r\n|\r|\n/", ' ', $text) ?? $text;
    $converted = @iconv('UTF-8', 'ISO-8859-1//TRANSLIT//IGNORE', $text);
    return $converted !== false ? $converted : $text;
}

/**
 * Resolve GIIT letterhead + logo paths for question-bank PDFs.
 *
 * @return array{letterhead:?string,logo:?string}
 */
function questionBankPdfBrandPaths(): array
{
    $candidatesLetterhead = [
        __DIR__ . '/../assets/branding/newheaderHD.jpeg',
        __DIR__ . '/../assets/templates/newheaderHD.jpeg',
        __DIR__ . '/../assets/branding/giit_letterhead.png',
        __DIR__ . '/../assets/templates/giit_marksheet_header.png',
    ];
    $candidatesLogo = [
        __DIR__ . '/../assets/giit_logo.png',
        __DIR__ . '/../assets/giit_brand_logo.png',
        __DIR__ . '/../assets/templates/giit_marksheet_logo.png',
    ];

    $letterhead = null;
    foreach ($candidatesLetterhead as $path) {
        if (is_file($path)) {
            $letterhead = $path;
            break;
        }
    }
    $logo = null;
    foreach ($candidatesLogo as $path) {
        if (is_file($path)) {
            $logo = $path;
            break;
        }
    }
    return ['letterhead' => $letterhead, 'logo' => $logo];
}

/**
 * HTML-escape question text and keep line breaks. Devanagari is left as UTF-8.
 */
function questionBankPdfHtml(string $text): string
{
    $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = str_replace(["\r\n", "\r"], "\n", $text);
    return nl2br(htmlspecialchars($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'), false);
}

/**
 * English line, then Marathi and/or Hindi when present.
 */
function questionBankPdfBilingual(?string $english, ?string $marathi = '', ?string $hindi = ''): string
{
    $english = trim((string)$english);
    $marathi = trim((string)$marathi);
    $hindi = trim((string)$hindi);
    $parts = [];
    if ($english !== '') {
        $parts[] = '<div class="en">' . questionBankPdfHtml($english) . '</div>';
    }
    if ($marathi !== '' && $marathi !== $english) {
        $parts[] = '<div class="mr">' . questionBankPdfHtml($marathi) . '</div>';
    }
    if ($hindi !== '' && $hindi !== $english && $hindi !== $marathi) {
        $parts[] = '<div class="hi">' . questionBankPdfHtml($hindi) . '</div>';
    }
    return $parts !== [] ? implode('', $parts) : '&nbsp;';
}

/**
 * @param array<string,mixed> $option
 */
function questionBankPdfOptionText(array $option): string
{
    $mr = $option['text_mr'] ?? $option['textMr'] ?? $option['mr'] ?? '';
    $hi = $option['text_hi'] ?? $option['textHi'] ?? $option['hi'] ?? '';
    return questionBankPdfBilingual(
        (string)($option['text'] ?? ''),
        is_string($mr) ? $mr : '',
        is_string($hi) ? $hi : ''
    );
}

/**
 * Stream a branded landscape question-bank PDF.
 * English, Marathi, and Hindi are printed when present (Unicode Indic shaping).
 *
 * @param array $export Data from fetchQuestionBankExport()['data']
 */
function streamQuestionBankPdf(array $export, string $atcCode): void
{
    $lib = __DIR__ . '/../lib/qbpdf/autoload.php';
    if (!is_file($lib)) {
        throw new RuntimeException('PDF library not found');
    }
    require_once $lib;

    $title = (string)($export['title'] ?? 'Question Bank');
    $subject = (string)($export['subject'] ?? '');
    $includeAnswers = !empty($export['include_answers']);
    $questions = is_array($export['questions'] ?? null) ? $export['questions'] : [];
    $brand = questionBankPdfBrandPaths();

    $hasMarathi = false;
    $hasHindi = false;
    foreach ($questions as $q) {
        if (!is_array($q)) {
            continue;
        }
        if (trim((string)($q['text_mr'] ?? '')) !== '') {
            $hasMarathi = true;
        }
        if (trim((string)($q['text_hi'] ?? '')) !== '') {
            $hasHindi = true;
        }
        foreach (is_array($q['options'] ?? null) ? $q['options'] : [] as $opt) {
            if (!is_array($opt)) {
                continue;
            }
            if (trim((string)($opt['text_mr'] ?? $opt['textMr'] ?? '')) !== '') {
                $hasMarathi = true;
            }
            if (trim((string)($opt['text_hi'] ?? $opt['textHi'] ?? '')) !== '') {
                $hasHindi = true;
            }
        }
    }

    $mpdf = new \Mpdf\Mpdf([
        'mode' => 'utf-8',
        'format' => 'A4-L',
        'default_font' => 'freeserif',
        'tempDir' => sys_get_temp_dir(),
        'autoScriptToLang' => false,
        'autoLangToFont' => false,
        'useSubstitutions' => false,
        'backupSubsFont' => ['freeserif'],
        'maxTTFFilesize' => 8000,
        'percentSubset' => 0,
        'margin_left' => 10,
        'margin_right' => 10,
        'margin_top' => 16,
        'margin_bottom' => 14,
        'margin_header' => 4,
        'margin_footer' => 4,
    ]);
    $mpdf->SetTitle($title);

    $img = static function (?string $path, string $css): string {
        if ($path === null || !is_file($path)) {
            return '';
        }
        $src = str_replace('\\', '/', $path);
        return '<img src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" style="' . $css . '">';
    };

    $metaBits = [];
    if ($subject !== '') {
        $metaBits[] = 'Course: ' . $subject;
    }
    $metaBits[] = 'ATC: ' . $atcCode;
    $metaBits[] = 'Total Questions: ' . count($questions);
    $langBits = ['English'];
    if ($hasMarathi) {
        $langBits[] = 'Marathi';
    }
    if ($hasHindi) {
        $langBits[] = 'Hindi';
    }
    if (count($langBits) > 1) {
        $metaBits[] = 'Languages: ' . implode(' + ', $langBits);
    }
    $metaBits[] = 'Generated: ' . date('d M Y H:i');
    $metaBits[] = $includeAnswers ? 'Copy: ATC staff (with answers)' : 'Copy: Practice (no answers)';

    $headers = $includeAnswers
        ? ['No.', 'Question', 'Option A', 'Option B', 'Option C', 'Option D', 'Ans']
        : ['No.', 'Question', 'Option A', 'Option B', 'Option C', 'Option D'];
    $widths = $includeAnswers
        ? ['5%', '28%', '15%', '15%', '15%', '15%', '7%']
        : ['5%', '30%', '16%', '16%', '16%', '17%'];

    $headHtml = '';
    foreach ($headers as $i => $label) {
        $headHtml .= '<th style="width:' . $widths[$i] . '">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</th>';
    }

    $rowsHtml = '';
    if ($questions === []) {
        $rowsHtml = '<tr><td colspan="' . count($headers) . '" style="text-align:center">No questions in this bank yet.</td></tr>';
    }
    foreach ($questions as $idx => $q) {
        if (!is_array($q)) {
            continue;
        }
        $num = (int)($q['number'] ?? ($idx + 1));
        $options = is_array($q['options'] ?? null) ? $q['options'] : [];
        $byId = ['A' => '&nbsp;', 'B' => '&nbsp;', 'C' => '&nbsp;', 'D' => '&nbsp;'];
        $seen = false;
        foreach ($options as $opt) {
            if (!is_array($opt)) {
                continue;
            }
            $oid = strtoupper(trim((string)($opt['id'] ?? '')));
            if ($oid !== '' && array_key_exists($oid, $byId)) {
                $byId[$oid] = questionBankPdfOptionText($opt);
                $seen = true;
            }
        }
        if (!$seen && $options !== []) {
            $labels = ['A', 'B', 'C', 'D'];
            foreach ($options as $i => $opt) {
                if (!isset($labels[$i]) || !is_array($opt)) {
                    break;
                }
                $byId[$labels[$i]] = questionBankPdfOptionText($opt);
            }
        }
        $qMr = $q['text_mr'] ?? $q['textMr'] ?? '';
        $qHi = $q['text_hi'] ?? $q['textHi'] ?? '';
        $cells = [
            '<td class="num">' . $num . '</td>',
            '<td>' . questionBankPdfBilingual(
                (string)($q['text'] ?? ''),
                is_string($qMr) ? $qMr : '',
                is_string($qHi) ? $qHi : ''
            ) . '</td>',
            '<td>' . $byId['A'] . '</td>',
            '<td>' . $byId['B'] . '</td>',
            '<td>' . $byId['C'] . '</td>',
            '<td>' . $byId['D'] . '</td>',
        ];
        if ($includeAnswers) {
            $correct = strtoupper(trim((string)($q['correct_answer'] ?? '')));
            $cells[] = '<td class="ans">' . htmlspecialchars($correct !== '' ? $correct : '-', ENT_QUOTES, 'UTF-8') . '</td>';
        }
        $rowsHtml .= '<tr class="' . ($idx % 2 === 1 ? 'alt' : '') . '">' . implode('', $cells) . '</tr>';
    }

    $logo = $img($brand['logo'], 'height:10mm');
    $letter = $img($brand['letterhead'], 'width:115mm');
    $atcEsc = htmlspecialchars($atcCode, ENT_QUOTES, 'UTF-8');

    $html = '<html><head><style>
@page { header: html_later; footer: html_foot; margin-top: 22mm; }
@page :first { header: _blank; margin-top: 10mm; }
body { font-family: freeserif; font-size: 9pt; color: #111; }
h1 { font-family: freeserif; color: #c52026; font-size: 14pt; margin: 0 0 1mm 0; }
.meta { color: #444; font-size: 8pt; margin: 0 0 3mm 0; }
.mr { color: #065f46; margin-top: 0.7mm; }
.hi { color: #1d4ed8; margin-top: 0.7mm; }
table.qb { width: 100%; border-collapse: collapse; }
table.qb th { background: #1d3e53; color: #fff; font-weight: bold; font-size: 8.5pt; padding: 1.5mm; border: 0.2mm solid #1d3e53; text-align: center; }
table.qb td { border: 0.2mm solid #b4bec8; padding: 1.2mm 1.4mm; vertical-align: top; }
table.qb tr.alt td { background: #f5f8fa; }
td.num, td.ans { text-align: center; font-weight: bold; }
td.ans { color: #047857; font-size: 11pt; }
.brand { color: #c52026; font-weight: bold; font-size: 11pt; }
.brandsub { color: #1d3e53; font-size: 8pt; }
.foot { font-size: 7.5pt; color: #666; }
</style></head><body>
<htmlpageheader name="later"><table width="100%" style="border-bottom:0.4mm solid #c52026"><tr>
<td width="14mm">' . $logo . '</td>
<td><div class="brand">Gyanam Institute of Information Technology</div>
<div class="brandsub">A Unit of IT Training - Gyanam India (ISO 9001 : 2015)</div></td>
</tr></table></htmlpageheader>
<htmlpagefooter name="foot"><table width="100%"><tr>
<td class="foot">GIIT Question Bank | ATC ' . $atcEsc . '</td>
<td class="foot" style="text-align:right">Page {PAGENO} / {nbpg}</td>
</tr></table></htmlpagefooter>
<div style="text-align:center;margin-bottom:2mm">' . $letter . '</div>
<h1>' . questionBankPdfHtml($title) . '</h1>
<div class="meta">' . questionBankPdfHtml(implode('   |   ', $metaBits)) . '</div>
<table class="qb"><thead><tr>' . $headHtml . '</tr></thead><tbody>' . $rowsHtml . '</tbody></table>
</body></html>';

    $mpdf->WriteHTML($html);

    $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', $title) ?: 'question_bank';
    $filename = $safeName . '_' . $atcCode . '.pdf';
    $mpdf->Output($filename, 'D');
    exit;
}
