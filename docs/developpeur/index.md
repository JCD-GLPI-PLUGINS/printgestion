---
title: Documentation développeur
nav_order: 4
has_children: true
permalink: /developpeur/
---

# Documentation développeur

Pour qui reprend le code du plugin. Clé technique : `printgestion` (dossier, tables, droits) ; nom affiché :
« Print Gestion ».

| Page | Contenu |
|---|---|
| [Architecture](architecture.md) | Modules, dossiers, classes par domaine, du relevé SNMP à l'alerte, cycle d'un envoi, crochets, tâches, droits (schémas) |
| [Données](donnees.md) | Tables, tables matérialisées, entité des données client, désinstallation |
| [Tests et CI](tests.md) | Ce que vérifie la CI, les tests sans base, le banc de charge, publier une version |

Pour aller plus loin :

| Document | Contenu |
|---|---|
| [Documentation technique](../DOC_TECHNIQUE.md) | Chaque classe, flux toner, cycle d'expédition, circuits mail, tâches, droits, performances, en détail |
| [Documentation de maintenance](../DOC_MAINTENANCE.md) | Mise à jour, schéma, gabarits mail, règles d'envoi, pièges GLPI, dépannage, checklist de mise en production |
| [Déploiement des sondes : résumé](../RESUME_DEPLOIEMENT_AGENT.md) | Le déploiement de GLPI Agent chez un client, en bref |
| [Signalement GLPI Agent / Toolbox](../SIGNALEMENT-GLPI-AGENT-TOOLBOX.md) | Anomalie de GLPI Agent remontée à l'éditeur |
| [Aperçu des gabarits mail](../apercu_gabarits.html) | Rendu de chaque mail du plugin (régénérable : `php tools/generate_apercu.php`) |

## Deux branches, deux versions de GLPI

| Branche | GLPI | Version du plugin | Particularités |
|---|---|---|---|
| `GLPI_11` | 11.0.x | 1.0.x | Branche par défaut ; ce site est publié depuis son dossier `docs/` |
| `GLPI_12` | 12.0.x | 1.0.x, même numéro | Typages stricts (`static string $rightname`), `\Glpi\DBAL\QueryExpression`, pas d'`include` de `inc/includes.php`, CSRF contrôlé par les en-têtes `Sec-Fetch-Site` / `Origin` |

Toute correction se fait sur les **deux** branches. La documentation technique de la branche `GLPI_12` décrit ses
écarts : DOC_TECHNIQUE.md (GLPI 12) (branche `GLPI_12`, `docs/DOC_TECHNIQUE.md`).

## Tests et intégration continue

Voir [Tests et CI](tests.md).

## Versions et releases

- Numéro dans `setup.php` (`PLUGIN_PRINTGESTION_VERSION`) ; le **schéma** a sa propre version
  (`PluginPrintgestionSchema::VERSION`), inchangée pendant la bêta : les ajouts passent par `ensureColumn()` et
  `ensureIndexes()`, rejoués à chaque « Mettre à jour » ; ce qui arrive après la publication d'un numéro passe aussi
  par `Schema::ensureLate()`, posé à la première requête (ses reprises de données une fois par base, repère
  `late_data_done`).
- Chaque version a sa section dans `CHANGELOG.md` ; la release reprend cette section.
- Étiquettes : `printgestion-<version>_glpi11` et `printgestion-<version>_glpi12`, même numéro sur les deux branches.
