<?php
/* Copyright (C) 2026 Ondulab — Module BoxtalShip pour Dolibarr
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
 * Affranchissement des expéditions depuis Dolibarr via l'API Boxtal :
 * cotation multi-transporteurs (Colissimo, Mondial Relay, Chronopost…),
 * achat de l'étiquette, PDF rangé avec les documents de l'expédition,
 * numéro de suivi reporté sur l'expédition, suivi actualisé par tâche planifiée.
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modBoxtalShip extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;

		// ── Identification ──────────────────────────────────────────────
		$this->numero = 610400; // roadmap=501000, ocrainvoice=610100, paypalsync=610200, websitenews=610300
		$this->rights_class = 'boxtalship';
		$this->family = 'crm';
		$this->module_position = '52';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Affranchissement des expéditions via Boxtal (Colissimo, Mondial Relay, Chronopost…) : cotation, étiquette PDF, suivi';
		$this->version = '1.0.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-shipping-fast';
		$this->editor_name = 'Ondulab';
		$this->editor_url = 'https://ondulab.com';

		$this->langfiles = array('boxtalship@boxtalship');
		$this->depends = array('modExpedition');
		$this->requiredby = array();
		$this->phpmin = array(7, 4);

		$this->module_parts = array(
			'triggers' => 0,
			'login' => 0,
			'substitutions' => 0,
			'menus' => 0,
			'theme' => 0,
			'tpl' => 0,
			'barcode' => 0,
			'models' => 0,
			'css' => array(),
			'js' => array(),
			'hooks' => array('expeditioncard'),
			'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array('setup.php@boxtalship');
		$this->tabs = array();
		$this->dictionaries = array();

		// ── Constantes ──────────────────────────────────────────────────
		$this->const = array(
			array('BOXTALSHIP_ACCESS_KEY', 'chaine', '', 'Clé d\'accès de l\'application Boxtal (API v3)', 0, 'allentities'),
			array('BOXTALSHIP_SECRET_KEY', 'chaine', '', 'Clé secrète de l\'application Boxtal', 0, 'allentities'),
			array('BOXTALSHIP_V1_ACCESS_KEY', 'chaine', '', 'Clé d\'accès de l\'application Boxtal API v1 (cotation ; vide = clés v3)', 0, 'allentities'),
			array('BOXTALSHIP_V1_SECRET_KEY', 'chaine', '', 'Clé secrète de l\'application Boxtal API v1', 0, 'allentities'),
			array('BOXTALSHIP_MAP_ACCESS_KEY', 'chaine', '', 'Clé d\'accès de l\'application Boxtal Composant carte (vide = pas de carte)', 0, 'allentities'),
			array('BOXTALSHIP_MAP_SECRET_KEY', 'chaine', '', 'Clé secrète de l\'application Boxtal Composant carte', 0, 'allentities'),
			array('BOXTALSHIP_SANDBOX', 'chaine', '1', 'Bac à sable Boxtal (1 = compte de test, rien n\'est facturé)', 0, 'allentities'),
			array('BOXTALSHIP_LABEL_TYPE', 'chaine', 'PDF_A4', 'Format d\'étiquette : PDF_A4 ou PDF_10x15', 0, 'allentities'),
			array('BOXTALSHIP_CONTENT_ID', 'chaine', '', 'Catégorie de contenu Boxtal par défaut (content:v1:NNNNN)', 0, 'allentities'),
			array('BOXTALSHIP_CONTENT_DESC', 'chaine', 'Matériel électronique', 'Description du contenu par défaut', 0, 'allentities'),
			array('BOXTALSHIP_DEFAULT_WEIGHT', 'chaine', '0.5', 'Poids par défaut (kg) si l\'expédition n\'en a pas', 0, 'allentities'),
			array('BOXTALSHIP_DEFAULT_LENGTH', 'chaine', '25', 'Longueur par défaut (cm)', 0, 'allentities'),
			array('BOXTALSHIP_DEFAULT_WIDTH', 'chaine', '15', 'Largeur par défaut (cm)', 0, 'allentities'),
			array('BOXTALSHIP_DEFAULT_HEIGHT', 'chaine', '10', 'Hauteur par défaut (cm)', 0, 'allentities'),
			array('BOXTALSHIP_CUSTOMS_REASON', 'chaine', 'SALE', 'Motif douanier par défaut hors UE : SALE, REPAIR, RETURN, GIFT, SAMPLE, DOCUMENTS, PERSONAL_USE, OTHER', 0, 'allentities'),
			array('BOXTALSHIP_INSURED_DEFAULT', 'chaine', '0', 'Assurance Boxtal (ad valorem) cochée par défaut (1 = oui)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_FIRSTNAME', 'chaine', '', 'Expéditeur : prénom du contact', 0, 'allentities'),
			array('BOXTALSHIP_FROM_LASTNAME', 'chaine', '', 'Expéditeur : nom du contact', 0, 'allentities'),
			array('BOXTALSHIP_FROM_COMPANY', 'chaine', '', 'Expéditeur : société (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_EMAIL', 'chaine', '', 'Expéditeur : e-mail (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_PHONE', 'chaine', '', 'Expéditeur : téléphone (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_STREET', 'chaine', '', 'Expéditeur : rue (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_NUMBER', 'chaine', '', 'Expéditeur : numéro de voie', 0, 'allentities'),
			array('BOXTALSHIP_FROM_ZIP', 'chaine', '', 'Expéditeur : code postal (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_TOWN', 'chaine', '', 'Expéditeur : ville (vide = société Dolibarr)', 0, 'allentities'),
			array('BOXTALSHIP_FROM_COUNTRY', 'chaine', 'FR', 'Expéditeur : code pays ISO', 0, 'allentities'),
			array('BOXTALSHIP_API_V3_URL', 'chaine', '', 'Avancé : URL de base de l\'API v3 (vide = Boxtal selon le mode)', 0, 'allentities'),
			array('BOXTALSHIP_API_V1_URL', 'chaine', '', 'Avancé : URL de base de l\'API v1 cotation (vide = Boxtal selon le mode)', 0, 'allentities'),
		);

		// ── Droits ──────────────────────────────────────────────────────
		$this->rights = array();
		$r = 0;

		$this->rights[$r][0] = $this->numero + 1;
		$this->rights[$r][1] = 'Voir les affranchissements Boxtal';
		$this->rights[$r][2] = 'r';
		$this->rights[$r][3] = 1;
		$this->rights[$r][4] = 'read';
		$r++;

		$this->rights[$r][0] = $this->numero + 2;
		$this->rights[$r][1] = 'Affranchir (acheter une étiquette) et annuler un affranchissement';
		$this->rights[$r][2] = 'w';
		$this->rights[$r][3] = 0;
		$this->rights[$r][4] = 'ship';
		$r++;

		$this->menu = array();

		// ── Tâche planifiée : actualisation du suivi ─────────────────────
		$this->cronjobs = array(
			0 => array(
				'label' => 'BoxtalShip - Actualisation du suivi des colis',
				'jobtype' => 'method',
				'class' => '/boxtalship/class/boxtalshipment.class.php',
				'objectname' => 'BoxtalShipment',
				'method' => 'cronRefreshTracking',
				'parameters' => '',
				'comment' => 'Relit le suivi Boxtal des affranchissements non terminés (livré, retourné…) et reporte le numéro de suivi sur l\'expédition',
				'frequency' => 2,
				'unitfrequency' => 3600,
				'status' => 1,
				'test' => '$conf->boxtalship->enabled',
				'priority' => 70,
			),
		);
	}

	public function init($options = '')
	{
		$sql = array();

		$result = $this->_load_tables('/boxtalship/sql/');
		if ($result < 0) {
			return -1;
		}

		return $this->_init($sql, $options);
	}

	public function remove($options = '')
	{
		$sql = array();
		return $this->_remove($sql, $options);
	}
}
