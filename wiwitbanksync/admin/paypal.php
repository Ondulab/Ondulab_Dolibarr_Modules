<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       admin/paypal.php
 * \ingroup    wiwitbanksync
 * \brief      PayPal : identifiants API, liaison du compte, règle des frais, synchronisation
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
require_once DOL_DOCUMENT_ROOT."/core/lib/security.lib.php";
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');
dol_include_once('/wiwitbanksync/class/paypalbankapi.class.php');
dol_include_once('/wiwitbanksync/class/banksync_rule.class.php');
dol_include_once('/wiwitbanksync/class/pontosync.class.php');

$langs->loadLangs(array("admin", "banks", "accountancy", "wiwitbanksync@wiwitbanksync"));

if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$selfUrl = $_SERVER['PHP_SELF'];
$tokenOk = (GETPOST('token', 'alpha') === currentToken());

/** Règle créée par le bouton « Créer la règle des frais » */
const WIWITBANKSYNC_PP_FEE_RULE_REF = 'PAYPAL_FRAIS';

/**
 * Compte Dolibarr lié au compte PayPal
 *
 * @param DoliDB $db
 * @param string $ppId "pp-<numéro>"
 * @return int rowid ou 0
 */
function wiwitbanksyncPaypalLinkedAccount($db, $ppId)
{
	$sql = "SELECT fk_object FROM ".MAIN_DB_PREFIX."bank_account_extrafields WHERE wiwit_ponto_account_id = '".$db->escape($ppId)."'";
	$resql = $db->query($sql);
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? (int) $obj->fk_object : 0;
}

/*
 * Actions
 */

if ($action === 'save' && $tokenOk) {
	$clientId = trim(GETPOST('WIWITBANKSYNC_PP_CLIENT_ID', 'alphanohtml'));
	$secret = trim(GETPOST('WIWITBANKSYNC_PP_CLIENT_SECRET', 'none'));
	$previousId = getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_ID');
	dolibarr_set_const($db, 'WIWITBANKSYNC_PP_CLIENT_ID', $clientId, 'chaine', 0, '', $conf->entity);
	if ($secret !== '') {
		dolibarr_set_const($db, 'WIWITBANKSYNC_PP_CLIENT_SECRET', dolEncrypt($secret), 'chaine', 0, '', $conf->entity);
	}
	dolibarr_set_const($db, 'WIWITBANKSYNC_PP_SANDBOX', GETPOST('WIWITBANKSYNC_PP_SANDBOX', 'int') ? 1 : 0, 'chaine', 0, '', $conf->entity);
	if ($clientId !== $previousId) {
		// Autre application, peut-être autre compte PayPal : numéro relu au prochain appel
		dolibarr_del_const($db, 'WIWITBANKSYNC_PP_ACCOUNT', $conf->entity);
	}
	setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'importpaypalsync' && $tokenOk) {
	// Identifiants du module PayPal Sync (secret déjà chiffré par Dolibarr ou en clair)
	dolibarr_set_const($db, 'WIWITBANKSYNC_PP_CLIENT_ID', getDolGlobalString('PAYPALSYNC_CLIENT_ID'), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'WIWITBANKSYNC_PP_CLIENT_SECRET', dolEncrypt(dolDecrypt(getDolGlobalString('PAYPALSYNC_CLIENT_SECRET'))), 'chaine', 0, '', $conf->entity);
	dolibarr_set_const($db, 'WIWITBANKSYNC_PP_SANDBOX', getDolGlobalInt('PAYPALSYNC_SANDBOX_MODE') ? 1 : 0, 'chaine', 0, '', $conf->entity);
	dolibarr_del_const($db, 'WIWITBANKSYNC_PP_ACCOUNT', $conf->entity);
	setEventMessages($langs->trans("PpCredentialsImported"), null, 'mesgs');
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'test' && $tokenOk) {
	$api = new PaypalBankApi($db);
	$result = $api->testConnection();
	if ($result['success']) {
		setEventMessages($langs->trans("PpConnectionOk", $result['data']['organization']), null, 'mesgs');
	} else {
		setEventMessages($result['message'], null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'link' && $tokenOk) {
	// Champ date HTML (AAAA-MM-JJ) ; vide : reprise calculée
	$from = trim(GETPOST('pp_from', 'alphanohtml'));
	$fromDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) ? $from : null;
	$fkAccount = GETPOSTINT('fk_account');
	$ppId = PaypalBankApi::ID_PREFIX.getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT');
	$result = $fkAccount > 0 ? wiwitbanksyncLinkPaypalAccount($db, $fkAccount, $ppId, $fromDate) : -1;
	if ($result > 0) {
		setEventMessages($langs->trans("PpAccountLinked"), null, 'mesgs');
	} elseif ($result == -2) {
		setEventMessages($langs->trans("EbAccountAlreadyLinked"), null, 'errors');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'unlink' && $tokenOk) {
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

if ($action === 'feerule' && $tokenOk) {
	$rule = new BanksyncRule($db);
	$rule->ref = WIWITBANKSYNC_PP_FEE_RULE_REF;
	$rule->label = $langs->transnoentities("PpFeeRuleLabel");
	$rule->description = $langs->transnoentities("PpFeeRuleDescription");
	$rule->active = 1;
	$rule->priority = 10;
	$rule->condition_label = 'Frais PayPal %';
	$rule->action_type = 'various';
	$rule->action_accounting_code = trim(GETPOST('accounting_code', 'alphanohtml'));
	$rule->action_label = $langs->transnoentities("PpFeeRuleLabel");
	$rule->action_auto_execute = 1;
	if ($rule->action_accounting_code === '' || $rule->create($user) < 0) {
		setEventMessages($rule->error ? $rule->error : $langs->trans("ErrorFieldRequired", $langs->transnoentities("AccountingAccount")), $rule->errors, 'errors');
	} else {
		// Frais déjà importés et encore à lettrer : passés en charge tout de suite
		$linkedId = wiwitbanksyncPaypalLinkedAccount($db, PaypalBankApi::ID_PREFIX.getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT'));
		if ($linkedId > 0) {
			$pontoSync = new PontoSync($db);
			$pontoSync->applyRulesToAllPending($linkedId, true);
		}
		setEventMessages($langs->trans("PpFeeRuleCreated"), null, 'mesgs');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'sync' && $tokenOk) {
	$ppId = PaypalBankApi::ID_PREFIX.getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT');
	$fkAccount = wiwitbanksyncPaypalLinkedAccount($db, $ppId);
	if ($fkAccount > 0) {
		$pontoSync = new PontoSync($db);
		$result = $pontoSync->syncAccount($fkAccount, $ppId, 'sync_full');
		if ($result['success']) {
			setEventMessages($langs->trans("SyncCompleted", $result['imported'], $result['auto_reconciled']), null, 'mesgs');
		} else {
			setEventMessages($result['error'], null, 'errors');
		}
	}
	header('Location: '.$selfUrl);
	exit;
}

/*
 * View
 */

$api = new PaypalBankApi($db);
$configured = $api->isConfigured();
$number = getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT');
$ppId = $number !== '' ? PaypalBankApi::ID_PREFIX.$number : '';
$linkedId = $ppId !== '' ? wiwitbanksyncPaypalLinkedAccount($db, $ppId) : 0;

$page_name = "WiwitBankSyncSetup";
llxHeader('', 'PayPal');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

$head = wiwitbanksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'paypal', $langs->trans($page_name), -1, 'fa-university');

print '<div class="info">'.$langs->trans("PpIntro").'</div>';
print '<br>';

// 1. Identifiants API
print load_fiche_titre('1. '.$langs->trans("PpCredentials"), '', '');
print '<form method="POST" action="'.$selfUrl.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefieldmiddle">'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';
print '<tr class="oddeven"><td class="fieldrequired">Client ID</td>';
print '<td><input type="text" name="WIWITBANKSYNC_PP_CLIENT_ID" class="minwidth500" value="'.dol_escape_htmltag(getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_ID')).'"></td></tr>';
$hasSecret = (getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_SECRET') !== '');
print '<tr class="oddeven"><td class="fieldrequired">Secret</td>';
print '<td><input type="password" name="WIWITBANKSYNC_PP_CLIENT_SECRET" class="minwidth500" autocomplete="new-password" value="" placeholder="'.dol_escape_htmltag($hasSecret ? $langs->trans("PpSecretKept") : '').'"></td></tr>';
print '<tr class="oddeven"><td>Sandbox</td>';
print '<td><input type="checkbox" name="WIWITBANKSYNC_PP_SANDBOX" value="1"'.(getDolGlobalInt('WIWITBANKSYNC_PP_SANDBOX') ? ' checked' : '').'></td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans("Save").'"></div>';
print '</form>';

print '<div class="tabsAction">';
if (getDolGlobalString('PAYPALSYNC_CLIENT_ID') !== '' && getDolGlobalString('PAYPALSYNC_CLIENT_ID') !== getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_ID')) {
	print '<a class="butAction" href="'.$selfUrl.'?action=importpaypalsync&token='.newToken().'">'.$langs->trans("PpImportCredentials").'</a>';
}
if ($configured) {
	print '<a class="butAction" href="'.$selfUrl.'?action=test&token='.newToken().'">'.$langs->trans("TestConnection").'</a>';
}
print '</div>';

// 2. Compte PayPal
print load_fiche_titre('2. '.$langs->trans("PpAccount"), '', '');
if (!$configured) {
	print '<div class="opacitymedium">'.dol_escape_htmltag($api->error).'</div>';
} elseif ($number === '') {
	print '<div class="opacitymedium">'.$langs->trans("PpAccountUnknown").'</div>';
} else {
	$balance = getDolGlobalString('WIWITBANKSYNC_PP_BALANCE');
	$from = getDolGlobalString('WIWITBANKSYNC_PP_FROM');
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans("PpAccountNumber").'</td><td class="right">'.$langs->trans("Balance").'</td>';
	print '<td>'.$langs->trans("DolibarrAccount").'</td><td>'.$langs->trans("EbResumeFrom").'</td><td class="right"></td></tr>';
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag($number).($api->getMode() === 'sandbox' ? ' <span class="badge badge-status1">sandbox</span>' : '').'</td>';
	print '<td class="right nowraponall">'.($balance !== '' ? price($balance, 0, $langs, 1, -1, -1, $conf->currency) : '').'</td>';
	print '<td>';
	if ($linkedId > 0) {
		$account = new Account($db);
		$account->fetch($linkedId);
		$account->fetch_optionals();
		print $account->getNomUrl(1);
		$err = isset($account->array_options['options_wiwit_ponto_last_sync_error']) ? $account->array_options['options_wiwit_ponto_last_sync_error'] : '';
		if (!empty($err)) {
			print ' <span class="badge badge-status8" title="'.dol_escape_htmltag($err).'">'.$langs->trans("Error").'</span>';
		}
		print '</td>';
		print '<td>'.($from !== '' ? dol_print_date(dol_stringtotime($from), 'day') : '<span class="opacitymedium">'.$langs->trans("PpHistoryDays", PaypalBankApi::WINDOW_DAYS).'</span>').'</td>';
		print '<td class="right"><a class="butActionDelete smallpaddingimp" href="'.$selfUrl.'?action=unlink&fk_account='.$linkedId.'&token='.newToken().'">'.$langs->trans("Unlink").'</a></td>';
	} else {
		// Comptes libres ; le compte de PayPal Sync est proposé d'abord
		$preselect = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT');
		print '<form method="POST" action="'.$selfUrl.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="link">';
		print '<select name="fk_account" class="minwidth150"><option value="0"></option>';
		$sql = "SELECT ba.rowid, ba.ref, ba.label, bae.wiwit_ponto_account_id FROM ".MAIN_DB_PREFIX."bank_account as ba";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
		$sql .= " WHERE ba.clos = 0 AND ba.entity IN (".getEntity('bank_account').") ORDER BY ba.ref";
		$resql = $db->query($sql);
		while ($resql && ($obj = $db->fetch_object($resql))) {
			$link = (string) $obj->wiwit_ponto_account_id;
			if (strpos($link, EnableBankingAPI::ID_PREFIX) === 0) {
				continue;
			}
			$selected = ($preselect > 0 ? (int) $obj->rowid === $preselect : stripos($obj->ref.' '.$obj->label, 'paypal') !== false);
			print '<option value="'.((int) $obj->rowid).'"'.($selected ? ' selected' : '').'>'.dol_escape_htmltag($obj->ref.' - '.$obj->label).'</option>';
		}
		print '</select> ';
		print $langs->trans("PpFromDate").' <input type="date" name="pp_from" value=""> ';
		print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("LinkAccount").'">';
		print '<div class="opacitymedium small">'.$langs->trans("PpLinkHelp").'</div>';
		print '</form>';
		print '</td><td></td><td></td>';
	}
	print '</tr>';
	print '</table>';
}

// 3. Frais PayPal
print '<br>';
print load_fiche_titre('3. '.$langs->trans("PpFees"), '', '');
print '<div class="opacitymedium">'.$langs->trans("PpFeesHelp").'</div>';
$feeRule = new BanksyncRule($db);
if ($feeRule->fetch(0, WIWITBANKSYNC_PP_FEE_RULE_REF) > 0) {
	print '<div>'.$langs->trans("PpFeeRuleExists").' '.$feeRule->getNomUrl(1).' ('.dol_escape_htmltag($feeRule->action_accounting_code).')</div>';
} else {
	print '<form method="POST" action="'.$selfUrl.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="feerule">';
	print $langs->trans("AccountingAccount").' <input type="text" name="accounting_code" size="10" value="627"> ';
	print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("PpCreateFeeRule").'">';
	print '</form>';
}

// PayPal Sync encore actif
if ($linkedId > 0 && isModEnabled('paypalsync')) {
	print '<br><div class="warning">'.$langs->trans("PpPaypalSyncStillEnabled").'</div>';
}

if ($linkedId > 0) {
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$selfUrl.'?action=sync&token='.newToken().'">'.$langs->trans("PpSyncNow").'</a>';
	print '<a class="butAction" href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'?accountid='.$linkedId.'">'.$langs->trans("TransactionsToReconcile").'</a>';
	print '</div>';
}

print dol_get_fiche_end();

llxFooter();
$db->close();
