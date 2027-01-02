<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExamConfig;
use App\Models\Student;
use Illuminate\Http\Request;

class ExamAssignmentController extends Controller
{
    /**
     * List all students in this admin's scope with their exam assignments.
     */
    public function students(Request $request)
    {
        $user = $request->user();

        $students = Student::query()
            ->when($user->centre_id, fn($q) => $q->where('centre_name', $user->centre_id))
            ->with(['exams' => function ($q) {
                $q->withPivot(['max_attempts', 'assigned_at', 'assigned_by_user_id'])
                  ->select('exam_configs.id', 'exam_configs.exam_id', 'exam_configs.title',
                           'exam_configs.subject', 'exam_configs.exam_type', 'exam_configs.active');
            }])
            ->get(['id', 'identifier', 'name', 'centre_name', 'exam_slot'])
            ->map(function ($student) {
                $assignments = $student->exams->map(function ($exam) use ($student) {
                    $used = $student->submissions()
                        ->where('exam_config_id', $exam->id)
                        ->count();
                    $isDemo = \App\Services\ExamCourseAssignmentService::isDemoExam($exam);
                    $maxAttempts = $isDemo
                        ? \App\Services\ExamCourseAssignmentService::DEMO_MAX_ATTEMPTS
                        : (int) $exam->pivot->max_attempts;
                    return [
                        'exam_id'        => $exam->id,
                        'exam_code'      => $exam->exam_id,
                        'title'          => $exam->title,
                        'subject'        => $exam->subject,
                        'exam_type'      => $exam->exam_type,
                        'is_demo'        => $isDemo,
                        'active'         => $exam->active,
                        'max_attempts'   => $isDemo ? null : $maxAttempts,
                        'used_attempts'  => $used,
                        'remaining'      => $isDemo ? null : max(0, $maxAttempts - $used),
                        'unlimited'      => $isDemo,
                        'unlocked'       => $isDemo || !empty($exam->pivot->assigned_by_user_id),
                        'assigned_at'    => $exam->pivot->assigned_at,
                    ];
                });

                return [
                    'id'          => $student->id,
                    'identifier'  => $student->identifier,
                    'name'        => $student->name,
                    'centre_name' => $student->centre_name,
                    'exam_slot'   => $student->exam_slot,
                    'assignments' => $assignments,
                ];
            });

        return response()->json($students);
    }

    /**
     * Assign an exam to a student (or update existing assignment).
     */
    public function assign(Request $request)
    {
        $data = $request->validate([
            'student_id'   => 'required|exists:students,id',
            'exam_id'      => 'required|exists:exam_configs,id',
            'max_attempts' => 'integer|min:1|max:255',
        ]);

        $user    = $request->user();
        $student = Student::findOrFail($data['student_id']);

        // Scope check — ATC/DLC can only assign to their own centre's students
        if ($user->centre_id && strcasecmp(trim((string) $student->centre_name), trim((string) $user->centre_id)) !== 0) {
            abort(403, 'You can only assign exams to students in your centre.');
        }

        $exam = ExamConfig::findOrFail($data['exam_id']);
        if (!\App\Services\ExamCourseAssignmentService::coursesMatch($student->course, $exam->subject)) {
            abort(422, 'This exam is not for the course this student is registered for.');
        }
        if (!$user->isAdmin() && !\App\Support\PortalAtcCentres::centreAllowsSubject($user->centre_id, $exam->subject)) {
            abort(422, 'This exam is not for a course active at your centre.');
        }
        $isDemo = in_array(strtolower((string) $exam->exam_type), ['demo', 'practice'], true);
        $maxAttempts = $isDemo
            ? \App\Services\ExamCourseAssignmentService::DEMO_MAX_ATTEMPTS
            : (int) ($data['max_attempts'] ?? 1);

        // Always update existing pivot row too — syncWithoutDetaching() skips updating
        // assigned_by_user_id when the exam was pre-attached as NULL on student login!
        $pivotAttrs = [
            'max_attempts'        => $maxAttempts,
            'assigned_by_user_id' => $user->id,
            'assigned_at'         => now(),
        ];
        if ($student->exams()->where('exam_configs.id', $data['exam_id'])->exists()) {
            $student->exams()->updateExistingPivot($data['exam_id'], $pivotAttrs);
        } else {
            $student->exams()->attach($data['exam_id'], $pivotAttrs);
        }

        // Automatically attach matching DEMO/practice exam (unlimited) when scheduling a MAIN exam
        if (!$isDemo) {
            app(\App\Services\ExamCourseAssignmentService::class)->attachMatchingDemoExams($student, $exam, $user->id);
        }

        return response()->json(['message' => 'Exam assigned successfully.']);
    }

    /**
     * Bulk assign an exam to multiple students.
     */
    public function bulkAssign(Request $request)
    {
        $data = $request->validate([
            'student_ids'  => 'required|array',
            'student_ids.*'=> 'exists:students,id',
            'exam_id'      => 'required|exists:exam_configs,id',
            'max_attempts' => 'integer|min:1|max:255',
        ]);

        $user = $request->user();
        $exam = ExamConfig::findOrFail($data['exam_id']);
        if (!$user->isAdmin() && !\App\Support\PortalAtcCentres::centreAllowsSubject($user->centre_id, $exam->subject)) {
            abort(422, 'This exam is not for a course active at your centre.');
        }
        $isDemo = in_array(strtolower((string) $exam->exam_type), ['demo', 'practice'], true);
        $maxAttempts = $isDemo
            ? \App\Services\ExamCourseAssignmentService::DEMO_MAX_ATTEMPTS
            : (int) ($data['max_attempts'] ?? 1);
        $assignedCount = 0;
        $skipped = [];

        foreach ($data['student_ids'] as $studentId) {
            $student = Student::find($studentId);
            if (!$student) {
                $skipped[] = ['student_id' => (int) $studentId, 'identifier' => null, 'reason' => 'not_found'];
                continue;
            }

            // Scope check per student (trimmed & case-insensitive)
            if ($user->centre_id && strcasecmp(trim((string) $student->centre_name), trim((string) $user->centre_id)) !== 0) {
                $skipped[] = ['student_id' => (int) $student->id, 'identifier' => (string) $student->identifier, 'reason' => 'centre_mismatch'];
                continue;
            }
            if (!\App\Services\ExamCourseAssignmentService::coursesMatch($student->course, $exam->subject)) {
                $skipped[] = ['student_id' => (int) $student->id, 'identifier' => (string) $student->identifier, 'reason' => 'course_mismatch'];
                continue;
            }

            $pivotAttrs = [
                'max_attempts'        => $maxAttempts,
                'assigned_by_user_id' => $user->id,
                'assigned_at'         => now(),
            ];
            if ($student->exams()->where('exam_configs.id', $data['exam_id'])->exists()) {
                $student->exams()->updateExistingPivot($data['exam_id'], $pivotAttrs);
            } else {
                $student->exams()->attach($data['exam_id'], $pivotAttrs);
            }
            if (!$isDemo) {
                app(\App\Services\ExamCourseAssignmentService::class)->attachMatchingDemoExams($student, $exam, $user->id);
            }
            $assignedCount++;
        }

        $msg = "Successfully assigned exam to {$assignedCount} student(s).";
        if (!empty($skipped)) {
            $msg .= ' ' . count($skipped) . ' skipped.';
        }

        return response()->json([
            'message' => $msg,
            'count'   => $assignedCount,
            'skipped' => $skipped,
        ]);
    }

    /**
     * Update max_attempts for an existing assignment.
     */
    public function updateAttempts(Request $request, $studentId, $examId)
    {
        $data = $request->validate([
            'max_attempts' => 'required|integer|min:1|max:255',
        ]);

        $user    = $request->user();
        $student = Student::findOrFail($studentId);

        if ($user->centre_id && strcasecmp(trim((string) $student->centre_name), trim((string) $user->centre_id)) !== 0) {
            abort(403, 'You can only modify assignments in your centre.');
        }

        $exam = ExamConfig::findOrFail($examId);
        $isDemo = \App\Services\ExamCourseAssignmentService::isDemoExam($exam);
        $maxAttempts = $isDemo
            ? \App\Services\ExamCourseAssignmentService::DEMO_MAX_ATTEMPTS
            : (int) $data['max_attempts'];

        if (!$student->exams()->where('exam_configs.id', $examId)->exists()) {
            return response()->json(['message' => 'This exam is not assigned to the student yet.'], 404);
        }

        $student->exams()->updateExistingPivot($examId, [
            'max_attempts' => $maxAttempts,
        ]);

        return response()->json([
            'message' => $isDemo
                ? 'Demo exams always have unlimited attempts.'
                : 'Attempt limit updated.',
            'max_attempts' => $maxAttempts,
            'unlimited' => $isDemo,
        ]);
    }

    /**
     * Remove an exam assignment from a student.
     */
    public function unassign(Request $request, $studentId, $examId)
    {
        $user    = $request->user();
        $student = Student::findOrFail($studentId);

        if ($user->centre_id && strcasecmp(trim((string) $student->centre_name), trim((string) $user->centre_id)) !== 0) {
            abort(403, 'You can only remove assignments in your centre.');
        }

        $student->exams()->detach($examId);

        return response()->json(['message' => 'Assignment removed.']);
    }

    /**
     * Get all available exam configs (for the assign dropdown).
     */
    public function availableExams(Request $request)
    {
        $user = $request->user();

        $exams = ExamConfig::query()
            ->where('active', true)
            ->when($user->centre_id, function ($q) use ($user) {
                $q->whereHas('questionBank.assignments', fn($a) => $a->where('centre_id', $user->centre_id));
            })
            ->get(['id', 'exam_id', 'title', 'subject', 'exam_type', 'total_questions', 'duration', 'passing_score', 'proctored']);

        if (!$user->isAdmin()) {
            $exams = $exams->filter(fn ($exam) => \App\Support\PortalAtcCentres::centreAllowsSubject($user->centre_id, $exam->subject))->values();
        }

        return response()->json($exams);
    }
}
