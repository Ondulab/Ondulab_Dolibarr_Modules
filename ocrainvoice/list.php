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
 * \file    list.php
 * \ingroup ocrainvoice
 * \brief   Historique des imports OCR
 */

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
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}

require_once DOL_DOCUMENT_ROOT . '/fourn/class/fournisseur.facture.class.php';
dol_include_once('/ocrainvoice/lib/ocrainvoice.lib.php');

if (empty($user->rights->ocrainvoice->read)) {
	accessforbidden();
}

$langs->loadLangs(array("bills", "ocrainvoice@ocrainvoice"));

$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page = GETPOSTISSET('pageplusone') ? (GETPOST('pageplusone') - 1) : GETPOST("page", 'int');
$limit = GETPOST('limit', 'int') ? GETPOST('limit', 'int') : 25;
if (empty($page) || $page < 0) $page = 0;
$offset = $limit * $page;
if (!$sortfield) $sortfield = 'l.date_import';
if (!$sortorder) $sortorder = 'DESC';

/*
 * View
 */
llxHeader('', 'Historique imports OCR');

print load_fiche_titre('Historique des imports OCR AI', '<a href="' . dol_buildpath('/ocrainvoice/import.php', 1) . '" class="button">Nouvel import</a>', 'bill');

// Compter les enregistrements
$sql = "SELECT COUNT(*) as total FROM " . MAIN_DB_PREFIX . "ocrainvoice_log as l WHERE 1=1";
$resql = $db->query($sql);
$num = 0;
if ($resql) {
	$obj = $db->fetch_object($resql);
	$num = $obj->total;
}

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print_liste_field_titre("Date", $_SERVER["PHP_SELF"], "l.date_import", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Utilisateur", $_SERVER["PHP_SELF"], "l.fk_user", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Fichier", $_SERVER["PHP_SELF"], "l.filename", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Fournisseur", $_SERVER["PHP_SELF"], "l.supplier_name", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Réf. facture", $_SERVER["PHP_SELF"], "l.invoice_ref", "", "", "", $sortfield, $sortorder);
print_liste_field_titre("Montant TTC", $_SERVER["PHP_SELF"], "l.amount_total", "", "", 'class="right"', $sortfield, $sortorder);
print_liste_field_titre("Statut", $_SERVER["PHP_SELF"], "l.status", "", "", 'class="center"', $sortfield, $sortorder);
print_liste_field_titre("Facture", $_SERVER["PHP_SELF"], "", "", "", 'class="center"', $sortfield, $sortorder);
print '</tr>';

$sql = "SELECT l.rowid, l.date_import, l.fk_user, l.filename, l.supplier_name, l.invoice_ref,";
$sql .= " l.amount_total, l.fk_supplier, l.fk_invoice, l.status, l.message";
$sql .= " FROM " . MAIN_DB_PREFIX . "ocrainvoice_log as l";
$sql .= " WHERE 1=1";
$sql .= $db->order($sortfield, $sortorder);
$sql .= $db->plimit($limit + 1, $offset);

$resql = $db->query($sql);
if ($resql) {
	$i = 0;
	while ($obj = $db->fetch_object($resql)) {
		print '<tr class="oddeven">';

		// Date
		print '<td>' . dol_print_date($db->jdate($obj->date_import), 'dayhour') . '</td>';

		// Utilisateur
		$tmpuser = new User($db);
		$tmpuser->fetch($obj->fk_user);
		print '<td>' . $tmpuser->getNomUrl(1) . '</td>';

		// Fichier
		print '<td>' . dol_escape_htmltag(basename($obj->filename)) . '</td>';

		// Fournisseur
		print '<td>';
		if ($obj->fk_supplier > 0) {
			$s = new Societe($db);
			$s->fetch($obj->fk_supplier);
			print $s->getNomUrl(1);
		} else {
			print dol_escape_htmltag($obj->supplier_name);
		}
		print '</td>';

		// Réf facture
		print '<td>' . dol_escape_htmltag($obj->invoice_ref) . '</td>';

		// Montant
		print '<td class="right">' . price($obj->amount_total) . ' €</td>';

		// Statut
		print '<td class="center">';
		if ($obj->status == 0) {
			print '<span class="badge badge-status4">OK</span>';
		} elseif ($obj->status == 3) {
			print '<span class="badge badge-status1">Doublon</span>';
		} elseif ($obj->status == 7) {
			print '<span class="badge badge-status0" title="' . dol_escape_htmltag($obj->message) . '">Ignoré</span>';
		} elseif ($obj->status == 8) {
			// Vert quand l'avoir a été créé (lien dans la colonne facture), jaune pour les anciens « à saisir à la main »
			print '<span class="badge badge-status' . ($obj->fk_invoice > 0 ? '4' : '1') . '" title="' . dol_escape_htmltag($obj->message) . '">Avoir</span>';
		} else {
			print '<span class="badge badge-status8" title="' . dol_escape_htmltag($obj->message) . '">Erreur</span>';
		}
		print '</td>';

		// Lien facture
		print '<td class="center">';
		if ($obj->fk_invoice > 0) {
			$facfou = new FactureFournisseur($db);
			$facfou->fetch($obj->fk_invoice);
			print $facfou->getNomUrl(1);
		}
		print '</td>';

		print '</tr>';
		$i++;
	}

	if ($i == 0) {
		print '<tr class="oddeven"><td colspan="8" class="opacitymedium center">Aucun import enregistré</td></tr>';
	}
} else {
	dol_print_error($db);
}

print '</table>';

print_barre_liste('', $page, $_SERVER["PHP_SELF"], '', $sortfield, $sortorder, '', $num, $num, '', 0, '', '', $limit);

llxFooter();
$db->close();
