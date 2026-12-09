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
 * \file       transaction_match.php
 * \ingroup    wiwitbanksync
 * \brief      Manual reconciliation page for a single transaction
 *             Enhanced with fiscal reconciliation, quick invoice creation, and internal transfers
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
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formaccounting.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formcompany.class.php';
dol_include_once('/wiwitbanksync/class/pontosync.class.php');

// Translations
$langs->loadLangs(array("banks", "bills", "companies", "salaries", "compta", "wiwitbanksync@wiwitbanksync"));

// Security check
$result = restrictedArea($user, 'wiwitbanksync', 0, '', '', '', '');

// Parameters
$id = GETPOST('id', 'int'); // Staging table rowid
$action = GETPOST('action', 'aZ09');
$invoice_id = GETPOST('invoice_id', 'int');
$search_type = GETPOST('search_type', 'alpha');
$search_ref = GETPOST('search_ref', 'alpha');
$search_thirdparty = GETPOST('search_search_socid', 'alpha');
$search_socid = GETPOST('search_socid', 'int');

// Initialize
$pontoSync = new PontoSync($db);
$form = new Form($db);
$formcompany = new FormCompany($db);

// Get transaction from staging table
$transaction = $pontoSync->getTransaction($id);

if (!$transaction) {
	setEventMessages($langs->trans("TransactionNotFound"), null, 'errors');
	header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
	exit;
}

// Check if already processed
if ($transaction['status'] !== 'pending') {
	setEventMessages($langs->trans("TransactionAlreadyProcessed"), null, 'warnings');
	header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
	exit;
}

// Auto-select search type based on amount
$isIncoming = $transaction['amount'] > 0;
if (empty($search_type)) {
	$search_type = $isIncoming ? 'customer' : 'supplier';
}

// Re-detect match if no suggestion stored yet (for transactions imported before fix)
if (empty($transaction['suggested_match_id'])) {
	$pontoSync->detectAndStoreMatch($id);
	$transaction = $pontoSync->getTransaction($id);
}

// Detect thirdparty from IBAN matching (for auto-matched sections, NOT for search filter)
$iban_matched_socid = 0;
if (!GETPOSTISSET('search_socid')) {
	$tp_result = $pontoSync->findThirdPartyByTransaction(
		$transaction['counterpart_iban'] ?? '',
		trim(($transaction['remittance_info'] ?? '').' '.($transaction['label'] ?? '')),
		$transaction['counterpart_name'] ?? ''
	);
	if (is_array($tp_result)) {
		$iban_matched_socid = $tp_result['socid'];
	}
}

/*
 * Permission flags for display
 */
$canReconcile = $user->hasRight('wiwitbanksync', 'reconcile');
$canDelete = $user->hasRight('wiwitbanksync', 'delete');
$canCreateOD = $user->hasRight('banque', 'modifier');
$canCreateCustomerInvoice = $user->hasRight('facture', 'creer');
$canCreateSupplierInvoice = $user->hasRight('fournisseur', 'facture', 'creer');
$canPaySalary = $user->hasRight('salaries', 'write');
$canPayTax = $user->hasRight('tax', 'charges', 'lire');
$canPaySocialContrib = $user->hasRight('tax', 'charges', 'lire');

/*
 * Actions
 */

// Reconcile with invoice
// 'reconcile' est exempté de jeton CSRF par le cœur : on le vérifie ici
if ($action == 'reconcile' && $invoice_id > 0 && $canReconcile && GETPOST('token', 'alpha') !== '' && GETPOST('token', 'alpha') === currentToken()) {
	$type = GETPOST('type', 'alpha'); // customer or supplier
	if (!in_array($type, array('customer', 'supplier'))) {
		setEventMessages('Invalid invoice type', null, 'errors');
	} else {
		$result = $pontoSync->reconcileWithInvoice($id, $invoice_id, $type);
		if ($result > 0) {
			setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
			header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
			exit;
		} else {
			setEventMessages($pontoSync->error, null, 'errors');
		}
	}
}

// Reconcile with multiple invoices (basket system)
if ($action == 'reconcile_multiple' && $canReconcile) {
	$basket_data = GETPOST('basket_data', 'restricthtml');

	if (!empty($basket_data)) {
		$basket = json_decode($basket_data, true);

		if ($basket === null && json_last_error() !== JSON_ERROR_NONE) {
			setEventMessages('Invalid basket data format', null, 'errors');
		} elseif (!empty($basket) && is_array($basket)) {
			$invoices_data = array();
			foreach ($basket as $key => $inv) {
				if (isset($inv['id']) && isset($inv['type']) && isset($inv['amount'])) {
					$invoices_data[] = array(
						'type' => $inv['type'],
						'id' => (int) $inv['id'],
						'amount' => (float) $inv['amount']
					);
				}
			}

			if (!empty($invoices_data)) {
				// Validate total amount matches transaction
				$total_basket = 0;
				foreach ($invoices_data as $inv_data) {
					$total_basket += $inv_data['amount'];
				}
				if (abs($total_basket - abs($transaction['amount'])) > 0.01) {
					setEventMessages($langs->trans("ErrorAmountMismatch").': '.price($total_basket).' vs '.price(abs($transaction['amount'])), null, 'warnings');
				}

				$result = $pontoSync->reconcileWithMultipleInvoices($id, $invoices_data);

				if ($result > 0) {
					setEventMessages($langs->trans("ReconciliationDone").' ('.count($invoices_data).' '.$langs->trans("Invoices").')', null, 'mesgs');
					header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
					exit;
				} else {
					setEventMessages($pontoSync->error, null, 'errors');
				}
			} else {
				setEventMessages('Invalid invoice selection', null, 'errors');
			}
		} else {
			setEventMessages($langs->trans("NoInvoiceSelected"), null, 'warnings');
		}
	} else {
		setEventMessages($langs->trans("NoInvoiceSelected"), null, 'warnings');
	}
}

// Reconcile with salary
if ($action == 'reconcile_salary' && $canReconcile && $canPaySalary) {
	$salary_id = GETPOST('salary_id', 'int');
	$result = $pontoSync->reconcileWithSalary($id, $salary_id);

	if ($result > 0) {
		setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Reconcile with social contribution
if ($action == 'reconcile_sc' && $canReconcile && $canPaySocialContrib) {
	$charge_id = GETPOST('charge_id', 'int');
	$result = $pontoSync->reconcileWithSocialContribution($id, $charge_id);

	if ($result > 0) {
		setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Reconcile with VAT
if ($action == 'reconcile_vat' && $canReconcile && $canPayTax) {
	$tva_id = GETPOST('tva_id', 'int');
	$result = $pontoSync->reconcileWithVAT($id, $tva_id);

	if ($result > 0) {
		setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Reconcile with order
if ($action == 'reconcile_order' && $canReconcile) {
	$order_id = GETPOST('order_id', 'int');
	$result = $pontoSync->reconcileWithOrder($id, $order_id);

	if ($result > 0) {
		setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Reconcile with proposal
if ($action == 'reconcile_propal' && $canReconcile) {
	$propal_id = GETPOST('propal_id', 'int');
	$result = $pontoSync->reconcileWithPropal($id, $propal_id);

	if ($result > 0) {
		setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Create internal transfer
if ($action == 'createtransfer' && $canReconcile) {
	$transfer_to_id = GETPOST('transfer_to_id', 'int');
	$transfer_account_id = GETPOST('transfer_account_id', 'int');

	if ($transfer_account_id > 0) {
		// Single side transfer: other account is not in Ponto
		$result = $pontoSync->createSingleSideTransfer($id, $transfer_account_id);
	} elseif ($transfer_to_id > 0) {
		// Both sides in staging
		if ($transaction['amount'] < 0) {
			$result = $pontoSync->createInternalTransfer($id, $transfer_to_id);
		} else {
			$result = $pontoSync->createInternalTransfer($transfer_to_id, $id);
		}
	} else {
		$result = -1;
		$pontoSync->error = 'No target account or transaction specified';
	}

	if ($result > 0) {
		setEventMessages($langs->trans("InternalTransferCreated"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Ignore transaction
if ($action == 'ignore' && $canDelete) {
	$result = $pontoSync->ignoreTransaction($id);

	if ($result > 0) {
		setEventMessages($langs->trans("TransactionIgnored"), null, 'mesgs');
		header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
		exit;
	} else {
		setEventMessages($pontoSync->error, null, 'errors');
	}
}

// Create various payment (OD)
if ($action == 'createvarious' && $canCreateOD) {
	$accounting_code = GETPOST('accounting_code', 'alphanohtml'); // Account number string (e.g. "706000")
	$od_label = GETPOST('od_label', 'alphanohtml');
	$sens = $transaction['amount'] > 0 ? '1' : '0';

	if (empty($accounting_code)) {
		setEventMessages($langs->trans("ErrorFieldRequired", $langs->transnoentitiesaliases("AccountingCode")), null, 'errors');
	} else {
		$result = $pontoSync->createVariousPayment($id, $accounting_code, $sens, $od_label);

		if ($result > 0) {
			setEventMessages($langs->trans("ReconciliationDone"), null, 'mesgs');
			header("Location: ".dol_buildpath('/wiwitbanksync/transactions_list.php', 1));
			exit;
		} else {
			setEventMessages($pontoSync->error, null, 'errors');
		}
	}
}

/*
 * View
 */

$title = $langs->trans("ManualReconciliation");
llxHeader('', $title);

print load_fiche_titre($title, '', 'fa-university');

// Transaction info card
print '<div class="fichecenter">';
print '<div class="fichehalfleft">';

print '<div class="underbanner clearboth"></div>';
print '<table class="border centpercent tableforfield">';

print '<tr><td class="titlefield">'.$langs->trans("Date").'</td>';
print '<td>'.dol_print_date($transaction['dateo'], 'day').'</td></tr>';

print '<tr><td>'.$langs->trans("BankAccount").'</td>';
print '<td>'.$transaction['account_ref'].' - '.$transaction['account_label'].'</td></tr>';

print '<tr><td>'.$langs->trans("Label").'</td>';
print '<td>'.dol_escape_htmltag($transaction['label']).'</td></tr>';

print '<tr><td>'.$langs->trans("Amount").'</td>';
print '<td class="nowrap">';
if ($transaction['amount'] > 0) {
	print '<span class="amount" style="color: green; font-weight: bold; font-size: 1.2em;">+'.price($transaction['amount']).'</span>';
	print ' <span class="badge badge-status4">'.$langs->trans("CustomerPayment").'</span>';
} else {
	print '<span class="amount" style="color: red; font-weight: bold; font-size: 1.2em;">'.price($transaction['amount']).'</span>';
	print ' <span class="badge badge-status1">'.$langs->trans("SupplierPayment").'</span>';
}
print '</td></tr>';

if (!empty($transaction['counterpart_name'])) {
	print '<tr><td>'.$langs->trans("Counterpart").'</td>';
	print '<td>'.dol_escape_htmltag($transaction['counterpart_name']);
	if (!empty($transaction['counterpart_iban'])) {
		print '<br><small class="opacitymedium">'.dol_escape_htmltag($transaction['counterpart_iban']).'</small>';
	}
	print '</td></tr>';
}

if (!empty($transaction['remittance_info'])) {
	print '<tr><td>'.$langs->trans("RemittanceInfo").'</td>';
	print '<td>'.dol_escape_htmltag($transaction['remittance_info']);
	if ($transaction['remittance_type'] == 'structured') {
		print ' <span class="badge badge-status6">Structured</span>';
	}
	print '</td></tr>';
}

print '<tr><td>'.$langs->trans("PontoTransactionID").'</td>';
print '<td><small class="opacitymedium">'.dol_escape_htmltag($transaction['ponto_id']).'</small></td></tr>';

print '</table>';

print '</div>'; // fichehalfleft

print '<div class="fichehalfright">';

// Quick actions
print '<div class="underbanner clearboth"></div>';
print '<div class="div-table-responsive-no-min">';
print '<table class="border centpercent tableforfield">';

print '<tr class="liste_titre"><td colspan="2">'.$langs->trans("QuickActions").'</td></tr>';

// Ignore button
print '<tr><td colspan="2" class="center">';
print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=ignore&token='.newToken().'" class="butActionDelete" onclick="return confirm(\''.$langs->trans("ConfirmIgnore").'\');">';
print $langs->trans("IgnoreTransaction");
print '</a>';
print '</td></tr>';

print '</table>';
print '</div>';

print '</div>'; // fichehalfright
print '</div>'; // fichecenter

print '<div class="clearboth"></div>';

// ============================================================================
// SECTION: INTERNAL TRANSFER DETECTION
// ============================================================================

$internalTransferMatch = $pontoSync->findInternalTransferMatch($id);

print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="5"><span class="fas fa-exchange-alt paddingright"></span>'.$langs->trans("InternalTransfer").'</td>';
print '</tr>';

if ($internalTransferMatch) {
	// Auto-detected match
	print '<tr class="oddeven">';
	print '<td><strong>'.$langs->trans("InternalTransferDetected").'</strong></td>';
	print '<td>'.dol_escape_htmltag($internalTransferMatch['account_ref'].' - '.$internalTransferMatch['account_label']).'</td>';
	print '<td>'.dol_print_date($internalTransferMatch['dateo'], 'day').'</td>';
	print '<td class="right">';
	if ($internalTransferMatch['amount'] > 0) {
		print '<span class="amount" style="color: green;">+'.price($internalTransferMatch['amount']).'</span>';
	} else {
		print '<span class="amount" style="color: red;">'.price($internalTransferMatch['amount']).'</span>';
	}
	print '</td>';
	print '<td class="center">';
	if ($canReconcile) {
		if (!empty($internalTransferMatch['single_side'])) {
			print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=createtransfer&transfer_account_id='.$internalTransferMatch['fk_account'].'&token='.newToken().'" class="button buttongen">';
		} else {
			print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=createtransfer&transfer_to_id='.$internalTransferMatch['rowid'].'&token='.newToken().'" class="button buttongen">';
		}
		print $langs->trans("LinkAsInternalTransfer");
		print '</a>';
	}
	print '</td>';
	print '</tr>';
}

// Manual selection: choose any other bank account
if ($canReconcile) {
	print '<tr class="oddeven">';
	print '<td colspan="3"><strong>'.$langs->trans("ManualInternalTransfer").'</strong>';
	print '<br><span class="opacitymedium small">'.$langs->trans("ManualInternalTransferDesc").'</span>';
	print '</td>';
	print '<td colspan="2" class="center">';
	print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" style="display:inline;">';
	print '<input type="hidden" name="id" value="'.$id.'">';
	print '<input type="hidden" name="action" value="createtransfer">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	// Filtre au format des critères universels (Dolibarr 20+ refuse le SQL brut)
	print $form->select_comptes('', 'transfer_account_id', 0, '(rowid:!=:'.((int) $transaction['fk_account']).')', 1, '', 0, 'minwidth200', 1);
	print ' <input type="submit" class="button buttongen small" value="'.$langs->trans("LinkAsInternalTransfer").'">';
	print '</form>';
	print '</td>';
	print '</tr>';
}

print '</table>';
print '</div>';

// ============================================================================
// SECTION: INCOMING PAYMENTS - Orders, Proposals
// ============================================================================

if ($transaction['amount'] > 0) {
	$abs_amount = abs($transaction['amount']);

	// Find matching documents for incoming payments (always show in manual UI)
	$orders = $pontoSync->findUnpaidOrders($abs_amount);
	$propals = $pontoSync->findSignedPropals($abs_amount);

	if (!empty($orders) || !empty($propals)) {
		print '<br>';
		print '<div class="div-table-responsive-no-min">';
		print '<table class="liste centpercent">';
		print '<tr class="liste_titre">';
		print '<td colspan="5"><span class="fas fa-file-alt paddingright"></span>'.$langs->trans("MatchingDocuments").'</td>';
		print '</tr>';

		// Orders
		if (!empty($orders)) {
			print '<tr class="liste_titre_filter"><td colspan="5" class="opacitymedium">'.$langs->trans("Orders").'</td></tr>';
			foreach ($orders as $order) {
				print '<tr class="oddeven">';
				print '<td>';
				$orderObj = new Commande($db);
				$orderObj->fetch($order->id);
				print $orderObj->getNomUrl(1);
				print '</td>';
				print '<td>';
				if ($order->socid) {
					$soc = new Societe($db);
					$soc->fetch($order->socid);
					print $soc->getNomUrl(1);
				}
				print '</td>';
				print '<td>'.dol_print_date($order->date_commande, 'day').'</td>';
				print '<td class="right nowrap">';
				if (abs($order->total_ttc - $abs_amount) < 0.01) {
					print '<span class="amount" style="color: green; font-weight: bold;">'.price($order->total_ttc).'</span>';
					print ' <span class="badge badge-status4">Match!</span>';
				} else {
					print '<span class="amount">'.price($order->total_ttc).'</span>';
				}
				print '</td>';
				print '<td class="center">';
				if ($canReconcile && $canCreateCustomerInvoice) {
					print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile_order&order_id='.$order->id.'&token='.newToken().'" class="button buttongen">';
					print $langs->trans("Reconcile");
					print '</a>';
					print '<br><small class="opacitymedium">'.$langs->trans("CreatesInvoiceAndPayment").'</small>';
				} else {
					print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
				}
				print '</td>';
				print '</tr>';
			}
		}

		// Proposals
		if (!empty($propals)) {
			print '<tr class="liste_titre_filter"><td colspan="5" class="opacitymedium">'.$langs->trans("Proposals").'</td></tr>';
			foreach ($propals as $propal) {
				print '<tr class="oddeven">';
				print '<td>';
				$propalObj = new Propal($db);
				$propalObj->fetch($propal->id);
				print $propalObj->getNomUrl(1);
				print '</td>';
				print '<td>';
				if ($propal->socid) {
					$soc = new Societe($db);
					$soc->fetch($propal->socid);
					print $soc->getNomUrl(1);
				}
				print '</td>';
				print '<td>'.dol_print_date($propal->datep, 'day').'</td>';
				print '<td class="right nowrap">';
				if (abs($propal->total_ttc - $abs_amount) < 0.01) {
					print '<span class="amount" style="color: green; font-weight: bold;">'.price($propal->total_ttc).'</span>';
					print ' <span class="badge badge-status4">Match!</span>';
				} else {
					print '<span class="amount">'.price($propal->total_ttc).'</span>';
				}
				print '</td>';
				print '<td class="center">';
				if ($canReconcile && $canCreateCustomerInvoice) {
					print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile_propal&propal_id='.$propal->id.'&token='.newToken().'" class="button buttongen">';
					print $langs->trans("Reconcile");
					print '</a>';
					print '<br><small class="opacitymedium">'.$langs->trans("CreatesOrderInvoicePayment").'</small>';
				} else {
					print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
				}
				print '</td>';
				print '</tr>';
			}
		}

		print '</table>';
		print '</div>';
	}
}

// ============================================================================
// SECTION: FISCAL RECONCILIATION (only for outgoing payments)
// ============================================================================

if ($transaction['amount'] < 0) {
	$abs_amount = abs($transaction['amount']);

	// Find matching fiscal obligations (always show in manual UI)
	$salaries = $pontoSync->findUnpaidSalaries($abs_amount);
	$charges = $pontoSync->findUnpaidSocialContributions($abs_amount);
	$vats = $pontoSync->findUnpaidVAT($abs_amount);

	if (!empty($salaries) || !empty($charges) || !empty($vats)) {
		print '<br>';
		print '<div class="div-table-responsive-no-min">';
		print '<table class="liste centpercent">';
		print '<tr class="liste_titre">';
		print '<td colspan="5"><span class="fas fa-file-invoice-dollar paddingright"></span>'.$langs->trans("FiscalObligations").'</td>';
		print '</tr>';

		// Salaries
		if (!empty($salaries) && $canPaySalary) {
			print '<tr class="liste_titre_filter"><td colspan="5" class="opacitymedium">'.$langs->trans("Salaries").'</td></tr>';
			foreach ($salaries as $salary) {
				print '<tr class="oddeven">';
				print '<td>';
				print '<a href="'.DOL_URL_ROOT.'/salaries/card.php?id='.$salary->id.'" target="_blank">';
				print img_object('', 'salary').' '.$salary->ref;
				print '</a>';
				print '</td>';
				print '<td>'.dol_escape_htmltag($salary->user_firstname.' '.$salary->user_lastname).'</td>';
				print '<td>'.dol_print_date($salary->datesp, 'day').' - '.dol_print_date($salary->dateep, 'day').'</td>';
				print '<td class="right nowrap"><span class="amount">'.price($salary->amount).'</span></td>';
				print '<td class="center">';
				if ($canReconcile) {
					print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile_salary&salary_id='.$salary->id.'&token='.newToken().'" class="button buttongen">';
					print $langs->trans("Reconcile");
					print '</a>';
				} else {
					print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
				}
				print '</td>';
				print '</tr>';
			}
		}

		// Social contributions
		if (!empty($charges) && $canPaySocialContrib) {
			print '<tr class="liste_titre_filter"><td colspan="5" class="opacitymedium">'.$langs->trans("SocialContributions").'</td></tr>';
			foreach ($charges as $charge) {
				print '<tr class="oddeven">';
				print '<td>';
				print '<a href="'.DOL_URL_ROOT.'/compta/sociales/card.php?id='.$charge->id.'" target="_blank">';
				print img_object('', 'bill').' '.$charge->ref;
				print '</a>';
				print '</td>';
				print '<td>'.dol_escape_htmltag($charge->type_label_cached).'</td>';
				print '<td>'.dol_print_date($charge->date_ech, 'day').'</td>';
				print '<td class="right nowrap"><span class="amount">'.price($charge->amount).'</span></td>';
				print '<td class="center">';
				if ($canReconcile) {
					print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile_sc&charge_id='.$charge->id.'&token='.newToken().'" class="button buttongen">';
					print $langs->trans("Reconcile");
					print '</a>';
				} else {
					print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
				}
				print '</td>';
				print '</tr>';
			}
		}

		// VAT
		if (!empty($vats) && $canPayTax) {
			print '<tr class="liste_titre_filter"><td colspan="5" class="opacitymedium">'.$langs->trans("VAT").'</td></tr>';
			foreach ($vats as $tva) {
				print '<tr class="oddeven">';
				print '<td>';
				print '<a href="'.DOL_URL_ROOT.'/compta/tva/card.php?id='.$tva->id.'" target="_blank">';
				print img_object('', 'payment').' '.$tva->ref;
				print '</a>';
				print '</td>';
				print '<td>'.dol_escape_htmltag($tva->label).'</td>';
				print '<td>'.dol_print_date($tva->datep, 'day').'</td>';
				print '<td class="right nowrap"><span class="amount">'.price($tva->amount).'</span></td>';
				print '<td class="center">';
				if ($canReconcile) {
					print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile_vat&tva_id='.$tva->id.'&token='.newToken().'" class="button buttongen">';
					print $langs->trans("Reconcile");
					print '</a>';
				} else {
					print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
				}
				print '</td>';
				print '</tr>';
			}
		}

		print '</table>';
		print '</div>';
	}
}

// ============================================================================
// SECTION: INVOICE RECONCILIATION (search + selection basket)
// ============================================================================

$trans_amount = abs($transaction['amount']);

// JavaScript for selection basket management
print '<script type="text/javascript">
var transactionId = '.((int) $id).';
var transactionAmount = '.((float) $trans_amount).';
var selectedInvoices = {};
var msgPerfectMatch = "'.dol_escape_js($langs->trans("PerfectMatch")).'";
var msgExcess = "'.dol_escape_js($langs->trans("Excess")).'";

// Load from sessionStorage on page load
document.addEventListener("DOMContentLoaded", function() {
	var stored = sessionStorage.getItem("basket_" + transactionId);
	if (stored) {
		selectedInvoices = JSON.parse(stored);
	}
	renderBasket();
});

function addToBasket(id, type, ref, refSupplier, thirdparty, amount) {
	var key = type + "_" + id;
	if (!selectedInvoices[key]) {
		selectedInvoices[key] = {
			id: id,
			type: type,
			ref: ref,
			ref_supplier: refSupplier || "",
			thirdparty: thirdparty,
			amount: parseFloat(amount)
		};
		saveBasket();
		renderBasket();
	}
}

function removeFromBasket(key) {
	delete selectedInvoices[key];
	saveBasket();
	renderBasket();
}

function clearBasket() {
	selectedInvoices = {};
	saveBasket();
	renderBasket();
}

function saveBasket() {
	sessionStorage.setItem("basket_" + transactionId, JSON.stringify(selectedInvoices));
}

function renderBasket() {
	var container = document.getElementById("selection_basket_body");
	var totalSpan = document.getElementById("basket_total");
	var diffSpan = document.getElementById("basket_diff");
	var submitBtn = document.getElementById("btn_reconcile_basket");
	var hiddenInput = document.getElementById("basket_data");
	var countSpan = document.getElementById("basket_count");

	var html = "";
	var total = 0;
	var count = 0;

	for (var key in selectedInvoices) {
		var inv = selectedInvoices[key];
		total += inv.amount;
		count++;
		html += "<tr class=\"oddeven\">";
		html += "<td>" + inv.ref + (inv.ref_supplier ? " <small class=\"opacitymedium\">(" + inv.ref_supplier + ")</small>" : "") + "</td>";
		html += "<td>" + inv.thirdparty + "</td>";
		html += "<td class=\"right\">" + inv.amount.toFixed(2) + "</td>";
		html += "<td class=\"center\"><a href=\"javascript:removeFromBasket(\'" + key + "\')\" class=\"reposition\" title=\"'.$langs->trans("Delete").'\"><span class=\"fas fa-trash\" style=\"color: #888;\"></span></a></td>";
		html += "</tr>";
	}

	if (count == 0) {
		html = "<tr class=\"oddeven\"><td colspan=\"4\" class=\"opacitymedium\">'.$langs->trans("NoInvoiceSelected").'</td></tr>";
	}

	container.innerHTML = html;
	totalSpan.innerText = total.toFixed(2);
	countSpan.innerText = count;

	// Update diff indicator
	var diff = Math.abs(total - transactionAmount);
	if (count == 0) {
		diffSpan.innerHTML = "";
		submitBtn.disabled = true;
	} else if (diff < 0.01) {
		diffSpan.innerHTML = "<span style=\"color: green; font-weight: bold;\">✓ " + msgPerfectMatch + "</span>";
		submitBtn.disabled = false;
	} else if (total < transactionAmount) {
		diffSpan.innerHTML = "<span style=\"color: orange;\">'.dol_escape_js($langs->trans("Remain")).': " + (transactionAmount - total).toFixed(2) + "</span>";
		submitBtn.disabled = false;
	} else {
		diffSpan.innerHTML = "<span style=\"color: red;\">" + msgExcess + ": " + (total - transactionAmount).toFixed(2) + "</span>";
		submitBtn.disabled = false;
	}

	// Store data for form submission
	hiddenInput.value = JSON.stringify(selectedInvoices);
}

function isInBasket(type, id) {
	return selectedInvoices[type + "_" + id] ? true : false;
}
</script>';

// Selection Basket Display - Only if user can reconcile
if ($canReconcile) {
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="form_basket_reconcile">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="id" value="'.$id.'">';
	print '<input type="hidden" name="action" value="reconcile_multiple">';
	print '<input type="hidden" name="basket_data" id="basket_data" value="">';

	print '<table class="liste centpercent">';
	print '<tr class="liste_titre">';
	print '<td colspan="4">';
	print '<span class="fas fa-shopping-cart paddingright"></span>'.$langs->trans("Selected").' (<span id="basket_count">0</span> '.$langs->trans("Invoices").')';
	print ' <a href="javascript:clearBasket()" class="reposition paddingleft" title="'.$langs->trans("DeleteAll").'"><span class="fas fa-times-circle" style="color: #888;"></span></a>';
	print '</td>';
	print '</tr>';

	print '<tbody id="selection_basket_body">';
	print '<tr class="oddeven"><td colspan="4" class="opacitymedium">'.$langs->trans("NoInvoiceSelected").'</td></tr>';
	print '</tbody>';

	print '<tr class="liste_total">';
	print '<td colspan="2"></td>';
	print '<td class="right nowrap">';
	print '<strong>'.$langs->trans("Total").': <span id="basket_total">0.00</span></strong>';
	print '<br><span class="opacitymedium">'.$langs->trans("Transaction").': '.price($trans_amount).'</span>';
	print '<br><span id="basket_diff"></span>';
	print '</td>';
	print '<td class="center">';
	print '<button type="submit" class="button" id="btn_reconcile_basket" disabled>';
	print '<span class="fas fa-check-double paddingright"></span>'.$langs->trans("ReconcileSelected");
	print '</button>';
	print '</td>';
	print '</tr>';

	print '</table>';
	print '</form>';
	print '</div>';
}

// ============================================================================
// SECTION: AUTO-MATCHED INVOICES (unpaid invoices matching transaction amount)
// ============================================================================

$auto_invoices = array();
$abs_amount_auto = abs($transaction['amount']);
$tolerance = 0.01;

// If thirdparty matched by IBAN, filter auto-matched invoices to that thirdparty
$auto_matched_socid = $iban_matched_socid;

if ($isIncoming) {
	// Customer invoices with remaining amount = transaction amount
	$sqlAuto = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, f.datef,";
	$sqlAuto .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture pf WHERE pf.fk_facture = f.rowid), 0)) as remain,";
	$sqlAuto .= " s.nom as thirdparty_name";
	$sqlAuto .= " FROM ".MAIN_DB_PREFIX."facture as f";
	$sqlAuto .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
	$sqlAuto .= " WHERE f.fk_statut = 1 AND f.paye = 0";
	$sqlAuto .= " AND f.entity IN (".getEntity('invoice').")";
	if ($auto_matched_socid > 0) {
		$sqlAuto .= " AND f.fk_soc = ".((int) $auto_matched_socid);
	}
	$sqlAuto .= " HAVING ABS(remain - ".((float) $abs_amount_auto).") < ".((float) $tolerance);
	$sqlAuto .= " ORDER BY f.datef DESC";
	$sqlAuto .= " LIMIT 20";

	$resqlAuto = $db->query($sqlAuto);
	if ($resqlAuto) {
		while ($obj = $db->fetch_object($resqlAuto)) {
			$auto_invoices[] = array(
				'id' => $obj->rowid,
				'ref' => $obj->ref,
				'type' => 'customer',
				'total_ttc' => $obj->total_ttc,
				'remain' => $obj->remain,
				'thirdparty_id' => $obj->fk_soc,
				'thirdparty_name' => $obj->thirdparty_name,
				'date' => $obj->datef
			);
		}
	}
} else {
	// Supplier invoices with remaining amount = transaction amount
	$sqlAuto = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc, f.datef,";
	$sqlAuto .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn pf WHERE pf.fk_facturefourn = f.rowid), 0)) as remain,";
	$sqlAuto .= " s.nom as thirdparty_name";
	$sqlAuto .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
	$sqlAuto .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
	$sqlAuto .= " WHERE f.fk_statut = 1 AND f.paye = 0";
	$sqlAuto .= " AND f.entity IN (".getEntity('supplier_invoice').")";
	if ($auto_matched_socid > 0) {
		$sqlAuto .= " AND f.fk_soc = ".((int) $auto_matched_socid);
	}
	$sqlAuto .= " HAVING ABS(remain - ".((float) $abs_amount_auto).") < ".((float) $tolerance);
	$sqlAuto .= " ORDER BY f.datef DESC";
	$sqlAuto .= " LIMIT 20";

	$resqlAuto = $db->query($sqlAuto);
	if ($resqlAuto) {
		while ($obj = $db->fetch_object($resqlAuto)) {
			$auto_invoices[] = array(
				'id' => $obj->rowid,
				'ref' => $obj->ref,
				'ref_supplier' => $obj->ref_supplier,
				'type' => 'supplier',
				'total_ttc' => $obj->total_ttc,
				'remain' => $obj->remain,
				'thirdparty_id' => $obj->fk_soc,
				'thirdparty_name' => $obj->thirdparty_name,
				'date' => $obj->datef
			);
		}
	}
}

if (!empty($auto_invoices)) {
	$auto_type = $isIncoming ? 'customer' : 'supplier';
	$auto_colspan = ($auto_type == 'supplier') ? 7 : 6;

	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="liste centpercent">';
	print '<tr class="liste_titre">';
	print '<td colspan="'.$auto_colspan.'"><span class="fas fa-bolt paddingright"></span>'.$langs->trans("MatchingInvoices").' ('.count($auto_invoices).')</td>';
	print '</tr>';

	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans("Ref").'</td>';
	if ($auto_type == 'supplier') {
		print '<td>'.$langs->trans("SupplierRef").'</td>';
	}
	print '<td>'.$langs->trans("ThirdParty").'</td>';
	print '<td>'.$langs->trans("Date").'</td>';
	print '<td class="right">'.$langs->trans("AmountTTC").'</td>';
	print '<td class="right">'.$langs->trans("Remain").'</td>';
	print '<td class="center">'.$langs->trans("Actions").'</td>';
	print '</tr>';

	foreach ($auto_invoices as $inv) {
		$remain = $inv['remain'];
		$ref_supplier_js = isset($inv['ref_supplier']) ? dol_escape_js($inv['ref_supplier']) : '';
		$thirdparty_js = dol_escape_js($inv['thirdparty_name']);

		print '<tr class="oddeven">';

		// Reference
		print '<td>';
		if ($inv['type'] == 'customer') {
			$invoiceObj = new Facture($db);
			$invoiceObj->fetch($inv['id']);
			print $invoiceObj->getNomUrl(1);
		} else {
			$invoiceObj = new FactureFournisseur($db);
			$invoiceObj->fetch($inv['id']);
			print $invoiceObj->getNomUrl(1);
		}
		print '</td>';

		// Supplier ref
		if ($auto_type == 'supplier') {
			print '<td>'.dol_escape_htmltag($inv['ref_supplier']).'</td>';
		}

		// Third party
		print '<td>';
		$thirdpartyObj = new Societe($db);
		$thirdpartyObj->fetch($inv['thirdparty_id']);
		print $thirdpartyObj->getNomUrl(1);
		print '</td>';

		// Date
		print '<td>'.dol_print_date($db->jdate($inv['date']), 'day').'</td>';

		// Amount
		print '<td class="right nowrap">'.price($inv['total_ttc']).'</td>';

		// Remain
		print '<td class="right nowrap">';
		print '<span style="color: green; font-weight: bold;">'.price($remain).'</span>';
		print ' <span class="badge badge-status4">Match!</span>';
		print '</td>';

		// Actions
		print '<td class="center nowrap">';
		if ($canReconcile) {
			print '<a href="javascript:addToBasket('.$inv['id'].', \''.$inv['type'].'\', \''.dol_escape_js($inv['ref']).'\', \''.$ref_supplier_js.'\', \''.$thirdparty_js.'\', '.$remain.')" class="button buttongen small" title="'.$langs->trans("AddToSelection").'">';
			print '<span class="fas fa-plus"></span>';
			print '</a> ';
			print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile&invoice_id='.$inv['id'].'&type='.$inv['type'].'&token='.newToken().'" class="button buttongen small" title="'.$langs->trans("Reconcile").'">';
			print '<span class="fas fa-check"></span>';
			print '</a>';
		}
		print '</td>';

		print '</tr>';
	}

	print '</table>';
	print '</div>';
}

// ============================================================================
// SECTION: ALL UNPAID INVOICES FOR IBAN-MATCHED THIRDPARTY
// ============================================================================
if ($auto_matched_socid > 0 && !GETPOSTISSET('search_socid')) {
	$tp_invoices = array();
	$tpSoc = new Societe($db);
	$tpSoc->fetch($auto_matched_socid);

	if ($isIncoming) {
		$sqlTp = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, f.datef,";
		$sqlTp .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture pf WHERE pf.fk_facture = f.rowid), 0)) as remain,";
		$sqlTp .= " s.nom as thirdparty_name";
		$sqlTp .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sqlTp .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sqlTp .= " WHERE f.fk_statut = 1 AND f.paye = 0";
		$sqlTp .= " AND f.fk_soc = ".((int) $auto_matched_socid);
		$sqlTp .= " AND f.entity IN (".getEntity('invoice').")";
		$sqlTp .= " ORDER BY f.datef DESC LIMIT 50";
	} else {
		$sqlTp = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc, f.datef,";
		$sqlTp .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn pf WHERE pf.fk_facturefourn = f.rowid), 0)) as remain,";
		$sqlTp .= " s.nom as thirdparty_name";
		$sqlTp .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sqlTp .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sqlTp .= " WHERE f.fk_statut = 1 AND f.paye = 0";
		$sqlTp .= " AND f.fk_soc = ".((int) $auto_matched_socid);
		$sqlTp .= " AND f.entity IN (".getEntity('supplier_invoice').")";
		$sqlTp .= " ORDER BY f.datef DESC LIMIT 50";
	}

	$resqlTp = $db->query($sqlTp);
	if ($resqlTp) {
		while ($obj = $db->fetch_object($resqlTp)) {
			$tp_invoices[] = array(
				'id' => $obj->rowid,
				'ref' => $obj->ref,
				'ref_supplier' => isset($obj->ref_supplier) ? $obj->ref_supplier : '',
				'type' => $isIncoming ? 'customer' : 'supplier',
				'total_ttc' => $obj->total_ttc,
				'remain' => $obj->remain,
				'thirdparty_id' => $obj->fk_soc,
				'thirdparty_name' => $obj->thirdparty_name,
				'date' => $obj->datef
			);
		}
	}

	if (!empty($tp_invoices)) {
		$tp_type = $isIncoming ? 'customer' : 'supplier';
		$tp_colspan = ($tp_type == 'supplier') ? 7 : 6;

		print '<br>';
		print '<div class="div-table-responsive-no-min">';
		print '<table class="liste centpercent">';
		print '<tr class="liste_titre">';
		print '<td colspan="'.$tp_colspan.'"><span class="fas fa-university paddingright"></span>'.$langs->trans("UnpaidInvoicesOfThirdParty", $tpSoc->name).' ('.count($tp_invoices).')</td>';
		print '</tr>';

		print '<tr class="liste_titre">';
		print '<td>'.$langs->trans("Ref").'</td>';
		if ($tp_type == 'supplier') {
			print '<td>'.$langs->trans("SupplierRef").'</td>';
		}
		print '<td>'.$langs->trans("ThirdParty").'</td>';
		print '<td>'.$langs->trans("Date").'</td>';
		print '<td class="right">'.$langs->trans("AmountTTC").'</td>';
		print '<td class="right">'.$langs->trans("Remain").'</td>';
		print '<td class="center">'.$langs->trans("Actions").'</td>';
		print '</tr>';

		foreach ($tp_invoices as $inv) {
			$remain = $inv['remain'];
			$ref_supplier_js = dol_escape_js($inv['ref_supplier']);
			$thirdparty_js = dol_escape_js($inv['thirdparty_name']);

			print '<tr class="oddeven">';
			print '<td>';
			if ($inv['type'] == 'customer') {
				$tmpinv = new Facture($db);
				$tmpinv->fetch($inv['id']);
				print $tmpinv->getNomUrl(1);
			} else {
				$tmpinv = new FactureFournisseur($db);
				$tmpinv->fetch($inv['id']);
				print $tmpinv->getNomUrl(1);
			}
			print '</td>';
			if ($tp_type == 'supplier') {
				print '<td>'.dol_escape_htmltag($inv['ref_supplier']).'</td>';
			}
			print '<td>'.$tpSoc->getNomUrl(1).'</td>';
			print '<td>'.dol_print_date($inv['date'], 'day').'</td>';
			print '<td class="right nowrap">'.price($inv['total_ttc']).'</td>';
			print '<td class="right nowrap">';
			if (abs($remain - abs($transaction['amount'])) < 0.01) {
				print '<span style="color: green; font-weight: bold;">'.price($remain).'</span>';
				print ' <span class="badge badge-status4">Match!</span>';
			} else {
				print price($remain);
			}
			print '</td>';
			print '<td class="center nowrap">';
			if ($canReconcile) {
				print '<a href="javascript:addToBasket('.$inv['id'].', \''.$inv['type'].'\', \''.dol_escape_js($inv['ref']).'\', \''.$ref_supplier_js.'\', \''.$thirdparty_js.'\', '.$remain.')" class="button buttongen small" title="'.$langs->trans("AddToSelection").'">';
				print '<span class="fas fa-plus"></span>';
				print '</a> ';
				print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile&invoice_id='.$inv['id'].'&type='.$inv['type'].'&token='.newToken().'" class="button buttongen small" title="'.$langs->trans("Reconcile").'">';
				print '<span class="fas fa-check"></span>';
				print '</a>';
			}
			print '</td>';
			print '</tr>';
		}

		print '</table>';
		print '</div>';
	}
}

// Search Form
print '<br>';
print '<div class="div-table-responsive-no-min">';
print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="id" value="'.$id.'">';
print '<input type="hidden" name="action" value="search">';

print '<table class="liste centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="5"><span class="fas fa-search paddingright"></span>'.$langs->trans("SearchInvoice").'</td>';
print '</tr>';

print '<tr class="oddeven">';

// Type selector
print '<td class="nowrap">';
print '<label for="search_type">'.$langs->trans("Type").':</label> ';
print '<select name="search_type" id="search_type" class="flat minwidth150">';
print '<option value="customer"'.($search_type == 'customer' ? ' selected' : '').'>'.$langs->trans("CustomerInvoice").'</option>';
print '<option value="supplier"'.($search_type == 'supplier' ? ' selected' : '').'>'.$langs->trans("SupplierInvoice").'</option>';
print '</select>';
print '</td>';

// Reference search
print '<td>';
print '<label for="search_ref">'.$langs->trans("Ref").':</label> ';
print '<input type="text" name="search_ref" id="search_ref" class="flat minwidth100" value="'.dol_escape_htmltag($search_ref).'" placeholder="FA-2024-...">';
print '</td>';

// Third party dropdown
print '<td>';
print '<label for="search_socid">'.$langs->trans("ThirdParty").':</label> ';
// Filter type based on search_type (customer or supplier) - use Dolibarr filter syntax with :=:
$filter = '';
if ($search_type == 'customer') {
	$filter = '((client:=:1) OR (client:=:3))';
} elseif ($search_type == 'supplier') {
	$filter = '(fournisseur:=:1)';
}
print $form->select_company($search_socid, 'search_socid', $filter, 'SelectThirdParty', 0, 0, null, 0, 'minwidth200');
print '</td>';

print '<td class="center">';
print '<input type="submit" class="button" value="'.$langs->trans("Search").'">';
print '</td>';

print '<td></td>';
print '</tr>';

print '</table>';
print '</form>';
print '</div>';

// Search results
$invoices = array();

// Do search if criteria provided
if (!empty($search_ref) || !empty($search_thirdparty) || $search_socid > 0) {
	$abs_amount = abs($transaction['amount']);

	if ($search_type == 'customer') {
		// Search customer invoices
		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, f.datef, f.paye,";
		$sql .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiement_facture pf WHERE pf.fk_facture = f.rowid), 0)) as remain,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sql .= " WHERE f.fk_statut = 1";
		$sql .= " AND f.entity IN (".getEntity('invoice').")";

		if (!empty($search_ref)) {
			$sql .= natural_search('f.ref', $search_ref);
		}
		if ($search_socid > 0) {
			$sql .= " AND f.fk_soc = ".((int) $search_socid);
		} elseif (!empty($search_thirdparty)) {
			$sql .= natural_search('s.nom', $search_thirdparty);
		}

		$sql .= " ORDER BY f.datef DESC";
		$sql .= " LIMIT 50";

		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$invoices[] = array(
					'id' => $obj->rowid,
					'ref' => $obj->ref,
					'type' => 'customer',
					'total_ttc' => $obj->total_ttc,
					'remain' => $obj->remain,
					'thirdparty_id' => $obj->fk_soc,
					'thirdparty_name' => $obj->thirdparty_name,
					'date' => $obj->datef
				);
			}
		}
	} else {
		// Search supplier invoices
		$sql = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc, f.datef, f.paye,";
		$sql .= " (f.total_ttc - IFNULL((SELECT SUM(pf.amount) FROM ".MAIN_DB_PREFIX."paiementfourn_facturefourn pf WHERE pf.fk_facturefourn = f.rowid), 0)) as remain,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON f.fk_soc = s.rowid";
		$sql .= " WHERE f.fk_statut = 1";
		$sql .= " AND f.entity IN (".getEntity('supplier_invoice').")";

		if (!empty($search_ref)) {
			$sql .= " AND (".natural_search('f.ref', $search_ref, 0, 1)." OR ".natural_search('f.ref_supplier', $search_ref, 0, 1).")";
		}
		if ($search_socid > 0) {
			$sql .= " AND f.fk_soc = ".((int) $search_socid);
		} elseif (!empty($search_thirdparty)) {
			$sql .= natural_search('s.nom', $search_thirdparty);
		}

		$sql .= " ORDER BY f.datef DESC";
		$sql .= " LIMIT 50";

		$resql = $db->query($sql);
		if ($resql) {
			while ($obj = $db->fetch_object($resql)) {
				$invoices[] = array(
					'id' => $obj->rowid,
					'ref' => $obj->ref,
					'ref_supplier' => $obj->ref_supplier,
					'type' => 'supplier',
					'total_ttc' => $obj->total_ttc,
					'remain' => $obj->remain,
					'thirdparty_id' => $obj->fk_soc,
					'thirdparty_name' => $obj->thirdparty_name,
					'date' => $obj->datef
				);
			}
		}
	}
}

// Display search results
if (!empty($search_ref) || !empty($search_thirdparty) || $search_socid > 0) {
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="liste centpercent">';

	$colspan = $search_type == 'supplier' ? 7 : 6;
	print '<tr class="liste_titre">';
	print '<td>'.$langs->trans("Ref").'</td>';
	if ($search_type == 'supplier') {
		print '<td>'.$langs->trans("SupplierRef").'</td>';
	}
	print '<td>'.$langs->trans("ThirdParty").'</td>';
	print '<td>'.$langs->trans("Date").'</td>';
	print '<td class="right">'.$langs->trans("AmountTTC").'</td>';
	print '<td class="right">'.$langs->trans("Remain").'</td>';
	print '<td class="center">'.$langs->trans("Actions").'</td>';
	print '</tr>';

	if (count($invoices) == 0) {
		print '<tr class="oddeven"><td colspan="'.$colspan.'" class="opacitymedium">'.$langs->trans("NoInvoiceFound").'</td></tr>';
	} else {
		$abs_amount = abs($transaction['amount']);

		foreach ($invoices as $inv) {
			$remain = $inv['remain'];
			$ref_supplier_js = isset($inv['ref_supplier']) ? dol_escape_js($inv['ref_supplier']) : '';
			$thirdparty_js = dol_escape_js($inv['thirdparty_name']);

			print '<tr class="oddeven" id="row_'.$inv['type'].'_'.$inv['id'].'">';

			// Reference
			print '<td>';
			if ($inv['type'] == 'customer') {
				$invoice = new Facture($db);
				$invoice->fetch($inv['id']);
				print $invoice->getNomUrl(1);
			} else {
				$invoice = new FactureFournisseur($db);
				$invoice->fetch($inv['id']);
				print $invoice->getNomUrl(1);
			}
			print '</td>';

			// Supplier ref
			if ($search_type == 'supplier') {
				print '<td>'.dol_escape_htmltag($inv['ref_supplier']).'</td>';
			}

			// Third party
			print '<td>';
			$thirdparty = new Societe($db);
			$thirdparty->fetch($inv['thirdparty_id']);
			print $thirdparty->getNomUrl(1);
			print '</td>';

			// Date
			print '<td>'.dol_print_date($db->jdate($inv['date']), 'day').'</td>';

			// Amount
			print '<td class="right nowrap">'.price($inv['total_ttc']).'</td>';

			// Remain
			print '<td class="right nowrap">';
			if (abs($remain - $abs_amount) < 0.01) {
				print '<span style="color: green; font-weight: bold;">'.price($remain).'</span>';
				print ' <span class="badge badge-status4">Match!</span>';
			} else {
				print price($remain);
			}
			print '</td>';

			// Actions
			print '<td class="center nowrap">';
			if ($canReconcile) {
				// Add to basket button
				print '<a href="javascript:addToBasket('.$inv['id'].', \''.$inv['type'].'\', \''.dol_escape_js($inv['ref']).'\', \''.$ref_supplier_js.'\', \''.$thirdparty_js.'\', '.$remain.')" class="button buttongen small" title="'.$langs->trans("AddToSelection").'">';
				print '<span class="fas fa-plus"></span>';
				print '</a> ';
				// Direct reconcile button
				print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=reconcile&invoice_id='.$inv['id'].'&type='.$inv['type'].'&token='.newToken().'" class="button buttongen small" title="'.$langs->trans("Reconcile").'">';
				print '<span class="fas fa-check"></span>';
				print '</a>';
			} else {
				print '<span class="opacitymedium">'.$langs->trans("PermissionDenied").'</span>';
			}
			print '</td>';

			print '</tr>';
		}
	}

	print '</table>';
	print '</div>';

} else {
	// Show hint when no search performed
	print '<br>';
	print '<div class="opacitymedium">'.$langs->trans("EnterSearchCriteria").'</div>';
}

// ============================================================================
// SECTION: VARIOUS PAYMENT (OD) - Only if user has banque->modifier right
// ============================================================================

if ($canCreateOD) {
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="id" value="'.$id.'">';
	print '<input type="hidden" name="action" value="createvarious">';

	print '<table class="liste centpercent">';
	print '<tr class="liste_titre">';
	print '<td colspan="4"><span class="fas fa-exchange-alt paddingright"></span>'.$langs->trans("CreateVariousPayment").' (OD)</td>';
	print '</tr>';

	print '<tr class="oddeven">';

	// Accounting code selection
	print '<td class="fieldrequired">';
	print $langs->trans("AccountingCode").': ';

	// Use Dolibarr's standard FormAccounting class for proper formatting
	$formaccounting = new FormAccounting($db);
	print $formaccounting->select_account(GETPOST('accounting_code', 'alpha'), 'accounting_code', 1, array(), 1, 1, 'minwidth300', 0);

	print '</td>';

	// Label
	print '<td>';
	print $langs->trans("Label").': ';
	print '<input type="text" name="od_label" class="flat minwidth200" value="'.dol_escape_htmltag($transaction['label']).'">';
	print '</td>';

	// Direction indicator
	print '<td>';
	if ($transaction['amount'] > 0) {
		print '<span class="badge badge-status4">Credit (+)</span>';
	} else {
		print '<span class="badge badge-status1">Debit (-)</span>';
	}
	print '</td>';

	print '<td class="center">';
	print '<input type="submit" class="button" value="'.$langs->trans("Create").'">';
	print '</td>';

	print '</tr>';
	print '</table>';
	print '</form>';
	print '</div>';
}

// ============================================================================
// SECTION: IGNORE TRANSACTION - Only if user has delete right
// ============================================================================

if ($canDelete) {
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="liste centpercent">';
	print '<tr class="liste_titre">';
	print '<td colspan="2"><span class="fas fa-ban paddingright"></span>'.$langs->trans("IgnoreTransaction").'</td>';
	print '</tr>';

	print '<tr class="oddeven">';
	print '<td>'.$langs->trans("IgnoreTransactionHelp").'</td>';
	print '<td class="center">';
	print '<a href="'.$_SERVER['PHP_SELF'].'?id='.$id.'&action=ignore&token='.newToken().'" class="button buttongen" onclick="return confirm(\''.$langs->trans("ConfirmIgnoreTransaction").'\');">';
	print '<span class="fas fa-ban paddingright"></span>'.$langs->trans("Ignore");
	print '</a>';
	print '</td>';
	print '</tr>';
	print '</table>';
	print '</div>';
}

// Back button
print '<br>';
print '<div class="tabsAction">';
print '<a href="'.dol_buildpath('/wiwitbanksync/transactions_list.php', 1).'" class="butAction">'.$langs->trans("Back").'</a>';
print '</div>';

// End of page
llxFooter();
$db->close();
