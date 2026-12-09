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
 * \file       admin/about.php
 * \ingroup    wiwitbanksync
 * \brief      About page for WiwitBankSync module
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
require_once DOL_DOCUMENT_ROOT."/core/lib/admin.lib.php";
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

// Translations
$langs->loadLangs(array("admin", "wiwitbanksync@wiwitbanksync"));

// Access control
if (!$user->admin) {
	accessforbidden();
}

/*
 * View
 */

$page_name = "WiwitBankSyncSetup";
llxHeader('', $langs->trans($page_name));

// Subheader
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1'.'">'.$langs->trans("BackToModuleList").'</a>';

print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

// Configuration header
$head = wiwitbanksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'about', $langs->trans($page_name), -1, 'fa-university');

print '<div class="fichecenter">';

print '<table class="border centpercent tableforfield">';

print '<tr>';
print '<td class="titlefield">'.$langs->trans("ModuleName").'</td>';
print '<td>WiwitBankSync</td>';
print '</tr>';

print '<tr>';
print '<td>'.$langs->trans("Version").'</td>';
print '<td>1.0.0</td>';
print '</tr>';

print '<tr>';
print '<td>'.$langs->trans("Author").'</td>';
print '<td>Wiwit</td>';
print '</tr>';

print '<tr>';
print '<td>'.$langs->trans("Description").'</td>';
print '<td>'.$langs->trans("WiwitBankSyncDescription").'</td>';
print '</tr>';

print '</table>';

print '</div>';

print '<br>';

print '<div class="info">';
print '<strong>'.$langs->trans("Features").':</strong><br>';
print '<ul>';
print '<li>'.$langs->trans("FeatureConnect").'</li>';
print '<li>'.$langs->trans("FeatureAccounts").'</li>';
print '<li>'.$langs->trans("FeatureTransactions").'</li>';
print '</ul>';
print '</div>';

// End of page
print dol_get_fiche_end();

llxFooter();
$db->close();
