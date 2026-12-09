<?php
/* Copyright (C) 2026 Ondulab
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
 */
/**
 * Faux serveur Boxtal pour tester le module boxtalship sans compte Boxtal.
 *
 *   php -S localhost:8098 scripts/boxtal_mock/mock.php
 *
 * Puis dans la configuration du module (Avancé) :
 *   URL API v3 = http://localhost:8098/shipping
 *   URL API v1 = http://localhost:8098/api/v1
 * N'importe quelles clés (non vides) sont acceptées.
 *
 * Comportement imité : cotation v1 XML (3 offres), commande v3.1 (PENDING puis
 * CONFIRMED), documents (422 UnexpectedException au 1er appel, puis l'étiquette),
 * suivi (ANNOUNCED puis SHIPPED puis DELIVERED à chaque lecture), annulation,
 * points relais v3.2, catégories de contenu.
 * International : hors France les offres sont « international » ; hors UE la
 * commande exige customsDeclaration (sinon 400) et les documents comprennent
 * une facture PROFORMA (comme le bac à sable Boxtal : pas de CN23). Le
 * paramètre assurance=true de la cotation ajoute un prix d'assurance (1,5 % de
 * la valeur, minimum 1 €) ; insured=true à la commande renvoie insurancePriceExclTax.
 */

/** Pays du territoire douanier de l'UE (liste réduite pour le faux serveur) */
$MOCK_EU = array('FR', 'BE', 'DE', 'ES', 'IT', 'NL', 'LU', 'PT', 'AT', 'IE', 'DK', 'SE', 'FI', 'PL', 'CZ', 'SK', 'HU', 'SI', 'HR', 'RO', 'BG', 'GR', 'EE', 'LV', 'LT', 'CY', 'MT', 'MC');


$stateFile = sys_get_temp_dir().'/boxtal_mock_state.json';
$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : array();
if (!is_array($state)) {
	$state = array();
}
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'];

function save_state($stateFile, $state)
{
	file_put_contents($stateFile, json_encode($state, JSON_PRETTY_PRINT));
}
function json_out($code, $data)
{
	http_response_code($code);
	header('Content-Type: application/json');
	echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	exit;
}
function error_out($code, $exception, $params = array())
{
	$e = array('code' => $exception);
	if ($params) {
		$e['parameters'] = $params;
	}
	json_out($code, array('errors' => array($e)));
}

// Étiquette PDF (sans authentification : URL « signée »)
if (preg_match('#^/label/([A-Za-z0-9_-]+)\.pdf$#', $uri, $m)) {
	header('Content-Type: application/pdf');
	$text = (substr($m[1], -9) === '-proforma' ? 'FACTURE PRO FORMA DE TEST BOXTAL MOCK - ' : 'ETIQUETTE DE TEST BOXTAL MOCK - ').$m[1];
	$stream = "BT /F1 18 Tf 40 760 Td (".$text.") Tj ET";
	$pdf = "%PDF-1.4\n";
	$offsets = array();
	$objs = array(
		"<< /Type /Catalog /Pages 2 0 R >>",
		"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
		"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>",
		"<< /Length ".strlen($stream)." >>\nstream\n".$stream."\nendstream",
		"<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
	);
	foreach ($objs as $i => $o) {
		$offsets[] = strlen($pdf);
		$pdf .= ($i + 1)." 0 obj\n".$o."\nendobj\n";
	}
	$xref = strlen($pdf);
	$pdf .= "xref\n0 ".(count($objs) + 1)."\n0000000000 65535 f \n";
	foreach ($offsets as $off) {
		$pdf .= sprintf("%010d 00000 n \n", $off);
	}
	$pdf .= "trailer\n<< /Size ".(count($objs) + 1)." /Root 1 0 R >>\nstartxref\n".$xref."\n%%EOF\n";
	echo $pdf;
	exit;
}

// Authentification basique obligatoire partout ailleurs
if (empty($_SERVER['PHP_AUTH_USER']) || empty($_SERVER['PHP_AUTH_PW'])) {
	error_out(401, 'UnauthorizedException');
}

// ── Jeton du composant carte ───────────────────────────────────────
if ($uri === '/iam/account-app/token' && $method === 'POST') {
	header('Content-Type: application/json');
	echo json_encode(array('expiresIn' => 3600, 'tokenType' => 'Bearer', 'accessToken' => 'mock.map.token'));
	exit;
}

// ── v1 : référentiel des contenus (test des clés v1) ───────────────
if ($uri === '/api/v1/contents' && $method === 'GET') {
	header('Content-Type: application/xml; charset=UTF-8');
	echo '<?xml version="1.0" encoding="UTF-8"?><contents><content><code>50110</code><label>Matériel électronique</label></content></contents>';
	exit;
}

// ── v1 : cotation XML ──────────────────────────────────────────────
if ($uri === '/api/v1/cotation' && $method === 'GET') {
	// PHP remplace les points des clés par des soulignés : relire la query string brute
	$q = array();
	foreach (explode('&', (string) ($_SERVER['QUERY_STRING'] ?? '')) as $pair) {
		if ($pair === '') { continue; }
		$kv = explode('=', $pair, 2);
		$q[rawurldecode($kv[0])] = isset($kv[1]) ? rawurldecode($kv[1]) : '';
	}
	$weight = (float) ($q['colis_1.poids'] ?? 1);
	$toZip = $q['destinataire.code_postal'] ?? '';
	$toCountry = strtoupper($q['destinataire.pays'] ?? 'FR');
	$value = (float) ($q['colis.valeur'] ?? 0);
	$withInsurance = (($q['assurance'] ?? '') === 'true') && $value > 0;
	$insuranceHt = $withInsurance ? max(1.0, round($value * 0.015, 2)) : null;
	if ($toZip === '') {
		header('Content-Type: application/xml');
		http_response_code(400);
		echo '<?xml version="1.0"?><error><code>MISSING_PARAM</code><message>destinataire.code_postal manquant</message></error>';
		exit;
	}
	$today = date('Y-m-d');
	$d2 = date('Y-m-d', strtotime('+2 days'));
	$d3 = date('Y-m-d', strtotime('+3 days'));
	$base = 4.0 + $weight * 2;
	if ($toCountry === 'FR') {
		$offers = array(
			array('POFR', 'Colissimo', 'ColissimoAccess', 'Colissimo domicile sans signature', round($base * 1.6, 2), 'POST_OFFICE', 'HOME', $d2),
			array('MONR', 'Mondial Relay', 'CpourToi', 'Livraison en point relais', round($base, 2), 'DROPOFF_POINT', 'PICKUP_POINT', $d3),
			array('CHRP', 'Chronopost', 'Chrono13', 'Chrono 13 domicile', round($base * 3.1, 2), 'DROPOFF_POINT', 'HOME', date('Y-m-d', strtotime('+1 day'))),
		);
	} else {
		$eu = in_array($toCountry, $MOCK_EU, true);
		$k = $eu ? 2.2 : 4.5;
		$d5 = date('Y-m-d', strtotime($eu ? '+4 days' : '+7 days'));
		$offers = array(
			array('POFR', 'Colissimo', 'ColissimoInternational', 'Colissimo International domicile', round($base * $k, 2), 'POST_OFFICE', 'HOME', $d5),
			array('UPSE', 'UPS', 'StandardInternational', 'UPS Standard international', round($base * $k * 1.3, 2), 'DROPOFF_POINT', 'HOME', $d5),
			array('CHRP', 'Chronopost', 'ChronoInternationalClassic', 'Chrono International Classic', round($base * $k * 2.0, 2), 'DROPOFF_POINT', 'HOME', $d3),
		);
		if ($eu) {
			$offers[] = array('MONR', 'Mondial Relay', 'CpourToiEurope', 'Livraison en point relais Europe', round($base * 1.5, 2), 'DROPOFF_POINT', 'PICKUP_POINT', $d5);
		}
	}
	header('Content-Type: application/xml');
	echo '<?xml version="1.0" encoding="UTF-8"?><cotation><shipment>';
	foreach ($offers as $o) {
		$ht = $o[4];
		$ttc = round($ht * 1.2, 2);
		echo '<offer><operator><code>'.$o[0].'</code><label>'.$o[1].'</label><logo>http://localhost:8098/logo/'.$o[0].'.png</logo></operator>';
		echo '<service><code>'.$o[2].'</code><label>'.$o[3].'</label></service>';
		echo '<price><currency>EUR</currency><tax-exclusive>'.$ht.'</tax-exclusive><tax-inclusive>'.$ttc.'</tax-inclusive></price>';
		if ($insuranceHt !== null) {
			echo '<insurance><currency>EUR</currency><tax-exclusive>'.$insuranceHt.'</tax-exclusive><tax-inclusive>'.round($insuranceHt * 1.2, 2).'</tax-inclusive></insurance>';
		}
		echo '<collection><type><code>'.$o[5].'</code></type><date>'.$today.'</date></collection>';
		echo '<delivery><type><code>'.$o[6].'</code></type><date>'.$o[7].'</date></delivery>';
		echo '<characteristics><label>Suivi en ligne</label><label>Responsabilité 23 €/kg</label></characteristics></offer>';
	}
	echo '</shipment></cotation>';
	exit;
}

// ── v3 ───────────────────────────────────────────────────────────────
if ($uri === '/shipping/v3.1/content-category' && $method === 'GET') {
	json_out(200, array('content' => array(
		array('id' => 'content:v1:30100', 'label' => 'Cosmétiques, bien-être'),
		array('id' => 'content:v1:40110', 'label' => 'Matériel hi-fi, audio'),
		array('id' => 'content:v1:40120', 'label' => 'Matériel électronique'),
	)));
}

if ($uri === '/shipping/v3.1/shipping-order' && $method === 'POST') {
	$body = json_decode(file_get_contents('php://input'), true);
	if (!is_array($body) || empty($body['shippingOfferCode']) || empty($body['shipment']['toAddress']['contact']['phone'])) {
		error_out(400, 'RequestValidationException', array(array('field' => 'shipment.toAddress.contact.phone', 'value' => 'missing value')));
	}
	if (strpos($body['shippingOfferCode'], 'MONR-') === 0 && empty($body['shipment']['pickupPointCode'])) {
		error_out(400, 'RequestValidationException', array(array('field' => 'shipment.pickupPointCode', 'value' => 'missing value')));
	}
	$toCountry = strtoupper($body['shipment']['toAddress']['location']['countryIsoCode'] ?? 'FR');
	$customs = !in_array($toCountry, $MOCK_EU, true);
	if ($customs) {
		$cd = $body['shipment']['customsDeclaration'] ?? null;
		if (empty($cd) || empty($cd['articles'])) {
			error_out(400, 'RequestValidationException', array(array('field' => 'shipment.customsDeclaration', 'value' => 'missing value')));
		}
		if (!in_array($cd['reason'] ?? '', array('SALE', 'REPAIR', 'RETURN', 'GIFT', 'SAMPLE', 'DOCUMENTS', 'PERSONAL_USE', 'OTHER'), true)) {
			error_out(400, 'RequestValidationException', array(array('field' => 'shipment.customsDeclaration.reason', 'value' => 'invalid value')));
		}
		foreach ($cd['articles'] as $i => $a) {
			foreach (array('description', 'quantity', 'unitWeight', 'originCountry') as $k) {
				if (empty($a[$k])) {
					error_out(400, 'RequestValidationException', array(array('field' => 'shipment.customsDeclaration.articles['.$i.'].'.$k, 'value' => 'missing value')));
				}
			}
			if (empty($a['unitValue']['value'])) {
				error_out(400, 'RequestValidationException', array(array('field' => 'shipment.customsDeclaration.articles['.$i.'].unitValue', 'value' => 'missing value')));
			}
		}
	}
	$insured = !empty($body['insured']);
	$value = (float) ($body['shipment']['packages'][0]['value']['value'] ?? 0);
	$insurancePrice = $insured ? max(1.0, round($value * 0.015, 2)) : null;
	$id = 'so_'.substr(md5(uniqid('', true)), 0, 10);
	$state[$id] = array('status' => 'PENDING', 'reads' => 0, 'docreads' => 0, 'trackreads' => 0, 'offer' => $body['shippingOfferCode'], 'externalId' => $body['shipment']['externalId'] ?? '', 'price' => 6.40,
		'customs' => $customs, 'insurance' => $insurancePrice, 'country' => $toCountry);
	save_state($stateFile, $state);
	$out = array('id' => $id, 'status' => 'PENDING', 'deliveryPriceExclTax' => array('value' => 6.40, 'currency' => 'EUR'), 'expectedTakingOverDate' => date('Y-m-d'), 'shipmentId' => 'sh_'.substr($id, 3));
	if ($insurancePrice !== null) {
		$out['insurancePriceExclTax'] = array('value' => $insurancePrice, 'currency' => 'EUR');
	}
	json_out(201, array('content' => $out));
}

if (preg_match('#^/shipping/v3\.1/shipping-order/([^/]+)$#', $uri, $m)) {
	$id = $m[1];
	if (!isset($state[$id])) {
		error_out(404, 'ShippingOrderNotFoundException');
	}
	if ($method === 'DELETE') {
		$state[$id]['status'] = 'CANCELLED';
		save_state($stateFile, $state);
		json_out(200, array('content' => array('id' => $id, 'status' => 'CANCELLED')));
	}
	$state[$id]['reads']++;
	if ($state[$id]['status'] === 'PENDING' && $state[$id]['reads'] >= 1) {
		$state[$id]['status'] = 'CONFIRMED';
	}
	save_state($stateFile, $state);
	$out = array('id' => $id, 'status' => $state[$id]['status'], 'deliveryPriceExclTax' => array('value' => $state[$id]['price'], 'currency' => 'EUR'), 'shipmentId' => 'sh_'.substr($id, 3));
	if (!empty($state[$id]['insurance'])) {
		$out['insurancePriceExclTax'] = array('value' => $state[$id]['insurance'], 'currency' => 'EUR');
	}
	json_out(200, array('content' => $out));
}

if (preg_match('#^/shipping/v3\.1/shipping-order/([^/]+)/shipping-document$#', $uri, $m) && $method === 'GET') {
	$id = $m[1];
	if (!isset($state[$id])) {
		error_out(404, 'ShippingOrderNotFoundException');
	}
	$state[$id]['docreads']++;
	save_state($stateFile, $state);
	if ($state[$id]['docreads'] <= 1) {
		error_out(422, 'UnexpectedException');
	}
	$docs = array(array('type' => 'LABEL', 'format' => 'PDF_A4', 'url' => 'http://localhost:8098/label/'.$id.'.pdf?sig=abc'));
	if (!empty($state[$id]['customs'])) {
		// Comme le bac à sable Boxtal : pro forma oui, CN23 seulement en production
		$docs[] = array('type' => 'PROFORMA', 'format' => 'PDF_A4', 'url' => 'http://localhost:8098/label/'.$id.'-proforma.pdf?sig=abc');
	}
	json_out(200, array('content' => $docs));
}

if (preg_match('#^/shipping/v3\.1/shipping-order/([^/]+)/tracking$#', $uri, $m) && $method === 'GET') {
	$id = $m[1];
	if (!isset($state[$id])) {
		error_out(404, 'ShippingOrderNotFoundException');
	}
	$state[$id]['trackreads']++;
	save_state($stateFile, $state);
	$seq = array('ANNOUNCED' => 'Colis annoncé', 'SHIPPED' => 'Colis pris en charge', 'IN_TRANSIT' => 'En cours d\'acheminement', 'DELIVERED' => 'Colis livré');
	$keys = array_keys($seq);
	$i = min($state[$id]['trackreads'] - 1, count($keys) - 1);
	$status = $keys[$i];
	$history = array();
	for ($j = $i; $j >= 0; $j--) {
		$history[] = array('status' => $keys[$j], 'message' => $seq[$keys[$j]], 'trackingDateTime' => date('Y-m-d H:i:s', time() - (3600 * ($i - $j))), 'isFinal' => $keys[$j] === 'DELIVERED');
	}
	json_out(200, array('content' => array(array(
		'status' => $status, 'message' => $seq[$status], 'isFinal' => $status === 'DELIVERED', 'trackingDateTime' => date('Y-m-d H:i:s'),
		'trackingNumber' => '6A'.strtoupper(substr($id, 3, 9)), 'packageTrackingUrl' => 'https://www.boxtal.com/suivi/'.$id, 'history' => $history, 'packageId' => 'pk_'.$id,
	))));
}

if ($uri === '/shipping/v3.2/parcel-point-by-shipping-offer' && $method === 'GET') {
	$zip = $_GET['postalCode'] ?? '';
	$city = $_GET['city'] ?? '';
	json_out(200, array('content' => array(
		array('distanceFromSearchLocation' => 240, 'parcelPoint' => array('code' => '40246', 'name' => 'TABAC DE LA MAIRIE', 'location' => array('street' => '12 RUE DE PARIS', 'postalCode' => $zip, 'city' => strtoupper($city), 'countryIsoCode' => 'FR', 'position' => array('latitude' => 48.86, 'longitude' => 2.44)), 'compatibleNetworks' => array('MONR_NETWORK'), 'openingDays' => array('MONDAY' => array(array('openingTime' => '08:00', 'closingTime' => '19:00'))))),
		array('distanceFromSearchLocation' => 1350, 'parcelPoint' => array('code' => '40777', 'name' => 'PRESSE DU CENTRE', 'location' => array('street' => "3 PLACE DE LA REPUBLIQUE", 'postalCode' => $zip, 'city' => strtoupper($city), 'countryIsoCode' => 'FR'), 'compatibleNetworks' => array('MONR_NETWORK'), 'openingDays' => array())),
	)));
}

if (preg_match('#^/logo/#', $uri)) {
	http_response_code(404);
	exit;
}

error_out(404, 'NotFoundException', array(array('field' => 'path', 'value' => $uri)));
