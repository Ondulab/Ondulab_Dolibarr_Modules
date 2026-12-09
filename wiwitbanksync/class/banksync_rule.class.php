<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/banksync_rule.class.php
 * \ingroup    wiwitbanksync
 * \brief      Class for managing automatic reconciliation rules
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';

/**
 * Class BanksyncRule
 * Manages automatic reconciliation rules for bank transactions
 */
class BanksyncRule extends CommonObject
{
	/**
	 * @var string ID of module
	 */
	public $module = 'wiwitbanksync';

	/**
	 * @var string Element type
	 */
	public $element = 'banksync_rule';

	/**
	 * @var string Table element
	 */
	public $table_element = 'wiwitbanksync_rules';

	/**
	 * @var string Picto
	 */
	public $picto = 'fa-magic';

	/**
	 * @var int Entity
	 */
	public $entity;

	/**
	 * @var string Reference
	 */
	public $ref;

	/**
	 * @var string Label
	 */
	public $label;

	/**
	 * @var string Description
	 */
	public $description;

	/**
	 * @var int Active status (1=active, 0=inactive)
	 */
	public $active = 1;

	/**
	 * @var int Priority (lower = higher priority)
	 */
	public $priority = 100;

	// Conditions
	public $condition_iban;
	public $condition_name;
	public $condition_label;
	public $condition_amount_min;
	public $condition_amount_max;
	public $condition_direction;

	// Actions
	public $action_type;
	public $action_accounting_code;
	public $action_fk_soc;
	public $action_label;
	public $action_vat_rate = 0;
	public $action_auto_execute = 0;

	// Metadata
	public $date_creation;
	public $fk_user_creat;
	public $fk_user_modif;

	/**
	 * @var array Action types with labels
	 */
	public static $ACTION_TYPES = array(
		'various' => 'VariousPayment',
		'ignore' => 'IgnoreTransaction',
	);

	/**
	 * @var array Direction types
	 */
	public static $DIRECTION_TYPES = array(
		'' => 'All',
		'credit' => 'Credit',
		'debit' => 'Debit',
	);

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $conf;
		$this->db = $db;
		$this->entity = $conf->entity;
	}

	/**
	 * Create rule in database
	 *
	 * @param User $user User making the creation
	 * @param int $notrigger 1=Does not execute triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function create($user, $notrigger = 0)
	{
		global $conf;

		$error = 0;

		// Validate required fields
		if (empty($this->action_type) || !isset(self::$ACTION_TYPES[$this->action_type])) {
			$this->error = 'ErrorFieldRequired';
			return -1;
		}

		$this->db->begin();

		// Generate ref inside transaction to prevent race condition on duplicate ref
		if (empty($this->ref)) {
			$this->ref = $this->getNextNumRef();
		}

		$sql = "INSERT INTO ".MAIN_DB_PREFIX.$this->table_element." (";
		$sql .= "entity, ref, label, description, active, priority,";
		$sql .= "condition_iban, condition_name, condition_label,";
		$sql .= "condition_amount_min, condition_amount_max, condition_direction,";
		$sql .= "action_type, action_accounting_code, action_fk_soc, action_label, action_vat_rate, action_auto_execute,";
		$sql .= "date_creation, fk_user_creat";
		$sql .= ") VALUES (";
		$sql .= ((int) $conf->entity).",";
		$sql .= "'".$this->db->escape($this->ref)."',";
		$sql .= ($this->label ? "'".$this->db->escape($this->label)."'" : "NULL").",";
		$sql .= ($this->description ? "'".$this->db->escape($this->description)."'" : "NULL").",";
		$sql .= ((int) $this->active).",";
		$sql .= ((int) $this->priority).",";
		$sql .= ($this->condition_iban ? "'".$this->db->escape($this->condition_iban)."'" : "NULL").",";
		$sql .= ($this->condition_name ? "'".$this->db->escape($this->condition_name)."'" : "NULL").",";
		$sql .= ($this->condition_label ? "'".$this->db->escape($this->condition_label)."'" : "NULL").",";
		$sql .= ($this->condition_amount_min !== null && $this->condition_amount_min !== '' ? ((float) $this->condition_amount_min) : "NULL").",";
		$sql .= ($this->condition_amount_max !== null && $this->condition_amount_max !== '' ? ((float) $this->condition_amount_max) : "NULL").",";
		$sql .= ($this->condition_direction ? "'".$this->db->escape($this->condition_direction)."'" : "NULL").",";
		$sql .= "'".$this->db->escape($this->action_type)."',";
		$sql .= ($this->action_accounting_code ? "'".$this->db->escape($this->action_accounting_code)."'" : "NULL").",";
		$sql .= ($this->action_fk_soc ? ((int) $this->action_fk_soc) : "NULL").",";
		$sql .= ($this->action_label ? "'".$this->db->escape($this->action_label)."'" : "NULL").",";
		$sql .= ((float) $this->action_vat_rate).",";
		$sql .= ((int) $this->action_auto_execute).",";
		$sql .= "'".$this->db->idate(dol_now())."',";
		$sql .= ((int) $user->id);
		$sql .= ")";

		$resql = $this->db->query($sql);
		if (!$resql) {
			$error++;
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
		}

		if (!$error) {
			$this->id = $this->db->last_insert_id(MAIN_DB_PREFIX.$this->table_element);
		}

		if (!$error) {
			$this->db->commit();
			return $this->id;
		} else {
			$this->db->rollback();
			return -1;
		}
	}

	/**
	 * Load rule from database
	 *
	 * @param int $id ID of rule
	 * @param string $ref Reference of rule
	 * @return int >0 if OK, <0 if KO, 0 if not found
	 */
	public function fetch($id, $ref = null)
	{
		global $conf;

		$sql = "SELECT * FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE entity = ".$conf->entity;
		if ($id > 0) {
			$sql .= " AND rowid = ".((int) $id);
		} elseif ($ref) {
			$sql .= " AND ref = '".$this->db->escape($ref)."'";
		} else {
			return -1;
		}

		$resql = $this->db->query($sql);
		if ($resql) {
			if ($obj = $this->db->fetch_object($resql)) {
				$this->id = $obj->rowid;
				$this->entity = $obj->entity;
				$this->ref = $obj->ref;
				$this->label = $obj->label;
				$this->description = $obj->description;
				$this->active = $obj->active;
				$this->priority = $obj->priority;

				$this->condition_iban = $obj->condition_iban;
				$this->condition_name = $obj->condition_name;
				$this->condition_label = $obj->condition_label;
				$this->condition_amount_min = $obj->condition_amount_min;
				$this->condition_amount_max = $obj->condition_amount_max;
				$this->condition_direction = $obj->condition_direction;

				$this->action_type = $obj->action_type;
				$this->action_accounting_code = $obj->action_accounting_code;
				$this->action_fk_soc = $obj->action_fk_soc;
				$this->action_label = $obj->action_label;
				$this->action_vat_rate = $obj->action_vat_rate;
				$this->action_auto_execute = $obj->action_auto_execute;

				$this->date_creation = $this->db->jdate($obj->date_creation);
				$this->fk_user_creat = $obj->fk_user_creat;
				$this->fk_user_modif = $obj->fk_user_modif;

				$this->db->free($resql);
				return 1;
			} else {
				$this->db->free($resql);
				return 0;
			}
		} else {
			$this->error = $this->db->lasterror();
			return -1;
		}
	}

	/**
	 * Update rule in database
	 *
	 * @param User $user User making the update
	 * @param int $notrigger 1=Does not execute triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function update($user, $notrigger = 0)
	{
		global $conf;

		$error = 0;

		$this->db->begin();

		$sql = "UPDATE ".MAIN_DB_PREFIX.$this->table_element." SET";
		$sql .= " label = ".($this->label ? "'".$this->db->escape($this->label)."'" : "NULL").",";
		$sql .= " description = ".($this->description ? "'".$this->db->escape($this->description)."'" : "NULL").",";
		$sql .= " active = ".((int) $this->active).",";
		$sql .= " priority = ".((int) $this->priority).",";
		$sql .= " condition_iban = ".($this->condition_iban ? "'".$this->db->escape($this->condition_iban)."'" : "NULL").",";
		$sql .= " condition_name = ".($this->condition_name ? "'".$this->db->escape($this->condition_name)."'" : "NULL").",";
		$sql .= " condition_label = ".($this->condition_label ? "'".$this->db->escape($this->condition_label)."'" : "NULL").",";
		$sql .= " condition_amount_min = ".($this->condition_amount_min !== null && $this->condition_amount_min !== '' ? ((float) $this->condition_amount_min) : "NULL").",";
		$sql .= " condition_amount_max = ".($this->condition_amount_max !== null && $this->condition_amount_max !== '' ? ((float) $this->condition_amount_max) : "NULL").",";
		$sql .= " condition_direction = ".($this->condition_direction ? "'".$this->db->escape($this->condition_direction)."'" : "NULL").",";
		$sql .= " action_type = '".$this->db->escape($this->action_type)."',";
		$sql .= " action_accounting_code = ".($this->action_accounting_code ? "'".$this->db->escape($this->action_accounting_code)."'" : "NULL").",";
		$sql .= " action_fk_soc = ".($this->action_fk_soc ? ((int) $this->action_fk_soc) : "NULL").",";
		$sql .= " action_label = ".($this->action_label ? "'".$this->db->escape($this->action_label)."'" : "NULL").",";
		$sql .= " action_vat_rate = ".((float) $this->action_vat_rate).",";
		$sql .= " action_auto_execute = ".((int) $this->action_auto_execute).",";
		$sql .= " fk_user_modif = ".((int) $user->id);
		$sql .= " WHERE rowid = ".((int) $this->id);
		$sql .= " AND entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if (!$resql) {
			$error++;
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
		}

		if (!$error) {
			$this->db->commit();
			return 1;
		} else {
			$this->db->rollback();
			return -1;
		}
	}

	/**
	 * Delete rule from database
	 *
	 * @param User $user User making the deletion
	 * @param int $notrigger 1=Does not execute triggers
	 * @return int >0 if OK, <0 if KO
	 */
	public function delete($user, $notrigger = 0)
	{
		global $conf;

		$error = 0;

		$this->db->begin();

		$sql = "DELETE FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE rowid = ".((int) $this->id);
		$sql .= " AND entity = ".$conf->entity;

		$resql = $this->db->query($sql);
		if (!$resql) {
			$error++;
			$this->error = $this->db->lasterror();
			$this->errors[] = $this->error;
		}

		if (!$error) {
			$this->db->commit();
			return 1;
		} else {
			$this->db->rollback();
			return -1;
		}
	}

	/**
	 * Get next reference number
	 *
	 * @return string Next reference
	 */
	public function getNextNumRef()
	{
		global $conf;

		// Use FOR UPDATE to lock rows and prevent race condition when called inside a transaction
		$sql = "SELECT MAX(CAST(SUBSTRING(ref, 6) AS UNSIGNED)) as maxnum";
		$sql .= " FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE ref LIKE 'RULE-%'";
		$sql .= " AND entity = ".((int) $conf->entity);
		$sql .= " FOR UPDATE";

		$resql = $this->db->query($sql);
		if ($resql) {
			$obj = $this->db->fetch_object($resql);
			$num = ($obj->maxnum ? $obj->maxnum : 0) + 1;
			$this->db->free($resql);
			return 'RULE-'.sprintf('%04d', $num);
		}

		return 'RULE-0001';
	}

	/**
	 * Get all active rules ordered by priority
	 *
	 * @return array Array of BanksyncRule objects
	 */
	public function fetchAll($activeOnly = true)
	{
		global $conf;

		$rules = array();

		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE entity = ".$conf->entity;
		if ($activeOnly) {
			$sql .= " AND active = 1";
		}
		$sql .= " ORDER BY priority ASC, rowid ASC";

		$resql = $this->db->query($sql);
		if ($resql) {
			while ($obj = $this->db->fetch_object($resql)) {
				$rule = new BanksyncRule($this->db);
				$rule->fetch($obj->rowid);
				$rules[] = $rule;
			}
			$this->db->free($resql);
		}

		return $rules;
	}

	/**
	 * Check if a transaction matches this rule's conditions
	 *
	 * @param array $transaction Transaction data array
	 * @return bool True if all conditions match
	 */
	public function matches($transaction)
	{
		// Check direction
		if (!empty($this->condition_direction)) {
			$is_credit = $transaction['amount'] > 0;
			if ($this->condition_direction == 'credit' && !$is_credit) {
				return false;
			}
			if ($this->condition_direction == 'debit' && $is_credit) {
				return false;
			}
		}

		// Check IBAN pattern
		if (!empty($this->condition_iban)) {
			$iban = isset($transaction['counterpart_iban']) ? strtoupper($transaction['counterpart_iban']) : '';
			$pattern = strtoupper($this->condition_iban);
			if (!$this->matchesPattern($iban, $pattern)) {
				return false;
			}
		}

		// Check name pattern
		if (!empty($this->condition_name)) {
			$name = isset($transaction['counterpart_name']) ? $transaction['counterpart_name'] : '';
			if (!$this->matchesPattern($name, $this->condition_name)) {
				return false;
			}
		}

		// Check label pattern
		if (!empty($this->condition_label)) {
			$label = isset($transaction['label']) ? $transaction['label'] : '';
			$remittance = isset($transaction['remittance_info']) ? $transaction['remittance_info'] : '';
			// Check both label and remittance info
			if (!$this->matchesPattern($label, $this->condition_label) &&
				!$this->matchesPattern($remittance, $this->condition_label)) {
				return false;
			}
		}

		// Check amount range
		$amount = abs($transaction['amount']);
		if ($this->condition_amount_min !== null && $this->condition_amount_min !== '' && $amount < $this->condition_amount_min) {
			return false;
		}
		if ($this->condition_amount_max !== null && $this->condition_amount_max !== '' && $amount > $this->condition_amount_max) {
			return false;
		}

		return true;
	}

	/**
	 * Match string against pattern with % wildcards
	 *
	 * @param string $string String to match
	 * @param string $pattern Pattern with optional % wildcards
	 * @return bool
	 */
	private function matchesPattern($string, $pattern)
	{
		// Convert SQL LIKE % wildcards to fnmatch * wildcards (safer than regex)
		$fnPattern = str_replace('%', '*', $pattern);
		return fnmatch($fnPattern, $string, FNM_CASEFOLD);
	}

	/**
	 * Get URL for this rule
	 *
	 * @param int $withpicto Include picto
	 * @param string $option Options
	 * @return string URL
	 */
	public function getNomUrl($withpicto = 0, $option = '')
	{
		global $langs;

		$result = '';
		$label = '<u>'.$langs->trans("Rule").'</u>';
		$label .= '<br><b>'.$langs->trans("Ref").':</b> '.$this->ref;
		if ($this->label) {
			$label .= '<br><b>'.$langs->trans("Label").':</b> '.$this->label;
		}

		$url = dol_buildpath('/wiwitbanksync/rules_card.php', 1).'?id='.$this->id;

		$linkstart = '<a href="'.$url.'" title="'.dol_escape_htmltag($label, 1).'" class="classfortooltip">';
		$linkend = '</a>';

		$result .= $linkstart;
		if ($withpicto) {
			$result .= '<span class="fas fa-magic paddingright classfortooltip" style="color: #888;"></span>';
		}
		$result .= $this->ref;
		$result .= $linkend;

		return $result;
	}

	/**
	 * Get label for action type
	 *
	 * @param string $type Action type
	 * @return string Translated label
	 */
	public static function getActionTypeLabel($type)
	{
		global $langs;
		$langs->load('wiwitbanksync@wiwitbanksync');
		return isset(self::$ACTION_TYPES[$type]) ? $langs->trans(self::$ACTION_TYPES[$type]) : $type;
	}

	/**
	 * Return status label
	 *
	 * @param int $mode 0=long label, 1=short label, 2=Picto + short label
	 * @return string Label
	 */
	public function getLibStatut($mode = 0)
	{
		return $this->LibStatut($this->active, $mode);
	}

	/**
	 * Return status label for given status
	 *
	 * @param int $status Status
	 * @param int $mode Mode
	 * @return string Label
	 */
	public function LibStatut($status, $mode = 0)
	{
		global $langs;

		if ($status == 1) {
			return '<span class="badge badge-status4">'.$langs->trans("Active").'</span>';
		} else {
			return '<span class="badge badge-status8">'.$langs->trans("Inactive").'</span>';
		}
	}
}
