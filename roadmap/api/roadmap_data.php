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
 * API REST — Données Roadmap (lecture/écriture JSON ↔ MySQL)
 * GET  ?id=X  → retourne le JSON complet de la roadmap X
 * POST ?id=X  → sauvegarde le JSON complet dans MySQL
 *
 * Format JSON identique à l'intranet Sp3ctra pour compatibilité.
 */

// ── Bootstrap Dolibarr ──────────────────────────────────────────────────
if (!defined('NOREQUIREMENU'))  define('NOREQUIREMENU', 1);
if (!defined('NOREQUIREHTML'))  define('NOREQUIREHTML', 1);
if (!defined('NOREQUIRETRAN'))  define('NOREQUIRETRAN', 1);
// API JSON authentifiée par session : on désactive la protection CSRF Dolibarr
// (sinon les POST sont bloqués car le client envoie du JSON brut, pas un form)
if (!defined('NOCSRFCHECK'))    define('NOCSRFCHECK', 1);
if (!defined('NOTOKENRENEWAL')) define('NOTOKENRENEWAL', 1);

$res = 0;
// api/ est dans custom/roadmap/api/ → ../../.. = compta/
$dolMain = realpath(__DIR__ . '/../../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { http_response_code(500); die(json_encode(['error' => 'Impossible de charger Dolibarr depuis ' . __DIR__])); }

header('Content-Type: application/json; charset=utf-8');

// ── Auth ─────────────────────────────────────────────────────────────────
if (!isset($user) || !$user->id || !$user->hasRight('roadmap', 'read')) {
    http_response_code(403);
    echo json_encode(['error' => 'Non autorisé']);
    exit;
}

// ── Paramètre roadmap ID ─────────────────────────────────────────────────
$roadmapId = (int) ($_GET['id'] ?? 0);
if ($roadmapId <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'Paramètre id manquant ou invalide']);
    exit;
}

// ── GET : lecture des données ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    echo json_encode(buildRoadmapJson($db, $roadmapId), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

// ── POST : sauvegarde ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (empty($user->rights->roadmap->write)) {
        http_response_code(403);
        echo json_encode(['error' => 'Droits d\'écriture requis']);
        exit;
    }

    $raw = file_get_contents('php://input');
    if (!$raw) {
        http_response_code(400);
        echo json_encode(['error' => 'Corps vide']);
        exit;
    }
    $data = json_decode($raw, true);
    if ($data === null) {
        http_response_code(400);
        echo json_encode(['error' => 'JSON invalide']);
        exit;
    }

    $result = saveRoadmapJson($db, $roadmapId, $data, $user);
    if ($result >= 0) {
        echo json_encode(['success' => true, 'lastUpdated' => date('Y-m-d')]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Erreur lors de la sauvegarde en base']);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Méthode non autorisée']);
exit;


/* ═══════════════════════════════════════════════════════════════════════
   FONCTIONS MÉTIER
═══════════════════════════════════════════════════════════════════════ */

/**
 * Construit le JSON complet d'une roadmap depuis MySQL
 * Format compatible avec l'intranet Sp3ctra (phases → workItems → tasks + risks)
 */
function buildRoadmapJson($db, $roadmapId)
{
    // ── Roadmap ─────────────────────────────────────────────────────────
    $sql = "SELECT rowid, ref, label, timeline_start, timeline_end
            FROM " . MAIN_DB_PREFIX . "roadmap WHERE rowid = " . (int) $roadmapId;
    $res = $db->query($sql);
    if (!$res || !($rm = $db->fetch_object($res))) {
        http_response_code(404);
        echo json_encode(['error' => 'Roadmap introuvable']);
        exit;
    }

    $out = [
        'id'          => $rm->rowid,
        'project'     => $rm->label,
        'ref'         => $rm->ref,
        'version'     => '2.0',
        'lastUpdated' => date('Y-m-d'),
        'timeline'    => [
            'start' => $rm->timeline_start ?? '2026-01',
            'end'   => $rm->timeline_end   ?? '2027-01',
        ],
        'phases' => [],
        'risks'  => [],
    ];

    // ── Phases ───────────────────────────────────────────────────────────
    $sqlPh = "SELECT rowid, label, description, color, position, date_start, date_end, open
              FROM " . MAIN_DB_PREFIX . "roadmap_phase
              WHERE fk_roadmap = " . (int) $roadmapId . "
              ORDER BY position ASC, rowid ASC";
    $resPh = $db->query($sqlPh);
    while ($ph = $db->fetch_object($resPh)) {
        $phaseData = [
            'id'          => 'p' . $ph->rowid,
            '_dbid'       => $ph->rowid,
            'name'        => $ph->label,
            'description' => $ph->description,
            'color'       => $ph->color,
            'start'       => $ph->date_start,
            'end'         => $ph->date_end,
            'open'        => (bool) $ph->open,
            'workItems'   => [],
        ];

        // ── Work Items ───────────────────────────────────────────────────
        $sqlWi = "SELECT rowid, label, color, position, open
                  FROM " . MAIN_DB_PREFIX . "roadmap_workitem
                  WHERE fk_phase = " . (int) $ph->rowid . "
                  ORDER BY position ASC, rowid ASC";
        $resWi = $db->query($sqlWi);
        while ($wi = $db->fetch_object($resWi)) {
            $wiData = [
                'id'    => 'wi_' . $wi->rowid,
                '_dbid' => $wi->rowid,
                'name'  => $wi->label,
                'color' => $wi->color,
                'open'  => (bool) $wi->open,
                'tasks' => [],
            ];

            // ── Tasks ────────────────────────────────────────────────────
            $sqlTk = "SELECT rowid, label, task_type, progress, status, notes, show_notes, position
                      FROM " . MAIN_DB_PREFIX . "roadmap_task
                      WHERE fk_workitem = " . (int) $wi->rowid . "
                      ORDER BY position ASC, rowid ASC";
            $resTk = $db->query($sqlTk);
            while ($tk = $db->fetch_object($resTk)) {
                $wiData['tasks'][] = [
                    'id'        => 't' . $tk->rowid,
                    '_dbid'     => $tk->rowid,
                    'name'      => $tk->label,
                    'type'      => $tk->task_type,
                    'progress'  => (int) $tk->progress,
                    'status'    => $tk->status,
                    'notes'     => $tk->notes,
                    'showNotes' => (bool) $tk->show_notes,
                ];
            }
            $phaseData['workItems'][] = $wiData;
        }
        $out['phases'][] = $phaseData;
    }

    // ── Risques ──────────────────────────────────────────────────────────
    $sqlRk = "SELECT rowid, label, probability, impact, status, mitigation, position
              FROM " . MAIN_DB_PREFIX . "roadmap_risk
              WHERE fk_roadmap = " . (int) $roadmapId . "
              ORDER BY position ASC, rowid ASC";
    $resRk = $db->query($sqlRk);
    while ($rk = $db->fetch_object($resRk)) {
        $out['risks'][] = [
            'id'          => 'r' . $rk->rowid,
            '_dbid'       => $rk->rowid,
            'name'        => $rk->label,
            'probability' => $rk->probability,
            'impact'      => $rk->impact,
            'status'      => $rk->status,
            'mitigation'  => $rk->mitigation,
        ];
    }

    return $out;
}

/**
 * Sauvegarde le JSON complet d'une roadmap dans MySQL
 * Stratégie : upsert via _dbid si présent, sinon INSERT
 */
function saveRoadmapJson($db, $roadmapId, $data, $user)
{
    $db->begin();
    $now = $db->idate(dol_now());
    $uid = (int) $user->id;

    try {
        // ── Mise à jour champs roadmap ───────────────────────────────────
        if (!empty($data['project'])) {
            $db->query("UPDATE " . MAIN_DB_PREFIX . "roadmap SET
                label = '" . $db->escape($data['project']) . "',
                timeline_start = '" . $db->escape($data['timeline']['start'] ?? '2026-01') . "',
                timeline_end   = '" . $db->escape($data['timeline']['end']   ?? '2027-01') . "'
                WHERE rowid = " . (int) $roadmapId);
        }

        // ── Collecte des IDs existants pour détection des suppressions ────
        $existingPhaseIds = getExistingIds($db, 'roadmap_phase', 'fk_roadmap', $roadmapId);
        $seenPhaseIds = [];

        $phases = $data['phases'] ?? [];
        foreach ($phases as $pos => $ph) {
            $phaseDbId = isset($ph['_dbid']) ? (int) $ph['_dbid'] : 0;
            $phaseLabel = $db->escape($ph['name'] ?? '');
            $phaseColor = $db->escape($ph['color'] ?? '#579DFF');
            $phaseStart = $db->escape($ph['start'] ?? '');
            $phaseEnd   = $db->escape($ph['end'] ?? '');
            $phaseOpen  = empty($ph['open']) ? 0 : 1;
            $phaseDesc  = $db->escape($ph['description'] ?? '');

            if ($phaseDbId > 0 && in_array($phaseDbId, $existingPhaseIds)) {
                // UPDATE
                $db->query("UPDATE " . MAIN_DB_PREFIX . "roadmap_phase SET
                    label = '$phaseLabel', color = '$phaseColor',
                    date_start = '$phaseStart', date_end = '$phaseEnd',
                    position = $pos, open = $phaseOpen, description = '$phaseDesc'
                    WHERE rowid = $phaseDbId");
                $seenPhaseIds[] = $phaseDbId;
            } else {
                // INSERT
                $db->query("INSERT INTO " . MAIN_DB_PREFIX . "roadmap_phase
                    (fk_roadmap, label, description, color, position, date_start, date_end, open, date_creation, fk_user_creat)
                    VALUES ($roadmapId, '$phaseLabel', '$phaseDesc', '$phaseColor', $pos, '$phaseStart', '$phaseEnd', $phaseOpen, '$now', $uid)");
                $phaseDbId = $db->last_insert_id(MAIN_DB_PREFIX . 'roadmap_phase');
                $seenPhaseIds[] = $phaseDbId;
            }

            // ── Work Items ────────────────────────────────────────────────
            $existingWiIds = getExistingIds($db, 'roadmap_workitem', 'fk_phase', $phaseDbId);
            $seenWiIds = [];

            $workItems = $ph['workItems'] ?? [];
            foreach ($workItems as $wiPos => $wi) {
                $wiDbId = isset($wi['_dbid']) ? (int) $wi['_dbid'] : 0;
                $wiLabel = $db->escape($wi['name'] ?? '');
                $wiColor = $db->escape($wi['color'] ?? $phaseColor);
                $wiOpen  = empty($wi['open']) ? 0 : 1;

                if ($wiDbId > 0 && in_array($wiDbId, $existingWiIds)) {
                    $db->query("UPDATE " . MAIN_DB_PREFIX . "roadmap_workitem SET
                        label = '$wiLabel', color = '$wiColor',
                        position = $wiPos, open = $wiOpen
                        WHERE rowid = $wiDbId");
                    $seenWiIds[] = $wiDbId;
                } else {
                    $db->query("INSERT INTO " . MAIN_DB_PREFIX . "roadmap_workitem
                        (fk_phase, label, color, position, open, date_creation, fk_user_creat)
                        VALUES ($phaseDbId, '$wiLabel', '$wiColor', $wiPos, $wiOpen, '$now', $uid)");
                    $wiDbId = $db->last_insert_id(MAIN_DB_PREFIX . 'roadmap_workitem');
                    $seenWiIds[] = $wiDbId;
                }

                // ── Tasks ─────────────────────────────────────────────────
                $existingTaskIds = getExistingIds($db, 'roadmap_task', 'fk_workitem', $wiDbId);
                $seenTaskIds = [];

                $tasks = $wi['tasks'] ?? [];
                foreach ($tasks as $tkPos => $tk) {
                    $tkDbId    = isset($tk['_dbid']) ? (int) $tk['_dbid'] : 0;
                    $tkLabel   = $db->escape($tk['name'] ?? '');
                    $tkType    = $db->escape($tk['type'] ?? 'task');
                    $tkProg    = max(0, min(100, (int) ($tk['progress'] ?? 0)));
                    $tkStatus  = $db->escape($tk['status'] ?? 'todo');
                    $tkNotes   = $db->escape($tk['notes'] ?? '');
                    $tkShowN   = empty($tk['showNotes']) ? 0 : 1;

                    if ($tkDbId > 0 && in_array($tkDbId, $existingTaskIds)) {
                        $db->query("UPDATE " . MAIN_DB_PREFIX . "roadmap_task SET
                            label = '$tkLabel', task_type = '$tkType', progress = $tkProg,
                            status = '$tkStatus', notes = '$tkNotes', show_notes = $tkShowN,
                            position = $tkPos, fk_user_modif = $uid
                            WHERE rowid = $tkDbId");
                        $seenTaskIds[] = $tkDbId;
                    } else {
                        $db->query("INSERT INTO " . MAIN_DB_PREFIX . "roadmap_task
                            (fk_workitem, label, task_type, progress, status, notes, show_notes, position, date_creation, fk_user_creat)
                            VALUES ($wiDbId, '$tkLabel', '$tkType', $tkProg, '$tkStatus', '$tkNotes', $tkShowN, $tkPos, '$now', $uid)");
                        $seenTaskIds[] = $db->last_insert_id(MAIN_DB_PREFIX . 'roadmap_task');
                    }
                }
                // Supprimer les tasks supprimées
                deleteOrphans($db, 'roadmap_task', $existingTaskIds, $seenTaskIds);
            }
            // Supprimer les work items supprimés (et leurs tasks)
            foreach (array_diff($existingWiIds, $seenWiIds) as $oldWi) {
                $db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_task WHERE fk_workitem = " . (int) $oldWi);
            }
            deleteOrphans($db, 'roadmap_workitem', $existingWiIds, $seenWiIds);
        }
        // Supprimer les phases supprimées (et leurs enfants)
        foreach (array_diff($existingPhaseIds, $seenPhaseIds) as $oldPh) {
            $wiRes = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "roadmap_workitem WHERE fk_phase = " . (int) $oldPh);
            while ($oldWi = $db->fetch_object($wiRes)) {
                $db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_task WHERE fk_workitem = " . (int) $oldWi->rowid);
            }
            $db->query("DELETE FROM " . MAIN_DB_PREFIX . "roadmap_workitem WHERE fk_phase = " . (int) $oldPh);
        }
        deleteOrphans($db, 'roadmap_phase', $existingPhaseIds, $seenPhaseIds);

        // ── Risques ───────────────────────────────────────────────────────
        $existingRiskIds = getExistingIds($db, 'roadmap_risk', 'fk_roadmap', $roadmapId);
        $seenRiskIds = [];
        foreach (($data['risks'] ?? []) as $rPos => $rk) {
            $rkDbId  = isset($rk['_dbid']) ? (int) $rk['_dbid'] : 0;
            $rkLabel = $db->escape($rk['name'] ?? '');
            $rkProb  = $db->escape($rk['probability'] ?? 'medium');
            $rkImp   = $db->escape($rk['impact'] ?? 'medium');
            $rkStat  = $db->escape($rk['status'] ?? 'open');
            $rkMit   = $db->escape($rk['mitigation'] ?? '');

            if ($rkDbId > 0 && in_array($rkDbId, $existingRiskIds)) {
                $db->query("UPDATE " . MAIN_DB_PREFIX . "roadmap_risk SET
                    label = '$rkLabel', probability = '$rkProb', impact = '$rkImp',
                    status = '$rkStat', mitigation = '$rkMit', position = $rPos
                    WHERE rowid = $rkDbId");
                $seenRiskIds[] = $rkDbId;
            } else {
                $db->query("INSERT INTO " . MAIN_DB_PREFIX . "roadmap_risk
                    (fk_roadmap, label, probability, impact, status, mitigation, position, date_creation, fk_user_creat)
                    VALUES ($roadmapId, '$rkLabel', '$rkProb', '$rkImp', '$rkStat', '$rkMit', $rPos, '$now', $uid)");
                $seenRiskIds[] = $db->last_insert_id(MAIN_DB_PREFIX . 'roadmap_risk');
            }
        }
        deleteOrphans($db, 'roadmap_risk', $existingRiskIds, $seenRiskIds);

        $db->commit();
        return 1;
    } catch (Exception $e) {
        $db->rollback();
        return -1;
    }
}

/** Retourne les IDs existants d'une table pour une FK donnée */
function getExistingIds($db, $table, $fkCol, $fkVal)
{
    $ids = [];
    $res = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "$table WHERE $fkCol = " . (int) $fkVal);
    if ($res) {
        while ($obj = $db->fetch_object($res)) {
            $ids[] = (int) $obj->rowid;
        }
    }
    return $ids;
}

/** Supprime les entrées orphelines (non vues lors du save) */
function deleteOrphans($db, $table, $existing, $seen)
{
    $orphans = array_diff($existing, $seen);
    if (!empty($orphans)) {
        $in = implode(',', array_map('intval', $orphans));
        $db->query("DELETE FROM " . MAIN_DB_PREFIX . "$table WHERE rowid IN ($in)");
    }
}
