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
 * Page — Liste des albums de la galerie du site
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

// Crée les tables / la colonne fk_album si besoin (idempotent, silencieux)
WebsiteAlbum::ensureSchema($db);

$albumStatic = new WebsiteAlbum($db);

// ── Actions ──────────────────────────────────────────────────────────────
if ($action === 'delete' && $user->hasRight('websitenews', 'delete')) {
    $id = (int) GETPOST('id', 'int');
    if ($id > 0) {
        $a = new WebsiteAlbum($db);
        if ($a->fetch($id) > 0) {
            if ($a->delete($user) > 0) {
                WebsiteAlbum::publishAll($db);
                setEventMessages($langs->trans('SiteAlbumDeleted'), null, 'mesgs');
            } else {
                setEventMessages($a->error, null, 'errors');
            }
        }
    }
    header('Location: album_list.php');
    exit;
}

if ($action === 'republish' && $user->hasRight('websitenews', 'write')) {
    list($ok, $err) = WebsiteAlbum::publishAll($db);
    if ($ok > 0) {
        setEventMessages($langs->trans('SiteAlbumPublished', WebsiteAlbum::jsonAbsolutePath()), null, 'mesgs');
    } else {
        setEventMessages($err, null, 'errors');
    }
    header('Location: album_list.php');
    exit;
}

if ($action === 'togglepublish' && $user->hasRight('websitenews', 'write')) {
    $id = (int) GETPOST('id', 'int');
    if ($id > 0) {
        $a = new WebsiteAlbum($db);
        if ($a->fetch($id) > 0) {
            $a->published = $a->published ? 0 : 1;
            if ($a->update($user) > 0) {
                WebsiteAlbum::publishAll($db);
                setEventMessages($a->published ? $langs->trans('SiteAlbumNowOnline') : $langs->trans('SiteAlbumNowDraft'), null, 'mesgs');
            } else {
                setEventMessages($a->error, null, 'errors');
            }
        }
    }
    header('Location: album_list.php');
    exit;
}

// ── Chargement ────────────────────────────────────────────────────────────
$list = $albumStatic->fetchAll(false);

// ── HTML ─────────────────────────────────────────────────────────────────
$title = $langs->trans('SiteAlbums');
llxHeader('', $title);

print load_fiche_titre($langs->trans('SiteAlbums'), '', 'fa-images');

$jsonPath = WebsiteAlbum::jsonAbsolutePath();

print '<div class="opacitymedium" style="margin-bottom: 10px;">';
print $langs->trans('SiteAlbumListHelp') . '<br>';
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
    print '<a class="butAction" href="album_card.php?action=create">' . $langs->trans('SiteAlbumNew') . '</a>';
    print '<a class="butAction" href="album_list.php?action=republish&token=' . newToken() . '">' . $langs->trans('SiteNewsRepublish') . '</a>';
}
// Reprise unique de la galerie historique : proposée tant qu'il n'y a pas d'album
if ($user->admin && empty($list)) {
    print '<a class="butAction" href="scripts/seed_albums.php">' . $langs->trans('SiteAlbumSeedHistory') . '</a>';
}
print '<a class="butAction" href="news_list.php">' . $langs->trans('SiteNews') . '</a>';
print '<a class="butAction" href="https://ondulab.com/galerie.html" target="_blank" rel="noopener">' . $langs->trans('SiteNewsViewSite') . '</a>';
print '</div>';

// ── Tableau ──────────────────────────────────────────────────────────────
print '<div class="div-table-responsive">';
print '<table class="tagtable liste">';
print '<tr class="liste_titre">';
print '<th>' . $langs->trans('SiteAlbumColTitle') . '</th>';
print '<th class="center">' . $langs->trans('SiteAlbumColMediaCount') . '</th>';
print '<th class="center">' . $langs->trans('SiteAlbumColListed') . '</th>';
print '<th class="center">' . $langs->trans('SiteNewsColPublished') . '</th>';
print '<th class="center">' . $langs->trans('SiteAlbumColCover') . '</th>';
print '<th class="right">' . $langs->trans('SiteNewsColActions') . '</th>';
print '</tr>';

if (empty($list)) {
    print '<tr class="oddeven"><td colspan="6" class="opacitymedium center">' . $langs->trans('SiteAlbumEmpty') . '</td></tr>';
}

foreach ($list as $a) {
    $nb = $a->countMedia();
    print '<tr class="oddeven">';
    print '<td><a href="album_card.php?id=' . $a->id . '"><strong>' . dol_escape_htmltag($a->title_fr) . '</strong></a>';
    if (empty($a->title_en)) {
        print ' <span class="opacitymedium" title="' . $langs->trans('SiteNewsNoEnglish') . '">(FR)</span>';
    }
    print '</td>';
    print '<td class="center">' . $nb . '</td>';
    print '<td class="center">' . ($a->listed ? $langs->trans('Yes') : '<span class="opacitymedium" title="' . $langs->trans('SiteAlbumUnlistedHint') . '">🔗 ' . $langs->trans('SiteAlbumUnlisted') . '</span>') . '</td>';
    print '<td class="center">';
    if ($user->hasRight('websitenews', 'write')) {
        print '<a href="album_list.php?action=togglepublish&id=' . $a->id . '&token=' . newToken() . '" title="' . $langs->trans('SiteNewsTogglePublish') . '">';
        print $a->published ? '<span class="badge badge-status4">✓ ' . $langs->trans('SiteNewsOnline') . '</span>' : '<span class="badge badge-status0">' . $langs->trans('SiteNewsDraft') . '</span>';
        print '</a>';
    } else {
        print $a->published ? '✓' : '—';
    }
    print '</td>';
    print '<td class="center">';
    $cover = $a->cover_path;
    if (!$cover) {
        foreach ($a->fetchMedia() as $m) {
            if ($m->media_type === 'image' && $m->image_path) { $cover = $m->image_path; break; }
        }
    }
    if ($cover) {
        print '<img src="https://ondulab.com/' . dol_escape_htmltag($cover) . '" alt="" style="height:32px;border-radius:4px;">';
    } else {
        print '<span class="opacitymedium">—</span>';
    }
    print '</td>';
    print '<td class="right">';
    print '<a class="editfielda marginrightonly" href="album_card.php?id=' . $a->id . '&action=edit">' . img_edit() . '</a>';
    if ($user->hasRight('websitenews', 'delete')) {
        print '<a class="deletefielda" href="album_list.php?action=delete&id=' . $a->id . '&token=' . newToken() . '" onclick="return confirm(\'' . dol_escape_js($langs->trans('SiteAlbumConfirmDelete')) . '\');">' . img_delete() . '</a>';
    }
    print '</td>';
    print '</tr>';
}

print '</table>';
print '</div>';

llxFooter();
$db->close();
