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

/* ═══════════════════════════════════════════════════════════
   PRD — Frontend SPA
   Sp3ctra Module Roadmap pour Dolibarr
   ----------------------------------------------------------
   Variables attendues (injectées par roadmap_prd.php) :
     window.PRD_API        → URL de l'API (api/prd_data.php?id=<roadmapId>)
     window.PRD_CAN_WRITE  → bool (droits d'édition)
     window.PRD_ROADMAP_ID → int
═══════════════════════════════════════════════════════════ */
'use strict';

(function () {
    const PRD_API   = window.PRD_API   || '';
    const CAN_WRITE = !!window.PRD_CAN_WRITE;
    const ROOT_ID   = 'prd-app';
    const MAIN_ID   = 'prd-main';

    let S = {};
    let _saveTimer = null;
    let _isSaving  = false;

    /* ═══════════════════════════════════════════════════════════
       LOAD / SAVE
    ═══════════════════════════════════════════════════════════ */
    async function loadState() {
        try {
            const res = await fetch(PRD_API, { credentials: 'same-origin' });
            if (res.ok) {
                S = await res.json();
                migrateState();
                return;
            }
        } catch (e) {
            console.error('[PRD] erreur chargement', e);
        }
        S = emptyDefaults();
    }

    function migrateState() {
        if (!S || typeof S !== 'object') S = emptyDefaults();
        if (!S.fields)      S.fields      = {};
        if (!S.sections)    S.sections    = [];
        if (!S.specs)       S.specs       = [];
        if (!S.personas)    S.personas    = [];
        if (!S.userStories) S.userStories = {};
        if (!S.checklists)  S.checklists  = {};
        if (!S.oosItems)    S.oosItems    = [];
        if (!S.version)     S.version     = '2.0';
    }

    function emptyDefaults() {
        return {
            version: '2.0', lastUpdated: new Date().toISOString().slice(0, 10),
            fields: {}, sections: [], specs: [], personas: [],
            userStories: {}, checklists: {}, oosItems: [],
        };
    }

    function saveState() {
        S.lastUpdated = new Date().toISOString().slice(0, 10);
        const dateEl = document.getElementById('prdHeaderDate');
        if (dateEl) dateEl.textContent = 'Màj ' + S.lastUpdated;
        if (!CAN_WRITE) return;
        clearTimeout(_saveTimer);
        _saveTimer = setTimeout(() => saveToServer(false), 1500);
    }

    async function saveToServer(showToast) {
        if (_isSaving || !CAN_WRITE) return;
        _isSaving = true;
        const btn = document.getElementById('prdBtnSave');
        if (btn) { btn.textContent = '⟳ Sauvegarde…'; btn.disabled = true; }
        try {
            const res = await fetch(PRD_API, {
                method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(S, null, 2),
            });
            if (res.ok) { if (showToast) toast('✓ PRD sauvegardé', 'ok'); }
            else        { toast('✗ Erreur sauvegarde', 'err'); }
        } catch (e) {
            toast('✗ Erreur réseau', 'err');
        } finally {
            _isSaving = false;
            if (btn) { btn.textContent = '💾 Sauvegarder'; btn.disabled = false; }
        }
    }

    /* ═══════════════════════════════════════════════════════════
       HELPERS
    ═══════════════════════════════════════════════════════════ */
    const h = s => (s == null ? '' : String(s))
        .replace(/&/g,'&amp;').replace(/</g,'&lt;')
        .replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const uid = () => '_' + Date.now() + '_' + Math.random().toString(36).slice(2, 7);

    function toast(msg, type) {
        const el = document.getElementById('prdToast');
        if (!el) return;
        el.textContent = msg;
        el.className = 'toast show ' + (type || '');
        clearTimeout(el._t);
        el._t = setTimeout(() => el.className = 'toast', 2600);
    }

    function selectAll(el) {
        const r = document.createRange(); r.selectNodeContents(el);
        const s = window.getSelection(); s.removeAllRanges(); s.addRange(r);
    }

    /* ═══════════════════════════════════════════════════════════
       STATUS CYCLE
    ═══════════════════════════════════════════════════════════ */
    const ST_CYCLE   = ['defined', 'partial', 'discuss', 'todo'];
    const ST_LABELS  = { defined: 'Défini', partial: 'Partiel', discuss: 'En discussion', todo: 'À définir' };
    const ST_CLASSES = { defined: 'st-defined', partial: 'st-partial', discuss: 'st-discuss', todo: 'st-todo' };

    function cycleSectionStatus(si, el) {
        const sec = S.sections[si]; if (!sec) return;
        const ci = ST_CYCLE.indexOf(sec.status);
        sec.status = ST_CYCLE[(ci + 1) % ST_CYCLE.length];
        el.className = 'status-tag ' + ST_CLASSES[sec.status];
        el.innerHTML = '<span class="status-tag-dot"></span>' + ST_LABELS[sec.status];
        saveState();
    }

    function cycleItemStatus(si, ii, el) {
        const item = S.sections[si] && S.sections[si].items[ii];
        if (!item) return;
        const cur = item.status || 'todo';
        const ci = ST_CYCLE.indexOf(cur);
        item.status = ST_CYCLE[(ci + 1) % ST_CYCLE.length];
        el.className = 'status-tag ' + ST_CLASSES[item.status];
        el.innerHTML = '<span class="status-tag-dot"></span>' + ST_LABELS[item.status];
        const fieldBody = el.closest('.field-group') && el.closest('.field-group').querySelector('.field-body');
        if (fieldBody) {
            if (item.status === 'defined') fieldBody.removeAttribute('data-status');
            else fieldBody.setAttribute('data-status', item.status);
        }
        saveState();
    }

    function toggleSection(si) {
        const sec = S.sections[si]; if (!sec) return;
        sec.collapsed = !sec.collapsed;
        const el = document.getElementById(sec.id);
        if (el) el.classList.toggle('collapsed', sec.collapsed);
        saveState();
    }

    /* ═══════════════════════════════════════════════════════════
       RENDER
    ═══════════════════════════════════════════════════════════ */
    function renderAll() {
        const main = document.getElementById(MAIN_ID);
        if (!main) return;
        let out = '';

        out += '<div class="page-title-bar">';
        out += '<span class="page-title">' + h(S.title || 'Product Requirements Document') + '</span>';
        out += '<span class="page-subtitle">v' + h(S.version || '2.0') + ' · Màj ' + h(S.lastUpdated || '—') + '</span>';
        out += '</div>';

        out += '<div class="toc-bar"><span class="toc-label">Sections</span>';
        out += S.sections.map((sec, i) =>
            '<a class="toc-link" href="#' + sec.id + '">' + (i + 1) + ' · ' + h(sec.title) + '</a>'
        ).join('');
        out += '</div>';

        S.sections.forEach((sec, si) => out += renderSection(sec, si));

        if (CAN_WRITE) {
            out += '<div class="add-section" onclick="PRD.addSection()">+ Ajouter une section</div>';
        }

        main.innerHTML = out;

        const dateEl = document.getElementById('prdHeaderDate');
        if (dateEl) dateEl.textContent = 'Màj ' + (S.lastUpdated || '—');
    }

    function renderSection(sec, si) {
        const num   = String(si + 1).padStart(2, '0');
        const stCls = ST_CLASSES[sec.status] || 'st-todo';
        const stLbl = ST_LABELS[sec.status]  || 'À définir';
        const collapsed = sec.collapsed ? ' collapsed' : '';

        let bodyHTML = '';
        (sec.items || []).forEach((item, ii) => bodyHTML += renderItem(item, si, ii));

        if (CAN_WRITE) {
            bodyHTML += '<div class="add-item-bar">'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'field\')">+ Champ texte</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'divider\')">+ Sous-titre</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'user-stories\')">+ User Stories</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'checklist\')">+ Checklist</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'spec-grid\')">+ Specs</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'persona-grid\')">+ Personas</button>'
                + '<button class="add-item-btn" onclick="PRD.addItem(' + si + ',\'oos-list\')">+ Hors scope</button>'
                + '</div>';
        }

        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';

        return '<div class="prd-section' + collapsed + '" id="' + h(sec.id) + '">'
            + '<div class="section-head" onclick="PRD.toggleSection(' + si + ')">'
            +   '<span class="section-icon"' + editAttr
            +     ' onclick="event.stopPropagation()"'
            +     ' onblur="PRD.updateSectionIcon(' + si + ', this.textContent.trim())"'
            +     ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(sec.icon) + '</span>'
            +   '<span class="section-num">' + num + '</span>'
            +   '<span class="section-title"' + editAttr
            +     ' onclick="event.stopPropagation()"'
            +     ' onblur="PRD.updateSectionTitle(' + si + ', this.textContent.trim())"'
            +     ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(sec.title) + '</span>'
            +   '<span class="status-tag ' + stCls + '" onclick="event.stopPropagation();'
            +     (CAN_WRITE ? 'PRD.cycleSectionStatus(' + si + ', this)' : '') + '">'
            +     '<span class="status-tag-dot"></span>' + stLbl + '</span>'
            +   (CAN_WRITE ? (
                '<div class="section-actions" onclick="event.stopPropagation()">'
                +   '<button class="sa-btn" onclick="PRD.moveSection(' + si + ',-1)" title="Monter">↑</button>'
                +   '<button class="sa-btn" onclick="PRD.moveSection(' + si + ',1)" title="Descendre">↓</button>'
                +   '<button class="sa-btn sa-del" onclick="PRD.deleteSection(' + si + ')" title="Supprimer">✕</button>'
                + '</div>'
            ) : '')
            +   '<span class="section-chevron">▼</span>'
            + '</div>'
            + '<div class="section-body">' + bodyHTML + '</div>'
            + '</div>';
    }

    function renderItem(item, si, ii) {
        switch (item.type) {
            case 'field':         return renderField(item, si, ii);
            case 'divider':       return renderDivider(item, si, ii);
            case 'spec-grid':     return renderSpecGrid(si, ii);
            case 'persona-grid':  return renderPersonaGrid(si, ii);
            case 'user-stories':  return renderUserStoriesBlock(item, si, ii);
            case 'checklist':     return renderChecklistBlock(item, si, ii);
            case 'oos-list':      return renderOOSBlock(si, ii);
            default: return '';
        }
    }

    function renderField(item, si, ii) {
        const content = S.fields[item.key] != null ? h(S.fields[item.key]) : '';
        const statusAttr = (item.status && item.status !== 'defined') ? ' data-status="' + item.status + '"' : '';
        const statusTag = item.status
            ? '<span class="status-tag ' + (ST_CLASSES[item.status] || 'st-todo') + '"'
              + (CAN_WRITE ? ' onclick="PRD.cycleItemStatus(' + si + ',' + ii + ',this)"' : '')
              + '><span class="status-tag-dot"></span>' + (ST_LABELS[item.status] || 'À définir') + '</span>'
            : '';
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        return '<div class="field-group">'
            + '<div class="field-header">'
            +   '<span class="field-label"' + editAttr
            +     ' onblur="PRD.updateItemLabel(' + si + ',' + ii + ',this.textContent.trim())"'
            +     ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(item.label) + '</span>'
            +   statusTag
            +   (CAN_WRITE ? '<button class="item-del" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer">✕</button>' : '')
            + '</div>'
            + '<div class="field-body"' + editAttr + ' data-key="' + h(item.key) + '"' + statusAttr
            +     ' data-placeholder="Saisissez du contenu…"'
            +     ' onblur="PRD.updateFieldContent(\'' + h(item.key) + '\', this.innerText)">' + content + '</div>'
            + '</div>';
    }

    function renderDivider(item, si, ii) {
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        return '<div class="divider-wrap">'
            + '<div class="sub-divider"' + editAttr
            +   ' onblur="PRD.updateDividerText(' + si + ',' + ii + ',this.textContent.trim())"'
            +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(item.text) + '</div>'
            + (CAN_WRITE ? '<button class="item-del" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer">✕</button>' : '')
            + '</div>';
    }

    function renderSpecGrid(si, ii) {
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        let cards = (S.specs || []).map((sp, i) =>
            '<div class="spec-card">'
          + '<div class="spec-card-key"' + editAttr
          +   ' onblur="PRD.updateSpec(' + i + ',\'key\',this.textContent.trim())"'
          +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(sp.key) + '</div>'
          + '<div class="spec-card-val"' + editAttr
          +   ' onblur="PRD.updateSpec(' + i + ',\'val\',this.innerText.trim())"'
          +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(sp.val) + '</div>'
          + (CAN_WRITE ? '<button class="spec-del" onclick="PRD.deleteSpec(' + i + ')" title="Supprimer">✕</button>' : '')
          + '</div>'
        ).join('');
        return '<div class="spec-grid">' + cards + '</div>'
            + (CAN_WRITE ? '<div class="add-row" onclick="PRD.addSpec()"> Ajouter une spécification</div>' : '')
            + (CAN_WRITE ? '<div style="text-align:right;margin-top:-8px"><button class="item-del" style="opacity:.4;display:inline-flex" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer le bloc">✕ bloc</button></div>' : '');
    }

    const PERSONA_COLORS = ['#1C2B41','#2E2157','#164B35','#342700','#42221F'];
    function renderPersonaGrid(si, ii) {
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        let cards = (S.personas || []).map((p, i) =>
            '<div class="persona-card">'
          + (CAN_WRITE ? '<button class="persona-del" onclick="PRD.deletePersona(' + i + ')" title="Supprimer">✕</button>' : '')
          + '<div class="persona-card-header">'
          +   '<div class="persona-avatar"' + editAttr
          +     ' style="background:' + PERSONA_COLORS[i % PERSONA_COLORS.length] + '"'
          +     ' onblur="PRD.updatePersona(' + i + ',\'emoji\',this.textContent.trim())"'
          +     ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(p.emoji || '👤') + '</div>'
          +   '<div>'
          +     '<div class="persona-name"' + editAttr
          +       ' onblur="PRD.updatePersona(' + i + ',\'name\',this.innerText.trim())"'
          +       ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(p.name) + '</div>'
          +     '<div class="persona-role"' + editAttr
          +       ' onblur="PRD.updatePersona(' + i + ',\'role\',this.innerText.trim())">' + h(p.role) + '</div>'
          +   '</div>'
          + '</div>'
          + '<div class="persona-needs"' + editAttr
          +   ' onblur="PRD.updatePersona(' + i + ',\'needs\',this.innerText.trim())">' + h(p.needs) + '</div>'
          + '</div>'
        ).join('');
        return '<div class="persona-grid">' + cards + '</div>'
            + (CAN_WRITE ? '<div class="add-row" onclick="PRD.addPersona()"> Ajouter un profil utilisateur</div>' : '')
            + (CAN_WRITE ? '<div style="text-align:right;margin-top:-8px"><button class="item-del" style="opacity:.4;display:inline-flex" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer le bloc">✕ bloc</button></div>' : '');
    }

    function renderUserStoriesBlock(item, si, ii) {
        const key = item.usKey;
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        const stories = (S.userStories[key]) || [];
        let rows = stories.map((us, i) =>
            '<tr>'
          + '<td' + editAttr + ' onblur="PRD.updateUS(\'' + key + '\',' + i + ',\'actor\',this.innerText)" onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(us.actor) + '</td>'
          + '<td' + editAttr + ' onblur="PRD.updateUS(\'' + key + '\',' + i + ',\'action\',this.innerText)" onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(us.action) + '</td>'
          + '<td' + editAttr + ' onblur="PRD.updateUS(\'' + key + '\',' + i + ',\'benefit\',this.innerText)" onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(us.benefit) + '</td>'
          + '<td><span class="status-tag ' + (ST_CLASSES[us.status] || 'st-todo') + '"'
          +   (CAN_WRITE ? ' onclick="PRD.cycleUSStatus(\'' + key + '\',' + i + ',this)"' : '') + '>'
          +   '<span class="status-tag-dot"></span>' + (ST_LABELS[us.status] || 'À définir') + '</span></td>'
          + (CAN_WRITE ? '<td><button class="us-del" onclick="PRD.deleteUS(\'' + key + '\',' + i + ')" title="Supprimer">✕</button></td>' : '<td></td>')
          + '</tr>'
        ).join('');
        return '<div class="us-table-wrap">'
            + '<table class="us-table">'
            +   '<thead><tr>'
            +     '<th style="width:15%">En tant que…</th>'
            +     '<th style="width:30%">Je veux…</th>'
            +     '<th style="width:35%">Afin de…</th>'
            +     '<th style="width:14%">Statut</th>'
            +     '<th style="width:30px"></th>'
            +   '</tr></thead>'
            +   '<tbody>' + rows + '</tbody>'
            + '</table>'
            + (CAN_WRITE ? '<div class="add-row" onclick="PRD.addUS(\'' + key + '\')"> Ajouter une user story</div>' : '')
            + '</div>'
            + (CAN_WRITE ? '<div style="text-align:right;margin-top:-8px"><button class="item-del" style="opacity:.4;display:inline-flex" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer le bloc">✕ bloc</button></div>' : '');
    }

    function renderChecklistBlock(item, si, ii) {
        const key = item.clKey;
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        const items = (S.checklists[key]) || [];
        let checks = items.map((ci, i) =>
            '<div class="check-item ' + (ci.checked ? 'checked' : '') + '">'
          + '<input type="checkbox" class="check-cb" ' + (ci.checked ? 'checked' : '') + (CAN_WRITE ? '' : ' disabled')
          +   ' onchange="PRD.toggleCheck(\'' + key + '\',' + i + ',this.checked)">'
          + '<div class="check-text"' + editAttr
          +   ' onblur="PRD.updateCheck(\'' + key + '\',' + i + ',this.innerText)"'
          +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(ci.text) + '</div>'
          + (CAN_WRITE ? '<button class="check-del" onclick="PRD.deleteCheck(\'' + key + '\',' + i + ')" title="Supprimer">✕</button>' : '')
          + '</div>'
        ).join('');
        return '<div class="checklist">' + checks + '</div>'
            + (CAN_WRITE ? '<div class="add-check" onclick="PRD.addCheck(\'' + key + '\')"> Ajouter un élément</div>' : '')
            + (CAN_WRITE ? '<div style="text-align:right;margin-top:-8px"><button class="item-del" style="opacity:.4;display:inline-flex" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer le bloc">✕ bloc</button></div>' : '');
    }

    function renderOOSBlock(si, ii) {
        const editAttr = CAN_WRITE ? ' contenteditable="true"' : '';
        let items = (S.oosItems || []).map((txt, i) =>
            '<div class="oos-item">'
          + '<span class="oos-icon">✕</span>'
          + '<div class="oos-text"' + editAttr
          +   ' onblur="PRD.updateOOS(' + i + ',this.innerText)"'
          +   ' onkeydown="if(event.key===\'Enter\'){event.preventDefault();this.blur();}">' + h(txt) + '</div>'
          + (CAN_WRITE ? '<button class="oos-del" onclick="PRD.deleteOOS(' + i + ')" title="Supprimer">✕</button>' : '')
          + '</div>'
        ).join('');
        return '<div class="oos-list">' + items + '</div>'
            + (CAN_WRITE ? '<div class="add-oos" onclick="PRD.addOOS()"> Ajouter un élément hors scope</div>' : '')
            + (CAN_WRITE ? '<div style="text-align:right;margin-top:-8px"><button class="item-del" style="opacity:.4;display:inline-flex" onclick="PRD.deleteItem(' + si + ',' + ii + ')" title="Supprimer le bloc">✕ bloc</button></div>' : '');
    }

    /* ═══════════════════════════════════════════════════════════
       CRUD — Sections / Items / Fields / Specs / Personas / US / Checklists / OOS
    ═══════════════════════════════════════════════════════════ */
    function addSection() {
        const id = 'sec' + uid();
        S.sections.push({
            id, icon: '📝', title: 'Nouvelle section', status: 'todo',
            collapsed: false, items: [],
        });
        saveState(); renderAll();
        setTimeout(() => {
            const el = document.querySelector('#' + id + ' .section-title');
            if (el) { el.focus(); selectAll(el); }
        }, 50);
        toast('Section ajoutée');
    }

    function deleteSection(si) {
        const sec = S.sections[si];
        if (!sec || !confirm('Supprimer la section « ' + sec.title + ' » et tout son contenu ?')) return;
        S.sections.splice(si, 1);
        saveState(); renderAll();
        toast('Section supprimée');
    }

    function moveSection(si, dir) {
        const target = si + dir;
        if (target < 0 || target >= S.sections.length) return;
        const tmp = S.sections[si];
        S.sections[si] = S.sections[target];
        S.sections[target] = tmp;
        saveState(); renderAll();
    }

    function updateSectionTitle(si, val) {
        const sec = S.sections[si]; if (!sec) return;
        sec.title = val || 'Sans titre';
        saveState();
        // Ne pas re-render pour ne pas perdre le focus
    }
    function updateSectionIcon(si, val) {
        const sec = S.sections[si]; if (!sec) return;
        sec.icon = val || '📝';
        saveState();
    }

    function addItem(si, type) {
        const sec = S.sections[si]; if (!sec) return;
        let newItem;
        switch (type) {
            case 'field': {
                const key = 'field' + uid();
                S.fields[key] = '';
                newItem = { type: 'field', label: 'Nouveau champ', key, status: 'todo' };
                break;
            }
            case 'divider':
                newItem = { type: 'divider', text: 'Nouveau sous-titre' }; break;
            case 'user-stories': {
                const usKey = 'us' + uid();
                S.userStories[usKey] = [];
                newItem = { type: 'user-stories', usKey };
                break;
            }
            case 'checklist': {
                const clKey = 'cl' + uid();
                S.checklists[clKey] = [];
                newItem = { type: 'checklist', clKey };
                break;
            }
            case 'spec-grid':    newItem = { type: 'spec-grid' }; break;
            case 'persona-grid': newItem = { type: 'persona-grid' }; break;
            case 'oos-list':     newItem = { type: 'oos-list' }; break;
            default: return;
        }
        sec.items.push(newItem);
        saveState(); renderAll();
        toast('Élément ajouté');
    }

    function deleteItem(si, ii) {
        const sec = S.sections[si]; if (!sec) return;
        const item = sec.items[ii]; if (!item) return;
        if (!confirm('Supprimer cet élément ?')) return;
        if (item.type === 'field' && item.key)        delete S.fields[item.key];
        if (item.type === 'user-stories' && item.usKey) delete S.userStories[item.usKey];
        if (item.type === 'checklist' && item.clKey)    delete S.checklists[item.clKey];
        sec.items.splice(ii, 1);
        saveState(); renderAll();
        toast('Élément supprimé');
    }

    function updateItemLabel(si, ii, val) {
        const item = S.sections[si] && S.sections[si].items[ii]; if (!item) return;
        item.label = val || 'Sans titre';
        saveState();
    }
    function updateDividerText(si, ii, val) {
        const item = S.sections[si] && S.sections[si].items[ii]; if (!item) return;
        item.text = val || 'Sous-titre';
        saveState();
    }
    function updateFieldContent(key, val) {
        S.fields[key] = (val || '').trim();
        saveState();
    }

    function addSpec() { S.specs.push({ key: 'Nouveau', val: 'À définir' }); saveState(); renderAll(); toast('Spécification ajoutée'); }
    function deleteSpec(i) { S.specs.splice(i, 1); saveState(); renderAll(); }
    function updateSpec(i, field, val) { if (S.specs[i]) { S.specs[i][field] = (val || '').trim(); saveState(); } }

    function addPersona() {
        S.personas.push({ id: 'p' + uid(), emoji: '👤', name: 'Nouveau profil', role: 'Rôle', needs: 'Besoins à décrire…' });
        saveState(); renderAll(); toast('Persona ajouté');
    }
    function deletePersona(i) {
        if (!confirm('Supprimer ce profil utilisateur ?')) return;
        S.personas.splice(i, 1); saveState(); renderAll(); toast('Persona supprimé');
    }
    function updatePersona(i, field, val) {
        if (S.personas[i]) { S.personas[i][field] = (val || '').trim(); saveState(); }
    }

    function addUS(key) {
        if (!S.userStories[key]) S.userStories[key] = [];
        S.userStories[key].push({ id: 'us' + uid(), actor: 'Utilisateur', action: '', benefit: '', status: 'todo' });
        saveState(); renderAll();
    }
    function deleteUS(key, i) {
        if (S.userStories[key]) { S.userStories[key].splice(i, 1); saveState(); renderAll(); toast('User story supprimée'); }
    }
    function updateUS(key, i, field, val) {
        if (S.userStories[key] && S.userStories[key][i]) { S.userStories[key][i][field] = (val || '').trim(); saveState(); }
    }
    function cycleUSStatus(key, i, el) {
        const us = S.userStories[key] && S.userStories[key][i]; if (!us) return;
        const ci = ST_CYCLE.indexOf(us.status);
        us.status = ST_CYCLE[(ci + 1) % ST_CYCLE.length];
        el.className = 'status-tag ' + ST_CLASSES[us.status];
        el.innerHTML = '<span class="status-tag-dot"></span>' + ST_LABELS[us.status];
        saveState();
    }

    function addCheck(key) {
        if (!S.checklists[key]) S.checklists[key] = [];
        S.checklists[key].push({ id: 'c' + uid(), text: 'Nouvel élément', checked: false });
        saveState(); renderAll();
    }
    function deleteCheck(key, i) {
        if (S.checklists[key]) { S.checklists[key].splice(i, 1); saveState(); renderAll(); }
    }
    function updateCheck(key, i, val) {
        if (S.checklists[key] && S.checklists[key][i]) { S.checklists[key][i].text = (val || '').trim(); saveState(); }
    }
    function toggleCheck(key, i, val) {
        if (!CAN_WRITE) return;
        if (S.checklists[key] && S.checklists[key][i]) {
            S.checklists[key][i].checked = !!val;
            const el = event && event.target && event.target.closest('.check-item');
            if (el) el.classList.toggle('checked', !!val);
            saveState();
        }
    }

    function addOOS()       { S.oosItems.push('Nouvel élément hors scope'); saveState(); renderAll(); }
    function deleteOOS(i)   { S.oosItems.splice(i, 1); saveState(); renderAll(); toast('Élément supprimé'); }
    function updateOOS(i, val) { if (S.oosItems) { S.oosItems[i] = (val || '').trim(); saveState(); } }

    /* ═══════════════════════════════════════════════════════════
       IMPORT / EXPORT
    ═══════════════════════════════════════════════════════════ */
    function exportDownload() {
        const blob = new Blob([JSON.stringify(S, null, 2)], { type: 'application/json' });
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = 'prd_data_' + (window.PRD_ROADMAP_ID || '') + '.json';
        a.click();
        URL.revokeObjectURL(url);
        toast('✓ JSON téléchargé', 'ok');
    }

    function importJSON(inp) {
        const file = inp.files[0]; if (!file) return;
        const reader = new FileReader();
        reader.onload = async e => {
            try {
                S = JSON.parse(e.target.result);
                migrateState();
                renderAll();
                await saveToServer(true);
            } catch (err) { toast('✗ JSON invalide', 'err'); }
        };
        reader.readAsText(file);
        inp.value = '';
    }

    /* ═══════════════════════════════════════════════════════════
       PUBLIC API
    ═══════════════════════════════════════════════════════════ */
    window.PRD = {
        // Loaders
        loadState, renderAll, saveToServer,
        // Sections
        toggleSection, addSection, deleteSection, moveSection,
        cycleSectionStatus, updateSectionTitle, updateSectionIcon,
        // Items
        addItem, deleteItem, cycleItemStatus, updateItemLabel,
        updateDividerText, updateFieldContent,
        // Specs
        addSpec, deleteSpec, updateSpec,
        // Personas
        addPersona, deletePersona, updatePersona,
        // User stories
        addUS, deleteUS, updateUS, cycleUSStatus,
        // Checklists
        addCheck, deleteCheck, updateCheck, toggleCheck,
        // OOS
        addOOS, deleteOOS, updateOOS,
        // I/O
        exportDownload, importJSON,
    };

    /* ═══════════════════════════════════════════════════════════
       INIT
    ═══════════════════════════════════════════════════════════ */
    document.addEventListener('DOMContentLoaded', () => {
        loadState().then(() => renderAll());
    });
})();
