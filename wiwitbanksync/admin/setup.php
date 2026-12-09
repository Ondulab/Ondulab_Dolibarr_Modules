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
 * \file       admin/setup.php
 * \ingroup    wiwitbanksync
 * \brief      WiwitBankSync setup page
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
dol_include_once('/wiwitbanksync/class/pontosync.class.php');

// Translations
$langs->loadLangs(array("admin", "wiwitbanksync@wiwitbanksync"));

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Parameters
$action = GETPOST('action', 'aZ09');
$backtopage = GETPOST('backtopage', 'alpha');

/*
 * Actions
 */

if ($action == 'fetchall' && GETPOST('token', 'alpha') == newToken()) {
	$pontoSync = new PontoSync($db);
	$result = $pontoSync->syncAllAccountsWithDetails('check_all');

	if ($result['success']) {
		$msg = $langs->trans("FetchAllCompleted", $result['accounts_synced'], $result['transactions_imported'], $result['auto_reconciled']);
		setEventMessages($msg, null, 'mesgs');
		if (!empty($result['warnings'])) {
			setEventMessages(null, $result['warnings'], 'warnings');
		}
	} else {
		setEventMessages($result['error'], null, 'errors');
	}

	header("Location: ".$_SERVER['PHP_SELF']);
	exit;
}

if ($action == 'test_connection') {
	$pontoApi = new EnableBankingAPI($db);

	$result = $pontoApi->testConnection();

	if ($result['success']) {
		$msg = $langs->trans("ConnectionSuccessful");
		if (!empty($result['data']['organization'])) {
			$msg .= ' - Organization: ' . dol_escape_htmltag($result['data']['organization']);
		}
		if (!empty($result['data']['accounts_count'])) {
			$msg .= ' (' . $result['data']['accounts_count'] . ' accounts)';
		}
		$msg .= ' (Mode: ' . dol_escape_htmltag($result['data']['mode']) . ')';
		setEventMessages($msg, null, 'mesgs');
	} else {
		setEventMessages($langs->trans("ConnectionFailed") . ': ' . dol_escape_htmltag($result['message']), null, 'errors');
	}

	$action = '';
}

/*
 * View
 */

$form = new Form($db);

$page_name = "WiwitBankSyncSetup";
llxHeader('', $langs->trans($page_name));

// Subheader
$linkback = '<a href="'.($backtopage ? $backtopage : DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1').'">'.$langs->trans("BackToModuleList").'</a>';

print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

// Configuration header
$head = wiwitbanksyncAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans($page_name), -1, 'fa-university');

print '<div class="info">'.$langs->trans("EnableBankingActiveNotice", dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 1)).'</div>';

// Reconciliation types toggles (for automatic reconciliation)
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="3">'.$langs->trans("AutoReconciliationTypes").'</td>';
print '</tr>';
print '<tr><td colspan="3" class="opacitymedium small" style="padding: 10px;">'.$langs->transnoentities("AutoReconciliationTypesHelp").'</td></tr>';

// Define all reconciliation types with their module dependencies
$reconcileTypes = array(
	// Incoming payments (credits)
	'CUSTOMER_INVOICE' => array(
		'label' => 'CustomerInvoices',
		'desc' => 'ReconcileCustomerInvoicesDesc',
		'default' => '1',
		'module' => 'facture',
		'direction' => 'in'
	),
	'ORDER' => array(
		'label' => 'Orders',
		'desc' => 'ReconcileOrdersDesc',
		'default' => '0',
		'module' => 'commande',
		'direction' => 'in'
	),
	'PROPAL' => array(
		'label' => 'Proposals',
		'desc' => 'ReconcileProposalsDesc',
		'default' => '0',
		'module' => 'propal',
		'direction' => 'in'
	),
	// Outgoing payments (debits)
	'SUPPLIER_INVOICE' => array(
		'label' => 'SupplierInvoices',
		'desc' => 'ReconcileSupplierInvoicesDesc',
		'default' => '1',
		'module' => 'fournisseur',
		'direction' => 'out'
	),
	// Note: SALARY, VAT, SOCIALCONTRIB are manual-only (no toggle) - shown in transaction_match.php
	// Special
	'TRANSFER' => array(
		'label' => 'InternalTransfers',
		'desc' => 'ReconcileInternalTransfersDesc',
		'default' => '1',
		'module' => '',
		'direction' => 'both'
	),
);

// Group by direction
print '<tr class="liste_titre_filter"><td colspan="3" class="opacitymedium"><strong>'.$langs->trans("IncomingPayments").' (+)</strong></td></tr>';

foreach ($reconcileTypes as $code => $info) {
	if ($info['direction'] != 'in') continue;

	$constname = 'WIWITBANKSYNC_RECONCILE_'.$code;
	$moduleEnabled = empty($info['module']) || isModEnabled($info['module']);

	print '<tr class="oddeven">';
	print '<td>';
	print '<label for="'.$constname.'">'.$langs->trans($info['label']).'</label>';
	if (!empty($info['desc'])) {
		print '<br><span class="opacitymedium small">'.$langs->trans($info['desc']).'</span>';
	}
	if (!$moduleEnabled) {
		print '<br><span class="warning small">'.$langs->trans("ModuleDisabled", $info['module']).'</span>';
	}
	print '</td>';
	print '<td class="center" width="100">';
	if ($moduleEnabled) {
		print ajax_constantonoff($constname, array(), $conf->entity, 0, 0, 1, 0, 0, 0, '', 'wiwitbanksync');
	} else {
		print '<span class="opacitymedium">'.$langs->trans("Disabled").'</span>';
	}
	print '</td>';
	print '<td class="right">';
	if ($info['direction'] == 'in') {
		print '<span class="badge badge-status4">+'.$langs->trans("Credit").'</span>';
	}
	print '</td>';
	print '</tr>';
}

print '<tr class="liste_titre_filter"><td colspan="3" class="opacitymedium"><strong>'.$langs->trans("OutgoingPayments").' (-)</strong></td></tr>';

foreach ($reconcileTypes as $code => $info) {
	if ($info['direction'] != 'out') continue;

	$constname = 'WIWITBANKSYNC_RECONCILE_'.$code;
	$moduleEnabled = empty($info['module']) || isModEnabled($info['module']);

	print '<tr class="oddeven">';
	print '<td>';
	print '<label for="'.$constname.'">'.$langs->trans($info['label']).'</label>';
	if (!empty($info['desc'])) {
		print '<br><span class="opacitymedium small">'.$langs->trans($info['desc']).'</span>';
	}
	if (!$moduleEnabled) {
		print '<br><span class="warning small">'.$langs->trans("ModuleDisabled", $info['module']).'</span>';
	}
	print '</td>';
	print '<td class="center" width="100">';
	if ($moduleEnabled) {
		print ajax_constantonoff($constname, array(), $conf->entity, 0, 0, 1, 0, 0, 0, '', 'wiwitbanksync');
	} else {
		print '<span class="opacitymedium">'.$langs->trans("Disabled").'</span>';
	}
	print '</td>';
	print '<td class="right">';
	print '<span class="badge badge-status1">-'.$langs->trans("Debit").'</span>';
	print '</td>';
	print '</tr>';
}

print '<tr class="liste_titre_filter"><td colspan="3" class="opacitymedium"><strong>'.$langs->trans("Special").'</strong></td></tr>';

foreach ($reconcileTypes as $code => $info) {
	if ($info['direction'] != 'both') continue;

	$constname = 'WIWITBANKSYNC_RECONCILE_'.$code;
	$moduleEnabled = empty($info['module']) || isModEnabled($info['module']);

	print '<tr class="oddeven">';
	print '<td>';
	print '<label for="'.$constname.'">'.$langs->trans($info['label']).'</label>';
	if (!empty($info['desc'])) {
		print '<br><span class="opacitymedium small">'.$langs->trans($info['desc']).'</span>';
	}
	print '</td>';
	print '<td class="center" width="100">';
	print ajax_constantonoff($constname, array(), $conf->entity, 0, 0, 1, 0, 0, 0, '', 'wiwitbanksync');
	print '</td>';
	print '<td class="right">';
	print '<span class="badge badge-status6">+/-</span>';
	print '</td>';
	print '</tr>';
}

print '</table>';

// Matching methods section
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="3">'.$langs->trans("MatchingMethods").'</td>';
print '</tr>';
print '<tr><td colspan="3" class="opacitymedium small" style="padding: 10px;">'.$langs->transnoentities("MatchingMethodsHelp").'</td></tr>';

// Define matching methods
$matchingMethods = array(
	'OGM' => array(
		'label' => 'MatchMethodOGM',
		'desc' => getDolGlobalString('INVOICE_PAYMENT_ENABLE_STRUCTURED_COMMUNICATION') ? 'MatchMethodOGMDescFull' : 'MatchMethodOGMDescSupplierOnly',
		'default' => '1',
		'reliability' => 3
	),
	'REFERENCE' => array(
		'label' => 'MatchMethodReference',
		'desc' => 'MatchMethodReferenceDesc',
		'default' => '1',
		'reliability' => 2
	),
);

foreach ($matchingMethods as $code => $info) {
	$constname = 'WIWITBANKSYNC_MATCH_'.$code;

	print '<tr class="oddeven">';
	print '<td>';
	print '<label for="'.$constname.'">'.$langs->trans($info['label']).'</label>';
	if (!empty($info['desc'])) {
		print '<br><span class="opacitymedium small">'.$langs->transnoentities($info['desc']).'</span>';
	}
	print '</td>';
	print '<td class="center" width="100">';
	print ajax_constantonoff($constname, array(), $conf->entity, 0, 0, 1, 0, 0, 0, '', 'wiwitbanksync');
	print '</td>';
	print '<td class="right">';
	// Show reliability stars
	$stars = str_repeat('⭐', $info['reliability']);
	print '<span class="opacitymedium" title="'.$langs->trans("Reliability").'">'.$stars.'</span>';
	print '</td>';
	print '</tr>';
}

print '</table>';

print '<br>';

// Action buttons
print '<div class="center">';

// Test connection button
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" style="display:inline-block;">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="test_connection">';
print '<input type="submit" class="button" value="'.$langs->trans("TestConnection").'">';
print '</form>';

print '</div>';

// Maintenance section
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("Maintenance").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>';
print '<strong>'.$langs->trans("FetchAllTransactions").'</strong>';
print '<br><span class="opacitymedium small">'.$langs->trans("FetchAllTransactionsDesc").'</span>';
print '</td>';
print '<td class="right">';
print '<a class="button" href="'.$_SERVER['PHP_SELF'].'?action=fetchall&token='.newToken().'">'.$langs->trans("FetchAllTransactions").'</a>';
print '</td>';
print '</tr>';

print '</table>';

// Connection status
$ebApi = new EnableBankingAPI($db);
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("ConnectionStatus").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("Configuration").'</td>';
print '<td>';
if ($ebApi->isConfigured()) {
	print '<span class="badge badge-status4">'.$langs->trans("Configured").'</span>';
} else {
	print '<span class="badge badge-status8">'.$langs->trans("NotConfigured").'</span> <span class="opacitymedium small">'.dol_escape_htmltag($ebApi->error).'</span>';
}
print '</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>API Enable Banking</td>';
print '<td>'.dol_escape_htmltag($ebApi->getMiddlewareUrl()).'</td>';
print '</tr>';

dol_include_once('/wiwitbanksync/class/paypalbankapi.class.php');
$ppApi = new PaypalBankApi($db);
print '<tr class="oddeven">';
print '<td>API PayPal</td>';
print '<td>';
if ($ppApi->isConfigured()) {
	print '<span class="badge badge-status4">'.$langs->trans("Configured").'</span> '.dol_escape_htmltag($ppApi->getMiddlewareUrl());
} else {
	print '<span class="badge badge-status8">'.$langs->trans("NotConfigured").'</span> <a href="'.dol_buildpath('/wiwitbanksync/admin/paypal.php', 1).'">'.$langs->trans("GoToSetup").'</a>';
}
print '</td>';
print '</tr>';

dol_include_once('/wiwitbanksync/class/stripebankapi.class.php');
$stApi = new StripeBankApi($db);
print '<tr class="oddeven">';
print '<td>API Stripe</td>';
print '<td>';
if ($stApi->isConfigured()) {
	print '<span class="badge badge-status4">'.$langs->trans("Configured").'</span> '.dol_escape_htmltag($stApi->getMiddlewareUrl().' ('.$stApi->getMode().')');
} else {
	print '<span class="badge badge-status8">'.$langs->trans("NotConfigured").'</span> <a href="'.dol_buildpath('/wiwitbanksync/admin/stripe.php', 1).'">'.$langs->trans("GoToSetup").'</a>';
}
print '</td>';
print '</tr>';

print '</table>';

// End of page
print dol_get_fiche_end();

llxFooter();
$db->close();
