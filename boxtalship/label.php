<?php
/* Copyright (C) 2026 Ondulab — Module BoxtalShip pour Dolibarr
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
 * Affranchissement d'une expédition via Boxtal, en France et à l'international,
 * en trois étapes :
 *   1. destinataire, colis, assurance et, hors UE, déclaration douanière
 *      (pré-remplis depuis l'expédition et les fiches produits) → cotation ;
 *   2. choix de l'offre (prix TTC, délais, domicile ou point relais) ;
 *   3. confirmation (point relais si besoin) → commande, étiquette PDF, suivi.
 * Sert aussi aux actions des boutons de la fiche expédition : récupérer
 * l'étiquette, actualiser le suivi, annuler l'affranchissement.
 */

$res = 0;
$dolMain = realpath(__DIR__.'/../../main.inc.php');
if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__.'/../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__.'/../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res && !empty($_SERVER["DOCUMENT_ROOT"])) { $f = $_SERVER["DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } } // module lié par symlink (banc local)
if (!$res) { die("Impossible de charger main.inc.php depuis ".__DIR__); }

require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/boxtalship/class/boxtalapi.class.php');
dol_include_once('/boxtalship/class/boxtalshipment.class.php');
dol_include_once('/boxtalship/lib/boxtalship.lib.php');

$langs->loadLangs(array('boxtalship@boxtalship', 'sendings', 'companies', 'other'));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$confirm = GETPOST('confirm', 'alpha');

if (!isModEnabled('boxtalship')) {
	accessforbidden();
}
$result = restrictedArea($user, 'expedition', $id);
if (!$user->hasRight('boxtalship', 'read')) {
	accessforbidden();
}
$canShip = (bool) $user->hasRight('boxtalship', 'ship');

$object = new Expedition($db);
if ($id <= 0 || $object->fetch($id) <= 0) {
	dol_print_error($db, 'Shipment not found');
	exit;
}
$object->fetch_thirdparty();
$cardUrl = DOL_URL_ROOT.'/expedition/card.php?id='.$id;
$selfUrl = $_SERVER['PHP_SELF'].'?id='.$id;

$api = new BoxtalApi($db);
$rec = new BoxtalShipment($db);
$hasRec = $rec->fetchByExpedition($id) > 0;
$form = new Form($db);

// ── Helpers ─────────────────────────────────────────────────────────

$textFields = array('to_firstname', 'to_lastname', 'to_company', 'to_email', 'to_phone', 'to_street', 'to_number', 'to_zip', 'to_town', 'to_state', 'to_country', 'to_type', 'content_desc', 'label_type',
	'customs_reason', 'offer_code', 'offer_carrier_code', 'offer_carrier_name', 'offer_service_name', 'offer_delivery_type', 'offer_currency', 'pickup_code', 'pickup_label');
$numFields = array('weight', 'length', 'width', 'height', 'value', 'offer_price_ttc', 'offer_price_ht', 'offer_ins_ttc', 'offer_ins_ht');

/** Nettoie une liste d'articles douaniers (formulaire ou JSON), sans les lignes vides */
function bxt_clean_articles($rows)
{
	$out = array();
	foreach ((array) $rows as $a) {
		if (!is_array($a)) {
			continue;
		}
		$r = array(
			'description' => dol_trunc(trim(dol_string_nohtmltag((string) ($a['description'] ?? ''))), 60, 'right', 'UTF-8', 1),
			'quantity' => (float) price2num((string) ($a['quantity'] ?? 0)),
			'unit_value' => (float) price2num((string) ($a['unit_value'] ?? 0)),
			'unit_weight' => (float) price2num((string) ($a['unit_weight'] ?? 0)),
			'hs_code' => preg_replace('/[^0-9]/', '', (string) ($a['hs_code'] ?? '')),
			'origin' => strtoupper(preg_replace('/[^A-Za-z]/', '', (string) ($a['origin'] ?? ''))),
		);
		if ($r['description'] === '' && $r['quantity'] <= 0 && $r['unit_value'] <= 0 && $r['hs_code'] === '') {
			continue;
		}
		$out[] = $r;
	}
	return $out;
}

function bxt_articles_total($articles)
{
	$v = 0.0;
	$w = 0.0;
	foreach ($articles as $a) {
		$v += $a['quantity'] * $a['unit_value'];
		$w += $a['quantity'] * $a['unit_weight'];
	}
	return array(round($v, 2), round($w, 3));
}

function bxt_read_form($textFields, $numFields)
{
	$f = array();
	foreach ($textFields as $k) {
		$f[$k] = trim(GETPOST($k, 'alphanohtml'));
	}
	foreach ($numFields as $k) {
		$f[$k] = (float) price2num(GETPOST($k, 'alpha'));
	}
	$f['to_country'] = strtoupper($f['to_country']) ?: 'FR';
	$f['to_state'] = strtoupper($f['to_state']);
	$f['to_type'] = $f['to_type'] === 'BUSINESS' ? 'BUSINESS' : 'RESIDENTIAL';
	if (!in_array($f['label_type'], array('PDF_A4', 'PDF_10x15'), true)) {
		$f['label_type'] = getDolGlobalString('BOXTALSHIP_LABEL_TYPE', 'PDF_A4') === 'PDF_10x15' ? 'PDF_10x15' : 'PDF_A4';
	}
	$f['insured'] = GETPOST('insured', 'alpha') ? 1 : 0;
	if (!in_array($f['customs_reason'], BoxtalShipment::$customsReasons, true)) {
		$f['customs_reason'] = getDolGlobalString('BOXTALSHIP_CUSTOMS_REASON', 'SALE');
	}
	// Articles douaniers : tableaux du formulaire de l'étape 1, sinon JSON transmis d'étape en étape
	if (GETPOSTISSET('art_desc')) {
		$cols = array('description' => 'art_desc', 'quantity' => 'art_qty', 'unit_value' => 'art_value', 'unit_weight' => 'art_weight', 'hs_code' => 'art_hs', 'origin' => 'art_origin');
		$data = array();
		foreach ($cols as $key => $name) {
			$data[$key] = GETPOST($name, 'array:alphanohtml');
		}
		$rows = array();
		foreach ((array) $data['description'] as $i => $unused) {
			$row = array();
			foreach ($cols as $key => $name) {
				$row[$key] = isset($data[$key][$i]) ? $data[$key][$i] : '';
			}
			$rows[] = $row;
		}
		$f['articles'] = bxt_clean_articles($rows);
	} else {
		$f['articles'] = bxt_clean_articles(json_decode(GETPOST('customs_json', 'none'), true));
	}
	$f['phone_raw'] = $f['to_phone'];
	$f['to_phone'] = BoxtalShipment::normalizePhone($f['to_phone'], $f['to_country']);
	return bxt_customs_normalize($f);
}

/**
 * Hors UE, la valeur déclarée du colis est celle des marchandises déclarées
 * (Boxtal exige l'égalité) ; dans l'UE, la déclaration est ignorée.
 */
function bxt_customs_normalize($f)
{
	$f['customs'] = BoxtalShipment::customsRequired($f['to_country']) ? 1 : 0;
	if ($f['customs'] && !empty($f['articles'])) {
		list($v) = bxt_articles_total($f['articles']);
		if ($v > 0) {
			$f['value'] = $v;
		}
	}
	$f['customs_json'] = json_encode($f['articles'], JSON_UNESCAPED_UNICODE);
	return $f;
}

function bxt_prefill($object)
{
	$to = BoxtalShipment::recipientFromExpedition($object);
	$p = BoxtalShipment::parcelFromExpedition($object);
	$from = BoxtalShipment::senderDefaults();
	$articles = BoxtalShipment::customsArticlesFromExpedition($object, $from['country']);
	// Poids manquants sur les fiches produits : on répartit le reste du poids du colis
	$known = 0.0;
	$missingQty = 0.0;
	foreach ($articles as $a) {
		if ($a['unit_weight'] > 0) {
			$known += $a['quantity'] * $a['unit_weight'];
		} else {
			$missingQty += $a['quantity'];
		}
	}
	if ($missingQty > 0) {
		$each = max(0.001, round(max(0, $p['weight'] - $known) / $missingQty, 3));
		foreach ($articles as $i => $a) {
			if ($a['unit_weight'] <= 0) {
				$articles[$i]['unit_weight'] = $each;
			}
		}
	}
	$f = array(
		'to_firstname' => $to['firstname'], 'to_lastname' => $to['lastname'], 'to_company' => $to['company'], 'to_email' => $to['email'], 'to_phone' => $to['phone'],
		'to_street' => $to['street'], 'to_number' => $to['number'], 'to_zip' => $to['zip'], 'to_town' => $to['town'], 'to_state' => $to['state'], 'to_country' => $to['country'], 'to_type' => $to['type'],
		'weight' => $p['weight'], 'length' => $p['length'], 'width' => $p['width'], 'height' => $p['height'], 'value' => $p['value'], 'content_desc' => $p['content_desc'],
		'label_type' => getDolGlobalString('BOXTALSHIP_LABEL_TYPE', 'PDF_A4') === 'PDF_10x15' ? 'PDF_10x15' : 'PDF_A4',
		'insured' => getDolGlobalInt('BOXTALSHIP_INSURED_DEFAULT') ? 1 : 0,
		'customs_reason' => getDolGlobalString('BOXTALSHIP_CUSTOMS_REASON', 'SALE'), 'articles' => $articles,
		'offer_code' => '', 'offer_carrier_code' => '', 'offer_carrier_name' => '', 'offer_service_name' => '', 'offer_delivery_type' => '', 'offer_currency' => 'EUR',
		'offer_price_ttc' => 0, 'offer_price_ht' => 0, 'offer_ins_ttc' => 0, 'offer_ins_ht' => 0, 'pickup_code' => '', 'pickup_label' => '',
	);
	return bxt_customs_normalize($f);
}

function bxt_validate($f, $langs)
{
	$errors = array();
	foreach (array('to_firstname' => 'BoxtalFirstName', 'to_lastname' => 'BoxtalLastName', 'to_email' => 'BoxtalEmail', 'to_phone' => 'BoxtalPhone', 'to_street' => 'BoxtalStreet', 'to_zip' => 'BoxtalZip', 'to_town' => 'BoxtalTown', 'content_desc' => 'BoxtalContentDesc') as $k => $label) {
		if ($f[$k] === '') {
			$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv($label));
		}
	}
	if ($f['to_email'] !== '' && !filter_var($f['to_email'], FILTER_VALIDATE_EMAIL)) {
		$errors[] = $langs->trans('ErrorBadEMail', $f['to_email']);
	}
	if ($f['weight'] <= 0) {
		$errors[] = $langs->trans('BoxtalInvalidWeight');
	}
	if ($f['length'] <= 0 || $f['width'] <= 0 || $f['height'] <= 0) {
		$errors[] = $langs->trans('BoxtalInvalidDims');
	}
	if (!preg_match('/^[A-Z]{2}$/', $f['to_country'])) {
		$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv('BoxtalCountry'));
	}
	// Hors de France, Boxtal et les transporteurs veulent le téléphone au format international
	if ($f['to_phone'] !== '' && $f['to_country'] !== 'FR' && strpos($f['to_phone'], '+') !== 0) {
		$errors[] = $langs->trans('BoxtalPhoneIntl');
	}
	if (in_array($f['to_country'], array('US', 'CA'), true) && $f['to_state'] === '') {
		$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv('BoxtalState'));
	}
	if ($f['insured'] && $f['value'] <= 0) {
		$errors[] = $langs->trans('BoxtalInsuranceNeedsValue');
	}
	if (!empty($f['customs'])) {
		if (empty($f['articles'])) {
			$errors[] = $langs->trans('BoxtalCustomsNoArticle');
		}
		foreach ($f['articles'] as $i => $a) {
			if ($a['description'] === '' || $a['quantity'] <= 0 || $a['unit_value'] <= 0 || $a['unit_weight'] <= 0 || !preg_match('/^[A-Z]{2}$/', $a['origin'])) {
				$errors[] = $langs->trans('BoxtalCustomsArticleIncomplete', $i + 1);
			}
			if ($a['hs_code'] !== '' && (strlen($a['hs_code']) < 6 || strlen($a['hs_code']) > 10)) {
				$errors[] = $langs->trans('BoxtalCustomsBadHs', $i + 1);
			}
		}
		list($v, $w) = bxt_articles_total($f['articles']);
		if ($w > $f['weight'] + 0.0005) {
			$errors[] = $langs->trans('BoxtalCustomsWeightMismatch', price2num($w, 3), price2num($f['weight'], 3));
		}
	}
	return $errors;
}

/** Déclaration douanière au format de l'API v3 (Shipment.customsDeclaration) */
function bxt_customs_payload($f)
{
	$articles = array();
	foreach ($f['articles'] as $a) {
		$art = array(
			'quantity' => (float) $a['quantity'],
			'unitValue' => array('value' => (float) $a['unit_value'], 'currency' => 'EUR'),
			'unitWeight' => (float) $a['unit_weight'],
			'description' => $a['description'],
			'originCountry' => $a['origin'],
		);
		if ($a['hs_code'] !== '') {
			$art['tariffNumber'] = $a['hs_code'];
		}
		$articles[] = $art;
	}
	return array('reason' => $f['customs_reason'], 'articles' => $articles);
}

function bxt_sender_check($from, $langs)
{
	$missing = array();
	foreach (array('firstname' => 'BoxtalFirstName', 'lastname' => 'BoxtalLastName', 'email' => 'BoxtalEmail', 'phone' => 'BoxtalPhone', 'street' => 'BoxtalStreet', 'zip' => 'BoxtalZip', 'town' => 'BoxtalTown') as $k => $label) {
		if ($from[$k] === '') {
			$missing[] = $langs->transnoentitiesnoconv($label);
		}
	}
	return empty($missing) ? '' : $langs->trans('BoxtalSenderIncomplete', implode(', ', $missing));
}

function bxt_content_code()
{
	$id = trim(getDolGlobalString('BOXTALSHIP_CONTENT_ID'));
	if (preg_match('/(\d{3,6})\s*$/', $id, $m)) {
		return $m[1];
	}
	return '';
}

function bxt_address($a)
{
	$contact = array('firstName' => $a['firstname'], 'lastName' => $a['lastname'], 'email' => $a['email'], 'phone' => $a['phone']);
	if ($a['company'] !== '') {
		$contact['company'] = $a['company'];
	}
	$location = array('street' => $a['street'], 'postalCode' => $a['zip'], 'city' => $a['town'], 'countryIsoCode' => $a['country']);
	if ($a['number'] !== '') {
		$location['number'] = $a['number'];
	}
	if (!empty($a['state'])) {
		$location['state'] = $a['state'];
	}
	return array('type' => $a['type'] === 'BUSINESS' ? 'BUSINESS' : 'RESIDENTIAL', 'contact' => $contact, 'location' => $location);
}

function bxt_hidden($f, $except = array())
{
	$out = '';
	foreach ($f as $k => $v) {
		if (in_array($k, $except, true) || is_array($v) || in_array($k, array('customs', 'phone_raw'), true)) {
			continue;
		}
		$out .= '<input type="hidden" name="'.$k.'" value="'.dol_escape_htmltag((string) $v).'">';
	}
	return $out;
}

function bxt_recipient_array($f)
{
	return array('firstname' => $f['to_firstname'], 'lastname' => $f['to_lastname'], 'company' => $f['to_company'], 'email' => $f['to_email'], 'phone' => $f['to_phone'],
		'street' => $f['to_street'], 'number' => $f['to_number'], 'zip' => $f['to_zip'], 'town' => $f['to_town'], 'state' => $f['to_state'], 'country' => $f['to_country'], 'type' => $f['to_type']);
}

/**
 * Bloc « Déclaration douanière » de l'étape 1 : affiché seulement quand le pays
 * choisi est hors UE (bascule en direct au changement de pays).
 */
function bxt_print_customs_form($f, $form, $langs)
{
	$reasons = array();
	foreach (BoxtalShipment::$customsReasons as $r) {
		$reasons[$r] = $langs->trans('BoxtalCustomsReason'.$r);
	}
	$rows = $f['articles'];
	$rows[] = array('description' => '', 'quantity' => '', 'unit_value' => '', 'unit_weight' => '', 'hs_code' => '', 'origin' => '');
	print '<div id="bxt_customs" style="margin-top:14px'.(empty($f['customs']) ? ';display:none' : '').'">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="6">'.$langs->trans('BoxtalCustoms').' '.$form->textwithpicto('', $langs->trans('BoxtalCustomsHelp')).'</td></tr>';
	print '<tr class="oddeven"><td colspan="6">'.$langs->trans('BoxtalCustomsReason').' : '.$form->selectarray('customs_reason', $reasons, $f['customs_reason'], 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200').' <span class="opacitymedium small">'.$langs->trans('BoxtalCustomsValueNote').'</span></td></tr>';
	print '<tr class="liste_titre"><th>'.$langs->trans('BoxtalArticleDesc').'</th><th class="right">'.$langs->trans('BoxtalArticleQty').'</th><th class="right">'.$langs->trans('BoxtalArticleUnitValue').'</th><th class="right">'.$langs->trans('BoxtalArticleUnitWeight').'</th><th>'.$langs->trans('BoxtalArticleHs').'</th><th>'.$langs->trans('BoxtalArticleOrigin').'</th></tr>';
	print '<tbody id="bxt_articles">';
	foreach ($rows as $a) {
		print '<tr class="oddeven">';
		print '<td><input type="text" name="art_desc[]" class="flat minwidth200 maxwidth300" maxlength="60" value="'.dol_escape_htmltag((string) $a['description']).'"></td>';
		print '<td class="right"><input type="text" name="art_qty[]" class="flat width50 right" value="'.dol_escape_htmltag($a['quantity'] === '' ? '' : price2num($a['quantity'])).'"></td>';
		print '<td class="right"><input type="text" name="art_value[]" class="flat width75 right" value="'.dol_escape_htmltag($a['unit_value'] === '' ? '' : price2num($a['unit_value'], 2)).'"></td>';
		print '<td class="right"><input type="text" name="art_weight[]" class="flat width75 right" value="'.dol_escape_htmltag($a['unit_weight'] === '' ? '' : price2num($a['unit_weight'], 3)).'"></td>';
		print '<td><input type="text" name="art_hs[]" class="flat width100" maxlength="12" value="'.dol_escape_htmltag((string) $a['hs_code']).'"></td>';
		print '<td><input type="text" name="art_origin[]" class="flat width50" maxlength="2" value="'.dol_escape_htmltag((string) $a['origin']).'"></td>';
		print '</tr>';
	}
	print '</tbody>';
	print '<tr><td colspan="6"><a href="#" id="bxt_addrow">'.img_picto('', 'add', 'class="pictofixedwidth"').$langs->trans('BoxtalArticleAdd').'</a></td></tr>';
	print '</table></div>';
	print '<script>(function(){var eu='.json_encode(array_values(getCountriesInEEC())).';';
	print 'function upd(){var c=(jQuery("#selectto_country").val()||"").toUpperCase();jQuery("#bxt_customs").toggle(c!=="" && eu.indexOf(c)<0);}';
	print 'jQuery("#selectto_country").on("change",upd);';
	print 'jQuery("#bxt_addrow").on("click",function(e){e.preventDefault();var r=jQuery("#bxt_articles tr:last").clone();r.find("input").val("");jQuery("#bxt_articles").append(r);});';
	print '})();</script>';
}

/*
 * Actions des boutons de la fiche expédition
 */

if ($action === 'fetchlabel' && $hasRec && $canShip) {
	$r = $rec->fetchLabel($api);
	if ($r > 0) {
		setEventMessages($langs->trans('BoxtalLabelSaved', $rec->label_file), null, 'mesgs');
	} elseif ($r == 0) {
		setEventMessages($langs->trans('BoxtalLabelPending'), null, 'warnings');
	} else {
		setEventMessages($rec->error, null, 'errors');
	}
	header('Location: '.$cardUrl);
	exit;
}

if ($action === 'refresh' && $hasRec && $canShip) {
	$r = $rec->refreshTracking($api, $user);
	if ($r < 0) {
		setEventMessages($rec->error, null, 'errors');
	} else {
		$trackLabel = $rec->tracking_status ? $langs->trans('BoxtalTracking'.$rec->tracking_status) : $langs->trans('BoxtalTrackingNone');
		setEventMessages($langs->trans('BoxtalTrackingUpdated').' : '.$trackLabel.($rec->tracking_message !== '' ? ' — '.$rec->tracking_message : ''), null, 'mesgs');
		if ($rec->documentsPending()) {
			$hadLabel = !empty($rec->label_file);
			$nDocs = count($rec->getDocuments());
			if ($rec->fetchLabel($api) > 0) {
				if (!$hadLabel) {
					setEventMessages($langs->trans('BoxtalLabelSaved', $rec->label_file), null, 'mesgs');
				}
				if (count($rec->getDocuments()) > $nDocs && $hadLabel) {
					setEventMessages($langs->trans('BoxtalDocumentsSaved', count($rec->getDocuments()) - $nDocs), null, 'mesgs');
				}
			}
		}
	}
	header('Location: '.$cardUrl);
	exit;
}

if ($action === 'confirm_cancel' && $confirm === 'yes' && $hasRec && $canShip) {
	if ($rec->isHandedOver()) {
		setEventMessages($langs->trans('BoxtalCancelNotPossible'), null, 'errors');
	} elseif ($rec->cancel($api, $user) > 0) {
		setEventMessages($langs->trans('BoxtalCancelled', $rec->boxtal_order_id), null, 'mesgs');
	} else {
		setEventMessages($rec->error, null, 'errors');
	}
	header('Location: '.$cardUrl);
	exit;
}

/*
 * Flux d'affranchissement
 */

$errors = array();
$offers = null;
$points = null;
$step = 1;
$f = null;

if ($hasRec && in_array($action, array('quote', 'confirm', 'order'), true)) {
	setEventMessages($langs->trans('BoxtalAlreadyShipped', $rec->boxtal_order_id), null, 'warnings');
	header('Location: '.$cardUrl);
	exit;
}

if (!$hasRec && $action !== 'cancel') {
	$status = isset($object->status) ? (int) $object->status : (int) $object->statut;
	if ($status != Expedition::STATUS_VALIDATED && $status != Expedition::STATUS_SHIPMENT_IN_PROGRESS) {
		setEventMessages($langs->trans('BoxtalShipDraftFirst'), null, 'warnings');
		header('Location: '.$cardUrl);
		exit;
	}
	if (!$api->isConfigured()) {
		$errors[] = $langs->trans('BoxtalNotConfigured');
	}
	$from = BoxtalShipment::senderDefaults();
	$senderError = bxt_sender_check($from, $langs);
	if ($senderError !== '') {
		$errors[] = $senderError;
	}
	$contentCode = bxt_content_code();
	if ($contentCode === '') {
		$errors[] = $langs->trans('BoxtalConfContent').' : '.$langs->trans('BoxtalNotConfigured');
	}

	if (in_array($action, array('quote', 'confirm', 'order'), true) && $canShip && empty($errors)) {
		$f = bxt_read_form($textFields, $numFields);
		$errors = bxt_validate($f, $langs);
	}

	if ($action === 'quote' && $canShip && empty($errors)) {
		$offers = $api->quote(array(
			'from_zip' => $from['zip'], 'from_city' => $from['town'], 'from_country' => $from['country'], 'from_type' => 'entreprise',
			'to_zip' => $f['to_zip'], 'to_city' => $f['to_town'], 'to_country' => $f['to_country'], 'to_type' => $f['to_type'] === 'BUSINESS' ? 'entreprise' : 'particulier',
			'weight_kg' => $f['weight'], 'length_cm' => $f['length'], 'width_cm' => $f['width'], 'height_cm' => $f['height'],
			'content_code' => $contentCode, 'value' => $f['value'] > 0 ? $f['value'] : null, 'insurance' => !empty($f['insured']),
		));
		if ($offers === false) {
			$errors[] = $api->error;
		} else {
			$step = 2;
		}
	}

	if ($action === 'confirm' && $canShip && empty($errors)) {
		if ($f['offer_code'] === '') {
			$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv('BoxtalOffers'));
		} else {
			$step = 3;
			if ($f['offer_delivery_type'] === 'PICKUP_POINT') {
				$points = $api->parcelPointsForOffer($f['offer_code'], $f['to_zip'], $f['to_town'], $f['to_country'], $f['to_street']);
				if ($points === false) {
					$errors[] = $api->error;
					$points = array();
				}
			}
		}
	}

	if ($action === 'order' && $canShip && empty($errors)) {
		if ($f['offer_code'] === '') {
			$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv('BoxtalOffers'));
		} elseif ($f['offer_delivery_type'] === 'PICKUP_POINT' && $f['pickup_code'] === '') {
			$errors[] = $langs->trans('BoxtalMissingField', $langs->transnoentitiesnoconv('BoxtalPickupPoint'));
			$step = 3;
			$points = $api->parcelPointsForOffer($f['offer_code'], $f['to_zip'], $f['to_town'], $f['to_country'], $f['to_street']);
			if ($points === false) {
				$points = array();
			}
		} else {
			$payload = array(
				'shippingOfferCode' => $f['offer_code'],
				'labelType' => $f['label_type'],
				'insured' => !empty($f['insured']),
				'shipment' => array(
					'fromAddress' => bxt_address($from),
					'toAddress' => bxt_address(bxt_recipient_array($f)),
					'packages' => array(array(
						'type' => 'PARCEL',
						'weight' => (float) $f['weight'],
						'length' => (int) round($f['length']),
						'width' => (int) round($f['width']),
						'height' => (int) round($f['height']),
						'value' => array('value' => (float) $f['value'], 'currency' => 'EUR'),
						'content' => array('id' => trim(getDolGlobalString('BOXTALSHIP_CONTENT_ID')), 'description' => $f['content_desc']),
					)),
					'externalId' => $object->ref,
				),
			);
			if ($f['pickup_code'] !== '') {
				$payload['shipment']['pickupPointCode'] = $f['pickup_code'];
			}
			if (!empty($f['customs'])) {
				$payload['shipment']['customsDeclaration'] = bxt_customs_payload($f);
			}
			$created = $api->createShippingOrder($payload);
			if ($created === false || empty($created['id'])) {
				$errors[] = $api->error ?: 'Boxtal : réponse sans identifiant de commande';
				$step = 3;
				if ($f['offer_delivery_type'] === 'PICKUP_POINT') {
					$points = $api->parcelPointsForOffer($f['offer_code'], $f['to_zip'], $f['to_town'], $f['to_country'], $f['to_street']);
					if ($points === false) {
						$points = array();
					}
				}
			} else {
				$db->begin();
				$rec = new BoxtalShipment($db);
				$rec->fk_expedition = $object->id;
				$rec->expedition_ref = $object->ref;
				$rec->boxtal_order_id = (string) $created['id'];
				$rec->shipment_id = !empty($created['shipmentId']) ? (string) $created['shipmentId'] : null;
				$rec->offer_code = $f['offer_code'];
				$rec->carrier_code = $f['offer_carrier_code'] ?: strtok($f['offer_code'], '-');
				$rec->carrier_name = $f['offer_carrier_name'];
				$rec->service_name = $f['offer_service_name'];
				$rec->delivery_type = $f['offer_delivery_type'];
				$rec->price_ht = isset($created['deliveryPriceExclTax']['value']) ? (float) $created['deliveryPriceExclTax']['value'] : ($f['offer_price_ht'] > 0 ? $f['offer_price_ht'] : null);
				$rec->price_ttc = $f['offer_price_ttc'] > 0 ? $f['offer_price_ttc'] : null;
				$rec->currency = $f['offer_currency'] ?: 'EUR';
				$rec->status = !empty($created['status']) ? (string) $created['status'] : 'PENDING';
				$rec->label_type = $f['label_type'];
				$rec->pickup_point_code = $f['pickup_code'] !== '' ? $f['pickup_code'] : null;
				$rec->pickup_point_label = $f['pickup_label'] !== '' ? $f['pickup_label'] : null;
				$rec->insured = !empty($f['insured']) ? 1 : 0;
				$rec->insurance_price_ht = isset($created['insurancePriceExclTax']['value']) ? (float) $created['insurancePriceExclTax']['value'] : ($f['insured'] && $f['offer_ins_ht'] > 0 ? $f['offer_ins_ht'] : null);
				if (!empty($f['customs'])) {
					$rec->customs_reason = $f['customs_reason'];
					$rec->customs_articles = $f['customs_json'];
				}
				$rec->sandbox = $api->isSandbox() ? 1 : 0;
				$rec->note = dol_trunc($f['to_firstname'].' '.$f['to_lastname'].' — '.$f['to_street'].', '.$f['to_zip'].' '.$f['to_town'].' '.$f['to_country'].' — '.$f['weight'].' kg '.$f['length'].'x'.$f['width'].'x'.$f['height'].' cm', 250, 'right', 'UTF-8', 1);
				if ($rec->create($user) < 0) {
					$db->rollback();
					$errors[] = $rec->error;
				} else {
					$db->commit();
					setEventMessages($langs->trans('BoxtalOrderDone', $rec->boxtal_order_id), null, 'mesgs');
					// L'étiquette arrive quelques secondes après la commande
					$saved = 0;
					for ($try = 0; $try < 5 && $saved == 0; $try++) {
						if ($try > 0) {
							sleep(2);
						}
						$saved = $rec->fetchLabel($api);
					}
					if ($saved > 0) {
						setEventMessages($langs->trans('BoxtalLabelSaved', $rec->label_file), null, 'mesgs');
						if (count($rec->getDocuments()) > 1) {
							setEventMessages($langs->trans('BoxtalDocumentsSaved', count($rec->getDocuments())), null, 'mesgs');
						}
						if ($rec->documentsPending()) {
							setEventMessages($langs->trans('BoxtalCustomsDocsLater'), null, 'warnings');
						}
					} elseif ($saved == 0) {
						setEventMessages($langs->trans('BoxtalLabelPending'), null, 'warnings');
					} else {
						setEventMessages($rec->error, null, 'warnings');
					}
					$rec->refreshTracking($api, $user);
					$rec->applyToExpedition($user);
					header('Location: '.$cardUrl);
					exit;
				}
			}
		}
	}
}

/*
 * Affichage
 */

$title = $langs->trans('BoxtalShip').' — '.$object->ref;
llxHeader('', $title);

$linkback = '<a href="'.$cardUrl.'">'.$langs->trans('BoxtalBackToShipment', $object->ref).'</a>';
print load_fiche_titre($title, $linkback, 'fa-shipping-fast');

if ($action === 'cancel' && $hasRec && $canShip) {
	print $form->formconfirm($selfUrl, $langs->trans('BoxtalCancelConfirmTitle'), $langs->trans('BoxtalCancelConfirmText', $rec->boxtal_order_id), 'confirm_cancel', '', 'yes', 0);
	print '<div class="center"><a class="button button-cancel" href="'.$cardUrl.'">'.$langs->trans('BoxtalBack').'</a></div>';
	llxFooter();
	$db->close();
	exit;
}

if ($hasRec) {
	print '<div class="warning">'.$langs->trans('BoxtalAlreadyShipped', dol_escape_htmltag($rec->boxtal_order_id)).'</div>';
	print '<div class="center"><a class="button" href="'.$cardUrl.'">'.$langs->trans('BoxtalBack').'</a></div>';
	llxFooter();
	$db->close();
	exit;
}

if ($api->isSandbox()) {
	print '<div class="info">'.$langs->trans('BoxtalSandboxWarning').'</div>';
}
if (!empty($errors)) {
	setEventMessages('', $errors, 'errors');
	print '<div style="margin-bottom:8px"></div>';
}
if ($f === null) {
	$f = bxt_prefill($object);
}

$soc = $object->thirdparty;
print '<div class="opacitymedium" style="margin-bottom:10px">'.$langs->trans('ThirdParty').' : '.($soc ? $soc->getNomUrl(1) : '').' · '.$langs->trans('Shipment').' '.$object->getNomUrl(1).'</div>';

if ($step == 1) {
	print '<form method="POST" action="'.$selfUrl.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="quote">';
	print '<div class="fichecenter"><div class="fichehalfleft">';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('BoxtalStep1').'</td></tr>';
	$rows = array(
		'to_firstname' => array('BoxtalFirstName', 'maxwidth200', 1), 'to_lastname' => array('BoxtalLastName', 'maxwidth200', 1), 'to_company' => array('BoxtalCompanyName', 'maxwidth300', 0),
		'to_email' => array('BoxtalEmail', 'maxwidth300', 1), 'to_phone' => array('BoxtalPhone', 'maxwidth200', 1),
		'to_number' => array('BoxtalNumber', 'maxwidth50', 0), 'to_street' => array('BoxtalStreet', 'maxwidth300', 1), 'to_zip' => array('BoxtalZip', 'maxwidth100', 1), 'to_town' => array('BoxtalTown', 'maxwidth200', 1),
	);
	foreach ($rows as $name => $def) {
		print '<tr><td class="titlefield'.($def[2] ? ' fieldrequired' : '').'">'.$langs->trans($def[0]).'</td><td><input type="text" name="'.$name.'" class="flat '.$def[1].'" value="'.dol_escape_htmltag((string) $f[$name]).'"></td></tr>';
	}
	print '<tr><td class="fieldrequired">'.$langs->trans('BoxtalCountry').'</td><td>'.$form->select_country($f['to_country'], 'to_country', '', 0, 'minwidth200 maxwidth300', 'code2', 0).'</td></tr>';
	print '<tr><td>'.$form->textwithpicto($langs->trans('BoxtalState'), $langs->trans('BoxtalStateHelp')).'</td><td><input type="text" name="to_state" class="flat maxwidth50" maxlength="3" value="'.dol_escape_htmltag((string) $f['to_state']).'"></td></tr>';
	print '<tr><td>'.$langs->trans('BoxtalAddressType').'</td><td>'.$form->selectarray('to_type', array('RESIDENTIAL' => $langs->trans('BoxtalResidential'), 'BUSINESS' => $langs->trans('BoxtalBusiness')), $f['to_type'], 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200').'</td></tr>';
	print '</table>';
	print '</div><div class="fichehalfright">';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('BoxtalParcel').'</td></tr>';
	foreach (array('weight' => 'BoxtalWeight', 'length' => 'BoxtalLength', 'width' => 'BoxtalWidth', 'height' => 'BoxtalHeight', 'value' => 'BoxtalValue') as $name => $label) {
		print '<tr><td class="titlefield fieldrequired">'.$langs->trans($label).'</td><td><input type="text" name="'.$name.'" class="flat maxwidth100 right" value="'.dol_escape_htmltag(price2num($f[$name], $name === 'weight' ? 3 : 2)).'"></td></tr>';
	}
	print '<tr><td class="fieldrequired">'.$langs->trans('BoxtalContentDesc').'</td><td><input type="text" name="content_desc" class="flat maxwidth300" value="'.dol_escape_htmltag((string) $f['content_desc']).'"></td></tr>';
	print '<tr><td>'.$langs->trans('BoxtalLabelType').'</td><td>'.$form->selectarray('label_type', array('PDF_A4' => 'PDF A4', 'PDF_10x15' => 'PDF 10 × 15 cm'), $f['label_type'], 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200').'</td></tr>';
	print '<tr><td>'.$form->textwithpicto($langs->trans('BoxtalInsurance'), $langs->trans('BoxtalInsuranceHelp')).'</td><td><input type="checkbox" name="insured" id="insured" value="1"'.(!empty($f['insured']) ? ' checked' : '').'> <label for="insured">'.$langs->trans('BoxtalInsured').'</label></td></tr>';
	print '</table>';
	print '</div></div>';
	print '<div class="clearboth"></div>';
	bxt_print_customs_form($f, $form, $langs);
	print '<div class="center" style="margin-top:14px">';
	print '<input type="submit" class="button button-save" value="'.$langs->trans('BoxtalGetQuotes').'"'.($canShip && empty($errors) ? '' : ' disabled').'> ';
	print '<a class="button button-cancel" href="'.$cardUrl.'">'.$langs->trans('BoxtalBack').'</a>';
	print '</div>';
	print '</form>';
}

if ($step == 2) {
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	$withIns = !empty($f['insured']);
	print '<tr class="liste_titre"><td colspan="'.($withIns ? 8 : 7).'">'.$langs->trans('BoxtalStep2').' — '.$langs->trans('BoxtalOffers').' <span class="opacitymedium">('.dol_escape_htmltag($f['to_zip'].' '.$f['to_town'].' '.$f['to_country']).', '.price2num($f['weight'], 3).' kg, '.(int) $f['length'].'×'.(int) $f['width'].'×'.(int) $f['height'].' cm)</span></td></tr>';
	print '<tr class="liste_titre"><th></th><th>'.$langs->trans('BoxtalCarrier').'</th><th>'.$langs->trans('BoxtalService').'</th><th>'.$langs->trans('BoxtalCollection').'</th><th>'.$langs->trans('BoxtalDelivery').'</th><th class="right">'.$langs->trans('BoxtalPriceTTC').'</th>'.($withIns ? '<th class="right">'.$langs->trans('BoxtalInsurancePrice').'</th>' : '').'<th></th></tr>';
	if (!empty($f['customs'])) {
		list($cv) = bxt_articles_total($f['articles']);
		print '<tr class="oddeven"><td colspan="'.($withIns ? 8 : 7).'"><span class="badge badge-status badge-status1">'.$langs->trans('BoxtalCustoms').'</span> '.$langs->trans('BoxtalCustomsNeeded', count($f['articles']), price($cv, 0, $langs, 1, -1, -1, 'EUR')).'</td></tr>';
	}
	if (empty($offers)) {
		print '<tr class="oddeven"><td colspan="'.($withIns ? 8 : 7).'"><span class="opacitymedium">'.$langs->trans('BoxtalNoOffer').'</span></td></tr>';
	}
	foreach ($offers as $o) {
		$colLabel = $langs->trans('BoxtalCollection'.$o['collection_type']);
		if ($colLabel === 'BoxtalCollection'.$o['collection_type']) {
			$colLabel = $o['collection_type'];
		}
		$delLabel = $langs->trans('BoxtalDelivery'.$o['delivery_type']);
		if ($delLabel === 'BoxtalDelivery'.$o['delivery_type']) {
			$delLabel = $o['delivery_type'];
		}
		print '<tr class="oddeven">';
		print '<td>'.($o['carrier_logo'] !== '' ? '<img src="'.dol_escape_htmltag($o['carrier_logo']).'" alt="" style="max-height:28px;max-width:80px">' : '').'</td>';
		print '<td>'.dol_escape_htmltag($o['carrier_name']).'</td>';
		print '<td>'.dol_escape_htmltag($o['service_name']);
		if (!empty($o['characteristics'])) {
			print ' '.$form->textwithpicto('', implode('<br>', array_map('dol_escape_htmltag', $o['characteristics'])));
		}
		print '</td>';
		print '<td>'.$colLabel.($o['collection_date'] !== '' ? '<br><span class="opacitymedium">'.dol_print_date(strtotime($o['collection_date']), 'day').'</span>' : '').'</td>';
		print '<td>'.$delLabel.($o['delivery_date'] !== '' ? '<br><span class="opacitymedium">'.dol_print_date(strtotime($o['delivery_date']), 'day').'</span>' : '').'</td>';
		print '<td class="right nowraponall"><strong>'.price($o['price_ttc'], 0, $langs, 1, -1, -1, $o['currency']).'</strong><br><span class="opacitymedium small">'.price($o['price_ht'], 0, $langs, 1, -1, -1, $o['currency']).' HT</span></td>';
		if ($withIns) {
			print '<td class="right nowraponall">'.($o['insurance_ttc'] !== null ? '+ '.price($o['insurance_ttc'], 0, $langs, 1, -1, -1, $o['currency']).'<br><span class="opacitymedium small">'.price($o['insurance_ht'], 0, $langs, 1, -1, -1, $o['currency']).' HT</span>' : '<span class="opacitymedium">'.$langs->trans('BoxtalInsuranceNotOffered').'</span>').'</td>';
		}
		print '<td class="right">';
		print '<form method="POST" action="'.$selfUrl.'" style="display:inline">';
		print '<input type="hidden" name="token" value="'.newToken().'">';
		print '<input type="hidden" name="action" value="confirm">';
		$chosen = array('offer_code' => $o['code'], 'offer_carrier_code' => $o['carrier_code'], 'offer_carrier_name' => $o['carrier_name'], 'offer_service_name' => $o['service_name'],
			'offer_delivery_type' => $o['delivery_type'], 'offer_currency' => $o['currency'], 'offer_price_ttc' => $o['price_ttc'], 'offer_price_ht' => $o['price_ht'],
			'offer_ins_ttc' => $o['insurance_ttc'] !== null ? $o['insurance_ttc'] : 0, 'offer_ins_ht' => $o['insurance_ht'] !== null ? $o['insurance_ht'] : 0, 'pickup_code' => '', 'pickup_label' => '');
		print bxt_hidden(array_merge($f, $chosen));
		print '<input type="submit" class="button small" value="'.$langs->trans('BoxtalChoose').'">';
		print '</form>';
		print '</td></tr>';
	}
	print '</table></div>';
	print '<form method="POST" action="'.$selfUrl.'" class="center" style="margin-top:14px">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="back">';
	print bxt_hidden($f);
	print '<input type="submit" class="button button-cancel" value="'.$langs->trans('BoxtalBack').'">';
	print '</form>';
}

if ($step == 3) {
	$needPoint = $f['offer_delivery_type'] === 'PICKUP_POINT';
	print '<form method="POST" action="'.$selfUrl.'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="order">';
	print bxt_hidden($f, $needPoint ? array('pickup_code', 'pickup_label') : array());
	print '<div class="fichecenter"><div class="fichehalfleft">';
	print '<table class="border centpercent tableforfield">';
	print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('BoxtalStep3').' — '.$langs->trans('BoxtalSummary').'</td></tr>';
	print '<tr><td class="titlefield">'.$langs->trans('BoxtalRecipient').'</td><td>'.dol_escape_htmltag(trim($f['to_firstname'].' '.$f['to_lastname'])).($f['to_company'] !== '' ? ' ('.dol_escape_htmltag($f['to_company']).')' : '').'<br>'.dol_escape_htmltag(trim($f['to_number'].' '.$f['to_street'])).'<br>'.dol_escape_htmltag($f['to_zip'].' '.$f['to_town'].' '.$f['to_country']).'<br>'.dol_escape_htmltag($f['to_email'].' · '.$f['to_phone']).'</td></tr>';
	print '<tr><td>'.$langs->trans('BoxtalParcel').'</td><td>'.price2num($f['weight'], 3).' kg · '.(int) $f['length'].' × '.(int) $f['width'].' × '.(int) $f['height'].' cm · '.price($f['value'], 0, $langs, 1, -1, -1, 'EUR').'<br>'.dol_escape_htmltag($f['content_desc']).'</td></tr>';
	print '<tr><td>'.$langs->trans('BoxtalChosenOffer').'</td><td><strong>'.dol_escape_htmltag($f['offer_carrier_name'].' — '.$f['offer_service_name']).'</strong><br>'.$langs->trans('BoxtalDelivery').' : '.$langs->trans('BoxtalDelivery'.$f['offer_delivery_type']).'</td></tr>';
	print '<tr><td>'.$langs->trans('BoxtalPriceTTC').'</td><td><strong>'.price($f['offer_price_ttc'], 0, $langs, 1, -1, -1, $f['offer_currency']).'</strong> <span class="opacitymedium">('.price($f['offer_price_ht'], 0, $langs, 1, -1, -1, $f['offer_currency']).' HT)</span></td></tr>';
	if (!empty($f['insured'])) {
		print '<tr><td>'.$langs->trans('BoxtalInsurance').'</td><td>'.($f['offer_ins_ttc'] > 0 ? '+ '.price($f['offer_ins_ttc'], 0, $langs, 1, -1, -1, $f['offer_currency']).' <span class="opacitymedium">('.price($f['offer_ins_ht'], 0, $langs, 1, -1, -1, $f['offer_currency']).' HT)</span> · '.$langs->trans('BoxtalTotalTTC').' <strong>'.price($f['offer_price_ttc'] + $f['offer_ins_ttc'], 0, $langs, 1, -1, -1, $f['offer_currency']).'</strong>' : $langs->trans('BoxtalInsured').' <span class="opacitymedium">('.$langs->trans('BoxtalInsurancePriceUnknown').')</span>').'</td></tr>';
	}
	print '<tr><td>'.$langs->trans('BoxtalLabelType').'</td><td>'.dol_escape_htmltag($f['label_type']).'</td></tr>';
	if (!empty($f['customs'])) {
		list($cv, $cw) = bxt_articles_total($f['articles']);
		print '<tr><td>'.$langs->trans('BoxtalCustoms').'</td><td>'.$langs->trans('BoxtalCustomsReason').' : <strong>'.$langs->trans('BoxtalCustomsReason'.$f['customs_reason']).'</strong>';
		foreach ($f['articles'] as $a) {
			print '<br>'.price2num($a['quantity']).' × '.dol_escape_htmltag($a['description']).' · '.price($a['unit_value'], 0, $langs, 1, -1, -1, 'EUR').' · '.price2num($a['unit_weight'], 3).' kg'.($a['hs_code'] !== '' ? ' · SH '.dol_escape_htmltag($a['hs_code']) : '').' · '.dol_escape_htmltag($a['origin']);
		}
		print '<br><span class="opacitymedium">'.$langs->trans('BoxtalCustomsTotal').' : '.price($cv, 0, $langs, 1, -1, -1, 'EUR').' · '.price2num($cw, 3).' kg</span></td></tr>';
	}
	print '</table>';
	print '</div><div class="fichehalfright">';
	if ($needPoint) {
		print '<table class="noborder centpercent" id="bxt-points">';
		print '<tr class="liste_titre"><td colspan="2">'.$langs->trans('BoxtalPickupPoint').'</td></tr>';
		print '<tr><td colspan="2"><span class="opacitymedium">'.$langs->trans('BoxtalPickupPointHelp').'</span></td></tr>';
		if (empty($points)) {
			print '<tr class="oddeven"><td colspan="2"><span class="error">'.$langs->trans('BoxtalNoPickupPoint').'</span></td></tr>';
		}
		$i = 0;
		foreach ((array) $points as $p) {
			$label = $p['name'].' — '.trim($p['street'].', '.$p['zip'].' '.$p['town'], ', ');
			$i++;
			print '<tr class="oddeven"><td class="nowrap" style="width:24px"><input type="radio" name="pickup_code" id="pp'.$i.'" value="'.dol_escape_htmltag($p['code']).'" data-label="'.dol_escape_htmltag($label).'"'.($i == 1 || $f['pickup_code'] === $p['code'] ? ' checked' : '').'></td>';
			print '<td><label for="pp'.$i.'"><strong>'.dol_escape_htmltag($p['name']).'</strong><br>'.dol_escape_htmltag($p['street']).'<br>'.dol_escape_htmltag($p['zip'].' '.$p['town']).($p['distance'] !== null ? ' <span class="opacitymedium">('.($p['distance'] >= 1000 ? round($p['distance'] / 1000, 1).' km' : $p['distance'].' m').')</span>' : '').'</label></td></tr>';
			if ($i >= 15) {
				break;
			}
		}
		print '</table>';
		print '<input type="hidden" name="pickup_label" id="pickup_label" value="">';
		print '<script>document.querySelectorAll("input[name=pickup_code]").forEach(function(r){r.addEventListener("change",function(){document.getElementById("pickup_label").value=this.dataset.label;});var c=document.querySelector("input[name=pickup_code]:checked");if(c){document.getElementById("pickup_label").value=c.dataset.label;}});</script>';
	}
	print '</div></div>';
	print '<div class="clearboth"></div>';
	if ($needPoint && $api->hasMap()) {
		bxt_print_map($api, $f, (array) $points);
	}
	print '<div class="info" style="margin-top:10px">'.$langs->trans('BoxtalConfirmHelp').'</div>';
	print '<div class="center" style="margin-top:14px">';
	print '<input type="submit" id="bxt-submit" class="button button-save" value="'.$langs->trans('BoxtalConfirmOrder').'"'.($canShip && (!$needPoint || !empty($points)) ? '' : ' disabled').($canShip ? ' data-canship="1"' : '').'> ';
	print '</div>';
	print '</form>';
	print '<form method="POST" action="'.$selfUrl.'" class="center" style="margin-top:6px">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="quote">';
	print bxt_hidden($f);
	print '<input type="submit" class="button button-cancel" value="'.$langs->trans('BoxtalBack').'">';
	print '</form>';
}

llxFooter();
$db->close();

/**
 * Carte Boxtal des points relais : le point choisi sur la carte coche (ou ajoute) sa ligne
 * dans la liste, qui reste la seule source du formulaire.
 */
function bxt_print_map(BoxtalApi $api, array $f, array $points)
{
	global $langs;
	$networks = array();
	foreach ($points as $p) {
		foreach ((array) $p['networks'] as $n) {
			$networks[$n] = array('code' => $n);
		}
	}
	if (empty($networks)) {
		return;
	}
	$token = $api->mapToken();
	if ($token === false) {
		print '<div class="warning" style="margin-top:10px">'.$langs->trans('BoxtalMapUnavailable', dol_escape_htmltag($api->error)).'</div>';
		return;
	}
	$cfg = array(
		'token' => $token,
		'baseUrl' => $api->getMapUrl(),
		'locale' => strpos($langs->defaultlang, 'fr') === 0 ? 'fr' : 'en',
		'networks' => array_values($networks),
		'address' => array('country' => $f['to_country'], 'zipCode' => $f['to_zip'], 'city' => $f['to_town'], 'street' => trim($f['to_number'].' '.$f['to_street'])),
	);
	print '<div class="liste_titre" style="margin-top:14px;padding:6px 8px">'.$langs->trans('BoxtalMapTitle').'</div>';
	print '<div id="bxt-map" style="height:520px;width:100%"></div>';
	print '<script src="https://maps.boxtal.com/app/v3/assets/dependencies/@boxtal/parcel-point-map/dist/index.global.js"></script>';
	print '<script>
(function () {
	var cfg = '.json_encode($cfg, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP).';
	if (typeof BoxtalParcelPointMap === "undefined") { return; }
	var table = document.getElementById("bxt-points");
	function esc(t) { var d = document.createElement("div"); d.textContent = t || ""; return d.innerHTML; }
	function select(pp) {
		var p = pp && pp.parcelPoint ? pp.parcelPoint : pp;
		if (!p || !p.code || !table) { return; }
		var loc = p.location || {};
		var label = (p.name || p.code) + " — " + [loc.street, [loc.postalCode, loc.city].filter(Boolean).join(" ")].filter(Boolean).join(", ");
		var radio = Array.prototype.find.call(table.querySelectorAll("input[name=pickup_code]"), function (r) { return r.value === p.code; });
		if (!radio) {
			var tr = document.createElement("tr");
			tr.className = "oddeven";
			tr.innerHTML = "<td class=\"nowrap\" style=\"width:24px\"><input type=\"radio\" name=\"pickup_code\" id=\"ppmap\"></td><td><label for=\"ppmap\"><strong>" + esc(p.name || p.code) + "</strong><br>" + esc(loc.street) + "<br>" + esc([loc.postalCode, loc.city].filter(Boolean).join(" ")) + "</label></td>";
			var old = document.getElementById("ppmap");
			if (old) { old.closest("tr").remove(); }
			var anchor = table.querySelectorAll("tr")[1];
			anchor.parentNode.insertBefore(tr, anchor.nextSibling);
			radio = tr.querySelector("input");
			radio.value = p.code;
			radio.addEventListener("change", function () { document.getElementById("pickup_label").value = label; });
		}
		radio.dataset.label = label;
		radio.checked = true;
		document.getElementById("pickup_label").value = label;
		var submit = document.getElementById("bxt-submit");
		if (submit && submit.dataset.canship) { submit.disabled = false; }
	}
	var map = new BoxtalParcelPointMap.BoxtalParcelPointMap({
		domToLoadMap: "#bxt-map",
		accessToken: cfg.token,
		baseUrl: cfg.baseUrl,
		config: { locale: cfg.locale, parcelPointNetworks: cfg.networks, options: { primaryColor: "#2e7d5b", autoSelectNearestParcelPoint: false } },
		onMapLoaded: function () { map.searchParcelPoints(cfg.address, select); }
	});
})();
</script>';
}
