<?php
/* Copyright (C) 2026 Ondulab — Module Totp2faEnforce pour Dolibarr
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
 * Rend la double authentification du module totp2fa (Gerrett84/dolibarr-totp-2fa)
 * obligatoire : tant qu'un utilisateur connecté ne l'a pas activée, chaque page le
 * renvoie vers son écran d'inscription (QR code). totp2fa annonce cette option mais
 * ne l'implémente pas (TOTP2FA_ENFORCE_ALL retiré en 1.5.0).
 */

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modTotp2faEnforce extends DolibarrModules
{
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;

		// ── Identification ──────────────────────────────────────────────
		$this->numero = 610600; // ocrainvoice=610100, paypalsync=610200, websitenews=610300, boxtalship/ebsync=610400, patrimoine=610500
		$this->rights_class = 'totp2faenforce';
		$this->family = 'base';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Double authentification obligatoire : renvoie vers l\'inscription 2FA tout utilisateur qui ne l\'a pas activée';
		$this->version = '1.0.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-shield-alt';
		$this->editor_name = 'Ondulab';
		$this->editor_url = 'https://ondulab.com';

		$this->langfiles = array();
		$this->depends = array('modTOTP2FA');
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
			// main : updateSession à chaque requête d'une session ouverte ;
			// login : llxHeader de la première page affichée juste après la connexion
			'hooks' => array('main', 'login'),
			'moduleforexternal' => 0,
		);

		$this->dirs = array();
		$this->config_page_url = array();
		$this->tabs = array();
		$this->dictionaries = array();

		// ── Constantes ──────────────────────────────────────────────────
		$this->const = array(
			array('TOTP2FAENFORCE_EXEMPT_LOGINS', 'chaine', '', 'Identifiants dispensés de 2FA, séparés par des virgules (vide = personne)', 0, 'allentities'),
		);

		$this->rights = array();
		$this->menu = array();
	}

	public function init($options = '')
	{
		return $this->_init(array(), $options);
	}

	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
