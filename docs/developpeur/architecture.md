---
title: Architecture
parent: Documentation développeur
nav_order: 5
---

# Architecture

Vue d'ensemble pour reprendre le code. Le détail de chaque classe, de chaque circuit et de chaque piège est dans la
[documentation technique](../DOC_TECHNIQUE.md).

## Cinq modules, activables un par un

**Configuration → onglet Print Gestion** : chaque module a son interrupteur. Un sous-onglet du menu n'apparaît que si
son module est activé **et** que le profil a le droit de lecture correspondant. Chaque point d'entrée de `front/` et
`ajax/` vérifie *plugin actif et module activé* avant toute lecture de paramètre, avec la même réponse 404 que pour un
plugin inactif ; un module désactivé ne coûte rien (ses tâches sortent aussitôt).

| Module | Contenu |
|---|---|
| `contrats` | Tableau de bord des contrats d'impression, liste native, tarifs €/page par contrat |
| `miseenservice` | Mettre une imprimante sous contrat (contrat nouveau ou existant × imprimante nouvelle ou existante) |
| `toner` | Relevés SNMP des niveaux, alertes, demandes d'envoi, cycle d'expédition des cartouches, commandes aux Achats, suivi des colis |
| `cout` | Coût à la page par imprimante ou par client sur une période |
| `deploiement` | Collecte SNMP et déploiement de GLPI Agent : sondes, raccordements, contrôle de la remontée |
| `sage` | Référentiel Sage importé par fichier (adresses de livraison, articles), pour vérification |

## Les dossiers

```
printgestion/
├── setup.php       crochets, correspondance table ↔ type d'objet, menu, bornes GLPI
├── hook.php        installation / désinstallation, définition des gabarits de mail (source de vérité)
├── inc/            une classe PluginPrintgestionXxx par fichier
├── front/          pages (tableaux de bord, formulaires, listes)
├── ajax/           points d'entrée AJAX (actions, envois, exports)
├── public/css|js/  feuilles de style et scripts (jeton anti-cache ?b=N)
├── tools/          generate_apercu.php : aperçu HTML des gabarits de mail
└── docs/           ce site
```

## Les classes, par domaine

| Domaine | Classes principales |
|---|---|
| Socle | `Config` (configuration, création des tables), `Schema` (schéma versionné), `Menu`, `Hubpref`, `Profile` (droits), `Ui` (fragments d'interface, passage PHP → JavaScript), `Logger` (`files/_log/printgestion.log`), `Confighealth` (santé de la configuration), `Entityscope` (entité des données client ; 1.0.4 : règle d'entité de GLPI Inventory, raison d'une sonde à zéro), `Security`, `Purge` (effacements par lots bornés en temps ; 1.0.4) |
| Contrats et coût | `Dashboard`, `Contract` (type d'objet borné aux contrats avec imprimante), `Contractrate` (tarifs datés), `Contractfee` (forfaits mensuels ; 1.0.8), `Print` (mise en service), `Billing` / `Billingview`, `Billingcounters` (pages d'une partie de période : remises à zéro, relevés écartés, sauts ; 1.0.3), `Period` (périodes, prorata des forfaits), `Printerrate` (tarif propre daté et son historique), `PrinterCostsTab` |
| Toner | `Tonerreading` (relevés), `Snmpadapter` / `Snmprule` / `Snmpmapping` / `Cartridgesnmp` (lecture SNMP et cartouche à commander), `Cartridgehistory` (changements de cartouche), `Tonerchart` (historique des cartouches), `Alert` / `Alertview` (alertes et liste matérialisée), `Tonercell` (cellules du tableau des alertes : niveau en barre, tous les toners, client court ; 1.0.6), `Printernote` (notes natives de l'imprimante depuis Alertes toner et la Facturation ; 1.0.6), `PrinterThresholdsTab` |
| Envois | `Demande` / `Demandeline` (demandes d'envoi), `Guard` (verrous anti-double-envoi), `Expedition` (cycle et mails), `Delivery` (seul endroit où un envoi passe « livré »), `Gesconso` (fichier de commande), `Deliverylocation`, `Tracking`, `Glsclient` / `Glstracking` / `Glsnumber`, `Mbeclient` / `Mbetracking`, `Publicclient` / `Publictracking`, `Reminder` (tâches) |
| Sage | `Sageimport`, `Sage` |
| Déploiement | `Agentdeploy`, `Raccordement` / `Raccordementdetail` / `Collectsetup`, `Collect`, `Collectview` / `Agentview`, `Printeragent`, `Agentsetting` / `Agentcompat` / `Agentversion` / `Agentalert`, `Collectfrequency`, `Manualreading`, `Probemove` (« Déplacer la sonde et tout ce qui va avec », six étapes, reprise ; 1.0.4 ; plusieurs sondes, choix du TAG ; 1.0.5), `Agenttoken` (clés des fichiers d'installation : un lot par fichier, sept jours, un PC ; table `installkeys` depuis la 1.0.5), `Installlink` (lien partagé avec le client, code par mail ; 1.0.5), `Tagrename` (TAG d'une entité changé, envoyé aux sondes ; 1.0.5), `Directtarget` (« Relever quand même » : cibles directes d'une tâche d'inventaire réseau ; 1.0.4) |
| Sondes et état des imprimantes (1.0.3) | `Probekey` (clé, vérification de nuit, mise à jour, compte rendu de chaque sonde ; point d'entrée `front/probe.php`, sans session), `Probeinstall` (pose et retrait du script de sonde sur les trois systèmes ; script `resources/sonde/`), `Probeevent` (erreurs des sondes), `Probecommand` (commandes à distance), `Printerstatus` (relevé d'état par roulement, historique, onglet *Erreurs et alertes*), `Cartridgefill` (consommables ajoutés à l'onglet Cartouches), `Printerexclusion` (« Ne plus remonter »), `Autoticket` (tickets automatiques), `Printerevent` (tableau natif des alertes d'imprimantes ; 1.0.6), `Priorityalert` / `Prioritymute` (onglet Alertes : cartes d'envoi et de sonde, masquages bornés) |
| Notifications | `Notify` (circuits, balises, mise à jour des gabarits), `Mailtemplate` (présentation commune des mails, état de chaque gabarit ; 1.0.7), `NotificationTargetDemande`, `NotificationTargetAgentalert`, `NotificationTargetInstalllink` (code du lien, 1.0.5 ; mail du lien, 1.0.6), `Contractalert` |

## Du relevé SNMP à l'alerte

```mermaid
flowchart TD
    A["Inventaire SNMP de GLPI<br/>glpi_printers_cartridgeinfos"] -->|"tâche quotidienne"| B["Tonerreading :<br/>relevé horodaté"]
    B --> C["Cartridgehistory :<br/>hausse de niveau = cartouche changée"]
    C --> D["Expedition : envoi en cours<br/>marqué posé"]
    B -->|"tâche horaire"| E["Alert : pages et jours restants<br/>(rendement mesuré, cadence lissée)"]
    E --> F["Statuts ok / à surveiller / critique"]
    E --> G["Mail récapitulatif au commercial"]
    E --> H["Alertview : liste matérialisée"]
```

La cartouche à commander pour une propriété SNMP est résolue strictement : modèle d'imprimante obligatoire, liaison
directe puis type du mapping, toujours parmi les cartouches compatibles avec le modèle. Plusieurs candidates sans
départage par l'entité : référence non résolue, jamais de choix arbitraire.

## Le cycle d'un envoi

```mermaid
stateDiagram-v2
    [*] --> pending: commande
    pending --> shipped: transporteur et suivi saisis
    shipped --> transit
    transit --> delivered: BL signé, transporteur ou saisie
    delivered --> installed: pose détectée ou confirmée
    shipped --> installed
    transit --> installed
    pending --> cancelled
    shipped --> cancelled
    installed --> [*]
    cancelled --> [*]
```

« Livrée » ne clôt pas l'envoi : seule la **pose** le fait. Au plus un envoi en cours par imprimante et toner,
garanti par la base (colonne générée `active_lock`, clé unique `uniq_active_slot`). Les envois d'une même commande
partagent un `group_id`.

## Crochets et intégration à GLPI

| Élément | Rôle |
|---|---|
| `menu_toadd` | Entrée de menu et accueil du plugin (cartes par catégorie, ordre propre à chaque utilisateur) |
| Onglets (`registerClass`, `addtabon`) | Configuration générale, contrats (tarifs), imprimantes (coût à la page, seuils d'alerte, erreurs et alertes), modèles de cartouches (liaisons SNMP), entités (déploiement), agents (conformité, mise à jour), profils |
| `plugin_printgestion_addDefaultWhere()` | Périmètre natif des listes : contrats avec imprimante, coût à la page de l'utilisateur, entité figée des envois |
| Correspondance table ↔ type d'objet | Déclarée dans `setup.php` pour les tables dont le nom ne se redéduit pas (`billing_view`) |
| Notifications natives | Demandes d'envoi, alertes de sondes, alertes de contrat ; les 20 gabarits sont définis dans `hook.php` |
| `pre_item_purge` / `pre_item_update` de `Printer_CartridgeInfo` | 1.0.3 : l'inventaire n'efface pas les consommables ajoutés par le plugin ; une ligne que l'agent se met à remonter lui revient |
| Chemins sans session (`SessionManager::registerPluginStatelessPath`) | `front/agentpull.php`, `front/agentreport.php`, `front/agentprogress.php` (fichier d'installation) ; 1.0.3 : `front/probe.php`, seul point d'entrée du script de sonde, qui s'authentifie par la clé de sa sonde ; 1.0.5 : `front/installlink.php`, la page du client |
| `USE_MASSIVE_ACTION` (`plugin_printgestion_MassiveActions()`) | 1.0.5 : « Déplacer vers… » sur les listes d'agents ; elle ouvre l'aperçu, sans rien déplacer |
| `plugin_printgestion_addWhere()` | 1.0.5 : filtre « Script de sonde est / n'est pas » (état calculé, pas une colonne) ; 1.0.6 : filtre « État » du tableau des alertes |
| `plugin_printgestion_giveItem()` | 1.0.6 : cellules des Alertes toner et du client court (`Tonercell`) ; du texte simple dans les exports |
| `plugin_printgestion_addOrderBy()` | 1.0.6 : tri des jours restants des Alertes toner, les lignes sans estimation à la fin, le niveau le plus bas d'abord |
| `item_update` de `Entity` | 1.0.5 : TAG renommé, retenu dans `tagrenames` (`Tagrename::onEntityUpdate()`) |
| `use_rules` de `RuleImportEntity` (`plugin_printgestion_ruleCollectionPrepareInputDataForProcess()`) | 1.0.5 : un inventaire arrivé avec l'ancien TAG est jugé avec le nouveau, le temps que la sonde le prenne |
| `item_add` / `item_update` de `Agent` | 1.0.4 : une clé de sonde encore sans agent est rattachée dès que l'inventaire crée ou met à jour l'agent du PC (`Probekey::onAgentChange()`) ; jamais d'exception, l'inventaire n'échoue pas à cause du plugin |
| `item_transfer` | 1.0.4 : après le transfert natif d'un PC qui porte une sonde, message « Terminer le déplacement de la sonde » (`Probemove::onTransfer()`, après `Billing::onTransfer()`) |

## Les tâches automatiques

| Tâche | Fréquence | Contenu |
|---|---|---|
| `PrintgestionSnapshotReadings` | quotidienne | Relevés toner, détection des changements de cartouche, purge des relevés de plus de 400 jours ; module toner allumé ou non : journal des raccordements de plus de 365 jours (1.0.4), clés d'installation et liens finis depuis plus de 90 jours (1.0.5) |
| `PrintgestionCheckAlerts` | horaire | Alertes, mail récapitulatif au commercial, rappels de pose, liste matérialisée |
| `PrintgestionTrackingUpdate` | toutes les 12 h | BL signés, suivi des transporteurs (GLS, MBE, pages publiques UPS et GLS) |
| `PrintgestionProposeDemandes` | horaire, **désactivée** à l'installation | Demandes d'envoi proposées à partir des alertes |
| `PrintgestionCheckAgentVersion` | hebdomadaire | Dernière version publiée de GLPI Agent |
| `PrintgestionSilentProbes` | quotidienne | Alertes « sonde sans contact » et « imprimante qui ne remonte plus » ; purge de l'historique des erreurs d'imprimante (12 mois) |
| `PrintgestionCollectSchedule` | 15 minutes | Fréquence des relevés appliquée aux tâches GLPI Inventory ; 1.0.4 : une tâche sans aucune cible est repoussée, 2 h au plus ; 1.0.5 : une tâche relancée à la main garde sa date de début vide jusqu'au retour de la sonde (`collect_asked_tasks`) |
| `PrintgestionRebuildAlerts` | chaque minute | Recalculs demandés depuis les écrans ; 1.0.4 : couverture des sondes tenue à jour (10 minutes), pages Sondes et Imprimantes collectées, ligne des relevés d'état de la demi-heure |
| `PrintgestionRaccordements` | 10 minutes | Raccordements, erreurs et commandes des sondes ; 1.0.4 : raccordements terminés quand plus rien n'attend, version de GLPI Inventory confirmée par un relevé |
| `PrintgestionEntityScope` | quotidienne | Entité des données techniques recalée sur l'imprimante ou le contrat |

Les quatre premières sortent aussitôt si le module `toner` est désactivé, les trois du déploiement si le module
`deploiement` l'est.

## Les droits

Neuf droits de profil : `contrats`, `miseenservice`, `dashboard` (alertes), `expedition`, `validation` (demandes
d'envoi), `deploiement`, `sage`, `billing` (coût à la page), `config`. À l'installation, seul le profil qui installe
les reçoit.

Les pages publiques, assumées :

| Page | Qui l'appelle | Ce qui la borne |
|---|---|---|
| `front/agentpull.php` | Le fichier d'installation, pour vérifier qu'il est encore bon (`q=1`) puis prendre l'installeur de GLPI Agent | Clé du fichier : sept jours, un seul PC, dix récupérations au plus |
| `front/agentreport.php` | Le fichier, pour son compte rendu | Clé à part, une fois : le compte rendu ferme le fichier |
| `front/agentprogress.php` | La fenêtre d'installation, pour suivre la découverte | Clé donnée avec le compte rendu, un quart d'heure |
| `front/installlink.php` (1.0.5) | Le client, avec son lien | Clé du lien, puis code envoyé par mail (15 minutes, cinq essais) : aucun fichier n'est rendu sans code vérifié |
| `front/clientreading.php` | Le client qui saisit un relevé | Clé personnelle du lien reçu par mail |
| `front/probe.php` | Le script de sonde | Clé propre à chaque sonde |

Détail : [documentation technique, §8](../DOC_TECHNIQUE.md).
