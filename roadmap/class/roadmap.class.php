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
 * Classe ORM — Roadmap (entité principale)
 * Sp3ctra Module Roadmap pour Dolibarr
 */

require_once DOL_DOCUMENT_ROOT . '/core/class/commonobject.class.php';

class Roadmap extends CommonObject
{
    /** @var string Nom de l'application (pour les droits) */
    public $element = 'roadmap';
    /** @var string Nom de la table principale (sans préfixe llx_) */
    public $table_element = 'roadmap';
    /** @var int Icône */
    public $picto = 'roadmap@roadmap';

    // ── Champs de la table ─────────────────────────────────────────────
    public $ref;
    public $label;
    public $fk_product;
    public $timeline_start;
    public $timeline_end;
    public $description;
    public $note_public;
    public $note_private;
    public $status = 1;
    public $date_creation;
    public $fk_user_creat;
    public $fk_user_modif;

    // Constantes de statut
    const STATUS_DRAFT    = 0;
    const STATUS_ACTIVE   = 1;
    const STATUS_ARCHIVED = 9;

    /**
     * Constructor
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Crée une roadmap en base
     * @param User $user
     * @return int <0 si erreur, rowid si succès
     */
    public function create($user, $notrigger = false)
    {
        global $conf;

        $this->ref          = $this->getNextRef();
        $this->date_creation = $this->db->idate(dol_now());
        $this->fk_user_creat = $user->id;
        $this->entity        = isset($conf->entity) ? $conf->entity : 1;

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "roadmap
                (ref, entity, label, fk_product, timeline_start, timeline_end,
                 description, note_public, note_private, status,
                 date_creation, fk_user_creat)
                VALUES (
                    '" . $this->db->escape($this->ref) . "',
                    " . (int) $this->entity . ",
                    '" . $this->db->escape($this->label) . "',
                    " . ($this->fk_product ? (int) $this->fk_product : 'NULL') . ",
                    " . ($this->timeline_start ? "'" . $this->db->escape($this->timeline_start) . "'" : 'NULL') . ",
                    " . ($this->timeline_end   ? "'" . $this->db->escape($this->timeline_end)   . "'" : 'NULL') . ",
                    '" . $this->db->escape((string) $this->description) . "',
                    '" . $this->db->escape((string) $this->note_public) . "',
                    '" . $this->db->escape((string) $this->note_private) . "',
                    " . (int) $this->status . ",
                    '" . $this->date_creation . "',
                    " . (int) $this->fk_user_creat . "
                )";

        $res = $this->db->query($sql);
        if ($res) {
            $this->id = $this->db->last_insert_id(MAIN_DB_PREFIX . 'roadmap');
            return $this->id;
        }
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Charge une roadmap depuis la base
     * @param int $id
     * @return int <0 erreur, 0 non trouvé, 1 succès
     */
    public function fetch($id)
    {
        $sql = "SELECT r.rowid, r.ref, r.entity, r.label, r.fk_product,
                       r.timeline_start, r.timeline_end, r.description,
                       r.note_public, r.note_private, r.status,
                       r.date_creation, r.fk_user_creat, r.fk_user_modif,
                       p.ref as product_ref, p.label as product_label
                FROM " . MAIN_DB_PREFIX . "roadmap r
                LEFT JOIN " . MAIN_DB_PREFIX . "product p ON p.rowid = r.fk_product
                WHERE r.rowid = " . (int) $id;

        $res = $this->db->query($sql);
        if ($res) {
            $obj = $this->db->fetch_object($res);
            if ($obj) {
                $this->id             = $obj->rowid;
                $this->ref            = $obj->ref;
                $this->entity         = $obj->entity;
                $this->label          = $obj->label;
                $this->fk_product     = $obj->fk_product;
                $this->timeline_start = $obj->timeline_start;
                $this->timeline_end   = $obj->timeline_end;
                $this->description    = $obj->description;
                $this->note_public    = $obj->note_public;
                $this->note_private   = $obj->note_private;
                $this->status         = $obj->status;
                $this->date_creation  = $obj->date_creation;
                $this->fk_user_creat  = $obj->fk_user_creat;
                $this->fk_user_modif  = $obj->fk_user_modif;
                // Extra
                $this->product_ref    = $obj->product_ref;
                $this->product_label  = $obj->product_label;
                return 1;
            }
            return 0;
        }
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Mise à jour d'une roadmap
     */
    public function update($user, $notrigger = false)
    {
        $this->fk_user_modif = $user->id;

        $sql = "UPDATE " . MAIN_DB_PREFIX . "roadmap SET
                label           = '" . $this->db->escape($this->label) . "',
                fk_product      = " . ($this->fk_product ? (int) $this->fk_product : 'NULL') . ",
                timeline_start  = " . ($this->timeline_start ? "'" . $this->db->escape($this->timeline_start) . "'" : 'NULL') . ",
                timeline_end    = " . ($this->timeline_end   ? "'" . $this->db->escape($this->timeline_end)   . "'" : 'NULL') . ",
                description     = '" . $this->db->escape((string) $this->description) . "',
                note_public     = '" . $this->db->escape((string) $this->note_public) . "',
                note_private    = '" . $this->db->escape((string) $this->note_private) . "',
                status          = " . (int) $this->status . ",
                fk_user_modif   = " . (int) $this->fk_user_modif . "
                WHERE rowid = " . (int) $this->id;

        $res = $this->db->query($sql);
        if ($res) return 1;
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Suppression d'une roadmap et de toutes ses données (cascade manuelle)
     */
    public function delete($user, $notrigger = false)
    {
        $this->db->begin();

        // Récupérer les phases → work items → tasks
        $sql_phases = "SELECT rowid FROM " . MAIN_DB_PREFIX . "roadmap_phase WHERE fk_roadmap = " . (int) $this->id;
        $res = $this->db->query($sql_phases);
        $phaseIds = [];
        while ($obj = $this->db->fetch_object($res)) {
            $phaseIds[] = $obj->rowid;
        }

        if (!empty($phaseIds)) {
            $inPhases = implode(',', array_map('intval', $phaseIds));

            $sql_wis = "SELECT rowid FROM " . MAIN_DB_PREFIX . "roadmap_workitem WHERE fk_phase IN ($inPhases)";
            $res2 = $this->db->query($sql_wis);
            $wiIds = [];
            while ($obj2 = $this->db->fetch_object($res2)) {
                $wiIds[] = $obj2->rowid;
            }

            if (!empty($wiIds)) {
                $inWIs = implode(',', array_map('intval', $wiIds));
                $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_task WHERE fk_workitem IN ($inWIs)");
            }
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_workitem WHERE fk_phase IN ($inPhases)");
            $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_phase WHERE fk_roadmap = " . (int) $this->id);
        }

        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_risk WHERE fk_roadmap = " . (int) $this->id);
        $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_prd  WHERE fk_roadmap = " . (int) $this->id);
        $res = $this->db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap WHERE rowid = " . (int) $this->id);

        if ($res) {
            $this->db->commit();
            return 1;
        }
        $this->db->rollback();
        $this->error = $this->db->lasterror();
        return -1;
    }

    /**
     * Liste toutes les roadmaps avec filtre optionnel
     */
    public function fetchAll($filters = [], $order = 'r.rowid DESC', $limit = 0, $offset = 0)
    {
        global $conf;

        $where = "WHERE r.entity = " . (int) $conf->entity;
        if (!empty($filters['fk_product'])) {
            $where .= " AND r.fk_product = " . (int) $filters['fk_product'];
        }
        if (isset($filters['status']) && $filters['status'] !== '') {
            $where .= " AND r.status = " . (int) $filters['status'];
        }
        if (!empty($filters['label'])) {
            $where .= " AND r.label LIKE '%" . $this->db->escape($filters['label']) . "%'";
        }

        $sql = "SELECT r.rowid, r.ref, r.label, r.fk_product, r.timeline_start, r.timeline_end,
                       r.status, r.date_creation, r.fk_user_creat,
                       p.ref as product_ref, p.label as product_label
                FROM " . MAIN_DB_PREFIX . "roadmap r
                LEFT JOIN " . MAIN_DB_PREFIX . "product p ON p.rowid = r.fk_product
                $where
                ORDER BY $order";

        if ($limit > 0) {
            $sql .= " LIMIT " . (int) $limit . " OFFSET " . (int) $offset;
        }

        $res = $this->db->query($sql);
        $list = [];
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $rm = new Roadmap($this->db);
                $rm->id             = $obj->rowid;
                $rm->ref            = $obj->ref;
                $rm->label          = $obj->label;
                $rm->fk_product     = $obj->fk_product;
                $rm->product_ref    = $obj->product_ref;
                $rm->product_label  = $obj->product_label;
                $rm->timeline_start = $obj->timeline_start;
                $rm->timeline_end   = $obj->timeline_end;
                $rm->status         = $obj->status;
                $rm->date_creation  = $obj->date_creation;
                $rm->fk_user_creat  = $obj->fk_user_creat;
                $list[] = $rm;
            }
        }
        return $list;
    }

    /**
     * Génère la prochaine référence RM-XXXX
     */
    public function getNextRef()
    {
        global $conf;
        $sql = "SELECT MAX(CAST(SUBSTRING(ref, 4) AS UNSIGNED)) as maxnum
                FROM " . MAIN_DB_PREFIX . "roadmap
                WHERE entity = " . (int) $conf->entity . " AND ref LIKE 'RM-%'";
        $res = $this->db->query($sql);
        $num = 0;
        if ($res) {
            $obj = $this->db->fetch_object($res);
            if ($obj && $obj->maxnum) $num = (int) $obj->maxnum;
        }
        return 'RM-' . str_pad($num + 1, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Retourne le libellé du statut
     */
    public function getLibStatut($mode = 0)
    {
        global $langs;
        $langs->load('roadmap@roadmap');
        switch ((int) $this->status) {
            case self::STATUS_DRAFT:    return $langs->trans('RoadmapDraft');
            case self::STATUS_ACTIVE:   return $langs->trans('RoadmapActive');
            case self::STATUS_ARCHIVED: return $langs->trans('RoadmapArchived');
        }
        return '';
    }

    /**
     * Retourne le badge HTML du statut
     */
    public function getLibStatutBadge()
    {
        $label = $this->getLibStatut();
        $picto = '';
        $class = 'badge';
        switch ((int) $this->status) {
            case self::STATUS_DRAFT:    $class .= ' badge-status0'; break;
            case self::STATUS_ACTIVE:   $class .= ' badge-status4'; break;
            case self::STATUS_ARCHIVED: $class .= ' badge-status6'; break;
        }
        return '<span class="' . $class . '">' . $label . '</span>';
    }

    /**
     * Calcule le pourcentage global d'avancement de la roadmap
     * en interrogeant directement la base
     */
    public function getGlobalProgress()
    {
        $sql = "SELECT AVG(t.progress) as avg_progress
                FROM " . MAIN_DB_PREFIX . "roadmap_task t
                INNER JOIN " . MAIN_DB_PREFIX . "roadmap_workitem wi ON wi.rowid = t.fk_workitem
                INNER JOIN " . MAIN_DB_PREFIX . "roadmap_phase ph ON ph.rowid = wi.fk_phase
                WHERE ph.fk_roadmap = " . (int) $this->id;

        $res = $this->db->query($sql);
        if ($res) {
            $obj = $this->db->fetch_object($res);
            if ($obj) return round((float) $obj->avg_progress);
        }
        return 0;
    }
}
