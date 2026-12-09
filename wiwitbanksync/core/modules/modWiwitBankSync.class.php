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
 * \defgroup   wiwitbanksync     Module WiwitBankSync
 * \brief      WiwitBankSync module descriptor - Ponto API Integration
 */
include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Description and activation class for module WiwitBankSync
 */
class modWiwitBankSync extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;
		$this->db = $db;

		$this->numero = 340052;
		$this->rights_class = 'wiwitbanksync';
		$this->family = "financial";
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Synchronisation bancaire Enable Banking (DSP2), PayPal et Stripe, et lettrage automatique";
		$this->descriptionlong = "WiwitBankSync (version modifiée pour Ondulab) importe les opérations bancaires via Enable Banking et effectue le lettrage automatique avec les factures. Modifications locales : doc/CORRECTIFS_LOCAUX.md.";
		$this->editor_name = 'Wiwit';
		$this->editor_url = '';
		$this->version = '1.9.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-university';

		$this->module_parts = array(
			'triggers' => 0,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'printing' => 0,
			'theme' => 0,
			'css' => array('/wiwitbanksync/css/wiwitbanksync.css'),
			'js' => array(),
			'hooks' => array(
				'bankcard',
				'bankcardprep',
			),
		);

		$this->dirs = array("/wiwitbanksync/temp");
		$this->config_page_url = array("setup.php@wiwitbanksync");

		$this->hidden = false;
		$this->depends = array('modBanque', 'modFacture', 'modFournisseur');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("wiwitbanksync@wiwitbanksync");
		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(14, 0);
		$this->warnings_activation = array();
		$this->warnings_activation_ext = array();

		// Constants
		$this->const = array(
			// Reconciliation types - incoming payments (all OFF by default for safety)
			6 => array('WIWITBANKSYNC_RECONCILE_CUSTOMER_INVOICE', 'chaine', '0', 'Auto-reconcile customer invoices', 0, 'current'),
			7 => array('WIWITBANKSYNC_RECONCILE_ORDER', 'chaine', '0', 'Auto-reconcile orders', 0, 'current'),
			8 => array('WIWITBANKSYNC_RECONCILE_PROPAL', 'chaine', '0', 'Auto-reconcile proposals', 0, 'current'),
			// Reconciliation types - outgoing payments
			9 => array('WIWITBANKSYNC_RECONCILE_SUPPLIER_INVOICE', 'chaine', '0', 'Auto-reconcile supplier invoices', 0, 'current'),
			// Note: Salaries, VAT, Social contributions are manual-only (no auto-reconcile due to false positive risk)
			// Special
			12 => array('WIWITBANKSYNC_RECONCILE_TRANSFER', 'chaine', '0', 'Auto-detect internal transfers', 0, 'current'),
			// Matching methods - control auto vs semi-auto per method (all OFF by default for safety)
			13 => array('WIWITBANKSYNC_MATCH_OGM', 'chaine', '0', 'Auto-reconcile with payment communication', 0, 'current'),
			14 => array('WIWITBANKSYNC_MATCH_REFERENCE', 'chaine', '0', 'Auto-reconcile with invoice reference in label', 0, 'current'),
		);

		$this->tabs = array(
			'bank_account:+ponto:PontoSync:wiwitbanksync@wiwitbanksync:$conf->wiwitbanksync->enabled:/wiwitbanksync/bankaccount_ponto.php?id=__ID__',
			'thirdparty:+banksync:BankSyncMatching:wiwitbanksync@wiwitbanksync:$conf->wiwitbanksync->enabled:/wiwitbanksync/thirdparty_banksync.php?socid=__ID__',
		);

		$this->dictionaries = array();
		$this->boxes = array();
		$this->cronjobs = array(
			// Une seule synchro par jour : en arrière-plan, la banque limite à 4 accès par jour et par compte
			0 => array(
				'label' => 'WiwitBankSync - Full Sync (daily)',
				'jobtype' => 'method',
				'class' => '/wiwitbanksync/class/pontosync.class.php',
				'objectname' => 'PontoSync',
				'method' => 'syncAllAccounts',
				'parameters' => 'full',
				'comment' => 'Synchro Enable Banking quotidienne (opérations des 89 derniers jours, doublons écartés) et alerte d\'expiration du consentement',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'status' => 0,
				'test' => '$conf->wiwitbanksync->enabled',
				'priority' => 60,
			),
		);

		// Permissions
		$this->rights = array();
		$r = 0;

		// Read - Consulter les transactions importées
		$this->rights[$r][0] = $this->numero + $r;
		$this->rights[$r][1] = 'Read WiwitBankSync data';
		$this->rights[$r][4] = 'read';
		$r++;

		// Sync - Synchroniser depuis Ponto
		$this->rights[$r][0] = $this->numero + $r;
		$this->rights[$r][1] = 'Sync transactions from Ponto';
		$this->rights[$r][4] = 'sync';
		$r++;

		// Reconcile - Lettrer avec documents existants
		$this->rights[$r][0] = $this->numero + $r;
		$this->rights[$r][1] = 'Reconcile transactions with existing documents';
		$this->rights[$r][4] = 'reconcile';
		$r++;

		// Delete - Ignorer des transactions
		$this->rights[$r][0] = $this->numero + $r;
		$this->rights[$r][1] = 'Ignore/exclude transactions';
		$this->rights[$r][4] = 'delete';
		$r++;

		// Configure - Configuration admin + règles
		$this->rights[$r][0] = $this->numero + $r;
		$this->rights[$r][1] = 'Configure WiwitBankSync and manage rules';
		$this->rights[$r][4] = 'configure';
		$r++;

		// Menus
		$this->menu = array();
		$r = 0;

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank',
			'type' => 'left',
			'titre' => 'PontoSync',
			'prefix' => '<i class="fa fa-university pictofixedwidth"></i>',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync',
			'url' => '/wiwitbanksync/index.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '1',
			'target' => '',
			'user' => 2,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=wiwitbanksync',
			'type' => 'left',
			'titre' => 'PontoAccounts',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync_accounts',
			'url' => '/wiwitbanksync/accounts.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '$user->hasRight("wiwitbanksync", "read")',
			'target' => '',
			'user' => 2,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=wiwitbanksync',
			'type' => 'left',
			'titre' => 'TransactionsToReconcile',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync_unmatched',
			'url' => '/wiwitbanksync/transactions_list.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '$user->hasRight("wiwitbanksync", "read")',
			'target' => '',
			'user' => 2,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=wiwitbanksync',
			'type' => 'left',
			'titre' => 'AutomaticRules',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync_rules',
			'url' => '/wiwitbanksync/admin/rules.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '$user->hasRight("wiwitbanksync", "configure")',
			'target' => '',
			'user' => 2,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=wiwitbanksync',
			'type' => 'left',
			'titre' => 'InternalTransfers',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync_transfers',
			'url' => '/wiwitbanksync/internal_transfers.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '$user->hasRight("wiwitbanksync", "read")',
			'target' => '',
			'user' => 2,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=wiwitbanksync',
			'type' => 'left',
			'titre' => 'Configuration',
			'mainmenu' => 'bank',
			'leftmenu' => 'wiwitbanksync_config',
			'url' => '/wiwitbanksync/admin/setup.php',
			'langs' => 'wiwitbanksync@wiwitbanksync',
			'position' => 1000 + $r,
			'enabled' => '$conf->wiwitbanksync->enabled',
			'perms' => '$user->hasRight("wiwitbanksync", "configure")',
			'target' => '',
			'user' => 2,
		);
	}

	/**
	 * Function called when module is enabled.
	 */
	public function init($options = '')
	{
		global $conf, $langs;

		$result = $this->_load_tables('/wiwitbanksync/sql/');
		if ($result < 0) {
			return -1;
		}

		// Create extrafields
		include_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);

		// Extrafield on bank_account: Ponto Account ID
		$extrafields->addExtraField(
			'wiwit_ponto_account_id',
			"Ponto Account ID",
			'varchar',
			100,
			255,
			'bank_account',
			0, 0, '', '', 0, '', 0, '', '', '', 1, 0
		);

		// Extrafield on bank_account: Last sync date
		$extrafields->addExtraField(
			'wiwit_ponto_last_sync',
			"Ponto Last Sync",
			'datetime',
			101,
			'',
			'bank_account',
			0, 0, '', '', 0, '', 0, '', '', '', 1, 0
		);

		// Extrafield on bank_account: Last sync error
		$extrafields->addExtraField(
			'wiwit_ponto_last_sync_error',
			"Ponto Last Sync Error",
			'varchar',
			102,
			255,
			'bank_account',
			0, 0, '', '', 0, '', 0, '', '', '', 1, 0
		);

		// Extrafield on supplier invoice: Structured reference (for OGM matching)
		$extrafields->addExtraField(
			'wiwit_structured_ref',
			"Structured Reference",
			'varchar',
			100,
			255,
			'facture_fourn',
			0, 0, '', '', 1, '', 1, 'Structured payment reference from supplier', '', '', 1, 0
		);

		// Check and add missing columns in transactions table
		$this->checkAndAddMissingColumns();

		// Create thirdparty match table if not exists
		$table_match = MAIN_DB_PREFIX.'wiwitbanksync_thirdparty_match';
		$sql_check = "SHOW TABLES LIKE '".$this->db->escape($table_match)."'";
		$resql_check = $this->db->query($sql_check);
		if ($resql_check && $this->db->num_rows($resql_check) == 0) {
			$sql_create = "CREATE TABLE ".$table_match." (
				rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
				entity INTEGER DEFAULT 1 NOT NULL,
				fk_soc INTEGER NOT NULL,
				match_type VARCHAR(20) NOT NULL COMMENT 'iban, name, creditor_id',
				match_value VARCHAR(255) NOT NULL,
				active TINYINT DEFAULT 0 COMMENT '0=inactive, 1=used for matching',
				auto_reconcile TINYINT DEFAULT 0 COMMENT '0=suggest only, 1=auto-reconcile when amount matches',
				auto_learned TINYINT DEFAULT 0 COMMENT '1 if learned from reconciliation',
				date_creation DATETIME NOT NULL,
				tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				fk_user_creat INTEGER,
				UNIQUE KEY uk_match (fk_soc, match_type, match_value, entity)
			) ENGINE=InnoDB";
			$this->db->query($sql_create);
			// Add indexes
			$this->db->query("ALTER TABLE ".$table_match." ADD INDEX idx_match_type_value (match_type, match_value)");
			$this->db->query("ALTER TABLE ".$table_match." ADD INDEX idx_fk_soc (fk_soc)");
			dol_syslog("WiwitBankSync: Created thirdparty match table", LOG_INFO);
		} else {
			// Table exists - add missing columns
			$sql_col = "SHOW COLUMNS FROM ".$table_match." LIKE 'active'";
			$res_col = $this->db->query($sql_col);
			if ($res_col && $this->db->num_rows($res_col) == 0) {
				$this->db->query("ALTER TABLE ".$table_match." ADD COLUMN active TINYINT DEFAULT 0 COMMENT '0=inactive, 1=used for matching' AFTER match_value");
				dol_syslog("WiwitBankSync: Added active column to thirdparty match table", LOG_INFO);
			}
			$sql_col2 = "SHOW COLUMNS FROM ".$table_match." LIKE 'auto_reconcile'";
			$res_col2 = $this->db->query($sql_col2);
			if ($res_col2 && $this->db->num_rows($res_col2) == 0) {
				$this->db->query("ALTER TABLE ".$table_match." ADD COLUMN auto_reconcile TINYINT DEFAULT 0 COMMENT '0=suggest only, 1=auto-reconcile' AFTER active");
				dol_syslog("WiwitBankSync: Added auto_reconcile column to thirdparty match table", LOG_INFO);
			}
		}

		$this->remove($options);

		$sql = array();

		return $this->_init($sql, $options);
	}

	/**
	 * Function called when module is disabled.
	 */
	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}

	/**
	 * Check and add missing columns in the transactions table
	 * This ensures database schema is up to date when module is reactivated
	 */
	private function checkAndAddMissingColumns()
	{
		$table = MAIN_DB_PREFIX.'wiwitbanksync_transactions';

		// List of columns that should exist with their definitions
		$columns = array(
			'fk_rule_applied' => 'INTEGER',
			'suggested_match_type' => 'VARCHAR(50)',
			'suggested_match_id' => 'INTEGER',
			'suggested_match_info' => 'VARCHAR(50)',
			'fk_internal_transfer' => 'INTEGER',
		);

		foreach ($columns as $column => $type) {
			// Check if column exists
			$sql = "SHOW COLUMNS FROM ".$table." LIKE '".$column."'";
			$resql = $this->db->query($sql);

			if ($resql) {
				if ($this->db->num_rows($resql) == 0) {
					// Column doesn't exist, add it
					$sql_add = "ALTER TABLE ".$table." ADD COLUMN ".$column." ".$type;
					$this->db->query($sql_add);
					dol_syslog("WiwitBankSync: Added missing column ".$column." to ".$table, LOG_INFO);
				}
				$this->db->free($resql);
			}
		}

		// Also check the rules table exists
		$table_rules = MAIN_DB_PREFIX.'wiwitbanksync_rules';
		$sql = "SHOW TABLES LIKE '".$this->db->escape($table_rules)."'";
		$resql = $this->db->query($sql);
		if ($resql && $this->db->num_rows($resql) == 0) {
			$this->db->free($resql);
			// Create the rules table
			$sql_create = "CREATE TABLE ".$table_rules." (
				rowid INTEGER AUTO_INCREMENT PRIMARY KEY,
				entity INTEGER DEFAULT 1 NOT NULL,
				ref VARCHAR(128) NOT NULL,
				label VARCHAR(255),
				description TEXT,
				active TINYINT DEFAULT 1,
				priority INTEGER DEFAULT 100,
				condition_iban VARCHAR(255),
				condition_name VARCHAR(255),
				condition_label VARCHAR(255),
				condition_amount_min DOUBLE(24,8),
				condition_amount_max DOUBLE(24,8),
				condition_direction VARCHAR(10),
				action_type VARCHAR(50) NOT NULL,
				action_accounting_code VARCHAR(32),
				action_fk_soc INTEGER,
				action_label VARCHAR(255),
				action_vat_rate DOUBLE(6,3) DEFAULT 0,
				action_auto_execute TINYINT DEFAULT 0,
				date_creation DATETIME NOT NULL,
				tms TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
				fk_user_creat INTEGER,
				fk_user_modif INTEGER,
				UNIQUE KEY uk_rule_ref (ref, entity)
			) ENGINE=InnoDB";
			$this->db->query($sql_create);
			dol_syslog("WiwitBankSync: Created missing table ".$table_rules, LOG_INFO);
		} elseif ($resql) {
			$this->db->free($resql);
		}
	}
}
