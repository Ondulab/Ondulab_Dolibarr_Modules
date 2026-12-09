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
 * Page — Fiche PRD (Product Requirements Document) d'une roadmap
 * Dolibarr Module Roadmap — Sp3ctra
 *
 * Affiche le PRD associé à la roadmap passée en paramètre (?id=<roadmapId>).
 * Le PRD est édité en place via le SPA prd.js + l'API api/prd_data.php.
 */

// ── Bootstrap Dolibarr — chemin absolu via __DIR__ ──────────────────────
$res = 0;
$dolMain = realpath(__DIR__ . '/../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../main.inc.php');     if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php');  if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once dol_buildpath('/roadmap/class/roadmap.class.php', 0);
require_once dol_buildpath('/roadmap/class/prd.class.php', 0);
require_once dol_buildpath('/roadmap/lib/roadmap.lib.php', 0);

// ── Droits ──────────────────────────────────────────────────────────────
if (!isModEnabled('roadmap')) accessforbidden('Module Roadmap non activé');
if (!$user->hasRight('roadmap', 'read')) accessforbidden();

$langs->loadLangs(['roadmap@roadmap']);
$id = (int) GETPOST('id', 'int');

// ── Chargement roadmap ───────────────────────────────────────────────────
if ($id <= 0) { header('Location: roadmap_list.php'); exit; }
$roadmap = new Roadmap($db);
$ret = $roadmap->fetch($id);
if ($ret <= 0) {
    setEventMessages($langs->trans('NoRoadmapFound'), null, 'errors');
    header('Location: roadmap_list.php'); exit;
}

// ── Chargement (ou création implicite) du PRD ────────────────────────────
$prd = new Prd($db);
$prdFound = $prd->fetchByRoadmap($id);

// ── Variables JS ─────────────────────────────────────────────────────────
$canWrite = $user->hasRight('roadmap', 'write') ? 'true' : 'false';
$apiUrl   = 'api/prd_data.php?id=' . $id;
$jsUrl    = 'js/prd.js';
$cssUrl   = 'css/prd.css';
$title    = $roadmap->ref . ' — PRD — ' . $roadmap->label;

// ── Onglets ──────────────────────────────────────────────────────────────
$head = roadmapPrepareHead($roadmap);

llxHeader('', $title, '', '', 0, 0, [], [$cssUrl]);

// ── Injection CSS forcée (au cas où arrayofcss ne serait pas pris en compte) ──
$cssFile = __DIR__ . '/css/prd.css';
$cssVer = file_exists($cssFile) ? filemtime($cssFile) : time();
print '<link rel="stylesheet" type="text/css" href="' . htmlspecialchars($cssUrl . '?v=' . $cssVer, ENT_QUOTES) . '">';

print dol_get_fiche_head($head, 'prd', $langs->trans('Roadmap'), -1, 'roadmap@roadmap');

// ── Meta bar (cohérent avec roadmap_card.php) ────────────────────────────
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
print '<span class="rm-sep">·</span><span class="rm-product">📋 ' . $langs->trans('TabPRD') . '</span>';
print '</div>';

print dol_get_fiche_end();

// ── Variables JS injectées ───────────────────────────────────────────────
print '<script>';
print 'window.PRD_API        = ' . json_encode($apiUrl) . ';';
print 'window.PRD_CAN_WRITE  = ' . $canWrite . ';';
print 'window.PRD_ROADMAP_ID = ' . $id . ';';
print '</script>';
$jsFile = __DIR__ . '/js/prd.js';
$jsVer = file_exists($jsFile) ? filemtime($jsFile) : time();
print '<script src="' . htmlspecialchars($jsUrl . '?v=' . $jsVer, ENT_QUOTES) . '" defer></script>';
?>
<div id="prd-app">
    <div class="toast" id="prdToast"></div>
    <div class="prd-toolbar">
        <span class="header-date" id="prdHeaderDate"></span>
        <div class="header-spacer"></div>
        <?php if ($canWrite === 'true'): ?>
        <label class="btn btn-subtle btn-label" title="Importer JSON">
            ↑ Import
            <input type="file" accept=".json" style="display:none" onchange="PRD.importJSON(this)">
        </label>
        <?php endif; ?>
        <button class="btn btn-subtle" onclick="PRD.exportDownload()" title="Télécharger une copie locale">↓ Export</button>
        <?php if ($canWrite === 'true'): ?>
        <button class="btn btn-primary" id="prdBtnSave" onclick="PRD.saveToServer(true)">💾 Sauvegarder</button>
        <?php endif; ?>
    </div>
    <div class="main" id="prd-main">
        <!-- Rendu par JavaScript -->
    </div>
</div>
<?php
llxFooter();
$db->close();
