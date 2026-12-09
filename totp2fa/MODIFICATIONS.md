# Version modifiée de TOTP 2FA

Ce module est une **version modifiée** de TOTP 2FA 1.5.2 de Gerrett84
(<https://github.com/Gerrett84/dolibarr-totp-2fa>, commit `2db1959`), publié sous
licence GNU GPL version 3 ou ultérieure.

- Œuvre d'origine : © 2024 Gerrett84, GPL-3.0-or-later (notice d'origine : `LICENSE`).
- Modifications : © 2026 Ondulab, mêmes conditions de licence.
- Texte complet de la licence : fichier `COPYING`.

## Modifications (2026-11-08)

- **Ajouté** `langs/fr_FR/totp2fa.lang` : traduction française complète (toutes les
  clés de en_US et de de_DE, le fichier anglais d'origine étant incomplet).
- **Modifié** `class/user2fa.class.php` : les trois e-mails du module (dont l'alerte
  « tentatives 2FA échouées », écrite en dur en allemand dans l'original) passent par
  les traductions, dans la langue du compte, sinon celle de l'instance, sinon en_US.

Le correctif est aussi disponible sous forme de patch appliqué à l'archive d'origine.
