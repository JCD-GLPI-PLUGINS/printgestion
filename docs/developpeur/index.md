---
title: Documentation développeur
nav_order: 4
has_children: true
permalink: /developpeur/
---

# Documentation développeur

Pour qui reprend le code du plugin.

| Document | Contenu |
|---|---|
| [Documentation technique](../DOC_TECHNIQUE.md) | Architecture, modèle de données, flux toner, cycle d'expédition, circuits mail, tâches, droits, performances |
| [Documentation de maintenance](../DOC_MAINTENANCE.md) | Mise à jour, schéma, gabarits mail, règles d'envoi, pièges GLPI, dépannage, checklist de mise en production |
| [Déploiement des sondes : résumé](../RESUME_DEPLOIEMENT_AGENT.md) | Le déploiement de GLPI Agent chez un client, en bref |
| [Signalement GLPI Agent / Toolbox](../SIGNALEMENT-GLPI-AGENT-TOOLBOX.md) | Anomalie de GLPI Agent remontée à l'éditeur |
| [Aperçu des gabarits mail](../apercu_gabarits.html) | Rendu de chaque mail du plugin (régénérable : `php tools/generate_apercu.php`) |

## Deux branches, deux versions de GLPI

| Branche | GLPI | Version du plugin | Particularités |
|---|---|---|---|
| `GLPI_11` | 11.0.x | 1.0.0_* | Branche par défaut ; ce site est publié depuis son dossier `docs/` |
| `GLPI_12` | 12.0.x | 1.1.0_* | Typages stricts (`static string $rightname`), `\Glpi\DBAL\QueryExpression`, pas d'`include` de `inc/includes.php`, CSRF contrôlé par les en-têtes `Sec-Fetch-Site` / `Origin` |

Toute correction se fait sur les **deux** branches. La documentation technique de la branche `GLPI_12` décrit ses
écarts : [DOC_TECHNIQUE.md (GLPI 12)](https://github.com/LRYDark/printgestion/blob/GLPI_12/docs/DOC_TECHNIQUE.md).

## Tests et intégration continue

Le workflow `.github/workflows/ci.yml` tourne à chaque poussée sur `GLPI_11` et `GLPI_12` (et à la demande, par
*workflow_dispatch*, sur une autre branche) :

- **syntaxe** PHP sur chaque version supportée ;
- **failles** connues des dépendances ;
- **installation** et **mise à jour** sur un vrai GLPI (11.0.x ou 12.0.x) avec MariaDB, puis parcours des pages
  (`.github/ci/smoke.py`) et contrôle des icônes ;
- **tests sans base** (`.github/ci/test_*.php`, harnais `fakeglpi.php`) : lieu de livraison, graphique des
  cartouches, alertes toner, annulations, retours en arrière, onglet Alertes, résolution des cartouches, périodes ;
- **chargement de chaque classe** du plugin sur le vrai GLPI ;
- **banc de charge** de 2 500 imprimantes (`.github/ci/perf_seed.sql`, `perf.sh`) : nombre de requêtes et durée
  de chaque tâche, plafond `PERF_MAX_QUERIES`.

## Versions et releases

- Numéro dans `setup.php` (`PLUGIN_PRINTGESTION_VERSION`) ; le **schéma** a sa propre version
  (`PluginPrintgestionSchema::VERSION`), inchangée pendant la bêta : les ajouts passent par `ensureColumn()` et
  `ensureIndexes()`, rejoués à chaque « Mettre à jour ».
- Chaque version a sa section dans `CHANGELOG.md` ; la release GitHub reprend cette section.
- Tags : `PrintGestion_GLPI11_<version>` et `PrintGestion_GLPI12_<version>`.
