# Module BoxtalShip — affranchissement des expéditions via Boxtal

Module Dolibarr (≥ 20, testé en 24.0.1) qui achète l'étiquette de transport
d'une expédition depuis sa fiche, via l'API de [Boxtal](https://www.boxtal.com)
(comparateur-expéditeur : Colissimo, Mondial Relay, Chronopost, UPS, DHL,
FedEx, DPD…), **en France et à l'international** depuis la France.
Pas d'abonnement ni de contrat transporteur : Boxtal facture chaque étiquette
à son tarif négocié, par prélèvement mensuel.

## Ce que fait le module

Sur la fiche d'une **expédition validée**, un bouton **« Affranchir avec Boxtal »**
ouvre un parcours en trois étapes :

1. **Destinataire et colis** — pré-remplis depuis le contact de livraison (sinon
   le tiers), le poids et les dimensions de l'expédition (sinon les valeurs par
   défaut du module), la valeur = total TTC de la commande d'origine. Pays au
   choix dans la liste Dolibarr ; état ou province pour les États-Unis et le
   Canada ; téléphone au format international hors de France (`00…` est
   converti en `+…`). Case **Assurance Boxtal** (ad valorem sur la valeur
   déclarée).
   **Hors du territoire douanier de l'UE** (drapeau « UE » du dictionnaire des
   pays : Suisse, Royaume-Uni, Norvège, États-Unis, DOM-TOM…), un bloc
   **Déclaration douanière** apparaît : motif (vente, cadeau, retour,
   réparation, échantillon…) et marchandises pré-remplies depuis les lignes
   produits de l'expédition (services exclus) — libellé (anglais si la fiche
   produit en a un), quantité, valeur unitaire HT remise déduite, poids
   unitaire, **nomenclature douanière** et **pays d'origine** de la fiche
   produit. La valeur déclarée du colis devient le total des marchandises.
2. **Choix de l'offre** — cotation Boxtal en direct : transporteur, service,
   dépôt (bureau de poste, point relais, enlèvement), livraison (domicile ou
   point relais), dates, prix TTC et HT, triés du moins cher au plus cher ;
   prix de l'assurance par offre si elle est demandée.
3. **Confirmation** — récapitulatif ; pour une livraison en point relais, liste
   des points proches du destinataire. « Confirmer et acheter l'étiquette »
   commande le transport chez Boxtal.

Ensuite, automatiquement :

- l'**étiquette PDF** est téléchargée et rangée avec les documents de
  l'expédition (`documents/expedition/sending/<ref>/Etiquette_Boxtal_<ref>_<commande>.pdf`),
  donc visible dans la section « Documents » de la fiche ; hors UE, la
  **facture pro forma** générée par Boxtal (`Proforma_Boxtal_…`) et, avec La
  Poste en production, le **CN23** (`CN23_Boxtal_…`) sont rangés à côté ; s'ils
  arrivent après l'étiquette, « Actualiser le suivi » ou la tâche planifiée
  les récupèrent (pendant 7 jours, durée de validité des liens Boxtal) ;
- le **numéro de suivi** est reporté dans le champ « N° de suivi » de
  l'expédition (et le mode d'expédition Dolibarr s'il était vide : Colissimo
  Suivi, Chronopost, UPS…) ;
- un bloc **« Affranchissement Boxtal »** sur la fiche affiche l'offre, le prix,
  l'état de la commande, le point relais, le suivi harmonisé (annoncé, pris en
  charge, en transit, livré…) avec le lien de suivi du transporteur.

Boutons supplémentaires sur la fiche : **Étiquette Boxtal** (ouvre le PDF),
**Récupérer l'étiquette** (si Boxtal ne l'avait pas encore produite),
**Actualiser le suivi**, **Annuler l'affranchissement** (tant que le colis n'a
pas été remis au transporteur ; Boxtal rembourse par avoir).

Une **tâche planifiée** (toutes les 2 h) relit le suivi des affranchissements
non terminés et récupère les étiquettes et documents douaniers manquants.

## Comptes Boxtal

1. Créer un compte Boxtal professionnel, puis, sur <https://developer.boxtal.com>
   (menu *Applications › Nouvelle application*), **deux applications** : une de
   type **API v3** (commande, étiquette, suivi, points relais) et une de type
   **API v1** (cotation, que Boxtal ne propose pas encore en v3). Chacune a sa
   clé d'accès et sa clé secrète ; les champs v1 vides, la cotation reprend les
   clés v3. Facultatif : une troisième application de type **Composant carte**
   affiche la carte Boxtal des points relais à l'étape de confirmation (le point
   cliqué sur la carte est coché dans la liste ; sans ces clés, liste seule).
2. **Production** : la commande par API exige le **paiement différé par
   prélèvement** sur le compte Boxtal (contact de facturation enregistré en
   société, puis *Préférences de facturation › Moyen de paiement*).
3. **Essais** : créer un compte séparé sur l'**environnement de test** Boxtal,
   dont l'appli Développeur est <https://developer.boxtal.build> (mêmes deux
   applications), et utiliser ses clés avec la
   case « Bac à sable » cochée : rien n'est facturé, les étiquettes sont
   générées, le suivi est simulé. Les clés d'un compte de test ne marchent
   qu'en bac à sable, et inversement.

## Installation

1. Copier `boxtalship/` dans `htdocs/custom/`.
2. Configuration › Modules : activer **Affranchissement Boxtal** (dépend du
   module Expéditions).
3. Configuration du module : clés v3 et v1, bac à sable, expéditeur (vide = fiche
   société ; prénom, nom et téléphone sont exigés par Boxtal), colis par
   défaut, **catégorie de contenu** (bouton « Tester la connexion » charge la
   liste), format d'étiquette (A4 ou 10 × 15 cm), motif douanier par défaut,
   assurance cochée par défaut.
   Pour l'international, renseigner sur les fiches produits la
   **Nomenclature douanière** (code SH, ex. 8518100000 pour un microphone),
   le **Pays d'origine** et le poids.
4. Droits : *Voir les affranchissements* et *Affranchir / annuler*.
5. Activer la tâche planifiée « BoxtalShip - Actualisation du suivi » si le
   cron Dolibarr est en place.

## Contenu

| Fichier | Rôle |
|---|---|
| `core/modules/modBoxtalShip.class.php` | descripteur (n° 610400), constantes, droits, hook `expeditioncard`, cron |
| `class/boxtalapi.class.php` | client HTTP : cotation (API v1 XML), commande, documents, suivi, points relais, catégories (API v3 JSON) |
| `class/boxtalshipment.class.php` | enregistrement `llx_boxtalship_order`, pré-remplissage depuis l'expédition, étiquette, suivi, annulation, cron |
| `class/actions_boxtalship.class.php` | boutons et bloc d'état sur la fiche expédition |
| `label.php` | parcours d'affranchissement + actions des boutons |
| `admin/setup.php` | configuration |
| `sql/` | table `llx_boxtalship_order` |

## Tests sans compte Boxtal

Un faux serveur, hors module, imite l'API : `tools/boxtal_mock/mock.php` dans le
dépôt public des modules (`scripts/boxtal_mock/mock.php` dans le dépôt d'Ondulab).

```bash
php -S localhost:8098 tools/boxtal_mock/mock.php
```

puis, dans la configuration du module (section Avancé) : URL API v3
`http://localhost:8098/shipping`, URL API v1 `http://localhost:8098/api/v1`,
clés quelconques non vides, bac à sable coché. Le faux serveur renvoie trois
offres en France, des offres internationales ailleurs (plus Mondial Relay
Europe dans l'UE), un prix d'assurance si demandé ; hors UE il refuse une
commande sans déclaration douanière complète et sert une facture pro forma
avec l'étiquette (comme le bac à sable Boxtal, sans CN23). Il fait passer la commande à CONFIRMED, refuse la première demande de
documents (comme Boxtal juste après la commande), puis sert une étiquette
PDF ; le suivi avance d'un cran à chaque lecture (annoncé → pris en charge →
en transit → livré).

## Limites connues

- Un seul colis par expédition, pas d'enlèvement à domicile particulier.
- Expéditeur en France (offres Boxtal France) ; envoi vers tous les pays
  desservis par Boxtal.
- Le CN23 n'existe qu'en production et avec La Poste (Colissimo, Delivengo) ;
  les autres transporteurs n'ont que la facture pro forma ou une déclaration
  électronique.
- Les droits et taxes à destination restent à la charge du destinataire
  (pas d'option DDP).
- Pas de webhooks : le suivi se met à jour par le bouton ou la tâche planifiée.
- Boxtal n'a pas de cotation en API v3 : la cotation passe par l'API v1
  (XML), avec les mêmes clés. Les champs de la commande v3 (douane,
  assurance, état) suivent la spécification OpenAPI 3.1.0 publiée par Boxtal.

## Licence

© 2026 Ondulab. GNU General Public License version 3 ou ultérieure : voir `LICENSE`.
