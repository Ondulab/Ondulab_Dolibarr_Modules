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
 * Classe ORM — PRD (Product Requirements Document)
 * Sp3ctra Module Roadmap pour Dolibarr
 *
 * 1 PRD ↔ 1 Roadmap (relation forte). Le contenu structuré est stocké
 * en JSON dans content_json pour rester souple et compatible avec le
 * format de l'intranet d'origine.
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';

class Prd extends CommonObject
{
    public $element       = 'roadmap_prd';
    public $table_element = 'roadmap_prd';
    public $picto         = 'roadmap@roadmap';

    // ── Champs de la table ─────────────────────────────────────────────
    public $fk_roadmap;
    public $title;
    public $version       = '2.0';
    public $last_updated;
    public $content_json;
    public $date_creation;
    public $fk_user_creat;
    public $fk_user_modif;

    /**
     * Constructor
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Charge un PRD à partir de son rowid
     * @param int $id
     * @return int <0 erreur, 0 non trouvé, 1 succès
     */
    public function fetch($id)
    {
        $sql = "SELECT rowid, fk_roadmap, entity, title, version, last_updated,
                       content_json, date_creation, fk_user_creat, fk_user_modif
                FROM " . MAIN_DB_PREFIX . "roadmap_prd
                WHERE rowid = " . (int) $id;
        return $this->_fetchFromSql($sql);
    }

    /**
     * Charge un PRD à partir de l'ID de la roadmap associée
     * @param int $roadmapId
     * @return int <0 erreur, 0 non trouvé, 1 succès
     */
    public function fetchByRoadmap($roadmapId)
    {
        global $conf;
        $sql = "SELECT rowid, fk_roadmap, entity, title, version, last_updated,
                       content_json, date_creation, fk_user_creat, fk_user_modif
                FROM " . MAIN_DB_PREFIX . "roadmap_prd
                WHERE fk_roadmap = " . (int) $roadmapId
                . " AND entity = " . (int) $conf->entity;
        return $this->_fetchFromSql($sql);
    }

    /**
     * Helper interne — exécute la requête et hydrate l'objet
     */
    private function _fetchFromSql($sql)
    {
        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        $obj = $this->db->fetch_object($res);
        if (!$obj) return 0;

        $this->id            = (int) $obj->rowid;
        $this->fk_roadmap    = (int) $obj->fk_roadmap;
        $this->entity        = (int) $obj->entity;
        $this->title         = $obj->title;
        $this->version       = $obj->version;
        $this->last_updated  = $obj->last_updated;
        $this->content_json  = $obj->content_json;
        $this->date_creation = $obj->date_creation;
        $this->fk_user_creat = (int) $obj->fk_user_creat;
        $this->fk_user_modif = $obj->fk_user_modif !== null ? (int) $obj->fk_user_modif : null;
        return 1;
    }

    /**
     * Crée un PRD en base. content_json doit être renseigné.
     * @param User $user
     * @return int <0 erreur, rowid si succès
     */
    /**
     * Force la connexion MySQL courante en utf8mb4 pour pouvoir stocker
     * les emojis 4 octets (🎤🎧🔊🎯…) sans qu'ils soient remplacés par '?'.
     * Idempotent — sans effet sur les requêtes Dolibarr standard.
     */
    private function ensureUtf8mb4()
    {
        $this->db->query("SET NAMES utf8mb4");
    }

    public function create($user)
    {
        global $conf;
        if (empty($this->fk_roadmap)) {
            $this->error = 'fk_roadmap manquant';
            return -1;
        }
        $this->ensureUtf8mb4();
        $now = $this->db->idate(dol_now());
        $entity = isset($conf->entity) ? (int) $conf->entity : 1;
        $title  = $this->title ?: 'PRD';
        $ver    = $this->version ?: '2.0';
        $upd    = $this->last_updated ?: date('Y-m-d');
        $json   = (string) ($this->content_json ?: '{}');

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "roadmap_prd
                (fk_roadmap, entity, title, version, last_updated, content_json,
                 date_creation, fk_user_creat)
                VALUES (
                    " . (int) $this->fk_roadmap . ",
                    $entity,
                    '" . $this->db->escape($title) . "',
                    '" . $this->db->escape($ver) . "',
                    '" . $this->db->escape($upd) . "',
                    '" . $this->db->escape($json) . "',
                    '$now',
                    " . (int) $user->id . "
                )";
        if ($this->db->query($sql)) {
            $this->id            = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'roadmap_prd');
            $this->entity        = $entity;
            $this->date_creation = $now;
            $this->fk_user_creat = (int) $user->id;
            return $this->id;
        }
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Met à jour le PRD courant
     * @param User $user
     * @return int <0 erreur, 1 succès
     */
    public function update($user)
    {
        if (empty($this->id)) { $this->error = 'id manquant'; return -1; }
        $this->ensureUtf8mb4();
        $title = $this->title ?: 'PRD';
        $ver   = $this->version ?: '2.0';
        $upd   = $this->last_updated ?: date('Y-m-d');
        $json  = (string) ($this->content_json ?: '{}');

        $sql = "UPDATE " . MAIN_DB_PREFIX . "roadmap_prd SET
                title         = '" . $this->db->escape($title) . "',
                version       = '" . $this->db->escape($ver) . "',
                last_updated  = '" . $this->db->escape($upd) . "',
                content_json  = '" . $this->db->escape($json) . "',
                fk_user_modif = " . (int) $user->id . "
                WHERE rowid = " . (int) $this->id;
        if ($this->db->query($sql)) {
            $this->fk_user_modif = (int) $user->id;
            return 1;
        }
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Supprime le PRD courant
     * @return int <0 erreur, 1 succès
     */
    public function delete($user = null)
    {
        if (empty($this->id)) return -1;
        $sql = "DELETE FROM " . MAIN_DB_PREFIX . "roadmap_prd WHERE rowid = " . (int) $this->id;
        if ($this->db->query($sql)) return 1;
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Crée ou met à jour le PRD pour une roadmap donnée à partir d'un tableau
     * de données (qui sera sérialisé en JSON).
     *
     * @param int   $roadmapId
     * @param array $data        Données structurées du PRD
     * @param User  $user
     * @return int <0 erreur, rowid sinon
     */
    public function saveForRoadmap($roadmapId, array $data, $user)
    {
        $found = $this->fetchByRoadmap($roadmapId);
        $this->fk_roadmap   = (int) $roadmapId;
        $this->title        = $data['title']       ?? ($this->title ?: 'PRD');
        $this->version      = $data['version']     ?? ($this->version ?: '2.0');
        $this->last_updated = $data['lastUpdated'] ?? date('Y-m-d');
        $this->content_json = json_encode($data, JSON_UNESCAPED_UNICODE);

        if ($found > 0) {
            $r = $this->update($user);
            return $r > 0 ? $this->id : -1;
        }
        return $this->create($user);
    }

    /**
     * Décode et retourne le contenu JSON sous forme de tableau associatif.
     * Tolère un objet vide / une chaîne nulle.
     */
    public function getContentArray()
    {
        if (!$this->content_json) return [];
        $arr = json_decode($this->content_json, true);
        return is_array($arr) ? $arr : [];
    }
}
