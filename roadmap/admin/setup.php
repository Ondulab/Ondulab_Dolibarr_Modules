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
 * Page administration — Module Roadmap
 * Dolibarr Module Roadmap — Sp3ctra
 */

$res = 0;
// admin/ est dans custom/roadmap/admin/ → ../../.. = compta/
$dolMain = realpath(__DIR__ . '/../../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once dol_buildpath('/roadmap/lib/roadmap.lib.php', 0);

// Vérification admin
if (!$user->admin) accessforbidden();

$langs->loadLangs(['roadmap@roadmap', 'admin']);
$action = GETPOST('action', 'aZ09');

// ── Sauvegarde constantes ─────────────────────────────────────────
if ($action === 'update') {
    // (réservé pour futures constantes de config)
    setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
    header('Location: setup.php');
    exit;
}

// ── HTML ─────────────────────────────────────────────────────────
$page_name   = $langs->trans('RoadmapSetupPage');
llxHeader('', $page_name);

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($page_name, $linkback, 'roadmap@roadmap');

// ── Onglets admin ─────────────────────────────────────────────────
$head = roadmapAdminPrepareHead();
print dol_get_fiche_head($head, 'general', $langs->trans('Module501000Name'), -1, 'roadmap@roadmap');

// ── Infos module ──────────────────────────────────────────────────
print '<table class="noborder centpercent">';
print '<thead><tr class="liste_titre"><th>' . $langs->trans('Parameter') . '</th><th>' . $langs->trans('Value') . '</th></tr></thead>';
print '<tbody>';

// Version
print '<tr class="oddeven"><td>' . $langs->trans('Version') . '</td>';
print '<td><span class="badge">1.0.0</span></td></tr>';

// Tables présentes
$tables = ['llx_roadmap', 'llx_roadmap_phase', 'llx_roadmap_workitem', 'llx_roadmap_task', 'llx_roadmap_risk'];
foreach ($tables as $t) {
    $sql = "SHOW TABLES LIKE '" . $db->escape($t) . "'";
    $res = $db->query($sql);
    $exists = ($res && $db->num_rows($res) > 0);
    print '<tr class="oddeven"><td>Table <code>' . $t . '</code></td>';
    print '<td>' . ($exists ? '<span class="badge badge-status4">✓ Présente</span>' : '<span class="badge badge-status0">✗ Absente</span>') . '</td></tr>';
}

// Nb de roadmaps
$sqlCount = "SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "roadmap WHERE entity = " . (int) $conf->entity;
$resCount = $db->query($sqlCount);
$nbRM = 0;
if ($resCount) { $obj = $db->fetch_object($resCount); $nbRM = $obj ? (int) $obj->nb : 0; }
print '<tr class="oddeven"><td>' . $langs->trans('Roadmaps') . ' créées</td>';
print '<td><strong>' . $nbRM . '</strong></td></tr>';

print '</tbody></table>';

print dol_get_fiche_end();

print '<div class="tabsAction">';
print '<a class="butAction" href="' . dol_buildpath('/roadmap/roadmap_list.php', 1) . '">' . $langs->trans('Roadmaps') . '</a>';
print '<a class="butAction" href="' . dol_buildpath('/roadmap/roadmap_card.php?action=create', 1) . '">' . $langs->trans('NewRoadmap') . '</a>';
print '</div>';

// ── Info migration ────────────────────────────────────────────────
print '<div class="info">';
print '<b>💡 Migration depuis l\'intranet</b><br>';
print 'Pour importer la roadmap existante (Sp3ctra V4), utilisez le bouton <strong>↑ Import</strong> ';
print 'sur la page d\'une roadmap et chargez le fichier <code>roadmap_data.json</code> de l\'intranet.<br>';
print 'Ou utilisez le script de migration CLI : <code>php ' . dol_buildpath('/roadmap/scripts/migrate_json.php', 0) . ' --json=roadmap_data.json</code>';
print '</div>';

llxFooter();
$db->close();

/**
 * Prépare les onglets admin du module
 */
function roadmapAdminPrepareHead()
{
    global $langs;
    $langs->load('roadmap@roadmap');
    $h = 0; $head = [];
    $head[$h][0] = dol_buildpath('/roadmap/admin/setup.php', 1);
    $head[$h][1] = $langs->trans('General');
    $head[$h][2] = 'general';
    $h++;
    return $head;
}
