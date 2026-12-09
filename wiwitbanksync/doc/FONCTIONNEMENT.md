# WiwitBankSync - Documentation Fonctionnelle

## Vue d'ensemble

WiwitBankSync permet de synchroniser les transactions bancaires depuis **Ponto** (Open Banking) vers Dolibarr et d'effectuer le **lettrage automatique** avec les factures clients et fournisseurs.

---

## Architecture

```
PONTO API                         DOLIBARR
    │                                 │
    │  Transactions                   │  Comptes bancaires (llx_bank_account)
    │  - amount                       │  Lignes bancaires (llx_bank)
    │  - remittanceInformation        │  Factures clients (llx_facture)
    │  - counterpartReference (IBAN)  │  Factures fournisseurs (llx_facture_fourn)
    │  - remittanceInformationType    │  IBAN tiers (llx_societe_rib)
    │                                 │
    └──────────────┬──────────────────┘
                   │
                   ▼
            WIWITBANKSYNC
            - Import transactions
            - Lettrage automatique
            - Lettrage manuel
```

---

## Configuration

### 1. Credentials Ponto (global)

Dans **Configuration > Modules > WiwitBankSync** :

| Paramètre | Description |
|-----------|-------------|
| Client ID | Identifiant Ponto (depuis votre espace Ponto) |
| Client Secret | Secret Ponto |
| Mode | `sandbox` (test) ou `live` (production) |

### 2. Liaison compte bancaire Dolibarr ↔ Ponto

Sur chaque compte bancaire Dolibarr (onglet Ponto) :
- Sélectionner le compte Ponto correspondant
- Activer la synchronisation

### 3. Extrafield facture fournisseur

Le module ajoute automatiquement :
- `wiwit_structured_ref` sur `llx_facture_fourn` : Référence structurée du fournisseur

---

## Algorithme de Lettrage

### Transaction ENTRANTE (montant > 0) = Paiement Client

```
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 1 - COMMUNICATION STRUCTURÉE (OGM)                         │
│  ──────────────────────────────────────────                        │
│  Si remittanceInformationType = "structured"                       │
│  → Décoder OGM +++XXX/XXXX/XXXXX+++ → ID facture                   │
│  → Si facture existe et montant correspond                         │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 2 - RÉFÉRENCE FACTURE DANS LIBELLÉ                         │
│  ─────────────────────────────────────────                         │
│  Chercher pattern ref facture dans remittanceInformation           │
│  Patterns : FA2025-0001, FAC-2025-0001, etc.                       │
│  → Si facture existe et montant correspond                         │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 3 - IBAN + MONTANT EXACT                                   │
│  ───────────────────────────────                                   │
│  Chercher tiers par IBAN (counterpartReference)                    │
│  → Si 1 seule facture ouverte avec ce montant                      │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 4 - IBAN CONNU, PLUSIEURS FACTURES                         │
│  ─────────────────────────────────────────                         │
│  → LETTRAGE MANUEL avec suggestions (factures du tiers)            │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 5 - IBAN INCONNU                                           │
│  ────────────────────────                                          │
│  → LETTRAGE MANUEL sans suggestion                                 │
│  (L'utilisateur doit chercher manuellement)                        │
└─────────────────────────────────────────────────────────────────────┘
```

### Transaction SORTANTE (montant < 0) = Paiement Fournisseur

```
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 1 - RÉFÉRENCE STRUCTURÉE (extrafield)                      │
│  ────────────────────────────────────────────                      │
│  Chercher dans llx_facture_fourn_extrafields.wiwit_structured_ref  │
│  → Si facture existe et montant correspond                         │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 2 - RÉFÉRENCE FOURNISSEUR DANS LIBELLÉ                     │
│  ─────────────────────────────────────────────                     │
│  Chercher dans llx_facture_fourn.ref_supplier                      │
│  → Si facture existe et montant correspond                         │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 3 - IBAN + MONTANT EXACT                                   │
│  ───────────────────────────────                                   │
│  Chercher tiers par IBAN (counterpartReference)                    │
│  → Si 1 seule facture ouverte avec ce montant                      │
│  → LETTRAGE AUTOMATIQUE ✓                                          │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 4 - IBAN CONNU, PLUSIEURS FACTURES                         │
│  ─────────────────────────────────────────                         │
│  → LETTRAGE MANUEL avec suggestions (factures du tiers)            │
└─────────────────────────────────────────────────────────────────────┘
                              │
                              ▼ Sinon
┌─────────────────────────────────────────────────────────────────────┐
│  NIVEAU 5 - IBAN INCONNU                                           │
│  ────────────────────────                                          │
│  → LETTRAGE MANUEL sans suggestion                                 │
└─────────────────────────────────────────────────────────────────────┘
```

---

## Règles de sécurité anti-faux lettrage

| Critère | Utilisé seul ? | Raison |
|---------|----------------|--------|
| Communication structurée (OGM) | ✅ OUI | Identifiant unique, checksum |
| Référence facture dans libellé | ✅ OUI | Référence explicite |
| IBAN + Montant exact + 1 facture | ✅ OUI | Combinaison fiable |
| IBAN seul | ❌ NON | Plusieurs factures possibles |
| Montant seul | ❌ JAMAIS | Trop de faux positifs (abonnements) |
| Nom contrepartie | ❌ JAMAIS | Variations orthographiques |

---

## Processus de lettrage

### Lettrage automatique

```
Transaction Ponto
       │
       ▼
[Algorithme de matching]
       │
       ▼ Match trouvé
┌──────────────────────────────────────┐
│ 1. Créer ligne bancaire (llx_bank)   │
│ 2. Créer paiement (llx_paiement)     │
│ 3. Lier paiement ↔ facture           │
│ 4. Lier paiement ↔ ligne bancaire    │
│ 5. Créer liens bank_url              │
│    - type = 'payment'                │
│    - type = 'company'                │
│ 6. Marquer facture payée si soldée   │
└──────────────────────────────────────┘
```

### Lettrage manuel

Interface pour les transactions non lettrées automatiquement :

| Action | Description |
|--------|-------------|
| **Lettrer** | Sélectionner parmi les factures suggérées (si IBAN connu) |
| **Rechercher** | Recherche manuelle par référence, tiers, montant |
| **Ignorer** | Marquer comme traité sans lettrage (frais, achats perso, etc.) |

---

## Tables Dolibarr utilisées

| Table | Utilisation |
|-------|-------------|
| `llx_bank_account` | Comptes bancaires + extrafield `wiwit_ponto_account_id` |
| `llx_bank` | Lignes/transactions bancaires |
| `llx_bank_url` | Liens entre lignes bancaires et objets (paiement, tiers) |
| `llx_societe_rib` | IBAN des tiers (champ `iban_prefix`) |
| `llx_facture` | Factures clients |
| `llx_facture_fourn` | Factures fournisseurs + extrafield `wiwit_structured_ref` |
| `llx_paiement` | Paiements clients |
| `llx_paiementfourn` | Paiements fournisseurs |

---

## Communication structurée belge (OGM)

Format : `+++XXX/XXXX/XXXXX+++`

```
Exemple : +++004/1234/56709+++

- 10 premiers chiffres : base (peut contenir ID facture)
- 2 derniers chiffres : checksum (modulo 97)

Calcul checksum :
- base = 0041234567
- checksum = 0041234567 % 97 = 9 → 09
- OGM = +++004/1234/56709+++
```

### Décodage

```php
function decodeOGM($ogm) {
    // Nettoyer : "+++004/1234/56709+++" → "004123456709"
    $clean = preg_replace('/[^0-9]/', '', $ogm);

    if (strlen($clean) != 12) return false;

    $base = substr($clean, 0, 10);
    $checksum = (int) substr($clean, 10, 2);

    // Vérifier checksum
    $expected = $base % 97;
    if ($expected == 0) $expected = 97;

    if ($checksum != $expected) return false;

    return (int) $base; // Retourne l'ID facture
}
```

---

## API Ponto

### Endpoints utilisés

| Endpoint | Description |
|----------|-------------|
| `GET /` | Récupérer le schema API (liens) |
| `POST /oauth2/token` | Obtenir access token |
| `GET /accounts` | Liste des comptes bancaires |
| `GET /accounts/{id}/transactions` | Transactions d'un compte |

### Authentification

- OAuth2 Client Credentials
- Token valide 30 minutes
- Le module gère le cache et le refresh automatique

---

## Changelog

### Version 1.0.0
- Import des transactions Ponto
- Lettrage automatique (OGM, ref facture, IBAN+montant)
- Interface de lettrage manuel
- Support factures clients et fournisseurs
