<?php
/* Copyright (C) 2024-2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    admin/setup.php
 * \ingroup ocrainvoice
 * \brief   Page de configuration du module OCR AI Invoice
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

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/ocrainvoice/lib/ocrainvoice.lib.php');
dol_include_once('/ocrainvoice/class/anthropic_ocr.class.php');

// Access control
if (!$user->admin) {
	accessforbidden();
}

// Load translations
$langs->loadLangs(array("admin", "ocrainvoice@ocrainvoice"));

$action = GETPOST('action', 'aZ09');
$value = GETPOST('value', 'alpha');

/*
 * Actions
 */
$error = 0;

if ($action == 'update') {
	$apiKey = GETPOST('OCRAINVOICE_ANTHROPIC_API_KEY', 'restricthtml');
	$model = GETPOST('OCRAINVOICE_ANTHROPIC_MODEL', 'alphanohtml');
	$importLines = GETPOST('OCRAINVOICE_IMPORT_LINES', 'int');

	$res = dolibarr_set_const($db, 'OCRAINVOICE_ANTHROPIC_API_KEY', $apiKey, 'chaine', 0, '', $conf->entity);
	if ($res <= 0) $error++;

	$res = dolibarr_set_const($db, 'OCRAINVOICE_ANTHROPIC_MODEL', $model, 'chaine', 0, '', $conf->entity);
	if ($res <= 0) $error++;

	$res = dolibarr_set_const($db, 'OCRAINVOICE_IMPORT_LINES', $importLines ? '1' : '0', 'chaine', 0, '', $conf->entity);
	if ($res <= 0) $error++;

	// Boîte des factures
	$imapConsts = array(
		'OCRAINVOICE_IMAP_HOST' => GETPOST('OCRAINVOICE_IMAP_HOST', 'alphanohtml'),
		'OCRAINVOICE_IMAP_PORT' => (string) GETPOSTINT('OCRAINVOICE_IMAP_PORT'),
		'OCRAINVOICE_IMAP_LOGIN' => GETPOST('OCRAINVOICE_IMAP_LOGIN', 'alphanohtml'),
		'OCRAINVOICE_IMAP_FOLDER' => GETPOST('OCRAINVOICE_IMAP_FOLDER', 'alphanohtml'),
		'OCRAINVOICE_IMAP_SENDERS' => preg_replace('/[\s;]+/', ',', GETPOST('OCRAINVOICE_IMAP_SENDERS', 'alphanohtml')),
		'OCRAINVOICE_IMAP_MAX_PER_RUN' => (string) GETPOSTINT('OCRAINVOICE_IMAP_MAX_PER_RUN'),
		'OCRAINVOICE_NOTIFY_EMAIL' => preg_replace('/[\s;]+/', ',', trim(GETPOST('OCRAINVOICE_NOTIFY_EMAIL', 'alphanohtml'))),
	);
	foreach ($imapConsts as $name => $val) {
		$res = dolibarr_set_const($db, $name, $val, 'chaine', 0, '', $conf->entity);
		if ($res <= 0) $error++;
	}
	// Mot de passe : champ vide = inchangé ; Dolibarr chiffre lui-même les constantes en _PASSWORD
	$imapPassword = GETPOST('OCRAINVOICE_IMAP_PASSWORD', 'none');
	if ($imapPassword !== '') {
		$res = dolibarr_set_const($db, 'OCRAINVOICE_IMAP_PASSWORD', $imapPassword, 'chaine', 0, '', $conf->entity);
		if ($res <= 0) $error++;
	}

	if (!$error) {
		setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
	} else {
		setEventMessages($langs->trans("Error"), null, 'errors');
	}
}

if ($action == 'testconnection') {
	$apiKey = getDolGlobalString('OCRAINVOICE_ANTHROPIC_API_KEY');
	$model = getDolGlobalString('OCRAINVOICE_ANTHROPIC_MODEL');

	if (empty($apiKey)) {
		setEventMessages("Veuillez d'abord sauvegarder votre clé API Anthropic", null, 'errors');
	} else {
		$ocr = new AnthropicOCR($apiKey, $model);
		if ($ocr->testConnection()) {
			setEventMessages("Connexion API Anthropic réussie. Modèle : " . $model, null, 'mesgs');
		} else {
			setEventMessages("Erreur de connexion : " . $ocr->error, null, 'errors');
		}
	}
}

$collectReport = null;
if ($action == 'testcollect') {
	dol_include_once('/ocrainvoice/class/ocrainvoicemailcollector.class.php');
	$collector = new OcrAiInvoiceMailCollector($db);
	if ($collector->collect(1) == 0) {
		$collectReport = $collector->report;
	} else {
		setEventMessages("Relève : " . $collector->error, null, 'errors');
	}
}

if ($action == 'testnotify') {
	dol_include_once('/ocrainvoice/class/ocrainvoicemailcollector.class.php');
	$collector = new OcrAiInvoiceMailCollector($db);
	if ($collector->sendNotification(1)) {
		setEventMessages("Mail d'essai envoyé à " . getDolGlobalString('OCRAINVOICE_NOTIFY_EMAIL'), null, 'mesgs');
	} else {
		setEventMessages("Mail d'essai : " . $collector->error, null, 'errors');
	}
}

/*
 * View
 */
$page_name = "OcrAiInvoiceSetup";
llxHeader('', $langs->trans($page_name));

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">' . $langs->trans("BackToModuleList") . '</a>';
print load_fiche_titre($langs->trans($page_name), $linkback, 'title_setup');

$head = ocrainvoiceAdminPrepareHead();
print dol_get_fiche_head($head, 'settings', $langs->trans("OcrAiInvoice"), -1, 'bill');

print '<div class="div-table-responsive">';

print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';

// Section API Anthropic
print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'technic') . ' API Anthropic Claude</td></tr>';

// Clé API
print '<tr class="oddeven">';
print '<td class="titlefield">' . $langs->trans("OcrAiAnthropicApiKey") . '</td>';
print '<td>';
$apiKey = getDolGlobalString('OCRAINVOICE_ANTHROPIC_API_KEY');
print '<input type="password" name="OCRAINVOICE_ANTHROPIC_API_KEY" value="' . dol_escape_htmltag($apiKey) . '" size="60" autocomplete="off">';
print ' <a href="https://console.anthropic.com/settings/keys" target="_blank" rel="noopener">' . img_picto('Obtenir une clé', 'help') . ' Obtenir une clé API</a>';
print '</td></tr>';

// Modèle
print '<tr class="oddeven">';
print '<td>' . $langs->trans("OcrAiAnthropicModel") . '</td>';
print '<td>';
$model = getDolGlobalString('OCRAINVOICE_ANTHROPIC_MODEL') ?: AnthropicOCR::DEFAULT_MODEL;
// Liste lue chez Anthropic à chaque affichage : les modèles retirés disparaissent d'eux-mêmes.
$models = false;
$modelsError = '';
if (!empty($apiKey)) {
	$ocrForList = new AnthropicOCR($apiKey, $model);
	$models = $ocrForList->listModels();
	$modelsError = $ocrForList->error;
}
if (is_array($models) && !empty($models)) {
	print '<select name="OCRAINVOICE_ANTHROPIC_MODEL" class="flat minwidth300">';
	foreach ($models as $key => $label) {
		$selected = ($key == $model) ? ' selected' : '';
		print '<option value="' . dol_escape_htmltag($key) . '"' . $selected . '>' . dol_escape_htmltag($label . ' (' . $key . ')') . '</option>';
	}
	print '</select>';
	if (!isset($models[$model])) {
		print '<br><span class="warning">Le modèle enregistré (' . dol_escape_htmltag($model) . ') n\'est plus proposé par Anthropic : choisissez-en un et enregistrez.</span>';
	}
} else {
	// Pas de clé ou API injoignable : saisie libre de l'identifiant
	print '<input type="text" name="OCRAINVOICE_ANTHROPIC_MODEL" value="' . dol_escape_htmltag($model) . '" class="minwidth300">';
	print '<br><span class="opacitymedium">' . (empty($apiKey) ? 'Enregistrez la clé API pour obtenir la liste des modèles.' : 'Liste des modèles indisponible : ' . dol_escape_htmltag($modelsError)) . '</span>';
}
print '</td></tr>';

// Section Import
print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'list') . ' Options d\'import</td></tr>';

// Import lignes détaillées
print '<tr class="oddeven">';
print '<td>' . $langs->trans("OcrAiImportLines") . '</td>';
print '<td>';
$importLines = getDolGlobalString('OCRAINVOICE_IMPORT_LINES', '1');
print '<input type="checkbox" name="OCRAINVOICE_IMPORT_LINES" value="1"' . ($importLines ? ' checked' : '') . '>';
print ' <span class="opacitymedium">Importer les lignes détaillées de la facture (si extraites par l\'IA)</span>';
print '</td></tr>';

// Section Boîte des factures
dol_include_once('/ocrainvoice/class/ocrainvoicemailcollector.class.php');
print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'email') . ' Relève des factures par mail</td></tr>';

$imapFields = array(
	'OCRAINVOICE_IMAP_HOST' => array('Serveur IMAP (SSL)', 'ssl0.ovh.net', ''),
	'OCRAINVOICE_IMAP_PORT' => array('Port', '993', ''),
	'OCRAINVOICE_IMAP_LOGIN' => array('Identifiant', 'gestion@ondulab.com', ''),
	'OCRAINVOICE_IMAP_FOLDER' => array('Dossier', 'INBOX', ''),
	'OCRAINVOICE_IMAP_MAX_PER_RUN' => array('Mails par passage', '10', ''),
);
foreach ($imapFields as $name => $field) {
	print '<tr class="oddeven"><td>' . $field[0] . '</td><td>';
	print '<input type="text" name="' . $name . '" value="' . dol_escape_htmltag((getDolGlobalString($name) ?: $field[1])) . '" placeholder="' . dol_escape_htmltag($field[2]) . '" size="40">';
	print '</td></tr>';
}

print '<tr class="oddeven"><td>Mot de passe</td><td>';
print '<input type="password" name="OCRAINVOICE_IMAP_PASSWORD" value="" size="40" autocomplete="new-password"';
print ' placeholder="' . (getDolGlobalString('OCRAINVOICE_IMAP_PASSWORD') ? 'enregistré — laisser vide pour le garder' : '') . '">';
print '</td></tr>';

print '<tr class="oddeven"><td>Expéditeurs autorisés</td><td>';
print '<textarea name="OCRAINVOICE_IMAP_SENDERS" rows="3" class="quatrevingtpercent">' . dol_escape_htmltag((getDolGlobalString('OCRAINVOICE_IMAP_SENDERS') ?: OcrAiInvoiceMailCollector::DEFAULT_SENDERS)) . '</textarea>';
print '<br><span class="opacitymedium">Domaines séparés par des virgules (sous-domaines inclus). Un PDF venu d\'un autre expéditeur est ignoré.</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>Récapitulatif par mail à</td><td>';
print '<input type="text" name="OCRAINVOICE_NOTIFY_EMAIL" value="' . dol_escape_htmltag(getDolGlobalString('OCRAINVOICE_NOTIFY_EMAIL')) . '" size="40">';
print '<br><span class="opacitymedium">Après chaque passage qui crée un brouillon (facture ou avoir) ou rencontre une erreur, avec un lien vers chaque brouillon à approuver. Vide = pas de mail.</span>';
print '</td></tr>';

print '<tr class="oddeven"><td>Dernier mail traité</td><td>';
print 'UID ' . getDolGlobalInt('OCRAINVOICE_IMAP_LAST_UID');
print ' <span class="opacitymedium">— la tâche planifiée « Relève des factures par mail (OCR IA) » crée des factures et des avoirs en brouillon</span>';
print '</td></tr>';

print '</table>';

print '<div class="center">';
print '<input type="submit" class="button" value="' . $langs->trans("Save") . '">';
print '</div>';
print '</form>';

// Bouton Test
print '<br>';
print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="testconnection">';
print '<div class="center">';
print '<input type="submit" class="button" value="Tester la connexion API">';
print '</div>';
print '</form>';

print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="testcollect">';
print '<div class="center">';
print '<input type="submit" class="button" value="Tester la relève (sans rien créer)">';
print '</div>';
print '</form>';

print '<form method="POST" action="' . $_SERVER["PHP_SELF"] . '">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="testnotify">';
print '<div class="center">';
print '<input type="submit" class="button" value="Envoyer un mail d\'essai">';
print '</div>';
print '</form>';
if (is_array($collectReport)) {
	print '<br>';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td colspan="4">Essai de relève : ' . count($collectReport) . ' mail(s), rien n\'est créé</td></tr>';
	print '<tr class="liste_titre"><th>UID</th><th>Expéditeur</th><th>Sujet</th><th>Résultat</th></tr>';
	if (empty($collectReport)) {
		print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">Aucun nouveau mail</span></td></tr>';
	}
	foreach ($collectReport as $row) {
		print '<tr class="oddeven">';
		print '<td>' . ((int) $row['uid']) . '</td>';
		print '<td class="tdoverflowmax200" title="' . dol_escape_htmltag($row['from']) . '">' . dol_escape_htmltag($row['from']) . '</td>';
		print '<td class="tdoverflowmax400" title="' . dol_escape_htmltag($row['subject']) . '">' . dol_escape_htmltag($row['subject']) . '</td>';
		print '<td>' . dol_escape_htmltag($row['result']) . '</td>';
		print '</tr>';
	}
	print '</table>';
	print '</div>';
}

// Informations système
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2">' . img_picto('', 'info') . ' Informations système</td></tr>';

// PHP Extensions
$extensions = array(
	'curl' => 'Requis pour les appels API',
	'json' => 'Requis pour le parsing JSON',
	'imagick' => 'Optionnel - Conversion PDF vers image (meilleure qualité)',
	'gd' => 'Optionnel - Manipulation d\'images',
	'fileinfo' => 'Requis pour la détection MIME',
	'mbstring' => 'Requis pour le support Unicode',
);

foreach ($extensions as $ext => $desc) {
	$loaded = extension_loaded($ext);
	print '<tr class="oddeven">';
	print '<td class="titlefield">Extension PHP: <strong>' . $ext . '</strong></td>';
	print '<td>';
	if ($loaded) {
		print img_picto('', 'tick') . ' Installée';
	} else {
		$color = (in_array($ext, ['curl', 'json', 'fileinfo', 'mbstring'])) ? 'red' : 'orange';
		$label = ($color == 'red') ? img_picto('', 'error') . ' Manquante (requise)' : img_picto('', 'warning') . ' Non installée (optionnelle)';
		print '<span style="color:' . $color . '">' . $label . '</span>';
	}
	print ' - <em>' . $desc . '</em>';
	print '</td></tr>';
}

// Outils de conversion PDF
$tools = array(
	'gs' => 'Ghostscript - Conversion PDF vers JPEG',
	'pdftoppm' => 'poppler-utils - Conversion PDF vers image',
);
foreach ($tools as $tool => $desc) {
	$available = !empty(shell_exec("which " . escapeshellarg($tool) . " 2>/dev/null"));
	print '<tr class="oddeven">';
	print '<td>Outil: <strong>' . $tool . '</strong></td>';
	print '<td>';
	if ($available) {
		print img_picto('', 'tick') . ' Disponible';
	} else {
		print img_picto('', 'warning') . ' Non trouvé';
	}
	print ' - <em>' . $desc . '</em>';
	print '</td></tr>';
}

print '<tr class="oddeven">';
print '<td><strong>Note</strong></td>';
print '<td><em>Claude peut analyser directement les fichiers PDF sans conversion. Les outils de conversion sont optionnels mais améliorent les performances.</em></td>';
print '</tr>';

print '</table>';

print '</div>';

print dol_get_fiche_end();

llxFooter();
$db->close();
