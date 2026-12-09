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
 * API REST — Données PRD (lecture/écriture JSON ↔ MySQL)
 * GET  ?id=<roadmapId>  → retourne le JSON du PRD associé à cette roadmap
 *                          (ou la structure DEFAULTS_PRD si aucun PRD n'existe encore)
 * POST ?id=<roadmapId>  → crée ou met à jour le PRD de cette roadmap
 *
 * Format JSON identique à l'intranet Sp3ctra (PRD_2026.html) :
 * { version, lastUpdated, fields, sections, specs, personas,
 *   userStories, checklists, oosItems }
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
$dolMain = realpath(__DIR__ . '/../../../main.inc.php');
if (!$res && $dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../main.inc.php');     if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__ . '/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res) { http_response_code(500); die(json_encode(['error' => 'Impossible de charger Dolibarr depuis ' . __DIR__])); }

require_once dol_buildpath('/roadmap/class/prd.class.php', 0);

// ── Force la connexion MySQL en utf8mb4 (emojis 4 octets) ─────────────────
// Sans cela, MySQL remplace les emojis (🎤🎧🔊🎯👤🔧📺) par des '?' à
// l'écriture et corrompt l'affichage à la lecture suivante.
if (isset($db) && method_exists($db, 'query')) {
    $db->query("SET NAMES utf8mb4");
}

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
    echo json_encode(['error' => 'Paramètre id (roadmap) manquant ou invalide']);
    exit;
}

// Vérifier que la roadmap existe et appartient à la même entité
$sqlCheck = "SELECT rowid, label FROM " . MAIN_DB_PREFIX . "roadmap
             WHERE rowid = " . (int) $roadmapId
           . " AND entity = " . (int) $conf->entity;
$resCheck = $db->query($sqlCheck);
if (!$resCheck || !($roadmapRow = $db->fetch_object($resCheck))) {
    http_response_code(404);
    echo json_encode(['error' => 'Roadmap introuvable']);
    exit;
}

// ── GET : lecture des données ────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $prd = new Prd($db);
    $found = $prd->fetchByRoadmap($roadmapId);
    if ($found > 0) {
        $data = $prd->getContentArray();
        // Hydratation minimale pour le client
        $data['_prdId']      = $prd->id;
        $data['_roadmapId']  = $prd->fk_roadmap;
        $data['lastUpdated'] = $data['lastUpdated'] ?? $prd->last_updated;
        $data['version']     = $data['version']     ?? $prd->version;
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } else {
        // Aucun PRD encore : on renvoie la structure par défaut
        echo json_encode(buildDefaultPrd($roadmapRow->label), JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }
    exit;
}

// ── POST : sauvegarde ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$user->hasRight('roadmap', 'write')) {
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
    if (!is_array($data)) {
        http_response_code(400);
        echo json_encode(['error' => 'JSON invalide']);
        exit;
    }
    // Forcer la date de mise à jour côté serveur
    $data['lastUpdated'] = date('Y-m-d');

    // On retire les champs internes côté client avant la persistance
    unset($data['_prdId'], $data['_roadmapId']);

    $prd = new Prd($db);
    $prdId = $prd->saveForRoadmap($roadmapId, $data, $user);
    if ($prdId > 0) {
        echo json_encode(['success' => true, 'lastUpdated' => $data['lastUpdated'], 'prdId' => $prdId]);
    } else {
        http_response_code(500);
        echo json_encode(['error' => 'Erreur lors de la sauvegarde du PRD', 'detail' => $prd->error]);
    }
    exit;
}

http_response_code(405);
echo json_encode(['error' => 'Méthode non autorisée']);
exit;


/* ═══════════════════════════════════════════════════════════════════════
   STRUCTURE PAR DÉFAUT — équivalent au DEFAULTS de PRD_2026.html
═══════════════════════════════════════════════════════════════════════ */

/**
 * Construit le PRD vierge (modèle minimal) pour une roadmap donnée.
 * Les utilisateurs partent ainsi sur un canevas réutilisable, déjà
 * structuré (sections, divider, fields, etc.) plutôt qu'un blob vide.
 */
function buildDefaultPrd($roadmapLabel = '')
{
    return [
        'version'     => '2.0',
        'lastUpdated' => date('Y-m-d'),
        'title'       => $roadmapLabel ? ('PRD — ' . $roadmapLabel) : 'PRD',

        'fields' => [
            'vision'       => '',
            'problem'      => '',
            'mvp_goal'     => '',
            'context'      => '',
            'ac_definition'=> '',
        ],

        'sections' => [
            [
                'id'        => 's1',
                'icon'      => '🎯',
                'title'     => 'Vision & Contexte produit',
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [
                    ['type' => 'field', 'label' => 'Énoncé de vision',  'key' => 'vision',   'status' => 'todo'],
                    ['type' => 'field', 'label' => 'Problème résolu',   'key' => 'problem',  'status' => 'todo'],
                    ['type' => 'field', 'label' => 'Objectif MVP',      'key' => 'mvp_goal', 'status' => 'todo'],
                ],
            ],
            [
                'id'        => 's2',
                'icon'      => '👤',
                'title'     => 'Utilisateurs cibles',
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [['type' => 'persona-grid']],
            ],
            [
                'id'        => 's3',
                'icon'      => '🔧',
                'title'     => 'Spécifications',
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [
                    ['type' => 'divider', 'text' => 'Spécifications physiques / techniques'],
                    ['type' => 'spec-grid'],
                ],
            ],
            [
                'id'        => 's4',
                'icon'      => '📜',
                'title'     => 'User Stories',
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [['type' => 'user-stories', 'usKey' => 'main']],
            ],
            [
                'id'        => 's5',
                'icon'      => '✅',
                'title'     => "Critères d'acceptance",
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [
                    ['type' => 'field', 'label' => 'Définition du succès', 'key' => 'ac_definition', 'status' => 'todo'],
                    ['type' => 'checklist', 'clKey' => 'ac'],
                ],
            ],
            [
                'id'        => 's6',
                'icon'      => '🚫',
                'title'     => 'Hors scope',
                'status'    => 'todo',
                'collapsed' => false,
                'items'     => [['type' => 'oos-list']],
            ],
        ],

        'specs'    => [],
        'personas' => [],
        'userStories' => [
            'main' => [],
        ],
        'checklists'  => [
            'ac' => [],
        ],
        'oosItems'    => [],
    ];
}
