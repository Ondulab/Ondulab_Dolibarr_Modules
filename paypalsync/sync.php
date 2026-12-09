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
 * PayPal Sync - Page de synchronisation manuelle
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

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/paypalsync/lib/paypalsync.lib.php');
dol_include_once('/paypalsync/class/paypal_api.class.php');

$langs->loadLangs(array("banks", "paypalsync@paypalsync"));

if (empty($user->rights->paypalsync->sync)) accessforbidden();

$action = GETPOST('action', 'aZ09');

// Determine last sync info
$lastSync = getDolGlobalString('PAYPALSYNC_LAST_SYNC', '');
$hasLastSync = !empty($lastSync);

$results = null;

if ($action == 'sync') {
	$bankAccountId = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);

	// Determine start and end timestamps
	// - If never synced before: user must provide a start date; end date = now
	// - If already synced: start = last sync timestamp; end = now
	$nowTS = time();
	$startTS = false;
	$endTS = $nowTS;

	// PayPal Transaction Search API a un délai d'indexation (~3h) :
	// les transactions très récentes ne sont pas encore disponibles.
	// On recule donc systématiquement la fenêtre de quelques heures
	// pour rattraper la latence. Les doublons sont filtrés via le log.
	$paypalDelay = 4 * 3600; // 4h de marge

	if ($hasLastSync) {
		$startTS = strtotime($lastSync) - $paypalDelay; // overlap pour couvrir la latence
	} else {
		$startDate = GETPOST('start_date', 'alpha');
		if (!empty($startDate)) {
			$startTS = strtotime($startDate);
		}
	}

	// On vise une date de fin antérieure de ~3h afin de rester dans la fenêtre
	// indexée par PayPal (sinon HTTP 404 "Data for the given start date is not available")
	$endTS = $nowTS - 3 * 3600;

	if (empty($bankAccountId)) {
		setEventMessages('Aucun compte bancaire configuré. Allez dans Configuration > PayPal Sync.', null, 'errors');
	} elseif ($startTS === false || empty($startTS)) {
		setEventMessages('Veuillez sélectionner une date de début.', null, 'errors');
	} elseif ($endTS - $startTS < 60) {
		setEventMessages('La synchronisation a déjà été effectuée il y a moins de quelques heures. PayPal nécessite ~3h pour indexer les nouvelles transactions. Réessayez plus tard.', null, 'warnings');
	} else {
		// Safety: don't allow start > end
		if ($startTS > $endTS) {
			$startTS = $endTS - 3600; // fallback to 1h before end
		}

		// ISO 8601 UTC dates with seconds precision (PayPal API requires Z format)
		if ($hasLastSync) {
			// Use exact last sync timestamp as start (preserve hour/minute/second)
			$startISO = gmdate('Y-m-d\TH:i:s\Z', $startTS);
		} else {
			// First sync: start at midnight UTC of the selected day
			$startISO = gmdate('Y-m-d\T00:00:00\Z', $startTS);
		}
		$endISO = gmdate('Y-m-d\TH:i:s\Z', $endTS);

		$api = new PaypalApi($db);
		$results = $api->syncToDolibarr($startISO, $endISO, $bankAccountId);

		if (!empty($results['errors'])) {
			setEventMessages(null, $results['errors'], 'errors');
		}
		if ($results['imported'] > 0) {
			setEventMessages($results['imported'].' transaction(s) importée(s) dans Dolibarr', null, 'mesgs');
		}
		if ($results['skipped_duplicate'] > 0) {
			setEventMessages($results['skipped_duplicate'].' doublon(s) ignoré(s)', null, 'warnings');
		}

		// Refresh last sync info after a successful run
		$lastSync = getDolGlobalString('PAYPALSYNC_LAST_SYNC', '');
		$hasLastSync = !empty($lastSync);
	}
}

// Defaults
$defaultStart = date('Y-m-d', strtotime('-30 days'));

llxHeader('', 'PayPal Sync - Synchronisation');

print load_fiche_titre('🔄 Synchronisation PayPal', '', 'payment');

// Check configuration
$clientId = getDolGlobalString('PAYPALSYNC_CLIENT_ID', '');
$bankAccountId = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);

if (empty($clientId) || empty($bankAccountId)) {
	print '<div class="warning">';
	print '⚠️ Le module n\'est pas encore configuré. ';
	print '<a href="'.dol_buildpath('/paypalsync/admin/setup.php', 1).'">Configurer maintenant</a>';
	print '</div>';
	llxFooter();
	$db->close();
	exit;
}

// Sync form
print '<div class="fichecenter">';
print '<form method="POST" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="sync">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="2">Période à synchroniser</td>';
print '</tr>';

// PayPal API impose un délai d'indexation (~3h)
$displayEnd = dol_now() - 3 * 3600;

if ($hasLastSync) {
	// Already synced: show the auto-computed range, no input required
	print '<tr class="oddeven">';
	print '<td class="titlefieldmiddle">Depuis</td>';
	print '<td><strong>'.dol_print_date(strtotime($lastSync) - 4 * 3600, 'dayhour').'</strong>';
	print ' <span class="opacitymedium">(dernière synchro − marge 4h)</span></td>';
	print '</tr>';

	print '<tr class="oddeven">';
	print '<td>Jusqu\'à</td>';
	print '<td><strong>'.dol_print_date($displayEnd, 'dayhour').'</strong> <span class="opacitymedium">(maintenant − 3h, délai d\'indexation PayPal)</span></td>';
	print '</tr>';
} else {
	// First sync: only ask for start date (end = now - 3h)
	print '<tr class="oddeven">';
	print '<td class="titlefieldmiddle">Date de début</td>';
	print '<td><input type="date" name="start_date" value="'.GETPOST('start_date', 'alpha', 1, null, null, $defaultStart).'" required>';
	print ' <span class="opacitymedium">(première synchronisation)</span></td>';
	print '</tr>';

	print '<tr class="oddeven">';
	print '<td>Date de fin</td>';
	print '<td><strong>'.dol_print_date($displayEnd, 'dayhour').'</strong> <span class="opacitymedium">(maintenant − 3h, délai d\'indexation PayPal)</span></td>';
	print '</tr>';
}

print '</table>';
print '<div class="opacitymedium" style="margin-top:5px;font-size:0.9em;">';
print 'ℹ️ PayPal nécessite environ 3h pour rendre une nouvelle transaction disponible via son API Transaction Search. Les transactions des dernières 3h apparaîtront à la prochaine synchronisation.';
print '</div>';

print '<br><div class="center">';
print '<input type="submit" class="button button-save" value="🔄 Lancer la synchronisation">';
print '</div>';
print '</form>';

// Display results if we just synced
if ($results !== null) {
	print '<br>';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td colspan="2">Résultat de la synchronisation</td>';
	print '</tr>';

	print '<tr class="oddeven"><td>Transactions trouvées sur PayPal</td><td><strong>'.$results['total_fetched'].'</strong></td></tr>';
	print '<tr class="oddeven"><td>✅ Importées dans Dolibarr</td><td><strong style="color:green">'.$results['imported'].'</strong></td></tr>';
	print '<tr class="oddeven"><td>⏭️ Doublons ignorés</td><td>'.$results['skipped_duplicate'].'</td></tr>';
	print '<tr class="oddeven"><td>⏭️ Ignorées (statut non valide)</td><td>'.$results['skipped_status'].'</td></tr>';

	print '</table>';

	// Transaction details
	if (!empty($results['transactions'])) {
		print '<br>';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<td>ID Transaction</td>';
		print '<td>Date</td>';
		print '<td>Payeur</td>';
		print '<td>Type</td>';
		print '<td class="right">Montant</td>';
		print '<td class="right">Frais</td>';
		print '<td>Statut</td>';
		print '</tr>';

		foreach ($results['transactions'] as $tx) {
			print '<tr class="oddeven">';
			print '<td><code>'.dol_escape_htmltag($tx['transaction_id']).'</code></td>';
			print '<td>'.dol_print_date(strtotime($tx['date']), 'dayhour').'</td>';
			print '<td>'.htmlspecialchars($tx['payer_name']);
			if (!empty($tx['payer_email'])) print ' <span class="opacitymedium">('.dol_escape_htmltag($tx['payer_email']).')</span>';
			print '</td>';
			print '<td>'.htmlspecialchars($tx['type']).'</td>';

			$amountClass = $tx['amount'] >= 0 ? 'amountpaymentcomplete' : 'amountremaintopay';
			print '<td class="right nowraponall"><span class="'.$amountClass.'">'.paypalsyncFormatAmount($tx['amount'], $tx['currency']).'</span></td>';
			print '<td class="right nowraponall opacitymedium">'.($tx['fee'] != 0 ? paypalsyncFormatAmount($tx['fee'], $tx['currency']) : '-').'</td>';
			print '<td>'.paypalsyncStatusBadge($tx['status']).'</td>';
			print '</tr>';
		}

		print '</table>';
	}
}

// Last sync info
if ($hasLastSync) {
	print '<br><div class="opacitymedium">Dernière synchronisation : '.dol_print_date(strtotime($lastSync), 'dayhour').'</div>';
}

print '</div>'; // fichecenter

llxFooter();
$db->close();
