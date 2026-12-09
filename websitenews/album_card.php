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
 * Page — Fiche album de la galerie (création / édition / médias)
 * Dolibarr Module WebsiteNews — Sp3ctra
 *
 * Un album regroupe des photos (uploadées, redimensionnées auto) et des
 * vidéos (URL YouTube/Vimeo). Il peut être lié à une actualité, et peut
 * être « non répertorié » : absent de la page Galerie mais accessible via
 * le lien direct depuis l'actualité.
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

WebsiteAlbum::ensureSchema($db);

$id     = (int) GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

$object = new WebsiteAlbum($db);
if ($id > 0) {
    if ($object->fetch($id) <= 0) {
        setEventMessages('Album introuvable', null, 'errors');
        header('Location: album_list.php');
        exit;
    }
}

$canWrite = $user->hasRight('websitenews', 'write');

/**
 * Publie les deux JSON et pousse le message adapté.
 */
function wn_publish_feedback($db, $langs)
{
    list($ok, $err) = WebsiteAlbum::publishAll($db);
    if ($ok > 0) {
        setEventMessages($langs->trans('SiteAlbumSavedAndPublished'), null, 'mesgs');
    } else {
        setEventMessages($langs->trans('SiteNewsSavedButPublishFailed', $err), null, 'warnings');
    }
}

// ── Sauvegarde de la fiche ────────────────────────────────────────────────
if (in_array($action, ['add', 'save']) && $canWrite) {
    $object->title_fr  = GETPOST('title_fr', 'alphanohtml');
    $object->title_en  = GETPOST('title_en', 'alphanohtml');
    $object->descr_fr  = GETPOST('descr_fr', 'restricthtml');
    $object->descr_en  = GETPOST('descr_en', 'restricthtml');
    $object->position  = (int) GETPOST('position', 'int');
    $object->listed    = GETPOST('listed', 'aZ09') ? 1 : 0;
    $object->published = GETPOST('published', 'aZ09') ? 1 : 0;

    $errors = [];
    if (empty($object->title_fr)) {
        $errors[] = $langs->trans('SiteAlbumErrTitleRequired');
    }

    // Couverture (optionnelle)
    if (empty($errors) && !empty($_FILES['cover_file']) && $_FILES['cover_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $newPath = $object->processCoverUpload($_FILES['cover_file']);
        if ($newPath === null && !empty($object->error)) {
            $errors[] = $object->error;
            $object->error = '';
        } elseif ($newPath) {
            $object->cover_path = $newPath;
        }
    }

    if (empty($errors)) {
        $result = ($action === 'add') ? $object->create($user) : $object->update($user);
        if ($result > 0) {
            wn_publish_feedback($db, $langs);
            header('Location: album_card.php?id=' . $object->id);
            exit;
        }
        $errors[] = $object->error;
    }

    setEventMessages(null, $errors, 'errors');
    $action = ($action === 'add') ? 'create' : 'edit';
}

// ── Actions médias ────────────────────────────────────────────────────────
if ($action === 'media_add_images' && $canWrite && $object->id) {
    $added = 0;
    $errors = [];
    if (!empty($_FILES['media_files']) && is_array($_FILES['media_files']['name'])) {
        $count = count($_FILES['media_files']['name']);
        for ($i = 0; $i < $count; $i++) {
            if ($_FILES['media_files']['error'][$i] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            $file = [
                'name'     => $_FILES['media_files']['name'][$i],
                'type'     => $_FILES['media_files']['type'][$i],
                'tmp_name' => $_FILES['media_files']['tmp_name'][$i],
                'error'    => $_FILES['media_files']['error'][$i],
                'size'     => $_FILES['media_files']['size'][$i],
            ];
            if ($object->addImageMedia($user, $file) > 0) {
                $added++;
            } else {
                $errors[] = $_FILES['media_files']['name'][$i] . ' : ' . $object->error;
                $object->error = '';
            }
        }
    }
    if ($added > 0) {
        wn_publish_feedback($db, $langs);
        setEventMessages($langs->trans('SiteAlbumImagesAdded', $added), null, 'mesgs');
    }
    if (!empty($errors)) {
        setEventMessages(null, $errors, 'errors');
    }
    header('Location: album_card.php?id=' . $object->id);
    exit;
}

if ($action === 'media_add_video' && $canWrite && $object->id) {
    $url = GETPOST('video_url', 'alphanohtml');
    if ($object->addVideoMedia($user, $url, GETPOST('video_caption_fr', 'alphanohtml'), GETPOST('video_caption_en', 'alphanohtml')) > 0) {
        wn_publish_feedback($db, $langs);
    } else {
        setEventMessages($object->error, null, 'errors');
    }
    header('Location: album_card.php?id=' . $object->id);
    exit;
}

if ($action === 'media_save' && $canWrite && $object->id) {
    $capFr = GETPOST('mcap_fr', 'array');
    $capEn = GETPOST('mcap_en', 'array');
    $pos   = GETPOST('mpos', 'array');
    if (is_array($pos)) {
        foreach ($pos as $mid => $p) {
            $object->updateMedia((int) $mid, isset($capFr[$mid]) ? $capFr[$mid] : '', isset($capEn[$mid]) ? $capEn[$mid] : '', (int) $p);
        }
    }
    wn_publish_feedback($db, $langs);
    header('Location: album_card.php?id=' . $object->id);
    exit;
}

if ($action === 'media_delete' && $canWrite && $object->id) {
    $mid = (int) GETPOST('mid', 'int');
    if ($mid > 0 && $object->deleteMedia($mid) > 0) {
        wn_publish_feedback($db, $langs);
        setEventMessages($langs->trans('SiteAlbumMediaDeleted'), null, 'mesgs');
    }
    header('Location: album_card.php?id=' . $object->id);
    exit;
}

// ── HTML ─────────────────────────────────────────────────────────────────
$isEditing = in_array($action, ['create', 'edit']);
$isNew = ($action === 'create');
$title = $isNew ? $langs->trans('SiteAlbumNew') : dol_escape_htmltag($object->title_fr);
llxHeader('', $title);

print '<style>
.wn-form table.border td { vertical-align: top; padding: 6px 8px; }
.wn-form .wn-label { width: 220px; font-weight: 600; }
.wn-form input, .wn-form textarea, .wn-form select { font-family: inherit; font-size: inherit; }
.wn-form input[type=text], .wn-form input[type=url], .wn-form textarea, .wn-form select { max-width: 640px; width: 100%; box-sizing: border-box; }
.wn-form input[type=number] { padding: 3px 6px; box-sizing: border-box; }
.wn-form textarea { min-height: 60px; }
.wn-form input::placeholder, .wn-form textarea::placeholder { color: inherit; opacity: 0.35; font-style: italic; }
.wn-help { color: #808080; font-size: 0.92em; margin-top: 2px; }
.wn-flag { display:inline-block; min-width: 28px; font-weight: 700; color: #555; }
.wn-pair > div { margin-bottom: 6px; }
.wn-section { background: var(--colorbacktitle1, #f3f3f3); font-weight: 700; }
.wn-preview-img { max-width: 320px; border-radius: 6px; display: block; margin-bottom: 6px; }
.wn-media-table td { vertical-align: middle; padding: 6px 8px; }
.wn-media-thumb { width: 90px; height: 60px; object-fit: cover; border-radius: 4px; display: block; }
.wn-media-video { width: 90px; height: 60px; border-radius: 4px; background: #222; color: #fff; display: flex; align-items: center; justify-content: center; font-size: 1.4em; }
.wn-media-table input[type=text] { width: 240px; }
.wn-media-table input[type=number] { width: 70px; }
.wn-add-box { border: 1px solid var(--colortopbordertitle1, #ddd); border-radius: 6px; padding: 12px 16px; margin: 12px 0; max-width: 720px; }
.wn-add-box h4 { margin: 0 0 8px; }
</style>';

if ($isEditing) {
    // ── Formulaire fiche ─────────────────────────────────────────────────
    print load_fiche_titre($isNew ? $langs->trans('SiteAlbumNew') : $langs->trans('SiteAlbumEdit') . ' — ' . dol_escape_htmltag($object->title_fr), '', 'fa-images');

    print '<div class="wn-form">';
    print '<form method="POST" action="album_card.php" enctype="multipart/form-data">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="' . ($isNew ? 'add' : 'save') . '">';
    if (!$isNew) {
        print '<input type="hidden" name="id" value="' . $object->id . '">';
    }

    print '<table class="border centpercent">';

    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionContent') . '</td></tr>';

    print '<tr><td class="wn-label fieldrequired">' . $langs->trans('SiteAlbumFieldTitle') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="title_fr" value="' . dol_escape_htmltag($object->title_fr) . '" required placeholder="' . $langs->trans('SiteAlbumFieldTitlePlaceholder') . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="title_en" value="' . dol_escape_htmltag($object->title_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpEnFallback') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteAlbumFieldDescr') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span><br><textarea name="descr_fr" rows="2">' . dol_escape_htmltag($object->descr_fr) . '</textarea></div>';
    print '<div><span class="wn-flag">EN</span><br><textarea name="descr_en" rows="2">' . dol_escape_htmltag($object->descr_en) . '</textarea></div>';
    print '<div class="wn-help">' . $langs->trans('SiteAlbumHelpDescr') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteAlbumFieldCover') . '</td><td>';
    if ($object->cover_path) {
        print '<img class="wn-preview-img" src="https://ondulab.com/' . dol_escape_htmltag($object->cover_path) . '" alt="">';
    }
    print '<input type="file" name="cover_file" accept="image/jpeg,image/png,image/webp">';
    print '<div class="wn-help">' . $langs->trans('SiteAlbumHelpCover') . '</div>';
    print '</td></tr>';

    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionPublish') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteAlbumFieldListed') . '</td><td>';
    print '<label><input type="checkbox" name="listed" value="1"' . ($object->listed ? ' checked' : '') . '> ' . $langs->trans('SiteAlbumFieldListedLabel') . '</label>';
    print '<div class="wn-help">' . $langs->trans('SiteAlbumHelpListed') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldPosition') . '</td><td>';
    print '<input type="number" name="position" value="' . ((int) $object->position) . '" style="width:100px;">';
    print '<div class="wn-help">' . $langs->trans('SiteAlbumHelpPosition') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldPublished') . '</td><td>';
    print '<label><input type="checkbox" name="published" value="1"' . ($object->published ? ' checked' : '') . '> ' . $langs->trans('SiteAlbumFieldPublishedLabel') . '</label>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpPublished') . '</div>';
    print '</td></tr>';

    print '</table>';

    print '<div class="center" style="margin-top: 16px;">';
    print '<input type="submit" class="button button-save" value="' . $langs->trans('Save') . '">';
    print ' &nbsp; <a class="button button-cancel" href="' . ($isNew ? 'album_list.php' : 'album_card.php?id=' . $object->id) . '">' . $langs->trans('Cancel') . '</a>';
    print '</div>';

    print '</form>';
    print '</div>';

    if ($isNew) {
        print '<div class="opacitymedium" style="margin-top:10px;">' . $langs->trans('SiteAlbumMediaAfterCreate') . '</div>';
    }
} else {
    // ── Fiche lecture ─────────────────────────────────────────────────────
    print load_fiche_titre(dol_escape_htmltag($object->title_fr), '<a href="album_list.php">' . $langs->trans('BackToList') . '</a>', 'fa-images');

    print '<div class="tabsAction">';
    if ($canWrite) {
        print '<a class="butAction" href="album_card.php?id=' . $object->id . '&action=edit">' . $langs->trans('Modify') . '</a>';
    }
    if ($user->hasRight('websitenews', 'delete')) {
        print '<a class="butActionDelete" href="album_list.php?action=delete&id=' . $object->id . '&token=' . newToken() . '" onclick="return confirm(\'' . dol_escape_js($langs->trans('SiteAlbumConfirmDelete')) . '\');">' . $langs->trans('Delete') . '</a>';
    }
    print '<a class="butAction" href="https://ondulab.com/galerie.html#' . urlencode($object->slug) . '" target="_blank" rel="noopener">' . $langs->trans('SiteAlbumViewOnSite') . '</a>';
    print '</div>';

    print '<table class="border centpercent">';
    $rows = [
        [$langs->trans('SiteNewsColPublished'), $object->published ? '<span class="badge badge-status4">✓ ' . $langs->trans('SiteNewsOnline') . '</span>' : '<span class="badge badge-status0">' . $langs->trans('SiteNewsDraft') . '</span>'],
        [$langs->trans('SiteAlbumColListed'), $object->listed ? $langs->trans('Yes') : '🔗 ' . $langs->trans('SiteAlbumUnlisted') . ' — ' . $langs->trans('SiteAlbumUnlistedHint')],
        [$langs->trans('SiteAlbumFieldTitle') . ' FR', dol_escape_htmltag($object->title_fr)],
        [$langs->trans('SiteAlbumFieldTitle') . ' EN', dol_escape_htmltag($object->title_en) ?: '<span class="opacitymedium">' . $langs->trans('SiteNewsFallbackFr') . '</span>'],
        [$langs->trans('SiteAlbumFieldDescr') . ' FR', nl2br(dol_escape_htmltag($object->descr_fr)) ?: '—'],
        [$langs->trans('SiteAlbumDirectLink'), '<code>https://ondulab.com/galerie.html#' . dol_escape_htmltag($object->slug) . '</code>'],
        [$langs->trans('SiteNewsFieldPosition'), (int) $object->position],
    ];
    foreach ($rows as $r) {
        print '<tr class="oddeven"><td class="titlefield">' . $r[0] . '</td><td>' . $r[1] . '</td></tr>';
    }
    if ($object->cover_path) {
        print '<tr class="oddeven"><td>' . $langs->trans('SiteAlbumFieldCover') . '</td><td>';
        print '<img class="wn-preview-img" src="https://ondulab.com/' . dol_escape_htmltag($object->cover_path) . '" alt="">';
        print '</td></tr>';
    }
    print '</table>';
}

// ── Section médias (dès que l'album existe) ──────────────────────────────
if ($object->id) {
    $media = $object->fetchMedia();

    print '<br>';
    print load_fiche_titre($langs->trans('SiteAlbumMediaTitle') . ' (' . count($media) . ')', '', 'fa-photo-video');

    if (empty($media)) {
        print '<div class="opacitymedium">' . $langs->trans('SiteAlbumMediaEmpty') . '</div>';
    } else {
        print '<form method="POST" action="album_card.php">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="media_save">';
        print '<input type="hidden" name="id" value="' . $object->id . '">';

        print '<div class="div-table-responsive">';
        print '<table class="tagtable liste wn-media-table">';
        print '<tr class="liste_titre">';
        print '<th>' . $langs->trans('SiteAlbumMediaColPreview') . '</th>';
        print '<th>' . $langs->trans('SiteAlbumMediaColType') . '</th>';
        print '<th>' . $langs->trans('SiteAlbumMediaColCaption') . '</th>';
        print '<th>' . $langs->trans('SiteNewsFieldPosition') . '</th>';
        print '<th class="right">' . $langs->trans('SiteNewsColActions') . '</th>';
        print '</tr>';

        foreach ($media as $m) {
            print '<tr class="oddeven">';
            print '<td>';
            if ($m->media_type === 'video') {
                $v = WebsiteAlbum::parseVideoUrl($m->video_url);
                if ($v && $v['poster']) {
                    print '<img class="wn-media-thumb" src="' . dol_escape_htmltag($v['poster']) . '" alt="">';
                } else {
                    print '<div class="wn-media-video">▶</div>';
                }
            } else {
                print '<img class="wn-media-thumb" src="https://ondulab.com/' . dol_escape_htmltag($m->image_path) . '" alt="">';
            }
            print '</td>';
            print '<td>';
            if ($m->media_type === 'video') {
                print '🎬 ' . $langs->trans('SiteAlbumMediaVideo') . '<br><a href="' . dol_escape_htmltag($m->video_url) . '" target="_blank" rel="noopener" class="opacitymedium">' . dol_escape_htmltag(dol_trunc($m->video_url, 34)) . '</a>';
            } else {
                print '📷 ' . $langs->trans('SiteAlbumMediaImage');
            }
            print '</td>';
            print '<td class="wn-pair">';
            if ($canWrite) {
                print '<div><span class="wn-flag">FR</span> <input type="text" name="mcap_fr[' . $m->rowid . ']" value="' . dol_escape_htmltag($m->caption_fr) . '" placeholder="' . $langs->trans('SiteAlbumMediaCaptionPlaceholder') . '"></div>';
                print '<div><span class="wn-flag">EN</span> <input type="text" name="mcap_en[' . $m->rowid . ']" value="' . dol_escape_htmltag($m->caption_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
            } else {
                print dol_escape_htmltag($m->caption_fr ?: '—');
            }
            print '</td>';
            print '<td>';
            if ($canWrite) {
                print '<input type="number" name="mpos[' . $m->rowid . ']" value="' . ((int) $m->position) . '">';
            } else {
                print (int) $m->position;
            }
            print '</td>';
            print '<td class="right">';
            if ($user->hasRight('websitenews', 'delete')) {
                print '<a class="deletefielda" href="album_card.php?id=' . $object->id . '&action=media_delete&mid=' . $m->rowid . '&token=' . newToken() . '" onclick="return confirm(\'' . dol_escape_js($langs->trans('SiteAlbumMediaConfirmDelete')) . '\');">' . img_delete() . '</a>';
            }
            print '</td>';
            print '</tr>';
        }

        print '</table>';
        print '</div>';

        if ($canWrite) {
            print '<div style="margin-top: 10px;">';
            print '<input type="submit" class="button button-save" value="' . $langs->trans('SiteAlbumMediaSave') . '">';
            print '<span class="wn-help" style="margin-left:10px;">' . $langs->trans('SiteAlbumMediaSaveHelp') . '</span>';
            print '</div>';
        }
        print '</form>';
    }

    if ($canWrite) {
        // ── Ajout de photos ──
        print '<div class="wn-add-box wn-form">';
        print '<h4>📷 ' . $langs->trans('SiteAlbumAddImages') . '</h4>';
        print '<form method="POST" action="album_card.php" enctype="multipart/form-data">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="media_add_images">';
        print '<input type="hidden" name="id" value="' . $object->id . '">';
        print '<input type="file" name="media_files[]" accept="image/jpeg,image/png,image/webp" multiple required> ';
        print '<input type="submit" class="button" value="' . $langs->trans('Add') . '">';
        print '<div class="wn-help">' . $langs->trans('SiteAlbumAddImagesHelp') . '</div>';
        print '</form>';
        print '</div>';

        // ── Ajout d'une vidéo ──
        print '<div class="wn-add-box wn-form">';
        print '<h4>🎬 ' . $langs->trans('SiteAlbumAddVideo') . '</h4>';
        print '<form method="POST" action="album_card.php">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="media_add_video">';
        print '<input type="hidden" name="id" value="' . $object->id . '">';
        print '<div class="wn-pair">';
        print '<div><input type="url" name="video_url" placeholder="https://www.youtube.com/watch?v=… ou https://vimeo.com/…" required></div>';
        print '<div><span class="wn-flag">FR</span> <input type="text" name="video_caption_fr" placeholder="' . $langs->trans('SiteAlbumMediaCaptionPlaceholder') . '"></div>';
        print '<div><span class="wn-flag">EN</span> <input type="text" name="video_caption_en" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
        print '</div>';
        print '<input type="submit" class="button" value="' . $langs->trans('Add') . '">';
        print '<div class="wn-help">' . $langs->trans('SiteAlbumAddVideoHelp') . '</div>';
        print '</form>';
        print '</div>';
    }
}

llxFooter();
$db->close();
