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
 * Fonctions utilitaires pour le module Roadmap
 * Prépare les onglets de la fiche roadmap
 */

/**
 * Retourne le tableau d'onglets pour une fiche roadmap
 */
function roadmapPrepareHead($roadmap)
{
    global $langs, $conf, $user;
    $langs->load('roadmap@roadmap');

    $h   = 0;
    $head = [];

    $head[$h][0] = dol_buildpath('/roadmap/roadmap_card.php', 1) . '?id=' . $roadmap->id;
    $head[$h][1] = $langs->trans('TabRoadmap');
    $head[$h][2] = 'roadmap';
    $h++;

    // Onglet PRD (Product Requirements Document) — un PRD par roadmap
    $head[$h][0] = dol_buildpath('/roadmap/roadmap_prd.php', 1) . '?id=' . $roadmap->id;
    $head[$h][1] = $langs->trans('TabPRD');
    $head[$h][2] = 'prd';
    $h++;

    complete_head_from_modules($conf, $langs, $roadmap, $head, $h, 'roadmap');

    complete_head_from_modules($conf, $langs, $roadmap, $head, $h, 'roadmap', 'remove');

    return $head;
}
