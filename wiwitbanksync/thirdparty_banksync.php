<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       thirdparty_banksync.php
 * \ingroup    wiwitbanksync
 * \brief      BankSync matching tab on third-party card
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
if (!$res) {
	die("Include of main fails");
}

global $langs, $user, $db, $conf;

require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

$langs->loadLangs(array("companies", "wiwitbanksync@wiwitbanksync"));

$socid = GETPOSTINT('socid');
if (!empty($user->socid)) {
	$socid = $user->socid;
}

// Security check
$result = restrictedArea($user, 'societe', $socid, '');

if (!$user->hasRight('wiwitbanksync', 'read')) {
	accessforbidden();
}

$societe = new Societe($db);
if ($socid > 0) {
	$societe->fetch($socid);
}
if (empty($societe->id)) {
	accessforbidden('', 0, 1);
}

$form = new Form($db);

$action = GETPOST('action', 'aZ09');

$table_match = MAIN_DB_PREFIX.'wiwitbanksync_thirdparty_match';

// Auto-add missing columns (avoid need to reactivate module)
$res_chk = $db->query("SHOW COLUMNS FROM ".$table_match." LIKE 'auto_reconcile'");
if ($res_chk && $db->num_rows($res_chk) == 0) {
	$db->query("ALTER TABLE ".$table_match." ADD COLUMN auto_reconcile TINYINT DEFAULT 0 AFTER active");
}

/*
 * Actions
 */

if ($action == 'add' && $user->hasRight('wiwitbanksync', 'configure')) {
	$match_type = GETPOST('match_type', 'aZ09');
	$match_value = trim(GETPOST('match_value', 'alphanohtml'));

	if (empty($match_type) || empty($match_value)) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesaliases("MatchValue")), null, 'errors');
	} else {
		// Sanitize IBAN: uppercase, remove spaces
		if ($match_type == 'iban') {
			$match_value = strtoupper(preg_replace('/\s+/', '', $match_value));
		}

		// Check for duplicates
		$sql_dup = "SELECT rowid FROM ".$table_match;
		$sql_dup .= " WHERE fk_soc = ".((int) $socid);
		$sql_dup .= " AND match_type = '".$db->escape($match_type)."'";
		$sql_dup .= " AND match_value = '".$db->escape($match_value)."'";
		$sql_dup .= " AND entity = ".((int) $conf->entity);
		$resql_dup = $db->query($sql_dup);

		if ($resql_dup && $db->num_rows($resql_dup) > 0) {
			setEventMessages($langs->trans("MatchCriteriaExists"), null, 'warnings');
		} else {
			$sql_ins = "INSERT INTO ".$table_match." (entity, fk_soc, match_type, match_value, active, auto_learned, date_creation, fk_user_creat)";
			$sql_ins .= " VALUES (".((int) $conf->entity).", ".((int) $socid).", '".$db->escape($match_type)."', '".$db->escape($match_value)."', 1, 0, '".$db->idate(dol_now())."', ".((int) $user->id).")";

			$res_ins = $db->query($sql_ins);
			if ($res_ins) {
				setEventMessages($langs->trans("MatchCriteriaAdded"), null, 'mesgs');
			} else {
				setEventMessages($db->lasterror(), null, 'errors');
			}
		}
	}

	header("Location: ".$_SERVER['PHP_SELF'].'?socid='.$socid);
	exit;
}

if ($action == 'delete' && $user->hasRight('wiwitbanksync', 'configure')) {
	$matchid = GETPOSTINT('matchid');
	if ($matchid > 0) {
		$sql_del = "DELETE FROM ".$table_match;
		$sql_del .= " WHERE rowid = ".((int) $matchid);
		$sql_del .= " AND fk_soc = ".((int) $socid);
		$sql_del .= " AND entity = ".((int) $conf->entity);

		$res_del = $db->query($sql_del);
		if ($res_del) {
			setEventMessages($langs->trans("MatchCriteriaDeleted"), null, 'mesgs');
		} else {
			setEventMessages($db->lasterror(), null, 'errors');
		}
	}

	header("Location: ".$_SERVER['PHP_SELF'].'?socid='.$socid);
	exit;
}

if ($action == 'toggle' && $user->hasRight('wiwitbanksync', 'configure')) {
	$matchid = GETPOSTINT('matchid');
	if ($matchid > 0) {
		// If disabling active, also disable auto_reconcile
		$sql_cur = "SELECT active FROM ".$table_match." WHERE rowid = ".((int) $matchid)." AND entity = ".((int) $conf->entity);
		$res_cur = $db->query($sql_cur);
		$obj_cur = $db->fetch_object($res_cur);
		if ($obj_cur->active) {
			// Disabling active → also disable auto_reconcile
			$sql_tog = "UPDATE ".$table_match." SET active = 0, auto_reconcile = 0";
		} else {
			$sql_tog = "UPDATE ".$table_match." SET active = 1";
		}
		$sql_tog .= " WHERE rowid = ".((int) $matchid);
		$sql_tog .= " AND fk_soc = ".((int) $socid);
		$sql_tog .= " AND entity = ".((int) $conf->entity);
		$db->query($sql_tog);
	}

	header("Location: ".$_SERVER['PHP_SELF'].'?socid='.$socid);
	exit;
}

if ($action == 'toggleauto' && $user->hasRight('wiwitbanksync', 'configure')) {
	$matchid = GETPOSTINT('matchid');
	if ($matchid > 0) {
		// Toggle auto_reconcile, and if enabling it, also enable active
		$sql_cur = "SELECT auto_reconcile FROM ".$table_match." WHERE rowid = ".((int) $matchid)." AND entity = ".((int) $conf->entity);
		$res_cur = $db->query($sql_cur);
		$obj_cur = $db->fetch_object($res_cur);
		if ($obj_cur->auto_reconcile) {
			// Disabling auto_reconcile
			$sql_tog = "UPDATE ".$table_match." SET auto_reconcile = 0";
		} else {
			// Enabling auto_reconcile → also enable active
			$sql_tog = "UPDATE ".$table_match." SET auto_reconcile = 1, active = 1";
		}
		$sql_tog .= " WHERE rowid = ".((int) $matchid);
		$sql_tog .= " AND fk_soc = ".((int) $socid);
		$sql_tog .= " AND entity = ".((int) $conf->entity);
		$db->query($sql_tog);
	}

	header("Location: ".$_SERVER['PHP_SELF'].'?socid='.$socid);
	exit;
}


/*
 * View
 */

$title = $langs->trans("ThirdParty").' - '.$langs->trans("BankSyncMatching");

llxHeader('', $title);

$head = societe_prepare_head($societe);
print dol_get_fiche_head($head, 'banksync', $langs->trans("ThirdParty"), -1, 'company');

dol_banner_tab($societe, 'socid', '', ($user->socid ? 0 : 1), 'rowid', 'nom');

print '<div class="fichecenter">';
print '<div class="underbanner clearboth"></div>';

// ============================================================
// Section 1: Matching Criteria
// ============================================================

print '<br>';
print load_fiche_titre($langs->trans("MatchingCriteria"), '', '');

// Fetch existing criteria
$sql_list = "SELECT rowid, match_type, match_value, active, auto_reconcile, auto_learned, date_creation";
$sql_list .= " FROM ".$table_match;
$sql_list .= " WHERE fk_soc = ".((int) $socid);
$sql_list .= " AND entity = ".((int) $conf->entity);
$sql_list .= " ORDER BY match_type, match_value";
$resql_list = $db->query($sql_list);

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("Type").'</th>';
print '<th>'.$langs->trans("MatchValue").'</th>';
print '<th class="center">'.$langs->trans("Active").'</th>';
print '<th class="center">'.$langs->trans("AutoReconcile").'</th>';
print '<th>'.$langs->trans("MatchSource").'</th>';
print '<th>'.$langs->trans("Date").'</th>';
if ($user->hasRight('wiwitbanksync', 'configure')) {
	print '<th class="center">'.$langs->trans("Action").'</th>';
}
print '</tr>';

if ($resql_list) {
	$num = $db->num_rows($resql_list);
	if ($num == 0) {
		$colspan = $user->hasRight('wiwitbanksync', 'configure') ? 7 : 6;
		print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">'.$langs->trans("NoMatchingCriteria").'</td></tr>';
	} else {
		$ii = 0;
		while ($obj = $db->fetch_object($resql_list)) {
			print '<tr class="oddeven">';

			// Type
			print '<td>';
			if ($obj->match_type == 'iban') {
				print $langs->trans("MatchTypeIBAN");
			} elseif ($obj->match_type == 'name') {
				print $langs->trans("MatchTypeName");
			} elseif ($obj->match_type == 'creditor_id') {
				print $langs->trans("MatchTypeCreditorId");
			} else {
				print dol_escape_htmltag($obj->match_type);
			}
			print '</td>';

			// Value
			print '<td>'.dol_escape_htmltag($obj->match_value).'</td>';

			// Active toggle
			print '<td class="center">';
			if ($user->hasRight('wiwitbanksync', 'configure')) {
				$toggle_url = $_SERVER['PHP_SELF'].'?socid='.$socid.'&action=toggle&matchid='.$obj->rowid.'&token='.newToken();
				if ($obj->active) {
					print '<a href="'.$toggle_url.'" title="'.$langs->trans("Activated").'">'.img_picto($langs->trans("Activated"), 'switch_on').'</a>';
				} else {
					print '<a href="'.$toggle_url.'" title="'.$langs->trans("Disabled").'">'.img_picto($langs->trans("Disabled"), 'switch_off').'</a>';
				}
			} else {
				if ($obj->active) {
					print img_picto($langs->trans("Activated"), 'switch_on');
				} else {
					print img_picto($langs->trans("Disabled"), 'switch_off');
				}
			}
			print '</td>';

			// Auto-reconcile toggle (only clickable if active is on)
			print '<td class="center">';
			if (!$obj->active) {
				// Greyed out if not active
				print '<span class="opacitymedium">'.img_picto($langs->trans("AutoReconcileDisabled"), 'switch_off').'</span>';
			} elseif ($user->hasRight('wiwitbanksync', 'configure')) {
				$toggleauto_url = $_SERVER['PHP_SELF'].'?socid='.$socid.'&action=toggleauto&matchid='.$obj->rowid.'&token='.newToken();
				if ($obj->auto_reconcile) {
					print '<a href="'.$toggleauto_url.'" title="'.$langs->trans("AutoReconcileEnabled").'">'.img_picto($langs->trans("AutoReconcileEnabled"), 'switch_on').'</a>';
				} else {
					print '<a href="'.$toggleauto_url.'" title="'.$langs->trans("AutoReconcileDisabled").'">'.img_picto($langs->trans("AutoReconcileDisabled"), 'switch_off').'</a>';
				}
			} else {
				print img_picto($obj->auto_reconcile ? $langs->trans("AutoReconcileEnabled") : $langs->trans("AutoReconcileDisabled"), $obj->auto_reconcile ? 'switch_on' : 'switch_off');
			}
			print '</td>';

			// Source
			print '<td>';
			if ($obj->auto_learned) {
				print '<span class="badge badge-info">'.$langs->trans("MatchSourceAuto").'</span>';
			} else {
				print '<span class="badge badge-secondary">'.$langs->trans("MatchSourceManual").'</span>';
			}
			print '</td>';

			// Date
			print '<td>'.dol_print_date($db->jdate($obj->date_creation), 'dayhour').'</td>';

			// Delete
			if ($user->hasRight('wiwitbanksync', 'configure')) {
				print '<td class="center">';
				print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline;">';
				print '<input type="hidden" name="token" value="'.newToken().'">';
				print '<input type="hidden" name="action" value="delete">';
				print '<input type="hidden" name="socid" value="'.$socid.'">';
				print '<input type="hidden" name="matchid" value="'.$obj->rowid.'">';
				print '<button type="submit" class="reposition button-link" onclick="return confirm(\''.dol_escape_js($langs->trans("ConfirmDeleteMatch")).'\');" title="'.dol_escape_htmltag($langs->trans("Delete")).'">';
				print img_picto($langs->trans("Delete"), 'delete');
				print '</button>';
				print '</form>';
				print '</td>';
			}

			print '</tr>';
			$ii++;
		}
	}
	$db->free($resql_list);
} else {
	dol_print_error($db);
}

print '</table>';
print '</div>';

// Add form
if ($user->hasRight('wiwitbanksync', 'configure')) {
	print '<br>';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="add">';
	print '<input type="hidden" name="socid" value="'.$socid.'">';

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th colspan="3">'.$langs->trans("AddMatchCriteria").'</th>';
	print '</tr>';
	print '<tr class="oddeven">';

	// Match type select
	print '<td class="fieldrequired" style="width:200px;">';
	print '<select name="match_type" class="flat minwidth150">';
	print '<option value="iban">'.$langs->trans("MatchTypeIBAN").'</option>';
	print '<option value="name">'.$langs->trans("MatchTypeName").'</option>';
	print '<option value="creditor_id">'.$langs->trans("MatchTypeCreditorId").'</option>';
	print '</select>';
	print '</td>';

	// Match value input
	print '<td class="fieldrequired">';
	print '<input type="text" name="match_value" class="flat minwidth300" placeholder="'.$langs->trans("MatchValue").'" value="'.dol_escape_htmltag(GETPOST('match_value', 'alphanohtml')).'">';
	print '</td>';

	// Submit
	print '<td>';
	print '<input type="submit" class="button button-add" value="'.$langs->trans("Add").'">';
	print '</td>';

	print '</tr>';
	print '</table>';
	print '</div>';
	print '</form>';
}


// ============================================================
// Section 2: Recent Matched Transactions
// ============================================================

print '<br>';
print load_fiche_titre($langs->trans("RecentMatchedTransactions"), '', '');

// Collect match values for this thirdparty
$ibans = array();
$names = array();

$sql_vals = "SELECT match_type, match_value FROM ".$table_match;
$sql_vals .= " WHERE fk_soc = ".((int) $socid);
$sql_vals .= " AND entity = ".((int) $conf->entity);
$resql_vals = $db->query($sql_vals);
if ($resql_vals) {
	while ($obj_val = $db->fetch_object($resql_vals)) {
		if ($obj_val->match_type == 'iban') {
			$ibans[] = "'".$db->escape($obj_val->match_value)."'";
		} elseif ($obj_val->match_type == 'name') {
			$names[] = $obj_val->match_value;
		}
	}
	$db->free($resql_vals);
}

$has_criteria = (!empty($ibans) || !empty($names));

$table_transactions = MAIN_DB_PREFIX.'wiwitbanksync_transactions';

if ($has_criteria) {
	$sql_tx = "SELECT rowid, dateo, amount, counterpart_name, counterpart_iban, remittance_info, status";
	$sql_tx .= " FROM ".$table_transactions;
	$sql_tx .= " WHERE entity = ".((int) $conf->entity);

	$conditions = array();
	if (!empty($ibans)) {
		$conditions[] = "counterpart_iban IN (".implode(',', $ibans).")";
	}
	if (!empty($names)) {
		$name_conditions = array();
		foreach ($names as $name) {
			$name_conditions[] = "counterpart_name LIKE '%".$db->escape($name)."%'";
		}
		$conditions[] = "(".implode(' OR ', $name_conditions).")";
	}

	$sql_tx .= " AND (".implode(' OR ', $conditions).")";
	$sql_tx .= " ORDER BY dateo DESC";
	$sql_tx .= " LIMIT 20";

	$resql_tx = $db->query($sql_tx);

	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Date").'</th>';
	print '<th class="right">'.$langs->trans("Amount").'</th>';
	print '<th>'.$langs->trans("Counterpart").'</th>';
	print '<th>'.$langs->trans("RemittanceInfo").'</th>';
	print '<th class="center">'.$langs->trans("Status").'</th>';
	print '</tr>';

	if ($resql_tx) {
		$num_tx = $db->num_rows($resql_tx);
		if ($num_tx == 0) {
			print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans("NoBankSyncTransactions").'</td></tr>';
		} else {
			while ($tx = $db->fetch_object($resql_tx)) {
				print '<tr class="oddeven">';

				// Date
				print '<td>'.dol_print_date($db->jdate($tx->dateo), 'day').'</td>';

				// Amount (colored)
				print '<td class="right nowraponall">';
				if ($tx->amount >= 0) {
					print '<span class="amount" style="color: green;">'.price($tx->amount).'</span>';
				} else {
					print '<span class="amount" style="color: red;">'.price($tx->amount).'</span>';
				}
				print '</td>';

				// Counterpart
				print '<td>'.dol_escape_htmltag($tx->counterpart_name);
				if (!empty($tx->counterpart_iban)) {
					print ' <span class="opacitymedium">('.dol_escape_htmltag($tx->counterpart_iban).')</span>';
				}
				print '</td>';

				// Remittance info
				print '<td>'.dol_trunc(dol_escape_htmltag($tx->remittance_info), 60).'</td>';

				// Status badge
				print '<td class="center">';
				if ($tx->status == 'reconciled') {
					print '<span class="badge badge-status4">'.$langs->trans("Reconciled").'</span>';
				} elseif ($tx->status == 'pending') {
					print '<span class="badge badge-status1">'.$langs->trans("Pending").'</span>';
				} elseif ($tx->status == 'ignored') {
					print '<span class="badge badge-status5">'.$langs->trans("Ignored").'</span>';
				} else {
					print '<span class="badge badge-status0">'.dol_escape_htmltag($tx->status).'</span>';
				}
				print '</td>';

				print '</tr>';
			}
		}
		$db->free($resql_tx);
	} else {
		dol_print_error($db);
	}

	print '</table>';
	print '</div>';
} else {
	print '<div class="div-table-responsive">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th>'.$langs->trans("Date").'</th>';
	print '<th class="right">'.$langs->trans("Amount").'</th>';
	print '<th>'.$langs->trans("Counterpart").'</th>';
	print '<th>'.$langs->trans("RemittanceInfo").'</th>';
	print '<th class="center">'.$langs->trans("Status").'</th>';
	print '</tr>';
	print '<tr class="oddeven"><td colspan="5" class="opacitymedium">'.$langs->trans("NoBankSyncTransactions").'</td></tr>';
	print '</table>';
	print '</div>';
}

print '</div>'; // fichecenter

print dol_get_fiche_end();

llxFooter();
$db->close();
