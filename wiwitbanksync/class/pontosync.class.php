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
 * \file       class/pontosync.class.php
 * \ingroup    wiwitbanksync
 * \brief      Bank synchronization (Enable Banking, PayPal, Stripe) and auto-reconciliation class
 *             NEW ARCHITECTURE: Uses staging table before reconciliation
 */

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/fournisseur.facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
require_once DOL_DOCUMENT_ROOT.'/fourn/class/paiementfourn.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';

require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/chargesociales.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/sociales/class/paymentsocialcontribution.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/tva.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/tva/class/paymentvat.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/salary.class.php';
require_once DOL_DOCUMENT_ROOT.'/salaries/class/paymentsalary.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/comm/propal/class/propal.class.php';
dol_include_once('/wiwitbanksync/class/banksyncapi.class.php');
dol_include_once('/wiwitbanksync/class/banksync_rule.class.php');
dol_include_once('/wiwitbanksync/lib/wiwitbanksync.lib.php');

class PontoSync
{
	const STATUS_PENDING = 'pending';
	const STATUS_RECONCILED = 'reconciled';
	const STATUS_IGNORED = 'ignored';
	/** Marque d'une opération délettrée à la main : le lettrage automatique ne la reprend plus */
	const MATCH_INFO_UNRECONCILED = 'unreconciled';
	const PAYMENT_TYPE_VIR = 2;
	const BANK_TYPE_VIR = 6;
	/** Référence fournisseur tronquée par la banque : longueur minimale du fragment cherché dans le libellé */
	const TRUNCATED_REF_MIN_LEN = 6;
	/** Lettrage automatique « tiers + montant » : la facture doit dater d'au plus N jours avant l'opération… */
	const AUTO_MATCH_DAYS_BEFORE = 90;
	/** … et d'au plus N jours après (paiement anticipé) */
	const AUTO_MATCH_DAYS_AFTER = 7;
	/** Écriture bancaire déjà saisie à la main : écart de date toléré avec l'opération importée */
	const EXISTING_LINE_DAYS = 10;

	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Error message
	 */
	public $error = '';

	/**
	 * @var array Errors array
	 */
	public $errors = array();

	/**
	 * @var BankSyncApi Fournisseurs (Enable Banking, PayPal), choisis par l'identifiant du compte
	 */
	private $api;

	/**
	 * @var array Opérations déjà rapprochées d'une ligne Ponto pendant la synchro en cours
	 */
	private $pontoOverlapClaimed = array();

	/**
	 * @var array|null Cached rules for current sync run
	 */
	private $cachedRules = null;

	/**
	 * @var array Sync statistics
	 */
	public $stats = array(
		'imported' => 0,
		'auto_reconciled' => 0,
		'manual_required' => 0,
		'skipped' => 0,
		'errors' => 0
	);

	/**
	 * @var string Output message for cron jobs
	 */
	public $output = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->api = new BankSyncApi($db);
	}

	/**
	 * Sync all configured bank accounts
	 * Called by cron job - returns integer for cron compatibility
	 *
	 * @param string $mode Sync mode: 'fresh' (quick) or 'full' (verify all)
	 * @return int 0 on success, -1 on error (for cron compatibility)
	 */
	public function syncAllAccounts($mode = 'fresh')
	{
		$result = $this->syncAllAccountsWithDetails($mode);

		if (!$result['success'] && !empty($result['error'])) {
			$this->error = $result['error'];
			$this->output = $this->error;
			return -1;
		}

		$this->output = sprintf(
			"Mode: %s | Comptes: %d | Importées: %d | Lettrées: %d",
			$mode,
			$result['accounts_synced'],
			$result['transactions_imported'],
			$result['auto_reconciled']
		);
		if (!empty($result['warnings'])) {
			$this->output .= ' | Warnings: '.implode(' ; ', $result['warnings']);
		}

		dol_syslog("WiwitBankSync: syncAllAccounts completed - " . $this->output, LOG_INFO);

		return 0;
	}

	/**
	 * Sync all configured bank accounts - returns detailed array
	 * Use this for UI calls where you need detailed results
	 *
	 * @param string $mode 'full' (tâche quotidienne : vérifie aussi l'expiration des consentements) ou autre
	 * @return array Result array with 'success', 'accounts_synced', 'transactions_imported', 'auto_reconciled', 'error'
	 */
	public function syncAllAccountsWithDetails($mode = 'fresh')
	{
		$result = array(
			'success' => false,
			'accounts_synced' => 0,
			'transactions_imported' => 0,
			'auto_reconciled' => 0,
			'error' => '',
			'warnings' => array(),
			'mode' => $mode
		);

		if (!$this->api->isConfigured()) {
			$result['error'] = $this->api->error;
			return $result;
		}

		dol_syslog("WiwitBankSync: syncAllAccounts starting in '$mode' mode", LOG_INFO);

		$sql = "SELECT ba.rowid, ba.ref, bae.wiwit_ponto_account_id";
		$sql .= " FROM ".MAIN_DB_PREFIX."bank_account as ba";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account_extrafields as bae ON ba.rowid = bae.fk_object";
		$sql .= " WHERE bae.wiwit_ponto_account_id IS NOT NULL AND bae.wiwit_ponto_account_id != ''";
		$sql .= " AND ba.entity IN (".getEntity('bank_account').")";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$result['error'] = $this->db->lasterror();
			return $result;
		}

		while ($obj = $this->db->fetch_object($resql)) {
			$sync_result = $this->syncAccount($obj->rowid, $obj->wiwit_ponto_account_id, $mode);

			if ($sync_result['success']) {
				$result['accounts_synced']++;
				$result['transactions_imported'] += $sync_result['imported'];
				$result['auto_reconciled'] += $sync_result['auto_reconciled'];
			}
			if (!empty($sync_result['warning'])) {
				$result['warnings'][] = $obj->ref.': '.$sync_result['warning'];
			}
			if (!empty($sync_result['error'])) {
				$result['warnings'][] = $obj->ref.': '.$sync_result['error'];
				$this->updateLastSyncError($obj->rowid, $sync_result['error']);
			}
		}
		$this->db->free($resql);

		// On daily full sync, check consent expiration and notify
		if ($mode === 'full') {
			$this->checkAuthorizationExpiration();
		}

		$result['success'] = true;
		return $result;
	}

	/**
	 * Sync a specific bank account
	 *
	 * Une seule lecture de la fenêtre bornée (reprise après Ponto ou 89 jours), sans filtre
	 * de date ni arrêt aux doublons, pour ne pas manquer une opération comptabilisée en
	 * retard. Les doublons sont écartés par l'identifiant d'opération.
	 *
	 * @param int    $bank_account_id Dolibarr bank account ID
	 * @param string $ponto_account_id Identifiant du compte chez Enable Banking ("eb-<IBAN>")
	 * @param string $mode            Conservé pour les appels existants (tâches planifiées, boutons)
	 * @return array Result array with 'success', 'imported', 'auto_reconciled', 'error'
	 */
	public function syncAccount($bank_account_id, $ponto_account_id, $mode = 'fresh')
	{
		dol_syslog("WiwitBankSync: Starting sync for account $ponto_account_id", LOG_INFO);

		// Reset stats and caches
		$this->stats = array(
			'imported' => 0,
			'auto_reconciled' => 0,
			'manual_required' => 0,
			'skipped' => 0,
			'errors' => 0
		);
		$this->cachedRules = null;

		$result = $this->syncAccountFull($bank_account_id, $ponto_account_id, true);
		if (!empty($result['success'])) {
			$this->clearLastSyncError($bank_account_id);
		}
		return $result;
	}

	/**
	 * Full sync method - fetches ALL transactions and uses duplicate detection
	 * Recommended to run 1x/day via cron to catch any missed transactions
	 *
	 * @param int $bank_account_id Dolibarr bank account ID
	 * @param string $ponto_account_id Ponto account ID
	 * @return array Result array
	 */
	private function syncAccountFull($bank_account_id, $ponto_account_id, $check_all = false)
	{
		dol_syslog("WiwitBankSync: FULL sync - fetching all transactions".($check_all ? " (check ALL, no skip)" : " with duplicate detection"), LOG_INFO);

		$result = array(
			'success' => false,
			'imported' => 0,
			'auto_reconciled' => 0,
			'error' => '',
			'mode' => $check_all ? 'check_all' : 'full'
		);

		// Get last sync date to optimize fetching (disabled in check_all mode)
		$last_sync_date = $check_all ? null : $this->getLastSyncDate($bank_account_id);

		// Fetch transactions with pagination
		$page_after = null;
		$max_pages = $check_all ? 200 : 50;
		$consecutive_skipped = 0;
		$skip_threshold = $check_all ? PHP_INT_MAX : 10;

		for ($page = 0; $page < $max_pages; $page++) {
			$params = array('page[limit]' => 100);
			if ($page_after) {
				$params['page[after]'] = $page_after;
			}

			$fullResponse = $this->api->getTransactions($ponto_account_id, $params, true);
			if ($fullResponse === false) {
				$this->error = $this->api->error;
				$result['error'] = $this->api->error;
				// In check_all mode, return what we have so far
				if ($check_all && $this->stats['imported'] > 0) {
					$result['warning'] = $this->api->error;
					break;
				}
				return $result;
			}

			$transactions = isset($fullResponse['data']) ? $fullResponse['data'] : array();

			if (empty($transactions)) {
				break;
			}

			foreach ($transactions as $transaction) {
				$ponto_id = $transaction['id'];

				// Date filter optimization (disabled in check_all mode)
				if ($last_sync_date) {
					$attributes = isset($transaction['attributes']) ? $transaction['attributes'] : $transaction;
					// Date comptable si fournie (Enable Banking) : une opération comptabilisée tard
					// avec une date de valeur ancienne ne doit pas être prise pour une ancienne
					$exec_date = $attributes['bookingDate'] ?? $attributes['valueDate'] ?? $attributes['executionDate'] ?? null;
					if ($exec_date) {
						$trans_date = substr($exec_date, 0, 10);
						$cutoff_date = date('Y-m-d', strtotime($last_sync_date . ' -2 days'));
						if ($trans_date < $cutoff_date) {
							$consecutive_skipped++;
							if ($consecutive_skipped >= $skip_threshold) {
								dol_syslog("WiwitBankSync: Fallback stopping - reached old transactions", LOG_INFO);
								break 2;
							}
							continue;
						}
					}
				}

				$staging_id = $this->importTransaction($bank_account_id, $ponto_account_id, $transaction);

				if ($staging_id > 0) {
					$this->detectAndStoreMatch($staging_id);
					// Apply rules on newly imported transaction only
					$this->applyRulesToTransaction($staging_id, true);
					$consecutive_skipped = 0;
				} elseif ($staging_id === 0) {
					$consecutive_skipped++;
					if ($consecutive_skipped >= $skip_threshold) {
						dol_syslog("WiwitBankSync: Fallback stopping - $skip_threshold consecutive duplicates", LOG_INFO);
						break 2;
					}
				}
			}

			// Use cursor from API pagination metadata (JSON:API standard)
			$next_cursor = $fullResponse['meta']['paging']['after'] ?? null;
			$has_next = !empty($fullResponse['links']['next']);

			if (!$has_next && empty($next_cursor)) {
				break;
			}

			// Use the API-provided cursor, fallback to last transaction ID
			$page_after = !empty($next_cursor) ? $next_cursor : $ponto_id;

			if (count($transactions) < 100 && !$has_next) {
				break;
			}
		}

		// Update last sync date
		$this->updateLastSyncDate($bank_account_id);

		// Auto-reconcile
		$this->autoReconcilePendingTransactions($bank_account_id);

		$result['success'] = true;
		$result['imported'] = $this->stats['imported'];
		$result['auto_reconciled'] = $this->stats['auto_reconciled'];

		return $result;
	}

	/**
	 * Import a single transaction to staging table
	 *
	 * @param int $bank_account_id Dolibarr bank account ID
	 * @param string $ponto_account_id Ponto account ID
	 * @param array $transaction Ponto transaction data
	 * @return int 1 if imported, 0 if skipped, <0 on error
	 */
	public function importTransaction($bank_account_id, $ponto_account_id, $transaction)
	{
		global $user, $conf;

		$ponto_id = $transaction['id'];
		$attributes = isset($transaction['attributes']) ? $transaction['attributes'] : $transaction;

		// Extract transaction data
		$amount = (float) $attributes['amount'];
		if (abs($amount) < 0.001) {
			// Skip zero-amount transactions (informational entries, fees metadata, etc.)
			$this->stats['skipped']++;
			return 0;
		}
		$dateo = $attributes['valueDate'] ?? $attributes['executionDate'];
		$datev = $dateo;
		$label = $attributes['remittanceInformation'] ?? $attributes['description'] ?? '';
		// Ponto API: counterpartAccountReference contains the IBAN, counterpartReference is just a reference
		$counterpart_iban = $attributes['counterpartAccountReference'] ?? $attributes['counterpartReference'] ?? '';
		$counterpart_name = $attributes['counterpartName'] ?? '';
		$remittance_info = $attributes['remittanceInformation'] ?? '';
		$remittance_type = $attributes['remittanceInformationType'] ?? 'unstructured';

		// Passage de Ponto à Enable Banking : ne pas réimporter ce que Ponto a déjà importé
		if ($this->isAlreadyImportedByPonto($bank_account_id, $ponto_account_id, $ponto_id, $dateo, $amount)) {
			$this->stats['skipped']++;
			return 0;
		}

		// Validate IBAN format if present (prevent malformed data from API)
		if (!empty($counterpart_iban)) {
			$counterpart_iban = strtoupper(trim(preg_replace('/[^A-Za-z0-9]/', '', $counterpart_iban)));
			if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{1,30}$/', $counterpart_iban)) {
				// Not a valid IBAN format, store as-is but sanitized
				$counterpart_iban = substr($counterpart_iban, 0, 34);
			}
		}

		// Get cron user fallback
		$user_id = (is_object($user) && $user->id > 0) ? (int) $user->id : $this->getCronUserId();

		// Use INSERT IGNORE to handle race condition on duplicate ponto_id
		$sql = "INSERT IGNORE INTO ".MAIN_DB_PREFIX."wiwitbanksync_transactions (";
		$sql .= "entity, ponto_id, ponto_account_id, fk_account,";
		$sql .= "dateo, datev, amount, label,";
		$sql .= "counterpart_name, counterpart_iban,";
		$sql .= "remittance_info, remittance_type,";
		$sql .= "status, date_import, fk_user_import";
		$sql .= ") VALUES (";
		$sql .= $conf->entity.",";
		$sql .= "'".$this->db->escape($ponto_id)."',";
		$sql .= "'".$this->db->escape($ponto_account_id)."',";
		$sql .= ((int) $bank_account_id).",";
		$dateo_ts = !empty($dateo) ? strtotime($dateo) : false;
		$datev_ts = !empty($datev) ? strtotime($datev) : false;
		if ($dateo_ts === false) {
			$dateo_ts = dol_now(); // Fallback to current time if date parsing fails
		}
		$sql .= "'".$this->db->idate($dateo_ts)."',";
		$sql .= ($datev_ts !== false ? "'".$this->db->idate($datev_ts)."'" : "NULL").",";
		$sql .= ((float) $amount).",";
		$sql .= "'".$this->db->escape($label)."',";
		$sql .= "'".$this->db->escape($counterpart_name)."',";
		$sql .= "'".$this->db->escape($counterpart_iban)."',";
		$sql .= "'".$this->db->escape($remittance_info)."',";
		$sql .= "'".$this->db->escape($remittance_type)."',";
		$sql .= "'".self::STATUS_PENDING."',";
		$sql .= "'".$this->db->idate(dol_now())."',";
		$sql .= ($user_id > 0 ? $user_id : "NULL");
		$sql .= ")";

		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->stats['errors']++;
			return -1;
		}

		$affected_rows = $this->db->affected_rows(null);
		if ($affected_rows == 0) {
			// INSERT IGNORE: duplicate ponto_id, try to update missing IBAN
			$existing_id = $this->isTransactionInStaging($ponto_id, true);
			if ($existing_id > 0 && !empty($counterpart_iban)) {
				$this->updateMissingIBAN($existing_id, $counterpart_iban);
			}
			$this->stats['skipped']++;
			return 0;
		}

		$staging_id = $this->db->last_insert_id(MAIN_DB_PREFIX."wiwitbanksync_transactions");
		$this->stats['imported']++;
		return $staging_id;
	}

	/**
	 * Recouvrement au jour de la bascule (Ponto vers Enable Banking ou PayPal).
	 * Le fournisseur relit à partir du dernier jour couvert par Ponto (ponto_until) ;
	 * jusqu'à ce jour, une opération est ignorée tant qu'il reste une ligne Ponto de même
	 * compte, date et montant qu'aucune opération du fournisseur n'a encore « consommée ».
	 *
	 * @param int    $bank_account_id Compte bancaire Dolibarr
	 * @param string $account_id      Identifiant du compte chez le fournisseur
	 * @param string $transaction_id  Identifiant de l'opération chez le fournisseur
	 * @param string $dateo           Date de l'opération
	 * @param float  $amount          Montant
	 * @return bool true si l'opération est déjà présente via Ponto
	 */
	private function isAlreadyImportedByPonto($bank_account_id, $account_id, $transaction_id, $dateo, $amount)
	{
		$prefix = substr((string) $transaction_id, 0, 3);
		if (!in_array($prefix, array(EnableBankingAPI::ID_PREFIX, PaypalBankApi::ID_PREFIX), true)) {
			return false;
		}
		$pontoUntil = $this->api->getPontoUntil($account_id);
		$day = substr((string) $dateo, 0, 10);
		if (empty($pontoUntil) || $day === '' || $day > $pontoUntil) {
			return false;
		}

		$where = " WHERE fk_account = ".((int) $bank_account_id);
		$where .= " AND dateo = '".$this->db->escape($day)."'";
		$where .= " AND ABS(amount - (".((float) $amount).")) < 0.005";
		$where .= " AND entity = ".((int) $GLOBALS['conf']->entity);
		$ponto = "NOT LIKE '".$this->db->escape(EnableBankingAPI::ID_PREFIX)."%' AND ponto_id NOT LIKE '".$this->db->escape(PaypalBankApi::ID_PREFIX)."%'";
		$ponto .= " AND ponto_id NOT LIKE '".$this->db->escape(StripeBankApi::ID_PREFIX)."%'";

		$count = array();
		foreach (array('ponto' => $ponto, 'eb' => "LIKE '".$this->db->escape($prefix)."%'") as $source => $cond) {
			$resql = $this->db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions".$where." AND ponto_id ".$cond);
			$obj = $resql ? $this->db->fetch_object($resql) : null;
			$count[$source] = $obj ? (int) $obj->nb : 0;
		}

		$key = $bank_account_id.'|'.$day.'|'.number_format((float) $amount, 2, '.', '');
		$claimed = isset($this->pontoOverlapClaimed[$key]) ? $this->pontoOverlapClaimed[$key] : 0;
		if ($count['ponto'] > $count['eb'] + $claimed) {
			$this->pontoOverlapClaimed[$key] = $claimed + 1;
			dol_syslog("WiwitBankSync: ".$transaction_id." already imported by Ponto (".$day." ".$amount.")", LOG_INFO);
			return true;
		}
		return false;
	}

	/**
	 * Get cron user ID (fallback when $user is null in cron context)
	 *
	 * @return int User ID (1 = admin fallback)
	 */
	private function getCronUserId()
	{
		return 1;
	}

	/**
	 * Detect match for a transaction and store the suggestion
	 *
	 * @param int $staging_id Staging table rowid
	 * @return int 1 if match found, 0 if no match
	 */
	public function detectAndStoreMatch($staging_id)
	{
		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			return 0;
		}

		$is_structured = ($trans['remittance_type'] === 'structured');
		$match_label = !empty($trans['remittance_info']) ? $trans['remittance_info'] : $trans['label'];
		$match = $this->findMatch(
			$trans['amount'],
			$match_label,
			$trans['counterpart_iban'],
			$is_structured,
			$this->matchContext($trans)
		);

		if ($match && isset($match['invoice_id']) && $match['invoice_id'] > 0) {
			// Méthode d'appariement, affichée en badge dans la liste (ogm, reference, reference_truncated,
			// iban_amount, creditor_amount, name_amount)
			$match_type = !empty($match['match_method']) ? $match['match_method'] : 'amount';

			// Store suggestion in staging table
			$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
			$sql .= " suggested_match_type = '".$this->db->escape($match['type'].'_invoice')."',";
			$sql .= " suggested_match_id = ".((int) $match['invoice_id']).",";
			$sql .= " suggested_match_info = '".$this->db->escape($match_type)."'";
			$sql .= " WHERE rowid = ".((int) $staging_id);

			if (!$this->db->query($sql)) {
				dol_syslog('WiwitBankSync::detectAndStoreMatch SQL error: '.$this->db->lasterror(), LOG_ERR);
				return 0;
			}
			return 1;
		}

		return 0;
	}

	/**
	 * Auto-reconcile pending transactions for a bank account
	 * Uses SELECT FOR UPDATE to prevent concurrent reconciliation of the same transaction
	 *
	 * @param int $bank_account_id Bank account ID (0 for all)
	 * @return int Number of auto-reconciled transactions
	 */
	public function autoReconcilePendingTransactions($bank_account_id = 0)
	{
		global $conf;

		$count = 0;
		$transactions = $this->getPendingTransactions($bank_account_id);
		// Ordre chronologique : la ligne la plus ancienne choisit d'abord parmi les factures impayées,
		// sinon un débit de juin prend la facture d'avril avant que le débit d'avril ne soit examiné
		usort($transactions, function ($a, $b) {
			return ((int) $a['dateo'] <=> (int) $b['dateo']) ?: ((int) $a['rowid'] <=> (int) $b['rowid']);
		});

		foreach ($transactions as $trans) {
			// Lock the transaction row to prevent concurrent reconciliation
			$sql_lock = "SELECT rowid, status FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
			$sql_lock .= " WHERE rowid = ".((int) $trans['rowid']);
			$sql_lock .= " AND status = '".self::STATUS_PENDING."'";
			$sql_lock .= " AND (suggested_match_info IS NULL OR suggested_match_info <> '".self::MATCH_INFO_UNRECONCILED."')";
			$sql_lock .= " AND entity = ".$conf->entity;
			$sql_lock .= " FOR UPDATE";

			$this->db->begin();
			$resql = $this->db->query($sql_lock);
			if (!$resql || $this->db->num_rows($resql) == 0) {
				// Transaction already processed by another process
				if ($resql) {
					$this->db->free($resql);
				}
				$this->db->commit();
				continue;
			}
			$this->db->free($resql);

			// tryAutoReconcile runs inside the transaction so the FOR UPDATE lock
			// protects against concurrent reconciliation of the same row
			$result = $this->tryAutoReconcile($trans);
			if ($result > 0) {
				$this->stats['auto_reconciled']++;
				$count++;
			}
			$this->db->commit();
		}

		return $count;
	}

	/**
	 * Try to auto-reconcile a single transaction with enabled document types
	 * When toggle is ON: auto-reconcile
	 * When toggle is OFF: store suggestion (semi-automatic mode)
	 *
	 * @param array $trans Transaction data
	 * @return int >0 if reconciled, 0 if no match or suggestion stored, <0 on error
	 */
	private function tryAutoReconcile($trans)
	{
		$is_structured = ($trans['remittance_type'] === 'structured');
		$is_incoming = $trans['amount'] > 0;
		$abs_amount = abs($trans['amount']);
		$match_label = !empty($trans['remittance_info']) ? $trans['remittance_info'] : $trans['label'];

		// For INCOMING payments (+)
		if ($is_incoming) {
			// 1. Try customer invoices
			$match = $this->findCustomerMatch(
				$abs_amount,
				$match_label,
				$trans['counterpart_iban'],
				$is_structured,
				$this->matchContext($trans)
			);

			// If match found with invoice_id (levels 1-3)
			if ($match && isset($match['invoice_id'])) {
				dol_syslog("WiwitBankSync: Customer match found - method=".$match['match_method']." invoice_id=".$match['invoice_id']." auto=".$match['auto'], LOG_DEBUG);

				if ($match['auto'] && $this->isReconciliationTypeEnabled('CUSTOMER_INVOICE')) {
					// Full auto: reconcile immediately
					return $this->reconcileWithInvoice($trans['rowid'], $match['invoice_id'], 'customer');
				} else {
					// Semi-auto: store suggestion for manual confirmation
					$this->setSuggestedMatch($trans['rowid'], 'customer_invoice', $match['invoice_id'], $match['match_method']);
					return 0;
				}
			}

			// 2. Try orders (using same matching methods as invoices)
			$order_match = $this->findOrderMatch($abs_amount, $match_label, $trans['counterpart_iban']);
			if ($order_match && isset($order_match['order_id'])) {
				if ($order_match['auto'] && $this->isReconciliationTypeEnabled('ORDER')) {
					return $this->reconcileWithOrder($trans['rowid'], $order_match['order_id']);
				} else {
					$this->setSuggestedMatch($trans['rowid'], 'order', $order_match['order_id'], $order_match['match_method']);
					return 0;
				}
			}

			// 3. Try proposals (using same matching methods as invoices)
			$propal_match = $this->findPropalMatch($abs_amount, $match_label, $trans['counterpart_iban']);
			if ($propal_match && isset($propal_match['propal_id'])) {
				if ($propal_match['auto'] && $this->isReconciliationTypeEnabled('PROPAL')) {
					return $this->reconcileWithPropal($trans['rowid'], $propal_match['propal_id']);
				} else {
					$this->setSuggestedMatch($trans['rowid'], 'propal', $propal_match['propal_id'], $propal_match['match_method']);
					return 0;
				}
			}

			// 4. Remboursement d'un avoir fournisseur (crédit en banque venant d'un fournisseur)
			$cn_match = $this->findSupplierCreditNoteMatch($abs_amount, $match_label, $trans['counterpart_iban'], $this->matchContext($trans));
			if ($cn_match && isset($cn_match['invoice_id'])) {
				dol_syslog("WiwitBankSync: Supplier credit note refund found - method=".$cn_match['match_method']." invoice_id=".$cn_match['invoice_id']." auto=".$cn_match['auto'], LOG_DEBUG);
				if ($cn_match['auto'] && $this->isReconciliationTypeEnabled('SUPPLIER_INVOICE')) {
					return $this->reconcileWithInvoice($trans['rowid'], $cn_match['invoice_id'], 'supplier');
				} else {
					$this->setSuggestedMatch($trans['rowid'], 'supplier_invoice', $cn_match['invoice_id'], $cn_match['match_method']);
					return 0;
				}
			}
		}
		// For OUTGOING payments (-)
		else {
			// 1. Try supplier invoices
			$match = $this->findSupplierMatch(
				$abs_amount,
				$match_label,
				$trans['counterpart_iban'],
				$is_structured,
				$this->matchContext($trans)
			);

			// If match found with invoice_id
			if ($match && isset($match['invoice_id'])) {
				dol_syslog("WiwitBankSync: Supplier match found - method=".$match['match_method']." invoice_id=".$match['invoice_id']." auto=".$match['auto'], LOG_DEBUG);

				if ($match['auto'] && $this->isReconciliationTypeEnabled('SUPPLIER_INVOICE')) {
					// Full auto: reconcile immediately
					return $this->reconcileWithInvoice($trans['rowid'], $match['invoice_id'], 'supplier');
				} else {
					// Semi-auto: store suggestion for manual confirmation
					$this->setSuggestedMatch($trans['rowid'], 'supplier_invoice', $match['invoice_id'], $match['match_method']);
					return 0;
				}
			}

			// Note: Salaries, VAT, Social contributions are only shown in manual reconciliation page
			// They are not auto-reconciled due to high risk of false positives
		}

		// 4 bis. Écriture bancaire déjà saisie dans Dolibarr (paiement de note de frais, saisie manuelle…) :
		// même compte, même montant, à moins de EXISTING_LINE_DAYS jours, pas créée par le module, seule candidate
		$existing = $this->findExistingBankLine($trans);
		if ($existing) {
			return ($this->linkToExistingBankLine($trans['rowid'], $existing['rowid']) > 0) ? 1 : 0;
		}

		// 5. Try internal transfers (both directions)
		$transferMatch = $this->findInternalTransferMatch($trans['rowid']);
		if ($transferMatch) {
			if (!empty($transferMatch['single_side'])) {
				// Counterpart IBAN matches a Dolibarr bank account not in Ponto.
				// Compte synchronisé par le module (banque, PayPal, Stripe) : son côté du virement
				// arrivera par sa propre synchro, qui fera le virement à deux côtés. Le créer ici
				// écrirait une ligne que l'opération de ce compte ne retrouverait plus (doublon).
				if ($this->isReconciliationTypeEnabled('TRANSFER') && !$this->isSyncedAccount($transferMatch['fk_account'])) {
					return $this->createSingleSideTransfer($trans['rowid'], $transferMatch['fk_account']);
				} else {
					$this->setSuggestedMatch($trans['rowid'], 'internal_transfer_single', $transferMatch['fk_account']);
					return 0;
				}
			} else {
				// Both sides are in staging (both accounts synced via Ponto)
				if ($this->isReconciliationTypeEnabled('TRANSFER')) {
					if ($trans['amount'] < 0) {
						return $this->createInternalTransfer($trans['rowid'], $transferMatch['rowid']);
					} else {
						return $this->createInternalTransfer($transferMatch['rowid'], $trans['rowid']);
					}
				} else {
					$this->setSuggestedMatch($trans['rowid'], 'internal_transfer', $transferMatch['rowid']);
					return 0;
				}
			}
		}

		return 0;
	}

	/**
	 * Compte bancaire Dolibarr lié à un fournisseur du module (Enable Banking, PayPal, Stripe)
	 *
	 * @param int $bank_account_id
	 * @return bool
	 */
	private function isSyncedAccount($bank_account_id)
	{
		$sql = "SELECT wiwit_ponto_account_id FROM ".MAIN_DB_PREFIX."bank_account_extrafields WHERE fk_object = ".((int) $bank_account_id);
		$resql = $this->db->query($sql);
		$obj = $resql ? $this->db->fetch_object($resql) : null;
		return $obj && BankSyncApi::isProviderId((string) $obj->wiwit_ponto_account_id);
	}

	/**
	 * Check if transaction exists in staging table
	 *
	 * @param string $ponto_id Ponto transaction ID
	 * @param bool $return_id If true, return rowid instead of boolean
	 * @return bool|int Boolean or rowid if $return_id is true
	 */
	private function isTransactionInStaging($ponto_id, $return_id = false)
	{
		global $conf;

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
		$sql .= " WHERE ponto_id = '".$this->db->escape($ponto_id)."'";
		$sql .= " AND entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) > 0) {
			if ($return_id) {
				$obj = $this->db->fetch_object($resql);
				$this->db->free($resql);
				return (int) $obj->rowid;
			}
			$this->db->free($resql);
			return true;
		}
		if ($resql) {
			$this->db->free($resql);
		}
		return $return_id ? 0 : false;
	}

	/**
	 * Update counterpart_iban for a transaction if it was missing
	 *
	 * @param int $staging_id Staging table rowid
	 * @param string $iban New IBAN value
	 * @return int 1 if updated, 0 if not needed
	 */
	private function updateMissingIBAN($staging_id, $iban)
	{
		global $conf;

		$iban_clean = trim($iban);
		if (empty($iban_clean)) {
			return 0;
		}

		// Only update if current counterpart_iban is empty
		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
		$sql .= " SET counterpart_iban = '".$this->db->escape($iban_clean)."'";
		$sql .= " WHERE rowid = ".(int) $staging_id;
		$sql .= " AND (counterpart_iban IS NULL OR counterpart_iban = '')";
		$sql .= " AND entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if ($resql) {
			return $this->db->affected_rows($resql) > 0 ? 1 : 0;
		}
		dol_syslog('WiwitBankSync::updateMissingIBAN: SQL error: '.$this->db->lasterror(), LOG_ERR);
		return 0;
	}

	/**
	 * Find thirdparty by matching transaction data against wiwitbanksync_thirdparty_match table
	 *
	 * @param string $iban Counterpart IBAN
	 * @param string $label Transaction label (remittance info or description)
	 * @return int Thirdparty ID (fk_soc) or 0 if not found
	 */
	public function findThirdPartyByTransaction($iban, $label, $counterpart_name = '')
	{
		global $conf;

		$table = MAIN_DB_PREFIX.'wiwitbanksync_thirdparty_match';

		// Priority 1: Match by IBAN (most reliable)
		if (!empty($iban)) {
			$iban_clean = self::normalizeIBAN($iban);
			$sql = "SELECT fk_soc, auto_reconcile FROM ".$table;
			$sql .= " WHERE match_type = 'iban'";
			$sql .= " AND match_value = '".$this->db->escape($iban_clean)."'";
			$sql .= " AND active = 1";
			$sql .= " AND entity = ".((int) $conf->entity);
			$sql .= " LIMIT 1";

			$resql = $this->db->query($sql);
			if ($resql && $this->db->num_rows($resql) > 0) {
				$obj = $this->db->fetch_object($resql);
				dol_syslog('WiwitBankSync: Thirdparty matched by IBAN '.$iban_clean.' => socid='.$obj->fk_soc.' auto='.$obj->auto_reconcile, LOG_INFO);
				return array('socid' => (int) $obj->fk_soc, 'auto_reconcile' => (int) $obj->auto_reconcile, 'method' => 'iban');
			}
		}

		// Priority 2: Match by creditor ID (for SEPA direct debits)
		if (!empty($label)) {
			if (preg_match('/\b([A-Z]{2}\d{2}[A-Z]{3}\d+)\b/', $label, $cred_matches)) {
				$sql = "SELECT fk_soc, auto_reconcile FROM ".$table;
				$sql .= " WHERE match_type = 'creditor_id'";
				$sql .= " AND match_value = '".$this->db->escape($cred_matches[1])."'";
				$sql .= " AND active = 1";
				$sql .= " AND entity = ".((int) $conf->entity);
				$sql .= " LIMIT 1";

				$resql = $this->db->query($sql);
				if ($resql && $this->db->num_rows($resql) > 0) {
					$obj = $this->db->fetch_object($resql);
					dol_syslog('WiwitBankSync: Thirdparty matched by creditor_id '.$cred_matches[1].' => socid='.$obj->fk_soc.' auto='.$obj->auto_reconcile, LOG_INFO);
					return array('socid' => (int) $obj->fk_soc, 'auto_reconcile' => (int) $obj->auto_reconcile, 'method' => 'creditor');
				}
			}
		}

		// Priority 3: critère « nom » (onglet Synchro bancaire du tiers, ou appris d'un lettrage manuel) :
		// la valeur doit apparaître, en début de mot, dans le nom de contrepartie ou dans le libellé.
		// C'est le seul critère possible pour un paiement par carte (ni IBAN ni identifiant créancier,
		// seul le nom du commerçant figure dans le libellé). Le critère le plus long l'emporte.
		$haystack = self::normalizeForNameMatch($counterpart_name.' '.$label);
		if ($haystack !== '') {
			$sql = "SELECT fk_soc, match_value, auto_reconcile FROM ".$table;
			$sql .= " WHERE match_type = 'name'";
			$sql .= " AND active = 1";
			$sql .= " AND entity = ".((int) $conf->entity);
			$resql = $this->db->query($sql);
			$best = null;
			$best_needle = '';
			if ($resql) {
				while ($obj = $this->db->fetch_object($resql)) {
					$needle = self::normalizeForNameMatch($obj->match_value);
					if (strlen($needle) < 3 || strlen($needle) <= strlen($best_needle)) {
						continue;
					}
					if (strpos(' '.$haystack, ' '.$needle) !== false) {
						$best = $obj;
						$best_needle = $needle;
					}
				}
				$this->db->free($resql);
			}
			if ($best) {
				dol_syslog('WiwitBankSync: Thirdparty matched by name "'.$best->match_value.'" => socid='.$best->fk_soc.' auto='.$best->auto_reconcile, LOG_INFO);
				return array('socid' => (int) $best->fk_soc, 'auto_reconcile' => (int) $best->auto_reconcile, 'method' => 'name');
			}
		}

		return 0;
	}

	/**
	 * Forme comparable d'un nom pour le critère « nom » : majuscules sans accent, un espace entre les mots.
	 *
	 * @param  string $s
	 * @return string
	 */
	public static function normalizeForNameMatch($s)
	{
		$s = strtoupper(dol_string_unaccent((string) $s));
		return trim(preg_replace('/[^A-Z0-9]+/', ' ', $s));
	}

	/**
	 * Factures impayées d'un tiers dont le reste à payer vaut exactement le montant de l'opération
	 * (paiements, acomptes et avoirs déduits). Triées par proximité de date avec l'opération quand
	 * elle est connue, sinon de la plus ancienne à la plus récente.
	 *
	 * @param  int    $socid  Tiers
	 * @param  float  $amount Montant absolu de l'opération
	 * @param  string $type   'customer' ou 'supplier'
	 * @param  int    $dateo  Date de l'opération (timestamp), 0 si inconnue
	 * @return array          Objets Facture ou FactureFournisseur
	 */
	private function findUnpaidInvoicesByThirdPartyAndAmount($socid, $amount, $type = 'customer', $dateo = 0)
	{
		global $conf;

		$is_customer = ($type == 'customer');
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX.($is_customer ? "facture" : "facture_fourn");
		$sql .= " WHERE fk_soc = ".((int) $socid);
		$sql .= " AND fk_statut = 1"; // STATUS_VALIDATED
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " AND paye = 0";
		$sql .= " ORDER BY datef ASC, rowid ASC LIMIT 50";

		$resql = $this->db->query($sql);
		if (!$resql) {
			return array();
		}
		$list = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoice = $is_customer ? new Facture($this->db) : new FactureFournisseur($this->db);
			if ($invoice->fetch($obj->rowid) > 0 && $this->amountMatchesRemainToPay($invoice, $amount)) {
				dol_syslog('WiwitBankSync: Found '.$type.' invoice '.$invoice->ref.' by remaining amount for socid='.$socid.' amount='.$amount, LOG_INFO);
				$list[] = $invoice;
			}
		}
		$this->db->free($resql);

		if ($dateo > 0 && count($list) > 1) {
			usort($list, function ($a, $b) use ($dateo) {
				$da = abs((int) $a->date - $dateo);
				$db = abs((int) $b->date - $dateo);
				return ($da == $db) ? ((int) $a->date <=> (int) $b->date) : ($da <=> $db);
			});
		}

		return $list;
	}

	/**
	 * Niveau 3 : tiers reconnu par un critère (IBAN, identifiant créancier SEPA ou nom), puis facture
	 * impayée du tiers soldée par le montant. « Proche » = la facture date d'au plus
	 * AUTO_MATCH_DAYS_BEFORE jours avant l'opération ou AUTO_MATCH_DAYS_AFTER jours après.
	 *  - une seule facture possible : lettrage automatique si elle est proche et si le critère
	 *    l'autorise, sinon simple proposition ;
	 *  - plusieurs factures : la plus proche est proposée si elle est proche, sinon rien
	 *    (une facture de 9 € d'octobre ne doit pas solder un débit de 9 € d'avril).
	 *
	 * @param  float  $amount  Montant absolu
	 * @param  string $label   Libellé d'appariement (communication ou libellé)
	 * @param  string $iban    IBAN de contrepartie
	 * @param  array  $context matchContext()
	 * @param  string $type    'customer' ou 'supplier'
	 * @return array|null
	 */
	private function findInvoiceByThirdPartyCriteria($amount, $label, $iban, $context, $type)
	{
		$haystack = trim($label.' '.(string) ($context['label'] ?? '').' '.(string) ($context['remittance_info'] ?? ''));
		$tp_match = $this->findThirdPartyByTransaction($iban, $haystack, (string) ($context['counterpart_name'] ?? ''));
		if (!is_array($tp_match) || $tp_match['socid'] <= 0) {
			return null;
		}
		$dateo = !empty($context['dateo']) ? (int) $context['dateo'] : 0;
		$candidates = $this->findUnpaidInvoicesByThirdPartyAndAmount($tp_match['socid'], $amount, $type, $dateo);
		$choice = $this->chooseAmongCandidates($candidates, $dateo, !empty($tp_match['auto_reconcile']));
		if (!$choice) {
			return null;
		}
		dol_syslog('WiwitBankSync: '.$type.' match by thirdparty '.$tp_match['method'].' socid='.$tp_match['socid'].' invoice='.$choice['invoice']->ref.' candidates='.count($candidates).' auto='.(int) $choice['auto'], LOG_INFO);

		return array(
			'level' => 3,
			'auto' => $choice['auto'],
			'match_method' => $tp_match['method'].'_amount',
			'type' => $type,
			'invoice' => $choice['invoice'],
			'invoice_id' => $choice['invoice']->id
		);
	}

	/**
	 * Choix parmi plusieurs factures soldées par le même montant : la plus proche de la date de l'opération.
	 * Lettrage automatique seulement si elle est seule et proche (invoiceDateNearTransaction) ; plusieurs
	 * candidates dont aucune n'est proche : rien à proposer.
	 *
	 * @param  array $candidates   Objets Facture ou FactureFournisseur
	 * @param  int   $dateo        Date de l'opération (timestamp), 0 si inconnue
	 * @param  bool  $auto_allowed Le critère ou le réglage autorise-t-il le lettrage automatique ?
	 * @return array|null          array('invoice' => objet, 'auto' => bool, 'count' => int)
	 */
	private function chooseAmongCandidates($candidates, $dateo, $auto_allowed)
	{
		if (empty($candidates)) {
			return null;
		}
		$candidates = array_values($candidates);
		if ($dateo > 0 && count($candidates) > 1) {
			usort($candidates, function ($a, $b) use ($dateo) {
				$da = abs((int) $a->date - $dateo);
				$db = abs((int) $b->date - $dateo);
				return ($da == $db) ? ((int) $a->date <=> (int) $b->date) : ($da <=> $db);
			});
		}
		$invoice = $candidates[0];
		$near = $this->invoiceDateNearTransaction($invoice, $dateo);
		if (count($candidates) > 1 && !$near) {
			dol_syslog('WiwitBankSync: '.count($candidates).' documents of this amount, none near '.dol_print_date($dateo, 'day').', no suggestion', LOG_INFO);
			return null;
		}
		return array('invoice' => $invoice, 'auto' => $auto_allowed && count($candidates) == 1 && $near, 'count' => count($candidates));
	}

	/**
	 * Crédit en banque = remboursement d'un avoir fournisseur ? Avoirs fournisseurs validés non remboursés dont
	 * le reste à rembourser vaut le montant, reconnus :
	 *  1. par leur référence, ou celle de la facture corrigée, entière ou tronquée, dans le libellé
	 *     (le terminal de paiement reprend la référence de la facture d'origine : « WIWIT* FA2610-01 ») ;
	 *  2. sinon par un critère du tiers (IBAN, identifiant créancier, nom), avec les règles de date et
	 *     d'unicité de chooseAmongCandidates().
	 *
	 * @param  float  $amount  Montant absolu du crédit
	 * @param  string $label   Libellé d'appariement
	 * @param  string $iban    IBAN de contrepartie
	 * @param  array  $context matchContext()
	 * @return array|null      Même forme que findSupplierMatch()
	 */
	private function findSupplierCreditNoteMatch($amount, $label, $iban, $context = array())
	{
		$auto_reference = getDolGlobalString('WIWITBANKSYNC_MATCH_REFERENCE', '0') == '1';
		$dateo = !empty($context['dateo']) ? (int) $context['dateo'] : 0;
		$haystack = strtoupper(trim($label.' '.(string) ($context['label'] ?? '').' '.(string) ($context['remittance_info'] ?? '')));
		$tokens = self::labelTokens($haystack);

		$sql = "SELECT f.rowid, f.fk_soc, f.ref_supplier, fs.ref_supplier AS source_ref";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."facture_fourn as fs ON fs.rowid = f.fk_facture_source";
		$sql .= " WHERE f.type = ".FactureFournisseur::TYPE_CREDIT_NOTE;
		$sql .= " AND f.fk_statut = 1 AND f.paye = 0";
		$sql .= " AND f.entity IN (".getEntity('supplier_invoice').")";
		$sql .= " ORDER BY f.datef ASC, f.rowid ASC LIMIT 100";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return null;
		}
		$by_ref = array();
		$by_ref_method = 'reference';
		$all = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$invoice = new FactureFournisseur($this->db);
			if ($invoice->fetch($obj->rowid) <= 0 || abs(abs((float) $invoice->getRemainToPay()) - $amount) >= 0.01) {
				continue;
			}
			$all[] = $invoice;
			foreach (array($obj->ref_supplier, $obj->source_ref) as $ref) {
				$ref = strtoupper(trim((string) $ref));
				if (strlen($ref) < 3) {
					continue;
				}
				if (strpos($haystack, $ref) !== false) {
					$by_ref[$invoice->id] = $invoice;
					break;
				}
				foreach ($tokens as $tok) {
					if (strlen($ref) > strlen($tok) && strpos($ref, $tok) === 0) {
						$by_ref[$invoice->id] = $invoice;
						$by_ref_method = 'reference_truncated';
						break 2;
					}
				}
			}
		}
		$this->db->free($resql);
		if (empty($all)) {
			return null;
		}

		if (!empty($by_ref)) {
			$choice = $this->chooseAmongCandidates($by_ref, $dateo, $auto_reference);
			if ($choice) {
				// Référence trouvée : seule l'unicité compte, pas la proximité de date
				$auto = $auto_reference && $choice['count'] == 1;
				dol_syslog('WiwitBankSync: supplier credit note '.$choice['invoice']->ref.' matched for refund by '.$by_ref_method.' auto='.(int) $auto, LOG_INFO);
				return array(
					'level' => 2,
					'auto' => $auto,
					'match_method' => $by_ref_method,
					'type' => 'supplier',
					'invoice' => $choice['invoice'],
					'invoice_id' => $choice['invoice']->id
				);
			}
		}

		$tp_match = $this->findThirdPartyByTransaction($iban, $haystack, (string) ($context['counterpart_name'] ?? ''));
		if (!is_array($tp_match) || $tp_match['socid'] <= 0) {
			return null;
		}
		$mine = array();
		foreach ($all as $invoice) {
			if ((int) $invoice->socid == (int) $tp_match['socid']) {
				$mine[] = $invoice;
			}
		}
		$choice = $this->chooseAmongCandidates($mine, $dateo, !empty($tp_match['auto_reconcile']));
		if (!$choice) {
			return null;
		}
		dol_syslog('WiwitBankSync: supplier credit note '.$choice['invoice']->ref.' matched for refund by thirdparty '.$tp_match['method'].' auto='.(int) $choice['auto'], LOG_INFO);
		return array(
			'level' => 3,
			'auto' => $choice['auto'],
			'match_method' => $tp_match['method'].'_amount',
			'type' => 'supplier',
			'invoice' => $choice['invoice'],
			'invoice_id' => $choice['invoice']->id
		);
	}

	/**
	 * Fragments d'un libellé pouvant être une référence tronquée : au moins TRUNCATED_REF_MIN_LEN caractères,
	 * avec un chiffre, en majuscules, sans doublon.
	 *
	 * @param  string $label
	 * @return array
	 */
	public static function labelTokens($label)
	{
		$tokens = array();
		foreach (preg_split('/[\s\*\/,;:()]+/', (string) $label) as $tok) {
			$tok = strtoupper(trim($tok, '.-_'));
			if (strlen($tok) >= self::TRUNCATED_REF_MIN_LEN && preg_match('/\d/', $tok) && !in_array($tok, $tokens, true)) {
				$tokens[] = $tok;
			}
		}
		return $tokens;
	}

	/**
	 * La facture date-t-elle d'assez près de l'opération pour un lettrage automatique « tiers + montant » ?
	 *
	 * @param  Facture|FactureFournisseur $invoice
	 * @param  int                        $dateo   Date de l'opération (timestamp), 0 = pas de contrainte
	 * @return bool
	 */
	private function invoiceDateNearTransaction($invoice, $dateo)
	{
		if ($dateo <= 0 || empty($invoice->date)) {
			return true;
		}
		$days = ($dateo - (int) $invoice->date) / 86400; // > 0 : facture antérieure à l'opération
		return $days <= self::AUTO_MATCH_DAYS_BEFORE && $days >= -self::AUTO_MATCH_DAYS_AFTER;
	}

	/**
	 * Auto-learn thirdparty matching criteria from a reconciled transaction
	 * Saves counterpart IBAN and name to the matching table for future auto-matching
	 *
	 * @param int $staging_id Transaction staging ID
	 * @param int $socid Thirdparty ID
	 * @return int Number of criteria learned
	 */
	public function learnThirdPartyMatch($staging_id, $socid)
	{
		global $conf, $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans || $socid <= 0) {
			return 0;
		}

		$learned = 0;
		$table = MAIN_DB_PREFIX.'wiwitbanksync_thirdparty_match';
		$user_id = (is_object($user) && $user->id > 0) ? (int) $user->id : 0;

		// Learn IBAN
		if (!empty($trans['counterpart_iban'])) {
			$iban_clean = self::normalizeIBAN($trans['counterpart_iban']);
			if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{1,30}$/', $iban_clean)) {
				$sql = "INSERT IGNORE INTO ".$table." (entity, fk_soc, match_type, match_value, auto_learned, date_creation, fk_user_creat)";
				$sql .= " VALUES (".((int) $conf->entity).", ".((int) $socid).", 'iban', '".$this->db->escape($iban_clean)."', 1, '".$this->db->idate(dol_now())."', ".$user_id.")";
				if ($this->db->query($sql)) {
					dol_syslog('WiwitBankSync: Auto-learned IBAN '.$iban_clean.' for socid='.$socid, LOG_INFO);
					$learned++;
				}
			}
		}

		// Learn counterpart name
		if (!empty($trans['counterpart_name'])) {
			$name = trim($trans['counterpart_name']);
			if (strlen($name) >= 3) {
				$sql = "INSERT IGNORE INTO ".$table." (entity, fk_soc, match_type, match_value, auto_learned, date_creation, fk_user_creat)";
				$sql .= " VALUES (".((int) $conf->entity).", ".((int) $socid).", 'name', '".$this->db->escape($name)."', 1, '".$this->db->idate(dol_now())."', ".$user_id.")";
				if ($this->db->query($sql)) {
					dol_syslog('WiwitBankSync: Auto-learned name "'.$name.'" for socid='.$socid, LOG_INFO);
					$learned++;
				}
			}
		}

		return $learned;
	}

	/**
	 * Get pending transactions from staging table
	 *
	 * @param int $bank_account_id Bank account ID (0 for all)
	 * @param int $limit Maximum number of transactions (0 for no limit)
	 * @return array Array of transaction records
	 */
	public function getPendingTransactions($bank_account_id = 0, $limit = 0)
	{
		global $conf;

		$transactions = array();

		$sql = "SELECT t.*, ba.ref as account_ref, ba.label as account_label";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON t.fk_account = ba.rowid";
		$sql .= " WHERE t.status = '".self::STATUS_PENDING."'";
		$sql .= " AND t.entity = ".$conf->entity;
		if ($bank_account_id > 0) {
			$sql .= " AND t.fk_account = ".((int) $bank_account_id);
		}
		$sql .= " ORDER BY t.dateo DESC, t.rowid DESC";
		if ($limit > 0) {
			$sql .= " LIMIT ".((int) $limit);
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$transactions[] = $this->buildTransactionArray($obj);
			}
			$this->db->free($resql);
		}

		return $transactions;
	}

	/**
	 * Get a single transaction from staging table
	 *
	 * @param int $rowid Transaction ID
	 * @return array|null Transaction data or null
	 */
	public function getTransaction($rowid)
	{
		global $conf;

		$sql = "SELECT t.*, ba.ref as account_ref, ba.label as account_label";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank_account as ba ON t.fk_account = ba.rowid";
		$sql .= " WHERE t.rowid = ".((int) $rowid);
		$sql .= " AND t.entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if ($resql && $obj = $this->db->fetch_object($resql)) {
			$result = $this->buildTransactionArray($obj);
			$this->db->free($resql);
			return $result;
		}
		if ($resql) {
			$this->db->free($resql);
		}

		return null;
	}

	/**
	 * Build transaction array from DB row object
	 *
	 * @param object $obj Database row
	 * @return array Transaction data
	 */
	/**
	 * Normalize IBAN: uppercase, strip whitespace and separators
	 *
	 * @param string $iban Raw IBAN
	 * @return string Normalized IBAN
	 */
	private static function normalizeIBAN($iban)
	{
		return strtoupper(preg_replace('/[\s\-\.\t\n\r]/', '', $iban));
	}

	private function buildTransactionArray($obj)
	{
		$trans = array(
			'rowid' => $obj->rowid,
			'ponto_id' => $obj->ponto_id,
			'ponto_account_id' => $obj->ponto_account_id,
			'fk_account' => $obj->fk_account,
			'dateo' => $this->db->jdate($obj->dateo),
			'datev' => $this->db->jdate($obj->datev),
			'amount' => $obj->amount,
			'label' => $obj->label,
			'counterpart_name' => $obj->counterpart_name,
			'counterpart_iban' => $obj->counterpart_iban,
			'remittance_info' => $obj->remittance_info,
			'remittance_type' => $obj->remittance_type,
			'status' => $obj->status,
			'date_import' => $this->db->jdate($obj->date_import),
			'account_ref' => $obj->account_ref,
			'account_label' => $obj->account_label,
		);
		// Extended fields (only present in SELECT t.*)
		if (isset($obj->suggested_match_type)) {
			$trans['suggested_match_type'] = $obj->suggested_match_type;
			$trans['suggested_match_id'] = $obj->suggested_match_id;
			$trans['suggested_match_info'] = $obj->suggested_match_info;
			$trans['fk_rule_applied'] = $obj->fk_rule_applied;
			$trans['fk_internal_transfer'] = $obj->fk_internal_transfer;
		}
		return $trans;
	}

	/**
	 * Find matching invoice for a transaction
	 *
	 * @param float $amount Transaction amount
	 * @param string $label Transaction label/remittance info
	 * @param string $iban Counterpart IBAN
	 * @param bool $is_structured Is structured communication
	 * @return array|null Match info or null
	 */
	public function findMatch($amount, $label, $iban, $is_structured = false, $context = array())
	{
		// Determine if customer payment (incoming) or supplier payment (outgoing)
		$is_incoming = $amount > 0;
		$abs_amount = abs($amount);

		if ($is_incoming) {
			$match = $this->findCustomerMatch($abs_amount, $label, $iban, $is_structured, $context);
			if (empty($match['invoice_id'])) {
				$cn_match = $this->findSupplierCreditNoteMatch($abs_amount, $label, $iban, $context);
				if ($cn_match) {
					return $cn_match;
				}
			}
			return $match;
		} else {
			return $this->findSupplierMatch($abs_amount, $label, $iban, $is_structured, $context);
		}
	}

	/**
	 * Contexte d'une opération pour l'appariement : date, libellé brut, communication et nom de contrepartie.
	 *
	 * @param  array $trans Opération (buildTransactionArray)
	 * @return array
	 */
	private function matchContext($trans)
	{
		return array(
			'dateo' => !empty($trans['dateo']) ? (int) $trans['dateo'] : 0,
			'label' => (string) ($trans['label'] ?? ''),
			'remittance_info' => (string) ($trans['remittance_info'] ?? ''),
			'counterpart_name' => (string) ($trans['counterpart_name'] ?? ''),
		);
	}

	/**
	 * Find matching customer invoice
	 *
	 * @param float $amount Absolute amount
	 * @param string $label Transaction label
	 * @param string $iban Counterpart IBAN
	 * @param bool $is_structured Is structured communication
	 * @return array|null Match info
	 */
	/**
	 * Le montant de l'opération solde-t-il exactement la facture ?
	 * Reste à payer Dolibarr : total TTC moins paiements, acomptes et avoirs imputés.
	 * Comparer au total TTC acceptait de repayer une facture déjà partiellement réglée.
	 *
	 * @param Facture|FactureFournisseur $invoice
	 * @param float                      $amount  Montant absolu de l'opération
	 * @return bool
	 */
	private function amountMatchesRemainToPay($invoice, $amount)
	{
		return abs((float) $invoice->getRemainToPay() - abs((float) $amount)) < 0.01;
	}

	private function findCustomerMatch($amount, $label, $iban, $is_structured, $context = array())
	{
		// Check matching method settings
		// Note: We always try to decode OGM for structured communications, regardless of Dolibarr setting
		$auto_ogm = getDolGlobalString('WIWITBANKSYNC_MATCH_OGM', '0') == '1';
		$auto_reference = getDolGlobalString('WIWITBANKSYNC_MATCH_REFERENCE', '0') == '1';
		
		// LEVEL 1: Structured communication (OGM) - Belgian format
		// Try OGM decode even if not flagged as structured (some banks don't set the flag)
		$ogm_value = $this->decodeOGM($label);
		if ($ogm_value) {
			dol_syslog("WiwitBankSync: OGM decoded - label='$label' result=".$ogm_value, LOG_DEBUG);

			$ogm_match = $this->findInvoiceByOGM($ogm_value);

			if ($ogm_match) {
				$invoice = new Facture($this->db);
				$invoice->fetch($ogm_match['invoice_id']);

				$remaining = (float) $invoice->getRemainToPay();
				$amount_match_remain = $this->amountMatchesRemainToPay($invoice, $amount);
				$is_validated = ($invoice->status == Facture::STATUS_VALIDATED);
				dol_syslog("WiwitBankSync: OGM invoice check - ref=".$invoice->ref." status=".$invoice->status." total_ttc=".$invoice->total_ttc." remaining=".$remaining." amount=$amount is_validated=".($is_validated?'yes':'no'), LOG_DEBUG);

				// OGM uniquely identifies the invoice - always propose match, auto only if validated and amount matches
				$auto = $is_validated && $auto_ogm && $amount_match_remain;
				return array(
					'level' => 1,
					'auto' => $auto,
					'match_method' => 'ogm',
					'type' => 'customer',
					'invoice' => $invoice,
					'invoice_id' => $invoice->id
				);
			} else {
				dol_syslog("WiwitBankSync: OGM decoded value=$ogm_value but no matching invoice found", LOG_WARNING);
			}
		}

		// LEVEL 2: Invoice reference in label
		$ref = $this->extractInvoiceRef($label);
		if ($ref) {
			$invoice = new Facture($this->db);
			if ($invoice->fetch(0, $ref) > 0) {
				$is_validated = ($invoice->status == Facture::STATUS_VALIDATED);
				$remaining = (float) $invoice->getRemainToPay();
				$amount_match = $this->amountMatchesRemainToPay($invoice, $amount);
				dol_syslog("WiwitBankSync: Ref match found - ref=".$invoice->ref." status=".$invoice->status." total_ttc=".$invoice->total_ttc." remaining=".$remaining." amount=$amount amount_match=".($amount_match?'yes':'no'), LOG_DEBUG);
				// Ref identifies the invoice - always propose as suggestion, auto only if validated and amount matches
				return array(
					'level' => 2,
					'auto' => $is_validated && $auto_reference && $amount_match,
					'match_method' => 'reference',
					'type' => 'customer',
					'invoice' => $invoice,
					'invoice_id' => $invoice->id
				);
			}
		}


		// LEVEL 3: tiers reconnu par IBAN, identifiant créancier ou nom, puis facture impayée par montant et date
		$tp_invoice = $this->findInvoiceByThirdPartyCriteria($amount, $label, $iban, $context, 'customer');
		if ($tp_invoice) {
			return $tp_invoice;
		}

		// LEVEL 5: No match
		return array(
			'level' => 5,
			'auto' => false,
			'type' => 'customer',
			'suggestions' => array()
		);
	}

	/**
	 * Find matching supplier invoice
	 *
	 * @param float $amount Absolute amount
	 * @param string $label Transaction label
	 * @param string $iban Counterpart IBAN
	 * @param bool $is_structured Is structured communication
	 * @return array|null Match info
	 */
	private function findSupplierMatch($amount, $label, $iban, $is_structured, $context = array())
	{
		// Check matching method settings
		$auto_ogm = getDolGlobalString('WIWITBANKSYNC_MATCH_OGM', '0') == '1';
		$auto_reference = getDolGlobalString('WIWITBANKSYNC_MATCH_REFERENCE', '0') == '1';
		
		// LEVEL 1: Structured reference in extrafield
		if ($is_structured || !empty($label)) {
			$invoice = $this->findSupplierInvoiceByStructuredRef($label);
			if ($invoice) {
				$is_validated = ($invoice->status == FactureFournisseur::STATUS_VALIDATED);
				$amount_match = $this->amountMatchesRemainToPay($invoice, $amount);
				// Always propose match, auto only if validated and amount matches
				return array(
					'level' => 1,
					'auto' => $is_validated && $auto_ogm && $amount_match,
					'match_method' => 'ogm',
					'type' => 'supplier',
					'invoice' => $invoice,
					'invoice_id' => $invoice->id
				);
			}
		}

		// LEVEL 2: Check if any unpaid supplier invoice ref_supplier appears in label
		$invoice = $this->findSupplierInvoiceByRefInLabel($label, $amount);
		if ($invoice) {
			// La référence propose la facture ; le lettrage automatique exige en plus le bon montant
			$is_validated = ($invoice->status == FactureFournisseur::STATUS_VALIDATED);
			return array(
				'level' => 2,
				'auto' => $auto_reference && $is_validated && $this->amountMatchesRemainToPay($invoice, $amount),
				'match_method' => 'reference',
				'type' => 'supplier',
				'invoice' => $invoice,
				'invoice_id' => $invoice->id
			);
		}

		// LEVEL 2 bis: référence fournisseur tronquée par la banque (terminal de paiement : « WIWIT* FA2605-00 »
		// pour FA2605-0054) : un fragment du libellé est le début d'une référence impayée et le montant solde la facture
		$truncated = $this->findSupplierInvoiceByTruncatedRef($label.' '.(string) ($context['label'] ?? ''), $amount, !empty($context['dateo']) ? (int) $context['dateo'] : 0);
		if ($truncated) {
			$invoice = $truncated['invoice'];
			$is_validated = ($invoice->status == FactureFournisseur::STATUS_VALIDATED);
			return array(
				'level' => 2,
				'auto' => $auto_reference && $is_validated && empty($truncated['ambiguous']),
				'match_method' => 'reference_truncated',
				'type' => 'supplier',
				'invoice' => $invoice,
				'invoice_id' => $invoice->id
			);
		}

		// LEVEL 3: tiers reconnu par IBAN, identifiant créancier ou nom, puis facture impayée par montant et date
		$tp_invoice = $this->findInvoiceByThirdPartyCriteria($amount, $label, $iban, $context, 'supplier');
		if ($tp_invoice) {
			return $tp_invoice;
		}

		// LEVEL 5: No match
		return array(
			'level' => 5,
			'auto' => false,
			'type' => 'supplier',
			'suggestions' => array()
		);
	}

	/**
	 * Reconcile a staging transaction with an invoice
	 * Creates payment and bank line, then removes from staging
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $invoice_id Invoice ID
	 * @param string $type 'customer' or 'supplier'
	 * @return int >0 on success, <0 on error
	 */
	public function reconcileWithInvoice($staging_id, $invoice_id, $type)
	{
		global $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		$account = new Account($this->db);
		$account->fetch($trans['fk_account']);

		if ($type == 'customer') {
			$invoice = new Facture($this->db);
		} else {
			$invoice = new FactureFournisseur($this->db);
		}

		if ($invoice->fetch($invoice_id) <= 0) {
			$this->error = 'Invoice not found';
			return -3;
		}

		// Verify invoice is in a valid state for payment
		if ($type == 'customer') {
			if ($invoice->status != Facture::STATUS_VALIDATED) {
				$this->error = 'Invoice is not validated (status='.$invoice->status.')';
				return -3;
			}
		} else {
			if ($invoice->status != FactureFournisseur::STATUS_VALIDATED) {
				$this->error = 'Supplier invoice is not validated (status='.$invoice->status.')';
				return -3;
			}
		}

		$abs_amount = abs($trans['amount']);
		// Avoir (type 2) : le paiement est négatif, Dolibarr crée alors la ligne bancaire de signe opposé
		// (remboursement d'un avoir fournisseur = crédit en banque, avoir client remboursé = débit)
		if ((int) $invoice->type == 2) {
			$abs_amount = -$abs_amount;
		}
		$date = $trans['dateo'];

		$this->db->begin();

		try {
			$result = $this->createPayment($account, $invoice, $abs_amount, $date, $trans['label'], $type);

			if ($result > 0) {
				// Mark transaction as reconciled + clear stale suggestions on same invoice
				$this->markTransactionReconciled($staging_id, $type, $result, $invoice_id);

				// Auto-learn thirdparty matching criteria for future transactions
				$this->learnThirdPartyMatch($staging_id, $invoice->socid);

				$this->db->commit();
				return $result;
			} else {
				$this->db->rollback();
				return -4;
			}
		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -5;
		}
	}

	/**
	 * Lignes de llx_bank créées par le module (paiements, OD, salaires, virements internes…), à ne jamais
	 * proposer comme « écriture déjà saisie ». Recalculées à chaque appel : le module crée des lignes
	 * au fil d'une même exécution (un cache prenait une ligne tout juste créée pour une saisie manuelle).
	 *
	 * @return array rowid => true
	 */
	private function moduleBankLineIds()
	{
		global $conf;

		$t = MAIN_DB_PREFIX.'wiwitbanksync_transactions';
		$ent = " AND t.entity = ".((int) $conf->entity)." AND t.status = '".self::STATUS_RECONCILED."'";
		$sqls = array(
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."paiement p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type IN ('customer', 'order', 'propal')".$ent,
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."paiementfourn p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type = 'supplier'".$ent,
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."payment_various p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type = 'various'".$ent,
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."payment_salary p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type = 'salary'".$ent,
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."paiementcharge p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type = 'socialcontribution'".$ent,
			"SELECT p.fk_bank AS id FROM ".$t." t JOIN ".MAIN_DB_PREFIX."tva p ON p.rowid = t.fk_reconcile_id WHERE t.reconcile_type = 'vat'".$ent,
			"SELECT t.fk_reconcile_id AS id FROM ".$t." t WHERE t.reconcile_type IN ('internal_transfer', 'bank_line')".$ent,
		);
		$ids = array();
		foreach ($sqls as $sql) {
			$resql = $this->db->query($sql);
			if (!$resql) {
				continue; // table absente (module non activé) : on ignore
			}
			while ($obj = $this->db->fetch_object($resql)) {
				if ((int) $obj->id > 0) {
					$ids[(int) $obj->id] = true;
				}
			}
			$this->db->free($resql);
		}
		return $ids;
	}

	/**
	 * Écriture bancaire déjà saisie dans Dolibarr correspondant à une opération importée : même compte,
	 * même montant, date à moins de EXISTING_LINE_DAYS jours, pas créée par le module et pas déjà rattachée.
	 * Une seule candidate, sinon rien (pas de devinette).
	 *
	 * @param  array $trans Opération (buildTransactionArray)
	 * @return array|null   array('rowid', 'dateo', 'label')
	 */
	public function findExistingBankLine($trans)
	{
		if (empty($trans['fk_account']) || empty($trans['dateo'])) {
			return null;
		}
		$dateo = (int) $trans['dateo'];
		$sql = "SELECT b.rowid, b.dateo, b.label FROM ".MAIN_DB_PREFIX."bank as b";
		$sql .= " WHERE b.fk_account = ".((int) $trans['fk_account']);
		$sql .= " AND ABS(b.amount - (".((float) $trans['amount']).")) < 0.005";
		$sql .= " AND b.dateo BETWEEN '".$this->db->idate($dateo - self::EXISTING_LINE_DAYS * 86400)."' AND '".$this->db->idate($dateo + self::EXISTING_LINE_DAYS * 86400)."'";
		$sql .= " ORDER BY ABS(DATEDIFF(b.dateo, '".$this->db->idate($dateo)."')) ASC, b.rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return null;
		}
		$exclude = $this->moduleBankLineIds();
		$found = array();
		while ($obj = $this->db->fetch_object($resql)) {
			if (empty($exclude[(int) $obj->rowid])) {
				$found[] = array('rowid' => (int) $obj->rowid, 'dateo' => $this->db->jdate($obj->dateo), 'label' => $obj->label);
			}
		}
		$this->db->free($resql);
		if (count($found) != 1) {
			if (count($found) > 1) {
				dol_syslog('WiwitBankSync: '.count($found).' existing bank lines match staging '.$trans['rowid'].' (amount '.$trans['amount'].'), none linked', LOG_INFO);
			}
			return null;
		}
		return $found[0];
	}

	/**
	 * Rattache une opération importée à une écriture bancaire déjà saisie dans Dolibarr, sans rien créer
	 * (reconcile_type = bank_line, fk_reconcile_id = llx_bank.rowid).
	 *
	 * @param  int $staging_id   Opération
	 * @param  int $bank_line_id Ligne llx_bank
	 * @return int               1 si rattachée, <0 sinon
	 */
	public function linkToExistingBankLine($staging_id, $bank_line_id)
	{
		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}
		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}
		$sql = "SELECT rowid, fk_account, amount FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".((int) $bank_line_id);
		$resql = $this->db->query($sql);
		$line = $resql ? $this->db->fetch_object($resql) : null;
		if (!$line) {
			$this->error = 'Bank line not found';
			return -3;
		}
		if ((int) $line->fk_account != (int) $trans['fk_account'] || abs((float) $line->amount - (float) $trans['amount']) >= 0.005) {
			$this->error = 'Bank line #'.$bank_line_id.' does not match the transaction (account or amount)';
			return -4;
		}
		$exclude = $this->moduleBankLineIds();
		if (!empty($exclude[(int) $bank_line_id])) {
			$this->error = 'Bank line #'.$bank_line_id.' was created by the module for another transaction';
			return -5;
		}
		if ($this->markTransactionReconciled($staging_id, 'bank_line', (int) $bank_line_id) <= 0) {
			return -6;
		}
		dol_syslog('WiwitBankSync: staging '.$staging_id.' linked to existing bank line #'.$bank_line_id, LOG_INFO);
		return 1;
	}

	/**
	 * Create a various payment (OD) for a staging transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param string $accounting_code Accounting code (e.g. "706000")
	 * @param string $sens 'debit' or 'credit'
	 * @param string $label Optional label override
	 * @return int >0 on success, <0 on error
	 */
	public function createVariousPayment($staging_id, $accounting_code, $sens, $label = '')
	{
		global $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		$this->db->begin();

		try {
			$payment = new PaymentVarious($this->db);
			$payment->datep = $trans['dateo'];
			$payment->datev = $trans['datev'] ?? $trans['dateo'];
			$payment->amount = abs($trans['amount']);
			$payment->type_payment = self::PAYMENT_TYPE_VIR;
			$payment->fk_account = $trans['fk_account'];
			$payment->label = !empty($label) ? $label : $trans['label'];
			$payment->accountancy_code = $accounting_code;
			$payment->sens = $sens;
			$payment->fk_user_author = $user->id;
			$payment->note_private = 'Created from bank transaction: '.$trans['ponto_id'];

			$result = $payment->create($user);
			if ($result < 0) {
				$this->error = $payment->error;
				$this->db->rollback();
				return -3;
			}

			// Mark transaction as reconciled
			$this->markTransactionReconciled($staging_id, 'various', $result);
			$this->db->commit();
			return $result;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -4;
		}
	}

	/**
	 * Ignore a staging transaction (remove from pending list)
	 *
	 * @param int $staging_id Staging table rowid
	 * @return int 1 on success, <0 on error
	 */
	public function ignoreTransaction($staging_id)
	{
		global $user, $conf;

		$user_id = (is_object($user) && $user->id > 0) ? (int) $user->id : $this->getCronUserId();

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " status = '".self::STATUS_IGNORED."',";
		$sql .= " date_reconcile = '".$this->db->idate(dol_now())."',";
		$sql .= " fk_user_reconcile = ".($user_id > 0 ? $user_id : "NULL");
		$sql .= " WHERE rowid = ".((int) $staging_id);
		$sql .= " AND entity = ".$conf->entity;

		if ($this->db->query($sql)) {
			return 1;
		}

		$this->error = $this->db->lasterror();
		return -1;
	}

	/**
	 * Un-ignore a staging transaction: revert from 'ignored' back to 'pending'.
	 *
	 * Resets status to 'pending' and clears the reconcile metadata
	 * (date_reconcile / fk_user_reconcile) so the line reappears in the
	 * "À lettrer" list and can be processed again.
	 *
	 * @param int $staging_id Staging table rowid
	 * @return int 1 on success, 0 if not in 'ignored' state, <0 on error
	 */
	public function unignoreTransaction($staging_id)
	{
		global $conf;

		// Safety check : only act on rows currently in 'ignored' state
		$check = $this->getTransaction($staging_id);
		if (!$check) {
			$this->error = 'Transaction not found';
			return -1;
		}
		if ($check['status'] !== self::STATUS_IGNORED) {
			$this->error = 'Transaction is not in ignored state';
			return 0;
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " status = '".self::STATUS_PENDING."',";
		$sql .= " date_reconcile = NULL,";
		$sql .= " fk_user_reconcile = NULL";
		$sql .= " WHERE rowid = ".((int) $staging_id);
		$sql .= " AND status = '".self::STATUS_IGNORED."'";
		$sql .= " AND entity = ".$conf->entity;

		if ($this->db->query($sql)) {
			dol_syslog('WiwitBankSync::unignoreTransaction: staging #'.$staging_id.' moved back to pending', LOG_INFO);
			return 1;
		}

		$this->error = $this->db->lasterror();
		return -1;
	}

	/**
	 * Mark transaction as reconciled
	 *
	 * @param int $staging_id Staging table rowid
	 * @param string $type Reconcile type (customer, supplier, various, ignored)
	 * @param int $object_id ID of created object (payment, etc.)
	 * @param int $invoice_id Invoice ID that was reconciled (to clear stale suggestions)
	 * @return int 1 if updated, 0 if already processed, -1 on SQL error
	 */
	private function markTransactionReconciled($staging_id, $type, $object_id, $invoice_id = 0)
	{
		global $user, $conf;

		$user_id = (is_object($user) && $user->id > 0) ? (int) $user->id : $this->getCronUserId();

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " status = '".self::STATUS_RECONCILED."',";
		$sql .= " reconcile_type = '".$this->db->escape($type)."',";
		$sql .= " fk_reconcile_id = ".((int) $object_id).",";
		$sql .= " date_reconcile = '".$this->db->idate(dol_now())."',";
		$sql .= " fk_user_reconcile = ".($user_id > 0 ? $user_id : "NULL");
		$sql .= " WHERE rowid = ".((int) $staging_id);
		$sql .= " AND status = '".self::STATUS_PENDING."'"; // Prevent double reconciliation
		$sql .= " AND entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if (!$resql) {
			dol_syslog('WiwitBankSync::markTransactionReconciled SQL error: '.$this->db->lasterror(), LOG_ERR);
			return -1;
		}
		$affected = $this->db->affected_rows($resql);
		if ($affected == 0) {
			dol_syslog('WiwitBankSync::markTransactionReconciled: transaction '.$staging_id.' was already processed', LOG_WARNING);
			return 0;
		}

		// Clear stale suggestions: other pending transactions suggesting the same invoice
		if ($invoice_id > 0 && in_array($type, array('customer', 'supplier'))) {
			$match_type = ($type == 'customer') ? 'customer_invoice' : 'supplier_invoice';
			$sql_clear = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
			$sql_clear .= " suggested_match_type = NULL, suggested_match_id = NULL, suggested_match_info = NULL";
			$sql_clear .= " WHERE status = '".self::STATUS_PENDING."'";
			$sql_clear .= " AND suggested_match_type = '".$this->db->escape($match_type)."'";
			$sql_clear .= " AND suggested_match_id = ".((int) $invoice_id);
			$sql_clear .= " AND entity = ".$conf->entity;
			$this->db->query($sql_clear);
			dol_syslog('WiwitBankSync: Cleared stale suggestions for '.$match_type.' #'.$invoice_id, LOG_DEBUG);
		}

		return 1;
	}

	/**
	 * Undo (unreconcile) a previously reconciled transaction.
	 *
	 * Deletes the associated Dolibarr object (payment, various payment, bank line for
	 * internal transfers, etc.) and resets the staging transaction back to 'pending'
	 * so it can be reconciled again from the WiwitBankSync interface.
	 *
	 * IMPORTANT:
	 *  - Customer / Supplier payments : the underlying invoice must not already be
	 *    classified as fully paid by another mechanism. If the invoice payment is
	 *    deletable, the invoice will be reopened automatically by Paiement::delete().
	 *  - Various / Salary / Social / VAT payments : the linked PaymentXxx + bank
	 *    line are deleted.
	 *  - Internal transfers : both bank lines are removed and the paired transaction
	 *    is also reset to pending.
	 *
	 * @param int  $staging_id Staging table rowid
	 * @param bool $force      If true, reset to pending even if the Dolibarr object
	 *                         cannot be deleted (manual cleanup may be required).
	 * @return int 1 on success, <0 on error
	 */
	public function unreconcileTransaction($staging_id, $force = false)
	{
		global $user, $conf;

		$this->error = '';

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_RECONCILED) {
			$this->error = 'Transaction is not reconciled (current status: '.$trans['status'].')';
			return -2;
		}

		$reconcile_type = !empty($trans['reconcile_type']) ? $trans['reconcile_type'] : '';
		$object_id = !empty($trans['fk_reconcile_id']) ? (int) $trans['fk_reconcile_id'] : 0;

		// Re-fetch full row to get reconcile_type / fk_reconcile_id reliably
		$sql_full = "SELECT reconcile_type, fk_reconcile_id, fk_internal_transfer";
		$sql_full .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
		$sql_full .= " WHERE rowid = ".((int) $staging_id);
		$sql_full .= " AND entity = ".$conf->entity;
		$resq = $this->db->query($sql_full);
		if ($resq && $obj = $this->db->fetch_object($resq)) {
			$reconcile_type = $obj->reconcile_type;
			$object_id = (int) $obj->fk_reconcile_id;
			$fk_internal_transfer = (int) $obj->fk_internal_transfer;
			$this->db->free($resq);
		} else {
			$fk_internal_transfer = 0;
		}

		$this->db->begin();

		try {
			$delete_ok = false;
			$delete_error = '';

			switch ($reconcile_type) {
				case 'customer':
				case 'order':
				case 'propal':
					// Paiement (customer payment)
					if ($object_id > 0) {
						$paiement = new Paiement($this->db);
						if ($paiement->fetch($object_id) > 0) {
							if (!$this->reopenPaidInvoicesOfPayment($paiement, false, $delete_error)) {
								break;
							}
							$res = $paiement->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($paiement->error) ? $paiement->error : 'Failed to delete customer payment #'.$object_id;
							}
						} else {
							// Payment already gone (deleted manually) - treat as ok
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'supplier':
					// PaiementFourn (supplier payment)
					if ($object_id > 0) {
						$paiement = new PaiementFourn($this->db);
						if ($paiement->fetch($object_id) > 0) {
							if (!$this->reopenPaidInvoicesOfPayment($paiement, true, $delete_error)) {
								break;
							}
							$res = $paiement->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($paiement->error) ? $paiement->error : 'Failed to delete supplier payment #'.$object_id;
							}
						} else {
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'various':
					// PaymentVarious : PaymentVarious::delete() ne supprime pas sa ligne bancaire
					// (l'écran Dolibarr le fait à part) ; sans cela elle restait orpheline et
					// un nouveau lettrage la doublait. La ligne d'abord : refus si rapprochée ou comptabilisée.
					if ($object_id > 0) {
						$payment = new PaymentVarious($this->db);
						if ($payment->fetch($object_id) > 0) {
							if ($payment->fk_bank > 0 && !$this->deleteBankLine((int) $payment->fk_bank, $delete_error)) {
								break;
							}
							$res = $payment->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($payment->error) ? $payment->error : 'Failed to delete various payment #'.$object_id;
							}
						} else {
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'salary':
					if ($object_id > 0) {
						$payment = new PaymentSalary($this->db);
						if ($payment->fetch($object_id) > 0) {
							$res = $payment->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($payment->error) ? $payment->error : 'Failed to delete salary payment #'.$object_id;
							}
						} else {
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'socialcontribution':
					if ($object_id > 0) {
						$payment = new PaymentSocialContribution($this->db);
						if ($payment->fetch($object_id) > 0) {
							$res = $payment->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($payment->error) ? $payment->error : 'Failed to delete social contribution payment #'.$object_id;
							}
						} else {
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'vat':
					if ($object_id > 0) {
						$payment = new PaymentVAT($this->db);
						if ($payment->fetch($object_id) > 0) {
							$res = $payment->delete($user);
							if ($res >= 0) {
								$delete_ok = true;
							} else {
								$delete_error = !empty($payment->error) ? $payment->error : 'Failed to delete VAT payment #'.$object_id;
							}
						} else {
							$delete_ok = true;
						}
					} else {
						$delete_ok = true;
					}
					break;

				case 'internal_transfer':
					// fk_reconcile_id is the bank line ID for THIS side.
					// Delete the bank line on this side AND the paired one (if any).
					$bank_lines_to_delete = array();
					if ($object_id > 0) {
						$bank_lines_to_delete[] = $object_id;
					}

					// Find paired transaction (if any)
					if ($fk_internal_transfer > 0) {
						$paired = $this->getTransaction($fk_internal_transfer);
						if ($paired && !empty($paired['fk_reconcile_id'])) {
							$bank_lines_to_delete[] = (int) $paired['fk_reconcile_id'];
						}
					}

					// Contrepartie sur l'autre compte (virement saisi d'un seul côté) : reliée
					// seulement par le lien « banktransfert », sans transaction appariée
					if ($object_id > 0) {
						$resql_url = $this->db->query("SELECT url_id FROM ".MAIN_DB_PREFIX."bank_url WHERE fk_bank = ".((int) $object_id)." AND type = 'banktransfert'");
						while ($resql_url && ($obj_url = $this->db->fetch_object($resql_url))) {
							$bank_lines_to_delete[] = (int) $obj_url->url_id;
						}
					}
					$bank_lines_to_delete = array_values(array_unique(array_filter($bank_lines_to_delete)));

					// Delete bank lines (and their bank_url links), with Dolibarr's protections
					$delete_ok = true;
					foreach ($bank_lines_to_delete as $bank_line_id) {
						if (!$this->deleteBankLine($bank_line_id, $delete_error)) {
							$delete_ok = false;
							break;
						}
					}

					// Reset paired staging transaction to pending too
					if ($delete_ok && $fk_internal_transfer > 0) {
						$sql_reset = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
						$sql_reset .= " status = '".self::STATUS_PENDING."',";
						$sql_reset .= " reconcile_type = NULL,";
						$sql_reset .= " fk_reconcile_id = NULL,";
						$sql_reset .= " date_reconcile = NULL,";
						$sql_reset .= " fk_user_reconcile = NULL,";
						$sql_reset .= " fk_internal_transfer = NULL,";
						$sql_reset .= " suggested_match_type = NULL,";
						$sql_reset .= " suggested_match_id = NULL,";
						$sql_reset .= " suggested_match_info = '".self::MATCH_INFO_UNRECONCILED."'";
						$sql_reset .= " WHERE rowid = ".((int) $fk_internal_transfer);
						$sql_reset .= " AND entity = ".$conf->entity;
						$this->db->query($sql_reset);
					}
					break;

				case 'bank_line':
				case 'ignored':
				case '':
				case null:
					// No Dolibarr object was created (bank_line : l'écriture préexistante reste en place)
					$delete_ok = true;
					break;

				case 'multiple':
				default:
					// Unsupported automatic unreconcile - require manual cleanup
					if ($force) {
						$delete_ok = true;
						dol_syslog('WiwitBankSync::unreconcileTransaction: forced reset for unsupported type "'.$reconcile_type.'" (staging '.$staging_id.', object '.$object_id.')', LOG_WARNING);
					} else {
						$delete_error = 'Unreconcile not supported for type "'.$reconcile_type.'". Please delete the linked Dolibarr object manually then retry with force=1.';
					}
					break;
			}

			if (!$delete_ok) {
				$this->error = $delete_error;
				$this->db->rollback();
				return -3;
			}

			// Reset the staging row back to pending
			$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
			$sql .= " status = '".self::STATUS_PENDING."',";
			$sql .= " reconcile_type = NULL,";
			$sql .= " fk_reconcile_id = NULL,";
			$sql .= " date_reconcile = NULL,";
			$sql .= " fk_user_reconcile = NULL,";
			$sql .= " fk_internal_transfer = NULL,";
			$sql .= " suggested_match_type = NULL,";
			$sql .= " suggested_match_id = NULL,";
			// Délettrée à la main : sinon la synchro suivante referait le même lettrage automatique
			$sql .= " suggested_match_info = '".self::MATCH_INFO_UNRECONCILED."'";
			$sql .= " WHERE rowid = ".((int) $staging_id);
			$sql .= " AND entity = ".$conf->entity;

			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				$this->db->rollback();
				return -4;
			}

			$this->db->commit();
			dol_syslog('WiwitBankSync::unreconcileTransaction: staging '.$staging_id.' reset to pending (was type='.$reconcile_type.', object='.$object_id.')', LOG_INFO);
			return 1;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -5;
		}
	}

	/**
	 * Rouvre les factures soldées par un paiement avant sa suppression : Dolibarr refuse de
	 * supprimer le paiement d'une facture classée payée (son écran fait « Rouvrir » d'abord).
	 * Une facture abandonnée n'est pas rouverte : la suppression est alors refusée.
	 *
	 * @param Paiement|PaiementFourn $paiement    Paiement à supprimer
	 * @param bool                   $is_supplier Paiement fournisseur
	 * @param string                 $error       Message d'erreur en sortie
	 * @return bool
	 */
	private function reopenPaidInvoicesOfPayment($paiement, $is_supplier, &$error)
	{
		global $user;

		$ids = $paiement->getBillsArray();
		if (!is_array($ids)) {
			$error = $paiement->error ?: 'Failed to read invoices of payment #'.$paiement->id;
			return false;
		}
		foreach ($ids as $invoice_id) {
			$invoice = $is_supplier ? new FactureFournisseur($this->db) : new Facture($this->db);
			if ($invoice->fetch((int) $invoice_id) <= 0) {
				continue;
			}
			$closedPaid = $is_supplier
				? ($invoice->paye == 1 && $invoice->status == FactureFournisseur::STATUS_CLOSED)
				: ($invoice->paye == 1 && $invoice->status == Facture::STATUS_CLOSED);
			if ($closedPaid && $invoice->setUnpaid($user) < 0) {
				$error = ($invoice->error ?: 'Failed to reopen invoice').' ('.$invoice->ref.')';
				return false;
			}
		}
		return true;
	}

	/**
	 * Supprime une ligne bancaire créée par un lettrage, avec les protections de Dolibarr :
	 * refus si la ligne est rapprochée (relevé) ou déjà passée en comptabilité.
	 * Une ligne déjà absente (supprimée à la main) est considérée comme supprimée.
	 *
	 * @param int    $bank_line_id Ligne llx_bank
	 * @param string $error        Message d'erreur en sortie
	 * @return bool
	 */
	private function deleteBankLine($bank_line_id, &$error)
	{
		global $user, $langs;

		require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
		$accline = new AccountLine($this->db);
		if ($accline->fetch((int) $bank_line_id) > 0) {
			if ($accline->delete($user) < 0) {
				$langs->load("errors");
				$error = $langs->transnoentities($accline->error ?: 'Error').' (ligne bancaire #'.((int) $bank_line_id).')';
				return false;
			}
		}
		// AccountLine::delete() ne touche pas aux liens : on les retire (y compris ceux du virement apparié)
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."bank_url WHERE fk_bank = ".((int) $bank_line_id));
		$this->db->query("DELETE FROM ".MAIN_DB_PREFIX."bank_url WHERE url_id = ".((int) $bank_line_id)." AND type = 'banktransfert'");
		return true;
	}

	/**
	 * Reconcile transaction with multiple invoices
	 *
	 * @param int $staging_id Staging table rowid
	 * @param array $invoices Array of invoice data: array(['id' => X, 'type' => 'customer'|'supplier', 'amount' => Y], ...)
	 * @return int >0 on success (payment ID), <0 on error
	 */
	public function reconcileWithMultipleInvoices($staging_id, $invoices)
	{
		global $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		if (empty($invoices) || !is_array($invoices)) {
			$this->error = 'No invoices provided';
			return -3;
		}

		$account = new Account($this->db);
		$account->fetch($trans['fk_account']);

		$date = $trans['dateo'];
		$label = $trans['label'];

		// Separate customer and supplier invoices
		$customer_amounts = array();
		$supplier_amounts = array();

		foreach ($invoices as $inv) {
			if ($inv['type'] == 'customer') {
				$customer_amounts[$inv['id']] = $inv['amount'];
			} else {
				$supplier_amounts[$inv['id']] = $inv['amount'];
			}
		}

		$this->db->begin();

		try {
			$payment_ids = array();

			// Create customer payment if any
			if (!empty($customer_amounts)) {
				$paiement = new Paiement($this->db);
				$paiement->datepaye = $date;
				$this->setPaymentAmounts($paiement, $account->id, $customer_amounts);
				$paiement->paiementid = self::PAYMENT_TYPE_VIR;
				$paiement->num_payment = '';
				$paiement->note_private = 'Reconciled by WiwitBankSync - Multiple invoices';

				$result = $paiement->create($user, 1);
				if ($result < 0) {
					$this->error = $paiement->error ?: 'Failed to create customer payment';
					$this->db->rollback();
					return -4;
				}

				$bank_line_id = $paiement->addPaymentToBank($user, 'payment', $label, $account->id, '', '');
				if ($bank_line_id < 0) {
					$this->error = $paiement->error ?: 'Failed to add customer payment to bank';
					$this->db->rollback();
					return -5;
				}
				$payment_ids[] = $paiement->id;
			}

			// Create supplier payment if any
			if (!empty($supplier_amounts)) {
				$paiement = new PaiementFourn($this->db);
				$paiement->datepaye = $date;
				$this->setPaymentAmounts($paiement, $account->id, $supplier_amounts);
				$paiement->paiementid = self::PAYMENT_TYPE_VIR;
				$paiement->num_payment = '';
				$paiement->note_private = 'Reconciled by WiwitBankSync - Multiple invoices';

				$result = $paiement->create($user, 1);
				if ($result < 0) {
					$this->error = $paiement->error ?: 'Failed to create supplier payment';
					$this->db->rollback();
					return -6;
				}

				$bank_line_id = $paiement->addPaymentToBank($user, 'payment_supplier', $label, $account->id, '', '');
				if ($bank_line_id < 0) {
					$this->error = $paiement->error ?: 'Failed to add supplier payment to bank';
					$this->db->rollback();
					return -7;
				}
				$payment_ids[] = $paiement->id;
			}

			// Mark transaction as reconciled
			if (empty($payment_ids)) {
				$this->error = 'No payments were created (unknown invoice types)';
				$this->db->rollback();
				return -9;
			}
			$reconcile_type = !empty($customer_amounts) && !empty($supplier_amounts) ? 'multiple' : (!empty($customer_amounts) ? 'customer' : 'supplier');
			$this->markTransactionReconciled($staging_id, $reconcile_type, $payment_ids[0]);

			// Auto-learn thirdparty matching from first invoice
			if (!empty($invoices[0]['id'])) {
				$learn_invoice = ($invoices[0]['type'] == 'customer') ? new Facture($this->db) : new FactureFournisseur($this->db);
				if ($learn_invoice->fetch($invoices[0]['id']) > 0) {
					$this->learnThirdPartyMatch($staging_id, $learn_invoice->socid);
				}
			}

			$this->db->commit();
			return $payment_ids[0];

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -8;
		}
	}

	/**
	 * Create payment (customer or supplier) with bank line
	 *
	 * @param Account $account Bank account
	 * @param object $invoice Invoice (Facture or FactureFournisseur)
	 * @param float $amount Payment amount
	 * @param int $date Payment date timestamp
	 * @param string $label Bank line label
	 * @param string $type 'customer' or 'supplier'
	 * @return int >0 payment ID on success, <0 on error
	 */
	/**
	 * Affecte les montants d'un paiement de facture(s) dans la bonne colonne.
	 * Le montant vient du relevé, donc dans la devise du compte bancaire. Pour Dolibarr,
	 * multicurrency_amounts signifie « saisi dans la devise de la facture » : le remplir avec
	 * des euros sur une facture en USD faisait reconvertir le montant (ligne bancaire fausse).
	 *
	 * @param Paiement|PaiementFourn $paiement      Paiement à créer
	 * @param int                    $fk_account    Compte bancaire
	 * @param array                  $amounts       id facture => montant (devise du compte)
	 * @return void
	 */
	private function setPaymentAmounts($paiement, $fk_account, $amounts)
	{
		global $conf;

		static $bankCurrency = array();
		$fk_account = (int) $fk_account;
		if (!isset($bankCurrency[$fk_account])) {
			$bankCurrency[$fk_account] = $conf->currency;
			$resql = $this->db->query("SELECT currency_code FROM ".MAIN_DB_PREFIX."bank_account WHERE rowid = ".$fk_account);
			if ($resql && ($obj = $this->db->fetch_object($resql)) && !empty($obj->currency_code)) {
				$bankCurrency[$fk_account] = $obj->currency_code;
			}
		}

		if ($bankCurrency[$fk_account] === $conf->currency) {
			// Compte dans la devise de la société : Dolibarr convertit vers la devise de chaque facture
			$paiement->amounts = $amounts;
			$paiement->multicurrency_amounts = array();
		} else {
			// Compte en devise : montants saisis dans cette devise (celle des factures)
			$paiement->amounts = $amounts;
			$paiement->multicurrency_amounts = $amounts;
		}
	}

	private function createPayment($account, $invoice, $amount, $date, $label, $type = 'customer')
	{
		global $user;

		$is_supplier = ($type === 'supplier');
		$paiement = $is_supplier ? new PaiementFourn($this->db) : new Paiement($this->db);
		$paiement->datepaye = $date;
		$this->setPaymentAmounts($paiement, $account->id, array($invoice->id => $amount));
		$paiement->paiementid = self::PAYMENT_TYPE_VIR;
		$paiement->num_payment = '';
		$paiement->note_private = 'Reconciled by WiwitBankSync';

		$result = $paiement->create($user, 1);
		if ($result < 0) {
			$this->error = $paiement->error;
			return -1;
		}

		$bank_line_id = $paiement->addPaymentToBank($user, $is_supplier ? 'payment_supplier' : 'payment', $label, $account->id, '', '');
		if ($bank_line_id < 0) {
			$this->error = $paiement->error;
			return -2;
		}

		return $paiement->id;
	}

	/**
	 * Decode Belgian OGM structured communication
	 *
	 * @param string $ogm OGM string (+++XXX/XXXX/XXXXX+++)
	 * @return int|false OGM base value (10 digits) or false
	 */
	public function decodeOGM($ogm)
	{
		// Try to extract OGM pattern from text (+++XXX/XXXX/XXXXX+++ or similar)
		if (preg_match('/\+{3}\s*(\d{3})\s*\/\s*(\d{4})\s*\/\s*(\d{5})\s*\+{3}/', $ogm, $matches)) {
			$clean = $matches[1].$matches[2].$matches[3];
		} else {
			// Strict fallback: only accept if the ENTIRE string is exactly 12 digits
			// (prevents false positives from arbitrary numbers in labels)
			$trimmed = trim($ogm);
			if (preg_match('/^\d{12}$/', $trimmed)) {
				$clean = $trimmed;
			} else {
				return false;
			}
		}

		if (strlen($clean) != 12) {
			return false;
		}

		$base = substr($clean, 0, 10);
		$checksum = (int) substr($clean, 10, 2);

		// Verify checksum (modulo 97)
		$expected = (int) $base % 97;
		if ($expected == 0) {
			$expected = 97;
		}

		if ($checksum != $expected) {
			return false;
		}

		return (int) $base;
	}

	/**
	 * Find invoice by OGM structured communication (Belgian format)
	 * Loads the numbering module, builds the reference, and fetches the invoice
	 *
	 * @param int $ogm_value Decoded OGM value (e.g., 2026010031)
	 * @return array|false Array with invoice info or false
	 */
	public function findInvoiceByOGM($ogm_value)
	{
		global $conf;

		include_once DOL_DOCUMENT_ROOT.'/core/lib/functions_be.lib.php';

		// Pad to 10 digits and extract parts
		$ogm_str = str_pad($ogm_value, 10, '0', STR_PAD_LEFT);
		$type_prefix = substr($ogm_str, 0, 2);
		$ref_digits = substr($ogm_str, 2, 8);

		// Determine invoice type from OGM type code
		$invoice_type = 0;
		switch ($type_prefix) {
			case '20': $invoice_type = 0; break;
			case '30': $invoice_type = 1; break;
			case '40': $invoice_type = 2; break;
			case '21': $invoice_type = 3; break;
		}

		// Load numbering module
		$addon = getDolGlobalString('FACTURE_ADDON', 'mod_facture_terre');
		$classname = $addon;

		foreach (array_merge(array('/'), $conf->modules_parts['models']) as $reldir) {
			$dir = dol_buildpath($reldir.'core/modules/facture/');
			if (is_file($dir.$addon.'.php')) {
				include_once $dir.$addon.'.php';
				break;
			}
		}

		if (!class_exists($classname)) {
			return false;
		}

		$numModule = new $classname();

		// Get prefix for invoice type
		switch ($invoice_type) {
			case 2: $prefix = $numModule->prefixcreditnote ?? 'AV'; break;
			case 3: $prefix = $numModule->prefixdeposit ?? 'AC'; break;
			default: $prefix = $numModule->prefixinvoice ?? 'FA';
		}

		// Get example and replace prefix if needed
		$example = $numModule->getExample();
		if (strpos($example, $numModule->prefixinvoice) === 0) {
			$example = $prefix . substr($example, strlen($numModule->prefixinvoice));
		}

		// Replace digits in example with OGM digits, keeping separators
		$invoice_ref = '';
		$digit_index = 0;
		for ($i = 0; $i < strlen($example); $i++) {
			if (ctype_digit($example[$i]) && $digit_index < 8) {
				$invoice_ref .= $ref_digits[$digit_index++];
			} else {
				$invoice_ref .= $example[$i];
			}
		}

		dol_syslog("WiwitBankSync: findInvoiceByOGM ogm=$ogm_value -> ref=$invoice_ref", LOG_DEBUG);

		// Fetch invoice and verify OGM matches
		$invoice = new Facture($this->db);
		if ($invoice->fetch(0, $invoice_ref) > 0) {
			$generated_ogm = dolBECalculateStructuredCommunication($invoice->ref, $invoice->type);
			$generated_base = substr(preg_replace('/[^0-9]/', '', $generated_ogm), 0, 10);

			if ($generated_base === $ogm_str) {
				return array(
					'invoice_id' => $invoice->id,
					'ref' => $invoice->ref,
					'type' => $invoice->type,
					'total_ttc' => $invoice->total_ttc,
					'paye' => $invoice->paye
				);
			}
		}

		return false;
	}

	/**
	 * Extract invoice reference from label
	 *
	 * @param string $label Transaction label
	 * @return string|null Invoice reference
	 */
	private function extractInvoiceRef($label)
	{
		$patterns = array(
			'/\b(FA|FAC|SI)[-_]?\d{4}[-_]?\d+\b/i',
			'/\b(FA|FAC)[-_]?\d+\b/i',
			'/FACTURE?\s*N?[°:]?\s*([A-Z0-9\-]+)/i'
		);

		foreach ($patterns as $pattern) {
			if (preg_match($pattern, $label, $matches)) {
				return $matches[0];
			}
		}

		return null;
	}

	/**
	 * Find supplier invoice whose ref_supplier appears in the transaction label
	 * Reverse scan: checks all unpaid supplier invoices against the label
	 *
	 * @param string $label Transaction label or remittance info
	 * @param float $amount Absolute amount to verify
	 * @return FactureFournisseur|null
	 */
	private function findSupplierInvoiceByRefInLabel($label, $amount)
	{
		if (empty($label)) {
			return null;
		}

		$escaped_label = $this->db->escape($label);

		// Check if the transaction communication contains an unpaid supplier invoice ref_supplier
		$sql = "SELECT f.rowid FROM ".MAIN_DB_PREFIX."facture_fourn as f";
		$sql .= " WHERE f.ref_supplier IS NOT NULL AND TRIM(f.ref_supplier) != ''";
		$sql .= " AND CHAR_LENGTH(TRIM(f.ref_supplier)) >= 3";
		$sql .= " AND '".$escaped_label."' LIKE CONCAT('%', TRIM(f.ref_supplier), '%')";
		$sql .= " AND f.paye = 0 AND f.fk_statut > 0";
		$sql .= " AND f.entity IN (".getEntity('supplier_invoice').")";
		$sql .= " ORDER BY CHAR_LENGTH(TRIM(f.ref_supplier)) DESC";
		$sql .= " LIMIT 1";

		$resql = $this->db->query($sql);
		if ($resql && $obj = $this->db->fetch_object($resql)) {
			$invoice = new FactureFournisseur($this->db);
			if ($invoice->fetch($obj->rowid) > 0) {
				$this->db->free($resql);
				return $invoice;
			}
		}
		if ($resql) {
			$this->db->free($resql);
		}

		return null;
	}

	/**
	 * Facture fournisseur impayée dont la référence commence par un fragment du libellé (référence tronquée
	 * par la banque) et dont le reste à payer vaut le montant. Fragments retenus : au moins
	 * TRUNCATED_REF_MIN_LEN caractères avec un chiffre ; la référence doit être strictement plus longue
	 * (une référence entière relève du niveau 2). Avec plusieurs factures possibles, la plus proche de la
	 * date de l'opération est proposée et le résultat est marqué ambigu (pas de lettrage automatique).
	 *
	 * @param  string $label  Libellé(s) de l'opération
	 * @param  float  $amount Montant absolu
	 * @param  int    $dateo  Date de l'opération (timestamp), 0 si inconnue
	 * @return array|null     array('invoice' => FactureFournisseur, 'ambiguous' => bool)
	 */
	private function findSupplierInvoiceByTruncatedRef($label, $amount, $dateo = 0)
	{
		$tokens = self::labelTokens($label);
		if (empty($tokens)) {
			return null;
		}

		$candidates = array();
		foreach ($tokens as $tok) {
			$sql = "SELECT f.rowid FROM ".MAIN_DB_PREFIX."facture_fourn as f";
			$sql .= " WHERE f.paye = 0 AND f.fk_statut > 0";
			$sql .= " AND f.entity IN (".getEntity('supplier_invoice').")";
			$sql .= " AND CHAR_LENGTH(TRIM(f.ref_supplier)) > ".strlen($tok);
			$sql .= " AND UPPER(TRIM(f.ref_supplier)) LIKE '".$this->db->escape($this->db->escapeforlike($tok))."%'";
			$sql .= " ORDER BY f.datef ASC, f.rowid ASC LIMIT 20";
			$resql = $this->db->query($sql);
			if (!$resql) {
				continue;
			}
			while ($obj = $this->db->fetch_object($resql)) {
				if (isset($candidates[$obj->rowid])) {
					continue;
				}
				$invoice = new FactureFournisseur($this->db);
				if ($invoice->fetch($obj->rowid) > 0 && $this->amountMatchesRemainToPay($invoice, $amount)) {
					$candidates[$obj->rowid] = $invoice;
				}
			}
			$this->db->free($resql);
		}
		if (empty($candidates)) {
			return null;
		}

		$candidates = array_values($candidates);
		if ($dateo > 0 && count($candidates) > 1) {
			usort($candidates, function ($a, $b) use ($dateo) {
				$da = abs((int) $a->date - $dateo);
				$db = abs((int) $b->date - $dateo);
				return ($da == $db) ? ((int) $a->date <=> (int) $b->date) : ($da <=> $db);
			});
		}
		dol_syslog('WiwitBankSync: supplier invoice '.$candidates[0]->ref.' (ref_supplier '.$candidates[0]->ref_supplier.') matched by truncated reference in label, candidates='.count($candidates), LOG_INFO);

		return array('invoice' => $candidates[0], 'ambiguous' => count($candidates) > 1);
	}

	/**
	 * Find supplier invoice by structured reference extrafield
	 *
	 * @param string $ref Structured reference
	 * @return FactureFournisseur|null
	 */
	private function findSupplierInvoiceByStructuredRef($label)
	{
		global $conf;

		if (empty($label)) {
			return null;
		}

		$escaped_label = $this->db->escape($label);

		$sql = "SELECT ef.fk_object";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture_fourn_extrafields as ef";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture_fourn as f ON f.rowid = ef.fk_object";
		$sql .= " WHERE ef.wiwit_structured_ref IS NOT NULL";
		$sql .= " AND ef.wiwit_structured_ref != ''";
		$sql .= " AND '".$escaped_label."' LIKE CONCAT('%', ef.wiwit_structured_ref, '%')";
		$sql .= " AND f.paye = 0";
		$sql .= " AND f.fk_statut > 0";
		$sql .= " AND f.entity IN (".getEntity('supplier_invoice').")";
		$sql .= " ORDER BY CHAR_LENGTH(ef.wiwit_structured_ref) DESC";
		$sql .= " LIMIT 1";

		$resql = $this->db->query($sql);
		if ($resql && $obj = $this->db->fetch_object($resql)) {
			$invoice = new FactureFournisseur($this->db);
			if ($invoice->fetch($obj->fk_object) > 0) {
				$this->db->free($resql);
				return $invoice;
			}
		}
		if ($resql) {
			$this->db->free($resql);
		}

		return null;
	}


	/**
	 * Get last sync date for bank account
	 *
	 * @param int $bank_account_id Bank account ID
	 * @return string|null Last sync date in Y-m-d format, or null if never synced
	 */
	public function getLastSyncDate($bank_account_id)
	{
		$sql = "SELECT wiwit_ponto_last_sync FROM ".MAIN_DB_PREFIX."bank_account_extrafields";
		$sql .= " WHERE fk_object = ".((int) $bank_account_id);
		$sql .= " AND wiwit_ponto_last_sync IS NOT NULL";

		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) > 0) {
			$obj = $this->db->fetch_object($resql);
			if (!empty($obj->wiwit_ponto_last_sync)) {
				// Return date in Y-m-d format for API filter
				$date = date('Y-m-d', $this->db->jdate($obj->wiwit_ponto_last_sync));
				$this->db->free($resql);
				return $date;
			}
		}
		if ($resql) {
			$this->db->free($resql);
		}
		return null;
	}

	/**
	 * Update last sync date for bank account (also clears error)
	 *
	 * @param int $bank_account_id Bank account ID
	 */
	private function updateLastSyncDate($bank_account_id)
	{
		$datetime_value = $this->db->escape($this->db->idate(dol_now(), 'gmt'));
		$this->upsertBankExtrafields($bank_account_id, array(
			'wiwit_ponto_last_sync' => "'".$datetime_value."'",
			'wiwit_ponto_last_sync_error' => "''"
		));
	}

	/**
	 * Save last sync error for a bank account
	 *
	 * @param int    $bank_account_id Dolibarr bank account ID
	 * @param string $error           Error message
	 */
	private function updateLastSyncError($bank_account_id, $error)
	{
		$this->upsertBankExtrafields($bank_account_id, array(
			'wiwit_ponto_last_sync_error' => "'".$this->db->escape(dol_trunc($error, 255))."'"
		));
	}

	/**
	 * Clear last sync error (for non-fatal warnings like accountRecentlySynchronized)
	 *
	 * @param int $bank_account_id Dolibarr bank account ID
	 */
	private function clearLastSyncError($bank_account_id)
	{
		$this->upsertBankExtrafields($bank_account_id, array(
			'wiwit_ponto_last_sync_error' => "''"
		));
	}

	/**
	 * Upsert bank account extrafields (INSERT ... ON DUPLICATE KEY UPDATE)
	 *
	 * @param int   $bank_account_id Bank account ID
	 * @param array $fields          Column => SQL value pairs (already quoted)
	 */
	private function upsertBankExtrafields($bank_account_id, $fields)
	{
		$id = (int) $bank_account_id;
		$columns = array_keys($fields);
		$values = array_values($fields);

		$col_list = 'fk_object, '.implode(', ', $columns);
		$val_list = $id.', '.implode(', ', $values);
		$update_parts = array();
		foreach ($fields as $col => $val) {
			$update_parts[] = $col.' = '.$val;
		}
		$update_sql = implode(', ', $update_parts);

		if ($this->db->type == 'pgsql') {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_account_extrafields (".$col_list.") VALUES (".$val_list.")";
			$sql .= " ON CONFLICT (fk_object) DO UPDATE SET ".$update_sql;
		} else {
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."bank_account_extrafields (".$col_list.") VALUES (".$val_list.")";
			$sql .= " ON DUPLICATE KEY UPDATE ".$update_sql;
		}

		if (!$this->db->query($sql)) {
			dol_syslog('WiwitBankSync::upsertBankExtrafields SQL error: '.$this->db->lasterror(), LOG_ERR);
		}
	}

	/**
	 * Get count of pending transactions
	 *
	 * @param int $bank_account_id Bank account ID (0 for all)
	 * @return int Count
	 */
	public function countPendingTransactions($bank_account_id = 0)
	{
		global $conf;

		$sql = "SELECT COUNT(*) as cnt FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
		$sql .= " WHERE status = '".self::STATUS_PENDING."'";
		$sql .= " AND entity = ".$conf->entity;
		if ($bank_account_id > 0) {
			$sql .= " AND fk_account = ".((int) $bank_account_id);
		}

		$resql = $this->db->query($sql);
		if ($resql && $obj = $this->db->fetch_object($resql)) {
			$cnt = (int) $obj->cnt;
			$this->db->free($resql);
			return $cnt;
		}
		if ($resql) {
			$this->db->free($resql);
		}

		return 0;
	}

	// ============================================================================
	// FISCAL RECONCILIATION - Salary, VAT, Social Contributions
	// ============================================================================

	/**
	 * Find unpaid salaries that could match a transaction amount
	 *
	 * @param float $amount Absolute transaction amount
	 * @param float $tolerance Amount tolerance (default 0.01)
	 * @return array Array of Salary objects
	 */
	public function findUnpaidSalaries($amount, $tolerance = 0.01)
	{
		$abs_amount = abs($amount);

		$sql = "SELECT s.rowid, s.fk_user, s.amount, s.label, s.datesp, s.dateep, s.paye,";
		$sql .= " u.lastname, u.firstname";
		$sql .= " FROM ".MAIN_DB_PREFIX."salary as s";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."user as u ON s.fk_user = u.rowid";
		$sql .= " WHERE s.entity IN (".getEntity('salary').")";
		$sql .= " AND s.paye = 0";
		$sql .= " AND ABS(s.amount - ".((float) $abs_amount).") < ".((float) $tolerance);
		$sql .= " ORDER BY s.datesp DESC";

		$salaries = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$salary = new Salary($this->db);
				$salary->fetch($obj->rowid);
				$salary->user_lastname = $obj->lastname;
				$salary->user_firstname = $obj->firstname;
				$salaries[] = $salary;
			}
			$this->db->free($resql);
		}
		return $salaries;
	}

	/**
	 * Find unpaid social contributions that could match a transaction amount
	 *
	 * @param float $amount Absolute transaction amount
	 * @param float $tolerance Amount tolerance (default 0.01)
	 * @return array Array of ChargeSociales objects
	 */
	public function findUnpaidSocialContributions($amount, $tolerance = 0.01)
	{
		$abs_amount = abs($amount);

		$sql = "SELECT c.rowid, c.libelle, c.amount, c.date_ech, c.paye,";
		$sql .= " ct.libelle as type_label";
		$sql .= " FROM ".MAIN_DB_PREFIX."chargesociales as c";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_chargesociales as ct ON c.fk_type = ct.id";
		$sql .= " WHERE c.entity IN (".getEntity('chargesociales').")";
		$sql .= " AND c.paye = 0";
		$sql .= " AND ABS(c.amount - ".((float) $abs_amount).") < ".((float) $tolerance);
		$sql .= " ORDER BY c.date_ech DESC";

		$charges = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$charge = new ChargeSociales($this->db);
				$charge->fetch($obj->rowid);
				$charge->type_label_cached = $obj->type_label;
				$charges[] = $charge;
			}
			$this->db->free($resql);
		}
		return $charges;
	}

	/**
	 * Find unpaid VAT declarations that could match a transaction amount
	 *
	 * @param float $amount Absolute transaction amount
	 * @param float $tolerance Amount tolerance (default 0.01)
	 * @return array Array of TVA objects
	 */
	public function findUnpaidVAT($amount, $tolerance = 0.01)
	{
		$abs_amount = abs($amount);

		$sql = "SELECT t.rowid, t.label, t.amount, t.datev, t.datep, t.paye";
		$sql .= " FROM ".MAIN_DB_PREFIX."tva as t";
		$sql .= " WHERE t.entity IN (".getEntity('tva').")";
		$sql .= " AND t.paye = 0";
		$sql .= " AND ABS(t.amount - ".((float) $abs_amount).") < ".((float) $tolerance);
		$sql .= " ORDER BY t.datep DESC";

		$vats = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$tva = new Tva($this->db);
				$tva->fetch($obj->rowid);
				$vats[] = $tva;
			}
			$this->db->free($resql);
		}
		return $vats;
	}

	/**
	 * Reconcile a transaction with a salary payment
	 * @param int $staging_id Staging table rowid
	 * @param int $salary_id Salary ID
	 * @return int >0 on success, <0 on error
	 */
	public function reconcileWithSalary($staging_id, $salary_id)
	{
		return $this->reconcileWithFiscalPayment($staging_id, $salary_id, array(
			'object_class'  => 'Salary',
			'payment_class' => 'PaymentSalary',
			'id_field'      => 'fk_salary',
			'date_field'    => 'datep',
			'type_field'    => 'fk_typepayment',
			'note_field'    => 'note_private',
			'author_field'  => 'fk_user_author',
			'bank_type'     => 'payment_salary',
			'reconcile_type' => 'salary',
			'label'         => 'Salary',
		));
	}

	/**
	 * Reconcile a transaction with a social contribution payment
	 * @param int $staging_id Staging table rowid
	 * @param int $charge_id Social contribution ID
	 * @return int >0 on success, <0 on error
	 */
	public function reconcileWithSocialContribution($staging_id, $charge_id)
	{
		return $this->reconcileWithFiscalPayment($staging_id, $charge_id, array(
			'object_class'  => 'ChargeSociales',
			'payment_class' => 'PaymentSocialContribution',
			'id_field'      => 'chid',
			'date_field'    => 'datepaye',
			'type_field'    => 'paiementtype',
			'note_field'    => 'note',
			'author_field'  => 'fk_user_creat',
			'bank_type'     => 'payment_sc',
			'reconcile_type' => 'socialcontribution',
			'label'         => 'Social contribution',
			'check_paid'    => true,
		));
	}

	/**
	 * Reconcile a transaction with a VAT payment
	 * @param int $staging_id Staging table rowid
	 * @param int $tva_id TVA declaration ID
	 * @return int >0 on success, <0 on error
	 */
	public function reconcileWithVAT($staging_id, $tva_id)
	{
		return $this->reconcileWithFiscalPayment($staging_id, $tva_id, array(
			'object_class'  => 'Tva',
			'payment_class' => 'PaymentVAT',
			'id_field'      => 'chid',
			'date_field'    => 'datepaye',
			'type_field'    => 'paiementtype',
			'note_field'    => 'note',
			'author_field'  => 'fk_user_creat',
			'bank_type'     => 'payment_vat',
			'reconcile_type' => 'vat',
			'label'         => 'VAT declaration',
			'check_paid'    => true,
		));
	}

	/**
	 * Generic fiscal payment reconciliation (salary, social contribution, VAT)
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $object_id Target object ID
	 * @param array $config Payment configuration mapping
	 * @return int >0 on success, <0 on error
	 */
	private function reconcileWithFiscalPayment($staging_id, $object_id, $config)
	{
		global $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}
		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		$object = new $config['object_class']($this->db);
		if ($object->fetch($object_id) <= 0) {
			$this->error = $config['label'].' not found';
			return -3;
		}
		if (!empty($config['check_paid']) && $object->paye == 1) {
			$this->error = $config['label'].' is already fully paid';
			return -3;
		}

		$this->db->begin();
		try {
			$payment = new $config['payment_class']($this->db);
			$payment->{$config['id_field']} = $object_id;
			$payment->{$config['date_field']} = $trans['dateo'];
			$payment->amounts = array($object_id => abs($trans['amount']));
			$payment->{$config['type_field']} = self::PAYMENT_TYPE_VIR;
			$payment->num_payment = '';
			$payment->{$config['note_field']} = 'Reconciled by WiwitBankSync';
			$payment->{$config['author_field']} = $user->id;

			$result = $payment->create($user, 1);
			if ($result < 0) {
				$this->error = $payment->error ?: $config['payment_class'].' create failed';
				$this->db->rollback();
				return -4;
			}

			$bank_line_id = $payment->addPaymentToBank($user, $config['bank_type'], $trans['label'], $trans['fk_account'], '', '');
			if ($bank_line_id < 0) {
				$this->error = $payment->error ?: 'addPaymentToBank failed';
				$this->db->rollback();
				return -5;
			}

			$this->markTransactionReconciled($staging_id, $config['reconcile_type'], $payment->id);
			$this->db->commit();
			return $payment->id;
		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -6;
		}
	}

	// ============================================================================
	// QUICK INVOICE CREATION
	// ============================================================================

	/**
	 * Create a customer invoice and its payment from a transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $socid Third party ID
	 * @param string $label Invoice label
	 * @param float $vat_rate VAT rate (e.g., 21 for 21%)
	 * @return int >0 invoice ID on success, <0 on error
	 */
	public function createCustomerInvoiceWithPayment($staging_id, $socid, $label, $vat_rate = 0)
	{
		global $user, $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		if ($trans['amount'] <= 0) {
			$this->error = 'Transaction amount must be positive for customer invoice';
			return -3;
		}

		$this->db->begin();

		try {
			// Calculate HT amount from TTC
			$amount_ttc = abs($trans['amount']);
			$amount_ht = $amount_ttc / (1 + ($vat_rate / 100));


			// Create invoice
			$invoice = new Facture($this->db);
			$invoice->socid = $socid;
			$invoice->type = Facture::TYPE_STANDARD;
			$invoice->date = $trans['dateo'];
			$invoice->cond_reglement_id = 0;
			$invoice->mode_reglement_id = 6; // VIR
			$invoice->note_private = 'Created by WiwitBankSync from bank transaction: '.$trans['ponto_id'];

			$result = $invoice->create($user);
			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -4;
			}

			// Add line
			$result = $invoice->addline(
				$label,
				$amount_ht,
				1,                // qty
				$vat_rate,        // tva_tx
				0,                // localtax1_tx
				0,                // localtax2_tx
				0,                // fk_product
				0,                // remise_percent
				'',               // date_start
				'',               // date_end
				0,                // ventil
				0,                // info_bits
				0,                // fk_remise_except
				'HT',             // price_base_type
				$amount_ht,       // pu_ttc
				0,                // type
				-1,               // rang
				0,                // special_code
				'',               // origin
				0,                // origin_id
				0,                // fk_parent_line
				''                // fk_fournprice
			);

			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -5;
			}

			// Validate invoice
			$result = $invoice->validate($user);
			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -6;
			}

			// Create payment
			$paiement = new Paiement($this->db);
			$paiement->datepaye = $trans['dateo'];
			$this->setPaymentAmounts($paiement, $trans['fk_account'], array($invoice->id => $amount_ttc));
			$paiement->paiementid = self::PAYMENT_TYPE_VIR;
			$paiement->num_payment = '';
			$paiement->note_private = 'Created by WiwitBankSync';

			$result = $paiement->create($user, 1);
			if ($result < 0) {
				$this->error = $paiement->error;
				$this->db->rollback();
				return -7;
			}

			// Add bank line
			$bank_line_id = $paiement->addPaymentToBank($user, 'payment', $trans['label'], $trans['fk_account'], '', '');
			if ($bank_line_id < 0) {
				$this->error = $paiement->error;
				$this->db->rollback();
				return -8;
			}

			// Mark transaction as reconciled + clear stale suggestions on same invoice
			$this->markTransactionReconciled($staging_id, 'customer', $paiement->id, $invoice->id);

			// Auto-learn thirdparty matching criteria for future transactions
			$this->learnThirdPartyMatch($staging_id, $invoice->socid);

			$this->db->commit();
			return $invoice->id;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -9;
		}
	}

	/**
	 * Create a supplier invoice and its payment from a transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $socid Third party ID
	 * @param string $ref_supplier Supplier reference
	 * @param string $label Invoice label
	 * @param float $vat_rate VAT rate (e.g., 21 for 21%)
	 * @return int >0 invoice ID on success, <0 on error
	 */
	public function createSupplierInvoiceWithPayment($staging_id, $socid, $ref_supplier, $label, $vat_rate = 0)
	{
		global $user, $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		if ($trans['amount'] >= 0) {
			$this->error = 'Transaction amount must be negative for supplier invoice';
			return -3;
		}

		$this->db->begin();

		try {
			// Calculate HT amount from TTC
			$amount_ttc = abs($trans['amount']);
			$amount_ht = $amount_ttc / (1 + ($vat_rate / 100));


			// Create supplier invoice
			$invoice = new FactureFournisseur($this->db);
			$invoice->socid = $socid;
			$invoice->type = FactureFournisseur::TYPE_STANDARD;
			$invoice->date = $trans['dateo'];
			$invoice->ref_supplier = $ref_supplier;
			$invoice->cond_reglement_id = 0;
			$invoice->mode_reglement_id = 6; // VIR
			$invoice->note_private = 'Created by WiwitBankSync from bank transaction: '.$trans['ponto_id'];

			$result = $invoice->create($user);
			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -4;
			}

			// Add line
			$result = $invoice->addline(
				$label,
				$amount_ht,
				$vat_rate,        // tva_tx
				0,                // localtax1_tx
				0,                // localtax2_tx
				1,                // qty
				0,                // fk_product
				0,                // remise_percent
				'',               // date_start
				'',               // date_end
				0,                // ventil
				0,                // info_bits
				'HT',             // price_base_type
				0,                // type
				-1,               // rang
				0                 // special_code
			);

			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -5;
			}

			// Validate invoice
			$result = $invoice->validate($user);
			if ($result < 0) {
				$this->error = $invoice->error;
				$this->db->rollback();
				return -6;
			}

			// Create payment
			$paiement = new PaiementFourn($this->db);
			$paiement->datepaye = $trans['dateo'];
			$this->setPaymentAmounts($paiement, $trans['fk_account'], array($invoice->id => $amount_ttc));
			$paiement->paiementid = self::PAYMENT_TYPE_VIR;
			$paiement->num_payment = '';
			$paiement->note_private = 'Created by WiwitBankSync';

			$result = $paiement->create($user, 1);
			if ($result < 0) {
				$this->error = $paiement->error;
				$this->db->rollback();
				return -7;
			}

			// Add bank line
			$bank_line_id = $paiement->addPaymentToBank($user, 'payment_supplier', $trans['label'], $trans['fk_account'], '', '');
			if ($bank_line_id < 0) {
				$this->error = $paiement->error;
				$this->db->rollback();
				return -8;
			}

			// Mark transaction as reconciled + clear stale suggestions on same invoice
			$this->markTransactionReconciled($staging_id, 'supplier', $paiement->id, $invoice->id);

			// Auto-learn thirdparty matching criteria for future transactions
			$this->learnThirdPartyMatch($staging_id, $invoice->socid);

			$this->db->commit();
			return $invoice->id;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -9;
		}
	}

	// ============================================================================
	// RULES ENGINE
	// ============================================================================

	/**
	 * Load all active rules ordered by priority
	 *
	 * @return array Array of BanksyncRule objects
	 */
	public function loadRules()
	{
		if ($this->cachedRules === null) {
			$ruleObj = new BanksyncRule($this->db);
			$this->cachedRules = $ruleObj->fetchAll(true);
		}
		return $this->cachedRules;
	}

	/**
	 * Apply rules to a transaction and optionally execute the matching action
	 *
	 * @param int $staging_id Staging table rowid
	 * @param bool $auto_execute Execute the action automatically if rule allows
	 * @return array|null Result with 'rule', 'action_type', 'executed' or null if no match
	 */
	public function applyRulesToTransaction($staging_id, $auto_execute = false)
	{
		$trans = $this->getTransaction($staging_id);
		if (!$trans || $trans['status'] !== self::STATUS_PENDING) {
			return null;
		}

		// Skip if already matched or has a suggestion (e.g. from auto-reconcile)
		if (!empty($trans['suggested_match_type']) || !empty($trans['fk_rule_applied'])) {
			return null;
		}

		$rules = $this->loadRules();

		foreach ($rules as $rule) {
			if ($rule->matches($trans)) {
				$result = array(
					'rule' => $rule,
					'action_type' => $rule->action_type,
					'executed' => false
				);

				// Execute if auto_execute is enabled for both the call and the rule
				if ($auto_execute && $rule->action_auto_execute) {
					$exec_result = $this->executeRuleAction($staging_id, $rule);
					$result['executed'] = ($exec_result > 0);
					$result['exec_result'] = $exec_result;
				} else {
					// Store the suggestion
					$this->setSuggestedMatch($staging_id, $rule->action_type, $rule->id, 'rule');
				}

				return $result;
			}
		}

		return null;
	}

	/**
	 * Execute the action defined by a rule
	 *
	 * @param int $staging_id Staging table rowid
	 * @param BanksyncRule $rule Rule to execute
	 * @return int >0 on success, <0 on error
	 */
	public function executeRuleAction($staging_id, $rule)
	{
		global $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			return -1;
		}

		switch ($rule->action_type) {
			case 'various':
				if (empty($rule->action_accounting_code)) {
					$this->error = 'No accounting code defined in rule';
					return -2;
				}
				// Validate accounting code exists
				$sqlAcc = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."accounting_account";
				$sqlAcc .= " WHERE account_number = '".$this->db->escape($rule->action_accounting_code)."'";
				$sqlAcc .= " AND fk_pcg_version IN (SELECT pcg_version FROM ".MAIN_DB_PREFIX."accounting_system WHERE rowid = ".getDolGlobalInt('CHARTOFACCOUNTS').")";
				$resAcc = $this->db->query($sqlAcc);
				if ($resAcc) {
					$objAcc = $this->db->fetch_object($resAcc);
					$this->db->free($resAcc);
					if ($objAcc->nb == 0) {
						$this->error = "Accounting code '".$rule->action_accounting_code."' not found in chart of accounts";
						dol_syslog("WiwitBankSync: ".$this->error, LOG_ERR);
						return -2;
					}
				}
				$sens = $trans['amount'] > 0 ? '1' : '0';
				$label = $rule->action_label ? $rule->action_label : $trans['label'];
				$result = $this->createVariousPayment($staging_id, $rule->action_accounting_code, $sens, $label);
				if ($result > 0) {
					$this->markRuleApplied($staging_id, $rule->id);
				}
				return $result;

			case 'ignore':
				$result = $this->ignoreTransaction($staging_id);
				if ($result > 0) {
					$this->markRuleApplied($staging_id, $rule->id);
				}
				return $result;

			default:
				$this->error = 'Unknown action type: '.$rule->action_type;
				return -3;
		}
	}

	/**
	 * Apply rules to all pending transactions
	 *
	 * @param int $bank_account_id Bank account ID (0 for all)
	 * @param bool $auto_execute Execute actions automatically
	 * @return array Results with counts
	 */
	public function applyRulesToAllPending($bank_account_id = 0, $auto_execute = false)
	{
		$results = array(
			'total' => 0,
			'matched' => 0,
			'executed' => 0,
			'errors' => 0
		);

		$transactions = $this->getPendingTransactions($bank_account_id);
		$results['total'] = count($transactions);

		foreach ($transactions as $trans) {
			$match = $this->applyRulesToTransaction($trans['rowid'], $auto_execute);
			if ($match) {
				$results['matched']++;
				if (!empty($match['executed'])) {
					$results['executed']++;
				}
			}
		}

		return $results;
	}

	/**
	 * Mark a rule as applied to a transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $rule_id Rule ID
	 */
	private function markRuleApplied($staging_id, $rule_id)
	{
		global $conf;

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " fk_rule_applied = ".((int) $rule_id);
		$sql .= " WHERE rowid = ".((int) $staging_id);
		$sql .= " AND entity = ".$conf->entity;

		$this->db->query($sql);
	}

	/**
	 * Set suggested match for a transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param string $match_type Match type (customer_invoice, supplier_invoice, order, etc.)
	 * @param int $match_id Match ID (rule or object ID)
	 * @param string $match_info Additional info about match method (ogm, reference, iban_amount)
	 */
	private function setSuggestedMatch($staging_id, $match_type, $match_id, $match_info = '')
	{
		global $conf;

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " suggested_match_type = '".$this->db->escape($match_type)."',";
		$sql .= " suggested_match_id = ".((int) $match_id);
		if (!empty($match_info)) {
			$sql .= ", suggested_match_info = '".$this->db->escape($match_info)."'";
		}
		$sql .= " WHERE rowid = ".((int) $staging_id);
		$sql .= " AND entity = ".$conf->entity;

		if (!$this->db->query($sql)) {
			dol_syslog('WiwitBankSync::setSuggestedMatch SQL error: '.$this->db->lasterror(), LOG_ERR);
			return;
		}

		dol_syslog("WiwitBankSync: Stored suggestion - staging_id=$staging_id type=$match_type id=$match_id info=$match_info", LOG_DEBUG);
	}

	// ============================================================================
	// INTERNAL TRANSFERS DETECTION
	// ============================================================================

	/**
	 * Detect potential internal transfers between bank accounts
	 *
	 * @param int $date_tolerance Number of days tolerance for matching (default 3)
	 * @return array Array of potential transfer pairs
	 */
	public function detectInternalTransfers($date_tolerance = 3)
	{
		global $conf;

		$transfers = array();

		// Find all pending outgoing transactions (negative amounts)
		$sql = "SELECT t1.rowid as from_id, t1.fk_account as from_account, t1.amount as from_amount,";
		$sql .= " t1.dateo as from_date, t1.label as from_label, t1.counterpart_iban as from_counterpart_iban,";
		$sql .= " ba1.ref as from_account_ref, ba1.label as from_account_label, ba1.iban_prefix as from_account_iban,";
		$sql .= " t2.rowid as to_id, t2.fk_account as to_account, t2.amount as to_amount,";
		$sql .= " t2.dateo as to_date, t2.label as to_label, t2.counterpart_iban as to_counterpart_iban,";
		$sql .= " ba2.ref as to_account_ref, ba2.label as to_account_label, ba2.iban_prefix as to_account_iban";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t1";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account as ba1 ON t1.fk_account = ba1.rowid";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t2 ON t2.entity = t1.entity";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account as ba2 ON t2.fk_account = ba2.rowid";
		$sql .= " WHERE t1.entity = ".$conf->entity;
		$sql .= " AND t1.status = '".self::STATUS_PENDING."'";
		$sql .= " AND t2.status = '".self::STATUS_PENDING."'";
		$sql .= " AND t1.amount < 0"; // Outgoing from account 1
		$sql .= " AND t2.amount > 0"; // Incoming to account 2
		$sql .= " AND t1.fk_account != t2.fk_account"; // Different accounts
		$sql .= " AND ABS(t1.amount + t2.amount) < 0.01"; // Same absolute amount
		if ($this->db->type == 'pgsql') {
			$sql .= " AND ABS(EXTRACT(DAY FROM (t1.dateo::timestamp - t2.dateo::timestamp))) <= ".((int) $date_tolerance);
		} else {
			$sql .= " AND ABS(DATEDIFF(t1.dateo, t2.dateo)) <= ".((int) $date_tolerance);
		}
		// Try to match by IBAN: counterpart IBAN of one should match account IBAN of other
		$sql .= " AND (";
		$sql .= "   (REPLACE(REPLACE(REPLACE(UPPER(t1.counterpart_iban), ' ', ''), '-', ''), '.', '') = REPLACE(REPLACE(REPLACE(UPPER(ba2.iban_prefix), ' ', ''), '-', ''), '.', '') AND ba2.iban_prefix IS NOT NULL AND ba2.iban_prefix != '')";
		$sql .= "   OR (REPLACE(REPLACE(REPLACE(UPPER(t2.counterpart_iban), ' ', ''), '-', ''), '.', '') = REPLACE(REPLACE(REPLACE(UPPER(ba1.iban_prefix), ' ', ''), '-', ''), '.', '') AND ba1.iban_prefix IS NOT NULL AND ba1.iban_prefix != '')";
		$sql .= " )";
		$sql .= " AND t1.fk_internal_transfer IS NULL";
		$sql .= " AND t2.fk_internal_transfer IS NULL";
		$sql .= " ORDER BY t1.dateo DESC";
		$sql .= $this->db->plimit(200);

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$transfers[] = array(
					'from' => array(
						'rowid' => $obj->from_id,
						'fk_account' => $obj->from_account,
						'account_ref' => $obj->from_account_ref,
						'account_label' => $obj->from_account_label,
						'amount' => $obj->from_amount,
						'dateo' => $this->db->jdate($obj->from_date),
						'label' => $obj->from_label
					),
					'to' => array(
						'rowid' => $obj->to_id,
						'fk_account' => $obj->to_account,
						'account_ref' => $obj->to_account_ref,
						'account_label' => $obj->to_account_label,
						'amount' => $obj->to_amount,
						'dateo' => $this->db->jdate($obj->to_date),
						'label' => $obj->to_label
					)
				);
			}
			$this->db->free($resql);
		}

		return $transfers;
	}

	/**
	 * Find potential internal transfer match for a specific transaction
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $date_tolerance Number of days tolerance
	 * @return array|null Matching transaction or null
	 */
	public function findInternalTransferMatch($staging_id, $date_tolerance = 3)
	{
		global $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			return null;
		}

		// Get the IBAN of the current account
		$sql_account = "SELECT iban_prefix FROM ".MAIN_DB_PREFIX."bank_account WHERE rowid = ".((int) $trans['fk_account']);
		$sql_account .= " AND entity IN (".getEntity('bank_account').")";
		$resql = $this->db->query($sql_account);
		$current_account_iban = '';
		if ($resql && $this->db->num_rows($resql) > 0) {
			$obj = $this->db->fetch_object($resql);
			$current_account_iban = self::normalizeIBAN($obj->iban_prefix ?? '');
		}
		if ($resql) {
			$this->db->free($resql);
		}

		// Search for matching transaction on another account
		$opposite_sign = $trans['amount'] > 0 ? '<' : '>';
		$abs_amount = abs($trans['amount']);

		$sql = "SELECT t.rowid, t.fk_account, t.amount, t.dateo, t.label, t.counterpart_iban,";
		$sql .= " ba.ref as account_ref, ba.label as account_label, ba.iban_prefix";
		$sql .= " FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions as t";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."bank_account as ba ON t.fk_account = ba.rowid";
		$sql .= " WHERE t.entity = ".$conf->entity;
		$sql .= " AND t.status = '".self::STATUS_PENDING."'";
		$sql .= " AND t.rowid != ".((int) $staging_id);
		$sql .= " AND t.fk_account != ".((int) $trans['fk_account']);
		$sql .= " AND t.amount ".$opposite_sign." 0";
		$sql .= " AND ABS(ABS(t.amount) - ".((float) $abs_amount).") < 0.01";
		if ($this->db->type == 'pgsql') {
			$sql .= " AND ABS(EXTRACT(DAY FROM (t.dateo::timestamp - '".$this->db->idate($trans['dateo'])."'::timestamp))) <= ".((int) $date_tolerance);
		} else {
			$sql .= " AND ABS(DATEDIFF(t.dateo, '".$this->db->idate($trans['dateo'])."')) <= ".((int) $date_tolerance);
		}
		$sql .= " AND t.fk_internal_transfer IS NULL";

		// Match by IBAN (normalize: remove spaces, dashes, dots)
		if (!empty($trans['counterpart_iban'])) {
			$counterpart_iban = self::normalizeIBAN($trans['counterpart_iban']);
			$sql .= " AND REPLACE(REPLACE(REPLACE(UPPER(ba.iban_prefix), ' ', ''), '-', ''), '.', '') = '".$this->db->escape($counterpart_iban)."'";
		} elseif (!empty($current_account_iban)) {
			$current_account_iban = self::normalizeIBAN($current_account_iban);
			$sql .= " AND REPLACE(REPLACE(REPLACE(UPPER(t.counterpart_iban), ' ', ''), '-', ''), '.', '') = '".$this->db->escape($current_account_iban)."'";
		} else {
			return null; // Can't match without IBAN information
		}

		$sql .= " LIMIT 1";

		$resql = $this->db->query($sql);
		if ($resql && $obj = $this->db->fetch_object($resql)) {
			$match = array(
				'rowid' => $obj->rowid,
				'fk_account' => $obj->fk_account,
				'account_ref' => $obj->account_ref,
				'account_label' => $obj->account_label,
				'amount' => $obj->amount,
				'dateo' => $this->db->jdate($obj->dateo),
				'label' => $obj->label
			);
			$this->db->free($resql);
			return $match;
		}
		if ($resql) {
			$this->db->free($resql);
		}

		// Fallback: check if counterpart IBAN matches another Dolibarr bank account
		// (for accounts not synced via Ponto: Stripe, CB, savings, etc.)
		if (!empty($trans['counterpart_iban'])) {
			$counterpart_iban = self::normalizeIBAN($trans['counterpart_iban']);
			$sql2 = "SELECT rowid, ref, label as account_label, iban_prefix";
			$sql2 .= " FROM ".MAIN_DB_PREFIX."bank_account";
			$sql2 .= " WHERE rowid != ".((int) $trans['fk_account']);
			$sql2 .= " AND entity IN (".getEntity('bank_account').")";
			$sql2 .= " AND clos = 0";
			$sql2 .= " AND REPLACE(REPLACE(REPLACE(UPPER(iban_prefix), ' ', ''), '-', ''), '.', '') = '".$this->db->escape($counterpart_iban)."'";
			$sql2 .= " LIMIT 1";

			$resql2 = $this->db->query($sql2);
			if ($resql2 && $obj2 = $this->db->fetch_object($resql2)) {
				$match = array(
					'rowid' => null, // No staging transaction for the other side
					'fk_account' => $obj2->rowid,
					'account_ref' => $obj2->ref,
					'account_label' => $obj2->account_label,
					'amount' => -$trans['amount'],
					'dateo' => $trans['dateo'],
					'label' => $trans['label'],
					'single_side' => true // Flag: only one transaction in staging
				);
				$this->db->free($resql2);
				return $match;
			}
			if ($resql2) {
				$this->db->free($resql2);
			}
		}

		return null;
	}

	/**
	 * Create an internal transfer from two matching transactions
	 *
	 * @param int $staging_id_from Transaction ID of the outgoing transfer
	 * @param int $staging_id_to Transaction ID of the incoming transfer
	 * @return int >0 on success (bank transfer ID), <0 on error
	 */
	public function createInternalTransfer($staging_id_from, $staging_id_to)
	{
		global $user;

		$trans_from = $this->getTransaction($staging_id_from);
		$trans_to = $this->getTransaction($staging_id_to);

		if (!$trans_from || !$trans_to) {
			$this->error = 'Transaction(s) not found';
			return -1;
		}

		if ($trans_from['status'] !== self::STATUS_PENDING || $trans_to['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction(s) already processed';
			return -2;
		}

		// Validate bank account references exist (LEFT JOIN can return NULL if account deleted)
		if (empty($trans_from['account_ref']) || empty($trans_to['account_ref'])) {
			$this->error = 'Bank account reference missing for one or both transactions';
			return -3;
		}

		// Validate: from should be negative (outgoing), to should be positive (incoming)
		if ($trans_from['amount'] >= 0 || $trans_to['amount'] <= 0) {
			$this->error = 'Invalid transaction direction for internal transfer';
			return -4;
		}

		// Validate amounts match
		if (abs(abs($trans_from['amount']) - abs($trans_to['amount'])) > 0.01) {
			$this->error = 'Transaction amounts do not match';
			return -5;
		}

		$this->db->begin();

		try {
			$amount = abs($trans_from['amount']);
			$label = 'Internal transfer: '.$trans_from['account_ref'].' -> '.$trans_to['account_ref'];

			// Load bank accounts
			$account_from = new Account($this->db);
			$account_from->fetch($trans_from['fk_account']);

			$account_to = new Account($this->db);
			$account_to->fetch($trans_to['fk_account']);

			// Create bank line for source account (debit)
			$bank_line_from = $account_from->addline(
				$trans_from['dateo'],
				self::BANK_TYPE_VIR,
				$label,
				-$amount,
				'',
				'',
				$user,
				'',
				'',
				'',
				$trans_from['datev'] ?: $trans_from['dateo']
			);

			if ($bank_line_from <= 0) {
				$this->error = 'Failed to create bank line (source): '.(!empty($account_from->error) ? $account_from->error : 'unknown error');
				dol_syslog('WiwitBankSync::createInternalTransfer: '.$this->error, LOG_ERR);
				$this->db->rollback();
				return -6;
			}

			// Create bank line for destination account (credit)
			$bank_line_to = $account_to->addline(
				$trans_to['dateo'],
				self::BANK_TYPE_VIR,
				$label,
				$amount,
				'',
				'',
				$user,
				'',
				'',
				'',
				$trans_to['datev'] ?: $trans_to['dateo']
			);

			if ($bank_line_to <= 0) {
				$this->error = 'Failed to create bank line (destination): '.(!empty($account_to->error) ? $account_to->error : 'unknown error');
				dol_syslog('WiwitBankSync::createInternalTransfer: '.$this->error, LOG_ERR);
				$this->db->rollback();
				return -7;
			}

			// Link the two bank lines together as internal transfer (like Dolibarr core transfer.php)
			$result1 = $account_from->add_url_line($bank_line_from, $bank_line_to, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');
			$result2 = $account_to->add_url_line($bank_line_to, $bank_line_from, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');
			if ($result1 < 0 || $result2 < 0) {
				dol_syslog('WiwitBankSync::createInternalTransfer: Warning - failed to link transfer bank lines', LOG_WARNING);
			}

			// Mark both transactions as reconciled and link them
			$this->markTransactionReconciled($staging_id_from, 'internal_transfer', $bank_line_from);
			$this->markTransactionReconciled($staging_id_to, 'internal_transfer', $bank_line_to);
			$this->linkInternalTransfers($staging_id_from, $staging_id_to);

			$this->db->commit();
			return $bank_line_from;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -7;
		}
	}

	/**
	 * Create an internal transfer when only one side is in staging
	 * (counterpart account is a Dolibarr bank account not synced via Ponto)
	 *
	 * @param int $staging_id Staging transaction ID
	 * @param int $other_account_id Dolibarr bank account ID of the other side
	 * @return int >0 on success, <0 on error
	 */
	public function createSingleSideTransfer($staging_id, $other_account_id)
	{
		global $user;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		$account_ponto = new Account($this->db);
		$account_ponto->fetch($trans['fk_account']);

		$account_other = new Account($this->db);
		if ($account_other->fetch($other_account_id) <= 0) {
			$this->error = 'Other bank account not found';
			return -3;
		}

		$amount = abs($trans['amount']);
		$label = 'Internal transfer: '.$account_ponto->ref.' <-> '.$account_other->ref;

		// Determine which is from/to
		if ($trans['amount'] < 0) {
			$account_from = $account_ponto;
			$account_to = $account_other;
		} else {
			$account_from = $account_other;
			$account_to = $account_ponto;
		}

		$this->db->begin();

		try {
			// Create bank line for source account (debit)
			$bank_line_from = $account_from->addline(
				$trans['dateo'],
				self::BANK_TYPE_VIR,
				$label,
				-$amount,
				'',
				'',
				$user,
				'',
				'',
				'',
				$trans['datev'] ?: $trans['dateo']
			);

			if ($bank_line_from <= 0) {
				$this->error = 'Failed to create bank line (source): '.(!empty($account_from->error) ? $account_from->error : 'unknown error');
				$this->db->rollback();
				return -4;
			}

			// Create bank line for destination account (credit)
			$bank_line_to = $account_to->addline(
				$trans['dateo'],
				self::BANK_TYPE_VIR,
				$label,
				$amount,
				'',
				'',
				$user,
				'',
				'',
				'',
				$trans['datev'] ?: $trans['dateo']
			);

			if ($bank_line_to <= 0) {
				$this->error = 'Failed to create bank line (destination): '.(!empty($account_to->error) ? $account_to->error : 'unknown error');
				$this->db->rollback();
				return -5;
			}

			// Link the two bank lines together as internal transfer
			$account_from->add_url_line($bank_line_from, $bank_line_to, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');
			$account_to->add_url_line($bank_line_to, $bank_line_from, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert');

			// Mark the staging transaction as reconciled
			$this->markTransactionReconciled($staging_id, 'internal_transfer', $bank_line_from);

			$this->db->commit();
			return $bank_line_from;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -6;
		}
	}

	/**
	 * Link two transactions as internal transfers
	 *
	 * @param int $staging_id_from First transaction ID
	 * @param int $staging_id_to Second transaction ID
	 */
	private function linkInternalTransfers($staging_id_from, $staging_id_to)
	{
		global $conf;

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " fk_internal_transfer = ".((int) $staging_id_to);
		$sql .= " WHERE rowid = ".((int) $staging_id_from);
		$sql .= " AND entity = ".$conf->entity;
		if (!$this->db->query($sql)) {
			dol_syslog('WiwitBankSync::linkInternalTransfers SQL error (from→to): '.$this->db->lasterror(), LOG_ERR);
		}

		$sql = "UPDATE ".MAIN_DB_PREFIX."wiwitbanksync_transactions SET";
		$sql .= " fk_internal_transfer = ".((int) $staging_id_from);
		$sql .= " WHERE rowid = ".((int) $staging_id_to);
		$sql .= " AND entity = ".$conf->entity;
		if (!$this->db->query($sql)) {
			dol_syslog('WiwitBankSync::linkInternalTransfers SQL error (to→from): '.$this->db->lasterror(), LOG_ERR);
		}
	}

	// ============================================================================
	// RECONCILIATION TYPE CHECKS
	// ============================================================================

	/**
	 * Check if a reconciliation type is enabled
	 *
	 * @param string $type Reconciliation type (CUSTOMER_INVOICE, ORDER, PROPAL, DONATION, MEMBER, etc.)
	 * @return bool True if enabled
	 */
	public function isReconciliationTypeEnabled($type)
	{
		$constname = 'WIWITBANKSYNC_RECONCILE_'.strtoupper($type);
		return getDolGlobalString($constname, '0') == '1';  // Default OFF
	}

	// ============================================================================
	// ORDER RECONCILIATION
	// ============================================================================

	/**
	 * Find matching order using configured matching methods
	 *
	 * @param float $amount Absolute amount
	 * @param string $label Transaction label
	 * @param string $iban Counterpart IBAN
	 * @return array|null Match info with order_id, match_method, auto
	 */
	private function findOrderMatch($amount, $label, $iban)
	{
		if (!isModEnabled('commande')) {
			return null;
		}

		$auto_reference = getDolGlobalString('WIWITBANKSYNC_MATCH_REFERENCE', '0') == '1';
		
		// LEVEL 1: Order reference in label (e.g., CO2501-0001)
		$ref = $this->extractOrderRef($label);
		if ($ref) {
			$order = new Commande($this->db);
			if ($order->fetch(0, $ref) > 0) {
				// Check: validated/in progress, not invoiced, amount matches
				if (in_array($order->statut, array(1, 2)) && $order->billed == 0 && abs($order->total_ttc - $amount) < 0.01) {
					return array(
						'order_id' => $order->id,
						'match_method' => 'reference',
						'auto' => $auto_reference
					);
				}
			}
		}

		return null;
	}

	/**
	 * Find matching proposal using configured matching methods
	 *
	 * @param float $amount Absolute amount
	 * @param string $label Transaction label
	 * @param string $iban Counterpart IBAN
	 * @return array|null Match info with propal_id, match_method, auto
	 */
	private function findPropalMatch($amount, $label, $iban)
	{
		if (!isModEnabled('propal')) {
			return null;
		}

		$auto_reference = getDolGlobalString('WIWITBANKSYNC_MATCH_REFERENCE', '0') == '1';
		
		// LEVEL 1: Proposal reference in label (e.g., PR2501-0001)
		$ref = $this->extractPropalRef($label);
		if ($ref) {
			$propal = new Propal($this->db);
			if ($propal->fetch(0, $ref) > 0) {
				// Check: signed, amount matches
				if ($propal->statut == 2 && abs($propal->total_ttc - $amount) < 0.01) {
					return array(
						'propal_id' => $propal->id,
						'match_method' => 'reference',
						'auto' => $auto_reference
					);
				}
			}
		}

		return null;
	}

	private function extractPropalRef($label)
	{
		return $this->extractDocRef($label, '/\b(PR\d{4}-\d+|PROP\d{4}-\d+)\b/i', 'Propal');
	}

	private function extractOrderRef($label)
	{
		return $this->extractDocRef($label, '/\b(CO\d{4}-\d+|CMD\d{4}-\d+)\b/i', 'Commande');
	}

	/**
	 * Extract document reference from label using specific pattern, with generic fallback
	 *
	 * @param string $label Transaction label
	 * @param string $specificPattern Regex for known prefixes
	 * @param string $className Dolibarr class to verify generic matches
	 * @return string|null Reference or null
	 */
	private function extractDocRef($label, $specificPattern, $className)
	{
		if (preg_match($specificPattern, $label, $matches)) {
			return strtoupper($matches[1]);
		}
		if (preg_match('/\b([A-Z]{2,4}\d{4,6}-\d{4,})\b/', $label, $matches)) {
			$obj = new $className($this->db);
			if ($obj->fetch(0, $matches[1]) > 0) {
				return $matches[1];
			}
		}
		return null;
	}

	/**
	 * Find unpaid orders matching an amount
	 *
	 * @param float $amount Amount to match
	 * @param float $tolerance Tolerance for amount matching (default 0.01)
	 * @return array Array of matching orders
	 */
	public function findUnpaidOrders($amount, $tolerance = 0.01)
	{
		global $conf;

		if (!isModEnabled('commande')) {
			return array();
		}

		$orders = array();
		$abs_amount = abs($amount);

		$sql = "SELECT c.rowid, c.ref, c.total_ttc, c.fk_soc, c.date_commande, c.fk_statut,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."commande as c";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON c.fk_soc = s.rowid";
		$sql .= " WHERE c.entity IN (".getEntity('commande').")";
		$sql .= " AND c.fk_statut IN (1, 2)"; // Validated or In progress
		$sql .= " AND c.facture = 0"; // Not yet invoiced
		$sql .= " AND ABS(c.total_ttc - ".((float) $abs_amount).") < ".((float) $tolerance);
		$sql .= " ORDER BY c.date_commande DESC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$order = new Commande($this->db);
				$order->id = $obj->rowid;
				$order->ref = $obj->ref;
				$order->total_ttc = $obj->total_ttc;
				$order->socid = $obj->fk_soc;
				$order->date_commande = $this->db->jdate($obj->date_commande);
				$order->statut = $obj->fk_statut;
				$order->thirdparty_name = $obj->thirdparty_name;
				$orders[] = $order;
			}
			$this->db->free($resql);
		}

		return $orders;
	}

	/**
	 * Reconcile a transaction with an order (creates invoice + payment)
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $order_id Order ID
	 * @return int >0 on success (invoice ID), <0 on error
	 */
	public function reconcileWithOrder($staging_id, $order_id)
	{
		global $user, $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		if ($trans['amount'] <= 0) {
			$this->error = 'Transaction amount must be positive for order reconciliation';
			return -3;
		}

		$order = new Commande($this->db);
		if ($order->fetch($order_id) <= 0) {
			$this->error = 'Order not found';
			return -4;
		}

		$this->db->begin();

		try {
			// Create invoice from order
			$invoice = new Facture($this->db);
			$invoice->socid = $order->socid;
			$result = $invoice->createFromOrder($order, $user);

			if ($result < 0) {
				$this->error = $invoice->error ?: 'Failed to create invoice from order';
				$this->db->rollback();
				return -5;
			}

			// Classify order as billed
			$result = $order->classifyBilled($user);
			if ($result < 0) {
				$this->error = $order->error ?: 'Failed to classify order as billed';
				$this->db->rollback();
				return -6;
			}

			// Validate invoice
			$result = $invoice->validate($user);
			if ($result < 0) {
				$this->error = $invoice->error ?: 'Failed to validate invoice';
				$this->db->rollback();
				return -7;
			}

			$account = new Account($this->db);
			$account->fetch($trans['fk_account']);

			$payment_id = $this->createPayment($account, $invoice, abs($trans['amount']), $trans['dateo'], '(CustomerInvoicePayment)', 'customer');
			if ($payment_id < 0) {
				$this->db->rollback();
				return -8;
			}

			$this->markTransactionReconciled($staging_id, 'order', $payment_id);
			$this->db->commit();
			return $invoice->id;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -9;
		}
	}

	// ============================================================================
	// PROPOSAL RECONCILIATION
	// ============================================================================

	/**
	 * Find signed proposals matching an amount
	 *
	 * @param float $amount Amount to match
	 * @param float $tolerance Tolerance for amount matching (default 0.01)
	 * @return array Array of matching proposals
	 */
	public function findSignedPropals($amount, $tolerance = 0.01)
	{
		global $conf;

		if (!isModEnabled('propal')) {
			return array();
		}

		$propals = array();
		$abs_amount = abs($amount);

		$sql = "SELECT p.rowid, p.ref, p.total_ttc, p.fk_soc, p.datep, p.fk_statut,";
		$sql .= " s.nom as thirdparty_name";
		$sql .= " FROM ".MAIN_DB_PREFIX."propal as p";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON p.fk_soc = s.rowid";
		$sql .= " WHERE p.entity IN (".getEntity('propal').")";
		$sql .= " AND p.fk_statut = 2"; // Signed
		$sql .= " AND ABS(p.total_ttc - ".((float) $abs_amount).") < ".((float) $tolerance);
		$sql .= " ORDER BY p.datep DESC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$propal = new Propal($this->db);
				$propal->id = $obj->rowid;
				$propal->ref = $obj->ref;
				$propal->total_ttc = $obj->total_ttc;
				$propal->socid = $obj->fk_soc;
				$propal->datep = $this->db->jdate($obj->datep);
				$propal->statut = $obj->fk_statut;
				$propal->thirdparty_name = $obj->thirdparty_name;
				$propals[] = $propal;
			}
			$this->db->free($resql);
		}

		return $propals;
	}

	/**
	 * Reconcile a transaction with a proposal (creates order + invoice + payment)
	 *
	 * @param int $staging_id Staging table rowid
	 * @param int $propal_id Proposal ID
	 * @return int >0 on success (invoice ID), <0 on error
	 */
	public function reconcileWithPropal($staging_id, $propal_id)
	{
		global $user, $conf;

		$trans = $this->getTransaction($staging_id);
		if (!$trans) {
			$this->error = 'Transaction not found';
			return -1;
		}

		if ($trans['status'] !== self::STATUS_PENDING) {
			$this->error = 'Transaction already processed';
			return -2;
		}

		if ($trans['amount'] <= 0) {
			$this->error = 'Transaction amount must be positive for proposal reconciliation';
			return -3;
		}

		$propal = new Propal($this->db);
		if ($propal->fetch($propal_id) <= 0) {
			$this->error = 'Proposal not found';
			return -4;
		}

		$this->db->begin();

		try {
			// Create order from proposal
			$order = new Commande($this->db);
			$result = $order->createFromPropal($propal, $user);

			if ($result < 0) {
				$this->error = $order->error ?: 'Failed to create order from proposal';
				$this->db->rollback();
				return -5;
			}

			// Validate order
			$result = $order->valid($user);
			if ($result < 0) {
				$this->error = $order->error ?: 'Failed to validate order';
				$this->db->rollback();
				return -6;
			}

			// Create invoice from order
			$invoice = new Facture($this->db);
			$invoice->socid = $order->socid;
			$result = $invoice->createFromOrder($order, $user);

			if ($result < 0) {
				$this->error = $invoice->error ?: 'Failed to create invoice from order';
				$this->db->rollback();
				return -7;
			}

			// Classify order as billed
			$result = $order->classifyBilled($user);
			if ($result < 0) {
				$this->error = $order->error ?: 'Failed to classify order as billed';
				$this->db->rollback();
				return -8;
			}

			// Validate invoice
			$result = $invoice->validate($user);
			if ($result < 0) {
				$this->error = $invoice->error ?: 'Failed to validate invoice';
				$this->db->rollback();
				return -9;
			}

			$account = new Account($this->db);
			$account->fetch($trans['fk_account']);

			$payment_id = $this->createPayment($account, $invoice, abs($trans['amount']), $trans['dateo'], '(CustomerInvoicePayment)', 'customer');
			if ($payment_id < 0) {
				$this->db->rollback();
				return -10;
			}

			// Close propal as invoiced
			$result = $propal->setStatut(4); // Billed
			if ($result < 0) {
				dol_syslog('WiwitBankSync: warning - failed to set propal '.$propal->ref.' as billed: '.$propal->error, LOG_WARNING);
			}

			$this->markTransactionReconciled($staging_id, 'propal', $payment_id);
			$this->db->commit();
			return $invoice->id;

		} catch (Exception $e) {
			$this->db->rollback();
			$this->error = $e->getMessage();
			return -10;
		}
	}

	/**
	 * Check Ponto account authorization expiration and send email notification
	 *
	 * Called by daily full sync. Fetches accounts from Ibanity,
	 * checks authorizationExpirationExpectedAt, sends email if any
	 * account expires within 7 days.
	 *
	 * @return int 0 on success, -1 on error
	 */
	public function checkAuthorizationExpiration()
	{
		global $conf, $langs;

		dol_syslog('WiwitBankSync::checkAuthorizationExpiration START', LOG_INFO);

		if (!$this->api->isConfigured()) {
			return 0;
		}

		$accounts = $this->api->getAccounts();
		if ($accounts === false || empty($accounts)) {
			return 0;
		}

		$expiringAccounts = array();
		$warnDelay = 7 * 24 * 3600; // 7 days
		$now = dol_now();

		foreach ($accounts as $account) {
			$attr = isset($account['attributes']) ? $account['attributes'] : $account;
			$authExpiration = isset($attr['authorizationExpirationExpectedAt']) ? $attr['authorizationExpirationExpectedAt'] : '';

			if (empty($authExpiration)) {
				continue;
			}

			$expirationTs = strtotime($authExpiration);
			if ($expirationTs !== false && $expirationTs < ($now + $warnDelay)) {
				$description = isset($attr['description']) ? $attr['description'] : '';
				$iban = isset($attr['reference']) ? $attr['reference'] : '';
				$expiringAccounts[] = array(
					'description' => $description,
					'iban' => $iban,
					'expiration' => $authExpiration,
					'expiration_ts' => $expirationTs,
					'expired' => ($expirationTs < $now),
				);
			}
		}

		if (empty($expiringAccounts)) {
			dol_syslog('WiwitBankSync::checkAuthorizationExpiration no expiring accounts', LOG_INFO);
			return 0;
		}

		// Build email
		$to = getDolGlobalString('MAIN_INFO_SOCIETE_MAIL');
		if (empty($to)) {
			dol_syslog('WiwitBankSync::checkAuthorizationExpiration no admin email configured (MAIN_INFO_SOCIETE_MAIL)', LOG_WARNING);
			return 0;
		}

		$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', $to);

		$subject = '[WiwitBankSync] Authorization expiring on '.count($expiringAccounts).' account(s)';

		$msg = "The following Enable Banking bank account(s) require reauthorization:\n\n";
		foreach ($expiringAccounts as $acc) {
			$status = $acc['expired'] ? 'EXPIRED' : 'Expires on '.dol_print_date($acc['expiration_ts'], 'day');
			$msg .= '- '.$acc['description'].' ('.$acc['iban'].') — '.$status."\n";
		}
		$msg .= "\nPlease reconnect the bank: ".dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 3)."\n";
		$msg .= "\nThis is an automated notification from WiwitBankSync.\n";

		require_once DOL_DOCUMENT_ROOT.'/core/class/CMailFile.class.php';
		$mailfile = new CMailFile($subject, $to, $from, $msg);
		$result = $mailfile->sendfile();

		dol_syslog('WiwitBankSync::checkAuthorizationExpiration '.count($expiringAccounts).' expiring, email sent='.($result ? '1' : '0'), LOG_INFO);

		return 0;
	}
}
