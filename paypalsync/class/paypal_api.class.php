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
 * PayPal REST API Client - Synchronisation des transactions
 * Utilise l'API Transaction Search v1 de PayPal
 */

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

class PaypalApi
{
	const LIVE_URL = 'https://api-m.paypal.com';
	const SANDBOX_URL = 'https://api-m.sandbox.paypal.com';

	/** @var DoliDB */
	public $db;

	/** @var string */
	private $client_id;

	/** @var string */
	private $client_secret;

	/** @var string */
	private $access_token;

	/** @var int */
	private $token_expires;

	/** @var bool */
	private $sandbox;

	/** @var string */
	public $error;

	/** @var array */
	public $errors = array();

	/**
	 * Constructor
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;

		$this->db = $db;
		$this->client_id = getDolGlobalString('PAYPALSYNC_CLIENT_ID', '');
		$this->client_secret = getDolGlobalString('PAYPALSYNC_CLIENT_SECRET', '');
		$this->sandbox = getDolGlobalInt('PAYPALSYNC_SANDBOX_MODE', 0);
		$this->access_token = '';
		$this->token_expires = 0;
	}

	/**
	 * Get base URL depending on mode
	 * @return string
	 */
	private function getBaseUrl()
	{
		return $this->sandbox ? self::SANDBOX_URL : self::LIVE_URL;
	}

	/**
	 * Authenticate with PayPal OAuth2 and get access token
	 * @return bool true on success
	 */
	public function authenticate()
	{
		if (!empty($this->access_token) && time() < $this->token_expires) {
			return true; // Token still valid
		}

		if (empty($this->client_id) || empty($this->client_secret)) {
			$this->error = 'Client ID ou Client Secret non configuré';
			return false;
		}

		$url = $this->getBaseUrl().'/v1/oauth2/token';

		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL => $url,
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => 'grant_type=client_credentials',
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 30,
			CURLOPT_HTTPHEADER => array(
				'Accept: application/json',
				'Accept-Language: fr_FR',
			),
			CURLOPT_USERPWD => $this->client_id.':'.$this->client_secret,
		));

		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($curlError) {
			$this->error = 'Erreur cURL: '.$curlError;
			return false;
		}

		$data = json_decode($response, true);

		if ($httpCode !== 200 || empty($data['access_token'])) {
			$this->error = 'Erreur authentification PayPal (HTTP '.$httpCode.'): '.($data['error_description'] ?? $response);
			return false;
		}

		$this->access_token = $data['access_token'];
		$this->token_expires = time() + ($data['expires_in'] ?? 3600) - 60; // 60s safety margin

		return true;
	}

	/**
	 * Test the API connection
	 * @return array|false Connection info or false on error
	 */
	public function testConnection()
	{
		if (!$this->authenticate()) {
			return false;
		}

		// Try fetching 1 transaction to verify access
		$url = $this->getBaseUrl().'/v1/reporting/transactions';
		$params = array(
			'start_date' => gmdate('Y-m-d\TH:i:s\Z', strtotime('-1 day')),
			'end_date' => gmdate('Y-m-d\TH:i:s\Z'),
			'fields' => 'transaction_info',
			'page_size' => 1,
			'page' => 1,
		);

		$result = $this->apiGet($url, $params);

		if ($result === false) {
			return false;
		}

		return array(
			'status' => 'OK',
			'mode' => $this->sandbox ? 'Sandbox' : 'Live',
			'total_transactions' => $result['total_items'] ?? 0,
			'account_number' => $result['account_number'] ?? 'N/A',
		);
	}

	/**
	 * Perform a GET request to PayPal API
	 * @param string $url Full URL
	 * @param array $params Query parameters
	 * @return array|false Decoded response or false on error
	 */
	private function apiGet($url, $params = array())
	{
		if (!$this->authenticate()) {
			return false;
		}

		if (!empty($params)) {
			// PayPal requires commas not to be URL-encoded in 'fields' parameter
			$url .= '?'.str_replace('%2C', ',', http_build_query($params));
		}

		$ch = curl_init();
		curl_setopt_array($ch, array(
			CURLOPT_URL => $url,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 60,
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				'Authorization: Bearer '.$this->access_token,
			),
		));

		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($curlError) {
			$this->error = 'Erreur cURL: '.$curlError;
			return false;
		}

		$data = json_decode($response, true);

		if ($httpCode !== 200) {
			$errorMsg = '';
			if (isset($data['message'])) {
				$errorMsg = $data['message'];
			} elseif (isset($data['error_description'])) {
				$errorMsg = $data['error_description'];
			} else {
				$errorMsg = substr($response, 0, 500);
			}
			$this->error = 'Erreur API PayPal (HTTP '.$httpCode.'): '.$errorMsg;
			return false;
		}

		return $data;
	}

	/**
	 * Fetch transactions from PayPal for a date range
	 * @param string $startDate ISO 8601 start date
	 * @param string $endDate ISO 8601 end date
	 * @param string $status Transaction status filter (S=success, P=pending, D=denied, V=reversed)
	 * @return array|false Array of transactions or false on error
	 */
	public function fetchTransactions($startDate, $endDate, $status = '')
	{
		$allTransactions = array();
		$page = 1;
		$totalPages = 1;

		do {
			$params = array(
				'start_date' => $startDate,
				'end_date' => $endDate,
				'fields' => 'transaction_info,payer_info,cart_info',
				'page_size' => 100,
				'page' => $page,
			);

			if (!empty($status)) {
				$params['transaction_status'] = $status;
			}

			$url = $this->getBaseUrl().'/v1/reporting/transactions';
			$result = $this->apiGet($url, $params);

			if ($result === false) {
				// PayPal Transaction Search returns 404 when the requested
				// start_date is too recent (typically < ~3 hours ago) or when
				// no data is yet available for the period. Treat this as an
				// empty result instead of a hard error.
				if (stripos($this->error, 'data for the given start date is not available') !== false) {
					$this->error = '';
					return $allTransactions;
				}
				return false;
			}

			if (!empty($result['transaction_details'])) {
				foreach ($result['transaction_details'] as $tx) {
					$allTransactions[] = $this->normalizeTransaction($tx);
				}
			}

			$totalPages = $result['total_pages'] ?? 1;
			$page++;

		} while ($page <= $totalPages && $page <= 20); // Safety: max 20 pages = 2000 transactions

		return $allTransactions;
	}

	/**
	 * Normalize a PayPal transaction into a simple array
	 * @param array $tx Raw PayPal transaction
	 * @return array Normalized transaction
	 */
	private function normalizeTransaction($tx)
	{
		$info = $tx['transaction_info'] ?? array();
		$payer = $tx['payer_info'] ?? array();
		$cart = $tx['cart_info'] ?? array();

		$amount = floatval($info['transaction_amount']['value'] ?? 0);
		$currency = $info['transaction_amount']['currency_code'] ?? 'EUR';
		$fee = floatval($info['fee_amount']['value'] ?? 0);

		// Build description
		$payerName = '';
		if (!empty($payer['payer_name'])) {
			$names = array();
			if (!empty($payer['payer_name']['given_name'])) $names[] = $payer['payer_name']['given_name'];
			if (!empty($payer['payer_name']['surname'])) $names[] = $payer['payer_name']['surname'];
			$payerName = implode(' ', $names);
		}
		if (empty($payerName) && !empty($payer['payer_name']['alternate_full_name'])) {
			$payerName = $payer['payer_name']['alternate_full_name'];
		}

		$description = '';
		if (!empty($info['transaction_subject'])) {
			$description = $info['transaction_subject'];
		} elseif (!empty($info['transaction_note'])) {
			$description = $info['transaction_note'];
		}

		// Cart items for description
		if (empty($description) && !empty($cart['item_details'])) {
			$items = array();
			foreach ($cart['item_details'] as $item) {
				if (!empty($item['item_name'])) {
					$items[] = $item['item_name'];
				}
			}
			if (!empty($items)) {
				$description = implode(', ', $items);
			}
		}

		// Event code mapping
		$eventCode = $info['transaction_event_code'] ?? '';
		$type = $this->mapEventCodeToType($eventCode);

		// Status mapping
		$statusMap = array('S' => 'success', 'P' => 'pending', 'D' => 'denied', 'V' => 'reversed');
		$statusCode = $info['transaction_status'] ?? '';

		return array(
			'transaction_id' => $info['transaction_id'] ?? '',
			'date' => $info['transaction_initiation_date'] ?? '',
			'date_updated' => $info['transaction_updated_date'] ?? '',
			'amount' => $amount,
			'currency' => $currency,
			'fee' => $fee,
			'net_amount' => $amount + $fee, // fee is negative
			'status' => $statusMap[$statusCode] ?? $statusCode,
			'status_code' => $statusCode,
			'type' => $type,
			'event_code' => $eventCode,
			'payer_name' => $payerName,
			'payer_email' => $payer['email_address'] ?? '',
			'description' => $description,
			'invoice_id' => $info['invoice_id'] ?? '',
			'custom_field' => $info['custom_field'] ?? '',
		);
	}

	/**
	 * Map PayPal event code to human-readable type
	 * @param string $code PayPal event code
	 * @return string
	 */
	private function mapEventCodeToType($code)
	{
		$prefix = substr($code, 0, 3);
		$types = array(
			'T00' => 'Paiement reçu',
			'T01' => 'Paiement non référencé',
			'T02' => 'Paiement prédéfini',
			'T03' => 'Paiement par email',
			'T04' => 'Paiement eBay',
			'T05' => 'Débit',
			'T06' => 'Retrait',
			'T07' => 'Crédit carte',
			'T08' => 'Bonus',
			'T09' => 'Incentive',
			'T10' => 'Reversement',
			'T11' => 'Remboursement',
			'T12' => 'Ajustement',
			'T13' => 'Autorisation',
			'T14' => 'Litige',
			'T15' => 'Blocage',
			'T16' => 'Virement bancaire',
			'T17' => 'Frais',
			'T18' => 'Partenaire',
			'T19' => 'Transfert général',
			'T20' => 'Transfert fonds',
			'T21' => 'Virement voyage',
			'T22' => 'Retrait/Transfert',
		);

		return $types[$prefix] ?? 'Transaction ('.$code.')';
	}

	/**
	 * Synchronize PayPal transactions into Dolibarr bank account
	 * @param string $startDate ISO date
	 * @param string $endDate ISO date
	 * @param int $bankAccountId Dolibarr bank account ID
	 * @return array Results summary
	 */
	public function syncToDolibarr($startDate, $endDate, $bankAccountId)
	{
		global $conf, $user;

		$results = array(
			'total_fetched' => 0,
			'imported' => 0,
			'skipped_duplicate' => 0,
			'skipped_status' => 0,
			'errors' => array(),
			'transactions' => array(),
		);

		// Fetch transactions from PayPal
		$transactions = $this->fetchTransactions($startDate, $endDate);
		if ($transactions === false) {
			$results['errors'][] = $this->error;
			return $results;
		}

		$results['total_fetched'] = count($transactions);

		// Load bank account
		$bankAccount = new Account($this->db);
		if ($bankAccount->fetch($bankAccountId) <= 0) {
			$results['errors'][] = 'Compte bancaire ID '.$bankAccountId.' non trouvé';
			return $results;
		}

		foreach ($transactions as $tx) {
			// Skip non-successful transactions
			if ($tx['status_code'] !== 'S') {
				$results['skipped_status']++;
				continue;
			}

			// Skip zero amounts (authorizations, etc.)
			if (abs($tx['amount']) < 0.01) {
				$results['skipped_status']++;
				continue;
			}

			// Check for duplicate
			if ($this->transactionExists($tx['transaction_id'])) {
				$results['skipped_duplicate']++;
				continue;
			}

			// Create bank line
			$label = 'PayPal';
			if (!empty($tx['payer_name'])) {
				$label .= ' - '.$tx['payer_name'];
			}
			if (!empty($tx['description'])) {
				$label .= ' - '.$tx['description'];
			}
			if (!empty($tx['type'])) {
				$label .= ' ('.$tx['type'].')';
			}

			// Truncate label to 255 chars
			if (strlen($label) > 255) {
				$label = substr($label, 0, 252).'...';
			}

			$dateOp = strtotime($tx['date']);
			$dateVal = $dateOp;

			// Determine payment type
			$paymentType = 'PAY'; // PayPal type

			$this->db->begin();

			$bankLineId = $bankAccount->addline(
				$dateOp,
				$paymentType,
				$label,
				$tx['amount'],
				'',              // num_chq
				0,               // category
				$user,
				$tx['payer_name'],
				'',              // bank name
				'',              // accounting code
				$dateVal,
				'',              // num_releve
				0                // amount_main_currency
			);

			if ($bankLineId > 0) {
				// Log the sync
				$this->logTransaction($tx, $bankLineId, $bankAccountId);
				$results['imported']++;
				$tx['bank_line_id'] = $bankLineId;
				$this->db->commit();
			} else {
				$results['errors'][] = 'Erreur création ligne bancaire pour '.$tx['transaction_id'].': '.$bankAccount->error;
				$this->db->rollback();
			}

			$results['transactions'][] = $tx;
		}

		// Update last sync date with the actual END date that was requested,
		// not "now". This is critical because PayPal indexing latency forces
		// us to query up to (now - ~3h); storing "now" would create a gap
		// where transactions in those 3h would never be synced.
		dolibarr_set_const($this->db, 'PAYPALSYNC_LAST_SYNC', $endDate, 'chaine', 0, '', $conf->entity);

		return $results;
	}

	/**
	 * Check if a PayPal transaction was already synced
	 * @param string $transactionId PayPal transaction ID
	 * @return bool
	 */
	public function transactionExists($transactionId)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."paypalsync_log";
		$sql .= " WHERE paypal_transaction_id = '".$this->db->escape($transactionId)."'";

		$resql = $this->db->query($sql);
		if ($resql) {
			return ($this->db->num_rows($resql) > 0);
		}
		return false;
	}

	/**
	 * Log a synced transaction
	 * @param array $tx Transaction data
	 * @param int $bankLineId Dolibarr bank line ID
	 * @param int $bankAccountId Dolibarr bank account ID
	 * @return int ID of log entry or -1 on error
	 */
	private function logTransaction($tx, $bankLineId, $bankAccountId)
	{
		global $conf, $user;

		$sql = "INSERT INTO ".MAIN_DB_PREFIX."paypalsync_log (";
		$sql .= "paypal_transaction_id, paypal_date, paypal_amount, paypal_currency,";
		$sql .= "paypal_fee, paypal_status, paypal_type, paypal_payer_name, paypal_payer_email,";
		$sql .= "paypal_description, fk_account, fk_bank_line, date_sync, fk_user, entity";
		$sql .= ") VALUES (";
		$sql .= "'".$this->db->escape($tx['transaction_id'])."',";
		$sql .= "'".$this->db->escape($tx['date'])."',";
		$sql .= floatval($tx['amount']).",";
		$sql .= "'".$this->db->escape($tx['currency'])."',";
		$sql .= floatval($tx['fee']).",";
		$sql .= "'".$this->db->escape($tx['status'])."',";
		$sql .= "'".$this->db->escape($tx['type'])."',";
		$sql .= "'".$this->db->escape($tx['payer_name'])."',";
		$sql .= "'".$this->db->escape($tx['payer_email'])."',";
		$sql .= "'".$this->db->escape(substr($tx['description'], 0, 500))."',";
		$sql .= intval($bankAccountId).",";
		$sql .= intval($bankLineId).",";
		$sql .= "'".$this->db->idate(dol_now())."',";
		$sql .= intval($user->id).",";
		$sql .= intval($conf->entity);
		$sql .= ")";

		$resql = $this->db->query($sql);
		if ($resql) {
			return $this->db->last_insert_id(MAIN_DB_PREFIX."paypalsync_log");
		}

		$this->error = $this->db->lasterror();
		return -1;
	}

	/**
	 * Get sync history from log
	 * @param int $limit Number of entries to return
	 * @param int $offset Offset
	 * @return array
	 */
	public function getSyncHistory($limit = 50, $offset = 0)
	{
		$entries = array();

		$sql = "SELECT * FROM ".MAIN_DB_PREFIX."paypalsync_log";
		$sql .= " ORDER BY date_sync DESC, paypal_date DESC";
		$sql .= " LIMIT ".intval($limit);
		if ($offset > 0) {
			$sql .= " OFFSET ".intval($offset);
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$entries[] = $obj;
			}
		}

		return $entries;
	}

	/**
	 * Count total log entries
	 * @return int
	 */
	public function countSyncHistory()
	{
		$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."paypalsync_log";
		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			return intval($obj->nb);
		}
		return 0;
	}

	/**
	 * Auto-reconcile unmatched bank lines with invoices
	 * @param int $bankAccountId Dolibarr bank account ID
	 * @return array Results summary
	 */
	public function autoReconcile($bankAccountId)
	{
		global $conf, $user;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';

		$results = array(
			'total_unmatched' => 0,
			'matched' => 0,
			'errors' => array(),
			'details' => array(),
		);

		// Get unmatched PayPal bank lines (lines not yet linked to a payment)
		$unmatchedLines = $this->getUnmatchedBankLines($bankAccountId);
		$results['total_unmatched'] = count($unmatchedLines);

		foreach ($unmatchedLines as $line) {
			$match = $this->findInvoiceMatch($line);

			if ($match !== false) {
				$linkResult = $this->linkPaymentToInvoice($line, $match);

				if ($linkResult > 0) {
					$results['matched']++;
					$results['details'][] = array(
						'bank_line' => $line,
						'invoice' => $match,
						'status' => 'matched',
					);
				} else {
					$results['errors'][] = 'Erreur lettrage ligne #'.$line->rowid.': '.$this->error;
					$results['details'][] = array(
						'bank_line' => $line,
						'invoice' => $match,
						'status' => 'error',
						'error' => $this->error,
					);
				}
			} else {
				$results['details'][] = array(
					'bank_line' => $line,
					'invoice' => null,
					'status' => 'no_match',
				);
			}
		}

		return $results;
	}

	/**
	 * Get bank lines from PayPal account that are not yet linked to a payment
	 * @param int $bankAccountId Bank account ID
	 * @return array Array of bank line objects
	 */
	public function getUnmatchedBankLines($bankAccountId)
	{
		$lines = array();

		// Get bank lines that have no payment link (url_id with type 'payment')
		$sql = "SELECT b.rowid, b.dateo, b.datev, b.amount, b.label, b.num_releve, b.emetteur";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank as b";
		$sql .= " WHERE b.fk_account = ".intval($bankAccountId);
		$sql .= " AND b.amount != 0";
		$sql .= " AND b.rowid NOT IN (";
		$sql .= "   SELECT bu.fk_bank FROM ".MAIN_DB_PREFIX."bank_url as bu";
		$sql .= "   WHERE bu.type = 'payment' OR bu.type = 'payment_supplier'";
		$sql .= " )";
		$sql .= " ORDER BY b.dateo DESC";
		$sql .= " LIMIT 200";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				// Also get PayPal log info if available
				$sqlLog = "SELECT paypal_transaction_id, paypal_payer_name, paypal_payer_email,";
				$sqlLog .= " paypal_description, paypal_type";
				$sqlLog .= " FROM ".MAIN_DB_PREFIX."paypalsync_log";
				$sqlLog .= " WHERE fk_bank_line = ".intval($obj->rowid);
				$resLog = $this->db->query($sqlLog);
				if ($resLog && $this->db->num_rows($resLog) > 0) {
					$logObj = $this->db->fetch_object($resLog);
					$obj->paypal_transaction_id = $logObj->paypal_transaction_id;
					$obj->paypal_payer_name = $logObj->paypal_payer_name;
					$obj->paypal_payer_email = $logObj->paypal_payer_email;
					$obj->paypal_description = $logObj->paypal_description;
					$obj->paypal_type = $logObj->paypal_type;
				}

				$lines[] = $obj;
			}
		}

		return $lines;
	}

	/**
	 * Find a matching invoice for a bank line
	 * @param object $bankLine Bank line object
	 * @return object|false Matching invoice info or false
	 */
	public function findInvoiceMatch($bankLine)
	{
		$amount = floatval($bankLine->amount);

		if ($amount > 0) {
			// Incoming payment → match with customer invoice
			return $this->findCustomerInvoiceMatch($bankLine);
		} else {
			// Outgoing payment → match with supplier invoice
			return $this->findSupplierInvoiceMatch($bankLine);
		}
	}

	/**
	 * Find matching customer invoice
	 * @param object $bankLine Bank line object
	 * @return object|false
	 */
	private function findCustomerInvoiceMatch($bankLine)
	{
		$amount = floatval($bankLine->amount);
		$tolerance = 0.01;
		$label = $bankLine->label ?? '';
		$description = $bankLine->paypal_description ?? '';
		$payerEmail = $bankLine->paypal_payer_email ?? '';

		// Strategy 1: Match by invoice ref in label or description
		$refPattern = '/(?:FA|IN|FACT)[A-Z]*[-_ ]?(\d{4}[-_ ]?\d{4,})/i';
		$searchText = $label.' '.$description;
		if (preg_match($refPattern, $searchText, $matches)) {
			$invoiceRef = $matches[0];
			$sql = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc,";
			$sql .= " s.nom as thirdparty_name";
			$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " WHERE f.ref LIKE '%".$this->db->escape($invoiceRef)."%'";
			$sql .= " AND f.fk_statut = 1"; // Unpaid
			$sql .= " AND f.paye = 0";

			$resql = $this->db->query($sql);
			if ($resql && $this->db->num_rows($resql) == 1) {
				$obj = $this->db->fetch_object($resql);
				$obj->match_type = 'reference';
				$obj->match_confidence = 95;
				$obj->invoice_type = 'customer';
				return $obj;
			}
		}

		// Strategy 2: Match by exact amount + thirdparty email
		if (!empty($payerEmail)) {
			$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name";
			$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."socpeople as sp ON sp.fk_soc = s.rowid";
			$sql .= " WHERE ABS(f.total_ttc - ".floatval($amount).") < ".$tolerance;
			$sql .= " AND f.fk_statut = 1 AND f.paye = 0";
			$sql .= " AND sp.email = '".$this->db->escape($payerEmail)."'";

			$resql = $this->db->query($sql);
			if ($resql && $this->db->num_rows($resql) == 1) {
				$obj = $this->db->fetch_object($resql);
				$obj->match_type = 'amount+email';
				$obj->match_confidence = 90;
				$obj->invoice_type = 'customer';
				return $obj;
			}
		}

		// Strategy 3: Match by exact amount (only if unique match)
		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE ABS(f.total_ttc - ".floatval($amount).") < ".$tolerance;
		$sql .= " AND f.fk_statut = 1 AND f.paye = 0";

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) == 1) {
			$obj = $this->db->fetch_object($resql);
			$obj->match_type = 'amount';
			$obj->match_confidence = 70;
			$obj->invoice_type = 'customer';
			return $obj;
		}

		return false;
	}

	/**
	 * Find matching supplier invoice
	 * @param object $bankLine Bank line object
	 * @return object|false
	 */
	private function findSupplierInvoiceMatch($bankLine)
	{
		$amount = abs(floatval($bankLine->amount));
		$tolerance = 0.01;
		$label = $bankLine->label ?? '';
		$description = $bankLine->paypal_description ?? '';

		// Strategy 1: Match by exact amount (unique match only)
		$sql = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE ABS(f.total_ttc - ".floatval($amount).") < ".$tolerance;
		$sql .= " AND f.fk_statut = 1 AND f.paye = 0";

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) == 1) {
			$obj = $this->db->fetch_object($resql);
			$obj->match_type = 'amount';
			$obj->match_confidence = 70;
			$obj->invoice_type = 'supplier';
			return $obj;
		}

		return false;
	}

	/**
	 * Create payment and link to invoice and bank line
	 * @param object $bankLine Bank line object
	 * @param object $invoice Invoice match object
	 * @return int Payment ID or -1 on error
	 */
	public function linkPaymentToInvoice($bankLine, $invoice)
	{
		global $user, $conf;

		$this->db->begin();

		try {
			if ($invoice->invoice_type == 'customer') {
				return $this->linkCustomerPayment($bankLine, $invoice);
			} else {
				return $this->linkSupplierPayment($bankLine, $invoice);
			}
		} catch (Exception $e) {
			$this->error = $e->getMessage();
			$this->db->rollback();
			return -1;
		}
	}

	/**
	 * Create customer payment and link to bank line
	 */
	private function linkCustomerPayment($bankLine, $invoice)
	{
		global $user, $conf;

		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';

		$facture = new Facture($this->db);
		$facture->fetch($invoice->rowid);

		$paiement = new Paiement($this->db);
		$paiement->datepaye = $bankLine->dateo;
		$paiement->amounts = array($invoice->rowid => floatval($bankLine->amount));
		$paiement->multicurrency_amounts = array($invoice->rowid => floatval($bankLine->amount));
		$paiement->paiementid = 0; // Will be set by create
		$paiement->num_payment = '';
		$paiement->note_private = 'PayPal Sync - Auto lettrage';

		// Find PayPal payment type ID
		$paiementTypeId = $this->getPaymentTypeId('PAY');
		if (empty($paiementTypeId)) {
			$paiementTypeId = $this->getPaymentTypeId('CB');
		}
		if (empty($paiementTypeId)) {
			$paiementTypeId = 6; // Default to CB
		}
		$paiement->paiementid = $paiementTypeId;

		$paymentId = $paiement->create($user, 1); // 1 = close invoice if fully paid

		if ($paymentId <= 0) {
			$this->error = 'Erreur création paiement: '.($paiement->error ?: 'Unknown');
			$this->db->rollback();
			return -1;
		}

		// Link payment to existing bank line
		$result = $paiement->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT'), '', '');

		if ($result <= 0) {
			// If addPaymentToBank fails, manually link via bank_url
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_url (fk_bank, url_id, url, label, type)";
			$sql .= " VALUES (".intval($bankLine->rowid).", ".intval($paymentId);
			$sql .= ", '/compta/paiement/card.php?id=".$paymentId."'";
			$sql .= ", '".$this->db->escape($paiement->ref)."', 'payment')";
			$this->db->query($sql);

			// Also link the thirdparty
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_url (fk_bank, url_id, url, label, type)";
			$sql .= " VALUES (".intval($bankLine->rowid).", ".intval($invoice->fk_soc);
			$sql .= ", '/societe/card.php?socid=".$invoice->fk_soc."'";
			$sql .= ", '".$this->db->escape($invoice->thirdparty_name)."', 'company')";
			$this->db->query($sql);
		}

		$this->db->commit();
		return $paymentId;
	}

	/**
	 * Create supplier payment and link to bank line
	 */
	private function linkSupplierPayment($bankLine, $invoice)
	{
		global $user, $conf;

		require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
		require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';

		$facture = new FactureFournisseur($this->db);
		$facture->fetch($invoice->rowid);

		$paiement = new PaiementFourn($this->db);
		$paiement->datepaye = $bankLine->dateo;
		$paiement->amounts = array($invoice->rowid => abs(floatval($bankLine->amount)));
		$paiement->multicurrency_amounts = array($invoice->rowid => abs(floatval($bankLine->amount)));
		$paiement->note_private = 'PayPal Sync - Auto lettrage';

		$paiementTypeId = $this->getPaymentTypeId('PAY');
		if (empty($paiementTypeId)) {
			$paiementTypeId = $this->getPaymentTypeId('CB');
		}
		if (empty($paiementTypeId)) {
			$paiementTypeId = 6;
		}
		$paiement->paiementid = $paiementTypeId;

		$paymentId = $paiement->create($user, 1);

		if ($paymentId <= 0) {
			$this->error = 'Erreur création paiement fournisseur: '.($paiement->error ?: 'Unknown');
			$this->db->rollback();
			return -1;
		}

		$result = $paiement->addPaymentToBank($user, 'payment_supplier', '(SupplierInvoicePayment)', getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT'), '', '');

		if ($result <= 0) {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_url (fk_bank, url_id, url, label, type)";
			$sql .= " VALUES (".intval($bankLine->rowid).", ".intval($paymentId);
			$sql .= ", '/fourn/paiement/card.php?id=".$paymentId."'";
			$sql .= ", '".$this->db->escape($paiement->ref)."', 'payment_supplier')";
			$this->db->query($sql);

			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_url (fk_bank, url_id, url, label, type)";
			$sql .= " VALUES (".intval($bankLine->rowid).", ".intval($invoice->fk_soc);
			$sql .= ", '/societe/card.php?socid=".$invoice->fk_soc."'";
			$sql .= ", '".$this->db->escape($invoice->thirdparty_name)."', 'company')";
			$this->db->query($sql);
		}

		$this->db->commit();
		return $paymentId;
	}

	/**
	 * Get payment type ID by code
	 * @param string $code Payment type code (PAY, CB, VIR, etc.)
	 * @return int|false
	 */
	private function getPaymentTypeId($code)
	{
		$sql = "SELECT id FROM ".MAIN_DB_PREFIX."c_paiement";
		$sql .= " WHERE code = '".$this->db->escape($code)."'";
		$sql .= " AND active = 1";

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) > 0) {
			$obj = $this->db->fetch_object($resql);
			return intval($obj->id);
		}
		return false;
	}

	/**
	 * Get suggested matches for a bank line (for manual reconciliation UI)
	 * @param object $bankLine Bank line object
	 * @param int $limit Max suggestions
	 * @return array Array of potential invoice matches
	 */
	public function getSuggestedMatches($bankLine, $limit = 5)
	{
		$suggestions = array();
		$amount = floatval($bankLine->amount);
		$tolerance = 5.00; // 5€ tolerance for suggestions

		if ($amount > 0) {
			// Customer invoices
			$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.fk_soc, f.datef,";
			$sql .= " s.nom as thirdparty_name, 'customer' as invoice_type,";
			$sql .= " ABS(f.total_ttc - ".floatval($amount).") as amount_diff";
			$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " WHERE f.fk_statut = 1 AND f.paye = 0";
			$sql .= " AND ABS(f.total_ttc - ".floatval($amount).") < ".$tolerance;
			$sql .= " ORDER BY amount_diff ASC";
			$sql .= " LIMIT ".intval($limit);
		} else {
			// Supplier invoices
			$sql = "SELECT f.rowid, f.ref, f.ref_supplier, f.total_ttc, f.fk_soc, f.datef,";
			$sql .= " s.nom as thirdparty_name, 'supplier' as invoice_type,";
			$sql .= " ABS(f.total_ttc - ".floatval(abs($amount)).") as amount_diff";
			$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
			$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
			$sql .= " WHERE f.fk_statut = 1 AND f.paye = 0";
			$sql .= " AND ABS(f.total_ttc - ".floatval(abs($amount)).") < ".$tolerance;
			$sql .= " ORDER BY amount_diff ASC";
			$sql .= " LIMIT ".intval($limit);
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$obj->match_confidence = max(0, 100 - intval($obj->amount_diff * 20));
				$suggestions[] = $obj;
			}
		}

		return $suggestions;
	}

	/**
	 * Cron job method - sync last 48 hours
	 * @return int 0 on success, -1 on error
	 */
	public function cronSyncTransactions()
	{
		global $conf;

		$bankAccountId = getDolGlobalInt('PAYPALSYNC_BANK_ACCOUNT', 0);
		if (empty($bankAccountId)) {
			$this->error = 'Aucun compte bancaire configuré pour PayPal Sync';
			return -1;
		}

		// PayPal Transaction Search has ~3h indexing latency: ask for data
		// up to (now - 3h) to avoid HTTP 404. Use last sync as start if
		// available (with a 4h overlap as safety margin), otherwise default
		// to last 48 hours.
		$endTS = time() - 3 * 3600;
		$endDate = gmdate('Y-m-d\TH:i:s\Z', $endTS);

		$lastSync = getDolGlobalString('PAYPALSYNC_LAST_SYNC', '');
		if (!empty($lastSync)) {
			$startTS = strtotime($lastSync) - 4 * 3600;
		} else {
			$startTS = strtotime('-48 hours');
		}
		if ($startTS >= $endTS) {
			// Nothing new to fetch yet (last sync too recent vs PayPal latency)
			return 0;
		}
		$startDate = gmdate('Y-m-d\TH:i:s\Z', $startTS);

		$results = $this->syncToDolibarr($startDate, $endDate, $bankAccountId);

		if (!empty($results['errors'])) {
			$this->error = implode('; ', $results['errors']);
			return -1;
		}

		dol_syslog("PaypalSync cron: fetched=".$results['total_fetched']
			." imported=".$results['imported']
			." duplicates=".$results['skipped_duplicate']
			." skipped=".$results['skipped_status'], LOG_INFO);

		return 0;
	}
}
