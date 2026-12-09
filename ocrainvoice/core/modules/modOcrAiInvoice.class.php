<?php
/* Copyright (C) 2024-2026 Ondulab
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
 */

/**
 * \defgroup ocrainvoice Module OcrAiInvoice
 * \brief    Module d'import automatisé de factures fournisseur par OCR IA (Anthropic Claude)
 * \file     core/modules/modOcrAiInvoice.class.php
 * \ingroup  ocrainvoice
 * \brief    Description and activation file for module OcrAiInvoice
 */
include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

class modOcrAiInvoice extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;

		$this->numero = 610100; // Unique module number
		$this->rights_class = 'ocrainvoice';
		$this->family = "financial";
		$this->module_position = '90';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = "Import automatisé de factures fournisseur par OCR IA (Anthropic Claude)";
		$this->descriptionlong = "Module permettant d'importer des factures fournisseur en PDF, de les analyser via l'API Anthropic Claude (vision), d'extraire automatiquement les données (fournisseur, date, montants, TVA, numéro de facture) et de créer la facture fournisseur dans Dolibarr.";
		$this->editor_name = 'Ondulab';
		$this->editor_url = 'https://ondulab.com';
		$this->version = '1.3.0';
		$this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);
		$this->picto = 'bill';

		$this->module_parts = array(
			'triggers' => 0,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'css' => array('/ocrainvoice/css/ocrainvoice.css'),
			'js' => array(),
			'hooks' => array(),
			'moduleforexternal' => 0,
		);

		$this->dirs = array(
			'/ocrainvoice/temp',
			'/ocrainvoice/uploads',
			'/ocrainvoice/uploads/processed',
		);

		$this->config_page_url = array("setup.php@ocrainvoice");

		$this->hidden = false;
		$this->depends = array('modFournisseur', 'modSociete');
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array("ocrainvoice@ocrainvoice");

		$this->phpmin = array(7, 4);
		$this->need_dolibarr_version = array(16, 0);

		// Constants
		$this->const = array(
			array('OCRAINVOICE_ANTHROPIC_MODEL', 'chaine', 'claude-opus-5-5', 'Modèle Claude à utiliser', 0, 'current', 1),
			// Posée à l'activation seulement si absente : la vider dans les réglages coupe le mail.
			array('OCRAINVOICE_NOTIFY_EMAIL', 'chaine', '', 'Destinataire du récapitulatif de relève', 0, 'current', 0),
		);

		// Relève de la boîte des factures (gestion@). Désactivée à l'installation :
		// l'activer dans Outils > Tâches planifiées une fois la boîte configurée.
		$this->cronjobs = array(
			0 => array(
				'label' => 'Relève des factures par mail (OCR IA)',
				'jobtype' => 'method',
				'class' => '/ocrainvoice/class/ocrainvoicemailcollector.class.php',
				'objectname' => 'OcrAiInvoiceMailCollector',
				'method' => 'collect',
				'parameters' => '',
				'comment' => 'Chaque PDF reçu d\'un expéditeur autorisé devient une facture fournisseur en brouillon ; récapitulatif envoyé à OCRAINVOICE_NOTIFY_EMAIL',
				'frequency' => 1,
				'unitfrequency' => 3600,
				'status' => 0,
				'test' => 'isModEnabled("ocraiinvoice")',
				'priority' => 50,
			),
		);

		if (!isset($conf->ocraiinvoice) || !isset($conf->ocraiinvoice->enabled)) {
			$conf->ocraiinvoice = new stdClass();
			$conf->ocraiinvoice->enabled = 0;
		}

		// Permissions
		$this->rights = array();
		$r = 0;

		$this->rights[$r][0] = $this->numero + $r + 1;
		$this->rights[$r][1] = 'Lire les imports OCR';
		$this->rights[$r][4] = 'read';
		$r++;

		$this->rights[$r][0] = $this->numero + $r + 1;
		$this->rights[$r][1] = 'Créer/modifier les imports OCR';
		$this->rights[$r][4] = 'write';
		$r++;

		$this->rights[$r][0] = $this->numero + $r + 1;
		$this->rights[$r][1] = 'Supprimer les imports OCR';
		$this->rights[$r][4] = 'delete';
		$r++;

		// Menus
		$this->menu = array();
		$r = 0;

		// ========================================
		// Menus dans FACTURATION (billing) - Factures fournisseur
		// ========================================
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=suppliers_bills',
			'type' => 'left',
			'titre' => 'Import OCR IA',
			'prefix' => '',
			'mainmenu' => 'billing',
			'leftmenu' => 'ocrainvoice_invoice',
			'url' => '/ocrainvoice/import.php?import_type=invoice',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2500,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=ocrainvoice_invoice',
			'type' => 'left',
			'titre' => 'Nouvel import facture',
			'mainmenu' => 'billing',
			'leftmenu' => 'ocrainvoice_invoice_new',
			'url' => '/ocrainvoice/import.php?import_type=invoice',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2501,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=billing,fk_leftmenu=ocrainvoice_invoice',
			'type' => 'left',
			'titre' => 'Historique imports',
			'mainmenu' => 'billing',
			'leftmenu' => 'ocrainvoice_invoice_list',
			'url' => '/ocrainvoice/list.php',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2502,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		// ========================================
		// Menus dans NOTES DE FRAIS (hrm/expensereport)
		// ========================================
		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=hrm',
			'type' => 'left',
			'titre' => 'Import OCR IA',
			'prefix' => '',
			'mainmenu' => 'hrm',
			'leftmenu' => 'ocrainvoice_expense',
			'url' => '/ocrainvoice/import.php?import_type=expense',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2600,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=hrm,fk_leftmenu=ocrainvoice_expense',
			'type' => 'left',
			'titre' => 'Nouvel import NDF',
			'mainmenu' => 'hrm',
			'leftmenu' => 'ocrainvoice_expense_new',
			'url' => '/ocrainvoice/import.php?import_type=expense',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2601,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		$this->menu[$r++] = array(
			'fk_menu' => 'fk_mainmenu=hrm,fk_leftmenu=ocrainvoice_expense',
			'type' => 'left',
			'titre' => 'Historique imports',
			'mainmenu' => 'hrm',
			'leftmenu' => 'ocrainvoice_expense_list',
			'url' => '/ocrainvoice/list.php?type=expense',
			'langs' => 'ocrainvoice@ocrainvoice',
			'position' => 2602,
			'enabled' => '$conf->ocraiinvoice->enabled',
			'perms' => 1,
			'target' => '',
			'user' => 0,
		);

		// SQL tables
		$this->tables = array();
	}

	public function init($options = '')
	{
		$this->_load_tables('/ocrainvoice/sql/');
		$result = $this->_init(array(), $options);

		// Dolibarr range la tâche sous rights_class (« ocrainvoice ») alors que le module
		// actif s'appelle « ocraiinvoice » : run_jobs la refuserait (CronModuleNotEnabledInThisEntity).
		// La tâche est retrouvée par son libellé à la réactivation, le renommage ne crée pas de doublon.
		$this->db->query("UPDATE " . MAIN_DB_PREFIX . "cronjob SET module_name = '" . $this->db->escape(strtolower($this->name)) . "'"
			. " WHERE objectname = 'OcrAiInvoiceMailCollector' AND module_name = '" . $this->db->escape($this->rights_class) . "'");

		return $result;
	}

	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
