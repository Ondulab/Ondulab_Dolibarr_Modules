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
 * \file    class/anthropic_ocr.class.php
 * \ingroup ocrainvoice
 * \brief   Classe d'intégration avec l'API Anthropic Claude pour l'OCR de factures
 */

class AnthropicOCR
{
	const API_URL = 'https://api.anthropic.com/v1/messages';
	const MODELS_URL = 'https://api.anthropic.com/v1/models';
	const API_VERSION = '2023-06-01';
	const DEFAULT_MODEL = 'claude-opus-5-5';
	// Les modèles récents réfléchissent avant de répondre : la réflexion compte dans ce plafond.
	const MAX_TOKENS = 16000;

	/** @var string */
	private $apiKey;

	/** @var string */
	private $model;

	/** @var string */
	public $error = '';

	/** @var array */
	public $errors = array();

	/**
	 * Constructor
	 *
	 * @param string $apiKey   Clé API Anthropic
	 * @param string $model    Modèle Claude à utiliser
	 */
	public function __construct($apiKey, $model = '')
	{
		$this->apiKey = $apiKey;
		$this->model = !empty($model) ? $model : self::DEFAULT_MODEL;
	}

	/**
	 * Analyse une facture PDF via Claude Vision API
	 *
	 * @param  string $pdfPath   Chemin complet vers le fichier PDF
	 * @param  string $lang      Langue de la facture (fra, eng, etc.)
	 * @return object|false      Objet avec les données extraites ou false en cas d'erreur
	 */
	public function analyzeInvoice($pdfPath, $lang = 'fra')
	{
		dol_syslog("AnthropicOCR::analyzeInvoice start for " . $pdfPath);

		if (!file_exists($pdfPath)) {
			$this->error = "Fichier introuvable : " . $pdfPath;
			dol_syslog("AnthropicOCR::analyzeInvoice ERROR: " . $this->error, LOG_ERR);
			return false;
		}

		// Convertir le PDF en images base64
		$images = $this->pdfToBase64Images($pdfPath);
		if ($images === false) {
			return false;
		}

		// Construire le prompt d'analyse
		$langLabel = ($lang == 'fra' || $lang == 'fr') ? 'français' : 'anglais';
		$prompt = $this->buildInvoiceAnalysisPrompt($langLabel);

		// Construire la requête API
		$content = array();

		// Ajouter chaque page comme image
		foreach ($images as $idx => $imageData) {
			$content[] = array(
				'type' => 'image',
				'source' => array(
					'type' => 'base64',
					'media_type' => $imageData['media_type'],
					'data' => $imageData['data'],
				)
			);
		}

		// Ajouter le prompt texte
		$content[] = array(
			'type' => 'text',
			'text' => $prompt
		);

		$requestBody = array(
			'model' => $this->model,
			'max_tokens' => self::MAX_TOKENS,
			'messages' => array(
				array(
					'role' => 'user',
					'content' => $content
				)
			)
		);

		// Appeler l'API
		$response = $this->callAPI($requestBody);
		if ($response === false) {
			return false;
		}

		// Parser la réponse
		$result = $this->parseInvoiceResponse($response);
		if ($result === false) {
			return false;
		}

		dol_syslog("AnthropicOCR::analyzeInvoice success");
		return $result;
	}

	/**
	 * Analyse une facture à partir de son contenu PDF en base64
	 *
	 * @param  string $base64Content   Contenu PDF encodé en base64
	 * @param  string $lang            Langue de la facture
	 * @return object|false
	 */
	public function analyzeInvoiceFromBase64PDF($base64Content, $lang = 'fra')
	{
		dol_syslog("AnthropicOCR::analyzeInvoiceFromBase64PDF start");

		$langLabel = ($lang == 'fra' || $lang == 'fr') ? 'français' : 'anglais';
		$prompt = $this->buildInvoiceAnalysisPrompt($langLabel);

		// Claude supporte directement les PDF en base64
		$content = array();

		$content[] = array(
			'type' => 'document',
			'source' => array(
				'type' => 'base64',
				'media_type' => 'application/pdf',
				'data' => $base64Content,
			)
		);

		$content[] = array(
			'type' => 'text',
			'text' => $prompt
		);

		$requestBody = array(
			'model' => $this->model,
			'max_tokens' => self::MAX_TOKENS,
			'messages' => array(
				array(
					'role' => 'user',
					'content' => $content
				)
			)
		);

		$response = $this->callAPI($requestBody);
		if ($response === false) {
			return false;
		}

		return $this->parseInvoiceResponse($response);
	}

	/**
	 * Construit le prompt d'analyse de facture pour Claude
	 *
	 * @param  string $langLabel   Label de la langue
	 * @return string              Prompt complet
	 */
	private function buildInvoiceAnalysisPrompt($langLabel = 'français')
	{
		return <<<PROMPT
Tu es un expert en analyse de factures fournisseur. Analyse cette facture en {$langLabel} et extrais les informations suivantes au format JSON strict.

IMPORTANT : Réponds UNIQUEMENT avec le JSON, sans aucun texte avant ou après, sans bloc markdown.

Structure JSON attendue :
{
  "document_type": "invoice si c'est une facture ou un reçu de paiement, credit_note si c'est un avoir/remboursement, other pour tout autre document (devis, grille tarifaire, bon de livraison, courrier, conditions générales...)",
  "supplier_name": "Nom exact du fournisseur/émetteur de la facture (raison sociale officielle)",
  "supplier_name_alias": "Nom commercial ou nom alternatif du fournisseur (si différent de la raison sociale, sinon vide)",
  "supplier_vat": "Numéro de TVA intracommunautaire du fournisseur (format: FRXXXXXXXXXX ou équivalent)",
  "supplier_siret": "Numéro SIRET du fournisseur si disponible",
  "supplier_address": "Adresse complète du fournisseur",
  "supplier_zip": "Code postal du fournisseur",
  "supplier_city": "Ville du fournisseur",
  "supplier_country": "Pays du fournisseur",
  "supplier_country_code": "Code pays ISO 2 lettres (FR, BE, DE, etc.)",
  "supplier_email": "Email du fournisseur si disponible",
  "invoice_number": "Numéro/référence de la facture (ou de l'avoir)",
  "related_invoice_number": "Pour un avoir (credit_note) : numéro de la facture corrigée ou remboursée, tel qu'il figure sur le document, sinon null",
  "invoice_date": "Date de la facture au format YYYY-MM-DD",
  "due_date": "Date d'échéance au format YYYY-MM-DD si disponible",
  "invoice_label": "Objet/libellé de la facture si disponible",
  "currency": "Devise (EUR, USD, GBP, etc.)",
  "vat_rate": "Taux de TVA principal en pourcentage (nombre, ex: 20 pour 20%). Si plusieurs taux, mettre le taux majoritaire. Si pas de TVA, mettre 0",
  "amount_untaxed": "Montant HT total (nombre décimal, point comme séparateur)",
  "amount_tax": "Montant total de la TVA (nombre décimal)",
  "amount_total": "Montant TTC total (nombre décimal)",
  "vat_rates": [
    {
      "rate": "Taux de TVA en pourcentage (nombre)",
      "base": "Base HT pour ce taux (nombre)",
      "amount": "Montant TVA pour ce taux (nombre)"
    }
  ],
  "lines": [
    {
      "ref": "Référence article si disponible",
      "label": "Description/libellé de la ligne",
      "qty": "Quantité (nombre)",
      "unit_price": "Prix unitaire HT (nombre)",
      "vat_rate": "Taux de TVA applicable (nombre)",
      "total_ht": "Total HT de la ligne (nombre)"
    }
  ],
  "payment_info": {
    "iban": "IBAN si disponible",
    "bic": "BIC si disponible",
    "payment_terms": "Conditions de paiement si mentionnées"
  },
  "confidence": "Niveau de confiance global de l'extraction (high, medium, low)",
  "notes": "Remarques éventuelles sur l'extraction (champs illisibles, ambiguïtés, etc.)"
}

Règles :
- Les montants doivent être des nombres avec le point comme séparateur décimal (ex: 1234.56)
- Si un champ n'est pas trouvé ou n'est pas applicable, utilise null
- Pour `lines`, n'extrais QUE les lignes de facturation principales du tableau de prestations
  (celles qui s'additionnent pour donner le total HT/TTC de la facture).
  N'inclus JAMAIS les sous-détails, ventilations, décompositions internes ou breakdowns
  d'une ligne déjà comptée (ex: si une ligne "Forfait voyage 92€" est décomposée en
  "Billet 24,62 + Redevance 14,10 + Taxes 30,12 + ...", n'extrais QUE la ligne "Forfait voyage 92€"
  et ignore les sous-lignes pour éviter le double comptage).
- IMPÉRATIF : la somme des `lines[].total_ht` DOIT être égale à `amount_untaxed`.
  Si tu hésites entre extraire les lignes agrégées ou leur détail, choisis TOUJOURS les
  lignes agrégées qui somment au total de la facture.
- Le numéro de TVA doit être nettoyé (sans espaces superflus)
- Les dates doivent être au format YYYY-MM-DD
- Si la facture est en devise étrangère, indique la devise
- Sois précis sur les montants, vérifie la cohérence HT + TVA = TTC
- Pour un avoir (document_type = credit_note), donne tous les montants en valeur absolue (positifs)
  et renseigne related_invoice_number si la facture d'origine est citée
PROMPT;
	}

	/**
	 * Convertit un PDF en images base64 pour l'API Claude
	 *
	 * @param  string $pdfPath   Chemin du fichier PDF
	 * @return array|false       Tableau d'images base64 ou false
	 */
	private function pdfToBase64Images($pdfPath)
	{
		// Méthode 1 : Essayer avec Imagick (meilleure qualité)
		if (extension_loaded('imagick')) {
			return $this->pdfToBase64WithImagick($pdfPath);
		}

		// Méthode 2 : Essayer avec la commande gs (Ghostscript)
		if ($this->commandExists('gs')) {
			return $this->pdfToBase64WithGhostscript($pdfPath);
		}

		// Méthode 3 : Essayer avec pdftoppm (poppler-utils)
		if ($this->commandExists('pdftoppm')) {
			return $this->pdfToBase64WithPdftoppm($pdfPath);
		}

		// Méthode 4 : Envoyer directement le PDF en base64 (Claude supporte les PDF)
		dol_syslog("AnthropicOCR::pdfToBase64Images - Aucun outil de conversion trouvé, envoi du PDF directement");
		$pdfContent = file_get_contents($pdfPath);
		if ($pdfContent === false) {
			$this->error = "Impossible de lire le fichier PDF";
			return false;
		}
		return array(
			array(
				'media_type' => 'application/pdf',
				'data' => base64_encode($pdfContent),
				'is_pdf' => true
			)
		);
	}

	/**
	 * Convertit un PDF en images avec Imagick
	 */
	private function pdfToBase64WithImagick($pdfPath)
	{
		try {
			$images = array();
			$imagick = new Imagick();
			$imagick->setResolution(200, 200);
			$imagick->readImage($pdfPath);

			$pageCount = $imagick->getNumberImages();
			// Limiter à 5 pages max
			$maxPages = min($pageCount, 5);

			for ($i = 0; $i < $maxPages; $i++) {
				$imagick->setIteratorIndex($i);
				$imagick->setImageFormat('jpeg');
				$imagick->setImageCompressionQuality(90);

				$images[] = array(
					'media_type' => 'image/jpeg',
					'data' => base64_encode($imagick->getImageBlob()),
				);
			}

			$imagick->destroy();
			dol_syslog("AnthropicOCR::pdfToBase64WithImagick OK, " . count($images) . " pages");
			return $images;
		} catch (Exception $e) {
			dol_syslog("AnthropicOCR::pdfToBase64WithImagick ERROR: " . $e->getMessage(), LOG_WARNING);
			// Fallback: envoyer le PDF directement
			$pdfContent = file_get_contents($pdfPath);
			return array(
				array(
					'media_type' => 'application/pdf',
					'data' => base64_encode($pdfContent),
					'is_pdf' => true
				)
			);
		}
	}

	/**
	 * Convertit un PDF en images avec Ghostscript
	 */
	private function pdfToBase64WithGhostscript($pdfPath)
	{
		$tempDir = sys_get_temp_dir() . '/ocrainvoice_' . uniqid();
		mkdir($tempDir, 0755, true);

		$cmd = 'gs -dNOPAUSE -dBATCH -sDEVICE=jpeg -r200 -dJPEGQ=90 -dFirstPage=1 -dLastPage=5 '
			. '-sOutputFile=' . escapeshellarg($tempDir . '/page_%d.jpg') . ' '
			. escapeshellarg($pdfPath) . ' 2>&1';

		exec($cmd, $output, $returnCode);

		if ($returnCode !== 0) {
			dol_syslog("AnthropicOCR::pdfToBase64WithGhostscript ERROR: " . implode("\n", $output), LOG_WARNING);
			// Fallback
			$pdfContent = file_get_contents($pdfPath);
			@rmdir($tempDir);
			return array(
				array(
					'media_type' => 'application/pdf',
					'data' => base64_encode($pdfContent),
					'is_pdf' => true
				)
			);
		}

		$images = array();
		$pageFiles = glob($tempDir . '/page_*.jpg');
		sort($pageFiles);

		foreach ($pageFiles as $pageFile) {
			$images[] = array(
				'media_type' => 'image/jpeg',
				'data' => base64_encode(file_get_contents($pageFile)),
			);
			@unlink($pageFile);
		}
		@rmdir($tempDir);

		dol_syslog("AnthropicOCR::pdfToBase64WithGhostscript OK, " . count($images) . " pages");
		return !empty($images) ? $images : false;
	}

	/**
	 * Convertit un PDF en images avec pdftoppm
	 */
	private function pdfToBase64WithPdftoppm($pdfPath)
	{
		$tempDir = sys_get_temp_dir() . '/ocrainvoice_' . uniqid();
		mkdir($tempDir, 0755, true);

		$cmd = 'pdftoppm -jpeg -r 200 -l 5 '
			. escapeshellarg($pdfPath) . ' '
			. escapeshellarg($tempDir . '/page') . ' 2>&1';

		exec($cmd, $output, $returnCode);

		$images = array();
		$pageFiles = glob($tempDir . '/page-*.jpg');
		sort($pageFiles);

		foreach ($pageFiles as $pageFile) {
			$images[] = array(
				'media_type' => 'image/jpeg',
				'data' => base64_encode(file_get_contents($pageFile)),
			);
			@unlink($pageFile);
		}
		@rmdir($tempDir);

		if (empty($images)) {
			// Fallback
			$pdfContent = file_get_contents($pdfPath);
			return array(
				array(
					'media_type' => 'application/pdf',
					'data' => base64_encode($pdfContent),
					'is_pdf' => true
				)
			);
		}

		dol_syslog("AnthropicOCR::pdfToBase64WithPdftoppm OK, " . count($images) . " pages");
		return $images;
	}

	/**
	 * Appelle l'API Anthropic Claude
	 *
	 * @param  array  $requestBody   Corps de la requête
	 * @return object|false          Réponse décodée ou false
	 */
	private function callAPI($requestBody)
	{
		dol_syslog("AnthropicOCR::callAPI start, model=" . $this->model);

		// Vérifier si le contenu est un tableau (images/PDF) - sinon c'est un simple texte, ne pas toucher
		if (isset($requestBody['messages'][0]['content']) && is_array($requestBody['messages'][0]['content'])) {
			$newContent = array();
			foreach ($requestBody['messages'][0]['content'] as $item) {
				if (!is_array($item)) {
					// Élément invalide, ignorer
					continue;
				}
				if (isset($item['source']['is_pdf']) || (isset($item['source']['media_type']) && $item['source']['media_type'] === 'application/pdf')) {
					// Utiliser le format document pour les PDF
					$newContent[] = array(
						'type' => 'document',
						'source' => array(
							'type' => 'base64',
							'media_type' => 'application/pdf',
							'data' => $item['source']['data'],
						)
					);
				} elseif (isset($item['type']) && $item['type'] === 'image') {
					$newContent[] = array(
						'type' => 'image',
						'source' => array(
							'type' => 'base64',
							'media_type' => $item['source']['media_type'],
							'data' => $item['source']['data'],
						)
					);
				} else {
					$newContent[] = $item;
				}
			}
			$requestBody['messages'][0]['content'] = $newContent;
		}

		$jsonBody = json_encode($requestBody, JSON_UNESCAPED_UNICODE);
		if ($jsonBody === false) {
			$this->error = "Erreur d'encodage JSON de la requête";
			return false;
		}

		$ch = curl_init(self::API_URL);
		curl_setopt_array($ch, array(
			CURLOPT_POST => true,
			CURLOPT_POSTFIELDS => $jsonBody,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT => 300,
			CURLOPT_CONNECTTIMEOUT => 30,
			CURLOPT_HTTPHEADER => array(
				'Content-Type: application/json',
				'x-api-key: ' . $this->apiKey,
				'anthropic-version: ' . self::API_VERSION,
			),
		));

		$response = curl_exec($ch);
		$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$curlError = curl_error($ch);
		curl_close($ch);

		if ($response === false) {
			$this->error = "Erreur cURL: " . $curlError;
			dol_syslog("AnthropicOCR::callAPI cURL ERROR: " . $this->error, LOG_ERR);
			return false;
		}

		$decoded = json_decode($response);

		if ($httpCode !== 200) {
			$errorMsg = isset($decoded->error->message) ? $decoded->error->message : "HTTP $httpCode";
			$this->error = "Erreur API Anthropic ($httpCode): " . $errorMsg;
			dol_syslog("AnthropicOCR::callAPI API ERROR: " . $this->error, LOG_ERR);
			dol_syslog("AnthropicOCR::callAPI Response: " . substr($response, 0, 1000), LOG_DEBUG);
			return false;
		}

		if (!isset($decoded->content) || !is_array($decoded->content)) {
			$this->error = "Réponse API invalide (pas de contenu)";
			dol_syslog("AnthropicOCR::callAPI INVALID RESPONSE", LOG_ERR);
			return false;
		}

		dol_syslog("AnthropicOCR::callAPI success, tokens in=" .
			($decoded->usage->input_tokens ?? '?') . " out=" . ($decoded->usage->output_tokens ?? '?'));

		return $decoded;
	}

	/**
	 * Parse la réponse de Claude pour extraire les données de facture
	 *
	 * @param  object $response   Réponse de l'API
	 * @return object|false       Données structurées ou false
	 */
	private function parseInvoiceResponse($response)
	{
		$text = '';
		foreach ($response->content as $block) {
			if ($block->type === 'text') {
				$text .= $block->text;
			}
		}

		if (empty($text)) {
			$this->error = "Réponse vide de Claude";
			return false;
		}

		// Essayer de parser le JSON directement
		$data = json_decode($text);

		// Si échec, essayer d'extraire le JSON du texte
		if ($data === null) {
			// Chercher un bloc JSON dans la réponse
			if (preg_match('/\{[\s\S]*\}/m', $text, $matches)) {
				$data = json_decode($matches[0]);
			}
		}

		// Dernière tentative : nettoyer les blocs markdown
		if ($data === null) {
			$cleaned = preg_replace('/^```(?:json)?\s*/', '', $text);
			$cleaned = preg_replace('/\s*```$/', '', $cleaned);
			$data = json_decode($cleaned);
		}

		if ($data === null) {
			$this->error = "Impossible de parser la réponse JSON de Claude: " . json_last_error_msg();
			dol_syslog("AnthropicOCR::parseInvoiceResponse PARSE ERROR. Text was: " . substr($text, 0, 500), LOG_ERR);
			return false;
		}

		// Normaliser les données
		$result = new stdClass();
		$result->supplier_name = $data->supplier_name ?? null;
		$result->supplier_name_alias = $data->supplier_name_alias ?? '';
		$result->supplier_vat = $this->cleanVatNumber($data->supplier_vat ?? '');
		$result->supplier_siret = $data->supplier_siret ?? null;
		$result->supplier_address = $data->supplier_address ?? '';
		$result->supplier_zip = $data->supplier_zip ?? '';
		$result->supplier_city = $data->supplier_city ?? '';
		$result->supplier_country = $data->supplier_country ?? '';
		$result->supplier_country_code = $data->supplier_country_code ?? '';
		$result->supplier_email = $data->supplier_email ?? '';
		$result->invoice_number = $data->invoice_number ?? null;
		// invoice | credit_note | other ; tout autre réponse est prise pour une facture
		$docType = strtolower(trim((string) ($data->document_type ?? '')));
		$result->document_type = in_array($docType, array('invoice', 'credit_note', 'other'), true) ? $docType : 'invoice';
		$result->related_invoice_number = trim((string) ($data->related_invoice_number ?? ''));
		$result->invoice_date = $data->invoice_date ?? null;
		$result->due_date = $data->due_date ?? null;
		$result->invoice_label = $data->invoice_label ?? '';
		$result->currency = $data->currency ?? 'EUR';
		$result->vat_rate = isset($data->vat_rate) ? (float) $data->vat_rate : 0;
		$result->amount_untaxed = $this->cleanAmount($data->amount_untaxed ?? 0);
		$result->amount_tax = $this->cleanAmount($data->amount_tax ?? 0);
		$result->amount_total = $this->cleanAmount($data->amount_total ?? 0);
		$result->vat_rates = $data->vat_rates ?? array();
		$result->lines = $data->lines ?? array();
		$result->payment_info = $data->payment_info ?? null;
		$result->confidence = $data->confidence ?? 'low';
		$result->notes = $data->notes ?? '';
		$result->raw_response = $text;

		// Vérification de cohérence avec les lignes détaillées
		// Le total global (extrait du récap "Total" de la facture) est généralement plus fiable
		// que la somme des lignes (l'IA peut compter en double une ligne récap + sa décomposition).
		// On n'écrase JAMAIS amount_untaxed: on signale juste l'écart pour que l'utilisateur
		// puisse éditer/supprimer les lignes problématiques dans le formulaire.
		if (is_array($result->lines) && count($result->lines) > 0) {
			$sumLinesHT = 0.0;
			foreach ($result->lines as $ln) {
				if (isset($ln->total_ht) && is_numeric($ln->total_ht)) {
					$sumLinesHT += (float) $ln->total_ht;
				} elseif (isset($ln->unit_price) && isset($ln->qty)) {
					$sumLinesHT += ((float) $ln->unit_price) * ((float) $ln->qty);
				}
			}
			$sumLinesHT = round($sumLinesHT, 2);
			$result->sum_lines_ht = $sumLinesHT;

			if ($sumLinesHT > 0 && abs($sumLinesHT - $result->amount_untaxed) > 1.0) {
				dol_syslog("AnthropicOCR::parseInvoiceResponse - Incohérence: somme lignes HT=$sumLinesHT vs amount_untaxed={$result->amount_untaxed}. Total global conservé, à corriger manuellement.", LOG_WARNING);
				$result->notes = trim($result->notes . " [Somme des lignes ($sumLinesHT) différente du total ({$result->amount_untaxed}) - vérifier les lignes]");
				$result->confidence = ($result->confidence === 'high') ? 'medium' : $result->confidence;
			}
		}


		// Vérifications de cohérence HT/TVA/TTC
		if ($result->amount_total > 0 && $result->amount_untaxed > 0) {
			$calculatedTax = round($result->amount_total - $result->amount_untaxed, 2);
			if (abs($calculatedTax - $result->amount_tax) > 0.02) {
				$result->notes .= " [ATTENTION: Incohérence TVA détectée: calculée=$calculatedTax vs extraite={$result->amount_tax}]";
				$result->confidence = 'medium';
			}
		}

		return $result;
	}

	/**
	 * Nettoie un numéro de TVA
	 */
	private function cleanVatNumber($vat)
	{
		if (empty($vat)) return '';
		// Supprimer les espaces mais garder les lettres et chiffres
		return preg_replace('/\s+/', '', $vat);
	}

	/**
	 * Nettoie un montant
	 */
	private function cleanAmount($amount)
	{
		if (is_null($amount)) return 0;
		if (is_numeric($amount)) return (float) $amount;

		// Nettoyer la chaîne
		$clean = str_replace(array('€', '$', '£', ' ', "\u{00a0}"), '', (string) $amount);
		// Gérer les virgules comme séparateur décimal
		if (preg_match('/^\d+,\d{1,2}$/', $clean)) {
			$clean = str_replace(',', '.', $clean);
		}
		// Supprimer les séparateurs de milliers
		$clean = preg_replace('/[^\d.,-]/', '', $clean);

		return (float) $clean;
	}

	/**
	 * Vérifie si une commande système existe
	 */
	private function commandExists($command)
	{
		$result = shell_exec("which " . escapeshellarg($command) . " 2>/dev/null");
		return !empty($result);
	}

	/**
	 * Teste la connexion à l'API Anthropic
	 *
	 * @return bool  true si la connexion est OK
	 */
	public function testConnection()
	{
		$requestBody = array(
			'model' => $this->model,
			'max_tokens' => 50,
			'messages' => array(
				array(
					'role' => 'user',
					'content' => 'Réponds uniquement "OK" si tu peux lire ce message.'
				)
			)
		);

		$response = $this->callAPI($requestBody);
		if ($response === false) {
			return false;
		}

		return true;
	}

	/**
	 * Liste les modèles accessibles avec la clé, du plus récent au plus ancien.
	 * Seuls les modèles qui lisent les images sont gardés (l'OCR envoie des pages en image ou en PDF).
	 *
	 * @return array|false  [id => libellé] ou false en cas d'erreur (voir $this->error)
	 */
	public function listModels()
	{
		$models = array();
		$afterId = '';
		do {
			$url = self::MODELS_URL . '?limit=100' . ($afterId !== '' ? '&after_id=' . urlencode($afterId) : '');
			$ch = curl_init($url);
			curl_setopt_array($ch, array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_TIMEOUT => 15,
				CURLOPT_CONNECTTIMEOUT => 10,
				CURLOPT_HTTPHEADER => array(
					'x-api-key: ' . $this->apiKey,
					'anthropic-version: ' . self::API_VERSION,
				),
			));
			$response = curl_exec($ch);
			$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
			$curlError = curl_error($ch);
			curl_close($ch);

			if ($response === false) {
				$this->error = "Erreur cURL: " . $curlError;
				return false;
			}
			$decoded = json_decode($response);
			if ($httpCode !== 200 || !isset($decoded->data) || !is_array($decoded->data)) {
				$this->error = "Erreur API Anthropic ($httpCode): " . ($decoded->error->message ?? 'liste des modèles illisible');
				return false;
			}

			foreach ($decoded->data as $m) {
				if (isset($m->capabilities->image_input->supported) && !$m->capabilities->image_input->supported) {
					continue;
				}
				$models[$m->id] = !empty($m->display_name) ? $m->display_name : $m->id;
			}
			$afterId = !empty($decoded->has_more) && !empty($decoded->last_id) ? $decoded->last_id : '';
		} while ($afterId !== '');

		return $models;
	}

	/**
	 * Génère une prévisualisation JPEG du PDF
	 *
	 * @param  string $pdfPath  Chemin du PDF
	 * @param  string $jpgPath  Chemin de sortie JPEG
	 * @return bool
	 */
	public function pdfToJpeg($pdfPath, $jpgPath)
	{
		// Méthode 1: Imagick
		if (extension_loaded('imagick')) {
			try {
				$imagick = new Imagick();
				$imagick->setResolution(150, 150);
				$imagick->readImage($pdfPath . '[0]'); // Première page seulement
				$imagick->setImageFormat('jpeg');
				$imagick->setImageCompressionQuality(85);
				$imagick->writeImage($jpgPath);
				$imagick->destroy();
				return true;
			} catch (Exception $e) {
				dol_syslog("AnthropicOCR::pdfToJpeg Imagick error: " . $e->getMessage(), LOG_WARNING);
			}
		}

		// Méthode 2: Ghostscript
		if ($this->commandExists('gs')) {
			$cmd = 'gs -dNOPAUSE -dBATCH -sDEVICE=jpeg -r150 -dJPEGQ=85 -dFirstPage=1 -dLastPage=1 '
				. '-sOutputFile=' . escapeshellarg($jpgPath) . ' '
				. escapeshellarg($pdfPath) . ' 2>&1';
			exec($cmd, $output, $returnCode);
			return ($returnCode === 0 && file_exists($jpgPath));
		}

		// Méthode 3: pdftoppm
		if ($this->commandExists('pdftoppm')) {
			$tempBase = sys_get_temp_dir() . '/ocrainvoice_preview_' . uniqid();
			$cmd = 'pdftoppm -jpeg -r 150 -f 1 -l 1 '
				. escapeshellarg($pdfPath) . ' '
				. escapeshellarg($tempBase) . ' 2>&1';
			exec($cmd, $output, $returnCode);

			$generated = glob($tempBase . '*.jpg');
			if (!empty($generated)) {
				rename($generated[0], $jpgPath);
				return true;
			}
		}

		return false;
	}
}
