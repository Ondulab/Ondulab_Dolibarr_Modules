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
 * PayPal Sync - Liste des transactions à lettrer (style Ponto)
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

global $langs, $user, $db, $conf;

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formother.class.php';
dol_include_once('/paypalsync/lib/paypalsync.lib.php');
dol_include_once('/paypalsync/class/paypal_api.class.php');

$langs->loadLangs(array("banks", "bills", "paypalsync@paypalsync"));

if (!$user->admin) accessforbidden();

// Ensure status column exists in log table
$sql_check = "SHOW COLUMNS FROM ".MAIN_DB_PREFIX."paypalsync_log LIKE 'status'";
$res_check = $db->query($sql_check);
if ($res_check && $db->num_rows($res_check) == 0) {
	$db->query("ALTER TABLE ".MAIN_DB_PREFIX."paypalsync_log ADD COLUMN status VARCHAR(20) DEFAULT 'pending' NOT NULL");
	$db->query("ALTER TABLE ".MAIN_DB_PREFIX."paypalsync_log ADD COLUMN reconcile_type VARCHAR(30) DEFAULT NULL");
	// Mark already-reconciled lines
	$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'reconciled' WHERE fk_bank_line IN (SELECT bu.fk_bank FROM ".MAIN_DB_PREFIX."bank_url bu WHERE bu.type IN ('payment','payment_supplier'))");
}

// Parameters
$action = GETPOST('action', 'aZ09');
$massaction = GETPOST('massaction', 'alpha');
$status_filter = GETPOST('status_filter', 'alpha');
$search_label = GETPOST('search_label', 'alpha');
$search_amount_min = GETPOST('search_amount_min', 'alpha');
$search_amount_max = GETPOST('search_amount_max', 'alpha');

$allowed_statuses = array('pending', 'reconciled', 'ignored', 'all', '');
if (!in_array($status_filter, $allowed_statuses)) $status_filter = 'pending';

$sortfield = GETPOST('sortfield', 'aZ09comma') ?: 'l.paypal_date';
$sortorder = GETPOST('sortorder', 'aZ09comma') ?: 'DESC';
$page = GETPOST('page', 'int') ?: 0;
$limit = GETPOST('limit', 'int') ?: ($conf->liste_limit ?: 20);
$offset = $limit * $page;

$form = new Form($db);
$api = new PaypalApi($db);
$bankAccountId = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);

/*
 * Actions
 */

// Ignore single transaction
if ($action == 'ignore' && GETPOST('id', 'int') > 0) {
	$transid = GETPOST('id', 'int');
	$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'ignored' WHERE rowid = ".intval($transid));
	setEventMessages('Transaction ignorée', null, 'mesgs');
	header("Location: ".$_SERVER['PHP_SELF']."?status_filter=".$status_filter);
	exit;
}

// Mass ignore
if ($massaction == 'ignore') {
	$toselect = GETPOST('toselect', 'array');
	if (is_array($toselect) && count($toselect) > 0) {
		$count = 0;
		foreach ($toselect as $transid) {
			$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'ignored' WHERE rowid = ".intval($transid));
			$count++;
		}
		setEventMessages($count.' transaction(s) ignorée(s)', null, 'mesgs');
	}
	header("Location: ".$_SERVER['PHP_SELF']."?status_filter=".$status_filter);
	exit;
}

/*
 * View
 */

$title = 'Transactions PayPal à lettrer';
llxHeader('', $title);

print load_fiche_titre($title, '', 'payment');

// Build SQL query
$sql = "SELECT l.rowid, l.paypal_transaction_id, l.paypal_date, l.paypal_amount, l.paypal_currency,";
$sql .= " l.paypal_fee, l.paypal_status as pp_status, l.paypal_type, l.paypal_payer_name, l.paypal_payer_email,";
$sql .= " l.paypal_description, l.fk_bank_line, l.status, l.reconcile_type,";
$sql .= " ba.ref as account_ref, ba.label as account_label";
$sql .= " FROM ".MAIN_DB_PREFIX."paypalsync_log as l";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON l.fk_account = ba.rowid";
$sql .= " WHERE l.entity = ".intval($conf->entity);

// Status filter
if ($status_filter == 'pending' || empty($status_filter)) {
	$sql .= " AND l.status = 'pending'";
} elseif ($status_filter == 'reconciled') {
	$sql .= " AND l.status = 'reconciled'";
} elseif ($status_filter == 'ignored') {
	$sql .= " AND l.status = 'ignored'";
}

if (!empty($search_label)) {
	$sql .= " AND (l.paypal_payer_name LIKE '%".$db->escape($search_label)."%' OR l.paypal_description LIKE '%".$db->escape($search_label)."%')";
}
if ($search_amount_min !== '' && is_numeric($search_amount_min)) {
	$sql .= " AND l.paypal_amount >= ".floatval($search_amount_min);
}
if ($search_amount_max !== '' && is_numeric($search_amount_max)) {
	$sql .= " AND l.paypal_amount <= ".floatval($search_amount_max);
}

// Count total
$sqlcount = preg_replace('/^SELECT .* FROM/', 'SELECT COUNT(*) as total FROM', $sql);
$resqlcount = $db->query($sqlcount);
$nbtotalofrecords = 0;
if ($resqlcount) {
	$objcount = $db->fetch_object($resqlcount);
	$nbtotalofrecords = $objcount ? $objcount->total : 0;
}

$sql .= " ORDER BY ".$sortfield." ".$sortorder;
$sql .= " LIMIT ".intval($limit)." OFFSET ".intval($offset);

// Form
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" name="search_form">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="sortfield" value="'.$sortfield.'">';
print '<input type="hidden" name="sortorder" value="'.$sortorder.'">';

print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';

// Filter row
print '<tr class="liste_titre_filter">';

// Checkbox
print '<td class="liste_titre center maxwidthsearch">';
print $form->showFilterAndCheckAddButtons(0);
print '</td>';

// Account
print '<td class="liste_titre"></td>';

// Date
print '<td class="liste_titre"></td>';

// Label filter
print '<td class="liste_titre">';
print '<input type="text" class="flat maxwidth150" name="search_label" value="'.dol_escape_htmltag($search_label).'">';
print '</td>';

// Counterpart
print '<td class="liste_titre"></td>';

// Amount filter
print '<td class="liste_titre right">';
print '<input type="text" class="flat maxwidth50" name="search_amount_min" placeholder="Min" value="'.dol_escape_htmltag($search_amount_min).'">';
print ' - ';
print '<input type="text" class="flat maxwidth50" name="search_amount_max" placeholder="Max" value="'.dol_escape_htmltag($search_amount_max).'">';
print '</td>';

// Correspondance
print '<td class="liste_titre"></td>';

// Status filter
print '<td class="liste_titre center">';
$status_options = array(
	'pending' => 'En attente',
	'reconciled' => 'Lettré',
	'ignored' => 'Ignoré',
	'all' => 'Tous',
);
print $form->selectarray('status_filter', $status_options, $status_filter ?: 'pending', 0, 0, 0, '', 0, 0, 0, '', 'minwidth100');
print '</td>';

// Actions / Search button
print '<td class="liste_titre center">';
print '<input type="submit" class="button" value="RECHERCHER">';
print '</td>';

print '</tr>';

// Header row
print '<tr class="liste_titre">';
print '<td class="center maxwidthsearch"><input type="checkbox" id="checkallbox" onclick="$(\'input[name=\\\'toselect[]\\\']\').prop(\'checked\', this.checked);"></td>';
print_liste_field_titre("Compte bancaire", $_SERVER['PHP_SELF'], "ba.ref", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Date", $_SERVER['PHP_SELF'], "l.paypal_date", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Libellé", $_SERVER['PHP_SELF'], "l.paypal_description", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Contrepartie", $_SERVER['PHP_SELF'], "l.paypal_payer_name", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Montant", $_SERVER['PHP_SELF'], "l.paypal_amount", "", "", 'class="right"', $sortfield, $sortorder);
print_liste_field_titre("Correspondance", $_SERVER['PHP_SELF'], "", "", "", 'class="center"', $sortfield, $sortorder);
print_liste_field_titre("État", $_SERVER['PHP_SELF'], "l.status", "", "", 'class="center"', $sortfield, $sortorder);
print_liste_field_titre("Actions", $_SERVER['PHP_SELF'], "", "", "", 'class="center"', $sortfield, $sortorder);
print '</tr>';

$resql = $db->query($sql);
if ($resql) {
	$num = $db->num_rows($resql);

	if ($num == 0) {
		print '<tr class="oddeven"><td colspan="9" class="opacitymedium">Aucune transaction à lettrer.</td></tr>';
	}

	$accountCache = array();
	$i = 0;
	while ($i < $num) {
		$obj = $db->fetch_object($resql);

		print '<tr class="oddeven">';

		// Checkbox
		print '<td class="center">';
		if ($obj->status == 'pending') {
			print '<input type="checkbox" name="toselect[]" value="'.$obj->rowid.'">';
		}
		print '</td>';

		// Bank account
		print '<td>';
		if (!isset($accountCache[$bankAccountId])) {
			$accountCache[$bankAccountId] = new Account($db);
			$accountCache[$bankAccountId]->fetch($bankAccountId);
		}
		print $accountCache[$bankAccountId]->getNomUrl(1);
		print '</td>';

		// Date
		print '<td>'.dol_print_date(strtotime($obj->paypal_date), 'day').'</td>';

		// Label
		print '<td>';
		$label = !empty($obj->paypal_description) ? $obj->paypal_description : $obj->paypal_type;
		print '<span title="'.dol_escape_htmltag($label).'">'.dol_trunc(dol_escape_htmltag($label), 50).'</span>';
		if (!empty($obj->paypal_payer_email)) {
			print '<br><small class="opacitymedium">'.dol_escape_htmltag($obj->paypal_payer_email).'</small>';
		}
		print '</td>';

		// Counterpart (payer name)
		print '<td>';
		if (!empty($obj->paypal_payer_name)) {
			print dol_escape_htmltag($obj->paypal_payer_name);
		}
		print '</td>';

		// Amount
		print '<td class="right nowrap">';
		if ($obj->paypal_amount > 0) {
			print '<span class="amount" style="color: green;">+'.price($obj->paypal_amount).'</span>';
		} else {
			print '<span class="amount" style="color: red;">'.price($obj->paypal_amount).'</span>';
		}
		print '</td>';

		// Correspondance (suggested match)
		print '<td class="center nowrap">';
		if ($obj->status == 'pending' && $obj->fk_bank_line > 0) {
			// Try to find a matching invoice
			$bankLine = new stdClass();
			$bankLine->rowid = $obj->fk_bank_line;
			$bankLine->amount = $obj->paypal_amount;
			$bankLine->label = $obj->paypal_description;
			$bankLine->paypal_payer_email = $obj->paypal_payer_email;
			$bankLine->paypal_description = $obj->paypal_description;

			$match = $api->findInvoiceMatch($bankLine);
			if ($match !== false) {
				if ($match->invoice_type == 'customer') {
					$inv = new Facture($db);
					if ($inv->fetch($match->rowid) > 0) {
						print $inv->getNomUrl(1);
					}
				} else {
					$inv = new FactureFournisseur($db);
					if ($inv->fetch($match->rowid) > 0) {
						print $inv->getNomUrl(1);
					}
				}
			} else {
				print '<span class="opacitymedium">-</span>';
			}
		} elseif ($obj->status == 'reconciled') {
			print '<span class="opacitymedium">✓</span>';
		} else {
			print '<span class="opacitymedium">-</span>';
		}
		print '</td>';

		// Status
		print '<td class="center">';
		if ($obj->status == 'pending') {
			print '<span class="badge badge-status1">En attente</span>';
		} elseif ($obj->status == 'reconciled') {
			$type_label = '';
			if ($obj->reconcile_type == 'customer') $type_label = ' (Client)';
			elseif ($obj->reconcile_type == 'supplier') $type_label = ' (Fournisseur)';
			elseif ($obj->reconcile_type == 'various') $type_label = ' (OD)';
			print '<span class="badge badge-status4">Lettré'.$type_label.'</span>';
		} elseif ($obj->status == 'ignored') {
			print '<span class="badge badge-status8">Ignoré</span>';
		}
		print '</td>';

		// Actions
		print '<td class="center nowrap">';
		if ($obj->status == 'pending') {
			print '<a href="'.dol_buildpath('/paypalsync/reconcile_card.php', 1).'?id='.$obj->rowid.'" class="button buttongen reposition">';
			print 'LETTRER';
			print '</a>';
			print ' ';
			print '<a href="'.$_SERVER['PHP_SELF'].'?action=ignore&id='.$obj->rowid.'&status_filter='.$status_filter.'&token='.newToken().'" class="button buttongen reposition" onclick="return confirm(\'Confirmer l\\\'ignorance de cette transaction ?\');">';
			print 'IGNORER';
			print '</a>';
		} else {
			print '<span class="opacitymedium">Traité</span>';
		}
		print '</td>';

		print '</tr>';
		$i++;
	}
	$db->free($resql);
}

print '</table>';
print '</div>';

// Mass action buttons
if ($nbtotalofrecords > 0) {
	print '<div class="tabsAction">';
	print '<input type="hidden" name="massaction" value="">';
	print '<a class="butAction" href="#" onclick="document.search_form.massaction.value=\'ignore\'; document.search_form.submit(); return false;">Ignorer la sélection</a>';
	print '</div>';
}

print '</form>';

// Pagination
print_barre_liste('', $page, $_SERVER['PHP_SELF'], '&status_filter='.$status_filter.'&search_label='.urlencode($search_label).'&search_amount_min='.urlencode($search_amount_min).'&search_amount_max='.urlencode($search_amount_max), $sortfield, $sortorder, '', $num ?? 0, $nbtotalofrecords, '', 0, '', '', $limit);

llxFooter();
$db->close();
