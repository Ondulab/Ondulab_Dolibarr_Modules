# 💳 PayPal Sync - Module Dolibarr

Synchronisation automatique des transactions PayPal dans Dolibarr via l'API REST PayPal (Transaction Search v1).

**Version** : 1.0.0  
**Auteur** : Ondulab  
**Licence** : GPLv3+  
**Compatibilité** : Dolibarr ≥ 16.0, PHP ≥ 7.4

## ✨ Fonctionnalités

- 🔄 **Synchronisation manuelle** : choisissez une période et importez les transactions
- ⏰ **Synchronisation automatique** : tâche cron quotidienne (dernières 48h)
- 🔍 **Détection des doublons** : basée sur l'ID transaction PayPal
- 📋 **Historique complet** : log de toutes les transactions synchronisées
- 💱 **Multi-devises** : EUR, USD, GBP et autres
- 🔐 **OAuth2** : authentification sécurisée via Client ID / Secret
- 📊 **Intégration bancaire** : transactions enregistrées dans le compte PAYPAL de Dolibarr

## 📦 Installation

1. Copiez le dossier `paypalsync/` dans `/htdocs/custom/` de votre Dolibarr
2. Activez le module dans **Configuration → Modules → PayPal Sync**
3. Configurez les identifiants API REST dans la page de configuration

## ⚙️ Configuration

### Obtenir les identifiants API REST PayPal

1. Allez sur [developer.paypal.com/dashboard](https://developer.paypal.com/dashboard/)
2. Connectez-vous avec votre compte PayPal Business
3. **Apps & Credentials** → **Live** → **Create App**
4. Nommez l'application "Dolibarr Sync"
5. Cochez la permission **"Transaction Search"**
6. Copiez le **Client ID** et **Secret**

### Dans Dolibarr

1. **Configuration → Modules → PayPal Sync → ⚙️**
2. Renseignez le Client ID et Client Secret
3. Sélectionnez le compte bancaire PAYPAL
4. Testez la connexion
5. Lancez une première synchronisation

## 🔄 Utilisation

### Synchronisation manuelle
- Menu **Banque → PayPal Sync → Synchroniser**
- Sélectionnez la période → cliquez "Lancer"

### Synchronisation automatique (cron)
- Activez la tâche planifiée dans **Configuration → Tâches planifiées**
- Le cron synchronise les dernières 48h chaque jour

### Historique
- Menu **Banque → PayPal Sync → Historique**
- Voir toutes les transactions importées

## 📁 Structure

```
paypalsync/
├── admin/
│   ├── setup.php          # Page de configuration
│   └── about.php          # Page à propos
├── class/
│   └── paypal_api.class.php  # Client API PayPal REST
├── core/modules/
│   └── modPaypalSync.class.php  # Descripteur module
├── css/
│   └── paypalsync.css     # Styles
├── langs/
│   ├── fr_FR/paypalsync.lang
│   └── en_US/paypalsync.lang
├── lib/
│   └── paypalsync.lib.php # Fonctions utilitaires
├── sql/
│   ├── llx_paypalsync_log.sql      # Table de log
│   └── llx_paypalsync_log.key.sql  # Index
├── sync.php               # Page de synchronisation
├── log.php                # Page d'historique
└── README.md
```

## 🔧 API PayPal utilisée

- **Endpoint** : `GET /v1/reporting/transactions`
- **Auth** : OAuth2 (Client Credentials)
- **Données** : transaction_info, payer_info, cart_info
- **Historique** : jusqu'à 3 ans en arrière
- **Délai** : ~3h entre transaction et disponibilité API

## Licence

© 2026 Ondulab. GNU General Public License version 3 ou ultérieure : voir `LICENSE`.
