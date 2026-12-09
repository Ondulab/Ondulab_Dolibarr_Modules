<?php
/* Copyright (C) 2025 WiwitBankSync Module
 * Modifié en 2026 par Ondulab : voir MODIFICATIONS.md à la racine du module.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       accounts.php
 * \ingroup    wiwitbanksync
 * \brief      Comptes bancaires autorisés (Enable Banking) et comptes Dolibarr liés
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
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/wiwitbanksync/class/pontosync.class.php');
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

// Translations
$langs->loadLangs(array("banks", "wiwitbanksync@wiwitbanksync"));

// Security check
$result = restrictedArea($user, 'wiwitbanksync', 0, '', '', '', '');

// Parameters
$action = GETPOST('action', 'aZ09');

// Initialize API
$pontoApi = wiwitbanksyncGetApi($db);
$pontoSync = new PontoSync($db);
// Connexion à la banque et renouvellement du consentement : page de configuration Enable Banking
$ebSetupUrl = dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 1);

/*
 * Actions
 */

// Retirer un compte autorisé
if ($action == 'confirm_delete_account' && $user->hasRight('wiwitbanksync', 'sync') && GETPOST('token', 'alpha') == newToken()) {
	$ponto_account_id = GETPOST('ponto_account_id', 'alphanohtml');
	if (!empty($ponto_account_id)) {
		$result = $pontoApi->deleteAccount($ponto_account_id);
		if ($result) {
			// Also unlink from Dolibarr bank account if linked
			$sqlUnlink = "UPDATE ".MAIN_DB_PREFIX."bank_account_extrafields SET";
			$sqlUnlink .= " wiwit_ponto_account_id = NULL, wiwit_ponto_last_sync = NULL";
			$sqlUnlink .= " WHERE wiwit_ponto_account_id = '".$db->escape($ponto_account_id)."'";
			$db->query($sqlUnlink);
			setEventMessages($langs->trans("PontoAccountDeleted"), null, 'mesgs');
		} else {
			setEventMessages($langs->trans("ErrorDeletingPontoAccount").': '.$pontoApi->error, null, 'errors');
		}
	}
	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

if ($action == 'fetchall' && $user->hasRight('wiwitbanksync', 'sync') && GETPOST('token', 'alpha') == newToken()) {
	$result = $pontoSync->syncAllAccountsWithDetails('check_all');

	if ($result['success']) {
		$msg = $langs->trans("FetchAllCompleted", $result['accounts_synced'], $result['transactions_imported'], $result['auto_reconciled']);
		setEventMessages($msg, null, 'mesgs');
		if (!empty($result['warnings'])) {
			setEventMessages(null, $result['warnings'], 'warnings');
		}
	} else {
		setEventMessages($result['error'], null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

if ($action == 'syncall' && $user->hasRight('wiwitbanksync', 'sync') && GETPOST('token', 'alpha') == newToken()) {
	$result = $pontoSync->syncAllAccountsWithDetails('sync_full');

	if ($result['success']) {
		$msg = $langs->trans("SyncAllCompleted", $result['accounts_synced'], $result['transactions_imported'], $result['auto_reconciled']);
		setEventMessages($msg, null, 'mesgs');
		// Show warnings (auth errors, sync issues)
		if (!empty($result['warnings'])) {
			setEventMessages(null, $result['warnings'], 'warnings');
		}
	} else {
		setEventMessages($result['error'], null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$title = $langs->trans("EnableBankingAccounts");
llxHeader('', $title);

print load_fiche_titre($title, '', 'fa-university');

$form = new Form($db);

// Confirmation dialog for delete
if ($action == 'delete_account') {
	$ponto_account_id = GETPOST('ponto_account_id', 'alphanohtml');
	print $form->formconfirm(
		$_SERVER["PHP_SELF"].'?ponto_account_id='.dol_escape_htmltag(urlencode($ponto_account_id)),
		$langs->trans("DeletePontoAccount"),
		$langs->trans("ConfirmDeletePontoAccount"),
		'confirm_delete_account', '', 0, 1
	);
}

// Check if configured
if (!$pontoApi->isConfigured()) {
	print '<div class="warning">';
	print $langs->trans("PontoNotConfigured");
	print ' <a href="'.dol_buildpath('/wiwitbanksync/admin/setup.php', 1).'">'.$langs->trans("GoToSetup").'</a>';
	print '</div>';
	llxFooter();
	$db->close();
	exit;
}

// Action buttons
print '<div class="tabsAction">';
print '<a class="butAction" href="'.$ebSetupUrl.'">'.$langs->trans("AddBankAccounts").'</a>';
if ($user->hasRight('wiwitbanksync', 'sync')) {
	print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=syncall&token='.newToken().'">'.$langs->trans("SyncAllAccounts").'</a>';
}
print '</div>';

// Get linked Dolibarr accounts
$linkedAccounts = array();
$sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix,";
$sql .= " bae.wiwit_ponto_account_id, bae.wiwit_ponto_last_sync, bae.wiwit_ponto_last_sync_error";
$sql .= " FROM ".MAIN_DB_PREFIX."bank_account as ba";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
$sql .= " WHERE bae.wiwit_ponto_account_id IS NOT NULL AND bae.wiwit_ponto_account_id != ''";
$sql .= " AND ba.entity IN (".getEntity('bank_account').")";
$sql .= " ORDER BY ba.ref";

$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$linkedAccounts[$obj->wiwit_ponto_account_id] = $obj;
	}
}

// Get Ponto accounts
$pontoAccounts = $pontoApi->getAccounts();

// Display Ponto accounts
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';

print '<tr class="liste_titre">';
print '<th>'.$langs->trans("BankAccount").'</th>';
print '<th>'.$langs->trans("IBAN").'</th>';
print '<th class="right">'.$langs->trans("Balance").'</th>';
print '<th>'.$langs->trans("Currency").'</th>';
print '<th>'.$langs->trans("DolibarrAccount").'</th>';
print '<th>'.$langs->trans("LastSync").'</th>';
print '<th>'.$langs->trans("Status").'</th>';
print '<th class="right">'.$langs->trans("Action").'</th>';
print '</tr>';

if ($pontoAccounts === false) {
	print '<tr class="oddeven">';
	print '<td colspan="7" class="error">'.$langs->trans("ErrorLoadingAccounts").': '.dol_escape_htmltag($pontoApi->error).'</td>';
	print '<td class="right"><a class="butAction reposition smallpaddingimp" href="'.$ebSetupUrl.'">'.$langs->trans("GoToSetup").'</a></td>';
	print '</tr>';
} elseif (empty($pontoAccounts)) {
	print '<tr class="oddeven">';
	print '<td colspan="8" class="opacitymedium">'.$langs->trans("NoPontoAccountsAvailable").'</td>';
	print '</tr>';
} else {
	foreach ($pontoAccounts as $account) {
		$attr = isset($account['attributes']) ? $account['attributes'] : $account;
		$accountId = isset($account['id']) ? $account['id'] : '';
		$iban = isset($attr['reference']) ? $attr['reference'] : '';
		$description = isset($attr['description']) ? $attr['description'] : $iban;
		$balance = isset($attr['currentBalance']) ? $attr['currentBalance'] : 0;
		$currency = isset($attr['currency']) ? $attr['currency'] : 'EUR';

		$linked = isset($linkedAccounts[$accountId]) ? $linkedAccounts[$accountId] : null;

		print '<tr class="oddeven">';

		// Ponto account name
		print '<td>'.dol_escape_htmltag($description).'</td>';

		// IBAN
		print '<td>'.dol_escape_htmltag($iban).'</td>';

		// Balance
		print '<td class="right nowrap">'.price($balance).'</td>';

		// Currency
		print '<td>'.dol_escape_htmltag($currency).'</td>';

		// Dolibarr account
		print '<td>';
		if ($linked) {
			$bankaccount = new Account($db);
			$bankaccount->fetch($linked->rowid);
			print $bankaccount->getNomUrl(1);
		} else {
			print '<span class="opacitymedium">'.$langs->trans("NotLinked").'</span>';
		}
		print '</td>';

		// Last sync
		print '<td>';
		if ($linked && !empty($linked->wiwit_ponto_last_sync)) {
			print dol_print_date($db->jdate($linked->wiwit_ponto_last_sync), 'dayhour');
		} else {
			print '<span class="opacitymedium">-</span>';
		}
		print '</td>';

		// Status
		print '<td>';
		if ($linked) {
			if (!empty($linked->wiwit_ponto_last_sync_error)) {
				print '<span class="badge badge-status8" title="'.dol_escape_htmltag($linked->wiwit_ponto_last_sync_error).'">'.$langs->trans("Error").'</span>';
				print '<br><small class="opacitymedium">'.dol_escape_htmltag(dol_trunc($linked->wiwit_ponto_last_sync_error, 120)).'</small>';
			} else {
				print '<span class="badge badge-status4">'.$langs->trans("Linked").'</span>';
			}
		} else {
			print '<span class="badge badge-status8">'.$langs->trans("NotLinked").'</span>';
		}
		print '</td>';

		// Actions
		print '<td class="right nowraponall">';
		if ($user->hasRight('wiwitbanksync', 'sync') && $linked && !empty($linked->wiwit_ponto_last_sync_error)) {
			// Consentement expiré ou refusé : reconnexion depuis la page Enable Banking
			print '<a class="butAction reposition smallpaddingimp" href="'.$ebSetupUrl.'">'.$langs->trans("ReconnectBank").'</a> ';
		}
		if ($user->hasRight('wiwitbanksync', 'sync')) {
			print '<a class="butActionDelete reposition smallpaddingimp" href="'.$_SERVER["PHP_SELF"].'?action=delete_account&ponto_account_id='.urlencode($accountId).'&token='.newToken().'">'.$langs->trans("Delete").'</a>';
		}
		print '</td>';

		print '</tr>';
	}
}

print '</table>';
print '</div>';

// Section: Dolibarr bank accounts not linked
print '<br>';
print load_fiche_titre($langs->trans("DolibarrAccountsNotLinked"), '', '');

$sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix";
$sql .= " FROM ".MAIN_DB_PREFIX."bank_account as ba";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
$sql .= " WHERE ba.clos = 0"; // Only open accounts
$sql .= " AND ba.entity IN (".getEntity('bank_account').")";
$sql .= " AND (bae.wiwit_ponto_account_id IS NULL OR bae.wiwit_ponto_account_id = '')";
$sql .= " ORDER BY ba.ref";

$resql = $db->query($sql);
if ($resql) {
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';

	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Ref").'</th>';
	print '<th>'.$langs->trans("Label").'</th>';
	print '<th>'.$langs->trans("IBAN").'</th>';
	print '<th></th>';
	print '</tr>';

	$num = $db->num_rows($resql);
	if ($num == 0) {
		print '<tr class="oddeven">';
		print '<td colspan="4" class="opacitymedium">'.$langs->trans("AllAccountsLinked").'</td>';
		print '</tr>';
	} else {
		while ($obj = $db->fetch_object($resql)) {
			print '<tr class="oddeven">';

			// Ref
			print '<td>';
			$bankaccount = new Account($db);
			$bankaccount->fetch($obj->rowid);
			print $bankaccount->getNomUrl(1);
			print '</td>';

			// Label
			print '<td>'.dol_escape_htmltag($obj->label).'</td>';

			// IBAN
			print '<td>'.dol_escape_htmltag($obj->iban_prefix).'</td>';

			// Link button
			print '<td class="right">';
			print '<a class="button buttongen" href="'.dol_buildpath('/wiwitbanksync/bankaccount_ponto.php', 1).'?id='.$obj->rowid.'">';
			print $langs->trans("LinkToPonto");
			print '</a>';
			print '</td>';

			print '</tr>';
		}
	}

	print '</table>';
	print '</div>';
}

// End of page
llxFooter();
$db->close();
