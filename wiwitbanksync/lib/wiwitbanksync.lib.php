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
 * \file       lib/wiwitbanksync.lib.php
 * \ingroup    wiwitbanksync
 * \brief      Library files with common functions for WiwitBankSync
 */

/**
 * Prepare admin pages header
 *
 * @return array Array of tabs
 */
function wiwitbanksyncAdminPrepareHead()
{
	global $langs, $conf;

	$langs->load("wiwitbanksync@wiwitbanksync");

	$h = 0;
	$head = array();

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/setup.php", 1);
	$head[$h][1] = $langs->trans("Settings");
	$head[$h][2] = 'settings';
	$h++;

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/enablebanking.php", 1);
	$head[$h][1] = 'Enable Banking';
	$head[$h][2] = 'enablebanking';
	$h++;

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/paypal.php", 1);
	$head[$h][1] = 'PayPal';
	$head[$h][2] = 'paypal';
	$h++;

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/stripe.php", 1);
	$head[$h][1] = 'Stripe';
	$head[$h][2] = 'stripe';
	$h++;

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/rules.php", 1);
	$head[$h][1] = $langs->trans("AutomaticRules");
	$head[$h][2] = 'rules';
	$h++;

	$head[$h][0] = dol_buildpath("/wiwitbanksync/admin/about.php", 1);
	$head[$h][1] = $langs->trans("About");
	$head[$h][2] = 'about';
	$h++;

	complete_head_from_modules($conf, $langs, null, $head, $h, 'wiwitbanksync@wiwitbanksync');

	complete_head_from_modules($conf, $langs, null, $head, $h, 'wiwitbanksync@wiwitbanksync', 'remove');

	return $head;
}

/**
 * Fournisseurs bancaires (Enable Banking, PayPal, Stripe), choisis par l'identifiant du compte
 *
 * @param DoliDB $db Database handler
 * @return BankSyncApi
 */
function wiwitbanksyncGetApi($db)
{
	dol_include_once('/wiwitbanksync/class/banksyncapi.class.php');
	return new BankSyncApi($db);
}

/**
 * Lie un compte de fournisseur ("eb-…", "pp-…" ou "st-…") à un compte bancaire Dolibarr
 *
 * @param DoliDB $db            Database handler
 * @param int    $bankAccountId Compte bancaire Dolibarr
 * @param string $accountId     Identifiant du compte chez le fournisseur
 * @return int >0 si OK, <0 si erreur (-2 : déjà lié à un autre compte)
 */
function wiwitbanksyncLinkAccount($db, $bankAccountId, $accountId)
{
	dol_include_once('/wiwitbanksync/class/paypalbankapi.class.php');
	dol_include_once('/wiwitbanksync/class/stripebankapi.class.php');
	if (strpos((string) $accountId, PaypalBankApi::ID_PREFIX) === 0) {
		return wiwitbanksyncLinkPaypalAccount($db, $bankAccountId, $accountId, null);
	}
	if (strpos((string) $accountId, StripeBankApi::ID_PREFIX) === 0) {
		return wiwitbanksyncLinkStripeAccount($db, $bankAccountId, $accountId, null);
	}
	return wiwitbanksyncLinkEbAccount($db, $bankAccountId, $accountId);
}

/**
 * Dernier jour importé par Ponto pour un compte Dolibarr : jour de la dernière synchro
 * Ponto, à défaut dernière opération Ponto importée
 *
 * @param DoliDB  $db      Database handler
 * @param Account $account Compte bancaire Dolibarr (extrafields chargés)
 * @return string AAAA-MM-JJ ou ''
 */
function wiwitbanksyncLastPontoDay($db, $account)
{
	dol_include_once('/wiwitbanksync/class/banksyncapi.class.php');

	$sql = "SELECT MAX(dateo) as last_dateo FROM ".MAIN_DB_PREFIX."wiwitbanksync_transactions";
	$sql .= " WHERE fk_account = ".((int) $account->id);
	$sql .= " AND ponto_id NOT LIKE '".EnableBankingAPI::ID_PREFIX."%' AND ponto_id NOT LIKE '".PaypalBankApi::ID_PREFIX."%'";
	$sql .= " AND ponto_id NOT LIKE '".StripeBankApi::ID_PREFIX."%'";
	$resql = $db->query($sql);
	$obj = $resql ? $db->fetch_object($resql) : null;
	if (!$obj || empty($obj->last_dateo)) {
		return '';
	}
	$day = substr($obj->last_dateo, 0, 10);
	$currentLink = isset($account->array_options['options_wiwit_ponto_account_id']) ? (string) $account->array_options['options_wiwit_ponto_account_id'] : '';
	$lastSync = isset($account->array_options['options_wiwit_ponto_last_sync']) ? $account->array_options['options_wiwit_ponto_last_sync'] : '';
	$isPonto = ($currentLink !== '' && !BankSyncApi::isProviderId($currentLink));
	if ($isPonto && !empty($lastSync)) {
		$lastSyncDay = dol_print_date($lastSync, '%Y-%m-%d');
		if ($lastSyncDay > $day) {
			$day = $lastSyncDay;
		}
	}
	return $day;
}

/**
 * URL de retour de la banque, à déclarer dans l'application Enable Banking
 *
 * @return string
 */
function wiwitbanksyncEbCallbackUrl()
{
	// Adresse publique de conf.php ($dolibarr_main_url_root), pas l'hôte de la requête
	return dol_buildpath('/wiwitbanksync/admin/enablebanking.php', 3);
}

/**
 * Lie un compte Enable Banking à un compte bancaire Dolibarr.
 * Si ce compte était synchronisé par Ponto, Enable Banking reprend au jour de la
 * dernière synchronisation Ponto (voir PontoSync::isAlreadyImportedByPonto()).
 *
 * @param DoliDB $db             Database handler
 * @param int    $bankAccountId  Compte bancaire Dolibarr
 * @param string $ebAccountId    Identifiant "eb-<IBAN>"
 * @return int >0 si OK, <0 si erreur
 */
function wiwitbanksyncLinkEbAccount($db, $bankAccountId, $ebAccountId)
{
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	dol_include_once('/wiwitbanksync/class/enablebankingapi.class.php');

	$api = new EnableBankingAPI($db);
	$row = $api->getStoredAccount($ebAccountId);
	$account = new Account($db);
	if (!$row || $account->fetch((int) $bankAccountId) <= 0) {
		return -1;
	}
	$account->fetch_optionals();

	// Un compte Enable Banking ne va que vers un seul compte Dolibarr
	$sql = "SELECT fk_object FROM ".MAIN_DB_PREFIX."bank_account_extrafields";
	$sql .= " WHERE wiwit_ponto_account_id = '".$db->escape($ebAccountId)."' AND fk_object <> ".((int) $account->id);
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		return -2;
	}

	if (empty($row->ponto_until)) {
		$api->setPontoUntil($ebAccountId, wiwitbanksyncLastPontoDay($db, $account));
	}

	$account->array_options['options_wiwit_ponto_account_id'] = $ebAccountId;
	// Pas de date de dernière synchro : la première lecture ne doit rien filtrer
	$account->array_options['options_wiwit_ponto_last_sync'] = '';
	$account->array_options['options_wiwit_ponto_last_sync_error'] = '';
	return $account->insertExtraFields() > 0 ? 1 : -3;
}

/**
 * Réglages laissés par Ponto et l'abonnement Wiwit (supprimés par « Supprimer la clé Ponto »)
 *
 * @param DoliDB $db Database handler
 * @return string[] Noms des constantes encore présentes
 */
function wiwitbanksyncPontoLeftovers($db)
{
	global $conf;

	$names = array('WIWITBANKSYNC_PONTOCONNECT_APIKEY', 'WIWITBANKSYNC_PONTO_MODE', 'WIWITBANKSYNC_PAYMENT_PENDING', 'WIWITBANKSYNC_PROVIDER');
	$found = array();
	$sql = "SELECT name FROM ".MAIN_DB_PREFIX."const WHERE entity = ".((int) $conf->entity);
	$sql .= " AND name IN ('".implode("','", $names)."')";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$found[] = $obj->name;
	}
	return $found;
}

/**
 * Lie le compte PayPal à un compte bancaire Dolibarr et arrête la synchro du module PayPal Sync
 * (les deux écriraient les mêmes opérations dans le compte).
 * Reprise : jour donné, sinon jour de la dernière transaction passée par PayPal Sync, sinon
 * dernier jour importé par Ponto ; la première lecture remonte jusqu'à cette date.
 * Les transactions déjà passées par PayPal Sync sont de toute façon écartées par leur identifiant.
 *
 * @param DoliDB      $db            Database handler
 * @param int         $bankAccountId Compte bancaire Dolibarr
 * @param string      $ppAccountId   Identifiant "pp-<numéro>"
 * @param string|null $from          AAAA-MM-JJ, '' = 90 derniers jours, null = calculée
 * @return int >0 si OK, <0 si erreur (-2 : déjà lié à un autre compte)
 */
function wiwitbanksyncLinkPaypalAccount($db, $bankAccountId, $ppAccountId, $from = null)
{
	global $conf;

	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	dol_include_once('/wiwitbanksync/class/paypalbankapi.class.php');

	$account = new Account($db);
	if ($account->fetch((int) $bankAccountId) <= 0 || $ppAccountId !== PaypalBankApi::ID_PREFIX.getDolGlobalString('WIWITBANKSYNC_PP_ACCOUNT')) {
		return -1;
	}
	$account->fetch_optionals();

	$sql = "SELECT fk_object FROM ".MAIN_DB_PREFIX."bank_account_extrafields";
	$sql .= " WHERE wiwit_ponto_account_id = '".$db->escape($ppAccountId)."' AND fk_object <> ".((int) $account->id);
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		return -2;
	}

	if ($from === null) {
		// PayPal Sync d'abord : c'est lui qui lisait vraiment PayPal (un compte PayPal a pu
		// porter par erreur l'identifiant Ponto d'un compte bancaire)
		$from = '';
		$resql = $db->query("SHOW TABLES LIKE '".$db->escape(MAIN_DB_PREFIX."paypalsync_log")."'");
		if ($resql && $db->num_rows($resql) > 0) {
			$resql = $db->query("SELECT MAX(paypal_date) as last_date FROM ".MAIN_DB_PREFIX."paypalsync_log WHERE fk_account = ".((int) $account->id));
			$obj = $resql ? $db->fetch_object($resql) : null;
			if ($obj && !empty($obj->last_date) && strtotime($obj->last_date)) {
				$from = date('Y-m-d', strtotime($obj->last_date));
			}
		}
		if ($from === '') {
			$from = wiwitbanksyncLastPontoDay($db, $account);
		}
	}
	if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
		return -1;
	}
	if ($from === '') {
		dolibarr_del_const($db, 'WIWITBANKSYNC_PP_FROM', $conf->entity);
	} else {
		dolibarr_set_const($db, 'WIWITBANKSYNC_PP_FROM', $from, 'chaine', 0, '', $conf->entity);
	}
	// Nouvelle reprise : la prochaine lecture repart de cette date
	$ppApi = new PaypalBankApi($db);
	$ppApi->setReadUntil(0);

	// PayPal Sync : plus de synchro automatique (son historique reste consultable)
	$db->query("UPDATE ".MAIN_DB_PREFIX."cronjob SET status = 0 WHERE module_name = 'paypalsync' AND entity = ".((int) $conf->entity));

	$account->array_options['options_wiwit_ponto_account_id'] = $ppAccountId;
	$account->array_options['options_wiwit_ponto_last_sync'] = '';
	$account->array_options['options_wiwit_ponto_last_sync_error'] = '';
	return $account->insertExtraFields() > 0 ? 1 : -3;
}

/**
 * Lie le compte Stripe à un compte bancaire Dolibarr.
 * Reprise : jour donné, sinon tout l'historique Stripe (le compte Dolibarr part alors du même
 * solde que Stripe).
 *
 * @param DoliDB      $db            Database handler
 * @param int         $bankAccountId Compte bancaire Dolibarr
 * @param string      $stAccountId   Identifiant "st-live" ou "st-test"
 * @param string|null $from          AAAA-MM-JJ, '' ou null = tout l'historique
 * @return int >0 si OK, <0 si erreur (-2 : déjà lié à un autre compte)
 */
function wiwitbanksyncLinkStripeAccount($db, $bankAccountId, $stAccountId, $from = null)
{
	global $conf;

	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
	dol_include_once('/wiwitbanksync/class/stripebankapi.class.php');

	$stApi = new StripeBankApi($db);
	$account = new Account($db);
	if (!$stApi->isConfigured() || $stAccountId !== $stApi->getAccountId() || $account->fetch((int) $bankAccountId) <= 0) {
		return -1;
	}
	$account->fetch_optionals();

	$sql = "SELECT fk_object FROM ".MAIN_DB_PREFIX."bank_account_extrafields";
	$sql .= " WHERE wiwit_ponto_account_id LIKE '".$db->escape(StripeBankApi::ID_PREFIX)."%' AND fk_object <> ".((int) $account->id);
	$resql = $db->query($sql);
	if ($resql && $db->num_rows($resql) > 0) {
		return -2;
	}

	$from = (string) $from;
	if ($from !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $from)) {
		return -1;
	}
	if ($from === '') {
		dolibarr_del_const($db, 'WIWITBANKSYNC_ST_FROM', $conf->entity);
	} else {
		dolibarr_set_const($db, 'WIWITBANKSYNC_ST_FROM', $from, 'chaine', 0, '', $conf->entity);
	}
	// Nouvelle reprise : la prochaine lecture repart de cette date
	$stApi->setReadUntil(0);

	$account->array_options['options_wiwit_ponto_account_id'] = $stAccountId;
	$account->array_options['options_wiwit_ponto_last_sync'] = '';
	$account->array_options['options_wiwit_ponto_last_sync_error'] = '';
	return $account->insertExtraFields() > 0 ? 1 : -3;
}
