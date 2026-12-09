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
 * Page — Fiche actualité (création / édition)
 * Dolibarr Module WebsiteNews — Sp3ctra
 *
 * Formulaire pensé pour un utilisateur non technique :
 * libellés explicites, aides en ligne, anglais optionnel (retombe sur
 * le français), image redimensionnée automatiquement.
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

WebsiteAlbum::ensureSchema($db);

$id     = (int) GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

$object = new WebsiteNews($db);
if ($id > 0) {
    if ($object->fetch($id) <= 0) {
        setEventMessages('Actualité introuvable', null, 'errors');
        header('Location: news_list.php');
        exit;
    }
}

// ── Sauvegarde ────────────────────────────────────────────────────────────
if (in_array($action, ['add', 'save']) && $user->hasRight('websitenews', 'write')) {
    $object->title_fr        = GETPOST('title_fr', 'alphanohtml');
    $object->title_en        = GETPOST('title_en', 'alphanohtml');
    $object->news_status     = GETPOST('news_status', 'aZ09');
    $object->category        = GETPOST('category', 'aZ09');
    $object->category_fr     = GETPOST('category_fr', 'alphanohtml');
    $object->category_en     = GETPOST('category_en', 'alphanohtml');
    $object->badge_fr        = GETPOST('badge_fr', 'alphanohtml');
    $object->badge_en        = GETPOST('badge_en', 'alphanohtml');
    $object->body_fr         = GETPOST('body_fr', 'restricthtml');
    $object->body_en         = GETPOST('body_en', 'restricthtml');
    $object->date_event      = GETPOST('date_event', 'alphanohtml') ?: null;
    $object->date_event_end  = GETPOST('date_event_end', 'alphanohtml') ?: null;
    $object->date_display_fr = GETPOST('date_display_fr', 'alphanohtml');
    $object->date_display_en = GETPOST('date_display_en', 'alphanohtml');
    $object->image_alt_fr    = GETPOST('image_alt_fr', 'alphanohtml');
    $object->image_alt_en    = GETPOST('image_alt_en', 'alphanohtml');
    $object->link_url        = GETPOST('link_url', 'alphanohtml');
    $object->link_label_fr   = GETPOST('link_label_fr', 'alphanohtml');
    $object->link_label_en   = GETPOST('link_label_en', 'alphanohtml');
    $object->position        = (int) GETPOST('position', 'int');
    $object->fk_album        = (int) GETPOST('fk_album', 'int');
    $object->featured        = GETPOST('featured', 'aZ09') ? 1 : 0;
    $object->published       = GETPOST('published', 'aZ09') ? 1 : 0;

    // Validation des statuts/catégories
    if (!array_key_exists($object->news_status, WebsiteNews::statuses())) {
        $object->news_status = 'upcoming';
    }
    if (!array_key_exists($object->category, WebsiteNews::categories())) {
        $object->category = 'event';
    }
    // Validation dates ISO (champ HTML5 type=date)
    foreach (['date_event', 'date_event_end'] as $f) {
        if (!empty($object->$f) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $object->$f)) {
            $object->$f = null;
        }
    }

    $errors = [];
    if (empty($object->title_fr)) {
        $errors[] = $langs->trans('SiteNewsErrTitleRequired');
    }
    if (!empty($object->link_url) && !preg_match('#^https?://#i', $object->link_url)) {
        $errors[] = $langs->trans('SiteNewsErrBadUrl');
    }

    // Image (optionnelle)
    if (empty($errors) && !empty($_FILES['image_file']) && $_FILES['image_file']['error'] !== UPLOAD_ERR_NO_FILE) {
        $newPath = $object->processImageUpload($_FILES['image_file']);
        if ($newPath === null && !empty($object->error)) {
            $errors[] = $object->error;
            $object->error = '';
        } elseif ($newPath) {
            $object->image_path = $newPath;
        }
    }

    if (empty($errors)) {
        $result = ($action === 'add') ? $object->create($user) : $object->update($user);
        if ($result > 0) {
            // Publication auto des deux JSON (les actus référencent les
            // albums et réciproquement) : le site reflète immédiatement
            // l'état en base
            list($okPub, $errPub) = WebsiteAlbum::publishAll($db);
            if ($okPub > 0) {
                setEventMessages($langs->trans('SiteNewsSavedAndPublished'), null, 'mesgs');
            } else {
                setEventMessages($langs->trans('SiteNewsSavedButPublishFailed', $errPub), null, 'warnings');
            }
            header('Location: news_card.php?id=' . $object->id);
            exit;
        }
        $errors[] = $object->error;
    }

    setEventMessages(null, $errors, 'errors');
    // On retombe sur le formulaire pré-rempli avec les valeurs saisies
    $action = ($action === 'add') ? 'create' : 'edit';
}

// ── HTML ─────────────────────────────────────────────────────────────────
$isEditing = in_array($action, ['create', 'edit']);
$isNew = ($action === 'create');
$title = $isNew ? $langs->trans('SiteNewsNew') : dol_escape_htmltag($object->title_fr);
llxHeader('', $title);

$cats = WebsiteNews::categories();
$stats = WebsiteNews::statuses();

// Petit style local pour la mise en page bilingue
print '<style>
.wn-form table.border td { vertical-align: top; padding: 6px 8px; }
.wn-form .wn-label { width: 220px; font-weight: 600; }
/* Typo uniforme sur TOUS les contrôles (y compris date et number, qui
   retombent sinon sur la police système du navigateur) */
.wn-form input, .wn-form textarea, .wn-form select { font-family: inherit; font-size: inherit; }
.wn-form input[type=text], .wn-form input[type=url], .wn-form textarea, .wn-form select { max-width: 640px; width: 100%; box-sizing: border-box; }
.wn-form input[type=date], .wn-form input[type=number] { padding: 3px 6px; box-sizing: border-box; }
.wn-form textarea { min-height: 80px; }
/* Textes d\'exemple nettement atténués et en italique : un champ vide
   (= valeur automatique) doit se distinguer au premier coup d\'œil d\'un
   champ réellement renseigné (= surcharge). color:inherit + opacity
   fonctionne sur thème clair comme sombre. */
.wn-form input::placeholder, .wn-form textarea::placeholder {
    color: inherit;
    opacity: 0.35;
    font-style: italic;
}
.wn-help { color: #808080; font-size: 0.92em; margin-top: 2px; }
.wn-flag { display:inline-block; min-width: 28px; font-weight: 700; color: #555; }
.wn-pair > div { margin-bottom: 6px; }
.wn-section { background: var(--colorbacktitle1, #f3f3f3); font-weight: 700; }
.wn-preview-img { max-width: 320px; border-radius: 6px; display: block; margin-bottom: 6px; }
</style>';

if ($isEditing) {
    // ── Formulaire création / édition ────────────────────────────────────
    print load_fiche_titre($isNew ? $langs->trans('SiteNewsNew') : $langs->trans('SiteNewsEdit') . ' — ' . dol_escape_htmltag($object->title_fr), '', 'fa-newspaper');

    print '<div class="wn-form">';
    print '<form method="POST" action="news_card.php" enctype="multipart/form-data">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="' . ($isNew ? 'add' : 'save') . '">';
    if (!$isNew) {
        print '<input type="hidden" name="id" value="' . $object->id . '">';
    }

    print '<table class="border centpercent">';

    // ── Section : contenu ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionContent') . '</td></tr>';

    print '<tr><td class="wn-label fieldrequired">' . $langs->trans('SiteNewsFieldTitle') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="title_fr" value="' . dol_escape_htmltag($object->title_fr) . '" required placeholder="' . $langs->trans('SiteNewsFieldTitlePlaceholder') . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="title_en" value="' . dol_escape_htmltag($object->title_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpEnFallback') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldBody') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span><br><textarea name="body_fr" rows="4">' . dol_escape_htmltag($object->body_fr) . '</textarea></div>';
    print '<div><span class="wn-flag">EN</span><br><textarea name="body_en" rows="4">' . dol_escape_htmltag($object->body_en) . '</textarea></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpBody') . '</div>';
    print '</td></tr>';

    // ── Section : classement ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionMeta') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldCategory') . '</td><td>';
    print '<select name="category" id="wn-category">';
    foreach ($cats as $code => $lbl) {
        print '<option value="' . $code . '"' . ($object->category === $code ? ' selected' : '') . '>' . dol_escape_htmltag($lbl['fr']) . '</option>';
    }
    print '</select>';
    print '<div id="wn-cat-other" class="wn-pair" style="margin-top:6px;' . ($object->category === 'other' ? '' : 'display:none;') . '">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="category_fr" value="' . dol_escape_htmltag($object->category_fr) . '" placeholder="' . $langs->trans('SiteNewsFieldCategoryCustomFr') . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="category_en" value="' . dol_escape_htmltag($object->category_en) . '" placeholder="' . $langs->trans('SiteNewsFieldCategoryCustomEn') . '"></div>';
    print '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldStatus') . '</td><td>';
    print '<select name="news_status">';
    foreach ($stats as $code => $lbl) {
        print '<option value="' . $code . '"' . ($object->news_status === $code ? ' selected' : '') . '>' . dol_escape_htmltag($lbl['fr']) . '</option>';
    }
    print '</select>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpStatus') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldBadge') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="badge_fr" value="' . dol_escape_htmltag($object->badge_fr) . '" placeholder="' . $langs->trans('SiteNewsFieldBadgePlaceholder') . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="badge_en" value="' . dol_escape_htmltag($object->badge_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpBadge') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldFeatured') . '</td><td>';
    print '<label><input type="checkbox" name="featured" value="1"' . ($object->featured ? ' checked' : '') . '> ' . $langs->trans('SiteNewsFieldFeaturedLabel') . '</label>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpFeatured') . '</div>';
    print '</td></tr>';

    // ── Section : dates ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionDates') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldDates') . '</td><td>';
    print $langs->trans('SiteNewsFieldDateStart') . ' <input type="date" name="date_event" value="' . dol_escape_htmltag($object->date_event) . '"> &nbsp; ';
    print $langs->trans('SiteNewsFieldDateEnd') . ' <input type="date" name="date_event_end" value="' . dol_escape_htmltag($object->date_event_end) . '">';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpDates') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldDateDisplay') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="date_display_fr" value="' . dol_escape_htmltag($object->date_display_fr) . '" placeholder="' . $langs->trans('SiteNewsFieldDateDisplayPlaceholder') . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="date_display_en" value="' . dol_escape_htmltag($object->date_display_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpDateDisplay') . '</div>';
    print '</td></tr>';

    // ── Section : image ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionImage') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldImage') . '</td><td>';
    if ($object->image_path) {
        print '<img class="wn-preview-img" src="https://ondulab.com/' . dol_escape_htmltag($object->image_path) . '" alt="">';
        print '<div class="wn-help">' . $langs->trans('SiteNewsCurrentImage') . ' : <code>' . dol_escape_htmltag($object->image_path) . '</code></div>';
    }
    print '<input type="file" name="image_file" accept="image/jpeg,image/png,image/webp">';
    print '<div class="wn-help"><strong>' . $langs->trans('SiteNewsImageReco') . '</strong><br>' . $langs->trans('SiteNewsImageRecoDetail') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldImageAlt') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="image_alt_fr" value="' . dol_escape_htmltag($object->image_alt_fr) . '"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="image_alt_en" value="' . dol_escape_htmltag($object->image_alt_en) . '" placeholder="' . $langs->trans('SiteNewsOptionalEn') . '"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpImageAlt') . '</div>';
    print '</td></tr>';

    // ── Section : lien ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionLink') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldLinkUrl') . '</td><td>';
    print '<input type="url" name="link_url" value="' . dol_escape_htmltag($object->link_url) . '" placeholder="https://…">';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpLinkUrl') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldLinkLabel') . '</td><td class="wn-pair">';
    print '<div><span class="wn-flag">FR</span> <input type="text" name="link_label_fr" value="' . dol_escape_htmltag($object->link_label_fr) . '" placeholder="En savoir plus →"></div>';
    print '<div><span class="wn-flag">EN</span> <input type="text" name="link_label_en" value="' . dol_escape_htmltag($object->link_label_en) . '" placeholder="Learn more →"></div>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpLinkLabel') . '</div>';
    print '</td></tr>';

    // ── Section : galerie ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionAlbum') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldAlbum') . '</td><td>';
    $albumStatic = new WebsiteAlbum($db);
    $allAlbums = $albumStatic->fetchAll(false);
    print '<select name="fk_album">';
    print '<option value="0">' . $langs->trans('SiteNewsFieldAlbumNone') . '</option>';
    foreach ($allAlbums as $alb) {
        $lbl = $alb->title_fr;
        if (!$alb->published) {
            $lbl .= ' — ' . $langs->trans('SiteNewsDraft');
        }
        print '<option value="' . $alb->id . '"' . ($object->fk_album == $alb->id ? ' selected' : '') . '>' . dol_escape_htmltag($lbl) . '</option>';
    }
    print '</select>';
    print ' <a href="album_card.php?action=create" target="_blank" rel="noopener">' . $langs->trans('SiteNewsAlbumCreateLink') . '</a>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpAlbum') . '</div>';
    print '</td></tr>';

    // ── Section : publication ──
    print '<tr><td colspan="2" class="wn-section">' . $langs->trans('SiteNewsSectionPublish') . '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldPosition') . '</td><td>';
    print '<input type="number" name="position" value="' . ((int) $object->position) . '" style="width:100px;">';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpPosition') . '</div>';
    print '</td></tr>';

    print '<tr><td class="wn-label">' . $langs->trans('SiteNewsFieldPublished') . '</td><td>';
    print '<label><input type="checkbox" name="published" value="1"' . ($object->published ? ' checked' : '') . '> ' . $langs->trans('SiteNewsFieldPublishedLabel') . '</label>';
    print '<div class="wn-help">' . $langs->trans('SiteNewsHelpPublished') . '</div>';
    print '</td></tr>';

    print '</table>';

    print '<div class="center" style="margin-top: 16px;">';
    print '<input type="submit" class="button button-save" value="' . $langs->trans('Save') . '">';
    print ' &nbsp; <a class="button button-cancel" href="' . ($isNew ? 'news_list.php' : 'news_card.php?id=' . $object->id) . '">' . $langs->trans('Cancel') . '</a>';
    print '</div>';

    print '</form>';
    print '</div>';

    // Affiche/masque les libellés personnalisés de catégorie
    print '<script>
    document.getElementById("wn-category").addEventListener("change", function () {
        document.getElementById("wn-cat-other").style.display = (this.value === "other") ? "" : "none";
    });
    </script>';

} else {
    // ── Fiche lecture ─────────────────────────────────────────────────────
    print load_fiche_titre(dol_escape_htmltag($object->title_fr), '<a href="news_list.php">' . $langs->trans('BackToList') . '</a>', 'fa-newspaper');

    print '<div class="tabsAction">';
    if ($user->hasRight('websitenews', 'write')) {
        print '<a class="butAction" href="news_card.php?id=' . $object->id . '&action=edit">' . $langs->trans('Modify') . '</a>';
    }
    if ($user->hasRight('websitenews', 'delete')) {
        print '<a class="butActionDelete" href="news_list.php?action=delete&id=' . $object->id . '&token=' . newToken() . '" onclick="return confirm(\'' . dol_escape_js($langs->trans('SiteNewsConfirmDelete')) . '\');">' . $langs->trans('Delete') . '</a>';
    }
    print '</div>';

    print '<table class="border centpercent">';
    $catLabel = $object->category === 'other' ? ($object->category_fr ?: 'Autre') : ($cats[$object->category]['fr'] ?? $object->category);
    $rows = [
        [$langs->trans('SiteNewsColPublished'), $object->published ? '<span class="badge badge-status4">✓ ' . $langs->trans('SiteNewsOnline') . '</span>' : '<span class="badge badge-status0">' . $langs->trans('SiteNewsDraft') . '</span>'],
        [$langs->trans('SiteNewsColFeatured'), $object->featured ? '⭐ ' . $langs->trans('Yes') : $langs->trans('No')],
        [$langs->trans('SiteNewsFieldTitle') . ' FR', dol_escape_htmltag($object->title_fr)],
        [$langs->trans('SiteNewsFieldTitle') . ' EN', dol_escape_htmltag($object->title_en) ?: '<span class="opacitymedium">' . $langs->trans('SiteNewsFallbackFr') . '</span>'],
        [$langs->trans('SiteNewsFieldCategory'), dol_escape_htmltag($catLabel)],
        [$langs->trans('SiteNewsFieldStatus'), dol_escape_htmltag($stats[$object->news_status]['fr'] ?? $object->news_status)],
        [$langs->trans('SiteNewsFieldBadge'), dol_escape_htmltag($object->badge_fr) ?: '<span class="opacitymedium">' . $langs->trans('SiteNewsAuto') . '</span>'],
        [$langs->trans('SiteNewsFieldDates'), dol_escape_htmltag(trim(($object->date_event ?: '') . ' → ' . ($object->date_event_end ?: ''), ' →'))],
        [$langs->trans('SiteNewsFieldDateDisplay'), dol_escape_htmltag($object->date_display_fr ?: WebsiteNews::formatDateDisplay($object->date_event, $object->date_event_end, 'fr'))],
        [$langs->trans('SiteNewsFieldBody') . ' FR', nl2br(dol_escape_htmltag($object->body_fr))],
        [$langs->trans('SiteNewsFieldLinkUrl'), $object->link_url ? '<a href="' . dol_escape_htmltag($object->link_url) . '" target="_blank" rel="noopener">' . dol_escape_htmltag($object->link_url) . '</a>' : '—'],
        [$langs->trans('SiteNewsFieldPosition'), (int) $object->position],
    ];
    if ($object->fk_album > 0) {
        $alb = new WebsiteAlbum($db);
        if ($alb->fetch($object->fk_album) > 0) {
            $albLabel = '<a href="album_card.php?id=' . $alb->id . '">' . dol_escape_htmltag($alb->title_fr) . '</a>';
            if (!$alb->published) {
                $albLabel .= ' <span class="opacitymedium">(' . $langs->trans('SiteNewsDraft') . ' — ' . $langs->trans('SiteNewsAlbumDraftWarning') . ')</span>';
            }
            $rows[] = [$langs->trans('SiteNewsFieldAlbum'), $albLabel];
        }
    }
    foreach ($rows as $r) {
        print '<tr class="oddeven"><td class="titlefield">' . $r[0] . '</td><td>' . $r[1] . '</td></tr>';
    }
    if ($object->image_path) {
        print '<tr class="oddeven"><td>' . $langs->trans('SiteNewsFieldImage') . '</td><td>';
        print '<img class="wn-preview-img" src="https://ondulab.com/' . dol_escape_htmltag($object->image_path) . '" alt="" style="max-width:320px;border-radius:6px;">';
        print '</td></tr>';
    }
    print '</table>';
}

llxFooter();
$db->close();
