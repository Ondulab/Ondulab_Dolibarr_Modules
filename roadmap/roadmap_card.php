<?php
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
 * Page — Fiche Roadmap (Vue Gantt / Liste / Kanban)
 * Dolibarr Module Roadmap — Sp3ctra
 */

// ── Bootstrap Dolibarr — chemin absolu via __DIR__ ──────────────────────
$res = 0;
$dolMain = realpath(__DIR__ . '/../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
require_once dol_buildpath('/roadmap/class/roadmap.class.php', 0);

// ── Droits ──────────────────────────────────────────────────────────────
if (!isModEnabled('roadmap')) accessforbidden('Module Roadmap non activé');
if (!$user->hasRight('roadmap', 'read')) accessforbidden();

// ── Langues & paramètres ─────────────────────────────────────────────────
$langs->loadLangs(['roadmap@roadmap']);
$action = GETPOST('action', 'aZ09');
$id     = (int) GETPOST('id', 'int');

$roadmap = new Roadmap($db);

// ── ACTION : création ────────────────────────────────────────────────────
if ($action === 'create' && $user->hasRight('roadmap', 'write')) {
    if (GETPOST('confirm_create', 'alpha') === 'yes' && $_SERVER['REQUEST_METHOD'] === 'POST') {
        $roadmap->label          = GETPOST('label', 'alphanohtml');
        $roadmap->fk_product     = (int) GETPOST('fk_product', 'int') ?: null;
        $roadmap->timeline_start = GETPOST('timeline_start', 'alpha');
        $roadmap->timeline_end   = GETPOST('timeline_end', 'alpha');
        $roadmap->description    = GETPOST('description', 'restricthtml');
        $roadmap->status         = Roadmap::STATUS_ACTIVE;

        $newId = $roadmap->create($user);
        if ($newId > 0) {
            setEventMessages($langs->trans('RoadmapCreated'), null, 'mesgs');
            header('Location: roadmap_card.php?id=' . $newId);
            exit;
        } else {
            setEventMessages($roadmap->error, null, 'errors');
        }
    }

    $title = $langs->trans('NewRoadmap');
    llxHeader('', $title, '', '', 0, 0, [], ['css/roadmap.css']);
    print load_fiche_titre($title, '', 'roadmap@roadmap');
    print '<form method="POST" action="roadmap_card.php?action=create">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="confirm_create" value="yes">';
    print dol_get_fiche_head([], '', $langs->trans('NewRoadmap'));
    print '<table class="border centpercent tableforfieldcreate">';
    print '<tr><td class="titlefieldcreate fieldrequired">' . $langs->trans('RoadmapLabel') . '</td>';
    print '<td><input type="text" name="label" class="minwidth300 maxwidth500" required value="'
        . dol_escape_htmltag(GETPOSTISSET('label') ? GETPOST('label') : 'Roadmap ' . date('Y')) . '"></td></tr>';
    require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
    $form = new Form($db);
    print '<tr><td>' . $langs->trans('RoadmapProduct') . '</td><td>';
    $form->select_produits(GETPOST('fk_product', 'int'), 'fk_product', '', 0, 0, 1, 2, '', 0, [], 0, '', 0, 'maxwidth300', 0, '', null, 1);
    print '</td></tr>';
    print '<tr><td>' . $langs->trans('RoadmapTimelineStart') . '</td>';
    print '<td><input type="month" name="timeline_start" class="minwidth150" value="'
        . dol_escape_htmltag(GETPOSTISSET('timeline_start') ? GETPOST('timeline_start') : date('Y-m')) . '"></td></tr>';
    print '<tr><td>' . $langs->trans('RoadmapTimelineEnd') . '</td>';
    print '<td><input type="month" name="timeline_end" class="minwidth150" value="'
        . dol_escape_htmltag(GETPOSTISSET('timeline_end') ? GETPOST('timeline_end') : date('Y-m', strtotime('+12 months'))) . '"></td></tr>';
    print '<tr><td class="tdtop">' . $langs->trans('RoadmapDescription') . '</td>';
    print '<td><textarea name="description" class="minwidth400" rows="3">' . dol_escape_htmltag(GETPOST('description'), 0, 1) . '</textarea></td></tr>';
    print '</table>';
    print dol_get_fiche_end();
    print '<div class="center"><input type="submit" class="button buttonload" value="' . $langs->trans('Create') . '">';
    print ' &nbsp; <a class="button button-cancel" href="roadmap_list.php">' . $langs->trans('Cancel') . '</a></div>';
    print '</form>';
    llxFooter(); $db->close(); exit;
}

// ── Chargement roadmap ────────────────────────────────────────────────────
if ($id <= 0) { header('Location: roadmap_list.php'); exit; }
$ret = $roadmap->fetch($id);
if ($ret <= 0) {
    setEventMessages($langs->trans('NoRoadmapFound'), null, 'errors');
    header('Location: roadmap_list.php'); exit;
}

if ($action === 'setstatus' && $user->hasRight('roadmap', 'write')) {
    $roadmap->status = (int) GETPOST('status', 'int');
    $roadmap->update($user);
    header('Location: roadmap_card.php?id=' . $id); exit;
}

// ── Variables JS ─────────────────────────────────────────────────────────
$canWrite = $user->hasRight('roadmap', 'write') ? 'true' : 'false';
// URLs RELATIVES à la page actuelle (/compta/custom/roadmap/roadmap_card.php)
// Évite les soucis de configuration dol_main_url_root_alt sur OVH mutualisé
$apiUrl  = 'api/roadmap_data.php?id=' . $id;
$jsUrl   = 'js/roadmap.js';
$cssUrl  = 'css/roadmap.css';
$title   = $roadmap->ref . ' — ' . $roadmap->label;

// ── Onglets ───────────────────────────────────────────────────────────────
require_once dol_buildpath('/roadmap/lib/roadmap.lib.php', 0);
$head = roadmapPrepareHead($roadmap);

// CSS chargé via llxHeader. Le JS est injecté manuellement plus bas pour permettre
// l'usage d'un cache-buster (?v=mtime) basé sur le timestamp du fichier.
llxHeader('', $title, '', '', 0, 0, [], [$cssUrl]);

print dol_get_fiche_head($head, 'roadmap', $langs->trans('Roadmap'), -1, 'roadmap@roadmap');

// ── Meta bar ─────────────────────────────────────────────────────────────
print '<div class="rm-meta-bar">';
print '<span class="rm-ref">' . dol_escape_htmltag($roadmap->ref) . '</span>';
print '<span class="rm-sep">·</span>';
print '<span class="rm-label">' . dol_escape_htmltag($roadmap->label) . '</span>';
if ($roadmap->product_ref) {
    print '<span class="rm-sep">·</span><span class="rm-product">🔧 ' . dol_escape_htmltag($roadmap->product_ref);
    if ($roadmap->product_label) print ' — ' . dol_escape_htmltag($roadmap->product_label);
    print '</span>';
}
print '<span class="rm-sep">·</span>' . $roadmap->getLibStatutBadge();
if ($user->hasRight('roadmap', 'write')) {
    print ' &nbsp;<a href="roadmap_card.php?id=' . $id . '&action=setstatus&status='
        . ($roadmap->status == Roadmap::STATUS_ACTIVE ? Roadmap::STATUS_ARCHIVED : Roadmap::STATUS_ACTIVE)
        . '&token=' . newToken() . '" class="rm-status-toggle">'
        . ($roadmap->status == Roadmap::STATUS_ACTIVE ? '📦 Archiver' : '✅ Réactiver') . '</a>';
}
print '</div>';
print dol_get_fiche_end();

// ── Variables JS + chargement du script SPA ─────────────────────────────
print '<script>';
print 'window.ROADMAP_ID    = ' . $id . ';';
print 'window.ROADMAP_API   = ' . json_encode($apiUrl) . ';';
print 'window.CAN_WRITE     = ' . $canWrite . ';';
print 'window.ROADMAP_LABEL = ' . json_encode($roadmap->label) . ';';
print 'window.ROADMAP_REF   = ' . json_encode($roadmap->ref) . ';';
print 'window.TL_START      = ' . json_encode($roadmap->timeline_start ?: '2026-01') . ';';
print 'window.TL_END        = ' . json_encode($roadmap->timeline_end   ?: '2027-01') . ';';
print '</script>';
// Cache-buster basé sur le timestamp de modification du fichier JS
$jsFile = __DIR__ . '/js/roadmap.js';
$jsVer = file_exists($jsFile) ? filemtime($jsFile) : time();
print '<script src="' . htmlspecialchars($jsUrl . '?v=' . $jsVer, ENT_QUOTES) . '" defer></script>';
?>
<div id="roadmap-app">
    <div class="rm-toast" id="toast"></div>
    <div class="rm-controls">
        <div class="rm-controls-left">
            <span class="hprog-label">Global</span>
            <div class="hprog-track"><div class="hprog-fill" id="hprogFill" style="width:0%"></div></div>
            <span class="hprog-pct" id="hprogPct">0%</span>
            <span class="rm-updated" id="headerDate"></span>
        </div>
        <div class="rm-controls-right">
            <div class="view-toggle">
                <button class="view-btn active" id="btnViewList" onclick="setView('list')">☰ Liste</button>
                <button class="view-btn" id="btnViewKanban" onclick="setView('kanban')">⊞ Kanban</button>
            </div>
            <?php if ($canWrite === 'true'): ?>
            <label class="rm-btn rm-btn-subtle">↑ Import<input type="file" accept=".json" style="display:none" onchange="importJSON(this)"></label>
            <?php endif; ?>
            <button class="rm-btn rm-btn-subtle" onclick="exportDownload()">↓ Export</button>
            <?php if ($canWrite === 'true'): ?>
            <button class="rm-btn rm-btn-primary" id="btnSave" onclick="saveToServer(true)">💾 Sauvegarder</button>
            <?php endif; ?>
        </div>
    </div>
    <div class="rm-page-title-bar">
        <span class="rm-page-title"><?= dol_escape_htmltag($roadmap->label) ?></span>
        <span class="rm-page-subtitle"><?= dol_escape_htmltag(($roadmap->timeline_start ?: '?') . ' → ' . ($roadmap->timeline_end ?: '?')) ?></span>
    </div>
    <div class="summary-grid" id="summaryGrid"></div>
    <div id="listSection">
        <div class="section-box" id="ganttBox" style="margin-bottom:16px">
            <div class="section-head" onclick="toggleBox('ganttBox')">
                <span class="section-head-icon">📅</span>
                <span class="section-head-title">Timeline Gantt</span>
                <span class="section-head-chevron up" id="ganttChev">▼</span>
            </div>
            <div class="section-body" id="ganttBody">
                <div class="gantt-wrap"><div class="gantt-inner" id="ganttInner"></div></div>
            </div>
        </div>
        <div id="phasesRoot" style="display:flex;flex-direction:column;gap:16px"></div>
        <?php if ($canWrite === 'true'): ?>
        <div class="add-phase-row" onclick="addPhase()" style="margin-top:16px"> Ajouter un Stream</div>
        <?php endif; ?>
        <div class="section-box" id="riskBox" style="margin-top:16px">
            <div class="section-head" onclick="toggleBox('riskBox')">
                <span class="section-head-icon">⚠️</span>
                <span class="section-head-title">Registre des Risques</span>
                <span class="section-head-chevron up" id="riskChev">▼</span>
            </div>
            <div class="section-body" id="riskBody">
                <table class="risk-table">
                    <thead><tr><th style="width:28%">Risque</th><th style="width:10%">Proba</th><th style="width:10%">Impact</th><th style="width:9%">Statut</th><th>Mitigation</th><th style="width:30px"></th></tr></thead>
                    <tbody id="riskTbody"></tbody>
                </table>
                <?php if ($canWrite === 'true'): ?>
                <div class="add-risk-row" onclick="addRisk()"> Ajouter un risque</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div id="kanbanSection" style="display:none;flex-direction:column;gap:14px">
        <div class="kanban-filter-bar" id="kanbanFilterBar"></div>
        <div class="kanban-board" id="kanbanBoard"></div>
    </div>
</div>
<?php
llxFooter();
$db->close();
