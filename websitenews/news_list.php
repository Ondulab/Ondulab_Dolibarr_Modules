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
 * Page — Liste des actualités du site
 * Dolibarr Module WebsiteNews — Sp3ctra
 */

// ── Bootstrap Dolibarr — chemin absolu via __DIR__ ──────────────────────
$res = 0;
$dolMain = realpath(__DIR__ . '/../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) {
    $dolMain = realpath(__DIR__ . '/../../../main.inc.php');
    if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
}
if (!$res) {
    $dolMain = realpath(__DIR__ . '/../../../../main.inc.php');
    if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
}
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
    $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
    if (file_exists($f)) { $res = @include $f; }
}
if (!$res) { die("Impossible de charger main.inc.php depuis " . __DIR__); }

require_once dol_buildpath('/websitenews/class/websitenews.class.php', 0);
require_once dol_buildpath('/websitenews/class/websitealbum.class.php', 0);

// ── Droits ──────────────────────────────────────────────────────────────
if (!isModEnabled('websitenews')) {
    accessforbidden('Module WebsiteNews non activé');
}
if (!$user->hasRight('websitenews', 'read')) {
    accessforbidden();
}

$langs->loadLangs(['websitenews@websitenews']);
$action = GETPOST('action', 'aZ09');

$newsStatic = new WebsiteNews($db);

// ── Actions ──────────────────────────────────────────────────────────────
if ($action === 'delete' && $user->hasRight('websitenews', 'delete')) {
    $id = (int) GETPOST('id', 'int');
    if ($id > 0) {
        $n = new WebsiteNews($db);
        if ($n->fetch($id) > 0) {
            if ($n->delete($user) > 0) {
                WebsiteAlbum::publishAll($db);
                setEventMessages($langs->trans('SiteNewsDeleted'), null, 'mesgs');
            } else {
                setEventMessages($n->error, null, 'errors');
            }
        }
    }
    header('Location: news_list.php');
    exit;
}

if ($action === 'republish' && $user->hasRight('websitenews', 'write')) {
    if ($newsStatic->publish() > 0) {
        setEventMessages($langs->trans('SiteNewsPublished', WebsiteNews::jsonAbsolutePath()), null, 'mesgs');
    } else {
        setEventMessages($newsStatic->error, null, 'errors');
    }
    header('Location: news_list.php');
    exit;
}

if ($action === 'togglepublish' && $user->hasRight('websitenews', 'write')) {
    $id = (int) GETPOST('id', 'int');
    if ($id > 0) {
        $n = new WebsiteNews($db);
        if ($n->fetch($id) > 0) {
            $n->published = $n->published ? 0 : 1;
            if ($n->update($user) > 0) {
                WebsiteAlbum::publishAll($db);
                setEventMessages($n->published ? $langs->trans('SiteNewsNowOnline') : $langs->trans('SiteNewsNowDraft'), null, 'mesgs');
            } else {
                setEventMessages($n->error, null, 'errors');
            }
        }
    }
    header('Location: news_list.php');
    exit;
}

// ── Chargement ────────────────────────────────────────────────────────────
$list = $newsStatic->fetchAll(false);

// ── HTML ─────────────────────────────────────────────────────────────────
// Titre de page distinct du libellé de menu (SiteNewsList) pour éviter le
// doublon avec l'en-tête de section du menu gauche.
$title = $langs->trans('SiteNews');
llxHeader('', $title);

print load_fiche_titre($langs->trans('SiteNews'), '', 'fa-newspaper');

// Vérification que le répertoire de publication est accessible
$jsonPath = WebsiteNews::jsonAbsolutePath();
$siteRoot = WebsiteNews::siteRoot();
if (!is_dir($siteRoot)) {
    print '<div class="warning">' . $langs->trans('SiteNewsRootMissing', $siteRoot) . '</div>';
}

print '<div class="opacitymedium" style="margin-bottom: 10px;">';
print $langs->trans('SiteNewsListHelp') . '<br>';
print $langs->trans('SiteNewsJsonTarget') . ' : <code>' . dol_escape_htmltag($jsonPath) . '</code>';
if (is_file($jsonPath)) {
    print ' — ' . $langs->trans('SiteNewsLastPublish') . ' ' . dol_print_date(filemtime($jsonPath), 'dayhour');
} else {
    print ' — <strong>' . $langs->trans('SiteNewsNeverPublished') . '</strong>';
}
print '</div>';

// ── Barre d'actions ──────────────────────────────────────────────────────
print '<div class="tabsAction">';
if ($user->hasRight('websitenews', 'write')) {
    print '<a class="butAction" href="news_card.php?action=create">' . $langs->trans('SiteNewsNew') . '</a>';
    print '<a class="butAction" href="news_list.php?action=republish&token=' . newToken() . '">' . $langs->trans('SiteNewsRepublish') . '</a>';
}
// Reprise unique de l'historique : proposée tant que la base est vide
// (le script est idempotent et réservé aux admins)
if ($user->admin && empty($list)) {
    print '<a class="butAction" href="scripts/seed_news.php">' . $langs->trans('SiteNewsSeedHistory') . '</a>';
}
print '<a class="butAction" href="album_list.php">' . $langs->trans('SiteAlbums') . '</a>';
print '<a class="butAction" href="https://ondulab.com/actualites.html" target="_blank" rel="noopener">' . $langs->trans('SiteNewsViewSite') . '</a>';
print '</div>';

// ── Tableau ──────────────────────────────────────────────────────────────
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>' . $langs->trans('SiteNewsColTitle') . '</th>';
print '<th>' . $langs->trans('SiteNewsColCategory') . '</th>';
print '<th>' . $langs->trans('SiteNewsColStatus') . '</th>';
print '<th>' . $langs->trans('SiteNewsColDate') . '</th>';
print '<th class="center">' . $langs->trans('SiteNewsColFeatured') . '</th>';
print '<th class="center">' . $langs->trans('SiteNewsColPublished') . '</th>';
print '<th class="center">' . $langs->trans('SiteNewsColImage') . '</th>';
print '<th class="right">' . $langs->trans('SiteNewsColActions') . '</th>';
print '</tr>';

$cats = WebsiteNews::categories();
$stats = WebsiteNews::statuses();

if (empty($list)) {
    print '<tr class="oddeven"><td colspan="8" class="opacitymedium center">' . $langs->trans('SiteNewsEmpty') . '</td></tr>';
}

foreach ($list as $n) {
    $catLabel = $n->category === 'other' ? ($n->category_fr ?: 'Autre') : ($cats[$n->category]['fr'] ?? $n->category);
    $statusLabel = $stats[$n->news_status]['fr'] ?? $n->news_status;

    print '<tr class="oddeven">';
    print '<td><a href="news_card.php?id=' . $n->id . '"><strong>' . dol_escape_htmltag($n->title_fr) . '</strong></a>';
    if (empty($n->title_en)) {
        print ' <span class="opacitymedium" title="' . $langs->trans('SiteNewsNoEnglish') . '">(FR)</span>';
    }
    print '</td>';
    print '<td>' . dol_escape_htmltag($catLabel) . '</td>';
    print '<td>' . dol_escape_htmltag($n->badge_fr ?: $statusLabel) . '</td>';
    print '<td>' . dol_escape_htmltag($n->date_display_fr ?: WebsiteNews::formatDateDisplay($n->date_event, $n->date_event_end, 'fr')) . '</td>';
    print '<td class="center">' . ($n->featured ? '⭐' : '') . '</td>';
    print '<td class="center">';
    if ($user->hasRight('websitenews', 'write')) {
        print '<a href="news_list.php?action=togglepublish&id=' . $n->id . '&token=' . newToken() . '" title="' . $langs->trans('SiteNewsTogglePublish') . '">';
        print $n->published ? '<span class="badge badge-status4">✓ ' . $langs->trans('SiteNewsOnline') . '</span>' : '<span class="badge badge-status0">' . $langs->trans('SiteNewsDraft') . '</span>';
        print '</a>';
    } else {
        print $n->published ? '✓' : '—';
    }
    print '</td>';
    print '<td class="center">';
    if ($n->image_path) {
        print '<img src="https://ondulab.com/' . dol_escape_htmltag($n->image_path) . '" alt="" style="height:32px;border-radius:4px;">';
    } else {
        print '<span class="opacitymedium">—</span>';
    }
    print '</td>';
    print '<td class="right">';
    print '<a class="editfielda marginrightonly" href="news_card.php?id=' . $n->id . '&action=edit">' . img_edit() . '</a>';
    if ($user->hasRight('websitenews', 'delete')) {
        print '<a class="deletefielda" href="news_list.php?action=delete&id=' . $n->id . '&token=' . newToken() . '" onclick="return confirm(\'' . dol_escape_js($langs->trans('SiteNewsConfirmDelete')) . '\');">' . img_delete() . '</a>';
    }
    print '</td>';
    print '</tr>';
}

print '</table>';
print '</div>';

llxFooter();
$db->close();
