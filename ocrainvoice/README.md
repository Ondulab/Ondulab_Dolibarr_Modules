# 🤖 OCR AI Invoice - Module Dolibarr

Module d'import automatisé de factures fournisseur par OCR IA utilisant l'API **Anthropic Claude**.

## 📋 Description

Ce module permet d'importer des factures fournisseur au format PDF dans Dolibarr en utilisant l'intelligence artificielle d'Anthropic Claude pour extraire automatiquement :

- **Fournisseur** : nom, adresse, numéro de TVA, SIRET, email
- **Facture** : numéro, date, date d'échéance, libellé
- **Montants** : HT, TVA (par taux), TTC
- **Lignes détaillées** : référence, description, quantité, prix unitaire, TVA
- **Informations de paiement** : IBAN, BIC, conditions

## ✨ Fonctionnalités

- 📄 **Upload drag & drop** de fichiers PDF, JPEG, PNG
- 🤖 **Analyse OCR par IA** via l'API Anthropic Claude Vision
- 🏢 **Détection automatique** du fournisseur (par TVA, SIRET ou nom exact)
- 🔧 **Création automatique** du tiers fournisseur si nécessaire
- ✏️ **Formulaire de vérification** : toutes les données extraites sont modifiables avant validation
- ✅ **Création automatique** de la facture fournisseur dans Dolibarr
- ↩️ **Avoirs** : un avoir (reconnu par l'OCR ou à ses montants négatifs) est créé en avoir fournisseur, rattaché à la facture corrigée quand son numéro est lu
- 📎 **Attachement automatique** du PDF original à la facture créée
- 🔍 **Détection des doublons** (par réf. fournisseur + n° facture)
- 📊 **Historique complet** de tous les imports avec statut
- 🌍 **Multilingue** : français et anglais

## 🔧 Installation

### Prérequis

- **Dolibarr** 16.0 ou supérieur
- **PHP** 7.4+ avec les extensions :
  - `curl` (requis) - Appels API
  - `json` (requis) - Parsing JSON
  - `fileinfo` (requis) - Détection MIME
  - `mbstring` (requis) - Support Unicode
  - `imagick` (optionnel) - Conversion PDF → image haute qualité
  - `gd` (optionnel) - Manipulation d'images
- **Clé API Anthropic** ([obtenir ici](https://console.anthropic.com/settings/keys))

### Outils optionnels (conversion PDF)

Claude peut analyser directement les PDF, mais pour de meilleures performances :
- `ghostscript` (gs) - `apt install ghostscript` / `brew install ghostscript`
- `poppler-utils` (pdftoppm) - `apt install poppler-utils` / `brew install poppler`

### Étapes d'installation

1. **Copier le module** dans le dossier `htdocs/custom/` de votre Dolibarr :
   ```bash
   cp -r ocrainvoice /var/www/dolibarr/htdocs/custom/
   ```

2. **Activer le module** dans Dolibarr :
   - Menu : Accueil → Configuration → Modules/Applications
   - Chercher "OCR AI Invoice" et l'activer

3. **Configurer la clé API** :
   - Menu : Configuration → Modules → OCR AI Invoice → Configuration
   - Saisir votre clé API Anthropic
   - Choisir le modèle Claude souhaité
   - Tester la connexion

4. **Configurer les permissions** :
   - Attribuer les droits "OCR AI" aux utilisateurs concernés

## 🚀 Utilisation

### Import d'une facture

1. Aller dans **Facturation → Factures fournisseurs → OCR AI Import**
2. **Glisser-déposer** votre PDF de facture (ou cliquer pour sélectionner)
3. Cliquer sur **"Analyser la facture avec Claude AI"**
4. **Vérifier et corriger** les données extraites si nécessaire
5. **Sélectionner le fournisseur** (auto-détecté ou sélection manuelle)
6. Cliquer sur **"Créer la facture fournisseur"**

### Modèles Claude disponibles

| Modèle            | Vitesse | Qualité | Coût   |
|-------------------|---------|---------|--------|
| Claude Sonnet 4   | ⚡⚡      | ⭐⭐⭐     | 💰💰   |
| Claude Opus 4     | ⚡       | ⭐⭐⭐⭐    | 💰💰💰 |
| Claude 3.5 Sonnet | ⚡⚡⚡     | ⭐⭐⭐     | 💰     |
| Claude 3.5 Haiku  | ⚡⚡⚡⚡    | ⭐⭐      | 💰     |

**Recommandation** : Claude Sonnet 4 offre le meilleur rapport qualité/prix pour l'analyse de factures.

## 📁 Structure du module

```
ocrainvoice/
├── admin/
│   ├── setup.php          # Page de configuration
│   └── about.php          # Page À propos
├── class/
│   └── anthropic_ocr.class.php  # Classe d'intégration Anthropic
├── core/modules/
│   └── modOcrAiInvoice.class.php  # Descripteur du module
├── css/
│   └── ocrainvoice.css    # Styles
├── js/
│   └── ocrainvoice.js     # JavaScript (drag & drop)
├── langs/
│   ├── fr_FR/ocrainvoice.lang
│   └── en_US/ocrainvoice.lang
├── lib/
│   └── ocrainvoice.lib.php  # Fonctions métier
├── sql/
│   ├── llx_ocrainvoice_log.sql
│   └── llx_ocrainvoice_log.key.sql
├── import.php             # Page d'import (3 étapes)
├── list.php               # Historique des imports
└── README.md
```

## 💡 Différences avec ScanInvoices

| Fonctionnalité         | ScanInvoices                 | OCR AI Invoice                       |
|------------------------|------------------------------|--------------------------------------|
| Moteur OCR             | Service externe CAP-REL      | API Anthropic Claude directe         |
| Abonnement             | Service OCR payant externe   | Votre propre clé API Anthropic       |
| Sélection zones        | Manuelle (dessin rectangles) | Automatique (IA complète)            |
| Qualité extraction     | OCR classique                | IA Vision (compréhension sémantique) |
| Lignes de facture      | Extraction basique           | Extraction détaillée IA              |
| Multi-langues factures | Limité                       | Toutes langues (IA multilingue)      |

## 📄 Licence

© 2024-2026 Ondulab. GNU General Public License version 3 ou ultérieure : voir `LICENSE`.

## 👥 Crédits

- **Développé par** : Ondulab
- **Inspiré par** : [ScanInvoices](https://www.dolistore.com/fr/modules/1741-Scan-Invoices.html) par CAP-REL
- **Propulsé par** : [Anthropic Claude](https://www.anthropic.com/)
