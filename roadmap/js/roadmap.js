/* Copyright (C) 2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * Roadmap Module — Dolibarr (Sp3ctra)
 * JavaScript SPA extrait et adapté de Roadmap_2026.html
 *
 * Adaptations :
 *  - window.ROADMAP_API   → URL de l'API REST Dolibarr (injectée par PHP)
 *  - window.ROADMAP_ID    → ID de la roadmap (injecté par PHP)
 *  - window.CAN_WRITE     → booléen droits écriture (injecté par PHP)
 *  - Pas de DEFAULTS hardcodé : charge depuis le serveur uniquement
 */
'use strict';

/* ─── CONFIGURATION ────────────────────────────────────────────────── */
const SERVER_DATA_URL = window.ROADMAP_API || '';
const STORAGE_KEY     = 'Roadmap_dol_' + (window.ROADMAP_ID || '0');
const CAN_WRITE       = window.CAN_WRITE !== false;

let S          = {};
let _saveTimer = null;
let _isSaving  = false;

/* ─── MIGRATION (ancien format → nouveau format avec workItems) ─── */
function migrateOldData(data) {
    if (!data || !data.phases) return data;
    data.phases.forEach(p => {
        if (Array.isArray(p.tasks) && !Array.isArray(p.workItems)) {
            p.workItems = p.tasks.map(t => ({
                id: 'wi_' + t.id,
                name: t.name,
                open: true,
                tasks: [t]
            }));
            delete p.tasks;
        }
        if (!Array.isArray(p.workItems)) p.workItems = [];
        // Normalise task.type (intranet utilisait parfois 'type' absent)
        p.workItems.forEach(wi => {
            if (wi.tasks) wi.tasks.forEach(t => { if (!t.type) t.type = 'task'; });
        });
    });
    if (!Array.isArray(data.risks)) data.risks = [];
    return data;
}

/* ─── CHARGEMENT ─────────────────────────────────────────────────── */
async function loadState() {
    if (!SERVER_DATA_URL) {
        S = { project: 'Roadmap', phases: [], risks: [], timeline: { start: window.TL_START || '2026-01', end: window.TL_END || '2027-01' } };
        return;
    }
    try {
        const res = await fetch(SERVER_DATA_URL, { credentials: 'same-origin' });
        if (res.ok) {
            let data = await res.json();
            data = migrateOldData(data);
            S = data;
            localStorage.setItem(STORAGE_KEY, JSON.stringify(S));
            return;
        }
    } catch (e) { /* réseau → fallback localStorage */ }
    const raw = localStorage.getItem(STORAGE_KEY);
    if (raw) { try { S = migrateOldData(JSON.parse(raw)); return; } catch (e) {} }
    S = { project: window.ROADMAP_LABEL || 'Roadmap', phases: [], risks: [], timeline: { start: window.TL_START || '2026-01', end: window.TL_END || '2027-01' } };
}

/* ─── SAUVEGARDE ─────────────────────────────────────────────────── */
function saveState() {
    if (!CAN_WRITE) return;
    S.lastUpdated = new Date().toISOString().slice(0, 10);
    localStorage.setItem(STORAGE_KEY, JSON.stringify(S));
    const hd = document.getElementById('headerDate');
    if (hd) hd.textContent = 'Màj ' + S.lastUpdated;
    clearTimeout(_saveTimer);
    _saveTimer = setTimeout(() => saveToServer(false), 1500);
}

async function saveToServer(showToast = true) {
    if (!CAN_WRITE || !SERVER_DATA_URL) return;
    if (_isSaving) return;
    _isSaving = true;
    const btn = document.getElementById('btnSave');
    if (btn) { btn.textContent = '⟳ Sauvegarde…'; btn.disabled = true; }
    try {
        const res = await fetch(SERVER_DATA_URL, {
            method: 'POST', credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(S, null, 2)
        });
        if (res.ok) { if (showToast) toast('✓ Sauvegardé sur le serveur', 'ok'); }
        else { toast('✗ Erreur sauvegarde serveur', 'err'); }
    } catch (e) {
        toast('✗ Erreur réseau — données conservées en local', 'err');
    } finally {
        _isSaving = false;
        if (btn) { btn.textContent = '💾 Sauvegarder'; btn.disabled = false; }
    }
}

/* ─── HELPERS ────────────────────────────────────────────────────── */
const h = s => (s || '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');

function findPhase(pid) { return S.phases.find(p => p.id === pid); }
function findWorkItem(pid, wiid) { const p = findPhase(pid); return p && p.workItems.find(wi => wi.id === wiid); }
function findTask(pid, wiid, tid) { const wi = findWorkItem(pid, wiid); return wi && wi.tasks.find(t => t.id === tid); }
function findTaskGlobal(tid) {
    for (const p of S.phases) {
        for (const wi of p.workItems) {
            const t = wi.tasks.find(t => t.id === tid);
            if (t) return { task: t, phase: p, workItem: wi };
        }
    }
    return null;
}

function workItemPct(wi) {
    if (!wi.tasks || !wi.tasks.length) return 0;
    return Math.round(wi.tasks.reduce((a, t) => a + t.progress, 0) / wi.tasks.length);
}
function workItemStatus(wi) {
    if (!wi.tasks || !wi.tasks.length) return 'todo';
    const statuses = wi.tasks.map(t => t.status);
    if (statuses.every(s => s === 'done'))      return 'done';
    if (statuses.some(s => s === 'blocked'))    return 'blocked';
    if (statuses.some(s => s === 'in_progress'))return 'in_progress';
    return 'todo';
}
function applyAutoStatus(t) {
    if (t.progress === 100) { t.status = 'done'; }
    else if (t.progress > 0) { if (t.status === 'done' || t.status === 'todo') t.status = 'in_progress'; }
    else { if (t.status === 'done' || t.status === 'in_progress') t.status = 'todo'; }
}
function getAvailableStatuses(progress) {
    if (progress === 100) return ['done'];
    if (progress > 0)     return ['in_progress', 'blocked'];
    return ['todo', 'blocked'];
}
function phasePct(p) {
    if (!p.workItems || !p.workItems.length) return 0;
    return Math.round(p.workItems.reduce((a, wi) => a + workItemPct(wi), 0) / p.workItems.length);
}
function totalPct() {
    if (!S.phases || !S.phases.length) return 0;
    return Math.round(S.phases.reduce((a, p) => a + phasePct(p), 0) / S.phases.length);
}
function mIdx(yyyymm) {
    if (!yyyymm) return 0;
    const [y, m] = yyyymm.split('-').map(Number);
    const startYear = parseInt((S.timeline && S.timeline.start || '2026-01').split('-')[0]);
    return (y - startYear) * 12 + (m - 1);
}

const STATUS_CYCLE  = ['todo', 'in_progress', 'done', 'blocked'];
const STATUS_LABELS = { todo: 'À faire', in_progress: 'En cours', done: 'Terminé', blocked: 'Bloqué' };

const TASK_TYPE_CYCLE = ['task', 'bug', 'spike', 'improvement'];
const TASK_TYPES = {
    task:        { label: 'Task',  icon: 'T', color: '#579DFF' },
    bug:         { label: 'Bug',   icon: 'B', color: '#F87168' },
    spike:       { label: 'Spike', icon: 'S', color: '#F5A623' },
    improvement: { label: 'Impr',  icon: 'I', color: '#4BCE97' },
};
const RISK_CYCLE    = ['low', 'medium', 'high'];
const RISK_LABELS   = { low: 'Faible', medium: 'Moyen', high: 'Élevé' };

function getMonthsConfig() {
    const tl = S.timeline || { start: '2026-01', end: '2027-01' };
    const [sy, sm] = tl.start.split('-').map(Number);
    const [ey, em] = tl.end.split('-').map(Number);
    const labels = []; const years = [];
    const MONTH_NAMES = ['Jan','Fév','Mar','Avr','Mai','Jun','Jul','Aoû','Sep','Oct','Nov','Déc'];
    let y = sy, m = sm;
    while (y < ey || (y === ey && m <= em)) {
        labels.push(MONTH_NAMES[m - 1]);
        years.push(String(y).slice(2));
        m++;
        if (m > 12) { m = 1; y++; }
    }
    return { labels, years, count: labels.length };
}

function toast(msg, type = '') {
    const el = document.getElementById('toast');
    if (!el) return;
    el.textContent = msg; el.className = 'rm-toast show ' + type;
    clearTimeout(el._t);
    el._t = setTimeout(() => el.className = 'rm-toast', 2600);
}

/* ─── SECTION TOGGLE ─────────────────────────────────────────────── */
function toggleBox(id) {
    const box  = document.getElementById(id);
    const body = box && box.querySelector('.section-body');
    const chev = box && box.querySelector('.section-head-chevron');
    if (!body) return;
    const hidden = body.classList.toggle('hidden');
    if (chev) chev.classList.toggle('up', !hidden);
}

/* ─── RENDER: HEADER ─────────────────────────────────────────────── */
function renderHeader() {
    const pct = totalPct();
    const fill = document.getElementById('hprogFill');
    const pctEl = document.getElementById('hprogPct');
    const hd   = document.getElementById('headerDate');
    if (fill)  fill.style.width = pct + '%';
    if (pctEl) pctEl.textContent = pct + '%';
    if (hd)    hd.textContent = S.lastUpdated ? 'Màj ' + S.lastUpdated : '';
}

/* ─── RENDER: SUMMARY CARDS ──────────────────────────────────────── */
function renderSummary() {
    const g = document.getElementById('summaryGrid');
    if (!g) return;
    const isKanban = (typeof _currentView !== 'undefined' && _currentView === 'kanban');
    g.innerHTML = S.phases.map((p, i) => {
        const pct = phasePct(p);
        // En mode kanban : la tuile active correspond au filtre stream actif
        const activeCls = (isKanban && _kanbanStreamFilter === p.id) ? ' active' : '';
        return `<div class="s-card${activeCls}" data-pid="${p.id}" style="--c:${p.color}" onclick="onSummaryCardClick('${p.id}')">
          <div class="s-card-phase">Stream ${i + 1}</div>
          <div class="s-card-name">${h(p.name)}</div>
          <div class="s-card-row">
            <div class="s-card-bar"><div class="s-card-fill" style="width:${pct}%"></div></div>
            <span class="s-card-pct">${pct}%</span>
          </div>
        </div>`;
    }).join('');
}

/**
 * Clic sur une tuile de stream du résumé :
 *  - en vue Liste : scroll vers la phase correspondante
 *  - en vue Kanban : active/désactive le filtre stream (toggle)
 */
function onSummaryCardClick(pid) {
    if (typeof _currentView !== 'undefined' && _currentView === 'kanban') {
        // Toggle : si déjà sélectionné, on retire le filtre, sinon on le met
        const next = (_kanbanStreamFilter === pid) ? null : pid;
        setKanbanStreamFilter(next);
        renderSummary(); // refresh pour mettre à jour la classe .active
    } else {
        scrollToSection('phase-' + pid);
    }
}

function scrollToSection(id) {
    const el = document.getElementById(id);
    if (el) el.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

/* ─── RENDER: GANTT ──────────────────────────────────────────────── */
function renderGantt() {
    const inner = document.getElementById('ganttInner');
    if (!inner) return;
    const { labels, years, count } = getMonthsConfig();
    let mHtml = '<div class="gantt-months">';
    for (let i = 0; i < count; i++) {
        mHtml += `<div class="gantt-month">${labels[i]}<br><small style="opacity:.55">'${years[i]}</small></div>`;
    }
    mHtml += '</div>';
    let rows = '';
    S.phases.forEach((p, pi) => {
        const pct = phasePct(p);
        const si  = mIdx(p.start);
        const ei  = mIdx(p.end);
        const safeSi = Math.max(0, Math.min(si, count - 1));
        const safeEi = Math.max(safeSi, Math.min(ei, count - 1));
        const left  = (safeSi / count) * 100;
        const width = ((safeEi - safeSi + 1) / count) * 100;
        let cells = '';
        for (let c = 0; c < count; c++) cells += `<div class="gantt-cell"></div>`;
        rows += `<div class="gantt-row">
          <div class="gantt-label" onclick="scrollToSection('phase-${p.id}')">
            <div class="gantt-label-dot" style="background:${p.color}"></div>
            S${pi + 1} — ${h(p.name)}
          </div>
          <div class="gantt-timeline" style="background:repeating-linear-gradient(90deg,transparent,transparent calc(100%/${count} - 1px),#2C333A calc(100%/${count} - 1px),#2C333A calc(100%/${count}))">
            ${cells}
            <div class="gantt-bar" style="--bar-color:${p.color};left:calc(${left.toFixed(2)}% + 3px);width:calc(${width.toFixed(2)}% - 6px)">
              <div class="gantt-bar-bg"></div>
              <div class="gantt-bar-fill" style="width:${pct}%"></div>
              <div class="gantt-bar-border"></div>
              <span class="gantt-bar-text">${h(p.name)} · ${pct}%</span>
            </div>
          </div>
        </div>`;
    });
    inner.innerHTML = mHtml + rows;
}

/* ─── RENDER: PHASES ─────────────────────────────────────────────── */
function renderPhases() {
    const root = document.getElementById('phasesRoot');
    if (!root) return;
    root.innerHTML = S.phases.map((p, i) => buildPhaseHtml(p, i)).join('');
}

function buildPhaseHtml(p, i) {
    const pct = phasePct(p);
    const allTasks = p.workItems.flatMap(wi => wi.tasks);
    const inProg  = allTasks.filter(t => t.status === 'in_progress').length;
    const blocked = allTasks.filter(t => t.status === 'blocked').length;
    const done    = allTasks.filter(t => t.status === 'done').length;
    const total   = allTasks.length;
    let statsHtml = `<div class="phase-stats">`;
    if (inProg)  statsHtml += `<span class="phase-stat-pill" style="color:var(--s-prog-fg);background:var(--s-prog-bg)">${inProg} en cours</span>`;
    if (blocked) statsHtml += `<span class="phase-stat-pill" style="color:var(--s-block-fg);background:var(--s-block-bg)">${blocked} bloqué${blocked>1?'s':''}</span>`;
    statsHtml += `<span class="phase-stat-pill">${done}/${total} tasks</span></div>`;
    let contentHtml = '';
    if (p.open) {
        contentHtml = `<div class="tasks-wrap">`;
        p.workItems.forEach((wi, wii) => { contentHtml += buildWorkItemHtml(p.id, p.color, wi, wii, p.workItems.length); });
        if (CAN_WRITE) contentHtml += `<div class="add-wi-row" onclick="addWorkItem('${p.id}')"> Ajouter un Work Item</div>`;
        contentHtml += `</div>`;
    }
    const editControls = CAN_WRITE ? `
      <button class="phase-reorder-btn" onclick="event.stopPropagation();movePhaseUp('${p.id}')" title="Monter" ${i===0?'disabled':''}>▲</button>
      <button class="phase-reorder-btn" onclick="event.stopPropagation();movePhaseDown('${p.id}')" title="Descendre" ${i>=S.phases.length-1?'disabled':''}>▼</button>
      <button class="phase-del-btn" onclick="event.stopPropagation();deletePhase('${p.id}')" title="Supprimer">✕</button>` : '';
    return `<div class="phase-box" id="phase-${p.id}" style="--pc:${p.color}">
      <div class="phase-head" onclick="togglePhase('${p.id}')">
        <div class="phase-num">${i + 1}</div>
        <div class="phase-info">
          <div class="phase-name" ${CAN_WRITE ? 'contenteditable="true"' : ''}
               onblur="updatePhaseName('${p.id}',this.innerText)"
               onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}"
               onclick="event.stopPropagation()"
          >${h(p.name)}</div>
          <div class="phase-meta" id="pmeta-${p.id}">${h(p.description||'')} · <span class="phase-date-badge" id="pdate-${p.id}" onclick="event.stopPropagation();${CAN_WRITE?'editPhaseDates(\''+p.id+'\')':''}" title="Dates">✎ ${p.start||'?'} → ${p.end||'?'}</span></div>
        </div>
        ${statsHtml}
        <div class="phase-prog-area">
          <div class="phase-prog-track"><div class="phase-prog-fill" id="pfill-${p.id}" style="width:${pct}%"></div></div>
          <span class="phase-prog-pct" id="ppct-${p.id}">${pct}%</span>
        </div>
        <span class="phase-chevron ${p.open?'open':''}">▼</span>
        ${editControls}
      </div>
      ${contentHtml}
    </div>`;
}

/* ─── RENDER: WORK ITEM ──────────────────────────────────────────── */
function buildWorkItemHtml(pid, pc, wi, wii, totalWIs) {
    const pct       = workItemPct(wi);
    const wiStat    = workItemStatus(wi);
    const taskCount = wi.tasks.length;
    const doneCount = wi.tasks.filter(t => t.status === 'done').length;
    let tasksHtml = '';
    if (wi.open) {
        wi.tasks.forEach((t, ti) => { tasksHtml += buildTaskHtml(pid, pc, wi.id, t, ti, taskCount); });
        if (CAN_WRITE) tasksHtml += `<div class="add-task-row" onclick="addTask('${pid}','${wi.id}')"> Ajouter une Task</div>`;
    }
    const collapsedInfo = !wi.open ? `<span class="wi-task-count">${doneCount}/${taskCount} task${taskCount>1?'s':''}</span>` : '';
    const editControls = CAN_WRITE ? `
      <button class="wi-reorder-btn" onclick="event.stopPropagation();moveWorkItemUp('${pid}','${wi.id}')" title="Monter" ${wii===0?'disabled':''}>▲</button>
      <button class="wi-reorder-btn" onclick="event.stopPropagation();moveWorkItemDown('${pid}','${wi.id}')" title="Descendre" ${wii>=totalWIs-1?'disabled':''}>▼</button>
      <button class="wi-del-btn" onclick="event.stopPropagation();deleteWorkItem('${pid}','${wi.id}')" title="Supprimer">✕</button>` : '';
    return `<div class="wi-box" id="wi-${wi.id}" style="--wi-color:${pc}">
      <div class="wi-head" onclick="toggleWorkItem('${pid}','${wi.id}')">
        <span class="wi-toggle-arrow ${wi.open?'open':''}">▶</span>
        <div class="wi-icon">WI</div>
        <div class="wi-name" ${CAN_WRITE?'contenteditable="true"':''}
             onblur="updateWorkItemName('${pid}','${wi.id}',this.innerText)"
             onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}"
             onclick="event.stopPropagation()"
        >${h(wi.name)}</div>
        ${collapsedInfo}
        <span class="wi-status-badge ${wiStat}" id="wistatus-${wi.id}"><span class="badge-dot"></span>${STATUS_LABELS[wiStat]}</span>
        <div class="wi-prog-area">
          <div class="wi-prog-track"><div class="wi-prog-fill" id="wifill-${wi.id}" style="width:${pct}%"></div></div>
          <span class="wi-prog-pct" id="wipct-${wi.id}">${pct}%</span>
        </div>
        ${editControls}
      </div>
      ${tasksHtml}
    </div>`;
}

/* ─── RENDER: TASK ROW ───────────────────────────────────────────── */
function buildTaskHtml(pid, pc, wiid, t, ti, totalTasks) {
    const sl      = STATUS_LABELS[t.status] || t.status;
    const hasN    = !!(t.notes && t.notes.trim());
    const pctCss  = `--pct:${t.progress}%`;
    const ttype   = t.type || 'task';
    const ttypeInfo = TASK_TYPES[ttype] || TASK_TYPES.task;
    const editControls = CAN_WRITE ? `
      <button class="task-notes-btn ${t.showNotes||hasN?'active':''}" onclick="toggleNotes('${pid}','${wiid}','${t.id}')" title="${hasN?'Notes':'Ajouter des notes'}">${hasN?'💬':'·'}</button>
      <div class="task-prog-area" style="${pctCss}">
        <input type="range" class="task-slider" style="--pc:${pc};${pctCss}" value="${t.progress}" min="0" max="100" step="5"
               oninput="onSlider(this,'${pid}','${wiid}','${t.id}')" title="${t.progress}%">
        <span class="task-pct" ondblclick="editPct(this,'${pid}','${wiid}','${t.id}')" title="Double-cliquer pour éditer">${t.progress}%</span>
      </div>
      <span class="badge ${t.status}" onclick="cycleStatus('${pid}','${wiid}','${t.id}')"><span class="badge-dot"></span>${sl}</span>
      <button class="task-move-btn" onclick="showMoveTask('${pid}','${wiid}','${t.id}',this)" title="Déplacer">⇄</button>
      <button class="task-del" onclick="deleteTask('${pid}','${wiid}','${t.id}')" title="Supprimer">✕</button>` :
    `<div class="task-prog-area" style="${pctCss}">
        <div class="hprog-track" style="max-width:none;flex:1"><div class="hprog-fill" style="width:${t.progress}%;background:${pc}"></div></div>
        <span class="task-pct">${t.progress}%</span>
      </div>
      <span class="badge ${t.status}"><span class="badge-dot"></span>${sl}</span>`;
    let html = `<div class="task-row" id="trow-${t.id}" style="--pc:${pc}">
      ${CAN_WRITE ? `<div class="task-reorder">
        <button class="task-reorder-btn" onclick="moveTaskUp('${pid}','${wiid}','${t.id}')" ${ti===0?'disabled':''}>▲</button>
        <button class="task-reorder-btn" onclick="moveTaskDown('${pid}','${wiid}','${t.id}')" ${ti>=totalTasks-1?'disabled':''}>▼</button>
      </div>
      <button class="task-type-badge ${ttype}" onclick="cycleTaskType('${pid}','${wiid}','${t.id}')" title="Type: ${ttypeInfo.label}">${ttypeInfo.icon}</button>` : `<div class="task-index"><div class="task-index-dot"></div></div>
      <span class="task-type-badge ${ttype}" style="cursor:default">${ttypeInfo.icon}</span>`}
      <div class="task-name ${t.status==='done'?'status-done':''}" ${CAN_WRITE?'contenteditable="true"':''}
           onblur="${CAN_WRITE?'updateTaskName(\''+pid+'\',\''+wiid+'\',\''+t.id+'\',this.innerText)':''}"
           onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}"
      >${h(t.name)}</div>
      ${editControls}
    </div>`;
    if (t.showNotes && CAN_WRITE) {
        html += `<div class="notes-row" id="notes-${t.id}">
          <textarea class="notes-ta" placeholder="Notes, contexte, risques…" rows="2"
                    onchange="updateNotes('${pid}','${wiid}','${t.id}',this.value)"
                    oninput="autoResize(this)"
          >${h(t.notes||'')}</textarea>
        </div>`;
    }
    return html;
}

/* ─── RENDER: RISKS ──────────────────────────────────────────────── */
function renderRisks() {
    const tbody = document.getElementById('riskTbody');
    if (!tbody) return;
    tbody.innerHTML = S.risks.map((r, i) => `<tr id="rrow-${r.id}">
      <td ${CAN_WRITE?'contenteditable="true"':''} onblur="${CAN_WRITE?'updateRisk('+i+',\'name\',this.innerText)':''}" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}">${h(r.name)}</td>
      <td><span class="risk-level rl-${r.probability}" onclick="${CAN_WRITE?'cycleRiskField('+i+',\'probability\')':''}">${RISK_LABELS[r.probability]||r.probability}</span></td>
      <td><span class="risk-level rl-${r.impact}" onclick="${CAN_WRITE?'cycleRiskField('+i+',\'impact\')':''}">${RISK_LABELS[r.impact]||r.impact}</span></td>
      <td><span class="risk-status-badge rs-${r.status}" onclick="${CAN_WRITE?'toggleRiskStatus('+i+')':''}">${r.status==='open'?'Ouvert':'Fermé'}</span></td>
      <td ${CAN_WRITE?'contenteditable="true"':''} style="color:#8C9BAB" onblur="${CAN_WRITE?'updateRisk('+i+',\'mitigation\',this.innerText)':''}" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}">${h(r.mitigation)}</td>
      ${CAN_WRITE?'<td><button class="task-del" style="opacity:1" onclick="deleteRisk('+i+')" title="Supprimer">✕</button></td>':'<td></td>'}
    </tr>`).join('');
}

/* ─── RENDER ALL ─────────────────────────────────────────────────── */
function renderAll() {
    renderHeader();
    renderSummary();
    renderGantt();
    renderPhases();
    renderRisks();
    if (typeof _currentView !== 'undefined' && _currentView === 'kanban') renderKanban();
}

/* ─── PARTIAL UPDATES ────────────────────────────────────────────── */
function rerenderStream(pid) {
    const p  = findPhase(pid); if (!p) return;
    const pi = S.phases.indexOf(p);
    const el = document.getElementById('phase-' + pid); if (!el) return;
    const tmp = document.createElement('div');
    tmp.innerHTML = buildPhaseHtml(p, pi);
    el.replaceWith(tmp.firstElementChild);
    document.querySelectorAll('.notes-ta').forEach(autoResize);
}

function refreshProgress(pid) {
    const p = findPhase(pid); if (!p) return;
    const pct = phasePct(p);
    const fill = document.getElementById('pfill-' + pid);
    const ppct = document.getElementById('ppct-' + pid);
    if (fill) fill.style.width = pct + '%';
    if (ppct) ppct.textContent  = pct + '%';
    p.workItems.forEach(wi => {
        const wipct = workItemPct(wi);
        const wiStat = workItemStatus(wi);
        const wiFill = document.getElementById('wifill-' + wi.id);
        const wiPct  = document.getElementById('wipct-'  + wi.id);
        const wiStatEl = document.getElementById('wistatus-' + wi.id);
        if (wiFill) wiFill.style.width = wipct + '%';
        if (wiPct)  wiPct.textContent   = wipct + '%';
        if (wiStatEl) { wiStatEl.className = 'wi-status-badge ' + wiStat; wiStatEl.innerHTML = `<span class="badge-dot"></span>${STATUS_LABELS[wiStat]}`; }
    });
    const card = document.querySelector(`.s-card[data-pid="${pid}"]`);
    if (card) { card.querySelector('.s-card-fill').style.width = pct + '%'; card.querySelector('.s-card-pct').textContent = pct + '%'; }
    const hpct = totalPct();
    const hf = document.getElementById('hprogFill');
    const hp = document.getElementById('hprogPct');
    if (hf) hf.style.width = hpct + '%';
    if (hp) hp.textContent = hpct + '%';
}

/* ─── PHASE ACTIONS ──────────────────────────────────────────────── */
function togglePhase(pid) { const p = findPhase(pid); if (!p) return; p.open = !p.open; saveState(); rerenderStream(pid); }
function updatePhaseName(pid, val) { const p = findPhase(pid); if (p && val.trim()) { p.name = val.trim(); saveState(); renderSummary(); renderGantt(); } }

function editPhaseDates(pid) {
    if (!CAN_WRITE) return;
    const p = findPhase(pid); if (!p) return;
    const badge = document.getElementById('pdate-' + pid);
    if (!badge || badge.querySelector('.phase-date-edit-form')) return;
    const form = document.createElement('span');
    form.className = 'phase-date-edit-form';
    form.innerHTML = `<input type="month" class="phase-date-input" id="pinput-start-${pid}" value="${p.start||''}" min="2020-01" max="2035-12" onclick="event.stopPropagation()" onmousedown="event.stopPropagation()">
        <span style="color:#4A5568;font-size:10px">→</span>
        <input type="month" class="phase-date-input" id="pinput-end-${pid}" value="${p.end||''}" min="2020-01" max="2035-12" onclick="event.stopPropagation()" onmousedown="event.stopPropagation()">
        <button class="phase-date-ok" onclick="event.stopPropagation();commitPhaseDates('${pid}')">✓</button>
        <button class="phase-date-cancel" onclick="event.stopPropagation();cancelPhaseDates('${pid}','${p.start||''}','${p.end||''}')">✕</button>`;
    badge.replaceWith(form);
    const inp = document.getElementById('pinput-start-' + pid);
    if (inp) inp.focus();
}

function commitPhaseDates(pid) {
    const p = findPhase(pid); if (!p) return;
    const sEl = document.getElementById('pinput-start-' + pid);
    const eEl = document.getElementById('pinput-end-'   + pid);
    if (!sEl || !eEl) return;
    const ns = sEl.value, ne = eEl.value;
    if (!ns || !ne) { toast('Dates invalides', 'err'); return; }
    if (ns > ne) { toast('Le début doit être avant la fin', 'err'); return; }
    p.start = ns; p.end = ne;
    saveState(); rerenderStream(pid); renderGantt(); toast('✓ Dates mises à jour', 'ok');
}

function cancelPhaseDates(pid, oldStart, oldEnd) {
    const meta = document.getElementById('pmeta-' + pid); if (!meta) return;
    const form = meta.querySelector('.phase-date-edit-form'); if (!form) return;
    const badge = document.createElement('span');
    badge.className = 'phase-date-badge'; badge.id = 'pdate-' + pid;
    badge.textContent = '✎ ' + (oldStart||'?') + ' → ' + (oldEnd||'?');
    badge.onclick = e => { e.stopPropagation(); editPhaseDates(pid); };
    form.replaceWith(badge);
}

const PHASE_COLORS = ['#579DFF','#9F8FEF','#F5A623','#4BCE97','#F87168','#38BDF8','#FB923C','#A78BFA','#34D399','#F472B6'];

function addPhase() {
    if (!CAN_WRITE) return;
    const color = PHASE_COLORS[S.phases.length % PHASE_COLORS.length];
    const now = new Date(), pad = n => String(n).padStart(2,'0');
    const start = `${now.getFullYear()}-${pad(now.getMonth()+1)}`;
    const endDate = new Date(now.getFullYear(), now.getMonth()+3, 1);
    const end = `${endDate.getFullYear()}-${pad(endDate.getMonth()+1)}`;
    const id = 'p_' + Date.now();
    S.phases.push({ id, name: 'Nouveau Stream', description: '', color, start, end, open: true, workItems: [] });
    saveState(); renderAll();
    setTimeout(() => { const el = document.getElementById('phase-'+id); if (el) { el.scrollIntoView({behavior:'smooth',block:'center'}); setTimeout(()=>{const n=el.querySelector('.phase-name');if(n){n.focus();selectAll(n);}},300); } }, 80);
    toast('Stream ajouté', 'ok');
}

function movePhaseUp(pid)   { const i = S.phases.findIndex(p=>p.id===pid); if(i<=0) return; [S.phases[i-1],S.phases[i]]=[S.phases[i],S.phases[i-1]]; saveState(); renderAll(); }
function movePhaseDown(pid) { const i = S.phases.findIndex(p=>p.id===pid); if(i>=S.phases.length-1) return; [S.phases[i],S.phases[i+1]]=[S.phases[i+1],S.phases[i]]; saveState(); renderAll(); }

function deletePhase(pid) {
    if (!CAN_WRITE) return;
    const p = findPhase(pid); if (!p) return;
    const tc = p.workItems.reduce((a,wi)=>a+wi.tasks.length,0);
    const wc = p.workItems.length;
    const msg = (tc>0||wc>0) ? `Supprimer "${p.name}" avec ${wc} Work Item${wc>1?'s':''} et ${tc} Task${tc>1?'s':''} ?\nIrréversible.` : `Supprimer "${p.name}" ?`;
    if (!confirm(msg)) return;
    S.phases = S.phases.filter(ph => ph.id !== pid);
    saveState(); renderAll(); toast(`Stream supprimé`);
}

/* ─── WORK ITEM ACTIONS ──────────────────────────────────────────── */
function toggleWorkItem(pid, wiid) { const wi = findWorkItem(pid, wiid); if (!wi) return; wi.open = !wi.open; saveState(); rerenderStream(pid); }
function updateWorkItemName(pid, wiid, val) { const wi = findWorkItem(pid, wiid); if (wi && val.trim()) { wi.name = val.trim(); saveState(); } }

function addWorkItem(pid) {
    if (!CAN_WRITE) return;
    const p = findPhase(pid); if (!p) return;
    const id = 'wi_' + Date.now();
    p.workItems.push({ id, name: 'Nouveau Work Item', open: true, tasks: [] });
    saveState(); rerenderStream(pid);
    setTimeout(() => { const w = document.getElementById('wi-'+id); if (w) { w.scrollIntoView({behavior:'smooth',block:'nearest'}); const n = w.querySelector('.wi-name'); if (n) { n.focus(); selectAll(n); } } }, 40);
    toast('Work Item ajouté', 'ok');
}

function deleteWorkItem(pid, wiid) {
    if (!CAN_WRITE) return;
    const p = findPhase(pid); const wi = findWorkItem(pid, wiid); if (!p||!wi) return;
    const tc = wi.tasks.length;
    if (!confirm(tc>0?`Supprimer "${wi.name}" et ses ${tc} Task${tc>1?'s':''} ?`:`Supprimer "${wi.name}" ?`)) return;
    p.workItems = p.workItems.filter(w=>w.id!==wiid);
    saveState(); rerenderStream(pid); refreshProgress(pid); toast('Work Item supprimé');
}

function moveWorkItemUp(pid, wiid)   { const p=findPhase(pid); if(!p) return; const i=p.workItems.findIndex(w=>w.id===wiid); if(i<=0) return; [p.workItems[i-1],p.workItems[i]]=[p.workItems[i],p.workItems[i-1]]; saveState(); rerenderStream(pid); }
function moveWorkItemDown(pid, wiid) { const p=findPhase(pid); if(!p) return; const i=p.workItems.findIndex(w=>w.id===wiid); if(i>=p.workItems.length-1) return; [p.workItems[i],p.workItems[i+1]]=[p.workItems[i+1],p.workItems[i]]; saveState(); rerenderStream(pid); }

/* ─── TASK ACTIONS ───────────────────────────────────────────────── */
function onSlider(el, pid, wiid, tid) {
    const v = parseInt(el.value); const t = findTask(pid, wiid, tid); if (!t) return;
    t.progress = v; applyAutoStatus(t); el.style.setProperty('--pct', v + '%');
    const row = document.getElementById('trow-' + tid);
    if (row) { row.querySelector('.task-pct').textContent = v+'%'; const b=row.querySelector('.badge'); if(b){b.className='badge '+t.status;b.innerHTML=`<span class="badge-dot"></span>${STATUS_LABELS[t.status]}`;} const n=row.querySelector('.task-name');if(n)n.classList.toggle('status-done',t.status==='done'); }
    saveState(); refreshProgress(pid);
}

function editPct(span, pid, wiid, tid) {
    const t = findTask(pid, wiid, tid); if (!t) return;
    const input = document.createElement('input');
    input.type='number';input.min=0;input.max=100;input.value=t.progress;
    input.style.cssText='width:44px;background:#1D2125;border:1px solid #579DFF;color:#DEE4EA;border-radius:4px;padding:1px 4px;font-size:11px;font-family:monospace;text-align:right;outline:none;';
    span.replaceWith(input);input.focus();input.select();
    const commit = () => { const v=Math.max(0,Math.min(100,parseInt(input.value)||0)); t.progress=v; applyAutoStatus(t); saveState(); const row=document.getElementById('trow-'+tid); if(row){const sl=row.querySelector('.task-slider');if(sl){sl.value=v;sl.style.setProperty('--pct',v+'%');}const b=row.querySelector('.badge');if(b){b.className='badge '+t.status;b.innerHTML=`<span class="badge-dot"></span>${STATUS_LABELS[t.status]}`;} const n=row.querySelector('.task-name');if(n)n.classList.toggle('status-done',t.status==='done');} refreshProgress(pid); const ns=document.createElement('span');ns.className='task-pct';ns.title='Double-cliquer pour éditer';ns.textContent=v+'%';ns.ondblclick=()=>editPct(ns,pid,wiid,tid);input.replaceWith(ns); };
    input.onblur=commit; input.onkeydown=e=>{if(e.key==='Enter')input.blur();if(e.key==='Escape')rerenderStream(pid);};
}

function cycleStatus(pid, wiid, tid) {
    const t=findTask(pid,wiid,tid); if(!t) return;
    const avail=getAvailableStatuses(t.progress); if(avail.length<=1) return;
    const i=avail.indexOf(t.status); t.status=avail[(i+1)%avail.length]; saveState();
    const row=document.getElementById('trow-'+tid); if(row){const b=row.querySelector('.badge');b.className='badge '+t.status;b.innerHTML=`<span class="badge-dot"></span>${STATUS_LABELS[t.status]}`;const n=row.querySelector('.task-name');n.classList.toggle('status-done',t.status==='done');}
    refreshProgress(pid);
}

function updateTaskName(pid, wiid, tid, val) { const t=findTask(pid,wiid,tid); if(t&&val.trim()){t.name=val.trim();saveState();} }

function toggleNotes(pid, wiid, tid) {
    const t=findTask(pid,wiid,tid); if(!t) return; t.showNotes=!t.showNotes; saveState();
    const p=findPhase(pid); const wi=findWorkItem(pid,wiid); const ti=wi.tasks.indexOf(t);
    const row=document.getElementById('trow-'+tid); const nr=document.getElementById('notes-'+tid);
    const tmp=document.createElement('div'); tmp.innerHTML=buildTaskHtml(pid,p.color,wiid,t,ti,wi.tasks.length);
    const frag=document.createDocumentFragment(); Array.from(tmp.children).forEach(c=>frag.appendChild(c));
    if(nr) nr.remove(); row.replaceWith(frag);
    const newNotes=document.getElementById('notes-'+tid); if(newNotes) autoResize(newNotes.querySelector('.notes-ta'));
}

function updateNotes(pid, wiid, tid, val) { const t=findTask(pid,wiid,tid); if(t){t.notes=val;saveState();} }

function addTask(pid, wiid) {
    if (!CAN_WRITE) return;
    const wi=findWorkItem(pid,wiid); if(!wi) return;
    const id='task_'+Date.now();
    wi.tasks.push({id,name:'Nouvelle Task',type:'task',progress:0,status:'todo',notes:'',showNotes:false});
    saveState(); rerenderStream(pid); refreshProgress(pid);
    setTimeout(()=>{const nr=document.getElementById('trow-'+id);if(nr){const n=nr.querySelector('.task-name');if(n){n.focus();selectAll(n);}}},40);
}

function deleteTask(pid, wiid, tid) {
    if (!CAN_WRITE) return;
    const wi=findWorkItem(pid,wiid); if(!wi) return;
    wi.tasks=wi.tasks.filter(t=>t.id!==tid); saveState();
    const row=document.getElementById('trow-'+tid); const nr=document.getElementById('notes-'+tid);
    if(row)row.remove(); if(nr)nr.remove(); refreshProgress(pid); toast('Task supprimée');
}

function moveTaskUp(pid, wiid, tid)   { const wi=findWorkItem(pid,wiid); if(!wi) return; const i=wi.tasks.findIndex(t=>t.id===tid); if(i<=0) return; [wi.tasks[i-1],wi.tasks[i]]=[wi.tasks[i],wi.tasks[i-1]]; saveState(); rerenderStream(pid); }
function moveTaskDown(pid, wiid, tid) { const wi=findWorkItem(pid,wiid); if(!wi) return; const i=wi.tasks.findIndex(t=>t.id===tid); if(i>=wi.tasks.length-1) return; [wi.tasks[i],wi.tasks[i+1]]=[wi.tasks[i+1],wi.tasks[i]]; saveState(); rerenderStream(pid); }

function cycleTaskType(pid, wiid, tid) {
    if (!CAN_WRITE) return;
    const t=findTask(pid,wiid,tid); if(!t) return;
    const curr=t.type||'task'; const i=TASK_TYPE_CYCLE.indexOf(curr);
    t.type=TASK_TYPE_CYCLE[(i+1)%TASK_TYPE_CYCLE.length]; saveState();
    const row=document.getElementById('trow-'+tid); if(row){const btn=row.querySelector('.task-type-badge'); if(btn){const info=TASK_TYPES[t.type];btn.className='task-type-badge '+t.type;btn.textContent=info.icon;btn.title=`Type : ${info.label}`;}}
}

function showMoveTask(pid, wiid, tid, btn) {
    document.querySelectorAll('.move-dropdown').forEach(d=>d.remove());
    const p=findPhase(pid); if(!p) return;
    const others=p.workItems.filter(w=>w.id!==wiid);
    if(!others.length){toast('Aucun autre Work Item dans ce Stream','');return;}
    const dd=document.createElement('div'); dd.className='move-dropdown';
    dd.innerHTML=`<div class="move-dd-label">Déplacer vers :</div>`+others.map(w=>`<div class="move-dd-item" onclick="moveTask('${pid}','${wiid}','${tid}','${w.id}')">${h(w.name)}</div>`).join('');
    document.body.appendChild(dd);
    const rect=btn.getBoundingClientRect(); dd.style.top=(rect.bottom+4)+'px'; dd.style.right=(window.innerWidth-rect.right)+'px';
    setTimeout(()=>{ const hdl=e=>{if(!dd.contains(e.target)&&e.target!==btn){dd.remove();document.removeEventListener('click',hdl);}};document.addEventListener('click',hdl);},10);
}

function moveTask(pid, fromWiid, tid, toWiid) {
    document.querySelectorAll('.move-dropdown').forEach(d=>d.remove());
    const fromWI=findWorkItem(pid,fromWiid); const toWI=findWorkItem(pid,toWiid); if(!fromWI||!toWI) return;
    const tIdx=fromWI.tasks.findIndex(t=>t.id===tid); if(tIdx===-1) return;
    const [task]=fromWI.tasks.splice(tIdx,1); toWI.tasks.push(task);
    saveState(); rerenderStream(pid); refreshProgress(pid); toast('✓ Task déplacée','ok');
}

/* ─── RISK ACTIONS ───────────────────────────────────────────────── */
function cycleRiskField(i, field) { const r=S.risks[i];if(!r)return;const ci=RISK_CYCLE.indexOf(r[field]);r[field]=RISK_CYCLE[(ci+1)%RISK_CYCLE.length];saveState();renderRisks(); }
function toggleRiskStatus(i) { const r=S.risks[i];if(!r)return;r.status=r.status==='open'?'closed':'open';saveState();renderRisks(); }
function updateRisk(i, field, val) { const r=S.risks[i];if(r){r[field]=val.trim();saveState();} }
function addRisk() { if(!CAN_WRITE)return; S.risks.push({id:'r_'+Date.now(),name:'Nouveau risque',probability:'medium',impact:'medium',status:'open',mitigation:''});saveState();renderRisks(); }
function deleteRisk(i) { if(!CAN_WRITE)return; S.risks.splice(i,1);saveState();renderRisks();toast('Risque supprimé'); }

/* ─── IMPORT / EXPORT ────────────────────────────────────────────── */
function exportDownload() {
    const blob=new Blob([JSON.stringify(S,null,2)],{type:'application/json'});
    const url=URL.createObjectURL(blob); const a=document.createElement('a');
    a.href=url; a.download='roadmap_'+(window.ROADMAP_ID||'export')+'.json'; a.click();
    URL.revokeObjectURL(url); toast('✓ JSON téléchargé','ok');
}

function importJSON(inp) {
    if (!CAN_WRITE) return;
    const file=inp.files[0]; if(!file) return;
    const reader=new FileReader();
    reader.onload=async e=>{try{S=migrateOldData(JSON.parse(e.target.result));localStorage.setItem(STORAGE_KEY,JSON.stringify(S));renderAll();await saveToServer(true);}catch(err){toast('✗ Fichier JSON invalide','err');}};
    reader.readAsText(file); inp.value='';
}

/* ─── VIEW TOGGLE ────────────────────────────────────────────────── */
let _currentView        = 'list';
let _kanbanStreamFilter = null;
let _kanbanWIFilter     = null;

function setView(v) {
    const prev=_currentView; _currentView=v;
    document.getElementById('btnViewList').classList.toggle('active',v==='list');
    document.getElementById('btnViewKanban').classList.toggle('active',v==='kanban');
    document.getElementById('listSection').style.display    = v==='list'?'':'none';
    document.getElementById('kanbanSection').style.display  = v==='kanban'?'flex':'none';
    if(v==='kanban'){renderKanban();}
    else if(v==='list'&&prev==='kanban'){renderPhases();renderHeader();renderSummary();renderGantt();setTimeout(()=>document.querySelectorAll('.notes-ta').forEach(autoResize),30);}
}

/* ─── KANBAN ─────────────────────────────────────────────────────── */
const KANBAN_COLS=[
    {status:'todo',        label:'À faire',  color:'var(--s-todo-fg)'},
    {status:'in_progress', label:'En cours', color:'var(--s-prog-fg)'},
    {status:'done',        label:'Terminé',  color:'var(--s-done-fg)'},
    {status:'blocked',     label:'Bloqué',   color:'var(--s-block-fg)'},
];

function getTasksFlat() {
    const result=[];
    S.phases.forEach(p=>{
        if(_kanbanStreamFilter&&p.id!==_kanbanStreamFilter)return;
        p.workItems.forEach((wi,wii)=>{
            if(_kanbanWIFilter&&wi.id!==_kanbanWIFilter)return;
            wi.tasks.forEach((t,ti)=>result.push({task:t,phase:p,workItem:wi,taskIndex:ti}));
        });
    });
    return result;
}

function renderKanbanFilters() {
    const bar=document.getElementById('kanbanFilterBar'); if(!bar) return;
    let row1=`<div class="kanban-filter-row"><span class="kanban-filter-label">Stream :</span><button class="kfilter-btn ${_kanbanStreamFilter===null?'active':''}" style="--c:var(--blue,#579DFF)" onclick="setKanbanStreamFilter(null)">Tous</button>`;
    S.phases.forEach(p=>{ row1+=`<button class="kfilter-btn ${_kanbanStreamFilter===p.id?'active':''}" style="--c:${p.color}" onclick="setKanbanStreamFilter('${p.id}')"><span class="kfilter-dot" style="--c:${p.color}"></span>${h(p.name)}</button>`; });
    row1+=`</div>`;
    let row2='';
    if(_kanbanStreamFilter){const p=findPhase(_kanbanStreamFilter);if(p&&p.workItems.length>0){row2=`<div class="kanban-filter-row"><span class="kanban-filter-label">Work Item :</span><button class="kfilter-btn ${_kanbanWIFilter===null?'active':''}" style="--c:${p.color}" onclick="setKanbanWIFilter(null)">Tous</button>`;p.workItems.forEach(wi=>{const ns=wi.name.length>30?wi.name.substring(0,30)+'…':wi.name;row2+=`<button class="kfilter-btn ${_kanbanWIFilter===wi.id?'active':''}" style="--c:${p.color}" onclick="setKanbanWIFilter('${wi.id}')" title="${h(wi.name)}">${h(ns)}</button>`;});row2+=`</div>`;}}
    bar.innerHTML=row1+row2;
}

function setKanbanStreamFilter(pid){_kanbanStreamFilter=pid;_kanbanWIFilter=null;renderKanban();renderSummary();}
function setKanbanWIFilter(wiid){_kanbanWIFilter=wiid;renderKanban();}

function renderKanban() {
    renderKanbanFilters();
    const allTasks=getTasksFlat();
    const board=document.getElementById('kanbanBoard'); if(!board) return;
    board.innerHTML=KANBAN_COLS.map(col=>{
        const tasks=allTasks.filter(({task})=>task.status===col.status);
        const cards=tasks.map(({task,phase,workItem,taskIndex})=>buildKanbanCardHtml(task,phase,workItem,taskIndex)).join('');
        return `<div class="kanban-col" data-status="${col.status}">
            <div class="kanban-col-header" style="--kc:${col.color}"><span class="kcol-dot"></span><span class="kcol-title">${col.label}</span><span class="kcol-count">${tasks.length}</span></div>
            <div class="kanban-col-body" id="kcol-${col.status}" data-status="${col.status}"
                 ondragover="onKanbanDragOver(event)" ondragleave="onKanbanDragLeave(event)" ondrop="onKanbanDrop(event,'${col.status}')">
                ${cards}
                ${CAN_WRITE?`<div class="kcol-add" onclick="addTaskToColumn('${col.status}')">+ Ajouter une Task</div>`:''}
            </div>
        </div>`;
    }).join('');
    setTimeout(()=>board.querySelectorAll('.kcard-notes-ta').forEach(autoResize),20);
}

function buildKanbanCardHtml(t, p, wi, ti) {
    const phaseIdx=S.phases.indexOf(p)+1; const hasN=!!(t.notes&&t.notes.trim()); const pctStr=t.progress+'%';
    const wiShort=wi.name.length>32?wi.name.substring(0,32)+'…':wi.name;
    const notesHtml=t.showNotes?`<div class="kcard-notes-body"><textarea class="kcard-notes-ta" placeholder="Notes…" rows="2" onchange="${CAN_WRITE?'updateNotesKanban(\''+t.id+'\',this.value)':''}" oninput="autoResize(this)">${h(t.notes||'')}</textarea></div>`:'';
    const interactiveSlider=CAN_WRITE?`oninput="onKanbanSlider(this,'${t.id}')" ondragstart="event.stopPropagation();event.preventDefault();" onmousedown="event.stopPropagation();var c=this.closest('.kanban-card');if(c)c.draggable=false;" onmouseup="var c=this.closest('.kanban-card');if(c)c.draggable=true;"`:' disabled';
    return `<div class="kanban-card" id="kcard-${t.id}" draggable="${CAN_WRITE}" style="--kphase-color:${p.color}" ${CAN_WRITE?'ondragstart="onKanbanDragStart(event,\''+t.id+'\')" ondragend="onKanbanDragEnd(event)"':''}>
        <div class="kcard-top">
            <span class="kcard-phase-badge" title="${h(p.name)}">S${phaseIdx}</span>
            <div style="flex:1;min-width:0">
                <div class="kcard-id">${h(p.name)}</div>
                <div class="kcard-wi-info">↳ ${h(wiShort)}</div>
                <div class="kcard-title ${t.status==='done'?'status-done':''}" ${CAN_WRITE?'contenteditable="true"':''} onblur="${CAN_WRITE?'updateTaskNameKanban(\''+t.id+'\',this.innerText)':''}" onkeydown="if(event.key==='Enter'){event.preventDefault();this.blur();}" onclick="event.stopPropagation()">${h(t.name)}</div>
            </div>
        </div>
        <div class="kcard-prog">
            <input type="range" class="kcard-slider" style="--kpct:${pctStr}" value="${t.progress}" min="0" max="100" step="1" ${interactiveSlider} onclick="event.stopPropagation()" title="${t.progress}%">
            <span class="kcard-pct" id="kpct-${t.id}">${pctStr}</span>
        </div>
        <div class="kcard-footer">
            <span class="kcard-status ${t.status}" onclick="${CAN_WRITE?'cycleStatusKanban(\''+t.id+'\')':''}" title="Statut"><span class="kbadge-dot"></span>${STATUS_LABELS[t.status]}</span>
            ${CAN_WRITE?`<button class="kcard-notes-btn ${t.showNotes||hasN?'active':''}" onclick="toggleNotesKanban('${t.id}')">${hasN?'💬':'·'}</button>`:''}
        </div>
        ${notesHtml}
    </div>`;
}

/* Kanban Drag & Drop */
let _dragTid=null;
function onKanbanDragStart(evt,tid){_dragTid=tid;evt.dataTransfer.effectAllowed='move';evt.dataTransfer.setData('text/plain',tid);setTimeout(()=>{const c=document.getElementById('kcard-'+tid);if(c)c.classList.add('dragging');},0);}
function onKanbanDragEnd(){document.querySelectorAll('.kanban-card').forEach(c=>c.classList.remove('dragging'));document.querySelectorAll('.kanban-col-body').forEach(c=>c.classList.remove('drag-over'));}
function onKanbanDragOver(evt){evt.preventDefault();evt.dataTransfer.dropEffect='move';evt.currentTarget.classList.add('drag-over');}
function onKanbanDragLeave(evt){evt.currentTarget.classList.remove('drag-over');}
function onKanbanDrop(evt,newStatus){
    evt.preventDefault();evt.currentTarget.classList.remove('drag-over');if(!_dragTid)return;
    const found=findTaskGlobal(_dragTid);if(!found){_dragTid=null;return;}
    const{task:t,phase:p}=found;if(t.status===newStatus){_dragTid=null;return;}
    t.status=newStatus;if(newStatus==='done'&&t.progress<100)t.progress=100;if(newStatus==='todo'&&t.progress===100)t.progress=0;
    saveState();renderKanban();rerenderStream(p.id);refreshProgress(p.id);_dragTid=null;toast('✓ Statut mis à jour','ok');
}

/* Kanban card actions */
function onKanbanSlider(el,tid){
    const v=parseInt(el.value);const found=findTaskGlobal(tid);if(!found)return;
    const prevStatus=found.task.status;found.task.progress=v;applyAutoStatus(found.task);
    const{task:t,phase:p,workItem:wi}=found;const statusChanged=t.status!==prevStatus;
    el.style.setProperty('--kpct',v+'%');const pctEl=document.getElementById('kpct-'+tid);if(pctEl)pctEl.textContent=v+'%';
    const card=document.getElementById('kcard-'+tid);
    if(card){const kb=card.querySelector('.kcard-status');if(kb){kb.className='kcard-status '+t.status;kb.innerHTML=`<span class="kbadge-dot"></span>${STATUS_LABELS[t.status]}`;} const kt=card.querySelector('.kcard-title');if(kt)kt.classList.toggle('status-done',t.status==='done');}
    saveState();
    const row=document.getElementById('trow-'+tid);if(row){const sl=row.querySelector('.task-slider');if(sl){sl.value=v;sl.style.setProperty('--pct',v+'%');}const pc=row.querySelector('.task-pct');if(pc)pc.textContent=v+'%';const b=row.querySelector('.badge');if(b){b.className='badge '+t.status;b.innerHTML=`<span class="badge-dot"></span>${STATUS_LABELS[t.status]}`;} const n=row.querySelector('.task-name');if(n)n.classList.toggle('status-done',t.status==='done');}
    refreshProgress(p.id);
}
function cycleStatusKanban(tid){const found=findTaskGlobal(tid);if(!found)return;const t=found.task;const avail=getAvailableStatuses(t.progress);if(avail.length<=1)return;const i=avail.indexOf(t.status);t.status=avail[(i+1)%avail.length];saveState();renderKanban();const row=document.getElementById('trow-'+tid);if(row){const b=row.querySelector('.badge');if(b){b.className='badge '+t.status;b.innerHTML=`<span class="badge-dot"></span>${STATUS_LABELS[t.status]}`;} const n=row.querySelector('.task-name');if(n)n.classList.toggle('status-done',t.status==='done');}refreshProgress(found.phase.id);}
function toggleNotesKanban(tid){const found=findTaskGlobal(tid);if(!found)return;found.task.showNotes=!found.task.showNotes;saveState();const card=document.getElementById('kcard-'+tid);if(!card)return;const{task:t,phase:p,workItem:wi}=found;const ti=wi.tasks.indexOf(t);const tmp=document.createElement('div');tmp.innerHTML=buildKanbanCardHtml(t,p,wi,ti);card.replaceWith(tmp.firstElementChild);setTimeout(()=>{const nc=document.getElementById('kcard-'+tid);if(nc)nc.querySelectorAll('.kcard-notes-ta').forEach(autoResize);},10);const hasN=!!(t.notes&&t.notes.trim());const row=document.getElementById('trow-'+tid);if(row){const btn=row.querySelector('.task-notes-btn');if(btn){btn.classList.toggle('active',t.showNotes||hasN);btn.textContent=hasN?'💬':'·';}}}
function updateNotesKanban(tid,val){const found=findTaskGlobal(tid);if(found){found.task.notes=val;saveState();}}
function updateTaskNameKanban(tid,val){const found=findTaskGlobal(tid);if(!found||!val.trim())return;found.task.name=val.trim();saveState();const row=document.getElementById('trow-'+tid);if(row){const n=row.querySelector('.task-name');if(n&&document.activeElement!==n)n.textContent=found.task.name;}}
function addTaskToColumn(status){
    if(!CAN_WRITE)return;
    const tp=_kanbanStreamFilter?findPhase(_kanbanStreamFilter):S.phases[0];if(!tp)return;
    let tw=_kanbanWIFilter?findWorkItem(tp.id,_kanbanWIFilter):tp.workItems[0];
    if(!tw){const wiId='wi_'+Date.now();tw={id:wiId,name:'Work Item par défaut',open:true,tasks:[]};tp.workItems.push(tw);}
    const id='task_'+Date.now();tw.tasks.push({id,name:'Nouvelle Task',type:'task',progress:0,status,notes:'',showNotes:false});
    saveState();renderKanban();rerenderStream(tp.id);refreshProgress(tp.id);
    setTimeout(()=>{const card=document.getElementById('kcard-'+id);if(card){const t=card.querySelector('.kcard-title');if(t){t.focus();selectAll(t);}}},40);
}

/* ─── UTILS ──────────────────────────────────────────────────────── */
function autoResize(ta){if(!ta)return;ta.style.height='auto';ta.style.height=ta.scrollHeight+'px';}
function selectAll(el){const r=document.createRange();r.selectNodeContents(el);const s=window.getSelection();s.removeAllRanges();s.addRange(r);}

/* ─── INIT ───────────────────────────────────────────────────────── */
function _roadmapInit() {
    loadState().then(() => {
        renderAll();
        setTimeout(() => document.querySelectorAll('.notes-ta').forEach(autoResize), 50);
    });
}
// Exécution immédiate si DOM déjà prêt (cas où le script est chargé après DOMContentLoaded
// car injecté en fin de body), sinon attendre l'événement.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', _roadmapInit);
} else {
    _roadmapInit();
}
