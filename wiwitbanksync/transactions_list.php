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
 * \file       transactions_list.php
 * \ingroup    wiwitbanksync
 * \brief      List of transactions to reconcile (from staging table)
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
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formother.class.php';
dol_include_once('/wiwitbanksync/class/pontosync.class.php');
dol_include_once('/wiwitbanksync/class/banksync_rule.class.php');

// Translations
$langs->loadLangs(array("banks", "wiwitbanksync@wiwitbanksync"));

// Security check
$result = restrictedArea($user, 'wiwitbanksync', 0, '', '', '', '');

// Parameters
$action = GETPOST('action', 'aZ09');
$massaction = GETPOST('massaction', 'alpha');
$accountid = GETPOST('accountid', 'int');
$status_filter = GETPOST('status_filter', 'alpha');
// Validate status_filter against whitelist
$allowed_status_filters = array('pending', 'all_pending', 'reconciled', 'ignored', 'all', '');
if (!in_array($status_filter, $allowed_status_filters)) {
	$status_filter = 'pending';
}
$search_label = GETPOST('search_label', 'alpha');
$search_amount_min = GETPOST('search_amount_min', 'alpha');
$search_amount_max = GETPOST('search_amount_max', 'alpha');
// Sanitize amount inputs
if ($search_amount_min !== '' && !is_numeric($search_amount_min)) {
	$search_amount_min = '';
}
if ($search_amount_max !== '' && !is_numeric($search_amount_max)) {
	$search_amount_max = '';
}
$toselect = GETPOST('toselect', 'array');

$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page = GETPOSTISSET('pageplusone') ? (GETPOST('pageplusone') - 1) : GETPOST("page", 'int');
if (empty($page) || $page < 0) {
	$page = 0;
}
$limit = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : $conf->liste_limit;
if (empty($limit) || $limit < 0) {
	$limit = 20;
}
$offset = $limit * $page;

if (!$sortfield) {
	$sortfield = 't.dateo';
}
if (!$sortorder) {
	$sortorder = 'DESC';
}
// Validate sort field against whitelist
$allowed_sortfields = array('t.dateo', 't.datev', 't.amount', 't.label', 't.counterpart_name', 't.status', 't.rowid', 'ba.ref', 'ba.label');
if (!in_array($sortfield, $allowed_sortfields)) {
	$sortfield = 't.dateo';
}
if (!in_array(strtoupper($sortorder), array('ASC', 'DESC'))) {
	$sortorder = 'DESC';
}

$arrayofselected = is_array($toselect) ? $toselect : array();

// Initialize
$pontoSync = new PontoSync($db);
$form = new Form($db);
$formother = new FormOther($db);

/*
 * Permission flags
 */
$canReconcile = $user->hasRight('wiwitbanksync', 'reconcile');
$canDelete = $user->hasRight('wiwitbanksync', 'delete');

/*
 * Actions
 */

// Ignore single transaction (after Dolibarr modale confirmation)
if ($action == 'confirm_ignore' && GETPOST('confirm', 'alpha') == 'yes' && !empty(GETPOST('id', 'int')) && $canDelete && GETPOST('token', 'alpha') == newToken()) {
	$transid = GETPOST('id', 'int');
	$result = $pontoSync->ignoreTransaction($transid);

	if ($result > 0) {
		setEventMessages($langs->trans("TransactionIgnored"), null, 'mesgs');
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid."&status_filter=".$status_filter);
	exit;
}

// Mass action - ignore selected
if ($massaction == 'ignore' && is_array($toselect) && count($toselect) > 0 && $canDelete) {
	$count = 0;
	foreach ($toselect as $transid) {
		if ($pontoSync->ignoreTransaction($transid) > 0) {
			$count++;
		}
	}
	setEventMessages($langs->trans("TransactionsIgnored", $count), null, 'mesgs');
	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid);
	exit;
}

// Apply rules to all pending
if ($action == 'applyrules' && $canReconcile && GETPOST('token', 'alpha') == newToken()) {
	$auto_execute = GETPOST('auto_execute', 'int');
	$results = $pontoSync->applyRulesToAllPending($accountid, $auto_execute ? true : false);

	setEventMessages($langs->trans("RulesApplied", $results['matched'], $results['executed']), null, 'mesgs');
	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid);
	exit;
}

// Accept suggestion - reconcile with suggested invoice
if ($action == 'accept_suggestion' && !empty(GETPOST('id', 'int')) && $canReconcile && GETPOST('token', 'alpha') == newToken()) {
	$transid = GETPOST('id', 'int');
	$trans = $pontoSync->getTransaction($transid);

	if ($trans && !empty($trans['suggested_match_type']) && !empty($trans['suggested_match_id'])) {
		$match_type = $trans['suggested_match_type'];
		$match_id = $trans['suggested_match_id'];

		// Determine type (customer or supplier)
		if ($match_type == 'customer_invoice') {
			$result = $pontoSync->reconcileWithInvoice($transid, $match_id, 'customer');
		} elseif ($match_type == 'supplier_invoice') {
			$result = $pontoSync->reconcileWithInvoice($transid, $match_id, 'supplier');
		} elseif ($match_type == 'order') {
			$result = $pontoSync->reconcileWithOrder($transid, $match_id);
		} elseif ($match_type == 'propal') {
			$result = $pontoSync->reconcileWithPropal($transid, $match_id);
		} elseif ($match_type == 'various' || $match_type == 'ignore') {
			// Rule-based suggestion: match_id is the rule ID
			$ruleObj = new BanksyncRule($db);
			if ($ruleObj->fetch($match_id) > 0) {
				$result = $pontoSync->executeRuleAction($transid, $ruleObj);
			} else {
				$result = -1;
				$pontoSync->error = 'Rule not found: '.$match_id;
			}
		} elseif ($match_type == 'internal_transfer') {
			// Both sides in staging: match_id is the other staging transaction rowid
			$trans_current = $pontoSync->getTransaction($transid);
			if ($trans_current && $trans_current['amount'] < 0) {
				$result = $pontoSync->createInternalTransfer($transid, $match_id);
			} else {
				$result = $pontoSync->createInternalTransfer($match_id, $transid);
			}
		} elseif ($match_type == 'internal_transfer_single') {
			// Only one side in staging: match_id is the other bank account ID
			$result = $pontoSync->createSingleSideTransfer($transid, $match_id);
		} else {
			$result = -1;
			$pontoSync->error = 'Unknown match type: '.$match_type;
		}

		if ($result > 0) {
			setEventMessages($langs->trans("SuggestionAccepted"), null, 'mesgs');
		} else {
			setEventMessages($pontoSync->error, null, 'errors');
		}
	} else {
		setEventMessages($langs->trans("NoSuggestion"), null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid);
	exit;
}

// Un-ignore - move a transaction back from 'ignored' state to 'pending' (after Dolibarr modale confirmation)
if ($action == 'confirm_unignore' && GETPOST('confirm', 'alpha') == 'yes' && !empty(GETPOST('id', 'int')) && $canDelete && GETPOST('token', 'alpha') == newToken()) {
	$transid = GETPOST('id', 'int');
	$result = $pontoSync->unignoreTransaction($transid);

	if ($result > 0) {
		setEventMessages($langs->trans("TransactionUnignored"), null, 'mesgs');
	} elseif ($result == 0) {
		// Not in ignored state (already pending) - treat as success
		setEventMessages($langs->trans("TransactionUnignored"), null, 'mesgs');
	} else {
		$err = $pontoSync->error;
		if (empty($err)) {
			$err = $langs->trans("UnignoreFailed");
		}
		setEventMessages($err, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid."&status_filter=".$status_filter);
	exit;
}

// Unreconcile (délettrer) - revert a reconciled transaction back to pending (after Dolibarr modale confirmation)
if ($action == 'confirm_unreconcile' && GETPOST('confirm', 'alpha') == 'yes' && !empty(GETPOST('id', 'int')) && $canReconcile && GETPOST('token', 'alpha') == newToken()) {
	$transid = GETPOST('id', 'int');
	$force = GETPOST('force', 'int') ? true : false;
	$result = $pontoSync->unreconcileTransaction($transid, $force);

	if ($result > 0) {
		setEventMessages($langs->trans("UnreconcileDone"), null, 'mesgs');
	} else {
		$err = $pontoSync->error;
		if (empty($err)) {
			$err = $langs->trans("UnreconcileFailed");
		}
		setEventMessages($err, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid."&status_filter=".$status_filter);
	exit;
}

// Re-detect suggestions for all pending transactions without a match
if ($action == 'redetect' && $canReconcile && GETPOST('token', 'alpha') == newToken()) {
	$pontoSync->autoReconcilePendingTransactions($accountid);
	setEventMessages($langs->trans("MatchDetectionDone"), null, 'mesgs');
	header("Location: ".$_SERVER['PHP_SELF']."?accountid=".$accountid."&status_filter=".$status_filter."&token=".newToken());
	exit;
}

/*
 * View
 */

$title = $langs->trans("TransactionsToReconcile");
llxHeader('', $title);

print load_fiche_titre($title, '', 'fa-university');

// Dolibarr-style confirmation modale (replaces native JS confirm())
// Triggered when user clicks "Ignore", "Unignore" or "Unreconcile" buttons on a row
if (in_array($action, array('ignore', 'unignore', 'unreconcile')) && GETPOST('id', 'int') > 0) {
	$confirm_id = GETPOST('id', 'int');
	$confirm_trans = $pontoSync->getTransaction($confirm_id);
	if ($confirm_trans) {
		// Build a contextual sub-title for the modal (date | label | amount)
		$confirm_subtitle = dol_print_date($confirm_trans['dateo'], 'day').
			' — '.dol_trunc($confirm_trans['label'], 60).
			' — '.price($confirm_trans['amount']);

		if ($action == 'ignore') {
			$confirm_title = $langs->trans("IgnoreTransaction");
			$confirm_text = $langs->trans("ConfirmIgnore").'<br><br><em>'.dol_escape_htmltag($confirm_subtitle).'</em>';
			$confirm_action = 'confirm_ignore';
		} elseif ($action == 'unignore') {
			$confirm_title = $langs->trans("UnignoreTransaction");
			$confirm_text = $langs->trans("ConfirmUnignore").'<br><br><em>'.dol_escape_htmltag($confirm_subtitle).'</em>';
			$confirm_action = 'confirm_unignore';
		} else {
			$confirm_title = $langs->trans("Unreconcile");
			// Stronger warning for internal transfers
			if (!empty($confirm_trans['reconcile_type']) && $confirm_trans['reconcile_type'] === 'internal_transfer') {
				$confirm_text = $langs->trans("ConfirmUnreconcileTransfer");
			} else {
				$confirm_text = $langs->trans("ConfirmUnreconcile");
			}
			$confirm_text .= '<br><br><em>'.dol_escape_htmltag($confirm_subtitle).'</em>';
			$confirm_action = 'confirm_unreconcile';
		}

		print $form->formconfirm(
			$_SERVER['PHP_SELF'].'?id='.$confirm_id.'&accountid='.$accountid.'&status_filter='.$status_filter,
			$confirm_title,
			$confirm_text,
			$confirm_action,
			'',
			'',
			1   // Use modal (1 = AJAX/jQueryUI dialog Dolibarr style)
		);
	}
}

// Build SQL query - Now using staging table
$sql = "SELECT t.rowid, t.ponto_id, t.dateo, t.datev, t.label, t.amount, t.fk_account,";
$sql .= " t.counterpart_name, t.counterpart_iban, t.remittance_info, t.remittance_type,";
$sql .= " t.status, t.reconcile_type, t.date_import,";
$sql .= " t.suggested_match_type, t.suggested_match_id, t.suggested_match_info,";
$sql .= " ba.ref as account_ref, ba.label as account_label";
$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON t.fk_account = ba.rowid";
$sql .= " WHERE t.entity = ".$conf->entity;

// Filters
if ($accountid > 0) {
	$sql .= " AND t.fk_account = ".((int) $accountid);
}

if ($status_filter == 'pending' || empty($status_filter) || $status_filter == 'all_pending') {
	$sql .= " AND t.status = 'pending'";
} elseif ($status_filter == 'reconciled') {
	$sql .= " AND t.status = 'reconciled'";
} elseif ($status_filter == 'ignored') {
	$sql .= " AND t.status = 'ignored'";
} elseif ($status_filter == 'all') {
	// No filter, show all
}

if (!empty($search_label)) {
	$sql .= natural_search(array('t.label', 't.counterpart_name', 't.remittance_info'), $search_label);
}

if (!empty($search_amount_min)) {
	$sql .= " AND t.amount >= ".((float) $search_amount_min);
}

if (!empty($search_amount_max)) {
	$sql .= " AND t.amount <= ".((float) $search_amount_max);
}

// Count total
$sqlcount = preg_replace('/^SELECT .* FROM/', 'SELECT COUNT(*) as total FROM', $sql);
$sqlcount = preg_replace('/ORDER BY.*$/', '', $sqlcount);
$resqlcount = $db->query($sqlcount);
$objcount = $db->fetch_object($resqlcount);
$nbtotalofrecords = $objcount ? $objcount->total : 0;
if ($resqlcount) {
	$db->free($resqlcount);
}

// Add order and limit
$sql .= $db->order($sortfield, $sortorder);
$sql .= $db->plimit($limit + 1, $offset);

// Filters form
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" name="search_form">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';

print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';

// Filter row
print '<tr class="liste_titre_filter">';

// Checkbox column
print '<td class="liste_titre center maxwidthsearch">';
$searchpicto = $form->showFilterAndCheckAddButtons(0);
print $searchpicto;
print '</td>';

// Account filter
print '<td class="liste_titre">';
$sql_accounts = "SELECT ba.rowid, ba.ref, ba.label FROM ".MAIN_DB_PREFIX."bank_account as ba";
$sql_accounts .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
$sql_accounts .= " WHERE bae.wiwit_ponto_account_id IS NOT NULL AND bae.wiwit_ponto_account_id != ''";
$sql_accounts .= " AND ba.entity IN (".getEntity('bank_account').")";
$resql_accounts = $db->query($sql_accounts);
$accounts = array();
while ($obj = $db->fetch_object($resql_accounts)) {
	$accounts[$obj->rowid] = $obj->ref.' - '.$obj->label;
}
print $form->selectarray('accountid', $accounts, $accountid, 1, 0, 0, '', 0, 0, 0, '', 'minwidth200');
print '</td>';

// Date filter (empty for now)
print '<td class="liste_titre"></td>';

// Label filter
print '<td class="liste_titre">';
print '<input type="text" class="flat maxwidth150" name="search_label" value="'.dol_escape_htmltag($search_label).'">';
print '</td>';

// Counterpart (empty for now)
print '<td class="liste_titre"></td>';

// Amount filter
print '<td class="liste_titre right">';
print '<input type="text" class="flat maxwidth50" name="search_amount_min" placeholder="Min" value="'.dol_escape_htmltag($search_amount_min).'">';
print ' - ';
print '<input type="text" class="flat maxwidth50" name="search_amount_max" placeholder="Max" value="'.dol_escape_htmltag($search_amount_max).'">';
print '</td>';

// Suggestion filter (empty)
print '<td class="liste_titre"></td>';

// Status filter
print '<td class="liste_titre center">';
$status_options = array(
	'pending' => $langs->trans("Pending"),
	'reconciled' => $langs->trans("Reconciled"),
	'ignored' => $langs->trans("Ignored"),
	'all' => $langs->trans("All"),
);
print $form->selectarray('status_filter', $status_options, $status_filter ? $status_filter : 'pending', 0, 0, 0, '', 0, 0, 0, '', 'minwidth100');
print '</td>';

// Actions
print '<td class="liste_titre center">';
print '<input type="submit" class="button" value="'.$langs->trans("Search").'">';
print '</td>';

print '</tr>';

// Header row
print '<tr class="liste_titre">';
print '<td class="center maxwidthsearch"><input type="checkbox" id="checkallbox" onclick="$(\'input[name=\\\'toselect[]\\\']\').prop(\'checked\', this.checked);"></td>';
print_liste_field_titre("BankAccount", $_SERVER['PHP_SELF'], "ba.ref", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Date", $_SERVER['PHP_SELF'], "t.dateo", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Label", $_SERVER['PHP_SELF'], "t.label", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Counterpart", $_SERVER['PHP_SELF'], "t.counterpart_name", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Amount", $_SERVER['PHP_SELF'], "t.amount", "", "", 'class="right"', $sortfield, $sortorder);
print_liste_field_titre("SuggestedMatch", $_SERVER['PHP_SELF'], "", "", "", 'class="center"', $sortfield, $sortorder);
print_liste_field_titre("Status", $_SERVER['PHP_SELF'], "t.status", "", "", 'class="center"', $sortfield, $sortorder);
print_liste_field_titre("Actions", $_SERVER['PHP_SELF'], "", "", "", 'class="center"', $sortfield, $sortorder);
print '</tr>';

$resql = $db->query($sql);
if ($resql) {
	$num = $db->num_rows($resql);
	$i = 0;

	if ($num == 0) {
		print '<tr class="oddeven"><td colspan="9" class="opacitymedium">'.$langs->trans("NoTransactionsToReconcile").'</td></tr>';
	}

	while ($i < min($num, $limit)) {
		$obj = $db->fetch_object($resql);

		print '<tr class="oddeven">';

		// Checkbox
		print '<td class="center">';
		if ($obj->status == 'pending') {
			print '<input type="checkbox" name="toselect[]" value="'.$obj->rowid.'"'.(!empty($arrayofselected) && in_array($obj->rowid, $arrayofselected) ? ' checked' : '').'>';
		}
		print '</td>';

		// Bank account - use cache to avoid fetching the same account for each row
		print '<td>';
		static $accountCache = array();
		if (!isset($accountCache[$obj->fk_account])) {
			$accountCache[$obj->fk_account] = new Account($db);
			$accountCache[$obj->fk_account]->fetch($obj->fk_account);
		}
		print $accountCache[$obj->fk_account]->getNomUrl(1);
		print '</td>';

		// Date
		print '<td>'.dol_print_date($db->jdate($obj->dateo), 'day').'</td>';

		// Label
		print '<td>';
		print '<span title="'.dol_escape_htmltag($obj->label).'">'.dol_trunc(dol_escape_htmltag($obj->label), 50).'</span>';
		if (!empty($obj->remittance_info) && $obj->remittance_info != $obj->label) {
			print '<br><small class="opacitymedium">'.dol_trunc(dol_escape_htmltag($obj->remittance_info), 60).'</small>';
		}
		print '</td>';

		// Counterpart
		print '<td>';
		if (!empty($obj->counterpart_name)) {
			print dol_escape_htmltag($obj->counterpart_name);
			if (!empty($obj->counterpart_iban)) {
				print '<br><small class="opacitymedium">'.dol_escape_htmltag($obj->counterpart_iban).'</small>';
			}
		}
		print '</td>';

		// Amount
		print '<td class="right nowrap">';
		if ($obj->amount > 0) {
			print '<span class="amount" style="color: green;">+'.price($obj->amount).'</span>';
		} else {
			print '<span class="amount" style="color: red;">'.price($obj->amount).'</span>';
		}
		print '</td>';

		// Suggestion
		print '<td class="center nowrap">';
		if ($obj->status == 'pending' && !empty($obj->suggested_match_type) && !empty($obj->suggested_match_id)) {
			// Display suggested document
			if ($obj->suggested_match_type == 'customer_invoice') {
				$invoice = new Facture($db);
				if ($invoice->fetch($obj->suggested_match_id) > 0) {
					print $invoice->getNomUrl(1);
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'supplier_invoice') {
				$invoice = new FactureFournisseur($db);
				if ($invoice->fetch($obj->suggested_match_id) > 0) {
					print $invoice->getNomUrl(1);
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'order') {
				$order = new Commande($db);
				if ($order->fetch($obj->suggested_match_id) > 0) {
					print $order->getNomUrl(1);
					print ' <span class="opacitymedium small">('.$langs->trans("Order").')</span>';
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'propal') {
				$propal = new Propal($db);
				if ($propal->fetch($obj->suggested_match_id) > 0) {
					print $propal->getNomUrl(1);
					print ' <span class="opacitymedium small">('.$langs->trans("Proposal").')</span>';
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'various') {
				$ruleObj = new BanksyncRule($db);
				if ($ruleObj->fetch($obj->suggested_match_id) > 0) {
					print '<span class="fas fa-cogs"></span> ';
					print $ruleObj->getNomUrl(1);
					print ' <span class="opacitymedium small">('.$langs->trans("VariousPayment").')</span>';
					if (!empty($ruleObj->action_accounting_code)) {
						print '<br><span class="opacitymedium small">'.$langs->trans("AccountingCode").': '.$ruleObj->action_accounting_code.'</span>';
					}
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'ignore') {
				$ruleObj = new BanksyncRule($db);
				if ($ruleObj->fetch($obj->suggested_match_id) > 0) {
					print '<span class="fas fa-ban"></span> ';
					print $ruleObj->getNomUrl(1);
					print ' <span class="opacitymedium small">('.$langs->trans("IgnoreTransaction").')</span>';
					print '<br>';
				}
			} elseif ($obj->suggested_match_type == 'internal_transfer' || $obj->suggested_match_type == 'internal_transfer_single') {
				$otherAccount = new Account($db);
				$fetchId = ($obj->suggested_match_type == 'internal_transfer_single') ? $obj->suggested_match_id : 0;
				if ($obj->suggested_match_type == 'internal_transfer') {
					// suggested_match_id is the other staging transaction rowid - get its bank account
					$otherTrans = $pontoSync->getTransaction($obj->suggested_match_id);
					if ($otherTrans) {
						$fetchId = $otherTrans['fk_account'];
					}
				}
				if ($fetchId > 0 && $otherAccount->fetch($fetchId) > 0) {
					print '<span class="fas fa-exchange-alt"></span> ';
					print $langs->trans("InternalTransfer");
					print ' <span class="opacitymedium small">→ '.$otherAccount->ref.' - '.dol_escape_htmltag($otherAccount->label).'</span>';
					print '<br>';
				}
			}

			// Display match method badge
			$match_info = $obj->suggested_match_info;
			if ($match_info == 'ogm') {
				print '<span class="badge badge-status4" title="'.$langs->trans("MatchByOGM").'">OGM</span> ';
			} elseif ($match_info == 'ref' || $match_info == 'reference') {
				print '<span class="badge badge-status5" title="'.$langs->trans("InvoiceReference").'">REF</span> ';
			} elseif ($match_info == 'reference_truncated') {
				print '<span class="badge badge-status5" title="'.$langs->trans("MatchByReferenceTruncated").'">REF~</span> ';
			} elseif ($match_info == 'iban_amount') {
				print '<span class="badge badge-status3" title="'.$langs->trans("MatchByIBANAmount").'">IBAN</span> ';
			} elseif ($match_info == 'creditor_amount') {
				print '<span class="badge badge-status3" title="'.$langs->trans("MatchByCreditorAmount").'">SEPA</span> ';
			} elseif ($match_info == 'name_amount') {
				print '<span class="badge badge-status3" title="'.$langs->trans("MatchByNameAmount").'">NOM</span> ';
			} elseif ($match_info == 'rule') {
				print '<span class="badge badge-status1" title="'.$langs->trans("MatchByRule").'">RULE</span> ';
			}

			// Accept button - only if user can reconcile
			if ($canReconcile) {
				print '<a href="'.$_SERVER['PHP_SELF'].'?action=accept_suggestion&id='.$obj->rowid.'&accountid='.$accountid.'&token='.newToken().'" class="button buttongen small reposition">';
				print '<span class="fas fa-check"></span> '.$langs->trans("AcceptSuggestion");
				print '</a>';
			} else {
				print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
			}
		} else {
			print '<span class="opacitymedium">-</span>';
		}
		print '</td>';

		// Status
		print '<td class="center">';
		$status = $obj->status;
		if ($status == 'pending') {
			print '<span class="badge badge-status1">'.$langs->trans("Pending").'</span>';
		} elseif ($status == 'reconciled') {
			$type_label = '';
			if ($obj->reconcile_type == 'customer') {
				$type_label = ' ('.$langs->trans("CustomerPayment").')';
			} elseif ($obj->reconcile_type == 'supplier') {
				$type_label = ' ('.$langs->trans("SupplierPayment").')';
			} elseif ($obj->reconcile_type == 'various') {
				$type_label = ' (OD)';
			} elseif ($obj->reconcile_type == 'bank_line') {
				$type_label = ' ('.$langs->trans("ReconciledExistingBankLine").')';
			}
			print '<span class="badge badge-status4">'.$langs->trans("Reconciled").$type_label.'</span>';
		} elseif ($status == 'ignored') {
			print '<span class="badge badge-status8">'.$langs->trans("Ignored").'</span>';
		}
		print '</td>';

		// Actions
		print '<td class="center nowrap">';
		if ($status == 'pending') {
			if ($canReconcile) {
				print '<a href="'.dol_buildpath('/wiwitbanksync/transaction_match.php', 1).'?id='.$obj->rowid.'" class="button buttongen reposition">';
				print $langs->trans("Reconcile");
				print '</a>';
				print ' ';
			}
			if ($canDelete) {
				print '<a href="'.$_SERVER['PHP_SELF'].'?action=ignore&id='.$obj->rowid.'&accountid='.$accountid.'&status_filter='.$status_filter.'&token='.newToken().'" class="button buttongen reposition" title="'.dol_escape_htmltag($langs->trans("IgnoreTransactionHelp")).'">';
				print $langs->trans("Ignore");
				print '</a>';
			}
			if (!$canReconcile && !$canDelete) {
				print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
			}
		} elseif ($status == 'reconciled') {
			// Unreconcile button (délettrer) - revert payment & put transaction back to pending
			if ($canReconcile) {
				print '<a href="'.$_SERVER['PHP_SELF'].'?action=unreconcile&id='.$obj->rowid.'&accountid='.$accountid.'&status_filter='.$status_filter.'&token='.newToken().'" class="button buttongen reposition" title="'.dol_escape_htmltag($langs->trans("UnreconcileHelp")).'">';
				print '<span class="fas fa-undo"></span> '.$langs->trans("Unreconcile");
				print '</a>';
			} else {
				print '<span class="opacitymedium">'.$langs->trans("Processed").'</span>';
			}
		} elseif ($status == 'ignored') {
			// Restore button - move ignored transaction back to pending state
			if ($canDelete) {
				print '<a href="'.$_SERVER['PHP_SELF'].'?action=unignore&id='.$obj->rowid.'&accountid='.$accountid.'&status_filter='.$status_filter.'&token='.newToken().'" class="button buttongen reposition" title="'.dol_escape_htmltag($langs->trans("UnignoreHelp")).'">';
				print '<span class="fas fa-undo"></span> '.$langs->trans("Unignore");
				print '</a>';
			} else {
				print '<span class="opacitymedium">'.$langs->trans("Ignored").'</span>';
			}
		} else {
			// Other unknown status
			print '<span class="opacitymedium">'.$langs->trans("Processed").'</span>';
		}
		print '</td>';

		print '</tr>';

		$i++;
	}

	$db->free($resql);
} else {
	dol_print_error($db);
}

print '</table>';
print '</div>';

// Mass action buttons
if ($nbtotalofrecords > 0) {
	print '<div class="tabsAction">';
	print '<input type="hidden" name="massaction" value="">';
	if ($canDelete) {
		print '<a class="butAction" href="#" onclick="document.search_form.massaction.value=\'ignore\'; document.search_form.submit(); return false;">'.$langs->trans("IgnoreSelected").'</a>';
	}
	if ($canReconcile) {
		print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=redetect&accountid='.$accountid.'&status_filter='.$status_filter.'&token='.newToken().'">'.$langs->trans("RedetectMatches").'</a>';
		print '<a class="butAction" href="'.$_SERVER['PHP_SELF'].'?action=applyrules&accountid='.$accountid.'&auto_execute=1&token='.newToken().'">'.$langs->trans("ApplyRules").'</a>';
		print '<a class="butAction" href="'.dol_buildpath('/wiwitbanksync/internal_transfers.php', 1).'">'.$langs->trans("DetectInternalTransfers").'</a>';
	}
	print '</div>';
}

print '</form>';

// Pagination
print_barre_liste('', $page, $_SERVER['PHP_SELF'], '&accountid='.$accountid.'&status_filter='.$status_filter.'&search_label='.urlencode($search_label).'&search_amount_min='.urlencode($search_amount_min).'&search_amount_max='.urlencode($search_amount_max), $sortfield, $sortorder, '', $num, $nbtotalofrecords, '', 0, '', '', $limit);

// End of page
llxFooter();
$db->close();
