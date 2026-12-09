<?php
/* Copyright (C) 2024-2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    lib/ocrainvoice.lib.php
 * \ingroup ocrainvoice
 * \brief   Fonctions principales du module OCR AI Invoice
 */

require_once DOL_DOCUMENT_ROOT . '/core/lib/company.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT . '/product/class/product.class.php';

/**
 * Prépare les onglets de la page d'administration
 *
 * @return array
 */
function ocrainvoiceAdminPrepareHead()
{
	global $langs, $conf;
	$langs->load('ocrainvoice@ocrainvoice');

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath('/ocrainvoice/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dol_buildpath('/ocrainvoice/admin/about.php', 1);
	$head[$h][1] = $langs->trans('About');
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'ocrainvoice');

	return $head;
}

/**
 * Instancie la classe AnthropicOCR avec la configuration courante
 *
 * @return AnthropicOCR|false
 */
function ocrainvoiceGetOCRInstance()
{
	global $conf;

	dol_include_once('/ocrainvoice/class/anthropic_ocr.class.php');

	$apiKey = getDolGlobalString('OCRAINVOICE_ANTHROPIC_API_KEY');
	$model = getDolGlobalString('OCRAINVOICE_ANTHROPIC_MODEL');

	if (empty($apiKey)) {
		dol_syslog("ocrainvoiceGetOCRInstance: Clé API Anthropic non configurée", LOG_ERR);
		return false;
	}

	return new AnthropicOCR($apiKey, $model);
}

/**
 * Vrai si le document lu est un avoir (document_type posé par l'OCR, le formulaire
 * ou ocrainvoiceRecalcAmounts).
 *
 * @param  object $ocrData
 * @return bool
 */
function ocrainvoiceIsCreditNote($ocrData)
{
	return strtolower((string) ($ocrData->document_type ?? '')) === 'credit_note';
}

/**
 * Recalcule les montants manquants a partir de 2 des 3 valeurs (HT, TVA%, TTC)
 *
 * @param  object $ocrData  Objet avec vat_rate, amount_untaxed, amount_total
 * @return void             Modifie l'objet en place
 */
function ocrainvoiceRecalcAmounts(&$ocrData)
{
	// Un avoir se reconnaît aussi à ses montants signés. Ses montants sont gardés en
	// valeur absolue : FactureFournisseur::addline() pose lui-même le signe négatif
	// sur les lignes d'un avoir (TYPE_CREDIT_NOTE).
	if ((float) ($ocrData->amount_total ?? 0) < 0 || (float) ($ocrData->amount_untaxed ?? 0) < 0) {
		$ocrData->document_type = 'credit_note';
	}
	if (ocrainvoiceIsCreditNote($ocrData)) {
		foreach (array('amount_untaxed', 'amount_tax', 'amount_total', 'pu_ht') as $field) {
			if (isset($ocrData->$field) && is_numeric($ocrData->$field)) {
				$ocrData->$field = abs((float) $ocrData->$field);
			}
		}
		if (!empty($ocrData->lines) && is_array($ocrData->lines)) {
			foreach ($ocrData->lines as $line) {
				foreach (array('unit_price', 'total_ht') as $field) {
					if (is_object($line) && isset($line->$field) && is_numeric($line->$field)) {
						$line->$field = abs((float) $line->$field);
					}
				}
			}
		}
	}

	$ht = (float) ($ocrData->amount_untaxed ?? 0);
	$ttc = (float) ($ocrData->amount_total ?? 0);
	$vatRate = (float) ($ocrData->vat_rate ?? 0);

	if ($ht > 0 && $vatRate >= 0 && $ttc == 0) {
		// HT + TVA% => TTC
		$ocrData->amount_total = round($ht * (1 + $vatRate / 100), 2);
		$ocrData->amount_tax = round($ht * $vatRate / 100, 2);
	} elseif ($ttc > 0 && $vatRate >= 0 && $ht == 0) {
		// TTC + TVA% => HT
		$ocrData->amount_untaxed = round($ttc / (1 + $vatRate / 100), 2);
		$ocrData->amount_tax = round($ttc - $ocrData->amount_untaxed, 2);
	} elseif ($ht > 0 && $ttc > 0) {
		// HT + TTC => TVA%
		if ($ht > 0) {
			$ocrData->vat_rate = round(($ttc / $ht - 1) * 100, 2);
		}
		$ocrData->amount_tax = round($ttc - $ht, 2);
	} else {
		// Pas assez de donnees, calculer amount_tax si possible
		$ocrData->amount_tax = round($ttc - $ht, 2);
		if ($ocrData->amount_tax < 0) $ocrData->amount_tax = 0;
	}
}

/**
 * Recherche un fournisseur par numéro de TVA
 *
 * @param  string $vatNumber  Numéro TVA
 * @return int                ID du fournisseur ou -1
 */
function ocrainvoiceFournisseurIdfromVAT($vatNumber)
{
	global $db;

	$vatNumber = preg_replace('/\s+/', '', $vatNumber);
	if (empty($vatNumber)) return -1;

	$sql = 'SELECT rowid FROM ' . MAIN_DB_PREFIX . "societe WHERE tva_intra='" . $db->escape($vatNumber) . "'";
	$sql .= " AND entity IN (" . getEntity('societe') . ") LIMIT 1";

	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		dol_syslog("ocrainvoiceFournisseurIdfromVAT: trouvé ID=" . $obj->rowid . " pour TVA=$vatNumber");
		return $obj->rowid;
	}

	return -1;
}

/**
 * Recherche un fournisseur par nom exact
 *
 * @param  string $name  Nom du fournisseur
 * @return int           ID ou -1
 */
function ocrainvoiceFournisseurIdfromExactName($name)
{
	global $db;

	if (empty(trim($name))) return -1;

	$sql = 'SELECT rowid FROM ' . MAIN_DB_PREFIX . "societe WHERE (nom = '" . $db->escape(trim($name)) . "' OR name_alias = '" . $db->escape(trim($name)) . "')";
	$sql .= " AND entity IN (" . getEntity('societe') . ")";
	$sql .= " ORDER BY status DESC LIMIT 1";

	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		dol_syslog("ocrainvoiceFournisseurIdfromExactName: trouvé ID=" . $obj->rowid . " pour nom=$name");
		return $obj->rowid;
	}

	return -1;
}

/**
 * Recherche un fournisseur par nom approximatif (LIKE)
 *
 * @param  string $name  Nom partiel
 * @return array         Tableau d'objets {rowid, nom}
 */
function ocrainvoiceSearchFournisseurs($name)
{
	global $db, $conf;

	$results = array();
	$search = '%' . $db->escape($name) . '%';

	$sql = 'SELECT rowid, nom FROM ' . MAIN_DB_PREFIX . "societe";
	$sql .= " WHERE fournisseur = 1 AND (nom LIKE '" . $search . "' OR name_alias LIKE '" . $search . "')";
	$sql .= " AND entity = " . $conf->entity;
	$sql .= " ORDER BY nom ASC LIMIT 20";

	$resql = $db->query($sql);
	if ($resql) {
		while ($obj = $db->fetch_object($resql)) {
			$results[] = $obj;
		}
	}

	return $results;
}

/**
 * Crée un fournisseur dans Dolibarr à partir des données OCR
 *
 * @param  object $data  Données du fournisseur
 * @return int           ID du fournisseur créé ou -1
 */
function ocrainvoiceCreateSupplier($data)
{
	global $db, $user;

	if (empty(trim($data->supplier_name ?? ''))) {
		dol_syslog("ocrainvoiceCreateSupplier: nom fournisseur vide", LOG_WARNING);
		return -1;
	}

	$s = new Societe($db);
	$s->name = $data->supplier_name;
	$s->name_alias = $data->supplier_name_alias ?? '';
	$s->email = $data->supplier_email ?? '';
	$s->client = 0;
	$s->fournisseur = 1;
	$s->tva_assuj = 1;

	// Adresse
	$s->address = $data->supplier_address ?? '';
	$s->zip = $data->supplier_zip ?? '';
	$s->town = $data->supplier_city ?? '';

	// Pays
	if (!empty($data->supplier_country_code)) {
		$s->country_code = $data->supplier_country_code;
		$s->country_id = getCountry($data->supplier_country_code, '3', $db);
	} elseif (!empty($data->supplier_country)) {
		$s->country = $data->supplier_country;
		$s->country_id = getCountry('', '3', $db, '', 1, $data->supplier_country);
	}

	// TVA
	$s->tva_intra = $data->supplier_vat ?? '';
	$s->idprof2 = $data->supplier_siret ?? ''; // SIRET

	// Codes automatiques
	$s->get_codeclient($s, 0);
	$s->get_codefournisseur($s, 1);
	if (empty($s->code_fournisseur)) {
		$s->code_fournisseur = strtoupper(substr($s->name, 0, 24));
	}

	dol_syslog("ocrainvoiceCreateSupplier: tentative création " . $s->name);

	$result = $s->verify();
	if ($result < 0) {
		dol_syslog("ocrainvoiceCreateSupplier: erreur verify: " . $s->errorsToString(), LOG_ERR);
		return -1;
	}

	$db->begin();
	$result = $s->create($user);
	if ($result <= 0) {
		$db->rollback();
		dol_syslog("ocrainvoiceCreateSupplier: erreur create: " . $s->error, LOG_ERR);
		return -1;
	}

	$db->commit();
	dol_syslog("ocrainvoiceCreateSupplier: OK, ID=" . $result);
	return $result;
}

/**
 * Résout le fournisseur : cherche d'abord par TVA, puis par nom exact
 * Retourne les données complètes du tiers si trouvé
 *
 * @param  object $ocrData    Données OCR
 * @param  int    $forcedId   ID fournisseur forcé par l'utilisateur
 * @return array              ['id' => int, 'name' => string, 'action' => string, 'thirdparty' => Societe|null]
 */
function ocrainvoiceResolveSupplier($ocrData, $forcedId = 0)
{
	global $db;

	// Si l'utilisateur a choisi un fournisseur
	if ($forcedId > 0) {
		$s = new Societe($db);
		if ($s->fetch($forcedId) > 0) {
			return array('id' => $forcedId, 'name' => $s->nom, 'action' => 'found', 'thirdparty' => $s);
		}
	}

	// Recherche par TVA
	if (!empty($ocrData->supplier_vat)) {
		$id = ocrainvoiceFournisseurIdfromVAT($ocrData->supplier_vat);
		if ($id > 0) {
			$s = new Societe($db);
			$s->fetch($id);
			return array('id' => $id, 'name' => $s->nom, 'action' => 'found', 'thirdparty' => $s);
		}
	}

	// Recherche par nom exact
	if (!empty($ocrData->supplier_name)) {
		$id = ocrainvoiceFournisseurIdfromExactName($ocrData->supplier_name);
		if ($id > 0) {
			$s = new Societe($db);
			$s->fetch($id);
			return array('id' => $id, 'name' => $s->nom, 'action' => 'found', 'thirdparty' => $s);
		}
	}

	// Recherche par nom alternatif
	if (!empty($ocrData->supplier_name_alias)) {
		$id = ocrainvoiceFournisseurIdfromExactName($ocrData->supplier_name_alias);
		if ($id > 0) {
			$s = new Societe($db);
			$s->fetch($id);
			return array('id' => $id, 'name' => $s->nom, 'action' => 'found', 'thirdparty' => $s);
		}
	}

	return array('id' => -1, 'name' => $ocrData->supplier_name ?? '', 'action' => 'not_found', 'thirdparty' => null);
}

/**
 * Id de la facture fournisseur d'un tiers portant cette référence fournisseur, 0 sinon.
 *
 * @param  int    $socid              Fournisseur
 * @param  string $refSupplier        Numéro porté par le document
 * @param  bool   $excludeCreditNotes Ignorer les avoirs (recherche de la facture corrigée)
 * @return int
 */
function ocrainvoiceFindSupplierInvoiceId($socid, $refSupplier, $excludeCreditNotes = false)
{
	global $db;

	$refSupplier = trim((string) $refSupplier);
	if ($socid <= 0 || $refSupplier === '') {
		return 0;
	}
	$sql = 'SELECT rowid FROM ' . MAIN_DB_PREFIX . "facture_fourn WHERE fk_soc = " . ((int) $socid);
	$sql .= " AND ref_supplier = '" . $db->escape($refSupplier) . "' AND entity IN (" . getEntity('facture_fourn') . ")";
	if ($excludeCreditNotes) {
		$sql .= " AND type <> " . ((int) FactureFournisseur::TYPE_CREDIT_NOTE);
	}
	$sql .= " ORDER BY rowid DESC LIMIT 1";
	$resql = $db->query($sql);
	if ($resql && ($obj = $db->fetch_object($resql))) {
		return (int) $obj->rowid;
	}
	return 0;
}

/**
 * Crée une facture fournisseur dans Dolibarr ; un avoir (ocrainvoiceIsCreditNote) devient
 * un avoir fournisseur, rattaché à la facture corrigée si related_invoice_number est connu.
 *
 * @param  object $ocrData       Données extraites par OCR
 * @param  int    $fournisseurID ID du fournisseur
 * @return array  ['error' => int, 'message' => string, 'factureid' => int, 'factureurl' => string, 'type' => invoice|credit_note]
 */
function ocrainvoiceCreateSupplierInvoice($ocrData, $fournisseurID)
{
	global $db, $conf, $user, $mysoc, $langs;

	$langs->load('ocrainvoice@ocrainvoice');

	$isCreditNote = ocrainvoiceIsCreditNote($ocrData);
	$result = array(
		'error' => 0,
		'message' => '',
		'factureid' => 0,
		'factureurl' => '',
		'type' => ($isCreditNote ? 'credit_note' : 'invoice'),
	);

	if ($fournisseurID <= 0) {
		$result['error'] = 1;
		$result['message'] = "Fournisseur non trouvé";
		return $result;
	}

	if (empty($ocrData->invoice_number)) {
		$result['error'] = 2;
		$result['message'] = "Numéro de facture manquant";
		return $result;
	}

	// Vérifier les doublons
	$ref = $ocrData->invoice_number;
	$dupId = ocrainvoiceFindSupplierInvoiceId($fournisseurID, $ref);
	if ($dupId > 0) {
		$facfou = new FactureFournisseur($db);
		$facfou->fetch($dupId);
		$result['error'] = 3;
		$result['message'] = $langs->trans('OcrAiInvoiceDuplicate', $ref, $facfou->getNomUrl(1));
		$result['factureid'] = $dupId;
		$result['factureurl'] = $facfou->getNomUrl(1);
		return $result;
	}

	// Créer la facture
	$facfou = new FactureFournisseur($db);
	$facfou->ref = $ref;
	$facfou->ref_supplier = $ref;
	$facfou->socid = $fournisseurID;
	$facfou->libelle = !empty($ocrData->invoice_label) ? $ocrData->invoice_label : '';
	if ($isCreditNote) {
		// Seul ce type accepte un total négatif à la validation ; les montants passés
		// aux lignes restent positifs, addline() les signe.
		$facfou->type = FactureFournisseur::TYPE_CREDIT_NOTE;
		$facfou->fk_facture_source = ocrainvoiceFindSupplierInvoiceId($fournisseurID, (string) ($ocrData->related_invoice_number ?? ''), true);
	}

	// Date
	if (!empty($ocrData->invoice_date)) {
		$facfou->date = strtotime($ocrData->invoice_date);
	} else {
		$facfou->date = dol_now();
	}

	// Date échéance
	if (!empty($ocrData->due_date)) {
		$facfou->date_echeance = strtotime($ocrData->due_date);
	} else {
		$facfou->date_echeance = $facfou->date;
	}

	$facfou->note_public = '';

	// Devise (multidevise). Si la devise OCR != devise principale Dolibarr,
	// activer le multidevise sur la facture pour conserver USD/GBP/etc.
	$mainCurrency = !empty($conf->currency) ? $conf->currency : 'EUR';
	$invoiceCurrency = !empty($ocrData->currency) ? strtoupper($ocrData->currency) : $mainCurrency;
	$useMulticurrency = false;
	$multicurrency_tx = 1.0;
	if ($invoiceCurrency !== $mainCurrency) {
		$useMulticurrency = true;
		// Tentative de recuperation du taux de change depuis la table multicurrency_rate
		$tx = 0.0;
		if (class_exists('MultiCurrency') || file_exists(DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php')) {
			include_once DOL_DOCUMENT_ROOT.'/multicurrency/class/multicurrency.class.php';
			if (class_exists('MultiCurrency')) {
				$mc = new MultiCurrency($db);
				if ($mc->fetch(0, $invoiceCurrency) > 0 && !empty($mc->rate->rate) && $mc->rate->rate > 0) {
					$tx = (float) $mc->rate->rate;
				}
			}
		}
		if ($tx <= 0) {
			// Fallback simple via la table multicurrency_rate
			$sqlrate = "SELECT mr.rate FROM ".MAIN_DB_PREFIX."multicurrency m";
			$sqlrate .= " INNER JOIN ".MAIN_DB_PREFIX."multicurrency_rate mr ON mr.fk_multicurrency = m.rowid";
			$sqlrate .= " WHERE m.code = '".$db->escape($invoiceCurrency)."'";
			$sqlrate .= " AND m.entity IN (".getEntity('multicurrency').")";
			$sqlrate .= " ORDER BY mr.date_sync DESC LIMIT 1";
			$resrate = $db->query($sqlrate);
			if ($resrate && $db->num_rows($resrate) > 0) {
				$objr = $db->fetch_object($resrate);
				if (!empty($objr->rate) && $objr->rate > 0) $tx = (float) $objr->rate;
			}
		}
		if ($tx <= 0) $tx = 1.0; // Pas de taux connu => 1:1 (l'utilisateur ajustera apres)
		$multicurrency_tx = $tx;
		$facfou->multicurrency_code = $invoiceCurrency;
		$facfou->multicurrency_tx = $multicurrency_tx;
		dol_syslog("ocrainvoiceCreateSupplierInvoice: facture en devise $invoiceCurrency (taux=$multicurrency_tx vs $mainCurrency)", LOG_INFO);
	}

	// Charger les données du tiers pour les conditions de paiement
	$facfou->fetch_thirdparty();
	if (empty($facfou->cond_reglement_id) && !empty($facfou->thirdparty->cond_reglement_supplier_id)) {
		$facfou->cond_reglement_id = $facfou->thirdparty->cond_reglement_supplier_id;
	}
	if (empty($facfou->mode_reglement_id) && !empty($facfou->thirdparty->mode_reglement_supplier_id)) {
		$facfou->mode_reglement_id = $facfou->thirdparty->mode_reglement_supplier_id;
	}
	if (empty($facfou->fk_account) && !empty($facfou->thirdparty->fk_account)) {
		$facfou->fk_account = $facfou->thirdparty->fk_account;
	}

	$factureid = $facfou->create($user);
	if ($factureid <= 0) {
		$result['error'] = 4;
		$result['message'] = "Erreur création facture: " . $facfou->error;
		$db->rollback();
		return $result;
	}

	// Ajouter les lignes
	$nberror = 0;

	// Décision : utiliser les lignes détaillées UNIQUEMENT si leur somme correspond au Total HT saisi.
	// Sinon (cas typique : lignes OCR contenant à la fois un total agrégé + sa décomposition, ce qui crée un doublon),
	// on retombe sur une ligne unique au montant global saisi par l'utilisateur. C'est ce que l'utilisateur attend
	// quand il voit "Total HT 142" à l'écran : il veut obtenir une facture de 142 €, pas 234 €.
	$useLines = (!empty($ocrData->lines) && is_array($ocrData->lines) && count($ocrData->lines) > 0);
	if ($useLines) {
		$sumLinesHT = 0.0;
		foreach ($ocrData->lines as $ln) {
			if (isset($ln->total_ht) && is_numeric($ln->total_ht) && (float) $ln->total_ht != 0) {
				$sumLinesHT += (float) $ln->total_ht;
			} elseif (isset($ln->unit_price) && isset($ln->qty)) {
				$sumLinesHT += ((float) $ln->unit_price) * ((float) $ln->qty);
			}
		}
		$sumLinesHT = round($sumLinesHT, 2);
		$userHT = round((float) ($ocrData->amount_untaxed ?? 0), 2);
		if ($userHT > 0 && abs($sumLinesHT - $userHT) > 0.05) {
			dol_syslog("ocrainvoiceCreateSupplierInvoice: ecart somme lignes HT ($sumLinesHT) vs total HT saisi ($userHT). Fallback sur ligne unique pour respecter le montant saisi.", LOG_WARNING);
			$useLines = false; // FALLBACK: ligne unique au montant saisi par l'utilisateur
		}
	}


	if ($useLines) {
		// Avec lignes détaillées
		foreach ($ocrData->lines as $line) {
			$lineLabel = $line->label ?? 'Article';
			$lineQty = isset($line->qty) ? (float) $line->qty : 1;
			$linePrice = isset($line->unit_price) ? (float) $line->unit_price : 0;
			$lineVat = isset($line->vat_rate) ? (float) $line->vat_rate : 0;
			$lineRef = $line->ref ?? '';
			$fk_product = 0;

			if ($linePrice == 0 && isset($line->total_ht) && $lineQty > 0) {
				$linePrice = (float) $line->total_ht / $lineQty;
			}

			if ($linePrice == 0) continue;

			// Chercher un produit existant
			if (!empty($lineRef)) {
				$fk_product = ocrainvoiceSearchProductID($lineRef, $fournisseurID);
			}

			// En multidevise : $linePrice est exprime dans la devise OCR (USD/GBP/...).
			// On passe ce prix en pu_ht_devise et en pu_ht (Dolibarr appliquera le taux).
			$puHtDevise = $useMulticurrency ? $linePrice : 0;
			$puHt = $linePrice; // valeur dans la devise principale si pas multidevise

			$ret = $facfou->addline(
				$lineLabel,    // desc
				$puHt,         // pu (en devise principale Dolibarr)
				$lineVat,      // txtva
				0, 0,          // txlocaltax1, txlocaltax2
				$lineQty,      // qty
				$fk_product,   // fk_product
				0,             // remise_percent
				'', '',        // date_start, date_end
				0, '',         // ventil, info_bits
				'HT',          // price_base_type
				1,             // type (service)
				-1,            // rang
				false,         // notrigger
				0,             // array_options
				null,          // fk_unit
				0,             // origin_id
				$puHtDevise,   // pu_ht_devise (prix en devise etrangere)
				$lineRef       // ref_supplier
			);
			if ($ret < 0) $nberror++;
		}
	} else {
		// Ligne unique avec montant global
		$amount_ttc = (float) ($ocrData->amount_total ?? 0);
		$amount_ht = (float) ($ocrData->amount_untaxed ?? 0);
		$tauxtva = (float) ($ocrData->vat_rate ?? 0);
		$qty = (float) ($ocrData->qty ?? 1);
		$pu_ht = (float) ($ocrData->pu_ht ?? 0);

		if ($qty <= 0) $qty = 1;

		// Déterminer le prix unitaire et la base à utiliser
		$label = !empty($ocrData->invoice_label) ? $ocrData->invoice_label : $langs->trans('OcrAiInvoiceDefaultLineLabel');

		if ($pu_ht > 0) {
			// L'utilisateur a renseigné un P.U. HT explicite
			$price_unit = $pu_ht;
			$price_base = 'HT';
		} elseif ($amount_ht > 0 && $qty > 0) {
			// Calculer P.U. HT à partir du total HT et de la quantité
			$price_unit = round($amount_ht / $qty, 5);
			$price_base = 'HT';
		} elseif ($amount_ttc > 0 && $qty > 0) {
			// Dernier recours : utiliser le TTC
			$price_unit = round($amount_ttc / $qty, 5);
			$price_base = 'TTC';
		} else {
			$price_unit = 0;
			$price_base = 'HT';
		}

		// Si taux TVA non renseigné mais HT et TTC connus, le calculer
		if ($tauxtva == 0 && $amount_ht > 0 && $amount_ttc > 0 && $amount_ttc != $amount_ht) {
			$tauxtva = round(($amount_ttc / $amount_ht - 1) * 100, 1);
		}

		// Arrondir le taux TVA aux taux standards courants si proche
		$standard_rates = array(0, 2.1, 5.5, 10, 20);
		foreach ($standard_rates as $sr) {
			if (abs($tauxtva - $sr) < 0.5) {
				$tauxtva = $sr;
				break;
			}
		}

		dol_syslog("ocrainvoiceCreateSupplierInvoice: ligne unique pu=$price_unit qty=$qty tauxtva=$tauxtva price_base=$price_base (HT=$amount_ht TTC=$amount_ttc)", LOG_DEBUG);

		$ret = $facfou->addline(
			$label, $price_unit, $tauxtva, 0, 0, $qty, 0, 0,
			'', '', 0, '', $price_base, 1
		);
		if ($ret < 0) $nberror++;
	}

	if ($nberror > 0) {
		$db->rollback();
		$result['error'] = 5;
		$result['message'] = "Erreur lors de l'ajout des lignes: " . $facfou->error;
	} else {
		$db->commit();
		$result['factureid'] = $factureid;
		$result['factureurl'] = $facfou->getNomUrl(1);
		$result['message'] = $langs->trans($isCreditNote ? 'OcrAiCreditNoteCreated' : 'OcrAiInvoiceCreated', $ocrData->invoice_number, $facfou->getNomUrl(1));
	}

	return $result;
}

/**
 * Attache un fichier PDF à une facture fournisseur
 *
 * @param  int    $factureId  ID de la facture
 * @param  string $filePath   Chemin du fichier source
 * @return bool
 */
function ocrainvoiceAttachFileToInvoice($factureId, $filePath)
{
	global $conf, $db;

	$facfou = new FactureFournisseur($db);
	if ($facfou->fetch($factureId) <= 0) {
		return false;
	}

	$ref = dol_sanitizeFileName($facfou->ref);
	$upload_dir = $conf->fournisseur->facture->dir_output . '/' . get_exdir($facfou->id, 2, 0, 0, $facfou, 'invoice_supplier') . $ref;

	if (!is_dir($upload_dir)) {
		dol_mkdir($upload_dir);
	}

	$destFileName = $ref . '-' . dol_sanitizeFileName(basename($filePath));
	$dest = $upload_dir . '/' . $destFileName;

	include_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
	if (dol_copy($filePath, $dest)) {
		dol_syslog("ocrainvoiceAttachFileToInvoice: OK, copié vers $dest");
		return true;
	}

	dol_syslog("ocrainvoiceAttachFileToInvoice: Erreur copie de $filePath vers $dest", LOG_ERR);
	return false;
}

/**
 * Recherche un produit par référence
 *
 * @param  string $ref        Référence produit
 * @param  int    $socid      ID fournisseur
 * @return int                ID produit ou 0
 */
function ocrainvoiceSearchProductID($ref, $socid)
{
	global $db;

	if (empty($ref)) return 0;

	// D'abord chercher dans les prix fournisseur
	$sql = "SELECT fk_product FROM " . MAIN_DB_PREFIX . "product_fournisseur_price";
	$sql .= " WHERE ref_fourn = '" . $db->escape($ref) . "' AND fk_soc = " . ((int) $socid);
	$sql .= " LIMIT 1";

	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		return $obj->fk_product;
	}

	// Sinon chercher par ref produit
	$sql = "SELECT rowid FROM " . MAIN_DB_PREFIX . "product WHERE ref = '" . $db->escape($ref) . "'";
	$sql .= " AND entity IN (" . getEntity('product') . ") LIMIT 1";

	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		return $obj->rowid;
	}

	return 0;
}

/**
 * Cree une note de frais dans Dolibarr a partir des donnees OCR
 *
 * @param  object $ocrData  Donnees extraites par OCR
 * @return array  ['error' => int, 'message' => string, 'expenseid' => int, 'expenseurl' => string]
 */
function ocrainvoiceCreateExpenseReport($ocrData)
{
	global $db, $conf, $user, $langs;

	require_once DOL_DOCUMENT_ROOT . '/expensereport/class/expensereport.class.php';

	$langs->load('trips');

	$result = array(
		'error' => 0,
		'message' => '',
		'expenseid' => 0,
		'expenseurl' => ''
	);

	// Date
	$date = dol_now();
	if (!empty($ocrData->invoice_date)) {
		$date = strtotime($ocrData->invoice_date);
	}

	// Creer la note de frais
	$expensereport = new ExpenseReport($db);
	$expensereport->fk_user_author = $user->id;
	$expensereport->fk_user_valid = $user->id;
	$expensereport->date_debut = $date;
	$expensereport->date_fin = $date;
	$expensereport->note_public = '';
	$expensereport->note_private = 'Import OCR AI - ' . ($ocrData->supplier_name ?? '') . ' - ' . ($ocrData->invoice_number ?? '');

	$db->begin();

	$expid = $expensereport->create($user);
	if ($expid <= 0) {
		$db->rollback();
		$result['error'] = 4;
		$result['message'] = "Erreur creation note de frais: " . $expensereport->error;
		return $result;
	}

	// Ajouter une ligne de depense
	$amount_ttc = (float) ($ocrData->amount_total ?? 0);
	$amount_ht = (float) ($ocrData->amount_untaxed ?? $amount_ttc);
	$amount_tva = (float) ($ocrData->amount_tax ?? 0);

	if ($amount_ttc <= 0 && $amount_ht > 0) {
		$amount_ttc = $amount_ht + $amount_tva;
	}

	// Calculer le taux de TVA
	$tauxtva = 0;
	if ($amount_ht > 0 && $amount_ttc > $amount_ht) {
		$tauxtva = round(($amount_ttc / $amount_ht - 1) * 100, 1);
	}

	// Determiner le type de depense (par defaut: Divers)
	$fk_c_type_fees = 0;
	$sql = "SELECT id FROM " . MAIN_DB_PREFIX . "c_type_fees WHERE active = 1 ORDER BY id ASC LIMIT 1";
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		$obj = $db->fetch_object($resql);
		$fk_c_type_fees = $obj->id;
	}

	$label = !empty($ocrData->invoice_label) ? $ocrData->invoice_label : ($ocrData->supplier_name ?? 'Depense');
	if (!empty($ocrData->invoice_number)) {
		$label .= ' (Ref: ' . $ocrData->invoice_number . ')';
	}

	// ExpenseReport::addline($qty, $up, $fk_c_type_fees, $vatrate, $date, $comments, $fk_project, $fk_c_exp_tax_cat, $type, $fk_ecm_files)
	$ret = $expensereport->addline(
		1,                // qty
		$amount_ttc,      // up (prix unitaire TTC)
		$fk_c_type_fees,  // fk_c_type_fees
		$tauxtva,         // vatrate
		$date,            // date
		$label,           // comments
		0,                // fk_project
		0,                // fk_c_exp_tax_cat
		0,                // type (0=TTC)
		0                 // fk_ecm_files
	);

	if ($ret < 0) {
		$db->rollback();
		$result['error'] = 5;
		$result['message'] = "Erreur ajout ligne: " . $expensereport->error;
		return $result;
	}

	$db->commit();
	$result['expenseid'] = $expid;
	$result['expenseurl'] = $expensereport->getNomUrl(1);
	$result['message'] = 'Note de frais creee: ' . $expensereport->getNomUrl(1);

	return $result;
}

/**
 * Attache un fichier a une note de frais
 *
 * @param  int    $expenseId  ID de la note de frais
 * @param  string $filePath   Chemin du fichier source
 * @return bool
 */
function ocrainvoiceAttachFileToExpenseReport($expenseId, $filePath)
{
	global $conf, $db;

	require_once DOL_DOCUMENT_ROOT . '/expensereport/class/expensereport.class.php';

	$exp = new ExpenseReport($db);
	if ($exp->fetch($expenseId) <= 0) {
		return false;
	}

	$ref = dol_sanitizeFileName($exp->ref);
	$upload_dir = $conf->expensereport->dir_output . '/' . $ref;

	if (!is_dir($upload_dir)) {
		dol_mkdir($upload_dir);
	}

	$destFileName = $ref . '-' . dol_sanitizeFileName(basename($filePath));
	$dest = $upload_dir . '/' . $destFileName;

	include_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
	if (dol_copy($filePath, $dest)) {
		dol_syslog("ocrainvoiceAttachFileToExpenseReport: OK, copie vers $dest");
		return true;
	}

	dol_syslog("ocrainvoiceAttachFileToExpenseReport: Erreur copie de $filePath vers $dest", LOG_ERR);
	return false;
}

/**
 * Nettoie un montant
 */
function ocrainvoiceCleanAmount($str)
{
	$str = str_replace(array('−', '‐', '‑', '‒', '–', '—', '―'), '-', html_entity_decode($str));
	$number = preg_replace('/[^\d\.,-]/', '', $str);
	return price2num($number, 'MU');
}
