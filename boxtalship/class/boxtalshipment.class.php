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
 * Un affranchissement Boxtal lié à une expédition Dolibarr : enregistrement
 * en base (llx_boxtalship_order), construction des adresses et du colis depuis
 * l'expédition, rangement de l'étiquette avec les documents de l'expédition,
 * report du numéro de suivi, actualisation du suivi (bouton et tâche planifiée).
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
dol_include_once('/boxtalship/class/boxtalapi.class.php');

class BoxtalShipment extends CommonObject
{
	public $element = 'boxtalship_order';
	public $table_element = 'boxtalship_order';
	public $picto = 'fa-shipping-fast';

	public $id;
	public $entity;
	public $fk_expedition;
	public $expedition_ref;
	public $boxtal_order_id;
	public $shipment_id;
	public $offer_code;
	public $carrier_code;
	public $carrier_name;
	public $service_name;
	public $delivery_type;
	public $price_ht;
	public $price_ttc;
	public $currency = 'EUR';
	public $status = 'PENDING';
	public $label_type = 'PDF_A4';
	public $label_file;
	public $tracking_number;
	public $tracking_url;
	public $tracking_status;
	public $tracking_message;
	public $tracking_final = 0;
	public $tracking_date;
	public $pickup_point_code;
	public $pickup_point_label;
	public $insured = 0;
	public $insurance_price_ht;
	public $customs_reason;
	public $customs_articles;
	public $documents;
	public $sandbox = 0;
	public $date_creation;
	public $date_cancel;
	public $fk_user_creat;
	public $note;

	/** @var string Sortie de la tâche planifiée */
	public $output = '';

	/** Motifs d'envoi acceptés par Boxtal pour la déclaration douanière */
	public static $customsReasons = array('SALE', 'REPAIR', 'RETURN', 'GIFT', 'SAMPLE', 'DOCUMENTS', 'PERSONAL_USE', 'OTHER');

	/** Préfixe du fichier rangé avec l'expédition, par type de document Boxtal */
	public static $documentPrefix = array('LABEL' => 'Etiquette_Boxtal', 'PROFORMA' => 'Proforma_Boxtal', 'CN23' => 'CN23_Boxtal', 'VOUCHER' => 'Bon_depot_Boxtal');

	/** Correspondance transporteur Boxtal → code du dictionnaire des modes d'expédition Dolibarr */
	public static $carrierToShipmentMode = array(
		'POFR' => 'COLSUI', 'CHRP' => 'CHRONO', 'UPSE' => 'UPS', 'UPS' => 'UPS', 'GLS' => 'GLS',
		'DPD' => 'DPD', 'DPDF' => 'DPD', 'TNTE' => 'TNT', 'TNT' => 'TNT', 'DHLE' => 'DHL', 'DHL' => 'DHL', 'FEDX' => 'FEDEX',
	);

	public function __construct($db)
	{
		$this->db = $db;
	}

	// ── Persistance ────────────────────────────────────────────────────

	public function fetch($id)
	{
		$sql = "SELECT * FROM ".MAIN_DB_PREFIX.$this->table_element." WHERE rowid = ".((int) $id);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->setFromRow($obj);
		return 1;
	}

	/**
	 * Dernier affranchissement d'une expédition (non annulé si $activeOnly).
	 *
	 * @return int  1 trouvé, 0 aucun, -1 erreur
	 */
	public function fetchByExpedition($fk_expedition, $activeOnly = true)
	{
		global $conf;
		$sql = "SELECT * FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE fk_expedition = ".((int) $fk_expedition)." AND entity = ".((int) $conf->entity);
		if ($activeOnly) {
			$sql .= " AND status <> 'CANCELLED'";
		}
		$sql .= " ORDER BY rowid DESC";
		$sql .= " ".$this->db->plimit(1);
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->setFromRow($obj);
		return 1;
	}

	private function setFromRow($obj)
	{
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->fk_expedition = (int) $obj->fk_expedition;
		$this->expedition_ref = $obj->expedition_ref;
		$this->boxtal_order_id = $obj->boxtal_order_id;
		$this->shipment_id = $obj->shipment_id;
		$this->offer_code = $obj->offer_code;
		$this->carrier_code = $obj->carrier_code;
		$this->carrier_name = $obj->carrier_name;
		$this->service_name = $obj->service_name;
		$this->delivery_type = $obj->delivery_type;
		$this->price_ht = $obj->price_ht;
		$this->price_ttc = $obj->price_ttc;
		$this->currency = $obj->currency;
		$this->status = $obj->status;
		$this->label_type = $obj->label_type;
		$this->label_file = $obj->label_file;
		$this->tracking_number = $obj->tracking_number;
		$this->tracking_url = $obj->tracking_url;
		$this->tracking_status = $obj->tracking_status;
		$this->tracking_message = $obj->tracking_message;
		$this->tracking_final = (int) $obj->tracking_final;
		$this->tracking_date = $this->db->jdate($obj->tracking_date);
		$this->pickup_point_code = $obj->pickup_point_code;
		$this->pickup_point_label = $obj->pickup_point_label;
		$this->insured = (int) $obj->insured;
		$this->insurance_price_ht = $obj->insurance_price_ht;
		$this->customs_reason = $obj->customs_reason;
		$this->customs_articles = $obj->customs_articles;
		$this->documents = $obj->documents;
		$this->sandbox = (int) $obj->sandbox;
		$this->date_creation = $this->db->jdate($obj->date_creation);
		$this->date_cancel = $this->db->jdate($obj->date_cancel);
		$this->fk_user_creat = (int) $obj->fk_user_creat;
		$this->note = $obj->note;
	}

	public function create($user)
	{
		global $conf;
		$now = dol_now();
		$this->date_creation = $now;
		$this->fk_user_creat = (int) $user->id;
		$this->entity = (int) $conf->entity;

		$sql = "INSERT INTO ".MAIN_DB_PREFIX.$this->table_element." (entity, fk_expedition, expedition_ref, boxtal_order_id, shipment_id,";
		$sql .= " offer_code, carrier_code, carrier_name, service_name, delivery_type, price_ht, price_ttc, currency, status, label_type,";
		$sql .= " label_file, tracking_number, tracking_url, tracking_status, tracking_message, tracking_final, tracking_date,";
		$sql .= " pickup_point_code, pickup_point_label, insured, insurance_price_ht, customs_reason, customs_articles, documents,";
		$sql .= " sandbox, date_creation, fk_user_creat, note) VALUES (";
		$sql .= ((int) $this->entity).", ".((int) $this->fk_expedition).", ".$this->str($this->expedition_ref).", ".$this->str($this->boxtal_order_id).", ".$this->str($this->shipment_id).",";
		$sql .= " ".$this->str($this->offer_code).", ".$this->str($this->carrier_code).", ".$this->str($this->carrier_name).", ".$this->str($this->service_name).", ".$this->str($this->delivery_type).",";
		$sql .= " ".$this->num($this->price_ht).", ".$this->num($this->price_ttc).", ".$this->str($this->currency ?: 'EUR').", ".$this->str($this->status ?: 'PENDING').", ".$this->str($this->label_type ?: 'PDF_A4').",";
		$sql .= " ".$this->str($this->label_file).", ".$this->str($this->tracking_number).", ".$this->str($this->tracking_url).", ".$this->str($this->tracking_status).", ".$this->str($this->tracking_message).", ".((int) $this->tracking_final).", ".($this->tracking_date ? "'".$this->db->idate($this->tracking_date)."'" : 'NULL').",";
		$sql .= " ".$this->str($this->pickup_point_code).", ".$this->str($this->pickup_point_label).", ".((int) $this->insured).", ".$this->num($this->insurance_price_ht).", ".$this->str($this->customs_reason).", ".$this->str($this->customs_articles).", ".$this->str($this->documents).",";
		$sql .= " ".((int) $this->sandbox).", '".$this->db->idate($now)."', ".((int) $user->id).", ".$this->str($this->note).")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		$this->id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX.$this->table_element);
		return $this->id;
	}

	public function update($user = null, $notrigger = 0)
	{
		$sql = "UPDATE ".MAIN_DB_PREFIX.$this->table_element." SET";
		$sql .= " shipment_id = ".$this->str($this->shipment_id);
		$sql .= ", price_ht = ".$this->num($this->price_ht);
		$sql .= ", price_ttc = ".$this->num($this->price_ttc);
		$sql .= ", status = ".$this->str($this->status ?: 'PENDING');
		$sql .= ", label_file = ".$this->str($this->label_file);
		$sql .= ", documents = ".$this->str($this->documents);
		$sql .= ", insured = ".((int) $this->insured);
		$sql .= ", insurance_price_ht = ".$this->num($this->insurance_price_ht);
		$sql .= ", tracking_number = ".$this->str($this->tracking_number);
		$sql .= ", tracking_url = ".$this->str($this->tracking_url);
		$sql .= ", tracking_status = ".$this->str($this->tracking_status);
		$sql .= ", tracking_message = ".$this->str($this->tracking_message);
		$sql .= ", tracking_final = ".((int) $this->tracking_final);
		$sql .= ", tracking_date = ".($this->tracking_date ? "'".$this->db->idate($this->tracking_date)."'" : 'NULL');
		$sql .= ", date_cancel = ".($this->date_cancel ? "'".$this->db->idate($this->date_cancel)."'" : 'NULL');
		$sql .= ", note = ".$this->str($this->note);
		$sql .= " WHERE rowid = ".((int) $this->id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			dol_syslog(__METHOD__.' '.$this->error, LOG_ERR);
			return -1;
		}
		return 1;
	}

	private function str($v)
	{
		return ($v === null || $v === '') ? 'NULL' : "'".$this->db->escape((string) $v)."'";
	}

	private function num($v)
	{
		return ($v === null || $v === '') ? 'NULL' : (string) (float) $v;
	}

	public function isActive()
	{
		return $this->status !== 'CANCELLED';
	}

	/** Documents Boxtal rangés avec l'expédition : [{type, file}] */
	public function getDocuments()
	{
		$d = json_decode((string) $this->documents, true);
		return is_array($d) ? array_values(array_filter($d, 'is_array')) : array();
	}

	/** Articles de la déclaration douanière enregistrée : [{description, quantity, unit_value, unit_weight, hs_code, origin}] */
	public function getCustomsArticles()
	{
		$a = json_decode((string) $this->customs_articles, true);
		return is_array($a) ? $a : array();
	}

	/**
	 * Des documents peuvent encore arriver : étiquette absente, ou envoi hors UE
	 * dont la pro forma (tous transporteurs) ou le CN23 (La Poste seulement, et
	 * jamais en bac à sable) ne sont pas encore rangés. Les URL signées des
	 * documents expirent après 7 jours : on cesse d'insister au-delà.
	 */
	public function documentsPending()
	{
		if (!$this->isActive()) {
			return false;
		}
		if (empty($this->label_file)) {
			return true;
		}
		if (empty($this->customs_reason) || $this->tracking_final) {
			return false;
		}
		$have = array();
		foreach ($this->getDocuments() as $d) {
			$have[$d['type']] = true;
		}
		$wantCn23 = !$this->sandbox && $this->carrier_code === 'POFR';
		return (empty($have['PROFORMA']) || ($wantCn23 && empty($have['CN23']))) && $this->date_creation > dol_now() - 7 * 86400;
	}

	/** Le colis a été remis au transporteur (statut de suivi après « annoncé ») */
	public function isHandedOver()
	{
		// Le suivi d'un essai en bac à sable est simulé : le colis n'est jamais remis, l'essai reste annulable
		return !$this->sandbox && !empty($this->tracking_status) && $this->tracking_status !== 'ANNOUNCED';
	}

	// ── Conversions ────────────────────────────────────────────────────

	/** Unités de poids Dolibarr (0 = kg, -3 = g, 3 = t, 98 = oz, 99 = lb) → kg */
	public static function weightToKg($value, $units)
	{
		$value = (float) $value;
		switch ((int) $units) {
			case -6: return $value / 1000000;
			case -3: return $value / 1000;
			case 3: return $value * 1000;
			case 98: return $value * 0.0283495;
			case 99: return $value * 0.453592;
			default: return $value;
		}
	}

	/** Unités de taille Dolibarr (0 = m, -1 = dm, -2 = cm, -3 = mm, 98 = ft, 99 = in) → cm */
	public static function sizeToCm($value, $units)
	{
		$value = (float) $value;
		switch ((int) $units) {
			case 0: return $value * 100;
			case -1: return $value * 10;
			case -2: return $value;
			case -3: return $value / 10;
			case 98: return $value * 30.48;
			case 99: return $value * 2.54;
			default: return $value;
		}
	}

	/** Téléphone au format international (06… → +336…) */
	public static function normalizePhone($phone, $country = 'FR')
	{
		$p = preg_replace('/[^0-9+]/', '', (string) $phone);
		if ($p === '') {
			return '';
		}
		if (strpos($p, '00') === 0) {
			$p = '+'.substr($p, 2);
		}
		if ($p[0] !== '+' && strtoupper($country) === 'FR' && strlen($p) === 10 && $p[0] === '0') {
			$p = '+33'.substr($p, 1);
		}
		return $p;
	}

	// ── Pré-remplissage depuis l'expédition ────────────────────────────

	/**
	 * Expéditeur : constantes du module, complétées par la fiche société.
	 */
	public static function senderDefaults()
	{
		global $mysoc;
		$street = trim(getDolGlobalString('BOXTALSHIP_FROM_STREET'));
		$from = array(
			'firstname' => trim(getDolGlobalString('BOXTALSHIP_FROM_FIRSTNAME')),
			'lastname' => trim(getDolGlobalString('BOXTALSHIP_FROM_LASTNAME')),
			'company' => trim(getDolGlobalString('BOXTALSHIP_FROM_COMPANY')) ?: (string) $mysoc->name,
			'email' => trim(getDolGlobalString('BOXTALSHIP_FROM_EMAIL')) ?: (string) $mysoc->email,
			'phone' => trim(getDolGlobalString('BOXTALSHIP_FROM_PHONE')) ?: (string) $mysoc->phone,
			'street' => $street !== '' ? $street : trim(preg_replace('/\s+/', ' ', (string) $mysoc->address)),
			'number' => trim(getDolGlobalString('BOXTALSHIP_FROM_NUMBER')),
			'zip' => trim(getDolGlobalString('BOXTALSHIP_FROM_ZIP')) ?: (string) $mysoc->zip,
			'town' => trim(getDolGlobalString('BOXTALSHIP_FROM_TOWN')) ?: (string) $mysoc->town,
			'country' => strtoupper(trim(getDolGlobalString('BOXTALSHIP_FROM_COUNTRY', 'FR'))) ?: (strtoupper((string) $mysoc->country_code) ?: 'FR'),
			'type' => 'BUSINESS',
		);
		$from['phone'] = self::normalizePhone($from['phone'], $from['country']);
		return $from;
	}

	/**
	 * Destinataire : contact de livraison de l'expédition, sinon le tiers.
	 *
	 * @param Expedition $exp  Expédition chargée (fetch + fetch_thirdparty)
	 */
	public static function recipientFromExpedition($exp)
	{
		$to = array('firstname' => '', 'lastname' => '', 'company' => '', 'email' => '', 'phone' => '', 'street' => '', 'number' => '', 'zip' => '', 'town' => '', 'state' => '', 'country' => 'FR', 'type' => 'RESIDENTIAL');
		$soc = $exp->thirdparty;
		$isPrivate = $soc && (int) $soc->typent_id > 0 && $soc->typent_code === 'TE_PRIVATE';

		$contact = null;
		$ids = $exp->getIdContact('external', 'SHIPPING');
		if (is_array($ids) && !empty($ids)) {
			require_once DOL_DOCUMENT_ROOT.'/contact/class/contact.class.php';
			$contact = new Contact($exp->db);
			if ($contact->fetch($ids[0]) <= 0) {
				$contact = null;
			}
		}

		if ($contact) {
			$to['firstname'] = (string) $contact->firstname;
			$to['lastname'] = (string) $contact->lastname;
			$to['email'] = (string) $contact->email;
			$to['phone'] = (string) ($contact->phone_mobile ?: ($contact->phone_pro ?: $contact->phone_perso));
			$to['street'] = trim(preg_replace('/\s+/', ' ', (string) $contact->address));
			$to['zip'] = (string) $contact->zip;
			$to['town'] = (string) $contact->town;
			$to['country'] = strtoupper((string) $contact->country_code) ?: 'FR';
			$to['state'] = self::stateCode($contact, $to['country']);
			if ($soc && !$isPrivate) {
				$to['company'] = (string) $soc->name;
				$to['type'] = 'BUSINESS';
			}
			if ($to['street'] === '' && $soc) {
				$to['street'] = trim(preg_replace('/\s+/', ' ', (string) $soc->address));
				$to['zip'] = (string) $soc->zip;
				$to['town'] = (string) $soc->town;
				$to['country'] = strtoupper((string) $soc->country_code) ?: 'FR';
				$to['state'] = self::stateCode($soc, $to['country']);
			}
		} elseif ($soc) {
			$to['email'] = (string) $soc->email;
			$to['phone'] = (string) ($soc->phone_mobile ?: $soc->phone);
			$to['street'] = trim(preg_replace('/\s+/', ' ', (string) $soc->address));
			$to['zip'] = (string) $soc->zip;
			$to['town'] = (string) $soc->town;
			$to['country'] = strtoupper((string) $soc->country_code) ?: 'FR';
			$to['state'] = self::stateCode($soc, $to['country']);
			$name = trim((string) $soc->name);
			if ($isPrivate || !$soc->typent_id) {
				// Particulier (ou type inconnu) : « Prénom Nom »
				$parts = preg_split('/\s+/', $name, 2);
				$to['firstname'] = $parts[0];
				$to['lastname'] = isset($parts[1]) ? $parts[1] : '';
				if ($to['lastname'] === '') {
					$to['lastname'] = $to['firstname'];
				}
			}
			if (!$isPrivate) {
				$to['company'] = $name;
				$to['type'] = $soc->typent_id ? 'BUSINESS' : 'RESIDENTIAL';
			}
		}
		$to['phone'] = self::normalizePhone($to['phone'], $to['country']);
		return $to;
	}

	/**
	 * Code d'état (États-Unis, Canada…) : seuls ces pays l'exigent chez les
	 * transporteurs ; ailleurs le département ou la province n'est pas transmis.
	 */
	public static function stateCode($obj, $country)
	{
		if (!in_array($country, array('US', 'CA', 'AU', 'MX', 'BR', 'IN'), true)) {
			return '';
		}
		$code = isset($obj->state_code) ? strtoupper(trim((string) $obj->state_code)) : '';
		return preg_match('/^[A-Z0-9]{1,3}$/', $code) ? $code : '';
	}

	/**
	 * Déclaration douanière nécessaire ? Vrai dès que la destination est hors du
	 * territoire douanier de l'UE selon le dictionnaire des pays Dolibarr (drapeau
	 * « UE » : la Suisse, le Royaume-Uni, la Norvège, les DOM… en sont exclus).
	 */
	public static function customsRequired($countryCode)
	{
		require_once DOL_DOCUMENT_ROOT.'/core/lib/company.lib.php';
		$countryCode = strtoupper(trim((string) $countryCode));
		if ($countryCode === '') {
			return false;
		}
		return !in_array($countryCode, getCountriesInEEC(), true);
	}

	/**
	 * Articles de la déclaration douanière, depuis les lignes de l'expédition
	 * (produits seulement, pas les services) : désignation (libellé anglais du
	 * produit s'il existe), quantité expédiée, valeur unitaire HT remise déduite,
	 * poids unitaire en kg, nomenclature douanière (code SH) et pays d'origine de
	 * la fiche produit (sinon le pays de l'expéditeur).
	 *
	 * @param Expedition $exp            Expédition chargée (fetch)
	 * @param string     $defaultOrigin  Code pays d'origine par défaut
	 * @return array  [{description, quantity, unit_value, unit_weight, hs_code, origin}]
	 */
	public static function customsArticlesFromExpedition($exp, $defaultOrigin = 'FR')
	{
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		if (empty($exp->lines)) {
			$exp->fetch_lines();
		}
		$articles = array();
		foreach ((array) $exp->lines as $line) {
			$qty = (float) (isset($line->qty_shipped) ? $line->qty_shipped : $line->qty);
			if ($qty <= 0) {
				continue;
			}
			$isService = (isset($line->product_type) && (int) $line->product_type == 1) || (isset($line->fk_product_type) && (int) $line->fk_product_type == 1);
			if ($isService) {
				continue;
			}
			$desc = '';
			$hs = '';
			$origin = strtoupper($defaultOrigin) ?: 'FR';
			$weight = 0.0;
			if (!empty($line->fk_product)) {
				$prod = new Product($exp->db);
				if ($prod->fetch($line->fk_product) > 0) {
					$hs = preg_replace('/[^0-9]/', '', (string) $prod->customcode);
					if (!empty($prod->country_code)) {
						$origin = strtoupper($prod->country_code);
					}
					if ((float) $prod->weight > 0) {
						$weight = round(self::weightToKg($prod->weight, $prod->weight_units), 3);
					}
					$desc = (string) $prod->label;
					if (getDolGlobalInt('MAIN_MULTILANGS')) {
						$prod->getMultiLangs();
						if (!empty($prod->multilangs['en_US']['label'])) {
							$desc = $prod->multilangs['en_US']['label'];
						}
					}
				}
			}
			if ($desc === '') {
				$desc = !empty($line->product_label) ? $line->product_label : dol_string_nohtmltag((string) $line->description);
			}
			$unit = 0.0;
			if (isset($line->subprice) && (float) $line->subprice > 0) {
				$unit = (float) $line->subprice * (1 - (float) (isset($line->remise_percent) ? $line->remise_percent : 0) / 100);
			} elseif (!empty($line->total_ht)) {
				$unit = (float) $line->total_ht / $qty;
			}
			$articles[] = array(
				'description' => dol_trunc(trim(preg_replace('/\s+/', ' ', $desc)), 60, 'right', 'UTF-8', 1),
				'quantity' => $qty,
				'unit_value' => round($unit, 2),
				'unit_weight' => $weight,
				'hs_code' => $hs,
				'origin' => $origin,
			);
		}
		return $articles;
	}

	/**
	 * Colis : poids et dimensions de l'expédition, sinon les valeurs par défaut ;
	 * valeur = total TTC de la commande d'origine.
	 */
	public static function parcelFromExpedition($exp)
	{
		$parcel = array(
			'weight' => (float) getDolGlobalString('BOXTALSHIP_DEFAULT_WEIGHT', '0.5'),
			'length' => (float) getDolGlobalString('BOXTALSHIP_DEFAULT_LENGTH', '25'),
			'width' => (float) getDolGlobalString('BOXTALSHIP_DEFAULT_WIDTH', '15'),
			'height' => (float) getDolGlobalString('BOXTALSHIP_DEFAULT_HEIGHT', '10'),
			'value' => 0.0,
			'content_desc' => getDolGlobalString('BOXTALSHIP_CONTENT_DESC', 'Matériel électronique'),
		);
		if (!empty($exp->trueWeight) && (float) $exp->trueWeight > 0) {
			$parcel['weight'] = round(self::weightToKg($exp->trueWeight, $exp->weight_units), 3);
		}
		if (!empty($exp->trueDepth) && (float) $exp->trueDepth > 0) {
			$parcel['length'] = round(self::sizeToCm($exp->trueDepth, $exp->size_units));
		}
		if (!empty($exp->trueWidth) && (float) $exp->trueWidth > 0) {
			$parcel['width'] = round(self::sizeToCm($exp->trueWidth, $exp->size_units));
		}
		if (!empty($exp->trueHeight) && (float) $exp->trueHeight > 0) {
			$parcel['height'] = round(self::sizeToCm($exp->trueHeight, $exp->size_units));
		}
		if (!empty($exp->origin_id) && method_exists($exp, 'fetch_origin')) {
			$exp->fetch_origin();
			$origin = !empty($exp->origin_object) ? $exp->origin_object : (!empty($exp->commande) ? $exp->commande : null);
			if ($origin && !empty($origin->total_ttc)) {
				$parcel['value'] = round((float) $origin->total_ttc, 2);
			}
		}
		return $parcel;
	}

	// ── Documents et expédition ────────────────────────────────────────

	/** Répertoire des documents de l'expédition (celui listé sur sa fiche) */
	public static function labelDir($expeditionRef)
	{
		global $conf;
		return $conf->expedition->dir_output.'/sending/'.dol_sanitizeFileName($expeditionRef);
	}

	/**
	 * Télécharge les documents Boxtal pas encore rangés (étiquette, facture pro
	 * forma, CN23, bon de dépôt) dans le répertoire des documents de l'expédition.
	 *
	 * @return int  1 étiquette rangée, 0 étiquette pas encore disponible, -1 erreur
	 */
	public function fetchLabel(BoxtalApi $api)
	{
		$docs = $api->shippingDocuments($this->boxtal_order_id);
		if ($docs === false) {
			$this->error = $api->error;
			return -1;
		}
		$saved = $this->getDocuments();
		$have = array();
		foreach ($saved as $d) {
			$have[$d['type']] = true;
		}
		$dir = self::labelDir($this->expedition_ref);
		$new = 0;
		foreach ($docs as $d) {
			$type = strtoupper((string) $d['type']);
			if ($type === '' || $d['url'] === '' || !empty($have[$type])) {
				continue;
			}
			$content = $api->downloadDocument($d['url']);
			if ($content === false) {
				$this->error = $api->error;
				return -1;
			}
			if (!is_dir($dir)) {
				dol_mkdir($dir);
			}
			$ext = strpos($content, '%PDF') === 0 || stripos((string) $d['format'], 'pdf') !== false ? 'pdf' : (strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $d['format'])) ?: 'bin');
			$prefix = isset(self::$documentPrefix[$type]) ? self::$documentPrefix[$type] : 'Document_Boxtal_'.preg_replace('/[^A-Z0-9]/', '', $type);
			$file = $prefix.'_'.dol_sanitizeFileName($this->expedition_ref).'_'.preg_replace('/[^A-Za-z0-9_-]/', '', $this->boxtal_order_id).'.'.$ext;
			if (file_put_contents($dir.'/'.$file, $content) === false) {
				$this->error = 'Écriture impossible : '.$dir.'/'.$file;
				return -1;
			}
			dolChmod($dir.'/'.$file);
			$saved[] = array('type' => $type, 'file' => $file);
			$have[$type] = true;
			if ($type === 'LABEL') {
				$this->label_file = $file;
			}
			$new++;
		}
		if ($new > 0) {
			$this->documents = json_encode($saved);
			if ($this->update() < 0) {
				return -1;
			}
		}
		return empty($this->label_file) ? 0 : 1;
	}

	/**
	 * Relit le suivi Boxtal, met à jour l'enregistrement et l'expédition.
	 *
	 * @return int  1 mis à jour, 0 pas de suivi encore, -1 erreur
	 */
	public function refreshTracking(BoxtalApi $api, $user)
	{
		$tracks = $api->tracking($this->boxtal_order_id);
		if ($tracks === false) {
			$this->error = $api->error;
			return -1;
		}
		$order = $api->getShippingOrder($this->boxtal_order_id);
		if (is_array($order) && !empty($order['status'])) {
			$this->status = (string) $order['status'];
			if (isset($order['deliveryPriceExclTax']['value'])) {
				$this->price_ht = (float) $order['deliveryPriceExclTax']['value'];
			}
			if (isset($order['insurancePriceExclTax']['value'])) {
				$this->insurance_price_ht = (float) $order['insurancePriceExclTax']['value'];
			}
			if (!empty($order['shipmentId'])) {
				$this->shipment_id = (string) $order['shipmentId'];
			}
		}
		if (empty($tracks)) {
			$this->update();
			return 0;
		}
		$t = $tracks[0];
		$this->tracking_status = (string) ($t['status'] ?? '');
		$this->tracking_message = dol_trunc((string) ($t['message'] ?? ''), 250, 'right', 'UTF-8', 1);
		$this->tracking_final = !empty($t['isFinal']) ? 1 : 0;
		if (!empty($t['trackingDateTime'])) {
			$ts = strtotime((string) $t['trackingDateTime']);
			$this->tracking_date = $ts ? $ts : null;
		}
		if (!empty($t['trackingNumber'])) {
			$this->tracking_number = (string) $t['trackingNumber'];
		}
		if (!empty($t['packageTrackingUrl'])) {
			$this->tracking_url = (string) $t['packageTrackingUrl'];
		}
		if ($this->update() < 0) {
			return -1;
		}
		$this->applyToExpedition($user);
		return 1;
	}

	/**
	 * Reporte le numéro de suivi et le mode d'expédition sur l'expédition Dolibarr.
	 */
	public function applyToExpedition($user)
	{
		require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
		$exp = new Expedition($this->db);
		if ($exp->fetch($this->fk_expedition) <= 0) {
			return 0;
		}
		if (!empty($this->tracking_number) && $exp->tracking_number !== $this->tracking_number) {
			$exp->setValueFrom('tracking_number', $this->tracking_number, '', null, 'text', '', $user);
		}
		$code = isset(self::$carrierToShipmentMode[$this->carrier_code]) ? self::$carrierToShipmentMode[$this->carrier_code] : '';
		if ($code !== '' && empty($exp->shipping_method_id)) {
			$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."c_shipment_mode WHERE code = '".$this->db->escape($code)."' AND entity IN (".getEntity('c_shipment_mode').")";
			$resql = $this->db->query($sql);
			if ($resql && ($obj = $this->db->fetch_object($resql))) {
				$exp->setValueFrom('fk_shipping_method', (int) $obj->rowid, '', null, 'int', '', $user);
			}
		}
		return 1;
	}

	/** Efface le numéro de suivi de l'expédition s'il est celui de cet affranchissement */
	public function clearExpeditionTracking($user)
	{
		require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
		$exp = new Expedition($this->db);
		if ($exp->fetch($this->fk_expedition) > 0 && !empty($this->tracking_number) && $exp->tracking_number === $this->tracking_number) {
			$exp->setValueFrom('tracking_number', '', '', null, 'text', '', $user);
		}
	}

	/**
	 * Annule la commande de transport chez Boxtal (remboursée par avoir).
	 *
	 * @return int  1 annulée, -1 erreur
	 */
	public function cancel(BoxtalApi $api, $user)
	{
		if (!$this->sandbox && $api->isSandbox()) {
			$this->error = 'Affranchissement de production : décocher « Bac à sable » et remettre les clés de production pour l\'annuler';
			return -1;
		}
		// Un essai en bac à sable n'existe pas pour le serveur de production : rien n'est facturé,
		// on le retire seulement d'ici pour pouvoir affranchir pour de vrai
		if (!($this->sandbox && !$api->isSandbox())) {
			$res = $api->cancelShippingOrder($this->boxtal_order_id);
			if ($res === false) {
				$this->error = $api->error;
				return -1;
			}
		}
		$this->status = 'CANCELLED';
		$this->date_cancel = dol_now();
		// L'étiquette et les documents douaniers ne doivent plus servir : on les retire des documents de l'expédition
		$files = array();
		foreach ($this->getDocuments() as $d) {
			$files[] = $d['file'];
		}
		if (!empty($this->label_file)) {
			$files[] = $this->label_file;
		}
		foreach (array_unique($files) as $file) {
			$path = self::labelDir($this->expedition_ref).'/'.$file;
			if (is_file($path)) {
				dol_delete_file($path);
			}
		}
		$this->label_file = null;
		$this->documents = null;
		if ($this->update() < 0) {
			return -1;
		}
		$this->clearExpeditionTracking($user);
		return 1;
	}

	// ── Tâche planifiée ────────────────────────────────────────────────

	/**
	 * Actualise le suivi de tous les affranchissements non terminés (appelée par le cron Dolibarr).
	 *
	 * @return int  0 OK, -1 erreur
	 */
	public function cronRefreshTracking()
	{
		global $user, $conf;
		$this->output = '';
		$this->error = '';
		if (!isModEnabled('boxtalship')) {
			$this->output = 'Module désactivé';
			return 0;
		}
		$api = new BoxtalApi($this->db);
		if (!$api->isConfigured()) {
			$this->output = 'Clés Boxtal non configurées';
			return 0;
		}
		$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX.$this->table_element;
		$sql .= " WHERE status <> 'CANCELLED' AND tracking_final = 0 AND entity = ".((int) $conf->entity);
		$sql .= " AND sandbox = ".($api->isSandbox() ? 1 : 0);
		$sql .= " AND date_creation > '".$this->db->idate(dol_now() - 120 * 86400)."'";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$n = 0;
		$updated = 0;
		$errors = 0;
		while ($obj = $this->db->fetch_object($resql)) {
			$rec = new BoxtalShipment($this->db);
			if ($rec->fetch($obj->rowid) <= 0) {
				continue;
			}
			$n++;
			$r = $rec->refreshTracking($api, $user);
			if ($r > 0) {
				$updated++;
			} elseif ($r < 0) {
				$errors++;
				dol_syslog(__METHOD__.' '.$rec->boxtal_order_id.' : '.$rec->error, LOG_WARNING);
			}
			if ($rec->documentsPending()) {
				$rec->fetchLabel($api);
			}
		}
		$this->output = $n.' affranchissement(s) examiné(s), '.$updated.' suivi(s) mis à jour, '.$errors.' erreur(s)';
		return $errors > 0 && $updated === 0 ? -1 : 0;
	}
}
