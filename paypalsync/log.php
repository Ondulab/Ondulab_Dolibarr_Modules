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
 * PayPal Sync - Historique des transactions synchronisées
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
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

dol_include_once('/paypalsync/lib/paypalsync.lib.php');
dol_include_once('/paypalsync/class/paypal_api.class.php');

$langs->loadLangs(array("banks", "paypalsync@paypalsync"));

if (empty($user->rights->paypalsync->read)) accessforbidden();

$page = GETPOST('page', 'int') ?: 0;
$limit = 50;
$offset = $page * $limit;

$api = new PaypalApi($db);
$total = $api->countSyncHistory();
$entries = $api->getSyncHistory($limit, $offset);

llxHeader('', 'PayPal Sync - Historique');

print load_fiche_titre('📋 Historique des synchronisations PayPal', '', 'payment');

print '<div class="fichecenter">';

if (empty($entries)) {
	print '<div class="opacitymedium">Aucune transaction synchronisée pour le moment.</div>';
	print '<br><a href="'.dol_buildpath('/paypalsync/sync.php', 1).'" class="button">🔄 Lancer une synchronisation</a>';
} else {
	print '<div class="opacitymedium">'.$total.' transaction(s) synchronisée(s) au total</div><br>';

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>ID PayPal</td>';
	print '<td>Date PayPal</td>';
	print '<td>Payeur</td>';
	print '<td>Type</td>';
	print '<td class="right">Montant</td>';
	print '<td class="right">Frais</td>';
	print '<td>Statut</td>';
	print '<td>Synchronisé le</td>';
	print '</tr>';

	foreach ($entries as $entry) {
		print '<tr class="oddeven">';
		print '<td><code>'.$entry->paypal_transaction_id.'</code></td>';
		print '<td>'.dol_print_date(strtotime($entry->paypal_date), 'dayhour').'</td>';
		print '<td>'.htmlspecialchars($entry->paypal_payer_name);
		if (!empty($entry->paypal_payer_email)) {
			print ' <span class="opacitymedium">('.htmlspecialchars($entry->paypal_payer_email).')</span>';
		}
		print '</td>';
		print '<td>'.htmlspecialchars($entry->paypal_type).'</td>';

		$amountClass = $entry->paypal_amount >= 0 ? 'amountpaymentcomplete' : 'amountremaintopay';
		print '<td class="right nowraponall"><span class="'.$amountClass.'">'.paypalsyncFormatAmount($entry->paypal_amount, $entry->paypal_currency).'</span></td>';
		print '<td class="right nowraponall opacitymedium">'.($entry->paypal_fee != 0 ? paypalsyncFormatAmount($entry->paypal_fee, $entry->paypal_currency) : '-').'</td>';
		print '<td>'.paypalsyncStatusBadge($entry->paypal_status).'</td>';
		print '<td>'.dol_print_date(strtotime($entry->date_sync), 'dayhour').'</td>';
		print '</tr>';
	}

	print '</table>';

	// Pagination
	if ($total > $limit) {
		$totalPages = ceil($total / $limit);
		print '<div class="center" style="padding:10px;">';
		for ($i = 0; $i < $totalPages; $i++) {
			if ($i == $page) {
				print '<strong>'.($i + 1).'</strong> ';
			} else {
				print '<a href="'.$_SERVER["PHP_SELF"].'?page='.$i.'">'.($i + 1).'</a> ';
			}
		}
		print '</div>';
	}
}

print '</div>';

llxFooter();
$db->close();
