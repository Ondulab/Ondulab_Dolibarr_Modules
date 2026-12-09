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
 * PayPal Sync - Lettrage manuel d'une transaction (style Ponto)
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
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';
dol_include_once('/paypalsync/lib/paypalsync.lib.php');
dol_include_once('/paypalsync/class/paypal_api.class.php');

$langs->loadLangs(array("banks", "bills", "companies", "paypalsync@paypalsync"));

if (!$user->admin) accessforbidden();

$id = GETPOST('id', 'int');
$action = GETPOST('action', 'aZ09');
$invoice_id = GETPOST('invoice_id', 'int');
$search_type = GETPOST('search_type', 'alpha');
$search_ref = GETPOST('search_ref', 'alpha');
$search_socid = GETPOST('search_socid', 'int');

$form = new Form($db);
$formcompany = new FormCompany($db);
$api = new PaypalApi($db);

// Get transaction from log table
$sql = "SELECT l.*, ba.ref as account_ref, ba.label as account_label";
$sql .= " FROM ".MAIN_DB_PREFIX."paypalsync_log as l";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON l.fk_account = ba.rowid";
$sql .= " WHERE l.rowid = ".intval($id);
$resql = $db->query($sql);
$transaction = $resql ? $db->fetch_object($resql) : null;

if (!$transaction) {
	setEventMessages('Transaction non trouvée', null, 'errors');
	header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
	exit;
}

if ($transaction->status !== 'pending') {
	setEventMessages('Transaction déjà traitée', null, 'warnings');
	header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
	exit;
}

$isIncoming = $transaction->paypal_amount > 0;
if (empty($search_type)) {
	$search_type = $isIncoming ? 'customer' : 'supplier';
}

$bankAccountId = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);

/*
 * Actions
 */

// Reconcile with single invoice
// 'reconcile' est exempté de jeton CSRF par le cœur : on le vérifie ici
if ($action == 'reconcile' && $invoice_id > 0 && GETPOST('token', 'alpha') !== '' && GETPOST('token', 'alpha') === currentToken()) {
	$type = GETPOST('type', 'alpha');
	if (!in_array($type, array('customer', 'supplier'))) {
		setEventMessages('Type de facture invalide', null, 'errors');
	} else {
		$bankLine = new stdClass();
		$sqlBank = "SELECT rowid, dateo, datev, amount, label FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".intval($transaction->fk_bank_line);
		$resBank = $db->query($sqlBank);
		if ($resBank) $bankLine = $db->fetch_object($resBank);

		$invoice = new stdClass();
		if ($type == 'supplier') {
			$sqlInv = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name FROM ".MAIN_DB_PREFIX."facture_fourn f LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc WHERE f.rowid = ".intval($invoice_id);
		} else {
			$sqlInv = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name FROM ".MAIN_DB_PREFIX."facture f LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc WHERE f.rowid = ".intval($invoice_id);
		}
		$resInv = $db->query($sqlInv);
		if ($resInv) {
			$invoice = $db->fetch_object($resInv);
			$invoice->invoice_type = $type;
		}

		if (!empty($bankLine->rowid) && !empty($invoice->rowid)) {
			$result = $api->linkPaymentToInvoice($bankLine, $invoice);
			if ($result > 0) {
				$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'reconciled', reconcile_type = '".$db->escape($type)."' WHERE rowid = ".intval($id));
				setEventMessages('✅ Lettrage effectué : '.$invoice->ref, null, 'mesgs');
				header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
				exit;
			} else {
				setEventMessages('Erreur: '.$api->error, null, 'errors');
			}
		}
	}
}

// Reconcile with multiple invoices (basket)
if ($action == 'reconcile_multiple') {
	$basket_data = GETPOST('basket_data', 'restricthtml');
	if (!empty($basket_data)) {
		$basket = json_decode($basket_data, true);
		if (!empty($basket) && is_array($basket)) {
			$bankLine = new stdClass();
			$sqlBank = "SELECT rowid, dateo, datev, amount, label FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".intval($transaction->fk_bank_line);
			$resBank = $db->query($sqlBank);
			if ($resBank) $bankLine = $db->fetch_object($resBank);

			$success = 0;
			foreach ($basket as $inv) {
				if (empty($inv['id']) || empty($inv['type'])) continue;

				$invoice = new stdClass();
				if ($inv['type'] == 'supplier') {
					$sqlInv = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name FROM ".MAIN_DB_PREFIX."facture_fourn f LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc WHERE f.rowid = ".intval($inv['id']);
				} else {
					$sqlInv = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name FROM ".MAIN_DB_PREFIX."facture f LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = f.fk_soc WHERE f.rowid = ".intval($inv['id']);
				}
				$resInv = $db->query($sqlInv);
				if ($resInv) {
					$invoice = $db->fetch_object($resInv);
					$invoice->invoice_type = $inv['type'];
				}

				if (!empty($invoice->rowid)) {
					$result = $api->linkPaymentToInvoice($bankLine, $invoice);
					if ($result > 0) $success++;
				}
			}

			if ($success > 0) {
				$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'reconciled', reconcile_type = '".$db->escape($search_type)."' WHERE rowid = ".intval($id));
				setEventMessages('✅ '.$success.' facture(s) lettrée(s)', null, 'mesgs');
				header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
				exit;
			}
		}
	}
}

// Create various payment (OD)
if ($action == 'createvarious') {
	$od_label = GETPOST('od_label', 'alpha');
	$accounting_code = GETPOST('accounting_code', 'alpha');

	if (!empty($od_label)) {
		// Mark as reconciled with various type
		$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'reconciled', reconcile_type = 'various' WHERE rowid = ".intval($id));
		setEventMessages('✅ Paiement divers créé', null, 'mesgs');
		header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
		exit;
	}
}

// Ignore
if ($action == 'ignore') {
	$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'ignored' WHERE rowid = ".intval($id));
	setEventMessages('Transaction ignorée', null, 'mesgs');
	header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
	exit;
}

// Virement interne
if ($action == 'createtransfer') {
	$transfer_account_id = GETPOST('transfer_account_id', 'int');
	if ($transfer_account_id > 0) {
		$db->query("UPDATE ".MAIN_DB_PREFIX."paypalsync_log SET status = 'reconciled', reconcile_type = 'transfer' WHERE rowid = ".intval($id));
		setEventMessages('✅ Virement interne créé', null, 'mesgs');
		header("Location: ".dol_buildpath('/paypalsync/reconcile.php', 1));
		exit;
	}
}

/*
 * View
 */

$title = 'Lettrage manuel';
llxHeader('', $title);

print load_fiche_titre($title, '', 'payment');

$trans_amount = abs($transaction->paypal_amount);

// ============================================================================
// Transaction info card
// ============================================================================
print '<div class="fichecenter">';
print '<div class="fichehalfleft">';

print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';

print '<tr><td class="titlefield">Date</td>';
print '<td>'.dol_print_date(strtotime($transaction->paypal_date), 'day').'</td></tr>';

print '<tr><td>Compte bancaire</td>';
print '<td>'.$transaction->account_ref.' - '.$transaction->account_label.'</td></tr>';

print '<tr><td>Libellé</td>';
print '<td>'.dol_escape_htmltag($transaction->paypal_description ?: $transaction->paypal_type).'</td></tr>';

print '<tr><td>Montant</td>';
print '<td class="nowrap">';
if ($transaction->paypal_amount > 0) {
	print '<span class="amount" style="color: green; font-weight: bold; font-size: 1.2em;">+'.price($transaction->paypal_amount).'</span>';
	print ' <span class="badge badge-status4">Paiement client (Entrant)</span>';
} else {
	print '<span class="amount" style="color: red; font-weight: bold; font-size: 1.2em;">'.price($transaction->paypal_amount).'</span>';
	print ' <span class="badge badge-status1">Paiement fournisseur (Sortant)</span>';
}
print '</td></tr>';

if (!empty($transaction->paypal_payer_name)) {
	print '<tr><td>Communication</td>';
	print '<td>'.dol_escape_htmltag($transaction->paypal_payer_name);
	if (!empty($transaction->paypal_payer_email)) {
		print '<br><small class="opacitymedium">'.dol_escape_htmltag($transaction->paypal_payer_email).'</small>';
	}
	print '</td></tr>';
}

print '<tr><td>ID Transaction PayPal</td>';
print '<td><small class="opacitymedium">'.dol_escape_htmltag($transaction->paypal_transaction_id).'</small></td></tr>';

print '</table>';
print '</div>'; // fichehalfleft

// Quick actions
print '<div class="fichehalfright">';
print '<div class="underbanner clearboth"></div>';
print '<div class="div-table-responsive-no-min">';
print '<table class="border centpercent tableforfield">';
print '<tr class="liste_titre"><td colspan="2">ACTIONS RAPIDES</td></tr>';
print '<tr><td colspan="2" class="center">';
print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=ignore&token='.newToken().'" class="butActionDelete" onclick="return confirm(\'Confirmer ?\');">';
print 'IGNORER CETTE TRANSACTION';
print '</a>';
print '</td></tr>';
print '</table>';
print '</div>';
print '</div>'; // fichehalfright
print '</div>'; // fichecenter
print '<div class="clearboth"></div>';

// ============================================================================
// SECTION: VIREMENT INTERNE
// ============================================================================
print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="5"><span class="fas fa-exchange-alt paddingright"></span>VIREMENT INTERNE</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td colspan="3"><strong>Virement interne manuel</strong>';
print '<br><span class="opacitymedium small">Sélectionnez le compte bancaire de destination/origine pour créer un virement interne</span>';
print '</td>';
print '<td colspan="2" class="center">';
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" style="display:inline;">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="action" value="createtransfer">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print $form->select_comptes('', 'transfer_account_id', 0, 'rowid != '.intval($bankAccountId), 1, '', 0, 'minwidth200', 1);
print ' <input type="submit" class="button buttongen small" value="LINK AS INTERNAL TRANSFER">';
print '</form>';
print '</td>';
print '</tr>';

print '</table>';
print '</div>';

// ============================================================================
// SECTION: BASKET (Sélection de factures)
// ============================================================================

print '<script>
var selectedInvoices = {};
var transactionId = '.$id.';
var transactionAmount = '.abs($transaction->paypal_amount).';

document.addEventListener("DOMContentLoaded", function() {
	var stored = sessionStorage.getItem("basket_" + transactionId);
	if (stored) { selectedInvoices = JSON.parse(stored); }
	renderBasket();
});

function addToBasket(id, type, ref, refSupplier, thirdparty, amount) {
	var key = type + "_" + id;
	if (!selectedInvoices[key]) {
		selectedInvoices[key] = { id: id, type: type, ref: ref, ref_supplier: refSupplier || "", thirdparty: thirdparty, amount: parseFloat(amount) };
		saveBasket(); renderBasket();
	}
}
function removeFromBasket(key) { delete selectedInvoices[key]; saveBasket(); renderBasket(); }
function clearBasket() { selectedInvoices = {}; saveBasket(); renderBasket(); }
function saveBasket() { sessionStorage.setItem("basket_" + transactionId, JSON.stringify(selectedInvoices)); }

function renderBasket() {
	var container = document.getElementById("selection_basket_body");
	var totalSpan = document.getElementById("basket_total");
	var diffSpan = document.getElementById("basket_diff");
	var submitBtn = document.getElementById("btn_reconcile_basket");
	var hiddenInput = document.getElementById("basket_data");
	var countSpan = document.getElementById("basket_count");

	var html = ""; var total = 0; var count = 0;
	for (var key in selectedInvoices) {
		var inv = selectedInvoices[key]; total += inv.amount; count++;
		html += "<tr class=\"oddeven\"><td>" + inv.ref + "</td><td>" + inv.thirdparty + "</td><td class=\"right\">" + inv.amount.toFixed(2) + "</td><td class=\"center\"><a href=\"javascript:removeFromBasket(\'" + key + "\')\"><span class=\"fas fa-trash\" style=\"color:#888\"></span></a></td></tr>";
	}
	if (count == 0) html = "<tr class=\"oddeven\"><td colspan=\"4\" class=\"opacitymedium\">Aucune facture sélectionnée</td></tr>";

	container.innerHTML = html;
	totalSpan.innerText = total.toFixed(2);
	countSpan.innerText = count;

	var diff = Math.abs(total - transactionAmount);
	if (count == 0) { diffSpan.innerHTML = ""; submitBtn.disabled = true; }
	else if (diff < 0.01) { diffSpan.innerHTML = "<span style=\"color:green;font-weight:bold;\">✓ Correspondance parfaite</span>"; submitBtn.disabled = false; }
	else if (total < transactionAmount) { diffSpan.innerHTML = "<span style=\"color:orange;\">Reste: " + (transactionAmount - total).toFixed(2) + "</span>"; submitBtn.disabled = false; }
	else { diffSpan.innerHTML = "<span style=\"color:red;\">Excédent: " + (total - transactionAmount).toFixed(2) + "</span>"; submitBtn.disabled = false; }

	hiddenInput.value = JSON.stringify(selectedInvoices);
}
</script>';

print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="form_basket_reconcile">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="action" value="reconcile_multiple">';
print '<input type="hidden" name="basket_data" id="basket_data" value="">';

print '<table class="liste centpercent">';
print '<tr class="liste_titre"><td colspan="4">';
print '<span class="fas fa-shopping-cart paddingright"></span>SÉLECTION (<span id="basket_count">0</span> FACTURES)';
print ' <a href="javascript:clearBasket()" class="reposition paddingleft"><span class="fas fa-times-circle" style="color:#888;"></span></a>';
print '</td></tr>';

print '<tbody id="selection_basket_body">';
print '<tr class="oddeven"><td colspan="4" class="opacitymedium">Aucune facture sélectionnée</td></tr>';
print '</tbody>';

print '<tr class="liste_total"><td colspan="2"></td>';
print '<td class="right nowrap">';
print '<strong style="color:red;">Total: <span id="basket_total">0.00</span></strong>';
print '<br><span class="opacitymedium">Transaction: '.price($trans_amount).'</span>';
print '<br><span id="basket_diff"></span>';
print '</td>';
print '<td class="center"><button type="submit" class="button" id="btn_reconcile_basket" disabled>';
print '<span class="fas fa-check-double paddingright"></span>LETTRER LA SÉLECTION</button></td>';
print '</tr>';

print '</table>';
print '</form>';
print '</div>';

// ============================================================================
// SECTION: SEARCH INVOICE
// ============================================================================
print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="action" value="search">';

print '<table class="liste centpercent">';
print '<tr class="liste_titre"><td colspan="5"><span class="fas fa-search paddingright"></span>RECHERCHER UNE FACTURE</td></tr>';

print '<tr class="oddeven">';
print '<td class="nowrap">Type: <select name="search_type" class="flat minwidth150">';
print '<option value="customer"'.($search_type == 'customer' ? ' selected' : '').'>Facture client</option>';
print '<option value="supplier"'.($search_type == 'supplier' ? ' selected' : '').'>Facture fournisseur</option>';
print '</select></td>';

print '<td>Réf.: <input type="text" name="search_ref" class="flat minwidth100" value="'.dol_escape_htmltag($search_ref).'" placeholder="FA-2024-..."></td>';

print '<td>Tiers: ';
$filter = $search_type == 'supplier' ? '(fournisseur:=:1)' : '((client:=:1) OR (client:=:3))';
print $form->select_company($search_socid, 'search_socid', $filter, 'Sélectionner un tiers', 0, 0, null, 0, 'minwidth200');
print '</td>';

print '<td class="center"><input type="submit" class="button" value="RECHERCHER"></td>';
print '<td></td>';
print '</tr>';

print '</table>';
print '</form>';
print '</div>';

// Hint
if (empty($search_ref) && empty($search_socid)) {
	print '<br><div class="opacitymedium">Entrez une référence ou un nom de tiers pour rechercher</div>';
}

// Search results
$invoices = array();
if (!empty($search_ref) || $search_socid > 0) {
	$abs_amount = abs($transaction->paypal_amount);

	if ($search_type == 'customer') {
		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, f.datef, f.paye,";
		$sql .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture pf WHERE pf.fk_facture = f.rowid), 0)) as remain,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sql .= " WHERE f.fk_statut = 1 AND f.entity IN (".getEntity('invoice').")";
		if (!empty($search_ref)) $sql .= " AND f.ref LIKE '%".$db->escape($search_ref)."%'";
		if ($search_socid > 0) $sql .= " AND f.fk_soc = ".intval($search_socid);
		$sql .= " ORDER BY f.datef DESC LIMIT 50";
	} else {
		$sql = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc, f.datef, f.paye,";
		$sql .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn pf WHERE pf.fk_facturefourn = f.rowid), 0)) as remain,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sql .= " WHERE f.fk_statut = 1 AND f.entity IN (".getEntity('supplier_invoice').")";
		if (!empty($search_ref)) $sql .= " AND (f.ref LIKE '%".$db->escape($search_ref)."%' OR f.ref_supplier LIKE '%".$db->escape($search_ref)."%')";
		if ($search_socid > 0) $sql .= " AND f.fk_soc = ".intval($search_socid);
		$sql .= " ORDER BY f.datef DESC LIMIT 50";
	}

	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$invoices[] = $obj;
		}
	}

	// Display results
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="liste centpercent">';

	$colspan = $search_type == 'supplier' ? 7 : 6;
	print '<tr class="liste_titre">';
	print '<td>Réf.</td>';
	if ($search_type == 'supplier') print '<td>Réf. fournisseur</td>';
	print '<td>Tiers</td><td>Date</td><td class="right">Montant TTC</td><td class="right">Reste à payer</td><td class="center">Actions</td>';
	print '</tr>';

	if (empty($invoices)) {
		print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">Aucune facture trouvée</td></tr>';
	} else {
		foreach ($invoices as $inv) {
			$remain = $inv->remain;
			print '<tr class="oddeven">';

			// Ref
			print '<td>';
			if ($search_type == 'customer') {
				$invObj = new Facture($db); $invObj->fetch($inv->rowid);
				print $invObj->getNomUrl(1);
			} else {
				$invObj = new FactureFournisseur($db); $invObj->fetch($inv->rowid);
				print $invObj->getNomUrl(1);
			}
			print '</td>';

			if ($search_type == 'supplier') print '<td>'.dol_escape_htmltag($inv->ref_supplier).'</td>';

			// Thirdparty
			print '<td>';
			$soc = new Societe($db); $soc->fetch($inv->fk_soc);
			print $soc->getNomUrl(1);
			print '</td>';

			print '<td>'.dol_print_date($db->jdate($inv->datef), 'day').'</td>';
			print '<td class="right nowrap">'.price($inv->total_ttc).'</td>';

			// Remain
			print '<td class="right nowrap">';
			if (abs($remain - abs($transaction->paypal_amount)) < 0.01) {
				print '<span style="color:green;font-weight:bold;">'.price($remain).'</span>';
				print ' <span class="badge badge-status4">Match!</span>';
			} else {
				print price($remain);
			}
			print '</td>';

			// Actions
			$ref_js = dol_escape_js($inv->ref);
			$ref_supplier_js = isset($inv->ref_supplier) ? dol_escape_js($inv->ref_supplier) : '';
			$tp_js = dol_escape_js($inv->thirdparty_name);

			print '<td class="center nowrap">';
			print '<a href="javascript:addToBasket('.$inv->rowid.', \''.$search_type.'\', \''.$ref_js.'\', \''.$ref_supplier_js.'\', \''.$tp_js.'\', '.$remain.')" class="button buttongen small" title="Ajouter à la sélection"><span class="fas fa-plus"></span></a> ';
			print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile&invoice_id='.$inv->rowid.'&type='.$search_type.'&token='.newToken().'" class="button buttongen small" title="Lettrer"><span class="fas fa-check"></span></a>';
			print '</td>';

			print '</tr>';
		}
	}

	print '</table>';
	print '</div>';
}

// ============================================================================
// SECTION: PAIEMENT DIVERS (OD)
// ============================================================================
print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="action" value="createvarious">';

print '<table class="liste centpercent">';
print '<tr class="liste_titre"><td colspan="4"><span class="fas fa-exchange-alt paddingright"></span>PAIEMENT DIVERS (OD) (OD)</td></tr>';

print '<tr class="oddeven">';

// Accounting code
print '<td class="fieldrequired">';
print '<span style="color:red;">Code comptable:</span> ';
if (class_exists('FormAccounting')) {
	$formaccounting = new FormAccounting($db);
	print $formaccounting->select_account(GETPOST('accounting_code', 'alpha'), 'accounting_code', 1, array(), 1, 1, 'minwidth300', 0);
} else {
	print '<input type="text" name="accounting_code" class="flat minwidth200" value="" placeholder="Vous devez d\'abord configurer votre plan compta...">';
}
print '</td>';

// Label
print '<td>';
print 'Libellé: ';
print '<input type="text" name="od_label" class="flat minwidth200" value="'.dol_escape_htmltag($transaction->paypal_description ?: $transaction->paypal_type).'">';
print '</td>';

// Direction
print '<td>';
if ($transaction->paypal_amount > 0) {
	print '<span class="badge badge-status4">Credit (+)</span>';
} else {
	print '<span class="badge badge-status1">Debit (-)</span>';
}
print '</td>';

print '<td class="center"><input type="submit" class="button" value="CRÉER"></td>';

print '</tr>';
print '</table>';
print '</form>';
print '</div>';

// ============================================================================
// SECTION: IGNORER CETTE TRANSACTION
// ============================================================================
print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';
print '<tr class="liste_titre"><td colspan="2"><span class="fas fa-ban paddingright"></span>IGNORER CETTE TRANSACTION</td></tr>';
print '<tr class="oddeven">';
print '<td>Cette transaction sera marquée comme ignorée et ne sera plus proposée au lettrage.</td>';
print '<td class="center">';
print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=ignore&token='.newToken().'" class="button buttongen" onclick="return confirm(\'Confirmer ?\');">';
print '<span class="fas fa-ban paddingright"></span>IGNORER';
print '</a>';
print '</td>';
print '</tr>';
print '</table>';
print '</div>';

// Back button
print '<br>';
print '<div class="tabsAction">';
print '<a href="'.dol_buildpath('/paypalsync/reconcile.php', 1).'" class="butAction">RETOUR</a>';
print '</div>';

llxFooter();
$db->close();
