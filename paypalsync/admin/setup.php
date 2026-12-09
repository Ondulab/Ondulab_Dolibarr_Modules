<?php
/* Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 *
 * PayPal Sync - Configuration page
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include $_SERVER['CONTEXT_DOCUMENT_ROOT'] . '/main.inc.php';
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . '/main.inc.php')) {
	$res = @include substr($tmp, 0, ($i + 1)) . '/main.inc.php';
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . '/main.inc.php')) {
	$res = @include dirname(substr($tmp, 0, ($i + 1))) . '/main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/paypalsync/lib/paypalsync.lib.php');
dol_include_once('/paypalsync/class/paypal_api.class.php');

$langs->loadLangs(array("admin", "paypalsync@paypalsync"));

if (!$user->admin) accessforbidden();

$action = GETPOST('action', 'aZ09');

// Actions
if ($action == 'update') {
	$error = 0;

	$clientId = GETPOST('PAYPALSYNC_CLIENT_ID', 'alpha');
	$clientSecret = GETPOST('PAYPALSYNC_CLIENT_SECRET', 'alpha');
	if ($clientSecret === '********') {
		$clientSecret = getDolGlobalString('PAYPALSYNC_CLIENT_SECRET');
	}
	$bankAccount = GETPOST('PAYPALSYNC_BANK_ACCOUNT', 'int');
	$sandboxMode = GETPOST('PAYPALSYNC_SANDBOX_MODE', 'int');

	if (empty($clientId)) {
		setEventMessages('Client ID obligatoire', null, 'errors');
		$error++;
	}
	if (empty($clientSecret)) {
		setEventMessages('Client Secret obligatoire', null, 'errors');
		$error++;
	}
	if (empty($bankAccount)) {
		setEventMessages('Compte bancaire obligatoire', null, 'errors');
		$error++;
	}

	if (!$error) {
		dolibarr_set_const($db, 'PAYPALSYNC_CLIENT_ID', $clientId, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'PAYPALSYNC_CLIENT_SECRET', $clientSecret, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'PAYPALSYNC_BANK_ACCOUNT', $bankAccount, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($db, 'PAYPALSYNC_SANDBOX_MODE', $sandboxMode ? '1' : '0', 'chaine', 0, '', $conf->entity);

		setEventMessages('Configuration sauvegardée', null, 'mesgs');
	}
}

if ($action == 'testconnection') {
	$api = new PaypalApi($db);
	$result = $api->testConnection();

	if ($result !== false) {
		$msg = '✅ Connexion PayPal réussie !<br>';
		$msg .= '• Mode : <strong>'.$result['mode'].'</strong><br>';
		$msg .= '• Transactions (dernières 24h) : <strong>'.$result['total_transactions'].'</strong><br>';
		$msg .= '• Compte : <strong>'.$result['account_number'].'</strong>';
		setEventMessages($msg, null, 'mesgs');
	} else {
		setEventMessages('❌ Erreur de connexion : '.$api->error, null, 'errors');
	}
}

// Page
$page_name = "PayPal Sync - Configuration";
llxHeader('', $page_name);

$head = paypalsyncAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', 'PayPal Sync', -1, 'payment');

print '<div class="fichecenter">';

// Info banner
print '<div class="info">';
print 'Ce module synchronise automatiquement les transactions de votre compte PayPal dans Dolibarr.<br>';
print 'Vous avez besoin d\'un <strong>Client ID</strong> et <strong>Client Secret</strong> de l\'API REST PayPal.<br>';
print '👉 <a href="https://developer.paypal.com/dashboard/applications/live" target="_blank">Obtenir vos identifiants sur developer.paypal.com</a>';
print '</div>';
print '<br>';

// Configuration form
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';

// Header
print '<tr class="liste_titre">';
print '<td class="titlefieldmiddle">Paramètre</td>';
print '<td>Valeur</td>';
print '<td>Description</td>';
print '</tr>';

// Client ID
print '<tr class="oddeven">';
print '<td class="fieldrequired">Client ID PayPal</td>';
print '<td><input type="text" name="PAYPALSYNC_CLIENT_ID" class="minwidth400" value="'.getDolGlobalString('PAYPALSYNC_CLIENT_ID').'"></td>';
print '<td class="opacitymedium">Client ID de votre application REST API PayPal</td>';
print '</tr>';

// Client Secret
print '<tr class="oddeven">';
print '<td class="fieldrequired">Client Secret PayPal</td>';
print '<td><input type="password" name="PAYPALSYNC_CLIENT_SECRET" class="minwidth400" value="'.(getDolGlobalString('PAYPALSYNC_CLIENT_SECRET') ? '********' : '').'" autocomplete="new-password"></td>';
print '<td class="opacitymedium">Client Secret (ne sera pas affiché en clair)</td>';
print '</tr>';

// Bank Account
$bankAccounts = paypalsyncGetBankAccounts($db);
$currentAccount = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);

print '<tr class="oddeven">';
print '<td class="fieldrequired">Compte bancaire Dolibarr</td>';
print '<td>';
print '<select name="PAYPALSYNC_BANK_ACCOUNT" class="minwidth300">';
print '<option value="">-- Sélectionner --</option>';
foreach ($bankAccounts as $id => $label) {
	$selected = ($id == $currentAccount) ? ' selected' : '';
	print '<option value="'.$id.'"'.$selected.'>'.htmlspecialchars($label).'</option>';
}
print '</select>';
print '</td>';
print '<td class="opacitymedium">Compte où seront enregistrées les transactions PayPal (ex: PAYPAL)</td>';
print '</tr>';

// Sandbox mode
print '<tr class="oddeven">';
print '<td>Mode Sandbox (test)</td>';
print '<td>';
$sandboxChecked = getDolGlobalInt('PAYPALSYNC_SANDBOX_MODE', 0) ? ' checked' : '';
print '<input type="checkbox" name="PAYPALSYNC_SANDBOX_MODE" value="1"'.$sandboxChecked.'>';
print ' Activer le mode test (sandbox)';
print '</td>';
print '<td class="opacitymedium">Utilisez le mode sandbox pour tester sans affecter votre vrai compte</td>';
print '</tr>';

// Last sync info
$lastSync = getDolGlobalString('PAYPALSYNC_LAST_SYNC', '');
print '<tr class="oddeven">';
print '<td>Dernière synchronisation</td>';
print '<td>';
if (!empty($lastSync)) {
	print '<strong>'.dol_print_date(strtotime($lastSync), 'dayhour').'</strong>';
} else {
	print '<span class="opacitymedium">Jamais synchronisé</span>';
}
print '</td>';
print '<td class="opacitymedium"></td>';
print '</tr>';

print '</table>';

print '<br>';
print '<div class="center">';
print '<input type="submit" class="button button-save" value="Sauvegarder">';
print '</div>';

print '</form>';

// Test connection button
print '<br>';
print '<div class="center">';
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'" style="display:inline">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="testconnection">';
print '<input type="submit" class="button" value="🔌 Tester la connexion PayPal">';
print '</form>';

// Quick sync link
print '&nbsp;&nbsp;';
print '<a href="'.dol_buildpath('/paypalsync/sync.php', 1).'" class="button">🔄 Synchroniser maintenant</a>';
print '</div>';

// Help section
print '<br><br>';
print '<div class="titre">📖 Comment obtenir les identifiants API REST PayPal</div>';
print '<div class="opacitymedium" style="max-width:800px; padding:10px;">';
print '<ol>';
print '<li>Allez sur <a href="https://developer.paypal.com/dashboard/" target="_blank">developer.paypal.com/dashboard</a></li>';
print '<li>Connectez-vous avec votre compte PayPal Business</li>';
print '<li>Cliquez sur <strong>"Apps & Credentials"</strong></li>';
print '<li>Sélectionnez <strong>"Live"</strong> (pas Sandbox)</li>';
print '<li>Cliquez sur <strong>"Create App"</strong> → nommez-la "Dolibarr Sync"</li>';
print '<li>Cochez la permission <strong>"Transaction Search"</strong> et sauvegardez</li>';
print '<li>Copiez le <strong>Client ID</strong> et <strong>Secret</strong> dans les champs ci-dessus</li>';
print '</ol>';
print '</div>';

print '</div>'; // fichecenter

print dol_get_fiche_end();

llxFooter();
$db->close();
