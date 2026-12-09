<?php
/* Copyright (C) 2024-2026 Ondulab */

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

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/ocrainvoice/lib/ocrainvoice.lib.php');

if (!$user->admin) accessforbidden();

$langs->loadLangs(array("admin", "ocrainvoice@ocrainvoice"));

llxHeader('', $langs->trans("OcrAiInvoiceAbout"));

$head = ocrainvoiceAdminPrepareHead();
print dol_get_fiche_head($head, 'about', $langs->trans("OcrAiInvoice"), -1, 'bill');

print '<div class="fichecenter">';

print '<h2>OCR AI Invoice</h2>';
print '<p><strong>Module Dolibarr d\'import automatisé de factures fournisseur par OCR IA</strong></p>';
print '<br>';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">Informations</td></tr>';
print '<tr class="oddeven"><td class="titlefield">Auteur</td><td>Ondulab</td></tr>';
print '<tr class="oddeven"><td>Version</td><td>1.0.0</td></tr>';
print '<tr class="oddeven"><td>Licence</td><td>GPL v3+</td></tr>';
print '<tr class="oddeven"><td>Moteur OCR</td><td>Anthropic Claude (API Vision)</td></tr>';
print '</table>';

print '<br>';
print '<h3>Fonctionnalités</h3>';
print '<ul>';
print '<li>Upload de factures PDF, JPEG, PNG par drag & drop</li>';
print '<li>Analyse OCR par intelligence artificielle (Anthropic Claude Vision)</li>';
print '<li>Détection automatique du fournisseur (par TVA, SIRET ou nom)</li>';
print '<li>Création automatique du tiers fournisseur si nécessaire</li>';
print '<li>Extraction de toutes les données de la facture (date, montants, lignes, TVA...)</li>';
print '<li>Formulaire de vérification/correction avant validation</li>';
print '<li>Création de la facture fournisseur dans Dolibarr</li>';
print '<li>Attachement automatique du PDF à la facture créée</li>';
print '<li>Détection des doublons</li>';
print '<li>Historique de tous les imports</li>';
print '</ul>';

print '<br>';
print '<h3>Prérequis</h3>';
print '<ul>';
print '<li>Dolibarr 16.0+</li>';
print '<li>PHP 7.4+ avec extensions curl, json, fileinfo, mbstring</li>';
print '<li>Clé API Anthropic (obtenir sur <a href="https://console.anthropic.com/settings/keys" target="_blank">console.anthropic.com</a>)</li>';
print '<li>Optionnel : Imagick, Ghostscript ou poppler-utils pour la conversion PDF → image</li>';
print '</ul>';

print '</div>';

print dol_get_fiche_end();
llxFooter();
$db->close();
