<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       admin/stripe.php
 * \ingroup    wiwitbanksync
 * \brief      Stripe : clé API, compte Dolibarr, compte des versements, règle des frais, synchronisation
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

global $langs, $user, $db, $conf, $mysoc;

require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
require_once DOL_DOCUMENT_ROOT."/core/lib/security.lib.php";
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');
dol_include_once('/wiwitbanksync/class/banksyncapi.class.php');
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
const WIWITBANKSYNC_ST_FEE_RULE_REF = 'STRIPE_FRAIS';

/**
 * Compte Dolibarr lié au compte Stripe
 *
 * @param DoliDB $db
 * @return int rowid ou 0
 */
function wiwitbanksyncStripeLinkedAccount($db)
{
	$sql = "SELECT fk_object FROM ".MAIN_DB_PREFIX."bank_account_extrafields WHERE wiwit_ponto_account_id LIKE '".$db->escape(StripeBankApi::ID_PREFIX)."%'";
	$resql = $db->query($sql);
	$obj = $resql ? $db->fetch_object($resql) : null;
	return $obj ? (int) $obj->fk_object : 0;
}

/**
 * Crée le compte comptable de trésorerie s'il manque au plan actif, sur le modèle d'un
 * compte voisin (même type, même parent)
 *
 * @param DoliDB $db
 * @param User   $user
 * @param string $number   Numéro de compte (ex. 5126)
 * @param string $label    Libellé
 * @param string $template Numéro du compte modèle (celui du compte PayPal, à défaut 512…)
 * @return int 1 créé, 0 déjà présent, <0 erreur
 */
function wiwitbanksyncEnsureAccountingAccount($db, $user, $number, $label, $template)
{
	$chart = getDolGlobalInt('CHARTOFACCOUNTS');
	if ($chart <= 0 || $number === '') {
		return 0;
	}
	$resql = $db->query("SELECT pcg_version FROM ".MAIN_DB_PREFIX."accounting_system WHERE rowid = ".((int) $chart));
	$sys = $resql ? $db->fetch_object($resql) : null;
	if (!$sys) {
		return 0;
	}
	$where = " WHERE fk_pcg_version = '".$db->escape($sys->pcg_version)."' AND entity IN (".getEntity('accounting_account').")";
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."accounting_account".$where." AND account_number = '".$db->escape($number)."'");
	if ($resql && $db->num_rows($resql) > 0) {
		return 0;
	}
	$sql = "SELECT pcg_type, account_parent, fk_accounting_category, reconcilable FROM ".MAIN_DB_PREFIX."accounting_account".$where;
	$sql .= " AND (account_number = '".$db->escape($template)."' OR account_number LIKE '512%') AND active = 1";
	$sql .= " ORDER BY (account_number = '".$db->escape($template)."') DESC, account_number DESC";
	$sql .= $db->plimit(1);
	$resql = $db->query($sql);
	$tpl = $resql ? $db->fetch_object($resql) : null;

	require_once DOL_DOCUMENT_ROOT.'/accountancy/class/accountingaccount.class.php';
	$aa = new AccountingAccount($db);
	$aa->fk_pcg_version = $sys->pcg_version;
	$aa->pcg_type = $tpl ? $tpl->pcg_type : '';
	$aa->account_number = $number;
	$aa->account_parent = $tpl ? (int) $tpl->account_parent : 0;
	$aa->account_category = $tpl ? (int) $tpl->fk_accounting_category : 0;
	$aa->label = $label;
	$aa->labelshort = $label;
	$aa->active = 1;
	$aa->reconcilable = $tpl ? (int) $tpl->reconcilable : 0;
	return $aa->create($user) > 0 ? 1 : -1;
}

/*
 * Actions
 */

if ($action === 'save' && $tokenOk) {
	$key = trim(GETPOST('WIWITBANKSYNC_ST_API_KEY', 'none'));
	if ($key !== '' && !preg_match('/^(rk|sk)_(live|test)_[A-Za-z0-9]+$/', $key)) {
		setEventMessages($langs->trans("StKeyInvalid"), null, 'errors');
		header('Location: '.$selfUrl);
		exit;
	}
	if ($key !== '') {
		dolibarr_set_const($db, 'WIWITBANKSYNC_ST_API_KEY', dolEncrypt($key), 'chaine', 0, '', $conf->entity);
		if (strpos($key, 'sk_') === 0) {
			setEventMessages($langs->trans("StSecretKeyWarning"), null, 'warnings');
		}
	}
	$payout = GETPOSTINT('WIWITBANKSYNC_ST_PAYOUT_ACCOUNT');
	if ($payout > 0) {
		dolibarr_set_const($db, 'WIWITBANKSYNC_ST_PAYOUT_ACCOUNT', $payout, 'chaine', 0, '', $conf->entity);
	} else {
		dolibarr_del_const($db, 'WIWITBANKSYNC_ST_PAYOUT_ACCOUNT', $conf->entity);
	}
	setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'test' && $tokenOk) {
	$api = new StripeBankApi($db);
	$result = $api->testConnection();
	if ($result['success']) {
		$balance = $result['data']['balance'] !== '' ? price($result['data']['balance'], 0, $langs, 1, -1, -1, $conf->currency) : '';
		setEventMessages($langs->trans("StConnectionOk", $result['data']['organization'], $balance), null, 'mesgs');
		if (!empty($result['data']['warnings'])) {
			setEventMessages($langs->trans("StMissingPermissions", implode(', ', $result['data']['warnings'])), null, 'warnings');
		}
	} else {
		setEventMessages($result['message'], null, 'errors');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'createaccount' && $tokenOk) {
	$api = new StripeBankApi($db);
	$number = trim(GETPOST('account_number', 'alphanohtml'));
	$ref = trim(GETPOST('ref', 'alphanohtml'));
	if (!$api->isConfigured() || $number === '' || $ref === '' || wiwitbanksyncStripeLinkedAccount($db) > 0) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentities("AccountingAccount")), null, 'errors');
		header('Location: '.$selfUrl);
		exit;
	}
	// Même réglages que le compte PayPal (journal, rapprochement) quand il existe
	$model = null;
	$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."bank_account WHERE entity IN (".getEntity('bank_account').") AND (ref LIKE '%PAYPAL%' OR label LIKE '%PayPal%') AND clos = 0 ORDER BY rowid".$db->plimit(1));
	if ($resql && ($obj = $db->fetch_object($resql))) {
		$model = new Account($db);
		$model->fetch($obj->rowid);
	}

	$db->begin();
	$error = 0;
	$aaResult = wiwitbanksyncEnsureAccountingAccount($db, $user, $number, 'Stripe', $model ? $model->account_number : '512');
	if ($aaResult < 0) {
		$error++;
	}

	$account = new Account($db);
	$account->ref = $ref;
	$account->label = 'Stripe';
	$account->type = Account::TYPE_CURRENT;
	$account->courant = Account::TYPE_CURRENT;
	$account->currency_code = $conf->currency;
	$account->country_id = $mysoc->country_id;
	$account->state_id = $mysoc->state_id;
	$account->account_number = $number;
	$account->fk_accountancy_journal = $model ? (int) $model->fk_accountancy_journal : 0;
	$account->rappro = $model ? (int) $model->rappro : 1;
	$account->date_solde = dol_now();
	$account->solde = 0;
	$account->min_allowed = 0;
	$account->min_desired = 0;
	$account->comment = $langs->transnoentities("StAccountComment");
	if (!$error && $account->create($user) <= 0) {
		$error++;
		setEventMessages($account->error, $account->errors, 'errors');
	}
	if (!$error) {
		$db->commit();
		$result = wiwitbanksyncLinkStripeAccount($db, $account->id, $api->getAccountId(), trim(GETPOST('st_from', 'alphanohtml')));
		setEventMessages($langs->trans($result > 0 ? "StAccountCreated" : "Error", $account->ref), null, $result > 0 ? 'mesgs' : 'errors');
	} else {
		$db->rollback();
		if ($aaResult < 0) {
			setEventMessages($langs->trans("Error").' '.$number, null, 'errors');
		}
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'link' && $tokenOk) {
	$api = new StripeBankApi($db);
	$fkAccount = GETPOSTINT('fk_account');
	$result = $fkAccount > 0 ? wiwitbanksyncLinkStripeAccount($db, $fkAccount, $api->getAccountId(), trim(GETPOST('st_from', 'alphanohtml'))) : -1;
	if ($result > 0) {
		setEventMessages($langs->trans("StAccountLinked"), null, 'mesgs');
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
	$rule->ref = WIWITBANKSYNC_ST_FEE_RULE_REF;
	$rule->label = $langs->transnoentities("StFeeRuleLabel");
	$rule->description = $langs->transnoentities("StFeeRuleDescription");
	$rule->active = 1;
	$rule->priority = 10;
	$rule->condition_label = 'Frais Stripe%';
	$rule->action_type = 'various';
	$rule->action_accounting_code = trim(GETPOST('accounting_code', 'alphanohtml'));
	$rule->action_label = $langs->transnoentities("StFeeRuleLabel");
	$rule->action_auto_execute = 1;
	if ($rule->action_accounting_code === '' || $rule->create($user) < 0) {
		setEventMessages($rule->error ? $rule->error : $langs->trans("ErrorFieldRequired", $langs->transnoentities("AccountingAccount")), $rule->errors, 'errors');
	} else {
		// Frais déjà importés et encore à lettrer : passés en charge tout de suite
		$linkedId = wiwitbanksyncStripeLinkedAccount($db);
		if ($linkedId > 0) {
			$pontoSync = new PontoSync($db);
			$pontoSync->applyRulesToAllPending($linkedId, true);
		}
		setEventMessages($langs->trans("StFeeRuleCreated"), null, 'mesgs');
	}
	header('Location: '.$selfUrl);
	exit;
}

if ($action === 'sync' && $tokenOk) {
	$api = new StripeBankApi($db);
	$fkAccount = wiwitbanksyncStripeLinkedAccount($db);
	if ($fkAccount > 0) {
		$pontoSync = new PontoSync($db);
		$result = $pontoSync->syncAccount($fkAccount, $api->getAccountId(), 'sync_full');
		if ($result['success']) {
			setEventMessages($langs->trans("SyncCompleted", $result['imported'], $result['auto_reconciled']), null, 'mesgs');
		} else {
			setEventMessages($result['error'], null, 'errors');
		}
		if (!empty($api->warnings)) {
			setEventMessages($langs->trans("StMissingPermissions", implode(', ', array_unique($api->warnings))), null, 'warnings');
		}
	}
	header('Location: '.$selfUrl);
	exit;
}

/*
 * View
 */

$api = new StripeBankApi($db);
$configured = $api->isConfigured();
$linkedId = wiwitbanksyncStripeLinkedAccount($db);
$payoutId = StripeBankApi::payoutAccountId($db);

// Comptes bancaires ouverts
$bankAccounts = array();
$sql = "SELECT ba.rowid, ba.ref, ba.label, ba.iban_prefix, bae.wiwit_ponto_account_id FROM ".MAIN_DB_PREFIX."bank_account as ba";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
$sql .= " WHERE ba.clos = 0 AND ba.entity IN (".getEntity('bank_account').") ORDER BY ba.ref";
$resql = $db->query($sql);
while ($resql && ($obj = $db->fetch_object($resql))) {
	$bankAccounts[] = $obj;
}

$page_name = "WiwitBankSyncSetup";
llxHeader('', 'Stripe');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

$head = wiwitbanksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'stripe', $langs->trans($page_name), -1, 'fa-university');

print '<div class="info">'.$langs->trans("StIntro").'</div>';
print '<br>';

// 1. Clé API et compte des versements
print load_fiche_titre('1. '.$langs->trans("StCredentials"), '', '');
print '<form method="POST" action="'.$selfUrl.'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td class="titlefieldmiddle">'.$langs->trans("Parameter").'</td><td>'.$langs->trans("Value").'</td></tr>';
print '<tr class="oddeven"><td class="fieldrequired">'.$langs->trans("StApiKey").'</td>';
print '<td><input type="password" name="WIWITBANKSYNC_ST_API_KEY" class="minwidth500" autocomplete="new-password" value="" placeholder="'.dol_escape_htmltag($configured ? $langs->trans("PpSecretKept") : 'rk_live_…').'">';
if ($configured) {
	print ' <span class="badge badge-status4">'.dol_escape_htmltag($api->getMode()).'</span>';
}
print '<div class="opacitymedium small">'.$langs->trans("StApiKeyHelp").'</div></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans("StPayoutAccount").'</td><td>';
print '<select name="WIWITBANKSYNC_ST_PAYOUT_ACCOUNT" class="minwidth200"><option value="0">'.dol_escape_htmltag($langs->trans("StPayoutAuto")).'</option>';
foreach ($bankAccounts as $obj) {
	if (empty($obj->iban_prefix)) {
		continue;
	}
	$selected = ((int) $obj->rowid === getDolGlobalInt('WIWITBANKSYNC_ST_PAYOUT_ACCOUNT'));
	print '<option value="'.((int) $obj->rowid).'"'.($selected ? ' selected' : '').'>'.dol_escape_htmltag($obj->ref.' - '.$obj->label).'</option>';
}
print '</select>';
if ($payoutId > 0 && !getDolGlobalInt('WIWITBANKSYNC_ST_PAYOUT_ACCOUNT')) {
	foreach ($bankAccounts as $obj) {
		if ((int) $obj->rowid === $payoutId) {
			print ' <span class="opacitymedium">'.$langs->trans("StPayoutAutoIs", dol_escape_htmltag($obj->ref)).'</span>';
		}
	}
}
print '<div class="opacitymedium small">'.$langs->trans("StPayoutHelp").'</div></td></tr>';
print '</table>';
print '<div class="center"><input type="submit" class="button button-save" value="'.$langs->trans("Save").'"></div>';
print '</form>';

if ($configured) {
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$selfUrl.'?action=test&token='.newToken().'">'.$langs->trans("TestConnection").'</a>';
	print '</div>';
}

// 2. Compte Dolibarr
print load_fiche_titre('2. '.$langs->trans("StAccount"), '', '');
if (!$configured) {
	print '<div class="opacitymedium">'.dol_escape_htmltag($api->error).'</div>';
} else {
	$balance = getDolGlobalString('WIWITBANKSYNC_ST_BALANCE');
	$from = getDolGlobalString('WIWITBANKSYNC_ST_FROM');
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>Stripe</td><td class="right">'.$langs->trans("Balance").'</td>';
	print '<td>'.$langs->trans("DolibarrAccount").'</td><td>'.$langs->trans("EbResumeFrom").'</td><td class="right"></td></tr>';
	print '<tr class="oddeven">';
	print '<td>'.dol_escape_htmltag($api->getAccountId()).'</td>';
	print '<td class="right nowraponall">'.($balance !== '' ? price($balance, 0, $langs, 1, -1, -1, $conf->currency) : '').'</td>';
	if ($linkedId > 0) {
		$account = new Account($db);
		$account->fetch($linkedId);
		$account->fetch_optionals();
		print '<td>'.$account->getNomUrl(1);
		$err = isset($account->array_options['options_wiwit_ponto_last_sync_error']) ? $account->array_options['options_wiwit_ponto_last_sync_error'] : '';
		if (!empty($err)) {
			print ' <span class="badge badge-status8" title="'.dol_escape_htmltag($err).'">'.$langs->trans("Error").'</span>';
		}
		$linkedTo = isset($account->array_options['options_wiwit_ponto_account_id']) ? (string) $account->array_options['options_wiwit_ponto_account_id'] : '';
		if ($linkedTo !== $api->getAccountId()) {
			print ' <span class="badge badge-status8">'.dol_escape_htmltag($linkedTo).'</span>';
		}
		print '</td>';
		print '<td>'.($from !== '' ? dol_print_date(dol_stringtotime($from), 'day') : '<span class="opacitymedium">'.$langs->trans("StAllHistory").'</span>').'</td>';
		print '<td class="right"><a class="butActionDelete smallpaddingimp" href="'.$selfUrl.'?action=unlink&fk_account='.$linkedId.'&token='.newToken().'">'.$langs->trans("Unlink").'</a></td>';
	} else {
		print '<td colspan="3">';
		// Créer le compte STRIPE (cas normal), ou lier un compte existant
		print '<form method="POST" action="'.$selfUrl.'">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="createaccount">';
		print $langs->trans("Ref").' <input type="text" name="ref" size="8" value="STRIPE"> ';
		print $langs->trans("AccountingAccount").' <input type="text" name="account_number" size="8" value="5126"> ';
		print $langs->trans("PpFromDate").' <input type="date" name="st_from" value=""> ';
		print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("StCreateAccount").'">';
		print '<div class="opacitymedium small">'.$langs->trans("StCreateAccountHelp").'</div>';
		print '</form>';
		$free = array();
		foreach ($bankAccounts as $obj) {
			if ((string) $obj->wiwit_ponto_account_id === '') {
				$free[] = $obj;
			}
		}
		if (!empty($free)) {
			print '<br><form method="POST" action="'.$selfUrl.'">';
			print '<input type="hidden" name="token" value="'.newToken().'">';
			print '<input type="hidden" name="action" value="link">';
			print $langs->trans("StOrLinkExisting").' <select name="fk_account" class="minwidth150"><option value="0"></option>';
			foreach ($free as $obj) {
				$selected = (stripos($obj->ref.' '.$obj->label, 'stripe') !== false);
				print '<option value="'.((int) $obj->rowid).'"'.($selected ? ' selected' : '').'>'.dol_escape_htmltag($obj->ref.' - '.$obj->label).'</option>';
			}
			print '</select> ';
			print $langs->trans("PpFromDate").' <input type="date" name="st_from" value=""> ';
			print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("LinkAccount").'">';
			print '</form>';
		}
		print '</td>';
	}
	print '</tr>';
	print '</table>';
}

// 3. Frais Stripe
print '<br>';
print load_fiche_titre('3. '.$langs->trans("StFees"), '', '');
print '<div class="opacitymedium">'.$langs->trans("StFeesHelp").'</div>';
$feeRule = new BanksyncRule($db);
if ($feeRule->fetch(0, WIWITBANKSYNC_ST_FEE_RULE_REF) > 0) {
	print '<div>'.$langs->trans("PpFeeRuleExists").' '.$feeRule->getNomUrl(1).' ('.dol_escape_htmltag($feeRule->action_accounting_code).')</div>';
} else {
	print '<form method="POST" action="'.$selfUrl.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="feerule">';
	print $langs->trans("AccountingAccount").' <input type="text" name="accounting_code" size="10" value="6278"> ';
	print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("PpCreateFeeRule").'">';
	print '</form>';
}

if ($linkedId > 0) {
	print '<div class="tabsAction">';
	print '<a class="butAction" href="'.$selfUrl.'?action=sync&token='.newToken().'">'.$langs->trans("StSyncNow").'</a>';
	print '<a class="butAction" href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'?accountid='.$linkedId.'">'.$langs->trans("TransactionsToReconcile").'</a>';
	print '</div>';
}

print dol_get_fiche_end();

llxFooter();
$db->close();
