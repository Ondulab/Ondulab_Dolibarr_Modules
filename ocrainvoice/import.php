<?php
/* Copyright (C) 2024-2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    import.php
 * \ingroup ocrainvoice
 * \brief   Page principale d'import de factures par OCR IA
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

require_once DOL_DOCUMENT_ROOT . '/core/class/html.formfile.class.php';
require_once DOL_DOCUMENT_ROOT . '/core/class/html.form.class.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
dol_include_once('/ocrainvoice/lib/ocrainvoice.lib.php');
dol_include_once('/ocrainvoice/class/anthropic_ocr.class.php');

// Security check
if (empty($user->rights->ocrainvoice->read)) {
	accessforbidden();
}
if ($user->socid > 0) {
	accessforbidden();
}

$langs->loadLangs(array("bills", "companies", "trips", "ocrainvoice@ocrainvoice"));

$action = GETPOST('action', 'aZ09');
$step = GETPOST('step', 'int');
if (empty($step)) $step = 1;

// Determiner le type d'import depuis l'URL ou la session
$import_type = GETPOST('import_type', 'alpha');
if (empty($import_type)) $import_type = $_SESSION['ocrainvoice_import_type'] ?? 'invoice';
// Valider
if (!in_array($import_type, array('invoice', 'expense'))) $import_type = 'invoice';

$form = new Form($db);

/*
 * Actions
 */

$ocrData = null;
$uploadedFile = '';
$supplierInfo = null;
$importResult = null;

// Etape 1 -> 2 : Upload + OCR
if ($action == 'analyze' && !empty($_FILES['invoice_pdf']['tmp_name'])) {
	$step = 2;
	$import_type = GETPOST('import_type', 'alpha');
	if (empty($import_type)) $import_type = 'invoice';

	// Verifier le fichier
	$file = $_FILES['invoice_pdf'];
	$allowedTypes = array('application/pdf', 'image/jpeg', 'image/png');

	$finfo = finfo_open(FILEINFO_MIME_TYPE);
	$mimeType = finfo_file($finfo, $file['tmp_name']);

	if (!in_array($mimeType, $allowedTypes)) {
		setEventMessages("Type de fichier non support&eacute;: " . $mimeType . ". Seuls PDF, JPEG et PNG sont accept&eacute;s.", null, 'errors');
		$step = 1;
	} elseif ($file['size'] > 20 * 1024 * 1024) {
		setEventMessages("Fichier trop volumineux (max 20 MB)", null, 'errors');
		$step = 1;
	} else {
		// Sauvegarder le fichier
		$uploadDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/';
		if (!is_dir($uploadDir)) {
			dol_mkdir($uploadDir);
		}

		$safeFilename = pathinfo(dol_sanitizeFileName($file['name']), PATHINFO_FILENAME) . '.' . array('application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png')[$mimeType];
		$uniqueName = date('Ymd_His') . '_' . $safeFilename;
		$destPath = $uploadDir . $uniqueName;

		if (move_uploaded_file($file['tmp_name'], $destPath)) {
			$uploadedFile = $uniqueName;

			// Lancer l'analyse OCR
			$ocr = ocrainvoiceGetOCRInstance();
			if ($ocr === false) {
				setEventMessages("Cl&eacute; API Anthropic non configur&eacute;e. Rendez-vous dans la page de configuration du module.", null, 'errors');
				$step = 1;
			} else {
				$ocrData = $ocr->analyzeInvoice($destPath);
				if ($ocrData === false) {
					setEventMessages("Erreur d'analyse OCR: " . $ocr->error, null, 'errors');
					$step = 1;
				} else {
					// Sauvegarder les donnees OCR en session
					$_SESSION['ocrainvoice_data'] = json_encode($ocrData);
					$_SESSION['ocrainvoice_file'] = $uniqueName;
					$_SESSION['ocrainvoice_import_type'] = $import_type;

					// Resoudre le fournisseur
					$supplierInfo = ocrainvoiceResolveSupplier($ocrData);

					setEventMessages("Analyse OCR termin&eacute;e (confiance: " . ($ocrData->confidence ?? 'N/A') . ")", null, 'mesgs');
				}
			}
		} else {
			setEventMessages("Erreur lors du t&eacute;l&eacute;chargement du fichier", null, 'errors');
			$step = 1;
		}
	}
}

// AJAX : Analyser un seul fichier (mode batch)
if ($action == 'analyze_ajax' && !empty($_FILES['invoice_pdf']['tmp_name'])) {
	header('Content-Type: application/json');

	$import_type = GETPOST('import_type', 'alpha');
	if (empty($import_type)) $import_type = 'invoice';

	$file = $_FILES['invoice_pdf'];
	$allowedTypes = array('application/pdf', 'image/jpeg', 'image/png');
	$finfo = finfo_open(FILEINFO_MIME_TYPE);
	$mimeType = finfo_file($finfo, $file['tmp_name']);

	if (!in_array($mimeType, $allowedTypes) || $file['size'] > 20 * 1024 * 1024) {
		echo json_encode(array('success' => false, 'error' => 'Type ou taille invalide'));
		exit;
	}

	$uploadDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/';
	if (!is_dir($uploadDir)) dol_mkdir($uploadDir);
	$safeFilename = pathinfo(dol_sanitizeFileName($file['name']), PATHINFO_FILENAME) . '.' . array('application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png')[$mimeType];
	$uniqueName = date('Ymd_His') . '_' . GETPOST('batch_index', 'int') . '_' . $safeFilename;
	$destPath = $uploadDir . $uniqueName;

	if (!move_uploaded_file($file['tmp_name'], $destPath)) {
		echo json_encode(array('success' => false, 'error' => 'Erreur upload'));
		exit;
	}

	$ocr = ocrainvoiceGetOCRInstance();
	if ($ocr === false) {
		echo json_encode(array('success' => false, 'error' => 'API non configuree'));
		exit;
	}

	$ocrResult = $ocr->analyzeInvoice($destPath);
	if ($ocrResult === false) {
		echo json_encode(array('success' => false, 'error' => $ocr->error, 'filename' => $safeFilename));
		exit;
	}

	// Resoudre le fournisseur
	$supplierInfo = ocrainvoiceResolveSupplier($ocrResult);

	// Stocker en session
	if (!isset($_SESSION['ocrainvoice_batch'])) $_SESSION['ocrainvoice_batch'] = array();
	$batchItem = array(
		'ocr_data' => json_encode($ocrResult),
		'filename' => $safeFilename,
		'stored_file' => $uniqueName,
		'supplier_id' => $supplierInfo['id'],
		'supplier_name' => $supplierInfo['name'],
		'supplier_found' => ($supplierInfo['id'] > 0),
		'invoice_number' => $ocrResult->invoice_number ?? '',
		'invoice_date' => $ocrResult->invoice_date ?? '',
		'amount_total' => $ocrResult->amount_total ?? 0,
		'amount_untaxed' => $ocrResult->amount_untaxed ?? 0,
		'confidence' => $ocrResult->confidence ?? 'low',
		'document_type' => $ocrResult->document_type ?? 'invoice',
	);
	$_SESSION['ocrainvoice_batch'][] = $batchItem;
	$_SESSION['ocrainvoice_import_type'] = $import_type;

	echo json_encode(array(
		'success' => true,
		'filename' => $safeFilename,
		'supplier_name' => $supplierInfo['name'],
		'supplier_found' => ($supplierInfo['id'] > 0),
		'invoice_number' => $ocrResult->invoice_number ?? '',
		'amount_total' => $ocrResult->amount_total ?? 0,
		'confidence' => $ocrResult->confidence ?? 'low',
	));
	exit;
}

// Retour a l'etape 2 (donnees en session) - sauf en mode batch
if (($action == 'editocr' || ($step == 2 && $action != 'analyze' && $action != 'import')) && GETPOST('batch', 'int') != 1 && $action != 'batch_edit' && $action != 'batch_save') {
	if (!empty($_SESSION['ocrainvoice_data'])) {
		$ocrData = json_decode($_SESSION['ocrainvoice_data']);
		$uploadedFile = $_SESSION['ocrainvoice_file'] ?? '';
		$import_type = $_SESSION['ocrainvoice_import_type'] ?? 'invoice';
		$supplierInfo = ocrainvoiceResolveSupplier($ocrData);
		$step = 2;
	} else {
		$step = 1;
	}
}

// BATCH EDIT : Editer un element du batch
if ($action == 'batch_edit') {
	$batchIdx = GETPOST('batch_idx', 'int');
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();
	if (isset($batchItems[$batchIdx])) {
		$item = $batchItems[$batchIdx];
		$ocrData = json_decode($item['ocr_data']);
		$uploadedFile = $item['stored_file'] ?? '';
		$import_type = $_SESSION['ocrainvoice_import_type'] ?? 'invoice';
		$supplierInfo = ocrainvoiceResolveSupplier($ocrData);
		$step = 'batch_edit';
	} else {
		setEventMessages("Element batch introuvable", null, 'errors');
		$step = 1;
	}
}

// BATCH DELETE : Supprimer un element du batch
if ($action == 'batch_delete') {
	$batchIdx = GETPOST('batch_idx', 'int');
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();

	if (isset($batchItems[$batchIdx])) {
		// Supprimer le fichier uploade
		$storedFile = $batchItems[$batchIdx]['stored_file'] ?? '';
		if (!empty($storedFile)) {
			$filePath = DOL_DATA_ROOT . '/ocrainvoice/uploads/' . $storedFile;
			if (file_exists($filePath)) @unlink($filePath);
		}

		$deletedName = $batchItems[$batchIdx]['filename'] ?? '';
		array_splice($_SESSION['ocrainvoice_batch'], $batchIdx, 1);
		setEventMessages("Fichier supprim&eacute; du batch : " . $deletedName, null, 'mesgs');
	}

	// Rediriger vers le tableau batch
	header('Location: ' . $_SERVER["PHP_SELF"] . '?step=2&batch=1&import_type=' . urlencode($import_type));
	exit;
}

// BATCH SAVE : Sauvegarder les modifications d'un element batch
if ($action == 'batch_save') {
	$batchIdx = GETPOST('batch_idx', 'int');
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();

	if (isset($batchItems[$batchIdx])) {
		// Reconstruire les donnees OCR avec les valeurs editees
		$editedOcr = json_decode($batchItems[$batchIdx]['ocr_data']);
		$editedOcr->supplier_name = GETPOST('supplier_name', 'alphanohtml');
		$editedOcr->supplier_vat = GETPOST('supplier_vat', 'alphanohtml');
		$editedOcr->supplier_address = GETPOST('supplier_address', 'alphanohtml');
		$editedOcr->supplier_zip = GETPOST('supplier_zip', 'alphanohtml');
		$editedOcr->supplier_city = GETPOST('supplier_city', 'alphanohtml');
		$editedOcr->supplier_country = GETPOST('supplier_country', 'alphanohtml');
		$editedOcr->supplier_country_code = GETPOST('supplier_country_code', 'alphanohtml');
		$editedOcr->supplier_email = GETPOST('supplier_email', 'alphanohtml');
		$editedOcr->supplier_siret = GETPOST('supplier_siret', 'alphanohtml');
		$editedOcr->invoice_number = GETPOST('invoice_number', 'alphanohtml');
		$editedOcr->invoice_date = GETPOST('invoice_date', 'alphanohtml');
		$editedOcr->due_date = GETPOST('due_date', 'alphanohtml');
		$editedOcr->invoice_label = GETPOST('invoice_label', 'alphanohtml');
		$editedOcr->document_type = (GETPOST('document_type', 'alpha') === 'credit_note' ? 'credit_note' : 'invoice');
		$editedOcr->related_invoice_number = GETPOST('related_invoice_number', 'alphanohtml');
		$editedOcr->vat_rate = price2num(GETPOST('vat_rate', 'alpha'), 'MU');
		$editedOcr->amount_untaxed = price2num(GETPOST('amount_untaxed', 'alpha'), 'MU');
		$editedOcr->amount_total = price2num(GETPOST('amount_total', 'alpha'), 'MU');
		$editedOcr->qty = price2num(GETPOST('qty', 'alpha'), 'MS');
		$editedOcr->pu_ht = price2num(GETPOST('pu_ht', 'alpha'), 'MU');
		$editedOcr->currency = GETPOST('currency', 'alpha');
		if (empty($editedOcr->currency)) $editedOcr->currency = 'EUR';
		if (empty($editedOcr->qty) || $editedOcr->qty <= 0) $editedOcr->qty = 1;

		// Recalculer les montants manquants
		ocrainvoiceRecalcAmounts($editedOcr);

		// Resoudre le fournisseur avec les nouvelles donnees
		$fournisseurID = GETPOST('fournisseur_id', 'int');
		$suppInfo = ocrainvoiceResolveSupplier($editedOcr, $fournisseurID);

		// Si demande de creation fournisseur
		if ($suppInfo['id'] <= 0 && GETPOST('create_supplier', 'int') == 1 && !empty($editedOcr->supplier_name)) {
			$suppInfo['id'] = ocrainvoiceCreateSupplier($editedOcr);
			if ($suppInfo['id'] > 0) {
				$suppInfo['name'] = $editedOcr->supplier_name;
				setEventMessages("Fournisseur cr&eacute;&eacute;: " . $editedOcr->supplier_name, null, 'mesgs');
			}
		}

		// Mettre a jour le batch en session
		$_SESSION['ocrainvoice_batch'][$batchIdx]['ocr_data'] = json_encode($editedOcr);
		$_SESSION['ocrainvoice_batch'][$batchIdx]['supplier_id'] = $suppInfo['id'];
		$_SESSION['ocrainvoice_batch'][$batchIdx]['supplier_name'] = $suppInfo['name'] ?: ($editedOcr->supplier_name ?? '');
		$_SESSION['ocrainvoice_batch'][$batchIdx]['supplier_found'] = ($suppInfo['id'] > 0);
		$_SESSION['ocrainvoice_batch'][$batchIdx]['invoice_number'] = $editedOcr->invoice_number ?? '';
		$_SESSION['ocrainvoice_batch'][$batchIdx]['invoice_date'] = $editedOcr->invoice_date ?? '';
		$_SESSION['ocrainvoice_batch'][$batchIdx]['amount_total'] = $editedOcr->amount_total ?? 0;
		$_SESSION['ocrainvoice_batch'][$batchIdx]['amount_untaxed'] = $editedOcr->amount_untaxed ?? 0;
		$_SESSION['ocrainvoice_batch'][$batchIdx]['document_type'] = $editedOcr->document_type;

		setEventMessages("Modifications sauvegard&eacute;es pour " . $batchItems[$batchIdx]['filename'], null, 'mesgs');
	}

	// Rediriger vers la meme fiche batch_edit (comme dans Dolibarr standard)
	header('Location: ' . $_SERVER["PHP_SELF"] . '?action=batch_edit&batch_idx=' . $batchIdx . '&import_type=' . urlencode($import_type) . '&token=' . newToken());
	exit;
}

// Etape 3 : Creer la facture ou la note de frais
if ($action == 'import') {
	$step = 3;
	$import_type = GETPOST('import_type', 'alpha');
	if (empty($import_type)) $import_type = $_SESSION['ocrainvoice_import_type'] ?? 'invoice';

	// Recuperer les donnees (eventuellement modifiees par l'utilisateur)
	$ocrData = new stdClass();
	$ocrData->supplier_name = GETPOST('supplier_name', 'alphanohtml');
	$ocrData->supplier_name_alias = GETPOST('supplier_name_alias', 'alphanohtml');
	$ocrData->supplier_vat = GETPOST('supplier_vat', 'alphanohtml');
	$ocrData->supplier_address = GETPOST('supplier_address', 'alphanohtml');
	$ocrData->supplier_zip = GETPOST('supplier_zip', 'alphanohtml');
	$ocrData->supplier_city = GETPOST('supplier_city', 'alphanohtml');
	$ocrData->supplier_country = GETPOST('supplier_country', 'alphanohtml');
	$ocrData->supplier_country_code = GETPOST('supplier_country_code', 'alphanohtml');
	$ocrData->supplier_email = GETPOST('supplier_email', 'alphanohtml');
	$ocrData->supplier_siret = GETPOST('supplier_siret', 'alphanohtml');
	$ocrData->invoice_number = GETPOST('invoice_number', 'alphanohtml');
	$ocrData->invoice_date = GETPOST('invoice_date', 'alphanohtml');
	$ocrData->due_date = GETPOST('due_date', 'alphanohtml');
	$ocrData->invoice_label = GETPOST('invoice_label', 'alphanohtml');
	$ocrData->document_type = (GETPOST('document_type', 'alpha') === 'credit_note' ? 'credit_note' : 'invoice');
	$ocrData->related_invoice_number = GETPOST('related_invoice_number', 'alphanohtml');
	$ocrData->vat_rate = price2num(GETPOST('vat_rate', 'alpha'), 'MU');
	$ocrData->amount_untaxed = price2num(GETPOST('amount_untaxed', 'alpha'), 'MU');
	$ocrData->amount_total = price2num(GETPOST('amount_total', 'alpha'), 'MU');
	$ocrData->qty = price2num(GETPOST('qty', 'alpha'), 'MS');
	$ocrData->pu_ht = price2num(GETPOST('pu_ht', 'alpha'), 'MU');
	$ocrData->currency = GETPOST('currency', 'alpha');
	if (empty($ocrData->currency)) $ocrData->currency = 'EUR';
	if (empty($ocrData->qty) || $ocrData->qty <= 0) $ocrData->qty = 1;

	// Recalculer le montant manquant a partir des 2 autres
	ocrainvoiceRecalcAmounts($ocrData);

	// Recuperer les lignes editees par l'utilisateur si presentes (lignes du formulaire),
	// sinon retomber sur les lignes brutes de la session OCR.
	$ocrData->lines = array();
	if (getDolGlobalString('OCRAINVOICE_IMPORT_LINES') && (int) GETPOST('use_detailed_lines', 'int') === 1) {
		$postedLines = GETPOST('lines', 'array');
		if (is_array($postedLines) && count($postedLines) > 0) {
			foreach ($postedLines as $pl) {
				if (!is_array($pl)) continue;
				$lobj = new stdClass();
				$lobj->ref = isset($pl['ref']) ? trim((string) $pl['ref']) : '';
				$lobj->label = isset($pl['label']) ? trim((string) $pl['label']) : '';
				$lobj->qty = isset($pl['qty']) ? (float) price2num($pl['qty'], 'MS') : 1;
				if ($lobj->qty <= 0) $lobj->qty = 1;
				$lobj->unit_price = isset($pl['unit_price']) ? (float) price2num($pl['unit_price'], 'MU') : 0;
				$lobj->vat_rate = isset($pl['vat_rate']) ? (float) price2num($pl['vat_rate'], 'MU') : 0;
				$lobj->total_ht = isset($pl['total_ht']) ? (float) price2num($pl['total_ht'], 'MT') : 0;
				if ($lobj->total_ht == 0 && $lobj->unit_price > 0) {
					$lobj->total_ht = round($lobj->unit_price * $lobj->qty, 2);
				}
				// Ignorer les lignes totalement vides
				if (empty($lobj->label) && $lobj->total_ht == 0 && $lobj->unit_price == 0) continue;
				$ocrData->lines[] = $lobj;
			}
		}
	}


	$uploadedFile = $_SESSION['ocrainvoice_file'] ?? '';

	if ($import_type == 'expense') {
		// --- NOTE DE FRAIS ---

		// Creer le fournisseur si demande
		$supplierInfo = array('id' => 0, 'name' => $ocrData->supplier_name ?? '', 'action' => 'expense');
		if (GETPOST('create_supplier', 'int') == 1 && !empty($ocrData->supplier_name)) {
			// D'abord verifier s'il existe deja
			$existingSupplier = ocrainvoiceResolveSupplier($ocrData);
			if ($existingSupplier['id'] > 0) {
				$supplierInfo = $existingSupplier;
				setEventMessages("Fournisseur existant trouv&eacute;: " . $existingSupplier['name'], null, 'mesgs');
			} else {
				$newSupplierId = ocrainvoiceCreateSupplier($ocrData);
				if ($newSupplierId > 0) {
					$supplierInfo = array('id' => $newSupplierId, 'name' => $ocrData->supplier_name, 'action' => 'created');
					setEventMessages("Fournisseur cr&eacute;&eacute;: " . $ocrData->supplier_name, null, 'mesgs');
				} else {
					setEventMessages("Avertissement: impossible de cr&eacute;er le fournisseur, la note de frais sera quand m&ecirc;me cr&eacute;&eacute;e", null, 'warnings');
				}
			}
		}

		$importResult = ocrainvoiceCreateExpenseReport($ocrData);

		// Attacher le PDF
		if ($importResult['error'] == 0 && $importResult['expenseid'] > 0 && !empty($uploadedFile)) {
			$filePath = DOL_DATA_ROOT . '/ocrainvoice/uploads/' . $uploadedFile;
			ocrainvoiceAttachFileToExpenseReport($importResult['expenseid'], $filePath);

			$processedDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/processed/';
			if (!is_dir($processedDir)) dol_mkdir($processedDir);
			@rename($filePath, $processedDir . $uploadedFile);
		}

		// Log
		ocrainvoiceLogImport($ocrData, $supplierInfo, $importResult, $uploadedFile, 'expense');

		if ($importResult['error'] == 0) {
			setEventMessages("Note de frais cr&eacute;&eacute;e avec succ&egrave;s", null, 'mesgs');
		} else {
			setEventMessages("Erreur: " . $importResult['message'], null, 'errors');
		}
	} else {
		// --- FACTURE FOURNISSEUR ---
		$fournisseurID = GETPOST('fournisseur_id', 'int');
		$supplierInfo = ocrainvoiceResolveSupplier($ocrData, $fournisseurID);

		if ($supplierInfo['id'] <= 0) {
			if (GETPOST('create_supplier', 'int') == 1) {
				$supplierInfo['id'] = ocrainvoiceCreateSupplier($ocrData);
				if ($supplierInfo['id'] > 0) {
					$supplierInfo['action'] = 'created';
					$supplierInfo['name'] = $ocrData->supplier_name;
				}
			}

			if ($supplierInfo['id'] <= 0) {
				setEventMessages("Fournisseur non trouv&eacute;. Veuillez s&eacute;lectionner un fournisseur existant ou cr&eacute;er le tiers manuellement.", null, 'errors');
				$step = 2;
				$supplierInfo = ocrainvoiceResolveSupplier($ocrData);
			}
		}

		if ($step == 3 && $supplierInfo['id'] > 0) {
			$importResult = ocrainvoiceCreateSupplierInvoice($ocrData, $supplierInfo['id']);

			// Attacher le PDF
			if ($importResult['error'] == 0 && $importResult['factureid'] > 0 && !empty($uploadedFile)) {
				$filePath = DOL_DATA_ROOT . '/ocrainvoice/uploads/' . $uploadedFile;
				ocrainvoiceAttachFileToInvoice($importResult['factureid'], $filePath);

				$processedDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/processed/';
				if (!is_dir($processedDir)) dol_mkdir($processedDir);
				@rename($filePath, $processedDir . $uploadedFile);
			}

			ocrainvoiceLogImport($ocrData, $supplierInfo, $importResult, $uploadedFile, 'invoice');

			if ($importResult['error'] == 0) {
				setEventMessages((($importResult['type'] ?? '') === 'credit_note' ? "Avoir cr&eacute;&eacute;" : "Facture cr&eacute;&eacute;e") . " avec succ&egrave;s. Vous pouvez maintenant &eacute;diter/supprimer les lignes directement sur la fiche facture.", null, 'mesgs');
				// Nettoyer la session AVANT redirection vers la fiche facture native Dolibarr
				unset($_SESSION['ocrainvoice_data']);
				unset($_SESSION['ocrainvoice_file']);
				unset($_SESSION['ocrainvoice_import_type']);
				// Redirection vers la fiche facture (interface native d'edition: crayon + poubelle par ligne)
				header('Location: ' . DOL_URL_ROOT . '/fourn/facture/card.php?facid=' . ((int) $importResult['factureid']));
				exit;
			} elseif ($importResult['error'] == 3) {
				setEventMessages("Facture en doublon: " . $importResult['message'], null, 'warnings');
			} else {
				setEventMessages("Erreur: " . $importResult['message'], null, 'errors');
			}
		}
	}

	// Nettoyer la session
	if ($step == 3) {
		unset($_SESSION['ocrainvoice_data']);
		unset($_SESSION['ocrainvoice_file']);
		unset($_SESSION['ocrainvoice_import_type']);
	}
}


// ============================
// ACTION : Import batch
// ============================
if ($action == 'import_batch') {
	$step = 'batch_result';
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();
	$import_type = $_SESSION['ocrainvoice_import_type'] ?? 'invoice';
	$batchResults = array();

	$selectedItems = GETPOST('batch_select', 'array');
	if (empty($selectedItems)) $selectedItems = array();

	foreach ($batchItems as $idx => $item) {
		if (!in_array($idx, $selectedItems)) continue;

		$ocrDataBatch = json_decode($item['ocr_data']);
		if (!$ocrDataBatch) continue;

		// S'assurer que les montants sont coherents
		ocrainvoiceRecalcAmounts($ocrDataBatch);

		// Utiliser le supplier_id sauvegarde en session si disponible
		$savedSupplierId = (int) ($item['supplier_id'] ?? 0);
		$suppInfo = ocrainvoiceResolveSupplier($ocrDataBatch, $savedSupplierId);
		$batchRes = array('filename' => $item['filename'], 'error' => 0, 'message' => '');

		if ($import_type == 'expense') {
			$result = ocrainvoiceCreateExpenseReport($ocrDataBatch);
			$batchRes['error'] = $result['error'];
			$batchRes['message'] = $result['message'];
			$batchRes['url'] = $result['expenseurl'] ?? '';
			if ($result['error'] == 0 && $result['expenseid'] > 0 && !empty($item['stored_file'])) {
				$filePath = DOL_DATA_ROOT . '/ocrainvoice/uploads/' . $item['stored_file'];
				ocrainvoiceAttachFileToExpenseReport($result['expenseid'], $filePath);
				$processedDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/processed/';
				if (!is_dir($processedDir)) dol_mkdir($processedDir);
				@rename($filePath, $processedDir . $item['stored_file']);
			}
			ocrainvoiceLogImport($ocrDataBatch, $suppInfo, $result, $item['filename'], 'expense');
		} else {
			if ($suppInfo['id'] <= 0) {
				// Creer le fournisseur automatiquement si nom disponible
				if (!empty($ocrDataBatch->supplier_name)) {
					$suppInfo['id'] = ocrainvoiceCreateSupplier($ocrDataBatch);
					if ($suppInfo['id'] > 0) $suppInfo['name'] = $ocrDataBatch->supplier_name;
				}
			}

			if ($suppInfo['id'] <= 0) {
				$batchRes['error'] = 1;
				$batchRes['message'] = 'Fournisseur non trouvé: ' . ($ocrDataBatch->supplier_name ?? '?');
			} else {
				$result = ocrainvoiceCreateSupplierInvoice($ocrDataBatch, $suppInfo['id']);
				$batchRes['error'] = $result['error'];
				$batchRes['message'] = $result['message'];
				$batchRes['url'] = $result['factureurl'] ?? '';
				if ($result['error'] == 0 && $result['factureid'] > 0 && !empty($item['stored_file'])) {
					$filePath = DOL_DATA_ROOT . '/ocrainvoice/uploads/' . $item['stored_file'];
					ocrainvoiceAttachFileToInvoice($result['factureid'], $filePath);
					$processedDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/processed/';
					if (!is_dir($processedDir)) dol_mkdir($processedDir);
					@rename($filePath, $processedDir . $item['stored_file']);
				}
				ocrainvoiceLogImport($ocrDataBatch, $suppInfo, $result, $item['filename'], 'invoice');
			}
		}
		$batchResults[] = $batchRes;
	}

	// Nettoyer la session batch
	unset($_SESSION['ocrainvoice_batch']);
	unset($_SESSION['ocrainvoice_import_type']);
}

/**
 * Log d'import dans la base
 */
function ocrainvoiceLogImport($ocrData, $supplierInfo, $importResult, $filename, $type = 'invoice')
{
	global $db, $user;

	$objectId = 0;
	if ($type == 'expense') {
		$objectId = $importResult['expenseid'] ?? 0;
	} else {
		$objectId = $importResult['factureid'] ?? 0;
	}

	$sql = "INSERT INTO " . MAIN_DB_PREFIX . "ocrainvoice_log";
	$sql .= " (date_import, fk_user, filename, supplier_name, invoice_ref, amount_total, fk_supplier, fk_invoice, status, message)";
	$sql .= " VALUES ('" . $db->idate(dol_now()) . "', " . $user->id;
	$sql .= ", '" . $db->escape($filename) . "'";
	$sql .= ", '" . $db->escape($ocrData->supplier_name ?? '') . "'";
	$sql .= ", '" . $db->escape($ocrData->invoice_number ?? '') . "'";
	$sql .= ", " . ((float) ($ocrData->amount_total ?? 0));
	$sql .= ", " . ($supplierInfo['id'] > 0 ? $supplierInfo['id'] : 'NULL');
	$status = (int) ($importResult['error'] ?? 0);
	if ($status == 0 && ($importResult['type'] ?? '') === 'credit_note') {
		$status = 8;	// badge « Avoir » dans l'historique
	}
	$sql .= ", " . ($objectId > 0 ? $objectId : 'NULL');
	$sql .= ", " . $status;
	$sql .= ", '" . $db->escape(substr(($type == 'expense' ? '[NDF] ' : '[FAC] ') . ($importResult['message'] ?? ''), 0, 255)) . "')";

	$db->query($sql);
}


/*
 * View
 */

// Cache-buster base sur la date de modif des assets pour eviter les vieux cachés navigateur
$jsPath = dol_buildpath('/ocrainvoice/js/ocrainvoice.js', 0);
$cssPath = dol_buildpath('/ocrainvoice/css/ocrainvoice.css', 0);
$jsVersion = @filemtime(DOL_DOCUMENT_ROOT . '/custom/ocrainvoice/js/ocrainvoice.js') ?: time();
$cssVersion = @filemtime(DOL_DOCUMENT_ROOT . '/custom/ocrainvoice/css/ocrainvoice.css') ?: time();
$morejs = array('/ocrainvoice/js/ocrainvoice.js?v=' . $jsVersion);
$morecss = array('/ocrainvoice/css/ocrainvoice.css?v=' . $cssVersion);


if ($import_type == 'expense') {
	$title = "Import note de frais par OCR IA";
	$picto = 'trip';
} else {
	$title = "Import facture fournisseur par OCR IA";
	$picto = 'bill';
}

llxHeader('', $title, '', '', 0, 0, $morejs, $morecss);

print load_fiche_titre($title, '', $picto);


// ============================================================
// ETAPE 1 : Upload du PDF
// ============================================================
if ($step == 1) {
	// Verifier la configuration
	$apiKey = getDolGlobalString('OCRAINVOICE_ANTHROPIC_API_KEY');
	if (empty($apiKey)) {
		print '<div class="warning">';
		print '<strong>Module non configur&eacute;</strong> - Veuillez configurer votre cl&eacute; API Anthropic dans ';
		print '<a href="' . dol_buildpath('/ocrainvoice/admin/setup.php', 1) . '">la page de configuration</a>.';
		print '</div>';
		print '<br>';
	}

	print '<div class="fichecenter">';

	print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '" enctype="multipart/form-data" id="ocrainvoice-upload-form">';
	print '<input type="hidden" name="token" value="' . newToken() . '">';
	print '<input type="hidden" name="action" value="analyze">';
	print '<input type="hidden" name="import_type" value="' . dol_escape_htmltag($import_type) . '">';

	// Bandeau indiquant le mode
	$typeLabel = ($import_type == 'expense') ? $langs->trans("OcrAiImportAsExpense") : $langs->trans("OcrAiImportAsInvoice");
	$typeIcon = ($import_type == 'expense') ? 'trip' : 'bill';
	print '<div style="background-color:#f0f0f0; padding:10px 15px; margin-bottom:15px; border-radius:4px;">';
	print img_picto('', $typeIcon) . ' <strong>' . $typeLabel . '</strong>';
	print '</div>';

	print '<div class="ocrainvoice-upload-zone" id="drop-zone">';
	print '<div class="upload-content">';
	print '<p class="upload-icon">' . img_picto('', 'file', 'style="width:48px"') . '</p>';
	print '<p class="upload-text"><strong>Glissez-d&eacute;posez votre facture PDF ici</strong></p>';
	print '<p class="upload-subtext">ou cliquez pour s&eacute;lectionner un fichier</p>';
	print '<p class="upload-formats">Formats accept&eacute;s : PDF, JPEG, PNG (max 20 MB)</p>';
	print '<input type="file" name="invoice_pdf" id="invoice-file" accept=".pdf,.jpg,.jpeg,.png" required>';
	print '</div>';
	print '<div id="file-info" style="display:none;">';
	print '<p id="file-name"></p>';
	print '<p id="file-size"></p>';
	print '</div>';
	print '</div>';

	print '<br>';
	print '<div class="center">';
	print '<button type="submit" class="button" id="analyze-btn" disabled>';
	print img_picto('', 'search') . ' Analyser avec Claude AI';
	print '</button>';
	print '<div id="loading-indicator" style="display:none; margin-top:10px;">';
	print '<img src="' . DOL_URL_ROOT . '/theme/eldy/img/working.gif" alt="loading"> Analyse en cours... (cela peut prendre 10-30 secondes)';
	print '</div>';
	print '</div>';

	print '</form>';

	print '</div>';
}

// ============================================================
// ETAPE 2 : Validation des donnees OCR
// ============================================================
if ($step == 2 && $ocrData) {

	print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
	print '<input type="hidden" name="token" value="' . newToken() . '">';
	print '<input type="hidden" name="action" value="import">';
	print '<input type="hidden" name="import_type" value="' . dol_escape_htmltag($import_type) . '">';

	// Confiance
	$confidenceColors = array('high' => '#28a745', 'medium' => '#ffc107', 'low' => '#dc3545');
	$confidenceLabels = array('high' => 'Elev&eacute;e', 'medium' => 'Moyenne', 'low' => 'Faible');
	$conf_level = $ocrData->confidence ?? 'low';
	print '<div class="ocrainvoice-confidence" style="background-color:' . ($confidenceColors[$conf_level] ?? '#999') . '20; border-left: 4px solid ' . ($confidenceColors[$conf_level] ?? '#999') . '; padding: 10px; margin-bottom: 15px;">';
	print '<strong>Confiance de l\'extraction :</strong> ' . ($confidenceLabels[$conf_level] ?? 'Inconnue');
	if (!empty($ocrData->notes)) {
		print ' - <em>' . dol_escape_htmltag($ocrData->notes) . '</em>';
	}
	print '</div>';

	// Bandeau type d'import
	$typeLabel = ($import_type == 'expense') ? $langs->trans("OcrAiImportAsExpense") : $langs->trans("OcrAiImportAsInvoice");
	$typeIcon = ($import_type == 'expense') ? 'trip' : 'bill';
	print '<div style="background-color:#f0f0f0; padding:8px 15px; margin-bottom:15px; border-radius:4px;">';
	print img_picto('', $typeIcon) . ' <strong>Type d\'import :</strong> ' . $typeLabel;
	print '</div>';

	print '<div class="fichecenter">';
	print '<div class="fichehalfleft">';

	// Recuperer les donnees Dolibarr du tiers si trouve
	$supplierFound = ($supplierInfo && $supplierInfo['id'] > 0);
	$tp = $supplierFound ? $supplierInfo['thirdparty'] : null;

	if ($import_type != 'expense') {
		// === FOURNISSEUR (seulement pour les factures) ===
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'company') . ' Fournisseur</td></tr>';

		// Resultat de la recherche automatique
		print '<tr class="oddeven"><td class="titlefieldcreate">Recherche automatique</td><td>';
		if ($supplierFound) {
			print '<strong style="color:green">' . img_picto('', 'tick') . ' ' . $tp->getNomUrl(1) . '</strong>';
			print '<input type="hidden" name="fournisseur_id" value="' . $supplierInfo['id'] . '">';
		} else {
			print '<span style="color:orange">' . img_picto('', 'warning') . ' Aucun fournisseur correspondant trouv&eacute;</span>';
		}
		print '</td></tr>';

		if (!$supplierFound) {
			// Fournisseur non trouve : proposer selection ou creation
			print '<tr class="oddeven"><td>S&eacute;lectionner un fournisseur existant</td><td>';
			print $form->select_company(GETPOST('fournisseur_id', 'int'), 'fournisseur_id', 's.fournisseur=1', 'SelectThirdParty', 0, 0, null, 0, 'minwidth300');
			print '</td></tr>';

			print '<tr class="oddeven"><td>Ou cr&eacute;er un nouveau</td><td>';
			print '<label><input type="checkbox" name="create_supplier" value="1" id="cb_create_supplier"> ';
			print 'Cr&eacute;er le fournisseur avec les donn&eacute;es ci-dessous</label>';
			print '</td></tr>';

			// Champs editables pour creer le fournisseur
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'search') . ' Donn&eacute;es du fournisseur &agrave; cr&eacute;er</td></tr>';

			print '<tr class="oddeven"><td>Nom <span class="fieldrequired">*</span></td><td>';
			print '<input type="text" name="supplier_name" value="' . dol_escape_htmltag($ocrData->supplier_name ?? '') . '" size="40" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Nom alternatif</td><td>';
			print '<input type="text" name="supplier_name_alias" value="" size="40" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>N&deg; TVA intracom.</td><td>';
			print '<input type="text" name="supplier_vat" value="' . dol_escape_htmltag($ocrData->supplier_vat ?? '') . '" size="30" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>SIRET</td><td>';
			print '<input type="text" name="supplier_siret" value="' . dol_escape_htmltag($ocrData->supplier_siret ?? '') . '" size="30" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Adresse</td><td>';
			print '<input type="text" name="supplier_address" value="' . dol_escape_htmltag($ocrData->supplier_address ?? '') . '" size="50" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Code postal / Ville</td><td>';
			print '<input type="text" name="supplier_zip" value="' . dol_escape_htmltag($ocrData->supplier_zip ?? '') . '" size="8" class="flat"> ';
			print '<input type="text" name="supplier_city" value="' . dol_escape_htmltag($ocrData->supplier_city ?? '') . '" size="25" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Pays (code)</td><td>';
			print '<input type="text" name="supplier_country" value="' . dol_escape_htmltag($ocrData->supplier_country ?? '') . '" size="20" class="flat"> ';
			print '<input type="text" name="supplier_country_code" value="' . dol_escape_htmltag($ocrData->supplier_country_code ?? '') . '" size="4" class="flat" placeholder="FR">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Email</td><td>';
			print '<input type="text" name="supplier_email" value="' . dol_escape_htmltag($ocrData->supplier_email ?? '') . '" size="40" class="flat">';
			print '</td></tr>';
		} else {
			// Fournisseur trouve : afficher donnees Dolibarr actuelles
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'company') . ' Donn&eacute;es actuelles Dolibarr</td></tr>';

			print '<tr class="oddeven"><td>Nom</td><td><strong>' . dol_escape_htmltag($tp->nom) . '</strong></td></tr>';
			if (!empty($tp->name_alias)) {
				print '<tr class="oddeven"><td>Nom alternatif</td><td>' . dol_escape_htmltag($tp->name_alias) . '</td></tr>';
			}
			if (!empty($tp->tva_intra)) {
				print '<tr class="oddeven"><td>N&deg; TVA intracom.</td><td>' . dol_escape_htmltag($tp->tva_intra) . '</td></tr>';
			}
			if (!empty($tp->idprof2)) {
				print '<tr class="oddeven"><td>SIRET</td><td>' . dol_escape_htmltag($tp->idprof2) . '</td></tr>';
			}
			$addrParts = array();
			if (!empty($tp->address)) $addrParts[] = $tp->address;
			if (!empty($tp->zip) || !empty($tp->town)) $addrParts[] = trim($tp->zip . ' ' . $tp->town);
			if (!empty($tp->country)) $addrParts[] = $tp->country;
			if (!empty($addrParts)) {
				print '<tr class="oddeven"><td>Adresse</td><td>' . dol_escape_htmltag(implode(', ', $addrParts)) . '</td></tr>';
			}
			if (!empty($tp->email)) {
				print '<tr class="oddeven"><td>Email</td><td>' . dol_escape_htmltag($tp->email) . '</td></tr>';
			}

			// Donnees OCR extraites (informatif, en lecture seule)
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'search') . ' Donn&eacute;es OCR extraites (informatif)</td></tr>';
			$ocrFields = array(
				'Nom OCR' => $ocrData->supplier_name ?? '',
				'TVA OCR' => $ocrData->supplier_vat ?? '',
				'SIRET OCR' => $ocrData->supplier_siret ?? '',
				'Adresse OCR' => trim(($ocrData->supplier_address ?? '') . ' ' . ($ocrData->supplier_zip ?? '') . ' ' . ($ocrData->supplier_city ?? '')),
				'Email OCR' => $ocrData->supplier_email ?? '',
			);
			foreach ($ocrFields as $label => $val) {
				if (!empty($val)) {
					print '<tr class="oddeven"><td><em>' . $label . '</em></td><td class="opacitymedium">' . dol_escape_htmltag($val) . '</td></tr>';
				}
			}

			// Champs hidden pour transmettre les infos OCR du fournisseur
			print '<input type="hidden" name="supplier_name" value="' . dol_escape_htmltag($ocrData->supplier_name ?? '') . '">';
			print '<input type="hidden" name="supplier_name_alias" value="">';
			print '<input type="hidden" name="supplier_vat" value="' . dol_escape_htmltag($ocrData->supplier_vat ?? '') . '">';
			print '<input type="hidden" name="supplier_siret" value="' . dol_escape_htmltag($ocrData->supplier_siret ?? '') . '">';
			print '<input type="hidden" name="supplier_address" value="' . dol_escape_htmltag($ocrData->supplier_address ?? '') . '">';
			print '<input type="hidden" name="supplier_zip" value="' . dol_escape_htmltag($ocrData->supplier_zip ?? '') . '">';
			print '<input type="hidden" name="supplier_city" value="' . dol_escape_htmltag($ocrData->supplier_city ?? '') . '">';
			print '<input type="hidden" name="supplier_country" value="' . dol_escape_htmltag($ocrData->supplier_country ?? '') . '">';
			print '<input type="hidden" name="supplier_country_code" value="' . dol_escape_htmltag($ocrData->supplier_country_code ?? '') . '">';
			print '<input type="hidden" name="supplier_email" value="' . dol_escape_htmltag($ocrData->supplier_email ?? '') . '">';
		}

		print '</table>';
	} else {
		// === INFO NOTE DE FRAIS ===
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'trip') . ' Note de frais</td></tr>';

		print '<tr class="oddeven"><td class="titlefieldcreate">Employ&eacute;</td><td>';
		print '<strong>' . dol_escape_htmltag($user->getFullName($langs)) . '</strong>';
		print '</td></tr>';

		if ($supplierFound) {
			// Fournisseur deja connu
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'company') . ' Fournisseur identifi&eacute;</td></tr>';
			print '<tr class="oddeven"><td>Fournisseur</td><td><strong style="color:green">' . img_picto('', 'tick') . ' ' . $tp->getNomUrl(1) . '</strong></td></tr>';
			if (!empty($tp->name_alias)) {
				print '<tr class="oddeven"><td>Nom alternatif</td><td>' . dol_escape_htmltag($tp->name_alias) . '</td></tr>';
			}
			if (!empty($tp->tva_intra)) {
				print '<tr class="oddeven"><td>N&deg; TVA</td><td>' . dol_escape_htmltag($tp->tva_intra) . '</td></tr>';
			}

			// Donnees OCR (informatif)
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'search') . ' Donn&eacute;es OCR (informatif)</td></tr>';
			$ocrFields = array(
				'Nom OCR' => $ocrData->supplier_name ?? '',
				'TVA OCR' => $ocrData->supplier_vat ?? '',
				'SIRET OCR' => $ocrData->supplier_siret ?? '',
			);
			foreach ($ocrFields as $label => $val) {
				if (!empty($val)) {
					print '<tr class="oddeven"><td><em>' . $label . '</em></td><td class="opacitymedium">' . dol_escape_htmltag($val) . '</td></tr>';
				}
			}
		} else {
			// Fournisseur non trouve
			print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'company') . ' Fournisseur (non identifi&eacute;)</td></tr>';
			print '<tr class="oddeven"><td>Recherche</td><td><span style="color:orange">' . img_picto('', 'warning') . ' Aucun fournisseur correspondant</span></td></tr>';

			print '<tr class="oddeven"><td>Cr&eacute;er le tiers fournisseur</td><td>';
			print '<label><input type="checkbox" name="create_supplier" value="1" id="cb_create_supplier_exp"> ';
			print 'Cr&eacute;er le fournisseur avec les donn&eacute;es ci-dessous</label>';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Nom / Commerce</td><td>';
			print '<input type="text" name="supplier_name" value="' . dol_escape_htmltag($ocrData->supplier_name ?? '') . '" size="40" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Nom alternatif</td><td>';
			print '<input type="text" name="supplier_name_alias" value="" size="40" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>N&deg; TVA intracom.</td><td>';
			print '<input type="text" name="supplier_vat" value="' . dol_escape_htmltag($ocrData->supplier_vat ?? '') . '" size="30" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>SIRET</td><td>';
			print '<input type="text" name="supplier_siret" value="' . dol_escape_htmltag($ocrData->supplier_siret ?? '') . '" size="30" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Adresse</td><td>';
			print '<input type="text" name="supplier_address" value="' . dol_escape_htmltag($ocrData->supplier_address ?? '') . '" size="50" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Code postal / Ville</td><td>';
			print '<input type="text" name="supplier_zip" value="' . dol_escape_htmltag($ocrData->supplier_zip ?? '') . '" size="8" class="flat"> ';
			print '<input type="text" name="supplier_city" value="' . dol_escape_htmltag($ocrData->supplier_city ?? '') . '" size="25" class="flat">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Pays (code)</td><td>';
			print '<input type="text" name="supplier_country" value="' . dol_escape_htmltag($ocrData->supplier_country ?? '') . '" size="20" class="flat"> ';
			print '<input type="text" name="supplier_country_code" value="' . dol_escape_htmltag($ocrData->supplier_country_code ?? '') . '" size="4" class="flat" placeholder="FR">';
			print '</td></tr>';

			print '<tr class="oddeven"><td>Email</td><td>';
			print '<input type="text" name="supplier_email" value="' . dol_escape_htmltag($ocrData->supplier_email ?? '') . '" size="40" class="flat">';
			print '</td></tr>';
		}

		// Champs hidden pour transmettre les infos OCR du fournisseur
		if ($supplierFound) {
			print '<input type="hidden" name="supplier_name" value="' . dol_escape_htmltag($ocrData->supplier_name ?? '') . '">';
			print '<input type="hidden" name="supplier_name_alias" value="">';
			print '<input type="hidden" name="supplier_vat" value="' . dol_escape_htmltag($ocrData->supplier_vat ?? '') . '">';
			print '<input type="hidden" name="supplier_siret" value="' . dol_escape_htmltag($ocrData->supplier_siret ?? '') . '">';
			print '<input type="hidden" name="supplier_address" value="' . dol_escape_htmltag($ocrData->supplier_address ?? '') . '">';
			print '<input type="hidden" name="supplier_zip" value="' . dol_escape_htmltag($ocrData->supplier_zip ?? '') . '">';
			print '<input type="hidden" name="supplier_city" value="' . dol_escape_htmltag($ocrData->supplier_city ?? '') . '">';
			print '<input type="hidden" name="supplier_country" value="' . dol_escape_htmltag($ocrData->supplier_country ?? '') . '">';
			print '<input type="hidden" name="supplier_country_code" value="' . dol_escape_htmltag($ocrData->supplier_country_code ?? '') . '">';
			print '<input type="hidden" name="supplier_email" value="' . dol_escape_htmltag($ocrData->supplier_email ?? '') . '">';
		}

		print '</table>';
	}

	print '</div>'; // fichehalfleft

	print '<div class="fichehalfright">';

	// === DOCUMENT ===
	$docTitle = ($import_type == 'expense') ? 'D&eacute;pense' : 'Facture';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'pdf') . ' ' . $docTitle . '</td></tr>';

	if ($import_type != 'expense') {
		print '<tr class="oddeven"><td class="titlefieldcreate">N&deg; Facture <span class="fieldrequired">*</span></td><td>';
		print '<input type="text" name="invoice_number" value="' . dol_escape_htmltag($ocrData->invoice_number ?? '') . '" size="30" class="flat" required>';
		print '</td></tr>';
		$isCreditNote = ocrainvoiceIsCreditNote($ocrData);
		print '<tr class="oddeven"><td>Type de document</td><td>';
		print '<select name="document_type" class="flat">';
		print '<option value="invoice"' . ($isCreditNote ? '' : ' selected') . '>Facture</option>';
		print '<option value="credit_note"' . ($isCreditNote ? ' selected' : '') . '>Avoir</option>';
		print '</select>';
		print '</td></tr>';
		print '<tr class="oddeven"><td>Facture corrig&eacute;e</td><td>';
		print '<input type="text" name="related_invoice_number" value="' . dol_escape_htmltag($ocrData->related_invoice_number ?? '') . '" size="30" class="flat" placeholder="r&eacute;f. fournisseur, pour un avoir">';
		print '</td></tr>';
	} else {
		print '<input type="hidden" name="invoice_number" value="' . dol_escape_htmltag($ocrData->invoice_number ?? '') . '">';
	}

	print '<tr class="oddeven"><td' . ($import_type != 'expense' ? ' class="titlefieldcreate"' : '') . '>Date <span class="fieldrequired">*</span></td><td>';
	print '<input type="date" name="invoice_date" value="' . dol_escape_htmltag($ocrData->invoice_date ?? '') . '" class="flat" required>';
	print '</td></tr>';

	if ($import_type != 'expense') {
		print '<tr class="oddeven"><td>Date &eacute;ch&eacute;ance</td><td>';
		print '<input type="date" name="due_date" value="' . dol_escape_htmltag($ocrData->due_date ?? '') . '" class="flat">';
		print '</td></tr>';
	} else {
		print '<input type="hidden" name="due_date" value="">';
	}

	print '<tr class="oddeven"><td>Libell&eacute;</td><td>';
	print '<input type="text" name="invoice_label" value="' . dol_escape_htmltag($ocrData->invoice_label ?? '') . '" size="50" class="flat">';
	print '</td></tr>';

	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'money-bill-alt') . ' Montants</td></tr>';

	// Devise
	$currency = $ocrData->currency ?? 'EUR';
	print '<tr class="oddeven"><td>Devise</td><td>';
	print '<select name="currency" class="flat">';
	$currencies = array('EUR' => 'EUR - Euro', 'USD' => 'USD - Dollar US', 'GBP' => 'GBP - Livre Sterling', 'CHF' => 'CHF - Franc Suisse', 'CAD' => 'CAD - Dollar Canadien', 'JPY' => 'JPY - Yen', 'CNY' => 'CNY - Yuan', 'AUD' => 'AUD - Dollar Australien');
	foreach ($currencies as $code => $label) {
		$sel = ($code == $currency) ? ' selected' : '';
		print '<option value="' . $code . '"' . $sel . '>' . $label . '</option>';
	}
	print '</select>';
	print '</td></tr>';

	// Taux TVA %
	$vatRate = $ocrData->vat_rate ?? 0;
	if ($vatRate == 0 && !empty($ocrData->amount_untaxed) && !empty($ocrData->amount_tax) && $ocrData->amount_untaxed > 0) {
		$vatRate = round(($ocrData->amount_tax / $ocrData->amount_untaxed) * 100, 2);
	}
	print '<tr class="oddeven"><td>Taux TVA</td><td>';
	print '<input type="text" name="vat_rate" id="vat_rate" value="' . ($vatRate > 0 ? price($vatRate) : '0') . '" size="8" class="flat right"> %';
	print '</td></tr>';

	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'list') . ' Ligne de facture</td></tr>';

	// Quantite
	$qty = (float)($ocrData->qty ?? 1);
	if ($qty <= 0) $qty = 1;
	print '<tr class="oddeven"><td>Qt&eacute;</td><td>';
	print '<input type="text" name="qty" id="ocr_qty" value="' . $qty . '" size="5" class="flat right">';
	print '</td></tr>';

	// P.U. HT
	$puht = (float)($ocrData->pu_ht ?? 0);
	$amountHT = (float)($ocrData->amount_untaxed ?? 0);
	if ($puht <= 0 && $amountHT > 0 && $qty > 0) {
		$puht = round($amountHT / $qty, 5);
	}
	print '<tr class="oddeven"><td>P.U. HT</td><td>';
	print '<input type="text" name="pu_ht" id="ocr_pu_ht" value="' . price($puht) . '" size="15" class="flat right">';
	print '</td></tr>';

	// Total HT (calcule = qty x pu_ht)
	print '<tr class="oddeven"><td>Total HT</td><td>';
	print '<input type="text" name="amount_untaxed" id="amount_untaxed" value="' . price($ocrData->amount_untaxed ?? 0) . '" size="15" class="flat right">';
	print '</td></tr>';

	print '<tr class="oddeven"><td>Total TTC</td><td>';
	print '<input type="text" name="amount_total" id="amount_total" value="' . price($ocrData->amount_total ?? 0) . '" size="15" class="flat right bold">';
	print '</td></tr>';

	print '<tr class="oddeven"><td colspan="2" class="opacitymedium" style="font-size:0.9em; font-style:italic;">Modifiez Qt&eacute; ou P.U. HT — le Total HT se recalcule automatiquement. Renseignez 2 des 3 champs (TVA%, Total HT, TTC).</td></tr>';

	print '</table>';

	print '</div>'; // fichehalfright
	print '</div>'; // fichecenter

	print '<div class="clearboth"></div>';

	// Pas de bloc "Lignes detaillees" sur la page d'import :
	// le panneau Facture (Qty / PU HT / Total HT / TTC) est la seule source de verite.
	// L'edition fine ligne par ligne se fait apres creation, sur la fiche facture
	// native Dolibarr (boutons crayon + poubelle par ligne).
	print '<input type="hidden" name="use_detailed_lines" value="0">';

	// === PREVISUALISATION PDF ===
	if (!empty($uploadedFile)) {
		$viewUrl = dol_buildpath('/ocrainvoice/viewfile.php', 1) . '?file=' . urlencode($uploadedFile);
		print '<br>';
		print '<div class="fichecenter">';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>' . img_picto('', 'pdf') . ' Pr&eacute;visualisation du document</td></tr>';
		print '<tr class="oddeven"><td style="padding:0">';
		print '<iframe src="' . $viewUrl . '" style="width:100%; height:600px; border:none;"></iframe>';
		print '</td></tr>';
		print '</table>';
		print '</div>';
	}

	print '<br>';

	print '<div class="center">';
	print '<a href="' . $_SERVER["PHP_SELF"] . '?import_type=' . urlencode($import_type) . '" class="button button-cancel">' . img_picto('', 'back') . ' Retour</a> &nbsp; ';
	if ($import_type == 'expense') {
		print '<button type="submit" class="button">';
		print img_picto('', 'trip') . ' Cr&eacute;er la note de frais';
		print '</button>';
	} else {
		print '<button type="submit" class="button">';
		print img_picto('', 'bill') . ' Cr&eacute;er la facture fournisseur';
		print '</button>';
	}
	print '</div>';

	print '</form>';
}

// ============================================================
// ETAPE 3 : Resultat
// ============================================================
if ($step == 3 && $importResult) {

	print '<div class="fichecenter">';

	if ($importResult['error'] == 0) {
		print '<div class="ocrainvoice-result success">';
		if ($import_type == 'expense') {
			print '<h3>' . img_picto('', 'tick') . ' Note de frais cr&eacute;&eacute;e avec succ&egrave;s</h3>';
		} else {
			print '<h3>' . img_picto('', 'tick') . ' Facture fournisseur cr&eacute;&eacute;e avec succ&egrave;s</h3>';
		}
		print '<p>' . $importResult['message'] . '</p>';
		if (!empty($importResult['factureurl'])) {
			print '<p>' . $importResult['factureurl'] . '</p>';
		}
		if (!empty($importResult['expenseurl'])) {
			print '<p>' . $importResult['expenseurl'] . '</p>';
		}
		print '</div>';
	} elseif ($importResult['error'] == 3) {
		print '<div class="ocrainvoice-result warning">';
		print '<h3>' . img_picto('', 'warning') . ' Doublon d&eacute;tect&eacute;</h3>';
		print '<p>' . $importResult['message'] . '</p>';
		print '</div>';
	} else {
		print '<div class="ocrainvoice-result error">';
		print '<h3>' . img_picto('', 'error') . ' Erreur lors de la cr&eacute;ation</h3>';
		print '<p>' . $importResult['message'] . '</p>';
		print '</div>';
	}

	print '<br>';
	print '<div class="center">';
	print '<a href="' . $_SERVER["PHP_SELF"] . '" class="button">' . img_picto('', 'file') . ' Importer un autre document</a>';
	if (!empty($importResult['factureid']) && $importResult['factureid'] > 0) {
		print ' &nbsp; <a href="' . DOL_URL_ROOT . '/fourn/facture/card.php?facid=' . $importResult['factureid'] . '" class="button">' . img_picto('', 'bill') . ' Voir la facture</a>';
	}
	if (!empty($importResult['expenseid']) && $importResult['expenseid'] > 0) {
		print ' &nbsp; <a href="' . DOL_URL_ROOT . '/expensereport/card.php?id=' . $importResult['expenseid'] . '" class="button">' . img_picto('', 'trip') . ' Voir la note de frais</a>';
	}
	print '</div>';

	print '</div>';
}

// ============================================================
// BATCH : Etape 2 - Tableau recapitulatif
// ============================================================
if ($step == 2 && GETPOST('batch', 'int') == 1) {
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();

	if (empty($batchItems)) {
		print '<div class="warning">Aucune facture analys&eacute;e en session. Veuillez recommencer.</div>';
		print '<br><div class="center"><a href="' . $_SERVER["PHP_SELF"] . '?import_type=' . urlencode($import_type) . '" class="button">' . img_picto('', 'back') . ' Retour</a></div>';
	} else {
		$nbOk = 0;
		$nbWarn = 0;
		foreach ($batchItems as $item) {
			if ($item['supplier_found']) $nbOk++; else $nbWarn++;
		}

		print '<div style="background-color:#f0f0f0; padding:10px 15px; margin-bottom:15px; border-radius:4px;">';
		print '<strong>Import batch : ' . count($batchItems) . ' fichiers analys&eacute;s</strong>';
		print ' &mdash; ' . $nbOk . ' fournisseur(s) identifi&eacute;(s)';
		if ($nbWarn > 0) print ', <span style="color:orange">' . $nbWarn . ' non identifi&eacute;(s)</span>';
		print '</div>';

		print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
		print '<input type="hidden" name="token" value="' . newToken() . '">';
		print '<input type="hidden" name="action" value="import_batch">';
		print '<input type="hidden" name="import_type" value="' . dol_escape_htmltag($import_type) . '">';

		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		print '<td style="width:30px"><input type="checkbox" id="batch_select_all" checked></td>';
		print '<td>Fichier</td>';
		print '<td>Fournisseur</td>';
		print '<td>N&deg; Facture</td>';
		print '<td>Date</td>';
		print '<td class="right">HT</td>';
		print '<td class="right">TTC</td>';
		print '<td>Confiance</td>';
		print '<td class="center">Actions</td>';
		print '</tr>';

		$confidenceColors = array('high' => '#28a745', 'medium' => '#ffc107', 'low' => '#dc3545');

		foreach ($batchItems as $idx => $item) {
			print '<tr class="oddeven">';
			// Checkbox
			print '<td><input type="checkbox" name="batch_select[]" value="' . $idx . '" class="batch-cb" checked></td>';
			// Fichier
			print '<td>' . img_picto('', 'pdf') . ' ' . dol_escape_htmltag($item['filename']) . '</td>';
			// Fournisseur
			print '<td>';
			if ($item['supplier_found']) {
				$s = new Societe($db);
				if ($s->fetch($item['supplier_id']) > 0) {
					print img_picto('', 'tick', 'style="color:green"') . ' ' . $s->getNomUrl(1);
				} else {
					print '<span style="color:green">' . img_picto('', 'tick') . ' ' . dol_escape_htmltag($item['supplier_name']) . '</span>';
				}
			} else {
				print '<span style="color:orange">' . img_picto('', 'warning') . ' ' . dol_escape_htmltag($item['supplier_name']);
				print ' <em>(sera cr&eacute;&eacute;)</em></span>';
			}
			print '</td>';
			// N° facture
			print '<td>' . dol_escape_htmltag($item['invoice_number']) . (($item['document_type'] ?? '') === 'credit_note' ? ' <em>(avoir)</em>' : '') . '</td>';
			// Date
			print '<td>' . dol_escape_htmltag($item['invoice_date']) . '</td>';
			// Montants
			print '<td class="right">' . price($item['amount_untaxed']) . ' &euro;</td>';
			print '<td class="right"><strong>' . price($item['amount_total']) . ' &euro;</strong></td>';
			// Confiance
			$conf = $item['confidence'] ?? 'low';
			$confColor = $confidenceColors[$conf] ?? '#999';
			$confLabels = array('high' => 'Haute', 'medium' => 'Moyenne', 'low' => 'Faible');
			print '<td><span style="color:' . $confColor . '">' . ($confLabels[$conf] ?? '?') . '</span></td>';
			// Actions
			print '<td class="center nowraponall">';
			print '<a href="' . $_SERVER["PHP_SELF"] . '?action=batch_edit&batch_idx=' . $idx . '&import_type=' . urlencode($import_type) . '&token=' . newToken() . '">' . img_picto('Editer', 'edit') . '</a>';
			print ' &nbsp; <a href="' . $_SERVER["PHP_SELF"] . '?action=batch_delete&batch_idx=' . $idx . '&import_type=' . urlencode($import_type) . '&token=' . newToken() . '" onclick="return confirm(\'Supprimer ce fichier du batch ?\')">' . img_picto('Supprimer', 'delete') . '</a>';
			print '</td>';
			print '</tr>';
		}

		// Total
		$totalHT = 0;
		$totalTTC = 0;
		foreach ($batchItems as $item) {
			$totalHT += (float)($item['amount_untaxed'] ?? 0);
			$totalTTC += (float)($item['amount_total'] ?? 0);
		}
		print '<tr class="liste_total">';
		print '<td colspan="5"><strong>TOTAL</strong></td>';
		print '<td class="right"><strong>' . price($totalHT) . ' &euro;</strong></td>';
		print '<td class="right"><strong>' . price($totalTTC) . ' &euro;</strong></td>';
		print '<td></td>';
		print '<td></td>';
		print '</tr>';

		print '</table>';

		print '<br>';
		print '<div class="center">';
		print '<a href="' . $_SERVER["PHP_SELF"] . '?import_type=' . urlencode($import_type) . '" class="button button-cancel">' . img_picto('', 'back') . ' Annuler</a> &nbsp; ';
		$btnLabel = ($import_type == 'expense') ? 'Cr&eacute;er les notes de frais' : 'Cr&eacute;er les factures fournisseur';
		print '<button type="submit" class="button">' . img_picto('', 'bill') . ' ' . $btnLabel . '</button>';
		print '</div>';

		print '</form>';

		// JS pour le select all
		print '<script>
		document.getElementById("batch_select_all").addEventListener("change", function() {
			var cbs = document.querySelectorAll(".batch-cb");
			for (var i = 0; i < cbs.length; i++) { cbs[i].checked = this.checked; }
		});
		</script>';
	}
}

// ============================================================
// BATCH EDIT : Edition d'un element batch
// ============================================================
if ($step === 'batch_edit' && $ocrData) {
	$batchIdx = GETPOST('batch_idx', 'int');
	$batchItems = $_SESSION['ocrainvoice_batch'] ?? array();
	$batchFilename = $batchItems[$batchIdx]['filename'] ?? '';

	print '<div style="background-color:#e8f0fe; padding:10px 15px; margin-bottom:15px; border-radius:4px;">';
	print img_picto('', 'edit') . ' <strong>Edition batch : ' . dol_escape_htmltag($batchFilename) . '</strong>';
	print ' (fichier ' . ($batchIdx + 1) . '/' . count($batchItems) . ')';
	print '</div>';

	print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
	print '<input type="hidden" name="token" value="' . newToken() . '">';
	print '<input type="hidden" name="action" value="batch_save">';
	print '<input type="hidden" name="batch_idx" value="' . $batchIdx . '">';
	print '<input type="hidden" name="import_type" value="' . dol_escape_htmltag($import_type) . '">';

	// Confiance
	$confidenceColors = array('high' => '#28a745', 'medium' => '#ffc107', 'low' => '#dc3545');
	$confidenceLabels = array('high' => 'Elev&eacute;e', 'medium' => 'Moyenne', 'low' => 'Faible');
	$conf_level = $ocrData->confidence ?? 'low';
	print '<div style="background-color:' . ($confidenceColors[$conf_level] ?? '#999') . '20; border-left: 4px solid ' . ($confidenceColors[$conf_level] ?? '#999') . '; padding: 10px; margin-bottom: 15px;">';
	print '<strong>Confiance :</strong> ' . ($confidenceLabels[$conf_level] ?? 'Inconnue');
	if (!empty($ocrData->notes)) print ' - <em>' . dol_escape_htmltag($ocrData->notes) . '</em>';
	print '</div>';

	print '<div class="fichecenter">';
	print '<div class="fichehalfleft">';

	$supplierFound = ($supplierInfo && $supplierInfo['id'] > 0);
	$tp = $supplierFound ? $supplierInfo['thirdparty'] : null;

	// --- FOURNISSEUR ---
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'company') . ' Fournisseur</td></tr>';

	print '<tr class="oddeven"><td class="titlefieldcreate">Recherche automatique</td><td>';
	if ($supplierFound) {
		print '<strong style="color:green">' . img_picto('', 'tick') . ' ' . $tp->getNomUrl(1) . '</strong>';
		print '<input type="hidden" name="fournisseur_id" value="' . $supplierInfo['id'] . '">';
	} else {
		print '<span style="color:orange">' . img_picto('', 'warning') . ' Non trouv&eacute;</span>';
	}
	print '</td></tr>';

	if (!$supplierFound) {
		print '<tr class="oddeven"><td>S&eacute;lectionner existant</td><td>';
		print $form->select_company(0, 'fournisseur_id', 's.fournisseur=1', 'SelectThirdParty', 0, 0, null, 0, 'minwidth300');
		print '</td></tr>';

		print '<tr class="oddeven"><td>Ou cr&eacute;er</td><td>';
		print '<label><input type="checkbox" name="create_supplier" value="1"> Cr&eacute;er le fournisseur</label>';
		print '</td></tr>';
	}

	print '<tr class="oddeven"><td>Nom</td><td><input type="text" name="supplier_name" value="' . dol_escape_htmltag($ocrData->supplier_name ?? '') . '" size="40" class="flat"></td></tr>';
	print '<tr class="oddeven"><td>N&deg; TVA</td><td><input type="text" name="supplier_vat" value="' . dol_escape_htmltag($ocrData->supplier_vat ?? '') . '" size="30" class="flat"></td></tr>';
	print '<tr class="oddeven"><td>SIRET</td><td><input type="text" name="supplier_siret" value="' . dol_escape_htmltag($ocrData->supplier_siret ?? '') . '" size="30" class="flat"></td></tr>';
	print '<tr class="oddeven"><td>Adresse</td><td><input type="text" name="supplier_address" value="' . dol_escape_htmltag($ocrData->supplier_address ?? '') . '" size="50" class="flat"></td></tr>';
	print '<tr class="oddeven"><td>CP / Ville</td><td><input type="text" name="supplier_zip" value="' . dol_escape_htmltag($ocrData->supplier_zip ?? '') . '" size="8" class="flat"> <input type="text" name="supplier_city" value="' . dol_escape_htmltag($ocrData->supplier_city ?? '') . '" size="25" class="flat"></td></tr>';
	print '<tr class="oddeven"><td>Pays</td><td><input type="text" name="supplier_country" value="' . dol_escape_htmltag($ocrData->supplier_country ?? '') . '" size="20" class="flat"> <input type="text" name="supplier_country_code" value="' . dol_escape_htmltag($ocrData->supplier_country_code ?? '') . '" size="4" class="flat" placeholder="FR"></td></tr>';
	print '<tr class="oddeven"><td>Email</td><td><input type="text" name="supplier_email" value="' . dol_escape_htmltag($ocrData->supplier_email ?? '') . '" size="40" class="flat"></td></tr>';
	print '</table>';

	print '</div>'; // fichehalfleft
	print '<div class="fichehalfright">';

	// --- FACTURE ---
	print '<table class="noborder centpercent">';
	$docTitle = ($import_type == 'expense') ? 'D&eacute;pense' : 'Facture';
	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'pdf') . ' ' . $docTitle . '</td></tr>';

	if ($import_type != 'expense') {
		print '<tr class="oddeven"><td class="titlefieldcreate">N&deg; Facture</td><td><input type="text" name="invoice_number" value="' . dol_escape_htmltag($ocrData->invoice_number ?? '') . '" size="30" class="flat"></td></tr>';
		$beCreditNote = ocrainvoiceIsCreditNote($ocrData);
		print '<tr class="oddeven"><td>Type de document</td><td><select name="document_type" class="flat">';
		print '<option value="invoice"' . ($beCreditNote ? '' : ' selected') . '>Facture</option>';
		print '<option value="credit_note"' . ($beCreditNote ? ' selected' : '') . '>Avoir</option>';
		print '</select></td></tr>';
		print '<tr class="oddeven"><td>Facture corrig&eacute;e</td><td><input type="text" name="related_invoice_number" value="' . dol_escape_htmltag($ocrData->related_invoice_number ?? '') . '" size="30" class="flat" placeholder="r&eacute;f. fournisseur, pour un avoir"></td></tr>';
	} else {
		print '<input type="hidden" name="invoice_number" value="' . dol_escape_htmltag($ocrData->invoice_number ?? '') . '">';
	}
	print '<tr class="oddeven"><td>Date</td><td><input type="date" name="invoice_date" value="' . dol_escape_htmltag($ocrData->invoice_date ?? '') . '" class="flat"></td></tr>';
	if ($import_type != 'expense') {
		print '<tr class="oddeven"><td>Ech&eacute;ance</td><td><input type="date" name="due_date" value="' . dol_escape_htmltag($ocrData->due_date ?? '') . '" class="flat"></td></tr>';
	} else {
		print '<input type="hidden" name="due_date" value="">';
	}
	print '<tr class="oddeven"><td>Libell&eacute;</td><td><input type="text" name="invoice_label" value="' . dol_escape_htmltag($ocrData->invoice_label ?? '') . '" size="50" class="flat"></td></tr>';

	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'money-bill-alt') . ' Montants</td></tr>';

	// Devise batch_edit
	$beCurrency = $ocrData->currency ?? 'EUR';
	print '<tr class="oddeven"><td>Devise</td><td>';
	print '<select name="currency" class="flat">';
	$currencies = array('EUR' => 'EUR - Euro', 'USD' => 'USD - Dollar US', 'GBP' => 'GBP - Livre Sterling', 'CHF' => 'CHF - Franc Suisse', 'CAD' => 'CAD - Dollar Canadien', 'JPY' => 'JPY - Yen', 'CNY' => 'CNY - Yuan', 'AUD' => 'AUD - Dollar Australien');
	foreach ($currencies as $code => $label) {
		$sel = ($code == $beCurrency) ? ' selected' : '';
		print '<option value="' . $code . '"' . $sel . '>' . $label . '</option>';
	}
	print '</select></td></tr>';

	// Taux TVA %
	$beVatRate = $ocrData->vat_rate ?? 0;
	if ($beVatRate == 0 && !empty($ocrData->amount_untaxed) && !empty($ocrData->amount_tax) && $ocrData->amount_untaxed > 0) {
		$beVatRate = round(($ocrData->amount_tax / $ocrData->amount_untaxed) * 100, 2);
	}
	print '<tr class="oddeven"><td>Taux TVA</td><td><input type="text" name="vat_rate" id="vat_rate" value="' . ($beVatRate > 0 ? price($beVatRate) : '0') . '" size="8" class="flat right"> %</td></tr>';

	print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'list') . ' Ligne de facture</td></tr>';

	// Quantite batch_edit
	$beQty = (float)($ocrData->qty ?? 1);
	if ($beQty <= 0) $beQty = 1;
	print '<tr class="oddeven"><td>Qt&eacute;</td><td><input type="text" name="qty" id="ocr_qty" value="' . $beQty . '" size="5" class="flat right"></td></tr>';

	// P.U. HT batch_edit
	$bePuht = (float)($ocrData->pu_ht ?? 0);
	$beAmountHT = (float)($ocrData->amount_untaxed ?? 0);
	if ($bePuht <= 0 && $beAmountHT > 0 && $beQty > 0) {
		$bePuht = round($beAmountHT / $beQty, 5);
	}
	print '<tr class="oddeven"><td>P.U. HT</td><td><input type="text" name="pu_ht" id="ocr_pu_ht" value="' . price($bePuht) . '" size="15" class="flat right"></td></tr>';

	print '<tr class="oddeven"><td>Total HT</td><td><input type="text" name="amount_untaxed" id="amount_untaxed" value="' . price($ocrData->amount_untaxed ?? 0) . '" size="15" class="flat right"></td></tr>';
	print '<tr class="oddeven"><td>Total TTC</td><td><input type="text" name="amount_total" id="amount_total" value="' . price($ocrData->amount_total ?? 0) . '" size="15" class="flat right bold"></td></tr>';
	print '<tr class="oddeven"><td colspan="2" class="opacitymedium" style="font-size:0.9em; font-style:italic;">Modifiez Qt&eacute; ou P.U. HT — le Total HT se recalcule. Renseignez 2 des 3 (TVA%, HT, TTC).</td></tr>';
	print '</table>';

	print '</div>'; // fichehalfright
	print '</div>'; // fichecenter

	print '<div class="clearboth"></div>';

	// === PREVISUALISATION PDF ===
	if (!empty($uploadedFile)) {
		$viewUrl = dol_buildpath('/ocrainvoice/viewfile.php', 1) . '?file=' . urlencode($uploadedFile);
		print '<br>';
		print '<div class="fichecenter">';
		print '<table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>' . img_picto('', 'pdf') . ' Pr&eacute;visualisation du document</td></tr>';
		print '<tr class="oddeven"><td style="padding:0">';
		print '<iframe src="' . $viewUrl . '" style="width:100%; height:600px; border:none;"></iframe>';
		print '</td></tr>';
		print '</table>';
		print '</div>';
	}

	print '<br>';
	print '<div class="center">';
	// Navigation prev/next
	if ($batchIdx > 0) {
		print '<a href="' . $_SERVER["PHP_SELF"] . '?action=batch_edit&batch_idx=' . ($batchIdx - 1) . '&import_type=' . urlencode($import_type) . '&token=' . newToken() . '" class="button">' . img_picto('', 'back') . ' Pr&eacute;c&eacute;dent</a> &nbsp; ';
	}
	print '<a href="' . $_SERVER["PHP_SELF"] . '?action=batch_delete&batch_idx=' . $batchIdx . '&import_type=' . urlencode($import_type) . '&token=' . newToken() . '" class="button button-cancel" onclick="return confirm(\'Supprimer ce fichier du batch ?\')">' . img_picto('', 'delete') . ' Supprimer</a> &nbsp; ';
	print '<a href="' . $_SERVER["PHP_SELF"] . '?step=2&batch=1&import_type=' . urlencode($import_type) . '" class="button">' . img_picto('', 'list') . ' Retour au tableau</a> &nbsp; ';
	print '<button type="submit" class="button">' . img_picto('', 'check') . ' Sauvegarder</button>';
	if ($batchIdx < count($batchItems) - 1) {
		print ' &nbsp; <a href="' . $_SERVER["PHP_SELF"] . '?action=batch_edit&batch_idx=' . ($batchIdx + 1) . '&import_type=' . urlencode($import_type) . '&token=' . newToken() . '" class="button">' . img_picto('', 'next') . ' Suivant</a>';
	}
	print '</div>';

	print '</form>';
}

// ============================================================
// BATCH : Resultat d'import
// ============================================================
if ($step === 'batch_result' && !empty($batchResults)) {
	$nbSuccess = 0;
	$nbError = 0;
	foreach ($batchResults as $br) {
		if ($br['error'] == 0) $nbSuccess++; else $nbError++;
	}

	print '<div class="fichecenter">';

	print '<div style="background-color:#f0f0f0; padding:10px 15px; margin-bottom:15px; border-radius:4px;">';
	print '<strong>R&eacute;sultat import batch</strong> &mdash; ';
	if ($nbSuccess > 0) print '<span style="color:green">' . $nbSuccess . ' cr&eacute;&eacute;e(s)</span>';
	if ($nbSuccess > 0 && $nbError > 0) print ', ';
	if ($nbError > 0) print '<span style="color:red">' . $nbError . ' erreur(s)</span>';
	print '</div>';

	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre">';
	print '<td>Fichier</td><td>Statut</td><td>D&eacute;tail</td>';
	print '</tr>';

	foreach ($batchResults as $br) {
		print '<tr class="oddeven">';
		print '<td>' . img_picto('', 'pdf') . ' ' . dol_escape_htmltag($br['filename']) . '</td>';
		if ($br['error'] == 0) {
			print '<td><span style="color:green">' . img_picto('', 'tick') . ' Cr&eacute;&eacute;e</span></td>';
			print '<td>' . ($br['url'] ?? $br['message']) . '</td>';
		} elseif ($br['error'] == 3) {
			print '<td><span style="color:orange">' . img_picto('', 'warning') . ' Doublon</span></td>';
			print '<td>' . dol_escape_htmltag($br['message']) . '</td>';
		} else {
			print '<td><span style="color:red">' . img_picto('', 'error') . ' Erreur</span></td>';
			print '<td>' . dol_escape_htmltag($br['message']) . '</td>';
		}
		print '</tr>';
	}

	print '</table>';

	print '<br>';
	print '<div class="center">';
	print '<a href="' . $_SERVER["PHP_SELF"] . '?import_type=' . urlencode($import_type) . '" class="button">' . img_picto('', 'file') . ' Importer d\'autres documents</a>';
	print ' &nbsp; <a href="' . dol_buildpath('/ocrainvoice/list.php', 1) . '" class="button">' . img_picto('', 'list') . ' Voir le journal</a>';
	print '</div>';

	print '</div>';
}

llxFooter();
$db->close();
