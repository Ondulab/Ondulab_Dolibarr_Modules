# Module WebsiteNews — Actualités et galerie du site ondulab.com

Module Dolibarr permettant à un utilisateur **non technique** d'alimenter la
page [Actualités](https://ondulab.com/actualites.html) et la page
[Galerie](https://ondulab.com/galerie.html) du site, sans toucher
au code ni passer par un déploiement Git.

## Principe

Le module suppose que Dolibarr et le site statique sont sur le **même
hébergement** : PHP doit pouvoir écrire dans l'arborescence du site.

À chaque enregistrement d'une actualité, le module :

1. écrit `data/news/actualites.json` à la racine du site (écriture atomique
   tmp + rename) ;
2. redimensionne et copie l'image uploadée dans
   `assets/images/news/uploads/` ;
3. le site (`actualites.html`) charge ce JSON côté client et reconstruit les
   tuiles. Si le JSON est absent, la page retombe sur les tuiles statiques
   codées en dur → **aucun risque de page blanche**.

Si le site est déployé par Git, ces chemins doivent être **ignorés par Git**
côté site, pour qu'un déploiement ne les écrase pas.

## Fonctionnalités

- Saisie bilingue FR/EN — **l'anglais est optionnel** (repli automatique sur
  le français à la publication) ;
- Champs : titre, description, catégorie (Résidence, Exposition,
  Événement, Distinction, Atelier, Performance, Autre…), statut
  (À venir / En cours / Réalisé) qui pilote les filtres de la page, badge
  personnalisé (ex : « Programmation »), dates début/fin avec texte
  d'affichage auto-généré ou personnalisé, lien « En savoir plus », image ;
- **Une seule actu « à la une »** : cocher la case retire automatiquement
  l'ancienne ;
- Image : JPG/PNG/WebP jusqu'à 12 Mo, **redimensionnée automatiquement**
  (1600 px de large max, JPEG qualité 82) — recommandation affichée dans le
  formulaire : 16:9, 1600 × 900 px, minimum 800 px de large ;
- Brouillon / En ligne, ordre d'affichage manuel, bouton « Republier le
  site », lien direct vers la page publique.

## Galerie (albums) — depuis la 1.1.0

La page Galerie du site est pilotée par des **albums** (photos uploadées +
vidéos YouTube/Vimeo par URL), publiés dans `data/galerie/albums.json`
et `assets/images/galerie/uploads/` à la racine du site (ignorés par Git
côté site, comme les actus) :

- un album = titre FR/EN, description courte, couverture (sinon la première
  photo), médias ordonnés avec légendes FR/EN facultatives ;
- **lien actu ⇄ album** : la fiche actualité propose un menu « Album lié » ;
  la tuile de l'actu affiche alors « Voir la galerie → » vers
  `galerie.html#slug-de-l-album` ;
- **album non répertorié** (case « Visible dans la galerie » décochée) :
  absent des filtres de la page Galerie mais accessible par son lien direct —
  idéal pour un reportage lié à une seule actu. Ce n'est pas un contenu
  privé (le JSON reste public) ;
- les vidéos ne sont **pas hébergées sur le serveur** : seule l'URL
  YouTube/Vimeo est stockée, la lecture se fait dans la lightbox du site ;
- suppression d'un album = suppression de ses médias uploadés (les images
  versionnées du dépôt du site, elles, ne sont jamais supprimées) ;
- migration 1.1.0 (tables des albums, colonne `fk_album`) : jouée à
  l'activation ou à la réactivation du module.

## Installation

1. Copier `websitenews/` dans `htdocs/custom/` ;
2. Dolibarr → Accueil → Configuration → Modules → activer
   **Actualités du site** (la table `llx_websitenews` est créée à
   l'activation) ;
3. Vérifier la configuration : menu module → ⚙ Configuration
   (chemins cibles + diagnostics écriture/GD) ;
4. Donner le droit « Créer / Modifier / Publier » aux utilisateurs concernés.

Côté site, le rendu dynamique est fait en JavaScript à partir des JSON
publiés (pour ondulab.com : `assets/js/news-page.js` et
`assets/js/galerie-page.js`).

## Modifier les menus (dont leur icône)

Les entrées de menu sont copiées du descripteur vers la table `llx_menu`
**au moment de l'activation** — les modifier dans
`core/modules/modWebsiteNews.class.php` ne change donc rien tant que le
module n'est pas désactivé puis réactivé (Configuration → Modules).

C'est le cas de l'icône : elle vient de la clé `'prefix'` de l'entrée de
menu, pas de `$this->picto`. Sans `prefix`, Dolibarr affiche l'icône
générique. Le menu haut accepte du HTML (`<span class="fas fa-newspaper
fa-fw"></span>`), les menus de gauche acceptent aussi la forme courte
(`fa-list`).

Désactiver/réactiver **ne supprime pas la table** `llx_websitenews` : les
actualités saisies sont conservées. En revanche les constantes de
configuration et les **permissions utilisateurs sont réinitialisées** —
pensez à revérifier les droits après l'opération.

## Configuration (constantes)

| Constante                  | Défaut                          | Rôle |
|----------------------------|---------------------------------|------|
| `WEBSITENEWS_SITE_ROOT`    | parent de la racine Dolibarr    | Racine du site sur le serveur |
| `WEBSITENEWS_JSON_RELPATH` | `data/news/actualites.json`     | Fichier JSON publié |
| `WEBSITENEWS_IMG_RELDIR`   | `assets/images/news/uploads`    | Répertoire des images uploadées |
| `WEBSITENEWS_IMG_MAXWIDTH` | `1600`                          | Largeur max (px) |
| `WEBSITENEWS_IMG_QUALITY`  | `82`                            | Qualité JPEG |

## Format du JSON publié

```json
{
  "generated": "2026-07-30T12:00:00",
  "source": "dolibarr/websitenews",
  "items": [
    {
      "slug": "marciac-2026",
      "status": "upcoming",
      "featured": true,
      "category": { "code": "residency", "fr": "Résidence", "en": "Residency" },
      "badge":    { "fr": "À venir", "en": "Upcoming" },
      "title":    { "fr": "…", "en": "…" },
      "body":     { "fr": "…", "en": "…" },
      "date":     { "iso": "2026-06-22", "fr": "22 juin – 4 juillet 2026", "en": "June 22 – July 4, 2026" },
      "image":    { "src": "assets/images/news/news-marciac.jpg", "alt": { "fr": "…", "en": "…" } },
      "link":     { "url": "https://…", "label": { "fr": "En savoir plus →", "en": "Learn more →" } }
    }
  ]
}
```

Tous les champs `en` sont garantis non vides (repli sur le français à la
publication) : le JS du site n'a aucune logique de fallback à gérer.

## Licence

© 2026 Ondulab. GNU General Public License version 3 ou ultérieure : voir `LICENSE`.
