<?php
/* Copyright (C) 2025 WiwitBankSync Module
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file       class/actions_wiwitbanksync.class.php
 * \ingroup    wiwitbanksync
 * \brief      Hooks for WiwitBankSync module
 */

/**
 * Class ActionsWiwitBankSync
 */
class ActionsWiwitBankSync
{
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
	 * @var array Result array
	 */
	public $results = array();

	/**
	 * @var string Return message
	 */
	public $resprints;

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Execute hooks during head generation on bank card
	 *
	 * @param array $parameters Parameters
	 * @param Object $object Object
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int Return code
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $conf, $langs, $user;

		$contextes = explode(':', $parameters['context']);

		if (in_array('bankcard', $contextes) || in_array('bankcardprep', $contextes)) {
			// Load translations
			$langs->load('wiwitbanksync@wiwitbanksync');

			// Check if module is enabled
			if (!isModEnabled('wiwitbanksync')) {
				return 0;
			}

			// Check permission
			if (!$user->hasRight('wiwitbanksync', 'sync')) {
				return 0;
			}

			// Check if account is linked to Ponto
			$object->fetch_optionals();
			$ponto_account_id = isset($object->array_options['options_wiwit_ponto_account_id']) ? $object->array_options['options_wiwit_ponto_account_id'] : '';

			if (!empty($ponto_account_id)) {
				// Add sync button
				$this->resprints = '<a class="butAction" href="'.dol_buildpath('/wiwitbanksync/bankaccount_ponto.php', 1).'?id='.$object->id.'&action=sync&token='.newToken().'">';
				$this->resprints .= '<i class="fas fa-sync"></i> '.$langs->trans("SyncPonto");
				$this->resprints .= '</a>';
			}
		}

		return 0;
	}
}
