<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       internal_transfers.php
 * \ingroup    wiwitbanksync
 * \brief      Page to view and link detected internal transfers
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $db, $conf;

// Libraries
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
dol_include_once('/wiwitbanksync/class/pontosync.class.php');

// Translations
$langs->loadLangs(array("banks", "wiwitbanksync@wiwitbanksync"));

// Security check
$result = restrictedArea($user, 'wiwitbanksync', 0, '', '', '', '');

// Parameters
$action = GETPOST('action', 'aZ09');

// Initialize
$pontoSync = new PontoSync($db);

/*
 * Permission flags
 */
$canReconcile = $user->hasRight('wiwitbanksync', 'reconcile');

/*
 * Actions
 */

// Link transfer
if ($action == 'link' && $canReconcile && GETPOST('token', 'alpha') == newToken()) {
	$from_id = GETPOST('from_id', 'int');
	$to_id = GETPOST('to_id', 'int');

	$result = $pontoSync->createInternalTransfer($from_id, $to_id);

	if ($result > 0) {
		setEventMessages($langs->trans("InternalTransferCreated"), null, 'mesgs');
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$title = $langs->trans("InternalTransfers");
llxHeader('', $title);

print load_fiche_titre($title, '', 'fa-exchange-alt');

// Detect internal transfers
$transfers = $pontoSync->detectInternalTransfers();

// Display transfers
print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';

// Header
print '<tr class="liste_titre">';
print '<td colspan="3" class="center">'.$langs->trans("FromAccount").'</td>';
print '<td class="center"><span class="fas fa-arrow-right"></span></td>';
print '<td colspan="3" class="center">'.$langs->trans("ToAccount").'</td>';
print '<td class="center">'.$langs->trans("Actions").'</td>';
print '</tr>';

print '<tr class="liste_titre">';
// From columns
print '<td>'.$langs->trans("BankAccount").'</td>';
print '<td>'.$langs->trans("Date").'</td>';
print '<td class="right">'.$langs->trans("Amount").'</td>';
// Arrow
print '<td></td>';
// To columns
print '<td>'.$langs->trans("BankAccount").'</td>';
print '<td>'.$langs->trans("Date").'</td>';
print '<td class="right">'.$langs->trans("Amount").'</td>';
// Actions
print '<td></td>';
print '</tr>';

if (empty($transfers)) {
	print '<tr class="oddeven"><td colspan="8" class="opacitymedium">'.$langs->trans("NoInternalTransfersDetected").'</td></tr>';
} else {
	foreach ($transfers as $transfer) {
		print '<tr class="oddeven">';

		// From account info
		print '<td>';
		$account = new Account($db);
		$account->fetch($transfer['from']['fk_account']);
		print $account->getNomUrl(1);
		print '</td>';
		print '<td>'.dol_print_date($transfer['from']['dateo'], 'day').'</td>';
		print '<td class="right nowrap"><span class="amount" style="color: red;">'.price($transfer['from']['amount']).'</span></td>';

		// Arrow
		print '<td class="center"><span class="fas fa-arrow-right opacitymedium"></span></td>';

		// To account info
		print '<td>';
		$account = new Account($db);
		$account->fetch($transfer['to']['fk_account']);
		print $account->getNomUrl(1);
		print '</td>';
		print '<td>'.dol_print_date($transfer['to']['dateo'], 'day').'</td>';
		print '<td class="right nowrap"><span class="amount" style="color: green;">+'.price($transfer['to']['amount']).'</span></td>';

		// Actions
		print '<td class="center">';
		if ($canReconcile) {
			print '<a href="'.$_SERVER['PHP_SELF'].'?action=link&from_id='.$transfer['from']['rowid'].'&to_id='.$transfer['to']['rowid'].'&token='.newToken().'" class="button buttongen" onclick="return confirm(\''.$langs->trans("ConfirmLinkTransfer").'\');">';
			print $langs->trans("LinkAsInternalTransfer");
			print '</a>';
		} else {
			print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
		}
		print '</td>';

		print '</tr>';

		// Show labels in a sub-row
		print '<tr class="oddeven">';
		print '<td colspan="3" class="small opacitymedium" style="padding-left: 20px;">'.dol_escape_htmltag($transfer['from']['label']).'</td>';
		print '<td></td>';
		print '<td colspan="3" class="small opacitymedium" style="padding-left: 20px;">'.dol_escape_htmltag($transfer['to']['label']).'</td>';
		print '<td></td>';
		print '</tr>';
	}
}

print '</table>';
print '</div>';

// Back button
print '<br>';
print '<div class="tabsAction">';
print '<a href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'" class="butAction">'.$langs->trans("Back").'</a>';
print '</div>';

// End of page
llxFooter();
$db->close();
