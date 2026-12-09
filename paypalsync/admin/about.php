<?php
/* Copyright (C) 2026 Ondulab <contact@sp3ctra.io>
 * PayPal Sync - About page
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER['CONTEXT_DOCUMENT_ROOT'])) {
	$res = @include $_SERVER['CONTEXT_DOCUMENT_ROOT'] . '/main.inc.php';
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1)) . '/main.inc.php')) {
	$res = @include substr($tmp, 0, ($i + 1)) . '/main.inc.php';
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1))) . '/main.inc.php')) {
	$res = @include dirname(substr($tmp, 0, ($i + 1))) . '/main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/paypalsync/lib/paypalsync.lib.php');

$langs->loadLangs(array("admin", "paypalsync@paypalsync"));

if (!$user->admin) accessforbidden();

llxHeader('', 'PayPal Sync - À propos');

$head = paypalsyncAdminPrepareHead();
print dol_get_fiche_head($head, 'about', 'PayPal Sync', -1, 'payment');

print '<div class="fichecenter">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">Informations sur le module</td></tr>';
print '<tr class="oddeven"><td class="titlefieldmiddle">Nom</td><td><strong>PayPal Sync</strong></td></tr>';
print '<tr class="oddeven"><td>Version</td><td>1.0.0</td></tr>';
print '<tr class="oddeven"><td>Auteur</td><td>Ondulab</td></tr>';
print '<tr class="oddeven"><td>Licence</td><td>GPLv3+</td></tr>';
print '<tr class="oddeven"><td>Site web</td><td><a href="https://sp3ctra.io" target="_blank">sp3ctra.io</a></td></tr>';
print '<tr class="oddeven"><td>Description</td><td>Synchronisation automatique des transactions PayPal dans Dolibarr via l\'API REST PayPal (Transaction Search v1).</td></tr>';
print '</table>';

print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">Fonctionnalités</td></tr>';
print '<tr class="oddeven"><td>✅ Synchronisation manuelle</td><td>Récupération des transactions pour une période choisie</td></tr>';
print '<tr class="oddeven"><td>✅ Synchronisation automatique</td><td>Tâche cron (toutes les 24h, configurable)</td></tr>';
print '<tr class="oddeven"><td>✅ Détection des doublons</td><td>Basée sur l\'ID transaction PayPal</td></tr>';
print '<tr class="oddeven"><td>✅ Historique complet</td><td>Log de toutes les transactions synchronisées</td></tr>';
print '<tr class="oddeven"><td>✅ Multi-devises</td><td>Support EUR, USD, GBP et autres</td></tr>';
print '<tr class="oddeven"><td>✅ OAuth2</td><td>Authentification sécurisée via Client ID/Secret</td></tr>';
print '</table>';

print '</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
