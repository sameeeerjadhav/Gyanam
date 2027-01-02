<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\QuestionBank;
use App\Models\QuestionBankAssignment;
use App\Models\Question;
use App\Support\PortalAtcCentres;
use App\Support\QuestionBankAutoAssign;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class QuestionBankController extends Controller
{
    /**
     * Banks assigned to a specific ATC centre (for Gyanam India ATC portal).
     * Admin service token must pass ?centre_id=ATC_CODE.
     */
    public function forCentre(Request $request)
    {
        $centreId = $this->resolveCentreId($request);
        QuestionBankAutoAssign::ensureForCentre($centreId);

        $banks = QuestionBank::withCount('questions')
            ->whereHas('assignments', fn ($a) => $a->where('centre_id', $centreId))
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn ($b) => [
                'id'              => $b->id,
                'title'           => $b->title,
                'subject'         => $b->subject,
                'questions_count' => (int) ($b->questions_count ?? 0),
                'updated_at'      => $b->updated_at,
                'created_at'      => $b->created_at,
            ]);

        return response()->json([
            'centre_id' => $centreId,
            'banks'     => $banks,
            'count'     => $banks->count(),
        ]);
    }

    /**
     * Export bank questions for PDF generation (ATC must be assigned).
     * Omit answer keys with ?include_answers=0
     */
    public function exportForCentre(Request $request, $id)
    {
        $centreId = $this->resolveCentreId($request);
        $includeAnswers = $request->boolean('include_answers', true);

        $bank = QuestionBank::with(['questions' => fn ($q) => $q->orderBy('order')->orderBy('id')])
            ->whereHas('assignments', fn ($a) => $a->where('centre_id', $centreId))
            ->findOrFail($id);

        $questions = $bank->questions->values()->map(function ($q, $idx) use ($includeAnswers) {
            $options = $q->options;
            if (is_string($options)) {
                $decoded = json_decode($options, true);
                $options = is_array($decoded) ? $decoded : [];
            }
            $normalized = [];
            foreach (is_array($options) ? $options : [] as $opt) {
                if (!is_array($opt)) {
                    continue;
                }
                $mr = $opt['text_mr'] ?? $opt['textMr'] ?? $opt['mr'] ?? null;
                $mr = is_string($mr) ? trim($mr) : '';
                $hi = $opt['text_hi'] ?? $opt['textHi'] ?? $opt['hi'] ?? null;
                $hi = is_string($hi) ? trim($hi) : '';
                $normalized[] = [
                    'id'      => $opt['id'] ?? null,
                    'text'    => (string) ($opt['text'] ?? ''),
                    'text_mr' => $mr !== '' ? $mr : null,
                    'text_hi' => $hi !== '' ? $hi : null,
                ];
            }
            $textMr = is_string($q->text_mr) ? trim($q->text_mr) : '';
            $textHi = is_string($q->text_hi) ? trim($q->text_hi) : '';
            $row = [
                'number'  => $idx + 1,
                'text'    => $q->text,
                'text_mr' => $textMr !== '' ? $textMr : null,
                'text_hi' => $textHi !== '' ? $textHi : null,
                'options' => $normalized,
            ];
            if ($includeAnswers) {
                $row['correct_answer'] = $q->correct_answer;
            }
            return $row;
        });

        return response()->json([
            'id'               => $bank->id,
            'title'            => $bank->title,
            'subject'          => $bank->subject,
            'centre_id'        => $centreId,
            'include_answers'  => $includeAnswers,
            'questions_count'  => $questions->count(),
            'questions'        => $questions,
        ]);
    }

    public function index(Request $request)
    {
        $user = $request->user();
        if (!$user->isAdmin() && !empty($user->centre_id)) {
            QuestionBankAutoAssign::ensureForCentre($user->centre_id);
        }
        $banks = QuestionBank::with(['assignments', 'creator'])
            ->withCount('questions')
            ->visibleTo($user->centre_id, $user->username)
            ->get();

        if (!$user->isAdmin()) {
            $banks = $banks->filter(fn ($b) => PortalAtcCentres::centreAllowsSubject($user->centre_id, $b->subject))->values();
        }

        $banks = $banks->map(fn($b) => $this->format($b));

        return response()->json($banks);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'title'       => 'required|string|max:255',
            'subject'     => 'required|string|max:255',
            'assigned_to' => 'nullable|array',
            'assigned_to.*' => 'string',
        ]);

        $user = $request->user();
        $bank = QuestionBank::create([
            'title'              => $data['title'],
            'subject'            => $data['subject'],
            'created_by_user_id' => $user->id,
        ]);

        // ATC/DLC: auto-assign to their own centre
        // Admin: use provided centres, otherwise auto-assign to all IT + Typing ATCs (fallback: all synced ATCs)
        if ($user->isAdmin()) {
            $explicitCentres = array_values(array_unique(array_filter(
                array_map(static fn ($c) => trim((string) $c), $data['assigned_to'] ?? []),
                static fn ($c) => $c !== ''
            )));
            $centres = $explicitCentres;
            if ($centres === []) {
                $centres = array_values(array_unique(array_merge(
                    PortalAtcCentres::codesMatchingType('IT'),
                    PortalAtcCentres::codesMatchingType('Typing')
                )));
                if ($centres === []) {
                    $centres = PortalAtcCentres::codes();
                }
            }
        } else {
            $explicitCentres = [];
            $centres = array_filter([(string) $user->centre_id]);
        }

        foreach ($centres as $c) {
            QuestionBankAssignment::firstOrCreate([
                'question_bank_id' => $bank->id,
                'centre_id'        => $c,
            ]);
        }

        if ($user->isAdmin()) {
            if ($explicitCentres !== []) {
                $matchingCodes = [];
                foreach (PortalAtcCentres::codes() as $code) {
                    if (PortalAtcCentres::centreAllowsSubject($code, $bank->subject)) {
                        $matchingCodes[] = $code;
                    }
                }
                QuestionBankAutoAssign::recordAssignmentChange((int) $bank->id, $explicitCentres, $matchingCodes, 'specific');
            } else {
                QuestionBankAutoAssign::syncAllFromCache();
            }
        }

        return response()->json($this->format($bank->fresh(['questions','assignments','creator'])), 201);
    }

    public function show(Request $request, $id)
    {
        $bank = $this->findVisible($request, $id);
        return response()->json($this->format($bank->load(['questions','assignments','creator'])));
    }

    public function update(Request $request, $id)
    {
        $bank = $this->findVisible($request, $id);
        $data = $request->validate([
            'title'   => 'sometimes|string|max:255',
            'subject' => 'sometimes|string|max:255',
        ]);
        $bank->update($data);
        return response()->json($this->format($bank->fresh(['questions','assignments','creator'])));
    }

    public function destroy(Request $request, $id)
    {
        $bank = $this->findVisible($request, $id);
        $bankId = (int) $bank->id;
        $bank->delete();
        QuestionBankAutoAssign::forgetBank($bankId);
        return response()->json(['message' => 'Deleted']);
    }

    /**
     * Admin assigns bank to centres.
     *
     * Modes:
     * - specific (default): use centres[]
     * - all: every synced Active ATC from portal_atcs.json
     * - all_of_type: every synced ATC matching centre_type (Abacus / Vedic Maths / IT / combo)
     */
    public function assign(Request $request, $id)
    {
        $this->authorizeAdmin($request);
        $bank = QuestionBank::findOrFail($id);
        $data = $request->validate([
            'mode'          => 'nullable|in:specific,all,all_of_type',
            'centre_type'   => 'nullable|string|max:64',
            'centres'       => 'nullable|array',
            'centres.*'     => 'string',
        ]);

        $mode = $data['mode'] ?? 'specific';
        if ($mode === 'all') {
            $centres = PortalAtcCentres::codes();
        } elseif ($mode === 'all_of_type') {
            $type = trim((string) ($data['centre_type'] ?? ''));
            if ($type === '') {
                return response()->json(['message' => 'centre_type is required for all_of_type'], 422);
            }
            $centres = PortalAtcCentres::codesMatchingType($type);
        } else {
            $centres = array_values(array_unique(array_filter(
                array_map(static fn ($c) => trim((string) $c), $data['centres'] ?? []),
                static fn ($c) => $c !== ''
            )));
        }

        $previous = $bank->assignments()->pluck('centre_id')
            ->map(static fn ($c) => trim((string) $c))
            ->filter(static fn ($c) => $c !== '')
            ->values()
            ->all();

        $bank->assignments()->delete();
        foreach ($centres as $c) {
            QuestionBankAssignment::create(['question_bank_id' => $bank->id, 'centre_id' => $c]);
        }

        // Persist Admin opt-outs so future ATC syncs never re-add unselected centres
        QuestionBankAutoAssign::recordAssignmentChange((int) $bank->id, $centres, $previous, $mode);

        return response()->json([
            'mode'        => $mode,
            'centre_type' => $data['centre_type'] ?? null,
            'assigned_to' => $centres,
            'count'       => count($centres),
            'message'     => 'Assigned successfully',
        ]);
    }

    /**
     * One-shot: assign every bank that has no centres yet to all IT + Typing ATCs
     * (falls back to every synced ATC if none match).
     */
    public function backfillUnassigned(Request $request)
    {
        $this->authorizeAdmin($request);

        $centres = array_values(array_unique(array_merge(
            PortalAtcCentres::codesMatchingType('IT'),
            PortalAtcCentres::codesMatchingType('Typing')
        )));
        if ($centres === []) {
            $centres = PortalAtcCentres::codes();
        }
        if ($centres === []) {
            return response()->json(['message' => 'No ATC centres synced yet. Sync portal ATCs first.'], 422);
        }

        $banks = QuestionBank::whereDoesntHave('assignments')->get();
        $updated = [];
        foreach ($banks as $bank) {
            foreach ($centres as $c) {
                QuestionBankAssignment::firstOrCreate([
                    'question_bank_id' => $bank->id,
                    'centre_id'        => $c,
                ]);
            }
            $updated[] = ['id' => $bank->id, 'title' => $bank->title];
        }

        return response()->json([
            'message'       => count($updated) === 0
                ? 'All question banks already have assignments.'
                : 'Assigned ' . count($updated) . ' bank(s) to ' . count($centres) . ' IT/Typing ATC centre(s).',
            'banks_updated' => count($updated),
            'centres'       => count($centres),
            'banks'         => $updated,
        ]);
    }

    // ─── Questions ───────────────────────────────────────────────────────────

    public function storeQuestion(Request $request, $bankId)
    {
        $bank = $this->findVisible($request, $bankId);
        $data = $request->validate([
            'text'              => 'required|string',
            'text_mr'           => 'nullable|string',
            'text_hi'           => 'nullable|string',
            'options'           => 'required|array|min:2',
            'options.*.id'      => 'required|string',
            'options.*.text'    => 'required|string',
            'options.*.text_mr' => 'nullable|string',
            'options.*.text_hi' => 'nullable|string',
            'correct_answer'    => 'required|string',
        ]);

        $q = $bank->questions()->create([
            'text'           => $data['text'],
            'text_mr'        => $data['text_mr'] ?? null,
            'text_hi'        => $data['text_hi'] ?? null,
            'options'        => $data['options'],
            'correct_answer' => $data['correct_answer'],
            'order'          => $bank->questions()->count(),
        ]);

        $this->bustExamQuestionCaches($bank);

        return response()->json($q, 201);
    }

    public function updateQuestion(Request $request, $bankId, $questionId)
    {
        $bank = $this->findVisible($request, $bankId);
        $q    = Question::where('question_bank_id', $bankId)->findOrFail($questionId);
        $data = $request->validate([
            'text'              => 'sometimes|string',
            'text_mr'           => 'nullable|string',
            'text_hi'           => 'nullable|string',
            'options'           => 'sometimes|array',
            'options.*.id'      => 'required_with:options|string',
            'options.*.text'    => 'required_with:options|string',
            'options.*.text_mr' => 'nullable|string',
            'options.*.text_hi' => 'nullable|string',
            'correct_answer'    => 'sometimes|string',
        ]);
        $q->update($data);
        $this->bustExamQuestionCaches($bank);
        return response()->json($q);
    }

    public function destroyQuestion(Request $request, $bankId, $questionId)
    {
        $bank = $this->findVisible($request, $bankId);
        Question::where('question_bank_id', $bankId)->findOrFail($questionId)->delete();
        $this->bustExamQuestionCaches($bank);
        return response()->json(['message' => 'Deleted']);
    }

    /**
     * Bulk-delete questions from a bank.
     * POST /question-banks/{bankId}/questions/bulk-delete  { ids: [1,2,3] }
     */
    public function bulkDestroyQuestions(Request $request, $bankId)
    {
        $bank = $this->findVisible($request, $bankId);
        $data = $request->validate([
            'ids'   => 'required|array|min:1|max:500',
            'ids.*' => 'integer',
        ]);

        $ids = array_values(array_unique(array_map('intval', $data['ids'])));
        $deleted = Question::where('question_bank_id', $bankId)
            ->whereIn('id', $ids)
            ->delete();

        $this->bustExamQuestionCaches($bank);

        return response()->json([
            'deleted' => (int) $deleted,
            'message' => "Deleted {$deleted} question(s).",
        ]);
    }

    public function questions(Request $request, $id)
    {
        $bank = $this->findVisible($request, $id);
        return response()->json($bank->questions()->orderBy('order')->get());
    }

    public function importQuestions(Request $request, $bankId)
    {
        $bank = $this->findVisible($request, $bankId);
        $request->validate(['csv' => 'required|string']);

        $lines  = array_filter(explode("\n", str_replace("\r\n", "\n", trim($request->csv))));
        $added  = 0;
        $errors = [];
        // Default 11-col bilingual pair is Marathi (legacy). Header "Question HI" switches to Hindi.
        $bilingualLang = 'mr';

        foreach ($lines as $i => $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $cols = str_getcsv($line);
            $cols = array_map(static fn ($c) => trim((string)$c), $cols);

            // Skip header rows and detect EN+HI vs EN+MR
            $first = strtolower($cols[0] ?? '');
            if (in_array($first, ['question', 'question en', 'question_en', 'quee', 'qno'], true)) {
                $second = strtolower($cols[1] ?? '');
                if (in_array($second, ['question hi', 'question_hi', 'queh', 'hi'], true)
                    || str_contains($second, 'hindi')
                    || preg_match('/\bhi\b/', $second)) {
                    $bilingualLang = 'hi';
                } elseif (in_array($second, ['question mr', 'question_mr', 'quem', 'mr'], true)
                    || str_contains($second, 'marathi')
                    || preg_match('/\bmr\b/', $second)) {
                    $bilingualLang = 'mr';
                }
                continue;
            }

            $parsed = $this->parseImportRow($cols, $bilingualLang);
            if ($parsed === null) {
                $errors[] = 'Row ' . ($i + 1) . ': need English 6-col or bilingual 11-col format (see template)';
                continue;
            }
            if ($parsed['text'] === '') {
                $errors[] = 'Row ' . ($i + 1) . ': English question text is required';
                continue;
            }

            $parsed['correct'] = $this->resolveCorrectAnswer($parsed['correct'], $parsed['options'], $cols);

            if (!in_array($parsed['correct'], ['a', 'b', 'c', 'd'], true)) {
                $errors[] = 'Row ' . ($i + 1) . ': correct must be a/b/c/d (or match an option text)';
                continue;
            }

            $bank->questions()->create([
                'text'           => $parsed['text'],
                'text_mr'        => $parsed['text_mr'] !== '' ? $parsed['text_mr'] : null,
                'text_hi'        => $parsed['text_hi'] !== '' ? $parsed['text_hi'] : null,
                'options'        => $parsed['options'],
                'correct_answer' => $parsed['correct'],
                'order'          => $bank->questions()->count(),
            ]);
            $added++;
        }

        $this->bustExamQuestionCaches($bank);

        return response()->json([
            'added'   => $added,
            'skipped' => count($errors),
            'errors'  => $errors,
        ]);
    }

    /**
     * Parse English-only (6 cols) or bilingual EN+MR / EN+HI (11 cols) CSV row.
     *
     * English: Question, Option A, Option B, Option C, Option D, Correct
     * Bilingual: Question EN, Question MR|HI, Option A EN, Option A MR|HI, … Correct
     *
     * @param  list<string> $cols
     * @param  'mr'|'hi' $bilingualLang Which second-language column the 11-col file uses
     * @return array{text:string,text_mr:string,text_hi:string,options:list<array{id:string,text:string,text_mr:?string,text_hi:?string}>,correct:string}|null
     */
    private function parseImportRow(array $cols, string $bilingualLang = 'mr'): ?array
    {
        $n = count($cols);
        if ($n >= 11) {
            $lang = $bilingualLang === 'hi' ? 'hi' : 'mr';
            $mkOpt = function (string $id, string $en, string $l2) use ($lang): array {
                $opt = [
                    'id' => $id,
                    'text' => $this->nonEmptyOption($en),
                    'text_mr' => null,
                    'text_hi' => null,
                ];
                $trim = trim($l2);
                if ($trim !== '') {
                    $opt[$lang === 'hi' ? 'text_hi' : 'text_mr'] = $trim;
                }
                return $opt;
            };
            return [
                'text' => $cols[0],
                'text_mr' => $lang === 'mr' ? $cols[1] : '',
                'text_hi' => $lang === 'hi' ? $cols[1] : '',
                'options' => [
                    $mkOpt('a', $cols[2], $cols[3]),
                    $mkOpt('b', $cols[4], $cols[5]),
                    $mkOpt('c', $cols[6], $cols[7]),
                    $mkOpt('d', $cols[8], $cols[9]),
                ],
                'correct' => $this->normalizeCorrectLetter($cols[10]),
            ];
        }
        if ($n >= 6) {
            return [
                'text' => $cols[0],
                'text_mr' => '',
                'text_hi' => '',
                'options' => [
                    ['id' => 'a', 'text' => $this->nonEmptyOption($cols[1]), 'text_mr' => null, 'text_hi' => null],
                    ['id' => 'b', 'text' => $this->nonEmptyOption($cols[2]), 'text_mr' => null, 'text_hi' => null],
                    ['id' => 'c', 'text' => $this->nonEmptyOption($cols[3]), 'text_mr' => null, 'text_hi' => null],
                    ['id' => 'd', 'text' => $this->nonEmptyOption($cols[4]), 'text_mr' => null, 'text_hi' => null],
                ],
                'correct' => $this->normalizeCorrectLetter($cols[5]),
            ];
        }
        return null;
    }

    private function nonEmptyOption(string $text): string
    {
        $t = trim($text);
        return $t !== '' ? $t : '—';
    }

    private function normalizeCorrectLetter(string $raw): string
    {
        $s = strtolower(trim(preg_replace('/^option\s*/i', '', $raw) ?? ''));
        if ($s === '') {
            return '';
        }
        // Only treat as letter when the whole token is a/b/c/d (not "Alt + E", "Credit Note", …)
        if (in_array($s, ['a', 'b', 'c', 'd'], true)) {
            return $s;
        }
        return $s;
    }

    /**
     * Accept a/b/c/d or option text (EN/MR) matching OpAns-style answers.
     *
     * @param  list<array{id:string,text:string,text_mr:?string,text_hi:?string}> $options
     * @param  list<string> $cols
     */
    private function resolveCorrectAnswer(string $parsedCorrect, array $options, array $cols): string
    {
        if (in_array($parsedCorrect, ['a', 'b', 'c', 'd'], true)) {
            return $parsedCorrect;
        }

        $candidates = [];
        if (isset($cols[10])) {
            $candidates[] = $cols[10];
        }
        if (isset($cols[5]) && count($cols) < 11) {
            $candidates[] = $cols[5];
        }
        $candidates[] = $parsedCorrect;

        foreach ($candidates as $raw) {
            $needle = strtolower(trim((string) $raw));
            if ($needle === '') {
                continue;
            }
            if (in_array($needle, ['a', 'b', 'c', 'd'], true)) {
                return $needle;
            }
            foreach ($options as $opt) {
                if (strtolower(trim($opt['text'])) === $needle) {
                    return $opt['id'];
                }
                if (!empty($opt['text_mr']) && strtolower(trim((string) $opt['text_mr'])) === $needle) {
                    return $opt['id'];
                }
                if (!empty($opt['text_hi']) && strtolower(trim((string) $opt['text_hi'])) === $needle) {
                    return $opt['id'];
                }
            }
        }

        return $parsedCorrect;
    }

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function findVisible(Request $request, $id): QuestionBank
    {
        $user = $request->user();
        $bank = QuestionBank::visibleTo($user->centre_id, $user->username)->findOrFail($id);
        if (!$user->isAdmin() && !PortalAtcCentres::centreAllowsSubject($user->centre_id, $bank->subject)) {
            abort(404, 'This question bank is not available for your active courses.');
        }

        return $bank;
    }

    /** Drop cached exam question payloads so bilingual fields show immediately. */
    private function bustExamQuestionCaches(QuestionBank $bank): void
    {
        foreach ($bank->examConfigs()->pluck('id') as $examId) {
            Cache::forget("exam_bank_qs:{$examId}");
            Cache::forget("exam_bank_qs:{$examId}:bank:{$bank->id}");
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        if (!$request->user()->isAdmin()) abort(403, 'Admin only');
    }

    /**
     * Resolve ATC code for centre-scoped exports.
     * Admin (India service token) must pass centre_id; ATC users default to their own centre.
     */
    private function resolveCentreId(Request $request): string
    {
        $user = $request->user();
        $centreId = trim((string) $request->query('centre_id', $request->input('centre_id', '')));

        if ($centreId === '' && !$user->isAdmin() && !empty($user->centre_id)) {
            $centreId = trim((string) $user->centre_id);
        }

        if ($centreId === '') {
            abort(422, 'centre_id is required');
        }

        if (!$user->isAdmin() && trim((string) $user->centre_id) !== $centreId) {
            abort(403, 'Not allowed for this centre');
        }

        return $centreId;
    }

    private function format(QuestionBank $b): array
    {
        return [
            'id'              => $b->id,
            'title'           => $b->title,
            'subject'         => $b->subject,
            'created_by'      => $b->creator?->username,
            'assigned_to'     => $b->assignments->pluck('centre_id'),
            'questions'       => $b->relationLoaded('questions') ? $b->questions : [],
            'questions_count' => $b->questions_count ?? $b->questions()->count(),
            'created_at'      => $b->created_at,
        ];
    }
}
