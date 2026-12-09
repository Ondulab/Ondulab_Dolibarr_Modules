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
 * Page — Liste des Roadmaps
 * Dolibarr Module Roadmap — Sp3ctra
 */

// ── Bootstrap Dolibarr — chemin absolu via __DIR__ ──────────────────────
$res = 0;
// Essais successifs avec __DIR__ comme base absolue
$dolMain = realpath(__DIR__ . '/../../main.inc.php');           // compta/custom/roadmap/../../ = compta/
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) {
    $dolMain = realpath(__DIR__ . '/../../../main.inc.php');     // 3 niveaux
    if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
}
if (!$res) {
    $dolMain = realpath(__DIR__ . '/../../../../main.inc.php');  // 4 niveaux
    if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
}
// Fallback CONTEXT_DOCUMENT_ROOT
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
    if (file_exists($f)) { $res = @include $f; }
}
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';
require_once dol_buildpath('/roadmap/class/roadmap.class.php', 0);

// ── Droits ──────────────────────────────────────────────────────────────
if (!isModEnabled('roadmap')) {
    accessforbidden('Module Roadmap non activé');
}
if (!$user->hasRight('roadmap', 'read')) {
    accessforbidden();
}

// ── Langues & variables ──────────────────────────────────────────────────
$langs->loadLangs(['roadmap@roadmap']);
$action = GETPOST('action', 'aZ09');
$search_label   = GETPOST('search_label', 'alpha');
$search_product = (int) GETPOST('search_product', 'int');
$search_status  = GETPOST('search_status', 'int');

// ── Action suppression ───────────────────────────────────────────────────
if ($action === 'delete' && $user->hasRight('roadmap', 'delete')) {
    $rmId = (int) GETPOST('id', 'int');
    if ($rmId > 0) {
        $rm = new Roadmap($db);
        $rm->id = $rmId;
        $rm->delete($user);
    }
    header('Location: roadmap_list.php');
    exit;
}

// ── Chargement liste ─────────────────────────────────────────────────────
$roadmap = new Roadmap($db);
$filters = [];
if ($search_label)   $filters['label']      = $search_label;
if ($search_product) $filters['fk_product'] = $search_product;
if ($search_status !== '' && $search_status >= 0) $filters['status'] = $search_status;

$list = $roadmap->fetchAll($filters);

// ── HTML ─────────────────────────────────────────────────────────────────
$title = $langs->trans('Roadmaps');
// URL CSS RELATIVE à la page (/compta/custom/roadmap/) — évite les soucis de
// configuration dol_main_url_root_alt sur certaines configs OVH mutualisé
llxHeader('', $title, '', '', 0, 0, [], ['css/roadmap.css']);

print load_fiche_titre($langs->trans('Roadmaps'), '', 'generic');

// ── Barre d'actions ──────────────────────────────────────────────────────
print '<div class="tabsAction">';
if ($user->hasRight('roadmap', 'write')) {
    print '<a class="butAction" href="roadmap_card.php?action=create">'
        . $langs->trans('NewRoadmap') . '</a>';
}
print '</div>';

// ── Table ─────────────────────────────────────────────────────────────────
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<thead><tr class="liste_titre">';
print '<th>'  . $langs->trans('RoadmapRef')      . '</th>';
print '<th>'  . $langs->trans('RoadmapLabel')    . '</th>';
print '<th>'  . $langs->trans('RoadmapProduct')  . '</th>';
print '<th>'  . $langs->trans('RoadmapTimeline') . '</th>';
print '<th class="center">' . $langs->trans('GlobalProgress') . '</th>';
print '<th class="center">' . $langs->trans('RoadmapStatus')  . '</th>';
print '<th></th>';
print '</tr></thead>';
print '<tbody>';

if (empty($list)) {
    print '<tr><td colspan="7" class="opacitymedium center">';
    print $langs->trans('NoRoadmapFound');
    if ($user->hasRight('roadmap', 'write')) {
        print ' — <a href="roadmap_card.php?action=create">' . $langs->trans('CreateFirstRoadmap') . '</a>';
    }
    print '</td></tr>';
} else {
    foreach ($list as $rm) {
        $progress = $rm->getGlobalProgress();
        print '<tr class="oddeven">';
        print '<td><a href="roadmap_card.php?id=' . $rm->id . '">' . dol_escape_htmltag($rm->ref) . '</a></td>';
        print '<td><a href="roadmap_card.php?id=' . $rm->id . '" class="tdoverflowmax200">' . dol_escape_htmltag($rm->label) . '</a></td>';
        print '<td>';
        if ($rm->product_ref) {
            print dol_escape_htmltag($rm->product_ref);
            if ($rm->product_label) print ' — ' . dol_escape_htmltag($rm->product_label);
        } else { print '<span class="opacitymedium">—</span>'; }
        print '</td>';
        $tl = ($rm->timeline_start ?: '') . ($rm->timeline_end ? ' → ' . $rm->timeline_end : '');
        print '<td>' . dol_escape_htmltag($tl ?: '—') . '</td>';
        print '<td class="center"><div style="display:flex;align-items:center;gap:8px;justify-content:center;">';
        print '<div style="width:80px;height:4px;background:#2C333A;border-radius:2px;overflow:hidden;">';
        print '<div style="width:' . $progress . '%;height:100%;background:linear-gradient(90deg,#579DFF,#9F8FEF);border-radius:2px;"></div></div>';
        print '<span style="font-size:11px;font-family:monospace;color:#B6C2CF;">' . $progress . '%</span></div></td>';
        print '<td class="center">' . $rm->getLibStatutBadge() . '</td>';
        print '<td class="right"><a href="roadmap_card.php?id=' . $rm->id . '" class="butActionSmall">' . $langs->trans('TabRoadmap') . '</a>';
        if ($user->hasRight('roadmap', 'delete')) {
            print ' <a href="roadmap_list.php?action=delete&id=' . $rm->id . '&token=' . newToken()
                . '" class="butActionSmallDelete" onclick="return confirm(\'' . dol_escape_js($langs->trans('ConfirmDeleteRoadmap')) . '\')">'
                . $langs->trans('Delete') . '</a>';
        }
        print '</td></tr>';
    }
}

print '</tbody></table></div>';

llxFooter();
$db->close();
