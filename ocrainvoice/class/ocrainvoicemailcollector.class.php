<?php
/* Copyright (C) 2024-2026 Ondulab
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * \file    class/ocrainvoicemailcollector.class.php
 * \ingroup ocrainvoice
 * \brief   Relève IMAP de la boîte des factures (gestion@) : chaque PDF d'un
 *          expéditeur autorisé devient une facture fournisseur (ou un avoir) en brouillon.
 *
 * Appelée par la tâche planifiée du module (méthode collect). Les mails déjà vus
 * sont repérés par leur UID IMAP (constante OCRAINVOICE_IMAP_LAST_UID), pas par
 * le drapeau « lu » : ouvrir la boîte dans un webmail ne bloque pas la relève.
 */

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
dol_include_once('/ocrainvoice/lib/ocrainvoice.lib.php');

class OcrAiInvoiceMailCollector
{
	/** Domaines acceptés par défaut (mêmes que le filtre Gmail gmail_filtre_factures.xml) */
	const DEFAULT_SENDERS = 'stripe.com,wiwit.be,sncf-connect.com,dhl.com,dhl.fr,fedex.com,jlcpcb.com,helloprint.fr,weezevent.com,transavia.com,ovh.com,ovhcloud.com,boxtal.com,gandi.net,ifixit.com,thomann.de,reichelt.de,scotertape.com,mjcable.com,whec8.cn';

	/** @var DoliDB */
	public $db;
	/** @var string Compte rendu lu par la tâche planifiée */
	public $output = '';
	/** @var array Une ligne par mail : ['uid', 'from', 'subject', 'result'] (affichée par la page de réglages) */
	public $report = array();
	/** @var string */
	public $error = '';
	/** @var string[] Lu par la tâche planifiée en cas d'échec */
	public $errors = array();
	/** @var array Ce qui demande une action, repris dans le mail récapitulatif :
	 *              ['kind' => draft|credit_note|error, 'supplier', 'ref', 'amount', 'currency', 'invoiceid', 'file', 'message']
	 *              (draft = facture en brouillon, credit_note = avoir en brouillon) */
	public $notifications = array();

	/**
	 * @param DoliDB $db
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Point d'entrée de la tâche planifiée.
	 *
	 * @param  int $dryrun  1 = lister seulement (ni OCR, ni facture, UID non avancé)
	 * @return int          0 si OK, -1 sinon (convention des tâches planifiées)
	 */
	public function collect($dryrun = 0)
	{
		global $conf;

		$host = (getDolGlobalString('OCRAINVOICE_IMAP_HOST') ?: 'ssl0.ovh.net');
		$login = getDolGlobalString('OCRAINVOICE_IMAP_LOGIN') ?: 'gestion@ondulab.com';
		$password = getDolGlobalString('OCRAINVOICE_IMAP_PASSWORD');	// déjà déchiffrée au chargement de la conf
		if (empty($login) || empty($password)) {
			$this->error = "Boîte IMAP non configurée (Configuration du module OCR IA)";
			return -1;
		}

		require_once DOL_DOCUMENT_ROOT . '/includes/webklex/php-imap/vendor/autoload.php';

		try {
			$cm = new Webklex\PHPIMAP\ClientManager();
			$client = $cm->make(array(
				'host'           => $host,
				'port'           => (getDolGlobalInt('OCRAINVOICE_IMAP_PORT') ?: 993),
				'encryption'     => 'ssl',
				'validate_cert'  => true,
				'protocol'       => 'imap',
				'username'       => $login,
				'password'       => $password,
				'authentication' => 'login',
			));
			$client->connect();
			$folder = $client->getFolderByPath((getDolGlobalString('OCRAINVOICE_IMAP_FOLDER') ?: 'INBOX'));
			if (!$folder) {
				$this->error = "Dossier IMAP introuvable";
				return -1;
			}

			// Un changement d'UIDVALIDITY renumérote la boîte : repartir de zéro
			// (les doublons sont arrêtés par la référence fournisseur).
			$status = $folder->examine();
			$uidValidity = is_array($status) && isset($status['uidvalidity']) ? (string) $status['uidvalidity'] : '';
			$lastUid = getDolGlobalInt('OCRAINVOICE_IMAP_LAST_UID');
			if ($uidValidity !== '' && $uidValidity !== getDolGlobalString('OCRAINVOICE_IMAP_UIDVALIDITY')) {
				$lastUid = 0;
				if (!$dryrun) {
					dolibarr_set_const($this->db, 'OCRAINVOICE_IMAP_UIDVALIDITY', $uidValidity, 'chaine', 0, '', $conf->entity);
				}
			}

			// « UID n:* » renvoie toujours le dernier message, même s'il est déjà traité : filtré plus bas.
			// CUSTOM : where('UID', …) mettrait la plage entre guillemets, refusé par les serveurs stricts.
			$messages = $folder->messages()->where('CUSTOM UID ' . ($lastUid + 1) . ':*')->leaveUnread()
				->setFetchOrder('asc')->limit((getDolGlobalInt('OCRAINVOICE_IMAP_MAX_PER_RUN') ?: 10))->get();
		} catch (Exception $e) {
			$this->error = "IMAP : " . $e->getMessage();
			dol_syslog(__METHOD__ . ' ' . $this->error, LOG_ERR);
			return -1;
		}

		$this->report = array();
		$this->notifications = array();
		$nbError = 0;
		foreach ($messages as $message) {
			$uid = (int) $message->getAttributes()['uid'];
			if ($uid <= $lastUid) {
				continue;
			}

			$from = self::extractEmail((string) $message->getHeader()->get('from'));
			$subject = (string) $message->getHeader()->get('subject');
			$attachments = array();
			foreach ($message->getAttachments()->all() as $attachment) {
				$attachments[] = array('name' => (string) $attachment->getName(), 'content' => $attachment->getContent());
			}

			$res = $this->processMail($uid, $from, $subject, $attachments, $dryrun);
			$nbError += $res['errors'];
			$this->report[] = array('uid' => $uid, 'from' => $from, 'subject' => $subject, 'result' => $res['summary']);

			// Avancer après chaque mail : une erreur plus loin ne refait pas l'OCR des précédents.
			if (!$dryrun) {
				dolibarr_set_const($this->db, 'OCRAINVOICE_IMAP_LAST_UID', $uid, 'chaine', 0, '', $conf->entity);
			}
			$lastUid = $uid;
		}
		$client->disconnect();

		$lines = array();
		foreach ($this->report as $row) {
			$lines[] = 'UID ' . $row['uid'] . ' — ' . $row['from'] . ' — ' . dol_trunc($row['subject'], 60) . ' : ' . $row['result'];
		}
		$this->output = (empty($lines) ? 'Aucun nouveau mail' : count($lines) . " mail(s)\n" . implode("\n", $lines));
		if ($dryrun) {
			$this->output = "[ESSAI, rien n'est créé]\n" . $this->output;
		} elseif (!empty($this->notifications) && getDolGlobalString('OCRAINVOICE_NOTIFY_EMAIL')) {
			if ($this->sendNotification()) {
				$this->output .= "\nRécapitulatif envoyé à " . getDolGlobalString('OCRAINVOICE_NOTIFY_EMAIL');
			} else {
				$this->output .= "\nÉchec de l'envoi du récapitulatif : " . $this->error;
				$this->error = '';
			}
		}
		if ($nbError > 0) {
			$this->error = $nbError . ' erreur(s), voir Historique imports';
		}
		return 0;
	}

	/**
	 * Traite un mail déjà extrait de la boîte.
	 *
	 * @param  int    $uid          UID IMAP (sert à nommer les fichiers)
	 * @param  string $from         Adresse de l'expéditeur
	 * @param  string $subject      Sujet
	 * @param  array  $attachments  Liste de ['name' => string, 'content' => string]
	 * @param  int    $dryrun       1 = ne rien créer
	 * @return array                ['summary' => string, 'errors' => int]
	 */
	public function processMail($uid, $from, $subject, $attachments, $dryrun = 0)
	{
		if (!self::senderAllowed($from, (getDolGlobalString('OCRAINVOICE_IMAP_SENDERS') ?: self::DEFAULT_SENDERS))) {
			return array('summary' => 'expéditeur non autorisé, ignoré', 'errors' => 0);
		}

		$pdfs = array();
		foreach ($attachments as $att) {
			if (preg_match('/\.pdf$/i', $att['name']) || strncmp($att['content'], '%PDF', 4) === 0) {
				$pdfs[] = $att;
			}
		}
		if (empty($pdfs)) {
			return array('summary' => 'pas de PDF, ignoré', 'errors' => 0);
		}
		if ($dryrun) {
			return array('summary' => count($pdfs) . ' PDF à analyser', 'errors' => 0);
		}

		$ocr = ocrainvoiceGetOCRInstance();
		if ($ocr === false) {
			return array('summary' => 'clé API Anthropic absente', 'errors' => 1);
		}

		$uploadDir = DOL_DATA_ROOT . '/ocrainvoice/uploads/';
		$processedDir = $uploadDir . 'processed/';
		dol_mkdir($processedDir);

		$parts = array();
		$errors = 0;
		foreach ($pdfs as $pdf) {
			$name = pathinfo(dol_sanitizeFileName($pdf['name']), PATHINFO_FILENAME);
			$storedName = 'mail' . $uid . '_' . ($name !== '' ? $name : 'facture') . '.pdf';
			$filePath = $uploadDir . $storedName;
			file_put_contents($filePath, $pdf['content']);

			$ocrData = $ocr->analyzeInvoice($filePath);
			if ($ocrData === false) {
				$result = array('error' => 6, 'message' => 'OCR : ' . $ocr->error);
				$this->logImport(null, -1, $result, $storedName);
				$parts[] = $pdf['name'] . ' → échec OCR';
				$this->addNotification('error', null, 0, $pdf['name'], $result['message']);
				$errors++;
				continue;
			}
			ocrainvoiceRecalcAmounts($ocrData);

			// Tarifs, courriers, devis… : rien à créer, et surtout pas de fournisseur.
			if (strtolower((string) ($ocrData->document_type ?? 'invoice')) === 'other') {
				$result = array('error' => 7, 'message' => 'Pas une facture, ignoré');
				@rename($filePath, $processedDir . $storedName);
				$parts[] = $pdf['name'] . ' → pas une facture, ignoré';
				$this->logImport($ocrData, -1, $result, $storedName);
				continue;
			}

			// Même règle que l'import par lot : fournisseur créé s'il est inconnu. Un avoir
			// suit le même chemin, ocrainvoiceCreateSupplierInvoice le crée en avoir fournisseur.
			$supplier = ocrainvoiceResolveSupplier($ocrData);
			if ($supplier['id'] <= 0 && !empty($ocrData->supplier_name)) {
				$supplier['id'] = ocrainvoiceCreateSupplier($ocrData);
			}
			if ($supplier['id'] <= 0) {
				$result = array('error' => 1, 'message' => 'Fournisseur non trouvé: ' . ($ocrData->supplier_name ?? '?'));
			} else {
				$result = ocrainvoiceCreateSupplierInvoice($ocrData, $supplier['id']);
			}

			if ($result['error'] == 0 && $result['factureid'] > 0) {
				$isCreditNote = (($result['type'] ?? '') === 'credit_note');
				ocrainvoiceAttachFileToInvoice($result['factureid'], $filePath);
				@rename($filePath, $processedDir . $storedName);
				$parts[] = $pdf['name'] . ' → ' . ($isCreditNote ? 'avoir en brouillon ' : 'brouillon ') . ($ocrData->invoice_number ?? '');
				$this->addNotification($isCreditNote ? 'credit_note' : 'draft', $ocrData, $result['factureid'], $pdf['name'], '');
			} elseif ($result['error'] == 3) {
				@rename($filePath, $processedDir . $storedName);
				$parts[] = $pdf['name'] . ' → déjà importée';
			} else {
				$parts[] = $pdf['name'] . ' → erreur : ' . dol_string_nohtmltag($result['message']);
				$this->addNotification('error', $ocrData, 0, $pdf['name'], dol_string_nohtmltag($result['message']));
				$errors++;
			}
			$this->logImport($ocrData, $supplier['id'], $result, $storedName);
		}

		return array('summary' => implode(' ; ', $parts), 'errors' => $errors);
	}

	/**
	 * Note un document pour le mail récapitulatif.
	 *
	 * @param  string      $kind       draft|credit_note|error
	 * @param  object|null $ocrData
	 * @param  int         $invoiceId  Facture brouillon créée, 0 sinon
	 * @param  string      $file       Nom de la pièce jointe
	 * @param  string      $message
	 * @return void
	 */
	private function addNotification($kind, $ocrData, $invoiceId, $file, $message)
	{
		global $conf;

		$this->notifications[] = array(
			'kind' => $kind,
			'supplier' => (string) ($ocrData->supplier_name ?? ''),
			'ref' => (string) ($ocrData->invoice_number ?? ''),
			'amount' => (float) ($ocrData->amount_total ?? 0),
			'currency' => strtoupper((string) ($ocrData->currency ?? '')) ?: $conf->currency,
			'invoiceid' => (int) $invoiceId,
			'file' => $file,
			'message' => $message,
		);
	}

	/**
	 * Envoie à OCRAINVOICE_NOTIFY_EMAIL le récapitulatif des documents à traiter,
	 * avec un lien vers chaque brouillon à valider.
	 *
	 * @param  int  $test  1 = mail d'essai depuis la page de réglages
	 * @return bool
	 */
	public function sendNotification($test = 0)
	{
		global $conf, $langs, $mysoc;

		require_once DOL_DOCUMENT_ROOT . '/core/class/CMailFile.class.php';

		$to = getDolGlobalString('OCRAINVOICE_NOTIFY_EMAIL');
		$from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM');
		if (empty($to) || empty($from)) {
			$this->error = empty($to) ? "Adresse de notification non renseignée" : "Expéditeur des mails Dolibarr (MAIN_MAIL_EMAIL_FROM) non renseigné";
			return false;
		}

		$nb = array('draft' => 0, 'credit_note' => 0, 'error' => 0);
		foreach ($this->notifications as $n) {
			$nb[$n['kind']]++;
		}
		$parts = array();
		if ($nb['draft']) {
			$parts[] = $nb['draft'] . ($nb['draft'] > 1 ? ' factures fournisseur à approuver' : ' facture fournisseur à approuver');
		}
		if ($nb['credit_note']) {
			$parts[] = $nb['credit_note'] . ($nb['credit_note'] > 1 ? ' avoirs à approuver' : ' avoir à approuver');
		}
		if ($nb['error']) {
			$parts[] = $nb['error'] . ($nb['error'] > 1 ? ' erreurs' : ' erreur');
		}
		$subject = ($test ? '[Essai] ' : '') . '[' . ($mysoc->name ?: 'Dolibarr') . '] ' . ($parts ? implode(', ', $parts) : 'relève des factures');

		$labels = array('draft' => 'Brouillon', 'credit_note' => 'Avoir en brouillon', 'error' => 'Erreur');
		$css = 'border:1px solid #ccc;padding:4px 8px;text-align:left';
		$msg = '<p>' . ($test ? "Mail d'essai : la relève des factures enverra ce récapitulatif à chaque passage qui crée un brouillon (facture ou avoir) ou rencontre une erreur." : 'Factures reçues par mail et lues par l\'OCR :') . "</p>\n";
		if (!empty($this->notifications)) {
			$msg .= '<table style="border-collapse:collapse">' . "\n";
			$msg .= '<tr><th style="' . $css . '">Fournisseur</th>' . "\t" . '<th style="' . $css . '">Réf. fournisseur</th>' . "\t" . '<th style="' . $css . '">Montant TTC</th>' . "\t" . '<th style="' . $css . '">État</th></tr>' . "\n";
			foreach ($this->notifications as $n) {
				$state = $labels[$n['kind']];
				if ($n['kind'] !== 'error' && $n['invoiceid'] > 0) {
					$state = '<a href="' . dol_buildpath('/fourn/facture/card.php', 2) . '?id=' . $n['invoiceid'] . '">' . ($n['kind'] === 'credit_note' ? 'Avoir à approuver' : 'Brouillon à approuver') . '</a>';
				} elseif ($n['message'] !== '' && $n['kind'] === 'error') {
					$state .= ' : ' . dol_escape_htmltag($n['message']);
				}
				$msg .= '<tr>';
				$msg .= '<td style="' . $css . '">' . dol_escape_htmltag($n['supplier'] !== '' ? $n['supplier'] : $n['file']) . '</td>' . "\t";
				$msg .= '<td style="' . $css . '">' . dol_escape_htmltag($n['ref']) . '</td>' . "\t";
				$msg .= '<td style="' . $css . ';text-align:right">' . ($n['amount'] ? price($n['amount'], 0, $langs, 1, -1, 2, $n['currency']) : '') . '</td>' . "\t";
				$msg .= '<td style="' . $css . '">' . $state . '</td>';
				$msg .= "</tr>\n";
			}
			$msg .= "</table>\n";
		}
		$msg .= '<p><a href="' . dol_buildpath('/fourn/facture/list.php', 2) . '?search_status=0">Toutes les factures fournisseur en brouillon</a>';
		$msg .= ' · <a href="' . dol_buildpath('/ocrainvoice/list.php', 2) . '">Historique des imports</a></p>' . "\n";
		$msg .= '<p style="color:#888">Valider un brouillon le rend lettrable avec le débit bancaire. Le PDF reçu est joint à la facture.</p>';

		$mail = new CMailFile($subject, $to, $from, $msg, array(), array(), array(), '', '', 0, 1, '', '', '', '', 'standard');
		if (!$mail->sendfile()) {
			$this->error = $mail->error;
			dol_syslog(__METHOD__ . ' ' . $this->error, LOG_ERR);
			return false;
		}
		return true;
	}

	/**
	 * Vrai si le domaine de l'adresse est un des domaines autorisés ou un de leurs sous-domaines.
	 *
	 * @param  string $email
	 * @param  string $domainList  Domaines séparés par des virgules
	 * @return bool
	 */
	public static function senderAllowed($email, $domainList)
	{
		$at = strrpos($email, '@');
		if ($at === false) {
			return false;
		}
		$domain = strtolower(substr($email, $at + 1));
		foreach (explode(',', strtolower($domainList)) as $allowed) {
			$allowed = trim($allowed);
			if ($allowed !== '' && ($domain === $allowed || substr($domain, -strlen($allowed) - 1) === '.' . $allowed)) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Adresse seule à partir d'un en-tête From (« Nom <a@b.c> » ou « a@b.c »).
	 *
	 * @param  string $header
	 * @return string
	 */
	public static function extractEmail($header)
	{
		if (preg_match('/<([^<>@\s]+@[^<>\s]+)>/', $header, $m) || preg_match('/([^\s<>"]+@[^\s<>"]+)/', $header, $m)) {
			return strtolower($m[1]);
		}
		return '';
	}

	/**
	 * Trace l'import dans l'historique du module (même table que l'import manuel).
	 *
	 * @param  object|null $ocrData
	 * @param  int         $supplierId
	 * @param  array       $result      ['error' => int, 'message' => string, 'factureid' => int]
	 * @param  string      $filename
	 * @return void
	 */
	private function logImport($ocrData, $supplierId, $result, $filename)
	{
		global $user;

		$invoiceId = (int) ($result['factureid'] ?? 0);
		$status = (int) ($result['error'] ?? 0);
		if ($status == 0 && ($result['type'] ?? '') === 'credit_note') {
			$status = 8;	// badge « Avoir » dans l'historique, la colonne facture mène à l'avoir
		}
		$sql = "INSERT INTO " . MAIN_DB_PREFIX . "ocrainvoice_log";
		$sql .= " (date_import, fk_user, filename, supplier_name, invoice_ref, amount_total, fk_supplier, fk_invoice, status, message)";
		$sql .= " VALUES ('" . $this->db->idate(dol_now()) . "', " . ((int) $user->id);
		$sql .= ", '" . $this->db->escape($filename) . "'";
		$sql .= ", '" . $this->db->escape($ocrData->supplier_name ?? '') . "'";
		$sql .= ", '" . $this->db->escape($ocrData->invoice_number ?? '') . "'";
		$sql .= ", " . ((float) ($ocrData->amount_total ?? 0));
		$sql .= ", " . ($supplierId > 0 ? (int) $supplierId : 'NULL');
		$sql .= ", " . ($invoiceId > 0 ? $invoiceId : 'NULL');
		$sql .= ", " . $status;
		$sql .= ", '" . $this->db->escape(substr('[MAIL] ' . dol_string_nohtmltag($result['message'] ?? ''), 0, 255)) . "')";
		$this->db->query($sql);
	}
}
