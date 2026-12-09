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
 * Classe métier : albums de la galerie (photos + vidéos) + publication JSON.
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';
require_once __DIR__ . '/websitenews.class.php';

class WebsiteAlbum extends CommonObject
{
    public $element = 'websitealbum';
    public $table_element = 'websitealbum';

    public $id;
    public $entity;
    public $slug;
    public $published = 0;
    public $listed = 1;
    public $title_fr;
    public $title_en;
    public $descr_fr;
    public $descr_en;
    public $cover_path;
    public $position = 0;

    public function __construct($db)
    {
        $this->db = $db;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Schéma : création/migration à la demande (la table llx_websitenews
    // de prod ne reçoit fk_album qu'ici, Dolibarr ne rejouant les .sql
    // qu'à l'activation du module).
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Crée les tables albums/médias si absentes et ajoute fk_album aux
     * actus si absent. Idempotent. Retourne la liste des actions faites.
     */
    public static function ensureSchema($db)
    {
        $done = [];

        $sqlAlbum = "CREATE TABLE IF NOT EXISTS " . MAIN_DB_PREFIX . "websitealbum (
            rowid            INTEGER      NOT NULL AUTO_INCREMENT,
            entity           INTEGER      NOT NULL DEFAULT 1,
            slug             VARCHAR(64)  NOT NULL,
            published        TINYINT      NOT NULL DEFAULT 0,
            listed           TINYINT      NOT NULL DEFAULT 1,
            title_fr         VARCHAR(255) NOT NULL,
            title_en         VARCHAR(255) DEFAULT NULL,
            descr_fr         TEXT,
            descr_en         TEXT,
            cover_path       VARCHAR(255) DEFAULT NULL,
            position         INTEGER      NOT NULL DEFAULT 0,
            date_creation    DATETIME     NOT NULL,
            tms              TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            fk_user_creat    INTEGER      NOT NULL,
            fk_user_modif    INTEGER      DEFAULT NULL,
            PRIMARY KEY (rowid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $sqlMedia = "CREATE TABLE IF NOT EXISTS " . MAIN_DB_PREFIX . "websitealbummedia (
            rowid            INTEGER      NOT NULL AUTO_INCREMENT,
            fk_album         INTEGER      NOT NULL,
            media_type       VARCHAR(10)  NOT NULL DEFAULT 'image',
            image_path       VARCHAR(255) DEFAULT NULL,
            video_url        VARCHAR(500) DEFAULT NULL,
            caption_fr       VARCHAR(255) DEFAULT NULL,
            caption_en       VARCHAR(255) DEFAULT NULL,
            position         INTEGER      NOT NULL DEFAULT 0,
            date_creation    DATETIME     NOT NULL,
            fk_user_creat    INTEGER      NOT NULL,
            PRIMARY KEY (rowid)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        foreach (['websitealbum' => $sqlAlbum, 'websitealbummedia' => $sqlMedia] as $name => $sql) {
            $check = $db->query("SHOW TABLES LIKE '" . MAIN_DB_PREFIX . $name . "'");
            if ($check && $db->num_rows($check) == 0) {
                if ($db->query($sql)) {
                    $done[] = "table " . MAIN_DB_PREFIX . $name . " créée";
                }
            }
        }

        $check = $db->query("SHOW COLUMNS FROM " . MAIN_DB_PREFIX . "websitenews LIKE 'fk_album'");
        if ($check && $db->num_rows($check) == 0) {
            if ($db->query("ALTER TABLE " . MAIN_DB_PREFIX . "websitenews ADD COLUMN fk_album INTEGER DEFAULT NULL")) {
                $done[] = "colonne fk_album ajoutée à " . MAIN_DB_PREFIX . "websitenews";
            }
        }

        return $done;
    }

    // ─────────────────────────────────────────────────────────────────────
    // CRUD album
    // ─────────────────────────────────────────────────────────────────────

    public function create($user)
    {
        global $conf;

        $this->entity = (int) $conf->entity;
        if (empty($this->slug)) {
            $this->slug = WebsiteNews::makeSlug($this->title_fr);
        }
        $this->slug = $this->ensureUniqueSlug($this->slug);

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "websitealbum (";
        $sql .= "entity, slug, published, listed, title_fr, title_en, descr_fr, descr_en,";
        $sql .= " cover_path, position, date_creation, fk_user_creat";
        $sql .= ") VALUES (";
        $sql .= (int) $this->entity;
        $sql .= ", '" . $this->db->escape($this->slug) . "'";
        $sql .= ", " . ((int) $this->published);
        $sql .= ", " . ((int) $this->listed);
        $sql .= ", '" . $this->db->escape($this->title_fr) . "'";
        $sql .= ", " . $this->quoteOrNull($this->title_en);
        $sql .= ", " . $this->quoteOrNull($this->descr_fr);
        $sql .= ", " . $this->quoteOrNull($this->descr_en);
        $sql .= ", " . $this->quoteOrNull($this->cover_path);
        $sql .= ", " . ((int) $this->position);
        $sql .= ", '" . $this->db->idate(dol_now()) . "'";
        $sql .= ", " . ((int) $user->id);
        $sql .= ")";

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'websitealbum');
        return $this->id;
    }

    public function fetch($id)
    {
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitealbum WHERE rowid = " . ((int) $id);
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
        $sql = "UPDATE " . MAIN_DB_PREFIX . "websitealbum SET ";
        $sql .= "slug = '" . $this->db->escape($this->slug) . "'";
        $sql .= ", published = " . ((int) $this->published);
        $sql .= ", listed = " . ((int) $this->listed);
        $sql .= ", title_fr = '" . $this->db->escape($this->title_fr) . "'";
        $sql .= ", title_en = " . $this->quoteOrNull($this->title_en);
        $sql .= ", descr_fr = " . $this->quoteOrNull($this->descr_fr);
        $sql .= ", descr_en = " . $this->quoteOrNull($this->descr_en);
        $sql .= ", cover_path = " . $this->quoteOrNull($this->cover_path);
        $sql .= ", position = " . ((int) $this->position);
        $sql .= ", fk_user_modif = " . ((int) $user->id);
        $sql .= " WHERE rowid = " . ((int) $this->id);

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return 1;
    }

    /**
     * Supprime l'album, ses médias (fichiers du module inclus) et détache
     * les actus qui pointaient dessus.
     */
    public function delete($user)
    {
        foreach ($this->fetchMedia() as $m) {
            $this->deleteMediaFileIfOwned($m->image_path);
        }
        $this->deleteMediaFileIfOwned($this->cover_path);

        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "websitealbummedia WHERE fk_album = " . ((int) $this->id));
        $this->db->query("UPDATE " . MAIN_DB_PREFIX . "websitenews SET fk_album = NULL WHERE fk_album = " . ((int) $this->id));

        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "websitealbum WHERE rowid = " . ((int) $this->id);
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return 1;
    }

    /**
     * @return WebsiteAlbum[]
     */
    public function fetchAll($onlyPublished = false)
    {
        global $conf;
        $out = [];
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitealbum";
        $sql .= " WHERE entity = " . ((int) $conf->entity);
        if ($onlyPublished) {
            $sql .= " AND published = 1";
        }
        $sql .= " ORDER BY position ASC, rowid ASC";
        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return $out;
        }
        while ($obj = $this->db->fetch_object($res)) {
            $a = new WebsiteAlbum($this->db);
            $a->loadFromObj($obj);
            $out[] = $a;
        }
        return $out;
    }

    private function loadFromObj($obj)
    {
        $this->id = (int) $obj->rowid;
        $this->entity = (int) $obj->entity;
        $this->slug = $obj->slug;
        $this->published = (int) $obj->published;
        $this->listed = (int) $obj->listed;
        $this->title_fr = $obj->title_fr;
        $this->title_en = $obj->title_en;
        $this->descr_fr = $obj->descr_fr;
        $this->descr_en = $obj->descr_en;
        $this->cover_path = $obj->cover_path;
        $this->position = (int) $obj->position;
    }

    private function quoteOrNull($val)
    {
        if ($val === null || $val === '') {
            return 'NULL';
        }
        return "'" . $this->db->escape($val) . "'";
    }

    private function ensureUniqueSlug($slug)
    {
        global $conf;
        $base = $slug;
        $i = 2;
        while (true) {
            $sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "websitealbum";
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

    // ─────────────────────────────────────────────────────────────────────
    // Chemins de publication
    // ─────────────────────────────────────────────────────────────────────

    public static function jsonAbsolutePath()
    {
        $rel = trim(getDolGlobalString('WEBSITENEWS_ALBUMS_JSON_RELPATH', 'data/galerie/albums.json'), '/');
        return WebsiteNews::siteRoot() . '/' . $rel;
    }

    public static function imageAbsoluteDir()
    {
        return WebsiteNews::siteRoot() . '/' . self::imageRelativeDir();
    }

    public static function imageRelativeDir()
    {
        return trim(getDolGlobalString('WEBSITENEWS_ALBUM_IMG_RELDIR', 'assets/images/galerie/uploads'), '/');
    }

    /**
     * Supprime un fichier si (et seulement si) il est dans le répertoire
     * d'uploads géré par le module — jamais les images versionnées du site.
     */
    private function deleteMediaFileIfOwned($relPath)
    {
        $relDir = self::imageRelativeDir();
        if ($relPath && strpos($relPath, $relDir . '/') === 0) {
            $abs = WebsiteNews::siteRoot() . '/' . $relPath;
            if (is_file($abs)) {
                @unlink($abs);
            }
        }
    }

    // ─────────────────────────────────────────────────────────────────────
    // Couverture
    // ─────────────────────────────────────────────────────────────────────

    public function processCoverUpload($file)
    {
        $slug = $this->slug ? $this->slug : WebsiteNews::makeSlug($this->title_fr);
        $err = '';
        $filename = WebsiteNews::resizeAndStoreImage($file, self::imageAbsoluteDir(), 'album-' . $slug . '-cover', $err);
        if ($filename === null) {
            if ($err !== '') {
                $this->error = $err;
            }
            return null;
        }
        $this->deleteMediaFileIfOwned($this->cover_path);
        return self::imageRelativeDir() . '/' . $filename;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Médias
    // ─────────────────────────────────────────────────────────────────────

    /**
     * @return object[] Lignes médias triées (position puis rowid)
     */
    public function fetchMedia()
    {
        $out = [];
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitealbummedia";
        $sql .= " WHERE fk_album = " . ((int) $this->id);
        $sql .= " ORDER BY position ASC, rowid ASC";
        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return $out;
        }
        while ($obj = $this->db->fetch_object($res)) {
            $out[] = $obj;
        }
        return $out;
    }

    private function nextMediaPosition()
    {
        $sql = "SELECT MAX(position) AS maxpos FROM " . MAIN_DB_PREFIX . "websitealbummedia";
        $sql .= " WHERE fk_album = " . ((int) $this->id);
        $res = $this->db->query($sql);
        $obj = $res ? $this->db->fetch_object($res) : null;
        return ($obj && $obj->maxpos !== null) ? ((int) $obj->maxpos + 10) : 10;
    }

    private function insertMedia($user, $type, $imagePath, $videoUrl, $captionFr, $captionEn, $position = null)
    {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "websitealbummedia (";
        $sql .= "fk_album, media_type, image_path, video_url, caption_fr, caption_en, position, date_creation, fk_user_creat";
        $sql .= ") VALUES (";
        $sql .= (int) $this->id;
        $sql .= ", '" . $this->db->escape($type) . "'";
        $sql .= ", " . $this->quoteOrNull($imagePath);
        $sql .= ", " . $this->quoteOrNull($videoUrl);
        $sql .= ", " . $this->quoteOrNull($captionFr);
        $sql .= ", " . $this->quoteOrNull($captionEn);
        $sql .= ", " . (int) ($position !== null ? $position : $this->nextMediaPosition());
        $sql .= ", '" . $this->db->idate(dol_now()) . "'";
        $sql .= ", " . ((int) $user->id);
        $sql .= ")";
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'websitealbummedia');
    }

    /**
     * Ajoute une photo uploadée. Retourne l'id du média ou -1.
     * Sans légende fournie, le nom du fichier (sans extension,
     * underscores → espaces) sert de légende française par défaut.
     */
    public function addImageMedia($user, $file, $captionFr = '', $captionEn = '')
    {
        $err = '';
        $filename = WebsiteNews::resizeAndStoreImage($file, self::imageAbsoluteDir(), 'album-' . $this->slug, $err, 400);
        if ($filename === null) {
            $this->error = $err ?: "Aucun fichier reçu";
            return -1;
        }
        if ($captionFr === '' && !empty($file['name'])) {
            $captionFr = trim(preg_replace('/[_\s]+/', ' ', pathinfo($file['name'], PATHINFO_FILENAME)));
        }
        return $this->insertMedia($user, 'image', self::imageRelativeDir() . '/' . $filename, null, $captionFr, $captionEn);
    }

    /**
     * Référence une image déjà présente dans l'arborescence du site
     * (reprise d'historique : on ne duplique pas les fichiers versionnés).
     */
    public function addExistingImageMedia($user, $relPath, $captionFr = '', $captionEn = '', $position = null)
    {
        return $this->insertMedia($user, 'image', $relPath, null, $captionFr, $captionEn, $position);
    }

    /**
     * Ajoute une vidéo YouTube/Vimeo par URL. Retourne l'id ou -1.
     */
    public function addVideoMedia($user, $url, $captionFr = '', $captionEn = '')
    {
        if (!self::parseVideoUrl($url)) {
            $this->error = "URL vidéo non reconnue : collez un lien YouTube (youtube.com / youtu.be) ou Vimeo (vimeo.com)";
            return -1;
        }
        return $this->insertMedia($user, 'video', null, $url, $captionFr, $captionEn);
    }

    /**
     * Met à jour légendes + position d'un média de cet album.
     */
    public function updateMedia($mediaId, $captionFr, $captionEn, $position)
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "websitealbummedia SET ";
        $sql .= "caption_fr = " . $this->quoteOrNull($captionFr);
        $sql .= ", caption_en = " . $this->quoteOrNull($captionEn);
        $sql .= ", position = " . ((int) $position);
        $sql .= " WHERE rowid = " . ((int) $mediaId) . " AND fk_album = " . ((int) $this->id);
        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return 1;
    }

    public function deleteMedia($mediaId)
    {
        $sql = "SELECT * FROM " . MAIN_DB_PREFIX . "websitealbummedia";
        $sql .= " WHERE rowid = " . ((int) $mediaId) . " AND fk_album = " . ((int) $this->id);
        $res = $this->db->query($sql);
        $obj = $res ? $this->db->fetch_object($res) : null;
        if (!$obj) {
            return 0;
        }
        $this->deleteMediaFileIfOwned($obj->image_path);
        if (!$this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "websitealbummedia WHERE rowid = " . ((int) $mediaId))) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        return 1;
    }

    public function countMedia()
    {
        $sql = "SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "websitealbummedia WHERE fk_album = " . ((int) $this->id);
        $res = $this->db->query($sql);
        $obj = $res ? $this->db->fetch_object($res) : null;
        return $obj ? (int) $obj->nb : 0;
    }

    /**
     * Analyse une URL YouTube/Vimeo. Retourne
     * ['provider','id','embed','poster'] ou null si non reconnue.
     * Le poster Vimeo reste vide (pas d'URL de vignette publique stable) :
     * le site affiche alors une tuile vidéo générique.
     */
    public static function parseVideoUrl($url)
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (preg_match('#^https?://(?:www\.)?(?:youtube\.com/(?:watch\?(?:.*&)?v=|shorts/|embed/)|youtu\.be/)([A-Za-z0-9_-]{6,15})#i', $url, $m)) {
            return [
                'provider' => 'youtube',
                'id'       => $m[1],
                'embed'    => 'https://www.youtube-nocookie.com/embed/' . $m[1],
                'poster'   => 'https://img.youtube.com/vi/' . $m[1] . '/hqdefault.jpg',
            ];
        }
        if (preg_match('#^https?://(?:www\.)?(?:player\.)?vimeo\.com/(?:video/)?(\d{6,12})#i', $url, $m)) {
            return [
                'provider' => 'vimeo',
                'id'       => $m[1],
                'embed'    => 'https://player.vimeo.com/video/' . $m[1],
                'poster'   => '',
            ];
        }
        return null;
    }

    // ─────────────────────────────────────────────────────────────────────
    // Publication JSON
    // ─────────────────────────────────────────────────────────────────────

    /**
     * Représentation d'un album pour le JSON du site. $articleMap :
     * fk_album => ['slug','title_fr','title_en'] des actus publiées.
     */
    public function toSiteArray($articleMap = [])
    {
        $mediaOut = [];
        $firstImage = '';
        foreach ($this->fetchMedia() as $m) {
            $entry = [
                'type' => $m->media_type,
                'caption' => [
                    'fr' => (string) $m->caption_fr,
                    'en' => $m->caption_en ?: (string) $m->caption_fr,
                ],
            ];
            if ($m->media_type === 'video') {
                $v = self::parseVideoUrl($m->video_url);
                if (!$v) {
                    continue; // URL devenue invalide : on l'ignore plutôt que de casser la page
                }
                $entry['url'] = (string) $m->video_url;
                $entry['embed'] = $v['embed'];
                $entry['poster'] = $v['poster'];
            } else {
                if (empty($m->image_path)) {
                    continue;
                }
                $entry['src'] = (string) $m->image_path;
                if ($firstImage === '') {
                    $firstImage = (string) $m->image_path;
                }
            }
            $mediaOut[] = $entry;
        }

        $item = [
            'slug'   => $this->slug,
            'listed' => (bool) $this->listed,
            'title' => [
                'fr' => (string) $this->title_fr,
                'en' => $this->title_en ?: (string) $this->title_fr,
            ],
            'description' => [
                'fr' => (string) $this->descr_fr,
                'en' => $this->descr_en ?: (string) $this->descr_fr,
            ],
            'cover' => $this->cover_path ?: $firstImage,
            'media' => $mediaOut,
        ];

        if (!empty($articleMap[$this->id])) {
            $a = $articleMap[$this->id];
            $item['article'] = [
                'slug' => $a['slug'],
                'title' => [
                    'fr' => (string) $a['title_fr'],
                    'en' => $a['title_en'] ?: (string) $a['title_fr'],
                ],
            ];
        }

        return $item;
    }

    /**
     * Actus publiées pointant vers un album : fk_album => infos article.
     */
    private function buildArticleMap()
    {
        global $conf;
        $map = [];
        $sql = "SELECT fk_album, slug, title_fr, title_en FROM " . MAIN_DB_PREFIX . "websitenews";
        $sql .= " WHERE entity = " . ((int) $conf->entity);
        $sql .= " AND published = 1 AND fk_album IS NOT NULL AND fk_album > 0";
        $sql .= " ORDER BY position ASC, rowid ASC";
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                if (!isset($map[(int) $obj->fk_album])) {
                    $map[(int) $obj->fk_album] = [
                        'slug' => $obj->slug,
                        'title_fr' => $obj->title_fr,
                        'title_en' => $obj->title_en,
                    ];
                }
            }
        }
        return $map;
    }

    /**
     * Régénère data/galerie/albums.json à partir des albums publiés.
     * Écriture atomique. Retourne 1 ou -1 (+ $this->error).
     */
    public function publish()
    {
        $articleMap = $this->buildArticleMap();
        $albums = $this->fetchAll(true);
        $data = [
            'generated' => dol_print_date(dol_now(), '%Y-%m-%dT%H:%M:%S'),
            'source'    => 'dolibarr/websitenews',
            'albums'    => array_map(function ($a) use ($articleMap) {
                return $a->toSiteArray($articleMap);
            }, $albums),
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

    /**
     * Republie les deux JSON (albums + actus) : les actus référencent les
     * albums et réciproquement, un enregistrement d'un côté doit donc
     * rafraîchir l'autre.
     */
    public static function publishAll($db)
    {
        $album = new WebsiteAlbum($db);
        $news = new WebsiteNews($db);
        $okAlbums = $album->publish();
        $okNews = $news->publish();
        if ($okAlbums < 0) {
            return [-1, $album->error];
        }
        if ($okNews < 0) {
            return [-1, $news->error];
        }
        return [1, ''];
    }
}
