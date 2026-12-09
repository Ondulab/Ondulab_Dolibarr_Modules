# Modules Dolibarr d'Ondulab

*Dolibarr ERP/CRM modules developed by [Ondulab](https://ondulab.com), a French non-profit
building the Sp3ctra instrument. Free software under the GNU GPL v3 or later. The modules
and their documentation are in French; most of them also ship English translations.*

Modules écrits ou adaptés par Ondulab pour sa propre instance Dolibarr (association loi
1901, comptabilité française). Ils sont publiés tels quels, dans l'espoir qu'ils servent
à d'autres.

## Modules

| Dossier | Rôle | Version | Origine |
|---|---|---|---|
| `ocrainvoice` | Import de factures fournisseurs par OCR IA (API Anthropic Claude) et relève d'une boîte mail | 1.3.0 | Ondulab |
| `wiwitbanksync` | Synchronisation bancaire Enable Banking (DSP2), PayPal et Stripe, lettrage automatique | 1.9.0 | Version modifiée de WiwitBankSync 1.8.2 (Wiwit) |
| `paypalsync` | Synchronisation des transactions PayPal par l'API REST | 1.0.0 | Ondulab |
| `boxtalship` | Affranchissement des expéditions via Boxtal : cotation, étiquette, suivi (non utilisé en production) | 1.0.0 | Ondulab |
| `totp2fa` | Double authentification TOTP (RFC 6238) | 1.5.2 | Version modifiée de TOTP 2FA (Gerrett84) |
| `totp2faenforce` | Rend la double authentification obligatoire | 1.0.0 | Ondulab |
| `roadmap` | Roadmap produit : Gantt, Kanban, phases, tâches, risques, PRD | 1.0.0 | Ondulab |
| `websitenews` | Actualités et galerie d'un site statique, publiées en JSON depuis Dolibarr (écrit pour ondulab.com) | 1.1.0 | Ondulab |

Chaque dossier contient son `README.md` (ou sa doc dans `doc/`) et son fichier de licence.
`tools/boxtal_mock/` contient un faux serveur Boxtal pour tester `boxtalship` sans compte.

## Installation

1. Copier le dossier du module dans `htdocs/custom/` de votre Dolibarr.
2. Accueil › Configuration › Modules : activer le module, puis ouvrir sa page de réglages.

Utilisés en production sur Dolibarr 24.0 avec PHP 8.4. Les versions minimales déclarées
par les modules vont de Dolibarr 14 à 21 et PHP 7.4.

## Avertissements

- Ces modules répondent aux besoins d'une petite association française : plan comptable
  français, libellés en français, choix d'interface assumés. Relisez le code avant de les
  mettre en production.
- Les clés d'API (Anthropic, PayPal, Stripe, Enable Banking, Boxtal) se saisissent dans les
  pages de réglages de Dolibarr et restent dans votre base ; aucune n'est fournie ici.
- Aucun support n'est garanti.

## Sécurité

Si vous trouvez une faille, signalez-la en privé (onglet *Security* du dépôt GitHub,
« Report a vulnerability ») plutôt que dans un ticket public.

## Licence

Copyright © 2024-2026 Ondulab et contributeurs.

Ces programmes sont des logiciels libres : vous pouvez les redistribuer et les modifier
selon les termes de la GNU General Public License publiée par la Free Software Foundation,
version 3 ou (à votre choix) toute version ultérieure. Ils sont distribués SANS AUCUNE
GARANTIE. Texte complet : fichier `LICENSE`.

### Œuvres de tiers

- **wiwitbanksync** : dérivé de WiwitBankSync 1.8.2, © 2025 Wiwit (<https://wiwit.be>),
  GPL-3.0-or-later. Version modifiée, ni publiée ni prise en charge par Wiwit : voir
  `wiwitbanksync/MODIFICATIONS.md`.
- **totp2fa** : dérivé de TOTP 2FA 1.5.2, © 2024 Gerrett84
  (<https://github.com/Gerrett84/dolibarr-totp-2fa>), GPL-3.0-or-later. Voir
  `totp2fa/MODIFICATIONS.md`.
- Ces modules s'exécutent dans [Dolibarr ERP/CRM](https://www.dolibarr.org)
  (GPL-3.0-or-later), qui n'est pas inclus ici. Le QR code de `totp2fa` est produit par la
  bibliothèque TCPDF fournie avec Dolibarr.

Dolibarr est une marque de l'association Dolibarr ; PayPal, Stripe, Boxtal, Enable Banking,
Anthropic et Claude sont des marques de leurs propriétaires respectifs. Ce projet n'est
affilié à aucun d'eux.
