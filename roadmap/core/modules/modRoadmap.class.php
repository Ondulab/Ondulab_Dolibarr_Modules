<?php
/* Copyright (C) 2026 Ondulab — Module Roadmap pour Dolibarr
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
 * Portage depuis l'intranet Sp3ctra — thème Jira dark
 *
 * Ce module gère des roadmaps de produit multi-instances avec
 * phases (streams), work items, tasks et registre des risques.
 */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module Roadmap
 */
class modRoadmap extends DolibarrModules
{
    /**
     * Constructor — Define module properties
     */
    public function __construct($db)
    {
        global $langs, $conf;

        $this->db = $db;

        // ── Identification ──────────────────────────────────────────────
        $this->numero        = 501000;          // ID unique du module (>= 500000 pour custom)
        $this->rights_class  = 'roadmap';       // Clé droits
        $this->family        = 'other';         // Famille dans l'écran d'activation
        $this->family_position = 85;
        $this->module_position = 85;
        $this->name          = preg_replace('/^mod/i', '', get_class($this));
        $this->description   = 'Roadmap produit — Gantt, Kanban, Phases, Tasks, Risques';
        $this->version       = '1.0.0';
        $this->const_name    = 'MAIN_MODULE_' . strtoupper($this->name);
        $this->picto         = 'roadmap@roadmap';  // img/object_roadmap.png dans le module
        $this->editor_name   = 'Ondulab';
        $this->editor_url    = 'https://ondulab.com';

        // ── URLs ─────────────────────────────────────────────────────────
        $this->url_last_version = '';

        // ── Langues ──────────────────────────────────────────────────────
        $this->langfiles = ['roadmap@roadmap'];

        // ── Tables SQL ───────────────────────────────────────────────────
        $this->module_parts = [
            'triggers'  => 0,
            'login'     => 0,
            'substitutions' => 0,
            'menus'     => 0,
            'theme'     => 0,
            'tpl'       => 0,
            'barcode'   => 0,
            'models'    => 0,
            'css'       => ['/roadmap/css/roadmap.css'],
            'js'        => [],
            'hooks'     => [],
            'moduleforexternal' => 0,
        ];

        // ── Tables à créer ───────────────────────────────────────────────
        $this->tabs = [];
        $this->dictionaries = [];

        // ── Constantes ───────────────────────────────────────────────────
        $this->const = [
            /* [name, type, value, desc, visible, entity] */
            [
                'ROADMAP_ADDON_PDF',
                'chaine',
                'standard',
                'Modèle PDF par défaut',
                0,
                'allentities'
            ],
        ];

        // ── Droits ──────────────────────────────────────────────────────
        $this->rights = [];
        $r = 0;

        // Lire
        $this->rights[$r][0] = $this->numero + 1;
        $this->rights[$r][1] = 'Lire les roadmaps';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 1;           // accordé par défaut
        $this->rights[$r][4] = 'read';
        $r++;

        // Écrire/Modifier
        $this->rights[$r][0] = $this->numero + 2;
        $this->rights[$r][1] = 'Créer / Modifier les roadmaps';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'write';
        $r++;

        // Supprimer
        $this->rights[$r][0] = $this->numero + 3;
        $this->rights[$r][1] = 'Supprimer les roadmaps';
        $this->rights[$r][2] = 'd';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'delete';
        $r++;

        // ── Menus ────────────────────────────────────────────────────────
        $this->menu = [];
        $r = 0;

        // Menu gauche - niveau 1
        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=roadmap',
            'type'     => 'top',
            'titre'    => 'Roadmap',
            'mainmenu' => 'roadmap',
            'leftmenu' => '',
            'url'      => '/roadmap/roadmap_list.php',
            'langs'    => 'roadmap@roadmap',
            'position' => 100,
            'enabled'  => 'isModEnabled("roadmap")',
            'perms'    => '$user->hasRight("roadmap", "read")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        // Sous-menu : Liste des roadmaps
        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=roadmap',
            'type'     => 'left',
            'titre'    => 'ListeRoadmaps',
            'mainmenu' => 'roadmap',
            'leftmenu' => 'roadmap_list',
            'url'      => '/roadmap/roadmap_list.php',
            'langs'    => 'roadmap@roadmap',
            'position' => 110,
            'enabled'  => 'isModEnabled("roadmap")',
            'perms'    => '$user->hasRight("roadmap", "read")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;

        // Sous-menu : Nouvelle roadmap
        $this->menu[$r] = [
            'fk_menu'  => 'fk_mainmenu=roadmap',
            'type'     => 'left',
            'titre'    => 'NouvelleRoadmap',
            'mainmenu' => 'roadmap',
            'leftmenu' => 'roadmap_new',
            'url'      => '/roadmap/roadmap_card.php?action=create',
            'langs'    => 'roadmap@roadmap',
            'position' => 120,
            'enabled'  => 'isModEnabled("roadmap")',
            'perms'    => '$user->hasRight("roadmap", "write")',
            'target'   => '',
            'user'     => 0,
        ];
        $r++;
    }

    /**
     * Function called when module is enabled.
     * Creates SQL tables, inserts default values, etc.
     */
    public function init($options = '')
    {
        global $conf, $langs;

        $sql = [];

        // Exécute les fichiers SQL dans /sql/
        $result = $this->_load_tables('/roadmap/sql/');
        if ($result < 0) {
            return -1;
        }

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
