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
 * \file       index.php
 * \ingroup    wiwitbanksync
 * \brief      Home page of WiwitBankSync module
 */

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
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
// Try main.inc.php using relative path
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
require_once DOL_DOCUMENT_ROOT."/core/class/html.formfile.class.php";
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

// Translations
$langs->loadLangs(array("wiwitbanksync@wiwitbanksync"));

// Access control
$socid = GETPOST('socid', 'int');
if (isset($user->socid) && $user->socid > 0) {
	$action = '';
	$socid = $user->socid;
}

// Security check
$result = restrictedArea($user, 'wiwitbanksync', 0, '', '', '', '');

/*
 * View
 */

$form = new Form($db);
$formfile = new FormFile($db);

llxHeader("", $langs->trans("WiwitBankSyncArea"));

print load_fiche_titre($langs->trans("WiwitBankSyncArea"), '', 'fa-university');

// Check if module is configured
$pontoApi = wiwitbanksyncGetApi($db);

if (!$pontoApi->isConfigured()) {
	print '<div class="warning">';
	print dol_escape_htmltag($pontoApi->error);
	print ' <a href="'.dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 1).'">'.$langs->trans("GoToSetup").'</a>';
	print '</div>';
	print '<br>';
}

// Dashboard
print '<div class="fichecenter">';
print '<div class="fichethirdleft">';

// Connection Status Box
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th colspan="2">'.$langs->trans("ConnectionStatus").'</th>';
print '</tr>';

// Configuration
print '<tr class="oddeven">';
print '<td>'.$langs->trans("Configuration").'</td>';
print '<td>';
if ($pontoApi->isConfigured()) {
	print '<span class="badge badge-status4">'.$langs->trans("Configured").'</span>';
} else {
	print '<span class="badge badge-status8">'.$langs->trans("NotConfigured").'</span>';
}
print '</td>';
print '</tr>';

// Middleware URL
print '<tr class="oddeven">';
print '<td>API Enable Banking</td>';
print '<td>'.dol_escape_htmltag($pontoApi->getMiddlewareUrl()).'</td>';
print '</tr>';

print '</table>';
print '</div>';

print '</div>'; // fichethirdleft

print '<div class="fichetwothirdright">';

// Quick Actions
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<th>'.$langs->trans("QuickActions").'</th>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>';
print '<a class="button" href="'.dol_buildpath('/wiwitbanksync/admin/setup.php', 1).'">';
print '<i class="fas fa-cog"></i> '.$langs->trans("Configuration");
print '</a>';
print ' ';

if ($pontoApi->isConfigured()) {
	print '<a class="button" href="'.dol_buildpath('/wiwitbanksync/accounts.php', 1).'">';
	print '<i class="fas fa-university"></i> '.$langs->trans("ViewAccounts");
	print '</a>';
}
print '</td>';
print '</tr>';

print '</table>';
print '</div>';

// If configured, show accounts
if ($pontoApi->isConfigured()) {
	$accounts = $pontoApi->getAccounts();

	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<th colspan="4">'.$langs->trans("LinkedAccounts").'</th>';
	print '</tr>';

	if ($accounts === false) {
		print '<tr class="oddeven">';
		print '<td colspan="4" class="opacitymedium">'.$langs->trans("ErrorLoadingAccounts").': '.$pontoApi->error.'</td>';
		print '</tr>';
	} elseif (empty($accounts)) {
		print '<tr class="oddeven">';
		print '<td colspan="4" class="opacitymedium">'.$langs->trans("NoAccountsLinked").'</td>';
		print '</tr>';
	} else {
		print '<tr class="liste_titre">';
		print '<td>'.$langs->trans("AccountName").'</td>';
		print '<td>'.$langs->trans("IBAN").'</td>';
		print '<td class="right">'.$langs->trans("Balance").'</td>';
		print '<td>'.$langs->trans("Currency").'</td>';
		print '</tr>';

		foreach ($accounts as $account) {
			$attr = isset($account['attributes']) ? $account['attributes'] : $account;
			print '<tr class="oddeven">';
			print '<td>'.dol_escape_htmltag(isset($attr['description']) ? $attr['description'] : $attr['reference']).'</td>';
			print '<td>'.dol_escape_htmltag(isset($attr['reference']) ? $attr['reference'] : '-').'</td>';
			print '<td class="right">'.price(isset($attr['currentBalance']) ? $attr['currentBalance'] : 0).'</td>';
			print '<td>'.dol_escape_htmltag(isset($attr['currency']) ? $attr['currency'] : 'EUR').'</td>';
			print '</tr>';
		}
	}

	print '</table>';
	print '</div>';
}

print '</div>'; // fichetwothirdright

print '</div>'; // fichecenter
print '<div class="clearboth"></div>';

// End of page
llxFooter();
$db->close();
