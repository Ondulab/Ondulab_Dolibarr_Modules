# PayPal dans le module

Ajout local (2026-10-28) : le compte PayPal passe par le même lettrage, les mêmes règles et le
même délettrage que les comptes bancaires. Il remplace la synchro du module PayPal Sync, qui
enregistrait les montants en dollars comme des euros et ne passait pas les frais.

## Principe

- `class/paypalbankapi.class.php` (`PaypalBankApi`) lit l'API REST Transaction Search de PayPal
  et présente les opérations au format du module, comme `EnableBankingAPI`.
- `class/banksyncapi.class.php` (`BankSyncApi`) aiguille d'après l'identifiant du compte :
  `eb-…` vers Enable Banking, `pp-…` vers PayPal. `PontoSync` et les écrans passent par lui.
- Compte : `pp-<numéro de compte PayPal>`. Opération : `pp-<id transaction>`, frais :
  `pp-<id transaction>-F`.
- Seules les opérations dans la devise du compte Dolibarr sont importées (transactions
  réussies uniquement). Un paiement en devise étrangère arrive par sa jambe de conversion,
  libellée avec le tiers, l'objet et le montant d'origine (ex. « JLCPCB … 250.00 USD »).
- Les frais sont une opération à part, « Frais PayPal <id> <tiers> ». La règle `PAYPAL_FRAIS`
  (bouton dans l'onglet PayPal) les passe en charge.
- La première synchro lit depuis la reprise, même ancienne (3 ans au plus), sinon les 90
  derniers jours ; les suivantes relisent depuis la précédente moins 30 jours
  (`WIWITBANKSYNC_PP_READ_UNTIL`). Tranches de 31 jours (limite de l'API), jusqu'à 3 h avant
  l'heure courante (délai d'indexation de PayPal).
- Bascule : les transactions déjà passées par PayPal Sync (`llx_paypalsync_log`) ne sont jamais
  importées. Reprise (`WIWITBANKSYNC_PP_FROM`) au jour de la dernière transaction PayPal Sync,
  sinon au dernier jour importé par Ponto ; ce jour-là passe par le même contrôle que pour
  Enable Banking (`PontoSync::isAlreadyImportedByPonto()`).
- La liaison arrête la tâche planifiée de PayPal Sync. Le module PayPal Sync est à désactiver
  ensuite (son historique reste en base).

## Réglages

`WIWITBANKSYNC_PP_CLIENT_ID`, `WIWITBANKSYNC_PP_CLIENT_SECRET` (chiffré `dolcrypt:`),
`WIWITBANKSYNC_PP_SANDBOX`, `WIWITBANKSYNC_PP_ACCOUNT` (lu à l'API), `WIWITBANKSYNC_PP_FROM`,
`WIWITBANKSYNC_PP_READ_UNTIL`, `WIWITBANKSYNC_PP_BALANCE(_DATE)`. `WIWITBANKSYNC_PP_API_URL` remplace l'adresse de l'API
(tests sur un faux serveur).

## Mise en service

1. Configuration WiwitBankSync › onglet PayPal : « Reprendre les identifiants de PayPal Sync »,
   puis « Tester la connexion » (lit le numéro de compte).
2. « Créer la règle des frais » (compte 627 proposé).
3. Lier le compte PAYPAL (date vide : reprise calculée), puis « Synchroniser PayPal ».
4. Désactiver le module PayPal Sync.
5. Virements PayPal → banque : l'opération PayPal n'a pas d'IBAN de contrepartie. Pour que le
   lettrage les rapproche seul de l'arrivée sur le compte bancaire, saisir dans la fiche du
   compte Dolibarr PAYPAL l'IBAN qu'affiche le relevé bancaire pour ces virements.
