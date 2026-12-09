<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/enablebankingapi.class.php
 * \ingroup    wiwitbanksync
 * \brief      Client Enable Banking (DSP2) du module
 *
 * PontoSync et les écrans du module attendent l'interface historique du module (conçu pour
 * Ponto) : comptes et opérations au format JSON:API de Ponto, pagination par curseur.
 * Cette classe la reproduit au-dessus d'Enable Banking : le lettrage, les règles et les
 * virements internes n'ont pas eu à changer.
 *
 * Authentification : JWT RS256 signé avec la clé privée de l'application Enable Banking.
 * La clé est lue dans un fichier hors du dossier web (WIWITBANKSYNC_EB_KEY_PATH), jamais en base.
 *
 * Identifiants :
 * - compte : "eb-<IBAN>" (stable, l'identifiant Enable Banking change à chaque consentement)
 * - opération : "eb-<sha1>" calculé sur IBAN, date comptable, montant, libellé et rang
 *   des opérations identiques le même jour (toutes les banques ne fournissent pas
 *   d'identifiant stable). Les journées sont toujours relues entières.
 */

class EnableBankingAPI
{
	/** Préfixe des identifiants de comptes et d'opérations */
	const ID_PREFIX = 'eb-';

	/** Historique maximal accepté par les banques françaises après la première heure du consentement */
	const MAX_HISTORY_DAYS = 89;

	/** Durée du consentement demandée (les banques acceptent 180 jours ; marge d'un jour) */
	const CONSENT_DAYS = 179;

	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var array */
	public $errors = array();

	/** @var string */
	private $api_url;

	/** @var string */
	private $app_id;

	/** @var string */
	private $key_path;

	/**
	 * En-têtes PSU : présents quand l'utilisateur déclenche lui-même la consultation.
	 * La banque la traite alors comme « en ligne » et ne la décompte pas de la limite
	 * de 4 consultations en arrière-plan par jour. Vides pour les travaux planifiés.
	 * @var array
	 */
	private $psu_headers = array();

	/** @var array Opérations déjà lues pendant la requête, par compte (une seule lecture banque par synchro) */
	private static $txCache = array();

	/** @var bool */
	private static $tableChecked = false;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $user;

		$this->db = $db;
		$this->api_url = rtrim(getDolGlobalString('WIWITBANKSYNC_EB_API_URL', 'https://api.enablebanking.com'), '/');
		$this->app_id = getDolGlobalString('WIWITBANKSYNC_EB_APP_ID');
		$this->key_path = getDolGlobalString('WIWITBANKSYNC_EB_KEY_PATH');

		if (PHP_SAPI !== 'cli' && !defined('NOLOGIN') && !empty($_SERVER['REMOTE_ADDR']) && is_object($user) && $user->id > 0) {
			$this->setPsuFromCurrentRequest();
		}

		$this->ensureTable();
	}

	/**
	 * Crée la table des comptes si le module n'a pas été réactivé depuis son ajout
	 *
	 * @return void
	 */
	private function ensureTable()
	{
		if (self::$tableChecked) {
			return;
		}
		self::$tableChecked = true;

		$resql = $this->db->query("SHOW TABLES LIKE '".$this->db->escape(MAIN_DB_PREFIX."wiwitbanksync_ebaccount")."'");
		if ($resql && $this->db->num_rows($resql) > 0) {
			return;
		}
		$sqlFile = dol_buildpath('/wiwitbanksync/sql/llx_wiwitbanksync_ebaccount.sql', 0);
		$keyFile = dol_buildpath('/wiwitbanksync/sql/llx_wiwitbanksync_ebaccount.key.sql', 0);
		foreach (array($sqlFile, $keyFile) as $file) {
			$sql = @file_get_contents($file);
			if ($sql === false) {
				continue;
			}
			$sql = preg_replace('/^--.*$/m', '', $sql);
			$sql = trim(str_replace('llx_', MAIN_DB_PREFIX, $sql), " \n\r\t;");
			if (!$this->db->query($sql)) {
				dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_ERR);
			}
		}
	}

	/**
	 * Déclare que la consultation est faite par l'utilisateur connecté (requête web en cours)
	 *
	 * @return void
	 */
	public function setPsuFromCurrentRequest()
	{
		$map = array(
			'Psu-Ip-Address' => getUserRemoteIP(),
			'Psu-User-Agent' => isset($_SERVER['HTTP_USER_AGENT']) ? $_SERVER['HTTP_USER_AGENT'] : '',
			'Psu-Referer' => isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '',
			'Psu-Accept' => isset($_SERVER['HTTP_ACCEPT']) ? $_SERVER['HTTP_ACCEPT'] : '',
			'Psu-Accept-Charset' => isset($_SERVER['HTTP_ACCEPT_CHARSET']) ? $_SERVER['HTTP_ACCEPT_CHARSET'] : '',
			'Psu-Accept-Encoding' => isset($_SERVER['HTTP_ACCEPT_ENCODING']) ? $_SERVER['HTTP_ACCEPT_ENCODING'] : '',
			'Psu-Accept-Language' => isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '',
		);
		$this->psu_headers = array();
		foreach ($map as $name => $value) {
			$value = trim(str_replace(array("\r", "\n"), ' ', (string) $value));
			if ($value !== '') {
				$this->psu_headers[] = $name.': '.$value;
			}
		}
	}

	/*
	 * ------------------------------------------------------------------
	 * Interface historique du module (format Ponto)
	 * ------------------------------------------------------------------
	 */

	/**
	 * Check if credentials are configured
	 *
	 * @return bool
	 */
	public function isConfigured()
	{
		if (empty($this->app_id)) {
			$this->error = 'Identifiant d\'application Enable Banking non configuré';
			return false;
		}
		if (empty($this->key_path) || !is_readable($this->key_path)) {
			$this->error = 'Clé privée Enable Banking introuvable ou illisible';
			return false;
		}
		return true;
	}

	/**
	 * Test connection
	 *
	 * @return array success, message, data
	 */
	public function testConnection()
	{
		if (!$this->isConfigured()) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}
		$app = $this->getApplication();
		if ($app === false) {
			return array('success' => false, 'message' => $this->error, 'data' => array());
		}
		return array(
			'success' => true,
			'message' => 'Connection successful!',
			'data' => array(
				'mode' => $this->getMode(),
				'organization' => isset($app['name']) ? $app['name'] : '',
				'accounts_count' => count($this->getStoredAccounts()),
			),
		);
	}

	/**
	 * @return array|false Application Enable Banking (nom, environnement, URL de retour)
	 */
	public function getMe()
	{
		return $this->getApplication();
	}

	/**
	 * Comptes autorisés, au format Ponto (id, attributes.reference, description, currentBalance…)
	 * Aucun appel à la banque : soldes et consentements viennent de la dernière synchronisation.
	 *
	 * @return array|false
	 */
	public function getAccounts()
	{
		if (!$this->isConfigured()) {
			return false;
		}
		$accounts = array();
		foreach ($this->getStoredAccounts() as $row) {
			$accounts[] = $this->toPontoAccount($row);
		}
		return $accounts;
	}

	/**
	 * @param string $account_id Identifiant "eb-<IBAN>"
	 * @return array|false
	 */
	public function getAccount($account_id)
	{
		$row = $this->getStoredAccount($account_id);
		return $row ? $this->toPontoAccount($row) : false;
	}

	/**
	 * Opérations comptabilisées d'un compte, de la plus récente à la plus ancienne,
	 * paginées comme Ponto (page[limit], page[after]).
	 *
	 * @param string $account_id Identifiant "eb-<IBAN>"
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
	 * Enable Banking lit la banque à chaque demande d'opérations : il n'y a pas de
	 * synchronisation à déclencher. L'erreur « accountRecentlySynchronized » est celle
	 * que PontoSync traite déjà comme bénigne : il passe directement à la lecture.
	 *
	 * @param string      $account_id
	 * @param string|null $subtype
	 * @return false
	 */
	public function createSynchronization($account_id, $subtype = null)
	{
		$this->error = 'accountRecentlySynchronized (Enable Banking : lecture directe)';
		return false;
	}

	/**
	 * @param string $sync_id
	 * @return false
	 */
	public function getSynchronization($sync_id)
	{
		$this->error = 'Not supported by Enable Banking';
		return false;
	}

	/**
	 * @param string $sync_id
	 * @param array  $params
	 * @param bool   $withMeta
	 * @return array
	 */
	public function getUpdatedTransactions($sync_id, $params = array(), $withMeta = false)
	{
		return $withMeta ? array('data' => array(), 'meta' => array(), 'links' => array()) : array();
	}

	/**
	 * @param string $sync_id
	 * @param int    $timeout
	 * @param int    $interval
	 * @return false
	 */
	public function waitForSynchronization($sync_id, $timeout = 60, $interval = 2)
	{
		$this->error = 'Not supported by Enable Banking';
		return false;
	}

	/**
	 * Retire un compte : supprime la ligne locale et la session Enable Banking
	 * si plus aucun compte ne l'utilise
	 *
	 * @param string $account_id Identifiant "eb-<IBAN>"
	 * @return bool
	 */
	public function deleteAccount($account_id)
	{
		global $conf;

		$row = $this->getStoredAccount($account_id);
		if (!$row) {
			$this->error = 'Compte inconnu : '.$account_id;
			return false;
		}
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount WHERE rowid = ".((int) $row->rowid);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return false;
		}
		if (!empty($row->session_id)) {
			$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount";
			$sql .= " WHERE session_id = '".$this->db->escape($row->session_id)."' AND entity = ".((int) $conf->entity);
			$resql = $this->db->query($sql);
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			if ($obj && (int) $obj->nb === 0) {
				$this->request('DELETE', '/sessions/'.rawurlencode($row->session_id));
			}
		}
		return true;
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
	 * Les ré-autorisations Ponto passent par ici ; avec Enable Banking on refait une connexion.
	 *
	 * @param string $path
	 * @param string $body
	 * @return false
	 */
	public function makeProxyPost($path, $body = '')
	{
		$this->error = 'Not supported by Enable Banking: reconnect the bank from the Enable Banking setup page';
		return false;
	}

	/*
	 * ------------------------------------------------------------------
	 * Consentement et comptes
	 * ------------------------------------------------------------------
	 */

	/**
	 * @return array|false Application associée à la clé
	 */
	public function getApplication()
	{
		return $this->request('GET', '/application');
	}

	/**
	 * Banques disponibles dans un pays
	 *
	 * @param string $country Code pays ISO (FR)
	 * @param string $psuType personal ou business
	 * @return array|false Liste de noms de banques
	 */
	public function getAspsps($country = 'FR', $psuType = 'business')
	{
		$data = $this->request('GET', '/aspsps', array('country' => $country, 'psu_type' => $psuType));
		if ($data === false) {
			return false;
		}
		$names = array();
		foreach (isset($data['aspsps']) ? $data['aspsps'] : array() as $aspsp) {
			if (!empty($aspsp['name'])) {
				$names[] = $aspsp['name'];
			}
		}
		$names = array_values(array_unique($names));
		sort($names, SORT_NATURAL | SORT_FLAG_CASE);
		return $names;
	}

	/**
	 * Démarre une autorisation : renvoie l'URL de la banque où l'utilisateur doit se connecter
	 *
	 * @param string $redirectUrl URL de retour (déclarée dans l'application Enable Banking)
	 * @param string $state       Valeur aléatoire vérifiée au retour
	 * @param string $psuType     personal ou business
	 * @return string|false
	 */
	public function startAuthorization($redirectUrl, $state, $psuType = 'business')
	{
		$aspsp = getDolGlobalString('WIWITBANKSYNC_EB_ASPSP_NAME');
		if (empty($aspsp)) {
			$this->error = 'Banque non choisie';
			return false;
		}
		$data = $this->request('POST', '/auth', array(), array(
			'access' => array('valid_until' => gmdate('Y-m-d\TH:i:s\Z', time() + self::CONSENT_DAYS * 86400)),
			'aspsp' => array(
				'name' => $aspsp,
				'country' => getDolGlobalString('WIWITBANKSYNC_EB_ASPSP_COUNTRY', 'FR'),
			),
			'state' => $state,
			'redirect_url' => $redirectUrl,
			'psu_type' => $psuType === 'personal' ? 'personal' : 'business',
		));
		if ($data === false || empty($data['url'])) {
			if (empty($this->error)) {
				$this->error = 'Réponse inattendue de /auth';
			}
			return false;
		}
		return $data['url'];
	}

	/**
	 * Crée la session à partir du code reçu au retour de la banque et enregistre les comptes.
	 * Un renouvellement garde la liaison avec le compte Dolibarr (clé = IBAN).
	 *
	 * @param string $code
	 * @return int Nombre de comptes enregistrés, -1 si erreur
	 */
	public function createSession($code)
	{
		global $conf;

		$session = $this->request('POST', '/sessions', array(), array('code' => $code));
		if ($session === false) {
			return -1;
		}

		$validUntil = !empty($session['access']['valid_until']) ? strtotime($session['access']['valid_until']) : 0;
		$aspsp = isset($session['aspsp']['name']) ? $session['aspsp']['name'] : '';
		$count = 0;

		foreach (isset($session['accounts']) ? $session['accounts'] : array() as $acc) {
			$iban = isset($acc['account_id']['iban']) ? self::normalizeIban($acc['account_id']['iban']) : '';
			if (empty($iban) || empty($acc['uid'])) {
				continue;
			}
			$name = isset($acc['name']) ? $acc['name'] : '';
			$currency = isset($acc['currency']) ? substr($acc['currency'], 0, 3) : 'EUR';

			$existing = $this->getStoredAccount(self::ID_PREFIX.$iban);
			if ($existing) {
				$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount SET";
				$sql .= " account_uid = '".$this->db->escape($acc['uid'])."',";
				$sql .= " session_id = '".$this->db->escape($session['session_id'])."',";
				$sql .= " name = '".$this->db->escape($name)."',";
				$sql .= " aspsp = '".$this->db->escape($aspsp)."',";
				$sql .= " currency = '".$this->db->escape($currency)."',";
				$sql .= " valid_until = ".($validUntil ? "'".$this->db->idate($validUntil)."'" : "NULL");
				$sql .= " WHERE rowid = ".((int) $existing->rowid);
			} else {
				$sql = "INSERT INTO ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount";
				$sql .= " (entity, iban, account_uid, session_id, name, aspsp, currency, valid_until, date_creation) VALUES (";
				$sql .= ((int) $conf->entity).",";
				$sql .= "'".$this->db->escape($iban)."',";
				$sql .= "'".$this->db->escape($acc['uid'])."',";
				$sql .= "'".$this->db->escape($session['session_id'])."',";
				$sql .= "'".$this->db->escape($name)."',";
				$sql .= "'".$this->db->escape($aspsp)."',";
				$sql .= "'".$this->db->escape($currency)."',";
				$sql .= ($validUntil ? "'".$this->db->idate($validUntil)."'" : "NULL").",";
				$sql .= "'".$this->db->idate(dol_now())."')";
			}
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			$count++;
		}
		if ($count === 0) {
			$this->error = 'La banque n\'a renvoyé aucun compte avec IBAN';
			return -1;
		}
		return $count;
	}

	/**
	 * Comptes enregistrés
	 *
	 * @return array Objets de llx_wiwitbanksync_ebaccount (dates converties en timestamp)
	 */
	public function getStoredAccounts()
	{
		global $conf;

		$accounts = array();
		$sql = "SELECT rowid, iban, account_uid, session_id, name, aspsp, currency, valid_until, balance, balance_date, ponto_until";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount WHERE entity = ".((int) $conf->entity)." ORDER BY iban";
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$accounts[] = $this->convertRow($obj);
			}
		}
		return $accounts;
	}

	/**
	 * @param string $account_id Identifiant "eb-<IBAN>"
	 * @return object|null
	 */
	public function getStoredAccount($account_id)
	{
		global $conf;

		if (strpos((string) $account_id, self::ID_PREFIX) !== 0) {
			return null;
		}
		$iban = self::normalizeIban(substr($account_id, strlen(self::ID_PREFIX)));
		$sql = "SELECT rowid, iban, account_uid, session_id, name, aspsp, currency, valid_until, balance, balance_date, ponto_until";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount";
		$sql .= " WHERE iban = '".$this->db->escape($iban)."' AND entity = ".((int) $conf->entity);
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		return $obj ? $this->convertRow($obj) : null;
	}

	/**
	 * Fixe la date jusqu'à laquelle Ponto a importé ce compte : Enable Banking reprend à
	 * partir de cette date et ignore les opérations déjà importées par Ponto ce jour-là.
	 *
	 * @param string $account_id Identifiant "eb-<IBAN>"
	 * @param string $date       AAAA-MM-JJ, '' = aucune reprise
	 * @return bool
	 */
	public function setPontoUntil($account_id, $date)
	{
		$row = $this->getStoredAccount($account_id);
		if (!$row || ($date !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date))) {
			return false;
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount SET ponto_until = ".($date !== '' ? "'".$this->db->escape($date)."'" : "NULL");
		$sql .= " WHERE rowid = ".((int) $row->rowid);
		return (bool) $this->db->query($sql);
	}

	/**
	 * @param object $obj
	 * @return object
	 */
	private function convertRow($obj)
	{
		$obj->valid_until = $this->db->jdate($obj->valid_until);
		$obj->balance_date = $this->db->jdate($obj->balance_date);
		$obj->ponto_until = !empty($obj->ponto_until) ? substr($obj->ponto_until, 0, 10) : '';
		return $obj;
	}

	/**
	 * @param object $row
	 * @return array Compte au format Ponto
	 */
	private function toPontoAccount($row)
	{
		$label = trim($row->aspsp.' '.$row->name);
		return array(
			'id' => self::ID_PREFIX.$row->iban,
			'type' => 'account',
			'attributes' => array(
				'reference' => $row->iban,
				'referenceType' => 'IBAN',
				'description' => $label !== '' ? $label : $row->iban,
				'holderName' => $row->name,
				'currency' => $row->currency ? $row->currency : 'EUR',
				'currentBalance' => $row->balance !== null ? (float) $row->balance : 0,
				'availableBalance' => $row->balance !== null ? (float) $row->balance : 0,
				'currentBalanceReferenceDate' => $row->balance_date ? dol_print_date($row->balance_date, 'dayhourrfc', 'gmt') : '',
				'authorizationExpirationExpectedAt' => $row->valid_until ? dol_print_date($row->valid_until, 'dayhourrfc', 'gmt') : '',
			),
		);
	}

	/*
	 * ------------------------------------------------------------------
	 * Opérations
	 * ------------------------------------------------------------------
	 */

	/**
	 * Lit toutes les opérations comptabilisées du compte sur la fenêtre de reprise et
	 * les convertit au format Ponto (une seule lecture banque par compte et par requête).
	 *
	 * @param string $account_id Identifiant "eb-<IBAN>"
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
		$row = $this->getStoredAccount($account_id);
		if (!$row) {
			$this->error = strpos((string) $account_id, self::ID_PREFIX) === 0
				? 'Compte '.$account_id.' non autorisé dans Enable Banking'
				: 'Compte encore lié à Ponto ('.$account_id.') : à relier à Enable Banking';
			return false;
		}
		if ($row->valid_until && $row->valid_until < dol_now()) {
			$this->error = 'Consentement Enable Banking expiré le '.dol_print_date($row->valid_until, 'day').' : reconnecter la banque';
			return false;
		}

		$dateFrom = self::windowStart($row->ponto_until);
		$raw = $this->fetchBookedTransactions($row->account_uid, $dateFrom);
		if ($raw === false) {
			return false;
		}

		// En arrière-plan, chaque appel compte dans les 4 accès quotidiens de la banque :
		// le solde (informatif) n'est relu que lors des synchronisations manuelles
		if (!empty($this->psu_headers)) {
			$this->refreshBalance($row);
		}

		$normalized = array();
		foreach ($raw as $t) {
			$normalized[] = self::normalizeTransaction($t);
		}
		$keys = self::computeKeys($row->iban, $normalized);

		$transactions = array();
		foreach ($normalized as $i => $n) {
			$transactions[] = array(
				'id' => self::ID_PREFIX.$keys[$i],
				'type' => 'transaction',
				'attributes' => array(
					'amount' => $n['amount'],
					'currency' => $n['currency'],
					'bookingDate' => $n['booking_date'],
					'valueDate' => $n['value_date'],
					'executionDate' => $n['booking_date'],
					'remittanceInformation' => $n['remittance'],
					'remittanceInformationType' => 'unstructured',
					'description' => $n['description'],
					'counterpartName' => $n['counterpart_name'],
					'counterpartAccountReference' => $n['counterpart_iban'],
					'internalReference' => $n['entry_reference'],
				),
			);
		}

		// Plus récentes d'abord, comme Ponto : PontoSync s'arrête aux premières déjà importées
		$order = array_keys($transactions);
		usort($order, function ($a, $b) use ($transactions) {
			$cmp = strcmp($transactions[$b]['attributes']['bookingDate'], $transactions[$a]['attributes']['bookingDate']);
			return $cmp !== 0 ? $cmp : ($a - $b);
		});
		$sorted = array();
		foreach ($order as $i) {
			$sorted[] = $transactions[$i];
		}

		self::$txCache[$account_id] = $sorted;
		return $sorted;
	}

	/**
	 * Début de la fenêtre relue : la limite d'historique de la banque, ou la reprise après Ponto
	 *
	 * @param string $pontoUntil AAAA-MM-JJ ou ''
	 * @return string AAAA-MM-JJ
	 */
	public static function windowStart($pontoUntil)
	{
		$dateFrom = gmdate('Y-m-d', time() - self::MAX_HISTORY_DAYS * 86400);
		if (!empty($pontoUntil) && $pontoUntil > $dateFrom) {
			$dateFrom = $pontoUntil;
		}
		return $dateFrom;
	}

	/**
	 * Opérations comptabilisées d'un compte depuis une date (pagination incluse)
	 *
	 * @param string $uid
	 * @param string $dateFrom AAAA-MM-JJ
	 * @return array|false
	 */
	private function fetchBookedTransactions($uid, $dateFrom)
	{
		$all = array();
		$query = array('date_from' => $dateFrom);
		for ($page = 0; $page < 100; $page++) {
			$data = $this->request('GET', '/accounts/'.rawurlencode($uid).'/transactions', $query);
			if ($data === false) {
				return false;
			}
			if (!empty($data['transactions'])) {
				$all = array_merge($all, $data['transactions']);
			}
			if (empty($data['continuation_key'])) {
				break;
			}
			$query['continuation_key'] = $data['continuation_key'];
		}
		return array_values(array_filter($all, function ($t) {
			return isset($t['status']) && $t['status'] === 'BOOK';
		}));
	}

	/**
	 * Mémorise le solde comptable de la banque (affiché dans les listes de comptes)
	 *
	 * @param object $row
	 * @return void
	 */
	private function refreshBalance($row)
	{
		$data = $this->request('GET', '/accounts/'.rawurlencode($row->account_uid).'/balances');
		if ($data === false || empty($data['balances'])) {
			// Le solde n'est qu'informatif : une erreur ici ne doit pas bloquer l'import
			$this->error = '';
			return;
		}
		$amount = null;
		foreach (array('CLBD', 'XPCD', 'ITBD', 'ITAV', 'CLAV') as $type) {
			foreach ($data['balances'] as $b) {
				if (isset($b['balance_type']) && $b['balance_type'] === $type) {
					$amount = (float) $b['balance_amount']['amount'];
					break 2;
				}
			}
		}
		if ($amount === null) {
			$amount = (float) $data['balances'][0]['balance_amount']['amount'];
		}
		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_ebaccount SET balance = ".((float) $amount).",";
		$sql .= " balance_date = '".$this->db->idate(dol_now())."' WHERE rowid = ".((int) $row->rowid);
		$this->db->query($sql);
	}

	/**
	 * Normalise une opération Enable Banking
	 *
	 * @param array $t
	 * @return array
	 */
	public static function normalizeTransaction($t)
	{
		$amount = (float) $t['transaction_amount']['amount'];
		$isDebit = (isset($t['credit_debit_indicator']) && $t['credit_debit_indicator'] === 'DBIT');
		$amount = $isDebit ? -abs($amount) : abs($amount);

		// Contrepartie : le bénéficiaire pour un débit, l'émetteur pour un crédit
		$party = $isDebit ? 'creditor' : 'debtor';
		$counterpartName = !empty($t[$party]['name']) ? trim($t[$party]['name']) : '';
		$counterpartIban = !empty($t[$party.'_account']['iban']) ? self::normalizeIban($t[$party.'_account']['iban']) : '';

		$remittance = array();
		foreach (!empty($t['remittance_information']) ? $t['remittance_information'] : array() as $r) {
			$r = trim(preg_replace('/\s+/', ' ', (string) $r));
			if ($r !== '' && !in_array($r, $remittance)) {
				$remittance[] = $r;
			}
		}
		if (!empty($t['reference_number']) && !in_array($t['reference_number'], $remittance)) {
			$remittance[] = trim($t['reference_number']);
		}
		$remittanceText = implode(' ', $remittance);

		$description = implode(' | ', array_filter(array_merge(array($counterpartName), $remittance)));
		if ($description === '' && !empty($t['bank_transaction_code']['description'])) {
			$description = trim($t['bank_transaction_code']['description']);
		}
		if ($description === '') {
			$description = $isDebit ? 'Débit' : 'Crédit';
		}

		$booking = !empty($t['booking_date']) ? $t['booking_date'] : (!empty($t['value_date']) ? $t['value_date'] : $t['transaction_date']);
		$value = !empty($t['value_date']) ? $t['value_date'] : $booking;

		return array(
			'booking_date' => substr($booking, 0, 10),
			'value_date' => substr($value, 0, 10),
			'amount' => round($amount, 2),
			'currency' => isset($t['transaction_amount']['currency']) ? $t['transaction_amount']['currency'] : 'EUR',
			// Libellé vu par le lettrage : la communication, à défaut le libellé complet
			'remittance' => $remittanceText !== '' ? $remittanceText : $description,
			'description' => $description,
			'counterpart_name' => $counterpartName,
			'counterpart_iban' => $counterpartIban,
			'entry_reference' => isset($t['entry_reference']) ? (string) $t['entry_reference'] : '',
		);
	}

	/**
	 * Empreintes stables d'une liste d'opérations normalisées d'un même compte.
	 * Les opérations identiques le même jour reçoivent un rang (0, 1, 2…), ce qui
	 * suppose que l'on relit toujours des journées entières.
	 *
	 * @param string $iban
	 * @param array  $normalized
	 * @return array Clés dans le même ordre que $normalized
	 */
	public static function computeKeys($iban, $normalized)
	{
		$seen = array();
		$keys = array();
		foreach ($normalized as $n) {
			$base = $iban.'|'.$n['booking_date'].'|'.number_format($n['amount'], 2, '.', '').'|'.strtoupper(preg_replace('/\s+/', ' ', $n['description']));
			$rank = isset($seen[$base]) ? $seen[$base] + 1 : 0;
			$seen[$base] = $rank;
			$keys[] = sha1($base.'|'.$rank);
		}
		return $keys;
	}

	/**
	 * @param string $iban
	 * @return string
	 */
	public static function normalizeIban($iban)
	{
		return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $iban));
	}

	/*
	 * ------------------------------------------------------------------
	 * HTTP
	 * ------------------------------------------------------------------
	 */

	/**
	 * @param string $data
	 * @return string
	 */
	private static function base64url($data)
	{
		return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
	}

	/**
	 * Construit le JWT d'authentification (RS256, valable 1 h)
	 *
	 * @return string|false
	 */
	private function makeJwt()
	{
		if (!$this->isConfigured()) {
			return false;
		}
		$key = openssl_pkey_get_private(file_get_contents($this->key_path));
		if ($key === false) {
			$this->error = 'Clé privée Enable Banking invalide';
			return false;
		}
		$iat = time();
		$header = self::base64url(json_encode(array('typ' => 'JWT', 'alg' => 'RS256', 'kid' => $this->app_id)));
		$body = self::base64url(json_encode(array(
			'iss' => 'enablebanking.com',
			'aud' => 'api.enablebanking.com',
			'iat' => $iat,
			'exp' => $iat + 3600,
		)));
		$signature = '';
		if (!openssl_sign($header.'.'.$body, $signature, $key, OPENSSL_ALGO_SHA256)) {
			$this->error = 'Échec de la signature du jeton Enable Banking';
			return false;
		}
		return $header.'.'.$body.'.'.self::base64url($signature);
	}

	/**
	 * Appel HTTP à l'API
	 *
	 * @param string     $method GET, POST ou DELETE
	 * @param string     $path   Chemin (ex. /sessions)
	 * @param array      $query  Paramètres d'URL
	 * @param array|null $body   Corps JSON
	 * @return array|false Réponse décodée ou false (voir $this->error)
	 */
	private function request($method, $path, $query = array(), $body = null)
	{
		$jwt = $this->makeJwt();
		if ($jwt === false) {
			return false;
		}

		$url = $this->api_url.$path.(empty($query) ? '' : '?'.http_build_query($query));
		$headers = array('Authorization: Bearer '.$jwt, 'Accept: application/json');
		$withPsu = (!empty($this->psu_headers) && strpos($path, '/accounts/') === 0);
		if ($withPsu) {
			$headers = array_merge($headers, $this->psu_headers);
		}

		$ch = curl_init($url);
		curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 15);
		curl_setopt($ch, CURLOPT_TIMEOUT, 60);
		curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
		curl_setopt($ch, CURLOPT_USERAGENT, 'WiwITBankSync/1.0 (Dolibarr; Enable Banking)');
		if ($body !== null) {
			$headers[] = 'Content-Type: application/json';
			curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
		}
		curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($response === false) {
			$this->error = 'Enable Banking : erreur réseau '.$curlError;
			return false;
		}
		$data = json_decode($response, true);
		if ($withPsu && $httpCode == 422 && is_array($data) && isset($data['error']) && $data['error'] === 'PSU_HEADER_NOT_PROVIDED') {
			// La banque exige d'autres en-têtes PSU : on repasse en consultation en arrière-plan
			dol_syslog(__METHOD__.' PSU_HEADER_NOT_PROVIDED, nouvelle tentative sans en-têtes PSU', LOG_WARNING);
			$this->psu_headers = array();
			return $this->request($method, $path, $query, $body);
		}
		if ($httpCode < 200 || $httpCode >= 300) {
			$detail = '';
			if (is_array($data)) {
				if (isset($data['detail']['message'])) {
					$detail = $data['detail']['message'];
				} elseif (isset($data['message'])) {
					$detail = $data['message'];
				} elseif (isset($data['detail']) && is_string($data['detail'])) {
					$detail = $data['detail'];
				}
				if (isset($data['error']) && is_string($data['error'])) {
					$detail = $data['error'].($detail ? ' - '.$detail : '');
				}
			}
			$this->error = 'Enable Banking HTTP '.$httpCode.($detail ? ' : '.$detail : '');
			dol_syslog(__METHOD__.' '.$method.' '.$path.' -> '.$httpCode.' '.dol_trunc($response, 500), LOG_WARNING);
			return false;
		}
		return is_array($data) ? $data : array();
	}
}
