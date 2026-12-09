<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       rules_card.php
 * \ingroup    wiwitbanksync
 * \brief      Create/edit automatic reconciliation rule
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';
dol_include_once('/wiwitbanksync/class/banksync_rule.class.php');

// Translations
$langs->loadLangs(array("admin", "wiwitbanksync@wiwitbanksync"));

// Security check
if (!$user->admin && !$user->hasRight('wiwitbanksync', 'configure')) {
	accessforbidden();
}

// Parameters
$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');

// Initialize
$rule = new BanksyncRule($db);
$form = new Form($db);

// Load existing rule if editing
if ($id > 0) {
	$rule->fetch($id);
}

/*
 * Actions
 */

// Create rule
if ($action == 'add' && GETPOST('token', 'alpha') == newToken()) {
	$rule->label = GETPOST('label', 'alpha');
	$rule->description = GETPOST('description', 'restricthtml');
	$rule->active = GETPOST('active', 'int');
	$rule->priority = GETPOST('priority', 'int');

	// Conditions
	$rule->condition_iban = GETPOST('condition_iban', 'alpha');
	$rule->condition_name = GETPOST('condition_name', 'alpha');
	$rule->condition_label = GETPOST('condition_label', 'alpha');
	$tmp_amount_min = GETPOST('condition_amount_min', 'alpha');
	$rule->condition_amount_min = ($tmp_amount_min !== '' && is_numeric($tmp_amount_min)) ? (float) $tmp_amount_min : null;
	$tmp_amount_max = GETPOST('condition_amount_max', 'alpha');
	$rule->condition_amount_max = ($tmp_amount_max !== '' && is_numeric($tmp_amount_max)) ? (float) $tmp_amount_max : null;
	$rule->condition_direction = GETPOST('condition_direction', 'alpha');

	// Actions
	$rule->action_type = GETPOST('action_type', 'alpha');
	$rule->action_accounting_code = GETPOST('action_accounting_code', 'alpha');
	$rule->action_fk_soc = GETPOST('action_fk_soc', 'int');
	$rule->action_label = GETPOST('action_label', 'alpha');
	$tmp_vat_rate = GETPOST('action_vat_rate', 'alpha');
	$rule->action_vat_rate = ($tmp_vat_rate !== '' && is_numeric($tmp_vat_rate)) ? (float) $tmp_vat_rate : null;
	$rule->action_auto_execute = GETPOST('action_auto_execute', 'int');

	// Validate
	$error = 0;
	if ($tmp_amount_min !== '' && !is_numeric($tmp_amount_min)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "AmountMin"), null, 'errors');
		$error++;
	}
	if ($tmp_amount_max !== '' && !is_numeric($tmp_amount_max)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "AmountMax"), null, 'errors');
		$error++;
	}
	if ($tmp_vat_rate !== '' && !is_numeric($tmp_vat_rate)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "VATRate"), null, 'errors');
		$error++;
	}
	if (empty($rule->action_type)) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesaliases("ActionType")), null, 'errors');
		$error++;
	}

	if (!$error) {
		$result = $rule->create($user);
		if ($result > 0) {
			setEventMessages($langs->trans("RuleCreated"), null, 'mesgs');
			header("Location: ".dol_buildpath('/wiwitbanksync/admin/rules.php', 1));
			exit;
		} else {
			setEventMessages($rule->error, null, 'errors');
			$action = 'create';
		}
	} else {
		$action = 'create';
	}
}

// Update rule
if ($action == 'update' && $id > 0 && GETPOST('token', 'alpha') == newToken()) {
	$rule->label = GETPOST('label', 'alpha');
	$rule->description = GETPOST('description', 'restricthtml');
	$rule->active = GETPOST('active', 'int');
	$rule->priority = GETPOST('priority', 'int');

	// Conditions
	$rule->condition_iban = GETPOST('condition_iban', 'alpha');
	$rule->condition_name = GETPOST('condition_name', 'alpha');
	$rule->condition_label = GETPOST('condition_label', 'alpha');
	$tmp_amount_min = GETPOST('condition_amount_min', 'alpha');
	$rule->condition_amount_min = ($tmp_amount_min !== '' && is_numeric($tmp_amount_min)) ? (float) $tmp_amount_min : null;
	$tmp_amount_max = GETPOST('condition_amount_max', 'alpha');
	$rule->condition_amount_max = ($tmp_amount_max !== '' && is_numeric($tmp_amount_max)) ? (float) $tmp_amount_max : null;
	$rule->condition_direction = GETPOST('condition_direction', 'alpha');

	// Actions
	$rule->action_type = GETPOST('action_type', 'alpha');
	$rule->action_accounting_code = GETPOST('action_accounting_code', 'alpha');
	$rule->action_fk_soc = GETPOST('action_fk_soc', 'int');
	$rule->action_label = GETPOST('action_label', 'alpha');
	$tmp_vat_rate = GETPOST('action_vat_rate', 'alpha');
	$rule->action_vat_rate = ($tmp_vat_rate !== '' && is_numeric($tmp_vat_rate)) ? (float) $tmp_vat_rate : null;
	$rule->action_auto_execute = GETPOST('action_auto_execute', 'int');

	// Validate
	$error = 0;
	if ($tmp_amount_min !== '' && !is_numeric($tmp_amount_min)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "AmountMin"), null, 'errors');
		$error++;
	}
	if ($tmp_amount_max !== '' && !is_numeric($tmp_amount_max)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "AmountMax"), null, 'errors');
		$error++;
	}
	if ($tmp_vat_rate !== '' && !is_numeric($tmp_vat_rate)) {
		setEventMessages($langs->trans("ErrorFieldFormat", "VATRate"), null, 'errors');
		$error++;
	}
	if (empty($rule->action_type)) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesaliases("ActionType")), null, 'errors');
		$error++;
	}

	if (!$error) {
		$result = $rule->update($user);
		if ($result > 0) {
			setEventMessages($langs->trans("RuleUpdated"), null, 'mesgs');
			header("Location: ".dol_buildpath('/wiwitbanksync/admin/rules.php', 1));
			exit;
		} else {
			setEventMessages($rule->error, null, 'errors');
			$action = 'edit';
		}
	} else {
		$action = 'edit';
	}
}

/*
 * View
 */

if ($action == 'create' || $action == 'add') {
	$title = $langs->trans("NewRule");
} elseif ($action == 'edit' || $action == 'update') {
	$title = $langs->trans("EditRule").' - '.$rule->ref;
} else {
	$title = $langs->trans("Rule").' - '.$rule->ref;
}

llxHeader('', $title);

// Create form
if ($action == 'create' || $action == 'add') {
	print load_fiche_titre($langs->trans("NewRule"), '', 'fa-magic');

	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="add">';

	print dol_get_fiche_head();

	print '<table class="border centpercent">';

	// Label
	print '<tr><td class="titlefieldcreate">'.$langs->trans("Label").'</td>';
	print '<td><input type="text" name="label" class="minwidth300" value="'.dol_escape_htmltag(GETPOST('label', 'alpha')).'"></td></tr>';

	// Description
	print '<tr><td>'.$langs->trans("Description").'</td>';
	print '<td><textarea name="description" class="minwidth300" rows="3">'.dol_escape_htmltag(GETPOST('description', 'restricthtml')).'</textarea></td></tr>';

	// Active
	print '<tr><td>'.$langs->trans("Active").'</td>';
	print '<td>'.$form->selectyesno('active', GETPOSTISSET('active') ? GETPOST('active') : 1).'</td></tr>';

	// Priority
	print '<tr><td>'.$langs->trans("Priority").'</td>';
	print '<td><input type="number" name="priority" class="width75" value="'.(GETPOSTISSET('priority') ? GETPOST('priority', 'int') : 100).'"> ';
	print '<span class="opacitymedium">'.$langs->trans("LowerIsHigherPriority").'</span></td></tr>';

	print '</table>';

	// Conditions section
	print '<br><div class="fichehalfleft">';
	print '<div class="underbanner clearboth"></div>';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("Conditions").' <span class="opacitymedium">('.$langs->trans("UsePercentAsWildcard").')</span></td></tr>';

	// IBAN pattern
	print '<tr><td class="titlefield">'.$langs->trans("IBANPattern").'</td>';
	print '<td><input type="text" name="condition_iban" class="minwidth200" value="'.dol_escape_htmltag(GETPOST('condition_iban', 'alpha')).'" placeholder="BE%"></td></tr>';

	// Name pattern
	print '<tr><td>'.$langs->trans("NamePattern").'</td>';
	print '<td><input type="text" name="condition_name" class="minwidth200" value="'.dol_escape_htmltag(GETPOST('condition_name', 'alpha')).'" placeholder="%COMPANY%"></td></tr>';

	// Label pattern
	print '<tr><td>'.$langs->trans("LabelPattern").'</td>';
	print '<td><input type="text" name="condition_label" class="minwidth200" value="'.dol_escape_htmltag(GETPOST('condition_label', 'alpha')).'" placeholder="%SALARY%"></td></tr>';

	// Amount range
	print '<tr><td>'.$langs->trans("AmountRange").'</td>';
	print '<td>';
	print '<input type="text" name="condition_amount_min" class="width75" value="'.dol_escape_htmltag(GETPOST('condition_amount_min', 'alpha')).'" placeholder="Min">';
	print ' - ';
	print '<input type="text" name="condition_amount_max" class="width75" value="'.dol_escape_htmltag(GETPOST('condition_amount_max', 'alpha')).'" placeholder="Max">';
	print '</td></tr>';

	// Direction
	print '<tr><td>'.$langs->trans("Direction").'</td>';
	print '<td><select name="condition_direction" class="flat minwidth100">';
	print '<option value="">'.$langs->trans("All").'</option>';
	print '<option value="credit"'.((GETPOST('condition_direction') == 'credit') ? ' selected' : '').'>'.$langs->trans("Credit").' (+)</option>';
	print '<option value="debit"'.((GETPOST('condition_direction') == 'debit') ? ' selected' : '').'>'.$langs->trans("Debit").' (-)</option>';
	print '</select></td></tr>';

	print '</table>';
	print '</div>';

	// Actions section
	print '<div class="fichehalfright">';
	print '<div class="underbanner clearboth"></div>';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("Action").'</td></tr>';

	// Action type
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans("ActionType").'</td>';
	print '<td><select name="action_type" class="flat minwidth150" id="action_type" onchange="updateActionFields()">';
	print '<option value="">'.$langs->trans("Select").'...</option>';
	foreach (BanksyncRule::$ACTION_TYPES as $type => $label) {
		print '<option value="'.$type.'"'.((GETPOST('action_type') == $type) ? ' selected' : '').'>'.$langs->trans($label).'</option>';
	}
	print '</select></td></tr>';

	// Accounting code (for various)
	print '<tr id="row_accounting_code"><td class="fieldrequired">'.$langs->trans("AccountingCode").'</td>';
	print '<td>';
	$formaccounting = new FormAccounting($db);
	print $formaccounting->select_account(GETPOST('action_accounting_code', 'alpha'), 'action_accounting_code', 1, array(), 1, 1, 'minwidth200', 0);
	print '</td></tr>';

	// Label override
	print '<tr id="row_label"><td>'.$langs->trans("LabelOverride").'</td>';
	print '<td><input type="text" name="action_label" class="minwidth200" value="'.dol_escape_htmltag(GETPOST('action_label', 'alpha')).'"></td></tr>';

	// Auto execute
	print '<tr><td>'.$langs->trans("AutoExecute").'</td>';
	print '<td>'.$form->selectyesno('action_auto_execute', GETPOST('action_auto_execute', 'int')).' ';
	print '<span class="opacitymedium">'.$langs->trans("AutoExecuteHelp").'</span></td></tr>';

	print '</table>';
	print '</div>';

	print '<div class="clearboth"></div>';

	print dol_get_fiche_end();

	print '<div class="center">';
	print '<input type="submit" class="button" value="'.$langs->trans("Create").'">';
	print ' &nbsp; ';
	print '<a href="'.dol_buildpath('/wiwitbanksync/admin/rules.php', 1).'" class="button button-cancel">'.$langs->trans("Cancel").'</a>';
	print '</div>';

	print '</form>';
}

// Edit form
elseif ($action == 'edit' || $action == 'update') {
	print load_fiche_titre($langs->trans("EditRule").' - '.$rule->ref, '', 'fa-magic');

	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="update">';
	print '<input type="hidden" name="id" value="'.$rule->id.'">';

	print dol_get_fiche_head();

	print '<table class="border centpercent">';

	// Ref
	print '<tr><td class="titlefieldcreate">'.$langs->trans("Ref").'</td>';
	print '<td>'.$rule->ref.'</td></tr>';

	// Label
	print '<tr><td>'.$langs->trans("Label").'</td>';
	print '<td><input type="text" name="label" class="minwidth300" value="'.dol_escape_htmltag($rule->label).'"></td></tr>';

	// Description
	print '<tr><td>'.$langs->trans("Description").'</td>';
	print '<td><textarea name="description" class="minwidth300" rows="3">'.dol_escape_htmltag($rule->description).'</textarea></td></tr>';

	// Active
	print '<tr><td>'.$langs->trans("Active").'</td>';
	print '<td>'.$form->selectyesno('active', $rule->active).'</td></tr>';

	// Priority
	print '<tr><td>'.$langs->trans("Priority").'</td>';
	print '<td><input type="number" name="priority" class="width75" value="'.$rule->priority.'"> ';
	print '<span class="opacitymedium">'.$langs->trans("LowerIsHigherPriority").'</span></td></tr>';

	print '</table>';

	// Conditions section
	print '<br><div class="fichehalfleft">';
	print '<div class="underbanner clearboth"></div>';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("Conditions").' <span class="opacitymedium">('.$langs->trans("UsePercentAsWildcard").')</span></td></tr>';

	// IBAN pattern
	print '<tr><td class="titlefield">'.$langs->trans("IBANPattern").'</td>';
	print '<td><input type="text" name="condition_iban" class="minwidth200" value="'.dol_escape_htmltag($rule->condition_iban).'" placeholder="BE%"></td></tr>';

	// Name pattern
	print '<tr><td>'.$langs->trans("NamePattern").'</td>';
	print '<td><input type="text" name="condition_name" class="minwidth200" value="'.dol_escape_htmltag($rule->condition_name).'" placeholder="%COMPANY%"></td></tr>';

	// Label pattern
	print '<tr><td>'.$langs->trans("LabelPattern").'</td>';
	print '<td><input type="text" name="condition_label" class="minwidth200" value="'.dol_escape_htmltag($rule->condition_label).'" placeholder="%SALARY%"></td></tr>';

	// Amount range
	print '<tr><td>'.$langs->trans("AmountRange").'</td>';
	print '<td>';
	print '<input type="text" name="condition_amount_min" class="width75" value="'.dol_escape_htmltag($rule->condition_amount_min).'" placeholder="Min">';
	print ' - ';
	print '<input type="text" name="condition_amount_max" class="width75" value="'.dol_escape_htmltag($rule->condition_amount_max).'" placeholder="Max">';
	print '</td></tr>';

	// Direction
	print '<tr><td>'.$langs->trans("Direction").'</td>';
	print '<td><select name="condition_direction" class="flat minwidth100">';
	print '<option value="">'.$langs->trans("All").'</option>';
	print '<option value="credit"'.(($rule->condition_direction == 'credit') ? ' selected' : '').'>'.$langs->trans("Credit").' (+)</option>';
	print '<option value="debit"'.(($rule->condition_direction == 'debit') ? ' selected' : '').'>'.$langs->trans("Debit").' (-)</option>';
	print '</select></td></tr>';

	print '</table>';
	print '</div>';

	// Actions section
	print '<div class="fichehalfright">';
	print '<div class="underbanner clearboth"></div>';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("Action").'</td></tr>';

	// Action type
	print '<tr><td class="titlefield fieldrequired">'.$langs->trans("ActionType").'</td>';
	print '<td><select name="action_type" class="flat minwidth150" id="action_type" onchange="updateActionFields()">';
	print '<option value="">'.$langs->trans("Select").'...</option>';
	foreach (BanksyncRule::$ACTION_TYPES as $type => $label) {
		print '<option value="'.$type.'"'.(($rule->action_type == $type) ? ' selected' : '').'>'.$langs->trans($label).'</option>';
	}
	print '</select></td></tr>';

	// Accounting code (for various)
	print '<tr id="row_accounting_code"><td class="fieldrequired">'.$langs->trans("AccountingCode").'</td>';
	print '<td>';
	$formaccounting = new FormAccounting($db);
	print $formaccounting->select_account($rule->action_accounting_code, 'action_accounting_code', 1, array(), 1, 1, 'minwidth200', 0);
	print '</td></tr>';

	// Label override
	print '<tr id="row_label"><td>'.$langs->trans("LabelOverride").'</td>';
	print '<td><input type="text" name="action_label" class="minwidth200" value="'.dol_escape_htmltag($rule->action_label).'"></td></tr>';

	// Auto execute
	print '<tr><td>'.$langs->trans("AutoExecute").'</td>';
	print '<td>'.$form->selectyesno('action_auto_execute', $rule->action_auto_execute).' ';
	print '<span class="opacitymedium">'.$langs->trans("AutoExecuteHelp").'</span></td></tr>';

	print '</table>';
	print '</div>';

	print '<div class="clearboth"></div>';

	print dol_get_fiche_end();

	print '<div class="center">';
	print '<input type="submit" class="button" value="'.$langs->trans("Save").'">';
	print ' &nbsp; ';
	print '<a href="'.dol_buildpath('/wiwitbanksync/admin/rules.php', 1).'" class="button button-cancel">'.$langs->trans("Cancel").'</a>';
	print '</div>';

	print '</form>';
}

// View mode
else {
	print load_fiche_titre($langs->trans("Rule").' - '.$rule->ref, '', 'fa-magic');

	print dol_get_fiche_head();

	print '<table class="border centpercent">';

	// Ref
	print '<tr><td class="titlefield">'.$langs->trans("Ref").'</td>';
	print '<td>'.$rule->ref.'</td></tr>';

	// Label
	print '<tr><td>'.$langs->trans("Label").'</td>';
	print '<td>'.dol_escape_htmltag($rule->label).'</td></tr>';

	// Description
	if (!empty($rule->description)) {
		print '<tr><td>'.$langs->trans("Description").'</td>';
		print '<td>'.dol_escape_htmltag($rule->description).'</td></tr>';
	}

	// Status
	print '<tr><td>'.$langs->trans("Status").'</td>';
	print '<td>'.$rule->getLibStatut().'</td></tr>';

	// Priority
	print '<tr><td>'.$langs->trans("Priority").'</td>';
	print '<td>'.$rule->priority.'</td></tr>';

	print '</table>';

	print dol_get_fiche_end();

	// Actions
	print '<div class="tabsAction">';
	print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$rule->id.'&action=edit" class="butAction">'.$langs->trans("Edit").'</a>';
	print '<a href="'.dol_buildpath('/wiwitbanksync/admin/rules.php', 1).'" class="butAction">'.$langs->trans("Back").'</a>';
	print '</div>';
}

// JavaScript for dynamic form fields
print '<script type="text/javascript">
function updateActionFields() {
	var actionType = document.getElementById("action_type").value;
	var rowAccounting = document.getElementById("row_accounting_code");
	var rowLabel = document.getElementById("row_label");

	// Hide all by default
	if (rowAccounting) rowAccounting.style.display = "none";
	if (rowLabel) rowLabel.style.display = "none";

	// Show based on action type
	if (actionType == "various") {
		if (rowAccounting) rowAccounting.style.display = "";
		if (rowLabel) rowLabel.style.display = "";
	}
	// For "ignore", no additional fields needed
}
// Run on page load
document.addEventListener("DOMContentLoaded", function() {
	updateActionFields();
});
</script>';

// End of page
llxFooter();
$db->close();
