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
 * Hooks : tant que l'utilisateur connecté n'a pas activé son 2FA (table de totp2fa),
 * toute page le renvoie vers custom/totp2fa/user_setup.php. Seules cette page et la
 * déconnexion restent accessibles. Une fois le 2FA actif, le contrôle est mémorisé
 * dans la session et ne coûte plus de requête.
 */

class ActionsTotp2faEnforce
{
	/** @var DoliDB */
	public $db;
	public $error = '';
	public $errors = array();
	public $results = array();
	public $resprints;

	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Chaque requête d'une session déjà ouverte (main.inc.php, avant le code de la page)
	 */
	public function updateSession($parameters, &$object, &$action, $hookmanager)
	{
		$this->enforce();
		return 0;
	}

	/**
	 * Première page affichée juste après la connexion (pas encore de updateSession)
	 */
	public function llxHeader($parameters, &$object, &$action, $hookmanager)
	{
		$this->enforce();
		return 0;
	}

	private function enforce()
	{
		global $user;

		if (!isModEnabled('totp2fa') || !isModEnabled('totp2faenforce') || empty($user->id) || !empty($_SESSION['totp2faenforce_ok'])) {
			return;
		}

		$exempt = array_filter(array_map('trim', explode(',', getDolGlobalString('TOTP2FAENFORCE_EXEMPT_LOGINS'))));
		if (in_array($user->login, $exempt, true) || $this->has2fa((int) $user->id)) {
			$_SESSION['totp2faenforce_ok'] = 1;
			return;
		}

		// L'inscription elle-même et la déconnexion restent accessibles
		$script = (string) $_SERVER['SCRIPT_NAME'];
		foreach (array('/totp2fa/user_setup.php', '/user/logout.php') as $allowed) {
			if (substr($script, -strlen($allowed)) === $allowed) {
				return;
			}
		}

		if (headers_sent()) {
			return;
		}
		header('Location: '.dol_buildpath('/totp2fa/user_setup.php', 1).'?id='.((int) $user->id));
		exit;
	}

	private function has2fa($fk_user)
	{
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."totp2fa_user_settings";
		$sql .= " WHERE fk_user = ".((int) $fk_user)." AND is_enabled = 1";
		$resql = $this->db->query($sql);
		return $resql && $this->db->num_rows($resql) > 0;
	}
}
