# Version modifiée de WiwitBankSync

Ce module est une **version modifiée** de WiwitBankSync 1.8.2, publié par Wiwit
(<https://wiwit.be>) sous licence GNU GPL version 3 ou ultérieure. Il n'est ni
publié ni pris en charge par Wiwit : merci de ne pas leur signaler les problèmes
de cette version.

- Œuvre d'origine : © 2025 WiwitBankSync Module (Wiwit), GPL-3.0-or-later.
- Modifications : © 2026 Ondulab et Patrick Reybaud, mêmes conditions de licence.
- Texte de la licence : fichier `LICENSE`.

## Modifications (octobre à décembre 2026)

Le détail fonctionnel et ses raisons sont dans `doc/CORRECTIFS_LOCAUX.md`,
`doc/ENABLE_BANKING.md`, `doc/PAYPAL.md` et `doc/STRIPE.md`.

En résumé :

- **Source des opérations** : Ponto et le relais payant de Wiwit sont remplacés par
  Enable Banking (DSP2, 2026-10-28) ; PayPal (2026-10-28) et Stripe (2026-12-08)
  passent par le même lettrage que les comptes bancaires.
- **Lettrage** : montant contrôlé sur le reste à payer, paiements en devise,
  paiements par carte à référence tronquée, avoirs fournisseurs, écritures déjà
  saisies, traitement chronologique.
- **Délettrage** et « Ne plus ignorer » ajoutés.
- **Sécurité** : jetons CSRF sur les actions, retour d'abonnement lié à la session
  (2026-10-23).

### Fichiers ajoutés

`admin/enablebanking.php`, `admin/paypal.php`, `admin/stripe.php`,
`class/banksyncapi.class.php`, `class/enablebankingapi.class.php`,
`class/paypalbankapi.class.php`, `class/stripebankapi.class.php`,
`sql/llx_wiwitbanksync_ebaccount.sql`, `sql/llx_wiwitbanksync_ebaccount.key.sql`,
`doc/CORRECTIFS_LOCAUX.md`, `doc/ENABLE_BANKING.md`, `doc/PAYPAL.md`, `doc/STRIPE.md`.

### Fichiers modifiés

`accounts.php`, `admin/about.php`, `admin/setup.php`, `bankaccount_ponto.php`,
`class/pontosync.class.php`, `core/modules/modWiwitBankSync.class.php`, `index.php`,
`langs/en_US/wiwitbanksync.lang`, `langs/fr_FR/wiwitbanksync.lang`,
`lib/wiwitbanksync.lib.php`, `transaction_match.php`, `transactions_list.php`.

### Fichiers retirés

`admin/subscription.php` (abonnement au relais Wiwit), `class/pontoapi.class.php` (client Ponto).
