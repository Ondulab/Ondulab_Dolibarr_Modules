# TOTP 2FA Enforce — module Dolibarr

Rend la double authentification **obligatoire** pour les comptes Dolibarr. Le module
TOTP 2FA (Gerrett84) permet de s'inscrire mais n'oblige personne à le faire : un
compte non inscrit se connecte avec son seul mot de passe.

## Fonctionnement

- Dépend du module TOTP 2FA (`modTOTP2FA`) ; hooks `main` et `login`.
- Tant qu'un utilisateur connecté n'a pas de 2FA actif, chaque page le renvoie vers
  l'écran d'inscription de TOTP 2FA (`custom/totp2fa/user_setup.php`) ; seules cette
  page et la déconnexion restent accessibles. Une fois inscrit, c'est mémorisé en session.
- Dispense : constante `TOTP2FAENFORCE_EXEMPT_LOGINS` (logins séparés par des virgules,
  vide par défaut).
- Les clés API ne sont pas concernées (pas de session) : protégez-les à part.

## Installation

Copier `totp2faenforce/` dans `htdocs/custom/`, activer TOTP 2FA puis ce module.

## Licence

© 2026 Ondulab. GNU General Public License version 3 ou ultérieure : voir `LICENSE`.
