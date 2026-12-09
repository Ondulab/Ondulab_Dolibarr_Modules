<?php
/* Copyright (C) 2026 Ondulab — Module WebsiteNews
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
 *
 * Classe métier : CRUD des actualités + publication JSON + images.
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';

class WebsiteNews extends CommonObject
{
    public $element = 'websitenews';
    public $table_element = 'websitenews';

    public $id;
    public $entity;
    public $slug;
    public $published = 0;
    public $featured = 0;
    public $news_status = 'upcoming';
    public $category = 'event';
    public $category_fr;
    public $category_en;
    public $badge_fr;
    public $badge_en;
    public $title_fr;
    public $title_en;
    public $body_fr;
    public $body_en;
    public $date_event;        // 'YYYY-MM-DD' ou null
    public $date_event_end;    // 'YYYY-MM-DD' ou null
    public $date_display_fr;
    public $date_display_en;
    public $image_path;
    public $image_alt_fr;
    public $image_alt_en;
    public $link_url;
    public $link_label_fr;
    public $link_label_en;
    public $position = 0;
    public $fk_album = 0;      // album de la galerie lié (0 = aucun)

    /**
     * Catégories disponibles (code => libellés FR/EN).
     * "other" permet un libellé libre via category_fr / category_en.
     */
    public static function categories()
    {
        return [
            'residency'   => ['fr' => 'Résidence',   'en' => 'Residency'],
            'exhibition'  => ['fr' => 'Exposition',  'en' => 'Exhibition'],
            'event'       => ['fr' => 'Événement',   'en' => 'Event'],
            'award'       => ['fr' => 'Distinction', 'en' => 'Award'],
            'workshop'    => ['fr' => 'Atelier',     'en' => 'Workshop'],
            'performance' => ['fr' => 'Performance', 'en' => 'Performance'],
            'other'       => ['fr' => 'Autre…',      'en' => 'Other…'],
        ];
    }

    /**
     * Statuts (code => libellés badge FR/EN par défaut).
     */
    public static function statuses()
    {
        return [
            'upcoming' => ['fr' => 'À venir',  'en' => 'Upcoming'],
            'ongoing'  => ['fr' => 'En cours', 'en' => 'Ongoing'],
            'past'     => ['fr' => 'Réalisé',  'en' => 'Completed'],
        ];
    }

    public function __construct($db)
    {
        $this->db = $db;
    }

    // ─────────────────────────────────────────────────────────────────────
    // CRUD
    // ─────────────────────────────────────────────────────────────────────

    public function create($user)
    {
        global $conf;

        $this->entity = (int) $conf->entity;
        if (empty($this->slug)) {
            $this->slug = self::makeSlug($this->title_fr);
        }
        $this->slug = $this->ensureUniqueSlug($this->slug);

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "websitenews (";
        $sql .= "entity, slug, published, featured, news_status, category, category_fr, category_en,";
        $sql .= " badge_fr, badge_en, title_fr, title_en, body_fr, body_en,";
        $sql .= " date_event, date_event_end, date_display_fr, date_display_en,";
        $sql .= " image_path, image_alt_fr, image_alt_en, link_url, link_label_fr, link_label_en,";
        $sql .= " position, fk_album, date_creation, fk_user_creat";
        $sql .= ") VALUES (";
        $sql .= (int) $this->entity;
        $sql .= ", '" . $this->db->escape($this->slug) . "'";
        $sql .= ", " . ((int) $this->published);
        $sql .= ", " . ((int) $this->featured);
        $sql .= ", '" . $this->db->escape($this->news_status) . "'";
        $sql .= ", '" . $this->db->escape($this->category) . "'";
        $sql .= ", " . $this->quoteOrNull($this->category_fr);
        $sql .= ", " . $this->quoteOrNull($this->category_en);
        $sql .= ", " . $this->quoteOrNull($this->badge_fr);
        $sql .= ", " . $this->quoteOrNull($this->badge_en);
        $sql .= ", '" . $this->db->escape($this->title_fr) . "'";
        $sql .= ", " . $this->quoteOrNull($this->title_en);
        $sql .= ", " . $this->quoteOrNull($this->body_fr);
        $sql .= ", " . $this->quoteOrNull($this->body_en);
        $sql .= ", " . $this->quoteOrNull($this->date_event);
        $sql .= ", " . $this->quoteOrNull($this->date_event_end);
        $sql .= ", " . $this->quoteOrNull($this->date_display_fr);
        $sql .= ", " . $this->quoteOrNull($this->date_display_en);
        $sql .= ", " . $this->quoteOrNull($this->image_path);
        $sql .= ", " . $this->quoteOrNull($this->image_alt_fr);
        $sql .= ", " . $this->quoteOrNull($this->image_alt_en);
        $sql .= ", " . $this->quoteOrNull($this->link_url);
        $sql .= ", " . $this->quoteOrNull($this->link_label_fr);
        $sql .= ", " . $this->quoteOrNull($this->link_label_en);
        $sql .= ", " . ((int) $this->position);
        $sql .= ", " . ($this->fk_album > 0 ? (int) $this->fk_album : 'NULL');
        $sql .= ", '" . $this->db->idate(dol_now()) . "'";
        $sql .= ", " . ((int) $user->id);
        $sql .= ")";

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'websitenews');

        if ($this->featured) {
            $this->unfeatureOthers();
        }
        return $this->id;
    }

    public function fetch($id)
    {
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitenews WHERE rowid = " . ((int) $id);
        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $obj = $this->db->fetch_object($res);
        if (!$obj) {
            return 0;
        }
        $this->loadFromObj($obj);
        return 1;
    }

    public function update($user)
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "websitenews SET ";
        $sql .= "slug = '" . $this->db->escape($this->slug) . "'";
        $sql .= ", published = " . ((int) $this->published);
        $sql .= ", featured = " . ((int) $this->featured);
        $sql .= ", news_status = '" . $this->db->escape($this->news_status) . "'";
        $sql .= ", category = '" . $this->db->escape($this->category) . "'";
        $sql .= ", category_fr = " . $this->quoteOrNull($this->category_fr);
        $sql .= ", category_en = " . $this->quoteOrNull($this->category_en);
        $sql .= ", badge_fr = " . $this->quoteOrNull($this->badge_fr);
        $sql .= ", badge_en = " . $this->quoteOrNull($this->badge_en);
        $sql .= ", title_fr = '" . $this->db->escape($this->title_fr) . "'";
        $sql .= ", title_en = " . $this->quoteOrNull($this->title_en);
        $sql .= ", body_fr = " . $this->quoteOrNull($this->body_fr);
        $sql .= ", body_en = " . $this->quoteOrNull($this->body_en);
        $sql .= ", date_event = " . $this->quoteOrNull($this->date_event);
        $sql .= ", date_event_end = " . $this->quoteOrNull($this->date_event_end);
        $sql .= ", date_display_fr = " . $this->quoteOrNull($this->date_display_fr);
        $sql .= ", date_display_en = " . $this->quoteOrNull($this->date_display_en);
        $sql .= ", image_path = " . $this->quoteOrNull($this->image_path);
        $sql .= ", image_alt_fr = " . $this->quoteOrNull($this->image_alt_fr);
        $sql .= ", image_alt_en = " . $this->quoteOrNull($this->image_alt_en);
        $sql .= ", link_url = " . $this->quoteOrNull($this->link_url);
        $sql .= ", link_label_fr = " . $this->quoteOrNull($this->link_label_fr);
        $sql .= ", link_label_en = " . $this->quoteOrNull($this->link_label_en);
        $sql .= ", position = " . ((int) $this->position);
        $sql .= ", fk_album = " . ($this->fk_album > 0 ? (int) $this->fk_album : 'NULL');
        $sql .= ", fk_user_modif = " . ((int) $user->id);
        $sql .= " WHERE rowid = " . ((int) $this->id);

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        if ($this->featured) {
            $this->unfeatureOthers();
        }
        return 1;
    }

    public function delete($user)
    {
        // Supprime le fichier image si géré par le module (répertoire uploads)
        $imgRelDir = trim(getDolGlobalString('WEBSITENEWS_IMG_RELDIR', 'assets/images/news/uploads'), '/');
        if ($this->image_path && strpos($this->image_path, $imgRelDir . '/') === 0) {
            $abs = self::siteRoot() . '/' . $this->image_path;
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "websitenews WHERE rowid = " . ((int) $this->id);
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return 1;
    }

    /**
     * @return WebsiteNews[]
     */
    public function fetchAll($onlyPublished = false)
    {
        global $conf;
        $out = [];
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitenews";
        $sql .= " WHERE entity = " . ((int) $conf->entity);
        if ($onlyPublished) {
            $sql .= " AND published = 1";
        }
        $sql .= " ORDER BY position ASC, date_event DESC, rowid DESC";
        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return $out;
        }
        while ($obj = $this->db->fetch_object($res)) {
            $n = new WebsiteNews($this->db);
            $n->loadFromObj($obj);
            $out[] = $n;
        }
        return $out;
    }

    private function loadFromObj($obj)
    {
        $this->id = (int) $obj->rowid;
        $this->entity = (int) $obj->entity;
        $this->slug = $obj->slug;
        $this->published = (int) $obj->published;
        $this->featured = (int) $obj->featured;
        $this->news_status = $obj->news_status;
        $this->category = $obj->category;
        $this->category_fr = $obj->category_fr;
        $this->category_en = $obj->category_en;
        $this->badge_fr = $obj->badge_fr;
        $this->badge_en = $obj->badge_en;
        $this->title_fr = $obj->title_fr;
        $this->title_en = $obj->title_en;
        $this->body_fr = $obj->body_fr;
        $this->body_en = $obj->body_en;
        $this->date_event = $obj->date_event;
        $this->date_event_end = $obj->date_event_end;
        $this->date_display_fr = $obj->date_display_fr;
        $this->date_display_en = $obj->date_display_en;
        $this->image_path = $obj->image_path;
        $this->image_alt_fr = $obj->image_alt_fr;
        $this->image_alt_en = $obj->image_alt_en;
        $this->link_url = $obj->link_url;
        $this->link_label_fr = $obj->link_label_fr;
        $this->link_label_en = $obj->link_label_en;
        $this->position = (int) $obj->position;
        // Colonne absente tant que la migration (ensureSchema) n'a pas tourné
        $this->fk_album = isset($obj->fk_album) ? (int) $obj->fk_album : 0;
    }

    private function quoteOrNull($val)
    {
        if ($val === null || $val === '') {
            return 'NULL';
        }
        return "'" . $this->db->escape($val) . "'";
    }

    /**
     * Une seule actu "à la une" : décoche les autres.
     */
    private function unfeatureOthers()
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "websitenews SET featured = 0";
        $sql .= " WHERE entity = " . ((int) $this->entity) . " AND rowid <> " . ((int) $this->id);
        $this->db->query($sql);
    }

    private function ensureUniqueSlug($slug)
    {
        global $conf;
        $base = $slug;
        $i = 2;
        while (true) {
            $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "websitenews";
            $sql .= " WHERE slug = '" . $this->db->escape($slug) . "'";
            $sql .= " AND entity = " . ((int) $conf->entity);
            if (!empty($this->id)) {
                $sql .= " AND rowid <> " . ((int) $this->id);
            }
            $res = $this->db->query($sql);
            if (!$res || $this->db->num_rows($res) == 0) {
                return $slug;
            }
            $slug = $base . '-' . $i;
            $i++;
        }
    }

    public static function makeSlug($str)
    {
        $slug = dol_string_unaccent((string) $str);
        $slug = strtolower($slug);
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);
        $slug = trim($slug, '-');
        if ($slug === '') {
            $slug = 'actu';
        }
        return substr($slug, 0, 60);
    }

    // ─────────────────────────────────────────────────────────────────────
    // Chemins de publication (site web sur le même serveur)
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Racine du site web. Par défaut : parent de la racine Dolibarr
     * (/www/admin → /www). Surchargée par WEBSITENEWS_SITE_ROOT.
     */
    public static function siteRoot()
    {
        $root = getDolGlobalString('WEBSITENEWS_SITE_ROOT', '');
        if (!empty($root)) {
            return rtrim($root, '/');
        }
        return dirname(DOL_DOCUMENT_ROOT);
    }

    public static function jsonAbsolutePath()
    {
        $rel = trim(getDolGlobalString('WEBSITENEWS_JSON_RELPATH', 'data/news/actualites.json'), '/');
        return self::siteRoot() . '/' . $rel;
    }

    public static function imageAbsoluteDir()
    {
        $rel = trim(getDolGlobalString('WEBSITENEWS_IMG_RELDIR', 'assets/images/news/uploads'), '/');
        return self::siteRoot() . '/' . $rel;
    }

    public static function imageRelativeDir()
    {
        return trim(getDolGlobalString('WEBSITENEWS_IMG_RELDIR', 'assets/images/news/uploads'), '/');
    }

    // ─────────────────────────────────────────────────────────────────────
    // Image : upload + redimensionnement → répertoire du site
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Traite un fichier uploadé ($_FILES['...']) : validation, redimension
     * à WEBSITENEWS_IMG_MAXWIDTH, conversion JPEG, écriture dans $absDir.
     * Utilisé pour les images d'actus ET les médias/couvertures d'albums.
     * Retourne le nom de fichier écrit, ou null + $errorMsg.
     *
     * @param array  $file         Entrée de $_FILES
     * @param string $absDir       Répertoire absolu de destination
     * @param string $filenameBase Préfixe du nom de fichier (sans extension)
     * @param string $errorMsg     Message d'erreur en sortie
     * @param int    $minWidth     Largeur minimale acceptée (px)
     * @return string|null
     */
    public static function resizeAndStoreImage($file, $absDir, $filenameBase, &$errorMsg, $minWidth = 800)
    {
        $errorMsg = '';
        if (empty($file) || !isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
            return null; // pas de fichier : pas une erreur
        }
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errorMsg = "Erreur d'upload (code " . $file['error'] . ")";
            return null;
        }
        if ($file['size'] > 12 * 1024 * 1024) {
            $errorMsg = "Image trop lourde (max 12 Mo)";
            return null;
        }

        $info = @getimagesize($file['tmp_name']);
        if (!$info) {
            $errorMsg = "Le fichier n'est pas une image valide";
            return null;
        }
        list($w, $h, $type) = $info;

        if ($w < $minWidth) {
            $errorMsg = "Image trop petite (" . $w . " px de large) : minimum " . $minWidth . " px, recommandé 1600 px";
            return null;
        }

        switch ($type) {
            case IMAGETYPE_JPEG:
                $src = @imagecreatefromjpeg($file['tmp_name']);
                break;
            case IMAGETYPE_PNG:
                $src = @imagecreatefrompng($file['tmp_name']);
                break;
            case IMAGETYPE_WEBP:
                $src = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($file['tmp_name']) : false;
                break;
            default:
                $errorMsg = "Format non géré : utilisez JPG, PNG ou WebP";
                return null;
        }
        if (!$src) {
            $errorMsg = "Impossible de lire l'image (format corrompu ?)";
            return null;
        }

        // Redimensionnement à la largeur max configurée
        $maxW = max(400, (int) getDolGlobalString('WEBSITENEWS_IMG_MAXWIDTH', '1600'));
        $quality = min(100, max(40, (int) getDolGlobalString('WEBSITENEWS_IMG_QUALITY', '82')));
        if ($w > $maxW) {
            $newW = $maxW;
            $newH = (int) round($h * $maxW / $w);
            $dst = imagecreatetruecolor($newW, $newH);
            // Fond blanc pour les PNG transparents convertis en JPEG
            $white = imagecolorallocate($dst, 255, 255, 255);
            imagefill($dst, 0, 0, $white);
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $newW, $newH, $w, $h);
            imagedestroy($src);
        } else {
            $dst = $src;
        }

        if (!is_dir($absDir) && !@mkdir($absDir, 0755, true)) {
            imagedestroy($dst);
            $errorMsg = "Impossible de créer le répertoire images du site : " . $absDir;
            return null;
        }

        // Suffixe unique : timestamp + aléa court (plusieurs uploads dans la même seconde)
        $filename = $filenameBase . '-' . dol_print_date(dol_now(), '%Y%m%d%H%M%S') . '-' . substr(md5(uniqid('', true)), 0, 6) . '.jpg';
        $abs = $absDir . '/' . $filename;

        if (!imagejpeg($dst, $abs, $quality)) {
            imagedestroy($dst);
            $errorMsg = "Impossible d'écrire l'image dans " . $abs;
            return null;
        }
        imagedestroy($dst);
        @chmod($abs, 0644);

        return $filename;
    }

    /**
     * Upload de l'image de tuile d'une actu. Retourne le chemin relatif
     * au site, ou null + $this->error en cas d'échec.
     */
    public function processImageUpload($file)
    {
        $slug = $this->slug ? $this->slug : self::makeSlug($this->title_fr);
        $err = '';
        $filename = self::resizeAndStoreImage($file, self::imageAbsoluteDir(), 'news-' . $slug, $err);
        if ($filename === null) {
            if ($err !== '') {
                $this->error = $err;
            }
            return null;
        }

        // Supprime l'ancienne image gérée par le module
        $imgRelDir = self::imageRelativeDir();
        if ($this->image_path && strpos($this->image_path, $imgRelDir . '/') === 0) {
            $old = self::siteRoot() . '/' . $this->image_path;
            if (is_file($old)) {
                @unlink($old);
            }
        }

        return $imgRelDir . '/' . $filename;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Publication JSON
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Formate une date/période pour affichage. $lang = 'fr'|'en'.
     */
    public static function formatDateDisplay($start, $end, $lang)
    {
        if (empty($start)) {
            return '';
        }
        $monthsFr = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
        $monthsEn = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

        $p = function ($iso) use ($monthsFr, $monthsEn, $lang) {
            $ts = strtotime($iso);
            $d = (int) date('j', $ts);
            $m = (int) date('n', $ts);
            $y = (int) date('Y', $ts);
            if ($lang === 'fr') {
                return ['d' => $d, 'm' => $monthsFr[$m], 'y' => $y];
            }
            return ['d' => $d, 'm' => $monthsEn[$m], 'y' => $y];
        };

        $a = $p($start);
        if (empty($end) || $end === $start) {
            return $lang === 'fr'
                ? $a['d'] . ' ' . $a['m'] . ' ' . $a['y']
                : $a['m'] . ' ' . $a['d'] . ', ' . $a['y'];
        }
        $b = $p($end);
        if ($lang === 'fr') {
            if ($a['m'] === $b['m'] && $a['y'] === $b['y']) {
                return $a['d'] . ' – ' . $b['d'] . ' ' . $b['m'] . ' ' . $b['y'];
            }
            if ($a['y'] === $b['y']) {
                return $a['d'] . ' ' . $a['m'] . ' – ' . $b['d'] . ' ' . $b['m'] . ' ' . $b['y'];
            }
            return $a['d'] . ' ' . $a['m'] . ' ' . $a['y'] . ' – ' . $b['d'] . ' ' . $b['m'] . ' ' . $b['y'];
        }
        if ($a['m'] === $b['m'] && $a['y'] === $b['y']) {
            return $a['m'] . ' ' . $a['d'] . ' – ' . $b['d'] . ', ' . $b['y'];
        }
        if ($a['y'] === $b['y']) {
            return $a['m'] . ' ' . $a['d'] . ' – ' . $b['m'] . ' ' . $b['d'] . ', ' . $b['y'];
        }
        return $a['m'] . ' ' . $a['d'] . ', ' . $a['y'] . ' – ' . $b['m'] . ' ' . $b['d'] . ', ' . $b['y'];
    }

    /**
     * Représentation d'une actu pour le JSON du site.
     * L'anglais retombe sur le français quand il est vide, pour que le
     * JS du site n'ait aucune logique de fallback à gérer.
     */
    public function toSiteArray()
    {
        $cats = self::categories();
        $stats = self::statuses();

        $catFr = $this->category === 'other'
            ? ($this->category_fr ?: 'Autre')
            : ($cats[$this->category]['fr'] ?? $this->category);
        $catEn = $this->category === 'other'
            ? ($this->category_en ?: $catFr)
            : ($cats[$this->category]['en'] ?? $catFr);

        $badgeFr = $this->badge_fr ?: ($stats[$this->news_status]['fr'] ?? '');
        $badgeEn = $this->badge_en ?: ($this->badge_fr ? $badgeFr : ($stats[$this->news_status]['en'] ?? ''));

        $dateFr = $this->date_display_fr ?: self::formatDateDisplay($this->date_event, $this->date_event_end, 'fr');
        $dateEn = $this->date_display_en ?: ($this->date_display_fr ? $dateFr : self::formatDateDisplay($this->date_event, $this->date_event_end, 'en'));

        $item = [
            'slug'     => $this->slug,
            'status'   => $this->news_status,
            'featured' => (bool) $this->featured,
            'category' => [
                'code' => $this->category,
                'fr'   => $catFr,
                'en'   => $catEn ?: $catFr,
            ],
            'badge' => [
                'fr' => $badgeFr,
                'en' => $badgeEn ?: $badgeFr,
            ],
            'title' => [
                'fr' => (string) $this->title_fr,
                'en' => $this->title_en ?: (string) $this->title_fr,
            ],
            'body' => [
                'fr' => (string) $this->body_fr,
                'en' => $this->body_en ?: (string) $this->body_fr,
            ],
            'date' => [
                'iso' => $this->date_event ?: '',
                'fr'  => $dateFr,
                'en'  => $dateEn,
            ],
            'image' => [
                'src' => (string) $this->image_path,
                'alt' => [
                    'fr' => $this->image_alt_fr ?: (string) $this->title_fr,
                    'en' => $this->image_alt_en ?: ($this->image_alt_fr ?: ($this->title_en ?: (string) $this->title_fr)),
                ],
            ],
        ];

        if ($this->link_url) {
            $item['link'] = [
                'url' => $this->link_url,
                'label' => [
                    'fr' => $this->link_label_fr ?: 'En savoir plus →',
                    'en' => $this->link_label_en ?: ($this->link_label_fr ? ($this->link_label_fr) : 'Learn more →'),
                ],
            ];
        }

        // Album de la galerie lié : uniquement s'il est publié (sinon le
        // lien mènerait sur une page vide). Requête tolérante : la table
        // peut ne pas exister tant que la migration n'a pas tourné.
        if ($this->fk_album > 0) {
            $sql = "SELECT slug FROM " . MAIN_DB_PREFIX . "websitealbum";
            $sql .= " WHERE rowid = " . ((int) $this->fk_album) . " AND published = 1";
            $res = $this->db->query($sql);
            $obj = $res ? $this->db->fetch_object($res) : null;
            if ($obj) {
                $item['album'] = ['slug' => $obj->slug];
            }
        }

        return $item;
    }

    /**
     * Régénère le JSON du site à partir des actus publiées.
     * Écriture atomique (tmp + rename). Retourne 1 ou -1 (+ $this->error).
     */
    public function publish()
    {
        $items = $this->fetchAll(true);
        $data = [
            'generated' => dol_print_date(dol_now(), '%Y-%m-%dT%H:%M:%S'),
            'source'    => 'dolibarr/websitenews',
            'items'     => array_map(function ($n) {
                return $n->toSiteArray();
            }, $items),
        ];

        $path = self::jsonAbsolutePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            $this->error = "Impossible de créer le répertoire : " . $dir;
            return -1;
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if ($json === false) {
            $this->error = "Échec d'encodage JSON : " . json_last_error_msg();
            return -1;
        }

        $tmp = $path . '.tmp';
        if (@file_put_contents($tmp, $json) === false) {
            $this->error = "Impossible d'écrire : " . $tmp;
            return -1;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $this->error = "Impossible de remplacer : " . $path;
            return -1;
        }
        @chmod($path, 0644);
        return 1;
    }
}
