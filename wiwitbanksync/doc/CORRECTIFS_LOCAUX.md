# Modifications locales du module Wiwit 1.8.2

Le module livré par Wiwit a été modifié pour Ondulab. Une mise à jour Wiwit écraserait tout
ce qui suit : ne pas l'installer sans reporter ces changements.

## Fonctions ajoutées

- **Délettrage** (`PontoSync::unreconcileTransaction()`, bouton « Délettrer » de la liste) :
  supprime le paiement ou l'écriture créés par le lettrage et remet l'opération en attente.
  Factures soldées rouvertes avant suppression du paiement ; lignes rapprochées ou déjà
  comptabilisées refusées (protections Dolibarr) ; virement interne : les deux lignes, y compris
  la contrepartie d'un virement saisi d'un seul côté.
- **Ne plus ignorer** (`unignoreTransaction()`).
- **Enable Banking** à la place de Ponto : voir `ENABLE_BANKING.md`.
- **PayPal** par l'API PayPal, avec le même lettrage que la banque (2026-10-28) : voir `PAYPAL.md`.
- **Stripe** par l'API Stripe (solde, paiements, frais, versements), même lettrage (2026-12-08,
  version 1.9.0) : voir `STRIPE.md`. Avec lui, plus de virement interne « d'un seul côté » vers un
  compte synchronisé par le module (doublon évité, voir `STRIPE.md`).

## Retiré (2026-10-28)

- Ponto et le relais payant de Wiwit : `class/pontoapi.class.php`, page d'abonnement
  `admin/subscription.php`, réglages Ponto de la page Paramètres, autorisation et
  réautorisation Ponto, tâche planifiée horaire. Libellés et menus reformulés (« Synchro
  bancaire »). Les données importées par Ponto (colonne `ponto_id`) sont conservées.

## Corrections

- CSRF (2026-10-23) : retour d'abonnement lié à la session, confirmations Dolibarr.
- Paiements en devise : le montant du relevé est passé dans la devise du compte bancaire
  (`setPaymentAmounts()`). Wiwit le mettait dans `multicurrency_amounts`, que Dolibarr lit comme
  un montant dans la devise de la facture : une facture en USD recevait un paiement reconverti
  (ligne bancaire fausse).
- Lettrage automatique : le montant doit solder exactement le **reste à payer** (paiements,
  acomptes et avoirs déduits, `amountMatchesRemainToPay()`). Wiwit acceptait aussi le total TTC
  (repaiement d'une facture partiellement payée) et, pour une référence fournisseur trouvée dans
  le libellé, ne vérifiait aucun montant.
- Délettrage d'une opération diverse : la ligne bancaire est supprimée avec le paiement
  (`PaymentVarious::delete()` ne le fait pas).
- Une opération délettrée n'est plus relettrée automatiquement à la synchro suivante (marque
  `unreconciled`, `PontoSync::MATCH_INFO_UNRECONCILED`) : seul un lettrage manuel la reprend.
- Lettrage des paiements par carte (2026-11-05). Certaines banques ne donnent ni IBAN ni nom de
  contrepartie et tronquent la référence (« WIWIT* FA2605-00 » pour FA2605-0054) : aucune des
  méthodes de Wiwit ne pouvait s'appliquer, et le critère « Nom contrepartie » de l'onglet
  Synchro bancaire du tiers n'était jamais lu. Ajouts dans `PontoSync` :
  - niveau 2 bis `findSupplierInvoiceByTruncatedRef()` : un fragment du libellé (≥ 6 caractères,
    avec un chiffre) qui est le début d'une référence fournisseur impayée, montant = reste à payer ;
    plusieurs candidates → la plus proche de la date de l'opération, proposée sans lettrage auto ;
  - critère « nom » dans `findThirdPartyByTransaction()` : valeur cherchée en début de mot dans le
    nom de contrepartie et le libellé (majuscules sans accent), le critère le plus long l'emporte ;
    le tiers est reconnu mais la facture n'est lettrée automatiquement que si elle est seule à
    solder le montant et date d'au plus 90 jours avant (7 jours après) l'opération, et si le
    critère a le lettrage auto activé (`findInvoiceByThirdPartyCriteria()`, commun client et
    fournisseur, remplace les deux blocs « niveau 3 » qui prenaient la plus ancienne facture) ;
  - badges REF~, IBAN, SEPA, NOM dans la liste (`suggested_match_info` = méthode).
  - `autoReconcilePendingTransactions()` traite les opérations en attente par ordre chronologique
    (Wiwit : de la plus récente à la plus ancienne, un débit de juin prenait la facture d'avril).
  - remboursement d'un avoir fournisseur (crédit en banque) : `findSupplierCreditNoteMatch()`, tenté
    après les documents clients ; l'avoir est reconnu par sa référence ou celle de la facture corrigée
    (entière ou tronquée) dans le libellé, sinon par un critère du tiers ; `reconcileWithInvoice()`
    enregistre un paiement négatif sur tout avoir (type 2), Dolibarr crée la ligne bancaire de signe
    opposé. Avant, tout crédit était cherché parmi les factures clients seulement.
  - écriture bancaire déjà saisie (paiement de note de frais, saisie manuelle) : `findExistingBankLine()`
    (même compte, même montant, ±10 jours, pas créée par le module d'après `moduleBankLineIds()`,
    une seule candidate) et `linkToExistingBankLine()` → `reconcile_type = bank_line`,
    `fk_reconcile_id = llx_bank.rowid`, rien n'est créé ; délettrage = simple remise en attente.
    Tenté avant les virements internes.
  Non traité : le lettrage n'est tenté qu'à l'import, en fin de synchro et par « Redétecter »,
  jamais à la validation d'une facture.
