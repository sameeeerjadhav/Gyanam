<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\QuestionBankController;
use App\Http\Controllers\Api\ExamConfigController;
use App\Http\Controllers\Api\StudentController;
use App\Http\Controllers\Api\ResultController;
use App\Http\Controllers\Api\StudentExamController;
use App\Http\Controllers\Api\LiveMonitorController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ExamAssignmentController;
use App\Http\Controllers\Api\PortalUserController;
use App\Http\Controllers\Api\PortalCourseController;
use App\Http\Controllers\Api\PortalATCController;
use App\Http\Controllers\Api\QuestionFlagController;
use App\Http\Controllers\Api\CentreExamAccessController;

// ─── Public Auth ─────────────────────────────────────────────────────────────
Route::prefix('v1')->group(function () {

    Route::post('/auth/login',   [AuthController::class, 'portalLogin'])
        ->middleware('throttle:login-portal');
    Route::post('/student/login',[AuthController::class, 'studentLogin'])
        ->middleware('throttle:login-student');

    // ─── Portal Routes (admin / atc / dlc) ───────────────────────────────────
    Route::middleware(['auth:sanctum', 'portal'])->group(function () {

        Route::post('/auth/logout', [AuthController::class, 'logout']);

        // Question Banks (static paths before {id} resource)
        Route::get('question-banks/for-centre', [QuestionBankController::class, 'forCentre']);
        Route::post('question-banks/backfill-assignments', [QuestionBankController::class, 'backfillUnassigned']);
        Route::get('question-banks/{id}/export', [QuestionBankController::class, 'exportForCentre']);
        Route::apiResource('question-banks', QuestionBankController::class);
        Route::get('question-banks/{id}/questions', [QuestionBankController::class, 'questions']);
        Route::post ('question-banks/{id}/assign',              [QuestionBankController::class, 'assign']);
        Route::post ('question-banks/{bankId}/questions',       [QuestionBankController::class, 'storeQuestion']);
        Route::post ('question-banks/{bankId}/import-questions',[QuestionBankController::class, 'importQuestions']);
        Route::post ('question-banks/{bankId}/questions/bulk-delete', [QuestionBankController::class, 'bulkDestroyQuestions']);
        Route::put  ('question-banks/{bankId}/questions/{qId}', [QuestionBankController::class, 'updateQuestion']);
        Route::delete('question-banks/{bankId}/questions/{qId}',[QuestionBankController::class, 'destroyQuestion']);

        // Exam Configs
        Route::post('exam-configs/bulk-from-banks', [ExamConfigController::class, 'bulkFromBanks']);
        Route::apiResource('exam-configs', ExamConfigController::class);
        Route::patch('exam-configs/{id}/toggle-active', [ExamConfigController::class, 'toggleActive']);

        // Admin/Staff Routes
        Route::get('/dashboard/stats', [DashboardController::class, 'stats']);
        // Students
        Route::apiResource('students', StudentController::class);
        Route::post('students/import',      [StudentController::class, 'importCsv']);
        Route::post('students/bulk-update', [StudentController::class, 'bulkUpdate']);
        Route::get ('students/{id}/history',[StudentController::class, 'history']);

        // Results & Analytics
        Route::get('results',        [ResultController::class, 'index']);
        Route::get('results/export', [ResultController::class, 'export']);

        // Question Flags (challenge a result)
        Route::get  ('flags',     [QuestionFlagController::class, 'index']);
        Route::patch('flags/{id}',[QuestionFlagController::class, 'update']);

        // Live Monitoring
        Route::get('live/active', [LiveMonitorController::class, 'active']);
        Route::post('live/{studentId}/exams/{examId}/extend', [LiveMonitorController::class, 'extendTime']);
        Route::get('live/{studentId}/exams/{examId}/proctor-photo', [LiveMonitorController::class, 'proctorPhoto']);
        Route::get('live/{studentId}/exams/{examId}/proctor-signal', [LiveMonitorController::class, 'getProctorSignal']);
        Route::post('live/{studentId}/exams/{examId}/proctor-signal', [LiveMonitorController::class, 'postProctorSignal']);

        // Exam Assignments (ATC/DLC assign exams to students)
        Route::get ('assignments/students',                              [ExamAssignmentController::class, 'students']);
        Route::get ('assignments/exams',                                 [ExamAssignmentController::class, 'availableExams']);
        Route::post('assignments/assign',                                [ExamAssignmentController::class, 'assign']);
        Route::post('assignments/bulk-assign',                           [ExamAssignmentController::class, 'bulkAssign']);
        Route::put ('assignments/{studentId}/exams/{examId}/attempts',   [ExamAssignmentController::class, 'updateAttempts']);
        Route::delete('assignments/{studentId}/exams/{examId}',          [ExamAssignmentController::class, 'unassign']);

        // Portal User Management (sync ATC/DLC accounts from Gyanam India)
        Route::get   ('portal-users',             [PortalUserController::class, 'index']);
        Route::post  ('portal-users',             [PortalUserController::class, 'upsert']);
        Route::delete('portal-users/{username}',  [PortalUserController::class, 'destroyByUsername']);
        Route::get   ('portal-centres',           [PortalUserController::class, 'getCentres']);

        // Portal Course Sync (courses from main Gyanam India portal)
        Route::get ('portal-courses',      [PortalCourseController::class, 'index']);
        Route::post('portal-courses',      [PortalCourseController::class, 'sync']);

        // Portal ATC Centre Sync (atc metadata + centre_type from main Gyanam India portal)
        Route::get ('portal-atc-centres',  [PortalATCController::class, 'index']);
        Route::post('portal-atc-centres',  [PortalATCController::class, 'sync']);

        Route::get ('centre-exam-access',              [CentreExamAccessController::class, 'show']);
        Route::get ('centre-exam-access/centres',      [CentreExamAccessController::class, 'centres']);
        Route::post('centre-exam-access/open',         [CentreExamAccessController::class, 'open'])
            ->middleware('throttle:exam-controller');
        Route::post('centre-exam-access/close',        [CentreExamAccessController::class, 'close']);
        Route::post('centre-exam-access/open-centres', [CentreExamAccessController::class, 'openCentres'])
            ->middleware('throttle:exam-controller');
        Route::post('centre-exam-access/close-centres',[CentreExamAccessController::class, 'closeCentres']);
    });

    // ─── Student Portal Routes ────────────────────────────────────────────────
    Route::middleware(['auth:sanctum', 'student'])->prefix('student')->group(function () {
        Route::post('/logout',                          [AuthController::class, 'logout']);
        Route::get ('/me',                              [AuthController::class, 'studentMe']);
        Route::get ('/exams',                           [StudentExamController::class, 'myExams']);
        Route::get ('/history',                         [StudentExamController::class, 'myHistory']);
        Route::get ('/exam/{examId}/questions',         [StudentExamController::class, 'getQuestions'])
            ->middleware('throttle:exam-paper');
        Route::post('/exam/{examId}/heartbeat',         [StudentExamController::class, 'heartbeat'])
            ->middleware('throttle:exam-heartbeat');
        Route::post('/exam/{examId}/answers',           [StudentExamController::class, 'saveAnswers'])
            ->middleware('throttle:exam-answers');
        Route::post('/exam/{examId}/proctoring-events', [StudentExamController::class, 'logProctoringEvent'])
            ->middleware('throttle:exam-proctor');
        Route::post('/exam/{examId}/proctor-photo',     [StudentExamController::class, 'uploadProctorPhoto'])
            ->middleware('throttle:exam-proctor');
        Route::post('/exam/{examId}/proctor-signal',    [StudentExamController::class, 'proctorSignal'])
            ->middleware('throttle:exam-proctor');
        Route::get ('/exam/{examId}/proctor-signal',    [StudentExamController::class, 'getProctorSignal'])
            ->middleware('throttle:exam-proctor');
        Route::post('/exam/{examId}/submit',            [StudentExamController::class, 'submit'])
            ->middleware('throttle:exam-submit');
        Route::get ('/result/{submissionId}',           [StudentExamController::class, 'submissionResult']);
        Route::post('/flags',                           [QuestionFlagController::class, 'store']);
    });
});
