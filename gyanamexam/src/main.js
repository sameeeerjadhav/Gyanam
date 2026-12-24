/**
 * Main Application Entry Point - Gyanam Online Examination Portal
 *
 * Fixes:
 * - Single shared AuthenticationModule instance
 * - Exam route correctly fetches questions from API before launching ExamPage
 * - /student/result/:id route registered and renders result screen
 * - All routes guarded
 */

import router from './services/Router.js';
import { getAuthModule } from './services/AuthenticationModule.js';
import LoginPage from './pages/LoginPage.js?v=9';
import { StudentDashboard } from './pages/StudentDashboard.js?v=21';
import ExamPage from './pages/ExamPage.js?v=21';
import PreExamGate from './pages/PreExamGate.js?v=9';
import ApiClient from './services/APIClient.js?v=15';

// Single shared auth module
const authModule = getAuthModule();

let loginPage = null;
let studentDashboard = null;
let examPage = null;
let preExamGate = null;

/** Destroy the currently active page component before routing to a new one */
function destroyCurrentPage() {
  if (loginPage && typeof loginPage.destroy === 'function') loginPage.destroy();
  if (studentDashboard && typeof studentDashboard.destroy === 'function') studentDashboard.destroy();
  if (examPage && typeof examPage.destroy === 'function') examPage.destroy();
  if (preExamGate && typeof preExamGate.destroy === 'function') preExamGate.destroy();
  preExamGate = null;
}

function initializeApp() {
  const appContainer = document.getElementById('app');
  if (!appContainer) { console.error('App container not found'); return; }

  // Global 401 handler — soft during exam (keep answers), hard elsewhere
  window.addEventListener('gyanam:unauthorized', (e) => {
    const soft = !!(e.detail?.soft && examPage);
    if (soft && typeof examPage.showSessionExpiredOverlay === 'function') {
      examPage.showSessionExpiredOverlay(authModule);
      return;
    }
    try { authModule._session = null; } catch (_) {}
    router.navigate('/login');
  });

  setupRoutes(appContainer);
  router.initialize();

  if (authModule.isAuthenticated()) {
    const path = window.location.pathname || '';
    const search = window.location.search || '';
    if (path.includes('/exam') || (search.includes('id=') && path.includes('exam'))) {
      router.handleRoute((router.basePath || '') + '/exam');
    } else if (search.includes('id=') && /exam/i.test(path + search)) {
      router.handleRoute((router.basePath || '') + '/exam');
    } else {
      router.navigate('/student');
    }
  } else {
    router.navigate('/login');
  }
}

function setupRoutes(appContainer) {

  // ─── Login ──────────────────────────────────────────────────────────────────
  router.register('/login', () => {
    destroyCurrentPage();
    if (authModule.isAuthenticated()) { router.navigate('/student'); return; }
    if (!loginPage) loginPage = new LoginPage(authModule);
    loginPage.render(appContainer);
  });

  // ─── Student Dashboard ──────────────────────────────────────────────────────
  router.register('/student', () => {
    destroyCurrentPage();
    if (!authModule.isAuthenticated()) { router.navigate('/login'); return; }
    studentDashboard = new StudentDashboard(authModule, null, router);
    studentDashboard.initialize(appContainer);
  });

  // ─── Exam ────────────────────────────────────────────────────────────────────
  router.register('/exam', async (params) => {
    destroyCurrentPage();
    if (!authModule.isAuthenticated()) { router.navigate('/login'); return; }

    // Get examId from query params (?id=X)
    const urlParams = new URLSearchParams(window.location.search);
    const examId = params?.id || urlParams.get('id');

    if (!examId) {
      appContainer.innerHTML = _errorHTML('No exam ID provided.', 'Please go back and select an exam.');
      return;
    }

    const session = authModule.getCurrentSession?.() || {};
    const user = session.user || ApiClient.getUser?.() || {};

    try {
      // Pre-exam gate BEFORE getExamQuestions (timer/session must not start early)
      preExamGate = new PreExamGate({
        examId,
        user,
        onCancel: () => router.navigate('/student'),
      });
      const gateResult = await preExamGate.run(appContainer);
      const cameraStream = gateResult?.cameraStream || null;
      preExamGate = null;

      appContainer.innerHTML = _loadingHTML('Starting your exam session...');

      // Spread paper download / session start across clients (login stampede #2)
      const { stampedeDelayMs, withBackoff } = await import('./utils/stampede.js');
      const seed = user?.identifier || user?.id || examId;
      await new Promise((r) => setTimeout(r, stampedeDelayMs(seed, 12000, 800)));
      const data = await withBackoff(
        () => ApiClient.getExamQuestions(examId),
        { retries: 4, baseMs: 1000, maxMs: 8000, label: 'get-questions' }
      );
      const { exam, questions, draft } = data;

      if (!questions || questions.length === 0) {
        cameraStream?.getTracks?.().forEach(t => t.stop());
        appContainer.innerHTML = _errorHTML('No questions found.', 'This exam has no questions assigned yet.');
        return;
      }

      examPage = new ExamPage();
      await examPage.render(appContainer, exam, questions, examId, router, draft, { cameraStream });

    } catch (error) {
      console.error('Failed to load exam:', error);
      if (error?.message === 'Cancelled') return;
      const msg = String(error?.message || '');
      const lower = msg.toLowerCase();
      if (error?.code === 'CENTRE_CLOSED' || lower.includes('closed at your centre')) {
        appContainer.innerHTML = _noticeHTML(
          'Exam Not Open Yet',
          'Your exam centre has not opened this exam yet. Please wait for your ATC / instructor to open it, then click Check Again.',
          { tone: 'amber', icon: 'lock', showRetry: true, showBack: true }
        );
        return;
      }
      if (error?.code === 'NO_ATTEMPTS' || lower.includes('no attempts remaining')) {
        appContainer.innerHTML = _noticeHTML(
          'No Attempts Remaining',
          msg || 'You have already used all allowed attempts for this exam. Please contact your ATC if you need a re-attempt.',
          { tone: 'amber', icon: 'info', showRetry: false, showBack: true }
        );
        return;
      }
      if (error?.code === 'EXAM_UNAVAILABLE' || lower.includes('not assigned to you')) {
        appContainer.innerHTML = _noticeHTML(
          'Exam Not Available',
          msg || 'This exam is not assigned to you or is no longer available. Please contact your ATC for assistance.',
          { tone: 'blue', icon: 'info', showRetry: false, showBack: true }
        );
        return;
      }
      appContainer.innerHTML = _errorHTML('Failed to Load Exam', msg || 'Something went wrong while loading this exam.', true);
    }
  });

  // ─── Student Result Page ─────────────────────────────────────────────────────
  router.register('/student/result/:submissionId', async (params) => {
    if (!authModule.isAuthenticated()) { router.navigate('/login'); return; }

    const submissionId = params?.submissionId;
    if (!submissionId) { router.navigate('/student'); return; }

    appContainer.innerHTML = _loadingHTML('Loading your results...');

    try {
      const data = await ApiClient.getSubmissionResult(submissionId);

      if (data.status === 'not_found') {
        appContainer.innerHTML = _errorHTML('Result Not Found', 'Your submission could not be found.', true);
        return;
      }

      const sub = data.submission;
      const isPassed = sub.result === 'pass';
      const outcome = isPassed ? 'pass' : 'fail';
      const answers  = sub.answers || [];
      const scoreNum = Math.max(0, Math.min(100, Number(sub.score) || 0));
      const circumference = 2 * Math.PI * 70;
      const dashOffset = circumference - (scoreNum / 100) * circumference;
      const wrongCount = answers.filter(a => !a.is_correct).length;
      const correctCount = answers.length ? answers.filter(a => a.is_correct).length : (sub.correct_answers ?? 0);

      // Clear leftover exam overlays; pick up auto-submit notice from session
      document.getElementById('proctoring-warning-overlay')?.remove();
      let notice = null;
      try {
        const raw = sessionStorage.getItem('gyanam_result_notice');
        if (raw) {
          notice = JSON.parse(raw);
          sessionStorage.removeItem('gyanam_result_notice');
        }
      } catch (_) { notice = null; }

      const submittedLabel = sub.submitted_at
        ? new Date(sub.submitted_at).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
        : '';

      const escapeHtml = (s) => String(s ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;');

      const escapeAttr = (s) => String(s || '')
        .replace(/\\/g, '\\\\')
        .replace(/'/g, "\\'")
        .substring(0, 80);

      const year = new Date().getFullYear();
      const user = authModule.getCurrentSession()?.user || {};
      const studentName = sub.student_name || user.name || user.identifier || '';

      const answerReviewHTML = answers.length > 0 ? `
        <div class="result-review">
          <div class="result-review-head">
            <div class="result-review-title">Answer review</div>
            <div class="result-review-count">${correctCount} correct · ${wrongCount} incorrect</div>
          </div>
          <div class="result-review-list">
          ${answers.map((a, i) => {
            const opts = typeof a.options === 'string' ? JSON.parse(a.options) : (a.options || []);
            const correctOpt = opts.find(o => String(o.id) === String(a.correct_answer));
            const selectedOpt = opts.find(o => String(o.id) === String(a.selected_answer));
            const ok = !!a.is_correct;
            const selLetter = selectedOpt ? String(selectedOpt.id || '').toUpperCase() : '';
            const corLetter = correctOpt ? String(correctOpt.id || '').toUpperCase() : String(a.correct_answer || '').toUpperCase();
            return `
              <div class="result-answer ${ok ? 'correct' : 'wrong'}">
                <div class="result-answer-top">
                  <span class="result-answer-num">${i + 1}</span>
                  <div class="result-answer-q">${escapeHtml(a.question_text || '—')}</div>
                  <span class="result-answer-badge">${ok ? 'Correct' : 'Incorrect'}</span>
                </div>
                <div class="result-answer-rows">
                  <div class="result-answer-row">
                    <em>Your answer</em>
                    <strong class="${ok ? 'ok' : 'bad'}">${selLetter ? `<span class="result-letter">${selLetter}</span>` : ''}${escapeHtml(selectedOpt ? selectedOpt.text : (a.selected_answer || 'Not answered'))}</strong>
                  </div>
                  ${!ok ? `
                  <div class="result-answer-row">
                    <em>Correct answer</em>
                    <strong class="ok">${corLetter ? `<span class="result-letter">${corLetter}</span>` : ''}${escapeHtml(correctOpt ? correctOpt.text : a.correct_answer)}</strong>
                  </div>` : ''}
                </div>
                ${!ok ? `
                  <button type="button" class="result-challenge-btn"
                    onclick="window._openChallengeModal(${sub.submission_db_id},${a.question_id},'${escapeAttr(a.question_text)}')">
                    Challenge this question
                  </button>` : ''}
              </div>`;
          }).join('')}
          </div>
        </div>` : '';

      appContainer.innerHTML = `
        <div class="result-shell">
          <header class="result-header">
            <div class="result-header-pattern" aria-hidden="true"></div>
            <div class="result-header-inner">
              <div class="result-brand">
                <div class="result-brand-name">Gyanam Exam Portal</div>
                <div class="result-brand-sub">Exam results</div>
              </div>
            </div>
          </header>

          <main class="result-main">
            <div class="result-page-inner">

            ${notice?.type === 'auto_submit' ? `
              <div class="result-notice">
                <div class="result-notice-icon">!</div>
                <div>
                  <div class="result-notice-title">Exam auto-submitted</div>
                  <div class="result-notice-text">${escapeHtml(notice.message || 'This exam was auto-submitted due to a proctoring rule.')}</div>
                </div>
              </div>` : ''}

            <div class="result-card">
              <div class="result-card-accent ${outcome}"></div>
              <div class="result-card-body">
                <div class="result-hero">
                  <div class="result-hero-text">
                    <div class="result-status-pill ${outcome}">${isPassed ? 'Passed' : 'Did not pass'}</div>
                    <h1 class="result-title ${outcome}">${isPassed ? 'Congratulations!' : 'Keep practicing'}</h1>
                    <p class="result-subtitle">${escapeHtml(sub.exam_title || 'Exam')} — final results</p>
                    ${submittedLabel || studentName ? `
                      <div class="result-meta">
                        ${studentName ? `<span>${escapeHtml(studentName)}</span>` : ''}
                        ${submittedLabel ? `<span>${escapeHtml(submittedLabel)}</span>` : ''}
                      </div>` : ''}
                  </div>
                  <div class="result-score-wrap">
                    <svg class="result-score-ring" viewBox="0 0 160 160" aria-hidden="true">
                      <circle class="track" cx="80" cy="80" r="70"></circle>
                      <circle class="progress ${outcome}" cx="80" cy="80" r="70"
                        stroke-dasharray="${circumference.toFixed(2)}"
                        stroke-dashoffset="${dashOffset.toFixed(2)}"></circle>
                    </svg>
                    <div class="result-score-center">
                      <div class="result-score-value ${outcome}">${sub.score}%</div>
                      <div class="result-score-label">Score</div>
                    </div>
                  </div>
                </div>

                <div class="result-stats">
                  <div class="result-stat">
                    <div class="result-stat-label">Correct</div>
                    <div class="result-stat-value">${sub.correct_answers}</div>
                  </div>
                  <div class="result-stat">
                    <div class="result-stat-label">Total questions</div>
                    <div class="result-stat-value">${sub.total_questions}</div>
                  </div>
                  <div class="result-stat">
                    <div class="result-stat-label">Result</div>
                    <div class="result-stat-value ${outcome}">${isPassed ? 'PASS' : 'FAIL'}</div>
                  </div>
                  <div class="result-stat">
                    <div class="result-stat-label">Passing score</div>
                    <div class="result-stat-value">${sub.passing_score || 40}%</div>
                  </div>
                </div>

                ${answerReviewHTML}

                <div class="result-actions">
                  <button type="button" class="result-btn-primary" id="result-back-btn">
                    ← Back to dashboard
                  </button>
                </div>
              </div>
            </div>
            </div>
          </main>

          <footer class="result-footer">
            <div class="result-footer-top">
              <div>Copyright © ${year} <span class="accent">GIIT</span></div>
              <div>Time <span class="accent" id="result-live-clock">—</span></div>
            </div>
            <div class="result-footer-bot">A unit of IT Training — Gyanam India Educational Services (ISO 9001 : 2015)</div>
          </footer>
        </div>

        <div id="challenge-overlay" class="result-challenge-modal">
          <div class="result-challenge-dialog">
            <h3>Challenge this question</h3>
            <p id="challenge-q-text" class="result-challenge-q"></p>
            <label for="challenge-reason">Reason *</label>
            <select id="challenge-reason">
              <option value="Wrong answer key">Wrong answer key listed</option>
              <option value="Question is ambiguous">Question is ambiguous</option>
              <option value="Question has a typo">Question has a typo</option>
              <option value="Options are incorrect">Options are incorrect</option>
              <option value="Other">Other</option>
            </select>
            <label for="challenge-detail">Additional details</label>
            <textarea id="challenge-detail" placeholder="Optional notes…" rows="3"></textarea>
            <div class="result-challenge-actions">
              <button type="button" class="result-challenge-cancel" onclick="document.getElementById('challenge-overlay').style.display='none'">Cancel</button>
              <button type="button" class="result-challenge-submit" id="challenge-submit-btn" onclick="window._submitChallenge()">Submit challenge</button>
            </div>
          </div>
        </div>
      `;

      const clockEl = document.getElementById('result-live-clock');
      if (clockEl) {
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
          clockEl.textContent = `${d}-${m}-${y} ${String(h).padStart(2, '0')}:${min}:${sec} ${ampm}`;
        };
        tick();
        window._resultClockTimer = setInterval(tick, 1000);
      }

      document.getElementById('result-back-btn')?.addEventListener('click', () => {
        if (typeof router?.navigate === 'function') router.navigate('/student');
        else {
          const backPath = window.location.pathname.includes('/gyanamexam') ? '/gyanamexam/student' : '/student';
          window.history.pushState(null, '', backPath);
          window.dispatchEvent(new PopStateEvent('popstate'));
        }
      });

      // Challenge modal logic
      let _challengeSubId = null, _challengeQId = null;
      window._openChallengeModal = (subId, qId, qText) => {
        _challengeSubId = subId; _challengeQId = qId;
        document.getElementById('challenge-q-text').textContent = qText + '…';
        document.getElementById('challenge-detail').value = '';
        document.getElementById('challenge-overlay').style.display = 'flex';
      };
      window._submitChallenge = async () => {
        const reason = document.getElementById('challenge-reason').value;
        const detail = document.getElementById('challenge-detail').value.trim();
        const fullReason = detail ? `${reason}: ${detail}` : reason;
        const btn = document.getElementById('challenge-submit-btn');
        btn.disabled = true; btn.textContent = 'Submitting…';
        try {
          await ApiClient.flagQuestion(_challengeSubId, _challengeQId, fullReason);
          document.getElementById('challenge-overlay').style.display = 'none';
          const banner = document.createElement('div');
          banner.textContent = 'Challenge submitted — admin will review it.';
          banner.style.cssText = 'position:fixed;bottom:1.5rem;right:1.5rem;background:#1d4ed8;color:#fff;padding:0.875rem 1.25rem;border-radius:12px;font-weight:600;z-index:9999;box-shadow:0 4px 20px rgba(29,78,216,0.3)';
          document.body.appendChild(banner);
          setTimeout(() => banner.remove(), 4500);
        } catch (e) {
          alert('Failed to submit: ' + e.message);
          btn.disabled = false; btn.textContent = 'Submit challenge';
        }
      };

    } catch (error) {
      console.error('Failed to load result:', error);
      appContainer.innerHTML = _errorHTML('Failed to Load Result', error.message, true);
    }
  });


  // ─── Admin / ATC / DLC placeholders ─────────────────────────────────────────
  [
    { path: '/admin', title: 'Admin Dashboard', desc: 'Please use admin.html for the full admin portal' },
    { path: '/atc', title: 'ATC Dashboard', desc: 'Assessment and test control' },
    { path: '/dlc', title: 'DLC Dashboard', desc: 'Digital learning center' },
  ].forEach(({ path, title, desc }) => {
    router.register(path, () => {
      appContainer.innerHTML = `
        <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;font-family:'Inter',sans-serif;">
          <div style="text-align:center;color:#0f172a;padding:2rem;">
            <div style="width:80px;height:80px;background:#1d4ed8;border-radius:1.5rem;display:flex;align-items:center;justify-content:center;margin:0 auto 1.5rem;font-size:2rem;box-shadow:0 8px 20px rgba(29,78,216,0.15);">🚧</div>
            <h1 style="font-size:2.25rem;font-weight:800;margin-bottom:0.75rem;letter-spacing:-0.02em;">${title}</h1>
            <p style="color:#64748b;margin-bottom:2.5rem;font-size:1.125rem;max-width:400px;margin-left:auto;margin-right:auto;">${desc}</p>
            <a href="admin.html" style="background:#1d4ed8;color:white;padding:0.875rem 2.5rem;border-radius:0.75rem;text-decoration:none;font-weight:700;display:inline-block;transition:all 0.2s;"
               onmouseover="this.style.background='#1e40af'"
               onmouseout="this.style.background='#1d4ed8'">
              Open Admin Portal &rarr;
            </a>
          </div>
        </div>
      `;
    });
  });
}

// ─── Helpers ─────────────────────────────────────────────────────────────────
function _loadingHTML(message) {
  return `
    <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;font-family:'Inter',sans-serif;">
      <div style="text-align:center;color:#0f172a;">
        <div style="width:52px;height:52px;border:4px solid #e2e8f0;border-top-color:#1d4ed8;border-radius:50%;animation:spin 0.8s linear infinite;margin:0 auto 1.25rem;"></div>
        <style>@keyframes spin{to{transform:rotate(360deg)}}</style>
        <p style="color:#64748b;font-weight:600;font-size:1rem;">${message}</p>
      </div>
    </div>
  `;
}

function _noticeHTML(title, message, { tone = 'amber', icon = 'lock', showRetry = false, showBack = true } = {}) {
  const palette = tone === 'blue'
    ? { bg: '#eff6ff', fg: '#1d4ed8', ring: '#dbeafe' }
    : { bg: '#fffbeb', fg: '#b45309', ring: '#fde68a' };
  const svgIcon = icon === 'lock'
    ? `<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="${palette.fg}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>`
    : `<svg width="30" height="30" viewBox="0 0 24 24" fill="none" stroke="${palette.fg}" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><line x1="12" y1="16" x2="12" y2="12"/><line x1="12" y1="8" x2="12.01" y2="8"/></svg>`;
  const backPath = window.location.pathname.includes('/gyanamexam') ? '/gyanamexam/student' : '/student';
  const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  return `
    <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f3f5f8;font-family:'Inter',sans-serif;padding:1.25rem;">
      <div style="text-align:center;color:#0f2744;background:#ffffff;border:1px solid #e2e8f0;border-radius:1.25rem;padding:2.5rem 2rem;max-width:460px;width:100%;box-shadow:0 12px 32px rgba(15,39,68,0.08);">
        <div style="width:68px;height:68px;background:${palette.bg};border:1px solid ${palette.ring};border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 1.25rem;">${svgIcon}</div>
        <h2 style="font-size:1.45rem;font-weight:800;color:#0f2744;margin:0 0 0.65rem;letter-spacing:-0.02em;">${esc(title)}</h2>
        <p style="color:#5b6b7c;margin:0 0 2rem;font-size:0.98rem;line-height:1.65;font-weight:500;">${esc(message)}</p>
        <div style="display:flex;gap:0.75rem;justify-content:center;flex-wrap:wrap;">
          ${showRetry ? `
            <button type="button" onclick="window.location.reload();"
              style="background:#0f2744;color:#ffffff;padding:0.8rem 1.65rem;border:none;border-radius:0.75rem;cursor:pointer;font-weight:700;font-size:0.95rem;transition:all 0.2s;"
              onmouseover="this.style.background='#16355c'"
              onmouseout="this.style.background='#0f2744'">
              Check Again
            </button>
          ` : ''}
          ${showBack ? `
            <button type="button" onclick="window.history.pushState(null,'','${backPath}');window.dispatchEvent(new PopStateEvent('popstate'));"
              style="background:${showRetry ? '#f1f5f9' : '#1d4ed8'};color:${showRetry ? '#0f2744' : '#ffffff'};padding:0.8rem 1.75rem;border:${showRetry ? '1px solid #cbd5e1' : 'none'};border-radius:0.75rem;cursor:pointer;font-weight:700;font-size:0.95rem;transition:all 0.2s;"
              onmouseover="this.style.opacity='0.9'"
              onmouseout="this.style.opacity='1'">
              &larr; Back to Dashboard
            </button>
          ` : ''}
        </div>
      </div>
    </div>
  `;
}

function _errorHTML(title, message, showBack = false) {
  const backPath = window.location.pathname.includes('/gyanamexam') ? '/gyanamexam/student' : '/student';
  const esc = (s) => String(s || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
  return `
    <div style="min-height:100vh;display:flex;align-items:center;justify-content:center;background:#f8fafc;font-family:'Inter',sans-serif;">
      <div style="text-align:center;color:#0f172a;padding:2rem;max-width:440px;">
        <div style="width:64px;height:64px;background:#fef2f2;border-radius:50%;display:flex;align-items:center;justify-content:center;margin:0 auto 1.5rem;font-size:2rem;">❌</div>
        <h2 style="font-size:1.5rem;font-weight:800;color:#dc2626;margin-bottom:0.75rem;letter-spacing:-0.02em;">${esc(title)}</h2>
        <p style="color:#64748b;margin-bottom:2.5rem;font-size:1rem;line-height:1.6;font-weight:500;">${esc(message)}</p>
        ${showBack ? `
          <button onclick="window.history.pushState(null,'','${backPath}');window.dispatchEvent(new PopStateEvent('popstate'));" 
            style="background:#1d4ed8;color:white;padding:0.875rem 2.5rem;border:none;border-radius:0.75rem;cursor:pointer;font-weight:700;font-size:1rem;transition:all 0.2s;box-shadow:0 4px 12px rgba(29,78,216,0.15);"
            onmouseover="this.style.background='#1e40af'"
            onmouseout="this.style.background='#1d4ed8'">
            &larr; Back to Dashboard
          </button>
        ` : ''}
      </div>
    </div>
  `;
}

// Initialize when DOM is ready
if (document.readyState === 'loading') {
  document.addEventListener('DOMContentLoaded', initializeApp);
} else {
  initializeApp();
}

export { initializeApp };
