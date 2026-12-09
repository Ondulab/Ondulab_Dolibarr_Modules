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
 * \file       bankaccount_ponto.php
 * \ingroup    wiwitbanksync
 * \brief      Onglet de synchronisation bancaire (Enable Banking) sur la fiche du compte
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/bank.lib.php';
dol_include_once('/wiwitbanksync/class/pontosync.class.php');
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

// Translations
$langs->loadLangs(array("banks", "wiwitbanksync@wiwitbanksync"));

// Parameters
$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

// Security check
$result = restrictedArea($user, 'banque', $id, 'bank_account', '', '');

if (!$user->hasRight('wiwitbanksync', 'read')) {
	accessforbidden();
}

// Load bank account
$object = new Account($db);
if ($id > 0) {
	$object->fetch($id);
	$object->fetch_optionals();
}

// Initialize API
$pontoApi = wiwitbanksyncGetApi($db);
$reconnectUrl = dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 1);
$pontoSync = new PontoSync($db);

/*
 * Actions
 */

if ($action == 'setpontoaccountid' && GETPOST('token', 'alpha') == newToken() && $user->hasRight('wiwitbanksync', 'configure')) {
	$ponto_account_id = GETPOST('ponto_account_id', 'alphanohtml');

	// Liaison Enable Banking ou PayPal : reprise après Ponto et remise à zéro de la dernière synchro
	$result = wiwitbanksyncLinkAccount($db, $object->id, $ponto_account_id);

	if ($result > 0) {
		setEventMessages($langs->trans("PontoAccountLinked"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?id=".$id);
	exit;
}

if ($action == 'unlinkponto' && GETPOST('token', 'alpha') == newToken() && $user->hasRight('wiwitbanksync', 'configure')) {
	$object->array_options['options_wiwit_ponto_account_id'] = '';
	$object->array_options['options_wiwit_ponto_last_sync'] = '';
	$result = $object->insertExtraFields();

	if ($result > 0) {
		setEventMessages($langs->trans("PontoAccountUnlinked"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?id=".$id);
	exit;
}

if (($action == 'sync' || $action == 'syncfull') && GETPOST('token', 'alpha') == newToken() && $user->hasRight('wiwitbanksync', 'sync')) {
	$ponto_account_id = $object->array_options['options_wiwit_ponto_account_id'];
	$mode = ($action == 'syncfull') ? 'full' : 'fresh';

	if (!empty($ponto_account_id)) {
		$result = $pontoSync->syncAccount($object->id, $ponto_account_id, $mode);

		if ($result['success']) {
			$msg = $langs->trans("SyncCompleted", $result['imported'], $result['auto_reconciled']);
			if ($mode == 'full') {
				$msg .= ' (Full sync)';
			}
			setEventMessages($msg, null, 'mesgs');
		} else {
			$syncError = $result['error'];
			// Consentement expiré, compte non autorisé… : reconnexion depuis la page Enable Banking
			setEventMessages(dol_escape_htmltag($syncError).' <a href="'.$reconnectUrl.'">'.$langs->trans("ReconnectBank").'</a>', null, 'errors');
		}
	} else {
		setEventMessages($langs->trans("NoPontoAccountLinked"), null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?id=".$id);
	exit;
}

/*
 * View
 */

$title = $langs->trans("BankAccount").' - '.$langs->trans("PontoSync");
llxHeader('', $title);

$form = new Form($db);

// Tabs
$head = bank_prepare_head($object);
print dol_get_fiche_head($head, 'ponto', $langs->trans("FinancialAccount"), -1, 'account');

// Bank account info
$linkback = '<a href="'.DOL_URL_ROOT.'/compta/bank/list.php?restore_lastsearch_values=1">'.$langs->trans("BackToList").'</a>';

dol_banner_tab($object, 'id', $linkback, 1, 'rowid', 'ref');

print '<div class="fichecenter">';
print '<div class="underbanner clearboth"></div>';

// Check if Ponto is configured
if (!$pontoApi->isConfigured()) {
	print '<div class="warning">';
	print dol_escape_htmltag($pontoApi->error);
	print ' <a href="'.dol_buildpath('/wiwitbanksync/admin/setup.php', 1).'">'.$langs->trans("GoToSetup").'</a>';
	print '</div>';
	print '<br>';
}

// Current Ponto link status
$ponto_account_id = isset($object->array_options['options_wiwit_ponto_account_id']) ? $object->array_options['options_wiwit_ponto_account_id'] : '';
$last_sync = isset($object->array_options['options_wiwit_ponto_last_sync']) ? $object->array_options['options_wiwit_ponto_last_sync'] : '';

print '<table class="border centpercent tableforfield">';

// Ponto Account ID
print '<tr>';
print '<td class="titlefield">'.$langs->trans("PontoAccountID").'</td>';
print '<td>';
if (!empty($ponto_account_id)) {
	print '<span class="badge badge-status4">'.$langs->trans("Linked").'</span> ';
	print dol_escape_htmltag($ponto_account_id);
} else {
	print '<span class="badge badge-status8">'.$langs->trans("NotLinked").'</span>';
}
print '</td>';
print '</tr>';

// Last sync
print '<tr>';
print '<td>'.$langs->trans("LastSync").'</td>';
print '<td>';
if (!empty($last_sync)) {
	print dol_print_date($last_sync, 'dayhour');
} else {
	print '<span class="opacitymedium">'.$langs->trans("Never").'</span>';
}
print '</td>';
print '</tr>';

print '</table>';

print '</div>';

print dol_get_fiche_end();

// Actions buttons
print '<div class="tabsAction">';

if ($pontoApi->isConfigured()) {
	if (!empty($ponto_account_id)) {
		// Sync buttons
		if ($user->hasRight('wiwitbanksync', 'sync')) {
			print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=sync&token='.newToken().'" title="Sync rapide (nouvelles transactions)">'.$langs->trans("SyncNow").'</a>';
			print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=syncfull&token='.newToken().'" title="Sync complète (toutes les transactions)">Full Sync</a>';
		}

		// Unlink button
		if ($user->hasRight('wiwitbanksync', 'configure')) {
			print '<a class="butActionDelete" href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=unlinkponto&token='.newToken().'">'.$langs->trans("Unlink").'</a>';
		}
	}
}

print '</div>';

// Form to link Ponto account
if ($pontoApi->isConfigured() && empty($ponto_account_id) && $user->hasRight('wiwitbanksync', 'configure')) {
	print '<br>';
	print load_fiche_titre($langs->trans("LinkPontoAccount"), '', '');

	// Get available Ponto accounts
	$pontoAccounts = $pontoApi->getAccounts();

	if ($pontoAccounts === false) {
		print '<div class="error">'.$langs->trans("ErrorLoadingPontoAccounts").': '.$pontoApi->error.'</div>';
	} elseif (empty($pontoAccounts)) {
		print '<div class="opacitymedium">'.$langs->trans("NoPontoAccountsAvailable").'</div>';
	} else {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="setpontoaccountid">';
		print '<input type="hidden" name="id" value="'.$id.'">';

		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<th></th>';
		print '<th>'.$langs->trans("AccountName").'</th>';
		print '<th>'.$langs->trans("IBAN").'</th>';
		print '<th class="right">'.$langs->trans("Balance").'</th>';
		print '<th>'.$langs->trans("Currency").'</th>';
		print '</tr>';

		foreach ($pontoAccounts as $account) {
			$attr = isset($account['attributes']) ? $account['attributes'] : $account;
			$accountId = isset($account['id']) ? $account['id'] : '';
			$iban = isset($attr['reference']) ? $attr['reference'] : '';
			$description = isset($attr['description']) ? $attr['description'] : $iban;
			$balance = isset($attr['currentBalance']) ? $attr['currentBalance'] : 0;
			$currency = isset($attr['currency']) ? $attr['currency'] : 'EUR';

			// Check if IBAN matches
			$ibanMatch = (strtoupper(str_replace(' ', '', $object->iban_prefix)) == strtoupper(str_replace(' ', '', $iban)));

			print '<tr class="oddeven'.($ibanMatch ? ' highlight' : '').'">';
			print '<td>';
			print '<input type="radio" name="ponto_account_id" value="'.dol_escape_htmltag($accountId).'"'.($ibanMatch ? ' checked' : '').'>';
			print '</td>';
			print '<td>'.dol_escape_htmltag($description).'</td>';
			print '<td>'.dol_escape_htmltag($iban);
			if ($ibanMatch) {
				print ' <span class="badge badge-status4">'.$langs->trans("IBANMatch").'</span>';
			}
			print '</td>';
			print '<td class="right">'.price($balance).'</td>';
			print '<td>'.dol_escape_htmltag($currency).'</td>';
			print '</tr>';
		}

		print '</table>';

		print '<br>';
		print '<input type="submit" class="button" value="'.$langs->trans("LinkAccount").'">';
		print '</form>';
	}
}

// Show recent transactions if linked
if (!empty($ponto_account_id)) {
	print '<br>';
	print load_fiche_titre($langs->trans("RecentTransactions"), '', '');

	// Get unreconciled transactions for this account
	$transactions = $pontoSync->getPendingTransactions($id, 10);

	if (empty($transactions)) {
		print '<div class="opacitymedium">'.$langs->trans("NoUnreconciledTransactions").'</div>';
	} else {
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<th>'.$langs->trans("Date").'</th>';
		print '<th>'.$langs->trans("Label").'</th>';
		print '<th class="right">'.$langs->trans("Amount").'</th>';
		print '<th>'.$langs->trans("Status").'</th>';
		print '<th></th>';
		print '</tr>';

		foreach ($transactions as $trans) {
			print '<tr class="oddeven">';
			print '<td>'.dol_print_date($trans['dateo'], 'day').'</td>';
			print '<td>'.dol_escape_htmltag($trans['label']).'</td>';
			print '<td class="right nowrap">';
			if ($trans['amount'] > 0) {
				print '<span class="amount">+'.price($trans['amount']).'</span>';
			} else {
				print '<span class="amount">'.price($trans['amount']).'</span>';
			}
			print '</td>';
			print '<td>';
			$status = isset($trans['status']) ? $trans['status'] : 'pending';
			if ($status == 'pending') {
				print '<span class="badge badge-status1">'.$langs->trans("Pending").'</span>';
			} elseif ($status == 'auto') {
				print '<span class="badge badge-status4">'.$langs->trans("Auto").'</span>';
			} elseif ($status == 'manual') {
				print '<span class="badge badge-status6">'.$langs->trans("Manual").'</span>';
			} elseif ($status == 'ignored') {
				print '<span class="badge badge-status8">'.$langs->trans("Ignored").'</span>';
			}
			print '</td>';
			print '<td class="right">';
			if ($status == 'pending') {
				print '<a href="'.dol_buildpath('/wiwitbanksync/transaction_match.php', 1).'?id='.$trans['rowid'].'">';
				print img_picto($langs->trans("Reconcile"), 'link', 'class="paddingright"');
				print '</a>';
			}
			print '</td>';
			print '</tr>';
		}

		print '</table>';

		print '<br>';
		print '<a class="button" href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'?accountid='.$id.'">';
		print $langs->trans("ViewAllTransactions");
		print '</a>';
	}
}

// End of page
llxFooter();
$db->close();
