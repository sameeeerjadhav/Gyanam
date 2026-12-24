/**
 * ExamPage - Premium student examination interface
 *
 * Accepts real exam data from the backend (questions + examConfig).
 * Handles submission, result polling, and navigation to the result page.
 * Modern UI with progress bar, polished option cards, and responsive layout.
 */

import ApiClient from '../services/APIClient.js?v=15';
import modalService from '../services/ModalService.js';
import ProctoringService from '../services/ProctoringService.js?v=2';
import { QuestionView } from '../components/QuestionView.js?v=13';
import { QuestionPalette } from '../components/QuestionPalette.js?v=2';
import { Timer } from '../components/Timer.js?v=2';
import { sleep, stampedeDelayMs, withBackoff } from '../utils/stampede.js';

class ExamPage {
  constructor() {
    this.examConfig = null;
    this.questions = [];
    this.examId = null;
    this.router = null;
    this.currentIndex = 0;
    this.answers = {};
    this.markedForReview = new Set();
    this.timer = new Timer();
    this.questionView = new QuestionView();
    this.questionPalette = new QuestionPalette();
    this.isSubmitting = false;
    this._timerInterval = null;
    this._clockTimer = null;
    this.proctoring = new ProctoringService();
    this._proctorPublisher = null;
  }

  async render(container, examConfig, questions, examId, router, draft = null, options = {}) {
    this.currentIndex = 0;
    this.answers = {};
    this.markedForReview = new Set();
    this.isSubmitting = false;
    this._clientSubmissionId = (typeof crypto !== 'undefined' && crypto.randomUUID)
      ? crypto.randomUUID()
      : `sub-${Date.now()}-${Math.random().toString(36).slice(2)}`;
    this._autosaveTimer = null;
    this._dirty = false;
    this._lastSavedFingerprint = null;
    this._preCameraStream = options.cameraStream || null;

    if (this.timer) this.timer.stop();
    if (this._timerInterval) clearInterval(this._timerInterval);
    if (this._heartbeatInterval) clearInterval(this._heartbeatInterval);

    this.examConfig = examConfig;
    this.questions = questions;
    this.examId = examId;
    this.router = router;
    this._attemptNumber = examConfig.attempt_number || draft?.attempt_number || 1;

    this._restoreAnswers(draft);

    container.innerHTML = this._getExamHTML();
    this._updateHeader();
    this._attachEventListeners();
    this._renderCurrentQuestion();
    this._renderQuestionPalette();
    this._updateProgress();
    this._startTimerDisplay();
    this._startExamClock();
    this._startHeartbeat();
    this._startAutosaveLoop();

    const durationSeconds = Math.max(
      0,
      Number.isFinite(examConfig.remaining_seconds)
        ? Math.floor(examConfig.remaining_seconds)
        : Math.floor((examConfig.duration || 60) * 60)
    );

    if (examConfig.must_submit || examConfig.expired || durationSeconds <= 0) {
      // Time already up — submit current answers (late accept on server)
      setTimeout(() => this._submitExam(true), 400);
    } else {
      this.timer.start(durationSeconds / 60, () => this._submitExam(true), (remaining) => {
        this._remaining = remaining;
      });
    }

    if (examConfig.proctored && examConfig.proctoring_settings) {
      await this._initializeProctoring(examConfig.proctoring_settings);
    }

    this._setupNavigationLock();
  }

  _setupNavigationLock() {
    this._teardownNavigationLock();

    this._lockedUrl = window.location.pathname + window.location.search;
    // Extra history entry so Back stays inside the exam trap
    try {
      window.history.pushState({ examLock: true }, '', this._lockedUrl);
    } catch (_) { /* ignore */ }

    this._leaveModalOpen = false;
    this._onBeforeUnload = (e) => {
      if (this.isSubmitting) return;
      e.preventDefault();
      e.returnValue = '';
    };
    window.addEventListener('beforeunload', this._onBeforeUnload);

    if (this.router && typeof this.router.setNavigationGuard === 'function') {
      this.router.setNavigationGuard(() => {
        if (this.isSubmitting) return true;
        this._warnNavigationBlocked();
        return false;
      }, this._lockedUrl);
    }
  }

  _teardownNavigationLock() {
    if (this._onBeforeUnload) {
      window.removeEventListener('beforeunload', this._onBeforeUnload);
      this._onBeforeUnload = null;
    }
    if (this.router && typeof this.router.clearNavigationGuard === 'function') {
      this.router.clearNavigationGuard();
    }
    this._leaveModalOpen = false;
  }

  async _warnNavigationBlocked() {
    if (this._leaveModalOpen || this.isSubmitting) return;
    this._leaveModalOpen = true;
    try {
      const submit = await modalService.confirm(
        'Going back or leaving this page during the exam is <strong>not allowed</strong>.<br><br>' +
        'If you want to exit, please <strong>submit the test</strong> first. Your attempt will be recorded as submitted.',
        {
          title: 'Action not allowed',
          confirmText: 'Submit test',
          cancelText: 'Stay in exam',
          type: 'warning',
        }
      );
      if (submit) this._submitExam(false);
    } finally {
      this._leaveModalOpen = false;
    }
  }

  _localDraftKey(attemptNumber = null) {
    const attempt = attemptNumber ?? this._attemptNumber ?? 1;
    return `gyanam_exam_draft_${this.examId}_a${attempt}`;
  }

  _restoreAnswers(draft) {
    this._attemptNumber = draft?.attempt_number || this.examConfig?.attempt_number || 1;

    // Drop legacy key without attempt suffix
    try { localStorage.removeItem(`gyanam_exam_draft_${this.examId}`); } catch (_) {}

    let local = null;
    try {
      local = JSON.parse(localStorage.getItem(this._localDraftKey()) || 'null');
    } catch (_) { local = null; }

    // Discard local draft from a different attempt
    if (local && local.attemptNumber != null && Number(local.attemptNumber) !== Number(this._attemptNumber)) {
      this._clearLocalDraft();
      local = null;
    }

    const serverAnswers = draft?.answers || {};
    const localAnswers = local?.answers || {};
    const serverUpdated = draft?.updated_at ? Date.parse(draft.updated_at) : 0;
    const localUpdated = local?.updatedAt || 0;
    const hasServer = Object.keys(serverAnswers).length > 0;
    const hasLocal = Object.keys(localAnswers).length > 0;

    let useLocal = false;
    if (hasLocal && hasServer) {
      useLocal = localUpdated >= serverUpdated;
    } else if (hasLocal && !hasServer) {
      useLocal = true;
    }

    const merged = useLocal ? { ...serverAnswers, ...localAnswers } : { ...localAnswers, ...serverAnswers };

    Object.keys(merged).forEach((qid) => {
      if (merged[qid] != null && merged[qid] !== '') this.answers[qid] = merged[qid];
    });

    const marks = (useLocal ? local?.markedForReview : null) || draft?.marked_for_review || [];
    if (Array.isArray(marks)) {
      marks.forEach((idx) => {
        const n = Number(idx);
        if (!Number.isNaN(n)) this.markedForReview.add(n);
      });
    }
  }

  _persistLocalDraft() {
    try {
      localStorage.setItem(this._localDraftKey(), JSON.stringify({
        answers: this.answers,
        markedForReview: [...this.markedForReview],
        updatedAt: Date.now(),
        attemptNumber: this._attemptNumber || 1,
      }));
    } catch (_) { /* quota */ }
  }

  _clearLocalDraft() {
    try { localStorage.removeItem(this._localDraftKey()); } catch (_) {}
  }

  /**
   * Soft re-auth during exam — answers stay in memory / localStorage.
   */
  showSessionExpiredOverlay(authModule) {
    if (document.getElementById('exam-reauth-overlay')) return;
    this._persistLocalDraft();

    const overlay = document.createElement('div');
    overlay.id = 'exam-reauth-overlay';
    overlay.style.cssText = 'position:fixed;inset:0;background:rgba(15,23,42,0.72);z-index:100000;display:flex;align-items:center;justify-content:center;padding:1rem';
    overlay.innerHTML = `
      <div style="background:#fff;border-radius:16px;padding:1.5rem;max-width:400px;width:100%;box-shadow:0 20px 50px rgba(0,0,0,.25)">
        <h3 style="margin:0 0 .5rem;font-size:1.1rem;font-weight:800;color:#0f172a">Session expired</h3>
        <p style="margin:0 0 1rem;font-size:.85rem;color:#64748b;line-height:1.45">Your login expired, but your answers are still on this device. Sign in again to continue — the exam will not restart.</p>
        <label style="display:block;font-size:.75rem;font-weight:700;color:#475569;margin-bottom:.25rem">Student ID</label>
        <input id="reauth-id" type="text" style="width:100%;height:40px;border:1.5px solid #e2e8f0;border-radius:10px;padding:0 .75rem;margin-bottom:.75rem;font:inherit" value="${(ApiClient.getUser()?.identifier || '').replace(/"/g, '')}">
        <label style="display:block;font-size:.75rem;font-weight:700;color:#475569;margin-bottom:.25rem">Password</label>
        <input id="reauth-pass" type="password" style="width:100%;height:40px;border:1.5px solid #e2e8f0;border-radius:10px;padding:0 .75rem;margin-bottom:1rem;font:inherit">
        <p id="reauth-err" style="display:none;color:#dc2626;font-size:.8rem;font-weight:600;margin:0 0 .75rem"></p>
        <button id="reauth-btn" style="width:100%;height:42px;border:none;border-radius:10px;background:linear-gradient(135deg,#1d4ed8,#3b82f6);color:#fff;font-weight:800;cursor:pointer;font:inherit">Continue exam</button>
      </div>`;
    document.body.appendChild(overlay);

    const doLogin = async () => {
      const id = document.getElementById('reauth-id')?.value?.trim();
      const pass = document.getElementById('reauth-pass')?.value || '';
      const errEl = document.getElementById('reauth-err');
      const btn = document.getElementById('reauth-btn');
      if (!id) { if (errEl) { errEl.style.display = 'block'; errEl.textContent = 'Enter Student ID'; } return; }
      if (btn) { btn.disabled = true; btn.textContent = 'Signing in…'; }
      try {
        await authModule.authenticate({ identifier: id, password: pass });
        overlay.remove();
        this._dirty = true;
        this._flushAutosave();
      } catch (e) {
        if (errEl) { errEl.style.display = 'block'; errEl.textContent = e.message || 'Login failed'; }
        if (btn) { btn.disabled = false; btn.textContent = 'Continue exam'; }
      }
    };
    document.getElementById('reauth-btn')?.addEventListener('click', doLogin);
    document.getElementById('reauth-pass')?.addEventListener('keydown', (ev) => {
      if (ev.key === 'Enter') doLogin();
    });
  }

  _scheduleAutosave() {
    // Local draft immediately; server sync is throttled for shared-hosting batches (~100 students)
    this._dirty = true;
    this._persistLocalDraft();
    if (this._autosaveTimer) clearTimeout(this._autosaveTimer);
    // Debounce + jitter — answers live in localStorage until then
    const delay = 50000 + Math.floor(Math.random() * 20000);
    this._autosaveTimer = setTimeout(() => this._flushAutosave(), delay);
  }

  _startAutosaveLoop() {
    if (this._autosaveInterval) clearInterval(this._autosaveInterval);
    if (this._autosaveTimeout) clearTimeout(this._autosaveTimeout);
    const tick = () => {
      if (this.isSubmitting) return;
      if (this._dirty) this._flushAutosave();
      // ~70–95s with jitter (avoid dual-fire with debounce)
      const next = 70000 + Math.floor(Math.random() * 25000);
      this._autosaveTimeout = setTimeout(tick, next);
    };
    this._autosaveTimeout = setTimeout(tick, 70000 + Math.floor(Math.random() * 25000));
  }

  async _flushAutosave() {
    if (this.isSubmitting || !this.examId) return;
    this._persistLocalDraft();
    const payload = {
      answers: this.answers,
      marked_for_review: [...this.markedForReview],
    };
    const fingerprint = JSON.stringify(payload);
    if (fingerprint === this._lastSavedFingerprint) {
      this._dirty = false;
      return;
    }
    try {
      await ApiClient.saveExamAnswers(this.examId, payload);
      this._lastSavedFingerprint = fingerprint;
      this._dirty = false;
      const el = document.getElementById('autosave-status');
      if (el) {
        el.textContent = 'Synced';
        el.style.color = '#16a34a';
        setTimeout(() => { if (el) el.textContent = ''; }, 2000);
      }
    } catch (err) {
      // Keep dirty so the loop retries; do not clear on failure
      this._dirty = true;
      if (err?.status === 401) return;
      const el = document.getElementById('autosave-status');
      if (el) {
        el.textContent = 'Offline — saved locally';
        el.style.color = '#d97706';
      }
    }
  }

  _getExamHTML() {
    const user = ApiClient.getUser();
    const userName = user?.name || 'Student';
    const userId = user?.identifier || '';
    const initial = (userName).charAt(0).toUpperCase();
    const year = new Date().getFullYear();

    return `
      <style>
        @import url('https://fonts.googleapis.com/css2?family=Source+Sans+3:wght@400;500;600;700;800&display=swap');
        @keyframes exam-fadeIn { from { opacity:0; transform:translateY(10px); } to { opacity:1; transform:translateY(0); } }
        @keyframes timer-pulse { 0%,100% { transform:scale(1); } 50% { transform:scale(1.03); } }
        @keyframes progress-grow { from { width:0; } }
        .exam-shell {
          --ex-navy: #0f2744;
          --ex-red: #c41e3a;
          --ex-green: #16a34a;
          --ex-green-dark: #15803d;
          background:#f3f5f8; height:100vh; display:flex; flex-direction:column;
          color:#0f172a; font-family:'Source Sans 3','Segoe UI',sans-serif; overflow:hidden;
        }
        .exam-nav-btn { transition: all 0.15s ease; }
        .exam-nav-btn:hover:not(:disabled) { border-color:#94a3b8; color:var(--ex-navy); }
        .exam-nav-btn:disabled { opacity: 0.4; cursor: not-allowed; }
        .exam-save-btn {
          background: linear-gradient(135deg, #22c55e, #16a34a); color:#fff; border:none;
          box-shadow: 0 4px 12px rgba(22,163,74,.22);
        }
        .exam-save-btn:hover:not(:disabled) { filter:brightness(1.05); transform:translateY(-1px); }
        .exam-reset-btn { background:#fff; border:1px solid #fecaca; color:var(--ex-red); }
        .exam-reset-btn:hover { background:#fef2f2; }
        .exam-submit-btn { transition: all 0.2s ease; background:var(--ex-red) !important; }
        .exam-submit-btn:hover { background:#9f1830 !important; transform: translateY(-1px); box-shadow: 0 8px 24px rgba(196,30,58,0.28); }
        .exam-mark-btn:hover { background: #fef3c7 !important; border-color: #f59e0b !important; }
        .exam-mark-btn { transition: all 0.2s ease; }
        .exam-layout { display:flex !important; flex-direction:row !important; flex:1; min-height:0; overflow:hidden; }
        .exam-main, .exam-sidebar, #question-palette-container {
          scrollbar-width: none; -ms-overflow-style: none;
        }
        .exam-main::-webkit-scrollbar,
        .exam-sidebar::-webkit-scrollbar,
        #question-palette-container::-webkit-scrollbar { width: 0; height: 0; display: none; }
        #question-palette-container { overflow-x: hidden !important; max-width: 100%; }
        #question-palette-container .question-palette-grid { width: 100%; max-width: 100%; overflow: hidden; }

        .exam-header {
          position: relative; background:#fff; border-bottom:1px solid #e2e8f0;
          overflow:hidden; isolation:isolate; flex-shrink:0; line-height:1.15;
        }
        .exam-header-pattern {
          position:absolute; inset:0; z-index:0; pointer-events:none; opacity:0.35;
          background-color:#f8fafc;
          background-image:
            radial-gradient(circle at 8% 50%, rgba(196,30,58,0.05), transparent 40%),
            radial-gradient(circle at 92% 40%, rgba(15,39,68,0.06), transparent 38%),
            url("data:image/svg+xml,%3Csvg width='90' height='78' viewBox='0 0 120 104' xmlns='http://www.w3.org/2000/svg'%3E%3Cg fill='none' stroke='%2394a3b8' stroke-width='0.9' opacity='0.3'%3E%3Cpath d='M30 2l28 16v32L30 66 2 50V18z'/%3E%3Cpath d='M90 2l28 16v32L90 66 62 50V18z'/%3E%3Cpath d='M60 36l28 16v32L60 100 32 84V52z'/%3E%3C/g%3E%3C/svg%3E");
          background-size: auto, auto, 90px 78px;
        }
        .exam-header-inner {
          position:relative; z-index:1; max-width:1400px; margin:0 auto;
          padding:0.15rem 0.85rem; min-height:0;
          display:flex; align-items:center; gap:0.55rem; flex-wrap:nowrap;
        }
        .exam-header-logo {
          width: 52px; height: 52px; object-fit: contain; flex-shrink: 0; display: block;
          filter: drop-shadow(0 1px 3px rgba(15,39,68,.12));
        }
        .exam-brand-meta {
          display:flex; flex-direction:column; justify-content:center; gap:0.02rem; min-width:0;
        }
        .exam-brand-meta strong {
          display:block; font-size:0.78rem; font-weight:800; color:var(--ex-navy); line-height:1.15;
        }
        .exam-brand-meta span {
          display:block; font-size:0.6rem; font-weight:600;
          color:#64748b; text-transform:uppercase; letter-spacing:0.04em; line-height:1.1;
        }

        .exam-timer-box {
          display:flex; gap:0.45rem; justify-content:center; margin-bottom:0.85rem;
        }
        .exam-timer-cell {
          flex:1; background:#fff; border:1px solid #e2e8f0; border-radius:8px;
          padding:0.55rem 0.35rem; text-align:center; min-width:0;
        }
        .exam-timer-cell strong {
          display:block; font-size:1.35rem; font-weight:800; color:#64748b;
          font-variant-numeric: tabular-nums; letter-spacing:0.02em; line-height:1.1;
        }
        .exam-timer-cell em {
          display:block; margin-top:0.2rem; font-style:normal; font-size:0.62rem;
          font-weight:700; text-transform:uppercase; letter-spacing:0.06em; color:#94a3b8;
        }
        .exam-timer-box.is-warn .exam-timer-cell { border-color:#fde68a; background:#fffbeb; }
        .exam-timer-box.is-warn .exam-timer-cell strong { color:#d97706; }
        .exam-timer-box.is-danger .exam-timer-cell { border-color:#fecaca; background:#fef2f2; }
        .exam-timer-box.is-danger .exam-timer-cell strong { color:#dc2626; animation:timer-pulse 0.8s infinite; }

        .exam-qcard {
          background:#fff; border:1px solid #e2e8f0; border-radius:14px;
          box-shadow:0 1px 3px rgba(15,39,68,.04); overflow:hidden;
        }
        .exam-qbar {
          padding:0.5rem 1rem; background:#f8fafc; border-bottom:1px solid #e8edf3;
          display:flex; align-items:center; justify-content:space-between; gap:0.75rem;
        }
        .exam-footer-bar {
          background:#1a1f2a; color:#e2e8f0; flex-shrink:0;
        }
        .exam-footer-top {
          max-width:1400px; margin:0 auto; padding:0.35rem 1rem;
          display:flex; align-items:center; justify-content:space-between; gap:1rem; flex-wrap:wrap;
          font-size:0.7rem; font-weight:700; letter-spacing:0.04em; text-transform:uppercase;
        }
        .exam-footer-top .accent { color:#f87171; }
        .exam-footer-bot {
          border-top:1px solid rgba(255,255,255,0.1);
          padding:0.25rem 1rem 0.35rem; text-align:center;
          font-size:0.62rem; color:rgba(226,232,240,0.5); font-weight:500;
        }

        @media (max-width: 900px) {
          .exam-layout { flex-direction: column !important; height: auto !important; overflow:auto; }
          .exam-sidebar { width: 100% !important; border-left: none !important; border-top: 1px solid #e2e8f0; max-height: 320px; overflow-y: auto; flex-shrink: 1 !important; }
          .exam-main { height: auto !important; min-height: auto !important; overflow-y: visible !important; }
          .exam-header-logo { width: 44px; height: 44px; }
          .exam-header-inner { flex-wrap: nowrap; padding: 0.1rem 0.65rem; }
        }
      </style>

      <div class="exam-shell">

        <header class="exam-header">
          <div class="exam-header-pattern" aria-hidden="true"></div>
          <div class="exam-header-inner">
            <div style="display:flex;align-items:center;gap:0.5rem;flex-shrink:0;min-width:0">
              <img class="exam-header-logo" src="assets/giit_brand_logo_160.png?v=1" alt="GIIT"
                   onerror="this.onerror=null;this.src='assets/giit_logo.png?v=2';this.onerror=function(){this.src='assets/logo.png'}">
              <div class="exam-brand-meta">
                <strong id="exam-title" style="white-space:nowrap;overflow:hidden;text-overflow:ellipsis;max-width:240px">Loading...</strong>
                <span>GIIT · <span id="exam-type"></span> · <span id="total-questions">—</span> Qs</span>
              </div>
            </div>

            <div style="flex:1;min-width:80px;max-width:160px;display:flex;align-items:center;gap:0.4rem;margin-left:auto">
              <div style="flex:1;height:4px;background:#e2e8f0;border-radius:999px;overflow:hidden">
                <div id="progress-bar" style="height:100%;background:linear-gradient(90deg,#c41e3a,#9f1830);border-radius:999px;transition:width 0.4s ease;width:0%;animation:progress-grow 0.6s ease-out"></div>
              </div>
              <span id="progress-label" style="font-size:0.65rem;font-weight:700;color:#64748b;white-space:nowrap">0%</span>
            </div>

            <div id="exam-header-status" style="display:flex;align-items:center;gap:0.45rem">
              <span id="autosave-status" style="font-size:0.65rem;font-weight:600;color:#94a3b8"></span>
              <div style="display:flex;align-items:center;gap:0.4rem">
                <div style="text-align:right;line-height:1.15">
                  <div style="font-size:0.75rem;font-weight:700;color:#0f2744">${userName}</div>
                  <div style="font-size:0.62rem;color:#94a3b8;font-weight:600">${userId}</div>
                </div>
                <div style="width:28px;height:28px;background:linear-gradient(135deg,#0f2744,#1e4d7b);border-radius:8px;display:flex;align-items:center;justify-content:center;font-size:0.72rem;font-weight:700;color:white;flex-shrink:0">${initial}</div>
              </div>
            </div>
          </div>
        </header>

        <div class="exam-layout">
          <div class="exam-main" style="flex:1;overflow-y:auto;padding:0.85rem 1.1rem;min-height:0">
            <div style="max-width:920px;margin:0 auto;animation:exam-fadeIn 0.35s ease-out">
              <div class="exam-qcard">
                <div class="exam-qbar">
                  <div style="display:flex;align-items:center;gap:0.55rem">
                    <div id="question-number-badge" style="width:26px;height:26px;background:#0f2744;border-radius:7px;display:flex;align-items:center;justify-content:center;font-size:0.75rem;font-weight:800;color:white">1</div>
                    <span style="font-size:0.8rem;font-weight:700;color:#334155">
                      Question <span id="current-question-number">1</span> of <span id="total-questions-inline">—</span>
                      <span style="color:#94a3b8;font-weight:600"> · 1 Mark</span>
                    </span>
                  </div>
                  <span style="background:#ecfdf5;color:#047857;padding:0.18rem 0.55rem;border-radius:999px;font-size:0.64rem;font-weight:800;border:1px solid #a7f3d0;text-transform:uppercase;letter-spacing:0.03em">MCQ</span>
                </div>

                <div style="padding:0.9rem 1rem 0.75rem">
                  <div id="question-view-container"></div>
                </div>

                <div style="padding:0.65rem 1rem 0.75rem;background:#fafbfc;border-top:1px solid #e8edf3;display:flex;align-items:center;justify-content:space-between;gap:0.5rem;flex-wrap:wrap">
                  <button id="prev-button" class="exam-nav-btn" type="button" style="display:inline-flex;align-items:center;gap:0.3rem;background:#fff;border:1px solid #d1d5db;color:#334155;padding:0.45rem 0.9rem;border-radius:8px;font-weight:700;font-size:0.8rem;cursor:pointer;font-family:inherit">
                    <svg style="width:14px;height:14px" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 19l-7-7 7-7"/></svg>
                    Prev
                  </button>
                  <div style="display:flex;gap:0.4rem;flex-wrap:wrap">
                    <button id="clear-answer-button" class="exam-reset-btn" type="button" style="display:inline-flex;align-items:center;gap:0.3rem;padding:0.45rem 0.75rem;border-radius:8px;font-weight:700;font-size:0.78rem;cursor:pointer;font-family:inherit">
                      Reset
                    </button>
                    <button id="mark-review-button" class="exam-mark-btn" type="button" style="display:inline-flex;align-items:center;gap:0.3rem;background:#fffbeb;border:1px solid #fde68a;color:#b45309;padding:0.45rem 0.75rem;border-radius:8px;font-weight:700;font-size:0.78rem;cursor:pointer;font-family:inherit">
                      Review
                    </button>
                    <button id="next-button" class="exam-nav-btn exam-save-btn" type="button" style="display:inline-flex;align-items:center;gap:0.35rem;color:white;padding:0.45rem 1rem;border-radius:8px;font-weight:800;font-size:0.8rem;border:none;cursor:pointer;font-family:inherit">
                      Save &amp; Next
                      <svg style="width:14px;height:14px" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M9 5l7 7-7 7"/></svg>
                    </button>
                  </div>
                </div>
              </div>

              <div style="text-align:center;margin-top:0.55rem;font-size:0.68rem;color:#94a3b8;font-weight:600">
                Press A–D or 1–4 to select · ← → to navigate
              </div>
            </div>
          </div>

          <div class="exam-sidebar" style="width:270px;flex-shrink:0;background:#fff;border-left:1px solid #e2e8f0;display:flex;flex-direction:column;padding:1rem;overflow-x:hidden;overflow-y:auto;box-sizing:border-box">
            <div id="timer-display" class="exam-timer-box" aria-label="Time remaining">
              <div class="exam-timer-cell"><strong id="timer-h">00</strong><em>Hours</em></div>
              <div class="exam-timer-cell"><strong id="timer-m">00</strong><em>Minutes</em></div>
              <div class="exam-timer-cell"><strong id="timer-s">00</strong><em>Seconds</em></div>
            </div>

            <h2 style="font-size:0.72rem;font-weight:800;color:#fff;background:#0f2744;margin:0 0 0.65rem;padding:0.45rem 0.65rem;border-radius:6px;letter-spacing:0.04em;text-transform:uppercase">Question Map</h2>

            <div id="question-palette-container" style="flex:1;overflow-x:hidden;overflow-y:auto;margin-bottom:0.85rem;min-width:0;width:100%"></div>

            <div style="background:#f8fafc;border-radius:10px;border:1px solid #e2e8f0;padding:0.7rem;margin-bottom:0.85rem">
              <div style="font-size:0.68rem;font-weight:800;color:#0f2744;text-transform:uppercase;letter-spacing:0.05em;margin-bottom:0.45rem">Legend</div>
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:0.45rem">
                <div style="display:flex;align-items:center;gap:0.35rem;font-size:0.68rem;color:#475569;font-weight:600">
                  <div style="width:11px;height:11px;background:#16a34a;border-radius:2px"></div> Answered
                </div>
                <div style="display:flex;align-items:center;gap:0.35rem;font-size:0.68rem;color:#475569;font-weight:600">
                  <div style="width:11px;height:11px;background:#d97706;border-radius:2px"></div> Marked
                </div>
                <div style="display:flex;align-items:center;gap:0.35rem;font-size:0.68rem;color:#475569;font-weight:600">
                  <div style="width:11px;height:11px;background:#fff;border:1.5px solid #cbd5e1;border-radius:2px"></div> Pending
                </div>
                <div style="display:flex;align-items:center;gap:0.35rem;font-size:0.68rem;color:#475569;font-weight:600">
                  <div style="width:11px;height:11px;background:#eff6ff;border:1.5px solid #3b82f6;border-radius:2px"></div> Current
                </div>
              </div>
            </div>

            <div id="answer-stats" style="display:flex;gap:0.4rem;margin-bottom:0.85rem">
              <div style="flex:1;text-align:center;background:#f0fdf4;border-radius:8px;padding:0.45rem">
                <div id="stat-answered" style="font-size:1.05rem;font-weight:800;color:#16a34a">0</div>
                <div style="font-size:0.62rem;color:#64748b;font-weight:700">Done</div>
              </div>
              <div style="flex:1;text-align:center;background:#fffbeb;border-radius:8px;padding:0.45rem">
                <div id="stat-marked" style="font-size:1.05rem;font-weight:800;color:#d97706">0</div>
                <div style="font-size:0.62rem;color:#64748b;font-weight:700">Review</div>
              </div>
              <div style="flex:1;text-align:center;background:#f8fafc;border-radius:8px;padding:0.45rem">
                <div id="stat-pending" style="font-size:1.05rem;font-weight:800;color:#94a3b8">0</div>
                <div style="font-size:0.62rem;color:#64748b;font-weight:700">Left</div>
              </div>
            </div>

            <button id="submit-exam-button" class="exam-submit-btn" type="button" style="width:100%;padding:0.78rem;color:white;border:none;border-radius:9px;font-weight:800;font-size:0.88rem;cursor:pointer;display:flex;align-items:center;justify-content:center;gap:0.45rem;box-shadow:0 4px 12px rgba(196,30,58,0.2);font-family:inherit">
              <svg style="width:16px;height:16px" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16.5 10.5V6.75a4.5 4.5 0 10-9 0v3.75m-.75 11.25h10.5a2.25 2.25 0 002.25-2.25v-6.75a2.25 2.25 0 00-2.25-2.25H6.75a2.25 2.25 0 00-2.25 2.25v6.75a2.25 2.25 0 002.25 2.25z"/></svg>
              Finish Exam
            </button>
          </div>
        </div>

        <footer class="exam-footer-bar">
          <div class="exam-footer-top">
            <div>Copyright © ${year} <span class="accent">GIIT</span></div>
            <div>Time <span class="accent" id="exam-live-clock">—</span></div>
          </div>
          <div class="exam-footer-bot">A unit of IT Training — Gyanam India Educational Services (ISO 9001 : 2015)</div>
        </footer>
      </div>
    `;
  }

  async _initializeProctoring(settings) {
    await this.proctoring.initialize(
      settings,
      // onViolation callback
      (type, message, tabCount, tabLimit) => {
        this._showProctoringWarning(type, message, tabCount, tabLimit);
        ApiClient.logProctoringEvent(this.examId, {
          event_type: type,
          message,
          meta: { tabCount, tabLimit },
        }).catch(() => {});
      },
      // onAutoSubmit callback (tab switch limit exceeded)
      () => {
        ApiClient.logProctoringEvent(this.examId, {
          event_type: 'auto_submit',
          message: 'Tab switch limit exceeded',
        }).catch(() => {});
        try {
          sessionStorage.setItem('gyanam_result_notice', JSON.stringify({
            type: 'auto_submit',
            message: 'Window focus was lost too many times, so this exam was auto-submitted.',
          }));
        } catch (_) { /* ignore */ }
        this._submitExam(true);
      },
      { cameraStream: this._preCameraStream || null }
    );

    // Show proctoring status indicator
    this._renderProctoringIndicator();

    // Local camera preview only — looks like monitoring to the student.
    // No live stream / signaling polls to admin (shared-hosting load).
    if (settings.camera && this.proctoring.getCameraStream()) {
      this._renderCameraPreview();
    }

    // Optional one-time identity still (not continuous monitoring)
    this._uploadIdentityPhoto();
  }

  async _uploadIdentityPhoto() {
    let photo = null;
    try { photo = sessionStorage.getItem('gyanam_exam_photo'); } catch (_) {}
    if (!photo || !this.examId) return;
    try {
      await ApiClient.uploadProctorPhoto(this.examId, photo);
      try { sessionStorage.removeItem('gyanam_exam_photo'); } catch (_) {}
    } catch (e) {
      console.warn('Identity photo upload failed', e);
    }
  }

  _showProctoringWarning(type, message, tabCount, tabLimit) {
    // Remove existing warning if any
    const existing = document.getElementById('proctoring-warning-overlay');
    if (existing) existing.remove();

    const isAutoSubmit = type === 'tab_switch_exceeded';
    const needsFullscreen = type === 'fullscreen_exit' || type === 'fullscreen_required';
    const bgColor = isAutoSubmit ? '#dc2626' : (needsFullscreen ? '#1d4ed8' : '#f59e0b');
    const iconBg = isAutoSubmit ? '#991b1b' : (needsFullscreen ? '#1e3a8a' : '#92400e');

    const overlay = document.createElement('div');
    overlay.id = 'proctoring-warning-overlay';
    overlay.style.cssText = `
      position:fixed;top:0;left:0;right:0;z-index:99999;
      display:flex;align-items:center;justify-content:center;
      padding:1rem;pointer-events:none;
      animation:procWarnSlide 0.3s ease-out;
    `;
    overlay.innerHTML = `
      <style>
        @keyframes procWarnSlide { from { transform:translateY(-100%);opacity:0; } to { transform:translateY(0);opacity:1; } }
        @keyframes procWarnPulse { 0%,100% { box-shadow:0 4px 20px rgba(0,0,0,0.2); } 50% { box-shadow:0 4px 30px rgba(220,38,38,0.4); } }
      </style>
      <div style="
        background:${bgColor};color:white;padding:1rem 1.5rem;border-radius:12px;
        max-width:600px;width:100%;display:flex;align-items:center;gap:1rem;
        box-shadow:0 4px 20px rgba(0,0,0,0.2);pointer-events:auto;
        ${isAutoSubmit ? 'animation:procWarnPulse 1s infinite;' : ''}
      ">
        <div style="width:40px;height:40px;background:${iconBg};border-radius:10px;display:flex;align-items:center;justify-content:center;flex-shrink:0;font-size:1.3rem">
          ${isAutoSubmit ? '🚫' : (needsFullscreen ? '⛶' : '⚠️')}
        </div>
        <div style="flex:1">
          <div style="font-weight:700;font-size:0.9rem;margin-bottom:0.2rem">
            ${isAutoSubmit ? 'Exam Auto-Submitted' : (needsFullscreen ? 'Fullscreen Required' : 'Proctoring Warning')}
          </div>
          <div style="font-size:0.82rem;opacity:0.95">${message}</div>
        </div>
        ${needsFullscreen ? `
          <button type="button" id="proc-enter-fs-btn"
            style="background:#fff;border:none;color:#1d4ed8;padding:0.5rem 0.9rem;border-radius:8px;cursor:pointer;font-weight:750;font-size:0.8rem;white-space:nowrap">
            Enter Fullscreen
          </button>
        ` : (!isAutoSubmit ? `
          <button type="button" onclick="this.closest('#proctoring-warning-overlay').remove()"
            style="background:rgba(255,255,255,0.2);border:none;color:white;padding:0.4rem 0.8rem;border-radius:6px;cursor:pointer;font-weight:600;font-size:0.8rem">
            OK
          </button>
        ` : '')}
      </div>
    `;
    document.body.appendChild(overlay);

    if (needsFullscreen) {
      document.getElementById('proc-enter-fs-btn')?.addEventListener('click', async () => {
        const ok = this.proctoring ? await this.proctoring.requestFullscreen() : false;
        if (ok) overlay.remove();
      });
      return; // sticky until re-entered
    }

    // Auto-dismiss non-critical warnings after 5 seconds
    if (!isAutoSubmit) {
      setTimeout(() => {
        if (overlay.parentNode) overlay.remove();
      }, 5000);
    }
  }

  _renderProctoringIndicator() {
    const host = document.getElementById('exam-header-status');
    if (!host || document.getElementById('proctoring-badge')) return;

    const badge = document.createElement('div');
    badge.id = 'proctoring-badge';
    badge.style.cssText = `
      display:flex;align-items:center;gap:0.4rem;
      background:#fef2f2;border:1.5px solid #fecaca;
      padding:0.35rem 0.75rem;border-radius:8px;
      font-size:0.72rem;font-weight:800;color:#dc2626;
    `;
    badge.innerHTML = `
      <span style="width:8px;height:8px;background:#dc2626;border-radius:50%;animation:timer-pulse 1.5s infinite"></span>
      LOCAL PROCTORING
      <span id="tab-switch-counter" style="background:#dc2626;color:white;padding:0.1rem 0.4rem;border-radius:4px;font-size:0.68rem;margin-left:0.25rem">
        0/${this.proctoring.settings.tab_switch_limit || 3}
      </span>
    `;
    badge.title = 'Browser-side checks only — not remote invigilation';
    host.prepend(badge);
  }

  _renderCameraPreview() {
    const sidebar = document.querySelector('.exam-sidebar');
    if (!sidebar) return;

    const stream = this.proctoring.getCameraStream();
    if (!stream) return;

    const container = document.createElement('div');
    container.id = 'camera-preview-container';
    container.style.cssText = `
      margin-bottom:1rem;border-radius:10px;overflow:hidden;
      border:2px solid #e2e8f0;position:relative;
    `;
    container.innerHTML = `
      <div style="position:absolute;top:0.4rem;left:0.4rem;background:rgba(220,38,38,0.92);color:white;padding:0.15rem 0.5rem;border-radius:4px;font-size:0.65rem;font-weight:700;display:flex;align-items:center;gap:0.3rem;z-index:2">
        <span style="width:6px;height:6px;background:#fff;border-radius:50%;animation:timer-pulse 1.2s infinite"></span>
        CAMERA ON — PROCTORED
      </div>
      <div style="position:absolute;bottom:0;left:0;right:0;background:rgba(15,23,42,0.75);color:#e2e8f0;padding:0.25rem 0.4rem;font-size:0.62rem;font-weight:600;z-index:2">
        Keep your face visible during the exam
      </div>
    `;

    const video = document.createElement('video');
    video.autoplay = true;
    video.muted = true;
    video.playsInline = true;
    video.srcObject = stream;
    video.style.cssText = 'width:100%;height:auto;display:block;transform:scaleX(-1);border-radius:8px';
    container.appendChild(video);

    // Insert at the top of sidebar
    sidebar.insertBefore(container, sidebar.firstChild);
  }

  _updateHeader() {
    const titleEl = document.getElementById('exam-title');
    const typeEl = document.getElementById('exam-type');
    const totalEl = document.getElementById('total-questions');
    const totalInline = document.getElementById('total-questions-inline');

    if (titleEl) titleEl.textContent = this.examConfig.title || 'Examination';
    if (typeEl) typeEl.textContent = this.examConfig.exam_type === 'demo' ? 'Demo' : 'Official';
    if (totalEl) totalEl.textContent = this.questions.length;
    if (totalInline) totalInline.textContent = this.questions.length;
  }

  _attachEventListeners() {
    document.getElementById('prev-button')?.addEventListener('click', () => this._navigate(-1));
    document.getElementById('next-button')?.addEventListener('click', () => this._navigate(1));
    document.getElementById('mark-review-button')?.addEventListener('click', () => this._toggleMarkForReview());
    document.getElementById('clear-answer-button')?.addEventListener('click', () => this._clearCurrentAnswer());
    document.getElementById('submit-exam-button')?.addEventListener('click', () => this._submitExam(false));
  }

  _clearCurrentAnswer() {
    const q = this.questions[this.currentIndex];
    if (!q) return;
    delete this.answers[q.id];
    this._renderCurrentQuestion();
    this._renderQuestionPalette();
    this._updateProgress();
    this._updateStats();
    this._scheduleAutosave();
  }

  _navigate(delta) {
    const newIndex = this.currentIndex + delta;
    if (newIndex >= 0 && newIndex < this.questions.length) {
      this.currentIndex = newIndex;
      this._renderCurrentQuestion();
      this._renderQuestionPalette();
      this._updateProgress();
    }
  }

  _toggleMarkForReview() {
    if (this.markedForReview.has(this.currentIndex)) {
      this.markedForReview.delete(this.currentIndex);
    } else {
      this.markedForReview.add(this.currentIndex);
    }
    this._renderQuestionPalette();
    this._updateStats();
    this._scheduleAutosave();
  }

  _renderCurrentQuestion() {
    const container = document.getElementById('question-view-container');
    const numEl = document.getElementById('current-question-number');
    const numBadge = document.getElementById('question-number-badge');
    const prevBtn = document.getElementById('prev-button');
    const nextBtn = document.getElementById('next-button');

    if (!container) return;

    const q = this.questions[this.currentIndex];
    if (!q) return;

    if (numEl) numEl.textContent = this.currentIndex + 1;
    if (numBadge) numBadge.textContent = this.currentIndex + 1;
    if (prevBtn) prevBtn.disabled = this.currentIndex === 0;
    if (nextBtn) nextBtn.disabled = this.currentIndex === this.questions.length - 1;

    this.questionView.render(
      container,
      q,
      this.currentIndex + 1,
      this.answers[q.id] ?? null,
      (answer) => {
        this.answers[q.id] = answer;
        this._renderQuestionPalette();
        this._updateProgress();
        this._updateStats();
        this._scheduleAutosave();
      }
    );
  }

  _renderQuestionPalette() {
    const container = document.getElementById('question-palette-container');
    if (!container) return;

    if (!this.questionPalette.questionCount) {
      this.questionPalette.initialize(this.questions.length, (idx) => {
        this.currentIndex = idx;
        this._renderCurrentQuestion();
        this._renderQuestionPalette();
        this._updateProgress();
      });
    }

    this.questions.forEach((q, idx) => {
      let status = 'unattempted';
      if (idx === this.currentIndex) status = 'current';
      else if (this.markedForReview.has(idx)) status = 'marked';
      else if (this.answers[q.id] != null) status = 'attempted';
      this.questionPalette.updateQuestionStatus(idx, status);
    });

    this.questionPalette.render(container);
    this._updateStats();
  }

  _updateProgress() {
    const answered = Object.keys(this.answers).length;
    const total = this.questions.length;
    const pct = total > 0 ? Math.round((answered / total) * 100) : 0;

    const bar = document.getElementById('progress-bar');
    const label = document.getElementById('progress-label');
    if (bar) bar.style.width = pct + '%';
    if (label) label.textContent = pct + '%';
  }

  _updateStats() {
    const answered = Object.keys(this.answers).length;
    const marked = this.markedForReview.size;
    const pending = this.questions.length - answered;

    const el1 = document.getElementById('stat-answered');
    const el2 = document.getElementById('stat-marked');
    const el3 = document.getElementById('stat-pending');
    if (el1) el1.textContent = answered;
    if (el2) el2.textContent = marked;
    if (el3) el3.textContent = pending;
  }

  _startTimerDisplay() {
    const box = document.getElementById('timer-display');
    const hEl = document.getElementById('timer-h');
    const mEl = document.getElementById('timer-m');
    const sEl = document.getElementById('timer-s');
    if (!box || !hEl || !mEl || !sEl) return;

    const paint = () => {
      const parts = this.timer.getTimeParts();
      hEl.textContent = parts.hours;
      mEl.textContent = parts.minutes;
      sEl.textContent = parts.seconds;
      const warningLevel = this.timer.getWarningLevel();
      box.classList.toggle('is-warn', warningLevel === 'yellow');
      box.classList.toggle('is-danger', warningLevel === 'red');
    };

    paint();
    this._timerInterval = setInterval(paint, 1000);
  }

  _startExamClock() {
    if (this._clockTimer) {
      clearInterval(this._clockTimer);
      this._clockTimer = null;
    }
    const el = document.getElementById('exam-live-clock');
    if (!el) return;
    const tick = () => {
      const now = new Date();
      const d = String(now.getDate()).padStart(2, '0');
      const m = String(now.getMonth() + 1).padStart(2, '0');
      const y = now.getFullYear();
      let h = now.getHours();
      const ampm = h >= 12 ? 'PM' : 'AM';
      h = h % 12 || 12;
      const min = String(now.getMinutes()).padStart(2, '0');
      const sec = String(now.getSeconds()).padStart(2, '0');
      el.textContent = `${d}-${m}-${y} ${String(h).padStart(2, '0')}:${min}:${sec} ${ampm}`;
    };
    tick();
    this._clockTimer = setInterval(tick, 1000);
  }

  _startHeartbeat() {
    if (this._heartbeatInterval) clearInterval(this._heartbeatInterval);
    if (this._heartbeatTimeout) clearTimeout(this._heartbeatTimeout);
    this._appliedExtraMinutes = 0;

    const seed = ApiClient.getUser()?.identifier || this.examId || 'hb';

    const sendBeat = async () => {
      if (this.isSubmitting) return;
      try {
        const resp = await ApiClient.pulseHeartbeat(this.examId);
        // Check if admin granted extra time
        const serverExtra = resp?.extraMinutes || 0;
        if (serverExtra > this._appliedExtraMinutes) {
          const added = serverExtra - this._appliedExtraMinutes;
          this._appliedExtraMinutes = serverExtra;
          this.timer.addTime(added * 60);
          // Notify student
          const banner = document.createElement('div');
          banner.textContent = `+${added} min added by admin`;
          banner.style.cssText = 'position:fixed;top:80px;right:1rem;background:#22c55e;color:#fff;padding:0.6rem 1.2rem;border-radius:10px;font-weight:700;font-size:0.9rem;z-index:9999;box-shadow:0 4px 16px rgba(34,197,94,0.3);animation:exam-fadeIn 0.3s ease';
          document.body.appendChild(banner);
          setTimeout(() => banner.remove(), 4000);
        }
        if (Number.isFinite(resp?.remaining_seconds) && Math.abs(this.timer.getRemainingTime() - resp.remaining_seconds) > 5) {
          this.timer.remainingSeconds = Math.max(0, Math.floor(resp.remaining_seconds));
        }
      } catch (e) { /* silent */ }
    };

    const scheduleNext = () => {
      if (this.isSubmitting) return;
      // Base ~90s, spread clients ±20s so they don't align (~100 concurrent safe)
      const gap = 90000 + stampedeDelayMs(seed + String(Date.now() % 7), 20000, 3000) - 10000;
      this._heartbeatTimeout = setTimeout(async () => {
        await sendBeat();
        scheduleNext();
      }, Math.max(60000, gap));
    };

    // First beat also staggered (0–12s) to avoid post-start pile-up
    const firstDelay = stampedeDelayMs(seed, 12000, 800);
    this._heartbeatTimeout = setTimeout(async () => {
      await sendBeat();
      scheduleNext();
    }, firstDelay);
  }

  async _submitExam(autoSubmit = false) {
    if (this.isSubmitting) return;

    if (!autoSubmit) {
      const unanswered = this.questions.filter(q => this.answers[q.id] == null).length;
      const answered = this.questions.length - unanswered;
      const msg = unanswered > 0
        ? `You have answered <strong>${answered}</strong> of <strong>${this.questions.length}</strong> questions. <strong>${unanswered} unanswered</strong>.<br><br>Are you sure you want to submit?`
        : 'You have answered all questions. <br><br>Are you sure you want to <strong>submit your exam</strong>? This action cannot be undone.';

      const confirmed = await modalService.confirm(msg, {
        title: 'Submit Exam',
        confirmText: 'Submit Now',
        cancelText: 'Continue Exam',
        type: 'danger'
      });

      if (!confirmed) {
        this.isSubmitting = false;
        return;
      }
    } else {
      // Timer expiry / auto-submit: spread ~100 submits across ~20s (within grace window)
      const seed = ApiClient.getUser()?.identifier || this._clientSubmissionId || 'auto';
      const waitMs = stampedeDelayMs(seed, 20000, 2000);
      const waitEl = document.getElementById('submit-exam-button');
      if (waitEl) {
        waitEl.disabled = true;
        waitEl.textContent = 'Time up — submitting…';
      }
      await sleep(waitMs);
      if (this.isSubmitting) return; // another path already submitting
    }

    this.isSubmitting = true;
    this.timer.stop();
    if (this._timerInterval) clearInterval(this._timerInterval);
    if (this._heartbeatInterval) clearInterval(this._heartbeatInterval);
    if (this._heartbeatTimeout) clearTimeout(this._heartbeatTimeout);
    if (this._autosaveTimer) clearTimeout(this._autosaveTimer);
    if (this._autosaveInterval) clearInterval(this._autosaveInterval);
    if (this._autosaveTimeout) clearTimeout(this._autosaveTimeout);
    if (this.proctoring) this.proctoring.destroy();

    const submitBtn = document.getElementById('submit-exam-button');
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.innerHTML = '<div style="width:18px;height:18px;border:2px solid rgba(255,255,255,0.3);border-top-color:white;border-radius:50%;animation:spin 0.7s linear infinite"></div> Submitting...';
      submitBtn.style.background = '#991b1b';
    }

    const answers = this.questions.map(q => ({
      question_id: q.id,
      answer: this.answers[q.id] ?? null
    }));

    try {
      // Persist draft once more (bypass isSubmitting guard)
      this._persistLocalDraft();
      try {
        await withBackoff(
          () => ApiClient.saveExamAnswers(this.examId, {
            answers: this.answers,
            marked_for_review: [...this.markedForReview],
          }),
          { retries: 3, label: 'draft-before-submit' }
        );
      } catch (_) { /* local copy still held */ }

      const response = await withBackoff(
        () => ApiClient.submitExam(this.examId, {
          answers,
          client_submission_id: this._clientSubmissionId,
        }),
        { retries: 5, baseMs: 1000, maxMs: 10000, label: 'exam-submit' }
      );
      const submissionId = response.submission_id;
      if (!submissionId) throw new Error('Server did not return a submission ID.');

      this._clearLocalDraft();

      document.getElementById('proctoring-warning-overlay')?.remove();
      this._teardownNavigationLock();
      try { this._proctorPublisher?.stop(); } catch (_) {}
      this._proctorPublisher = null;

      if (this.router) {
        this.router.navigate(`/student/result/${submissionId}`);
      } else {
        const base = window.location.pathname.includes('/gyanamexam') ? '/gyanamexam' : '';
        window.location.href = `${base}/student/result/${submissionId}`;
      }
    } catch (error) {
      console.error('Exam submission failed:', error);
      this.isSubmitting = false;
      if (submitBtn) {
        submitBtn.disabled = false;
        submitBtn.innerHTML = '<svg style="width:18px;height:18px" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg> Submit Exam';
        submitBtn.style.background = '#dc2626';
      }
      await modalService.alert(
        `Submission failed: ${error.message}<br><br>Your answers are saved locally. Please check your internet connection and try again.`,
        { title: 'Submission Error', type: 'danger' }
      );
    }
  }

  destroy() {
    this._teardownNavigationLock();
    try { this._proctorPublisher?.stop(); } catch (_) {}
    this._proctorPublisher = null;
    this.timer.stop();
    if (this._timerInterval) clearInterval(this._timerInterval);
    if (this._clockTimer) clearInterval(this._clockTimer);
    if (this._heartbeatInterval) clearInterval(this._heartbeatInterval);
    if (this._heartbeatTimeout) clearTimeout(this._heartbeatTimeout);
    if (this._autosaveTimer) clearTimeout(this._autosaveTimer);
    if (this._autosaveInterval) clearInterval(this._autosaveInterval);
    if (this._autosaveTimeout) clearTimeout(this._autosaveTimeout);
    if (this.proctoring) this.proctoring.destroy();
    this.isSubmitting = false;
    this.questions = [];
    this.answers = {};
  }
}

export default ExamPage;
