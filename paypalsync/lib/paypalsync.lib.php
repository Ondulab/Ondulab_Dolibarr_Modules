<?php
/* Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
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
 * PayPal Sync - Library functions
 */

/**
 * Prepare admin pages header
 * @return array Array of tabs
 */
function paypalsyncAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("paypalsync@paypalsync");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/paypalsync/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dol_buildpath("/paypalsync/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'paypalsync@paypalsync');
	complete_head_from_modules($conf, $langs, null, $head, $h, 'paypalsync@paypalsync', 'remove');

	return $head;
}

/**
 * Get PaypalApi instance with configured credentials
 * @param DoliDB $db Database handler
 * @return PaypalApi
 */
function paypalsyncGetApiInstance($db)
{
	dol_include_once('/paypalsync/class/paypal_api.class.php');
	return new PaypalApi($db);
}

/**
 * Get list of bank accounts for select dropdown
 * @param DoliDB $db Database handler
 * @return array Array of id => label
 */
function paypalsyncGetBankAccounts($db)
{
	$accounts = array();

	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

	$sql = "SELECT rowid, ref, label FROM ".MAIN_DB_PREFIX."bank_account";
	$sql .= " WHERE clos = 0"; // Only open accounts
	$sql .= " ORDER BY label";

	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$accounts[$obj->rowid] = $obj->ref.' - '.$obj->label;
		}
	}

	return $accounts;
}

/**
 * Format a PayPal amount with currency
 * @param float $amount Amount
 * @param string $currency Currency code
 * @return string Formatted amount
 */
function paypalsyncFormatAmount($amount, $currency = 'EUR')
{
	$symbols = array('EUR' => '€', 'USD' => '$', 'GBP' => '£');
	$symbol = $symbols[$currency] ?? $currency;

	$formatted = number_format(abs($amount), 2, ',', ' ');

	if ($amount < 0) {
		return '-'.$formatted.' '.$symbol;
	}
	return $formatted.' '.$symbol;
}

/**
 * Get status badge HTML
 * @param string $status Status string
 * @return string HTML badge
 */
function paypalsyncStatusBadge($status)
{
	$badges = array(
		'success' => '<span class="badge badge-status4">Succès</span>',
		'pending' => '<span class="badge badge-status1">En attente</span>',
		'denied' => '<span class="badge badge-status8">Refusé</span>',
		'reversed' => '<span class="badge badge-status9">Annulé</span>',
	);

	return $badges[$status] ?? '<span class="badge badge-status0">'.$status.'</span>';
}
