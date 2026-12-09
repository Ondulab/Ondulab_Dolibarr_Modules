<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       admin/enablebanking.php
 * \ingroup    wiwitbanksync
 * \brief      Enable Banking : fournisseur actif, application, consentement bancaire et liaison des comptes.
 *             Sert aussi d'URL de retour de la banque (paramètres code et state).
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
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $db, $conf;

require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');
dol_include_once('/wiwitbanksync/class/banksyncapi.class.php');
dol_include_once('/wiwitbanksync/class/pontosync.class.php');

$langs->loadLangs(array("admin", "banks", "wiwitbanksync@wiwitbanksync"));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$selfUrl = $_SERVER['PHP_SELF'];
$tokenOk = (GETPOST('token', 'alpha') === currentToken());

/*
 * Retour de la banque
 */

if ($action === '' && (GETPOSTISSET('code') || GETPOSTISSET('error')) && GETPOSTISSET('state')) {
	$state = GETPOST('state', 'alphanohtml');
	$expected = isset($_SESSION['wiwitbanksync_eb_state']) ? $_SESSION['wiwitbanksync_eb_state'] : '';
	unset($_SESSION['wiwitbanksync_eb_state']);

	if (GETPOST('error', 'alphanohtml')) {
		setEventMessages($langs->trans("EbBankRefused").' '.GETPOST('error', 'alphanohtml').' '.GETPOST('error_description', 'alphanohtml'), null, 'errors');
	} elseif (empty($expected) || !hash_equals($expected, (string) $state)) {
		setEventMessages($langs->trans("EbStateMismatch"), null, 'errors');
	} else {
		$api = new EnableBankingAPI($db);
		$n = $api->createSession(GETPOST('code', 'alphanohtml'));
		if ($n < 0) {
			setEventMessages($langs->trans("EbSessionFailed").' '.$api->error, null, 'errors');
		} else {
			setEventMessages($langs->trans("EbAccountsAuthorized", $n), null, 'mesgs');
		}
	}
	header('Location: '.$selfUrl);
	exit;
}

/*
 * Actions
 */

if ($action === 'save' && $tokenOk) {
	$appId = trim(GETPOST('WIWITBANKSYNC_EB_APP_ID', 'alphanohtml'));
	$keyPath = trim(GETPOST('WIWITBANKSYNC_EB_KEY_PATH', 'alphanohtml'));
	$country = strtoupper(trim(GETPOST('WIWITBANKSYNC_EB_ASPSP_COUNTRY', 'aZ09')));
	$aspsp = trim(GETPOST('WIWITBANKSYNC_EB_ASPSP_NAME', 'alphanohtml'));

	$error = 0;
	if ($appId !== '' && !preg_match('/^[0-9a-f-]{36}$/i', $appId)) {
		setEventMessages($langs->trans("EbInvalidAppId"), null, 'errors');
		$error++;
	}
	if ($keyPath !== '' && (strpos($keyPath, DOL_DOCUMENT_ROOT) === 0 || strpos($keyPath, '..') !== false)) {
		setEventMessages($langs->trans("EbKeyInWebRoot"), null, 'errors');
		$error++;
	}
	if (!preg_match('/^[A-Z]{2}$/', $country)) {
		$country = 'FR';
	}
	if (!$error) {
		dolibarr_set_const($db, 'WIWITBANKSYNC_EB_APP_ID', $appId, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'WIWITBANKSYNC_EB_KEY_PATH', $keyPath, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'WIWITBANKSYNC_EB_ASPSP_COUNTRY', $country, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'WIWITBANKSYNC_EB_ASPSP_NAME', $aspsp, 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'connect' && $tokenOk) {
	$api = new EnableBankingAPI($db);
	$state = bin2hex(random_bytes(16));
	$_SESSION['wiwitbanksync_eb_state'] = $state;
	$url = $api->startAuthorization(wiwitbanksyncEbCallbackUrl(), $state, GETPOST('psu_type', 'aZ09'));
	if ($url) {
		header('Location: '.$url);
		exit;
	}
	setEventMessages($langs->trans("EbConnectFailed").' '.$api->error, null, 'errors');
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'link' && $tokenOk) {
	$ebAccountId = GETPOST('eb_account', 'alphanohtml');
	$fkAccount = GETPOSTINT('fk_account');
	$result = $fkAccount > 0 ? wiwitbanksyncLinkEbAccount($db, $fkAccount, $ebAccountId) : -1;
	if ($result > 0) {
		setEventMessages($langs->trans("EbAccountLinked"), null, 'mesgs');
	} elseif ($result == -2) {
		setEventMessages($langs->trans("EbAccountAlreadyLinked"), null, 'errors');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

if (($action === 'unlink' || $action === 'unlinkponto') && $tokenOk) {
	$account = new Account($db);
	if ($account->fetch(GETPOSTINT('fk_account')) > 0) {
		$account->fetch_optionals();
		$account->array_options['options_wiwit_ponto_account_id'] = '';
		$account->array_options['options_wiwit_ponto_last_sync'] = '';
		$account->array_options['options_wiwit_ponto_last_sync_error'] = '';
		if ($account->insertExtraFields() > 0) {
			setEventMessages($langs->trans("PontoAccountUnlinked"), null, 'mesgs');
		} else {
			setEventMessages($account->error, $account->errors, 'errors');
		}
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'remove' && $tokenOk) {
	$ebAccountId = GETPOST('eb_account', 'alphanohtml');
	$api = new EnableBankingAPI($db);
	if ($api->deleteAccount($ebAccountId)) {
		$sql = "UPDATE ".MAIN_DB_PREFIX."bank_account_extrafields SET";
		$sql .= " wiwit_ponto_account_id = NULL, wiwit_ponto_last_sync = NULL, wiwit_ponto_last_sync_error = NULL";
		$sql .= " WHERE wiwit_ponto_account_id = '".$db->escape($ebAccountId)."'";
		$db->query($sql);
		setEventMessages($langs->trans("EbAccountRemoved"), null, 'mesgs');
	} else {
		setEventMessages($api->error, null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'deleteponto' && $tokenOk) {
	// Abandon de Ponto : réglages du relais Wiwit et tâche horaire (trop d'accès pour la banque)
	foreach (wiwitbanksyncPontoLeftovers($db) as $const) {
		dolibarr_del_const($db, $const, $conf->entity);
	}
	$db->query("DELETE FROM ".MAIN_DB_PREFIX."cronjob WHERE classesname = '/wiwitbanksync/class/pontosync.class.php' AND params = 'fresh' AND entity = ".((int) $conf->entity));
	setEventMessages($langs->trans("EbPontoKeyDeleted"), null, 'mesgs');
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'syncall' && $tokenOk) {
	$pontoSync = new PontoSync($db);
	$result = $pontoSync->syncAllAccountsWithDetails('sync_full');
	if ($result['success']) {
		setEventMessages($langs->trans("SyncAllCompleted", $result['accounts_synced'], $result['transactions_imported'], $result['auto_reconciled']), null, 'mesgs');
		if (!empty($result['warnings'])) {
			setEventMessages(null, $result['warnings'], 'warnings');
		}
	} else {
		setEventMessages($result['error'], null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

/*
 * View
 */

$api = new EnableBankingAPI($db);
$configured = $api->isConfigured();
$ebAccounts = $api->getStoredAccounts();

// Comptes bancaires Dolibarr ouverts et leur liaison actuelle
$bankAccounts = array();
$sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix, bae.wiwit_ponto_account_id, bae.wiwit_ponto_last_sync, bae.wiwit_ponto_last_sync_error";
$sql .= " FROM ".MAIN_DB_PREFIX."bank_account as ba";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
$sql .= " WHERE ba.clos = 0 AND ba.entity IN (".getEntity('bank_account').")";
$sql .= " ORDER BY ba.ref";
$resql = $db->query($sql);
if ($resql) {
	while ($obj = $db->fetch_object($resql)) {
		$bankAccounts[(int) $obj->rowid] = $obj;
	}
}
$linkedTo = array();	// "eb-IBAN" => compte Dolibarr
$stillOnPonto = array();
foreach ($bankAccounts as $obj) {
	$link = (string) $obj->wiwit_ponto_account_id;
	if ($link === '') {
		continue;
	}
	if (BankSyncApi::isProviderId($link)) {
		$linkedTo[$link] = $obj;
	} else {
		$stillOnPonto[] = $obj;
	}
}

$page_name = "WiwitBankSyncSetup";
llxHeader('', 'Enable Banking');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

$head = wiwitbanksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'enablebanking', $langs->trans($page_name), -1, 'fa-university');

print '<div class="info">';
print $langs->trans("EbIntro").'<br>';
print $langs->trans("EbCallbackToDeclare").' <strong>'.dol_escape_htmltag(wiwitbanksyncEbCallbackUrl()).'</strong>';
print '</div>';
print '<br>';

// 1. Fournisseur et application
print load_fiche_titre('1. '.$langs->trans("EbApplication"), '', '');
print '<form method="POST" action="'.$selfUrl.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefieldmiddle">'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';

print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans("EbAppId").'</td>';
print '<td><input type="text" name="WIWITBANKSYNC_EB_APP_ID" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('WIWITBANKSYNC_EB_APP_ID')).'">';
print ' <span class="opacitymedium small">'.$langs->trans("EbAppIdHelp").'</span></td></tr>';

$keyPath = getDolGlobalString('WIWITBANKSYNC_EB_KEY_PATH');
print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans("EbKeyPath").'</td>';
print '<td><input type="text" name="WIWITBANKSYNC_EB_KEY_PATH" class="minwidth400" value="'.dol_escape_htmltag($keyPath).'"> ';
print ($keyPath !== '' && is_readable($keyPath)) ? '<span class="badge badge-status4">'.$langs->trans("EbKeyReadable").'</span>' : '<span class="badge badge-status8">'.$langs->trans("EbKeyMissing").'</span>';
print ' <span class="opacitymedium small">'.$langs->trans("EbKeyPathHelp").'</span></td></tr>';

$country = getDolGlobalString('WIWITBANKSYNC_EB_ASPSP_COUNTRY', 'FR');
$aspsp = getDolGlobalString('WIWITBANKSYNC_EB_ASPSP_NAME');
print '<tr class="oddeven"><td>'.$langs->trans("Country").'</td>';
print '<td><input type="text" name="WIWITBANKSYNC_EB_ASPSP_COUNTRY" size="3" maxlength="2" value="'.dol_escape_htmltag($country).'"></td></tr>';

print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans("Bank").'</td><td>';
$aspsps = $configured ? $api->getAspsps($country, 'business') : false;
if (is_array($aspsps) && !empty($aspsps)) {
	print '<select name="WIWITBANKSYNC_EB_ASPSP_NAME" class="minwidth300">';
	print '<option value=""></option>';
	foreach ($aspsps as $name) {
		print '<option value="'.dol_escape_htmltag($name).'"'.($name === $aspsp ? ' selected' : '').'>'.dol_escape_htmltag($name).'</option>';
	}
	print '</select>';
} else {
	print '<input type="text" name="WIWITBANKSYNC_EB_ASPSP_NAME" class="minwidth300" value="'.dol_escape_htmltag($aspsp).'">';
	if ($configured && $aspsps === false) {
		print ' <span class="error small">'.dol_escape_htmltag($api->error).'</span>';
	}
}
print '</td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans("Save").'"></div>';
print '</form>';

// 2. Consentement
print '<br>';
print load_fiche_titre('2. '.$langs->trans("EbConsent"), '', '');
print '<form method="POST" action="'.$selfUrl.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="connect">';
print '<div class="center">';
print '<select name="psu_type"><option value="business">'.$langs->trans("EbBusinessAccounts").'</option><option value="personal">'.$langs->trans("EbPersonalAccounts").'</option></select> ';
print '<input type="submit" class="button" value="'.dol_escape_htmltag($langs->trans("EbConnectBank", $aspsp !== '' ? $aspsp : '…')).'"'.($configured && $aspsp !== '' ? '' : ' disabled').'>';
print '</div>';
print '</form>';
if (!$configured) {
	print '<div class="warning">'.dol_escape_htmltag($api->error).'</div>';
}
$now = dol_now();
foreach ($ebAccounts as $row) {
	if (empty($row->valid_until)) {
		continue;
	}
	$daysLeft = floor(($row->valid_until - $now) / 86400);
	if ($daysLeft < 0) {
		print '<div class="error">'.dol_escape_htmltag($row->iban).' : '.$langs->trans("EbConsentExpired", dol_print_date($row->valid_until, 'day')).'</div>';
	} elseif ($daysLeft <= 15) {
		print '<div class="warning">'.dol_escape_htmltag($row->iban).' : '.$langs->trans("EbConsentExpiresSoon", dol_print_date($row->valid_until, 'day'), $daysLeft).'</div>';
	}
}

// 3. Comptes autorisés
print '<br>';
print load_fiche_titre('3. '.$langs->trans("EnableBankingAccounts"), '', '');
if (empty($ebAccounts)) {
	print '<div class="opacitymedium">'.$langs->trans("EbNoAccount").'</div>';
} else {
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans("IBAN").'</td><td>'.$langs->trans("AccountName").'</td>';
	print '<td>'.$langs->trans("EbConsentUntil").'</td><td class="right">'.$langs->trans("Balance").'</td>';
	print '<td>'.$langs->trans("DolibarrAccount").'</td><td>'.$langs->trans("EbResumeFrom").'</td><td class="right"></td>';
	print '</tr>';
	foreach ($ebAccounts as $row) {
		$ebId = EnableBankingAPI::ID_PREFIX.$row->iban;
		$linked = isset($linkedTo[$ebId]) ? $linkedTo[$ebId] : null;
		print '<tr class="oddeven">';
		print '<td class="nowraponall">'.dol_escape_htmltag($row->iban).'</td>';
		print '<td>'.dol_escape_htmltag(trim($row->aspsp.' - '.$row->name, ' -')).'</td>';
		print '<td>'.($row->valid_until ? dol_print_date($row->valid_until, 'day') : '').'</td>';
		print '<td class="right nowraponall">'.($row->balance !== null ? price($row->balance, 0, $langs, 1, -1, -1, $row->currency) : '').'</td>';
		print '<td>';
		if ($linked) {
			$account = new Account($db);
			$account->fetch($linked->rowid);
			print $account->getNomUrl(1);
			if (!empty($linked->wiwit_ponto_last_sync_error)) {
				print ' <span class="badge badge-status8" title="'.dol_escape_htmltag($linked->wiwit_ponto_last_sync_error).'">'.$langs->trans("Error").'</span>';
			}
		} else {
			print '<form method="POST" action="'.$selfUrl.'" class="inline-block">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="link">';
			print '<input type="hidden" name="eb_account" value="'.dol_escape_htmltag($ebId).'">';
			print '<select name="fk_account" class="minwidth150">';
			print '<option value="0"></option>';
			foreach ($bankAccounts as $obj) {
				$ibanMatch = (EnableBankingAPI::normalizeIban($obj->iban_prefix) === $row->iban);
				$busy = BankSyncApi::isProviderId((string) $obj->wiwit_ponto_account_id);
				if ($busy) {
					continue;
				}
				print '<option value="'.((int) $obj->rowid).'"'.($ibanMatch ? ' selected' : '').'>'.dol_escape_htmltag($obj->ref.' - '.$obj->label).($ibanMatch ? ' ('.$langs->trans("IBANMatch").')' : '').'</option>';
			}
			print '</select> ';
			print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("LinkAccount").'">';
			print '</form>';
		}
		print '</td>';
		print '<td>'.($row->ponto_until ? dol_print_date(dol_stringtotime($row->ponto_until), 'day') : '<span class="opacitymedium">'.$langs->trans("EbBankHistory").'</span>').'</td>';
		print '<td class="right nowraponall">';
		if ($linked) {
			print '<a class="butActionDelete smallpaddingimp" href="'.$selfUrl.'?action=unlink&fk_account='.((int) $linked->rowid).'&token='.newToken().'">'.$langs->trans("Unlink").'</a>';
		}
		print '<a class="butActionDelete smallpaddingimp" href="'.$selfUrl.'?action=remove&eb_account='.urlencode($ebId).'&token='.newToken().'" onclick="return confirm(\''.dol_escape_js($langs->transnoentities("EbConfirmRemove")).'\');">'.$langs->trans("Delete").'</a>';
		print '</td>';
		print '</tr>';
	}
	print '</table>';
	print '</div>';
}

// 4. Comptes Dolibarr encore liés à Ponto
if (!empty($stillOnPonto)) {
	print '<br>';
	print load_fiche_titre('4. '.$langs->trans("EbStillOnPonto"), '', '');
	print '<div class="opacitymedium">'.$langs->trans("EbStillOnPontoHelp").'</div>';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans("DolibarrAccount").'</td><td>'.$langs->trans("PontoAccountID").'</td><td>'.$langs->trans("LastSync").'</td><td></td></tr>';
	foreach ($stillOnPonto as $obj) {
		$account = new Account($db);
		$account->fetch($obj->rowid);
		print '<tr class="oddeven">';
		print '<td>'.$account->getNomUrl(1).'</td>';
		print '<td class="small">'.dol_escape_htmltag($obj->wiwit_ponto_account_id).'</td>';
		print '<td>'.($obj->wiwit_ponto_last_sync ? dol_print_date($db->jdate($obj->wiwit_ponto_last_sync), 'dayhour') : '').'</td>';
		print '<td class="right"><a class="butActionDelete smallpaddingimp" href="'.$selfUrl.'?action=unlinkponto&fk_account='.((int) $obj->rowid).'&token='.newToken().'">'.$langs->trans("Unlink").'</a></td>';
		print '</tr>';
	}
	print '</table>';
}

// Abandon de Ponto : réglages du relais Wiwit encore enregistrés
if (count(wiwitbanksyncPontoLeftovers($db)) > 0) {
	print '<br>';
	print load_fiche_titre($langs->trans("EbPontoKeyTitle"), '', '');
	print '<div class="opacitymedium">'.$langs->trans("EbPontoKeyHelp").'</div>';
	print '<div class="tabsAction"><a class="butActionDelete" href="'.$selfUrl.'?action=deleteponto&token='.newToken().'" onclick="return confirm(\''.dol_escape_js($langs->transnoentities("EbPontoKeyConfirm")).'\');">'.$langs->trans("EbPontoKeyDelete").'</a></div>';
}

// Synchronisation
if (!empty($linkedTo)) {
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$selfUrl.'?action=syncall&token='.newToken().'">'.$langs->trans("SyncAllAccounts").'</a>';
	print '<a class="butAction" href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'">'.$langs->trans("TransactionsToReconcile").'</a>';
	print '</div>';
}

print dol_get_fiche_end();

llxFooter();
$db->close();
