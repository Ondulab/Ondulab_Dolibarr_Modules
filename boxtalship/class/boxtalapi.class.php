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
 * Client HTTP de l'API Boxtal (https://developer.boxtal.com) :
 *  - cotation : API v1 (XML, GET /cotation) — la v3 n'a pas encore de cotation ;
 *  - commandes de transport, documents (étiquettes), suivi, points relais,
 *    catégories de contenu : API v3 (JSON).
 *
 * Les clés d'une application v3 (clé d'accès + clé secrète) s'utilisent en
 * authentification basique sur les deux API. En bac à sable (compte de test
 * Boxtal), rien n'est facturé et des événements de suivi factices sont générés.
 *
 * Aucun corps de requête ni de réponse n'est journalisé : ils contiennent des
 * noms, adresses et téléphones.
 */

class BoxtalApi
{
	const V3_URL = 'https://api.boxtal.com/shipping';
	const V3_SANDBOX_URL = 'https://api.boxtal.build/shipping';
	const V1_URL = 'https://www.envoimoinscher.com/api/v1';
	const V1_SANDBOX_URL = 'https://test.envoimoinscher.com/api/v1';

	/** @var DoliDB */
	public $db;
	/** @var string Dernier message d'erreur (lisible) */
	public $error = '';
	/** @var array Détail des erreurs renvoyées par Boxtal [{code, field, message}] */
	public $errors = array();
	/** @var array Codes d'erreur de premier niveau (ex. ShippingOrderNotFoundException) */
	public $errorCodes = array();
	/** @var int Code HTTP de la dernière réponse */
	public $httpCode = 0;

	private $accessKey;
	private $secretKey;
	private $v1AccessKey;
	private $v1SecretKey;
	private $mapAccessKey;
	private $mapSecretKey;
	private $sandbox;
	private $v3Url;
	private $v1Url;

	public function __construct($db)
	{
		$this->db = $db;
		$this->accessKey = trim(getDolGlobalString('BOXTALSHIP_ACCESS_KEY'));
		$this->secretKey = trim(getDolGlobalString('BOXTALSHIP_SECRET_KEY'));
		// Boxtal crée une application par version d'API : la cotation (v1) a ses propres clés,
		// à défaut celles de l'application v3
		$this->v1AccessKey = trim(getDolGlobalString('BOXTALSHIP_V1_ACCESS_KEY'));
		$this->v1SecretKey = trim(getDolGlobalString('BOXTALSHIP_V1_SECRET_KEY'));
		if ($this->v1AccessKey === '' || $this->v1SecretKey === '') {
			$this->v1AccessKey = $this->accessKey;
			$this->v1SecretKey = $this->secretKey;
		}
		$this->mapAccessKey = trim(getDolGlobalString('BOXTALSHIP_MAP_ACCESS_KEY'));
		$this->mapSecretKey = trim(getDolGlobalString('BOXTALSHIP_MAP_SECRET_KEY'));
		$this->sandbox = getDolGlobalInt('BOXTALSHIP_SANDBOX', 1) ? true : false;
		$v3 = trim(getDolGlobalString('BOXTALSHIP_API_V3_URL'));
		$v1 = trim(getDolGlobalString('BOXTALSHIP_API_V1_URL'));
		$this->v3Url = rtrim($v3 !== '' ? $v3 : ($this->sandbox ? self::V3_SANDBOX_URL : self::V3_URL), '/');
		$this->v1Url = rtrim($v1 !== '' ? $v1 : ($this->sandbox ? self::V1_SANDBOX_URL : self::V1_URL), '/');
	}

	public function isConfigured()
	{
		return $this->accessKey !== '' && $this->secretKey !== '';
	}

	/**
	 * Vrai si une application « Composant carte » est configurée.
	 */
	public function hasMap()
	{
		return $this->mapAccessKey !== '' && $this->mapSecretKey !== '';
	}

	/**
	 * Page de la carte de points relais Boxtal (iframe) selon le mode.
	 */
	public function getMapUrl()
	{
		return $this->sandbox ? 'https://maps.boxtal.build/app/v3/index.html' : 'https://maps.boxtal.com/app/v3/index.html';
	}

	public function isSandbox()
	{
		return $this->sandbox;
	}

	public function getV3Url()
	{
		return $this->v3Url;
	}

	public function getV1Url()
	{
		return $this->v1Url;
	}

	// ── Cotation (v1) ──────────────────────────────────────────────────

	/**
	 * Offres et prix pour un colis.
	 *
	 * @param array $q  from_zip, from_city, from_country, from_type (particulier|entreprise),
	 *                  to_zip, to_city, to_country, to_type, weight_kg, length_cm, width_cm,
	 *                  height_cm, content_code (5 chiffres), value (optionnel), collection_date (Y-m-d, optionnel),
	 *                  insurance (bool, optionnel : demande le prix de l'assurance ad valorem, exige value)
	 * @return array|false  Liste d'offres (tableaux associatifs ; insurance_ht/insurance_ttc à null si
	 *                      l'assurance n'est pas proposée), false en cas d'erreur
	 */
	public function quote(array $q)
	{
		$this->resetError();
		$params = array(
			'colis_1.poids' => self::num($q['weight_kg']),
			'colis_1.longueur' => (string) (int) $q['length_cm'],
			'colis_1.largeur' => (string) (int) $q['width_cm'],
			'colis_1.hauteur' => (string) (int) $q['height_cm'],
			'code_contenu' => (string) $q['content_code'],
			'expediteur.pays' => $q['from_country'],
			'expediteur.code_postal' => $q['from_zip'],
			'expediteur.ville' => $q['from_city'],
			'expediteur.type' => $q['from_type'],
			'destinataire.pays' => $q['to_country'],
			'destinataire.code_postal' => $q['to_zip'],
			'destinataire.ville' => $q['to_city'],
			'destinataire.type' => $q['to_type'],
		);
		if (!empty($q['value'])) {
			$params['colis.valeur'] = self::num($q['value']);
			if (!empty($q['insurance'])) {
				$params['assurance'] = 'true';
			}
		}
		if (!empty($q['collection_date'])) {
			$params['collecte'] = $q['collection_date'];
		}
		$url = $this->v1Url.'/cotation?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986);
		$res = $this->send('GET', $url, null, 'application/xml', true, 'v1');
		if ($res === false) {
			return false;
		}

		$previous = libxml_use_internal_errors(true);
		$xml = simplexml_load_string($res['body']);
		libxml_use_internal_errors($previous);
		if ($xml === false) {
			$this->error = 'Réponse de cotation Boxtal illisible (HTTP '.$res['code'].')';
			return false;
		}
		if ($res['code'] >= 400 || $xml->getName() === 'error') {
			$code = (string) ($xml->code ?? 'UNKNOWN');
			$message = (string) ($xml->message ?? '');
			$this->errorCodes[] = $code;
			$this->errors[] = array('code' => $code, 'field' => null, 'message' => $message);
			$this->error = 'Boxtal (cotation, HTTP '.$res['code'].') : '.$code.($message !== '' ? ' — '.$message : '');
			return false;
		}

		$offers = array();
		if (isset($xml->shipment->offer)) {
			foreach ($xml->shipment->offer as $o) {
				$characteristics = array();
				if (isset($o->characteristics->label)) {
					foreach ($o->characteristics->label as $label) {
						$characteristics[] = trim((string) $label);
					}
				}
				$carrier = (string) $o->operator->code;
				$service = (string) $o->service->code;
				$offers[] = array(
					'code' => $carrier.'-'.$service,
					'carrier_code' => $carrier,
					'carrier_name' => (string) $o->operator->label,
					'carrier_logo' => (string) $o->operator->logo,
					'service_code' => $service,
					'service_name' => (string) $o->service->label,
					'price_ht' => (float) $o->price->{'tax-exclusive'},
					'price_ttc' => (float) $o->price->{'tax-inclusive'},
					'currency' => ((string) $o->price->currency) !== '' ? (string) $o->price->currency : 'EUR',
					'collection_type' => (string) $o->collection->type->code,
					'collection_date' => trim((string) $o->collection->date),
					'delivery_type' => (string) $o->delivery->type->code,
					'delivery_date' => trim((string) $o->delivery->date),
					'characteristics' => $characteristics,
					'insurance_ht' => isset($o->insurance->{'tax-exclusive'}) ? (float) $o->insurance->{'tax-exclusive'} : null,
					'insurance_ttc' => isset($o->insurance->{'tax-inclusive'}) ? (float) $o->insurance->{'tax-inclusive'} : null,
				);
			}
		}
		usort($offers, function ($a, $b) {
			return $a['price_ttc'] <=> $b['price_ttc'];
		});
		dol_syslog(__METHOD__.' '.count($offers).' offre(s)', LOG_INFO);
		return $offers;
	}

	// ── Commandes de transport (v3) ────────────────────────────────────

	/**
	 * Commande un transport : Boxtal transmet au transporteur, puis l'étiquette
	 * devient disponible (shippingDocuments()). Facturé au compte Boxtal.
	 *
	 * @param array $order  Corps JSON (shippingOfferCode, labelType, insured, shipment{fromAddress, toAddress,
	 *                      packages, pickupPointCode?, externalId?, customsDeclaration{reason, articles[]}? hors UE})
	 * @return array|false  Contenu de la réponse (id, status, deliveryPriceExclTax…)
	 */
	public function createShippingOrder(array $order)
	{
		$content = $this->json('POST', '/v3.1/shipping-order', $order);
		if ($content !== false) {
			dol_syslog(__METHOD__.' commande Boxtal '.(isset($content['id']) ? $content['id'] : '?').' créée ('.$order['shippingOfferCode'].')', LOG_INFO);
		}
		return $content;
	}

	public function getShippingOrder($id)
	{
		return $this->json('GET', '/v3.1/shipping-order/'.rawurlencode($id));
	}

	/**
	 * Annule une commande non encore déposée : Boxtal la rembourse (avoir sur la
	 * prochaine facture). Boxtal annule aussi de lui-même les étiquettes jamais
	 * utilisées 30 jours après leur création.
	 */
	public function cancelShippingOrder($id)
	{
		$content = $this->json('DELETE', '/v3.1/shipping-order/'.rawurlencode($id));
		if ($content !== false) {
			dol_syslog(__METHOD__.' commande Boxtal '.$id.' annulée', LOG_INFO);
		}
		return $content;
	}

	/**
	 * Documents d'une commande (l'étiquette surtout) : [{type, format, url}].
	 * Liste vide tant qu'ils ne sont pas prêts (juste après la commande, Boxtal
	 * répond UnexpectedException ou NoShippingDocumentException : même sens).
	 *
	 * @return array|false
	 */
	public function shippingDocuments($orderId)
	{
		$content = $this->json('GET', '/v3.1/shipping-order/'.rawurlencode($orderId).'/shipping-document');
		if ($content === false) {
			if ($this->hasErrorCode('NoShippingDocumentException') || $this->hasErrorCode('UnexpectedException')) {
				$this->resetError();
				return array();
			}
			return false;
		}
		$docs = array();
		foreach ($content as $d) {
			if (is_array($d)) {
				$docs[] = array('type' => (string) ($d['type'] ?? ''), 'format' => (string) ($d['format'] ?? ''), 'url' => (string) ($d['url'] ?? ''));
			}
		}
		return $docs;
	}

	/**
	 * Suivi des colis d'une commande : liste de {status, message, isFinal,
	 * trackingDateTime, trackingNumber, packageTrackingUrl, history[]}.
	 * Liste vide tant que le suivi n'existe pas.
	 *
	 * @return array|false
	 */
	public function tracking($orderId)
	{
		$content = $this->json('GET', '/v3.1/shipping-order/'.rawurlencode($orderId).'/tracking');
		if ($content === false) {
			if ($this->hasErrorCode('NoPackageTrackingFoundException') || $this->hasErrorCode('UnexpectedException')) {
				$this->resetError();
				return array();
			}
			return false;
		}
		return array_values(array_filter($content, 'is_array'));
	}

	/**
	 * Points relais acceptant une offre, près d'un lieu (ARRIVAL = retrait par le
	 * destinataire, DEPARTURE = dépôt par l'expéditeur), du plus proche au plus loin.
	 *
	 * @return array|false  [{code, name, street, zip, town, country, distance, networks}]
	 */
	public function parcelPointsForOffer($offerCode, $zip, $city, $country = 'FR', $street = null, $operation = 'ARRIVAL')
	{
		$query = array('shippingOfferCode' => $offerCode, 'operationType' => $operation, 'postalCode' => $zip, 'city' => $city, 'countryIsoCode' => $country);
		if ($street !== null && $street !== '') {
			$query['street'] = $street;
		}
		$content = $this->json('GET', '/v3.2/parcel-point-by-shipping-offer?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986));
		if ($content === false) {
			return false;
		}
		$points = array();
		foreach ($content as $item) {
			if (!is_array($item)) {
				continue;
			}
			$p = isset($item['parcelPoint']) && is_array($item['parcelPoint']) ? $item['parcelPoint'] : $item;
			$loc = isset($p['location']) && is_array($p['location']) ? $p['location'] : array();
			$points[] = array(
				'code' => (string) ($p['code'] ?? ''),
				'name' => self::text($p['name'] ?? ''),
				'street' => self::text($loc['street'] ?? ''),
				'zip' => (string) ($loc['postalCode'] ?? ''),
				'town' => self::text($loc['city'] ?? ''),
				'country' => (string) ($loc['countryIsoCode'] ?? ''),
				'distance' => isset($item['distanceFromSearchLocation']) ? (int) $item['distanceFromSearchLocation'] : null,
				'networks' => array_values(array_map('strval', (array) ($p['compatibleNetworks'] ?? array()))),
			);
		}
		return $points;
	}

	/**
	 * Catégories de contenu : id ("content:v1:30100") => libellé.
	 *
	 * @return array|false
	 */
	public function contentCategories()
	{
		$content = $this->json('GET', '/v3.1/content-category');
		if ($content === false) {
			return false;
		}
		$categories = array();
		foreach ($content as $c) {
			if (is_array($c) && isset($c['id'])) {
				$categories[(string) $c['id']] = (string) ($c['label'] ?? '');
			}
		}
		return $categories;
	}

	/**
	 * Vérifie les clés de l'API v1 (cotation) sur le référentiel des contenus.
	 *
	 * @return bool
	 */
	public function checkV1()
	{
		$this->resetError();
		$res = $this->send('GET', $this->v1Url.'/contents', null, 'application/xml', true, 'v1');
		if ($res === false) {
			return false;
		}
		if ($res['code'] >= 400) {
			$this->error = 'Boxtal (API v1, HTTP '.$res['code'].')'.($res['code'] == 401 ? ' : clés refusées' : '');
			return false;
		}
		return true;
	}

	/**
	 * Jeton temporaire du composant carte, gardé en session jusqu'à 5 min de son expiration.
	 *
	 * @return string|false
	 */
	public function mapToken()
	{
		$this->resetError();
		if (!$this->hasMap()) {
			$this->error = 'Clés du composant carte non configurées';
			return false;
		}
		$cacheKey = 'boxtalship_map_token_'.md5($this->tokenUrl().'|'.$this->mapAccessKey);
		if (!empty($_SESSION[$cacheKey]['token']) && $_SESSION[$cacheKey]['expires'] > time() + 300) {
			return $_SESSION[$cacheKey]['token'];
		}
		$res = $this->send('POST', $this->tokenUrl(), null, 'application/json', true, 'map');
		if ($res === false) {
			return false;
		}
		$body = json_decode($res['body'], true);
		if ($res['code'] >= 400 || !is_array($body) || empty($body['accessToken'])) {
			$this->error = 'Boxtal (composant carte, HTTP '.$res['code'].')'.($res['code'] == 401 ? ' : clés refusées' : '');
			return false;
		}
		$_SESSION[$cacheKey] = array('token' => (string) $body['accessToken'], 'expires' => time() + (int) ($body['expiresIn'] ?? 3600));
		return $_SESSION[$cacheKey]['token'];
	}

	/**
	 * Endpoint d'authentification du composant carte : même serveur que l'API v3.
	 */
	private function tokenUrl()
	{
		$parts = parse_url($this->v3Url);
		return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '').'/iam/account-app/token';
	}

	/**
	 * Télécharge un document (URL signée fournie par Boxtal, sans authentification).
	 *
	 * @return string|false  Contenu binaire
	 */
	public function downloadDocument($url)
	{
		$this->resetError();
		if (!preg_match('#^https?://#i', $url)) {
			$this->error = 'URL de document invalide';
			return false;
		}
		$res = $this->send('GET', $url, null, '*/*', false);
		if ($res === false) {
			return false;
		}
		if ($res['code'] >= 400 || $res['body'] === '') {
			$this->error = 'Téléchargement du document refusé (HTTP '.$res['code'].')';
			return false;
		}
		return $res['body'];
	}

	public function hasErrorCode($code)
	{
		if (in_array($code, $this->errorCodes, true)) {
			return true;
		}
		foreach ($this->errors as $e) {
			if ($e['code'] === $code) {
				return true;
			}
		}
		return false;
	}

	// ── Interne ────────────────────────────────────────────────────────

	private function resetError()
	{
		$this->error = '';
		$this->errors = array();
		$this->errorCodes = array();
		$this->httpCode = 0;
	}

	/**
	 * Appel JSON de l'API v3 ; renvoie le "content" de la réponse, ou false.
	 *
	 * @return array|false
	 */
	private function json($method, $path, $body = null)
	{
		$this->resetError();
		$res = $this->send($method, $this->v3Url.$path, $body === null ? null : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'application/json');
		if ($res === false) {
			return false;
		}
		$data = $res['body'] === '' ? array() : json_decode($res['body'], true);
		if (!is_array($data)) {
			$this->error = 'Réponse Boxtal illisible (HTTP '.$res['code'].')';
			return false;
		}
		if ($res['code'] >= 400) {
			$this->parseErrors($res['code'], $data);
			dol_syslog(__METHOD__.' Boxtal a refusé '.$method.' '.strtok($path, '?').' : '.$this->error, LOG_WARNING);
			return false;
		}
		$content = isset($data['content']) ? $data['content'] : array();
		return is_array($content) ? $content : array();
	}

	private function parseErrors($httpCode, array $body)
	{
		$summary = array();
		foreach ((array) ($body['errors'] ?? array()) as $error) {
			if (!is_array($error)) {
				continue;
			}
			$code = (string) ($error['code'] ?? 'UNKNOWN');
			$this->errorCodes[] = $code;
			$parameters = array_filter((array) ($error['parameters'] ?? array()), 'is_array');
			if (empty($parameters)) {
				$this->errors[] = array('code' => $code, 'field' => null, 'message' => isset($error['message']) ? (string) $error['message'] : null);
				$summary[] = $code.(isset($error['message']) ? ' : '.$error['message'] : '');
			}
			foreach ($parameters as $p) {
				$e = array(
					'code' => (string) ($p['code'] ?? $code),
					'field' => isset($p['field']) ? (string) $p['field'] : null,
					'message' => isset($p['value']) ? (string) $p['value'] : (isset($p['message']) ? (string) $p['message'] : null),
				);
				$this->errors[] = $e;
				$summary[] = $e['code'].($e['field'] !== null ? ' ('.$e['field'].')' : '').($e['message'] !== null ? ' : '.$e['message'] : '');
			}
		}
		if (empty($summary) && isset($body['message'])) {
			$summary[] = (string) $body['message'];
		}
		$this->error = 'Boxtal (HTTP '.$httpCode.')'.(!empty($summary) ? ' : '.implode(' ; ', $summary) : '');
	}

	/**
	 * Requête HTTP brute.
	 *
	 * @return array|false  ['code' => int, 'body' => string]
	 */
	private function send($method, $url, $body, $accept, $auth = true, $keys = 'v3')
	{
		if ($auth && !$this->isConfigured()) {
			$this->error = 'Clés Boxtal non configurées (Configuration > Modules > BoxtalShip)';
			return false;
		}
		$headers = array('Accept: '.$accept);
		if ($auth) {
			if ($keys === 'v1') {
				$credentials = $this->v1AccessKey.':'.$this->v1SecretKey;
			} elseif ($keys === 'map') {
				$credentials = $this->mapAccessKey.':'.$this->mapSecretKey;
			} else {
				$credentials = $this->accessKey.':'.$this->secretKey;
			}
			$headers[] = 'Authorization: Basic '.base64_encode($credentials);
		}
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
		}
		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 60);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_FOLLOWLOCATION, !$auth); // seules les URL signées de documents peuvent rediriger
		curl_setopt($ch, CURLOPT_MAXREDIRS, 3);
		if ($body !== null) {
			curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
		}
		$raw = curl_exec($ch);
		$errno = curl_errno($ch);
		$errmsg = curl_error($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
		curl_close($ch);
		$this->httpCode = $code;
		if ($raw === false || $errno) {
			$this->error = 'Boxtal injoignable : '.$errmsg;
			dol_syslog(__METHOD__.' '.$method.' '.strtok($url, '?').' : '.$this->error, LOG_ERR);
			return false;
		}
		if ($code >= 500) {
			$this->error = 'Erreur serveur Boxtal (HTTP '.$code.')';
			dol_syslog(__METHOD__.' '.$method.' '.strtok($url, '?').' : '.$this->error, LOG_ERR);
			return false;
		}
		return array('code' => $code, 'body' => (string) $raw);
	}

	private static function num($value)
	{
		return rtrim(rtrim(sprintf('%.3F', (float) $value), '0'), '.');
	}

	private static function text($value)
	{
		return (string) preg_replace('/\s+/u', ' ', trim((string) $value));
	}
}
