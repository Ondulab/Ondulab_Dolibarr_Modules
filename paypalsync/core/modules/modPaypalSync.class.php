<?php
/* Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * Module PayPal Sync - Synchronisation automatique des transactions PayPal
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modPaypalSync extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;

		$this->numero = 610200;
		$this->rights_class = 'paypalsync';
		$this->family = "financial";
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Synchronisation automatique des transactions PayPal via API REST";
		$this->descriptionlong = "Module permettant de synchroniser automatiquement les transactions PayPal dans le compte bancaire Dolibarr, similaire à Ponto pour les comptes bancaires traditionnels.";
		$this->editor_name = 'Ondulab';
		$this->editor_url = 'https://sp3ctra.io';
		$this->version = '1.0.0';
		$this->const_name = 'MAIN_MODULE_PAYPALSYNC';
		$this->picto = 'payment';

		$this->module_parts = array(
			'css' => array('/paypalsync/css/paypalsync.css'),
		);

		$this->dirs = array();

		$this->config_page_url = array("setup.php@paypalsync");

		$this->depends = array('modBanque');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("paypalsync@paypalsync");

		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(16, 0);

		$this->const = array(
			0 => array('PAYPALSYNC_SANDBOX_MODE', 'chaine', '0', 'Mode sandbox PayPal', 0, 'current', 1),
		);

		$this->tabs = array();

		// Permissions
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = 610201;
		$this->rights[$r][1] = 'Lire les transactions PayPal synchronisées';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'read';
		$r++;
		$this->rights[$r][0] = 610202;
		$this->rights[$r][1] = 'Synchroniser les transactions PayPal';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'sync';
		$r++;

		// Menus
		$this->menu = array();
		$r = 0;

		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=bank',
			'type' => 'left',
			'titre' => 'PayPal Sync',
			'prefix' => img_picto('', 'payment', 'class="paddingright pictofixedwidth"'),
			'mainmenu' => 'bank',
			'leftmenu' => 'paypalsync',
			'url' => '/paypalsync/sync.php',
			'langs' => 'paypalsync@paypalsync',
			'position' => 100,
			'enabled' => '$conf->paypalsync->enabled',
			'perms' => '$user->rights->paypalsync->read',
			'target' => '',
			'user' => 0,
		);
		$r++;

		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=paypalsync',
			'type' => 'left',
			'titre' => 'Synchroniser',
			'mainmenu' => 'bank',
			'leftmenu' => 'paypalsync_sync',
			'url' => '/paypalsync/sync.php',
			'langs' => 'paypalsync@paypalsync',
			'position' => 101,
			'enabled' => '$conf->paypalsync->enabled',
			'perms' => '$user->rights->paypalsync->sync',
			'target' => '',
			'user' => 0,
		);
		$r++;

		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=paypalsync',
			'type' => 'left',
			'titre' => 'Lettrage',
			'mainmenu' => 'bank',
			'leftmenu' => 'paypalsync_reconcile',
			'url' => '/paypalsync/reconcile.php',
			'langs' => 'paypalsync@paypalsync',
			'position' => 102,
			'enabled' => '$conf->paypalsync->enabled',
			'perms' => '$user->rights->paypalsync->sync',
			'target' => '',
			'user' => 0,
		);
		$r++;

		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=bank,fk_leftmenu=paypalsync',
			'type' => 'left',
			'titre' => 'Historique',
			'mainmenu' => 'bank',
			'leftmenu' => 'paypalsync_log',
			'url' => '/paypalsync/log.php',
			'langs' => 'paypalsync@paypalsync',
			'position' => 103,
			'enabled' => '$conf->paypalsync->enabled',
			'perms' => '$user->rights->paypalsync->read',
			'target' => '',
			'user' => 0,
		);
		$r++;

		// Cronjobs
		$this->cronjobs = array(
			0 => array(
				'label' => 'PayPal Sync - Synchronisation quotidienne',
				'jobtype' => 'method',
				'class' => '/paypalsync/class/paypal_api.class.php',
				'objectname' => 'PaypalApi',
				'method' => 'cronSyncTransactions',
				'parameters' => '',
				'comment' => 'Synchronise les transactions PayPal des dernières 24h',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'status' => 0,
				'test' => '$conf->paypalsync->enabled',
				'priority' => 50,
			),
		);
	}

	public function init($options = '')
	{
		$result = $this->_load_tables('/paypalsync/sql/');

		$sql = array();
		return $this->_init($sql, $options);
	}

	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
