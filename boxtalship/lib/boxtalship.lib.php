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
 * Librairie du module BoxtalShip — onglets admin et helpers d'affichage
 */

function boxtalshipAdminPrepareHead()
{
	global $langs;

	$langs->load('boxtalship@boxtalship');

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath('/boxtalship/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'general';
	$h++;

	return $head;
}

/**
 * Badge de statut d'une commande Boxtal (PENDING, CONFIRMED…)
 */
function boxtalshipStatusBadge($status)
{
	global $langs;
	$langs->load('boxtalship@boxtalship');
	$map = array(
		'PENDING' => 'badge-status1',
		'REQUESTED' => 'badge-status3',
		'CONFIRMED' => 'badge-status4',
		'CANCELLED' => 'badge-status9',
	);
	$class = isset($map[$status]) ? $map[$status] : 'badge-status0';
	return '<span class="badge badge-status '.$class.'">'.dol_escape_htmltag($langs->trans('BoxtalOrderStatus'.$status)).'</span>';
}

/**
 * Badge de statut de suivi (ANNOUNCED, IN_TRANSIT, DELIVERED…)
 */
function boxtalshipTrackingBadge($status)
{
	global $langs;
	$langs->load('boxtalship@boxtalship');
	if ($status === '' || $status === null) {
		return '<span class="opacitymedium">'.$langs->trans('BoxtalTrackingNone').'</span>';
	}
	$map = array(
		'ANNOUNCED' => 'badge-status1',
		'SHIPPED' => 'badge-status3',
		'IN_TRANSIT' => 'badge-status3',
		'OUT_FOR_DELIVERY' => 'badge-status3',
		'REACHED_DELIVERY_PICKUP_POINT' => 'badge-status4',
		'DELIVERED' => 'badge-status4',
		'FAILED_ATTEMPT' => 'badge-status8',
		'RETURNED' => 'badge-status9',
		'EXCEPTION' => 'badge-status8',
	);
	$class = isset($map[$status]) ? $map[$status] : 'badge-status0';
	$label = $langs->trans('BoxtalTracking'.$status);
	if ($label === 'BoxtalTracking'.$status) {
		$label = $status;
	}
	return '<span class="badge badge-status '.$class.'">'.dol_escape_htmltag($label).'</span>';
}
