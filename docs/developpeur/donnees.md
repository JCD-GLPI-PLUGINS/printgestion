---
title: Données
parent: Documentation développeur
nav_order: 6
---

# Données

Le schéma est **versionné** (`inc/schema.class.php`) : la version installée est rangée dans la configuration de GLPI
(contexte `plugin:printgestion`, clé `schema_version`). Pendant la bêta, une seule version de schéma, 1.0.0 : les
ajouts passent par `ensureColumn()` et `ensureIndexes()`, rejoués à chaque « Mettre à jour ». Une installation par
dessus une autre version de schéma est refusée (`Schema::refusal()`), rien n'est touché. Ce qui arrive après la
publication d'un numéro (1.0.3) est aussi déclaré dans `Schema::LATE_TABLES`, `LATE_COLUMNS` et `LATE_ENUMS` :
`Schema::ensureLate()`, appelée à chaque requête (une lecture de cache une fois tout posé), le pose sur une base déjà
installée, sans « Mettre à jour ». Ses reprises de données (gabarits, notification, tâche : `Schema::lateData()`) ne
sont jouées qu'une fois par base : chacune est notée dans la clé `late_data_done` du même contexte, effacée à la
désinstallation.

## Les tables

| Domaine | Tables (préfixe `glpi_plugin_printgestion_`) |
|---|---|
| Configuration | `configs` (une ligne : modules, seuils, rôles mail, gabarits, installeur GLPI Agent), `hubprefs`, `table_prefs` |
| Relevés et alertes | `toner_readings` (relevés horodatés, 400 jours), `cartridge_history`, `alerts` (trace et anti-doublon mail 24 h), `alert_snoozes`, `alertview` (**matérialisée**), `printer_thresholds`, `toner_overrides`, `historical_yields` |
| SNMP et cartouches | `snmp_mapping`, `cartridge_snmp`, `snmprules`, `cartridgecapacities` (capacité d'un consommable par modèle d'imprimante, importée ou corrigée à la main, `is_manual` ; beta4) |
| Demandes et envois | `demandes`, `demandelines`, `expeditions` (statuts, transporteur, suivi, `group_id`, `active_lock`), `expedition_bls` (liaison aux BL du plugin Gestion), `purchaseorders` (transmission aux Achats) |
| Sage | `sagedeliveries`, `sagearticles`, `sageimports` (type `compat` : import des consommables compatibles ; beta4) |
| Contrats et coût | `contractrates` (dates d'application `date_start`, `date_end`, et `closed_by`, le tarif qui l'a terminé ; 1.0.3), `contractfees` (forfaits mensuels d'un contrat, une ligne par version ; 1.0.8), `printerrates` (tarif propre et `contract_price`, forfait mensuel de l'imprimante ; beta3 ; `date_start`, 1.0.3 ; `contracts_id`, contrat choisi, 0 = automatique ; 1.0.8), `printerratehistories` (versions passées, du … au … ; 1.0.3), `billing`, `billing_view` (**matérialisée par utilisateur**, `contract_price` = montant de la période ; `flags`, `flags_text`, `last_reading` : lignes à vérifier, 1.0.3 ; `contractfees_id`, ligne d'un forfait de contrat, 1.0.8) |
| Déploiement | `raccordements`, `raccordementips`, `raccordementlogs`, `agentsettings`, `agentversions`, `agentalerts`, `collectfrequencies` |
| Installation et TAG (1.0.5) | `installkeys` (une ligne par clé d'un fichier d'installation : empreinte, jamais la clé ; `bundle` réunit les trois clés d'un fichier ; usage, système, entité, PC qui l'a réservé, utilisations, fin), `installlinks` (liens partagés : empreinte du lien et du code, adresse du client, essais et envois, téléchargement, installation, annulation), `tagrenames` (TAG à porter aux sondes : ancien, nouveau, auteur, dates ; `agents_id` 0 = toute l'entité, sinon cette sonde seule ; `date_end` = TAG reçu par cette sonde) |
| Sondes et état des imprimantes (1.0.3) | `probekeys` (une par sonde : empreinte de sa clé, jamais la clé, version de l'agent, dernière vérification et son résultat, demande « maintenant », dernier relevé d'état ; 1.0.5 : `sonde_sha`, `sonde_due_sha`, `sonde_old_since`, le script du PC comparé à celui du serveur), `printerstates` (une ligne par imprimante : dernier relevé, état, écran, empreinte des consommables lus), `printerevents` (situations signalées par l'imprimante : nature, code, début, fin, alerte ; une seule ouverte par imprimante et par situation, 12 mois), `cartridgefills` (lignes de l'onglet Cartouches ajoutées par le plugin, que l'inventaire ne doit pas effacer), `probeevents` (erreurs des sondes : où, code, message, détail, occurrences, début, fin ; 12 mois), `printerexclusions` (imprimantes que les sondes ne remontent plus : numéro de série ou MAC, règle d'import), `errorfrequencies` (rythme du relevé des erreurs par entité), `probecommands` (commandes à distance : douze mois, leur résultat 30 jours ; 1.0.4), `autotickets` (épisodes des tickets automatiques : sujet, ticket, problèmes, fin) |
| Automatismes (beta5) | `alerttransfers` (alertes transférées par mail : rôles, message, auteur), `billingschedules` (envois programmés des compteurs : client, cadence, imprimantes décochées, destinataires, prochain envoi, dernier résultat), `readingrequests` (relevés demandés aux clients : empreinte de la clé du lien, envoi, expiration, réponse, alerte ; 1.0.3 : `batch_id` — un mail par contact —, anomalies et leur signalement) |

La 1.0.4 n'ajoute ni table ni colonne. Ses états vivent dans `glpi_configs` (contexte `plugin:printgestion`) :
`probe_move_<agent>` (déplacement d'une sonde en cours ou terminé : plan, étapes, suivi), `probe_refused_keys` (clés de
sonde refusées, 40 au plus, 30 jours), `glpiinventory_seen_version` et `glpiinventory_validated_versions` (version de
GLPI Inventory vue, puis confirmée par un relevé), `cron_outage` (dernière panne du cron système). Les cibles de
« Relever quand même » sont dans les jobs de GLPI Inventory eux-mêmes (`targets`).

La 1.0.8 ajoute la table `contractfees`, `contracts_id` à `printerrates` et à `printerratehistories`, et `contractfees_id` à
`billing_view`.

La 1.0.7 n'ajoute ni table ni colonne : l'état d'un modèle de mail se lit en comparant son texte à ceux du plugin, rien n'est
rangé en base (sauf l'étape `mail_style` de `late_data_done`).

La 1.0.6 ajoute douze colonnes. Alertes d'imprimantes et lien : `configs.printer_jam_hours` (délai d'un bourrage ou d'un capot ouvert),
`configs.gabarit_lien` (modèle du mail du lien), `installlinks.date_mail` et `mail_error` (mail parti, ou pourquoi il ne
l'est pas), `printerstates.service_since` (depuis quand l'imprimante demande une intervention). Dans `printerevents`, une
information est gardée 90 jours, le reste 12 mois.

Alertes toner : `alert_snoozes.until_replaced` (veille « jusqu'au remplacement »), `level_ref` (niveau au moment
du geste) et `cleared_since` (toner sans pourcentage : depuis quand il n'est plus dit presque vide ni vide) ; `alertview.last_install`
(dernier changement de cartouche) et `printer_levels` (tous les toners de l'imprimante, en JSON) ;
`configs.snooze_replaced_max_days` et `configs.companion_level`. Les colonnes par défaut des Alertes toner sont mises à
jour une seule fois par base (étape `alert_columns`), sans toucher aux vues personnelles. Les notes d'une imprimante
restent dans la table native `glpi_notepads` : le plugin n'en a pas à lui.

La 1.0.5 ajoute les trois tables ci-dessus, les trois colonnes `sonde_*` de `probekeys` et `configs.gabarit_lien_code`.
Les clés d'installation quittent `glpi_configs` (`agent_pull_tokens`, repris puis supprimé par « Mettre à jour ») :
plus de nombre maximal, et une clé finie reste 90 jours pour dire au PC pourquoi elle est refusée. Clé nouvelle de
`glpi_configs` : `collect_asked_tasks` (découvertes et relevés relancés à la main, pas encore rendus). Un déplacement de
plusieurs sondes garde un état `probe_move_<agent>` par sonde.

Deux tables sont **matérialisées** pour le moteur de recherche natif : `alertview` (calcul coûteux, reconstruite par la
tâche horaire ou un bouton) et `billing_view` (dépend de la période choisie, une copie par utilisateur, cache de calcul
de 10 minutes).

## L'entité des données client

Les tables rattachées à une imprimante, un envoi, une demande ou un contrat portent `entities_id` et `is_recursive` :
GLPI restreint alors de lui-même droits, listes et actions de masse, et les contrôles du plugin
(`PluginPrintgestionSecurity`) lisent la même entité en seconde barrière.

| Nature | Tables | Quand l'imprimante change d'entité |
|---|---|---|
| Technique | `toner_readings`, `historical_yields`, `cartridge_history`, `printer_thresholds`, `alert_snoozes`, `printerstates`, `printerevents` ; `contractrates`, `contractfees` (suivent le contrat) | Suit l'imprimante (ou le contrat) aussitôt |
| Commerciale | `expeditions`, `alerts`, `expedition_bls`, `demandes`, `demandelines` | Ne suit jamais : entité figée à la création |

Après un transfert d'une entité A vers B, un compte de B ne voit rien de l'historique commercial de A. La tâche
quotidienne `PrintgestionEntityScope` recale les données techniques en écart et journalise chaque correction. Une
ligne dont l'objet de rattachement a disparu reste sur l'entité racine, non récursive, listée dans la configuration
pour qu'un administrateur tranche.

## La désinstallation

Elle retire tables, tâches, notifications et gabarits, droits, préférences, recherches, configuration, cache,
journal, installeurs, fichiers temporaires et liens de documents. Restent : la règle d'affectation par TAG, le TAG
des entités, les objets GLPI Inventory des raccordements, l'historique natif et les documents.

Détail de chaque table : [documentation technique, §3](../DOC_TECHNIQUE.md) ; mise à jour du schéma :
[documentation de maintenance](../DOC_MAINTENANCE.md).
