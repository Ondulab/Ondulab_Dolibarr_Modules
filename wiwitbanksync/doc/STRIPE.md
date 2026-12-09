# Stripe dans le module

Ajout local (2026-12-08). Le solde Stripe (paiements par carte du site, licence Sp3ctra) passe par
le même lettrage, les mêmes règles et le même délettrage que les comptes bancaires, comme PayPal.
Le module Stripe de Dolibarr ne convient pas : il ne voit que les paiements faits depuis les pages
de paiement de Dolibarr, pas ceux du lien de paiement du site.

## Principe

- `class/stripebankapi.class.php` (`StripeBankApi`) lit `/v1/balance_transactions`, la liste de
  tout ce qui fait bouger le solde Stripe, et la présente au format du module. `BankSyncApi`
  aiguille les identifiants `st-…` vers elle.
- Compte : `st-live` (ou `st-test` avec une clé de test). Opération : `st-<id du mouvement>`,
  frais : `st-<id>-F`.
- Paiement : montant brut, libellé « Stripe paiement <client> <produit> <e-mail> » ; le produit
  vient de la session Checkout du lien de paiement. Ses frais : opération à part « Frais Stripe
  <id> <client> ». La règle `STRIPE_FRAIS` (bouton dans l'onglet Stripe, 6278 proposé) passe en
  charge tout ce qui commence par « Frais Stripe », y compris les frais facturés par Stripe
  (`stripe_fee`) et ceux d'un litige.
- Remboursement : « Stripe remboursement <client> <id du paiement> ».
- Versement vers la banque : « Stripe virement vers la banque po_… », daté du jour d'arrivée, avec
  l'IBAN du compte qui le reçoit (réglage « Compte qui reçoit les versements », automatique = le
  seul compte bancaire synchronisé par Enable Banking). Le lettrage en fait un virement interne
  avec l'arrivée sur ce compte (même montant, à 3 jours près).
- Seules les opérations dans la devise du compte Dolibarr sont importées (Stripe règle en euros).
- Première lecture : depuis la date de reprise, sinon tout l'historique (le compte Dolibarr part
  alors du même solde que Stripe). Lectures suivantes : depuis la précédente moins 30 jours
  (`WIWITBANKSYNC_ST_READ_UNTIL`) ; les doublons sont écartés par l'identifiant.

## Virements internes vers un compte synchronisé (correctif commun)

Le lettrage créait un virement « d'un seul côté » dès que l'IBAN de contrepartie désignait un
autre compte Dolibarr, même synchronisé par le module : la ligne écrite d'office n'était ensuite
jamais retrouvée par l'opération de ce compte, qui restait à lettrer (doublon). Depuis la 1.9.0,
vers un compte lié à Enable Banking, PayPal ou Stripe, il ne fait qu'une proposition et attend
l'opération de l'autre côté ; le virement à deux côtés se fait à la synchro de ce compte.

## Réglages

`WIWITBANKSYNC_ST_API_KEY` (chiffrée `dolcrypt:`), `WIWITBANKSYNC_ST_PAYOUT_ACCOUNT`,
`WIWITBANKSYNC_ST_FROM`, `WIWITBANKSYNC_ST_READ_UNTIL`, `WIWITBANKSYNC_ST_BALANCE(_DATE)`.
`WIWITBANKSYNC_ST_API_URL` remplace l'adresse de l'API (tests sur un faux serveur).

## Clé API

Tableau de bord Stripe › Développeurs › Clés API › « Créer une clé limitée », en lecture seule :

| Ressource | Accès | Sert à |
|---|---|---|
| Balance | Lecture | indispensable : solde et mouvements |
| Charges (et remboursements) | Lecture | nom et e-mail du client |
| Payouts | Lecture | date d'arrivée des versements |
| Checkout Sessions | Lecture | produit vendu |

Sans les trois dernières, les opérations arrivent quand même, avec des libellés plus pauvres
(« Tester la connexion » dit lesquelles manquent).

## Mise en service

1. Configuration WiwitBankSync › onglet Stripe : coller la clé, « Enregistrer », « Tester la
   connexion ».
2. « Créer le compte bancaire et le lier » (réf. STRIPE, compte comptable 5126 créé au plan s'il
   manque, même journal que PayPal), date vide pour tout l'historique.
3. « Créer la règle des frais » (6278).
4. « Synchroniser Stripe ». Ensuite, la tâche planifiée quotidienne le synchronise avec les autres.
5. Les ventes arrivent « à lettrer » : créer la facture client depuis la liste des transactions
   (ou une règle si toutes les ventes se ressemblent).
