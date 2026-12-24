/**
 * CentreAccessModule.js — ATC opens main exams once for the whole centre.
 */
import modalService from '../services/ModalService.js';

function formatWhen(iso) {
  if (!iso) return '';
  const date = new Date(iso);
  if (Number.isNaN(date.getTime())) return '';
  return date.toLocaleString('en-IN', {
    day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit', hour12: true,
  });
}

function hoursLabel(hours) {
  const h = Number(hours) || 3;
  return h === 1 ? '1 hour' : `${h} hours`;
}

function hoursOptionsHtml(selected = 3) {
  let html = '';
  for (let h = 1; h <= 12; h++) {
    html += `<option value="${h}"${h === selected ? ' selected' : ''}>${hoursLabel(h)}</option>`;
  }
  return html;
}

function readHours(selectEl) {
  const val = Number(selectEl?.value || 3);
  if (!Number.isFinite(val)) return 3;
  return Math.max(1, Math.min(12, Math.round(val)));
}

export async function renderCentreAccess(ApiClient) {
  const el = document.getElementById('page-content');
  if (!el) return;

  let status = { open: false, expires_at: null };
  try {
    status = await ApiClient.getCentreExamAccess();
  } catch (e) {
    el.innerHTML = `<div class="card" style="text-align:center;padding:3rem;color:var(--danger)">Could not load exam access: ${String(e.message || '')}</div>`;
    return;
  }

  const open = !!status.open;
  const students = Array.isArray(status.students) ? status.students : [];
  const selectedIds = new Set((status.student_ids || []).map((id) => String(id)));
  const specific = status.scope === 'students';
  const allowedNames = students
    .filter((student) => selectedIds.has(String(student.id)))
    .map((student) => student.name)
    .filter(Boolean);
  const who = !open
    ? 'Students cannot start a main exam until you open access.'
    : specific
      ? `${selectedIds.size} selected student(s) can start main exams until <strong>${formatWhen(status.expires_at)}</strong>.`
      : `All students can start main exams until <strong>${formatWhen(status.expires_at)}</strong>.`;

  el.innerHTML = `
    <div class="page-header">
      <div>
        <h2>Exam access</h2>
        <p>Open main exams for all students, or only the students you select.</p>
      </div>
    </div>
    <div class="card" style="max-width:760px;padding:1.5rem">
      <p style="margin:0 0 1rem;font-size:0.95rem">
        ${open ? '<span class="badge badge-green">Open</span>' : '<span class="badge badge-gray">Closed</span>'}
        ${who}
      </p>
      ${open && specific && allowedNames.length ? `<p style="margin:0 0 1rem;color:var(--text-secondary);font-size:0.88rem">${esc(allowedNames.join(', '))}</p>` : ''}
      <p style="margin:0 0 1rem;color:var(--text-secondary);font-size:0.88rem">
        Enter your ATC password on this computer. Demo exams stay available either way.
        Closing stops new starts. An exam that has already started can still be finished.
      </p>
      ${open ? '' : `
        <div class="form-group">
          <label class="form-label">Who can start</label>
          <label style="display:flex;gap:0.5rem;align-items:center;margin-bottom:0.4rem">
            <input type="radio" name="centre-access-scope" value="all" checked> All students
          </label>
          <label style="display:flex;gap:0.5rem;align-items:center">
            <input type="radio" name="centre-access-scope" value="students"> Specific students
          </label>
        </div>
        <div id="centre-access-students" style="display:none;margin-bottom:1rem;max-height:280px;overflow:auto;border:1px solid var(--gray-200);border-radius:8px;padding:0.75rem">
          ${students.length ? students.map((student) => `
            <label style="display:flex;gap:0.5rem;align-items:center;padding:0.25rem 0">
              <input class="centre-student-check" type="checkbox" value="${student.id}">
              <span>${esc(student.name)} <span style="color:var(--text-muted)">${esc(student.identifier || '')}</span></span>
            </label>`).join('') : '<p style="margin:0;color:var(--text-muted)">No students at this centre.</p>'}
        </div>
        <div style="display:flex;gap:1rem;flex-wrap:wrap;align-items:end;margin-bottom:1rem">
          <div class="form-group" style="margin-bottom:0;min-width:150px">
            <label class="form-label" for="centre-access-hours">Open for</label>
            <select id="centre-access-hours" class="form-input">
              ${hoursOptionsHtml(3)}
            </select>
          </div>
          <div class="form-group" style="margin-bottom:0;flex:1;min-width:220px;max-width:360px">
            <label class="form-label" for="centre-access-password">Your ATC password</label>
            <input id="centre-access-password" class="form-input" type="password" autocomplete="current-password">
          </div>
        </div>
        <button id="centre-access-open" class="btn btn-primary" type="button">Open exams for 3 hours</button>
      `}
      ${open ? `<button id="centre-access-close" class="btn btn-outline" type="button">Close exams</button>` : ''}
    </div>`;

  document.querySelectorAll('input[name="centre-access-scope"]').forEach((input) => {
    input.addEventListener('change', () => {
      const box = document.getElementById('centre-access-students');
      if (box) box.style.display = input.value === 'students' && input.checked ? 'block' : box.style.display;
      if (input.value === 'all' && input.checked && box) box.style.display = 'none';
      if (input.value === 'students' && input.checked && box) box.style.display = 'block';
    });
  });

  const hoursEl = document.getElementById('centre-access-hours');
  const openBtnAtc = document.getElementById('centre-access-open');
  hoursEl?.addEventListener('change', () => {
    if (openBtnAtc && !openBtnAtc.disabled) {
      openBtnAtc.textContent = `Open exams for ${hoursLabel(readHours(hoursEl))}`;
    }
  });

  openBtnAtc?.addEventListener('click', async () => {
    const password = document.getElementById('centre-access-password')?.value || '';
    if (!password.trim()) {
      modalService.toast('Enter your ATC password', 'error');
      return;
    }
    const scope = document.querySelector('input[name="centre-access-scope"]:checked')?.value || 'all';
    const studentIds = scope === 'students'
      ? Array.from(document.querySelectorAll('.centre-student-check:checked')).map((box) => Number(box.value))
      : [];
    if (scope === 'students' && !studentIds.length) {
      modalService.toast('Select at least one student', 'error');
      return;
    }
    const hours = readHours(hoursEl);
    if (openBtnAtc) { openBtnAtc.disabled = true; openBtnAtc.textContent = 'Opening…'; }
    try {
      await ApiClient.openCentreExamAccess(password, { scope, studentIds, hours });
      const whoMsg = scope === 'students' ? 'for the selected students' : 'for all students';
      modalService.toast(`Main exams are open ${whoMsg} for ${hoursLabel(hours)}`, 'success');
      renderCentreAccess(ApiClient);
    } catch (e) {
      modalService.toast(e.message || 'Could not open exams', 'error');
      if (openBtnAtc) { openBtnAtc.disabled = false; openBtnAtc.textContent = `Open exams for ${hoursLabel(hours)}`; }
    }
  });

  document.getElementById('centre-access-close')?.addEventListener('click', async () => {
    const ok = await modalService.confirm(
      'Students will not be able to start a new main exam until you open again. Exams already in progress can be finished.',
      { title: 'Close exams', confirmText: 'Close exams', type: 'warning' }
    );
    if (!ok) return;
    try {
      await ApiClient.closeCentreExamAccess();
      modalService.toast('Main exams are closed', 'success');
      renderCentreAccess(ApiClient);
    } catch (e) {
      modalService.toast(e.message || 'Could not close exams', 'error');
    }
  });
}

function esc(value) {
  return String(value || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/"/g, '&quot;');
}

export async function renderAdminCentreAccess(ApiClient) {
  const el = document.getElementById('page-content');
  if (!el) return;

  let centres = [];
  try {
    const res = await ApiClient.getAdminCentreExamAccess();
    centres = res?.centres || [];
  } catch (e) {
    el.innerHTML = `<div class="card" style="text-align:center;padding:3rem;color:var(--danger)">Could not load ATCs: ${esc(e.message)}</div>`;
    return;
  }

  el.innerHTML = `
    <div class="page-header">
      <div>
        <h2>Exam access</h2>
        <p>Open main exams for the students of the ATCs you select.</p>
      </div>
      <div style="display:flex;gap:0.5rem;flex-wrap:wrap;justify-content:flex-end">
        <button id="admin-access-open" class="btn btn-primary" type="button" disabled>Open selected for 3 hours</button>
        <button id="admin-access-close" class="btn btn-outline" type="button" disabled>Close selected</button>
      </div>
    </div>
    <div class="card" style="margin-bottom:1rem;padding:1rem;display:flex;gap:1rem;flex-wrap:wrap;align-items:end">
      <div style="flex:1;min-width:220px">
        <label class="form-label" for="admin-access-search">Search ATC</label>
        <input id="admin-access-search" class="form-input" type="search" placeholder="Name or code…" autocomplete="off">
      </div>
      <div style="min-width:140px">
        <label class="form-label" for="admin-access-hours">Open for</label>
        <select id="admin-access-hours" class="form-input">
          ${hoursOptionsHtml(3)}
        </select>
      </div>
      <div style="min-width:240px">
        <label class="form-label" for="admin-access-password">Your admin password</label>
        <input id="admin-access-password" class="form-input" type="password" autocomplete="current-password">
      </div>
    </div>
    <div class="table-wrap card">
      <table>
        <thead>
          <tr>
            <th style="width:42px"><input id="admin-access-all" type="checkbox" aria-label="Select all ATCs"></th>
            <th>ATC name</th>
            <th>Owner</th>
            <th>Code</th>
            <th>Students</th>
          </tr>
        </thead>
        <tbody id="admin-access-body">
          ${centres.map((centre) => `
            <tr data-name="${esc((centre.name || '') + ' ' + (centre.owner || '') + ' ' + (centre.code || ''))}">
              <td><input class="admin-access-check" type="checkbox" value="${esc(centre.code)}" aria-label="Select ${esc(centre.name || centre.owner)}"></td>
              <td style="font-weight:600">${esc(centre.name || '—')}</td>
              <td>${esc(centre.owner || '—')}</td>
              <td>${esc(centre.code)}</td>
              <td>${centre.open
                ? `<span class="badge badge-green">Open until ${esc(formatWhen(centre.expires_at))}</span>`
                : '<span class="badge badge-gray">Closed</span>'}</td>
            </tr>`).join('') || '<tr><td colspan="5" style="text-align:center;color:var(--text-muted);padding:2rem">No ATC logins found.</td></tr>'}
        </tbody>
      </table>
    </div>`;

  const searchEl = document.getElementById('admin-access-search');
  const selectAll = document.getElementById('admin-access-all');
  const hoursEl = document.getElementById('admin-access-hours');
  const openBtn = document.getElementById('admin-access-open');
  const closeBtn = document.getElementById('admin-access-close');

  function visibleChecks() {
    return Array.from(document.querySelectorAll('#admin-access-body tr'))
      .filter((tr) => tr.style.display !== 'none')
      .map((tr) => tr.querySelector('.admin-access-check'))
      .filter(Boolean);
  }

  function selectedCodes() {
    return visibleChecks().filter((box) => box.checked).map((box) => box.value);
  }

  function refreshButtons() {
    const count = selectedCodes().length;
    const suffix = count ? ` (${count})` : '';
    if (openBtn) {
      openBtn.disabled = count === 0;
      openBtn.textContent = `Open selected for ${hoursLabel(readHours(hoursEl))}${suffix}`;
    }
    if (closeBtn) {
      closeBtn.disabled = count === 0;
      closeBtn.textContent = `Close selected${suffix}`;
    }
    if (selectAll) {
      const boxes = visibleChecks();
      selectAll.checked = boxes.length > 0 && boxes.every((box) => box.checked);
      selectAll.indeterminate = boxes.some((box) => box.checked) && !selectAll.checked;
    }
  }

  searchEl?.addEventListener('input', () => {
    const q = searchEl.value.trim().toLowerCase();
    document.querySelectorAll('#admin-access-body tr').forEach((tr) => {
      const hay = String(tr.dataset.name || '').toLowerCase();
      tr.style.display = !q || hay.includes(q) ? '' : 'none';
    });
    refreshButtons();
  });
  selectAll?.addEventListener('change', () => {
    visibleChecks().forEach((box) => { box.checked = selectAll.checked; });
    refreshButtons();
  });
  hoursEl?.addEventListener('change', refreshButtons);
  document.querySelectorAll('.admin-access-check').forEach((box) => {
    box.addEventListener('change', refreshButtons);
  });

  openBtn?.addEventListener('click', async () => {
    const centres = selectedCodes();
    const password = document.getElementById('admin-access-password')?.value || '';
    const hours = readHours(hoursEl);
    if (!centres.length) {
      modalService.toast('Select at least one ATC', 'error');
      return;
    }
    if (!password.trim()) {
      modalService.toast('Enter your admin password', 'error');
      return;
    }
    openBtn.disabled = true;
    closeBtn.disabled = true;
    openBtn.textContent = 'Opening…';
    try {
      const res = await ApiClient.openAdminCentreExamAccess(password, centres, hours);
      modalService.toast(res?.message || `Main exams are open for ${hoursLabel(hours)}`, 'success');
      renderAdminCentreAccess(ApiClient);
    } catch (e) {
      modalService.toast(e.message || 'Could not open exams', 'error');
      refreshButtons();
    }
  });

  closeBtn?.addEventListener('click', async () => {
    const centres = selectedCodes();
    if (!centres.length) {
      modalService.toast('Select at least one ATC', 'error');
      return;
    }
    const ok = await modalService.confirm(
      `Close main exams for ${centres.length} selected ATC(s). Students who already started can finish.`,
      { title: 'Close exams', confirmText: 'Close selected', type: 'warning' }
    );
    if (!ok) return;
    try {
      const res = await ApiClient.closeAdminCentreExamAccess(centres);
      modalService.toast(res?.message || 'Main exams are closed', 'success');
      renderAdminCentreAccess(ApiClient);
    } catch (e) {
      modalService.toast(e.message || 'Could not close exams', 'error');
    }
  });
}
