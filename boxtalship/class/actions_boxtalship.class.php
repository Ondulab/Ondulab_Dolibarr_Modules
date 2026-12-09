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
 * Hooks de la fiche expédition : boutons d'action (affranchir, étiquette,
 * suivi, annuler) et bloc d'état de l'affranchissement Boxtal.
 */

class ActionsBoxtalShip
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

	private function isExpeditionCard($parameters, $object)
	{
		$contexts = explode(':', $parameters['context']);
		return in_array('expeditioncard', $contexts) && is_object($object) && !empty($object->id) && $object->element === 'shipping';
	}

	/**
	 * Boutons d'action de la fiche expédition
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		if (!$this->isExpeditionCard($parameters, $object) || !isModEnabled('boxtalship') || !$user->hasRight('boxtalship', 'read')) {
			return 0;
		}
		$langs->load('boxtalship@boxtalship');
		dol_include_once('/boxtalship/class/boxtalshipment.class.php');

		$canShip = $user->hasRight('boxtalship', 'ship');
		$rec = new BoxtalShipment($this->db);
		$has = $rec->fetchByExpedition($object->id) > 0;
		$base = dol_buildpath('/boxtalship/label.php', 1).'?id='.((int) $object->id);
		$out = '';

		if (!$has) {
			$status = isset($object->status) ? (int) $object->status : (int) $object->statut;
			if ($status == Expedition::STATUS_DRAFT) {
				$out .= dolGetButtonAction($langs->trans('BoxtalShipDraftFirst'), $langs->trans('BoxtalShipWith'), 'default', '#', '', false);
			} elseif ($status == Expedition::STATUS_VALIDATED || $status == Expedition::STATUS_SHIPMENT_IN_PROGRESS) {
				$out .= dolGetButtonAction('', $langs->trans('BoxtalShipWith'), 'default', $base, '', $canShip);
			}
		} else {
			if (!empty($rec->label_file)) {
				$url = DOL_URL_ROOT.'/document.php?modulepart=expedition&file='.urlencode('sending/'.dol_sanitizeFileName($object->ref).'/'.$rec->label_file);
				$out .= dolGetButtonAction('', img_picto('', 'pdf', 'class="pictofixedwidth"').$langs->trans('BoxtalLabel'), 'default', $url, '', true, array('attr' => array('target' => '_blank')));
			} elseif ($rec->isActive()) {
				$out .= dolGetButtonAction('', $langs->trans('BoxtalFetchLabel'), 'default', $base.'&action=fetchlabel&token='.newToken(), '', $canShip);
			}
			if ($rec->isActive()) {
				$out .= dolGetButtonAction('', $langs->trans('BoxtalRefreshTracking'), 'default', $base.'&action=refresh&token='.newToken(), '', $canShip);
				if (!$rec->isHandedOver()) {
					$out .= dolGetButtonAction('', $langs->trans('BoxtalCancel'), 'delete', $base.'&action=cancel&token='.newToken(), '', $canShip);
				}
			}
		}
		// Les fiches n'impriment pas resPrint pour addMoreActionsButtons : le hook imprime lui-même
		print $out;
		return 0;
	}

	/**
	 * Bloc « Affranchissement Boxtal » dans le tableau des champs de la fiche expédition
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		// La fiche appelle ce hook deux fois (gabarit des champs extra à gauche, puis la fiche elle-même à droite)
		// avec les mêmes paramètres : on n'affiche le bloc qu'une fois par requête.
		static $printed = false;
		if ($printed) {
			return 0;
		}
		if ($action === 'create' || !$this->isExpeditionCard($parameters, $object) || !isModEnabled('boxtalship') || !$user->hasRight('boxtalship', 'read')) {
			return 0;
		}
		$langs->load('boxtalship@boxtalship');
		dol_include_once('/boxtalship/class/boxtalshipment.class.php');
		dol_include_once('/boxtalship/lib/boxtalship.lib.php');

		$rec = new BoxtalShipment($this->db);
		if ($rec->fetchByExpedition($object->id, false) <= 0) {
			return 0;
		}

		$out = '<tr><td class="titlefield">'.$langs->trans('BoxtalShip').'</td><td>';
		$out .= boxtalshipStatusBadge($rec->status).' ';
		if ($rec->sandbox) {
			$out .= '<span class="badge badge-status badge-status1" title="'.dol_escape_htmltag($langs->trans('BoxtalSandboxWarning')).'">'.$langs->trans('BoxtalSandboxMode').'</span> ';
		}
		$out .= dol_escape_htmltag(trim($rec->carrier_name.' — '.$rec->service_name, ' —'));
		if ($rec->price_ttc !== null && $rec->price_ttc !== '') {
			$out .= ' · '.price($rec->price_ttc, 0, $langs, 1, -1, -1, $rec->currency ?: 'EUR').' TTC';
		} elseif ($rec->price_ht !== null && $rec->price_ht !== '') {
			$out .= ' · '.price($rec->price_ht, 0, $langs, 1, -1, -1, $rec->currency ?: 'EUR').' HT';
		}
		$out .= '<br><span class="opacitymedium">'.$langs->trans('BoxtalOrder').' '.dol_escape_htmltag($rec->boxtal_order_id).'</span>';
		if (!empty($rec->insured)) {
			$out .= '<br>'.$langs->trans('BoxtalInsurance').' : '.$langs->trans('BoxtalInsured').($rec->insurance_price_ht !== null && $rec->insurance_price_ht !== '' ? ' · '.price($rec->insurance_price_ht, 0, $langs, 1, -1, -1, $rec->currency ?: 'EUR').' HT' : '');
		}
		if (!empty($rec->customs_reason)) {
			$out .= '<br>'.$langs->trans('BoxtalCustomsDeclared', $langs->trans('BoxtalCustomsReason'.$rec->customs_reason), count($rec->getCustomsArticles()));
		}
		if (!empty($rec->pickup_point_label)) {
			$out .= '<br>'.$langs->trans('BoxtalPickupPoint').' : '.dol_escape_htmltag($rec->pickup_point_label);
		}
		$out .= '<br>'.$langs->trans('BoxtalTracking').' : '.boxtalshipTrackingBadge($rec->tracking_status);
		if (!empty($rec->tracking_message)) {
			$out .= ' <span class="opacitymedium">'.dol_escape_htmltag($rec->tracking_message).'</span>';
		}
		if (!empty($rec->tracking_date)) {
			$out .= ' <span class="opacitymedium">('.dol_print_date($rec->tracking_date, 'dayhour').')</span>';
		}
		if (!empty($rec->tracking_url)) {
			$out .= ' <a href="'.dol_escape_htmltag($rec->tracking_url).'" target="_blank" rel="noopener">'.$langs->trans('BoxtalTrackingLink').'</a>';
		}
		$docs = $rec->getDocuments();
		if (empty($docs) && !empty($rec->label_file)) {
			$docs = array(array('type' => 'LABEL', 'file' => $rec->label_file));
		}
		foreach ($docs as $d) {
			$url = DOL_URL_ROOT.'/document.php?modulepart=expedition&file='.urlencode('sending/'.dol_sanitizeFileName($object->ref).'/'.$d['file']);
			$typeLabel = $langs->trans('BoxtalDoc'.$d['type']);
			$out .= '<br>'.img_picto('', 'pdf', 'class="pictofixedwidth"').($typeLabel !== 'BoxtalDoc'.$d['type'] ? $typeLabel.' : ' : '').'<a href="'.$url.'" target="_blank">'.dol_escape_htmltag($d['file']).'</a>';
		}
		if ($rec->documentsPending() && !empty($rec->label_file)) {
			$out .= '<br><span class="opacitymedium">'.$langs->trans('BoxtalCustomsDocsLater').'</span>';
		}
		$out .= '</td></tr>';

		$this->resprints = $out;
		$printed = true;
		return 0;
	}
}
