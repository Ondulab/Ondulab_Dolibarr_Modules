<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       admin/rules.php
 * \ingroup    wiwitbanksync
 * \brief      List and manage automatic reconciliation rules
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

// Libraries
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/wiwitbanksync/class/banksync_rule.class.php');
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

// Translations
$langs->loadLangs(array("admin", "wiwitbanksync@wiwitbanksync"));

// Security check
if (!$user->admin && !$user->hasRight('wiwitbanksync', 'configure')) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');
$rule_id = GETPOST('rule_id', 'int');

// Initialize
$rule = new BanksyncRule($db);

/*
 * Actions
 */

// Delete rule
if ($action == 'delete' && $confirm == 'yes' && $rule_id > 0 && GETPOST('token', 'alpha') == newToken()) {
	$rule->fetch($rule_id);
	$result = $rule->delete($user);

	if ($result > 0) {
		setEventMessages($langs->trans("RuleDeleted"), null, 'mesgs');
	} else {
		setEventMessages($rule->error, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

// Toggle active status
if ($action == 'toggle' && $rule_id > 0 && GETPOST('token', 'alpha') == newToken()) {
	$rule->fetch($rule_id);
	$rule->active = $rule->active ? 0 : 1;
	$result = $rule->update($user);

	if ($result > 0) {
		setEventMessages($langs->trans("RuleUpdated"), null, 'mesgs');
	} else {
		setEventMessages($rule->error, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

// Toggle auto execute
if ($action == 'toggle_auto' && $rule_id > 0 && GETPOST('token', 'alpha') == newToken()) {
	$rule->fetch($rule_id);
	$rule->action_auto_execute = $rule->action_auto_execute ? 0 : 1;
	$result = $rule->update($user);

	if ($result > 0) {
		setEventMessages($langs->trans("RuleUpdated"), null, 'mesgs');
	} else {
		setEventMessages($rule->error, null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

/*
 * View
 */

$title = $langs->trans("AutomaticRules");
llxHeader('', $title);

// Prepare admin tabs
$head = wiwitbanksyncAdminPrepareHead();

print dol_get_fiche_head($head, 'rules', $langs->trans("WiwitBankSyncSetup"), -1, 'fa-university');

// Title with new rule button
print '<div class="tabsAction tabsActionNo498">';
print '<a href="'.dol_buildpath('/wiwitbanksync/rules_card.php', 1).'?action=create" class="butAction">'.$langs->trans("NewRule").'</a>';
print '</div>';

// Load all rules
$rules = $rule->fetchAll(false); // false = include inactive

// Display rules list
print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';

// Header
print '<tr class="liste_titre">';
print '<td>'.$langs->trans("Ref").'</td>';
print '<td>'.$langs->trans("Label").'</td>';
print '<td>'.$langs->trans("Conditions").'</td>';
print '<td>'.$langs->trans("ActionType").'</td>';
print '<td class="center">'.$langs->trans("Priority").'</td>';
print '<td class="center">'.$langs->trans("AutoExecute").'</td>';
print '<td class="center">'.$langs->trans("Status").'</td>';
print '<td class="center">'.$langs->trans("Actions").'</td>';
print '</tr>';

if (empty($rules)) {
	print '<tr class="oddeven"><td colspan="8" class="opacitymedium">'.$langs->trans("NoRulesDefined").'</td></tr>';
} else {
	foreach ($rules as $r) {
		print '<tr class="oddeven">';

		// Ref
		print '<td>'.$r->getNomUrl(1).'</td>';

		// Label
		print '<td>'.dol_escape_htmltag($r->label).'</td>';

		// Conditions summary
		print '<td>';
		$conditions = array();
		if (!empty($r->condition_iban)) {
			$conditions[] = 'IBAN: '.dol_escape_htmltag($r->condition_iban);
		}
		if (!empty($r->condition_name)) {
			$conditions[] = $langs->trans("Name").': '.dol_escape_htmltag($r->condition_name);
		}
		if (!empty($r->condition_label)) {
			$conditions[] = $langs->trans("Label").': '.dol_escape_htmltag($r->condition_label);
		}
		if ($r->condition_amount_min !== null && $r->condition_amount_min !== '') {
			$conditions[] = 'Min: '.price($r->condition_amount_min);
		}
		if ($r->condition_amount_max !== null && $r->condition_amount_max !== '') {
			$conditions[] = 'Max: '.price($r->condition_amount_max);
		}
		if (!empty($r->condition_direction)) {
			$conditions[] = $langs->trans($r->condition_direction == 'credit' ? 'Credit' : 'Debit');
		}
		print !empty($conditions) ? implode('<br>', $conditions) : '<span class="opacitymedium">'.$langs->trans("NoCondition").'</span>';
		print '</td>';

		// Action type
		print '<td>';
		print BanksyncRule::getActionTypeLabel($r->action_type);
		if ($r->action_type == 'various' && !empty($r->action_accounting_code)) {
			print '<br><small class="opacitymedium">'.$r->action_accounting_code.'</small>';
		}
		print '</td>';

		// Priority
		print '<td class="center">'.$r->priority.'</td>';

		// Auto execute
		print '<td class="center">';
		$toggleAutoUrl = $_SERVER['PHP_SELF'].'?action=toggle_auto&rule_id='.$r->id.'&token='.newToken();
		if ($r->action_auto_execute) {
			print '<a href="'.$toggleAutoUrl.'" title="'.$langs->trans("Disable").'">';
			print img_picto($langs->trans("Disable"), 'switch_on');
			print '</a>';
		} else {
			print '<a href="'.$toggleAutoUrl.'" title="'.$langs->trans("Enable").'">';
			print img_picto($langs->trans("Enable"), 'switch_off');
			print '</a>';
		}
		print '</td>';

		// Status
		print '<td class="center">'.$r->getLibStatut().'</td>';

		// Actions
		print '<td class="center nowrap">';
		// Edit
		print '<a href="'.dol_buildpath('/wiwitbanksync/rules_card.php', 1).'?id='.$r->id.'&action=edit" class="paddingright">';
		print img_edit();
		print '</a>';
		// Toggle
		$toggleurl = $_SERVER['PHP_SELF'].'?action=toggle&rule_id='.$r->id.'&token='.newToken();
		if ($r->active) {
			print '<a href="'.$toggleurl.'" class="paddingright" title="'.$langs->trans("Disable").'">';
			print img_picto($langs->trans("Disable"), 'switch_on');
			print '</a>';
		} else {
			print '<a href="'.$toggleurl.'" class="paddingright" title="'.$langs->trans("Enable").'">';
			print img_picto($langs->trans("Enable"), 'switch_off');
			print '</a>';
		}
		// Delete
		print '<a href="'.$_SERVER['PHP_SELF'].'?action=delete&rule_id='.$r->id.'&confirm=yes&token='.newToken().'" onclick="return confirm(\''.$langs->trans("ConfirmDeleteRule").'\');">';
		print img_delete();
		print '</a>';
		print '</td>';

		print '</tr>';
	}
}

print '</table>';
print '</div>';

print dol_get_fiche_end();

// End of page
llxFooter();
$db->close();
