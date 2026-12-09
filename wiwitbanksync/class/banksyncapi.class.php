<?php
/* Copyright (C) 2026 Patrick Reybaud
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/banksyncapi.class.php
 * \ingroup    wiwitbanksync
 * \brief      Aiguillage entre les fournisseurs (Enable Banking, PayPal, Stripe)
 *
 * Même interface que chaque fournisseur : l'identifiant du compte ("eb-…", "pp-…", "st-…")
 * désigne celui qui répond. Les listes de comptes les réunissent.
 */

dol_include_once('/wiwitbanksync/class/enablebankingapi.class.php');
dol_include_once('/wiwitbanksync/class/paypalbankapi.class.php');
dol_include_once('/wiwitbanksync/class/stripebankapi.class.php');

class BankSyncApi
{
	/** @var DoliDB */
	public $db;

	/** @var string */
	public $error = '';

	/** @var array */
	public $errors = array();

	/** @var EnableBankingAPI */
	public $eb;

	/** @var PaypalBankApi */
	public $pp;

	/** @var StripeBankApi */
	public $st;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->eb = new EnableBankingAPI($db);
		$this->pp = new PaypalBankApi($db);
		$this->st = new StripeBankApi($db);
	}

	/**
	 * Fournisseur d'un compte
	 *
	 * @param string $account_id
	 * @return EnableBankingAPI|PaypalBankApi|StripeBankApi
	 */
	public function provider($account_id)
	{
		if (strpos((string) $account_id, PaypalBankApi::ID_PREFIX) === 0) {
			return $this->pp;
		}
		if (strpos((string) $account_id, StripeBankApi::ID_PREFIX) === 0) {
			return $this->st;
		}
		return $this->eb;
	}

	/**
	 * Identifiant de compte d'un fournisseur du module (et non d'un ancien lien Ponto)
	 *
	 * @param string $account_id
	 * @return bool
	 */
	public static function isProviderId($account_id)
	{
		foreach (array(EnableBankingAPI::ID_PREFIX, PaypalBankApi::ID_PREFIX, StripeBankApi::ID_PREFIX) as $prefix) {
			if (strpos((string) $account_id, $prefix) === 0) {
				return true;
			}
		}
		return false;
	}

	/**
	 * @return bool true si au moins un fournisseur est configuré
	 */
	public function isConfigured()
	{
		if ($this->eb->isConfigured() || $this->pp->isConfigured() || $this->st->isConfigured()) {
			return true;
		}
		$this->error = $this->eb->error;
		return false;
	}

	/**
	 * @return array|false Comptes de tous les fournisseurs configurés
	 */
	public function getAccounts()
	{
		$accounts = array();
		$errors = array();
		foreach (array($this->eb, $this->pp, $this->st) as $api) {
			if (!$api->isConfigured()) {
				continue;
			}
			$list = $api->getAccounts();
			if ($list === false) {
				$errors[] = $api->error;
			} else {
				$accounts = array_merge($accounts, $list);
			}
		}
		if (empty($accounts) && !empty($errors)) {
			$this->error = implode(' ; ', $errors);
			return false;
		}
		if (empty($accounts) && !$this->isConfigured()) {
			return false;
		}
		return $accounts;
	}

	/**
	 * @param string $account_id
	 * @return array|false
	 */
	public function getAccount($account_id)
	{
		return $this->call($account_id, 'getAccount', array($account_id));
	}

	/**
	 * @param string $account_id
	 * @param array  $params
	 * @param bool   $withMeta
	 * @return array|false
	 */
	public function getTransactions($account_id, $params = array(), $withMeta = false)
	{
		return $this->call($account_id, 'getTransactions', array($account_id, $params, $withMeta));
	}

	/**
	 * @param string $account_id
	 * @return bool
	 */
	public function deleteAccount($account_id)
	{
		return $this->call($account_id, 'deleteAccount', array($account_id));
	}

	/**
	 * Dernier jour couvert par Ponto (ou PayPal Sync) pour ce compte
	 *
	 * @param string $account_id
	 * @return string AAAA-MM-JJ ou ''
	 */
	public function getPontoUntil($account_id)
	{
		if (strpos((string) $account_id, PaypalBankApi::ID_PREFIX) === 0 || strpos((string) $account_id, StripeBankApi::ID_PREFIX) === 0) {
			return $this->provider($account_id)->getPontoUntil($account_id);
		}
		$stored = $this->eb->getStoredAccount($account_id);
		return $stored ? (string) $stored->ponto_until : '';
	}

	/**
	 * @return string
	 */
	public function getMode()
	{
		return $this->eb->getMode();
	}

	/**
	 * @return string
	 */
	public function getMiddlewareUrl()
	{
		return $this->eb->getMiddlewareUrl();
	}

	/**
	 * @param string $account_id
	 * @param string $method
	 * @param array  $args
	 * @return mixed
	 */
	private function call($account_id, $method, $args)
	{
		$api = $this->provider($account_id);
		$api->error = '';
		$result = call_user_func_array(array($api, $method), $args);
		$this->error = $api->error;
		return $result;
	}
}
