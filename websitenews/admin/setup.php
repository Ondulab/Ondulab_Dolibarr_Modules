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
 * Page administration — Module WebsiteNews
 * Dolibarr Module WebsiteNews — Sp3ctra
 */

$res = 0;
// admin/ est dans custom/websitenews/admin/ → ../../.. = racine Dolibarr
$dolMain = realpath(__DIR__ . '/../../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once dol_buildpath('/websitenews/lib/websitenews.lib.php', 0);
require_once dol_buildpath('/websitenews/class/websitenews.class.php', 0);

if (!$user->admin) accessforbidden();

$langs->loadLangs(['websitenews@websitenews', 'admin']);
$action = GETPOST('action', 'aZ09');

// ── Sauvegarde constantes ─────────────────────────────────────────
if ($action === 'update') {
    $constants = [
        'WEBSITENEWS_SITE_ROOT'    => GETPOST('WEBSITENEWS_SITE_ROOT', 'alphanohtml'),
        'WEBSITENEWS_JSON_RELPATH' => preg_match('/^[A-Za-z0-9_\/-]+\.json$/', GETPOST('WEBSITENEWS_JSON_RELPATH', 'alphanohtml')) && strpos(GETPOST('WEBSITENEWS_JSON_RELPATH', 'alphanohtml'), '..') === false
            ? GETPOST('WEBSITENEWS_JSON_RELPATH', 'alphanohtml') : 'data/news/actualites.json',
        'WEBSITENEWS_IMG_RELDIR'   => GETPOST('WEBSITENEWS_IMG_RELDIR', 'alphanohtml'),
        'WEBSITENEWS_IMG_MAXWIDTH' => (string) ((int) GETPOST('WEBSITENEWS_IMG_MAXWIDTH', 'int') ?: 1600),
        'WEBSITENEWS_IMG_QUALITY'  => (string) ((int) GETPOST('WEBSITENEWS_IMG_QUALITY', 'int') ?: 82),
    ];
    $ok = true;
    foreach ($constants as $name => $value) {
        if (dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity) < 0) {
            $ok = false;
        }
    }
    setEventMessages($ok ? $langs->trans('SetupSaved') : 'Erreur de sauvegarde', null, $ok ? 'mesgs' : 'errors');
    header('Location: setup.php');
    exit;
}

// ── HTML ─────────────────────────────────────────────────────────
$page_name = $langs->trans('SiteNewsSetupPage');
llxHeader('', $page_name);

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($page_name, $linkback, 'fa-newspaper');

$head = websitenewsAdminPrepareHead();
print dol_get_fiche_head($head, 'general', 'WebsiteNews', -1, 'fa-newspaper');

print '<form method="POST" action="setup.php">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<thead><tr class="liste_titre"><th>' . $langs->trans('Parameter') . '</th><th>' . $langs->trans('Value') . '</th></tr></thead>';
print '<tbody>';

// Racine du site
$siteRootConf = getDolGlobalString('WEBSITENEWS_SITE_ROOT', '');
$siteRootEffective = WebsiteNews::siteRoot();
print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsConfSiteRoot') . '<br><span class="opacitymedium small">' . $langs->trans('SiteNewsConfSiteRootHelp') . '</span></td>';
print '<td><input type="text" name="WEBSITENEWS_SITE_ROOT" value="' . dol_escape_htmltag($siteRootConf) . '" class="minwidth400" placeholder="' . dol_escape_htmltag(dirname(DOL_DOCUMENT_ROOT)) . '">';
print '<br><span class="opacitymedium small">Effectif : <code>' . dol_escape_htmltag($siteRootEffective) . '</code> ' . (is_dir($siteRootEffective) ? '✓' : '✗ introuvable') . '</span></td></tr>';

print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsConfJsonPath') . '</td>';
print '<td><input type="text" name="WEBSITENEWS_JSON_RELPATH" value="' . dol_escape_htmltag(getDolGlobalString('WEBSITENEWS_JSON_RELPATH', 'data/news/actualites.json')) . '" class="minwidth400"></td></tr>';

print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsConfImgDir') . '</td>';
print '<td><input type="text" name="WEBSITENEWS_IMG_RELDIR" value="' . dol_escape_htmltag(getDolGlobalString('WEBSITENEWS_IMG_RELDIR', 'assets/images/news/uploads')) . '" class="minwidth400"></td></tr>';

print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsConfImgMaxWidth') . '</td>';
print '<td><input type="number" name="WEBSITENEWS_IMG_MAXWIDTH" value="' . (int) getDolGlobalString('WEBSITENEWS_IMG_MAXWIDTH', '1600') . '" style="width:100px;"> px</td></tr>';

print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsConfImgQuality') . '</td>';
print '<td><input type="number" name="WEBSITENEWS_IMG_QUALITY" value="' . (int) getDolGlobalString('WEBSITENEWS_IMG_QUALITY', '82') . '" min="40" max="100" style="width:100px;"> / 100</td></tr>';

// Diagnostics
print '<tr class="oddeven"><td>Extension PHP GD (images)</td><td>' . (function_exists('imagecreatefromjpeg') ? '<span class="badge badge-status4">✓ disponible</span>' : '<span class="badge badge-status8">✗ absente — redimensionnement impossible</span>') . '</td></tr>';

$jsonPath = WebsiteNews::jsonAbsolutePath();
print '<tr class="oddeven"><td>JSON publié</td><td><code>' . dol_escape_htmltag($jsonPath) . '</code> ';
if (is_file($jsonPath)) {
    print '<span class="badge badge-status4">✓ présent</span> — modifié le ' . dol_print_date(filemtime($jsonPath), 'dayhour');
} else {
    print '<span class="badge badge-status1">jamais publié</span>';
}
print '</td></tr>';

$imgDir = WebsiteNews::imageAbsoluteDir();
print '<tr class="oddeven"><td>Répertoire images</td><td><code>' . dol_escape_htmltag($imgDir) . '</code> ';
print is_dir($imgDir) ? (is_writable($imgDir) ? '<span class="badge badge-status4">✓ accessible en écriture</span>' : '<span class="badge badge-status8">✗ non inscriptible</span>') : '<span class="badge badge-status1">sera créé à la première image</span>';
print '</td></tr>';

// Table
$sqlCheck = "SHOW TABLES LIKE '" . $db->escape(MAIN_DB_PREFIX . "websitenews") . "'";
$resCheck = $db->query($sqlCheck);
$tableExists = ($resCheck && $db->num_rows($resCheck) > 0);
print '<tr class="oddeven"><td>Table <code>' . MAIN_DB_PREFIX . 'websitenews</code></td>';
print '<td>' . ($tableExists ? '<span class="badge badge-status4">✓ Présente</span>' : '<span class="badge badge-status0">✗ Absente — désactivez/réactivez le module</span>') . '</td></tr>';

print '</tbody></table>';

print '<div class="center" style="margin-top:12px;"><input type="submit" class="button button-save" value="' . $langs->trans('Save') . '"></div>';
print '</form>';

print dol_get_fiche_end();

llxFooter();
$db->close();
