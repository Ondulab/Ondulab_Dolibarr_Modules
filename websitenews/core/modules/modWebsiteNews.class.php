<?php
/* Copyright (C) 2026 Ondulab — Module WebsiteNews pour Dolibarr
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
 * Gestion des actualités du site ondulab.com depuis Dolibarr.
 * À chaque enregistrement, le module publie un fichier JSON dans
 * l'arborescence du site web (même serveur OVH) et copie les images.
 * La page actualites.html du site lit ce JSON côté client.
 */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module WebsiteNews
 */
class modWebsiteNews extends DolibarrModules
{
    /**
     * Constructor — Define module properties
     */
    public function __construct($db)
    {
        global $langs, $conf;

        $this->db = $db;

        // ── Identification ──────────────────────────────────────────────
        $this->numero        = 610300;          // ocrainvoice=610100, paypalsync=610200
        $this->rights_class  = 'websitenews';
        $this->family        = 'other';
        $this->family_position = 86;
        $this->module_position = 86;
        $this->name          = preg_replace('/^mod/i', '', get_class($this));
        $this->description   = 'Actualités et galerie du site ondulab.com — saisie, publication JSON, images et albums';
        $this->version       = '1.1.0';
        $this->const_name    = 'MAIN_MODULE_' . strtoupper($this->name);
        $this->picto         = 'fa-newspaper';
        $this->editor_name   = 'Ondulab';
        $this->editor_url    = 'https://ondulab.com';

        $this->url_last_version = '';

        // ── Langues ──────────────────────────────────────────────────────
        $this->langfiles = ['websitenews@websitenews'];

        $this->module_parts = [
            'triggers'  => 0,
            'login'     => 0,
            'substitutions' => 0,
            'menus'     => 0,
            'theme'     => 0,
            'tpl'       => 0,
            'barcode'   => 0,
            'models'    => 0,
            'css'       => [],
            'js'        => [],
            'hooks'     => [],
            'moduleforexternal' => 0,
        ];

        $this->tabs = [];
        $this->dictionaries = [];

        // ── Constantes de configuration ──────────────────────────────────
        // Le site web est à la racine /www, Dolibarr dans /www/admin →
        // la racine du site est le parent de DOL_DOCUMENT_ROOT.
        $this->const = [
            ['WEBSITENEWS_SITE_ROOT',   'chaine', '', 'Racine du site web (vide = parent de la racine Dolibarr)', 0, 'allentities'],
            ['WEBSITENEWS_JSON_RELPATH', 'chaine', 'data/news/actualites.json', 'Chemin du JSON publié, relatif à la racine du site', 0, 'allentities'],
            ['WEBSITENEWS_IMG_RELDIR',  'chaine', 'assets/images/news/uploads', 'Répertoire des images uploadées, relatif à la racine du site', 0, 'allentities'],
            ['WEBSITENEWS_IMG_MAXWIDTH', 'chaine', '1600', 'Largeur max des images publiées (px)', 0, 'allentities'],
            ['WEBSITENEWS_IMG_QUALITY', 'chaine', '82', 'Qualité JPEG des images publiées (0-100)', 0, 'allentities'],
            ['WEBSITENEWS_ALBUMS_JSON_RELPATH', 'chaine', 'data/galerie/albums.json', 'Chemin du JSON galerie publié, relatif à la racine du site', 0, 'allentities'],
            ['WEBSITENEWS_ALBUM_IMG_RELDIR', 'chaine', 'assets/images/galerie/uploads', 'Répertoire des médias de la galerie, relatif à la racine du site', 0, 'allentities'],
        ];

        // ── Droits ──────────────────────────────────────────────────────
        $this->rights = [];
        $r = 0;

        $this->rights[$r][0] = $this->numero + 1;
        $this->rights[$r][1] = 'Lire les actualités du site';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 1;
        $this->rights[$r][4] = 'read';
        $r++;

        $this->rights[$r][0] = $this->numero + 2;
        $this->rights[$r][1] = 'Créer / Modifier / Publier les actualités du site';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'write';
        $r++;

        $this->rights[$r][0] = $this->numero + 3;
        $this->rights[$r][1] = 'Supprimer les actualités du site';
        $this->rights[$r][2] = 'd';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'delete';
        $r++;

        // ── Menus ────────────────────────────────────────────────────────
        $this->menu = [];
        $r = 0;

        // L'icône du menu haut vient de la clé 'prefix' (persistée dans
        // llx_menu à l'activation, rendue par print_text_menu_entry) : sans
        // elle, Dolibarr affiche l'icône générique.
        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=websitenews',
            'type'     => 'top',
            'titre'    => 'SiteNews',
            'prefix'   => '<span class="fas fa-newspaper fa-fw"></span>',
            'mainmenu' => 'websitenews',
            'leftmenu' => '',
            'url'      => '/websitenews/news_list.php',
            'langs'    => 'websitenews@websitenews',
            'position' => 100,
            'enabled'  => 'isModEnabled("websitenews")',
            'perms'    => '$user->hasRight("websitenews", "read")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=websitenews',
            'type'     => 'left',
            'titre'    => 'SiteNewsList',
            'prefix'   => 'fa-list',
            'mainmenu' => 'websitenews',
            'leftmenu' => 'websitenews_list',
            'url'      => '/websitenews/news_list.php',
            'langs'    => 'websitenews@websitenews',
            'position' => 110,
            'enabled'  => 'isModEnabled("websitenews")',
            'perms'    => '$user->hasRight("websitenews", "read")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=websitenews',
            'type'     => 'left',
            'titre'    => 'SiteNewsNew',
            'prefix'   => 'fa-plus',
            'mainmenu' => 'websitenews',
            'leftmenu' => 'websitenews_new',
            'url'      => '/websitenews/news_card.php?action=create',
            'langs'    => 'websitenews@websitenews',
            'position' => 120,
            'enabled'  => 'isModEnabled("websitenews")',
            'perms'    => '$user->hasRight("websitenews", "write")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=websitenews',
            'type'     => 'left',
            'titre'    => 'SiteAlbums',
            'prefix'   => 'fa-images',
            'mainmenu' => 'websitenews',
            'leftmenu' => 'websitenews_albums',
            'url'      => '/websitenews/album_list.php',
            'langs'    => 'websitenews@websitenews',
            'position' => 130,
            'enabled'  => 'isModEnabled("websitenews")',
            'perms'    => '$user->hasRight("websitenews", "read")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=websitenews',
            'type'     => 'left',
            'titre'    => 'SiteAlbumNew',
            'prefix'   => 'fa-plus',
            'mainmenu' => 'websitenews',
            'leftmenu' => 'websitenews_album_new',
            'url'      => '/websitenews/album_card.php?action=create',
            'langs'    => 'websitenews@websitenews',
            'position' => 140,
            'enabled'  => 'isModEnabled("websitenews")',
            'perms'    => '$user->hasRight("websitenews", "write")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;
    }

    /**
     * Function called when module is enabled.
     */
    public function init($options = '')
    {
        $sql = [];

        $result = $this->_load_tables('/websitenews/sql/');
        if ($result < 0) {
            return -1;
        }

        // Migration : les .sql ne sont rejoués qu'à l'activation et ne
        // modifient pas les tables existantes — ensureSchema ajoute
        // fk_album aux installations antérieures à la 1.1.0.
        require_once __DIR__ . '/../../class/websitealbum.class.php';
        WebsiteAlbum::ensureSchema($this->db);

        return $this->_init($sql, $options);
    }

    /**
     * Function called when module is disabled.
     */
    public function remove($options = '')
    {
        $sql = [];
        return $this->_remove($sql, $options);
    }
}
