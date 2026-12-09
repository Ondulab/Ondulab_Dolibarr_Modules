# Enable Banking, seul fournisseur bancaire

Modification locale du module Wiwit (1.8.2) : les opérations bancaires sont lues via Enable
Banking (DSP2, mode restreint, gratuit pour ses propres comptes). Ponto, le relais payant de
Wiwit et la page d'abonnement ont été retirés le 2026-10-28. Le lettrage, les règles et les
virements internes sont inchangés : seule la source des opérations a changé.

Une mise à jour du module par Wiwit écraserait cet ajout.

## Principe

- `class/enablebankingapi.class.php` reproduit l'interface historique du module, conçu pour
  Ponto (comptes, opérations paginées au format Ponto) : `PontoSync` (moteur de lettrage, nom
  conservé car les tâches planifiées l'appellent) n'a pas eu à changer.
- Compte : identifiant `eb-<IBAN>` dans l'extrafield `wiwit_ponto_account_id` (stable : l'uid
  Enable Banking change à chaque consentement). Table `llx_wiwitbanksync_ebaccount` (créée à la
  première utilisation si le module n'a pas été réactivé).
- Opération : identifiant `eb-<sha1(IBAN|date comptable|montant|libellé|rang)>`.
- Chaque synchronisation relit la fenêtre bornée (89 jours, ou à partir de la reprise après
  Ponto) en une seule lecture banque, sans filtre de date : les doublons sont écartés par
  l'identifiant.
- Bascule : à la liaison, `ponto_until` = jour de la dernière synchro Ponto du compte. Jusqu'à
  ce jour, une opération est ignorée s'il reste une ligne Ponto de même compte, date et montant
  (`PontoSync::isAlreadyImportedByPonto()`).
- Lancée par un utilisateur, la lecture envoie les en-têtes PSU (pas de limite). En tâche
  planifiée, la banque limite à 4 accès par jour et par compte : n'activer que la tâche
  quotidienne (« Full Sync »). Le solde n'est relu qu'en synchro manuelle.

## Mise en service

1. Control Panel Enable Banking : application de production (mode restreint), URL de retour
   affichée en haut de l'onglet Enable Banking, compte bancaire professionnel lié dans le panneau.
2. Déposer la clé privée `.pem` hors du dossier web, lisible par PHP seulement.
3. Configuration WiwitBankSync › onglet Enable Banking : identifiant d'application, chemin de la
   clé, banque, puis « Connecter » (comptes professionnels).
4. Lier le compte autorisé au compte Dolibarr (proposé par IBAN), délier les comptes encore
   liés à Ponto (section 4), puis « Synchroniser tous les comptes ».
5. « Supprimer les réglages Ponto » dans le même onglet (clé du relais Wiwit, tâche horaire).
