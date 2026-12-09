<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/paypalbankapi.class.php
 * \ingroup    wiwitbanksync
 * \brief      Client PayPal du module (API REST Transaction Search)
 *
 * Même interface qu'EnableBankingAPI (format Ponto) : le compte PayPal passe par le même
 * lettrage, les mêmes règles et le même délettrage que les comptes bancaires.
 *
 * Opérations produites, dans la devise du compte Dolibarr lié uniquement :
 * - le montant brut de chaque transaction ;
 * - ses frais PayPal en opération séparée (« Frais PayPal … »), à lettrer par une règle ;
 * - pour un paiement dans une autre devise, la seule jambe de conversion dans la devise du
 *   compte, libellée avec le tiers et l'objet du paiement d'origine. Les jambes en devise
 *   étrangère ne touchent pas le solde suivi et ne sont pas importées.
 *
 * Identifiants : compte "pp-<numéro de compte PayPal>", opération "pp-<id transaction>"
 * (et "pp-<id>-F" pour les frais). La classe s'appelle PaypalBankApi : le module PayPal Sync
 * déclare déjà PaypalApi et PHP ne distingue pas la casse des noms de classes.
 */

// dolibarr_set_const / dolibarr_del_const (marqueur de lecture, numéro de compte, solde) :
// seules les pages d'administration chargent cette bibliothèque, pas accounts.php ni la cron
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

class PaypalBankApi
{
	/** Préfixe des identifiants de comptes et d'opérations */
	const ID_PREFIX = 'pp-';

	/** Suffixe de l'opération « frais » d'une transaction */
	const FEE_SUFFIX = '-F';

	/** Première lecture sans date de reprise */
	const WINDOW_DAYS = 90;

	/** Recouvrement avec la lecture précédente (les doublons sont écartés par l'identifiant) */
	const OVERLAP_DAYS = 30;

	/** Historique maximal de l'API */
	const MAX_HISTORY_DAYS = 1095;

	/** L'API refuse les recherches de plus de 31 jours */
	const MAX_RANGE_DAYS = 31;

	/** Délai d'indexation des transactions chez PayPal */
	const INDEX_DELAY = 10800;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var array */
	public $errors = array();

	/** @var string */
	private $api_url;

	/** @var string */
	private $client_id;

	/** @var string */
	private $client_secret;

	/** @var string */
	private $access_token = '';

	/** @var int */
	private $token_expires = 0;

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
		$default = getDolGlobalInt('WIWITBANKSYNC_PP_SANDBOX') ? 'https://api-m.sandbox.paypal.com' : 'https://api-m.paypal.com';
		$this->api_url = rtrim(getDolGlobalString('WIWITBANKSYNC_PP_API_URL', $default), '/');
		$this->client_id = getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_ID');
		$this->client_secret = self::decryptSecret(getDolGlobalString('WIWITBANKSYNC_PP_CLIENT_SECRET'));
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
		if (empty($this->client_id) || empty($this->client_secret)) {
			$this->error = 'Identifiants API PayPal non configurés';
			return false;
		}
		return true;
	}

	/**
	 * Vérifie les identifiants et mémorise le numéro de compte PayPal
	 *
	 * @return array success, message, data
	 */
	public function testConnection()
	{
		$number = $this->discoverAccountNumber();
		if ($number === false) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}
		$this->refreshBalance();
		return array(
			'success' => true,
			'message' => 'Connection successful!',
			'data' => array('mode' => $this->getMode(), 'organization' => 'PayPal '.$number, 'accounts_count' => 1),
		);
	}

	/**
	 * Le compte PayPal, au format Ponto. Aucun appel si le numéro de compte est déjà connu.
	 *
	 * @return array|false
	 */
	public function getAccounts()
	{
		if (!$this->isConfigured()) {
			return false;
		}
		$number = getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT');
		if ($number === '') {
			$number = $this->discoverAccountNumber();
			if ($number === false) {
				return false;
			}
		}
		return array($this->toPontoAccount($number));
	}

	/**
	 * @param string $account_id Identifiant "pp-<numéro>"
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
	 * @param string $account_id Identifiant "pp-<numéro>"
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
	 * Pas de synchronisation à déclencher chez PayPal (voir EnableBankingAPI)
	 *
	 * @param string      $account_id
	 * @param string|null $subtype
	 * @return false
	 */
	public function createSynchronization($account_id, $subtype = null)
	{
		$this->error = 'accountRecentlySynchronized (PayPal : lecture directe)';
		return false;
	}

	/**
	 * Oublie la date de reprise ; le compte reste disponible tant que les identifiants sont là
	 *
	 * @param string $account_id
	 * @return bool
	 */
	public function deleteAccount($account_id)
	{
		global $conf;

		dolibarr_del_const($this->db, 'WIWITBANKSYNC_PP_FROM', $conf->entity);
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
			dolibarr_set_const($this->db, 'WIWITBANKSYNC_PP_READ_UNTIL', (int) $ts, 'chaine', 0, '', $conf->entity);
		} else {
			dolibarr_del_const($this->db, 'WIWITBANKSYNC_PP_READ_UNTIL', $conf->entity);
		}
		$conf->global->WIWITBANKSYNC_PP_READ_UNTIL = (int) $ts;
	}

	/**
	 * @return string
	 */
	public function getMode()
	{
		return strpos($this->api_url, 'sandbox') !== false ? 'sandbox' : 'live';
	}

	/**
	 * @return string
	 */
	public function getMiddlewareUrl()
	{
		return $this->api_url;
	}

	/**
	 * Dernier jour importé par la source précédente (Ponto ou PayPal Sync) : la lecture
	 * reprend à ce jour (voir PontoSync::isAlreadyImportedByPonto()).
	 *
	 * @param string $account_id
	 * @return string AAAA-MM-JJ ou ''
	 */
	public function getPontoUntil($account_id)
	{
		return getDolGlobalString('WIWITBANKSYNC_PP_FROM');
	}

	/*
	 * ------------------------------------------------------------------
	 * Opérations
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string $account_id Identifiant "pp-<numéro>"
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
		$number = getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT');
		if ($number === '' || $account_id !== self::ID_PREFIX.$number) {
			$this->error = 'Compte PayPal '.$account_id.' inconnu : vérifier les identifiants dans l\'onglet PayPal';
			return false;
		}

		// Depuis la reprise (même ancienne : rien n'est entré depuis la source précédente),
		// puis depuis la lecture précédente moins un recouvrement
		$end = time() - self::INDEX_DELAY;
		$from = getDolGlobalString('WIWITBANKSYNC_PP_FROM');
		$start = $from !== '' ? strtotime($from.' 00:00:00') : $end - self::WINDOW_DAYS * 86400;
		$readUntil = getDolGlobalInt('WIWITBANKSYNC_PP_READ_UNTIL');
		if ($readUntil > 0 && $readUntil - self::OVERLAP_DAYS * 86400 > $start) {
			$start = $readUntil - self::OVERLAP_DAYS * 86400;
		}
		$start = max($start, $end - self::MAX_HISTORY_DAYS * 86400);
		$raw = array();
		if ($start < $end) {
			$raw = $this->fetchTransactions($start, $end);
			if ($raw === false) {
				return false;
			}
			$this->setReadUntil($end);
		}
		$this->refreshBalance();

		$transactions = self::convertTransactions($raw, $this->getAccountCurrency($account_id), $from, $this->alreadySyncedByPaypalSync());

		usort($transactions, function ($a, $b) {
			$cmp = strcmp($b['attributes']['bookingDate'], $a['attributes']['bookingDate']);
			return $cmp !== 0 ? $cmp : strcmp($b['attributes']['time'], $a['attributes']['time']);
		});

		self::$txCache[$account_id] = $transactions;
		return $transactions;
	}

	/**
	 * Transactions PayPal brutes, par tranches de 31 jours
	 *
	 * @param int $start Timestamp de début
	 * @param int $end   Timestamp de fin
	 * @return array|false
	 */
	private function fetchTransactions($start, $end)
	{
		$all = array();
		for ($chunkStart = $start; $chunkStart < $end; $chunkStart += self::MAX_RANGE_DAYS * 86400) {
			$chunkEnd = min($end, $chunkStart + self::MAX_RANGE_DAYS * 86400 - 1);
			for ($page = 1; $page <= 50; $page++) {
				$data = $this->request('/v1/reporting/transactions', array(
					'start_date' => gmdate('Y-m-d\TH:i:s\Z', $chunkStart),
					'end_date' => gmdate('Y-m-d\TH:i:s\Z', $chunkEnd),
					'fields' => 'transaction_info,payer_info,cart_info',
					'page_size' => 500,
					'page' => $page,
				));
				if ($data === false) {
					// Période pas encore indexée par PayPal : rien à lire
					if (stripos($this->error, 'not available') !== false) {
						$this->error = '';
						break;
					}
					return false;
				}
				foreach (isset($data['transaction_details']) ? $data['transaction_details'] : array() as $tx) {
					$all[] = $tx;
				}
				if (!empty($data['account_number']) && getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT') === '') {
					$this->saveAccountNumber($data['account_number']);
				}
				if ($page >= (isset($data['total_pages']) ? (int) $data['total_pages'] : 1)) {
					break;
				}
			}
		}
		return $all;
	}

	/**
	 * Convertit les transactions PayPal en opérations du compte (format Ponto)
	 *
	 * @param array  $raw          Transactions de l'API Transaction Search
	 * @param string $currency     Devise du compte Dolibarr
	 * @param string $from         AAAA-MM-JJ : opérations antérieures écartées ('' = aucune)
	 * @param array  $alreadySynced Identifiants PayPal déjà passés en banque par PayPal Sync
	 * @return array
	 */
	public static function convertTransactions($raw, $currency, $from = '', $alreadySynced = array())
	{
		$byId = array();
		foreach ($raw as $tx) {
			if (!empty($tx['transaction_info']['transaction_id'])) {
				$byId[$tx['transaction_info']['transaction_id']] = $tx;
			}
		}

		$out = array();
		foreach ($raw as $tx) {
			$info = isset($tx['transaction_info']) ? $tx['transaction_info'] : array();
			$id = isset($info['transaction_id']) ? $info['transaction_id'] : '';
			if ($id === '' || (isset($info['transaction_status']) && $info['transaction_status'] !== 'S')) {
				continue;
			}
			if (isset($alreadySynced[$id])) {
				continue;
			}
			if (!isset($info['transaction_amount']['currency_code']) || $info['transaction_amount']['currency_code'] !== $currency) {
				continue;
			}
			$amount = round((float) $info['transaction_amount']['value'], 2);
			$fee = isset($info['fee_amount']['value']) ? round((float) $info['fee_amount']['value'], 2) : 0.0;
			$ts = !empty($info['transaction_initiation_date']) ? strtotime($info['transaction_initiation_date']) : false;
			if ($ts === false) {
				continue;
			}
			$day = date('Y-m-d', $ts);
			if ($from !== '' && $day < $from) {
				continue;
			}

			$code = isset($info['transaction_event_code']) ? $info['transaction_event_code'] : '';
			$party = self::describeParty($tx);

			// Jambe de conversion : tiers et objet du paiement d'origine
			$origin = null;
			if (strpos($code, 'T02') === 0 && !empty($info['paypal_reference_id']) && isset($byId[$info['paypal_reference_id']])) {
				$origin = $byId[$info['paypal_reference_id']];
				$party = self::describeParty($origin);
			}

			$parts = array();
			if ($party['invoice'] !== '') {
				$parts[] = $party['invoice'];
			}
			if ($party['subject'] !== '') {
				$parts[] = $party['subject'];
			}
			if ($origin) {
				$oa = $origin['transaction_info']['transaction_amount'];
				$parts[] = number_format(abs((float) $oa['value']), 2, '.', '').' '.$oa['currency_code'];
			}
			$type = self::eventLabel($code);
			$remittance = implode(' ', $parts);
			$description = implode(' | ', array_filter(array('PayPal '.$type, $party['name'], $remittance)));

			if (abs($amount) >= 0.005) {
				$out[] = self::makeTransaction($id, $amount, $currency, $day, $ts, $description, $remittance !== '' ? $remittance : $description, $party['name'], $id);
			}
			if (abs($fee) >= 0.005) {
				$feeLabel = 'Frais PayPal '.$id.($party['name'] !== '' ? ' '.$party['name'] : '');
				$out[] = self::makeTransaction($id.self::FEE_SUFFIX, $fee, $currency, $day, $ts, $feeLabel, $feeLabel, 'PayPal', $id);
			}
		}
		return $out;
	}

	/**
	 * @return array
	 */
	private static function makeTransaction($id, $amount, $currency, $day, $ts, $description, $remittance, $name, $reference)
	{
		return array(
			'id' => self::ID_PREFIX.$id,
			'type' => 'transaction',
			'attributes' => array(
				'amount' => $amount,
				'currency' => $currency,
				'bookingDate' => $day,
				'valueDate' => $day,
				'executionDate' => $day,
				'time' => date('H:i:s', $ts),
				'remittanceInformation' => dol_trunc($remittance, 250, 'right', 'UTF-8', 1),
				'remittanceInformationType' => 'unstructured',
				'description' => dol_trunc($description, 250, 'right', 'UTF-8', 1),
				'counterpartName' => dol_trunc($name, 120, 'right', 'UTF-8', 1),
				'counterpartAccountReference' => '',
				'internalReference' => $reference,
			),
		);
	}

	/**
	 * Tiers, objet et référence de facture d'une transaction PayPal
	 *
	 * @param array $tx
	 * @return array name, subject, invoice
	 */
	private static function describeParty($tx)
	{
		$info = isset($tx['transaction_info']) ? $tx['transaction_info'] : array();
		$payer = isset($tx['payer_info']) ? $tx['payer_info'] : array();

		$name = '';
		if (!empty($payer['payer_name']['alternate_full_name'])) {
			$name = $payer['payer_name']['alternate_full_name'];
		} elseif (!empty($payer['payer_name'])) {
			$name = trim((isset($payer['payer_name']['given_name']) ? $payer['payer_name']['given_name'] : '').' '.(isset($payer['payer_name']['surname']) ? $payer['payer_name']['surname'] : ''));
		}
		if ($name === '' && !empty($payer['email_address'])) {
			$name = $payer['email_address'];
		}

		$subject = '';
		foreach (array('transaction_subject', 'transaction_note') as $field) {
			if (!empty($info[$field])) {
				$subject = $info[$field];
				break;
			}
		}
		if ($subject === '' && !empty($tx['cart_info']['item_details'])) {
			$items = array();
			foreach ($tx['cart_info']['item_details'] as $item) {
				if (!empty($item['item_name'])) {
					$items[] = $item['item_name'];
				}
			}
			$subject = implode(', ', $items);
		}

		return array(
			'name' => trim(preg_replace('/\s+/', ' ', $name)),
			'subject' => trim(preg_replace('/\s+/', ' ', $subject)),
			'invoice' => !empty($info['invoice_id']) ? trim($info['invoice_id']) : '',
		);
	}

	/**
	 * @param string $code Code d'événement PayPal (T0006…)
	 * @return string
	 */
	public static function eventLabel($code)
	{
		$labels = array(
			'T00' => 'paiement',
			'T01' => 'frais',
			'T02' => 'conversion de devise',
			'T03' => 'approvisionnement bancaire',
			'T04' => 'virement vers la banque',
			'T05' => 'carte de débit',
			'T06' => 'approvisionnement par carte',
			'T07' => 'approvisionnement par carte',
			'T11' => 'remboursement',
			'T12' => 'ajustement',
			'T14' => 'litige',
			'T15' => 'blocage',
			'T21' => 'réserve',
			'T22' => 'transfert',
		);
		$prefix = substr((string) $code, 0, 3);
		return isset($labels[$prefix]) ? $labels[$prefix] : 'opération '.$code;
	}

	/**
	 * Identifiants PayPal déjà passés en banque par le module PayPal Sync
	 *
	 * @return array id => true
	 */
	private function alreadySyncedByPaypalSync()
	{
		$ids = array();
		$resql = $this->db->query("SHOW TABLES LIKE '".$this->db->escape(MAIN_DB_PREFIX."paypalsync_log")."'");
		if (!$resql || $this->db->num_rows($resql) == 0) {
			return $ids;
		}
		$resql = $this->db->query("SELECT paypal_transaction_id FROM ".MAIN_DB_PREFIX."paypalsync_log");
		while ($resql && ($obj = $this->db->fetch_object($resql))) {
			$ids[$obj->paypal_transaction_id] = true;
		}
		return $ids;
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

	/*
	 * ------------------------------------------------------------------
	 * Compte et solde
	 * ------------------------------------------------------------------
	 */

	/**
	 * @return string|false Numéro de compte PayPal (mémorisé)
	 */
	private function discoverAccountNumber()
	{
		if (!$this->isConfigured()) {
			return false;
		}
		// Le numéro de compte n'est renvoyé qu'avec une recherche : une journée suffit
		$end = time() - self::INDEX_DELAY;
		$data = $this->request('/v1/reporting/transactions', array(
			'start_date' => gmdate('Y-m-d\TH:i:s\Z', $end - 86400),
			'end_date' => gmdate('Y-m-d\TH:i:s\Z', $end),
			'page_size' => 1,
		));
		if ($data === false) {
			return false;
		}
		if (empty($data['account_number'])) {
			$this->error = 'PayPal n\'a pas renvoyé de numéro de compte';
			return false;
		}
		$this->saveAccountNumber($data['account_number']);
		return $data['account_number'];
	}

	/**
	 * @param string $number
	 * @return void
	 */
	private function saveAccountNumber($number)
	{
		global $conf;

		$number = preg_replace('/[^A-Za-z0-9]/', '', (string) $number);
		dolibarr_set_const($this->db, 'WIWITBANKSYNC_PP_ACCOUNT', $number, 'chaine', 0, '', $conf->entity);
		$conf->global->WIWITBANKSYNC_PP_ACCOUNT = $number;
	}

	/**
	 * Mémorise le solde PayPal dans la devise de la société (informatif ; l'API des soldes
	 * demande une autorisation que toutes les applications n'ont pas)
	 *
	 * @return void
	 */
	private function refreshBalance()
	{
		global $conf;

		$error = $this->error;
		$data = $this->request('/v1/reporting/balances', array('currency_code' => $conf->currency));
		$this->error = $error;
		if (empty($data['balances'])) {
			return;
		}
		foreach ($data['balances'] as $b) {
			if (isset($b['currency']) && $b['currency'] === $conf->currency && isset($b['total_balance']['value'])) {
				dolibarr_set_const($this->db, 'WIWITBANKSYNC_PP_BALANCE', price2num($b['total_balance']['value']), 'chaine', 0, '', $conf->entity);
				dolibarr_set_const($this->db, 'WIWITBANKSYNC_PP_BALANCE_DATE', dol_now(), 'chaine', 0, '', $conf->entity);
				$conf->global->WIWITBANKSYNC_PP_BALANCE = price2num($b['total_balance']['value']);
				$conf->global->WIWITBANKSYNC_PP_BALANCE_DATE = dol_now();
				return;
			}
		}
	}

	/**
	 * @param string $number
	 * @return array Compte au format Ponto
	 */
	private function toPontoAccount($number)
	{
		global $conf;

		$balance = getDolGlobalString('WIWITBANKSYNC_PP_BALANCE');
		$balanceDate = getDolGlobalInt('WIWITBANKSYNC_PP_BALANCE_DATE');
		return array(
			'id' => self::ID_PREFIX.$number,
			'type' => 'account',
			'attributes' => array(
				'reference' => 'PayPal '.$number,
				'referenceType' => 'paypal',
				'description' => 'PayPal',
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
	 * @return bool
	 */
	private function authenticate()
	{
		if ($this->access_token !== '' && time() < $this->token_expires) {
			return true;
		}
		if (!$this->isConfigured()) {
			return false;
		}
		$ch = curl_init($this->api_url.'/v1/oauth2/token');
		curl_setopt_array($ch, array(
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array('Accept: application/json'),
			CURLOPT_USERPWD => $this->client_id.':'.$this->client_secret,
		));
		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		$data = is_string($response) ? json_decode($response, true) : null;
		if ($response === false || $httpCode != 200 || empty($data['access_token'])) {
			$detail = $response === false ? $curlError : (isset($data['error_description']) ? $data['error_description'] : dol_trunc((string) $response, 200));
			$this->error = 'PayPal : authentification refusée (HTTP '.$httpCode.') '.$detail;
			return false;
		}
		$this->access_token = $data['access_token'];
		$this->token_expires = time() + (isset($data['expires_in']) ? (int) $data['expires_in'] : 3600) - 60;
		return true;
	}

	/**
	 * @param string $path
	 * @param array  $query
	 * @return array|false
	 */
	private function request($path, $query = array())
	{
		if (!$this->authenticate()) {
			return false;
		}
		// PayPal veut des virgules non encodées dans « fields »
		$url = $this->api_url.$path.(empty($query) ? '' : '?'.str_replace('%2C', ',', http_build_query($query)));
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_CONNECTTIMEOUT => 15,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER => array('Accept: application/json', 'Authorization: Bearer '.$this->access_token),
		));
		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($response === false) {
			$this->error = 'PayPal : erreur réseau '.$curlError;
			return false;
		}
		$data = json_decode($response, true);
		if ($httpCode < 200 || $httpCode >= 300) {
			$detail = '';
			if (is_array($data)) {
				$detail = isset($data['message']) ? $data['message'] : (isset($data['error_description']) ? $data['error_description'] : '');
				if (!empty($data['details'][0]['issue'])) {
					$detail .= ' ('.$data['details'][0]['issue'].')';
				}
			}
			$this->error = 'PayPal HTTP '.$httpCode.($detail !== '' ? ' : '.$detail : '');
			dol_syslog(__METHOD__.' '.$path.' -> '.$httpCode.' '.dol_trunc($response, 500), LOG_WARNING);
			return false;
		}
		return is_array($data) ? $data : array();
	}
}
