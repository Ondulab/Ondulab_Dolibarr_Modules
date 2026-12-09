# Module Roadmap — Dolibarr (Sp3ctra)

> Portage complet du module Roadmap de l'intranet Sp3ctra vers Dolibarr.
> Thème Jira dark · Gantt · Kanban · Multi-roadmap · Liaison Produit

---

## 📋 Fonctionnalités

- **Multi-roadmap** : créez autant de roadmaps que nécessaire
- **PRD intégré** : un Product Requirements Document éditable par roadmap
  (sections, fields, user stories, personas, specs, checklists, hors-scope) —
  format JSON 100 % compatible avec l'intranet Sp3ctra
- **Association Produit** : chaque roadmap est liée à un produit Dolibarr
- **Vue Liste + Gantt** : timeline sur la période de la roadmap
- **Vue Kanban** : drag & drop, filtres stream + work item
- **Phases/Streams** : CRUD complet, réordonnancement ↑↓
- **Work Items** : groupement hiérarchique de tâches
- **Tasks** : slider de progression, statuts (todo/in_progress/done/blocked), types (Task/Bug/Spike/Improvement), notes, déplacement entre Work Items
- **Registre des Risques** : probabilité, impact, mitigation
- **Auto-save** : sauvegarde automatique 1,5s après chaque modification
- **Import/Export JSON** : compatible avec le format intranet Sp3ctra
- **Mode lecture seule** : respect des droits Dolibarr

---

## 🗂️ Structure du module

```
roadmap/
├── core/modules/
│   └── modRoadmap.class.php          ← Descripteur (menus, droits, SQL)
├── class/
│   ├── roadmap.class.php              ← ORM principal (CRUD, fetchAll, getProgress)
│   └── prd.class.php                  ← ORM PRD (1 PRD ↔ 1 Roadmap)
├── sql/
│   ├── llx_roadmap.sql                ← Table principale
│   ├── llx_roadmap.key.sql            ← Index
│   ├── llx_roadmap_phase.sql          ← Phases/Streams
│   ├── llx_roadmap_workitem.sql       ← Work Items
│   ├── llx_roadmap_task.sql           ← Tasks
│   ├── llx_roadmap_risk.sql           ← Risques
│   ├── llx_roadmap_prd.sql            ← PRD (Product Requirements Document)
│   └── llx_roadmap_prd.key.sql        ← Index PRD
├── langs/fr_FR/
│   └── roadmap.lang                   ← Traductions FR
├── lib/
│   └── roadmap.lib.php                ← Onglets fiche (Roadmap + PRD)
├── admin/
│   └── setup.php                      ← Page configuration admin
├── css/
│   ├── roadmap.css                    ← Thème Jira dark (scopé #roadmap-app)
│   └── prd.css                        ← Thème PRD (scopé #prd-app)
├── js/
│   ├── roadmap.js                     ← SPA (Gantt, Kanban, CRUD)
│   └── prd.js                         ← SPA PRD (sections, US, personas, specs)
├── api/
│   ├── roadmap_data.php               ← REST API JSON ↔ MySQL (roadmap)
│   └── prd_data.php                   ← REST API JSON ↔ MySQL (PRD)
├── roadmap_card.php                   ← Fiche Roadmap
├── roadmap_prd.php                    ← Fiche PRD (onglet)
├── roadmap_list.php                   ← Liste des roadmaps
├── roadmap_card.php                   ← Fiche roadmap (SPA)
└── README.md                          ← Ce fichier
```

---

## 🚀 Installation

### 1. Copier le module

```bash
cp -r roadmap /path/to/dolibarr/htdocs/custom/roadmap/
```

### 2. Activer le module dans Dolibarr

1. **Administration** → **Modules/Applications**
2. Chercher "**Roadmap**" dans la section "Autres"
3. Cliquer sur **Activer**

Le module crée automatiquement les 5 tables MySQL lors de l'activation.

### 3. Attribuer les droits

1. **Administration** → **Utilisateurs** → _votre utilisateur_
2. Onglet **Droits** → section **Roadmap**
3. Cocher `Lire` et `Créer/Modifier`

---

## 🔄 Import d'une roadmap existante

1. Créer une nouvelle roadmap : **Roadmap** → **Nouvelle roadmap**
2. Sur la fiche, cliquer **↑ Import**
3. Charger un fichier JSON au format du module (celui que produit **↓ Export**)

---

## 🏗️ Architecture technique

### Base de données

```
llx_roadmap              (id, ref, label, fk_product, timeline_start, timeline_end, status)
  └── llx_roadmap_phase  (fk_roadmap, label, color, date_start, date_end, position)
        └── llx_roadmap_workitem (fk_phase, label, color, position)
              └── llx_roadmap_task (fk_workitem, label, task_type, progress, status, notes)
  └── llx_roadmap_risk   (fk_roadmap, label, probability, impact, status, mitigation)
```

### API REST interne

```
GET  custom/roadmap/api/roadmap_data.php?id=X   → JSON complet de la roadmap
POST custom/roadmap/api/roadmap_data.php?id=X   → Sauvegarde le JSON dans MySQL

GET  custom/roadmap/api/prd_data.php?id=<roadmapId>  → JSON du PRD associé
                                                       (canevas par défaut si absent)
POST custom/roadmap/api/prd_data.php?id=<roadmapId>  → Crée/met à jour le PRD
```

**Format JSON** compatible avec l'intranet Sp3ctra :
```json
{
  "id": 1, "project": "Sp3ctra V4", "ref": "RM-0001",
  "timeline": { "start": "2026-01", "end": "2027-01" },
  "phases": [
    {
      "id": "p1", "_dbid": 1, "name": "Hardware Design",
      "color": "#579DFF", "start": "2026-01", "end": "2026-04",
      "workItems": [
        {
          "id": "wi_1", "_dbid": 1, "name": "Schématique V4",
          "tasks": [
            { "id": "t1", "_dbid": 1, "name": "...", "progress": 80, "status": "in_progress" }
          ]
        }
      ]
    }
  ],
  "risks": [...]
}
```

---

## 🎨 Thème et personnalisation

Le CSS est scopé sous `#roadmap-app` pour éviter les conflits avec le thème Dolibarr.

Variables de couleur modifiables dans `css/roadmap.css` :
```css
#roadmap-app {
    --blue:   #579DFF;
    --purple: #9F8FEF;
    --green:  #4BCE97;
    --red:    #F87168;
    ...
}
```

---

## 📐 Droits Dolibarr

| Clé              | Description            | Défaut  |
|------------------|------------------------|---------|
| `roadmap:read`   | Lire les roadmaps      | ✅ Tous  |
| `roadmap:write`  | Créer / Modifier       | ❌ Admin |
| `roadmap:delete` | Supprimer des roadmaps | ❌ Admin |

---

## 📅 Roadmap du module lui-même

- [x] v1.0 — Liste, fiche, Gantt, Kanban, CRUD, Import/Export
- [x] v1.1 — Onglet PRD (Product Requirements Document) lié à chaque roadmap
- [ ] v1.2 — Export PDF
- [ ] v1.3 — Notifications Dolibarr (événements)
- [ ] v2.0 — Multi-utilisateur temps réel (WebSocket)

---

*© 2026 Ondulab — Module développé pour Dolibarr 17+. Licence GNU GPL version 3 ou ultérieure : voir `LICENSE`.*
