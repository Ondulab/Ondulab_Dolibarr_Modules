<?php
/* Copyright (C) 2026 Ondulab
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
 * Page administration — Module BoxtalShip (clés Boxtal, expéditeur, colis par défaut)
 */

$res = 0;
$dolMain = realpath(__DIR__.'/../../../main.inc.php');
if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; }
if (!$res) { $dolMain = realpath(__DIR__.'/../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res) { $dolMain = realpath(__DIR__.'/../../../../main.inc.php'); if ($dolMain && file_exists($dolMain)) { $res = @include $dolMain; } }
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) { $f = $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } }
if (!$res && !empty($_SERVER["DOCUMENT_ROOT"])) { $f = $_SERVER["DOCUMENT_ROOT"]."/main.inc.php"; if (file_exists($f)) { $res = @include $f; } } // module lié par symlink (banc local)
if (!$res) { die("Impossible de charger main.inc.php depuis ".__DIR__); }

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
dol_include_once('/boxtalship/lib/boxtalship.lib.php');
dol_include_once('/boxtalship/class/boxtalapi.class.php');
dol_include_once('/boxtalship/class/boxtalshipment.class.php');

if (!$user->admin) {
	accessforbidden();
}

$langs->loadLangs(array('boxtalship@boxtalship', 'admin'));
$action = GETPOST('action', 'aZ09');
$form = new Form($db);

$textConsts = array('BOXTALSHIP_ACCESS_KEY', 'BOXTALSHIP_V1_ACCESS_KEY', 'BOXTALSHIP_MAP_ACCESS_KEY', 'BOXTALSHIP_CONTENT_ID', 'BOXTALSHIP_CONTENT_DESC',
	'BOXTALSHIP_FROM_FIRSTNAME', 'BOXTALSHIP_FROM_LASTNAME', 'BOXTALSHIP_FROM_COMPANY', 'BOXTALSHIP_FROM_EMAIL', 'BOXTALSHIP_FROM_PHONE',
	'BOXTALSHIP_FROM_STREET', 'BOXTALSHIP_FROM_NUMBER', 'BOXTALSHIP_FROM_ZIP', 'BOXTALSHIP_FROM_TOWN', 'BOXTALSHIP_FROM_COUNTRY',
	'BOXTALSHIP_API_V3_URL', 'BOXTALSHIP_API_V1_URL');
$numConsts = array('BOXTALSHIP_DEFAULT_WEIGHT' => 3, 'BOXTALSHIP_DEFAULT_LENGTH' => 0, 'BOXTALSHIP_DEFAULT_WIDTH' => 0, 'BOXTALSHIP_DEFAULT_HEIGHT' => 0);

if ($action === 'update') {
	$ok = true;
	foreach ($textConsts as $name) {
		$value = trim(GETPOST($name, 'alphanohtml'));
		if (in_array($name, array('BOXTALSHIP_API_V3_URL', 'BOXTALSHIP_API_V1_URL'), true) && $value !== '' && !preg_match('#^https?://#i', $value)) {
			$value = '';
		}
		if ($name === 'BOXTALSHIP_FROM_COUNTRY') {
			$value = strtoupper(substr($value, 0, 2)) ?: 'FR';
		}
		if (dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity) < 0) {
			$ok = false;
		}
	}
	foreach (array('BOXTALSHIP_SECRET_KEY', 'BOXTALSHIP_V1_SECRET_KEY', 'BOXTALSHIP_MAP_SECRET_KEY') as $name) {
		$secret = trim(GETPOST($name, 'none'));
		if ($secret !== '' && dolibarr_set_const($db, $name, $secret, 'chaine', 0, '', $conf->entity) < 0) {
			$ok = false;
		}
	}
	foreach ($numConsts as $name => $dec) {
		$value = price2num(GETPOST($name, 'alpha'), $dec);
		if ($value === '' || (float) $value <= 0) {
			continue;
		}
		if (dolibarr_set_const($db, $name, (string) $value, 'chaine', 0, '', $conf->entity) < 0) {
			$ok = false;
		}
	}
	if (dolibarr_set_const($db, 'BOXTALSHIP_SANDBOX', GETPOST('BOXTALSHIP_SANDBOX', 'alpha') ? '1' : '0', 'chaine', 0, '', $conf->entity) < 0) {
		$ok = false;
	}
	$reason = GETPOST('BOXTALSHIP_CUSTOMS_REASON', 'aZ09');
	if (!in_array($reason, BoxtalShipment::$customsReasons, true)) {
		$reason = 'SALE';
	}
	if (dolibarr_set_const($db, 'BOXTALSHIP_CUSTOMS_REASON', $reason, 'chaine', 0, '', $conf->entity) < 0) {
		$ok = false;
	}
	if (dolibarr_set_const($db, 'BOXTALSHIP_INSURED_DEFAULT', GETPOST('BOXTALSHIP_INSURED_DEFAULT', 'alpha') ? '1' : '0', 'chaine', 0, '', $conf->entity) < 0) {
		$ok = false;
	}
	if (dolibarr_set_const($db, 'BOXTALSHIP_LABEL_TYPE', GETPOST('BOXTALSHIP_LABEL_TYPE', 'alpha') === 'PDF_10x15' ? 'PDF_10x15' : 'PDF_A4', 'chaine', 0, '', $conf->entity) < 0) {
		$ok = false;
	}
	setEventMessages($ok ? $langs->trans('SetupSaved') : $langs->trans('Error'), null, $ok ? 'mesgs' : 'errors');
	header('Location: setup.php');
	exit;
}

if ($action === 'test') {
	$api = new BoxtalApi($db);
	$cats = $api->contentCategories();
	if ($cats === false) {
		setEventMessages($langs->trans('BoxtalTestFailed', $api->error), null, 'errors');
	} else {
		dolibarr_set_const($db, 'BOXTALSHIP_CONTENT_CACHE', json_encode($cats, JSON_UNESCAPED_UNICODE), 'chaine', 0, '', $conf->entity);
		setEventMessages($langs->trans('BoxtalTestOk', count($cats)), null, 'mesgs');
	}
	if ($api->checkV1()) {
		setEventMessages($langs->trans('BoxtalTestV1Ok'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans('BoxtalTestV1Failed', $api->error), null, 'errors');
	}
	if ($api->hasMap()) {
		if ($api->mapToken() !== false) {
			setEventMessages($langs->trans('BoxtalTestMapOk'), null, 'mesgs');
		} else {
			setEventMessages($langs->trans('BoxtalTestMapFailed', $api->error), null, 'errors');
		}
	}
	header('Location: setup.php');
	exit;
}

// ── HTML ─────────────────────────────────────────────────────────
$page_name = $langs->trans('BoxtalShipSetupPage');
llxHeader('', $page_name);

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($page_name, $linkback, 'fa-shipping-fast');

$head = boxtalshipAdminPrepareHead();
print dol_get_fiche_head($head, 'general', $langs->trans('BoxtalShip'), -1, 'fa-shipping-fast');

$api = new BoxtalApi($db);
$sender = BoxtalShipment::senderDefaults();

print '<form method="POST" action="setup.php">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><th class="titlefieldmiddle">'.$langs->trans('BoxtalConfKeys').'</th><th>'.$langs->trans('Value').'</th></tr>';
print '<tr class="oddeven"><td colspan="2"><span class="opacitymedium">'.$langs->trans('BoxtalConfAccountsHelp').' <a href="https://developer.boxtal.com" target="_blank" rel="noopener">developer.boxtal.com ↗</a></span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfAccessKey').'</td><td><input type="text" name="BOXTALSHIP_ACCESS_KEY" class="minwidth300" autocomplete="off" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_ACCESS_KEY')).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfSecretKey').'</td><td><input type="password" name="BOXTALSHIP_SECRET_KEY" class="minwidth300" autocomplete="new-password" value="" placeholder="'.(getDolGlobalString('BOXTALSHIP_SECRET_KEY') !== '' ? '••••••••' : '').'"> <span class="opacitymedium small">'.$langs->trans('BoxtalConfSecretKeep').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfV1AccessKey').'</td><td><input type="text" name="BOXTALSHIP_V1_ACCESS_KEY" class="minwidth300" autocomplete="off" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_V1_ACCESS_KEY')).'"> <span class="opacitymedium small">'.$langs->trans('BoxtalConfV1Help').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfV1SecretKey').'</td><td><input type="password" name="BOXTALSHIP_V1_SECRET_KEY" class="minwidth300" autocomplete="new-password" value="" placeholder="'.(getDolGlobalString('BOXTALSHIP_V1_SECRET_KEY') !== '' ? '••••••••' : '').'"> <span class="opacitymedium small">'.$langs->trans('BoxtalConfSecretKeep').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfMapAccessKey').'</td><td><input type="text" name="BOXTALSHIP_MAP_ACCESS_KEY" class="minwidth300" autocomplete="off" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_MAP_ACCESS_KEY')).'"> <span class="opacitymedium small">'.$langs->trans('BoxtalConfMapHelp').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfMapSecretKey').'</td><td><input type="password" name="BOXTALSHIP_MAP_SECRET_KEY" class="minwidth300" autocomplete="new-password" value="" placeholder="'.(getDolGlobalString('BOXTALSHIP_MAP_SECRET_KEY') !== '' ? '••••••••' : '').'"> <span class="opacitymedium small">'.$langs->trans('BoxtalConfSecretKeep').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfSandbox').'</td><td><input type="checkbox" name="BOXTALSHIP_SANDBOX" value="1"'.(getDolGlobalInt('BOXTALSHIP_SANDBOX', 1) ? ' checked' : '').'> <span class="opacitymedium small">'.$langs->trans('BoxtalConfSandboxHelp').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalLabelType').'</td><td>'.$form->selectarray('BOXTALSHIP_LABEL_TYPE', array('PDF_A4' => 'PDF A4', 'PDF_10x15' => 'PDF 10 × 15 cm'), getDolGlobalString('BOXTALSHIP_LABEL_TYPE', 'PDF_A4'), 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200').'</td></tr>';

print '<tr class="liste_titre"><th>'.$langs->trans('BoxtalConfSender').'</th><th><span class="opacitymedium small">'.$langs->trans('BoxtalConfSenderHelp').'</span></th></tr>';
$senderRows = array(
	'BOXTALSHIP_FROM_FIRSTNAME' => array('BoxtalFirstName', 'firstname'), 'BOXTALSHIP_FROM_LASTNAME' => array('BoxtalLastName', 'lastname'), 'BOXTALSHIP_FROM_COMPANY' => array('BoxtalCompanyName', 'company'),
	'BOXTALSHIP_FROM_EMAIL' => array('BoxtalEmail', 'email'), 'BOXTALSHIP_FROM_PHONE' => array('BoxtalPhone', 'phone'), 'BOXTALSHIP_FROM_NUMBER' => array('BoxtalNumber', 'number'),
	'BOXTALSHIP_FROM_STREET' => array('BoxtalStreet', 'street'), 'BOXTALSHIP_FROM_ZIP' => array('BoxtalZip', 'zip'), 'BOXTALSHIP_FROM_TOWN' => array('BoxtalTown', 'town'), 'BOXTALSHIP_FROM_COUNTRY' => array('BoxtalCountry', 'country'),
);
foreach ($senderRows as $name => $def) {
	$effective = $sender[$def[1]];
	$conf_value = getDolGlobalString($name);
	print '<tr class="oddeven"><td>'.$langs->trans($def[0]).'</td><td><input type="text" name="'.$name.'" class="minwidth300" value="'.dol_escape_htmltag($conf_value).'" placeholder="'.dol_escape_htmltag($effective).'">';
	if ($conf_value === '' && $effective !== '') {
		print ' <span class="opacitymedium small">= '.dol_escape_htmltag($effective).'</span>';
	} elseif ($effective === '') {
		print ' <span class="error small">'.$langs->trans('Required').'</span>';
	}
	print '</td></tr>';
}

print '<tr class="liste_titre"><th>'.$langs->trans('BoxtalConfParcel').'</th><th></th></tr>';
foreach (array('BOXTALSHIP_DEFAULT_WEIGHT' => array('BoxtalWeight', '0.5'), 'BOXTALSHIP_DEFAULT_LENGTH' => array('BoxtalLength', '25'), 'BOXTALSHIP_DEFAULT_WIDTH' => array('BoxtalWidth', '15'), 'BOXTALSHIP_DEFAULT_HEIGHT' => array('BoxtalHeight', '10')) as $name => $def) {
	print '<tr class="oddeven"><td>'.$langs->trans($def[0]).'</td><td><input type="text" name="'.$name.'" class="maxwidth100 right" value="'.dol_escape_htmltag(getDolGlobalString($name, $def[1])).'"></td></tr>';
}
$cache = json_decode(getDolGlobalString('BOXTALSHIP_CONTENT_CACHE', ''), true);
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfContent').'</td><td>';
if (is_array($cache) && !empty($cache)) {
	asort($cache);
	print $form->selectarray('BOXTALSHIP_CONTENT_ID', $cache, getDolGlobalString('BOXTALSHIP_CONTENT_ID'), 1, 0, 0, '', 0, 0, 0, '', 'minwidth300');
} else {
	print '<input type="text" name="BOXTALSHIP_CONTENT_ID" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_CONTENT_ID')).'" placeholder="content:v1:NNNNN">';
}
print ' <span class="opacitymedium small">'.$langs->trans('BoxtalConfContentHelp').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalContentDesc').'</td><td><input type="text" name="BOXTALSHIP_CONTENT_DESC" class="minwidth300" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_CONTENT_DESC', 'Matériel électronique')).'"></td></tr>';
$reasons = array();
foreach (BoxtalShipment::$customsReasons as $r) {
	$reasons[$r] = $langs->trans('BoxtalCustomsReason'.$r);
}
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfCustomsReason').'</td><td>'.$form->selectarray('BOXTALSHIP_CUSTOMS_REASON', $reasons, getDolGlobalString('BOXTALSHIP_CUSTOMS_REASON', 'SALE'), 0, 0, 0, '', 0, 0, 0, '', 'maxwidth200').' <span class="opacitymedium small">'.$langs->trans('BoxtalConfCustomsHelp').'</span></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfInsuredDefault').'</td><td><input type="checkbox" name="BOXTALSHIP_INSURED_DEFAULT" value="1"'.(getDolGlobalInt('BOXTALSHIP_INSURED_DEFAULT') ? ' checked' : '').'></td></tr>';

print '<tr class="liste_titre"><th>'.$langs->trans('BoxtalConfAdvanced').'</th><th><span class="opacitymedium small">'.$langs->trans('BoxtalConfUrlHelp').'</span></th></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfApiV3Url').'</td><td><input type="text" name="BOXTALSHIP_API_V3_URL" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_API_V3_URL')).'" placeholder="'.dol_escape_htmltag($api->getV3Url()).'"></td></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfApiV1Url').'</td><td><input type="text" name="BOXTALSHIP_API_V1_URL" class="minwidth400" value="'.dol_escape_htmltag(getDolGlobalString('BOXTALSHIP_API_V1_URL')).'" placeholder="'.dol_escape_htmltag($api->getV1Url()).'"></td></tr>';
print '</table>';

print '<div class="center" style="margin-top:12px;"><input type="submit" class="button button-save" value="'.$langs->trans('Save').'"> ';
print '<a class="button" href="setup.php?action=test&token='.newToken().'">'.$langs->trans('BoxtalTestConnection').'</a></div>';
print '</form>';

// État
print '<br><table class="noborder centpercent">';
print '<tr class="liste_titre"><th class="titlefieldmiddle">'.$langs->trans('BoxtalConfStatus').'</th><th></th></tr>';
print '<tr class="oddeven"><td>'.$langs->trans('BoxtalConfKeys').'</td><td>'.($api->isConfigured() ? '<span class="badge badge-status badge-status4">✓</span>' : '<span class="badge badge-status badge-status8">✗</span>').' · '.($api->isSandbox() ? '<span class="badge badge-status badge-status1">'.$langs->trans('BoxtalSandboxMode').'</span>' : '<span class="badge badge-status badge-status4">'.$langs->trans('BoxtalProductionMode').'</span>').' · <code>'.dol_escape_htmltag($api->getV3Url()).'</code></td></tr>';
$sqlCheck = "SHOW TABLES LIKE '".$db->escape(MAIN_DB_PREFIX."boxtalship_order")."'";
$resCheck = $db->query($sqlCheck);
$tableExists = ($resCheck && $db->num_rows($resCheck) > 0);
print '<tr class="oddeven"><td>Table <code>'.MAIN_DB_PREFIX.'boxtalship_order</code></td><td>'.($tableExists ? '<span class="badge badge-status badge-status4">✓</span>' : '<span class="badge badge-status badge-status8">✗</span>');
if ($tableExists) {
	$resn = $db->query("SELECT COUNT(*) n, SUM(status <> 'CANCELLED') a FROM ".MAIN_DB_PREFIX."boxtalship_order WHERE entity = ".((int) $conf->entity));
	if ($resn && ($o = $db->fetch_object($resn))) {
		print ' · '.$langs->trans('BoxtalConfOrders').' : '.(int) $o->n.' ('.(int) $o->a.' '.strtolower($langs->trans('Active')).')';
	}
}
print '</td></tr>';
print '</table>';

print dol_get_fiche_end();

llxFooter();
$db->close();
