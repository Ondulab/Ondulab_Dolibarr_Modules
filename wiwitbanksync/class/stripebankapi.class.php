<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/stripebankapi.class.php
 * \ingroup    wiwitbanksync
 * \brief      Client Stripe du module (API REST, mouvements du solde Stripe)
 *
 * Même interface qu'EnableBankingAPI et PaypalBankApi (format Ponto) : le solde Stripe passe
 * par le même lettrage, les mêmes règles et le même délettrage que les comptes bancaires.
 *
 * Source : /v1/balance_transactions, la liste de tout ce qui fait bouger le solde Stripe
 * (paiements, remboursements, litiges, frais facturés par Stripe, versements vers la banque).
 * Opérations produites, dans la devise du compte Dolibarr lié uniquement :
 * - le montant brut de chaque mouvement ;
 * - ses frais Stripe en opération séparée (« Frais Stripe … »), à lettrer par une règle ;
 * - un versement vers la banque porte l'IBAN du compte Dolibarr qui le reçoit : le lettrage
 *   en fait un virement interne avec l'arrivée sur ce compte.
 *
 * Identifiants : compte "st-live" (ou "st-test" avec une clé de test), opération
 * "st-<id du mouvement>" (et "st-<id>-F" pour les frais). La classe s'appelle StripeBankApi :
 * le module Stripe de Dolibarr déclare déjà la classe Stripe.
 *
 * Clé : clé limitée (rk_live_…) en lecture. Indispensable : « Balance ». Utiles : « Charges »
 * et « Payouts » (nom du client, détail des versements), « Checkout Sessions » (produit vendu).
 * Sans les permissions utiles, les opérations arrivent quand même, avec des libellés plus pauvres.
 */

// dolibarr_set_const / dolibarr_del_const : seules les pages d'administration chargent
// cette bibliothèque, pas accounts.php ni la tâche planifiée
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

class StripeBankApi
{
	/** Préfixe des identifiants de comptes et d'opérations */
	const ID_PREFIX = 'st-';

	/** Suffixe de l'opération « frais » d'un mouvement */
	const FEE_SUFFIX = '-F';

	/** Recouvrement avec la lecture précédente (les doublons sont écartés par l'identifiant) */
	const OVERLAP_DAYS = 30;

	/** Taille d'une page de l'API (maximum Stripe) */
	const PAGE_LIMIT = 100;

	/** Garde-fou : pages lues au plus par synchronisation */
	const MAX_PAGES = 100;

	/** Version d'API figée : la forme des objets ne change pas avec la version du compte */
	const API_VERSION = '2024-06-20';

	/** Devises sans centimes (montants Stripe en unités) */
	const ZERO_DECIMAL = 'BIF,CLP,DJF,GNF,JPY,KMF,KRW,MGA,PYG,RWF,UGX,VND,VUV,XAF,XOF,XPF';

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var array */
	public $errors = array();

	/** @var string[] Permissions utiles absentes de la clé, constatées pendant la requête */
	public $warnings = array();

	/** @var string */
	private $api_url;

	/** @var string */
	private $api_key;

	/** @var int Code HTTP de la dernière requête */
	private $lastHttpCode = 0;

	/** @var array Opérations déjà lues pendant la requête, par compte */
	private static $txCache = array();

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->api_url = rtrim(getDolGlobalString('WIWITBANKSYNC_ST_API_URL', 'https://api.stripe.com'), '/');
		$this->api_key = self::decryptSecret(getDolGlobalString('WIWITBANKSYNC_ST_API_KEY'));
	}

	/**
	 * @param string $value Secret tel qu'enregistré (chiffré « dolcrypt: » ou en clair)
	 * @return string
	 */
	private static function decryptSecret($value)
	{
		if ($value === '') {
			return '';
		}
		require_once DOL_DOCUMENT_ROOT.'/core/lib/security.lib.php';
		return function_exists('dolDecrypt') ? dolDecrypt($value) : $value;
	}

	/*
	 * ------------------------------------------------------------------
	 * Interface historique du module (format Ponto)
	 * ------------------------------------------------------------------
	 */

	/**
	 * @return bool
	 */
	public function isConfigured()
	{
		if (empty($this->api_key)) {
			$this->error = 'Clé API Stripe non configurée';
			return false;
		}
		return true;
	}

	/**
	 * Mode de la clé : test (rk_test_, sk_test_) ou live
	 *
	 * @return string
	 */
	public function getMode()
	{
		return strpos($this->api_key, '_test_') !== false ? 'test' : 'live';
	}

	/**
	 * Identifiant du compte Stripe dans le module
	 *
	 * @return string "st-live" ou "st-test"
	 */
	public function getAccountId()
	{
		return self::ID_PREFIX.$this->getMode();
	}

	/**
	 * Vérifie la clé, lit le solde et signale les permissions utiles absentes
	 *
	 * @return array success, message, data (mode, balance, warnings)
	 */
	public function testConnection()
	{
		if (!$this->isConfigured()) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}
		if (!$this->refreshBalance()) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}
		if ($this->request('/v1/balance_transactions', array('limit' => 1)) === false) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}

		// Permissions utiles : leur absence appauvrit les libellés sans bloquer la synchro
		$warnings = array();
		$probes = array(
			'Charges' => array('/v1/charges', array('limit' => 1)),
			'Payouts' => array('/v1/payouts', array('limit' => 1)),
			'Checkout Sessions' => array('/v1/checkout/sessions', array('limit' => 1)),
		);
		foreach ($probes as $name => $probe) {
			if ($this->request($probe[0], $probe[1]) === false) {
				$warnings[] = $name;
			}
		}
		$this->error = '';

		return array(
			'success' => true,
			'message' => 'Connection successful!',
			'data' => array(
				'mode' => $this->getMode(),
				'organization' => 'Stripe ('.$this->getMode().')',
				'balance' => getDolGlobalString('WIWITBANKSYNC_ST_BALANCE'),
				'warnings' => $warnings,
				'accounts_count' => 1,
			),
		);
	}

	/**
	 * Le compte Stripe, au format Ponto (aucun appel à l'API)
	 *
	 * @return array|false
	 */
	public function getAccounts()
	{
		if (!$this->isConfigured()) {
			return false;
		}
		return array($this->toPontoAccount());
	}

	/**
	 * @param string $account_id Identifiant "st-live" ou "st-test"
	 * @return array|false
	 */
	public function getAccount($account_id)
	{
		$accounts = $this->getAccounts();
		if (!empty($accounts) && $accounts[0]['id'] === $account_id) {
			return $accounts[0];
		}
		return false;
	}

	/**
	 * Opérations du compte, de la plus récente à la plus ancienne, paginées comme Ponto
	 *
	 * @param string $account_id Identifiant "st-live" ou "st-test"
	 * @param array  $params     page[limit], page[after]
	 * @param bool   $withMeta   true : réponse complète (data, meta, links)
	 * @return array|false
	 */
	public function getTransactions($account_id, $params = array(), $withMeta = false)
	{
		$all = $this->getAllTransactions($account_id);
		if ($all === false) {
			return false;
		}

		$limit = isset($params['page[limit]']) ? max(1, (int) $params['page[limit]']) : 100;
		$offset = isset($params['page[after]']) ? max(0, (int) $params['page[after]']) : 0;
		$data = array_slice($all, $offset, $limit);
		$next = ($offset + $limit < count($all)) ? (string) ($offset + $limit) : null;

		if (!$withMeta) {
			return $data;
		}
		return array(
			'data' => $data,
			'meta' => array('paging' => array('after' => $next, 'limit' => $limit)),
			'links' => $next !== null ? array('next' => $next) : array(),
		);
	}

	/**
	 * Pas de synchronisation à déclencher chez Stripe (voir EnableBankingAPI)
	 *
	 * @param string      $account_id
	 * @param string|null $subtype
	 * @return false
	 */
	public function createSynchronization($account_id, $subtype = null)
	{
		$this->error = 'accountRecentlySynchronized (Stripe : lecture directe)';
		return false;
	}

	/**
	 * Oublie la date de reprise ; le compte reste disponible tant que la clé est là
	 *
	 * @param string $account_id
	 * @return bool
	 */
	public function deleteAccount($account_id)
	{
		global $conf;

		dolibarr_del_const($this->db, 'WIWITBANKSYNC_ST_FROM', $conf->entity);
		$this->setReadUntil(0);
		return true;
	}

	/**
	 * Fin de la dernière lecture complète (0 : relire depuis la reprise)
	 *
	 * @param int $ts
	 * @return void
	 */
	public function setReadUntil($ts)
	{
		global $conf;

		if ($ts > 0) {
			dolibarr_set_const($this->db, 'WIWITBANKSYNC_ST_READ_UNTIL', (int) $ts, 'chaine', 0, '', $conf->entity);
		} else {
			dolibarr_del_const($this->db, 'WIWITBANKSYNC_ST_READ_UNTIL', $conf->entity);
		}
		$conf->global->WIWITBANKSYNC_ST_READ_UNTIL = (int) $ts;
	}

	/**
	 * @return string
	 */
	public function getMiddlewareUrl()
	{
		return $this->api_url;
	}

	/**
	 * Aucune source précédente pour Stripe
	 *
	 * @param string $account_id
	 * @return string
	 */
	public function getPontoUntil($account_id)
	{
		return '';
	}

	/*
	 * ------------------------------------------------------------------
	 * Opérations
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string $account_id Identifiant "st-live" ou "st-test"
	 * @return array|false
	 */
	private function getAllTransactions($account_id)
	{
		if (isset(self::$txCache[$account_id])) {
			return self::$txCache[$account_id];
		}
		if (!$this->isConfigured()) {
			return false;
		}
		if ($account_id !== $this->getAccountId()) {
			$this->error = 'Compte Stripe '.$account_id.' inconnu : la clé enregistrée est en mode '.$this->getMode();
			return false;
		}

		// Depuis la reprise (à défaut, tout l'historique), puis depuis la lecture précédente
		// moins un recouvrement
		$now = time();
		$from = getDolGlobalString('WIWITBANKSYNC_ST_FROM');
		$start = $from !== '' ? (int) strtotime($from.' 00:00:00') : 0;
		$readUntil = getDolGlobalInt('WIWITBANKSYNC_ST_READ_UNTIL');
		if ($readUntil > 0 && $readUntil - self::OVERLAP_DAYS * 86400 > $start) {
			$start = $readUntil - self::OVERLAP_DAYS * 86400;
		}

		$raw = $this->fetchBalanceTransactions($start);
		if ($raw === false) {
			return false;
		}
		$this->setReadUntil($now);
		$this->refreshBalance();

		$products = $this->fetchProducts($raw);
		$transactions = self::convertTransactions($raw, $this->getAccountCurrency($account_id), $from, $products, $this->getPayoutIban());

		usort($transactions, function ($a, $b) {
			$cmp = strcmp($b['attributes']['bookingDate'], $a['attributes']['bookingDate']);
			return $cmp !== 0 ? $cmp : strcmp($b['attributes']['time'], $a['attributes']['time']);
		});

		self::$txCache[$account_id] = $transactions;
		return $transactions;
	}

	/**
	 * Mouvements du solde Stripe depuis une date, objet d'origine joint quand la clé le permet
	 *
	 * @param int $start Timestamp de début (0 : tout l'historique)
	 * @return array|false
	 */
	private function fetchBalanceTransactions($start)
	{
		$expand = true;
		$all = array();
		$after = '';
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			$query = array('limit' => self::PAGE_LIMIT);
			if ($start > 0) {
				$query['created'] = array('gte' => (int) $start);
			}
			if ($after !== '') {
				$query['starting_after'] = $after;
			}
			if ($expand) {
				$query['expand'] = array('data.source');
			}
			$data = $this->request('/v1/balance_transactions', $query);
			if ($data === false && $expand && $this->lastHttpCode == 403) {
				// Clé sans « Charges » ou « Payouts » : mouvements sans l'objet d'origine
				$this->warnings[] = 'Charges/Payouts';
				$expand = false;
				$page--;
				continue;
			}
			if ($data === false) {
				return false;
			}
			$list = isset($data['data']) && is_array($data['data']) ? $data['data'] : array();
			foreach ($list as $bt) {
				$all[] = $bt;
			}
			if (empty($data['has_more']) || empty($list)) {
				break;
			}
			$last = end($list);
			$after = isset($last['id']) ? (string) $last['id'] : '';
			if ($after === '') {
				break;
			}
		}
		return $all;
	}

	/**
	 * Produits vendus, lus dans la session Checkout (lien de paiement) de chaque paiement
	 *
	 * @param array $raw Mouvements du solde (objet d'origine joint)
	 * @return array payment_intent => libellé des produits
	 */
	private function fetchProducts($raw)
	{
		$products = array();
		foreach ($raw as $bt) {
			$src = isset($bt['source']) && is_array($bt['source']) ? $bt['source'] : array();
			if (!in_array(isset($bt['type']) ? $bt['type'] : '', array('charge', 'payment'), true) || empty($src['payment_intent']) || !is_string($src['payment_intent'])) {
				continue;
			}
			$pi = $src['payment_intent'];
			if (isset($products[$pi])) {
				continue;
			}
			$data = $this->request('/v1/checkout/sessions', array('payment_intent' => $pi, 'expand' => array('data.line_items')));
			if ($data === false) {
				// Clé sans « Checkout Sessions » : libellés sans le produit, pas d'erreur
				$this->warnings[] = 'Checkout Sessions';
				$this->error = '';
				break;
			}
			$names = array();
			foreach (isset($data['data']) ? $data['data'] : array() as $session) {
				foreach (isset($session['line_items']['data']) ? $session['line_items']['data'] : array() as $item) {
					if (!empty($item['description'])) {
						$names[] = (!empty($item['quantity']) && (int) $item['quantity'] > 1 ? ((int) $item['quantity']).' x ' : '').$item['description'];
					}
				}
			}
			$products[$pi] = implode(', ', $names);
		}
		return $products;
	}

	/**
	 * Convertit les mouvements du solde Stripe en opérations du compte (format Ponto)
	 *
	 * @param array  $raw        Mouvements de /v1/balance_transactions (source jointe ou non)
	 * @param string $currency   Devise du compte Dolibarr
	 * @param string $from       AAAA-MM-JJ : opérations antérieures écartées ('' = aucune)
	 * @param array  $products   payment_intent => produits vendus
	 * @param string $payoutIban IBAN du compte qui reçoit les versements ('' = inconnu)
	 * @return array
	 */
	public static function convertTransactions($raw, $currency, $from = '', $products = array(), $payoutIban = '')
	{
		// Paiements d'origine, pour nommer le client d'un remboursement
		$charges = array();
		foreach ($raw as $bt) {
			$src = isset($bt['source']) && is_array($bt['source']) ? $bt['source'] : array();
			if (!empty($src['id']) && isset($src['object']) && $src['object'] === 'charge') {
				$charges[$src['id']] = $src;
			}
		}

		$out = array();
		foreach ($raw as $bt) {
			$id = isset($bt['id']) ? (string) $bt['id'] : '';
			if ($id === '' || !isset($bt['currency']) || strtoupper($bt['currency']) !== strtoupper($currency)) {
				continue;
			}
			$ts = isset($bt['created']) ? (int) $bt['created'] : 0;
			if ($ts <= 0) {
				continue;
			}
			$day = date('Y-m-d', $ts);
			if ($from !== '' && $day < $from) {
				continue;
			}

			$type = isset($bt['type']) ? (string) $bt['type'] : '';
			$amount = self::toUnits(isset($bt['amount']) ? $bt['amount'] : 0, $currency);
			$fee = self::toUnits(isset($bt['fee']) ? $bt['fee'] : 0, $currency);
			$src = isset($bt['source']) && is_array($bt['source']) ? $bt['source'] : array();
			$srcId = !empty($src['id']) ? $src['id'] : (isset($bt['source']) && is_string($bt['source']) ? $bt['source'] : '');
			$btDesc = isset($bt['description']) ? trim((string) $bt['description']) : '';

			$name = '';
			$parts = array();
			$iban = '';
			switch ($type) {
				case 'charge':
				case 'payment':
					$party = self::describeCharge($src);
					$name = $party['name'];
					$pi = !empty($src['payment_intent']) && is_string($src['payment_intent']) ? $src['payment_intent'] : '';
					$product = ($pi !== '' && !empty($products[$pi])) ? $products[$pi] : '';
					$parts = array($product !== '' ? $product : ($party['description'] !== '' ? $party['description'] : $btDesc), $party['email']);
					$label = 'Stripe paiement';
					break;
				case 'refund':
				case 'payment_refund':
					$chargeId = !empty($src['charge']) && is_string($src['charge']) ? $src['charge'] : '';
					if ($chargeId !== '' && isset($charges[$chargeId])) {
						$party = self::describeCharge($charges[$chargeId]);
						$name = $party['name'];
						$parts = array($party['email']);
					}
					$parts[] = $chargeId !== '' ? $chargeId : $btDesc;
					$label = 'Stripe remboursement';
					break;
				case 'payout':
					$name = 'Stripe';
					$iban = $payoutIban;
					$parts = array($srcId);
					$label = 'Stripe virement vers la banque';
					// Daté du jour d'arrivée en banque : le lettrage rapproche les deux côtés
					// du virement à quelques jours près, et l'arrivée suit la création de 2 à 5 jours
					if (!empty($src['arrival_date']) && (int) $src['arrival_date'] > $ts) {
						$ts = (int) $src['arrival_date'];
						$day = date('Y-m-d', $ts);
					}
					break;
				case 'payout_cancel':
				case 'payout_failure':
					$name = 'Stripe';
					$iban = $payoutIban;
					$parts = array($srcId, $btDesc);
					$label = 'Stripe virement annulé';
					break;
				case 'stripe_fee':
				case 'stripe_fx_fee':
				case 'tax_fee':
				case 'application_fee':
					$name = 'Stripe';
					$parts = array($btDesc, $id);
					$label = 'Frais Stripe';
					break;
				case 'adjustment':
					$parts = array($btDesc, $srcId);
					$label = 'Stripe ajustement';
					break;
				default:
					$parts = array($btDesc, $srcId);
					$label = 'Stripe '.str_replace('_', ' ', $type);
			}

			$parts = array_values(array_filter(array_map('trim', $parts), 'strlen'));
			$remittance = implode(' ', $parts);
			// « Stripe » en contrepartie est déjà dit par le type de mouvement
			$shownName = ($name === 'Stripe') ? '' : $name;
			$description = implode(' | ', array_filter(array($label, $shownName, $remittance), 'strlen'));
			// Les règles s'appliquent au libellé : il commence toujours par le type de mouvement
			$text = implode(' ', array_filter(array($label, $shownName, $remittance), 'strlen'));

			if (abs($amount) >= 0.005) {
				$out[] = self::makeTransaction($id, $amount, $currency, $day, $ts, $description, $text, $name, $iban, $srcId !== '' ? $srcId : $id);
			}
			if (abs($fee) >= 0.005) {
				$feeLabel = 'Frais Stripe '.$id.($shownName !== '' ? ' '.$shownName : '');
				$out[] = self::makeTransaction($id.self::FEE_SUFFIX, -$fee, $currency, $day, $ts, $feeLabel, $feeLabel, 'Stripe', '', $id);
			}
		}
		return $out;
	}

	/**
	 * Montant Stripe (plus petite unité de la devise) en unités
	 *
	 * @param int|float $value
	 * @param string    $currency
	 * @return float
	 */
	public static function toUnits($value, $currency)
	{
		$zero = in_array(strtoupper($currency), explode(',', self::ZERO_DECIMAL), true);
		return round(((float) $value) / ($zero ? 1 : 100), 2);
	}

	/**
	 * @return array
	 */
	private static function makeTransaction($id, $amount, $currency, $day, $ts, $description, $remittance, $name, $iban, $reference)
	{
		return array(
			'id' => self::ID_PREFIX.$id,
			'type' => 'transaction',
			'attributes' => array(
				'amount' => $amount,
				'currency' => strtoupper($currency),
				'bookingDate' => $day,
				'valueDate' => $day,
				'executionDate' => $day,
				'time' => date('H:i:s', $ts),
				'remittanceInformation' => dol_trunc($remittance, 250, 'right', 'UTF-8', 1),
				'remittanceInformationType' => 'unstructured',
				'description' => dol_trunc($description, 250, 'right', 'UTF-8', 1),
				'counterpartName' => dol_trunc($name, 120, 'right', 'UTF-8', 1),
				'counterpartAccountReference' => $iban,
				'internalReference' => $reference,
			),
		);
	}

	/**
	 * Client, e-mail et objet d'un paiement Stripe (objet Charge)
	 *
	 * @param array $charge
	 * @return array name, email, description
	 */
	private static function describeCharge($charge)
	{
		$billing = isset($charge['billing_details']) && is_array($charge['billing_details']) ? $charge['billing_details'] : array();
		$name = !empty($billing['name']) ? $billing['name'] : '';
		$email = !empty($billing['email']) ? $billing['email'] : (!empty($charge['receipt_email']) ? $charge['receipt_email'] : '');
		if ($name === '' && $email !== '') {
			$name = $email;
			$email = '';
		}
		$description = !empty($charge['description']) ? $charge['description'] : '';
		return array(
			'name' => trim(preg_replace('/\s+/', ' ', (string) $name)),
			'email' => trim((string) $email),
			'description' => trim(preg_replace('/\s+/', ' ', (string) $description)),
		);
	}

	/**
	 * Devise du compte Dolibarr lié (à défaut, devise de la société)
	 *
	 * @param string $account_id
	 * @return string
	 */
	private function getAccountCurrency($account_id)
	{
		global $conf;

		$sql = "SELECT ba.currency_code FROM ".MAIN_DB_PREFIX."bank_account as ba";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON bae.fk_object = ba.rowid";
		$sql .= " WHERE bae.wiwit_ponto_account_id = '".$this->db->escape($account_id)."'";
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		return ($obj && !empty($obj->currency_code)) ? $obj->currency_code : $conf->currency;
	}

	/**
	 * Compte Dolibarr qui reçoit les versements Stripe : celui choisi dans l'onglet Stripe,
	 * à défaut le seul compte bancaire synchronisé par Enable Banking qui ait un IBAN
	 *
	 * @param DoliDB $db
	 * @return int rowid ou 0
	 */
	public static function payoutAccountId($db)
	{
		$chosen = getDolGlobalInt('WIWITBANKSYNC_ST_PAYOUT_ACCOUNT');
		if ($chosen > 0) {
			return $chosen;
		}
		$sql = "SELECT ba.rowid FROM ".MAIN_DB_PREFIX."bank_account as ba";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON bae.fk_object = ba.rowid";
		$sql .= " WHERE ba.clos = 0 AND ba.entity IN (".getEntity('bank_account').")";
		$sql .= " AND bae.wiwit_ponto_account_id LIKE 'eb-%' AND ba.iban_prefix IS NOT NULL AND ba.iban_prefix <> ''";
		$resql = $db->query($sql);
		if ($resql && $db->num_rows($resql) == 1) {
			$obj = $db->fetch_object($resql);
			return (int) $obj->rowid;
		}
		return 0;
	}

	/**
	 * @return string IBAN du compte qui reçoit les versements, sans espaces ('' = inconnu)
	 */
	private function getPayoutIban()
	{
		$id = self::payoutAccountId($this->db);
		if ($id <= 0) {
			return '';
		}
		$resql = $this->db->query("SELECT iban_prefix FROM ".MAIN_DB_PREFIX."bank_account WHERE rowid = ".((int) $id));
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		return $obj ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $obj->iban_prefix)) : '';
	}

	/*
	 * ------------------------------------------------------------------
	 * Solde
	 * ------------------------------------------------------------------
	 */

	/**
	 * Mémorise le solde Stripe (disponible + en attente) dans la devise de la société
	 *
	 * @return bool false si la lecture a échoué
	 */
	private function refreshBalance()
	{
		global $conf;

		$data = $this->request('/v1/balance');
		if ($data === false) {
			return false;
		}
		$total = 0;
		$found = false;
		foreach (array('available', 'pending') as $bucket) {
			foreach (isset($data[$bucket]) && is_array($data[$bucket]) ? $data[$bucket] : array() as $b) {
				if (isset($b['currency']) && strtoupper($b['currency']) === strtoupper($conf->currency)) {
					$total += self::toUnits(isset($b['amount']) ? $b['amount'] : 0, $conf->currency);
					$found = true;
				}
			}
		}
		$value = $found ? price2num($total) : '0';
		dolibarr_set_const($this->db, 'WIWITBANKSYNC_ST_BALANCE', $value, 'chaine', 0, '', $conf->entity);
		dolibarr_set_const($this->db, 'WIWITBANKSYNC_ST_BALANCE_DATE', dol_now(), 'chaine', 0, '', $conf->entity);
		$conf->global->WIWITBANKSYNC_ST_BALANCE = $value;
		$conf->global->WIWITBANKSYNC_ST_BALANCE_DATE = dol_now();
		return true;
	}

	/**
	 * @return array Compte au format Ponto
	 */
	private function toPontoAccount()
	{
		global $conf;

		$balance = getDolGlobalString('WIWITBANKSYNC_ST_BALANCE');
		$balanceDate = getDolGlobalInt('WIWITBANKSYNC_ST_BALANCE_DATE');
		return array(
			'id' => $this->getAccountId(),
			'type' => 'account',
			'attributes' => array(
				'reference' => 'Stripe ('.$this->getMode().')',
				'referenceType' => 'stripe',
				'description' => 'Stripe',
				'holderName' => '',
				'currency' => $conf->currency,
				'currentBalance' => $balance !== '' ? (float) $balance : 0,
				'availableBalance' => $balance !== '' ? (float) $balance : 0,
				'currentBalanceReferenceDate' => $balanceDate ? dol_print_date($balanceDate, 'dayhourrfc', 'gmt') : '',
				'authorizationExpirationExpectedAt' => '',
			),
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string $path
	 * @param array  $query
	 * @return array|false
	 */
	private function request($path, $query = array())
	{
		$this->lastHttpCode = 0;
		if (!$this->isConfigured()) {
			return false;
		}
		$url = $this->api_url.$path.(empty($query) ? '' : '?'.http_build_query($query, '', '&'));
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER => array(
				'Accept: application/json',
				'Authorization: Bearer '.$this->api_key,
				'Stripe-Version: '.self::API_VERSION,
			),
		));
		$response = curl_exec($ch);
		$httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);
		$this->lastHttpCode = $httpCode;

		if ($response === false) {
			$this->error = 'Stripe : erreur réseau '.$curlError;
			return false;
		}
		$data = json_decode($response, true);
		if ($httpCode < 200 || $httpCode >= 300) {
			$detail = (is_array($data) && !empty($data['error']['message'])) ? $data['error']['message'] : '';
			// Le message de Stripe cite le début de la clé : on le masque
			$detail = preg_replace('/\b(rk|sk)_(live|test)_[A-Za-z0-9*]+/', '$1_$2_…', $detail);
			$this->error = 'Stripe HTTP '.$httpCode.($detail !== '' ? ' : '.$detail : '');
			dol_syslog(__METHOD__.' '.$path.' -> '.$this->error, LOG_WARNING);
			return false;
		}
		return is_array($data) ? $data : array();
	}
}
