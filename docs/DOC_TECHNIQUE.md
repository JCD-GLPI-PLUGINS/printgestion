---
title: Documentation technique
parent: Documentation développeur
nav_order: 1
---

# Print Gestion — Documentation technique (fonctionnement)

> Plugin GLPI 11 de gestion de flotte d'impression — JCD Groupe.
> Ce document décrit **comment le plugin fonctionne** (architecture, flux de données, mails, crons).
> Pour la mise à jour / le dépannage, voir [DOC_MAINTENANCE.md](DOC_MAINTENANCE.md).
>
> Le harnais de tests (dossier `tests/`) a été retiré du dépôt : il ne servait qu'au développement. Les scripts
> `tests/securite/…` cités ici comme preuves restent consultables dans l'historique git, au commit qui précède
> « Retrait du harnais de tests ».

---

## 1. Vue d'ensemble

Print Gestion couvre 5 domaines, activables indépendamment par des **cases d’activation des modules**
(Configuration → onglet Print Gestion) :

Chaque point d'entrée de `front/` et `ajax/` vérifie **plugin actif ET module activé** dans sa garde initiale, avant toute lecture de paramètre ou test de méthode, avec la même réponse 404 que « plugin inactif » (`tests/securite/modules.py` désactive chaque module et attend 404 sur chacun de ses points d'entrée). `PluginPrintgestionConfig::isFeatureEnabled()` est **fermé par défaut** : colonne absente ou nom de module inconnu = module désactivé, jamais ouvert en silence.

| Module (feature) | Contenu |
|---|---|
| `contrats` | Dashboard contrats d'impression, liste avec moteur de recherche natif, tarifs €/page par contrat |
| `miseenservice` | Module « Mise en service » : mettre une imprimante sous contrat (contrat nouveau ou existant × imprimante nouvelle ou existante, ancien « Créer Print »), `front/miseenservice.php` (l'ancienne adresse `front/print.form.php` charge la même page) ; interrupteur `enable_miseenservice`, ajouté une fois sur une base existante par `Config::isFeatureEnabled()`, allumé comme `enable_contrats` |
| `toner` | Relevés SNMP des niveaux toner, calcul d'alertes intelligent, cycle d'expédition des cartouches, commandes achats (Excel), notifications mail, suivi transporteurs |
| `cout` | Coût à la page par imprimante / par client sur une période (compteurs `glpi_printerlogs` × tarifs contrat) |
| `deploiement` | Collecte SNMP / Déploiement Agent (techniciens) : contrôle de la remontée, déploiement de GLPI Agent par entité client |
| `sage` | Référentiel Sage : import par fichier des adresses de livraison et des articles, pour vérification |

Un sous-onglet du menu n'est visible que si **sa feature est activée ET le droit READ correspondant est présent**
(`visibilité = feature ∧ droit`). Un module désactivé ne consomme aucune ressource (les crons sortent immédiatement).

**Origine** : fusion, en juin 2026, des anciens plugins `printcost` (toner, expéditions, facturation ; avril 2026) et
`gestionprint` (contrats, tableau de bord ; juin 2026), tous deux écrits par Joris Reinert (JCD Groupe) et déclarés
sous « GPL v3+ » dans leur `setup.php`. La mention de licence de Print Gestion vient de là ; droits détenus par JCD Groupe,
auteur Joris Reinert, texte intégral de la GPL v3 dans `LICENSE`. Aucun code tiers n'y est repris : les « patterns » cités en commentaire (plugin
Gestion) désignent une structure suivie, pas du code copié (vérifié ligne à ligne, septembre 2026).

---

## 2. Arborescence

```
printgestion/
├── setup.php            # init plugin : hooks, mapping itemtype/table, menu, versions min/max GLPI
├── hook.php             # install/uninstall + DÉFINITIONS DES 20 GABARITS MAIL (source de vérité)
├── inc/                 # classes PluginPrintgestionXxx (1 fichier = 1 classe)
├── front/               # pages (dashboards, formulaires, listes)
├── ajax/                # endpoints AJAX (actions dashboard, envois cartouches, exports…)
├── public/css|js/       # assets (chargés avec jeton anti-cache ?b=N)
├── tools/
│   └── generate_apercu.php  # régénère docs/apercu_gabarits.html depuis hook.php (CLI, sans BDD)
├── docs/apercu_gabarits.html # aperçu HTML de tous les gabarits mail (généré)
└── docs/                # cette documentation
```

### Affichage des réglages

La page de configuration charge le gabarit Twig `templates/config.html.twig`. Les cartes déjà rendues en PHP y sont insérées, et `templates/config_field.html.twig` utilise les macros de champs de GLPI. Les cases d’activation conservent les noms des réglages et les témoins qui distinguent une case décochée d’une carte absente. Les droits de lecture et d’écriture ainsi que le traitement des actions restent dans les classes et le point d’entrée PHP.

### Classes principales (inc/)

| Classe | Rôle |
|---|---|
| `Config` | Singleton de configuration (ligne id=1), **crée toutes les tables à l'install** (les mails passent par `Notify`, §6) ; droit de configuration en lecture seule : formulaire mis en tampon, chaque champ, liste, zone de texte et bouton d'envoi ressort `disabled`, pas de bouton Sauvegarder (les boutons `type=button` restent) |
| `Menu` | Entrée de menu + hub à catégories + barre d'onglets unifiée |
| `Hubpref` | Ordre des cartes du hub propre à chaque utilisateur : glisser-déposer par la poignée de la carte avec html5sortable (livré et chargé par GLPI, comme le tri des recherches enregistrées), enregistré par `ajax/hub_order.php` (POST, jeton CSRF en en-tête, seule la ligne de l'utilisateur connecté) ; une carte cachée (module coupé, droit absent) garde sa place quand on range les autres, une carte nouvelle se range après ; bouton « Ordre par défaut » dès qu'un ordre est enregistré |
| `Profile` | Droits du plugin (8 droits, voir §8) |
| `Dashboard` | Dashboard contrats (tuiles, camemberts ECharts, liste Search native) |
| `Contract` | Itemtype « virtuel » sur `glpi_contracts` pour borner la recherche aux contrats liés à ≥1 imprimante |
| `Contractrate` | Tarifs N&B / Couleur par contrat (onglet sur fiche Contract) |
| `Print` | Création/association imprimante ↔ contrat (4 scénarios, transactionnel) |
| `Tonerreading` | Snapshot horodaté des niveaux toner (lit `glpi_printers_cartridgeinfos` SNMP GLPI 11) |
| `Logger` | Journal applicatif `files/_log/printgestion.log` (écriture forcée) ; échec d'écriture vérifié et renvoyé au journal d'erreurs natif de PHP ; état et écriture de test relue pour la ligne « Journal du plugin inscriptible » de la carte « Santé de la configuration » |
| `public/js/printgestion.js` | Deux comportements partagés. **POST autonome** : un bouton `type='button'` avec `data-pg-post-action` / `data-pg-post-url` déclenche un petit formulaire construit en JS avec le jeton CSRF standalone de l'en-tête — le grand formulaire de configuration a un HTML historique dont certains navigateurs dissocient le jeton. **Test de connexion** : un bouton `data-pg-test` (GLS, MBE) reste un bouton d'envoi — sans JS ou sans Bootstrap, le formulaire part et `config.form.php` rend le résultat en message — mais le JS intercepte le clic, appelle `ajax/test_connection.php` et affiche la réponse dans la fenêtre `#pg-test-modal`, sans recharger la page ni perdre la saisie en cours ; l'appel est en AJAX, où GLPI vérifie le jeton CSRF de l'en-tête `X-Glpi-Csrf-Token` et le **conserve** (`preserve_token`), donc on peut réessayer sans recharger ; l'adresse et les phrases affichées sont posées sur le bouton par PHP (le JS n'a pas accès aux traductions) et le message du serveur est inséré en `textContent`, jamais en HTML. **Envoi unique** : `data-pg-submit-once` protège du double clic une action lente, et le garde-fou suit le **bouton cliqué** (`event.submitter`, repli sur le dernier clic), jamais le formulaire qui le contient. La distinction est vitale : le formulaire de configuration porte à la fois des actions lentes (« J'ai vérifié », règle TAG) et le bouton « Enregistrer » ordinaire ; protéger le formulaire entier posait la classe `disabled` sur « Enregistrer », sur laquelle Bootstrap coupe les clics — bouton mort, sans message et sans trace côté serveur, puisque aucune requête ne partait. Toute modification de ce fichier ou du CSS demande d'incrémenter le jeton anti-cache `$cb` de `setup.php`, sinon les navigateurs gardent l'ancienne version |
| Carte « Proposition automatique des demandes d'envoi » (`Config`) | Interrupteur de la tâche `PrintgestionProposeDemandes`, dans les réglages et non dans la carte de santé : c'est un choix de fonctionnement, pas une correction. L'état vit dans `glpi_crontasks` (pas dans la configuration du plugin) et se lit/écrit par `Confighealth::getProposeTask()` / `setProposeTask()` ; le témoin caché `propose_posted` distingue « décochée » de « carte absente » (module Toner coupé, ou tâche non enregistrée — la carte ne s'affiche pas). La carte dit avant le clic ce que l'activation entraîne : chaque ligne proposée **bloque** la commande de sa cartouche depuis l'écran Alertes jusqu'à son export ou son annulation (verrou `Guard::REASON_DEMANDE`, jamais contournable), donc le travail se déplace des Alertes vers les Demandes. Couper n'efface rien : les lignes déjà proposées gardent leur verrou. Coupée, la commande se fait à la main depuis Alertes (« Actions → Commander ») |
| `Delivery` | **Le seul endroit où une expédition passe « livrée ».** Hiérarchie des preuves, du plus fort au plus faible : pose détectée (hors de cette classe, elle seule clôt l'envoi) > BL signé > événement de livraison du transporteur (GLS par son API ou sa page publique, UPS par sa page publique : sources `gls`, `ups`) > statut MBE. Deux règles : « livrée » n'est pas terminal (elle reste dans `ACTIVE_STATUSES`, le verrou anti-doublon n'est pas levé et les rappels continuent — c'est ce qui rend acceptable qu'un suivi écrive ce statut) ; **jamais de rétrogradation** (déjà livrée, posée ou annulée → sans effet ; `pending` → refusé et journalisé, la saisie et le terrain se contredisent et ce n'est pas à une tâche de trancher). `markDelivered()` écrit `statut` + `date_delivered` et journalise la source ; `markDeliveredBatch()` groupe et propage une seule fois aux demandes d'envoi (`Demande::syncFromExpeditions()`). Porte aussi les seuils de retard de livraison (`DELAY_DAYS` : GLS 3, UPS 6, Chronopost 4, défaut 4, en **jours ouvrés** via `businessDaysSince()`) — aucun délai ne fait jamais passer une expédition « livrée », il ne sert qu'à alerter |
| `Mbetracking` | Appariement d'une expédition avec son expédition MBE, puis lecture de son statut. **Appariement une fois par passage, pas une fois par expédition** : la fenêtre (`LOOKUP_DAYS` 30 j, `MAX_PAGES` 30) est balayée une seule fois, indexée par n° de BL et par n° transporteur, et confrontée à toutes les expéditions parties non livrées sans `mbe_master_tracking` — fait par expédition, cela coûterait 30 appels chacune. Priorité au **n° de BL** (le lien métier, `normalizeBl()` face à `Mbeclient::parseBlNumber()`), puis au n° transporteur en filet. La référence trouvée est écrite dans `mbe_master_tracking` et plus jamais cherchée. Rafraîchissement : `trackByMbeRef()` par expédition (`MAX_REFRESH` 150/passage), puis `reconcile()` — **le double contrôle** : `TrackingStatus` de MBE reste `WAITING_DELIVERY` des jours après une remise, donc son « en transit » ne vaut pas preuve du contraire ; le statut GLS **déjà rangé sur l'expédition** par le passage GLS de la même tâche (qui tourne avant) l'emporte, sans un appel de plus. `MIN_INTERVAL` 11 h : deux passages par jour même si la tâche est remise à l'heure dans GLPI (le quota MBE ne le supporterait pas). N'écrit que `mbe_master_tracking` ; le statut appartient à `Delivery` |
| `Glsnumber` | Suivi GLS, numéro de suivi (sans appel réseau, expéditions GLS seulement) : `clean()` (URL collée → code ; espaces, tirets, points retirés ; majuscules ; la saisie brute n'est jamais réécrite) ; `fallback()` (exactement 10 caractères alphanumériques → Track ID à 8 caractères + suffixe de 2 conservé sans interprétation : formats publiés par GLS Track And Trace V1 = colis 11/12 chiffres, Track ID 8, carte 6, carte numérique 14 ; le code d'étiquette à 10 n'en est aucun) ; `lookup()` (lots de 10, clé saisie interrogée d'abord, repli une seule fois et seulement sur `E_404_01`, rapprochement par `requested`, plusieurs colis possibles par clé). Harnais `tests/securite/suivi_gls.py` (réponses simulées) |
| `Carrierclient` | Interface transporteur (`isConfigured()`, `testConnection()`, `track()`), une implémentation : GLS. Pas de registre ni de fabrique |
| `Carrierexception` | Échec d'un appel transporteur, typé : `network`, `auth`, `server`, `request` (techniques, disjoncteur), `quota` (429 : journée), `budget`, `breaker` (arrêt du cycle) ; jamais un secret dans le message |
| `Glsclient` | Client GLS Track And Trace V1 : jeton `oauth2/v1/token` (Basic, client_credentials) gardé dans le cache GLPI chiffré pour `expires_in` moins 60 s ; `GET tracking/simple/trackids/{clés}` dix au plus, `showEvents=true&showLinks=false`, `Accept-Language: FR` ; 200 → `parcels[]` tels quels (erreurs par colis comprises), 401/403 → `auth` (jeton oublié), 429 → `quota` (journée bloquée), 400/404 ErrorResponseDTO → `request`, autres → `server` ; transport injectable (Guzzle avec le proxy GLPI en production, réponses inventées dans le harnais) ; mémo de santé et de quota dans `glpi_configs` (contexte du plugin) : dernier appel réussi, échecs consécutifs, dernière erreur, requêtes du jour, journée bloquée ; `testConnection()` demande un jeton et le jette |
| `Mbeclient` | Client SOAP MBE France (e-link), lecture seule : enveloppe SOAP 1.1 construite avec DOM (préfixe sur la seule opération), HTTP Basic + `Credentials`, `InternalReferenceID` unique, `testConnection()` (liste des sept derniers jours, page 1), masquage des secrets et des liens signés, mémo de santé. Deux lectures : `listShipments()` (`ShipmentsListV3Request`, une page d'une fenêtre de dates → références MBE, numéros transporteur, `Notes` d'où `parseBlNumber()` tire le n° de BL, format `BL` + chiffres, toute casse, séparateur optionnel) et `trackByMbeRef()` (`TrackingRequest` → `TrackingStatus`, `DeliveryDate`, `DeliverySign`). **L'API n'offre aucun filtre** sur le n° de BL ni sur le n° transporteur, seul `MBEMasterTrackings` filtre : chercher se fait en balayant la fenêtre page par page. Un champ dont la valeur est un tableau se répète dans l'enveloppe. Lecture de la réponse tolérante : `TrackingRequest` ne renvoie ni `RequestContainer` ni `Status`. Quota 500 appels/jour, arrêt à 80 % (`quotaRemaining()`, `countRequest()`, compté dans le mémo comme pour GLS) |
| `Glstracking` | Suivi des colis rangé sur l'expédition (colonnes `tracking_*`) et rafraîchi par `poll()` depuis la tâche `PrintgestionTrackingUpdate` : une ligne par heure au plus, les plus anciennes d'abord, paquets de dix via `Glsnumber::lookup()`, arrêt avant 80 % du quota (400 requêtes), disjoncteur à cinq échecs techniques consécutifs (E_500_01 compris), numéro inconnu réessayé après 24 h puis « non reconnu » au troisième cycle, 30 jours sans mouvement = « sans nouvelles », statut final (`DELIVERED`, `CANCELED`, `FINAL`) plus jamais interrogé, expédition posée ou annulée jamais interrogée, code hors énumération = non final et journalisé ; multi-colis : statut de tête = le moins avancé (`STATUS_RANK`, anomalies d'abord), les colis mémorisés dans `tracking_parcels` (JSON) ; `renderLine()` : pastille, libellé, événement (omis quand il répète le statut), date, chevron (lieu, numéro interrogé, dernière interrogation) ; plusieurs colis : « 3 colis — 2 livrés, 1 en cours de livraison » et un colis par ligne derrière le chevron ; rien sans clés, jamais le code brut. **N'écrit pas le statut de l'expédition lui-même** : un colis que GLS déclare `DELIVERED` (et lui seul — `DELIVEREDPS` reste en point relais) produit un constat remis à `Delivery` en fin de passage, en une fois ; tout le reste du suivi ne fait que s'afficher |
| `Publicclient` | Lecture des pages de suivi publiques d'UPS (session anonyme : cookie `X-XSRF-TOKEN-ST`, un numéro par appel, clé de contrôle « 1Z » vérifiée avant l'appel) et de GLS France (Track ID à 8), sans compte ni clé. `trackUps()` / `trackGls()` rendent un verdict (`delivered`, `relay`, `returned`, `exception`, `transit`, `not_found`), une date à l'heure du serveur, un détail ; `parseUps()` / `parseGls()` sont pures. 403 / 429 (filtre anti-robots) = exception `quota`, jamais contournée. Transport injectable (Guzzle et proxy de GLPI en production). Voir « Pages de suivi publiques UPS et GLS » |
| `Publictracking` | Vérification **en plus** par ces pages, dernière étape de `PrintgestionTrackingUpdate` : expéditions UPS ou GLS parties et non livrées des 30 derniers jours ; une remise au destinataire devient un constat remis à `Delivery` (source `ups` ou `gls`) ; point relais, retour, anomalie, inconnu : comptés, rien écrit. Interrupteur et mémo de santé dans `glpi_configs` (aucune colonne) ; un passage par heure au plus, transporteur qui refuse l'accès mis de côté six heures, disjoncteur à cinq échecs |
| `Schema` | Schéma de la 1.0.0 : `CREATE TABLE` et lignes de référence relevés sur l'ancien chemin puis générés (jamais écrits à la main), `refusal()` (une autre version en base : installation refusée, « désinstallez d'abord »), `install()` (tables absentes, lignes de référence, version), `uninstall()` (toutes les tables, anciennes comprises, et le contexte de configuration). Preuve rejouable : `tests/securite/comparer_etats.py` |
| `Confighealth` | Carte « Santé de la configuration », en tête de la configuration (droit de configuration du plugin ; boutons avec UPDATE) : contrôles automatiques obligatoires (URL de l'application GLPI : absolue, avec schéma, ni locale ni nom sans domaine qui ne se résout pas, `Agentdeploy::getApplicationUrlIssue()` ; puis preuve par le réel, `getUrlConfirmation()` : « confirmée par un agent le … » si un agent portant le TAG d'une entité a contacté GLPI depuis que cette URL est en place, sinon « jamais confirmée », état d'attente qui empêche la carte de se replier ; « depuis quand » = mémo dérivé dans `glpi_configs` contexte `plugin:printgestion` (`url_base_seen`, `url_base_seen_since`), réécrit seulement quand l'URL change, jamais saisi ; inventaire GLPI activé ; GLPI Inventory via `Collectsetup::getPrerequisites()` ; actions automatiques, `getCronStatus()` : jugées sur les tâches du plugin et sur celles de GLPI Inventory quand il est actif (`getTaskScope()` — la collecte dépend de `taskscheduler`, qui prépare les inventaires réseau, et GLPI Inventory crée toujours ses tâches en mode CLI à son installation) + `queuednotification` en lecture ; cron système prouvé par la **seule** tâche témoin `PrintgestionTemoinCron` (CLI seulement, chaque minute, ne fait que dater son passage, passée dans les 15 min) — `GLPI_SYSTEM_CRON` déclaré sans passage du témoin est **rouge** (« déclaré, mais aucun cron système ne tourne », avec le nombre de tâches CLI actives de GLPI à l'arrêt), parce que GLPI crée et remet alors ses tâches en CLI, où rien ne part : le 20/09/2026, une déclaration sans cron réel a laissé la carte au vert pendant onze jours sans inventaire réseau ; rien ne se corrige tout seul et rien n'est groupé : `getCronButtons()` pose un bouton par correction, affiché seulement s'il a quelque chose à corriger, chacun confirmé, chacun disant ce qu'il ne touche pas — `cron_switch_cli` (`switchTasksToCli()` : le mode seulement, les tâches dont `allowmode` accepte le CLI ; proposé ET accepté côté serveur seulement une fois le cron prouvé par le témoin, `isCronProven()` — en CLI sans cron, les tâches s'arrêteraient, le planificateur de GLPI Inventory compris), `cron_enable_tasks` (`enableTasks()` : l'état seulement, `PrintgestionProposeDemandes` exceptée), `cron_unblock_tasks` (`unblockTasks()` : tâches du périmètre coincées en `STATE_RUNNING` d'après `CronTask::getZombieCronTasks()`), `cron_declare_system` (`declareSystemCron()` : écrit `define('GLPI_SYSTEM_CRON', true);` dans `config/local_define.php` — ligne remplacée si elle existe, ajoutée sinon, copie horodatée avant, jamais de réécriture du fichier ; proposé seulement une fois le cron prouvé par le témoin, si le fichier est inscriptible et à qui a le droit GLPI `config, UPDATE`, exigé aussi côté `config.form.php` ; il déclare le cron système, il ne le crée pas, et la confirmation le dit) ; **aucun bouton pour la proposition automatique des demandes d'envoi** — ce n'est pas une correction mais un choix de fonctionnement, son interrupteur est dans les réglages (carte « Proposition automatique des demandes d'envoi », `Config::showConfigForm()`), et `getProposeTask()` / `setProposeTask()` le lisent et l'écrivent dans `glpi_crontasks` ; la tâche reste affichée ici, en lecture, comme les autres ; les trois boutons de tâches couvrent le plugin et GLPI Inventory (libellés « de Print Gestion et GLPI Inventory », `getTaskScopeLabel()`), jamais les tâches de GLPI ni d'un autre plugin ; le seul point qu'aucun bouton ne corrige est le cron du serveur : tant que le témoin n'est pas passé, le détail affiche la ligne de crontab à recopier, et quand tout le reste est réglé la ligne le dit (« les N tâches du plugin sont déjà en CLI et actives ») ; détail = GLPI_SYSTEM_CRON, chaque tâche avec état, mode, fréquence, dernière exécution et lien vers sa fiche (`renderTaskTable()`) ; c'est le **seul** endroit où une tâche du plugin est affichée (l'ancienne carte « Suivi des expéditions : tâche automatique » de la configuration est supprimée, elle montrait `TrackingUpdate` une deuxième fois ; son avertissement « fréquence plus longue qu'une heure » est repris ici, sous le tableau) ; xlsx autorisé via `Document::isValidDoc()` ; règle d'affectation par TAG active, bouton `Agentdeploy::getTagRuleButton()` traité par `config.form.php`) et recommandés (sauvegarde de `glpicrypt.key` : non vérifiable, rappel ; journal inscriptible et écriture de test). Ligne : état, ce qui casse, où corriger ; bannière rouge si un obligatoire manque, sans bloquer ; détail toujours replié derrière un chevron : « Configuration : complète » tout vert, sinon « N points à voir : … à corriger, … jamais confirmés par le réel, … à acquitter » (`Ui::statusLine()`). Harnais `tests/securite/sante.py` |
| `Ui` | Fragments d'interface partagés : barre de statistiques ; `jsonData()`, seul passage des données PHP vers le JavaScript (bloc JSON non exécuté, drapeaux `JSON_HEX_*`) ; deux publics : `isAdmin()` (droit de configuration du plugin), `statusLine()` (ligne d'état, détail replié pour l'administrateur), `adminDetails()` (chevron fermé), `infoButton()` (fenêtre « i ») ; tout élément réservé porte `data-pg-admin` et n'est jamais envoyé à un autre profil |
| `Entityscope` | Entité des données client : entité à écrire à la création ; données techniques qui suivent l'imprimante ou le contrat ; données commerciales figées ; lignes orphelines (`findOrphans()`) ; tâche de contrôle `PrintgestionEntityScope` ; 1.0.4 : règle d'entité de GLPI Inventory (`inventoryReaches()`, `probeReaches()`, `relation()`), index des jobs, raison d'une sonde à zéro (`zeroReason()`) |
| `Cartridgehistory` | Détection automatique des changements de cartouche (hausse de niveau ≥ `detection_delta` %) ; toner sans pourcentage : pose constatée quand l'état bas se lève après la livraison (`detectStateInstalls()`, 1.0.3) |
| `Alert` | Calcul intelligent des alertes toner (vitesse de conso sur fenêtre 30 j) + **digest mail commercial** ; `listPriorityAlerts()` rend trois sortes de lignes : `wrong_printer`, `late_shipment` (partie, pose non constatée après `reminder_days`) et `late_delivery` (partie et **toujours pas livrée** au-delà du délai du transporteur, en jours ouvrés, `Delivery::delayThreshold()` ; pré-filtre SQL sur le plus court des seuils en jours calendaires, décompte exact ensuite en PHP) |
| `Alertview` | Table **matérialisée** des alertes et écran natif (recherche, colonnes verrou / référence, actions de masse Commander, Ne plus alerter, Réactiver) ; autres toners proposés à la commande (1.0.6) |
| `Tonercell` | Cellules du tableau « Alertes toner » (crochet `giveItem`) : niveau en barre, tous les toners, client court (1.0.6) |
| `Printernote` | Commentaires de l'imprimante (notes natives de GLPI) depuis Alertes toner et la Facturation : fenêtre, ajout, modification, suppression, colonne « Commentaire » (1.0.6, 1.0.7) |
| `Mailtemplate` | Mails du plugin (1.0.7) : présentation commune, neutre ; état d'un gabarit (actuel, livré avant, modifié), mise à jour sur place, carte « Modèles de mails » |
| `Expedition` | Cycle d'expédition des cartouches, **tous les circuits mail** (planif/achats/courtoisie/rappels) |
| `Demande` / `Demandeline` | Demande d'envoi (en-tête client + site, lignes) : statuts, contrôles avant validation, historique natif |
| `Guard` | Verrous anti-double-envoi (envoi en cours, demande ouverte, garde après pose, ticket récent) |
| `Sageimport` | Import du référentiel Sage par fichier : analyse, prévisualisation, rapport d'écarts, validation |
| `Sage` | Règle Gesconso : code client = nom de l'entité en forme de code (hérité du parent le plus proche), intitulé de livraison = première ligne des commentaires de cette même entité porteuse ; vérifications contre les référentiels importés |
| `Gesconso` | Fichier de commande Gesconso (9 colonnes), contrôles bloquants avant écriture, archivage en Document |
| `Snmpadapter` | Service (classe simple, sans table) : lecture fiable des niveaux SNMP — sentinelles, états bruts max/used/remaining, application des règles par constructeur |
| `Snmprule` | Règle de lecture SNMP par constructeur (ignorer / inverser une propriété) : table, carte de configuration, droit de configuration du plugin |
| `Collect` | Contrôle de la remontée (lecture seule) : prérequis, états de collecte datés par le journal d'import GLPI, agents et versions, valeurs de consommables et compteurs par modèle, doublons de numéro de série |
| `Agentdeploy` | Déploiement Agent : onglet de l'entité (TAG, règle d'affectation, agents), installeur GLPI Agent servi et vérifié, paquet Windows pré-paramétré |
| `Raccordement` | Assistant de raccordement des imprimantes (5 étapes, **une seule ouverte à la fois**, journal horodaté replié), page « Raccordements » (actions massives natives, `cleanDBonPurge()`), bloc 3 de l'onglet Déploiement Agent de l'entité |
| `Collectsetup` | Service (sans table) : configuration de collecte créée dans GLPI Inventory (plage, identifiants SNMP, modules de la sonde, tâches), déclenchement, vérification adresse par adresse |
| `Probefilter` | 1.0.2, sans table : règle d'import de GLPI « Print Gestion — sondes : seulement les imprimantes » et son critère (découverte réseau d'une sonde), état et remise en état, refus répétés |
| `Raccordementdetail` | Lieu, commentaire et contrat des imprimantes d'un raccordement : saisie en attente avec les sélecteurs natifs de GLPI (étape 3), application aux imprimantes remontées avec verrou natif (étape 5) |
| `Printeragent` | Fiche imprimante : sonde responsable (plage et tâche GLPI Inventory), version, dernier contact, dernier inventaire réseau réussi ; dans la carte native « Informations d'inventaire », sinon sous le formulaire ; 1.0.4 : sonde responsable trouvée par preuves, raison quand aucune sonde ne la relève, boutons « Déplacer la sonde » et « Relever quand même » |
| `Agentsetting` | Sondes : dernière version connue de GLPI Agent (GitHub, saisie), conformité, réglages de mise à jour par sonde, paquet de consigne, imprimantes collectées, statut du PC sonde ; onglet de la fiche Agent et page « Sondes » |
| `Agentcompat` | Compatibilité d'une version de GLPI Agent avec les installeurs, avant de la servir : fichiers publiés et empreintes, winget, fichiers sources de chaque point comparés sur GitHub à la dernière version validée ; refus à l'enregistrement si un point est à vérifier (« Servir quand même » à part) ou absent ; carte de la page « Installeur », ligne de la carte de santé |
| `Agentversion` | Version de chaque sonde et son dernier changement : relevé réussi après la mise à jour (version validée) ou avertissement passé le délai |
| `Agentalert` | Alertes « sonde sans contact » et « imprimante qui ne remonte plus » (tâche quotidienne), réglages et action dans « Agent cleanup », cartes du tableau de bord |
| `NotificationTargetAgentalert` | Notifications natives des alertes de sondes (sonde sans contact, imprimantes qui ne remontent plus) |
| `Collectfrequency` | Fréquence des relevés d'imprimantes par entité (héritée, quotidienne par défaut) : décision commerciale, réglée par l'administrateur du plugin seulement (chevron « Fréquence des relevés » sous les installeurs, droit de configuration en modification ; le technicien n'en voit ni texte, ni champ, ni bouton), planification des tâches GLPI Inventory des raccordements, seuil « muette » des imprimantes ; **écrit directement `datetime_start` dans la table des tâches de GLPI Inventory** (le plugin voisin refuse de modifier une tâche active) — garde-fou `assertInventoryTaskColumns()` : colonnes `datetime_start`/`datetime_end` vérifiées, sinon exception (tâche automatique en erreur, journal du plugin, ligne rouge dans l'onglet de l'entité, message dans l'assistant) ; à reprendre par une voie du plugin voisin quand elle existera (`tests/securite/prerequis.py`, section 2) |
| `NotificationTargetDemande` | Notifications natives GLPI des demandes d'envoi (proposée, relance, exportée) |
| `Contractalert` | État et activation des alertes de contrat natives GLPI ; le bouton « Activer les alertes de contrat natives » écrit dans la configuration de GLPI : droit natif `config` en écriture exigé (affichage et enregistrement), sinon bouton désactivé avec la raison |
| `Snmpmapping` | Mapping constructeur + propriété SNMP → modèle de cartouche + couleur |
| `Cartridgesnmp` | Onglet sur fiche CartridgeItem : binding direct cartouche ↔ propriétés SNMP |
| `Billing` / `Billingview` | Coût à la page + table matérialisée **par utilisateur** (le calcul dépend de la période choisie) ; les trois critères (contrat, compteur, activité) sont ceux de l'écran Facturation — cochés par défaut, gardés en session, portés par l'export Excel et la clé de cache —, plus un réglage |
| `PrinterCostsTab` | Onglet « Coût à la page » sur la fiche imprimante : prix et coûts (droit `billing` READ) |
| `PrinterThresholdsTab` | Onglet « Seuils d'alerte » sur la fiche imprimante : seuils et rendement propres (droit `dashboard` READ, UPDATE pour enregistrer) |
| `Tracking` | Intégrations externes : BL signés du plugin Gestion (le suivi des colis est dans `Glstracking`) ; lien avec le plugin Gestion : `isGestionPresent()` (la table des BL existe, donc le plugin a été installé un jour) décide si la carte « Liaison avec le plugin Gestion » s'affiche ; `isGestionUsable()` (plugin actif, son module « Bons de livraison » allumé — Gestion 1.8.7, `PluginGestionHub::moduleOn('bl')` — ET table présente) dit si elle peut fonctionner, déduit du réel ; `isGestionLinkEnabled()` est l'interrupteur de cette carte, **activé par défaut** (valeur absente = activée), rangé dans `glpi_configs` contexte `plugin:printgestion` sous `gestion_link_enabled` et non dans une colonne — un réglage qui doit exister sur une base déjà installée, alors que `Schema::install()` ne crée que les tables absentes et n'ajoute pas de colonne ; `isGestionLinkActive()` = interrupteur ET utilisable, et c'est lui que lisent `link_bls`, `search_bls`, `expedition.form.php` et le dashboard ; le passage en « livrée » sur BL signé tient sur **trois couches**, du plus immédiat au dernier filet : **(1)** le plugin Gestion appelle `onGestionBlSigned()` juste après chaque signature (`front/traitement.php` ×2, `front/traitement_combined_multi.php` ×1, sous `class_exists` + `try/catch` — une erreur de Print Gestion ne fait jamais échouer une signature), ce qui donne l'immédiateté ; ces trois appels vivent chez Gestion, donc **une mise à jour de Gestion peut les emporter** et `tests/securite/livraison.py` vérifie qu'ils sont toujours là ; **(2)** `syncOnDisplay()` à l'ouverture des écrans qui affichent ou consomment le statut (`dashboard_expeditions.php`, `dashboard_alerts.php`) et `ajax/link_bls.php` au rattachement d'un BL déjà signé — du SQL local, deux jointures indexées, sans réseau ni quota (ce que la règle de GLS interdit, c'est d'appeler un transporteur au chargement d'une page, pas de lire sa propre base ; jamais d'exception vers la page) ; **(3)** la tâche **horaire** `PrintgestionCheckAlerts` rattrape ce qu'aucun clic n'a déclenché (BL importé déjà signé, `signed` basculé directement en base, appel direct en échec), et `PrintgestionTrackingUpdate` ferme la marche. Perdre la couche 1 ne casse rien : on retombe sur une heure au pire ; `findDeliveredFromGestion()` rend des constats (datés de `doc_date`, la signature, pas du passage) que `onGestionBlSigned()` remet à `Delivery` : plus aucune écriture de statut ici. Le passage automatique en « livrée » sur BL signé ne touche pas au verrou anti-doublon (statut actif, seule la pose détectée clôt l'envoi ; prouvé par `tests/securite/bl.py`) ; configuration « Suivi GLS » : `gls_client_id` en clair, `gls_client_secret` chiffré (GLPIKey), jamais réaffiché (« •••••••• défini le », « Remplacer »), « Retirer les clés » ; aucun interrupteur, aucune URL, aucune fréquence — des clés et un dernier appel réussi = suivi actif ; les URL de l'API sont des constantes du code (client GLS : bloc 4) ; les anciennes clés UPS / GLS / Chronopost et leurs fonctions vides sont supprimées ; aucun transporteur présélectionné à l'expédition, choix explicite exigé |
| `Reminder` | Les 3 tâches cron GLPI (voir §7) |
| `Dashboardactions` | Menu contextuel et modales des écrans Expéditions et Coût à la page (modifier l'expédition, BL) |
| `Probekey` | 1.0.3 : clé, vérification de nuit, mise à jour et comptes rendus de chaque sonde ; réponses de `front/probe.php` ; colonne « Dernière vérification », santé de la configuration |
| `Probeinstall` | 1.0.3 : pose et retrait du script de sonde (Windows, Linux, macOS), consigne d'une sonde déjà en place |
| `Printerstatus` | 1.0.3 : relevé d'état des imprimantes (classement des alertes, historique, seuil de blocage), onglet « Erreurs et alertes », note de l'onglet Cartouches, purge |
| `Cartridgefill` | 1.0.3 : consommables que l'agent ne range pas, ajoutés à l'onglet Cartouches et protégés de l'inventaire ; rapport « Ce que remonte chaque modèle » |
| `Probeevent` | 1.0.3 : erreurs des sondes (signalées par le PC, constatées par GLPI), ouverture, fermeture, veilleurs, carte « Erreurs de la sonde » |
| `Probecommand` | 1.0.3 : commandes à distance d'une sonde (test, capture, journal, inventaire immédiat, relance de l'agent), carte « Commandes à distance », `front/probecommand.php` |
| `Autoticket` | 1.0.3 : tickets GLPI automatiques des imprimantes et des sondes en difficulté, carte de configuration, tâche `PrintgestionAutoTickets` |
| `Printerexclusion` | 1.0.3 : « Ne plus remonter » (règle d'import par imprimante, liste des exclues, entretien) ; 1.0.4 : numéros de série en double, lus par lots (`getSerialHolders()`, `findActiveTwins()`), communs au raccordement, à « Relever quand même » et à « Remonter à nouveau » |
| `Billingcounters` | 1.0.3 : pages d'une partie de période (remises à zéro, relevés écartés, sauts), sans table |
| `Probemove` | 1.0.4 : « Déplacer la sonde et tout ce qui va avec » (`front/probemove.php`) : aperçu signé, six étapes, reprise, suivi, avertissement après un transfert natif ; sans table (état dans `glpi_configs`) ; 1.0.5 : dix sondes au plus d'un coup (action massive), choix du TAG, entité de départ |
| `Agenttoken` | Clés temporaires des fichiers d'installation, de retrait et des consignes ; 1.0.5 : table `installkeys`, un lot de clés par fichier, un seul PC, vérification à l'ouverture (`PGCLE …`) |
| `Installlink` / `NotificationTargetInstalllink` | 1.0.5 : lien d'installation partagé avec le client (`front/installlink.php`, sans session), code envoyé par mail |
| `Tagrename` | 1.0.5 : TAG d'une entité changé, envoyé aux sondes par leur script ; ancien TAG traduit pendant la transition |
| `Directtarget` | 1.0.4 : « Relever quand même » (`front/directtarget.php`) : cibles directes du job d'inventaire réseau d'une sonde, garde-fous, retrait ; sans table |
| `Purge` | 1.0.4 : effacements et mises à jour par paquets bornés en temps, journal des raccordements après 365 jours ; sans table |

---

## 3. Modèle de données

Le schéma est **versionné** (`inc/schema.class.php`) : la version installée est enregistrée dans la
configuration GLPI (`glpi_configs`, contexte `plugin:printgestion`, clé `schema_version`) et chaque
évolution est une étape de migration jouée une seule fois lors du « Mettre à jour » (voir doc maintenance §2).

| Table | Contenu |
|---|---|
| `glpi_plugin_printgestion_configs` | Configuration singleton (id=1) : features, seuils, rôles mail, IDs gabarits, installeur GLPI Agent ; dernière version connue de GLPI Agent, mise à jour automatique des nouveaux paquets, statut des PC sondes |
| `glpi_plugin_printgestion_toner_readings` | Snapshots horodatés des niveaux toner (purge > 400 j, `Tonerreading::RETENTION_DAYS` : graphique des cartouches sur l'année) |
| `glpi_plugin_printgestion_cartridge_history` | Changements de cartouche détectés |
| `glpi_plugin_printgestion_alerts` | Alertes émises (traçabilité + anti-doublon mail 24 h) |
| `glpi_plugin_printgestion_alert_snoozes` | Mises en sommeil d'alertes (par toner ou par imprimante) ; 1.0.6 : `until_replaced`, `level_ref`, `cleared_since` (« jusqu'au remplacement ») |
| `glpi_plugin_printgestion_alertview` | **Matérialisée** : 1 ligne par couple imprimante/toner pour le Search natif ; 1.0.6 : `last_install`, `printer_levels` |
| `glpi_plugin_printgestion_expeditions` | Expéditions de cartouches (statuts, transporteur, group_id, users) ; suivi GLS : `tracking_key` (clé interrogée), `tracking_suffix`, `tracking_status` (code GLS, fait foi), `tracking_label` (dernier événement, français, affichage seulement), `tracking_event_datetime` (telle que GLS l'envoie, décalage compris ; heure locale et règle des 30 jours dérivées à la lecture), `tracking_event_place`, `tracking_checked_at`, `tracking_failures`, `tracking_state` (`tracked`, `unknown`, `unrecognized`, `silent`, `final`), `tracking_parcels` (JSON, un colis par entrée) |
| `glpi_plugin_printgestion_demandes` | Demandes d'envoi : client (entité), site de livraison, statut, mode et contact de livraison, validation, annulation |
| `glpi_plugin_printgestion_demandelines` | Lignes de demande : imprimante, toner, cartouche, quantité, prix unitaire, contrat, statut, `is_reproposable` (annulée « reproposable tout de suite » : ne bloque pas la proposition 30 jours ; beta2) |
| `glpi_plugin_printgestion_sagedeliveries` | Adresses de livraison Sage (plusieurs par client) : vérification des intitulés de livraison, avertissement seulement |
| `glpi_plugin_printgestion_sagearticles` | Articles Sage (référence rapprochée de `CartridgeItem.ref`) |
| `glpi_plugin_printgestion_sageimports` | Trace des imports (référentiel, fichier, auteur, volumes) ; type `compat` (consommables compatibles, beta4) : `nb_absent` = références ignorées, `nb_linked` = compatibilités ajoutées |
| `glpi_plugin_printgestion_cartridgecapacities` | Capacité (pages) d'un consommable sur un modèle d'imprimante (unique cartouche × modèle) : importée du fichier fournisseur ou corrigée sur la fiche de la cartouche (`is_manual` = 1 : un import ne la remplace pas), auteur, date ; beta4 |
| `glpi_plugin_printgestion_alerttransfers` | Alertes transférées par mail (beta5) : imprimante, emplacement, rôles (`planif`, `technicien`), message, auteur, date ; relue 30 jours pour la colonne « Transférée » |
| `glpi_plugin_printgestion_billingschedules` | Envois programmés des compteurs (beta5) : entité du client, cadence en mois, imprimantes décochées, destinataires (utilisateurs, adresses), prochain envoi, jour de la série (`anchor_day`, 1.0.3 ; 0 = celui du prochain envoi), dernier résultat |
| `glpi_plugin_printgestion_readingrequests` | Relevés demandés aux clients (beta5) : imprimante, empreinte SHA-256 de la clé du lien (jamais la clé), adresses, envoi, expiration, réponse, alerte |
| `glpi_plugin_printgestion_snmprules` | Règles de lecture SNMP par constructeur (ignorer / inverser une propriété) |
| `glpi_plugin_printgestion_expedition_bls` | Liaison expéditions ↔ BL du plugin Gestion |
| `glpi_plugin_printgestion_purchaseorders` | Transmission aux Achats : une ligne par commande enregistrée (groupe d'expéditions), origine, fichier archivé, lignes du mail, statut d'envoi (`pending`, `sending`, `sent`, `failed`), tentatives, dernière erreur, dates d'envoi et de notification |
| `glpi_plugin_printgestion_snmp_mapping` | Mapping constructeur/propriété SNMP → cartouche |
| `glpi_plugin_printgestion_cartridge_snmp` | Bindings directs cartouche ↔ propriété SNMP |
| `glpi_plugin_printgestion_contractrates` | Tarifs €/page N&B / Couleur par contrat |
| `glpi_plugin_printgestion_contractfees` | 1.0.8 : forfaits mensuels d'un contrat (nom, € par mois, du … au …) ; `version_of` = le forfait dont la ligne est un changement de montant, 0 pour le forfait lui-même |
| `glpi_plugin_printgestion_billing` | Lignes de facturation calculées |
| `glpi_plugin_printgestion_billing_view` | **Matérialisée par utilisateur** : coût à la page pour le Search natif ; `contract_price` = forfait de la période (beta3) ; `contractfees_id` = ligne d'un forfait de contrat, sans imprimante (1.0.8) |
| `glpi_plugin_printgestion_historical_yields` | Rendements historiques (pages/cartouche) |
| `glpi_plugin_printgestion_printer_thresholds` | Seuils d'alerte personnalisés par imprimante |
| `glpi_plugin_printgestion_printerrates` | Tarif à la page propre à une imprimante (N&B, couleur ; vide = tarif du contrat) et son prix du contrat (`contract_price`, forfait en € par mois, vide = aucun ; beta3), contrat choisi (`contracts_id`, 0 = choix automatique ; 1.0.8), créée par la mise à jour 1.0.2 |
| `glpi_plugin_printgestion_toner_overrides` | « Niveau figé suspect » forcé à la main par imprimante et toner (1 / 0), effacé au changement de cartouche |
| `glpi_plugin_printgestion_raccordements` | Raccordements d'imprimantes : entité, sonde, statut, identifiants SNMP, plages et tâches GLPI Inventory utilisées, objets créés, dates des étapes |
| `glpi_plugin_printgestion_raccordementips` | Adresses déclarées d'un raccordement et leur résultat (équipement trouvé, son entité) ; lieu, commentaire et contrat en attente, imprimante et date de leur application |
| `glpi_plugin_printgestion_raccordementlogs` | Journal horodaté d'un raccordement : étape, niveau, auteur, message |
| `glpi_plugin_printgestion_agentsettings` | Réglages de mise à jour par sonde : agent (unique), mise à jour automatique, version cible, auteur, dates |
| `glpi_plugin_printgestion_agentversions` | Suivi des versions de GLPI Agent par sonde : agent (unique), version, version d'avant, date du changement, dernier relevé réussi à cet instant, dates de confirmation et d'avertissement. Créée au premier calcul de la vue des sondes, effacée avec l'agent |
| `glpi_plugin_printgestion_agentalerts` | Alertes de sondes : type (sonde sans contact, imprimante qui ne remonte plus), entité, sonde, imprimante, motif, début, notification, fin ; une seule alerte ouverte par sonde ou par imprimante (colonne générée `open_lock`) |
| `glpi_plugin_printgestion_collectfrequencies` | Fréquence des relevés d'imprimantes par entité : entité (unique), unité (`hourly`, `daily`), nombre, auteur, dates ; sans ligne, l'entité hérite de sa parente, sinon quotidienne |
| `glpi_plugin_printgestion_probekeys` | 1.0.3 : une ligne par sonde — entité, agent, nom du PC, système, empreinte SHA-256 de sa clé (unique ; jamais la clé), mise à jour automatique, demande « maintenant », versions du script et de l'agent, dernier contact et adresse, dernière vérification, état de la mise à jour (`uptodate`, `sent`, `done`, `failed`, `busy`, `manual`, `noinstaller`), message, versions d'avant et visée, dernier relevé d'état (date, imprimantes lues), première demande de relevé restée sans réponse (`status_asked`) |
| `glpi_plugin_printgestion_probeevents` | 1.0.3 : erreurs des sondes — entité, agent, clé, nom du PC, où (`source` : `installation`, `lanceur`, `script`, `agent`, `maj`, `releve`, `connexion`, `tag` (1.0.5), `serveur`), code, message, détail, occurrences, début, dernière, fin (vide = en cours) ; 12 mois |
| `glpi_plugin_printgestion_printerexclusions` | 1.0.3 : imprimantes que les sondes ne remontent plus — imprimante (unique), entité, nom, numéro de série ou adresse MAC reconnus, règle d'import, auteur, date |
| `glpi_plugin_printgestion_printerstates` | 1.0.3 : état de chaque imprimante au dernier relevé de sa sonde (unique par imprimante) — réponse ou erreur, `hrPrinterStatus`, `hrDeviceStatus`, `hrPrinterDetectedErrorState`, écran |
| `glpi_plugin_printgestion_printerevents` | 1.0.3 : situations signalées par une imprimante — signature, source (alerte, état), nature, code, groupe, sévérité, niveau de formation, libellé, écran, début, fin, dernier relevé qui l'a vue, alerte ; une seule ouverte par imprimante et par signature (colonne générée `open_lock`) ; 365 jours, 90 pour une information (1.0.6) |
| `glpi_plugin_printgestion_cartridgefills` | 1.0.3 : lignes de `glpi_printers_cartridgeinfos` ajoutées par le plugin (unique imprimante × propriété) et la description lue sur l'imprimante |
| `glpi_plugin_printgestion_errorfrequencies` | 1.0.3 : rythme du relevé des erreurs des imprimantes par entité — entité (unique), heures (1, 2, 3, 4, 6, 12, 24), auteur, dates ; sans ligne, héritée de la parente, sinon toutes les heures |
| `glpi_plugin_printgestion_probecommands` | 1.0.3 : commandes à distance — entité, clé et agent de la sonde, commande, imprimante, état (`pending`, `sent`, `done`, `failed`, `expired`), auteur, résultat (2 Mo au plus), erreur, dates de demande, de remise et de fin ; 30 jours |
| `glpi_plugin_printgestion_autotickets` | 1.0.3 : épisodes des tickets automatiques — entité, sujet (`printer:<id>`, `probe:<agent>`, `probekey:<clé>`), objet, ticket, problèmes (JSON), début, fin et ce qui a été fait à la fin ; un seul ouvert par sujet (colonne générée `open_lock`) |
| `glpi_plugin_printgestion_printerratehistories` | 1.0.3 : versions passées du tarif propre d'une imprimante — N&B, couleur, prix du contrat, contrat choisi (`contracts_id`, 1.0.8), du … au …, auteur, entité |
| `glpi_plugin_printgestion_installkeys` | 1.0.5 : clés des fichiers d'installation — empreinte SHA-256 (unique), lot (`bundle`), usage (`pull`, `report`, `enroll`, `progress`), système, lien d'origine, entité, données (JSON : TAG, fichiers promis), PC qui a réservé le lot, utilisations et maximum, fin, dates de récupération, de fermeture et d'annulation, auteur ; 90 jours après la fin |
| `glpi_plugin_printgestion_installlinks` | 1.0.5 : liens d'installation partagés — entité, TAG, empreinte du lien (unique), adresse du client, adresses d'imprimantes, fin ; empreinte du code, sa fin, ses essais, ses envois ; empreinte du déblocage ; téléchargements, dates (premier téléchargement, installation, annulation), système, PC, auteurs ; 90 jours après la fin |
| `glpi_plugin_printgestion_tagrenames` | 1.0.5 : TAG à porter aux sondes — entité, ancien, nouveau, auteur, dates ; `agents_id` : 0 = toutes les sondes de l'entité (TAG renommé), sinon cette sonde seule (« Changer de TAG » d'un déplacement) ; `date_end` : le jour où cette sonde a pris le TAG, vide tant qu'elle l'attend |
| `glpi_plugin_printgestion_hubprefs` | Ordre des cartes « Modules » de l'accueil, par utilisateur : utilisateur (unique), clés des catégories en JSON (`card_order`), date ; sans ligne, l'ordre par défaut. Créée à la première lecture (`Schema::createIfMissing()`), effacée avec l'utilisateur (`item_purge` → `Cleanup::forUser()`) |
| `glpi_plugin_printgestion_userprefs` | Préférences personnelles (beta6) : par utilisateur, ce qu'il masque pour lui-même (`hide_alerts`, `hide_demandes`, `hide_ordertoday`) |
| `glpi_plugin_printgestion_table_prefs` | Préférences d'affichage des tableaux par utilisateur |

**Entité des données client.** `entities_id` et `is_recursive` sont portés par les tables
rattachées à une imprimante, à une expédition, à une demande ou à un contrat ; `demandes` a son entité depuis 1.3.1 et
reçoit `is_recursive` (0). GLPI traite alors ces objets comme rattachés à une entité (`isEntityAssign()`) : droits sur un
objet (`canViewItem`, `canUpdateItem`), moteur de recherche et actions de masse natives restreignent d'eux-mêmes. Les
contrôles du plugin (`PluginPrintgestionSecurity`) restent une seconde barrière et lisent la même entité. Deux règles,
selon la nature de la donnée :

| Nature | Tables | Au transfert de l'imprimante (ou du contrat) |
|---|---|---|
| Technique | `toner_readings`, `historical_yields`, `cartridge_history`, `printer_thresholds`, `alert_snoozes` ; `contractrates`, `contractfees` (suivent le contrat) | Suit l'imprimante (le contrat) aussitôt : hook `item_update` sur `Printer` et `Contract` |
| Commerciale | `expeditions`, `alerts`, `expedition_bls`, `demandes`, `demandelines` | Ne suit jamais : entité figée à la création, jamais recalculée |

- **écriture** : chaque insertion pose l'entité de l'objet de rattachement (`Entityscope::forPrinter()`,
  `forExpedition()`, `forContract()` ; relevés toner : entités chargées en une requête) ; une liaison BL prend celle de
  son expédition, un rappel « non posée » celle de son envoi. Une réattribution d'envoi vers une autre imprimante ne
  change pas son entité ;
- **lecture** : écrans, listes, exports et contrôles d'accès des envois, alertes, liaisons BL et demandes filtrent sur
  l'entité de la ligne (`Security::canAccessRow()`, `getAccessibleExpedition()`, `getAccessibleAlert()`), jamais sur
  l'entité actuelle de l'imprimante : après un transfert de A vers B, un compte de B ne voit rien de l'historique
  commercial de A, un compte de A le garde ;
- **contrôle** : tâche quotidienne `PrintgestionEntityScope` (`Entityscope::reconcile()`), limitée aux données
  techniques : elle recale toute ligne en écart et journalise chaque correction en `[ERREUR]` (un écart révèle un
  chemin d'écriture qui a oublié l'entité). Elle ne lit pas les tables commerciales : une expédition dont l'entité
  diffère de celle de son imprimante n'est pas une erreur ;
- **à l'installation initiale (historique)** : entité des données commerciales recalculée à leur date de création, d'après l'historique GLPI de
  l'imprimante (changements d'entité, option 80 ; de récursivité, option 86) ; une expédition réattribuée reprend son
  imprimante d'origine (note « Réassignée depuis l'imprimante #N ») ; liaisons BL et lignes de demande prennent l'entité
  de leur expédition ou de leur demande ;
- **lignes orphelines** : imprimante (expédition, demande, contrat) introuvable à l'écriture ou purgée avant que
  l'entité ne soit connue : entité racine, non récursive, donc invisible des comptes clients. Jamais rattachées d'office
  à une autre entité ni supprimées : `Entityscope::findOrphans()` les liste (objet de rattachement absent et entité
  racine non récursive) dans la configuration du plugin (carte « Lignes sans objet de rattachement », comptes de la
  racine), dans le journal de la tâche quotidienne, pour qu'un administrateur tranche.
Hors périmètre : tables globales (référentiel Sage, mappings et règles SNMP, liaisons cartouche) et tables déjà
rattachées à une entité (raccordements et leurs adresses et journaux via le raccordement, fréquences, alertes de
sondes, réglages de sonde via l'agent natif).

**Colonnes et valeurs de la 1.0.3 (suite)**, posées par `Schema::ensureLate()` sur une base déjà en 1.0.3 (voir
« 1.0.3 (suite) ») : `configs` (les quinze réglages de `Config::TONER_SETTINGS`, les neuf `billing_*`,
`clientreading_day`, `autoticket_settings`) ; `alertview` (`estimate_source`, `readings_age`) ; `historical_yields`
(`counter`) ; `purchaseorders` (`send_planif`, `send_courtesy`, `followups_sent`, `courtesy_done`) ; `expeditions`
(`tracking_warning`, `public_checked_at`, `public_misses`, `public_next_at`, `slot_missing_since`) ; `priority_mutes`
(`toner_status`) ; `printerstates` (`supplies_hash`) ; `printerevents` (`date_solved`, `users_id_solved`) ; `contractrates` (`date_start`, `date_end`, `closed_by` : le
tarif qui l'a terminé) ; `printerrates` (`date_start`, vide = « toujours ») ; `billing_view` (`flags`, `flags_text`,
`last_reading`) ; `manualreadings` (`source`, `warnings`) ; `readingrequests` (`batch_id` et son index, `warnings`,
`date_warned`) ; `probekeys.status_asked`,
`agentviews.probe_error` et `probe_error_label` ; valeurs `agentalerts.type` = `probe_error`, `alerts.alert_type` =
`early_install`.

**Colonnes de la 1.0.5** : `probekeys` (`sonde_sha`, empreinte du script du PC ; `sonde_due_sha`, celle que le serveur lui
propose ; `sonde_old_since`, depuis quand) ; `configs.gabarit_lien_code`.

**Table et colonnes de la 1.0.8**, posées aussi par `Schema::ensureLate()` sur une base déjà en 1.0.8 : `contractfees` ;
`printerrates` et `printerratehistories` (`contracts_id`) ; `billing_view` (`contractfees_id`).

---

### Installation, version, désinstallation

- **Une seule version de schéma, 1.0.0**, sans chemin de mise à jour : `hook.php` refuse l'installation par-dessus une
  autre version (`Schema::refusal()`), rien n'est touché. Le schéma est relevé et généré, pas écrit à la main (voir
  DOC_MAINTENANCE §2) ; `installation.py` prouve à chaque passe l'égalité avec le relevé de référence.
- **Désinstallation** (`hook.php`) : tables, tâches, notifications et gabarits, droits, préférences d'affichage,
  recherches, configuration du plugin, cache, journal, installeurs, fichiers temporaires, liens documents. Restent :
  règle d'affectation par TAG, TAG des entités, objets GLPI Inventory des raccordements, historique natif, documents.

## 4. Flux toner : du SNMP à l'alerte

```
GLPI inventaire SNMP ──> glpi_printers_cartridgeinfos
        │  (cron 1, quotidien)
        ▼
Tonerreading::snapshotAllPrinters() ──> toner_readings (horodaté)
        │
        ├─> Cartridgehistory::detectChanges()   hausse ≥ detection_delta % = cartouche changée
        │                                        → Expedition::markInstalledOnDetection()
        ├─> Cartridgehistory::detectStateInstalls()   toner sans %, cartouche livrée, état bas levé = posée
        │                                        (même chemin ; réglage state_install_detect)
        │  (cron 2, horaire)
        ▼
Alert : pages restantes = niveau fiable × rendement (mesuré sur le cycle, sinon historique, sinon rendement réglé
        sur l'imprimante, sinon capacité du consommable sur ce modèle (beta4), sinon défaut)
        − pages imprimées depuis ; jours restants = pages restantes / cadence (pages/jour lissées sur 28 j)
        jours montrés et jugés seulement si isMeasured() (1.0.7) : 14 jours de relevés, rendement autre que le défaut
        (relevé « niveau figé » : niveau inchangé malgré l'impression → conservé, marqué is_suspect)
        │
        ├─> statuts : ok / watch / critical (seuils config + seuils par imprimante ; jours fiables : % général ramené à 5)
        ├─> sendPendingAlerts() : mail commercial DIGEST (1 mail/run, voir §6)
        └─> Alertview::rebuild() : matérialisation pour le dashboard Search natif
```

Résolution de la cartouche à commander pour une propriété SNMP (`Snmpmapping::resolveCartridge`), **stricte** :

1. modèle d'imprimante obligatoire (sinon : référence non résolue) ;
2. liaison directe (`cartridge_snmp`), restreinte aux cartouches déclarées compatibles avec le modèle ;
3. à défaut, type du mapping SNMP (`snmp_mapping`), restreint aux cartouches de ce type compatibles avec le modèle ;
4. plusieurs candidates à la même étape : celle de l'entité de l'imprimante si elle est seule, sinon ambiguïté
   (référence non résolue — jamais de choix arbitraire).

- **Liaison directe** (onglet Print Gestion de la cartouche, `Cartridgesnmp`) : toutes les propriétés remontées
  par les imprimantes des modèles compatibles, quelle que soit la valeur (pourcentage, OK / WARNING, pages…),
  états bruts `…max` / `…used` / `…remaining` ramenés à leur emplacement ; une liaison existante reste affichée
  même si plus aucune imprimante ne remonte la propriété. L'enregistrement ne modifie que les propriétés
  affichées (plus de purge puis réinsertion).
- **Noms des propriétés** : ceux de l'inventaire GLPI (`Glpi\Inventory\Asset\Cartridge::knownTags()`), type +
  couleur pour les emplacements colorés (`tonerblack`, `drumcyan`, `cartridgeyellow`), sans couleur pour
  `developer`, `wastetoner`, `maintenancekit`, `fuserkit`, `transferkit`, `cleaningkit`. Mapping SNMP pré-rempli
  à l'installation avec les quatre toners et les kits, sous les seuls libellés que l'inventaire produit ; les anciennes
  lignes sous d'autres libellés (« Toner Noir », `developercyan`…) ne sont plus posées, si elles n'ont pas été
  modifiées et qu'aucune imprimante ne les remonte.

Aucun repli sans modèle (liaison toutes imprimantes confondues, type seul toutes marques). Référence non
résolue = cartouche non commandable : badge « Réf. non résolue » avec le motif, exclue de la fenêtre de
commande, refus côté serveur. Les synchronisations de l'onglet Cartouches natif ignorent aussi ces emplacements.
**Lecture des niveaux** (`inc/snmpadapter.class.php`, utilisée par les relevés, les alertes, les verrous et
l'amorçage des cartouches) :

- sentinelles de la Printer MIB (RFC 3805) : `-1` non mesurable, `-2` inconnu, `-3` « il en reste » —
  jamais lues comme un pourcentage (ni 0 %, ni 100 %) ;
- propriétés d'état brut `…max`, `…used`, `…remaining` : pas des emplacements ; si le pourcentage manque ou
  est une sentinelle, il est reconstitué (restant / max, ou (max − utilisé) / max) ;
- règles par constructeur (Configuration → « Lecture des niveaux SNMP ») : ignorer ou inverser une propriété,
  motif avec `*`, constructeur vide = tous ; aucune règle par défaut (un bac de récupération remonte déjà la
  place restante) ;
- données chargées une fois par requête (toutes les imprimantes), aucune requête par imprimante.

Aucun stock n'est lu ni affiché : le stock est dans Sage, que le plugin ne lit pas (échanges par fichier Excel
uniquement).

---

## 5. Cycle d'expédition

```
pending ──(planif saisit transporteur+tracking)──> shipped ──> transit ──> delivered ──> installed
                                                                (+ cancelled : annulée, jamais supprimée)
```

- **Envoi en cours** (`Expedition::ACTIVE_STATUSES`, sans borne de temps) : pending, shipped, transit
  **et delivered**. « Livrée » ne clôt pas l'envoi : seule la **pose** le fait.
- **Aucun statut lié au stock** : aucun statut `stock_empty` calculé sur le stock GLPI (le stock est dans Sage, que le
  plugin ne lit pas).
- **Clôture** : `installed` quand la pose est détectée (hausse de niveau, §4 ; toner sans pourcentage : état bas levé
  après la livraison), confirmée manuellement (fenêtre « Modifier expédition ») ou constatée sur une autre imprimante
  (réattribution) ;
  `cancelled` pour une annulation (aucune suppression de ligne).
- `delivered` : BL signé du plugin Gestion, API transporteur (cron 3) ou saisie manuelle — n'a plus
  d'effet sur le blocage. Rappels de pose et « expéditions en retard » couvrent aussi les livrées non posées.
- **Unicité garantie par la base** : au plus un envoi en cours par (imprimante, toner). Colonne générée
  `active_lock` (1 si en cours, NULL si posé/annulé) et clé unique `uniq_active_slot`
  (printers_id, toner_property, active_lock). Un doublon (double clic, commandes simultanées) lève
  l'erreur 1062, restituée à l'utilisateur comme un refus explicite (`Expedition::isDuplicateActiveError()`).
- `group_id` (UUID) relie les expéditions d'une même commande.

### Anti-double-envoi : les trois verrous (`inc/guard.class.php`)

Évalués pour une **machine** (l'imprimante et toute imprimante de la même entité portant le même n° de série ; dans
une autre entité, jamais la même machine : un envoi d'un client ne bloque pas un autre client) et un
**emplacement toner** (propriété SNMP), en requêtes groupées (`Guard::evaluate()`), par ordre de priorité :

| Verrou | Condition | Durée | Contournable |
|---|---|---|---|
| Envoi en cours | Un envoi ni posé ni annulé existe | Sans limite, jusqu'à la pose ou l'annulation | **Jamais** |
| Demande en cours | Une ligne de demande proposée ou validée, pas encore exportée | Jusqu'à l'export ou l'annulation | **Jamais** |
| Garde après pose | Pose détectée (`cartridge_history.is_detected = 1`) ou confirmée (`installed`) | `guard_days` (5 par défaut) après la pose | Oui |
| Ticket récent | Ticket non résolu lié à la machine, ouvert récemment | `guard_ticket_days` (10 par défaut, 0 = désactivé) | Oui |

- **Contournement** (consommation anormale) : niveau mesuré ≤ `guard_bypass_level` % (10 par défaut).
  Côté commande, le niveau est relu côté serveur (`Guard::evaluateLive()`), jamais pris du navigateur.
- **Cartouche posée sur la mauvaise imprimante** : la pose est enregistrée dans l'historique de
  l'imprimante qui l'a reçue (garde immédiate) ; l'imprimante prévue reste « envoi en cours » avec un
  message qui renvoie vers la réattribution, laquelle clôt l'envoi et la libère. La détection
  « mauvaise imprimante » (`Cartridgehistory::detectAndLogWrongPrinter()`) ne s'applique que si
  l'imprimante détectée n'attendait elle-même aucun envoi pour ce toner, et ne retient qu'un envoi
  **déjà parti** (`Expedition::DEPARTED_STATUSES` : expédié, en transit, livré) d'une autre imprimante
  de la même entité, du **même site** (racine du lieu) et de la **même référence** de cartouche, dans
  la fenêtre `wrong_printer_lookback_days`. Site ou référence inconnus : aucun rapprochement. L'alerte
  est une proposition (envoi, deux machines, dates) : aucune réattribution automatique. La réattribution
  manuelle (écran Expéditions) n'est acceptée que pour un envoi parti et vers l'imprimante où l'alerte
  en cours a détecté la pose (`Expedition::getReassignRefusal()`) ; annuler l'envoi ou confirmer sa pose
  résout l'alerte.
- Chaque ligne d'alerte porte son verrou (`lock`) ; le mail « toner bas » ignore les emplacements
  verrouillés (sauf contournement).
- **Écran des alertes** (moteur de recherche natif sur `alertview`) : colonnes Verrou (envoi en cours,
  demande en cours, garde, ticket, contournement), Motif du verrou et Référence non résolue ; l'action de
  masse « Commander » (droit validation UPDATE) refuse la commande entière si une ligne est non commandable.
- **Côté serveur** (`Expedition::createPurchaseOrder()`) : verrous réévalués avant toute écriture ; une
  seule ligne verrouillée fait refuser la commande entière avec la liste des lignes et leur motif ;
  lignes en double écartées ; commande sous contournement acceptée avec avertissement.

### Sous contrat / hors contrat (`Contractrate::getConsumablesCoverage()`)

- **Contrat en cours** (`Contractrate::notInForceReason()`, aligné sur `Contract::getNotExpiredCriteria()`
  du cœur) : ni supprimé ni modèle, date de début renseignée et atteinte, puis reconduction tacite, ou fin
  (début + durée en mois, calcul `DATE_ADD` MySQL) strictement postérieure à aujourd'hui. Sans durée et sans
  reconduction tacite : pas en cours (GLPI le considère expiré).
- **Choix du contrat** (`getContractIdForPrinter()`, aujourd'hui par défaut ; règle `chooseContract()`, que la
  Facturation applique partie par partie) : le contrat en cours, celui qui a des tarifs d'abord, sinon le plus
  récemment commencé ; un contrat terminé n'est plus retenu.
- **Sous contrat** : un contrat en cours dont le type natif figure dans la configuration
  (`consumables_contracttypes`, « Contrats — consommables inclus ») ; si plusieurs, le plus récemment
  commencé. **Hors contrat** sinon, y compris quand aucun type n'est paramétré. Le motif est restitué
  (contrat terminé, type non couvert, aucun contrat lié…).
- **Prix** : 0 uniquement sous contrat ; hors contrat la cellule Prix reste **vide**, jamais 0.

### Demandes d'envoi (`inc/demande.class.php`, `inc/demandeline.class.php`)

- **En-tête** (`glpi_plugin_printgestion_demandes`) : client = entité de l'imprimante, site de livraison =
  lieu racine (`Demande::getSiteLocationId()`), mode de livraison (envoi direct / technicien, information
  seule), contact et commentaire de livraison, validation et annulation (qui, quand, motif).
- **Lignes** (`glpi_plugin_printgestion_demandelines`) : imprimante, toner, cartouche résolue, quantité,
  prix unitaire (0 sous contrat ; vide ou saisi hors contrat), contrat retenu, niveau et jours estimés à la
  proposition, statut propre, expédition liée (renseignée à l'export).
- **Statuts** : `proposed` → `validated` → `exported` → `shipped` → `delivered` → `installed`, plus
  `cancelled`. Aucune suppression : `pre_deleteItem()` refuse, suppression et modification en masse
  interdites ; l'annulation est un statut.
- **Historique natif** : `dohistory` sur la demande ; ajouts et modifications de lignes journalisés sur la
  demande (ligne, champ, ancienne → nouvelle valeur). Toutes les écritures passent par `add()` / `update()`.
- **Anti-double-envoi** : une ligne ouverte (`proposed` / `validated`) est un verrou « demande » jamais
  contournable (`Guard`), au même titre qu'un envoi en cours. Unicité en base : colonne générée
  `active_lock` + clé `uniq_active_slot` (une ligne ouverte par imprimante et toner) ; `proposal_lock` +
  `uniq_open_proposal` (une demande proposée par entité et site). À l'export, l'expédition créée prend le
  relais du verrou. **Limite** : l'exclusion entre une ligne ouverte et un envoi en cours n'est pas garantie
  par la base (deux tables) ; elle repose sur `Guard`, réévalué côté serveur avant chaque écriture.
- **Proposition automatique** (`Demande::proposeFromAlerts()`, tâche `PrintgestionProposeDemandes`) :
  toners critiques ou à surveiller, non snoozés, sans verrou bloquant, sans ligne annulée depuis moins de
  30 jours sur la machine (`Demande::RECENT_CANCEL_DAYS`, sauf pose détectée ou confirmée depuis : une
  annulation n'est pas défaite au passage suivant, la commande directe reste possible ; une ligne annulée avec la case
  « reproposable tout de suite », `is_reproposable` = 1, ne compte pas) ; regroupement par client (entité) et
  site (lieu racine). **Un toner à surveiller ne déclenche pas d'envoi seul** : un site n'est proposé que s'il
  compte un toner critique, ou pour compléter sa demande déjà proposée ; un toner à surveiller n'y est ajouté
  qu'avec sa cartouche résolue (compteur « À surveiller en attente » du journal de la tâche). La demande
  proposée existante du groupe est complétée, sinon créée (contact prérempli
  depuis la fiche de la première imprimante). Chaque ligne : cartouche résolue (0 si non résolue, ligne
  bloquée à la validation), couverture contrat, prix 0 sous contrat ou vide. Verrous réévalués juste avant
  l'écriture ; une transaction par groupe, groupe en échec annulé en entier et journalisé.
- **Contrôles** (`Demande::checkLines()`, recalculés à l'instant pour les lignes ouvertes) : imprimante
  présente et dans l'entité de la demande, référence résolue, sous contrat / hors contrat, prix 0 interdit
  hors contrat, quantité, verrous (hors lignes de la demande elle-même).
- **Écran de validation** (onglet « Demandes d'envoi » : liste native, proposées par défaut ; fiche
  `front/demande.form.php`) : sur une demande proposée, mode / contact / commentaire de livraison, quantité
  (1 à 99), prix unitaire hors contrat (vide = Achats, **0 refusé**, champ inactif sous contrat) et annulation
  de ligne ; « Enregistrer » (`Demande::saveProposal()`, tout ou rien) et « Valider » (enregistre puis
  `Demande::validateDemande()`). Action de masse « Valider » sur la liste. Annulation d'une demande proposée
  ou validée avec motif obligatoire (`Demande::cancelDemande($reason, $reproposable)`) ; une demande dont toutes
  les lignes sont annulées passe annulée. Case « reproposable tout de suite » (`Demande::reproposableCheckbox()`)
  dans l'annulation de la demande et sous les cases « Annuler » des lignes (`cancel_reproposable`).
- **Retours en arrière (beta2)** — fiche (`showBackCard()`, POST `unvalidate` / `reopen`), actions de masse
  `pg_unvalidate` / `pg_reopen`, clic droit « Changer le statut › » :
  - `Demande::unvalidate()` : validée (pas encore exportée) → proposée, lignes validées → proposées, valideur et date
    effacés (gardés dans l'historique) ; refusé si une autre demande est proposée pour le même client et site
    (`getOtherProposedId()`, sinon `uniq_open_proposal` refuserait).
  - `Demande::reopenDemande()` : annulée → proposée, lignes annulées sans expédition (la plus récente par toner)
    → proposées si `Guard::evaluateLive()` (hors cette demande) les laisse libres, sinon gardées annulées avec le
    motif en avertissement ; aucune libre, ou lignes toutes parties en expédition, ou autre demande proposée :
    refusé.
  - `Demande::addLines($items, $own_transaction)` : mise en demande à la main (Alertes `pg_to_demande`,
    Expéditions `pg_requeue`) dans la demande proposée du client et du site (`findOrCreateProposed()`, partagé
    avec la proposition automatique, comme `insertProposedLine()`) ; ni niveau ni annulation récente ne
    l'empêchent, les verrous `Guard` oui. Une transaction par client et site ; notification `demande_proposed`
    pour une demande créée.
- **Validation, tout ou rien** : contrôles recalculés ; une seule ligne bloquante refuse la validation avec
  les motifs. Sinon, en transaction : cartouche résolue, contrat et prix mis à jour (0 sous contrat, prix 0
  hérité retiré d'une ligne passée hors contrat), lignes et demande « validée », valideur et date.
- **Contrôles avant export** (`Demande::prepareExport()`, carte « Contrôles avant export Gesconso » de la
  fiche) : lignes validées passées dans `Gesconso::prepare()` — code client Sage, intitulé de livraison,
  référence article, prix. Une seule ligne en défaut empêche d'exporter la demande, avec la liste des lignes.
  Affichés dès la proposition, à titre indicatif.
- **Export** (`front/demande.export.php`, `Demande::exportDemandes()`, droit validation UPDATE) : un fichier
  Gesconso pour la sélection de demandes validées. **Envoyer aux Achats** : verrous revérifiés, puis en
  transaction une expédition par ligne (la ligne `exported` cède son verrou à l'expédition), demandes
  `exported`, fichier archivé sur les demandes et les expéditions, transmission « en attente » ; mail aux
  Achats APRÈS la transaction (voir « Transmission aux Achats ») ; échec d'archivage = rien n'est enregistré. **Télécharger (test, sans envoi)** : même fichier, archivé sur les demandes avec la
  mention « non transmis », noté dans leur historique, sans mail, sans changement de statut ni expédition.
  Une seule ligne en défaut refuse l'export entier.
- **Suivi après export** (`Demande::syncFromExpeditions()`, tâches `CheckAlerts` et `TrackingUpdate`, aussitôt
  après une action sur une expédition — expédier, éditer, réattribuer : `syncForExpedition()` — et bouton
  « Actualiser les statuts » de la fiche, en POST ; l'ouverture de la fiche n'écrit rien et signale seulement les
  lignes en retard) : chaque ligne exportée suit son expédition (en attente → exportée,
  expédiée ou en transit → expédiée, livrée → livrée, posée → posée, annulée → annulée) ; l'en-tête prend le
  statut le moins avancé des lignes non annulées, annulée si toutes le sont.
- **Droits** : `plugin_printgestion_validation` (READ voir, UPDATE modifier / valider / annuler). La file
  est aussi visible avec la lecture des alertes toner, sans pouvoir agir. Pas de création manuelle.

### Référentiel Sage (`inc/sageimport.class.php`, `inc/sage.class.php`)

- **Aucune liaison directe avec Sage** : un fichier exporté de Sage est déposé à la main (module « Référentiel
  Sage », droit `sage` UPDATE). Formats : xlsx, xls, ods, csv (encodage et séparateur détectés). Première
  feuille, ligne 1 = en-têtes, reconnus sans casse ni accent, libellés ou noms de champs Sage :

  | Référentiel | Colonnes (obligatoires en gras) | Rôle |
  |---|---|---|
  | Adresses de livraison | **Code client**, **Intitulé livraison** (`LI_Intitule`), Code adresse (`LI_No`), Adresse, Code postal, Ville | Vérification : un intitulé absent des adresses de son client donne un avertissement |
  | Articles | **Référence** (`AR_Ref`), Désignation (`AR_Design`) | Vérification bloquante : cartouche dont la référence (`CartridgeItem.ref`) est absente du dernier import |

- **Règle Gesconso** (`Sage::describeRule()`), sans table de correspondance ni onglet : le **code client** est le
  nom de l'entité de l'imprimante s'il a la forme d'un code client Sage (`Sage::CODE_PATTERN` : majuscules,
  chiffres, « . _ - », 17 caractères au plus, sans espace), sinon celui de l'entité parente la plus proche dont
  le nom a cette forme ; l'**intitulé de livraison** est le champ natif **« Code » du lieu de livraison** (lieu de
  l'imprimante ou sous-lieu choisi à la commande) ou, s'il est vide, du lieu parent le plus proche qui en porte un
  — un client Sage a plusieurs adresses de livraison, une par lieu ou sous-lieu (`Deliverylocation`, ci-dessous).
  Aucun lieu n'en porte (ou imprimante sans lieu) : première ligne non vide du champ « Commentaires » de **l'entité
  qui porte le code**, une imprimante en sous-entité prenant code et intitulé sur l'entité parente porteuse. Ni
  l'un ni l'autre : la ligne est bloquée. La règle appliquée est affichée sur la
  fiche de la demande (« Export Gesconso (Sage) » : d'où viennent le code et l'intitulé, ce qui bloque, lien vers
  l'entité). `registration_number` (SIRET) n'est pas utilisé.
- **Déroulé** : analyse (contrôles : colonnes obligatoires, valeurs manquantes, doublons — bloquants ; codes
  clients en minuscules ou avec espaces — avertissement), prévisualisation (nouvelles, modifiées, inchangées,
  absentes) et **rapport d'écarts** (adresses : codes clients d'aucune entité à imprimantes ; entités à
  imprimantes sans code, sans intitulé, ou dont l'intitulé n'est pas une adresse de leur client dans le
  fichier ; lieux dont le « Code » n'est pas une adresse du client de leur entité ; articles : cartouches sans
  référence ou de référence absente du fichier), puis validation en
  transaction. L'analyse attend en session : rien n'est écrit avant validation. L'import ne modifie aucun
  objet GLPI.
- **Aucune suppression** : une ligne absente d'un nouvel import passe `is_in_last_import = 0` et ne sert plus
  à la vérification.
- **Périmètre** : rapport d'écarts limité aux entités de l'utilisateur ; le nom d'une entité hors de son
  périmètre n'y apparaît jamais.

### Consommables compatibles, fichier fournisseur (`inc/compatimport.class.php`, beta4)

Troisième type de fichier d'Import Sage (`Sageimport::TYPE_COMPAT`, même page, même droit `sage` UPDATE, plus le droit
natif de créer ou de modifier une cartouche). Contrairement aux référentiels Sage, il **crée des objets GLPI**.

- **Colonnes** : Fabricant, **Modèle**, Nom du consommable, **Référence** (`#Pièce` accepté), Capacité (pages). Lecture
  par `Sageimport::parseFile()` : une ligne répétée à l'identique (modèle, référence, nom) est comptée une fois et
  signalée (« Lignes 371 à 377 : identiques à la ligne 370 ») ; une capacité illisible est ignorée avec un
  avertissement (`parseCapacity()` : « 29000 », « 29 000 », « 29.000 pages »).
- **Rapprochement des modèles** (`familyCodes()`) : code de famille de chaque mot à chiffres du nom, sans la marque ni
  « Flow », « MFP », « Enterprise ». Lettre(s) + chiffres : une lettre et cinq chiffres → la lettre et les trois
  premiers (HP : E77822 et E77830 = `e778`, P57750 = `p577`) ; lettres finales ignorées (M553dn = `m553`). Chiffres +
  lettres : tel quel (Toshiba 2010AC, « e-STUDIO » retiré). Un nombre seul (« 600 » de « LaserJet 600 M602 ») ne compte
  que s'il n'y a pas d'autre code. Un modèle du fichier va aux modèles GLPI qui partagent un code (ou le même nom sans
  la marque) ; l'écran de contrôle laisse en ajouter ou en retirer.
- **Suite suspecte** (`suspectSequences()`) : au moins trois modèles consécutifs, même nom à un numéro près, numéros
  qui se suivent, une ligne chacun (M880 → M890 du fichier JCD : recopie incrémentée d'Excel). Case cochée par
  défaut : les consommables de la suite vont aussi aux modèles GLPI du premier.
- **Une cartouche par référence** : nom tiré des noms du fichier qui citent la référence (`trustedNames()` : un nom
  qui en cite une autre, comme la ligne 79 « … HP Z7Y80A » pour W9058MC, est écarté et signalé) ; noms qui ne diffèrent
  que par la couleur → sans la couleur (tambour W9044MC commun aux quatre couleurs) ; avec et sans accents → avec ;
  nom sans référence (Toshiba « Black Toner ») → suivi de la référence. Référence déjà portée par une cartouche non
  supprimée : reprise, jamais renommée ; par plusieurs : exclue.
- **Emplacement** (`guessSlots()`), nom de l'inventaire GLPI : toner + couleur (cartouche, toner, cartridge), cartridge
  + couleur (encre PageWide), drum + couleur (tambour, imaging ; sans couleur : noir ; « Color Drum » : les trois
  couleurs), wastetoner (récupération, waste, collecte), fuserkit, transferkit (transfert, courroie), maintenancekit,
  cleaningkit (nettoyage), developer (sans couleur seulement). Pièces mécaniques (rouleaux, agrafes, chargeur) :
  aucun. Déduit des seuls noms qui citent la référence, modifiable au contrôle. Les liaisons existantes sont gardées.
- **Écran de contrôle** (`showPreview()`) : volumes, avertissements de lecture, suites suspectes, tableau des modèles
  (modèles GLPI retenus, imprimantes du périmètre), tableau des consommables (importer, référence, nom, emplacements,
  capacité, modèles du fichier, état : à créer / existante / exclue / absente du référentiel articles Sage),
  emplacements qui deviendraient ambigus (`slotConflicts()` : deux cartouches liées au même emplacement d'un même
  modèle, celles de l'import et celles en base) et remarques (capacités différentes selon le modèle, nom qui cite une
  autre référence, capacité corrigée à la main gardée). Les listes ne sont créées qu'au clic sur « modifier » (350
  listes au chargement : 2,6 Mo et 13 s ; 2,5 s ainsi) ; à l'envoi, les choix partent dans un seul champ JSON
  `pg_choices` (pas de limite `max_input_vars`), relus et contrôlés par `plan()` (modèles GLPI existants, emplacements
  connus, clés de l'analyse).
- **Import** (`apply()`, une transaction) : cartouche créée dans l'entité active, récursive (nom, référence, fabricant
  rapproché par marque — « HP » = « Hewlett-Packard » —, type du mapping SNMP du premier emplacement s'il en a un, seuil
  d'alerte de l'entité) ou reprise ; compatibilités `CartridgeItem_PrinterModel` (classe native) ; liaisons
  `cartridge_snmp` ; capacités par modèle dans `cartridgecapacities`, sauf celles corrigées à la main. Rien n'est
  supprimé. Référence sans modèle GLPI retenu : ignorée (aucune cartouche créée pour rien). Trace dans `sageimports`.
  Ensuite : résolutions des cartouches oubliées (`Snmpmapping::clearResolved()`), alertes à recalculer.
- **Capacité** : onglet Print Gestion de la cartouche, carte « Capacité de ce consommable » (`renderCapacities()`) : une
  ligne par modèle compatible (modèle, référence, capacité, origine, date et auteur), modifiable avec le droit des
  liaisons (`saveCapacities()` : vide = retirée, valeur changée = `is_manual` 1, alertes à recalculer). Utilisée par
  `Alert::listAll()` (`capacitiesFor()`, une requête par paquet d'imprimantes ; cartouche résolue de l'emplacement,
  préchargée) quand aucun rendement n'est mesuré ni réglé sur l'imprimante : `capacity / 100` pages par point, sans le
  × 3 des couleurs du rendement par défaut (le rendement fournisseur est donné par couleur). Cartouche ou modèle
  supprimé : capacités et liaisons effacées (`Cleanup::forCartridgeItem()`, `forPrinterModel()`).
- **Tests** : `.github/ci/test_compat.php` (familles, emplacements, capacité, noms, suite suspecte, plan selon les
  choix) ; `test_alerts.php` (capacité avant le défaut, après le cycle précédent).

### Imprimante saisie à la main reprise par l'inventaire (`inc/inventorylink.class.php`, beta4)

- **GLPI ne crée pas de doublon** : la règle native « Printer update (by serial) » (`RuleImportAsset`, critères
  numéro de série présent et « déjà présent dans GLPI ») rattache l'imprimante remontée par une sonde à la fiche qui
  porte ce numéro (`serial = …`, casse ignorée par la collation ; gabarits exclus ; même à la corbeille ou dans une
  autre entité, sans transfert si aucune stratégie de transfert n'est réglée). Essai du 10/11/2026 sur GLPI 12 : une
  seule fiche, entité, statut, contrat, commentaire et historique Print Gestion gardés.
- **Mais le premier passage écrasait la saisie** : nom, lieu (donc le lieu de livraison Gesconso), modèle (donc les
  cartouches compatibles), fabricant, numéro d'inventaire (`assettag`) et contact (`contact` SNMP) prennent les valeurs
  SNMP — un lieu et un modèle sont créés au passage. GLPI ne verrouille un champ modifié à la main que sur une fiche
  déjà dynamique (`CommonDBTM::manageLocks()`).
- **Hook `pre_item_update` de `Printer`** (`Inventorylink::keepManualFields()`), seulement quand la fiche est manuelle
  (`is_dynamic` = 0) et que l'inventaire la rend dynamique (`input.is_dynamic`), jamais un gabarit : chaque champ de
  `PROTECTED_FIELDS` rempli (clé > 0, texte non vide) que l'inventaire veut changer reçoit un verrou natif
  (`glpi_lockedfields`, `is_global` 0). `CommonDBTM::cleanLockeds()` l'écarte ensuite de la mise à jour et garde la
  valeur remontée dans le verrou. Ligne `inventaire` dans le journal du plugin. Le verrou se lève sur la fiche.
- **Prévention** : Mise en service retire les espaces autour du numéro de série et refuse une « nouvelle » imprimante
  dont le numéro existe déjà (même casse ignorée, même à la corbeille), avec le lien de la fiche (`Print::processForm()`) ;
  Contrôle de la remontée liste les fiches manuelles sans numéro de série, que la sonde ne pourrait pas reprendre.
- **Tests** : `test_compat.php` (`fieldsToKeep()`) ; CI GLPI, `.github/ci/test_inventory_link.sh` : fiche manuelle,
  inventaire réseau envoyé à `front/inventory.php` comme le fait l'agent, une seule fiche, nom, lieu et modèle gardés,
  verrous posés, compteur rempli.

### Lieu de livraison (`inc/deliverylocation.class.php`)

Le **lieu de livraison** d'une cartouche est le lieu de l'imprimante, ou l'un de ses sous-lieux (à tout niveau)
choisi à la commande — deux imprimantes au même 193 rue, l'une à l'étage 1 et l'autre à l'étage 3, ont deux contacts
différents. Un lieu demandé hors de l'arbre du lieu de l'imprimante est ignoré (`resolveForPrinter()`) : jamais une
livraison ailleurs que sous le lieu de la machine. Il est gardé sur l'expédition (`expeditions.locations_id`, ajoutée
par la mise à jour 1.0.2) et dans les lignes de la commande (`mail_rows[].locations_id`, `location_name`).

`describe()` lit le lieu puis ses parents jusqu'à la racine ; pour chaque information, le premier lieu qui la porte
l'emporte :

| Information | Champ du lieu | Aucun lieu ne la porte |
|---|---|---|
| Intitulé de livraison Sage (colonne C) | « Code » (natif) | commentaires de l'entité porteuse du code |
| Complément de livraison (colonne I, commande directe) | « Commentaires », adresses mail retirées (`stripEmails()`), lignes jointes par « / » | vide |
| Destinataires du mail de courtoisie | adresses mail du « Commentaires » (`extractEmails()`), toutes | utilisateur de la fiche imprimante, puis messagerie de l'entité (`entityEmails()`) |

- **Commentaire = carnet de contacts** : il peut porter noms, téléphones et plusieurs personnes ; seules les adresses
  valides (`filter_var`) sont prises, une fois chacune, dans l'ordre. Le libellé qui annonce une adresse (« Mail : »,
  « Courriel - », « mailto: ») part avec elle du complément ; une ligne sans adresse reste telle quelle.
- **Seuls les lieux du client sont lus** (`clientEntities()`) : lieu rattaché à l'entité de l'imprimante ou à un parent
  jusqu'à l'entité qui porte le code client. Un lieu créé plus haut (racine, regroupement partagé entre clients) est
  sauté et signalé dans les avertissements du fichier : son code ou son adresse enverrait la cartouche ou la
  courtoisie d'un client chez un autre. Même borne pour la messagerie de l'entité : jamais au-dessus de l'entité qui
  porte le code.
- **Dernier lieu choisi** (`Expedition::getLastDeliveryLocation()`) : l'expédition la plus récente de l'imprimante qui
  garde un lieu, retenue seulement si c'est un **sous-lieu** toujours sous le lieu de l'imprimante. Une livraison au
  lieu de l'imprimante lui-même n'est pas reprise d'office (elle a pu précéder la création de ses sous-lieux :
  proposer le parent ferait oublier l'étage).
- **Choix à la commande** : `Alertview::renderLocationChoice()` (sous-formulaire « Commander ») et la fiche d'une
  demande (`showLinesCard()`, première ligne proposée de chaque imprimante, champ `delivery_location[printers_id]`)
  posent une liste native `Location::dropdown()` réduite au lieu de l'imprimante et à **tous** ses sous-lieux
  (`subLocations()` = `getSonsOf()` sans lui-même), seulement quand il en a. Valeur de départ : le dernier sous-lieu
  choisi ; sinon vide et **obligatoire** — refus côté serveur (`getMissingLocations()` dans « Commander »,
  `checkLines()` à la validation d'une demande) et blocage du bouton côté navigateur. Les listes select2 de GLPI
  signalent leur changement par jQuery : l'aperçu s'y abonne par `jQuery(form).on('change', …)`, un écouteur natif
  ne le verrait pas. L'aperçu (`renderDeliverySummary()`) dit pour chaque imprimante le lieu, l'intitulé Sage et sa
  source, les adresses de courtoisie et leur source. Lignes de demande : `demandelines.locations_id`, proposé à la
  création (dernier sous-lieu), repris à l'export.
- **Natif GLPI** : ancêtres par `getAncestorsOf()` (qui renvoie l'élément lui-même pour les identifiants 0 ou 1 :
  `ancestors()` le retire), descendants par `getSonsOf()` (qui l'inclut), chaîne lue en une requête et triée par
  `level`. `Demande::getSiteLocationId()` (regroupement des propositions par site) passe par les mêmes fonctions au
  lieu de sa boucle et de son cache maison.
- **Schéma de la 1.0.2** : `expeditions.locations_id`, `demandelines.locations_id`, `configs.install_reminder`
  (dans les `CREATE TABLE` pour une installation neuve, `Schema::ensureColumn()` dans `plugin_printgestion_install()`
  pour une base existante) et la table `printerrates` (`Schema::install()`), tous créés par « Mettre à jour ». Aucun
  ajout de colonne en cours de route : GLPI désactive le plugin tant que la mise à jour n'est pas faite.

### Fichier Gesconso (`inc/gesconso.class.php`)

Référence : le fichier réel `Gesconso_02122024_1034.xlsx`, importé avec succès dans Gesconso. Nom
`Gesconso_JJMMAAAA_HHMM.xlsx`, une feuille `Export`, ligne 1 = en-têtes, **exactement 9 colonnes** :

| Col | En-tête | Source |
|---|---|---|
| A | `Devis` | Date de la demande (commande directe : date du jour), **vraie date Excel** `jj/mm/aaaa` |
| B | `Intitule Client` | Code client Sage = nom de l'entité de l'imprimante s'il a la forme d'un code, sinon celui du parent le plus proche (`Sage::getClientForEntity()`) |
| C | `Intitule Livraison` | Champ « Code » du lieu de livraison ou du lieu parent le plus proche qui en porte un ; aucun : première ligne des commentaires de l'entité qui porte le code, la même que la colonne B (`Sage::describeRule()`) |
| D | `Consommable` | `CartridgeItem.ref` (vérifiée dans le référentiel articles s'il a été importé) |
| E | `Designation` | n° série, nom propre du lieu de livraison, nom de la cartouche, joints par le séparateur (`' # '`) en omettant les parties vides (jamais de séparateur orphelin) ; longueur max (69) configurable, troncature avec avertissement |
| F | `Quantite` | Entier |
| G | `Prix` | 0 sous contrat ; vide ou prix saisi hors contrat — **jamais 0 hors contrat** |
| H | `Fournisseur` | Vide |
| I | `Complement livraison` | Commande directe : commentaire du lieu de livraison (ou du lieu parent le plus proche qui en a un), **adresses mail retirées**, sur une ligne ; demande : contact et commentaire de livraison |

- **Contrôles bloquants** (`Gesconso::prepare()`) : code client absent (aucun nom d'entité en forme de code),
  intitulé de livraison absent (ni « Code » sur le lieu de livraison ou un parent, ni commentaires sur l'entité qui
  porte le code), référence article absente (cartouche non
  résolue, référence vide, ou inconnue du référentiel articles importé), prix 0 hors contrat. Une ligne en
  défaut n'est jamais écrite : l'appelant refuse l'export entier avec la liste des lignes en défaut.
  Avertissements, non bloquants : référentiel (articles, adresses) jamais importé ; lieu sauté (rattaché au-dessus
  du client) ; intitulé de livraison absent
  des adresses importées du client ; imprimante sans lieu. Ces deux derniers sont aussi rendus en **notices**
  typées par ligne (`prepare()['notices']`) : l'écran « Envoyer aux Achats » et le sous-formulaire « Commander »
  en affichent le décompte (« 3 lignes avec une adresse de livraison non reconnue », « 2 lignes sans lieu sur
  l'imprimante ») avec la liste derrière « voir », avant le clic ; la confirmation d'envoi le rappelle.
- Codes et références écrits en texte explicite (zéros de tête conservés) ; cellules vides non écrites.
- **Transmission aux Achats** (`inc/purchaseorder.class.php`, table `purchaseorders`) : commande
  directe et export de demandes ENREGISTRENT d'abord (expéditions, fichier archivé, ligne de transmission
  `pending` avec les lignes du mail, dans la transaction), puis `Purchaseorder::send()` envoie le mail. Un SMTP
  peut signaler une erreur après avoir remis le message : un échec ne défait donc rien et ne renvoie rien tout
  seul. La commande reste `failed` (verrou anti-double-envoi posé), message « ENREGISTRÉE mais NON TRANSMISE »,
  carte « Commandes non transmises aux Achats » en tête des écrans Expéditions, Demandes d'envoi et Export
  (commandes dont toutes les expéditions sont dans le périmètre), bouton « Renvoyer aux Achats »
  (`front/purchaseorder.form.php`, droit validation UPDATE) qui renvoie le MÊME fichier archivé (nom d'origine
  en pièce jointe) et les mêmes lignes, jamais régénérés. Réservation atomique de l'envoi (`sending`) : double
  clic ou écrans simultanés n'envoient qu'une fois ; une commande `sent` n'est jamais renvoyée ; un envoi
  interrompu se renvoie après 15 min. Mails planification et courtoisie seulement si la commande est
  transmise ; `demande_exported` émis une fois l'export transmis. Surveillance : tâche `CheckAlerts`
  (horaire), commande non transmise depuis plus de 4 h (`STALE_HOURS`) → notification native
  `purchaseorder_not_sent`, une fois par commande, créée **active** (administrateur de GLPI et auteur).
  Commande dont **toutes** les expéditions sont annulées (`Purchaseorder::isFullyCancelled()`) : absente de la carte
  et de l'onglet Alertes, `send()` refuse (`already`), `notifyStale()` la saute. Annulée en partie : encore listée,
  `nb_cancelled` affiché « dont N annulée(s) » (le renvoi reprend le fichier d'origine, lignes annulées comprises).
- **Annulation depuis le tableau Expéditions** : action de masse `PluginPrintgestionExpedition:pg_cancel`
  (« Annuler l'expédition… », clic droit `cancel-expedition` si `can_cancel`), droit Expéditions en modification et
  périmètre client vérifiés à chaque ligne (`Security::getAccessibleExpedition()`), puis `Expedition::cancel()` ;
  posée ou déjà annulée : non touchée, message ; lignes d'alertes des imprimantes touchées recalculées
  (`Alertview::rebuild()`). Les Achats ne sont pas prévenus (rappelé dans la fenêtre). Testé par la CI
  (`.github/ci/test_cancel.php`).
- **Retours en arrière (beta2)** — chacun son action de masse (`Expedition::STATUS_ACTIONS`, motif obligatoire dans
  `pg_cancel_reason`, gardé dans les notes par `appendNote()`), droit Expéditions en modification et périmètre client
  à chaque ligne :
  - `pg_reship` → `Expedition::reship()` : `RESHIP_STATUSES` (expédiée, en transit, livrée) → `pending` ; numéro,
    `tracking_*`, `mbe_master_tracking`, `date_shipped`, `date_delivered` remis à zéro, transporteur gardé, ancien
    suivi dans les notes ; refusé si `hasSignedBl()` (BL signé du plugin Gestion, direct ou par `expedition_bls`) :
    sans ce refus, la synchro BL le repasserait « livrée » dès le nouveau départ. Verrou gardé ; la ligne de demande
    repasse « exportée » (`syncForExpedition`).
  - `pg_requeue` → `Expedition::requeue()` (droit Demandes en plus) : en UNE transaction, `cancel()` (sauf déjà
    annulée) puis `Demande::addLines([...], false)` — référence et quantité de la ligne d'origine (commande directe :
    référence résolue, 1), lieu de l'expédition s'il est toujours sous celui de l'imprimante. Ligne refusée (verrou) :
    `DomainException`, transaction annulée, expédition intacte. Demande créée : notification `demande_proposed`
    après validation de la transaction.
  - `pg_reopen` → `Expedition::reopen()` : annulée → `getReopenStatus()` (livrée si `date_delivered`, expédiée si
    `date_shipped`, sinon en attente) ; refusé si `Guard::evaluate()` voit un envoi (`in_progress`) ou une demande
    (`demande`) en cours sur le toner (garde et ticket ignorés : on rétablit une commande existante) ; la clé
    `uniq_active_slot` reste le dernier filet (`isDuplicateActiveError`). `Demande::reopenForExpedition()` : lignes
    annulées avec l'expédition → exportée (puis synchro), demande passée « annulée » faute de ligne → exportée.
  - `pg_cancel` : case `pg_reproposable` → `Demande::markReproposableForExpedition()` (aussi dans « Annuler l'envoi
    en cours… » des alertes).
  Testés par la CI (`.github/ci/test_retours.php`, base simulée `fakeglpi.php` avec les clés uniques du schéma et des
  transactions qui s'annulent vraiment).
- **Archivage** (`Gesconso::archive()`) : chaque fichier transmis devient un Document GLPI natif (nom
  `Gesconso_…xlsx`, commentaire date / auteur / volume), rattaché aux expéditions créées (commande directe)
  ou aux demandes exportées. Entité racine, **non récursif** : invisible des comptes clients. L'archivage est
  dans la transaction de la commande : échec d'archivage = commande non passée ; transaction annulée = copie
  du fichier retirée du dossier des documents. Contrôles (P0.4) : type de document `.xlsx` autorisé à l'import
  (`Document::isValidDoc()`, sinon GLPI supprime le fichier et le plugin refusait trop tard), document créé avec
  `_only_if_upload_succeed` (jamais de document sans fichier), copie présente dans le dossier des documents et
  fichier temporaire toujours lisible. Tout échec lève une exception de code `Gesconso::ARCHIVE_FAILURE` dont le
  message, affichable, dit la cause : commande directe et export de demandes l'affichent tel quel.
- **Pièce jointe obligatoire** : le fichier Gesconso est le document archivé de la commande, rattaché à elle
  (`glpi_documents_items`) et attaché par la notification native ; `Purchaseorder::send()` refuse d'émettre si le
  fichier est absent, vide ou illisible : commande « non transmise », cause journalisée. Le mail de planification
  d'une seule cartouche n'a jamais de pièce jointe (inchangé) ; le mail groupé garde la sienne.
- La commande directe (action de masse « Commander » de l'écran des alertes) utilise ce générateur : plus de colonne « Stock
  GLPI », plus de nom d'entité en code client.

### Notifications natives (`inc/notificationtargetdemande.class.php`, `inc/contractalert.class.php`)

- **Demandes d'envoi** : `NotificationTarget` natif (`notificationtemplates_types`), événements
  `demande_proposed` (proposition automatique), `demande_stale` (relance), `demande_exported` (envoi aux
  Achats), émis par `NotificationEvent::raiseEvent()` → file d'attente GLPI `QueuedNotification`. Balises
  `##demande.*##` et boucle `##FOREACHlines##` (`##line.printer##`, `toner`, `cartridge`, `quantity`,
  `contract`, `status`). Gabarits et notifications créés à l'installation **inactifs** (destinataire par
  défaut : administrateur de l'entité) : choisir les destinataires (profil, groupe) puis activer.
- **Relance** (`Demande::sendReminders()`, tâche `CheckAlerts`) : proposée non validée, ou validée non
  exportée, depuis `demande_reminder_days` jours (2 par défaut, 0 = désactivé) ; au plus une relance par
  période (`date_last_reminder`).
- Un échec d'émission est journalisé (contexte `notifications`) et n'interrompt jamais le traitement.
- **Alertes de contrat natives** (Configuration → « Alertes de contrat natives ») : état de chaque maillon
  et bouton d'activation (droit GLPI `config` UPDATE) — action automatique `contract`, alertes de l'entité
  racine (délai 30 jours s'il n'y en a pas), notifications de contrat. La configuration globale des
  notifications GLPI n'est jamais modifiée : si elle est désactivée, c'est signalé.
- Les mails du plugin (Achats, planification, courtoisie, suivi de colis, digests) sont eux aussi des notifications
  natives depuis l'audit de septembre 2026 (§6), avec leurs gabarits historiques.

### Déploiement Agent — phase 1 (`inc/agentdeploy.class.php`, module « Collecte SNMP / Déploiement Agent »)

Installer GLPI Agent sur un PC du client (la sonde) sans compétence GLPI ni ligne de commande, et vérifier le
rattachement à l'entité. Rien de ce que GLPI fait nativement n'est redéveloppé : champ TAG de l'entité, règle
d'affectation « Entity from TAG », fiche Agent (lien seulement).

- **Onglet « Déploiement Agent » de l'entité** (droit `deploiement` READ ; module, droit et accès à l'entité
  revérifiés à l'affichage) :
  1. état du rattachement : TAG (vide : avertissement bloquant et lien vers « Informations avancées » ; caractères
     hors `[A-Za-z0-9._-]` ou TAG porté par plusieurs entités : paquet refusé) ; règle `RuleImportEntity` portant
     l'action `_affect_entity_by_tag` (active, position, règles actives jouées avant elle — le moteur s'arrête à
     la première qui correspond ; créée par `Agentdeploy::createTagRule()` seulement sur clic explicite d'un administrateur — droit de configuration du plugin et droit natif `rule_import` en création —, une seule règle générique, jamais recréée ni déplacée ; règle désactivée = règle absente : `getTagRuleForm()` rend « Créer la règle d'affectation par TAG » si aucune n'existe, « Activer la règle » (`activateTagRule()`, droit de configuration du plugin et `rule_import` en modification, première règle désactivée dans l'ordre, rien de créé ni déplacé) si elle est désactivée, rien si une est active ; bouton visible hors chevron, aussi dans la carte Prérequis de la page Installeur ; `createTag()` crée ou active la règle dans le même clic quand l'auteur du TAG en a les droits, sinon enregistre le TAG seul et signale la règle manquante ou désactivée) ; plugin GLPI Inventory ; agents de l'entité
     (`glpi_agents.entities_id`) : version et conformité, dernier contact et « muet », TAG différent de celui de
     l'entité, modules découverte et inventaire réseau ;
  2. installeur : **déploiement bloqué** tant que `getDeployBlockers()` renvoie un motif (TAG absent, inutilisable
     ou porté par plusieurs entités ; règle d'affectation par TAG absente ou désactivée ; URL de l'application GLPI
     vide, locale ou sans schéma, `getApplicationUrlIssue()`) — règle : on bloque ce qui ne se répare pas sans
     retourner sur le site (les règles d'entité ne jouent qu'au premier import ; un agent avec une URL fausse ne
     contacte jamais GLPI), on avertit pour le reste. Message
     « Configuration incomplète — le déploiement est bloqué » ; « Contactez l'administrateur » seulement si
     l'utilisateur ne peut pas lever lui-même tout le blocage ; les actions qui le lèvent (formulaire du TAG, bouton
     créer ou activer la règle) sont affichées juste en dessous. Même contrôle côté serveur : `getPackageBlockers()`
     inclut ces motifs, `agentdeploy.download.php` refuse le paquet (URL directe comprise). Ce qui empêche toute
     remontée mais se répare après coup (inventaire GLPI désactivé, GLPI Inventory posé mais inutilisable, actions
     automatiques en mode GLPI ou cron arrêté ; depuis la 1.0.4, seulement les contrôles `inventaire`,
     `glpiinventory`, `dependances` et `cron` de `Confighealth::getChecks()` en erreur, les tâches de l'entité en
     retard donnant une ligne orange à part, « Relevés en retard dans cette entité ») : ligne rouge « Rien ne
     remontera pour l'instant — contactez l'administrateur », sans blocage,
     causes et liens repliés pour l'administrateur ; l'onglet n'est jamais vert quand rien ne remontera. **GLPI
     Inventory simplement absent n'en fait pas partie** : le fichier bascule alors sur le scan local et les
     imprimantes remontent. L'écran l'annonce pour ce que c'est — ligne bleue « Mode local : chaque PC sonde
     scannera lui-même », avec ce qui change (ni plage, ni tâche, ni raccordement dans GLPI ; cadence réglée sur le
     PC). Dire « rien ne remontera » était vrai avant le mode local, et faux depuis. Boutons Windows, Linux et
     macOS (actifs dès que leurs fichiers officiels sont vérifiés et le rattachement complet), commande
     Windows et propriétés MSI expliquées, commande Linux, procédure macOS et son `local.cfg` (phase 6).
- **Fichiers uniques : ce que servent les trois boutons** (`front/agentdeploy.download.php`, `os=windows|linux|macos`,
  droit `deploiement` READ et accès à l'entité). Un seul fichier par système, quelques kilo-octets, rendu sans fichier
  temporaire : il vérifie auprès de GLPI qu'il est encore bon (1.0.5), va chercher l'installeur officiel sur ce serveur
  avec une clé valable 7 jours et pour un seul PC, **recalcule son SHA-256 et refuse tout écart**, puis installe. Une fenêtre s'il y en a une sur le poste (WinForms, zenity,
  osascript), la question en console sinon — une fenêtre est un confort, jamais un passage obligé, et une fenêtre
  **indisponible** ne vaut jamais une annulation (osascript rend le même code pour « Annuler » et pour « pas de
  session graphique » : on distingue sur le message, et dans le doute on redemande en console).
  `Agentdeploy::buildWindowsDialogLines()` et les briques shell (`buildLinuxUiLines()`, `buildMacosUiLines()`) écrivent la fenêtre une seule fois pour tous les
  paquets : une seule case de mise à jour, au même état par défaut (décochée), quel que soit le système.
  - **Windows** : un `.bat` dont la seconde moitié est du PowerShell. La moitié cmd (ASCII pur) ne
  fait que trois choses : contrôle administrateur, écriture de la partie qui suit le marqueur `#PG-POWERSHELL` dans
  `%TEMP%`, et lancement ; elle s'arrête sur `exit /b`, si bien que cmd ne lit jamais le PowerShell. Deux parties
  dans un fichier parce que Windows n'exécute pas un `.ps1` au double-clic (il l'ouvre dans le Bloc-notes). Rien
  n'est encodé ni caché : le technicien et l'antivirus lisent tout.
    **Une seule fenêtre du début à la fin, et sans console** — voir « Fenêtre unique et journal » plus bas. Le
    téléchargement se fait **morceau par morceau** (`HttpWebRequest` + lecture par blocs de 256 Ko, TLS 1.2 forcé) pour
    pouvoir annoncer « 12 Mo sur 22 Mo » — `WebClient.DownloadFile` ne rend la main qu'à la fin et ne sait rien dire
    pendant. L'installation, elle, n'a pas d'avancement à donner : barre défilante, et `Start-Process` **sans
    `-Wait`** (on interroge `HasExited` avec `DoEvents`, sinon la fenêtre blanchit). Un `trap` rattrape l'imprévu :
    « Stop » arrêterait tout sans un mot. **Aucune panne n'est muette**, à aucun moment : une fois la fenêtre
    construite (`$script:fenetre_prete`, posé à la fin de `buildWindowsWizardLines()`), le piège passe par `Echec()`
    et la page des étapes ; avant, par `Secours()` (`psFormsHeader()`), une boîte de message Windows avec l'erreur et
    le chemin du journal — `Echec()` touchait alors une fenêtre pas encore construite, l'erreur de l'erreur était
    avalée et PowerShell sortait sans rien montrer. Un script que PowerShell ne sait même pas lire ne démarre pas
    du tout, et aucun piège ne joue : le lanceur l'analyse donc juste après l'avoir écrit
    (`buildWindowsParseCheck()`, `Parser::ParseFile`), tant que la console est là — erreurs dans
    `%TEMP%\PrintGestion\lanceur-*.log`, boîte de message « fichier abîmé, retéléchargez-le », code 2. Toute chaîne
    passe par `psQuote()`, qui double l'apostrophe droite **et** les typographiques ’ ‘ ‚ ‛ : PowerShell les prend
    toutes pour des apostrophes, et un client « L’Atelier » rendait sinon le fichier entier illisible.
    Essais : `essai_windows_complet.py` (installation et retrait lancés sans console, avec et sans panne simulée),
    `essai_lanceur_analyse.py` (fichier sain, fichier abîmé).
  - **Linux** : un `.sh` (`sudo sh <fichier>`) — contrôle root, fenêtre zenity ou question en console (mise à jour
    automatique **non** par défaut), téléchargement (curl, sinon wget), empreinte (`sha256sum`, sinon `shasum`, sinon
    `openssl` ; **aucun des trois : on refuse d'installer**, faute de pouvoir vérifier), pose de
    `/etc/glpi-agent/conf.d/90-printgestion.cfg` (réessais SNMP, absents des options de l'installeur), installeur Perl
    officiel avec la découverte et l'inventaire réseau, puis la tâche cron mensuelle si elle a été acceptée.
  - **macOS** : un `.sh` (`sudo sh <fichier>`) qui fait les quatre gestes que le technicien faisait à la main — il lit
    la puce (`uname -m`), ne télécharge **que** le paquet de cette puce, vérifie l'empreinte, `installer -pkg`, pose
    `local.cfg` puis relance le service (`launchctl bootout`/`bootstrap`, avec repli `unload`/`load` pour macOS 12 et
    avant), et pose la mise à jour automatique si elle est demandée : un service `launchd` mensuel
    (`Agentsetting::buildMacosScheduleLines()`) qui appelle un script déposé dans `/usr/local/sbin`, sur le modèle
    du cron de Linux — rien pendant une tâche de l'agent, release officielle, paquet de la puce du Mac seulement,
    empreinte SHA-256 vérifiée, installation seulement si la version diffère. Le retrait enlève service et script.
    La fenêtre pose donc la même question que sous Windows : case à cocher, ou simple phrase quand
    l'administrateur a tranché. La clé ouvre les deux paquets (GLPI ne sait pas sur quel Mac le fichier tournera) ; le
    Mac n'en télécharge qu'un, et le reprend au besoin après une coupure.

  Pourquoi la clé plutôt que l'installeur dans le fichier : plusieurs mégaoctets encodés dans un script sont le motif
  que les antivirus refusent le plus volontiers, et un exécutable fabriqué ici ne serait pas signé (SmartScreen,
  Gatekeeper). Ces fichiers portent donc l'URL du serveur, le TAG, l'empreinte attendue et **trois clés valables 7 jours,
  pour un seul PC** : ce sont les seuls livrables du plugin qui portent un secret. Ils se donnent au technicien pour
  l'intervention, ou au client par un lien protégé (1.0.5), ils ne s'archivent pas ; l'historique de l'entité note leur
  émission avec la date de fin, et le panneau « Comment lancer le fichier téléchargé » compte ceux qui valent encore.
- **Fenêtre unique et journal (Windows, Linux, macOS).** Installation comme retrait : **une** fenêtre qui change de
  page — réglages (ou confirmation, pour le retrait), puis les étapes cochées une à une, puis le résultat au même
  endroit avec « Ouvrir le journal » et « Fermer ». Plus de boîte de message ni de seconde fenêtre.
  - **Windows** (`buildWindowsFrameLines()`, `buildWindowsWizardLines()`, `buildWindowsChoiceLines()`,
    `buildWindowsConfirmLines()`, `buildWindowsLauncherLines()`) : PowerShell est lancé **d'emblée sans console**
    (`Start-Process -WindowStyle Hidden`). La cacher après coup ne marche pas sous Windows 11 quand le Terminal Windows
    est l'hôte par défaut : la fenêtre à cacher n'est alors plus celle qu'on croit. Reste l'éclair d'une seconde de
    cmd — le prix d'un `.bat`, dont les deux autres formes sont pires (`.ps1` ouvert dans le Bloc-notes, `.exe` non
    signé arrêté par SmartScreen). Conséquence : **plus aucun `pause`** après le lancement (il bloquerait tout, sans
    console pour le voir) — contrôlé par `verifier_scripts.py`. Autre conséquence : Windows applique ce « masqué »
    au **premier affichage d'une fenêtre** du processus — la nôtre. Elle existait sans être à l'écran et attendait
    un clic impossible : la console clignotait, le journal s'arrêtait à la ligne « PC : », sans erreur. La fenêtre
    est donc affichée deux fois (`$f.Show(); $f.Hide(); $f.Show()`), le deuxième affichage étant respecté ; même
    geste dans le garde-fou de `Fin`. Mesuré par `IsWindowVisible` : l'état `Visible` de .NET répond « oui » dans
    les deux cas, il ne prouve rien. La boîte de message de `Secours()` n'est pas touchée par ce masque. Les boutons n'ont plus de `DialogResult` : la page 1
    attend son clic sans fermer la fenêtre, qui continue page suivante ; pendant le travail la croix ne ferme rien.
    Le lanceur nettoie ses propres lignes `rem` et `title` : cmd exécute `< > | &` même là, et le nom d'entité
    « Root entity > EASI SUPPORT » créait un fichier parasite à chaque lancement du fichier de retrait.
  - **Linux** (`buildLinuxUiLines()`) : zenity, sous le compte de la personne connectée (`SUDO_USER`) et non en root
    — depuis Wayland, root n'ouvre plus de fenêtre sur la session d'un autre ; l'affichage est retrouvé même quand sudo
    a effacé `DISPLAY` (socket X11 ou Wayland de la session). Un formulaire (`zenity --forms`, les trois questions
    ensemble), puis une fenêtre d'avancement qui se termine sur le résultat. zenity ne change pas de page : deux
    fenêtres qui se suivent, jamais deux à la fois. Chaque option du formulaire finit par une continuation, la dernière
    comprise : sans elle, `2>/dev/null)` deviendrait une commande à part et `$?` vaudrait toujours 0 — « Annuler »
    aurait lancé l'installation.
  - **macOS** (`buildMacosUiLines()`, `resources/macos-fenetre.js`) : une vraie fenêtre Cocoa en JavaScript for
    Automation, avec les mêmes pages que sous Windows. Le script tourne en root, la fenêtre sous le compte de la
    personne connectée (`launchctl asuser` puis `sudo -u`). Ils se parlent par deux fichiers dans un dossier privé
    (700, à la personne connectée) : `reponses` écrit par la fenêtre, `etat` écrit par le script (`dire|…`, `pct|…`,
    `etape|clé|état|note`, `fin|OK|message`). En partant, le script attend la fermeture de la fenêtre : elle doit
    avoir lu la fin avant que son dossier disparaisse. La fenêtre est un fichier à part entière pour être relue par
    `node --check` (ou `osacompile -l JavaScript`) ; le fichier de l'entité la recopie, précédée de « var T = {...}; »
    qui porte les textes. Le protocole a aussi `note|…` : le texte sous la barre (« 12 Mo sur 22 Mo », « Environ une
    minute »), posé par `pg_detail` — défini vide dans les outils communs, réel sous macOS ; l'étape qui commence
    l'efface. Deux pièges du pont JavaScript, constatés sur macOS 26 et 27 et qui rendaient la fenêtre inerte :
    `$.NSEventMaskAny` arrive arrondi à 2^63 et, repassé à Cocoa, ne garde qu'un bit (aucun événement ne sort plus
    de la boucle) — le masque est un nombre posé dans le fichier (`MASQUE_EVENEMENTS`) ; et `bouton.tag` arrive en
    chaîne dans les rappels d'action (« 1 » === 1 est faux) — relu par `parseInt`. La mise en page se mesure
    (`cellSizeForBounds`) : chaque bloc de texte prend sa hauteur et la fenêtre la sienne, comme les libellés
    AutoSize de Windows ; les vues du haut gardent leur distance au haut (`NSViewMinYMargin`) quand la fenêtre
    grandit pour le résultat, le pied de page suit le bas. Entrée et Échap suivent les boutons visibles comme sous
    Windows, et les boutons cachés perdent leur touche. Le harnais (`interface.py`, 11 quater et 12 bis) refuse un
    fichier qui reprendrait l'un des deux pièges, et vérifie que chaque `T.xxx` lu est fourni par les fichiers.
    Une fenêtre jamais infermable : trois filets. `pg_sortie` (piège EXIT, que `trap 'exit 1' INT TERM HUP` fait
    jouer aussi sur Ctrl-C) écrit `fin|ECHEC|…` si le script sort sans fin donnée alors que la fenêtre vit ; une
    sentinelle (sous-shell de fond lancé avec la fenêtre, `trap "" INT HUP`) bat dans `vivant` toutes les deux
    secondes et écrit la même fin si le script a disparu sans passer par `pg_sortie` (kill -9) ; la fenêtre conclut
    seule (`surveiller()`, texte `T.mort`) après quinze secondes sans battement — le cas où la sentinelle aussi a été
    tuée. Ce qui a été rejoué sur un Mac avec le fichier généré (banc hors dépôt : substituts pour `id`, `installer`,
    `launchctl`, `sudo`, `chown`, `pkgutil`, chemins système redirigés, faux serveur GLPI local qui sert un paquet,
    répond `SCAN` puis `ATTENTE`, `ATTENTE`, `TROUVE 2 2`) : parcours nominal complet, puis script tué net, script et
    sentinelle tués net, SIGTERM.
    Le retrait macOS (`buildMacosRemovalScript()`) fait ce que fait `uninstaller.sh` livré dans le paquet, et plus :
    service de mise à jour et script, service de l'agent (processus attendu trente secondes, puis `pkill`), dossier
    `/Applications/GLPI-Agent` (ToolBox et `conf.d` compris), `/var/log/glpi-agent.log`, `/usr/local/bin/dmidecode`
    seulement si la liste des fichiers du paquet le contient (lue avant `pkgutil --forget`, qui efface le reçu), le
    reçu, et le paquet téléchargé dans `/tmp`. Le paquet lui-même n'installe rien hors de son dossier (5 350 fichiers,
    tous sous `Applications/GLPI-Agent`) ; le service `launchd` est posé par son script de post-installation.
  - **Linux, même travail que les deux autres** : `pg_telecharger_suivi` (outils communs) alimente la barre et le
    détail pendant le téléchargement ; `pg_detail` zenity accole le détail au texte de l'étape (une seule ligne) ;
    le formulaire (`PG_FORM_Z`) porte les explications de Windows et macOS ; le message final a la même structure
    (imprimantes nommées, niveaux) ; `pg_suivi_zen` enveloppe le travail dans son propre sous-shell et, s'il meurt
    sans fin donnée, écrit « Interrompu » et 100 % (bouton OK) à la fenêtre — en console, `pg_sortie` le dit ; le
    retrait enlève aussi `/etc/glpi-agent`, `/var/lib/glpi-agent` et l'installeur téléchargé. Rejoué hors dépôt sur
    un shell aux commandes substituées (id, perl, systemctl, dpkg, apt-get, scutil absent) avec un faux serveur GLPI
    et un faux agent local : chemins RUN et SCAN, retrait total.
    Debian et dérivés : `apt-get remove` garde les fichiers de configuration du paquet (état « rc ») ; le paquet
    `glpi-agent` les gère par `ucf` (pas de `conffiles` dans le .deb, `ucf --purge` dans son `postrm` seulement à la
    purge) ; effacés à la main, une réinstallation ne les remet pas (`agent.cfg` manquant, `conf.d` jamais lu, agent
    sans serveur). Le retrait fait donc `apt-get purge` de tous les paquets `glpi-agent*`
    (`dpkg-query -W 'glpi-agent*'`), et l'installation purge d'abord toute trace « config-files » puis vérifie
    `/etc/glpi-agent/agent.cfg` (fichier minimal `include "conf.d/"` sinon, service relancé). Le compte rendu
    (`pg_http … 120`) et le compte rendu de retrait attendent deux minutes : GLPI y crée ou supprime raccordement,
    tâches et objets de collecte. Le cron mensuel utilise `curl` ou `wget` (`pg_get`, `pg_page`).
  - **`--console`** (Linux et macOS, installation et retrait) : force les questions dans le terminal même quand un
    écran est là ; sans lui, le script cherche l'écran du poste (socket X11 ou Wayland, session macOS) et y ouvre la
    fenêtre, même lancé en SSH ou depuis une console texte.
  - **Une fenêtre qui ne s'ouvre pas ne vaut jamais une annulation** : session SSH, personne à l'écran, zenity absent
    — on reprend en console, avec les mêmes étapes (`[ OK ]`, `[ECHEC]`, `[ -- ]`) et le même journal.
  - **L'interface d'étapes est commune à Linux et macOS** (`pg_etape`, `pg_dire`, `pg_pct`, `pg_fin`, `pg_echec`),
    et deux étapes sont partagées mot pour mot : le premier contact (`buildShellContactLines()`) et le compte rendu
    avec ce qu'il déclenche (`buildShellReportLines()`). Le nom du poste envoyé à GLPI (`pc=`) est `pg_poste` : ce
    que l'agent déclare comme nom d'ordinateur, puisque c'est par ce nom exact que le serveur retrouve la sonde
    (`Raccordement::findAgentByComputer()`). Sous macOS, l'agent déclare le « nom de l'ordinateur » de
    `system_profiler` (module `Task/Inventory/MacOS/Hostname.pm`, qui l'emporte sur le module générique), rendu par
    `scutil --get ComputerName` ; ailleurs, `getHostname(short => 1)`, le nom coupé au premier point. `hostname`
    rendait « Mac.local » : sonde introuvable, suivi muet pendant dix minutes, retrait « absente ». Les valeurs
    passent par `pg_url` (chaque octet encodé, `od` + `sed`, portable), comme `EscapeDataString` sous Windows.
    Règle d'écriture des scripts sh : une variable suivie d'un caractère non ASCII s'écrit `${var}` (« ${pg_final}¶ »),
    jamais `$var¶` — `/bin/sh` de macOS est bash 3.2 et, sous une locale UTF-8, il prend le « ¶ » pour la suite du nom
    de variable ; avec `set -u` le script meurt sans un mot. Le harnais (12 bis) le vérifie sur chaque fichier servi.
  - **Le journal** (`buildWindowsJournalLines()`, `buildShellJournalLines()`) : un fichier par exécution —
    `%TEMP%\PrintGestion\installation-AAAAMMJJ-HHMMSS.log` sous Windows, `/var/tmp/printgestion-…log` ailleurs (et non
    `/tmp`, vidé au redémarrage). Chaque étape horodatée (DEBUT, OK, ECHEC, SAUTE), avec ce qui sert à comprendre :
    empreinte attendue et reçue, code de retour de l'installeur, réponse de GLPI. La sortie des installeurs et des
    gestionnaires de paquets y part au lieu de défiler dans le terminal. **Jamais la communauté SNMP ni la clé de
    téléchargement** : ce sont des secrets, et ce fichier traîne dans un dossier temporaire.
  - **Nouvelle étape « Premier contact avec GLPI »**, avant le compte rendu. Il partait dès la fin de l'installation,
    souvent avant le premier inventaire de l'agent : GLPI ne connaissait pas encore la sonde, et ne pouvait ni régler
    ses modules ni lui confier les imprimantes. Le script attend désormais que l'agent local ait fini un passage (son
    état `/status` redevient « waiting », 2 + 3 minutes au plus). Si GLPI ne la connaît toujours pas, il le dit :
    réponse **`NOAGENT`** au compte rendu, et la fenêtre l'annonce au lieu d'un succès. Un ancien fichier, qui ne
    connaît pas cette réponse, l'ignore.
- **Les adresses des imprimantes se saisissent sur le PC** (fenêtre d'installation du fichier unique, Windows,
  Linux et macOS) : deux champs, « Adresses IP des imprimantes » (même syntaxe que l'assistant : `192.168.1.0/24`,
  `192.168.1.30-35`, une liste) et « Communauté SNMP » (préremplie `public`). Elles partent avec le compte rendu, et
  **GLPI crée le raccordement tout seul, ET lance la découverte** (`Raccordement::createFromInstaller()`) : plage IP, identifiants SNMP,
  tâches de découverte et d'inventaire — exactement ce que l'assistant crée, dans un raccordement visible dans son
  écran, avec son journal étape par étape. Le but est qu'un technicien reparte sans rien avoir à faire dans GLPI.
  La sonde est retrouvée par le **nom de son PC** : au moment du compte rendu, le fichier ne connaît rien d'autre de
  GLPI. Sans communauté SNMP, la création s'arrête après les adresses — inventer des identifiants serait pire que de
  laisser un clic à faire. La communauté n'est **jamais gardée** dans les mémos du plugin : elle sert à créer (ou
  retrouver) les identifiants SNMP de GLPI, c'est là qu'elle vit.
- **La fréquence des relevés se choisit aussi dans la fenêtre** (`Collectfrequency::INSTALLER_CHOICES`) : six choix
  et pas un de plus — toutes les heures, 3 h, 6 h, **une fois par jour (défaut)**, 2 semaines, un mois. Un technicien
  devant une liste de vingt ne choisit pas, il prend le premier. Le code part avec le compte rendu, dans une liste
  fermée : ce qui vient d'un poste client est refusé s'il n'en fait pas partie.
  Le serveur l'enregistre comme **fréquence de relevés de l'entité** — la même valeur que la carte « 4. Fréquence des
  relevés » de l'onglet Déploiement Agent — **avant** de créer le raccordement, pour que les tâches naissent
  directement à la bonne cadence. Et parce que `Collectfrequency::getSilentDaysForEntity()` vaut
  `max(silent_days, fréquence + 1 jour)`, le seuil « cette imprimante ne remonte plus » suit tout seul : un parc
  relevé une fois par mois n'est pas signalé en retard au bout de trois jours.
  **Ce que cela ne change pas, volontairement** : l'alerte « sonde sans contact ». L'agent contacte GLPI à la
  fréquence d'inventaire de GLPI (24 h par défaut), qu'il scanne ou non ; faire suivre cette alerte à un scan
  mensuel reviendrait à ne plus voir pendant un mois une sonde réellement morte.
- **Sans GLPI Inventory, le scan est confié à la ToolBox de l'agent** (`Agentsetting::buildToolboxYaml()`,
  `buildToolboxPluginConfig()`) : le plugin voisin apporte la *planification* des tâches réseau, mais la *réception*
  des inventaires est native dans GLPI. Quand il manque, le compte rendu répond `SCANS <première>-<dernière>,… <délai>`
  (`SCAN <première> <dernière> <délai>` pour un fichier d'avant, sans `plages=1`, refusé si l'écart dépasse 1 024
  adresses) — les plages sont calculées par l'analyseur d'adresses du plugin, côté serveur, et le délai vient du choix de
  fréquence (`Collectfrequency::INSTALLER_CHOICES`, troisième valeur : `1h`, `3h`, `6h`, `1d`, `2w`, `30d`). Le
  fichier d'installation écrit alors, dans le dossier `etc` de l'agent (`C:\Program Files\GLPI-Agent\etc`,
  `/etc/glpi-agent`, `/Applications/GLPI-Agent/etc`) :
  - `toolbox.yaml` : une communauté (`credentials`, SNMP v2c), une plage par groupe d'adresses (`ip_range`), une planification
    (`scheduling`, `type: delay`) et une tâche `netscan` (`jobs`, 10 fils, délai d'attente 1 s, `target: server0`,
    c'est-à-dire le serveur GLPI de l'agent). Sans `next_run_date`, l'agent lance la tâche dès son redémarrage ;
  - `toolbox-plugin.local` : `disabled = no`, `forbid_not_trusted = yes` (l'interface n'est ouverte qu'aux adresses
    de `httpd-trust`, 127.0.0.1 ici).
  Puis l'agent est redémarré. C'est **l'agent lui-même** qui planifie, scanne et envoie : plus de tâche planifiée
  (`schtasks`, `/etc/cron.d`) ni de script `glpi-netdiscovery` + `glpi-injector` maison, et la tâche se voit et se
  modifie à la main sur `http://127.0.0.1:62354/toolbox` du PC sonde. Le format a été relu dans les sources de
  GLPI Agent (≥ 1.6) : `lib/GLPI/Agent/HTTP/Server/ToolBox*.pm`. Les restes de l'ancienne tâche maison
  (`PrintGestion-Scan-Imprimantes`, `glpi-scan-imprimantes.cmd`, `/etc/cron.d/printgestion-scan`) sont retirés à
  l'installation. Windows, Linux et macOS. **Ce que ça coûte** : la communauté SNMP se retrouve dans `toolbox.yaml`
  — seul moyen de scanner quand aucun serveur n'est là pour le dire. Le fichier est réservé à SYSTEM et aux
  administrateurs sous Windows (`icacls /inheritance:r`), `chmod 600` ailleurs ; la communauté est écrite entre
  apostrophes YAML (apostrophe doublée) et n'apparaît jamais dans le journal.
- **Journal de l'agent** : sous Windows, celui que le MSI pose par défaut (`C:\Program Files\GLPI-Agent\logs\glpi-agent.log`) ;
  sous Linux et macOS, `logger = file`, `logfile = /var/log/glpi-agent.log`, `logfile-maxsize = 4` dans la
  configuration posée (`Agentdeploy::buildAgentConfig()`). Le chemin est écrit dans le journal de l'installation et
  dans la fenêtre de fin : c'est le premier fichier à demander quand une sonde ne remonte rien. Le retrait l'efface sous Linux et macOS ; sous Windows il
  part avec le dossier de l'agent si la désinstallation du MSI le retire.
- **Ce qui tient un fichier est fermé avant de l'effacer** (retrait Windows, étape « Fichiers ») : le MSI vient
  d'arrêter le service, qui lâche son journal une à deux secondes plus tard — la suppression tombait pile dans cet
  intervalle et laissait `C:\Program Files\GLPI-Agent`. Trois essais : au premier échec, le service est arrêté et
  les programmes lancés **depuis le dossier visé** sont fermés (comparaison sur le chemin, jamais sur le nom : un
  programme du client au nom voisin n'est pas touché), puis deux secondes d'attente. Si le dossier résiste encore,
  la fenêtre le dit sans alarmer — c'est sans effet sur une réinstallation.
- **Une tâche automatique fait avancer les raccordements lancés** (`Raccordement::cronPrintgestionRaccordements()`,
  toutes les 10 minutes, enregistrée avec les autres dans `Reminder::install()`). C'était le chaînon manquant :
  préparer le relevé des niveaux après la découverte n'arrivait que si **quelqu'un regardait** — l'écran du
  raccordement, ou la fenêtre d'installation pendant ses quatre minutes. Un technicien reparti, une découverte un
  peu longue sur un /24, et le raccordement restait figé alors que tout était prêt. La tâche reprend les
  raccordements **lancés depuis moins de vingt-quatre heures** (pas les trente minutes de l'écran : une sonde
  appelle GLPI au moins une fois par jour) et appelle `Collectsetup::verify()`, qui repose au passage les modules
  réseau de la sonde et remonte ses erreurs au journal du raccordement.
- **Un dossier encore tenu au retrait ne reste pas pour toujours** : `Fermer()` arrête les services de l'agent,
  ferme les programmes lancés depuis le dossier **et** ceux qui y ont chargé une bibliothèque ; si la suppression
  échoue quand même (un éditeur ouvert sur `logs\glpi-agent.log` suffit), le dossier est confié à Windows par
  `MoveFileEx(..., MOVEFILE_DELAY_UNTIL_REBOOT)` — les fichiers d'abord, puis les dossiers du plus profond au
  moins profond, une entrée programmée n'emportant un dossier que s'il est vide à ce moment-là. Piège vérifié à
  l'essai : la destination doit être `[NullString]::Value` et non `$null`, que PowerShell convertit en chaîne
  vide — Windows répond alors « chemin introuvable » (code 3) et ne programme rien. L'appel exige les droits
  administrateur (code 5 sinon) ; le fichier de retrait tourne toujours élevé.
- **Le scan local ne dépend pas de la minuterie de la ToolBox** : le fichier appuie lui-même sur « Run task »
  (`POST 127.0.0.1:62354/toolbox/inventory`, champs `submit/run-now` et `checkbox/<tâche>`, encodés comme le ferait
  un navigateur), juste après avoir relancé le service — six essais espacés de cinq secondes, le temps que le port
  se rouvre. `Inventory::_submit_runnow()` appelle `netscan()` immédiatement, puis reprogramme la cadence normale :
  c'est exactement le bouton de l'interface, en un appel HTTP local qui n'affiche rien. Pourquoi : le code de
  l'agent annonce un premier passage « dans la minute » pour une tâche jamais lancée (`_get_next_run_date()`
  ramène la date à maintenant, avec `rand(60)`), mais mesuré chez un client, journal de l'agent à l'appui, il est
  parti au bout de 5 min 30, puis de 14 min 04 — la seconde fois à la seconde où quelqu'un a ouvert la page de la
  ToolBox. Un échec de cet appel ne casse rien : le scan partira à sa cadence, comme avant.
- **Le suivi répond aussi en mode local** (`front/agentprogress.php`) : sans GLPI Inventory il n'y a pas de
  raccordement, et le suivi ne savait lire que ça — la fenêtre restait muette jusqu'au bout de son délai, même
  quand la ToolBox avait parfaitement scanné. **Le mode vient de la clé de suivi**, jamais de ce qui traîne en
  base : un poste déjà utilisé en mode piloté garde son raccordement dans GLPI, et le suivi lisait alors SA table
  d'adresses — que personne ne remplit quand c'est la ToolBox qui scanne. En local, il reconnaît les imprimantes
  aux **adresses saisies par le technicien** : la clé de suivi les emporte (`Agenttoken::createProgress($entities_id, $computer, $ips)`), et
  l'écran cherche les imprimantes de l'entité qui portent une de ces adresses (`glpi_ipaddresses`, colonnes
  `mainitemtype`/`mainitems_id`, comme partout ailleurs dans le plugin), avec le même compte de niveaux. Une
  imprimante déjà connue ne compte que si elle vient d'être relevée : sur un parc déjà inventorié, la fenêtre
  annoncerait sinon « trouvée » avant même le scan de la sonde. Deux témoins, le plus récent l'emporte — la date
  d'inventaire que GLPI pose sur la fiche (`glpi_printers.last_inventory_update`, le seul qui bouge quand une
  imprimante déjà connue est simplement relevée à nouveau) et le journal d'import (`Collect::getImportDates()`,
  qui couvre aussi les passages de GLPI Inventory). **La borne est calculée par la base**, pas par PHP : les deux
  horloges du serveur ne sont pas toujours réglées sur le même fuseau (MySQL en UTC, PHP à l'heure de Paris :
  constaté chez un client, deux heures d'écart), et une imprimante relevée à l'instant passait alors pour plus
  vieille que la clé. On mesure l'âge de la clé en secondes — une différence entre deux instants PHP, insensible
  au fuseau — et `DATE_SUB(NOW(), INTERVAL <âge> SECOND)` en fait une date dans l'horloge qui a écrit les lignes.
  Pourquoi pas par l'agent du journal d'import (`glpi_rulematchedlogs.agents_id`, le premier chemin retenu) : en
  inventaire natif, cette ligne porte l'agent rattaché à l'imprimante elle-même, jamais la sonde — la fenêtre
  attendait six minutes sans rien voir pendant que l'imprimante entrait dans GLPI avec ses cartouches (constaté
  chez un client le 25/09/2026). Ce chemin reste en repli pour les clés d'anciens fichiers, sans adresses.
- **Un refus du raccordement remonte jusqu'au PC** : `agentreport.php` renvoie `ERREUR <cause>` (liste trop
  longue, identifiants déjà pris, tâche désactivée…) et la fenêtre l'affiche à l'étape « Compte rendu ».
  Avant, tout cela finissait en réponse vide et « rien à lancer » : la raison n'existait que côté serveur, et le
  technicien était déjà parti. Les erreurs de pose des modules sont désormais journalisées en **erreur**, pas en
  information.
- **La fenêtre attend aussi les niveaux, et réveille l'agent pour ne pas les attendre un jour.** GLPI ne pousse
  rien vers une sonde : le relevé SNMP préparé après la découverte reste en attente jusqu'au prochain appel de
  l'agent — vingt-quatre heures au pire, alors que le technicien est encore devant le PC. Le suivi
  (`front/agentprogress.php`) renvoie donc `TROUVE <imprimantes> <avec niveaux>`, et le script, qui tourne **sur le
  poste**, redemande un passage à l'agent local (`127.0.0.1:62354/now`) dès qu'il voit des imprimantes sans
  niveaux, puis attend. La fenêtre annonce « 1 imprimante(s) trouvée(s) et ajoutée(s) dans GLPI, niveaux relevés »
  — ou « niveaux au prochain passage de la sonde » si le délai passe, jamais un faux échec. Sur un parc, elle
  attend que **toutes** les imprimantes trouvées aient leurs niveaux (annoncer « relevés » dès la première serait
  faux neuf fois sur dix), et dit le compte exact quand le délai passe : « 10 imprimantes trouvées, 7 niveaux
  relevés — les autres au prochain passage de la sonde ». Surveillance : dix minutes (`WATCH_TRIES` × `WATCH_WAIT`),
  dans les deux modes, et elle s'arrête dès que tout est remonté — attendre ne coûte donc rien. Mesuré chez un
  client : la ToolBox de l'agent met jusqu'à 5 min 30 avant son premier scan, et un /24 avec plusieurs imprimantes
  prend plus longtemps qu'une seule adresse. La clé de suivi vit un quart d'heure (`PROGRESS_TTL`), plus que la
  surveillance : une clé qui expire avant la fin ferait échouer les derniers appels, ceux qui rapportent enfin
  quelque chose.
- **La fenêtre d'installation tient en trois pages** (`buildWindowsDialogLines()`, `resources/macos-fenetre.js`) :
  *l'agent*, *les imprimantes*, *le scan* — avec « Précédent » et « Suivant », « Installer » n'apparaissant qu'à la
  dernière (la touche Entrée suit le bouton visible, on n'installe donc pas depuis la première page). Les cinq
  questions d'un seul tenant faisaient une fenêtre de près de mille pixels, coupée sur un petit écran. C'est
  toujours **une seule fenêtre** : les étapes et le résultat prennent ensuite la même place. Les trois pages ont la
  hauteur de la plus chargée, mesurée à l'exécution — une traduction plus longue ou un écran à 125 % ne coupe rien.
  Sous Linux, zenity ne sait pas paginer : le formulaire reste d'un seul tenant, avec des libellés courts.
  Piège rencontré : la variable de page s'appelle `page_reglages`, car `page` désigne déjà la liste des étapes —
  l'écraser cassait la suite de l'installation, ce que la simulation a montré immédiatement.
- **Une imprimante qui répond mais dont la fiche est ailleurs est nommée comme telle** (`Collectsetup::classify()`,
  `Raccordement::showProgress()`) : le rapprochement adresse ↔ équipement **n'écarte plus les fiches en corbeille**.
  GLPI reconnaît un appareil à son adresse MAC, même supprimé : une imprimante parfaitement joignable dont la fiche
  dormait dans une autre entité, à la corbeille, était annoncée « Pas de réponse SNMP » — et l'on cherchait un
  problème de réseau qui n'existait pas. L'écran dit maintenant l'entité et l'état de la fiche, et un bouton
  **« Ramener ici »** la restaure puis la rattache à l'entité du raccordement (`Printer::restore()` puis
  `update()`, donc avec l'historique et les hooks), avant de refaire le point. Depuis la 1.0.4 : transfert natif, et
  seulement dans les cas que permet `Raccordement::adoptRefusal()` (jamais pour un doublon de numéro de série).
- **La fenêtre attend la découverte et nomme ce qu'elle a trouvé** (`front/agentprogress.php`,
  `Agentdeploy::watchTexts()`) : « 2 imprimante(s) trouvée(s) et ajoutée(s) dans GLPI », puis leurs noms dans le
  message de fin. Le compte rendu renvoie au PC une **clé de suivi** — dix minutes, plusieurs lectures, une entité
  et un PC — et la fenêtre interroge cette adresse toutes les dix secondes, quatre minutes au plus. Chaque appel
  **fait avancer le raccordement** côté serveur (`Collectsetup::verify()` : relevé SNMP préparé dès la découverte
  finie, sonde rappelée) : sans lui, rien ne bouge tant que personne n'ouvre l'écran du raccordement dans GLPI, et
  le technicien repart sans savoir. La réponse ne porte que des noms — ni adresse, ni série, ni identifiant SNMP —
  et vaut `ATTENTE`, `AUCUNE`, ou `TROUVE <n>` suivi d'un nom par ligne. Délai dépassé : « lancée ; le résultat
  s'affichera dans GLPI », jamais un faux échec. Windows, Linux et macOS, y compris en mode local (ToolBox).
- **Deux versions SNMP posées, v2c puis v1** (`Collectsetup::planCompanionCredential()`) : beaucoup d'imprimantes
  n'exposent que SNMPv1 — les Canon iR-ADV entre autres — et un identifiant v2c seul reste sans réponse, sans que
  rien ne le dise. Les deux identifiants portent la même communauté et sont liés à la plage dans cet ordre ; GLPI
  Inventory les essaie par rang et garde celui qui répond. Même chose dans la ToolBox de l'agent (`toolbox.yaml` :
  `…-snmp` en v2c et `…-snmp-v1`). L'assistant de raccordement propose « v2c et v1 » par défaut pour de nouveaux
  identifiants, chaque version seule restant possible ; avec des identifiants existants choisis dans la liste, le
  jumeau (même communauté, autre version) est ajouté en second, réutilisé s'il existe, créé sinon (rien pour SNMP v3) ;
  l'installation depuis le PC pose toujours les deux — personne n'est devant GLPI pour
  s'apercevoir du contraire, et le technicien est déjà reparti.
- **Qui pilote le scan, au choix du technicien** (`Agentdeploy::pilotChoices()`) : la fenêtre d'installation
  propose *piloté par GLPI* (par défaut) ou *en local, par l'agent de ce PC*, et le compte rendu part avec
  `mode=glpi|local`. Le serveur suit : raccordement et tâches GLPI Inventory d'un côté, réponse `SCANS` qui arme la
  ToolBox de l'agent de l'autre. Le choix **n'apparaît pas** quand GLPI Inventory est absent du serveur au moment
  où le fichier est fabriqué : une phrase dit alors que le scan sera local, puisque c'est le seul chemin possible.
  Les deux font le même travail sur le réseau — même agent, même SNMP ; ce qui change est qui planifie, où vit la
  communauté SNMP, et si l'on peut y revenir à distance. Windows (liste déroulante), Linux (liste du formulaire
  zenity, menu numéroté en console), macOS (menu de la fenêtre Cocoa, même menu en console).
- **Retirer une sonde** (`Agentdeploy::buildRemovalFile()`, `os=windows|linux|macos-retrait`) : un fichier par
  système, sous les boutons d'installation. Il retire la tâche de mise à jour, celle du scan, les fichiers du
  plugin, puis l'agent — Windows par la clé de désinstallation du registre (winget peut être absent, ou ne rien
  connaître d'un agent installé par le MSI), Linux par le gestionnaire de paquets de la distribution, macOS par
  l'arrêt du service et l'oubli du paquet. Il rend compte à GLPI (`off=1`) : sans cela, la fiche d'une sonde
  continuerait d'afficher une tâche posée sur une machine qui n'a plus d'agent.
  - **Ce qu'on supprime dans GLPI** : trois choix exclusifs dans la fenêtre, le premier pris — *ne rien supprimer*,
    *retirer la sonde* (`gl=1`), *tout supprimer* (`gl=2` : la sonde, les imprimantes qu'elle a fait entrer, la
    fiche de l'ordinateur). Boutons radio sous Windows et macOS, liste à choix unique sous Linux (zenity n'a pas de
    case dans une question), et le même menu en console quand il n'y a pas d'écran. Tout passe par les classes
    natives — `Agent`, `Printer`, `Computer` — donc par leurs hooks : le nôtre (`item_purge` →
    `Cleanup::forAgent()` et `Cleanup::forPrinter()`) emporte réglages, alertes, raccordements (adresses et journal
    par `Raccordement::cleanDBonPurge()`), relevés, seuils et lignes de coût. « Tout supprimer » défait aussi ce que
    le raccordement avait **créé** dans GLPI Inventory — tâches, jobs, plage IP, identifiants SNMP et leur liaison —
    d'après la liste qu'il en garde (`created_items`, `Collectsetup::purgeCreatedItems()`). Ce qui avait seulement
    été *réutilisé* reste : une plage ou des identifiants partagés servent peut-être à un autre client. Sans GLPI
    Inventory, il n'y a rien de tel côté serveur : tout était sur le poste, et le retrait l'efface déjà
    (`toolbox.yaml`, `toolbox-plugin.local`, la configuration et le journal de l'agent). Les **expéditions et les demandes
    d'envoi** restent : elles racontent ce qui a été livré, et une comptabilité ne s'efface pas avec le matériel.
    Restent aussi les objets GLPI Inventory créés par un raccordement, qu'un administrateur peut partager.
  - **Annoncé avant, pas après** : « tout supprimer » coché, le fichier demande d'abord à GLPI ce que ce choix
    emporterait (`agentreport.php?q=1&pc=…`) et le montre — « Ce choix va supprimer définitivement de GLPI : 1
    sonde(s), 10 imprimante(s), 1 ordinateur(s), 6 objet(s) de collecte » — puis attend un oui. « Non » arrête
    tout, avant que rien n'ait été touché sur le poste. Sur un parc de dix, lire les nombres après coup ne servait
    à rien : les compteurs de pages étaient déjà perdus. La question est posée par la fenêtre du système (boîte
    Windows avec « Non » par défaut, question zenity, boîte Cocoa) et, quand aucune ne s'ouvre, en console ; une
    fenêtre qui manque ne vaut jamais un « non » — le choix du technicien est alors conservé, comme partout
    ailleurs. Côté serveur, `q=1` **ne supprime rien** : la clé est **relue** et non consommée (`Agenttoken::peek()`,
    car elle doit encore servir au compte rendu), la réponse est `COMPTE OK <sondes> <imprimantes> <ordinateurs>
    <collecte>`, `COMPTE ABSENT` ou `COMPTE REFUSE` (clé sans ce droit), et les nombres viennent de la **même**
    sélection que la suppression (`Agentreport::probeScope()`, partagée par `countProbe()` et `purgeProbe()`) : ce
    qui est promis est ce qui part. Les mêmes mots habillent les nombres avant et après (`Liste` en PowerShell,
    `pg_liste` en sh).
  - **Les imprimantes d'une sonde** : celles que GLPI dit être entrées par elle (`glpi_rulematchedlogs`, dernière
    sonde connue de chaque imprimante — la « sonde responsable » du contrôle de la remontée), dans l'entité du
    fichier. Une imprimante relevée depuis par une autre sonde n'est pas emportée.
  - **Qui décide** : « Retirer une sonde » est un **niveau du droit Déploiement** (`PURGE` sur
    `plugin_printgestion_deploiement`), distinct de celui d'installer. Il commande l'affichage des boutons de
    retrait et le téléchargement des fichiers `*-retrait` ; le pouvoir de supprimer voyage ensuite dans la clé du
    fichier (7 jours, un seul usage, une seule entité). Qui peut télécharger ce fichier a le droit de s'en servir :
    la décision se prend là, une fois. Une clé d'installation, elle, ne supprime rien — `gl=1` ou `gl=2` avec elle
    est refusé. L'issue revient au PC et s'affiche telle quelle : `PURGE OK`, `PURGE TOTAL <sondes> <imprimantes>
    <ordinateurs>`, `PURGE ABSENT` ou `PURGE REFUSE`. L'historique de l'entité garde le nom de l'auteur du fichier
    et le compte exact.
  - **À la mise à jour**, ce niveau n'existait chez personne : il est accordé **une seule fois** aux profils qui
    avaient déjà le droit natif de supprimer une sonde (`Profile::grantRemovalRightOnce()`, par
    `ProfileRight::updateProfileRights()`), sinon plus aucun fichier de retrait ne se téléchargerait. Ensuite il
    s'accorde profil par profil, et un administrateur qui le retire ne le voit pas revenir.
  - **Une seule exécution à la fois** sur le poste, installation et retrait confondus : un double clic lançait deux
    fenêtres qui travaillaient en même temps. Windows : un verrou système nommé (`Global\PrintGestion-GLPI-Agent`),
    que Windows libère à la fin du processus, même tué — jamais de verrou fantôme. Linux et macOS : un dossier
    verrou `/var/run/printgestion-glpi-agent.lock` qui porte le numéro du processus (`mkdir` est atomique ; `flock`
    n'existe pas sur macOS), repris quand ce processus n'existe plus, et libéré par le `trap EXIT` de l'interface.
    Le second lancement le dit — boîte de message, zenity ou console — et ne touche à rien.
- **Archives complètes : le recours** (`os=windows-zip|linux-targz|macos-zip`, `Agentdeploy::ARCHIVE_OS`), atteignables
  depuis le panneau replié « Comment lancer le fichier téléchargé », pas depuis l'écran : elles emportent l'installeur
  officiel, donc **aucune clé et aucun téléchargement depuis le poste**, au prix d'un dossier à extraire. À prendre
  quand l'antivirus d'un client refuse les scripts. Le ZIP Windows est généré
  à la demande dans `GLPI_TMP_DIR` et supprimé en fin de requête. À la racine, deux éléments seulement :
  `INSTALLER-GLPI-AGENT.bat`, **le seul fichier à lancer**, et `LISEZMOI.txt`. Tout le reste est une donnée, rangée
  dans `fichiers/` : le MSI officiel (stocké, empreinte recalculée avant envoi), `fenetre-installation.ps1`,
  `glpi-agent-update.cmd` (script de la tâche, voir phase 5) et `commande-cmd.txt` (la commande d'installation
  seule, à coller dans cmd si Windows refuse le `.bat`). Un dossier qui montre six éléments dont un seul se lance ne
  dit pas lequel.
  Le `.bat` (ASCII, CRLF) : contrôle administrateur (`fsutil dirty query`), MSI présent, puis **la fenêtre**
  (`powershell -STA -File`), puis l'installation (`start /wait`, codes 0, 3010 et 1641 acceptés), puis la tâche
  planifiée si la case était cochée. La fenêtre passe avant l'installation parce qu'elle montre ce qui va être
  installé et pour qui ; ce que le `.bat` vérifie avant, lui, ce sont les deux choses qui la rendraient inutile.
  Elle rend un mot sur sa sortie standard (`AVEC`, `SANS`, `ANNULE`) et ne décide de rien : sans PowerShell, ou
  fenêtre fermée sans réponse, la question revient en console (`choice`, 20 s, non par défaut). La case de mise à
  jour n'est proposée que si « Nouveaux paquets Windows : poser la mise à jour automatique » est coché ; sinon la
  fenêtre l'annonce sans le redemander. `Agentdeploy::buildWindowsDialogLines()` construit la fenêtre une
  seule fois pour l'archive et pour le fichier unique : une seule écriture, donc la même case au même état par défaut.
  Chaque téléchargement est tracé dans l'historique de l'entité. Aucun identifiant, jeton ni secret dans les archives
  tant que GLPI ne demande aucune authentification à ses agents : URL du serveur et TAG seulement.
- **Authentification des agents** (`Agentdeploy::getAgentAuth()`) : le réglage natif de GLPI (Administration →
  Inventaire, « Authentification des agents », configuration `inventory` : `auth_required`, `basic_auth_login`,
  `basic_auth_password`) est lu à chaque paquet et jamais recopié dans le plugin. Le changer suffit : le
  téléchargement suivant le suit. Ce que GLPI vérifie est dans `Glpi\Agent\Communication\AbstractRequest::authenticateRequest()`.
  - `none` : rien n'est posé, les installeurs sont ceux d'avant, à l'octet près.
  - `basic_auth` : identifiant et mot de passe (déchiffré par `GLPIKey`) — propriétés `USER` et `PASSWORD` du MSI
    (`getWindowsProperties()`), options `user` et `password` du fichier de configuration (`buildAgentConfig()` :
    `conf.d/90-printgestion.cfg` sous Linux, `local.cfg` sous macOS).
  - `client_credentials` : identifiant et secret d'un client OAuth actif, autorisation « Client credentials », portée
    `inventory` (`getAgentOAuthClients()`) — `OAUTH_CLIENT_ID` / `OAUTH_CLIENT_SECRET`, `oauth-client-id` /
    `oauth-client-secret`. L'agent demande ensuite lui-même ses jetons à `api.php/token`. Plusieurs clients
    utilisables : celui choisi page « Installeur GLPI Agent » (`glpi_configs`, contexte `plugin:printgestion`, clé
    `agent_oauth_client`), sinon le plus ancien. GLPI Agent 1.13 au moins (propriétés OAuth du MSI).
  - réglage jamais choisi : GLPI 12 refuse alors tout agent (503), GLPI 11 l'entend comme `none`.

  Ce que l'installeur ne saurait pas poser bloque le téléchargement, motif à l'appui (`getPackageBlockers()`) :
  identifiant ou mot de passe vide, caractère intransmissible (`isValidAuthValue()` : ASCII visible, sans espace,
  guillemet, apostrophe, `%` ni barre oblique inverse), aucun client OAuth utilisable, agent servi trop ancien.
  Un secret ne s'affiche jamais : masqué à l'écran (`SECRET_MASK`) et dans le journal du fichier unique ; le journal
  MSI détaillé (`/l*v`) devient `/liweamo` quand la commande en porte un, car il recopierait la ligne de commande et
  les valeurs écrites dans le registre ; sous Linux et macOS le fichier de configuration passe en `chmod 600`. Les
  notes et commentaires des paquets disent alors qu'ils portent l'authentification et ne se conservent pas. Les
  scripts de mise à jour automatique, eux, ne portent toujours rien. Une sonde déjà installée garde ses réglages :
  après un changement, l'installeur est à relancer dessus.
- **Clés d'un fichier** (`inc/agenttoken.class.php`, `front/agentpull.php`) : 24 octets tirés au hasard, **jamais
  stockés en clair** — seule l'empreinte SHA-256 est gardée, comme un mot de passe. Rangement : la table `installkeys`
  depuis la 1.0.5 (jusqu'à la 1.0.4, une liste de `glpi_configs`, `agent_pull_tokens`, bornée en nombre et reprise par la
  mise à jour). Un fichier porte un lot de trois clés, valable sept jours et pour le premier PC qui s'en sert ; détail :
  « 1.0.5 ». Chaque changement est une écriture conditionnelle (`UPDATE … WHERE <valeur lue>`) : deux requêtes
  simultanées ne prennent pas la même place. Une récupération est comptée **avant** d'envoyer l'installeur, et non
  après : une clé refermée seulement en fin d'envoi se rejouerait en coupant la connexion. Dix récupérations au plus,
  par le même PC : un téléchargement interrompu se refait en relançant le même fichier.
  `front/agentpull.php` est joignable sans session, comme les autres pages du §8, déclarée par
  `plugin_printgestion_boot()` via `SessionManager::registerPluginStatelessPath()` — appelée à l'amorçage, avant
  `SessionStart`, le seul moment où c'est possible. Elle revérifie le module `deploiement`, recalcule l'empreinte de
  l'installeur et refuse s'il n'est plus celui que la clé nommait. Une récupération refusée répond toujours le même 404
  sans explication ; seule la vérification à l'ouverture (`q=1`) dit pourquoi, à qui tient déjà la clé. Le journal
  `printgestion.log` garde l'adresse et le motif, l'historique de l'entité la récupération (sans auteur : personne
  n'était connecté, c'est la clé qui a ouvert). Ce que la clé ouvre : cet installeur, un binaire public de Teclib', et
  rien d'autre — ni session, ni donnée de GLPI, ni écriture.
- **Commande** : `msiexec /i "<MSI>" SERVER="…" TAG="…" ADDLOCAL="feat_AGENT,feat_NETINV" HTTPD_TRUST="127.0.0.1/32[,…]"
  SNMP_RETRIES="2" RUNNOW="1" EXECMODE="1" QUICKINSTALL="1" /qn /norestart /l*v "%TEMP%\GLPI-Agent-install.log"`,
  jamais lancée par PowerShell. **`/qn`** : muette, puisque tout est déjà renseigné — l'assistant n'avait plus rien à
  demander, il ne donnait qu'une occasion de se tromper. **`/norestart`** est son compagnon obligé : sans lui,
  l'installeur peut redémarrer le PC de lui-même pendant que quelqu'un travaille ; le code 3010 dit qu'un redémarrage
  est attendu, c'est à nous de le dire. Linux : même raison, `--silent` sur l'installeur Perl. macOS : `installer -pkg`
  l'était déjà. `SERVER` : réglage, sinon `<url_base>/`, l'URL
  de l'application GLPI (Configuration → Générale), racine comprise. Jamais `…/plugins/glpiinventory/` : GLPI 11
  reçoit les agents à sa racine (`CatchInventoryAgentRequestListener`) et GLPI Inventory y greffe ses tâches
  réseau par hooks ; le chemin du plugin ne répondait que par une route de compatibilité du plugin, qui tombe en
  404 dès qu'il est désactivé ou nettoyé, sans réparation possible à distance. Vérifié avec GLPI Agent 1.19
  contre GLPI 11.0.8 (`tests/securite/interface.py` relit `commande-cmd.txt` du paquet). `HTTPD_TRUST` garde
  toujours `127.0.0.1/32` (interface locale de l'agent).
- **Installeurs servis** (page « Installeur GLPI Agent », `front/agentdeploy.php` ; lecture `deploiement`, actions
  `config` UPDATE) : version servie (`DEFAULT_VERSION` = 1.19, épinglable) ; quatre fichiers officiels
  (`Agentdeploy::getAssets()`) : MSI Windows, installeur Perl Linux, paquets macOS Apple Silicon et Intel. Chacun
  est récupéré par le serveur sur GitHub (API des releases, proxy GLPI) et gardé seulement si son début de fichier
  est le bon (en-tête MSI, `#!`, `xar!`) et si son SHA-256 est l'empreinte `digest` publiée ; sans accès Internet,
  fichier déposé dans `GLPI_PLUGIN_DOC_DIR/printgestion/agent/` puis vérifié contre l'empreinte saisie (fichier
  `glpi-agent-<version>.sha256` de la release). Une description par fichier (`installer.json` pour le MSI,
  `installer-linux.json`, `installer-macos-arm64.json`, `installer-macos-x86_64.json`), une seule version en cache,
  dossier supprimé à la désinstallation.
- **Réglages** (`glpi_plugin_printgestion_configs` ; aucune « URL du serveur » : l'adresse est déduite de l'URL de l'application) : `agent_version`,
  `agent_httpd_trust` ; vides : automatiques.
- **Limites vérifiées** : « Demander le statut » et « Demander un inventaire » (natifs) sont des requêtes du
  serveur vers la sonde sur le port 62354, aux adresses du réseau local du poste (`Agent::guessAddresses()`) :
  impossibles depuis un GLPI sur Internet vers une sonde derrière le NAT d'un client, sauf VPN. Sans GLPI
  Inventory, l'agent ne reçoit aucune tâche réseau, et l'URL du serveur à lui donner change à l'installation
  du plugin.

### Pages en parties : menu à gauche (`Ui::sideStart()`, `Ui::sideEnd()`)

Une page qui a plusieurs parties les montre une par une, dans le menu vertical des fiches de GLPI (`#tabspanel`,
classes `pg-side` et `pg-side-pane`). `Ui::sideStart($items, $active)` ouvre le menu et le volet, `Ui::sideEnd()` les
ferme. Une entrée : `label` (court), `icon`, `url` (vide : entrée grisée), `title` (libellé complet, en bulle),
`count`, `level` (`ok`, `warning`, `error`, `busy`). Moins de deux entrées : pas de menu. Écran étroit : le menu passe
au-dessus (CSS). Chaque partie a son adresse : la page ne calcule que celle qu'elle montre, et un POST revient sur la
partie d'où il part.

| Page | Parties |
|---|---|
| `sondes.php` | liste, `?onglet=recalcul` |
| `sondes.php?id=N` | version, `&onglet=erreurs`, `commandes`, `imprimantes`, `raccordements` ; déplacement : `probemove.php?agents_id=N`, même en-tête et même menu (`Probemove::showInMenu()`, `Agentsetting::showMovePage()`) |
| `collect.php` | liste, `?report=models`, `exclusion.php`, `?onglet=sante` (administrateur), `?onglet=recalcul` (`deploiement` UPDATE) ; `Collectview::showInPrintersMenu()` pour les parties servies par une autre page |
| `raccordement.php?id=N` | `&step=1` à `5`, `&vue=journal`, `&vue=abandon` |
| `agentdeploy.php` | installeur, `?onglet=reglages`, `?onglet=pc` (administrateur) |
| `sageimport.php` | importer, `?onglet=colonnes`, `?onglet=historique` |

**Configuration du plugin** : un seul formulaire, donc un seul enregistrement. `Config::startConfigPart()` pose des
marques dans le HTML, `buildConfigTabs()` les range en volets `.pg-config-pane` ; un volet fermé porte `hidden`, ses
champs partent quand même avec le formulaire. `pgConfigTabs()` (`printgestion.js`) change de volet et retient le
dernier ouvert le temps de la session du navigateur.

### Listes du module : gabarit natif (`inc/ui.class.php`)

Les lignes des listes que le plugin affiche sont de vrais objets GLPI — `Agent` pour les sondes, `Printer` pour le
contrôle de la remontée, `PluginPrintgestionRaccordement` pour les raccordements. Elles sont rendues par le gabarit
du cœur `components/datatable.html.twig`, par le même appel que `src/Certificate_Item.php` :
`Ui::datatable($columns, $entries, $formatters, $itemtype, $can_edit)`. Tableau, cases à cocher et barre d'actions
massives sont donc ceux de GLPI : il déduit l'itemtype du nom des cases et n'offre que les actions permises par les
droits de l'utilisateur **sur cet objet** (`Agent::$rightname`, `Printer::$rightname`) — aucune règle de sécurité
n'est recopiée. Sans ligne ou sans droit en modification, pas de cases. Les colonnes réservées à l'administrateur
ne sont pas ajoutées pour un technicien : absentes de sa page, pas cachées. Le HTML passé en `raw_html` est échappé
par l'appelant ; le reste est échappé par Twig.

Le plugin n'ajoute au gabarit que deux gestes, par la classe `pg-datatable` du conteneur :
- **la barre naît cachée** (`printgestion.css` : `.pg-datatable:not(.pg-coche) > .mb-2:first-child`) et
  `printgestion.js` pose `pg-coche` au premier élément coché. Ce n'est pas qu'une question d'allure : **GLPI déduit
  l'itemtype des cases cochées**, donc ouvrir le menu sans rien avoir sélectionné ne donnerait qu'une liste vide. Le
  compte se fait après un `setTimeout(0)` — `change` part **avant** que le `onclick` de « tout cocher » ait fini ;
- **toute la ligne ouvre sa page** : un clic hors lien, bouton ou case suit le premier lien de la ligne (Ctrl ou
  Maj : nouvel onglet). La cellule de la case à cocher est exclue.

`Ui::datatable()` **oublie la sélection mémorisée** pour l'itemtype affiché (`$_SESSION['glpimassiveactionselected']`),
qui survivait d'une page à l'autre. `Raccordement::cleanDBonPurge()` efface adresses et journal d'un raccordement
supprimé en lot. `Raccordement::rawSearchOptions()` donne au raccordement ses options de recherche natives
(numéro, entité, sonde, statut, auteur, dates) ; rien n'y est modifiable en masse, le statut et les dates suivant le
déroulé de l'assistant.

Le même gabarit sert aussi, sans cases ni actions massives (`$massive = null`), aux listes en lecture seule :
imprimantes collectées par une sonde (`Agentsetting::showForAgent()`), analyses de l'administrateur
(`Collect::showAdminAnalyses()` — valeurs et compteurs par modèle, anomalies de compteurs, doublons de numéro de
série ; fabricant et modèle sont répétés à chaque ligne, le gabarit ne groupe pas), journal d'un raccordement
(`Raccordement::showLogs()`), étape 5 (`Raccordementdetail::showStep5()`), historique des imports Sage
(`Sageimport::showHistory()`), commandes non transmises aux Achats (`Purchaseorder::showNotSentCard()`). Une
cellule qui porte un lien, un badge, un formulaire ou un alignement à droite passe en `raw_html`, échappée par
l'appelant ; les nombres passent en `integer`. Les lignes qui représentent une imprimante portent `itemtype` /
`id` : le clic ouvre la fiche, et le menu clic droit ne les prend que si la page est configurée pour ce type. Un
conteneur `data-pg-noclick` (commandes non transmises, doublons de série, étape 5) laisse la ligne inerte comme
avant : `printgestion.js` ne suit le premier lien de la ligne qu'en dehors d'un tel conteneur.

Depuis octobre 2026, les tableaux à champs ou à formulaire par ligne passent eux aussi par le gabarit : export
Gesconso, lignes de demande, règles SNMP, liaisons de cartouches, tarifs de contrat, installeurs, choix de la sonde,
étape 3 et résultats du raccordement, tâches de la carte de santé, aide de l'import Sage, détail du paquet MSI,
lignes orphelines, récapitulatif d'expédition, onglet « Coût à la page » et fenêtre « Associer des BL » (tableau
rendu côté serveur par `ajax/expedition_bls.php`, champ `html`). Les champs, cases et formulaires vont tels quels
dans des cellules `raw_html`, mêmes noms ; le conteneur `data-pg-noclick` garde la ligne inerte et le curseur
ordinaire (`printgestion.css`). Le gabarit lit aussi `entry['row_class']` (ligne `table-danger`, `table-light`) et
`entry['<colonne>_colspan']` (cellule étendue, colonnes couvertes absentes de la ligne). `Ui::datatable()` transmet
en sixième paramètre `datatable_id` (id du `<table>`, quand un script le cherche), `no_header`, `super_header`,
`row_class`, `datatable_aria_label` et `table_class` (classes ajoutées, ex. `card-table`). Écarts d'allure imposés
par le gabarit, acceptés : survol des lignes, largeurs de colonnes non réglables, dernière ligne sans trait.
Restent hors gabarit : la grille des correspondances SNMP (le JavaScript y ajoute des lignes dans ses propres
`tbody`), le tableau de mise en page autour du bouton « Sauvegarder » de la configuration, et les gabarits de mail
(HTML pour clients mail).

### Ce qui passe par GLPI, et ce qui reste au plugin

Règle : ce que GLPI sait faire passe par sa classe ou son API, pour qu'une évolution de son schéma ne casse pas le
plugin et que l'historique, les hooks des autres plugins et les contrôles jouent.
- **Cartouches natives** : `Cartridge::add()` puis `update()` pour l'ouverture, `update()` pour la clôture
  (`Cartridgehistory::openNativeCartridge()`, `closeNativeCartridge()`), avec la trace d'`install()`/`uninstall()`
  sur l'imprimante. Pas `install()` : elle prend une cartouche du stock réel, et une détection SNMP n'a pas à le
  consommer. Pas `uninstall()` : elle prend le dernier compteur enregistré, le plugin a plus récent. La cartouche
  prend l'entité de sa référence, la règle de GLPI.
- **Tâches automatiques** : `CronTask::update()` pour le mode et l'état, `CronTask::resetState()` pour une tâche
  bloquée ou désactivée — ce que fait le bouton natif « Réinitialiser l'état ».
- **Désinstallation** : `Config::deleteConfigurationValues()` pour les réglages, `$DB->dropTable($table, true)` pour
  les tables ; `$DB->truncate()` pour vider la table matérialisée des alertes ; `$DB->update()` avec jointure pour
  recaler les entités (`Entityscope::reconcile()`).
- Déjà natifs : `Lockedfield`, `Toolbox::getGuzzleClient()`, `Toolbox::logInFile()`, les listes déroulantes Lieu et
  Contrat, `Contract_Item`, `NotificationTarget`, `CronTask`, les droits, `Log::history()`, l'API des actions massives.

Ce qui reste au plugin, et pourquoi :
- `Schema::install()` : `CREATE TABLE` par `doQuery()` — c'est le geste de tous les plugins, GLPI n'a pas d'API de
  création de table ;
- `Tonerreading` : un `INSERT … ON DUPLICATE KEY UPDATE` groupé par lots. `$DB->updateOrInsert()` ferait une requête
  par relevé, soit des milliers par passage de la tâche ;
- `Collectfrequency` écrit la date de début (`datetime_start`) des tâches de GLPI Inventory directement : sa classe
  refuse de modifier une tâche active et annule ses jobs à la désactivation. La présence des colonnes est vérifiée
  avant chaque écriture (`assertInventoryTaskColumns()`) ;
- `Agenttoken` : la consommation atomique du jeton (compare-and-set sur une ligne) — aucune classe de GLPI ne
  fournit ce verrou.

### Déploiement Agent — phase 2 : assistant de raccordement (`inc/raccordement.class.php`, `inc/collectsetup.class.php`, `front/raccordement.php`)

Raccorder les imprimantes d'un client à sa sonde, sur place, et vérifier le résultat avant de partir. Accès : bloc 3
de l'onglet « Déploiement Agent » de l'entité (« Nouveau raccordement ») et page « Raccordements » du module.
Lecture : droit `deploiement` READ ; toute action (POST) : `deploiement` UPDATE ; l'entité du raccordement est
revérifiée à chaque requête (hors périmètre : 404). Lieu, commentaire et contrat des imprimantes : phase 3.

- **Une étape ouverte à la fois** (`showWizard()`). Le menu à gauche (`getSideItems()`) est la navigation : les étapes que l'état des
  données permet d'ouvrir (`getReachableStep()` : 2 sans adresse, 4 dès qu'il y a des adresses, 5 dès que la
  découverte est lancée) sont des liens, les autres des libellés éteints ; le journal et l'abandon sont deux autres parties. L'étape voyage dans l'URL (`&step=N`,
  bornée à la relecture) et dans chaque formulaire (champ caché `step`, `stepField()`) : après un enregistrement on
  revient là où l'on travaillait, et non sur l'étape que l'état des données suggère — sans quoi enregistrer à
  l'étape 5 renverrait à l'étape 4. Sans `step` demandé, `getCurrentStep()` ouvre celle où il reste à faire.
  Les cinq étapes (`getStepLabels()`, seul endroit où elles sont nommées) : **1** sonde, **2** adresses des
  imprimantes, **3** lieu / commentaire / contrat, **4** configuration de la collecte **et** découverte (aucune
  décision entre les deux), **5** application aux imprimantes. Les titres de cartes ne répètent plus le numéro.
  Le journal est replié (`Ui::foldedNote()`, ouvrable par tous les profils, pas seulement l'administrateur).
- **Statuts** : `open` → `configured` → `triggered` → `closed`, ou `abandoned` depuis tout statut non clos. Chaque
  action revérifie le statut : on ne passe jamais à l'étape suivante si la précédente a échoué. Une sonde n'a
  qu'un raccordement en cours : « Raccorder avec cette sonde » reprend celui qui existe.
- **Prérequis de GLPI Inventory, en tête de l'assistant** (`Collectsetup::getPrerequisites()`, calculés une fois par
  requête) : tous vérifiés avant la première étape, pour un nouveau raccordement comme pour un raccordement en
  cours. Bloquants : plugin installé (`Plugin::getFromDBbyDir`), activé (un message par état : désactivé, à
  configurer, mise à jour non lancée, fichiers absents, remplacé) et chargé ; version dans
  au moins `GLPIINVENTORY_MIN_VERSION` = 1.6.0 (`checkVersion()`) ;
  classes présentes ; tâche automatique `taskscheduler` présente et non désactivée (sans elle, seule la découverte
  forcée par l'assistant partirait). Avertissement seulement : `taskscheduler` sans exécution depuis plus de
  max(2 h, 10 × sa fréquence). Version plus récente que `GLPIINVENTORY_TESTED_VERSION` = 1.6.12 (branche GLPI 12 :
  1.7.0), nouvelle série `GLPIINVENTORY_MAX_VERSION` = 1.7.0 (GLPI 12 : 1.8.0) comprise : ni blocage ni
  avertissement dans l'assistant depuis la 1.0.4 : une note `unverified` pour l'administrateur, et un point « Jamais
  confirmée par le réel » dans la carte Santé, jusqu'au premier relevé réussi sous cette version (voir « 1.0.4 :
  sonde dans la bonne entité… »). Chaque message dit où agir dans GLPI (Configuration → Plugins, Configuration →
  Actions automatiques). Un prérequis manque : l'assistant n'affiche que les prérequis, puis, pour un raccordement
  en cours, « Abandonner » et le journal ; toute action POST autre que l'abandon est refusée (message, et ligne au
  journal du raccordement) ; bloc 3 de l'onglet de l'entité : « Nouveau raccordement » désactivé, raisons
  affichées. Les contrôles « Plugin GLPI Inventory » du bloc 1 et de la page « Installeur GLPI Agent » reprennent
  les mêmes messages.
- **Étape 1, sonde présente** : prérequis bloquants (ceux de GLPI Inventory ci-dessus, inventaire GLPI activé, TAG
  de l'entité valide et unique, règle d'affectation par TAG active) ; sonde de l'entité (`glpi_agents.entities_id`) : dernier
  contact de moins de deux fois la fréquence d'inventaire (sinon bloquant ; « récent » sous une heure), modules
  `use_module_network_discovery` et `use_module_network_inventory` déclarés par l'agent (sinon : réinstaller avec
  `feat_NETINV`), TAG de l'agent égal à celui de l'entité. « Demander le statut » : `Agent::requestStatus()` natif — **son échec n'est pas un défaut**. Ce sens du réseau
  (GLPI vers le port 62354 du PC) ne marche pas derrière la box d'un client, et n'a pas à marcher : l'agent
  travaille en **tirage**, c'est lui qui appelle GLPI, et GLPI lui rend alors la liste des tâches à exécuter
  (`Glpi\Inventory\Request::handleNetDiscoveryTask()`, où GLPI Inventory déclare `netdiscovery` via le hook
  `handle_netdiscovery_task`). Une découverte préparée part donc seule, sans VPN et sans que personne touche au PC.
  D'où la règle de rédaction, tenue par `Collectsetup` : pas de réponse à une demande du serveur → **information**,
  avec la preuve de vie (`getProofOfLife()` : dernier contact) ou l'échéance (`getPickupSentence()` : au plus tard
  dernier contact + `inventory_frequency`, réglage natif Administration → Inventaire, 24 h par défaut, 1 à 240).
  Seul cas resté en avertissement : une sonde **qui n'a jamais contacté GLPI** — là, l'absence de réponse dit
  vraiment quelque chose. Le geste sur place (`http://127.0.0.1:62354`, « Force an Inventory ») n'est plus la
  consigne principale : il est replié, présenté comme le moyen de gagner l'attente quand on est devant la machine.
  Ces conditions sont revérifiées avant les étapes 3 et 4.
- **Étape 2, imprimantes** : adresses IPv4, plages `a-b` ou `a-N`, réseaux de /22 à /32 (sans réseau ni diffusion),
  1 024 au plus ; enregistrées en attente (`raccordementips.result = pending`), remplaçables tant que la
  configuration n'est pas créée. Rien n'est appliqué aux imprimantes.
- **Étape 3, configuration de la collecte** : plan affiché sans rien écrire, recalculé au moment de créer, puis
  écriture dans **une transaction** (au moindre échec, rien n'est gardé ; vérifié avec un déclencheur SQL qui
  refuse la création du job). Valeurs relevées en base après une configuration faite à la main dans GLPI
  Inventory, et reproduites :
  - plage : `name`, `entities_id`, `ip_start`, `ip_end` ; liaison aux identifiants SNMP : `rank` = rang maximal + 1 ;
  - modules de la sonde : identifiant de l'agent, en texte, dans `exceptions` de `NETWORKDISCOVERY` et
    `NETWORKINVENTORY` (`["3"]` ; une exception inverse l'activation globale). `PluginGlpiinventoryAgentmodule::updateForAgent()`
    n'est pas utilisée : pour un module que l'agent ne change pas, elle retire la première exception d'un autre
    agent (`unset` sur un `array_search` à `false`) ;
  - une tâche par méthode, GLPI Inventory ne gérant plus plusieurs jobs dans une tâche : tâche créée inactive
    (`reprepare_if_successful` = 1, dates vides, plages horaires 0 = toujours), job `targets`
    `[{"PluginGlpiinventoryIPRange":"<id>"}]`, `actors` `[{"Agent":"<id>"}]`, `restrict_to_task_entity` = 1, puis
    tâche activée (une tâche active ne se modifie plus).

  Existant vérifié **dans l'entité et pour la sonde** : deux clients, ou deux sites d'un client, ont souvent le
  même réseau privé. Plage de l'entité collectée par cette sonde, ou par aucune tâche, qui contient des adresses :
  réutilisée, sauf une plage « Print Gestion · » démesurée (`Collectsetup::isOversized()`) : elle sort des tâches de
  la sonde (`retireRanges()`), ses travaux en attente sont annulés et de petites plages la remplacent. Si la sonde la
  parcourait déjà, `front/agentreport.php` répond « RUN adresse RELANCE » et l'installeur relance le service de
  l'agent ; sans ce mot, jamais ; plage collectée par une autre sonde : laissée de côté (note), la sonde aura la sienne ; adresses
  restantes : une plage par groupe d'adresses qui se suivent (`Raccordement::groupIps()`), jamais une seule du minimum
  au maximum, toutes visées par la même tâche ; tâche de cette
  sonde sur une plage réutilisée : réutilisée si active, refus si désactivée ; nouveaux identifiants identiques à
  des existants (version et communauté, sensible à la casse) : réutilisés. SNMP v3 : identifiants créés dans GLPI.
- **Étape 4, déclenchement et vérification** : « Lancer la découverte » = `PluginGlpiinventoryTask::forceRunning()`
  sur les tâches de découverte (job préparé pour la sonde), puis réveil natif `Agent::requestInventory()` (GET /now
  sur le port de l'agent). Sonde injoignable (NAT) : geste sur place, `http://127.0.0.1:62354` puis « Force an
  Inventory » (autorisé par `HTTPD_TRUST=127.0.0.1/32` du paquet), deux fois : découverte, puis relevé des niveaux.
  Vérification (bouton, et automatique toutes les 60 s tant qu'un résultat est en attente, pendant
  `VERIFY_LIMIT` = 30 min après le déclenchement au plus ; au-delà, plus de relance : ligne rouge « Vérification
  arrêtée après 30 min : N adresses toujours sans réponse » et quoi faire — sonde allumée et sur le bon réseau,
  adresses, communauté, « Relancer la découverte » qui rouvre 30 min) à partir des journaux
  GLPI Inventory de la sonde datés d'après le déclenchement : découverte terminée pour toutes les plages → relevé
  des niveaux préparé une seule fois (`forceRunning()` des tâches d'inventaire, qui ne retiennent que les
  équipements importés avec des identifiants) et nouveau réveil. Résultat par adresse, **parmi les seuls
  équipements cités par ces journaux** (`[[Printer::8]]`), jamais l'équipement d'un autre client à la même adresse :

  | Résultat | Condition |
  |---|---|
  | Trouvée | Imprimante à portée de la sonde (dans l'entité ; 1.0.4 : ou dans une entité mère et vue par cette sonde, ou cible directe de cette sonde), inventaire réseau terminé depuis le déclenchement, niveaux dans `glpi_printers_cartridgeinfos` |
  | Sans niveaux | Idem, sans aucun niveau |
  | Dans une autre entité | (`wrong_entity`, « Mauvaise entité » avant la 1.0.4) Fiche hors de portée de la plage : entité sœur, fille ou sans lien, ou corbeille. Bandeau orange : « Déplacer la sonde vers … », « Relever ces N imprimantes dans leur entité actuelle », « Ramener ici » (transfert natif) ou « Restaurer » seulement quand il ne casse rien (`Raccordement::adoptRefusal()`), jamais pour un doublon de numéro de série |
  | Pas de réponse SNMP | Découverte terminée, rien à l'adresse, ou un actif non géré (répond sans SNMP) |
  | Pas une imprimante | Équipement SNMP d'un autre type |
  | En attente | Découverte, ou relevé des niveaux, pas encore rendu par la sonde |

  La date d'inventaire de l'imprimante n'est pas utilisée : la découverte la fait avancer.
- **Journal** (`raccordementlogs`) : chaque action, avec l'étape, le niveau, l'auteur et l'heure : sonde choisie,
  adresses, objets créés ou réutilisés, refus, réveils, préparation du relevé, vérifications dont le résultat
  change, fin ou abandon. Un abandon ne supprime rien : les objets créés dans GLPI Inventory restent (listés).
- **Constats sur échanges simulés** (formats XML de l'agent, à confirmer au pilote) : la découverte applique la
  règle TAG de la sonde aux imprimantes ; le paramètre `ENTITY` de la plage est ignoré par le cœur ; la découverte
  crée le lieu SNMP (sysLocation) dans l'entité et le rattache à l'imprimante, même avec « Lieu » désactivé dans
  la configuration de l'inventaire (verrouillé en phase 3).

#### Les modules de la sonde, réglés dès l'installation

Constat sur un agent réel (onglet « Modules des agents » de GLPI Inventory) : « Découverte réseau » et « Inventaire
réseau (SNMP) » décochés. Tant qu'ils le sont, GLPI Inventory n'envoie **aucune** tâche réseau à la sonde — réveil
local ou non. Ils n'étaient activés qu'à la configuration d'un raccordement (`Collectsetup::apply()`).

Le compte rendu d'installation pose désormais le profil d'une sonde d'imprimantes
(`Collectsetup::PRINTER_PROBE_MODULES`, `applyPrinterProbeProfile()`), **indépendamment des adresses** : cochés
`INVENTORY`, `NETWORKDISCOVERY`, `NETWORKINVENTORY` ; décochés `InventoryComputerESX`, `DEPLOY`, `Collect`,
`WAKEONLAN`. L'inventaire de l'ordinateur reste coché : c'est lui qui fait exister la sonde dans GLPI (fiche
ordinateur, rattachement à l'entité par le TAG), et c'est par ce nom que le compte rendu la retrouve
(`Raccordement::findAgentByComputer()`). Le réglage passe par la mécanique des écrans de GLPI Inventory
(`setModuleForAgent()` : l'agent figure dans les exceptions d'un module exactement quand l'état voulu diffère de
l'activation globale) ; `apply()` s'en sert aussi, mais ne règle que les deux modules réseau — l'assistant raccorde
aussi des postes existants, qui peuvent faire autre chose que sonder des imprimantes.

#### La chaîne complète, depuis le PC, sans personne devant GLPI

`createFromInstaller()` s'arrêtait après `Collectsetup::apply()` : le raccordement restait `configured`, la
découverte n'était **jamais** lancée, et il fallait rouvrir l'assistant pour un clic. Deux gestes la complètent :

1. `createFromInstaller()` enchaîne sur `Collectsetup::trigger()` (relecture du raccordement d'abord : `apply()`
   vient d'y écrire les tâches créées). La tâche passe en « préparée » pour cette sonde, et le raccordement en
   `triggered` ; le retour porte `triggered => bool`.
2. `front/agentreport.php` répond **`RUN`** au PC, qui appelle alors `http://127.0.0.1:62354/now`
   (`Agentdeploy::getAgentWakeUrl()`) — **l'interface locale de l'agent, sur le poste où le script tourne**. C'est
   le même appel que le bouton « Force an Inventory », fait par le script. L'agent rappelle GLPI dans la seconde,
   reçoit la consigne et scanne. `WAKE_TRIES` × `WAKE_WAIT` secondes de patience : le service vient d'être
   installé, son interface met quelques secondes à répondre.

Le réveil local n'est jamais bloquant : s'il échoue, la consigne reste armée côté serveur et partira au prochain
appel de l'agent — c'est ce que le script affiche, au lieu de laisser croire que rien ne se passera. Le message
final de la fenêtre Windows suit (`$decouverte`) : « rien d'autre à faire sur ce PC » seulement si le réveil a
abouti. `RUN` et `SCANS …` s'excluent : le premier vaut avec GLPI Inventory, le second sans.

### Déploiement Agent — phase 3 : lieu, commentaire et contrat (`inc/raccordementdetail.class.php`)

- **Étape 3** (lecture : droit `deploiement` READ ; saisie : UPDATE, tout statut sauf abandonné) : pour chaque
  adresse, lieu, commentaire et contrat **en attente** (`raccordementips.locations_id`, `comment`, `contracts_id`,
  phase 3). Valeurs par défaut qui complètent les adresses sans valeur ; jusqu'à 64 adresses ligne à ligne,
  au-delà seulement celles qui ont une imprimante ou des valeurs. Remplacer la liste d'adresses garde les valeurs
  des adresses restantes.
  - **Lieu et contrat : les sélecteurs natifs de GLPI** (`Location::dropdown()`, `Contract::dropdown()`), et non
    plus un champ texte et un `<select>` maison. Le sélecteur des lieux porte son bouton « + » (formulaire de
    création habituel, droits de l'utilisateur) — sur la ligne des valeurs par défaut seulement, sinon il y aurait
    une fenêtre de création par adresse. Le champ texte acceptait un chemin « Siège > Bâtiment B » et créait les
    niveaux manquants : pratique, mais une faute de frappe créait un lieu jumeau, et ce n'était pas l'outil de GLPI.
  - **Même règle d'entité des deux côtés de l'écran** : le formulaire propose et `validate()` accepte ce que
    `getEntitiesRestrictCriteria($table, '', $entities_id, true)` rend — l'entité, plus les entités parentes pour
    les objets cochés « visible dans les sous-entités ». C'est exactement la règle qu'applique `Dropdown` côté
    AJAX. Les lieux étaient auparavant filtrés sur le seul `entities_id` : le sélecteur en proposait que la
    validation aurait refusés.
  - **Liste de contrats vide : on dit pourquoi** (`getContractHint()`). Aucun contrat visible depuis l'entité du
    client est presque toujours un rattachement à corriger, pas une panne : selon qu'il en existe ou non dans les
    entités de l'utilisateur, le message renvoie vers la création d'un contrat ou vers le déplacement /
    la case « visible dans les sous-entités » de ceux qui existent. Le compte se fait dans le périmètre de
    l'utilisateur, jamais au-delà.
  - Enregistrement tout ou rien (transaction). Une adresse déjà appliquée qu'on modifie repasse en attente.
- **Étape 5** (`apply_details`, UPDATE, statuts `triggered` et `closed`) : seulement aux adresses où la vérification
  a trouvé une imprimante dans l'entité (trouvée, sans niveaux, niveaux en attente) ; jamais à une adresse sans
  imprimante ni à une imprimante d'une autre entité (raison affichée). Une transaction par imprimante :
  1. `Printer::update()` du lieu et du commentaire : historique GLPI avec l'auteur, et le cœur verrouille lui-même
     les champs modifiés d'un actif dynamique (`CommonDBTM::manageLocks()`) ;
  2. verrou natif (`glpi_lockedfields` : `Printer`, imprimante, `locations_id` / `comment`) ajouté s'il manque, par
     exemple quand la valeur était déjà la bonne ;
  3. rattachement au contrat (`Contract_Item`, sans doublon). `Contract_Item::add()` ne contrôle ni l'entité ni le
     nombre maximal d'éléments (seul `can()` le fait) : l'entité est garantie par la liste des contrats,
     `max_links_allowed` est vérifié ;
  4. adresse marquée appliquée (`applied_items_id`, `date_applied`).

  Un échec annule tout pour cette imprimante (message sans détail technique, détail dans le journal PHP).
- **Vérifié sur le GLPI de test** (échanges simulés) : sans verrou, l'inventaire réseau d'une imprimante remplace son
  lieu par le lieu SNMP (sysLocation), et aussi son contact ; il ne touche pas au commentaire (aucune correspondance
  dans le cœur, hors règle métier) ; la découverte d'une imprimante déjà connue ne change ni l'un ni l'autre. Avec
  le verrou, l'inventaire garde le lieu déclaré. Au premier import, rien n'empêche la découverte de créer et
  d'attacher le lieu SNMP : il est remplacé à l'étape 5.
- **Réglage « Lieu » de la configuration d'inventaire** : lu nulle part par le cœur de GLPI 11.0.8, il n'empêche rien.

### Déploiement Agent — phase 4 : sonde responsable sur la fiche imprimante (`inc/printeragent.class.php`)

La carte native « Informations d'inventaire » d'une imprimante inventoriée en SNMP n'indique aucun agent : le cœur ne
garde le lien agent ↔ actif que pour les ordinateurs (`MainAsset::rulepassed`). Le bloc du plugin (module actif, droit
`deploiement` READ, imprimante visible) n'affiche que ce qui manque :
- la ou les sondes : acteurs des jobs `networkinventory` puis `networkdiscovery` (agents, ou agent du poste désigné)
  dont une cible est une plage IP contenant une adresse IPv4 de l'imprimante, dans son entité ou une entité parente,
  ou l'imprimante elle-même ; tâche et plage indiquées. À défaut, la sonde de son dernier inventaire réseau.
  **1.0.4** : sondes trouvées par preuves (cibles directes, plages qui contiennent l'adresse, adresses des
  raccordements lues par l'index de l'élément, dernier inventaire réseau ; jamais de `LIKE`), une plage d'une autre
  entité n'étant montrée que si la sonde a vu l'imprimante par ailleurs (les adresses privées se répètent d'un client
  à l'autre). Pour chacune : la relation de son entité (`Entityscope::relation()`, libellé et conséquence en bulle),
  « Relevée hors de son entité par la sonde … » (cible directe, bouton « Gérer »), ou « Vue par la sonde …, pas
  relevée » avec la raison, « Déplacer la sonde… » (`Probemove::getMoveUrl()`) puis « Relever quand même… »
  (`Directtarget::getUrl()`). Sans sonde : « Aucune sonde ne la relève. » et la vraie raison. Un job de découverte
  n'est jamais dit « hors de portée ». Noms des tâches, plages et sondes masqués hors des droits de l'utilisateur ;
- pour chaque sonde : nom (lien vers la fiche native si l'utilisateur a le droit Agent), version, dernier contact
  (« Muette » au-delà de `silent_days`) ;
- la date du dernier inventaire réseau réussi de l'imprimante, lue comme le contrôle de la remontée (journal d'import,
  journaux des tâches GLPI Inventory), avec la mention d'une découverte plus récente, qui fait avancer la date de la
  carte native sans relire les niveaux.

Emplacement : hook `AUTOINVENTORY_INFORMATION` (Printer), dans la carte native, quand l'utilisateur la voit (droit
Inventaire en lecture, imprimante dynamique) ; sinon hook `POST_ITEM_FORM`, sous le formulaire : le profil Technicien
n'a pas le droit Inventaire par défaut. Aucun champ de saisie, le bloc étant rendu dans le formulaire de l'imprimante.

### Compatibilité des versions de GLPI Agent avec les installeurs (`inc/agentcompat.class.php`, `inc/agentversion.class.php`)

Les installeurs Windows, Linux et macOS et les scripts posés sur les sondes s'appuient sur des points précis de
l'agent. Une version qui en change un ne casse rien ici : elle échoue sur le poste du client. Le contrôle le dit
**avant de servir la version**, sans jamais toucher aux scripts d'installation (seule la version servie est retenue
ou non).

**Ce qui est comparé** (`Agentcompat::check()`, API GitHub, proxy de GLPI, codes HTTP rendus et jamais levés) :
- les quatre fichiers servis (`getAssets()` : MSI, installeur Linux, paquets macOS arm64 et x86_64), publiés sous le
  nom attendu avec leur empreinte SHA-256 — absent : **rouge**, la version ne peut pas être servie ;
- la version dans winget (`microsoft/winget-pkgs`, `manifests/g/GLPI-Project/GLPI-Agent/<version>`) — absente :
  **bleu**, seule la mise à jour automatique Windows attend ;
- les fichiers sources de chaque point, entre la dernière version **validée** et la version visée
  (`/compare/<basse>...<haute>`) : propriétés du MSI (`contrib/windows/packaging/MSI_main-v2.wxs.tt`,
  `Variables-v2.wxi.tt`, `MSI_strings.wxl.tt`, `CustomActionDllBuildJob.pm`, `contrib/windows/glpi-agent-packaging.pl`),
  installeur Linux et service (`contrib/unix/installer/`, `glpi-agent-linux-installer.pl`, `make-linux-installer.sh`,
  `glpi-agent.service`), paquet macOS (`contrib/macosx/`), interface locale (`lib/GLPI/Agent/HTTP/Server.pm`,
  `Server/Plugin.pm`), ToolBox (`Server/ToolBox*`, `etc/toolbox-plugin.cfg`), configuration (`Config.pm`,
  `etc/agent.cfg`), sortie de `--version` (`bin/glpi-agent`) ; en **à surveiller** seulement, parce qu'ils se jugent
  sur le terrain : la communication avec GLPI (`lib/GLPI/Agent.pm`, `HTTP/Client*`, `HTTP/Session.pm`,
  `HTTP/Protocol/`, `Protocol/`, `Target*`, `Daemon*` — contact, tâches reçues, relevés remis, service qui planifie
  les contacts) et le relevé SNMP (`Task/NetDiscovery*`, `Task/NetInventory*`, `SNMP/`, `Tools/Hardware*`,
  `Tools/SNMP*`). Les fichiers `*/Version.pm` (numéro de version, changé à chaque release) ne comptent jamais. Un
  rapport gardé auquel manque un point ajouté depuis est refait.

**Verdict par point** : inchangé (vert) ; dépendances seules (vert : `isDependencyOnlyPatch()`, différence limitée à
des lignes `: ${XXX_VERSION:=…}` ou `XXX_SHA256=…` d'un script de construction — OpenSSL de la 1.21) ; à surveiller
(bleu) ; modifié (orange, avec la liste des fichiers et le lien vers la différence) ; non vérifiable (orange : GitHub
injoignable, ou 300 fichiers et plus, limite de l'API de comparaison) ; absent (rouge). Verdict global : rouge si un
point est absent, orange si un point est modifié ou non vérifiable, vert sinon. Rapports gardés un jour dans
`glpi_configs` (contexte `plugin:printgestion`, clé `agent_compat_reports`, six versions au plus, le dernier fait
toujours gardé).

**Version validée** (`agent_validated_versions`, même contexte) : `DEFAULT_VERSION` du plugin (installeurs éprouvés),
puis toute version qu'une sonde a installée avant de réussir un relevé (ci-dessous). La comparaison part de la plus
récente version validée qui ne dépasse pas la version visée (retour arrière : la plus proche au-dessus).

**Quand il joue** :
- **Enregistrer** une autre version dans « Version des agents » (`front/agentdeploy.php`, `Agentcompat::gate()`) :
  une version validée passe sans contrôle ; sinon contrôle frais — vert : servie, le message dit le résultat ; orange :
  **rien n'est enregistré**, la carte propose « Servir GLPI Agent X quand même » (bouton à part,
  `serveAnyway()`, journalisé en avertissement avec l'utilisateur) ; rouge : rien n'est enregistré, pas de bouton.
- Bouton « Vérifier la compatibilité de GLPI Agent X » de la carte (contrôle refait).
- « Vérifier sur GitHub maintenant » et la tâche hebdomadaire `PrintgestionCheckAgentVersion` : la dernière version,
  si elle est plus récente que la version servie et pas validée (`checkLatest()`), journal et rapport.

La carte « Compatibilité de GLPI Agent avec les installeurs » (page « Installeur », administrateur) et la ligne
« Versions de GLPI Agent : compatibilité et sondes mises à jour » de la carte « Santé de la configuration » ne
joignent jamais GitHub : elles lisent les rapports gardés.

**Sur le terrain** (`Agentversion`, table `glpi_plugin_printgestion_agentversions`) : une ligne par sonde, mise à
jour à chaque calcul de la vue des sondes (`Agentview::rebuild()`, toutes les heures avec `PrintgestionCheckAlerts`,
et à l'ouverture des pages « Sondes » et « Collecte » si la vue est périmée). Première vue : point de départ. Version
changée : version d'avant, date, dernier relevé réussi à cet instant. Relevé réussi plus récent ensuite : confirmé, et
la version est **validée**. Délai dépassé sans relevé (deux passages attendus — fréquence de l'entité ou intervalle
de contact, le plus long —, un jour au moins), alors que la sonde relevait avant : avertissement au journal (une fois
par changement), ligne rouge dans la carte de santé, « Aucun relevé depuis » dans la carte. Une sonde jamais relevée
avant sa mise à jour n'a rien à comparer : ni confirmée par défaut ni signalée. Les alertes natives des sondes
(`Agentalert`, notifiées par mail) jouent à côté ; ce suivi ajoute la cause probable, plus tôt. Ligne effacée avec
l'agent (`Cleanup::forAgent()`).

**Contrôle des éléments de GLPI Inventory** (`Dependencies::check()`) : GLPI ne rend les classes d'un plugin
chargeables que s'il l'a chargé au démarrage de la requête (`Plugin::isPluginLoaded()`), alors que pendant
l'initialisation `Plugin::isPluginActive()` lit la base. Une page partie juste avant l'activation voyait donc GLPI
Inventory actif sans ses classes, et les annonçait disparues (fausse alerte rouge du 06/10/2026, 1.6.12). Désormais :
actif mais pas chargé → ses tables seules, et `afterNeighbourChange()` remet le contrôle à la page suivante, cinq
fois au plus (`MAX_DEFERRALS`) ; au-delà, GLPI ne le charge vraiment pas et ses classes sont signalées manquantes.

### Déploiement Agent — phase 5 : conformité, mise à jour automatique, sondes muettes (`inc/agentsetting.class.php`, `inc/agentalert.class.php`, `inc/notificationtargetagentalert.class.php`)

> **1.0.3** : la mise à jour mensuelle décrite ci-dessous (winget, `cron.monthly`, launchd mensuel, paquets de
> consigne) est remplacée par le script de sonde que pilote GLPI — voir « 1.0.3 : script de sonde, état des
> imprimantes, consommables complétés ». Elle reste en place sur les sondes « Ancien mécanisme » tant que le script
> n'y est pas posé ; la description est gardée pour elles.

**Dernière version connue** : vérifiée chaque semaine sur GitHub (`releases/latest`, ni brouillon ni préversion ;
tâche `PrintgestionCheckAgentVersion`, bouton « Vérifier sur GitHub maintenant » de la page « Installeur GLPI Agent »)
ou saisie à la main, qui prime sur GitHub tant qu'elle n'est pas effacée ; à défaut, version de l'installeur servi.
Champs `agent_latest_version`, `agent_latest_source` (`github` | `manual`), `agent_latest_checked`.

**Conformité** (`Agentsetting::getCompliance()`) : version installée (texte simple ou versions par module de
`glpi_agents.version`) comparée à la version cible de la sonde si elle est épinglée, sinon à la dernière version
connue : « À jour », « À mettre à jour (X) », « Épinglée sur X », « Version cible X non atteinte ». Même règle dans
« Contrôle de la remontée » et l'onglet de l'entité (`Collect::getAgentVersionStatus()`), qui gardent « Trop
ancienne » avant 1.15.

**Une page, trois cartes** (« Installeur GLPI Agent ») : l'installeur (état et boutons de récupération), les
paramètres transmis à l'installation, les prérequis. La carte « Prochains paquets, version de référence et repérage
des sondes » a été dissoute le 21/09/2026 : c'était un tiroir de quatre contenus sans rien en commun. La dernière
version publiée et le bouton « Vérifier sur GitHub » ont rejoint la version des agents (même question), « Imposer la
mise à jour automatique » a rejoint les paramètres des paquets (c'en est un), la saisie de secours de la dernière
version **n'apparaît que si GitHub n'a pas répondu** (affichée en permanence, elle invitait à remplir pour rien — et
une version saisie à la main prend le pas sur GitHub, en silence), et le statut GLPI des PC sondes est parti sur la
page « Sondes », à côté du bouton qui le pose. Un seul formulaire, un seul « Enregistrer »
(`Agentdeploy::saveSettings()` enchaîne sur `Agentsetting::saveDefaults()`).

**Une seule version, choisie dans une liste** (`Agentsetting::getTargetVersion()`, `getPublishedVersions()`,
`versionField()`). Il y en avait trois : une par sonde, une « cible du parc » (`agent_update_target`) et une
« servie » (`agent_version`). Elles disaient la même chose à des moments différents, et rien ne garantissait qu'elles
la disent pareil — un parc qui vise une version que le serveur ne distribue pas ne se met jamais à jour. Il ne reste
que **« Version des agents »** (`agent_version`) : le fichier distribué aux nouvelles sondes **et** ce vers quoi les
sondes déjà installées convergent. Jamais vide : faute de réglage, la version de référence du plugin (l'ancien
libellé « Version épinglée (vide : dernière vérifiée) » était faux sur ce point). `agent_update_target` reste dans le
schéma, plus personne ne l'écrit ni ne la lit.
Conséquence sur le badge : « À jour » veut désormais dire « dans la version du parc », et une sonde plus récente que
ce que le serveur distribue est signalée à part (`ahead`) plutôt que comptée à jour — après un retour arrière, le
parc n'est pas où on le croit.
Elle se choisit dans la liste des releases publiées sur GitHub, plus dans un champ libre : une faute de frappe y
passait inaperçue, et le serveur cherchait alors un fichier qui n'existe pas.
La liste **ne vient pas des fichiers téléchargés** : le cache n'en garde qu'un seul (récupérer une version efface la
précédente), elle n'aurait eu qu'une ligne. Elle vient de l'API GitHub (30 dernières releases, ni brouillons ni
préversions, 10 gardées), mémorisée un jour dans `glpi_configs` (contexte `plugin:printgestion`) — **une tentative par
jour, succès ou échec** : sans cette borne, un serveur sans accès à GitHub attendrait dix secondes de connexion à
chaque affichage de la page. Le bouton « Vérifier sur GitHub maintenant » force la lecture.
Deux garde-fous : une valeur déjà réglée mais absente de la liste reste proposée et sélectionnée (un menu qui perd en
silence un épinglage ferait basculer tout un parc sans le dire) ; et si aucune liste n'a jamais pu être récupérée, le
**champ libre revient**, avec la raison — un menu vide empêcherait de changer de version. Les deux enregistrements
revérifient le format, un menu se forge aussi facilement qu'un champ.

**Plus aucun réglage par sonde.** Il en restait deux, tous deux supprimés le 20/09/2026 :

- « Mise à jour automatique » : une case qui ne s'appliquait qu'en lançant un fichier ailleurs, donc une case qui
  finit par mentir — elle affichait « oui » pour des PC où personne n'avait rien posé. Devenue **trois actions**
  (`Agentsetting::ACTION_POSER|ACTION_RETIRER|ACTION_MAINTENANT`), portées par l'URL du bouton (`&maj=1|0|now`).
- « Version cible » par sonde : elle faisait doublon avec la version cible du parc (page « Installeur GLPI Agent »),
  et se répétait sur chaque fiche. Une version qui casse quelque chose casse partout : on épingle pour tout le parc.
  `Agentsetting::getTargetVersion()` est désormais la seule source, pour le badge de conformité **comme** pour ce que
  la tâche installera.

La table `glpi_plugin_printgestion_agentsettings` n'est donc plus ni lue ni écrite (colonnes `auto_update` et
`target_version` laissées dans le schéma) ; `getSettingsFor()` garde sa forme pour ses lecteurs (conformité, alertes,
écrans) et rend la version cible du parc. La page « Sondes » n'a plus qu'une action en POST : marquer le PC sonde. Onglets de la fiche Agent native (droit Déploiement en lecture, agent
visible ; `Agentsetting::getTabNameForItem()`, onglets 1 à 3) : « Sonde Print Gestion » (conformité, réglages,
imprimantes collectées, rien de ce que la fiche native affiche déjà ; `showForAgent($agent, false)`), « Erreurs de la
sonde » (`Probeevent::showForAgent()`, nombre d'erreurs ouvertes) et « Commandes à distance »
(`Probecommand::showForAgent()`, nombre `countWaiting()` : en attente ou parties) ; les nombres seulement si GLPI
affiche les nombres sur les onglets (`glpishow_count_on_tabs`). Quatrième onglet (1.0.5) : « Imprimantes collectées »
(`showCoverage()`). Même contenu, dans le menu de la page d'une sonde du module (`front/sondes.php?id=`), pour les
profils sans droit Agent. Enregistrement : droit
Déploiement en modification, sonde dans les entités de l'utilisateur.

**Qui décide de la mise à jour automatique** (règle du OU, décidée le 20/09/2026) : le réglage
« Mise à jour automatique des sondes » (page « Installeur GLPI Agent ») se règle par **deux boutons radio**, et
non par une case : une case seule laisse deviner l'autre branche, et son aide renvoyait à « la case » d'une fenêtre
que le lecteur n'a pas sous les yeux — elle s'ouvrira plus tard, sur le PC du client. « **Toujours posée** » : le
fichier d'installation pose la tâche sans rien demander, et la fenêtre l'annonce. « **Laissée au technicien** » : la
case apparaît dans la fenêtre d'installation, décochée, et il peut l'ajouter sur place. La tâche est donc
posée dès que l'un des deux la veut, jamais contre l'avis des deux. Deux avis pour une même décision finissent
toujours par se contredire, et personne ne saurait lequel a gagné ; ici il n'y a qu'un seul point de décision à la
fois. Le bloc qui pose la tâche est écrit dans le fichier **dans les deux cas** : c'est la réponse qui décide, pas la
présence du bloc.

**Ce que le PC déclare avoir fait** (`inc/agentreport.class.php`, `front/agentreport.php`) : en dernier geste,
l'installation dit à GLPI si la tâche a été posée — clé à part, une seule fois (elle ferme le fichier), nom du PC, un oui/non. Sans cela,
l'écran d'une sonde affichait un **souhait** comme s'il était l'état du PC (case cochée par défaut, PC sans tâche).
Le compte rendu est rapproché par le **nom du PC** : au moment de l'installation l'agent n'existe pas encore dans
GLPI, il n'y a aucun identifiant à transmettre. La fiche de la sonde affiche la phrase, et **signale l'écart** avec le
réglage souhaité (orange, avec ce qu'il faut faire). Ce compte rendu dit ce qui a été fait ce jour-là, jamais ce que
quelqu'un a changé depuis : le texte le formule ainsi. La ligne de rangement est créée à la fabrication du fichier,
pendant qu'une session existe — le PC, sans session, n'emprunte que l'écriture directe. Un échec du compte rendu
n'interrompt rien et ne s'affiche pas : la fiche dira « GLPI ne sait pas », ce qui sera vrai.

**Mise à jour réelle, posée sur le PC** : le plugin ne pousse rien (jamais la tâche Deploy de GLPI Inventory, ni
jeton, ni API). Le fichier d'installation copie `glpi-agent-update.cmd` dans
`%ProgramData%\PrintGestion` et pose la tâche planifiée « GLPI Agent - mise a jour (Print Gestion) » : le 1er du mois
à 3 h, compte SYSTEM. GLPI ne sait pas si cette étape a été faite : une sonde qui ne se met pas à jour apparaît
« À mettre à jour » dans la page « Sondes » dès qu'une version plus récente est visée. Le script
ne fait rien si l'agent n'est pas en attente (`http://127.0.0.1:62354/status`), cherche `winget.exe` dans
`%ProgramFiles%\WindowsApps\Microsoft.DesktopAppInstaller_*` (absent du PATH de SYSTEM) et lance
`winget upgrade --id GLPI-Project.GLPI-Agent` ou, version épinglée, `winget install --version X --force`, toujours avec
`--custom "ADDLOCAL=feat_AGENT,feat_NETINV"` pour garder l'inventaire réseau. **La version installée est comparée
à la version visée avant d'agir** (`winget list` + `findstr`, espaces autour du numéro pour que « 1.19 » ne
reconnaisse pas « 1.19.1 ») : sans ce contrôle, `--force` réinstallait l'agent tous les mois — service arrêté et
relancé au passage — alors qu'il était déjà à jour. Le script Linux comparait déjà. Journal
`%ProgramData%\PrintGestion\glpi-agent-update.log`. Après l'installation, la tâche ne se pose et ne se retire qu'en
lançant sur le PC un **fichier de consigne** (`front/sonde.consigne.php?...&maj=1|0`, droit Déploiement en lecture),
fabriqué par les deux boutons de la fiche de la sonde. `maj` est obligatoire : sans intention explicite, la page
refuse — poser une tâche planifiée par défaut serait agir sans qu'on l'ait demandé.
Trois boutons, trois fichiers : **Poser** (`maj=1`) et **Retirer** (`maj=0`) n'agissent que sur la tâche, qui fera
la mise à jour le 1er du mois ; **Mettre à jour maintenant** (`maj=now`) fait l'inverse — il lance le script de mise
à jour une seule fois, tout de suite, et **ne touche pas** à la tâche. Mettre à jour maintenant et automatiser sont
deux décisions distinctes. Ce troisième fichier affiche le journal à la fin : le script ne fait rien quand l'agent
travaille, et il faut pouvoir lire pourquoi.
Tout cela reste un fichier à lancer **sur le PC** : sans la tâche Deploy de GLPI Inventory ni jeton, tous deux exclus,
GLPI n'a aucun moyen d'agir sur un poste au contact de l'agent. Limites : winget sous SYSTEM n'est pas
pris en charge officiellement par Microsoft (à vérifier au pilote) ; l'installeur Windows peut refuser une
rétrogradation (journal) : désinstaller, puis réinstaller avec le paquet de l'entité.

**PC sonde** : statut GLPI choisi sur la page « Installeur GLPI Agent » (`agent_probe_states_id`), donné à
l'ordinateur de la sonde par « Marquer ce PC comme sonde » (page « Sondes », droit Déploiement en modification) :
modification ordinaire, que GLPI verrouille contre les inventaires suivants comme une saisie à la main. La page
« Sondes » signale les PC non marqués.

**Sondes et alertes** (`Agentalert`) :
- sonde : agent qui gère l'inventaire réseau (`use_module_network_inventory`) ou qui collecte au moins une
  imprimante ; les agents des postes de travail ne sont jamais signalés ;
- imprimantes collectées (`Agentsetting::getCoverage()`) : cibles des jobs GLPI Inventory de la sonde (plage IP
  contenant une adresse de l'imprimante, qui est dans l'entité de la plage ou une sous-entité ; ou imprimante
  ciblée), plus celles dont elle a fait le dernier inventaire réseau ;
- `agent_silent` : sonde sans contact depuis `silent_days` jours. `printer_silent` : imprimante collectée par une
  sonde qui contacte GLPI, et « Muette », « Sans niveau lisible » ou « Jamais inventoriée en SNMP » (connue depuis plus
  de `silent_days` jours) au sens du contrôle de la remontée (`Collect::getState()`). Date de référence : dernier
  inventaire réseau des journaux, jamais `last_inventory_update`, qu'une découverte fait avancer. Les lignes de
  niveaux ne changent de date que si leur valeur change et ne prouvent donc pas une lecture récente ; un inventaire
  réseau reçu sans bloc consommables laisse les anciennes valeurs (limite, à mesurer au pilote) ;
- **dépendance notée (correction 3), à traiter avec le moteur d'alertes** : l'alerte « imprimante qui ne remonte plus
  de niveaux » devra reposer sur les relevés toner (`glpi_plugin_printgestion_toner_readings`) plutôt que sur les
  journaux d'inventaire réseau. Pas possible en l'état : `Tonerreading::snapshotAllPrinters()` écarte un niveau
  inchangé (gardé, `is_suspect = 1`, seulement si l'imprimante a imprimé au moins `FROZEN_PERCENT_STEPS` × rendement /
  100 pages), et `reading_date` est le jour du passage de la tâche, copie des valeurs courantes de GLPI, pas la date
  d'une lecture SNMP : garder tous les points donnerait des « relevés » quotidiens à une imprimante muette depuis des
  semaines. À faire ensemble, dans le chantier du moteur d'alertes (après les données du site pilote) : un point par
  lecture réelle (nouvel inventaire réseau depuis le point précédent : journal des tâches ou `glpi_printerlogs`),
  niveau inchangé gardé et marqué, suspect seulement quand il est figé alors que les pages avancent ; puis l'alerte
  bascule sur ces points. Rien n'est changé à ce stade ;
- tâche quotidienne `PrintgestionSilentProbes` : une alerte ouverte par épisode (index unique sur `type`,
  `agents_id`, `printers_id`, `open_lock`, colonne générée à 1 tant que `date_end` est vide), motif ou sonde mis à
  jour sans nouvelle notification, fermée au retour, jamais supprimée. Tant que toutes les sondes d'une imprimante
  sont muettes, son alerte n'est ni ouverte ni fermée : l'alerte de sonde suffit, et le retour de la sonde ne
  renotifie pas une imprimante toujours muette ;
- délai : `silent_days` (Configuration > Print Gestion), pas le délai natif « Agent cleanup », partagé avec des
  actions destructrices : l'action native par défaut supprime l'agent (donc l'acteur de ses tâches GLPI Inventory),
  et le cœur la réenregistre quand aucune action n'est choisie.

**Notifications** : hook `STALE_AGENT_CONFIG` → Configuration > Inventaire > « Agent cleanup », « Print Gestion :
notifications des sondes » (sondes sans contact ; imprimantes qui ne remontent plus), enregistrés par le cœur dans la
configuration `inventory` (`_printgestion_notify_silent_agents`, `_printgestion_notify_silent_printers`). La tâche
native `Cleanoldagents` appelle aussi l'action du plugin pour chaque agent au-delà du délai natif : elle ouvre et
notifie son alerte s'il est une sonde muette. Événements de `NotificationTargetAgentalert` : `agent_silent` (une
notification par sonde) et `printer_silent` (une par entité, avec la liste) ; gabarits éditables, notifications
créées **inactives**, destinataire par défaut l'administrateur GLPI, jamais l'administrateur de l'entité, qui peut
être le client. Une alerte non notifiée (réglage ou notifications désactivés) l'est au premier passage qui le permet.

**Avertissement « Nettoyer les agents »** (correction 5) : le même bloc affiche, en pleine largeur sous la ligne native du
délai et de l'action (déplacé par script ; sans JavaScript, dans la cellule du plugin), ce que détruit l'action native
`STALE_AGENT_ACTION_CLEAN` (« Nettoyer les agents », action par défaut) : l'agent est supprimé de GLPI avec son historique
(`Agent::$dohistory`, historique purgé avec l'objet) ; au contact suivant, le PC revient comme un nouvel agent, hors des
tâches GLPI Inventory de ses raccordements (acteur désigné par identifiant) et sans ses réglages Print Gestion ; avec un
délai court, des sondes saines éteintes pendant des congés sont effacées. Alerte rouge quand le réglage enregistré
combine cette action et un délai non nul, mise à jour à l'écran quand l'administrateur change le délai ou l'action avant
d'enregistrer. Aucun champ ajouté au formulaire natif.

**Tableau de bord** : hook `DASHBOARD_CARDS`, groupe « Print Gestion — Sondes » : sondes sans contact, sondes sans
contact par entité, sondes à mettre à jour, imprimantes qui ne remontent plus (alertes ouvertes dont la sonde
contacte GLPI). Droits vérifiés par chaque fournisseur, GLPI gardant la liste des cartes en cache ; couverture des
sondes gardée 10 minutes en cache. Page « Sondes » du module : mêmes compteurs, sondes sans contact groupées par
entité, tableau des sondes (PC hôte et marquage, version, conformité, dernier contact, réglage, imprimantes).

### Déploiement Agent — phase 6 : Linux et macOS (`inc/agentdeploy.class.php`, `inc/agentsetting.class.php`)

Même principe que Windows : fichiers officiels servis par le serveur GLPI et vérifiés, réglages déjà remplis, aucun
identifiant ni secret hors l'authentification des agents quand GLPI en exige une (voir phase 1), aucune interface maison. Téléchargement : `front/agentdeploy.download.php?os=linux|macos`
(droit `deploiement` READ, accès à l'entité, tracé dans l'historique de l'entité).

**Linux** (`buildLinuxPackage()`, archive `GLPI-Agent-<version>-linux-<TAG>.tar.gz` produite par `PharData`, un
seul dossier) : installeur Perl officiel, `installer-glpi-agent.sh` (LF, exécutable, à lancer avec `sudo sh`),
`commande.txt`, `LISEZMOI.txt`. Le script refuse de tourner hors root, pose
`/etc/glpi-agent/conf.d/90-printgestion.cfg` (`snmp-retries = 2`, option absente de l'installeur), puis lance
`perl glpi-agent-<version>-linux-installer.pl --install --type=network --server="…" --tag="…" --httpd-trust="…"
--runnow`. Vérifié dans le code de l'installeur 1.19 : `--type=network` ajoute les tâches de découverte et
d'inventaire réseau ; avec `--server` il ne pose aucune question (son mode interactif ne sert que sans serveur, il ne
peut pas être prérempli) ; il écrit `00-install.cfg` dans `conf.d`, que nos réglages complètent. Distributions de
l'installeur : Debian, Ubuntu, Red Hat, CentOS, Fedora, openSUSE, AlmaLinux, Rocky, Oracle.

**Mise à jour Linux** : si « Nouveaux paquets Windows et Linux : poser la mise à jour automatique » est coché, le
script pose `/etc/cron.monthly/glpi-agent-printgestion` (curl nécessaire, sinon message et rien de posé). La tâche
ne fait rien si l'agent n'est pas en attente (`/status`), lit la release sur l'API GitHub (dernière ou version
cible), en extrait avec `JSON::PP` (cœur de Perl) l'adresse et l'empreinte SHA-256 de l'installeur Linux, s'arrête
si la version installée (`glpi-agent --version`) est déjà celle-là, n'accepte qu'une adresse
`https://github.com/glpi-project/glpi-agent/releases/download/`, vérifie l'empreinte (`sha256sum -c`) puis relance
l'installeur **sans option de configuration** : vérifié dans son code, il garde alors `00-install.cfg` et le reste de
`conf.d` (`--force` en plus pour une version cible, qui autorise la rétrogradation). Journal
`/var/log/glpi-agent-printgestion-update.log`. Écart à la spécification, qui prévoyait l'`--upgrade` de l'AppImage :
l'AppImage exige FUSE (absent par défaut des distributions récentes) et coexisterait avec l'installation faite par
l'installeur Perl ; la même voie officielle sert donc à installer et à mettre à jour. Consigne Linux d'une sonde
(`front/sonde.consigne.php?os=linux`) : script sh seul qui pose, change ou retire la tâche cron.

**macOS** (`buildMacosPackage()`, ZIP `GLPI-Agent-<version>-macos-<TAG>.zip`) : les deux paquets officiels (Apple
Silicon et Intel, stockés sans recompression), `local.cfg`, `LISEZMOI.txt` ; pas de fichier `.command`. Vérifié sur
le paquet 1.19 : signé « Developer ID Installer: Teclib » et notarisé (accepté par Gatekeeper, macOS 26), réservé à
son architecture (`hostArchitectures`), macOS 11 minimum ; son `agent.cfg` règle `tasks = inventory` et
`httpd-trust = 127.0.0.1` puis inclut `conf.d` ; son script d'installation démarre le service. `local.cfg` donne
donc `server`, `tag`, `tasks = inventory,netdiscovery,netinventory`, `httpd-trust`, `snmp-retries = 2` et le
journal de l'agent (`logger = file`, `logfile = /var/log/glpi-agent.log`, `logfile-maxsize = 4`). Procédure
affichée dans l'onglet et la note : installer le bon paquet, puis dans Terminal
`sudo cp ~/Downloads/<dossier>/local.cfg /Applications/GLPI-Agent/etc/conf.d/local.cfg`,
`sudo launchctl bootout system /Library/LaunchDaemons/com.teclib.glpi-agent.plist` et
`sudo launchctl bootstrap system …` (macOS 13 et plus ; `unload`/`load` avant). Mise à jour : dans ce recours ZIP,
réinstaller le paquet (`local.cfg` gardé) ; le fichier unique, lui, pose le service launchd mensuel
(`Agentsetting::buildMacosScheduleLines()`).

**Onglet de la fiche Agent / page « Sondes »** : consigne proposée selon le système du PC sonde lu dans son
inventaire (`Agentsetting::getHostPlatform()` : Windows, macOS, sinon Linux) ; les deux consignes Windows et Linux
si le système est inconnu ; pour macOS, pas de consigne : relancer le fichier d'installation de l'entité pose ou retire le service.

### Fréquence des relevés d'imprimantes par entité (`inc/collectfrequency.class.php`)

**Pourquoi côté serveur** (vérifié dans le code de GLPI 11.0.8, GLPI Inventory 1.6.10 et GLPI Agent 1.19) : un agent
installé en service (Windows `EXECMODE=1`, démon Linux et macOS) prend son intervalle dans la réponse CONTACT du
serveur (`expiration`, la « fréquence d'inventaire » globale de GLPI, en heures) ; le cœur n'offre aucun point
d'extension pour la changer agent par agent (le hook `PROLOG_RESPONSE` ne touche que la réponse PROLOG, que l'agent
n'utilise pour son planning qu'avec un serveur non GLPI). `TASK_FREQUENCY`, `TASK_HOURLY_MODIFIER` et
`TASK_DAILY_MODIFIER` du MSI ne règlent que la tâche planifiée du mode tâche Windows (`EXECMODE=2`), qui ôterait
l'interface locale de l'agent (geste « Force an Inventory » de l'assistant, contrôle « agent en attente » avant mise à
jour) ; l'installeur Linux ne connaît que `--cron` (horaire) et aucune clé de `conf.d` ou de `local.cfg` ne règle
l'intervalle (`delaytime` ne vaut que pour le premier contact).

**Réglage** : onglet « Déploiement Agent » de l'entité, carte « 4. Fréquence des relevés », après le raccordement
(administrateur du plugin ; droits Déploiement et configuration en modification, `front/collectfrequency.php` ;
explications et tâches sous le chevron « Comment la fréquence s'applique ») : « Toutes les N heures » (1 à 23), « Tous
les N jours » (1 à 365, défaut 1) ou « Comme l'entité parente ». Sans réglage propre, l'entité hérite de l'entité
parente la plus proche qui en a un, sinon quotidienne. Chaque changement est tracé dans l'historique de l'entité et
dans le journal des raccordements dont la fréquence effective change ; l'étape 3 de l'assistant journalise la
fréquence retenue ; la note d'une page des trois paquets la rappelle.

**Application** : aux tâches GLPI Inventory de découverte et d'inventaire réseau enregistrées par les raccordements
(tous statuts). Vérifié dans GLPI Inventory : un job n'est préparé que si la date de début de sa tâche est vide ou
passée, et un job demandé avant cette date, ou pour une tâche désactivée, est annulé à la remise à l'agent. La tâche
automatique `PrintgestionCollectSchedule` (toutes les 15 minutes, et à chaque enregistrement) pose donc
`datetime_start` = fin du dernier relevé terminé (journal des jobs `FINISHED` ou `IN_ERROR`) + fréquence − un demi-intervalle de contact de la sonde — due entre deux passages : avec « + fréquence » seul, « tous les jours » donnait un relevé tous les deux jours ; avec un contact entier retranché (septembre 2026), une cadence de deux jours donnait un relevé par jour —, ou l'efface
quand le relevé est dû — sauf si le dernier relevé est introuvable (journaux purgés par `cleantaskjob` au bout de
`delete_task` jours) et qu'une date future est déjà posée : elle est gardée. `getPreparationStatus()` donne, pour la
carte de santé, la dernière préparation de jobs de chaque tâche gérée (journaux `TASK_PREPARED`) : en retard au-delà de
max(cadence, contact) + contact + 2 h ; jamais préparée, en retard seulement si `taskscheduler` ne tourne pas ; jamais en
retard si la date de début est future ou si la cadence dépasse la conservation des journaux. Elle ne touche ni une tâche dont un relevé est en cours (jobs transmis à la sonde), ni une
tâche avec une date de fin (plage réglée à la main). Écriture directe dans la table de GLPI Inventory : il refuse toute
modification d'une tâche active et annule ses jobs préparés quand on la désactive. L'assistant efface la date avant de
lancer la découverte puis le relevé des niveaux (lancement immédiat). Limites : jamais plus souvent que la fréquence
d'inventaire globale de GLPI, puisque la sonde ne reçoit ses jobs qu'à son contact (avertissement sur l'onglet quand la
fréquence de l'entité est plus courte) ; la fréquence ne porte que sur les relevés d'imprimantes, pas sur l'inventaire
du PC sonde. Sans la tâche automatique, les tâches restent sans date : relevé à chaque contact, jamais moins souvent.

**Seuil « muette »** d'une imprimante : `max(silent_days, jours de la fréquence de son entité + 1)` (contrôle de la
remontée, alertes d'imprimantes, bloc de la fiche imprimante, onglet de la sonde). Une sonde reste muette au-delà de
`silent_days` : elle contacte GLPI à la fréquence globale quelle que soit l'entité.

### Contrôle de la remontée (`inc/collect.class.php` — aujourd'hui l'onglet « Imprimantes collectées »)

Ce que l'inventaire GLPI reçoit **réellement** des imprimantes, avant tout calcul d'alerte. Page en lecture
seule sur les tables natives ; périmètre : entités de l'utilisateur (module Collecte SNMP / Déploiement Agent, droit `deploiement` READ ; la carte des imprimantes muettes de l'écran des alertes n'y renvoie qu'avec ce droit). L'absence de
remontée est un **état à signaler**, jamais une absence d'alerte. Aucune couverture complète du parc n'est
supposée.

1. **Prérequis** : inventaire GLPI activé (`inventory.enabled_inventory`), plugin GLPI Inventory installé et
   actif, imprimantes inventoriées sur 24 h et 7 jours, agents muets, versions d'agent (avant 1.15 : une
   valeur de compteur invalide fait rejeter tout l'inventaire ; au-delà, version visée : dernière version connue ou
   version cible de la sonde, voir phase 5).
2. **États** datés par le journal d'import GLPI (`glpi_rulematchedlogs`) et par le journal des tâches de GLPI
   Inventory : seul un inventaire réseau compte. Journal d'import : méthodes `snmp`, `snmpquery`, `netinventory`.
   Avec GLPI Inventory, le cœur y note l'inventaire réseau `inventory` (le chemin du plugin ne lui transmet pas
   la requête), comme le premier import par une découverte ou une imprimante déclarée dans l'inventaire d'un
   PC : cette méthode ne prouve rien. L'inventaire réseau est alors lu dans les journaux des tâches
   `networkinventory` (`==updatetheitem== … [[Printer::id]]`, avec la sonde), conservés le temps que GLPI
   Inventory garde ses tâches (réglage « nettoyage des tâches »). Une découverte réseau (`netdiscovery`) fait
   avancer `glpi_printers.last_inventory_update` sans relire niveaux ni compteurs : elle est affichée à part.
   Le journal d'import ne garde que les 30 derniers passages par équipement.

   | État | Condition |
   |---|---|
   | Jamais inventoriée en SNMP | Aucun inventaire réseau dans le journal d'import |
   | Muette | Dernier inventaire réseau plus ancien que `silent_days` jours (3 par défaut), ou que la fréquence de relevé de son entité plus un jour si elle est plus longue |
   | Sans niveau lisible | Inventaire à jour, mais aucun niveau exploitable (sentinelles, OK, valeurs inconnues) |
   | Collecte normale | — |

   Agents : celui du dernier inventaire réseau (à défaut, de la dernière découverte), avec sa version et
   « ne remonte plus » si son dernier contact dépasse `silent_days` jours.
3. **Valeurs de consommables reçues, par fabricant et modèle** : pour chaque propriété, répartition des
   valeurs brutes (pourcentage, 0, OK, WARNING, pages restantes, autre unité, négatif, supérieur à 100,
   vide) et exemples non chiffrés. Sert à régler la lecture par constructeur et par modèle.
4. **Compteurs disponibles, par modèle** (dernier relevé `glpi_printerlogs`) : relevé ancien, N&B et
   couleur, total seul, compteurs à 0, imprimantes couleur sans compteur couleur, compteur couleur
   supérieur au total, baisses du compteur total sur 90 jours ; listes détaillées (200 lignes au plus).
5. **Numéros de série en double** parmi les imprimantes actives ; doublon entre entités différentes signalé (« verrous
   anti-double-envoi non partagés, à vérifier »).
6. **Imprimantes saisies à la main sans numéro de série** (`findManualWithoutSerial()`, beta4) : actives, jamais
   reprises par l'inventaire (`is_dynamic` = 0) ; une sonde qui les trouverait créerait une seconde fiche (200 lignes
   au plus).

### Menu clic droit sur les tableaux natifs (`inc/contextmenu.class.php`)

Un seul composant pour les quatre écrans à tableau natif (alertes toner, demandes d'envoi, expéditions,
facturation), sans rien changer à GLPI : `PluginPrintgestionContextmenu::render($itemtype)` en fin de page.

- **Identité d'une ligne** : la case native `item[Type][id]` de la ligne ; à défaut (utilisateur sans action de
  masse), le marqueur `<span class="pg-ctx-row-marker" data-itemtype data-id hidden>` posé par
  `rowMarker()` dans la colonne de statut de chaque type (`getSpecificValueToDisplay`, via `$options['raw_data']['id']`).
- **Trois sortes d'entrées** (`getItems()`, déjà filtrées par les droits : une entrée refusée n'arrive pas dans
  la page) : `native` — coche cette ligne seule, clique le bouton « Actions » de GLPI, puis choisit l'action dans
  le menu déroulant de la fenêtre (`select[name=massiveaction]`, attendu par scrutation) : sous-formulaire, droits
  et traitement sont ceux de l'action de masse, rien n'est dupliqué ; `link` — adresse fabriquée côté serveur
  dans le contexte de la ligne ; `plugin` — événement DOM `pg:contextmenu` (`detail.action`, `detail.context`)
  qu'écoute `Dashboardactions::renderJs()` pour les fenêtres « Modifier expédition » et « Associer des BL ».
- **Contexte des lignes** : après chaque rendu du tableau (`MutationObserver` sur `[data-glpi-search-container]`),
  une requête `ajax/rowcontext.php?itemtype=…&ids=…` (200 lignes au plus) ; `getContext()` ne renvoie que les
  lignes du périmètre (`getEntitiesRestrictCriteria`, imprimante non supprimée, vue de facturation de
  l'utilisateur) avec, par type, les adresses et les prédicats `require` des entrées (`can_order`, `can_snooze`,
  `can_unsnooze`, `has_expedition`, `has_cartridge`, `can_validate`, `can_cancel`, `has_demande`, `has_printer`).
  Sans contexte (requête en échec), seules les entrées sans condition restent.
- Si GLPI changeait le balisage de la fenêtre « Actions », le repli est naturel : la ligne reste cochée et le
  bouton « Actions » apparaît.
- **Sous-menus (beta2)** : une entrée peut porter `group` (`getGroups()` : `alert`, `shipment`, `printer`,
  `status`, `open`) ; le groupe est rendu à la place de sa première entrée (`.pc-sub` : déclencheur `›` +
  `.pc-submenu`), ouvert au survol (`mouseover`, `openSub()`), à gauche s'il dépasserait le bord droit
  (`.pc-left`), remonté s'il dépasserait le bas, ouvert/fermé au toucher ; caché quand aucune de ses entrées ne
  passe son `require` pour la ligne. Prédicats ajoutés : `can_to_demande` (alertes), `can_reship`, `can_requeue`,
  `can_reopen` (expéditions), `can_unvalidate`, `can_reopen` (demandes). Vérifié dans Chrome sans tête (survol,
  bord droit, fermeture au survol d'une autre entrée).
- Tableaux du plugin (`Ui::datatable`) : la ligne porte `data-itemtype` / `data-id` (gabarit natif), le même
  script les lit. Types servis en plus des tableaux natifs : `Agent` (sondes de l'onglet Déploiement Agent :
  sonde, raccordement en cours, historique) et `PluginPrintgestionRaccordement` (liste native : raccordement,
  sonde). Dans un onglet AJAX rechargé, un seul jeu d'écouteurs sur le document (`window.PG_CTX`), qui appelle
  la dernière instance.

### Sondes et Imprimantes collectées : vues matérialisées et listes natives (`inc/collectview.class.php`, `inc/agentview.class.php`)

Deux onglets, `front/sondes.php` (`Collectview::showPage('sondes')`) et `front/collect.php`
(`showPage('imprimantes')`), parce que le moteur de recherche natif ne sait rendre qu'une liste par page — et deux
pastilles sur un même écran n'auraient rien apporté. La fraîcheur (`getFreshness()`) est une icône dans le coin de la
liste ; le bouton est dans la partie « Recalcul ». `collect.php?state=` redirige vers le filtre natif
(`Collectview::getStateURL()`). Le POST « Recalculer maintenant » passe par `Collectview::processRecompute($back)`.

- **`glpi_plugin_printgestion_collectviews`** (une ligne par imprimante : `state`, `last_inventory`,
  `last_discovery`, `agents_id`, `entities_id`/`is_recursive` de l'imprimante, `date_compute`) et
  **`glpi_plugin_printgestion_agentviews`** (une ligne par agent : `is_probe`, `is_silent`, `compliance`,
  `target_version`, `version_status`, `printers_count`, `update_declared`, `last_network_inventory`).
  `Collectview::rebuild()` range `Collect::analyze(false)` (toutes entités — lecture toujours sous la restriction
  d'entité native) puis appelle `Agentview::rebuild($analysis)` (`Agentsetting::getCoverage()`,
  `Agentalert::getProbes()`, `getCompliance()`, `Agentreport::index()`). Rafraîchi par
  `Reminder::cronPrintgestionCheckAlerts()` (horaire), `rebuildIfStale()` à l'affichage (`STALE_SECONDS` = 900) et
  le bouton « Recalculer maintenant » (POST `recompute_views`, droit Déploiement en modification). Les deux tables
  sont dans `Schema::TABLES` et créées à la volée par `Schema::createIfMissing()` (`ensureTable()`) sur une
  installation existante, sans passer par « Mettre à jour ».
- **Colonnes natives** : `plugin_printgestion_getAddSearchOptionsNew($itemtype)` (hook.php) renvoie
  `Agentview::getOptionsForAgents()` pour `Agent`, `Collectview::getOptionsForPrinters()` pour `Printer`, sous un
  groupe « Print Gestion » (le moteur préfixe alors les en-têtes du nom du groupe) — options 74001–74006 et
  74011–74014 (plage réservée), jointure `child` sur la vue, `searchequalsonfield` (sinon « égal » sur une table
  jointe compare son `id`), `datatype` bool / number / datetime / specific (`getSpecificValueToDisplay` et
  `getSpecificValueToSelect` de la classe de la vue), la sonde de l'imprimante par `beforejoin` vers `glpi_agents`.
  Les types dédiés les reçoivent sans groupe par leur `rawSearchOptions()` (insérées après l'en-tête
  « Caractéristiques » : en-têtes nus). Rien quand le module Déploiement est éteint.
- **Types dédiés** `PluginPrintgestionSonde extends Agent` et `PluginPrintgestionPrintercollect extends Printer`
  (`getTable()` = table native, `getFormURL()` = fiche native, `getSearchURL()` = l'écran) : session de recherche,
  colonnes et recherches enregistrées séparées de celles des listes natives ; `getDefaultSearchRequest()`
  (`DefaultSearchRequestInterface`) pose la recherche de première ouverture (sondes : « Sonde = oui » ; imprimantes : toutes, par nom — les tuiles filtrent par état).
  Lecture par le droit Déploiement du plugin (`$rightname`), création / modification / suppression déléguées aux
  droits natifs (`canUpdate()` → `Agent::canUpdate()`…). **Aucune action massive** sur ces types
  (`showmassiveactions = false`) : une action de masse jouée sur un type dérivé écrirait l'historique et les hooks
  sous ce nom ; elles se font dans Administration > Agents et Parc > Imprimantes, qui portent les mêmes colonnes.
  Colonne Version des sondes (option 8 de la fiche Agent, champ brut `{"INVENTORY":"v1.21"}`) : `datatype`
  `specific`, `itemtype` = `PluginPrintgestionSonde`, `getSpecificValueToDisplay()` → « 1.21 »
  (`Agentsetting::normalizeVersion()`), recherche « contient ».
- `Collect::showPrerequisitesLine($pre)` (ligne repliée des prérequis, `$pre` = `Collectview::getPrerequisites()`,
  lu dans les vues) et `Collect::showAdminAnalyses($printer_ids)` (valeurs par modèle, compteurs, doublons de
  série) remplacent `Collect::showPage()` ; `Agentsetting::showList()` a disparu (`showDetail()` reste pour
  `sondes.php?id=`).
- Harnais : `tests/securite/reference/etat-ancien-chemin.json` doit être régénéré (deux tables de plus).

### Relevé manuel d'une imprimante sans sonde (`inc/manualreading.class.php`, `ajax/manual_reading.php`)

- **Où** : hook `POST_SHOW_TAB` (`setup.php` → `plugin_printgestion_post_show_tab()` dans hook.php), appelé par
  `CommonGLPI::displayStandardTab()` après le contenu natif d'un onglet ; le plugin ne rend le bouton que pour un
  `Printer` et les onglets `Cartridge` (« Cartouches ») et `PrinterLog` (« Compteurs de pages »)
  (`Manualreading::renderForTab()`). Aussi dans la carte « Sonde responsable » (`Printeragent::render()`) et par
  le clic droit (`Contextmenu`, entrée `manual-reading` → fiche de l'imprimante, `forcetab=Cartridge$1`).
- **Barre des onglets** (`renderForTab()`, identique dans les deux onglets, sans texte) : « Saisir un relevé manuel »
  (droit de saisie) et « Historique (N) » s'il y a des relevés, qui ouvre la fenêtre de l'historique
  (`renderHistoryModal()`, `HISTORY_MODAL_MAX` = 50 plus récents : date, contenu, auteur, commentaire, en vigueur ou
  dépassé). Dans l'onglet Cartouches, un script la place sous le tableau dont l'en-tête commence par
  `Printer_CartridgeInfo::getTypeName()` (« Cartouche - Informations inventoriées », où le bouton du graphique est déjà
  ajouté) ; sans ce tableau (onglet Compteurs de pages), elle reste sous le contenu natif.
- **Fenêtre** (`renderModal()`, rangée par famille — toners, tambours, autres — puis par couleur, pastille et
  icône par emplacement, `getSlots()` / `classify()`) : pas de `<form>` — elle peut se trouver dans le formulaire de la
  fiche —, le script lit ses champs et POSTe `ajax/manual_reading.php` avec le jeton CSRF en en-tête ; rechargement
  de la page en cas de succès (message flash). Emplacements proposés : `getSlots()` = niveaux lisibles connus de GLPI
  (`Snmpadapter::getLevels()`) + `STANDARD_SLOTS` (tonerblack, tonercyan, tonermagenta, toneryellow) ; libellés par
  `labelFor()`.
- **Enregistrement** (`record()`) : relevé daté du jour, à l'heure de l'enregistrement (rien à saisir, comme un
  passage de sonde) ; contrôles (niveaux 0-100 sur des emplacements connus, compteurs entiers, couleur ≤ total, au
  moins une valeur, commentaire ≤ 1000) ; puis, par les classes
  natives : `Printer_CartridgeInfo` (une ligne par emplacement, `add` ou `update`), `PrinterLog` (une ligne par
  date, unicité itemtype/items_id/date : `update` si elle existe ; tous les compteurs du journal natif —
  `COUNTERS`, libellés de `PrinterLog::getLabelFor()` —, total déduit de noir + couleur et noir de total − couleur
  s'ils manquent, une partie ne peut dépasser son tout), `Printer->update(last_pages_counter)` ; trace dans `glpi_plugin_printgestion_manualreadings` (levels en
  JSON, compteurs, commentaire, users_id) ; relevé du plugin (`toner_readings`) à la date dite, par `updateOrInsert`
  sur la clé quotidienne (le passage nocturne retrouve les mêmes valeurs et n'ajoute rien) ;
  `Cartridgehistory::detectChanges()` (cartouche neuve saisie → envoi clos) ; `Alert::invalidateCache()` et
  `Alertview::rebuild([$printers_id])`. Un compteur plus bas que `last_pages_counter` est un avertissement.
- **Collecte** : `Collect::analyze()` lit `Manualreading::getLastForPrinters()` ; un relevé manuel plus récent que
  le dernier inventaire SNMP vaut inventaire (`is_manual`, sonde à 0) ; `Collectview` porte `is_manual`
  (`Schema::ensureColumn()` sur une vue déjà créée) et l'option 74015 « Relevé manuel » (bool), forcée dans
  l'onglet « Imprimantes collectées ».
- **La sonde a raison** : `supersedeByInventory()` (appelé avant `Tonerreading::snapshotAllPrinters()` et
  `Alertview::rebuild()`) marque « dépassé » tout relevé manuel suivi d'un inventaire réseau plus récent
  (`Collect::getImportDates()` > `date_creation`), retire ses lignes de `toner_readings` (colonne `source` =
  `manual`, ajoutée par `ensureColumn`) — sans quoi une hausse saisie par erreur passerait pour une cartouche
  changée —, et garde la trace avec `superseded_date`. Un relevé dépassé ne compte plus (`getLastForPrinters()`).
- **« Informations d'inventaire manuel »** : bloc de la carte native « Informations d'inventaire », après « Sonde
  responsable » (`showInInventoryCard()`, hook AUTOINVENTORY_INFORMATION, même règle d'affichage que la sonde :
  droit inventaire + imprimante dynamique) ; sinon carte à part sous le formulaire (`showAfterForm()`, hook
  POST_ITEM_FORM). Contenu (`renderFields()`) : dernier relevé (date et heure), par, contenu, commentaire, état ;
  le bouton. Chaque rendu du bouton porte un identifiant propre (`pgm…`), et la fenêtre est
  déplacée à la racine du document à l'ouverture (rendue dans un onglet ou une carte, elle resterait sinon dans un
  bloc masqué).
- Droits : `canRecord()` = module toner + `plugin_printgestion_dashboard` UPDATE + `canViewItem()` ;
  `canSee()` (bouton absent, historique visible) avec READ.

### Raccordements : liste native et onglet de l'entité (`inc/raccordement.class.php`)

- **Page « Raccordements »** (`showList()`) : `Search::showList(PluginPrintgestionRaccordement)` avec
  `getSearchURL()` → `raccordement.php` (pagination, tri et recherche y reviennent) et `getFormURL()` → l'assistant
  (`raccordement.php?id=N`). Options ajoutées : `9` « Adresses » et `10` « Résultats », deux sous-requêtes
  corrélées (`computation`, `TABLE` remplacé par la table principale) sur la table des adresses ; `10` renvoie
  « found:2,no_snmp:1,… », rendu en pastilles par `getSpecificValueToDisplay('id')`, qui distingue les deux
  colonnes portant le champ `id` (numéro en lien, résultats) par `$options['searchopt']['id']`.
  `getListURL($entities_id, $agents_id)` fabrique l'adresse de la liste filtrée (critères natifs 80 et 3).
- **Onglet de l'entité** (`showForEntity()` → `showEntityProbes()`) : une ligne par sonde
  (`Agentdeploy::getEntityAgents()`), avec le dernier raccordement de la sonde (`getLastByAgent()`,
  `getResultCountsFor()`), les imprimantes collectées (`Agentsetting::getCoverage()`), les colonnes Version et TAG
  pour l'administrateur seulement (absentes, pas cachées), les actions massives natives de l'Agent, le menu clic
  droit (`Contextmenu::render(Agent::class)`) et un lien vers l'historique (liste native filtrée sur l'entité).
  `Agentdeploy::showEntityAgents()` a disparu (fusionnée ici) ; la fréquence des relevés est le bloc « 4. »
  (`Collectfrequency::showForEntity()`, carte à part, administrateur).

### Performances sur un gros parc (2 500 imprimantes)

Banc de charge en CI (`.github/ci/perf_seed.sql`, `.github/ci/perf.sh`, étape « Banc de charge », scénario installation) :
2 500 imprimantes, 10 000 toners, 1,2 million de relevés (un par toner et par jour sur 120 jours, le pire cas), 30 jours
de compteurs natifs, 11 000 expéditions. Les vraies tâches automatiques, lancées par `front/cron.php --force`, deux fois
chacune (arrivée du parc, puis passage régulier) : requêtes comptées par MariaDB (`Questions`), durée, mémoire maximale
(`/usr/bin/time`, sans plafond PHP). Puis comptages et sommes des résultats (vue des alertes par statut, relevés,
historique, cartouches natives, demandes, alertes mail) : identiques entre l'ancien et le nouveau code. Puis toutes les
pages parcourues avec ce parc (`smoke.py`). Plafond `PERF_MAX_QUERIES` = 5 000 requêtes par passage régulier.

| Tâche (mesure du 07/11/2026) | Avant | Après |
|---|---|---|
| `CheckAlerts`, chaque heure | 56 930 requêtes, 28 s, 821 Mo | 346 requêtes, 8,1 s, 155 Mo |
| `ProposeDemandes`, chaque heure | 30 080 requêtes, 16,5 s, 757 Mo | 269 requêtes, 8,8 s, 140 Mo |
| `SnapshotReadings`, chaque nuit | 41 871 requêtes, 16,5 s | 1 874 requêtes, 6,9 s |
| `SnapshotReadings`, arrivée du parc | 469 505 requêtes | 419 496 requêtes (création native de 10 000 cartouches) |
| `ProposeDemandes`, première proposition | 50 484 requêtes | 20 673 requêtes (2 547 lignes ajoutées par GLPI, historique compris) |

Ce qui a changé :
- `Alert::listAll()` : par paquets de `CHUNK_PRINTERS` (100) imprimantes — niveaux (`Snmpadapter::getLevels($ids)`),
  relevés des `READINGS_WINDOW_DAYS` (160) derniers jours (la conservation d'avant le graphique : le calcul ne change
  pas), rendements historiques, références (`Snmpmapping::preloadResolutions()`) ; la mémoire ne dépend plus de la
  taille du parc. La tâche horaire calcule une fois pour les mails et la vue (`sendPendingAlerts($rows)`,
  `Alertview::rebuild(null, $rows)`).
- `Snmpmapping::preloadResolutions()` : résolution stricte de milliers de couples en quatre requêtes, même décision que
  `resolveCartridge()` (`decide()`, partagée) ; mapping SNMP et noms de cartouches / types gardés pour la requête.
  Équivalence vérifiée cas par cas par `.github/ci/test_resolution.php`.
- `Snmpadapter::getLevels($ids)` : ne lit que les imprimantes demandées (tout le parc seulement sans argument).
- Insertions par paquets de 500 (`Schema::insertBulk()`, valeurs échappées par `DBmysql::quoteValue()`) : vue des
  alertes, imprimantes collectées, sondes, facturation, alertes « toner bas » du passage.
- `Tonerreading::snapshotAllPrinters()` : dernier relevé par toner et dernier compteur par imprimante par jointure sur
  la date maximale (au lieu de `reading_date IN (toutes les dates)`, qui relisait la table).
- `Cartridgehistory::detectChanges()` : deux derniers relevés par toner en une requête (`ROW_NUMBER()`, MariaDB 10.6 /
  MySQL 8, minimum de GLPI 11) ; `bootstrapNativeCartridges()` : références, cartouches natives actives, historique
  ouvert lus d'un coup. La création d'une cartouche native reste celle de GLPI (`Cartridge::add()`, historique) : environ
  40 requêtes, une fois par cartouche.
- Anti-doublon des mails (alertes, rappels de pose), noms d'imprimantes et de clients, commandes non transmises :
  une requête chacun. Couverture contrat et dernier lieu de livraison : une fois par imprimante dans une proposition.
- Index (`Schema::INDEXES`, posés par `Schema::ensureIndexes()` à l'installation / `plugin:install --force`) :
  `expeditions (statut, date_shipped)`, `demandelines (statut)`, `alerts (alert_type, is_resolved)`,
  `alerts (alert_type, date_alert)`, `alerts (expeditions_id)`.

- **Facturation** (`Billing::computeForPeriod()`) : plus aucune requête par imprimante. Contrats liés lus d'avance
  (`Contractrate::preloadLinkedContracts()`, vidé après usage), compteurs de début et de fin en trois requêtes par
  paquet de 500 (`PrinterCostsTab::getCountersForPrinters()`, jointure sur la date extrême de `glpi_printerlogs`, même
  règle que pour une imprimante : dernier relevé avant le début, sinon premier à partir du début ; dernier jusqu'à la
  fin de journée), noms des contrats en une requête. Mesuré sur GLPI 12 de test, 2 505 imprimantes et 375 000
  compteurs : calcul du trimestre 7,8 s → 0,7 s, les 2 505 lignes identiques (pages, tarifs, contrats, montants).
  1.0.3 (pas remesuré) : par paquet, deux requêtes de plus — relevé du rythme (90 jours avant) et relevé suivant
  (31 jours après) —, tous les relevés autour de la période pour les seules imprimantes à détailler
  (`Billingcounters::needsDetail()`), relevés d'un paquet mesurés puis oubliés avant le suivant.

### 1.0.2 : tout le plugin sur un gros parc (banc du 24/11/2026)

Demande de vérification après la mise en production : un écran resté sur « Premier calcul des alertes en cours » sur un
parc de 1 266 imprimantes sans niveau lu (voir plus bas). Banc refait pour tout le fonctionnement, pas seulement le
calcul : GLPI 11 avec GLPI Inventory 1.6.12, 300 clients, 300 sondes raccordées et 2 000 postes inventoriés pour eux-mêmes
(2 301 agents), 2 500 imprimantes (20 inventaires réseau réels recopiés en SQL groupé, mêmes colonnes), 8 750 emplacements
de cartouche, 200 jours d'historique (1,55 million de relevés de toner, 500 000 compteurs natifs, 24 700 changements de
cartouche), 7 700 expéditions, 10 000 alertes envoyées, 300 contrats, 31 cartouches au catalogue, 600 tâches de collecte
créées par `Collectsetup::plan()` / `apply()`. Base distante (28 ms la requête) : on compte les requêtes (`Questions`
de MariaDB) et le temps processeur de PHP (`getrusage`), et l'estimation « prod » vaut CPU + requêtes × 0,3 ms. Pages
servies en local avec OPcache, compte en mode débogage : requêtes et temps lus dans la barre de débogage de GLPI.
Scripts : `scratchpad/scale/` (`t_scale.php`, `t_clone.php`, `t_cron.php`, `pages.py`, `t_eq.php`, `t_sched.php`).

| Mesure (2 500 imprimantes) | 1.0.2 publiée le 24/11 | 1.0.2 corrigée |
|---|---|---|
| `CheckAlerts` (chaque heure, alertes + vues de la collecte) | 1 195 requêtes, 65 s de CPU | 705 requêtes, 5,7 s de CPU |
| `RebuildAlerts`, « Recalculer maintenant » | 243 requêtes, 60 s de CPU | 244 requêtes, 5,1 s de CPU |
| `Raccordements` (toutes les 10 min), PC déjà marqués | 924 requêtes | 25 requêtes |
| `CollectSchedule` (toutes les 15 min), 600 tâches | 1 837 requêtes | 460 requêtes, mêmes dates posées |
| État de préparation des 600 tâches (onglet Déploiement Agent, santé) | 606 requêtes | 7 requêtes |
| Page Sondes | 941 requêtes | 41 requêtes |
| Page Coût à la page | 361 requêtes | 67 requêtes |
| Page Imprimantes collectées (vue fraîche) | 365 requêtes | 65 requêtes |
| Vue de la collecte et des sondes recalculée (2 301 agents) | 4 652 requêtes | 50 requêtes |
| `SnapshotReadings` (chaque nuit, 8 725 relevés) | — | 229 requêtes, 0,5 s de CPU |
| Inventaire réseau d'une imprimante, plugin actif / coupé (20 inventaires réels) | — | 278 / 286 requêtes : rien d'ajouté |

Ce qui a changé :
- **Catalogue de traductions** `locales/en_GB.mo` (vide, en-tête seul, règle de pluriel anglaise : celle que GLPI
  appliquait déjà, aucun texte ne change). Sans catalogue, `Plugin::loadLang()` n'ajoute rien au traducteur : pour le
  domaine `printgestion`, Laminas ne garde aucun message chargé et relance la recherche (cache GLPI compris) à CHAQUE
  `__()`. Mesuré sur le banc : 8 ms par appel, contre 0 pour le domaine `glpi` ; le calcul des alertes en fait des
  milliers (un message par toner sans référence dans `Snmpmapping::decide()`), toutes les pages en font des centaines.
  Sur Linux le coût par appel est bien plus faible, mais il était payé partout.
- **Alertes : date du dernier calcul** (`Alertview::COMPUTED_KEY`, cache GLPI) posée à chaque recalcul complet, même
  sans aucun toner, lue par `Alertview::getComputedAt()` (date des lignes, sinon cette clé). `rebuildIfEmpty()` et la tâche
  minute (`processRequest()`) ne recalculent plus qu'en l'absence de tout calcul abouti, et non plus quand la table est
  vide : un parc sans niveau lu gardait une table vide, et l'écran redemandait un calcul à chaque affichage, toutes les
  15 s (relais `ajax/alerts_rebuild.php`, puis rechargement par `ajax/alerts_status.php`). Cache vidé : un seul calcul
  redemandé. Durée et volume du dernier calcul complet (`Alertview::LAST_RUN_KEY`, `getLastRun()`) en bulle sur « Alertes
  calculées le … » ; la tâche horaire passe la durée de son calcul (`rebuild(null, $rows, $rows_seconds)`).
- **Une requête au lieu d'une par client, contrat, sonde ou tâche** :
  `Collectfrequency::getForEntity()` (réglages lus une fois, `$settings`, remis à zéro à l'enregistrement ; même choix :
  l'entité la plus profonde de la chaîne), `Contractrate::getRatesForContracts()` (mêmes règles, `foldRates()` partagé
  avec `getRatesForContract()`), `Probe::markAll()` (PC déjà en règle — type, statut, mention — lus en une requête,
  `mark()` seulement pour les autres), `Collectfrequency::getPreparationStatus()` et `applySchedule()` (travaux en cours,
  dernière préparation, fin du dernier relevé : une requête groupée par `plugin_glpiinventory_taskjobs_id`),
  `Agentview::rebuild()` (nom du PC d'un agent cherché seulement dans les entités qui ont un compte rendu d'installeur,
  en une requête pour les ordinateurs ; la boucle porte sur TOUS les agents de GLPI).
- **`Entityscope::reconcile()`, passe complète** : une lecture `LIMIT 1` d'abord ; la mise à jour par jointure (qui
  parcourt et verrouille toute la table, 1,5 million de relevés) n'est lancée que s'il y a un écart.

Équivalence vérifiée sur le banc (`t_eq.php`, `t_sched.php`) : fréquences des 304 entités (héritage compris) ;
tarifs des 300 contrats (N&B, couleur, « both », inactifs, deux lignes du même type) ; marquage (aucune fiche touchée
quand tout est en règle ; mention remise en gardant le commentaire, type remis) ; écarts d'entité corrigés ; planification
de 600 tâches sur un historique simulé (120 en cours, 90 repoussées, mêmes dates à la seconde) ; écran des alertes vide
mais calculé (ni relance ni « Premier calcul », date et bulle), et l'ancien code remis sur le même état reproduit la boucle.

Reste lourd, et voulu : la création des cartouches natives au premier relevé d'un toner dont la référence est connue
(`bootstrapNativeCartridges()`, `Cartridge::add()` de GLPI, une soixantaine de requêtes par cartouche). En prod elle suit
le déploiement des sondes, client par client ; elle ne pèse d'un coup que si un catalogue entier devient résolvable
pour un parc déjà relevé.

### 1.0.3 : script de sonde, état des imprimantes, consommables complétés

**Le script de sonde** (`resources/sonde/printgestion-sonde.pl`, ASCII, `SONDE_VERSION`) tourne avec le perl de
l'agent : `perl\bin\glpi-agent.exe` sous Windows (dossier lu dans `HKLM\SOFTWARE\GLPI-Agent\Installer`, `InstallDir`),
le perl du système et `/usr/share/glpi-agent/lib` sous Linux, `/Applications/GLPI-Agent/bin/perl` sous macOS. Il
s'appuie sur les bibliothèques de l'agent — `GLPI::Agent::HTTP::Client` (mêmes réglages SSL et proxy que l'agent),
`GLPI::Agent::Config`, `GLPI::Agent::Logger`, `GLPI::Agent::SNMP::Live`, `GLPI::Agent::Storage` (deviceid, en lecture
seule) — ; un point de surveillance « sonde » de `Agentcompat` vérifie qu'elles existent toujours dans chaque nouvelle
version de l'agent. Commandes : `enroll` (clé d'enregistrement `PG_ENROLL` contre la clé de la sonde, un seul enregistrement réussi, écrite dans
`sonde.key`, droits SYSTEM + Administrateurs ou 600 ; note une vérification, pour que le premier passage ne mette
pas à jour un agent en retard), `run` (un passage, verrou `sonde.lock`), `result` (compte rendu d'installation),
`test <ip> [communauté]` (lecture SNMP sans rien envoyer ; SNMP v3 par `PG_SNMP_USER`, `PG_SNMP_AUTHPROTO`,
`PG_SNMP_AUTHPASS`, `PG_SNMP_PRIVPROTO`, `PG_SNMP_PRIVPASS`) et `capture <ip> [communauté] [fichier]` (tables
système, Host-Resources et Printer-MIB en `.snmprec`, types exacts lus par `var_bind_types()` de Net::SNMP). État
local `etat.json` : `last_check`, `last_hello`, `run_start`, `run_end` (le passage précédent s'est-il terminé ?) ;
rattrapage si la dernière vérification a plus de 26 h. Révision 3 du script (`SONDE_VERSION`), voir « 1.0.3 (suite) ». Lanceurs `resources/sonde/printgestion-sonde.cmd`
et `.sh` : mise en place d'un `printgestion-sonde.pl.new` reçu au passage précédent (l'ancien gardé en `.pl.old`), puis `run` ; code de sortie **10**
= installeur vérifié et prêt : le lanceur joue `maj/commande.cmd` (`start /wait msiexec /i … /qn /norestart ADDLOCAL=…
/l*v installeur.log`, code écrit par `>"code.txt" echo %ERRORLEVEL%`) ou `maj/commande.sh` (`perl <installeur>
--install --type=network --silent`, `installer -pkg` sous macOS) une fois perl terminé — plus rien n'utilise les
fichiers de l'agent —, puis `result`. Codes de sortie du script : **0** passage normal, **250** erreur déjà confiée à la file, **251** GLPI
injoignable depuis perl trois passages de suite, **252** (1.0.5) premier passage d'une nouvelle version en erreur, **10** installeur
prêt — et seulement si sa commande existe : perl qui s'arrête net sort avec le dernier code d'erreur du système (1,
10, 25…). Tout autre code fait signaler `script_crash` (ou `result_crash`) par le lanceur, ou remettre l'ancien script
juste après une mise en place (`retour_arriere`). Les versions se comparent par leur numéro (`1.21-1`, version du paquet Linux,
vaut `1.21`). La cause d'un échec vient du journal de msiexec (UTF-16) : dernière ligne « Error NNNN. … », sinon la
première action « Return value 3 », sinon (Linux, macOS) les dernières lignes d'erreur. Après une réussite,
installeur et journal sont effacés ; après un échec, ils restent dans `maj/` jusqu'au téléchargement suivant. Les
TimeTicks sont demandés bruts (`translate([-timeticks => 0])`) : en texte, Net::SNMP change de forme selon la durée
(« 41 days, 16:00:00.00 », « 5 hours, 12:30.00 », « 3 minutes, 12.50 », « 3.41 seconds »), et une imprimante
allumée depuis moins d'un jour perdait l'heure de début de ses alertes ; les quatre formes restent lues en secours.
Sous Linux, le SNMP v3 chiffré en AES demande `Crypt::Rijndael` (paquet `libcrypt-rijndael-perl`), que GLPI Agent
n'installe pas.

**Pose et retrait** (`Probeinstall`) : les mêmes lignes pour le fichier unique d'installation, la consigne d'une sonde
(« Poser le script de sonde », `front/sonde.consigne.php`, droit Déploiement en modification) et le fichier de retrait.
Windows : tâche planifiée en XML (`BootTrigger` PT5M, `CalendarTrigger` répété toutes les 30 minutes,
`StartWhenAvailable`, `IgnoreNew`, SYSTEM `S-1-5-18`, limite 2 h), droits du dossier posés (SYSTEM et Administrateurs
en écriture, Utilisateurs en lecture) ; Linux : `/etc/cron.d/printgestion-sonde` (`7,37 * * * *`, `@reboot` après
300 s, lanceur `/var/lib/printgestion/printgestion-sonde`), refus annoncé sans démon cron ; macOS :
`/Library/LaunchDaemons/com.printgestion.sonde.plist` (`StartInterval` 1800, le lanceur en `ProgramArguments`, sans
`RunAtLoad`). L'ancienne tâche mensuelle et son script sont retirés. Premier passage lancé tout de suite
(`launchctl kickstart` sous macOS).

**Le point d'entrée** `front/probe.php` est déclaré sans session (`SessionManager::registerPluginStatelessPath`, donc
sans jeton CSRF) : `a=enroll` (en-tête `X-PrintGestion-Enroll`, `Agenttoken::USAGE_ENROLL`, un enregistrement réussi, 7 jours, un seul PC), puis,
avec l'en-tête `X-PrintGestion-Key` (cherchée par son empreinte SHA-256 dans `probekeys.key_hash` ; la clé, 32 octets
aléatoires, n'est jamais stockée), `hello`, `status`, `result`, `cmdresult` (résultat d'une commande à distance), `report` (erreurs de la sonde), `installer` (le fichier de la version servie, pour le
système de la sonde, en flux) et `sonde` (le script). Refus : 403 `{"ok":false,"error":"cle refusee"}`. Champs de
chaque appel : « 1.0.3 (suite) ».
`Probekey::hello()` : la nuit (ou sur « Mettre à jour maintenant », colonne `update_now`) la vérification — à jour,
« à faire à la main » si l'automatique est coupé, installeur absent, ou consigne de mise à jour (version, SHA-256,
taille, nom, `ADDLOCAL`) ; jamais deux téléchargements à moins de 2 h d'intervalle tant que le compte rendu n'est pas
arrivé ; une sonde jamais vérifiée dont l'agent est déjà dans la version du parc est dite à jour dès son premier
passage de jour. Rattachement à l'agent par le deviceid envoyé, exact, dans l'entité de la sonde et ses
sous-entités, sinon par le nom du PC dans l'entité (Windows tronque `COMPUTERNAME` à 15 caractères) ; règles de la
1.0.4 (entité exacte pour le nom, deviceid différent écarté, crochet sur Agent) : voir « 1.0.4 ». Relevé d'état :
imprimantes de la couverture en cache de la sonde (`Agentalert::getCachedCoverage()`) dues au rythme des erreurs de
l'entité moins 15 minutes, par roulement (« 1.0.3 (suite) »), adresse IPv4 et identifiants SNMP natifs
(`SNMPCredential`, v3 déchiffré par `GLPIKey`). Clé révoquée par le compte rendu de retrait (`front/agentreport.php`) ;
la purge de l'agent la détache seulement (`Cleanup::forAgent()` → `Probekey::detachAgent()`).

**Le relevé** (script) lit, par imprimante : `prtAlertTable` (sévérité, niveau de formation, groupe, index, lieu,
code, description, âge calculé sur `sysUpTime`), `hrPrinterDetectedErrorState`, `hrPrinterStatus`,
`hrDeviceStatus`, `prtConsoleDisplayBuffer`, la table des consommables et `prtGeneralSerialNumber` ; 20 minutes au
plus pour tout le relevé. `Printerstatus::receive()` écarte une imprimante hors de la couverture de la sonde, et le
relevé d'une imprimante dont le numéro de série a changé. `classifyAlert()` : code Printer-MIB → nature
(intervention, entretien, blocage, consommable, information), cas des groupes papier (8), sortie (9) et consommables
(11 : `supplyNature()` lit le nom du consommable ou le texte ; bac de récupération, ou classe 4, « vide » ou « plein » →
entretien ; kit, four ou courroie « vide » → entretien ; code « autre » dont le texte dit de remplacer ou de vider,
`saysReplace()` → entretien, sauf panne, bourrage, pièce absente ou technicien demandé ; groupes 30 à 33, finisseur :
jamais un toner ni un bac de récupération), niveau de formation 5 (technicien) → intervention, bruit écarté (`NOISE_CODES`) ; règles par marque plus bas ;
`classifyErrorBits()` pour l'état Host-Resources, sans doublon avec une alerte de même famille. `storeReading()` :
état courant (`printerstates`, `updateOrInsert`), une situation ouverte par signature (`printerevents`, clé unique
`printers_id` + `signature` + colonne générée `open_lock`), close quand elle n'est plus signalée ; début = maintenant
moins l'âge de l'alerte. « Solutionné » (`solve()`, `reopen()`, par `ajax/printer_status_action.php`, droit Alertes
toner en modification) pose `date_solved` sans toucher `date_end` : la ligne reste celle de la situation tant que
l'imprimante la signale, mais `notSolved()` l'écarte des pastilles, de `listAlerts()`, des sourdines et des tickets
automatiques, et elle ne passe plus en alerte ; elle se ferme comme les autres, et un nouveau signalement ouvre une ligne
neuve. Les alertes toner lues sur l'état de l'imprimante ne sont pas concernées. `shouldAlert()` : intervention tout de suite ; bourrage et capot après `printer_jam_hours` (24 par défaut, 1.0.6), autre
blocage après `printer_block_hours` (4 par défaut) ; information jamais ; entretien sauf si `Snmpadapter::getLevels()` suit déjà ce consommable, de la même couleur pour un tambour ou un
développeur (`isTracked()`) ; tambour ou développeur « vide » sans emplacement : alerte. Une ligne déjà ouverte suit la
nature et le libellé de la dernière lecture, sauf « Solutionné ». Code absent de `getAlertCodes()` : la signature porte
aussi le message (`messageKey()`), une imprimante se servant du même code « autre » pour tous ses messages. Purge par
`PrintgestionSilentProbes` : 90 jours pour une information, 365 pour le reste.

**Alertes par marque** (1.0.4, `Printerstatus`, sans changement du script ni de la base) :
- Codes : numéros 809 à 813 remis à ceux de la norme ; ajouts de l'IANA (814 à 820, 905 à 907, 1007 à 1029, 1116 à
  1131, 1305 à 1334) ; `SAME_CODES` ramène 1122, 1123, 1125 et 1126 aux codes 12, 13, 1107 et 1109.
- Sévérité 5 (`warningBinaryChangeEvent`) : gardée pour le papier et les consommables seulement
  (`isLastingWarning()`), dont Xerox et Kyocera se servent ; écartée pour le reste (four froid en veille).
- `isIdleMessage()` : lignes vides, veille et repos dits par un texte (`IDLE_TEXTS`), « Genuine HP … installed ».
  Un code normalisé sans texte reste une alerte (Kyocera n'écrit pas de texte).
- Ricoh : le numéro qui finit le message (« … {30427} ») décide, quelle que soit la langue — `RICOH_IDLE` (écarté),
  `RICOH_ADMIN` et `RICOH_BADGE` (information), `RICOH_MAINTENANCE` (entretien), 10002 (hors ligne). Une alerte critique
  Ricoh retire les états « intervention demandée » et « hors ligne » qui l'accompagnent toujours ; « hors ligne »
  reste avec un consommable ou un entretien.
- Toshiba : technicien demandé ou entretien périodique lus dans le texte (`asksTechnician()`,
  `asksPeriodicMaintenance()`). Les textes « toner vide » sans code normalisé ne sont pas interprétés : la forme
  exacte de ces alertes n'est documentée nulle part ; à revoir sur de vrais relevés.
- HP 66.80.xx (`hpFinisherCode()`, 1.0.5) : panne du module de finition, publiée sous le code « autre » avec son seul
  numéro. Nature intervention, famille `service` ; `interpret()` retire « hors ligne » (état ou alerte), qui n'en est que
  la conséquence. La ligne ouverte par une version précédente garde son début et change de nature au relevé suivant.
- `interpret()`, papier, « Intervention demandée » et « Hors ligne » : règles de la 1.0.6, plus bas.
- `heldStop()` : une ligne d'arrêt déjà ouverte continue tant que l'imprimante est arrêtée (`hrDeviceStatus` 5), même
  si une autre cause s'ajoute, et encore un relevé quand elle remarche (`printerstates.hr_device` = 5 au relevé
  précédent). Ce relevé-là ne crée aucune ligne d'arrêt et n'en met aucune en alerte.
- Un code appris depuis change la signature : `storeReading()` renomme la ligne ouverte sous l'ancienne (`before`),
  qui garde son début, son alerte et son « Solutionné ».

**Consommables complétés** (`Cartridgefill`) : un consommable que l'agent ne range pas (type 1 « autre », ou absent
de ses types) reçoit le nom que l'agent lui aurait donné (`wastetoner`, `drumblack`, `fuserkit`…) et la même valeur
(pourcentage, `WARNING` pour -2, `OK` pour -3), écrite directement dans `glpi_printers_cartridgeinfos` et notée dans
`cartridgefills`. Crochet `pre_item_purge` : quand `Glpi\Inventory\Asset\Cartridge::handle()` (vu dans la pile
d'appel) efface une ligne que l'agent n'a pas envoyée et qui est au plugin, `$item->input = false` annule la
suppression. Crochet `pre_item_update` : une ligne que l'agent se met à remonter cesse d'être au plugin. Note sous
l'onglet Cartouches (`post_show_tab`) ; rapport « Ce que remonte chaque modèle » (`front/collect.php?report=models`).

**Onglet Alertes** : depuis la 1.0.6, les erreurs d'imprimantes sont une liste native (`Printerevent`, plus bas) ; leur
sourdine garde la nature `printer_error` (Alertes toner en modification). Nature `probe_update` (code 6, droit Déploiement), lues par `Priorityalert::getMachineAlerts()` ; sourdine
dans `prioritymutes` (entité lue sur `glpi_printers` ou `glpi_agents`), actions par
`ajax/printer_status_action.php`. Les noms d'entité sont lus en une requête (`Printerstatus::getEntityNames()`).

**Erreurs des sondes** (`Probeevent`, table `probeevents`). Le script tient une file `erreurs.json` (50 au plus ;
la même source et le même code se comptent : `count`, `first`, `last`), envoyée par `a=report` en début de passage,
avant `hello`, et vidée seulement si `received` égale le nombre envoyé. Textes du PC en cp1252 (Windows) ramenés en
UTF-8. Sources signalées par le PC : `lanceur` (`perl_absent`, `script_absent`, `script_crash`, `result_crash` —
PowerShell `Invoke-WebRequest` ou curl `-H @-` : la clé lue dans `sonde.key`, jamais sur une ligne de commande ;
détail = premières lignes de `sonde.err`, sinon fin de `sonde.log`), `script` (`exception`, `nouvelle_version`,
`fichiers`), `agent` (`injoignable` : `127.0.0.1:62354/status` ne répond pas, sauf `no-httpd`), `maj`
(`compte_rendu`, `compte_rendu_ok`), `releve` (`exception`, `envoi`), `connexion` (`injoignable`, enregistrée close :
on l'apprend au retour de la liaison). Côté GLPI : `maj/<cause>` sur un échec (`Probekey::recordResult`),
`maj/installeur` (installeur absent du serveur), `releve/module` (erreur de lecture « … perl module needs to be
installed » ou « Can't locate … .pm »), `installation/pose|cron` (paramètres `sonde` et `sondecause` du compte rendu
d'installation), et les veilleurs de `watch()` (tâche `PrintgestionRaccordements`, toutes les 10 minutes) :
`serveur/silence` (`last_contact` de plus de `STALE_DAYS` jours), `maj/sans_compte_rendu` (`update_state` = `sent`
depuis plus de 2 h), `releve/absent` (`status_asked` — première demande depuis le dernier relevé reçu — d'il y a plus
d'une heure, sans relevé depuis). Une seule erreur ouverte par sonde, source et code (`raise()` compte une
occurrence de plus) ; fermeture par `onHello()` (`previous_ok` → `lanceur` et `script/exception|fichiers` ;
`agent_up` → `agent` ; script à jour → `script/nouvelle_version` ; tout passage → `serveur`), `onStatus()`
(`releve`), `recordResult()` (`maj`), `onEnroll()` (`installation`), `closeAll()` au retrait. Une erreur notée sur le
seul nom du PC est rattachée à son agent dès qu'il est connu ; l'agent purgé laisse son historique à sa clé
(`Probeevent::detachAgent()`). La vue des
sondes porte `probe_error` / `probe_error_label` (option de recherche 74008), mis à jour à chaque ouverture ou
fermeture et au recalcul. Tables et colonnes créées à la première requête (`Schema::ensureLate()`, gardé
en cache) : une base déjà en 1.0.3 n'a pas besoin d'être réinstallée. Rien ne remonte d'exception : `report` répond
toujours en JSON (`ok` faux si rien n'a pu être écrit, et le PC garde alors sa file), et une erreur d'enregistrement
ne fait jamais échouer `hello`, `status` ni `result`. Fermetures et codes ajoutés : « 1.0.3 (suite) ».

**Ne plus remonter** (`Printerexclusion`, table `printerexclusions`, `front/exclusion.php`). Une règle
`RuleImportAsset` par imprimante (`uuid` `printgestion_exclusion_<id>`, en tête par `moveRule`) : critères `serial`
(sinon `mac`, première adresse utilisable de ses ports) **est** la valeur, et `itemtype` **est** `Printer` ; action
`_ignore_import`. L'imprimante passe à la corbeille (`Printer::delete()`), la couverture est recalculée. GLPI
Inventory ne fait plus l'inventaire réseau d'une imprimante à la corbeille ; une découverte la retrouve, et la
règle refuse l'import (`RefusedEquipment`). « Remonter à nouveau » : règle et refus retirés, puis
`Printer::restore()` ; quand une autre imprimante hors corbeille porte le même numéro de série (`findActiveTwins()`,
bulle dans la liste), la règle part seule et l'imprimante reste à la corbeille. Restauration native : crochet
`pre_item_restore` (`onPrinterPreRestore()`, refusée pour une imprimante exclue en double, `input` vidé comme GLPI le
prévoit), puis `item_restore` (règle retirée) ; une purge garde la règle. Entretien par
la tâche des raccordements : règle absente ou altérée reposée, règle orpheline retirée, refus répétés élagués.

**Banc grande échelle** (GLPI 12, 2 500 imprimantes, 300 clients, 300 sondes, 2 000 postes, 600 tâches, 50 000
situations ; requêtes comptées, prod estimée à 0,3 ms la requête) :

| Traitement | Requêtes | Estimé prod |
|---|---|---|
| Passage d'une sonde (`hello`), nuit et relevé dû / de jour | 5 / 4 (+ 1 : ses erreurs en cours) | 6 ms / 1 ms |
| Relevé d'une sonde (8 à 9 imprimantes), situations ouvertes / rien de neuf | 93 / 54 | 53 ms / 34 ms |
| Imprimantes en alerte, tout le parc (`listAlerts`) | 2 (194 avant les noms d'entité groupés) | 1 ms |
| Onglet Alertes complet | 7 | 49 ms |
| Colonne État de 2 500 imprimantes / d'une sonde | 2 / 2 | 47 ms / 5 ms |
| Onglet « Erreurs et alertes » d'une imprimante, 13 mois | 3 | 7 ms |
| Santé de la configuration (sondes) / sondes à regarder | 2 / 1 | < 20 ms |
| « Ce que remonte chaque modèle » | 5 | 0,17 s |
| Purge quotidienne | 2 | 1 ms |
| Réinventaire d'une imprimante, plugin actif / désactivé | 302 / 295 | — |

**Essais réels** : Windows Sandbox (Windows 11 24H2, sans winget) — fichier unique d'installation et fichier de
retrait pilotés par leur fenêtre (automatisation de l'interface Windows), réinstallation par-dessus, passages en SYSTEM
par la tâche, puis une sonde « d'avant » (GLPI Agent 1.20 officiel et ancienne tâche mensuelle) : « Poser le script de
sonde » retire la tâche mensuelle sans mettre à jour, « Mettre à jour maintenant » fait la **vraie montée 1.20 →
1.21** en SYSTEM, configuration de l'agent identique avant et après, compte rendu « Mise à jour réussie » ; échec
provoqué (cause « Error 1316. … » remontée, agent toujours en service) ; clé refusée après retrait. WSL Ubuntu 24.04
neuve — fichier unique d'installation, `cron.d`, installation sans cron, consigne, **vraie montée 1.20-1 → 1.21-1**
(installeur Perl officiel, `00-install.cfg` inchangé, `cron.monthly` retiré), fichier de retrait ; SNMP v2c et v3
SHA/AES contre `snmpd` (v3 seulement avec `libcrypt-rijndael-perl`). Banc : snmpsim pour sept imprimantes (bourrage,
panne, entretien, capot, SNMP v3 SHA/AES avec les identifiants de GLPI, mode local avec la communauté de la ToolBox,
imprimante éteinte qui ne bloque pas les autres), capture rejouée à l'identique, historique qui suit le transfert
d'entité et part avec la purge, valeur de l'agent qui reprend la main sur une ligne ajoutée ; GLPI 11 et GLPI 12.
Erreurs des sondes : sur les deux PC, service GLPI Agent arrêté, agent introuvable, script de sonde cassé (code 25
sous Windows en tâche planifiée, 255 sous Linux), GLPI coupé par le fichier `hosts` — chacune signalée, puis
refermée une fois réparée ; sur le banc, veilleurs, module Perl absent, compte rendu d'installation, envois abîmés.
Ne plus remonter : vrais inventaires réseau (`\Glpi\Inventory\Request`) refusés par numéro de série et par adresse
MAC, imprimante purgée qui ne revient pas, restauration native, règle supprimée à la main puis reposée.

### 1.0.3 (suite) : sondes sûres, relevé à l'heure, commandes à distance, tickets, envois et facturation

**Schéma posé à la première requête** (`Schema::ensureLate()`). Ce qui est arrivé après la première publication du
numéro est déclaré deux fois : dans `Schema::TABLES` (installation neuve) et dans `LATE_TABLES` (`probeevents`,
`printerexclusions`, `errorfrequencies`, `probecommands`, `autotickets`, `printerratehistories`), `LATE_COLUMNS`
(`[table, colonne, définition]`, `ensureColumn()`) et `LATE_ENUMS` (`agentalerts.type` reçoit `probe_error`,
`alerts.alert_type` reçoit `early_install` ; `ensureEnumValue()` : `MODIFY COLUMN` avec la définition complète).
`plugin_init_printgestion()` l'appelle à chaque requête : une lecture du cache de GLPI (`getLateCacheKey()` : nom de la
base + md5 des trois listes, gardé un jour ; une liste qui change revérifie) une fois tout posé, sinon la base. Puis
`ensureIndexes()` et `lateData()` : `Notify::upgradeLevelTag()` (`level_tag`),
`Notify::upgradeTemplates()` (`default_templates`), `NotificationTargetAgentalert::install()`
(`probe_error_notification` : notification `probe_error`, inactive), `CronTask::Register()` de
`PrintgestionAutoTickets` (`autotickets_task`) ; 1.0.6 : `alert_columns` (colonnes par défaut des Alertes toner), `link_mail_style` (mails du lien) ; 1.0.7 : `mail_style` (présentation de tous les mails). Chaque étape est jouée **une fois par base** : son identifiant entre
dans `late_data_done` (`Config`, contexte `plugin:printgestion`, `LATE_DATA_KEY`, liste séparée par des virgules,
effacé par `uninstall()`), écrit seulement quand une étape vient de réussir ; une étape faite n'est pas rejouée à
chaque fin du cache (une notification supprimée par l'administrateur n'est pas recréée par là). Un échec est
journalisé (contexte `schema`), l'identifiant n'est pas noté : reprise au contrôle suivant. Rejouer une étape :
retirer son identifiant du repère.
Rend faux si quelque chose manque (droits de la base) : journalisé, le reste du plugin marche ; les classes testent
`ensureLate()` ou `fieldExists()` avant de lire une table ou une colonne nouvelle. « Mettre à jour » (et
`plugin:install --force`) l'appelle avec `$force = true`, sans lire le cache. `Probeevent::ensureSchema()` n'est plus
qu'un appel à `ensureLate()`.

**Protocole de `front/probe.php` (script 3).**

| Appel | Le PC envoie | GLPI répond |
|---|---|---|
| `a=hello` | `computer` (nom lu à ce passage : `COMPUTERNAME`, `scutil --get ComputerName`, sinon `hostname` court), `platform`, `asset`, `agent`, `deviceid`, `sonde` (révision), `sonde_sha` (SHA-256 du script en place), `night`, `previous_ok`, `files_ok` (`etat.json` écrit à ce passage), `agent_up` ; `probe_only` = 1 pour vérifier une adresse | `ok`, `endpoint` (`getEndpointUrl()` : URL du serveur + `/plugins/printgestion/front/probe.php`), `target`, `check` ou `update` (version, `sha256`, `size`, `file`, `addlocal`), `status` (`due`, `printers` — id, ip, identifiants SNMP —, `interval`, `chunk` = 100), `sonde` (`version`, `sha256`, `size`) quand le script du PC diffère, `commands` (`id`, `cmd`, `printer`). Avec `probe_only` : `ok` et `endpoint` seulement, rien n'est écrit ni remis |
| `a=status` | `readings` (un morceau), `part`, `parts` (1 à 100), `seconds` ; sur le dernier morceau : `total`, `read_total`, `modules` (module Perl absent → ses adresses, 20 au plus) | `ok`, `printers` (lectures reçues), `read`, `refused`. Corps vide, de plus de 4 Mo ou mal formé : `{"ok":false,"error":"releve illisible"}`, rien n'est rangé ni daté |
| `a=cmdresult` | `id`, `ok`, `output` (2 Mo au plus), `error` | `ok` ; seulement une commande de cette clé, remise et sans résultat (un doublon ou un retard répond `ok` sans rien changer) |
| `a=report` | `events` (file `erreurs.json`, ou signalement de secours du lanceur) | `ok`, `received` = lignes écrites ou ignorées (illisibles). Une ligne lisible que la base refuse lève une exception : `{"ok":false,"error":"enregistrement impossible"}`, et le PC garde toute sa file |

Morceau intermédiaire : `Probekey::touch()` (dernier contact) seulement ; dernier morceau : `recordStatus()` avec
`total` et `read_total`, puis `Probeevent::onStatus($probe, $readings, $modules)`. Le PC compare `printers` au nombre
de lectures du morceau : différent → `releve/tronque` ; refus → `releve/envoi`. Le journal n'écrit l'action demandée
que réduite à `[a-z_]` et 20 caractères.

`Probekey::hello()` : `findAgent()` cherche le deviceid dans l'entité de la sonde et ses sous-entités seulement
(`getSonsOf()`), puis le nom du PC ; agent trouvé → les autres clés du même agent (pose précédente sous un autre nom)
sont supprimées et leurs erreurs passent à celle-ci (`Probeevent::moveToKey()`). 1.0.4 : ce ménage
(`dropGhosts()`) ne se fait plus que pour un PC reconnu par son deviceid ; le nom ne cherche plus que dans l'entité
exacte de la clé. `enroll` remplace les clés de même
entité et même nom qui n'ont pas d'agent, ont le même agent ou se taisent depuis `STALE_DAYS` jours, et toutes celles
du même agent ; un autre PC vivant du même nom garde la sienne. Sonde sans imprimante à relever (aucune dans sa
couverture, ou sans agent) : `status_asked` remis à NULL, erreurs `releve` refermées. Script proposé quand la révision
du serveur est plus haute ou que `sonde_sha` (64 hexadécimaux) diffère de `getScriptSha()`.

**Relevé à l'heure.** `Collectfrequency::getErrorHoursForEntity()` : table `errorfrequencies` (entité unique,
`hours` parmi 1, 2, 3, 4, 6, 12, 24, auteur, dates), sinon l'ancêtre le plus proche qui a une ligne, sinon 1 ;
`saveErrorForEntity()` (bouton `save_error_frequency` de `front/collectfrequency.php`, droits Déploiement et
configuration en modification ; trace dans l'historique de l'entité ; « Comme l'entité parente » = ligne supprimée).
`Printerstatus::getPrintersForProbe($agents_id, $max_age, 300, &$none)` : couverture en cache, adresse IPv4,
`printerstates.date_reading` plus vieille que le rythme moins 15 minutes (`STATUS_MARGIN`), jamais lues d'abord puis
les plus anciennes, 300 au plus (`STATUS_MAX_PRINTERS`). `receive()` : états et lignes ouvertes de tout le morceau lus
en une requête chacun ; une ligne toujours signalée et sans changement va dans `$seen`, puis `date_seen` en paquets de
500 ; `supplies_hash` (sha1 de la table des consommables lue) : `Cartridgefill::apply()` seulement quand il change.
Côté PC : 20 minutes de lecture au plus (`$STATUS_BUDGET`), envoi par morceaux de `chunk`.

**Script 3** (`SONDE_VERSION` = 3).

- `secure_dir()` : sous Windows, seulement si `whoami /user /groups` porte S-1-5-18 (SYSTEM), S-1-16-12288 ou
  S-1-16-16384 (intégrité élevée ou système) — `can_secure()` — : `icacls /setowner *S-1-5-32-544`, puis
  `/inheritance:r /grant:r *S-1-5-18:(OI)(CI)F *S-1-5-32-544:(OI)(CI)F *S-1-5-32-545:(OI)(CI)RX`, à chaque passage ; une
  fois par jour (`etat.json`, `secured_at`) et à l'enregistrement, chaque fichier : propriétaire Administrateurs et
  `/reset` (héritage du dossier), sauf `sonde.key` (`protect()` : SYSTEM et Administrateurs, sans héritage, même
  condition). Linux, macOS : `chmod 700` du dossier. Le lanceur `.cmd` repose les droits du dossier avant tout (même
  test des SID) ; la pose (`Probeinstall`) aussi, et efface `.pl.new`, `.pl.old`, `sonde.retour`, `erreurs.json`,
  `sonde.err` et `maj\`.
- Début de `run` : `.pl.new` restant effacé ; `sonde.retour` présent → `sonde_refusee` = `sonde_new_sha`, marque
  effacée.
- `fetch_new_script()` : GET `a=sonde` vers `.pl.new` ; code ≠ 200 → `script/nouvelle_version` ; téléchargement
  interrompu (en-têtes `X-Died`, `Client-Aborted`) ou taille ≠ `size` → `script/telechargement` ; SHA-256 ≠
  `sha256` → `script/empreinte` ; `perl -c` (liste d'arguments, sans shell ; sortie dans `.pl.new.verif`) en échec →
  `script/compilation`. Refusé : `.new` effacé. Accepté : `sonde_new_sha` noté dans `etat.json`. Une offre dont le
  SHA vaut `sonde_refusee` n'est plus demandée.
- `follow_endpoint()` : `endpoint` reçu différent de celui de `sonde.cfg` (http ou https, sans espace ni guillemet) ;
  un essai par jour au plus pour une même adresse (`endpoint_try`, `endpoint_tried`) : `hello` avec `probe_only` vers
  la nouvelle adresse ; réussi → écrite dans `sonde.cfg` (sinon `script/fichiers`), sinon l'ancienne reste. Nom du PC
  changé → écrit dans `sonde.cfg`.
- `request()` : une redirection 301, 302, 303, 307 ou 308 est suivie une fois, même méthode et même corps,
  seulement vers le même hôte ; une réponse qui n'est pas du JSON est journalisée une fois (ses 200 premiers
  caractères).
- `hello` en échec : code 4xx autre que 403 → `connexion/refus`, sinon `connexion/injoignable` ;
  `hello_failures` ≥ 3 (`$FAILURES_SIGNAL`) → code de sortie **251**. Horloge reculée : un écart absolu de plus de
  26 h compte comme une nuit manquée.
- Commandes (`run_commands()`, 5 minutes au plus par passage, `$COMMAND_BUDGET`) : `test` (`read_printer()`, rendu en
  JSON), `capture` (`capture_text()`), `journal` (300 lignes de `sonde.log`, 40 de `sonde.err`), `agent_now` (GET
  `http://<httpd-ip, sinon 127.0.0.1>:<httpd-port>/now` ; 403 → `httpd-trust`), `agent_restart` (Windows
  `Restart-Service` du service `glpi-agent*`, macOS `launchctl kickstart -k system/com.teclib.glpi-agent`, Linux
  `systemctl restart glpi-agent || service glpi-agent restart`, puis `agent_idle()` cinq secondes après). Résultat
  par `a=cmdresult`, textes Windows ramenés de cp1252.
- Mise à jour de l'agent : `maj/` supprimé puis recréé par le script (`File::Path::remove_tree`) ; `no-httpd` dans la
  configuration de l'agent : état inconnu, installation faite quand même ; taille contrôlée (`incomplete`) ; commande
  non écrite → `files` ; Windows 1618 → `msi_busy`, 3010 ou 1641 → `reboot` (résultat `busy`, version revérifiée la
  nuit suivante) ; aucun code d'installeur (PC redémarré, éteint) → `interrupted` : `busy` deux fois de suite, `failed`
  à la troisième (`maj_cut`, `maj_cut_to` dans `etat.json`, effacés par une installation réussie) ; l'installeur n'est effacé que s'il est dans `maj/`. Interface locale de l'agent : `httpd-ip` (sauf
  0.0.0.0) et `httpd-port` de sa configuration, sinon 127.0.0.1:62354.

**Enregistrement (`a=enroll`).** `front/probe.php` lit d'abord le jeton sans le consommer :
`PluginPrintgestionProbekey::isExpectedPc()` compare le nom du PC (et l'identifiant de l'agent) à ceux de la sonde pour
laquelle le fichier a été fait ; un autre poste reçoit 409 « autre poste », le jeton reste valable. Un PC déjà enrôlé
envoie sa clé (`X-PrintGestion-Key`) : si elle appartient au même agent, il est accepté quel que soit son nom. Côté PC,
`enroll_sha` (empreinte du jeton, `etat.json`) reconnaît un fichier déjà utilisé. Fichiers Windows : verrou nommé
`Global\PrintGestion-GLPI-Agent`, commun à l'installation, au retrait et à la pose ; Linux et macOS :
`buildShellLockLines()`. Pendant une mise à jour (tâche en cours et dossier `maj`), la pose s'arrête avant toute
écriture ; l'installation et le retrait attendent (`shellWaitProbeLines()` sous Linux et macOS).

**Codes de sortie et lanceurs.** Script : **0** passage normal, **250** erreur déjà confiée à la file, **251** GLPI
injoignable depuis perl trois passages de suite, **10** installeur vérifié et prêt (seulement si `maj/commande.cmd`
ou `maj/commande.sh` existe). Lanceur (`printgestion-sonde.cmd`, `.sh`) : `.pl.new` présent → le `.pl` copié en
`.pl.old`, le `.new` mis en place, drapeau « nouveau » ; puis `run`. Après une mise en place, un code hors 0, 250, 251
et 10 → `lanceur/retour_arriere` signalé, `.pl.old` remis, `sonde.retour` posé, `run` rejoué aussitôt (une fois) ;
sinon `lanceur/script_crash`. 251 → `lanceur/connexion_perl`. Signalement : PowerShell `Invoke-WebRequest` en
cmdlets seulement (passe en mode de langage restreint ; plus de `-ExecutionPolicy Bypass`), curl avec `-K` sur un
fichier `signal.curl` du dossier de la sonde, effacé ensuite (la clé jamais sur une ligne de commande), corps fait
par `JSON::PP` en ASCII, sinon à la main ; transmis = réponse avec `received` ≥ 1. Linux : `umask 077`, `flock -n` sur
`lanceur.lock`. Le lanceur Linux et macOS est `/var/lib/printgestion/printgestion-sonde` (700, root) : `cron.d`
(`7,37 * * * * root …`, `@reboot root sleep 300; …`) et la plist (`ProgramArguments` = le lanceur seul,
`StartInterval` 1800, pas de `RunAtLoad`) l'appellent. Pose macOS : `bootout`, attente de la fin
(`launchctl print system/com.printgestion.sonde`, 20 × 0,5 s), `bootstrap` (second essai 2 s après, sinon `load`),
puis `launchctl kickstart system/com.printgestion.sonde`. `/usr/local/sbin/printgestion-sonde` est retiré par la pose
et par le retrait. Même attente dans `pg_relancer_agent()` (`Agentdeploy`, relance de GLPI Agent sous macOS). Le
lanceur n'arrive qu'avec une pose : une sonde qui a pris le script 3 d'elle-même garde son lanceur d'avant (sans
retour en arrière, et qui signale un code 251 comme `lanceur/script_crash`).

**Erreurs des sondes (suite).** Codes nouveaux : `script/telechargement`, `script/empreinte`, `script/compilation`,
`lanceur/retour_arriere`, `lanceur/connexion_perl`, `releve/tronque`, `connexion/refus`. `onHello()` referme :
`serveur/*`, `installation/*` et `lanceur/connexion_perl` à tout passage ; `lanceur/*` (sauf retour en arrière) et
`script/exception` par `previous_ok` ; `script/fichiers` par `files_ok` (à défaut, `previous_ok` d'un script d'avant) ;
`lanceur/retour_arriere` et `script/nouvelle_version|telechargement|empreinte|compilation` seulement quand `sonde_sha`
est celui du serveur (à défaut, la révision) ; `agent/*` par `agent_up`. `receive()` ignore un `releve/envoi` dont
`last` est antérieur à `status_date` (relevé rangé, réponse perdue). `onStatus()` referme
`releve/absent|envoi|exception|tronque`, et `releve/module` quand aucun module ne manque. `watch()` : erreurs notées sur le seul nom du PC
rattachées par roulement (`date_mod`, 200 par passage) ; clé sans agent et `last_contact` de plus de 30 jours
(`ORPHAN_KEY_DAYS`) : erreurs refermées, clé supprimée, journalisé. `Cleanup::forAgent()` : `Probekey::detachAgent()`,
`Probeevent::detachAgent()`, `Autoticket::forgetItem()` — plus de révocation ; `onHello()` rattache les erreurs sans
agent de la clé dès qu'il est retrouvé (`syncView()`). `Probekey::getProblems()` et `Priorityalert` lisent aussi
`Probeevent::getOpenWithoutAgent()` : une entrée par clé, ou par nom de PC dans l'entité ; carte d'identifiant 0, sans
menu (ni page de sonde ni masquage). `showForAgent()` : toutes les erreurs ouvertes (`getOpenByAgents()`), puis
l'historique borné.

**Sondes en erreur : alerte et mail.** `Agentalert::refreshProbeErrors()` (tâche `PrintgestionRaccordements`, dix
minutes) : par agent (ou par clé sans agent), la plus ancienne erreur ouverte ; plus vieille que
`_printgestion_probe_error_hours` (Configuration → Inventaire → Agent cleanup, liste native
`Dropdown::showFromArray()` de `getProbeHoursChoices()` ; 0, 1, 2, 4, 8 ou 24 ; 2 par défaut) →
alerte `agentalerts` de type `probe_error` (`printers_id` porte l'identifiant de la clé quand il n'y a pas d'agent),
close quand plus rien n'est ouvert. Notifiée si `_printgestion_notify_probe_errors` (Non par défaut) : événement
`probe_error` de `NotificationTargetAgentalert`, une notification par sonde ; balises `##agent.name##`,
`##agent.url##` (page de la sonde, sinon l'onglet Alertes filtré sur les sondes), `##alert.entity##`,
`##alert.datebegin##`, `##errors.count##` et la boucle `##FOREACHerrors##` (`##error.where##`, `##error.why##`,
`##error.since##`, 20 au plus). Notification « Print Gestion - Erreur rencontrée sur une sonde » créée inactive,
destinataire l'administrateur de GLPI (`install()` à l'installation et à la mise à jour, et une fois par base par
`lateData()` ; plus au premier besoin : supprimée par l'administrateur, elle ne revient pas).

**Commandes à distance** (`Probecommand`, table `probecommands`, `front/probecommand.php`). `request()` : commande de
`getCommands()` — `test` et `capture` avec une imprimante de la couverture de la sonde qui a une IPv4
(`Printerstatus::getProbePrinter()`), `journal`, `agent_now`, `agent_restart` —, Déploiement en modification, entité
de l'agent, clé de sonde existante, 5 au plus en `pending` ou `sent`. `takePending()` (dans `hello`) : `expire()`
d'abord, puis au plus 5 `pending`, adresse et identifiants relus (imprimante plus suivie → `failed`), passées en
`sent`. `recordResult()` : seulement une `sent` de cette clé ; texte ramené en UTF-8, 2 Mo au plus (`MAX_OUTPUT`).
`expire()` (aussi par la tâche des raccordements) : `pending` de plus de 2 jours → `expired`, `sent` de plus d'une
heure → `failed`, lignes de plus de 30 jours effacées. 1.0.4 : `expire()` ne tourne plus que dans la tâche des
raccordements (`takePending()` ne remet jamais une commande de plus de 2 jours) ; la sortie est vidée à 30 jours
(`OUTPUT_DAYS`), la ligne gardée douze mois ; chaque demande et chaque issue écrivent `Log::history` sur l'agent. `?download=id` : Déploiement en lecture et entité ; fichier
`sonde-<agent>-<commande>[-imprimante-<id>]-<date>.<json|snmprec|txt>`, `X-Content-Type-Options: nosniff`. Carte
(`showForAgent()`, sous les erreurs de la sonde) : les 10 dernières ; 1.0.4 : les plus anciennes (douze mois)
repliées dessous, sans relire leur sortie, et le journal rapatrié affiché du plus récent au plus ancien.

**Tickets automatiques** (`Autoticket`, table `autotickets`, réglages en JSON dans `configs.autoticket_settings`,
`DEFAULTS`). `collect()` : `printerevents` ouverts passés en alerte (`date_alert`) de nature `service`,
`maintenance`, `blocking`, plus vieux que le délai ; `agentalerts` ouverts `printer_silent` et `agent_silent` ;
`probeevents` ouverts (`date_begin` avant le délai), par agent ou par clé. Sujets `printer:<id>`, `probe:<agent>`,
`probekey:<clé>` (ticket sans élément lié). `run()` : un épisode ouvert par sujet (colonne générée `open_lock`) ;
sujet nouveau → `Ticket::add()` (« [Print Gestion] … », type, urgence, catégorie, élément lié — l'imprimante, ou
l'ordinateur de l'agent —, groupe attribué par `_actors`, `_auto_import` comme les tickets récurrents de GLPI : ni
rédacteur ni demandeur pris dans la session, champs obligatoires d'un gabarit de ticket sans effet), dans la limite de
`max_per_run` (le reste : « en attente du passage suivant ») ; problème nouveau → `ITILFollowup` à `users_id` = 0 ;
sujet disparu → `closeEpisode()` : ticket ni supprimé, ni résolu, ni clos → `ITILSolution` (`users_id` = 0,
`_disable_auto_assign`) si `solve` et aucun suivi ni tâche d'un `users_id` > 0, sinon un suivi ; la tâche jouée en
mode GLPI pendant la page d'un utilisateur ne met donc rien à son nom ;
`end_action` (`solved`, `followup`, `none`, `deleted`). Un épisode ne se ferme que quand son sujet disparaît : un
ticket résolu ou supprimé à la main n'en rouvre pas. `Guard` : avec `blocks_orders` = 0, les tickets d'`autotickets`
ne comptent pas comme « ticket récent » (le plus récent d'un technicien compte encore). Tâche `PrintgestionAutoTickets`
(5 minutes ; posée par `Reminder::install()`, `lateData()` une fois par base et l'enregistrement de la carte allumée) ;
journal « Tickets créés : … — problèmes ajoutés en suivi : … — épisodes terminés : … (résolus : …) — en attente du
passage suivant : … — erreurs : … ».

**Ne plus remonter (suite).** `isGenericSerial()` : moins de 5 caractères, un seul caractère répété, ou une valeur de
remplissage (`unknown`, `none`, `tobefilledbyoem`, `123456789`…) → la MAC sert. `findTwin()` : autre imprimante hors
corbeille, toutes entités, même `serial` ou même MAC de port → refus, qui la nomme. `Printer::delete()` refusé →
règle et ligne retirées, rien n'est changé (une exclusion veut toujours dire « à la corbeille »). `maintain()` : une
ligne dont l'imprimante n'est plus à la corbeille (restaurée hors du plugin) → `forget()` : règle et ligne retirées,
historique de l'imprimante, avertissement journalisé.

**Toner → livraison.** Réglages `Config::TONER_SETTINGS` (colonne → `[défaut, minimum, maximum]` ; colonne absente =
défaut ; `readTonerSettings()` : un réglage absent du formulaire garde sa valeur), carte `showTonerSettingsCard()`.

- `Alert` : le cycle part de la dernière hausse d'au moins `detection_delta` (20 % codés en dur avant) ou d'une pose
  plus récente (`install_resets`, `loadInstalls()`) ; rendement : mesuré (3 points du cycle au moins) > `historical_yields`
  du même toner sur le même `counter` (`bw`, `color`, `total` ; une ligne sans compteur ne sert jamais à un toner
  C/M/Y) > moyenne du modèle (`model_yield_min_cycles`) > capacité > `default_color_pages_per_cartridge` (C/M/Y, s'il
  n'est pas nul) ou `default_pages_per_cartridge` ; l'estimation vieillit (niveau en direct plus bas et plus récent ;
  inventaire passé depuis le relevé : pages imprimées depuis retirées, d'après le compteur du dernier inventaire
  — `live_counters`, `Tonerreading::latestCounters()`, une requête par paquet —, et les jours ne comptent qu'à partir
  de cet inventaire ; sans inventaire depuis, jours écoulés retirés ; dernier rythme gardé) ; `estimate_source` et
  `readings_age` dans `alertview` (âge du dernier inventaire, ou du dernier relevé manuel pour une imprimante sans
  sonde, 35 jours au moins ; seuil `readings_stale_days`). Niveau sans % (`state_alerts`) : WARNING de l'inventaire
  (toner et encre seulement : -2, « inconnu », est permanent sur beaucoup de bacs, tambours et kits),
  et alertes « consommable » de `printerevents` (12 et 1104-1106 presque vide, 13 et 1101-1103 vide, `B:noToner`,
  `B:lowToner`) rattachées à l'emplacement (`matchEventSlot()` ; créé `tonerCOULEUR` s'il manque ; bac de récupération
  ignoré) ; `LEVEL_LOW_STATE`, `LEVEL_EMPTY_STATE`, jamais de % ni de jours. Toner seulement sur les codes du toner
  (`TONER_ONLY_CODES` 1101-1106, `TONER_ONLY_SIGNATURES`) ou un libellé qui le dit (toner, encre, cartouche, ruban) :
  une alerte 12 ou 13 sur des agrafes, un kit, un bac, le papier ou le four ne devient jamais un toner noir
  (`supplyKind()`) ; développeur rattaché par sa couleur. `suspect_no_auto` : niveau figé suspect ou relevés arrêtés
  (`readings_age`, `Alert::isDoubtful()`) : ni mail ni proposition, la ligne reste à l'écran. `state_install_detect`
  (`Cartridgehistory::detectStateInstalls()`, tâche quotidienne, avec `state_alerts`) : expédition `delivered` sans
  `level_at_alert` (commandée sur l'état), lecture de l'imprimante (`last_inventory_update`,
  `printerstates.date_answer`) postérieure à la livraison et de moins de `STATE_FRESH_DAYS` (2) jours, plus aucun
  état bas et, chiffré, au moins `STATE_INSTALL_MIN_LEVEL` (50) % → posée par le chemin d'une pose détectée,
  journalisée. Anti-doublon des 24 heures sur les alertes `mail_sent` = 1 seulement ; un mail « toner bas » parti pour
  au moins un destinataire est noté parti (`isDigestSent()`, avertissement journalisé), seul un envoi entièrement
  manqué est repris. Pose détectée : en une transaction (`Cartridgehistory`), veille et « niveau figé » forcé levés
  (`onInstall()`) ; pose détectée et pose confirmée le même jour : la plus ancienne ouvre le cycle
  (`combineInstalls()`).
- Pose avant l'envoi (`early_install_alert`) : pose détectée sur une expédition `pending` → commande gardée, ligne
  `alerts` de type `early_install` (une par commande) ; carte de code 7 (`Priorityalert`) à la place de « Commande sans
  nouvelles » ; résolue au départ, à l'annulation, à la livraison directe, à la pose, ou par « Garder la commande ».
  Ligne `alerts` impossible à écrire (valeur d'énumération absente, SQL strict) : journalisée (contexte `expedition`),
  la commande est close comme posée, comme réglage coupé, sans faire échouer la détection.
- `Prioritymute` : `allowsForever()` faux pour `stale_order`, `late_delivery`, `early_install` (`mute_guard` ; menu et
  `ajax/priority_action.php`) ; `cleanup()` après le recalcul horaire (`selectObsolete()`) : problème réglé
  (`mute_auto_clear`), problème plus récent que le masquage, échéance, toner devenu critique alors qu'il ne l'était pas
  au masquage (`toner_status`), ancien masquage définitif sur ces trois natures. Erreurs d'imprimante et sondes jugées
  seulement module Déploiement allumé.
- Expéditions : `Expedition::reconcileOrphanSlots()` (tâche quotidienne, `orphan_slot_days`) : absence continue de
  l'emplacement (`slot_missing_since`, posé au premier passage qui ne le voit plus, effacé dès qu'il revient ; sans la
  colonne, rien n'est jugé ; imprimante qui ne remonte rien, rien n'est conclu), rattachement ou clôture seulement
  après `orphan_slot_days` jours d'absence : un inventaire incomplet ne rattache ni ne ferme rien ; `Delivery` :
  livraison annoncée plus de `delivery_date_tolerance_days` jours avant `date_shipped` → `tracking_warning` (« GLS
  annonce une livraison le …, avant le départ enregistré le … : numéro de suivi d'un autre colis ? Rien n'a été
  constaté. », nom du transporteur par `carrierName()`), aucun constat ;
  `Publictracking` : `public_tracking_max` par passage, numéros connus puis les moins récemment lus
  (`public_checked_at`), numéro inconnu relu après 1, 2, 4 puis 7 jours (`public_misses`, `public_next_at`) ; GLS
  « retour à l'expéditeur » → avertissement, l'emporte sur « livré ». Fenêtre d'édition (`ajax/edit_expedition.php`) :
  transporteur et numéro exigés au départ (sauf « Autre »), suivi remis à zéro au changement, mail « Suivi de colis » au
  passage « En attente » → parti ; `date_delivered` et `date_installed` posées au passage dans le statut seulement
  (réenregistrer une expédition livrée ou posée ne les déplace pas : une date de pose déplacée ferait repartir le cycle
  de la cartouche).
- `Purchaseorder` : `send_planif`, `send_courtesy` gardés avec la commande ; `followups_sent` réservé une fois (après
  un renvoi réussi aussi : `resend_followups`) ; `courtesy_queued` : courtoisie mise en file (`queuednotification`),
  `courtesy_done` note les contacts servis. Un mail de courtoisie en échec est signalé à l'auteur de la commande, pas
  refait plus tard ; un passage interrompu n'est pas repris (réservation `followups_sent`).
- `Notify` : balise `levelpercent` (« 45 % », « niveau non chiffré ») ; `level` vaut « ? » sans pourcentage ;
  `upgradeLevelTag()` remplace `##printgestion.level##%` par `##printgestion.levelpercent##` dans tous les gabarits du
  plugin (toutes langues, sujet, texte, HTML), retouchés compris, une fois par base (`lateData()`, `level_tag`).

**Facturation.** `Billingcounters` (nouvelle) : pages d'une partie de période — total = le plus grand de
`total_pages`, N&B + couleur, impressions + copies ; couleur = la plus grande des deux sources ; N&B = total −
couleur —, début = dernier relevé avant la partie (à défaut, quelle que soit la partie — imprimante neuve, même après
une coupure — : premier relevé dedans), fin = dernier relevé jusqu'au dernier jour, 23:59:59 compris ; baisse tolérée
100 pages ou 2 %. Relevés lus autour de la période (`PrinterCostsTab::getReadingsForPrinters()` : 90 jours avant,
`LOOKAHEAD_DAYS` = 31 jours après ; le détail seulement si une partie est coupée, si le compteur baisse avant le
départ, entre départ et fin ou après la fin, ou s'il manque la couleur, `needsDetail()`). `classify()` sur toute la
série : à chaque chute, jusqu'à `ANOMALY_MAX` (2) relevés trop bas ou trop hauts écartés (`anomaly`), au-delà vraie
chute, remise à zéro comptée de part et d'autre (`pagesOf()`) ; le dernier relevé de la période est ainsi jugé avec
ceux d'après. Relevé sans couleur écarté (`billing_skip_partial`). Saut (`isJump()`, rythme `dailyBefore()` sur les
90 jours d'avant, depuis la dernière remise à zéro) ; `end_unconfirmed` quand le saut tient dans le dernier relevé
(`last_step`) et qu'aucun relevé ne suit (`confirmed`) ; `reset_before` seulement quand le relevé de départ est plus
bas que celui qui le précède (une remise à zéro plus ancienne n'est plus signalée). `Billing` : parties coupées aux
changements d'entité (historique `glpi_logs`, option 80 ; `billing_split_entity`), au début et à la fin de chaque
contrat lié (`Contractrate::contractBoundaries()`) et aux changements de tarif (tarifs de chaque contrat lié, tarif
propre) ; contrat choisi partie par partie : `visibleFrom()` (contrats de l'entité de ces jours-là, ou d'une parente
s'ils sont récursifs ; aucun → les contrats liés, `contract_entity`), puis `chooseContract()` sur la partie (en cours
le dernier jour, sinon le dernier en cours ; un contrat qui a un tarif en vigueur le premier jour, `ratedOn()`,
l'emporte) ; parties voisines de même entité, même contrat et mêmes tarifs réunies ; `no_rate` (contrat de ces jours
sans tarif ni tarif propre : jamais 0 € en silence), `contract_change` (information) ; relevés lus et mesurés par
paquets de 500 imprimantes, oubliés avant le paquet suivant. `Period::monthsInForce()` (prorata, intervalles de
contrats fusionnés, 4 décimales ; `billing_prorate_price`) ; coupé, `monthsCoveredInPart()` : chaque mois compté une
fois, dans la partie qui contient sa fin. `flags`, `flags_text` (8 000 caractères au plus, `FLAGS_TEXT_MAX`),
`last_reading` dans `billing_view` (`flagLabels()`, `flagText()` : la bulle d'une partie et la colonne « À vérifier »
des exports donnent ses dates), chaque ligne arrondie une fois ; vue par client : motif limité aux
`CLIENT_FLAGS_MAX` (20) premières imprimantes, « … et N autres » ; filtre client = `getSonsOf()` dans les entités
actives ; imprimante à la corbeille comptée si elle a été relevée. Cache invalidé par les crochets `Contract_Item`
(ajout, purge), `Contract` (`pre_item_update` des dates, de la reconduction, de l'entité et des sous-entités, corbeille, restauration), `Printer`
(corbeille, restauration), transfert, `Entityscope` (changement d'entité), et par l'enregistrement de la
configuration, d'un tarif ou d'un relevé manuel. `Contractrate` : `date_start`, `date_end`, `closed_by` ;
`planAdd()` : un ajout termine la veille ce qui est en vigueur ce jour-là pour son type (« Les deux » : les trois) et
s'arrête lui-même la veille d'un tarif déjà prévu qui le remplacera (« Les deux » seulement par un « Les deux » à
venir, N&B ou couleur par un tarif à venir du même type ou « Les deux ») ; `planDelete()` : une suppression ne
rouvre que les tarifs dont `closed_by` est le sien. `Printerrate` : `date_start` ; la version précédente part dans
`printerratehistories` jusqu'à la veille ; une date antérieure à la version en cours la corrige ; aucun jour changé à
partir de max(date, aujourd'hui) : rien n'est écrit, historique intact (`saveFor()`, `$unchanged`, « Tarif
inchangé »), sauf si ces montants sont ceux d'un changement encore à venir et que la date est plus tardive : il est
repoussé (`planDelay()`). Un enregistrement remplace les changements prévus après sa date ; `proposal()` donne les
montants et la date proposés par la fenêtre, et le changement d'après, qu'elle annonce (contrat choisi :
`contractProposal()`, le dernier choix, automatique compris). Tarif et prix du contrat s'enregistrent séparément (un champ à null n'est pas
touché) : `stretch()` donne les dates d'un montant, pas celles de la version entière ; `planChange()` rejoue les versions à partir de la date, jour par jour, donc un tarif antidaté n'avance pas le
forfait ; écriture en une transaction, en SQL direct (`CommonDBTM::update()` prend 0 pour null). `Billingexport` (vue par imprimante) : total de chaque client et total des clients
en SOUS.TOTAL, chacun sur une seule plage. `Billingview` : lignes cochées gardées par imprimante et début de partie
(`lineKey()`, `filterSelection()`). `Billingschedule` : `missedDates()`, `billing_catchup_max` périodes par passage,
la plus ancienne d'abord, arrêt au premier échec ; pendant ce rattrapage, chaque envoi range comme `date_next`
l'échéance suivante de la même série (`stepDate()` avec le jour de la date prévue au début du passage) ; accès au
client et à toutes ses sous-entités. `Manualreading` : `reading_date`, `source` (`technician`, `client`),
`warnings` ; `billing_require_color` ; champ couleur proposé dès que `isColorPrinter()` (toner couleur connu ou pages
couleur déjà comptées), dans la fenêtre comme sur la page du client.
`Readingrequest` : `batch_id` (un mail par contact, adresses comparées sans casse), `warnings` et `date_warned`
(anomalie signalée une fois), `clientreading_day` (0 à 28).

**Mesures.** Le banc ci-dessus précède le relevé par roulement, les commandes à distance et les tickets automatiques :
`hello` y ajoute la recherche des clés fantômes (agent trouvé), l'entretien et la remise des commandes et la lecture
des imprimantes dues, et le relevé d'état gagne le préchargement par morceau. À remesurer avant de citer des chiffres.

### 1.0.4 : sonde dans la bonne entité, clé et journal des sondes, gros parc

**Aucun changement de structure de base** : ni table, ni colonne, ni index, ni tâche automatique
nouvelle. Les états nouveaux vivent dans `glpi_configs` (contexte `plugin:printgestion`) ou dans le cache de GLPI.
Une seule reprise de données (`Schema::lateData()`, une fois par base) : les gabarits des mails des sondes jamais
modifiés passent au format groupé par entité.

**Le cas d'origine** (noms fictifs : CABINETDEMO et CABINETDEMO SIEGE, entités sœurs sous REVENDEUR DEMO). Sonde
installée depuis CABINETDEMO (qui porte le TAG) : PC, agent, plages IP, tâches et raccordement y sont. Les imprimantes
et leur contrat sont dans CABINETDEMO SIEGE. La découverte ne filtre pas l'entité : elle met à jour les fiches de la
sœur par numéro de série. L'inventaire réseau, lui, ne relève rien : GLPI Inventory ne garde dans une plage que les
imprimantes de l'entité de la plage ou de ses ancêtres (`marketplace/glpiinventory/inc/networkinventory.class.php`,
`restrict_to_task_entity` = 1, identique en 1.6.12 et 1.7.0), alors que les cibles directes `{"Printer":id}` d'un
job ne sont pas filtrées par entité.

**Une seule règle d'entité** (`inc/entityscope.class.php`), utilisée par la couverture (`Agentsetting::
computeCoverage()`), par `Collectsetup::classify()` et par la carte « Sonde responsable » (`Printeragent`) ; les trois
règles différentes d'avant ont disparu.
- `inventoryReaches($range_entities_id, $printer_entities_id)` : vrai si l'imprimante est dans l'entité de la plage
  ou une de ses ancêtres, comme GLPI Inventory.
- `probeReaches(…, $seen)` : en plus, une imprimante d'une entité **strictement** mère (racine, revendeur) n'est
  confiée qu'à une sonde qui l'a vue : ligne trouvée, sans niveaux ou en attente de niveaux dans un raccordement non
  abandonné de cette sonde, ou import fait par cet agent (`getSightings()`). Sinon la plage d'un client ramasserait
  les imprimantes de la racine qui ont la même adresse privée.
- Imprimante d'une entité fille, à une adresse de la plage, qu'aucune sonde ne relève : hors de la couverture, mais
  gardée à part (`computeCoverage($below)`, cache `below`). Le script de la sonde lit son état
  (`Agentalert::getScriptPrinters()`) et son alerte « jamais inventoriée » reste ouverte. Couverture inconnue (calcul
  en cours ailleurs, aucune copie : `isCoverageUnknown()`) : la sonde ne reçoit ni liste vide ni « Etat ».
- `relation($from, $to)` : `same`, `ancestor`, `descendant`, `sister`, `other` (position de `to` vue de `from`) ;
  `relationLabel()` (« même entité », « entité mère », « entité fille », « entité sœur », « autre entité », au
  pluriel au besoin) et `relationAscii()` pour le PC.
- `isDirectTarget($printers_id, $task_entities_id, $agents_id)` : cible directe d'un job d'inventaire réseau, pour
  cette sonde seulement.
- `getInventoryJobs()` : jobs et plages de GLPI Inventory indexés par agent et par plage, lus une fois par requête,
  sans `LIKE` ; arbre des entités lu une fois (`getAncestors()`).
- `zeroReason($agents_id)` : `null` si la sonde a de quoi relever ; sinon `code` (`no_range`, `no_task`,
  `other_entity`, `no_snmp`, `no_printer`), `text` (écran, noms des entités masqués sans droit,
  `entityLabel()`), `short` (numéros d'entités seulement, en ASCII, pour le PC), `range_entities`,
  `printer_entities`. Analyse gardée `ZERO_CACHE_TTL` (10 min) ; la version courte envoyée au PC, une heure
  (`printgestion_probe_zero_<agent>`). `forgetZeroReason()` efface les deux, appelée après un déplacement, une cible
  directe ajoutée ou retirée, la configuration et la vérification d'un raccordement.

**La couverture** ne compte que les jobs d'inventaire réseau des tâches actives, applique `probeReaches()` (sauf pour un
job non restreint à l'entité de sa tâche), ne garde que les imprimantes qui ont un identifiant SNMP, et ajoute les
cibles directes de la sonde. Le reste (dichotomie sur les plages, ordre des sondes) ne change pas.

**Déplacer la sonde** (`inc/probemove.class.php`, `front/probemove.php`). `canMove($agents_id, $target)` : module
Déploiement, droit `deploiement` UPDATE, agent qui est une sonde (`isProbe()` : utilisé par Print Gestion ou porteur
d'une clé de sonde), droits natifs `entity` UPDATE, `transfer` READ, `computer` UPDATE, `agent` UPDATE, et toutes les
entités dans l'entité active. `moveAccess()` distingue une entité seulement hors de l'entité active (`ACCESS_ACTIVE` :
message et bouton POST natif vers `/Session/ChangeEntity`, structure complète) d'une entité hors du profil
(`ACCESS_NO`, `profileCovers()`). Les droits de GLPI Inventory (`plugin_glpiinventory_iprange`,
`plugin_glpiinventory_task`, UPDATE) sont vérifiés par l'aperçu et à chaque étape. Source (`detectSource()`) :
entité du déplacement interrompu, sinon de son dernier raccordement, sinon de sa clé, sinon de l'agent.
- L'aperçu est le plan exécuté : six étapes, lignes, blocages, droits manquants, avertissements. Sa `signature` est
  revérifiée au clic (`hash_equals`) : un plan différent n'est pas lancé. Les avertissements (dont
  `lostPrinters()` : imprimantes relevées aujourd'hui que la cible n'atteindra plus) n'entrent pas dans la
  signature.
- Étape 1, `stepTag()` : `decideTag()` (pure), refus `agent_no_tag`, `tag_elsewhere`, `tag_shared`,
  `target_tag_used`. Avant d'écrire, `transferPreflight()` refait les contrôles de l'étape 2. Écriture dans une
  transaction, la source remise à `NULL` par `Entity::update(['tag' => 'NULL'])` (pas une chaîne vide), puis
  relecture. `repairTagRule()` passe une règle « … (Print Gestion) » de `/^(.*)$/` à `/^(.+)$/` (historique de la
  règle, ligne au journal) ; une règle sans ce nom n'est jamais touchée. Elle n'est appelée qu'ici, à
  l'enregistrement d'un TAG, par `activateTagRule()` et par `createTagRule()` (règle déjà là), sous `canActivateTagRule()`
  (`canCreateTagRule()` dans `createTagRule()`) : aucune reprise de données ne la joue, la mise à jour du plugin seule laisse l'ancienne
  règle telle quelle.
- Étape 2 : `Transfer::moveItems()` avec `TRANSFER_OPTIONS` (tout écrit : les valeurs par défaut du cœur suppriment ce
  qui est lié), entité relue (le cœur peut annuler en silence), puis `glpi_agents.entities_id`, que le transfert ne
  touche pas. `inspectTransfer()` bloque sur les liens saisis à la main (`is_dynamic` = 0 : logiciels, licences,
  `Asset_PeripheralAsset`, contrats, documents, certificats, tickets venus d'ailleurs) ; les liens dynamiques passent.
- Étapes 3 et 4 : écriture directe dans `glpi_plugin_glpiinventory_ipranges`, `…_tasks`, `…_taskjobs` (GLPI
  Inventory refuse de modifier une tâche active, `task.class.php`), nom repris par `renameForTarget()` ;
  `restrict_to_task_entity` relu inchangé. Cibles directes devenues inutiles retirées par `Directtarget::remove()`.
- Étape 5 : raccordements, `probekeys`, `probeevents`, `probecommands`, alertes de sonde, `autotickets`, vue des
  sondes, comptes rendus d'installation (`glpi_configs`), dans une transaction, puis recomptés.
- Étape 6, `stepRelaunch()` : `releaseTasks()` puis `forceRunning()` des tâches d'inventaire réseau actives (celles
  de la sonde et celles des raccordements dont la découverte est finie), `date_inventory_prepared` posé avant la
  vérification (pas de second réveil de l'agent), raccordements `triggered` et `closed` revérifiés (un `closed` dont
  des imprimantes attendent de nouveau la sonde repasse `triggered` ; un `closed` dont la découverte n'est plus connue
  de GLPI Inventory garde ses résultats), `invalidateCoverageCache()`, `forgetZeroReason()`,
  `Collectview::rebuild()`, commande `agent_now` mise en file (une commande déjà en attente sert). Aucun appel réseau
  vers le PC. Le suivi ne compte que les états de job créés après le repère `jobstates_from`.
- État : clé `probe_move_<agent>` de `glpi_configs`, JSON écrit directement (pas d'historique de la valeur) ; verrou
  par sonde (`lockName()`). `resume()` repart de l'étape en erreur (« Reprendre à l'étape N ») ; « Oublier » efface l'état
  sans rien défaire. Plusieurs sondes, choix du TAG : « 1.0.5 ».
- Crochet `ITEM_TRANSFER` : `Probemove::onTransfer()` appelle d'abord `Billing::onTransfer()`, puis, pour un
  `Computer` qui porte une sonde, ajoute le message « Terminer le déplacement de la sonde ».
- Journal : `raccordementlogs`, `Log::history` (deux entités, agent, ordinateur, plages, tâches), `printgestion.log`
  (contexte `probemove`).

**Relever quand même** (`inc/directtarget.class.php`, `front/directtarget.php`). Ajoute `{"Printer":"<id>"}` aux
`targets` du job d'inventaire réseau de l'assistant pour la sonde du raccordement. `getCandidates()` : `ELIGIBLE`,
`REFUSED` (raison), `TARGETED`. Garde-fous revérifiés à l'écriture : vue par cette sonde (adresses du raccordement),
pas à la corbeille, numéro de série non vide, non générique, unique corbeille comprise, identifiant SNMP, entité sans
transfert d'office, pas déjà relevée par une autre sonde non muette (couverture en cache), droits `deploiement` et
`printer` UPDATE, entités du raccordement et de l'imprimante visibles, tâche présente et active. `afterChange()` : `forceRunning()`, `verify()` du
raccordement lancé ou terminé, `resetInventoryCache()`, `forgetZeroReason()`, couverture invalidée. Le retrait annule
ce qui était préparé pour l'imprimante. `countEligible()` et `getUrl()` servent au bandeau du raccordement.

**Raccordement** (`inc/raccordement.class.php`, `inc/raccordementdetail.class.php`).
- `closeIfDone()` : statut `closed` quand plus rien n'attend la sonde (vérification manuelle, automatique, tâche) ; la
  tâche ferme aussi les raccordements lancés depuis plus d'un jour sans attente, et revérifie une fois par heure les
  raccordements fermés qui ont encore des lignes « Trouvée, niveaux en attente » (`waiting_inventory`, 20 par
  passage).
- `wrong_entity` s'affiche « Dans une autre entité » (orange). `showWrongEntityBanner()` sépare les fiches d'avant le
  raccordement (`date_creation` < déclenchement), celles arrivées avec lui, celles à la corbeille de l'entité ou d'une
  entité mère (`bannerGroups()`, calcul seul, testé sans base) ; boutons `Probemove::getMoveUrl()` (`moveSuggestion()` :
  toutes dans une seule autre entité, aucune fiche restaurable à la corbeille à portée ; `countLostByMove()` = 0 ;
  `canMove()`) et `Directtarget::getUrl()` (`countEligible()` > 0). « Ramener ici » et « Restaurer » ne sont promis que
  si toutes les fiches du groupe ont le bouton (`after_adoptable`, `trash_restorable`, `trash_up_restorable`).
- `countLostByMove()` : imprimantes que les raccordements de la sonde relèvent par leurs plages, déjà dans GLPI avant le
  raccordement, et hors de portée depuis la cible. Plus de zéro : aucun écran ne propose d'aller vers cette cible
  (bandeau, « Relever quand même », carte « Sonde responsable », « La faire venir ici »).
- `getMoveBalance()` / `moveBalance()` (calcul seul, testé sans base) : `lost` (relevées, hors de portée depuis la
  cible), `before` (celles des `lost` d'avant le raccordement), `gained` (« Dans une autre entité », à portée de la
  cible). `isLosingMove()` : `before` > 0 et `lost` >= `gained` → `Probemove::planBalance()` bloque l'étape 1, à
  l'aperçu comme au lancement (« transférez-les d'abord »). Fiches créées par le raccordement seul (`before` = 0) : pas
  proposé si `lost` >= `gained`, mais possible à la main (« Déplacer vers une autre entité… ») ; l'aperçu dit ce qui ne
  sera plus relevé.
- « Ramener ici » : `Transfer::moveItems()` (options du profil « complete », lieu gardé), entité relue.
  `adoptRefusal()` : `sister` (toujours : fiche rangée dans une entité sœur), `other` et `descendant` (fiche d'avant
  le raccordement), `ancestor` (fiche d'avant le raccordement ; à la corbeille, restaurée sur place), `duplicate`
  (numéro de série porté par une autre imprimante hors corbeille, modèles exclus : ni « Restaurer » ni « Ramener
  ici », avant contrat, lieu, cartouches et droits ; `Printerexclusion::getSerialHolders()` par lots de 500, puis
  `findActiveTwins()`, comparaison sans majuscules ni espaces finaux ; espaces de tête et accents pas rapprochés,
  numéros génériques écartés par `isGenericSerial()`), `contract` et
  `location` (contrat ou lieu rangé dans l'entité actuelle, invisible depuis celle du raccordement), `cartridges` (au
  moins une cartouche enregistrée sur l'imprimante), `rights` (imprimante UPDATE, `transfer`, multi-entité,
  restauration). `adoptPrinter()` revérifie tout au clic (formulaire forcé : refusé, fiche inchangée). Après un
  « Ramener ici » réussi, `releaseTasks()` des tâches d'inventaire.
- Étape 5, `getBlockReason()` : une ligne relevée hors de l'entité du raccordement (entité mère, cible directe) est
  bloquée avant le clic.
- Gros parc (page) : nombres par résultat comptés par la base, adresses lues une fois, équipements, niveaux,
  contrats, lieux, cartouches, numéros de série en double et noms d'entité lus en une fois ; `verify()` n'écrit que
  les adresses qui changent.

**Version de GLPI Inventory** (`Collectsetup`). `checkVersion()` ne bloque qu'en dessous de
`GLPIINVENTORY_MIN_VERSION` ; au-dessus de `GLPIINVENTORY_TESTED_VERSION`, `unverified` (note bleue pour
l'administrateur, « Jamais confirmée par le réel » dans la carte Santé). `noteVersionSeen()` note une fois
(`glpiinventory_seen_version`) la date de première détection et le dernier état de job ; `getRuns()` garde la date
du dernier relevé réussi (`ok_dates`) ; `verify()` et `confirmInventoryVersion()` (tâche des raccordements, requête
bornée : journal OK d'une tâche « Print Gestion · », après la détection, imprimante avec niveaux) appellent
`markInventoryVersionValidated()` (`glpiinventory_validated_versions`). Carte Santé en attendant : « Actif, version
X : pas encore confirmée par un relevé. » `Dependencies::inventoryPlugin()` liste aussi
les tables tasks, taskjobs, taskjobstates, taskjoblogs, ipranges, ipranges_snmpcredentials, agentmodules et les
méthodes `forceRunning` et `cancel`.

**Messages** : « Rien ne remontera pour l'instant » pour les contrôles `inventaire`, `glpiinventory`, `dependances`,
`cron` seulement ; « Collecte incomplète » orange avec les nombres, rouge seulement si l'inventaire est désactivé ou
si GLPI Inventory est installé mais inactif (`Collect::getPrerequisitesState()`) ; version d'agent épinglée en
information ; onglets de sonde (`getTabNameForItem()`) seulement sur un agent qui est une sonde. Une sonde se
reconnaît selon l'usage, par quatre règles (le module d'inventaire réseau seul ne suffit pour aucune) :
- `Probe::getProbeAgentIds()` : liste des sondes, leurs tuiles et les alertes « sonde sans contact » ; clé de sonde,
  au moins une imprimante collectée, ou agent utilisé par un raccordement ou une tâche de collecte Print Gestion ;
- `Agentsetting::isProbeForTabs()` : les trois onglets de la fiche Agent ; mêmes critères (clé, couverture,
  `isUsedByPrintgestion()`) ;
- `Probe::isUsedByPrintgestion()` et `isProbeAgent()` : règle d'import « seulement les imprimantes » (`Probefilter`),
  type « Sonde imprimantes » posé sur le PC (`mark()`, `markAll()`) et inventaire allégé (`isReducedDevice()`) ;
  raccordement ou tâche de collecte Print Gestion seulement, plus strict ;
- `Probemove::isProbe()` : déplacement ; agent utilisé par Print Gestion ou porteur d'une clé de sonde.

**Clé de sonde** (`Probekey`).
- Crochets `item_add` / `item_update` sur `Agent` → `onAgentChange()` : clé sans agent et vivante, rangée dans
  l'entité de l'agent ou une entité mère, même nom court, correspondance unique (`agentForUnlinkedKey()` : agent de
  l'entité exacte, ou d'une sous-entité dont la fiche ordinateur est née après la clé, une heure de marge ; jamais
  depuis la racine). Le crochet ne supprime aucune clé.
- `findAgentByName()` : entité exacte de la clé, deviceid rempli et différent écarté. `findAgentByComputer()` reçoit
  le deviceid. Dans `hello`, un deviceid différent de celui de l'agent rattaché fait passer la clé à l'agent du PC
  (même deviceid, dans l'arbre de l'entité), erreurs ouvertes comprises (`moveKeyEvents()`). La clé suit l'entité de
  son agent.
- Réponse d'`enroll` : `entite`, `agent`. Chaque `hello` : bloc `etat` (`agent`, `entite`, `suivies`, `raison`,
  `texte`), raison tirée de `zeroReason()['short']`. `describe()` : « Script enregistré à hh:mm, rattachement au
  prochain passage » pour une clé encore sans agent. `lastPassText()` : `probekeys.last_contact` et l'adresse.
- Clés refusées : `probe_refused_keys` (40 au plus, 30 jours), ligne de journal une fois par clé et par heure.
  `canAdopt()` : `config` et `deploiement` UPDATE ; `front/probekey.php` (CSRF natif) ; même PC (deviceid, sinon nom)
  et sonde sans clé ou muette depuis `ADOPT_SILENCE` (2 h).
- Installeurs : `Agentdeploy::takeInstallerSlot($asked_now, $catch_up, $overdue)`, quota `INSTALLER_QUOTA` (20)
  par `INSTALLER_QUOTA_WINDOW` (600 s), compté sous verrou dans le cache ; « Mettre à jour maintenant »
  (`$asked_now`) passe toujours, compté dans la tranche ; cache illisible : place donnée ; rattrapage de jour (`catchup` = 1) refusé hors
  de 0 h–7 h serveur, sauf sonde en retard (`isCheckOverdue()`, 2 jours) ; `catchup` = 0 (3 h à l'heure du PC) passe à
  toute heure du serveur.

**Script de sonde** (`resources/sonde/printgestion-sonde.pl`, `SONDE_VERSION` 4 inchangé : le PC reprend le script
retouché par la comparaison d'empreinte). `cmd_run` attend son tour d'abord (0 à 600 s, déterministe depuis la clé,
par pas de 5 s, interrompu par une pose : `enrolled_at`), puis lit clé, configuration et `etat.json`. `spread_wait()` :
attente seulement dans les 600 s qui suivent :07 et :37 (heure du PC), quel que soit le lanceur (tâche, démarrage du
PC, lancement à la main) ; aucune au premier passage (`last_hello` absent), dans l'heure qui suit l'enregistrement
(`enrolled_at`), ni sous macOS. Fin du relevé comptée depuis
l'heure d'avant l'attente (20 min, plancher 5 min). `trouble_on()` / `trouble_off()` : un ennui noté à son début, une
fois par jour, et à sa fin avec le nombre de passages ; `note_state()` : ligne « Etat » au changement de signature ;
`daily_summary()` : bilan de la veille. Marque `maj/telechargement.encours` pendant un téléchargement ; dossier `maj`
retiré après une réussite. Nouvelles tâches Windows : `RandomDelay` `PT10M`. Champs nouveaux facultatifs des deux
côtés (ancien script avec nouveau serveur, et l'inverse).

**Commandes à distance** : ligne gardée douze mois, effacée en une seule requête (pas par paquets : petite table),
sortie vidée à 30 jours ; `expire()` seulement dans la tâche des raccordements (nombre refermé dans
`printgestion.log`) ; `Log::history` sur l'agent à chaque demande et chaque issue.

**Gros parc, côté serveur.**
- Couverture (`Agentalert`) : `preheatCoverage()` dans `PrintgestionRebuildAlerts` (chaque minute), recalcul quand la
  copie a plus de `COVERAGE_CACHE_TTL` (600 s) ou change de génération (`invalidateCoverageCache()`) ; copie gardée
  `COVERAGE_KEEP` (7 jours) et servie pendant le calcul ; au-delà de `COVERAGE_MAX_AGE` (1 200 s), une requête
  recalcule si le verrou est libre. `getCachedCoverage()`, `computeAndStoreCoverage()`, `invalidateCoverageCache()`
  gardent leur nom.
- Schéma (`Schema::ensureLate()`) : contrôle sous verrou, refait tous les 7 jours plus un délai au hasard (jusqu'à un
  jour) ; pendant une revérification, les autres requêtes continuent ; repère absent, attente de 5 s au plus.
- `Collectfrequency::applySchedule()` : une tâche due sans aucune cible, constatée deux fois à 10 minutes d'écart au
  moins, est repoussée d'une période, `IDLE_DEFER_MAX` (2 h) au plus.
- `Collect` : plus de `LIKE` sur `glpi_plugin_glpiinventory_taskjoblogs` ; résultat imprimante → date et sonde en
  cache, lignes nouvelles lues par la clé primaire, relecture complète une fois par jour.
- `Logger::throttled()` : une ligne par clé et par période, avec le nombre de lignes tues ; relevés d'état résumés par
  demi-heure ; carte Santé : rotation native `circularlogs`.
- Budget de temps dépassé (`Printerstatus`) : une imprimante non essayée garde son état et ses alertes, et passe en
  tête du relevé suivant.
- Panne du cron (`Agentalert`, `cron_outage`) : coupure de plus d'une heure datée par le témoin, temps de panne hors
  délai. Six heures perdues ou plus (`CRON_GRACE_MIN`) : ensuite aucune alerte « imprimante muette » pendant au moins
  24 h (`graceUntil()`). Arrêts qui se répètent (`mergeOutage()`) : même épisode, 3 jours de grâce au plus
  (`CRON_GRACE_MAX`). `notifyPending()` /
  `planNotifications()` : un mail par entité ; au-delà de 10 entités, un résumé à l'entité commune seulement si
  `Notification::getNotificationsByEventAndType()` y trouve une notification active. Balises nouvelles :
  `##FOREACHprobes##` (`##probe.name##`, `##probe.entity##`, `##probe.host##`, `##probe.version##`,
  `##probe.lastcontact##`, `##probe.since##`, `##probe.errors##`, `##probe.url##`), `##probes.count##`,
  `##probes.more##`, `##printers.more##`, `##errors.more##`, `##printer.entity##`, `##error.probe##` ; listes
  bornées à 200 lignes.

**Gros parc, pages et stockage.**
- Pages Sondes et Imprimantes collectées (`Collectview`, `Agentview`) : dernier calcul servi ; demande posée au-delà
  de 75 minutes ou par « Recalculer maintenant » (`ajax/collect_rebuild.php`, POST), traitée par
  `PrintgestionRebuildAlerts` même module toner coupé ; état interrogé toutes les 15 s (`ajax/collect_status.php`) ;
  sans prise en charge au bout de 90 s, l'écran lance le calcul une fois ; avertissement à 5 minutes. Verrou : un seul
  calcul à la fois. Les deux vues remplacées dans une seule transaction (`DELETE`, pas `TRUNCATE`).
- `Agenttoken` : listes rangées dans la configuration (`readList()`, `writeList()`) bornées à `MAX_VALUE_BYTES` (60 000
  octets), une écriture trop grosse est refusée, jamais coupée. Les clés d'installation ont leur table depuis la 1.0.5.
- `PluginPrintgestionPurge` : paquets de `BATCH` (5 000), `TIME_BUDGET` (20 s) par passage, jamais de boucle sans
  fin ; relevés toner, états d'imprimante, erreurs de sonde, demandes de relevé ; `raccordementlogs` au-delà de
  `RACCORDEMENT_LOG_DAYS` (365) par `PrintgestionSnapshotReadings`, module toner allumé ou non.

**Tests sans base ajoutés** (déclarés dans `ci.yml`) : `test_entityscope.php`, `test_regle.php` (scénario
MAIRIEEXEMPLE / CABINETDEMO sur une base simulée), `test_probemove.php`, `test_probemove_run.php` (six étapes, coupure
à chaque écriture, reprise),
`test_sonde_cle.php`, `test_ecritures.php`, `test_doublons.php`, `test_sonde.php`, `test_textes.php`,
`test_grosparc.php`, `test_parcpages.php`, et `test_sonde_script.pl` (script de sonde joué avec une horloge simulée).

**Cette branche (GLPI 11)**, par rapport à GLPI 12 : `affectedRows()` au lieu de `getAffectedRows()` (purges, clés
d'installation, règle d'entité), `delete(table, [1])` dans les vues, en-tête `X-Glpi-Csrf-Token` sur le POST de
`ajax/collect_rebuild.php`, jeton CSRF du bouton « Passer en structure complète » par `Html::closeForm()`. Bornes de
GLPI Inventory : validée 1.6.12, série suivante 1.7.0 (GLPI 12 : 1.7.0 et 1.8.0).

### 1.0.6 : règles d'alerte, tableau des alertes d'imprimantes, mail du lien, graphique, Alertes toner

**Structure de base** : douze colonnes, dans les `CREATE TABLE` et dans `LATE_COLUMNS` — `configs.printer_jam_hours`,
`configs.gabarit_lien`, `configs.snooze_replaced_max_days` (90), `configs.companion_level` (25),
`installlinks.date_mail`, `installlinks.mail_error`, `printerstates.service_since`, `alert_snoozes.until_replaced`,
`alert_snoozes.level_ref`, `alert_snoozes.cleared_since`, `alertview.last_install`, `alertview.printer_levels`.
`Schema::VERSION` reste 1.0.0. Aucune tâche, aucun droit, script de sonde inchangé.

**Règles d'alerte** (`Printerstatus`). Une alerte veut dire que quelqu'un doit agir.
- Toujours `CAT_INFO`, jamais `date_alert` : familles papier, alimentation manuelle, format, bac de sortie plein ; « hors
  ligne » d'une imprimante qui répond (« En pause, mais joignable »). `gestureOf()` reconnaît les mêmes gestes dans un
  texte libre sans code normalisé ; un mot de panne l'emporte.
- `shouldAlert()` : bourrage et capot (`JAM_FAMILIES`) après `printer_jam_hours` (24), autre blocage après
  `printer_block_hours` (4), intervention et entretien tout de suite.
- « Intervention demandée » par l'état seul (`B:serviceRequested`), dans `interpret()` : imprimante en marche
  (`isRunning()`), information ; panne déjà lue, la ligne de panne suffit ; bourrage, capot ou pièce absente, la demande
  est expliquée et n'a pas de ligne ; papier, pareil pendant `SERVICE_HOLD` (48 h), puis une seule ligne « Intervention
  demandée depuis plus de 48 h ». Un consommable, un entretien, « hors ligne » ou un message inconnu n'expliquent
  jamais une demande.
- `printerstates.service_since` (`serviceSince()`) : début de la demande, gardé tant que l'imprimante la répète ; un trou
  de plus de `SERVICE_GAP` (50 h) sans relevé réussi la fait repartir. `READ_MARGIN` (15 min) : un relevé un peu en avance
  sur celui de la veille ne décale pas l'alerte d'un jour.
- `isErrorsUnread()` : l'état d'erreur s'est perdu dans une lecture par ailleurs bonne. Les lignes qui en viennent (`B:…`)
  restent ouvertes et la demande garde son début.
- `keptRequest()` : une ligne d'intervention continue si elle était là avant la cause, ou si elle dure depuis 48 h ; elle ne
  se ferme pas pour se rouvrir plus tard (pas de second ticket).
- `B:stopped` « Imprimante à l'arrêt » (blocage) : à l'arrêt sur un consommable ou un entretien critique, sans autre
  cause écrite. Reprend la ligne « Hors ligne » qu'une 1.0.5 avait mise en alerte.
- Âge d'une alerte égal au temps de marche : l'imprimante ne donne pas l'heure, le début est celui du relevé.
- `solve()` ignore les informations. `purge()` : `INFO_RETENTION_DAYS` 90 jours, le reste 365.
- Masquage (`Prioritymute`) : il ne tombe plus parce que l'imprimante ne répond plus.

**Tableau des alertes d'imprimantes** (`Printerevent`, `inc/printerevent.class.php`). Objet natif sur la table existante
`printerevents`, affiché par `Search::show()` dans la partie « Imprimantes » de `front/alerts.php`.
- Lecture seule : création, modification et suppression natives refusées. `canView()` porte tout le contrôle
  (`ajax/search.php` n'en fait pas d'autre) ; l'entité est restreinte par GLPI.
- État calculé, jamais écrit : `stateOf()` en PHP et son équivalent SQL pour le filtre (crochet `addWhere`), comparés
  par `test_printerevent.php`.
- `addDefaultWhere` écarte les imprimantes à la corbeille par un `IN (SELECT …)` **sans alias** : GLPI 12 retire sa
  pagination SQL dès qu'une sous-requête porte un alias. GLPI 11 lit toutes les lignes dès qu'un critère est posé : c'est
  pourquoi les informations ne sont gardées que 90 jours.
- Pas d'option « ID » : GLPI 12 en ferait la première colonne.
- Actions au clic droit (`Contextmenu`) et actions massives : même droit (`plugin_printgestion_dashboard` UPDATE) et même
  contrôle de l'imprimante, ligne par ligne, côté serveur.
- Pastille de l'onglet : nombre d'imprimantes à traiter, et non de lignes, plus les envois et les sondes.

**Mail du lien** (`Installlink`). `createFor()` puis envoi immédiat de l'événement `installlink_send`, gabarit
`configs.gabarit_lien`, balises `##printgestion.link##`, `##printgestion.client##`, `##printgestion.expires##`. Un échec est
rangé dans `mail_error` (jamais la clé du lien) et n'annule pas le lien ; **Renvoyer** seulement tant que l'adresse du lien
est dans la session. Contenu masqué dans la file native, comme le code. `getMailto()` n'existe plus.

**Modèles des deux mails au choix** (`Notify::CHOSEN_TEMPLATES` : événement → balise obligatoire). Deux listes natives dans la
carte « Rôles & notifications » (`Config::renderTemplateChoices()`). Rien en base côté plugin : le choix est le lien natif
`Notification_NotificationTemplate`, écrit par `Notify::setTemplate()`. Il rend la raison d'un refus : droits natifs
(`getTemplateLock()`), autre type, sans texte, balise absente d'une traduction. GLPI n'envoie qu'un modèle de mail par
notification : il ne reste que celui choisi. Le champ caché `template_shown_<événement>` évite qu'une page restée ouverte
défasse un choix fait ailleurs. `configs.gabarit_lien` et `gabarit_lien_code` ne servent qu'à la création.

**Présentation** (`templates/installlink_page.html.twig`). La page du client charge les feuilles de style de GLPI et n'emploie que ses
classes : aucun CSS du plugin, aucun script. **Le modifier = le renommer** : en production, GLPI garde un gabarit compilé sous
son nom et ne relit pas le fichier remplacé. Les deux mails ont, depuis la 1.0.7, la présentation de tous les mails du
plugin (§6.3).

**Graphique des cartouches** (`Tonerchart::withCurrent()`, pure). Le niveau lu à l'affichage est ajouté comme dernier
point, sans rien écrire : niveaux chiffrés seulement, daté du jour où il a changé, ignoré s'il est plus ancien que le
dernier relevé.

**Historique des cartouches** (`Tonerchart`, ancien « Graphique des cartouches »). La même fenêtre s'ouvre depuis Alertes
toner et la Facturation (vue par imprimante) : `renderForList()` la pose une fois dans la page, `pgTonerChart` la remplit
pour l'imprimante de la ligne et, depuis Alertes toner, met son toner en avant.
- Menu du clic droit : « Chargement… » tant que les actions des lignes ne sont pas lues, puis il se complète.
- Liste « Changements de cartouche détectés » : `mergeChanges()` (pure) réunit les hausses de `timeline()` et les poses de
  `cartridge_history` (détectées, ou envoi marqué « Posée »). Même toner à un jour près : une seule ligne. Elle s'affiche
  même sans aucune courbe.
- `installsFor()` et `ordersFor()` : entités de l'utilisateur seulement (imprimante passée d'un client à un autre).
- `canView()` : module toner allumé et imprimantes en lecture ; avec une imprimante, `Printer::can(READ)`.

**Tableau « Alertes toner »** (`Tonercell`, `Alertview`).
- Cellules par le crochet `plugin_printgestion_giveItem()`, qui passe la main à `Tonercell::giveItem()` (`Alertview`, et
  option 80 de `Printerevent` pour le client court). Texte simple hors écran (`onScreen()`) : exports lisibles.
- Options de recherche nouvelles : **19** « Tous les toners » (`printer_levels`, ni tri ni recherche), **20** « Changé le »
  (`last_install`), **21** « Commentaire » (lue à l'affichage, une requête par page). `transfer_info` (18) a son propre
  type d'affichage : le message du transfert est dans la bulle.
- `printer_levels` : tous les toners de l'imprimante, en JSON, sur chacune de ses lignes. `Tonercell::collect()` le
  compose pendant le recalcul, sans requête de plus. Vide jusqu'au premier recalcul : « — ».
- `last_install` : dernier changement détecté ou confirmé, rempli même si `install_resets` est coupé. Un changement vu par
  la sonde entre dans `cartridge_history` la nuit ; un relevé manuel, tout de suite.
- Tri des jours restants : crochet `plugin_printgestion_addOrderBy()`, `Alertview::daysOrderSql()` — lignes sans estimation
  à la fin, puis le niveau le plus bas.
- Colonnes par défaut (`Schema::DISPLAY_PREFERENCES`) : 2, 4, 19, 5, 20, 3, 6, 11. Les options 13, 15 et 16 n'y sont plus
  et restent au choix. Étape `alert_columns` de `lateData()`, une fois par base : une vue globale restée celle d'origine
  devient la nouvelle ; une vue globale réglée à la main reçoit 19 et 20 après le niveau ; une vue personnelle n'est jamais
  touchée. Un recalcul est demandé ensuite.
- `getShownColumns()` : « Transférée » (18) et « Commentaire » (21) s'ajoutent d'elles-mêmes quand l'utilisateur a
  quelque chose à y lire. `forcetoview` remplace les préférences de GLPI : on lui donne donc les colonnes de l'utilisateur,
  puis celles-là (avant, les siennes disparaissaient).

**« À surveiller » au seul pourcentage** (`Alert::isLowWithoutDays()`, réglage `companion_level`, 0 à 60). Toner (ni
tambour, ni kit) à ce niveau ou en dessous, jours restants absents ou pas fiables (`RELIABLE_DAYS`), aucun seuil propre à
l'imprimante qui décide : statut « À surveiller », avec le marqueur `watch_level`. Ce marqueur l'écarte du mail
« toner bas » et des demandes automatiques.

**Autres toners de la commande** (`Alertview::getCompanions()`, `renderCompanionChoice()`).
- Proposés : toner critique ou à surveiller, ou niveau ≤ `companion_level` avec au plus `COMPANION_MAX_DAYS` (60) jours
  restants, ou sans jours restants. Écartés : envoi ou verrou bloquant, veille, niveau douteux, cartouche inconnue, même
  cartouche qu'un toner déjà choisi, autre entité.
- Fenêtre « Commander » et « Commande du jour » (lignes « Bientôt ») : cases décochées, clés `imprimante|toner` dans
  `pg_also[]` (`also[]` en GET sur la page).
- `orderLines()` refait la liste côté serveur : un toner pris en charge entre-temps est retiré, avec un message, et le
  reste part. GLPI ne reçoit que les lignes cochées au départ.

**« Ne plus alerter jusqu'au remplacement »** (action `pg_snooze_replaced`, `Alert::snooze($slots, $days, true)`).
- La date limite est écrite au moment du geste (`snooze_replaced_max_days`, 15 à 365), avec le niveau (`level_ref`, NULL
  sans pourcentage). Refusée ligne par ligne si un envoi ou une demande est en cours.
- Fin, jugée à chaque calcul (`listAll()`), avant les verrous :
  - toner en pourcentage, `isReplaced()` : hausse d'au moins `detection_delta` au-dessus du niveau le plus bas depuis le
    geste, ou d'au moins `SNOOZE_MIN_RISE` (10) points si le toner n'est plus en alerte ;
  - toner sans pourcentage, `judgeState()` : ni vide ni presque vide depuis `STATE_FRESH_DAYS` (2) jours
    (`cleared_since`), par une lecture d'après le geste ; devenu chiffré : `STATE_INSTALL_MIN_LEVEL` (50 %) ou plus ;
  - pose détectée ou confirmée, `onInstall()` : toujours, même si `install_resets` est coupé.
- Date limite passée : l'alerte revient ; la bulle du statut dit « Remplacement jamais constaté depuis le … ».
- Verrou `Guard::REASON_SNOOZED`, jamais contournable : ni commande ni mise en demande avant « Réactiver les alertes ».
- Veille datée (`pg_snooze`) : elle ne bloque pas la commande. Avec `install_resets`, elle tombe à la pose, toner sans
  pourcentage compris.
- `processSnooze()` écrit et recalcule en groupe, puis appelle `itemDone()` une fois par résultat, avec la liste : passé
  5 secondes, GLPI y recharge la page.

**Notes de l'imprimante** (`Printernote`). Notes natives (`Notepad`, onglet « Notes ») : aucune table du plugin.
- Droits natifs des imprimantes : `READNOTE` (colonne, lien vers l'onglet), plus `UPDATENOTE` pour la fenêtre et l'action
  `pg_note`. Imprimantes de la page lues d'un coup (`Security::getPrinterCriteria()`, même règle que `canAccessPrinter()`).
- `process()` : une note par imprimante, même avec plusieurs lignes cochées ; toutes écrites avant le compte rendu, sinon
  GLPI rejouerait les lignes au rechargement. 5 000 caractères au plus.
- 1.0.7, `change()` : modifier et supprimer passent par la même action `pg_note`. Bouton `pg_note_do` =
  `update:<id>` ou `delete:<id>`, texte dans `pg_note_edit[<id>]`, date lue à l'ouverture dans `pg_note_seen[<id>]` : si
  la note a changé depuis, rien n'est écrit. Une seule imprimante à la fois, droits natifs `UPDATE` et `PURGE` de
  `Notepad`. `plainText()` rend NULL pour une note mise en forme : elle se modifie dans l'onglet « Notes ».
  `visible_from_ticket` est redonné à chaque enregistrement, GLPI l'éteint quand il manque.
- Cellule cliquable : `data-pg-ctx-run='<clé du menu>'`, gérée par `Contextmenu` (`shared.run`), qui lance l'action
  native du menu pour la ligne.

**Messages d'une action réussie** (1.0.7) : `Session::addMessageAfterRedirect(…, INFO)`. Jamais
`MassiveAction::addMessage()`, que GLPI affiche sous le titre « Erreur » : il est réservé aux refus. `orderLines()` rend
la gravité dans `level` (ERROR, WARNING quand la commande est partie avec une réserve, INFO).
- Facturation : vue par imprimante seulement, option **15** de `Billingview`, absente de l'export Excel et des envois
  programmés.

**Tests** (CI, sans GLPI) : `test_ecran_toner.php`, `test_historique.php`, `test_remplacement.php`, `test_un_envoi.php`,
`test_notes.php` ; `test_tonerchart.php` complété.

### 1.0.5 : lien d'installation, fichiers vérifiés, plusieurs sondes, TAG des sondes

**Structure de base** : trois tables (`installkeys`, `installlinks`, `tagrenames`), trois colonnes de `probekeys`
(`sonde_sha`, `sonde_due_sha`, `sonde_old_since`) et `configs.gabarit_lien_code`. `Schema::VERSION` reste 1.0.0 ;
`tagrenames` et les colonnes de `probekeys` sont aussi dans les listes `LATE_*` (posées sans « Mettre à jour » sur une
base déjà en service). Aucune tâche nouvelle. État nouveau de `glpi_configs` : `collect_asked_tasks`.

**Clés des fichiers d'installation** (`Agenttoken`, table `installkeys`).
- Un fichier emporte un **lot** de trois clés (`bundle` : `F…` fichier téléchargé, `L…` fichier d'un lien, `O…` clé isolée
  d'une consigne ou d'un retrait), une par usage : `pull` (installeur), `report` (compte rendu), `enroll`
  (enregistrement du script de sonde). `TTL` 7 jours. Seule l'empreinte SHA-256 est en base.
- Un seul PC : `reserve()` écrit le nom du premier qui s'en sert (`UPDATE … WHERE computer IS NULL`), comparé sans casse
  ni domaine. Ce PC-là peut
  reprendre l'installeur `PULL_MAX` (10) fois ; `consume()` compte **avant** l'envoi, sinon une clé se rejouerait en
  coupant la connexion. Le compte rendu ferme le lot (`closeBundle()`).
- `GRACE` (2 h) : `report` et `enroll` encore acceptés après la fin, sur le PC qui a réservé le lot.
- `judge()` (pure) donne l'état ; `isOutdated()` : TAG du lot différent de celui de l'entité, entité sans TAG,
  déploiement bloqué, installeur servi d'une autre version ou d'une autre empreinte.
- **Vérification à l'ouverture** : `agentpull.php?t=…&q=1&a=<fichier>&v=<version>&pc=<nom>`, toujours en 200
  `text/plain`, sans rien consommer. Première ligne : `PGCLE OK`, `PGCLE EXPIREE <date>`, `PGCLE UTILISEE <date>`
  (installation finie), `PGCLE EPUISEE` (dix récupérations sans aller au bout), `PGCLE AUTRE` (lot réservé par un autre
  PC), `PGCLE ANNULEE`, `PGCLE REFAIRE`, `PGCLE INCONNUE`. Dates dans le fuseau de GLPI, à défaut du serveur, jamais
  celui de l'utilisateur (`localDate()`). Toute autre première ligne compte comme « GLPI ne répond pas » : page de
  connexion, proxy, maintenance. Deux essais de 20 secondes ; sous Windows, « Vérification du fichier auprès de GLPI... » au bout
  de 2 secondes. Refus : raison et geste dans une fenêtre, bouton « Fermer », code de sortie 1, journal local
  (`refusalTexts()`, `buildWindowsCheckLines()`, `buildShellCheckLines()`).
- `importLegacy()` (hook d'installation) reprend les clés encore valables de `agent_pull_tokens`, puis supprime cette
  entrée ; un fichier de la 1.0.4 garde ses règles (une récupération, pas de vérification).
- `purge()` : 90 jours (`KEEP_DAYS`) après la fin ; d'ici là, un fichier relancé trop tard reçoit « expiré », pas
  « inconnu ».
- Fichiers de retrait et consignes d'une sonde (« Poser le script de sonde ») : inchangés, une clé isolée, une fois,
  sept jours. La clé d'enregistrement ne se ferme qu'après un enregistrement réussi (`close()`).

**Lien partagé avec le client** (`Installlink`, `front/installlink.form.php` pour le technicien, `front/installlink.php`
sans session pour le client).
- `createFor()` : droit `deploiement` READ et entité visible, comme le téléchargement. La clé du lien (48 caractères
  hexadécimaux) n'est jamais stockée : son adresse complète n'existe que dans la session de l'auteur (`SESSION_KEY`).
- Les neuf clés (trois usages, trois systèmes) sont **dérivées** de celle du lien (`deriveKey()`, HMAC SHA-256 de
  `printgestion|<usage>|<système>|<clé du lien>`, avec la clé de sécurité de GLPI pour secret) et inscrites en un seul
  lot : un seul PC, un seul système, et le même fichier peut être refait à l'identique sans rien garder en clair. Le lien
  seul ne permet pas de les calculer ; et tant qu'aucun fichier n'a été rendu, elles n'ouvrent rien (`isServed()`).
- Page du client (`respond()`) : un GET n'a **aucun effet** (les robots des messageries ouvrent les liens) ; seuls les
  boutons agissent, en POST. Sans script, `no-store`, `noindex` ; ni TAG, ni arborescence, ni adresse
  d'imprimante ; adresse mail masquée.
- Code : 6 chiffres, empreinte HMAC avec la clé du lien, `CODE_TTL` 15 min, `CODE_TRIES` 5, `CODE_WAIT` 60 s,
  `CODES_MAX` 10 par lien. Un essai est compté avant d'être jugé. Un bon code donne une clé de déblocage d'une heure
  (`UNLOCK_TTL`), portée par la page ; `DOWNLOADS_MAX` 30 fichiers. **Aucun chemin ne rend un fichier sans elle.**
- Mail : événement `installlink_code`, envoi immédiat, gabarit `gabarit_lien_code`, balise `##printgestion.code##`,
  jamais dans le sujet (GLPI l'écrit dans son journal des mails). Contenu masqué dans la file native
  (`canNotificationContentBeDisclosed()` faux). Circuit toujours actif : seule la notification native l'éteint, et le
  bouton « Partager un lien… » le dit (`getMailBlocker()`). Le mail du lien lui-même : 1.0.6, plus haut.
- Fichiers : `BUILDERS`, liste fermée (les trois fichiers uniques, jamais un retrait ni une archive). Avec
  l'authentification des agents active, le fichier porte cet identifiant : c'est le code qui le protège.
- Le compte rendu d'installation passe le lien à « Installé » (`markInstalled()`) et reprend les adresses données avec
  lui si rien n'a été tapé sur le PC. `cancel()` ferme les clés du lot du même geste.

**Script de sonde à jour ?** (`Probekey`). `scriptFields()` range à chaque passage l'empreinte annoncée par le PC et, si
elle diffère de celle du serveur, l'empreinte proposée et la date de la première proposition. `scriptState()` juge à la
lecture, jamais en base : `ok`, `pending`, `late` (repassé plus de `SCRIPT_GRACE`, 75 min, après la première
proposition), `none`. Un script du serveur qui change passe donc toutes les sondes « En attente » sans une écriture. Même
règle en SQL (`scriptStateSql()`) pour le tri et le filtre des listes ; filtre par le crochet `addWhere`
(`scriptWhereSql()`). Option de recherche 74009 (`Agentview::OPTION_SCRIPT`), sur la liste « Sondes » et sur `Agent`.
Raison d'un retard : erreur ouverte `script` ou `lanceur` / `retour_arriere`, une seule lecture pour toute la page.

**Déplacer plusieurs sondes** (`Probemove`).
- `getMoveUrl()`, `buildGroup()`, `start()` prennent une liste d'agents (`MAX_PROBES` 10). Action massive
  `PluginPrintgestionProbemove:move` (crochet `use_massive_action`) sur `Agent` et `PluginPrintgestionSonde` : elle ne
  fait que rediriger vers l'aperçu.
- Un plan par sonde, avec ses compagnes : TAG déplacé une fois (`tag_with`), tâche et plage partagées seulement entre
  sondes du geste. Blocages de groupe : TAG différents, sonde de même TAG non choisie (`tagMates()`, « L'ajouter »),
  plages aux mêmes adresses. L'empreinte couvre le groupe.
- Verrous pris pour toutes les sondes ou aucune (`lockAll()`). Un état `probe_move_<agent>` par sonde, avec la liste du
  geste ; sondes jouées l'une après l'autre, arrêt à la première erreur. `resume()` reprend la sonde arrêtée puis les
  suivantes ; « Oublier » vaut pour toutes celles qui ne sont pas finies.
- **Garder ou changer de TAG** : « Garder » = comportement de la 1.0.4. « Changer » : la source garde son TAG s'il
  sert encore, la cible garde le sien ou reçoit celui qu'on a tapé, et le nouveau part à la sonde par `tagrenames`,
  pour elle seule (`agents_id`, fermée par `date_end` à la réception). Refusé sans script de sonde, script muet depuis
  plus de 24 h, ou règle d'affectation par TAG absente ou désactivée (`changeBlocker()`). `changeOffer()` donne le
  libellé (« Changer de TAG », ou « Prendre le TAG de la cible « … » ») et la raison d'un choix gris.
- **Entité de départ** : `getDeparture()` / `pickDeparture()` lisent les états terminés (ceux de la 1.0.4 compris) ;
  l'onglet dit où la sonde est partie au lieu de « TAG vide ». Rien si une sonde y est revenue depuis.

**TAG d'une entité changé** (`Tagrename`, table `tagrenames`).
- Crochet `item_update` de `Entity` : ancien TAG non vide, nouveau valide et différent → une ligne. Un TAG vidé, ou parti
  avec un déplacement (`isMove()`), n'est pas retenu.
- `getOrder()` : la réponse de `hello` porte `tag => {value, from}` seulement si l'agent est rangé dans l'entité, envoie
  un de ses anciens TAG, si le TAG actuel est valide et porté par elle seule, si une règle native « entité d'après le
  TAG » est active, et si le script est en version 5.
- Script 5 (`follow_tag()`) : le TAG configuré doit être `from` ; sinon rien n'est touché, erreur `tag` / `ecriture`.
  Windows : valeur `tag` de `HKLM\SOFTWARE\GLPI-Agent`, vues 64 et 32 bits. Linux et macOS : fichier de `conf.d` ou
  `agent.cfg` qui donne le TAG, remplacé d'un coup, mêmes droits et propriétaire, copie en 600 dans le dossier de la
  sonde. Relu par `GLPI::Agent::Config` ; ancienne valeur remise si la relecture diffère. Une seule relance de l'agent
  par TAG, au repos, puis `/now` ; contact redemandé trois passages au plus si GLPI voit encore l'ancien. Repères dans
  `etat.json` : `tag_pose` (ce que le script a écrit, pour suivre deux changements de suite), `tag_fait`,
  `tag_rappels`. Valeur acceptée des deux côtés : lettres, chiffres, point, tiret, soulignement, 100 au
  plus.
- Transition : crochet `use_rules` de `RuleImportEntity`, `prepareRuleInput()` remplace l'ancien TAG par le nouveau avant
  les règles, seulement si aucune entité ne porte l'ancien. Ancien TAG passé par deux entités : celle où l'agent est
  rangé départage. `checkAgent()` (raccordement) avertit au lieu de bloquer pendant ce temps.
- `getUseElsewhere()` : un TAG encore envoyé par les PC d'une autre entité est refusé par `createTag()`, signalé sur la
  fiche native.

**Script de sonde, `SONDE_VERSION` 5.** `first_pass()` : une nouvelle version dont le premier passage rate, même sur une
erreur rattrapée, sort en **252** et le lanceur remet l'ancienne ; sous Linux et macOS, un arrêt net avec le code 10 sans
commande d'installation aussi. Un lanceur d'avant ne connaît pas 252 : il se renouvelle avec un fichier d'installation
ou « Reposer le script de sonde ».

**Commandes à distance.** `contactState()` (pure) : `agent_now` « Faite » seulement si `glpi_agents.last_contact` est
postérieur à la demande ; sinon « Acceptée, contact attendu », puis « Acceptée, aucun contact reçu » après
`CONTACT_DELAY` (10 min). GLPI Agent met `/now` en file et ne la lit qu'une fois sa tâche finie : son accord ne prouve
rien. `agent_restart` et `agent_now` en attente ensemble sont joués dans cet ordre. `journal` ajoute `/status` et les
150 dernières lignes du journal de l'agent, lignes de mot de passe masquées.

**Relance à la main** (`Collectfrequency::releaseTasks()`). La demande est retenue dans `collect_asked_tasks` ;
`applySchedule()` ne repose aucune date de début tant que la sonde n'a pas rendu (`askedDecision()`), deux jours ou deux
contacts au plus. Une date reposée dans le futur faisait annuler le travail préparé par GLPI Inventory au contact de
l'agent.

**Tests sans base ajoutés** : `test_installkeys.php`, `test_installlink.php`, `test_fichiers.php` (fichiers fabriqués puis
exécutés jusqu'à la première question, contre un petit serveur local), `test_sonde_etat.php` (règle PHP et sa copie SQL,
extension `sqlite3`), `test_tagrename.php` ; complétés : `test_probemove.php`, `test_probemove_run.php`,
`test_sonde_cle.php`, `test_grosparc.php`, `test_sonde_script.pl`.

### Simplifications pour remplacer FMAudit (08/11/2026)

Le parcours complet a été refait comme un utilisateur, sur des données fictives ; ce qui compliquait la tâche a été
corrigé :

- **Mêmes mails par les deux chemins de commande** : `Expedition::sendFollowUpMails($order_id, $planif, $courtesy)`
  (planification, courtoisie client, avertissement pour chaque mail qui ne part pas) est appelé par
  `createPurchaseOrder()` (« Commander » depuis les alertes) et par `Demande::exportDemandes()` (envoi des demandes),
  une fois la commande transmise aux Achats. Les deux cases sont cochées par défaut, dans la fenêtre « Commander » et
  sur l'écran d'envoi (`front/demande.export.php`, champs `send_planif`, `send_courtesy`).
- **« Valider et envoyer aux Achats… »** sur la fiche demande (`validate_send` dans `front/demande.form.php`) : valide
  puis ouvre l'écran d'envoi, cette demande cochée.
- **Noms lisibles** : `Manualreading::labelFor()` partout où un emplacement est affiché — colonne Toner d'Alertes toner
  et d'Expéditions (option de recherche `specific`, filtre par liste `Alertview::getTonerChoices()`), lignes de
  demande, cartes de l'onglet Alertes, balises de mail `##printgestion.toner##` et `##line.toner##`, fiche cartouche
  (le nom technique en petit). La colonne Cartouche d'Alertes toner porte la cartouche résolue
  (`Demande::cartridgeLabel()` : « Toner noir C-EXV 54 (C-EXV54BK) »), noms lus en une requête.
- **Relevé manuel** : seulement les emplacements que l'imprimante connaît (les quatre toners standard s'il n'en connaît
  aucun) ; compteurs total, noir et blanc, couleur (couleur pour une imprimante couleur) ; les autres sous
  « Autres compteurs ».
- **Sans relevé** : une imprimante suivie à la main n'est muette qu'après `Collect::MANUAL_SILENT_DAYS` (35 jours,
  `Collect::getManualCutoff()`), pas après le délai des sondes.
- **Fiche demande** : une ligne « Livraison (Sage) » (`Sage::renderShortRule()` : code client et intitulé du site, en
  rouge s'il en manque un, le détail replié). Rappels « référentiel Sage non importé » réservés à qui peut l'importer
  (`plugin_printgestion_sage` en mise à jour).
- **Montants** : `Billing::formatRate()` (« 0,008 € », 2 à 6 décimales) et `Billing::formatMoney()` (« 1 332,54 € »)
  pour la facturation, les tarifs du contrat et l'onglet de l'imprimante.
- **Alertes toner, vue par défaut** : `Alertview::getDefaultSearchRequest()` = critiques « à traiter »
  (`getTodoCriteria()` : colonne `lock_reason` vide — recherche native « contient NULL » — ou contournement). Vignettes
  « Critiques à traiter », « À surveiller » (à traiter), « Déjà pris en charge » (verrou bloquant), « Verrouillés »
  (`is_snoozed`, « Ne plus alerter » ; statut affiché « Verrouillé », ou « En attente de remplacement » (1.0.6), au lieu
  de « Bon », lignes lues une fois par affichage), « Critiques (tous) ». Colonne `lock_reason` renommée « Pris en charge ». Accueil : « Toners critiques à
  traiter », même règle.
- **Barres de compteurs** (`Ui::statsBar()`) : un compteur `'more' => true` passe dans le volet que la page place à
  gauche de son tableau (`Ui::statsPanel($id_de_la_barre)`, première colonne de la rangée `search_page`). Plié : icônes
  centrées et leur nombre dessous (gras s'il n'est pas nul, nom en infobulle) ; déplié : icône, nombre et libellé, aussi courts que dans la barre. Bouton en bas
  du volet pour plier / déplier ; état gardé par barre dans le `localStorage` (jamais indispensable) ; un seul écouteur
  par page (délégation), car GLPI peut recharger la zone du tableau et rejouer le script. Alertes toner :
  Critiques (tous), À traiter, À surveiller, Pris en charge en avant ; Verrouillés, Sans référence, Niveaux figés
  suspects, Sans relevé repliés. « Toutes » en tête des Demandes d'envoi et des Expéditions (recherche « contient »
  vide sur le statut).
- **Prise en charge en couleur** : une couleur par motif (envoi en cours bleu, demande en cours violet, garde
  turquoise, ticket indigo ; 1.0.6 : attente de remplacement en gris).
- **Commande sans nouvelles** : 4e type d'alerte prioritaire `stale_order` (`Priorityalert::KIND_CODES` = 4,
  masquable : `Prioritymute::KINDS`). `Expedition::listStaleOrders($days, $entities_id)` : expéditions `pending` dont
  `date_alert` (date de la commande) a plus de `reminder_days` jours, cloisonnées par entité, hors commandes pas encore
  transmises (`purchaseorders.status` ≠ `sent` : elles ont `Purchaseorder::showNotSentCard()`). Toujours active, pas
  liée à l'interrupteur « toujours pas changée » : sans elle, un envoi jamais déclaré parti gardait le verrou en
  silence.
- **Comment la commande part** : `Expedition::markDirectDelivery($id)` (livraison directe par le grossiste) — `pending`
  seulement, passe `shipped`, `transport_carrier` = `other`, sans numéro, `date_shipped` = maintenant, ligne dans les
  notes, `syncAlertView()`, demande alignée ; verrou gardé jusqu'à la pose (puis « Livraison en retard » au délai par
  défaut si rien). Action de masse `pg_direct` (`QUICK_ACTIONS`), entrée native du clic droit d'Expéditions et action
  `direct` de `ajax/priority_action.php` pour les cartes. « Expédiée depuis notre stock… » = événement `ship-stock`
  (`Dashboardactions`) : la fenêtre « Modifier expédition » ouverte avec le statut `shipped`. Condition d'affichage
  `is_pending` dans `Contextmenu::expeditionContext()`. Cartes : `cancel` et `requeue` dans `priority_action.php`
  (motif obligatoire ; `requeue` demande aussi `Demande::canUpdate()`), mêmes fonctions que les actions de masse
  (`Expedition::cancel()`, `requeue()`). Le contexte porte `property_label` (`Manualreading::labelFor()`), affiché par
  les fenêtres « Modifier expédition » et « Associer des BL ».
- **Droits** : colonnes standard de GLPI (Lecture, Mettre à jour, Créer, Supprimer définitivement) ; ce que chaque
  niveau ouvre est dit sur la ligne. Seuls les libellés ont changé, pas les bits enregistrés.
- Petits textes : premier calcul des alertes sans date vide, vouvoiement de la fiche cartouche, « Supprimer » au lieu de
  « Delete ».
- **Mails qui suivent une commande** : `Expedition::followUpMailsActive()` (planification : `purchaseorder_planif` ou
  `purchaseorder_planif_group` active ; courtoisie : `purchaseorder_courtesy`). Désactivée = choix de l'administrateur :
  `sendFollowUpMails()` n'envoie ni ne signale rien, `renderFollowUpCheckbox()` grise la case avec la raison (fenêtre
  « Commander » d'`Alertview`, `front/demande.export.php`).
- **Relevé manuel, bouton par onglet** : `Manualreading::renderForTab()` déplace sa barre sous le tableau « Cartouche -
  Informations inventoriées » en cherchant ce tableau dans SON onglet seulement (`closest('.tab-pane')`) : depuis
  « Compteurs de pages », la recherche remontait jusqu'à l'onglet Cartouches déjà chargé et y déplaçait la barre.

Tests : `.github/ci/test_libelles.php` (noms, libellés de cartouche, formats, délai des imprimantes suivies à la main) ;
`.github/ci/test_alertes.php` (commande sans nouvelles : délai, commande non transmise, cloisonnement ; livraison
directe : statut, notes, verrou gardé, refus, action de masse). `fakeglpi.php` simule `getEntitiesRestrictCriteria()`
et les critères imbriqués sans nom.

### Onglet « Alertes », graphique des cartouches, vignettes, tarif d'imprimante

- **Onglet « Alertes »** (1.0.6 : trois parties, « Tableau des alertes d'imprimantes » plus bas) (`front/alerts.php`, `inc/priorityalert.class.php`, clé `tn_prio`) : commandes non transmises
  aux Achats (`Purchaseorder::showNotSentCard()`) puis alertes prioritaires (`Alert::listPriorityAlerts()` : mauvaise
  imprimante, livraison en retard, cartouche toujours pas changée), chacune en carte encadrée de rouge. Pastille rouge
  du nombre sur l'onglet (`'badge'` d'un onglet dans `Menu::categories()`, rendue par `showTabBar()`), calculée une
  fois par requête. Ces cartes ne sont plus en tête de « Expéditions », « Demandes d'envoi » et « Export ».
- **Agir sur une alerte (beta2 republiée)** : chaque carte porte `pg-ctx-card`, `data-itemtype="PluginPrintgestionPriorityalert"`
  et `data-id` = expédition × 10 + type (`Priorityalert::KIND_CODES`, `cardId()` / `decodeCardId()` : une expédition
  peut porter deux alertes). Le clic droit commun (`Contextmenu`, `priorityContext()` = `expeditionContext()` + type)
  lit les cartes comme des lignes ; bouton « ⋯ » (`data-pg-ctx-open`) pour ouvrir le même menu au clic. Entrées
  `plugin` traitées par le script de `Priorityalert::show()` → `ajax/priority_action.php` (JSON, jeton CSRF en en-tête,
  droit Expéditions en modification, `Security::getAccessibleExpedition()`) : `mute` / `unmute`, `delivered`
  (`Expedition::markDeliveredManually()` → `Delivery::markDelivered()`, source `SOURCE_MANUAL`), `installed`
  (`Expedition::markInstalledManually()`). « Réattribuer » / « Ignorer » cliquent les boutons de la carte (même
  formulaire, même confirmation) ; « Modifier l'expédition… » est la fenêtre de `Dashboardactions` (rendue aussi sur
  l'onglet). `ajax/resolve_alert.php` et `ajax/reassign_expedition.php` ramènent sur l'onglet Alertes.
- **Alertes masquées** (`inc/prioritymute.class.php`, table `priority_mutes` : `kind`, `expeditions_id`,
  `mute_until` NULL = définitif, clé unique type + expédition) : `split()` sépare visibles et masquées (la pastille ne
  compte que les visibles), section repliable « Alertes masquées (N) » avec « Réactiver ». Échéance passée : l'alerte
  revient seule. Table créée par `Schema::createIfMissing()` au premier usage (base déjà en beta2 avant l'ajout).
- **Textes** (`Priorityalert::statusPhrase()`) : statut réel et date (« expédiée le … », « en transit (expédiée le …) »,
  « livrée le … ») au lieu de « partie depuis ». « En transit » ne retire pas « Livraison en retard » (pas livrée ;
  délai compté depuis l'expédition).
- **Autres entrées du clic droit** : Expéditions « Suivre le colis » (`Expedition::getCarrierTrackingUrl()`, GLS / UPS
  / Chronopost, nouvel onglet : entrée `blank`), « Marquer livrée » / « Marquer posée » (`pg_delivered` /
  `pg_installed`, `QUICK_ACTIONS`, sans motif) ; Alertes toner « Ouvrir la demande d'envoi en cours » (`has_demande`)
  et `can_order` / `can_to_demande` faux quand un envoi ou une demande est en cours ; Demandes « Exporter vers les
  Achats… » (`can_export`) ; Facturation « Coût page de l'imprimante » (`costs_url`). Testé par
  `.github/ci/test_alertes.php`.
- **Interrupteur « toujours pas changée »** (`Config::isInstallReminderEnabled()`, colonne `install_reminder`, 1 par
  défaut) : éteint, `listPriorityAlerts()` ne lit plus les expéditions en retard de pose et
  `Expedition::sendInstallReminders()` n'envoie rien.
- **Graphique des cartouches** (bouton « Historique des cartouches » depuis la 1.0.6 ; `inc/tonerchart.class.php`, `ajax/toner_chart.php`, `pgTonerChart` de
  `public/js/printgestion.js`) : **le même graphique que celui des compteurs de pages** (`PrinterLog::showMetrics()`).
  Bouton posé par le hook `PRE_SHOW_TAB` puis logé par le script dans l'en-tête du tableau natif « Cartouche -
  Informations inventoriées » (`Printer_CartridgeInfo::getTypeName()`) ; fenêtre `modal-xl` élargie à `min(1360px, 94vw)`.
  - **Natif** : menus « période » (`P1M`, `P3M`, `P1Y`, `P1000Y`) et « distribution » (dynamique, journalière,
    hebdomadaire, mensuelle) au balisage de `components/printer_graph_buttons.html.twig`, libellés de GLPI ; graphique
    rendu par le serveur avec `Glpi\Dashboard\Widget::multipleAreas()` (mêmes options que les compteurs : légende,
    aires, points, barre d'outils « voir les données » / « enregistrer l'image ») dans `div.dashboard.printer_barchart`
    (hauteur 500 px du CSS de GLPI) ; dates au format `IntlDateFormatter` « d MMM y », comme les compteurs. Le HTML et
    le script du widget arrivent en JSON et sont insérés par `jQuery().html()`, comme le contenu d'un onglet.
  - **Ce que le plugin ajoute** une fois le graphique créé par le script du widget (le widget ne connaît que sa
    palette) : couleurs des toners (noir, cyan, magenta, jaune ; noir tracé en clair sur fond sombre), échelle 0-100 %,
    légende à la couleur de texte du thème, repères sans étiquette (`markPoint`) : ● changement de cartouche,
    ▼ envoi de cartouche déclenché ; survol de l'axe (`tooltip.formatter`, textes échappés) : niveau de chaque toner et
    ce qui s'est passé ce jour-là (« Envoi de cartouche déclenché », « cartouche changée ») ; fond plein pour
    « Enregistrer l'image » (une image transparente perd ses courbes noires sur un fond sombre).
  - **Envois déclenchés** : `ordersFor()` lit les expéditions de l'imprimante depuis le début de l'axe (`date_alert`,
    date de la commande ; annulées comprises, signalées « annulé depuis ») ; en distribution dynamique leur date entre
    dans l'échelle (niveau exact ce jour-là), sinon `placeOrders()` (fonction pure, CI) les pose sur le jour, la
    semaine ou le mois qui les contient. Repère au niveau tracé ce jour-là, `level_at_alert` à défaut.
  - **Données** : la tâche quotidienne n'écrit un relevé que quand un niveau **change**. `timeline()` (échelle commune,
    début de période seulement s'il y a un niveau d'avant à prolonger, fin au dernier inventaire `last_inventory_update`),
    `levelsAt()` (dernier niveau connu à chaque date) et `bucketDates()` (fin de chaque jour, semaine, mois) sont des
    fonctions pures testées par la CI (`.github/ci/test_tonerchart.php`) : à chaque date, tous les toners ont une valeur.
  - **Changement de cartouche** : remontée d'au moins `detection_delta` points entre deux relevés réels (même seuil que
    `Cartridgehistory::detectChanges()`), point sur la date (ou la période) qui le contient et tableau sous le graphique.
  - Droit : imprimante visible (`Printer::can(READ)`), module toner allumé. Relevés gardés
    `Tonerreading::RETENTION_DAYS` = 400 jours.
- **Vignettes = filtres** (`Ui::statsBar()`) : chaque vignette porte l'URL de la recherche native filtrée (critères
  `criteria[]`, groupes ET/OU compris). Verrouillés : statut ≠ ok ET (verrou = un des motifs bloquants) ; Sans
  référence : statut ≠ ok ET référence non résolue « ne contient pas NULL » (IS NOT NULL natif) ; figés : option 15 =
  1 ; expéditions : statut « contient » `^statut$` ; imprimantes sous contrat : liste native des imprimantes, option
  139 (nombre de contrats) > 0. Une vignette avec `tooltip` affiche une icône ⓘ (bulle Bootstrap native).
- **Tarif propre à une imprimante** (`inc/printerrate.class.php`, table `printerrates`, `front/printerrate.form.php`,
  carte « Tarif de cette imprimante » de l'onglet « Coût à la page », `PrinterCostsTab::showRateCard()`, une fenêtre
  par action : `save_rate`, `reset_rate`, `save_price`, `save_contract`) : `Contractrate::explainForPrinter()` donne le tarif du contrat
  du jour, choisi comme dans la Facturation, ou la raison (`not_in_force`, `no_rate`, `none`) ;
  `Printerrate::getRatesForPrinter()` est le seul calcul du tarif facturé
  (facturation, export Excel, tableau de l'onglet, AJAX) ; la carte dit d'où il vient avec la même règle
  (`describeRate()`) : les deux se changent ensemble — tarif de l'imprimante type par type, sinon celui du contrat. Droit :
  modifier les tarifs (module Contrats, UPDATE) et l'imprimante. Table créée par la mise à jour 1.0.2.
- **Contrat choisi** (1.0.8, `contracts_id` de `printerrates` et `printerratehistories`) : une valeur datée de plus dans
  les versions de `Printerrate` (`contract`), avec les mêmes règles de dates (`applyChange()`). `chooseContract()` le
  prend s'il est parmi les contrats visibles, en cours le dernier jour et avec un tarif ; sinon le choix automatique.
  Lu par `computeForPeriod()` (partie par partie), `getContractIdForPrinter()` (envois programmés, mails, relevés
  demandés) et `explainForPrinter()` (carte : `chosen`, et `running`, le nombre de contrats en cours). Les deux derniers
  partent des contrats visibles depuis l'entité actuelle de l'imprimante, à défaut des contrats liés (`candidates()`) ;
  `computeForPeriod()` applique la même règle avec l'entité de chaque partie (`visibleFrom()`).
  `Contractrate::choicesFor()` donne la liste de la fenêtre et contrôle l'enregistrement (`saveContractFor()`) : un
  contrat sans tarif est refusé. Choisir celui que l'automatique prenait ne coupe pas la période.
- **Facturation** : « Exporter Excel » dans la barre d'onglets (`showTabBar(..., $actions)`), à droite.
- **Périodes** (`inc/period.class.php`, `PluginPrintgestionPeriod`, commun à l'écran Facturation, à son export et à
  l'onglet « Coût à la page ») : `current`, `previous`, les `QUARTERS_SHOWN` (4) derniers trimestres `qAAAA-N`
  (trimestre en cours compris et borné à aujourd'hui ; en janvier, ceux de l'année d'avant restent proposés),
  `custom`. `resolve()` valide et recalcule une période prédéfinie à chaque affichage (un « mois en cours » mémorisé
  en session ne garde plus ses anciennes dates) ; `getBounds()` est transmis au script (champs Début / Fin, appel AJAX
  de l'onglet) : plus de calcul de dates en JavaScript. Testé par `.github/ci/test_periods.php`.
- **Export Excel** (`ajax/export_excel.php`, période transmise par le lien d'export) :
  - vue par imprimante : un seul tableau — par client, une ligne nom (A:D) + période (E:G,
    `Period::exportLabel()`, « Période du … au … (T3 2026) »), ses imprimantes, « Total <client> » (formules
    SOUS.TOTAL, 1.0.3), une ligne vide ; « TOTAL DES CLIENTS » (SOUS.TOTAL de toute la colonne, qui ignore ceux des
    clients : une seule plage, quel que soit le nombre de clients) à partir de deux clients. Remplace un onglet par
    client ;
  - vue par client : colonne « Période » à côté du client ;
  - cellule par cellule (`number()`, `text()` : `setCellValueExplicit()` en texte) : un 0 est écrit, et non sauté
    comme une cellule vide ; un texte reste un texte (zéros de tête, « = ») ;
  - tenue (1.0.3) : largeurs de colonnes notées pendant l'écriture (`measure()`, `applyWidths()`, 8 à 60 caractères)
    au lieu de la largeur automatique du tableur ; formats posés une fois par colonne, styles des lignes client et
    total repris par l'index de style d'une ligne déjà faite (`getXfIndex()` / `setXfIndex()`) ; formules gardées
    précalculées (aperçus des mails). 2 500 imprimantes : environ 7 s au lieu de 23.

### Forfaits mensuels d'un contrat (1.0.8)

- **Écran** : onglet natif « Coûts » du contrat (`ContractCost`), par le hook `pre_show_tab`
  (`plugin_printgestion_pre_show_tab()` → `Contractrate::showInCosts()`) : carte « Coût à la page » (tarifs), carte
  « Forfaits mensuels » (`Contractfee::renderCard()`), puis les coûts de GLPI, jamais lus par le plugin. L'onglet « Tarifs Print
  Gestion » n'existe plus. Droits inchangés : module Contrats (READ voir, UPDATE modifier) et droit natif sur le contrat.
- **Modèle** (`contractfees`) : une ligne par version. La première (`version_of` = 0) est le forfait et porte sa fin
  (`date_end`) ; un changement de montant ajoute une ligne qui pointe sur elle. Seul le début d'une version est écrit : elle
  vaut jusqu'à la veille de la suivante (`timeline()`). Annuler un changement efface sa ligne, le montant d'avant reprend.
- **Écriture** (`front/contractfee.form.php`, une action par bouton) : `addFee()`, `changeFee()`, `endFee()`, `deleteFee()`,
  `deleteChange()`. Même nom sur les mêmes jours : refusé (on voulait sans doute « Modifier »). Chaque geste est écrit dans
  l'historique du contrat, **sans montant** (cet historique se lit sans le droit de voir les tarifs) ; le montant va dans le
  journal du plugin. Le cache de la Facturation est invalidé. Modèle de contrat : rien à saisir (`canEditRates()`), GLPI ne
  recopierait ni tarifs ni forfaits.
- **Modifier depuis une date** (`changeFee()`) : remplace les changements déjà faits depuis cette date (`replacedUntil()`) ;
  ceux qui sont prévus plus tard restent. Date avant le début : le forfait commence plus tôt. Date seule changée sur un
  forfait pas encore commencé : il est repoussé. Un nouveau nom vaut aussi pour les changements prévus.
- **Imprimante retirée de son contrat** (`Contractrate::leftContracts()`, historique du contrat, action 16, ou transfert) :
  ordre de choix, partie par partie : contrat lié visible avec un tarif, contrat quitté visible avec un tarif, contrat lié visible
  sans tarif, contrat quitté visible, puis, si rien n'est visible, contrat lié d'un autre client (`contract_entity`). **Plusieurs
  contrats, quittés ou non** : dans chaque liste, ceux où elle était ce jour-là d'abord (`Contractfee::daysLinked()`, premiers jours
  du contrat compris, imprimantes supprimées comprises) ; un contrat où elle n'est entrée que plus tard passe après, sauf s'il est
  choisi (« Changer de contrat »). La règle ne regarde que le jour : même facture par mois ou d'un seul tenant, imprimante seule ou
  tout le parc. Un seul contrat vaut tous les jours. Contrat quitté : vu avec l'entité qu'il avait ces jours-là, un transfert a pu
  l'emporter (visible alors de l'ancien client et de ses sous-entités) ; coupure `billing_split_entity` éteinte, il est essayé même
  invisible. Contrat quitté retenu : signalement `contract_left`. `readingWindows()` : le relevé du jour du retrait clôt le contrat quitté quand
  aucun contrat avec un tarif ne suit. Retrait le premier jour de la période : ce relevé fait une partie « de clôture »
  (`closing`, la veille), au tarif et au client de la veille, sans forfait, écrite seulement si elle apporte des pages ou si le relevé
  de ce jour-là est écarté. Elle ne retient pas le forfait du contrat dans un envoi (`withoutPrinters()`), et commence le même jour
  que la suivante : `Billingview::lineKey()` (lignes cochées de l'export) compte aussi le contrat. Nom d'un
  contrat que le lecteur ne voit pas : `shownName()`, dans l'onglet de l'imprimante aussi.
- **Forfait d'une imprimante sans prorata** : chaque mois une fois, dans la dernière partie sous contrat qui le touche
  (`monthsWithoutProrata()`, comme les forfaits de contrat).
- **Centimes** : `round(round(x, 6), 2)` partout, et `ROUND(ROUND(…;6);2)` dans l'Excel : un demi-centime monte toujours.
- **Facturation** : `Billing::computeForPeriod()` = lignes des imprimantes (`computePrinters()`) + `Contractfee::linesFor()`.
  Une ligne de forfait a la même forme, avec `printers_id` = 0, `contractfees_id` (la version), `fee_root` (le forfait) et
  `fee_name` : une par forfait, une de plus si son montant change dans la période. Bornée aux jours où le contrat est en
  cours, au prorata (`Period::monthsInForce()`) ; réglage `billing_prorate_price` coupé : chaque mois entamé une fois, dans
  la dernière version qui le touche (`monthsWithoutProrata()`). Les critères de l'écran ne la cachent pas ; absente quand on
  demande des imprimantes précises (`filters['printers']`, onglet de l'imprimante).
- **Client** (`clientOf()`) : l'entité du contrat ; contrat rangé plus haut (racine, groupe) dont toutes les imprimantes sont
  chez un même client : ce client. Écrit sous la carte (« Facturé à : … »). Les imprimantes de la corbeille ne comptent que si
  le contrat n'en a plus d'autre.
- **Client de chaque jour** (`clientsOf()`) : contrat ou imprimantes transférés, l'ancien client jusqu'à la veille
  (`Billing::getEntityChanges()`). Une imprimante compte du jour où elle a été liée à la veille du jour où elle a été déliée ou
  jetée (`presence()`, lu dans l'historique GLPI : actions 15 et 16 du contrat, 13 de l'imprimante) : en remplacer une ne change
  pas le client des mois d'avant. Les `SETUP_DAYS` (7) premiers jours d'un contrat, ses imprimantes se saisissent une à une :
  elles comptent ensemble, depuis le début. Aucune imprimante un jour donné : la prochaine à arriver, sinon la dernière partie
  (son client à son dernier jour dans le contrat, pas celui d'après), sinon l'entité du contrat. `presence()` lit tout
  l'historique du contrat, sans borne de date. Un transfert GLPI efface ou déplace le lien sans l'écrire dans l'historique :
  `endLostLinks()` date alors le départ (`endedByTransfer()`) du premier changement d'entité, après le lien, vers un client qui ne
  voit pas le contrat (son entité ce soir-là, récursif ou non), sinon du dernier changement connu. Imprimante supprimée
  définitivement sans avoir été déliée : présente jusqu'au bout, sauf si une autre a un départ daté après elle.
  Réglage `billing_split_entity` coupé : tout au client actuel (contrat vidé : celui de la dernière imprimante). Piège : `getAncestorsOf()` rend la racine comme parente
  d'elle-même, `ancestors()` la retire.
- **Jamais deux fois** : `pausesFor()` (saisie sur l'imprimante) et `printersWithFee()` (saisie sur le contrat) refusent.
  Contrat dont le forfait commence plus tard, ou s'est arrêté : celui de l'imprimante est accepté, écrit sans ces jours-là
  (`Printerrate::planChange()`, `$pauses`), et reprend après. Forfait du contrat repoussé, arrêté plus tôt ou
  supprimé ensuite : celui de l'imprimante ne se prolonge pas seul, l'écran dit quels jours ne sont pas comptés et le geste à
  faire (`stoppedNote()`). Les deux en base quand même : les jours où un contrat visible de l'imprimante a un forfait, celui de
  l'imprimante n'est pas compté, signalement `price_ignored`. Jours passés chez un ancien client : seuls comptent les forfaits
  facturés à ce client (`clientsOf()`).
- **Envoi programmé** : `withoutPrinters()` écarte les imprimantes décochées ; un forfait part avec elles quand toutes celles
  de son contrat le sont. Imprimante cochée partie avant l'envoi (corbeille, retirée du contrat) : le forfait reste.
  Contrat vidé : ses dernières imprimantes en décident (`lastPrinters()`). `scheduleNotes()` lit contrats et clients en une fois. `describeContent()` : « 2 imprimante(s) et 1 forfait(s) ». À l'enregistrement, `scheduleNotes()`
  prévient d'un forfait facturé à un autre client, ou compté en entier alors que le client a plusieurs envois.

### Forfait d'une imprimante et export des lignes cochées (beta3)

- **Forfait d'une imprimante** (`printerrates.contract_price`, `decimal(10,2)`, NULL = aucun ; « prix du contrat » jusqu'à
  la 1.0.7) : forfait mensuel facturé en plus des pages, pour cette imprimante seulement. `Printerrate::getRatesForPrinter()` le rend (`price`) ;
  `parsePrice()` valide la saisie (positif, deux décimales) ; `contractPriceFor()` = prix × `Period::monthsCovered()`
  (mois calendaires entamés : 1 pour un mois même en cours, 3 pour un trimestre, 2 du 15/01 au 14/02), arrondi au
  centime ; `describeContractPrice()` écrit « 15,00 €/mois × 3 mois = 45,00 € ». Depuis la 1.0.3, ce calcul ne sert
  plus que réglage `billing_prorate_price` coupé : par défaut, `Period::monthsInForce()` compte les jours où un
  contrat est en cours (« × 0,5 mois »), voir « 1.0.3 (suite) ». `saveFor()` supprime la ligne
  seulement si les trois champs sont vides et invalide le cache de la Facturation (`Billing::invalidateCache()`).
- **Calcul** (`Billing::computeForPeriod()`) : chaque ligne porte `pages_cost`, `contract_price` (mensuel), `months`,
  `contract_price_total` ; `total_cost` = pages + prix de la période. Une imprimante avec un prix reste malgré les
  critères « compteur » et « activité » (le forfait est dû) ; le critère « contrat » s'applique toujours. Clé de cache
  `plugin_printgestion_billing_v4_`. Onglet de l'imprimante et `ajax/printer_costs.php` : même calcul, ligne « Forfait
  de l'imprimante » seulement s'il y en a un (`contract_price_text`, mis à jour au changement de période).
- **Facturation** : `billing_view.contract_price` (montant de la période), option de recherche 12, ajoutée aux
  colonnes (`forcetoview`, avant le coût) seulement si `Billingview::metricsForUser()['total_price'] > 0`.
- **Export Excel** : vue par imprimante, la ligne de l'imprimante vaut `pages_cost` et, si `contract_price_total > 0`,
  une ligne en italique la suit (A:F fusionnées, « Forfait de l'imprimante : 15,00 €/mois × 3 mois », montant en G,
  compris dans le SOUS.TOTAL du client) ; vue par client, colonne F « Forfaits (€) » seulement si un client en a un.
- **Export des lignes cochées** : action de masse `PluginPrintgestionBillingview:pg_export_excel` (droit `billing`
  CREATE, comme le bouton), aussi au clic droit (`kind` native). `processMassiveActionsForOneItemtype()` garde en
  session (`Billingview::SESSION_EXPORT`) les lignes cochées (vue par imprimante : imprimante et début de sa partie de
  période, `lineKey()`, 1.0.3) ou les clients (vue par client), celles de l'utilisateur seulement ; au retour sur la
  Facturation (GLPI renvoie à la page d'origine après sa barre de progression), `emitQueuedExport()` lance une fois
  `export_excel.php?…&selection=1`, qui filtre les lignes calculées (`getExportSelection()`, `filterSelection()` : une
  imprimante coupée en parties n'emporte que la partie cochée) ; fichier `…_selection.xlsx`. Les actions natives
  sans objet sur des lignes calculées (modifier, supprimer, transférer) sont retirées
  (`getForbiddenStandardMassiveAction()`).
- **Tests** : `.github/ci/test_billing.php` (saisie, prix × mois, imprimante gardée par son forfait, critère contrat,
  total du client) et `test_periods.php` (`monthsCovered()`).

### Alertes toner : seuils par imprimante, niveau figé suspect, actions du tableau

- **Seuils** (`Alert::classify()`) : les deux façons d'alerter jouent ensemble. Critique si niveau <= « Critique
  sous (%) » OU jours restants estimés <= « Critique sous (jours restants) » (`threshold_days_critical`, 7 par défaut,
  remplace les 7 jours figés dans le code) ; À surveiller si jours restants <= « À surveiller sous (jours restants) ».
- **Jours fiables d'abord** (1.0.5, `Alert::isReliable()`, `levelThreshold()`) : estimation fiable = jours restants
  connus et mesurés (`isMeasured()`, ci-dessous), rendement `measured` ou
  `historical` (cette imprimante, pas la moyenne du modèle, ni la capacité, ni le défaut), niveau ni figé suspect ni
  arrêté. Le pourcentage général devient alors `min(réglage, SAFETY_LEVEL)` (5 %). `threshold_level` saisi sur
  l'imprimante : appliqué tel quel, fiable ou non.
  Valeurs globales dans la configuration ; valeurs propres à une imprimante dans `printer_thresholds` (onglet « Seuils
  d'alerte », action de masse « Seuils d'alerte de l'imprimante… »), enregistrées par une seule fonction
  (`PrinterThresholdsTab::saveFor()`, bornes dans `FIELDS`, vide = valeur globale, ligne retirée quand tout est global).
- **Jours restants mesurés** (1.0.7, `Alert::isMeasured()`, `onlyMeasuredDays()`, appelé par `listAll()`) : au moins
  `RELIABLE_DAYS` (14) jours de relevés derrière la cadence (`rate_days`) et un rendement `measured`, `historical`,
  `model`, `capacity` ou `printer` (pages par cartouche saisies sur l'imprimante, toners seulement). Sinon les jours sont
  retirés avant le classement (`days_remaining` NULL, source `pending`). Le rendement par défaut ne donne donc jamais de
  jours : il ne sert plus qu'au niveau figé.
- **Niveau figé suspect** (`Alert::computeRemainingPagesBased()`) : jugé au calcul, toners seulement (`is_toner`), niveau
  au-dessus de `SAFETY_LEVEL` (5 %), inchangé depuis `FROZEN_DAYS` (7) jours, et pages imprimées depuis le premier relevé
  du niveau actuel (`pages_last - pages_since`) >= points × rendement par point. Points :
  `Tonerreading::FROZEN_PERCENT_STEPS` (3), plus 1,25 palier quand l'imprimante compte par paliers de 5, 10, 20 ou 25
  (`levelStep()`). Rendement inconnu : au moins `FROZEN_UNKNOWN_YIELD` (300) pages par point. Figé, sans jours mesurés et
  « Bon » : « À surveiller » à l'écran seulement (`watch_level`). Compteur de départ
  inconnu (0) ou revenu en arrière : jamais suspect. Le relevé quotidien (`Tonerreading::snapshotAllPrinters()`) a la
  même garde sur le compteur de départ. Testé par la CI (`.github/ci/test_alerts.php`).
- **Forçage** (`inc/toneroverride.class.php`, table `toner_overrides`) : Oui / Non / Automatique par imprimante et
  toner, appliqué par `Alert::listAll()` avant le classement (et `is_estimate` recalculé) ; effacé par
  `Cartridgehistory::detectChanges()` au changement de cartouche du toner.
- **Actions du tableau** (`Alertview`, clic droit via `Contextmenu`) : « Seuils d'alerte de l'imprimante… » (par lot, un
  champ vide ne change rien, case « Revenir au réglage général »), « Niveau figé suspect… », « Annuler l'envoi en
  cours… » (`Expedition::cancel()` : motif obligatoire ajouté aux notes, statut annulé, verrou libéré, alerte
  « mauvaise imprimante » close, demande synchronisée ; droit Expéditions en modification), et le lien vers l'onglet
  « Seuils d'alerte » de la fiche imprimante.
- **Colonnes des tableaux** : `Search::showList()` avec des colonnes imposées (`forcedisplay`) ignore les préférences
  d'affichage et les perd au rechargement AJAX (tri, filtre, page) : il ne restait que le nom et l'entité. Les tableaux
  fixes (alertes, expéditions, demandes, contrats, raccordements) prennent leurs colonnes dans les préférences d'affichage
  natives, vue globale posée à l'installation et à la mise à jour quand elle est vide
  (`Schema::DISPLAY_PREFERENCES`, `Schema::installDisplayPreferences()`). Les tableaux à colonnes variables
  (facturation par vue, sondes et imprimantes collectées selon le droit administrateur) passent `forcetoview`, que
  GLPI garde au rechargement (`allowed_forced_params` de `display_data.html.twig`).

### beta5 : ce qui se faisait à la main se fait tout seul

**Famille de modèles** (`Compatimport::sameFamily()`, `inheritForModel()`, `onModelAdded()`). `sameFamily(a, b)` compare
les codes de famille des deux noms (`familyCodes()`), sous garde de marque et de gamme (`BRANDS`, `LINES` : un E778 HP
n'est pas un E778 d'une autre marque). Hook `item_add` sur `PrinterModel` : un modèle créé **sans aucune cartouche**
reçoit les liens `glpi_cartridgeitems_printermodels` et les capacités des modèles de sa famille ; rattrapage par
`inheritAllModels()` dans la tâche quotidienne. L'import des consommables compatibles utilise la même comparaison.

**Un seul chemin de commande** (`Demande::isPathActive()`). Vrai si la tâche `PrintgestionProposeDemandes` n'est pas
désactivée, ou s'il reste une ligne de demande `proposed` / `validated`. Faux : `Menu::categories()` retire l'onglet
`tn_dem` (sauf sur les pages `/front/demande*`, qui gardent leur barre), `Alertview::getSpecificMassiveActions()` et
`Contextmenu` ne proposent plus `pg_to_demande`. Réponse mémorisée pour la requête (deux lectures indexées au plus).

**Commande du jour** (`front/ordertoday.php`, `Alertview::getReadyRows()`, `showOrderToday()`,
`showOrderTodayConfirm()`). Lignes prêtes : `status` critique (et « à surveiller » avec `?watch=1`), `has_expedition = 0`,
`is_snoozed = 0`, `level_suspect = 0`, `lock_reason` nul ou `bypassed`, entités de la session ; triées par jours
restants puis niveau, 150 au plus (`TODAY_MAX`) ; 1.0.6 : toners d'une imprimante côte à côte, ses autres toners
bientôt à commander proposés dessous. Étape 1 en GET (liste cochée), étape 2 en GET (`prepare=1&ids[]=…`) :
la préparation de commande, **la même** que l'action « Commander » — le sous-formulaire est devenu
`Alertview::renderOrderForm($ids, $submit)` et l'envoi `Alertview::orderLines($ids, $input)` (droits, lieux de
livraison, références saisies, `Expedition::createPurchaseOrder()`), que `processOrder()` appelle aussi : un seul code
pour les deux chemins. Envoi en POST (`send_order`), retour aux alertes.

**Transférer une alerte** (`Alertview::processTransfer()`, `NotificationTargetAlert`). Trois actions de masse
(`pg_transfer_planif`, `pg_transfer_tech`, `pg_transfer_both`), aussi dans le sous-menu « Transférer » du clic droit,
droit Alertes toner en modification. Un seul événement `alert_transfer` pour toutes les lignes cochées (objet vide,
lignes en option `rows`, rôles en option `roles`) ; envoyé : une ligne par alerte dans `alerttransfers`, et
`alertview.transfer_info` (« à la planification le 12/11 par … »), relu de la table à chaque recalcul
(`getTransferInfos()`, 30 jours). Colonne de recherche 18, affichée d'office dès qu'un transfert existe, en plus des
colonnes de l'utilisateur (1.0.6).

**Envois programmés des compteurs** (`inc/billingschedule.class.php`, `front/billingschedule.php`,
`front/billingschedule.form.php`, `inc/billingexport.class.php`). Écran : onglet `co_sched` du module Coût à la page, liste
native (`rawSearchOptions()`, colonnes par défaut dans `Schema::DISPLAY_PREFERENCES`, posées au premier affichage si
besoin), boutons natifs « Rechercher » et « + Ajouter » par les liens `search` / `add` de l'entrée de menu
(`Menu::getMenuContent()`, option passée à `Html::header()` ; `refreshMenuOnce()` refait un menu de session plus
ancien), action de masse « Envoyer maintenant », suppression native (`cleanDBonPurge()` retire le fichier archivé). Règles sans base : `periodFor($months, $reference)` (les N mois entiers avant le mois de
la date), `periodKey()` (trimestre civil reconnu, pour le libellé « (T4 2026) »), `nextDate()` (date avancée de N mois
jusqu'à dépasser aujourd'hui, jour ramené à la fin d'un mois court ; jour de la série `anchorDay()` : `anchor_day`,
sinon celui de `date_next`, passé à `nextDate()`, `missedDates()` et `stepDate()`, posé à l'enregistrement quand la date
change, gardé sinon : le 31 revient le 31 après février), `parseEmails()`, `buildFilename()`. `send($id)` :
destinataires (`recipientsOf()` : utilisateurs à leur adresse par défaut, adresses libres au type externe ; saisis dans un
seul champ à saisie libre, `renderRecipientsField()` — liste select2 sur le point d'entrée natif `ajax/getDropdownUsers.php`
avec son jeton, adresse tapée acceptée comme pour le demandeur d'un ticket — et séparés par `splitRecipients()`),
`Billing::computeForPeriod(…, FILTERS, $scope)` — cinquième paramètre : une liste d'entités remplace les entités de la
session, la tâche n'en ayant pas —, imprimantes décochées retirées, classeur `Billingexport::build()` (celui de
l'export de l'écran, sorti de `ajax/export_excel.php` sans changement) plus `addCountersSheet()`, archivé en Document
natif dans l'entité du client et rattaché à l'envoi (`dropDocuments()` retire celui de la période d'avant : la
notification joint tout ce qui est rattaché), puis `Notify::raise($schedule, 'billing_report')`. Échec : `last_result`
commence par « Non envoyé », la date ne bouge pas. Un destinataire sans message parti (comparé à
`delivered`, rendu par `Notify::raise()`) : l'envoi est fait, la date avance, `last_result` dit « pas parti pour… »
(`isProblem()`, lu par la carte de santé). `sendDue()` : périodes dues d'un envoi, de la plus ancienne à la plus récente, arrêt
au premier échec, fiche relue avant chacune ; un manque d'une période précédente reste dans `last_result`. Appelé par la
tâche et par `sendNow()` quand la date est atteinte, sinon `sendNow()` envoie la dernière période sans toucher à la date. Un
verrou par envoi (`exclusively()`) : jamais les deux à la fois. Champ caché `shown` de la fiche et `shown[id]` de l'action de
masse (`shownState()` : date, actif, dernier passage) : si l'envoi n'est plus celui affiché, `changedSince()` donne la raison et
rien ne part (`skipped`), sauf si seul un échec s'est ajouté. Fiche modifiée sans être enregistrée : bloquée dans la page
(`data-pg-unsaved`) et au serveur (`hasUnsavedChanges()`). Envoi pas en retard : période de la série (`lastReference()`). À
l'enregistrement, une date laissée telle qu'affichée n'est pas réécrite : la tâche est peut-être en train de l'avancer. `unsettled()` et `joinResults()` : manque d'un passage d'avant gardé dans `last_result` tant que l'échéance
suivante est déjà atteinte. La date avance seulement si elle n'a pas été changée entre-temps. `Notify::raise()` ne compte que les
mails, pas les notifications du navigateur. Action de masse : messages écrits avant `itemDone()`, qui recharge la page au bout de 5
secondes. GLPI ne joint un document qu'à un destinataire qui est un utilisateur
GLPI, sauf `attach_documents_to_notifications_for_anonymous` : `addressesWithoutAttachment()` le dit à l'enregistrement. Un
utilisateur choisi dont l'adresse est sur plusieurs comptes serait pris pour un inconnu : l'option est allumée le temps de
`raise()`, sauf si une adresse libre est à côté.

**Relevé demandé au client** (`inc/readingrequest.class.php`, `front/clientreading.php`). Tâche :
`closeAnswered()` (relevé manuel depuis la demande, sonde posée, imprimante supprimée → demande close),
`sendRequests()` (`getDuePrinters()` : `last_inventory_update` nul, aucun import réseau, contrat en cours, `isDue()` ;
contact = `Expedition::resolveCourtesyRecipients()` ; clé `bin2hex(random_bytes(24))`, seule `hash('sha256')` en base ;
mail non parti = ligne retirée, refait au passage suivant ; 100 par passage), `sendOverdue()` (sans contact, ou sans
réponse après `clientreading_alert_days` : un digest, `date_alerted` posée une fois le mail parti), purge à 400 jours.
Page : troisième chemin sans session déclaré dans `plugin_printgestion_boot()` ; `findByToken()` (forme de la clé,
empreinte, expiration, déjà répondu), `answer()` → `Manualreading::record()` avec les seuls compteurs `total_pages` et
`color_pages` et les niveaux des emplacements connus, puis `date_answered`. Page HTML autonome (`renderPage()`), sans
élément de GLPI, en-têtes `no-store` et `noindex`. Les requêtes sans session ne passent pas par le contrôle CSRF de
GLPI (ressource sans état) : la clé est le contrôle d'accès. Depuis la 1.0.3 : une demande par imprimante mais un mail
et une clé par contact (`batch_id`, adresses comparées sans casse) ; la page liste les imprimantes encore ouvertes du
lot, une date de relevé commune (pas après aujourd'hui), et laisse ouvertes celles laissées vides ; `clientreading_day`
(0 à 28) ; anomalies de la réponse (`warnings`) ajoutées une fois (`date_warned`) au digest « Relevés clients à
suivre » ; compteur couleur exigé selon `billing_require_color`.

**Raccordement sans saisie** (`Raccordement::createAutomatic()`, `pickSubnet()`, `createPendingAutomatic()`). Au compte
rendu d'installation (`front/agentreport.php`), sans adresse saisie, hors mode local, réglage allumé : adresses IPv4 de
l'ordinateur de la sonde (`glpi_ipaddresses`, `mainitemtype = Computer`), `pickSubnet()` retient le /24 de la première
adresse privée (10/8, 172.16/12, 192.168/16), carte réelle avant carte virtuelle (`VIRTUAL_PORT`), puis
`createFromInstaller()` comme si « a.b.c.0/24 » avait été saisi (communauté `public` par défaut). Sonde ou adresse
inconnue : le compte rendu est noté `auto` et `cronPrintgestionRaccordements` le reprend (`AUTO_WINDOW`, deux jours),
règle les modules de la sonde, crée, puis réécrit le compte rendu (réseau retenu, raccordement) — une seule tentative
aboutie par sonde. Jamais si la sonde a déjà un raccordement.

**Carte de santé** : `enableInventory()`, `allowXlsx()` (boutons `fix_inventory`, `fix_xlsx`, droit GLPI de
configuration), lignes `billing_schedules` et `client_reading`.

Tests sans base : `.github/ci/test_schedule.php` (périodes, date suivante, adresses, clé, délai de relevé, choix du
réseau), `test_compat.php` (familles).

### beta6 : ce qui s'affiche, à deux niveaux (`inc/userpref.class.php`)

`Userpref::isEnabledByAdmin($item)` lit le réglage de l'administrateur (`configs.enable_prioalerts`,
`configs.enable_ordertoday`, et `Demande::isPathActive()` pour les demandes d'envoi) ; `isHidden($item)` la préférence
de l'utilisateur connecté (table `userprefs`, une lecture par requête) ; `isShown()` = les deux. Utilisé par
`Menu::categories()` (onglets `tn_prio` et `tn_dem`, gardés sur leurs propres pages), `Alertview::renderTodayButton()`,
l'action et l'entrée de clic droit « Mettre en demande d'envoi… ». Réglage coupé par l'administrateur :
`front/alerts.php` et `front/ordertoday.php` répondent 404. L'onglet « Print Gestion » de « Mes préférences »
(`addtabon` sur `Preference`) ne propose que ce qui est allumé et que les droits de l'utilisateur lui montrent
(`getChoices()`) ; l'enregistrement (`front/userpref.form.php`) refait le menu de session. Règle sans base testée :
`fromForm()`. Envois programmés : « Modifier » natif des Actions sur trois champs (`prepareInputForUpdate()`).

### beta6 : le PC d'une sonde (`inc/probe.class.php`)

`PluginPrintgestionProbe` reconnaît le PC d'une sonde et le distingue d'un ordinateur inventorié pour lui-même.
`isProbeAgent()` : agent porté par un ordinateur et utilisé par Print Gestion (`isUsedByPrintgestion()` : cité par
un raccordement, ou acteur d'une tâche « Print Gestion · … ») ; avant la 1.0.2, les modules de découverte et
d'inventaire réseau suffisaient, ce qui marquait aussi des agents installés autrement. `mark()` pose le type d'ordinateur « Sonde imprimantes » (`getTypeId()`, créé au premier marquage), le
statut facultatif (`configs.agent_probe_states_id`) et la mention en commentaire ; d'office seulement si le PC est
bien celui d'une sonde et de personne d'autre (déjà du type, porteur du statut des PC sondes, ou `isUnclaimed()` :
statut vide, ou statut par défaut de l'inventaire sur une fiche née avec la sonde). Appelé par le raccordement, les
écrans des sondes et la tâche `PrintgestionRaccordements` (`markAll()`). `applyStateChange()` reporte un
changement de statut. Deux hooks, déclarés dans `setup.php` : `pre_inventory` (hors session, clé `stdClass` : GLPI
cherche ce hook par classe de l'objet reçu) appelle `filterInventory()`, qui vide les rubriques `DROPPED` de
l'inventaire d'un PC du type « Sonde imprimantes » dont l'agent est une sonde — vidées et non retirées, pour que GLPI retire ce qu'un inventaire précédent avait
importé — et ne lève jamais d'exception ; `pre_item_form` affiche le bandeau de la fiche de l'ordinateur.
À la source, les installeurs posent `NO_CATEGORY` (MSI) et `no-category` (conf.d, local.cfg) avec
`PluginPrintgestionAgentdeploy::NO_CATEGORY` : l'agent d'une sonde neuve n'envoie plus ces rubriques. Les `.bat`
demandent eux-mêmes les droits d'administrateur (`Agentsetting::buildAdminCheckLines()` : relance par
`Start-Process -Verb RunAs`, repère `pg-admin` contre la boucle).
Écrans : `PluginPrintgestionUi::hint()` (bulle), `modalButton()` (détail dans une fenêtre), `statusRow()` (ligne
d'état d'un bloc).

### 1.0.2 : sondes limitées aux imprimantes (`inc/probefilter.class.php`)

`PluginPrintgestionProbefilter` pose et tient une règle d'import de GLPI (`RuleImportAsset`, uuid
`printgestion_probe_filter`, entité racine récursive, ET) : critère du plugin `_printgestion_probe_discovery` = 1 et
`itemtype` différent de `Printer` → action native `_ignore_import` (« Refuser l'import », inscrit dans
`glpi_refusedequipments` avec `rules_id`, et dans le journal de la tâche GLPI Inventory : « ==importdenied== »).

- **Critère** (hooks déclarés dans `hook.php`, `use_rules` dans `setup.php` seulement si le module des sondes ET
  l'interrupteur `probe_filter` sont allumés) : `getRuleCriteria` le décrit (oui/non, condition « est ») ;
  `ruleCollectionPrepareInputDataForProcess` le calcule pour chaque import : « 1 » seulement pour l'équipement
  principal (`$params['class']` instance de `Glpi\Inventory\MainAsset\MainAsset`), en découverte réseau
  (`MainAsset::$is_discovery`, protégée, lue par réflexion ; `isSupported()` vérifie qu'elle existe), envoyé par un
  agent que Print Gestion utilise (`PluginPrintgestionProbe::isUsedByPrintgestion()`, mis en cache par Device_id pour
  la requête). Jamais d'exception : tout échec rend « 0 ».
- **Deux hooks obligatoires** pour tout plugin déclaré sur `RuleImportAsset` : `ruleImportAsset_addGlobalCriteria`
  (GLPI remplace ses critères globaux par ce qu'il rend : rendus tels quels) et `ruleImportAsset_getSqlRestriction`
  (fusionné par `array_merge_recursive` dans la recherche d'un équipement existant, sans contrôle : un tableau, vide
  sauf pour `Printer`, où il ne porte que `ORDER` `is_deleted`, `id`). Deux fiches au même numéro : GLPI prend la
  première ligne rendue, corbeille comprise, et la ressort ; avec l'ordre, la fiche active passe devant. Lu seulement
  si le filtre des découvertes est allumé (`use_rules`).
  Sans l'un ou l'autre, tous les imports de tous les agents casseraient (critères globaux perdus, ou erreur 500 vue au
  banc).
- **Pourquoi l'identité ne lit ni le type de l'agent ni le type du PC** : pendant une découverte, `Agent::handleAgent()`
  écrit sur la fiche de l'agent le type rapporté s'il fait partie de `$CFG_GLPI['agent_types']` (Computer, Phone) : une
  sonde qui croise un téléphone devient « Phone » jusqu'au prochain inventaire de son PC. Et un poste qui a son propre
  statut n'est jamais marqué « Sonde imprimantes ». D'où : raccordement (`agents_id`) ou acteur `[{"Agent":"<id>"}]`
  d'un job `networkdiscovery` / `networkinventory` d'une tâche « Print Gestion · … » (nom jamais traduit).
- **Tenue de la règle** : `ensureRules($full, $active)` la crée si elle manque (puis la place en tête par
  `RuleImportAssetCollection::moveRule(…, MOVE_BEFORE)`) ; en mode complet, remet aussi nom, état, critères, action et
  place. Appelé par l'installation (complet), le formulaire de configuration (interrupteur ou module changé), le
  bouton « Remettre la règle en état », et la tâche `PrintgestionRaccordements` (`maintain()` : seulement si elle
  manque — une règle coupée ou déplacée à la main reste ainsi, l'écran le signale). `getStatus()` / `describeStatus()`
  pour la carte Collecte et la santé de la configuration.
- **Refus répétés** : `cleanRefused()` garde, pour chaque groupe (type, nom, IP, MAC, entité, au moins une adresse) des
  refus de la règle, le plus récent ; les autres sont purgés par `RefusedEquipment::delete(…, true)` (fichier
  d'inventaire compris, `Inventoriable::pre_purgeInventory()`), 500 au plus par passage. Les refus sans adresse
  (ordinateur, téléphone : GLPI n'y garde ni nom ni adresse) ne sont jamais regroupés. L'âge relève de la purge native
  (`purge_refusedequipment`, un mois par défaut).
- **Diagnostic du raccordement** : `Collectsetup::parseDenied()` lit les lignes « ==importdenied== » ([type], [ips])
  du journal de découverte ; une adresse sans équipement dans GLPI mais refusée reçoit un équipement fictif (id 0) du
  type lu : Unmanaged → « pas en SNMP », autre type → `not_printer` avec « non importé dans GLPI ».
- **Désinstallation** : refus de la règle purgés par la classe, puis la règle.

### Points d'entrée (ajax/)

| Endpoint | Action |
|---|---|
| `toner_chart.php` | Données de l'historique des cartouches (GET, JSON, lecture seule) : `Tonerchart::getData()`, imprimante visible |
| `rowcontext.php` | Contexte des lignes d'un tableau natif pour le menu clic droit (GET, lecture seule, périmètre de l'utilisateur) — voir ci-dessus |
| `manual_reading.php` | Relevé manuel d'une imprimante sans sonde (POST, JSON) : `Manualreading::record()`, droit Alertes toner en modification — voir ci-dessus |
| *(action de masse « Commander »)* | **Seul parcours de commande directe** : `Alertview::processOrder()` → `createPurchaseOrder()` (expéditions + fichier + mail Achats en transaction), droit validation UPDATE |
| `update_expedition.php` | Marquer expédié (transporteur + tracking) → `markShipped()` |
| `edit_expedition.php`, `reassign_expedition.php` | Édition / réassignation vers une autre imprimante |
| `resolve_alert.php` | Ignorer une alerte « mauvaise imprimante » (suspendre / réactiver : actions de masse de l'écran des alertes) |
| `collect_status.php` | 1.0.4 : état du calcul des pages Sondes et Imprimantes collectées (GET, JSON) : demande en attente, relais à lancer |
| `collect_rebuild.php` | 1.0.4 : relais du calcul de ces pages quand la tâche de chaque minute ne l'a pas pris (POST, une fois par écran) |
| `link_bls.php`, `expedition_bls.php` | Lier des BL du plugin Gestion à une expédition (identifiant local ou « sage:<n°> » préparé dans l'entité de l'expédition) ; lister les BL liés. `link_bls.php` : sélection entière ou rien (transaction) ; `ok` vrai seulement si tout est enregistré, sinon `errors` et aucune liaison modifiée |

**BL du plugin Gestion** (`Security::getBlForExpedition()`) : un BL n'est utilisable pour une expédition que s'il existe et
si son entité est celle de l'expédition (figée à sa création) ou une entité parente (BL d'un groupe couvrant ses sites),
dans le périmètre de l'utilisateur (`Security::getBlEntities()`) ; jamais une entité sœur, même visible du compte.
Appliqué à `update_expedition.php` (BL posté avec « expédiée » : refus, rien d'écrit), à `search_bls.php` (recherche
dans la modale, filtrée par l'expédition), à `link_bls.php` (identifiant posté ou BL Sage déjà présent localement dans une autre entité : refusé et
signalé dans `errors`) et à `expedition_bls.php` (un lien antérieur vers le BL d'un autre client n'est jamais relu). BL
inexistant et BL d'un autre client reçoivent le même refus : l'existence d'un document d'un autre client n'est pas
révélée.

CSRF : la validation est faite par le `CheckCsrfListener` de GLPI 11 **avant** le chargement
des fichiers ajax (token `X-Glpi-Csrf-Token`). Ne PAS rajouter de `Session::checkCSRF()` dedans
(le token serait déjà consommé → exception).

---

### Suivi des colis GLS (`inc/glsclient.class.php`, `inc/glstracking.class.php`)

- **GLS seulement**, par une interface (`Carrierclient`) et une classe. UPS n'a pas d'API dans le code : seule sa page
  de suivi publique est lue, en plus (section suivante).
- **Le suivi ne décide de rien** : il n'écrit que ses colonnes `tracking_*`. Le statut de l'expédition ne bouge que
  par les gestes du plugin (BL signé, pose détectée, actions) ; un colis « livré » n'autorise aucune nouvelle commande.
- **Numéro** : la saisie brute est conservée et affichée ; la clé interrogée est `Glsnumber::clean()` puis, sur
  `E_404_01` seulement et pour dix caractères alphanumériques, le Track ID à huit (repli unique, journalisé,
  mémorisé avec le suffixe à part).
- **Cadence et bornes** : tâche horaire, jamais au chargement d'une page ; une ligne par heure au plus ; paquets de
  dix ; 80 % du quota (500/jour) ; disjoncteur à cinq échecs techniques ; 429 = plus d'appel de la journée ; inconnu :
  24 h puis trois cycles ; 30 jours sans mouvement : « sans nouvelles » ; final : plus jamais.
- **Transporteurs** : GLS, UPS et Autre proposés à l'expédition (`Expedition::CARRIERS_OFFERED`) ; Chronopost reste lisible sur les expéditions qui le portent, jamais offert ni accepté à neuf. Un colis UPS ou Autre n'affiche que le numéro saisi.
- **Codes** : énumération fermée dans `Glstracking::STATUS_LABELS` ; finaux `DELIVERED`, `CANCELED`, `FINAL` ;
  `DELIVEREDPS` (point relais) distinct et toujours interrogé ; `NOTPICKEDUP` et `NOTDELIVERED` = anomalies, en rouge
  « à signaler aux Achats » ; code inconnu = non final, journalisé. Les codes d'événement ne pilotent rien.
- **Affichage** (liste des expéditions, cartes « expédition en retard ») : identique pour tous les profils, rien de

### MBE, intermédiaire de transport (`inc/mbeclient.class.php`) — étape 1 : identifiants et test

- **MBE n'est pas un transporteur** : c'est l'intermédiaire par lequel les cartouches du stock partent chez le client,
  confiées à GLS ou à UPS. Il n'entre pas dans `Expedition::CARRIERS_OFFERED` ; le transporteur réel et son numéro se
  saisissent comme aujourd'hui, MBE se retrouvera par ce numéro (étape suivante). Aucune création d'expédition, ni
  maintenant ni par déduction : l'API documentée est en lecture seule.
- **Cette étape** : la carte « MBE (intermédiaire de transport) » de la configuration (identifiant API et passphrase,
  chiffrés GLPIKey, `Config::SECRET_FIELDS` ; l'identifiant est réaffiché, la passphrase jamais, « définie le »,
  « Remplacer », « Retirer les identifiants »), « Tester la connexion » et la ligne « Identifiants MBE » de la carte
  Santé. Rien d'autre n'appelle MBE. Longueur maximale d'un identifiant ou d'une passphrase : 150 caractères
  (`Mbeclient::MAX_CREDENTIAL_LENGTH`), pour que la valeur chiffrée tienne dans `varchar(255)`.
- **Appel** : `POST https://api.mbeonline.fr/ws` (jamais `/ws/ws`), SOAP 1.1, `Content-Type: text/xml`, `SOAPAction`
  vide, HTTP Basic identifiant:passphrase et le bloc `<Credentials>` dans le conteneur ; adresse et système (`FR`) sont
  des constantes, pas des réglages. Enveloppe construite avec DOM, valeurs en nœuds texte : seul le nom de l'opération
  porte le préfixe du namespace MBE, les éléments internes restent sans namespace (préfixés, MBE répond 500,
  NullPointerException). Pas d'extension `soap` : Guzzle (proxy de GLPI, TLS vérifié, redirections non suivies) et DOM.
  Lecture de la réponse par XPath sans préfixe (`local-name()`), sans accès réseau (`LIBXML_NONET`).
- **Trois formes d'erreur** : 401/403 = identifiants ou droits (`auth`, « réessayer ne change rien », la carte Santé
  passe au rouge tout de suite) ; 500 = requête refusée (`request`, le format en cause) ; réseau et autres 5xx =
  technique (`network`, `server`). `Status ≠ OK` dans un 200 = `request` avec le texte des `Errors`, masqué.
- **Jamais un secret** : `mask()` retire identifiant, passphrase, en-tête `Basic` et liens signés (`X-Amz-…`) de tout
  texte rendu ; les messages HTTP ne reprennent pas le corps de la réponse.
- **Colonnes** : `glpi_plugin_printgestion_configs.mbe_username`, `.mbe_passphrase`, `.mbe_secret_date` ;
  `glpi_plugin_printgestion_expeditions.mbe_master_tracking` (référence `MasterTrackingMBE` mémorisée sur la ligne,
  posée dès la 1.0.0 parce que le suivi l'utilisera ; vide tant qu'aucune interrogation n'existe).
  diagnostic ; sans clés, l'écran est exactement celui d'avant. **Santé** : quatre lignes pour l'administrateur
  (clés, dernier appel réussi, échecs consécutifs, quota du jour).
- **Secrets** : `gls_client_secret` chiffré (GLPIKey), jeton chiffré dans le cache ; ni l'un ni l'autre dans une page,
  un message ou un journal. Harnais `tests/securite/suivi_gls.py` (65 contrôles, transport et transporteur simulés,
  copies d'écran des deux profils hors dépôt).

### Pages de suivi publiques UPS et GLS (`inc/publicclient.class.php`, `inc/publictracking.class.php`)

- **En plus, sans rien remplacer** : l'API GLS, MBE et le BL signé font exactement ce qu'ils faisaient. Pour chaque
  expédition UPS ou GLS **partie et pas encore livrée**, `Publictracking::poll()` lit ce qu'affichent les pages de
  suivi d'UPS et de GLS France — le JSON que chaque site appelle lui-même, sans compte ni clé. Dernière étape de la
  tâche `PrintgestionTrackingUpdate`, après GLS et MBE : elle ne lit que ce qu'aucune autre source n'a constaté
  livré. Pour UPS, c'est la seule lecture du transporteur lui-même.
- **Ce ne sont pas des API publiées** : ni contrat ni documentation. Formes relevées le 19/10/2026 sur des envois réels
  (jamais recopiés dans le dépôt), décrites en tête de `Publicclient`. Le jour où un site change sa page, la lecture
  échoue (exception typée, journalisée, carte Santé au rouge) et ne conclut jamais rien par défaut.
- **UPS** : `GET Track/GetLookupData` pose le cookie `X-XSRF-TOKEN-ST` (session anonyme, une par passage, jamais
  écrite) ; `POST Track/GetStatus` avec l'en-tête `X-XSRF-TOKEN`, **un numéro par appel** (deux numéros : 402). La
  clé de contrôle du numéro « 1Z » est vérifiée avant tout appel (`isUpsNumber()`) : UPS répond aussi 402 à une clé
  fausse, et un 402 sur un numéro valide ne peut alors vouloir dire qu'une chose, la page a changé. La page est gardée
  par un **filtre anti-robots** (403 « Access Denied », constaté pendant la mise au point) : on ne le contourne pas —
  le plugin se présente sous son nom (`USER_AGENT`), et un refus met UPS de côté six heures.
- **GLS France** : `GET consignee-ws/api/v1/command/public/codes/{Track ID}`, 8 caractères en majuscules ; le code à
  10 de l'étiquette rend 404, d'où les clés essayées dans l'ordre (`glsKeys()`) : celle que l'API GLS a déjà validée
  (`tracking_key`), la saisie nettoyée, puis son Track ID à 8 (même repli que `Glsnumber`). **Seul le STATUT fait
  foi, jamais le type** : le type `LIV` n'est qu'un passage du livreur, qui peut échouer (type `LIV`, statut `PBA` :
  non livré, adresse à préciser). Remise = statut `LTV` ou `LIV` (`LTL`, `LIL`, `LIT`, `LTT` repris du hub JCD, non
  observés) du **colis** (`statutColis`) ou de son **dernier** événement (tri sur `datereference` puis
  `chronoEvenement`) : l'état actuel, jamais un événement passé suivi d'autre chose. Lire le type a fait passer
  « livrée » un colis non livré puis revenu en agence (constaté le 21/10/2026, corrigé le jour même). Dates en heure
  de Paris sans décalage ; la date nulle `0001-01-01` est ignorée.
- **Verdicts** (`Publicclient::STATUS_*`) : seul `delivered` (remis au destinataire) devient un constat remis à
  `Delivery`, source `ups` ou `gls`, daté de l'événement, détail « UPS (suivi public) : … » ou « GLS (suivi public) :
  … ». **Point relais** (`relaisGlsColis` / `relaisglsEvenement` renseignés, ou `isDeliveredToUAP` sans
  `isPickedUpByCustomer`) = pas livré, même règle que `DELIVEREDPS`. **Retour** à l'expéditeur = jamais livré,
  journalisé. **Anomalie** (passage raté, adresse à préciser…) : rien n'est constaté, journalisée le jour même.
  Numéro inconnu, numéro mal formé : comptés dans le journal de la tâche, rien n'est écrit.
- **Aucune colonne** (le schéma de la 1.0.0 n'en ajoute pas sur une base installée) : tout tient dans `glpi_configs`,
  contexte `plugin:printgestion` — `public_tracking_enabled` (interrupteur, absent = activé), `public_last_poll`,
  `public_{ups,gls}_{last_success,failures,last_error,blocked_until}`. Les colonnes `tracking_*` de l'API GLS ne sont
  jamais écrites.
- **Cadence et bornes**, déduites : un passage par heure au plus ; expéditions parties depuis 30 jours au plus (ou sans
  date de départ), 150 par passage, les plus anciennes d'abord ; un appel à la fois, pause d'une demi-seconde ; 403 ou
  429 = transporteur laissé de côté six heures ; cinq échecs techniques consécutifs = arrêt de ce transporteur pour le
  passage.
- **Écran** : carte « Vérification par les pages de suivi publiques (UPS, GLS) » (interrupteur, « Tester la
  connexion » : un numéro UPS inventé à la clé juste et un code GLS inventé, que chacun doit dire inconnus) et ligne
  de la carte Santé (dernier appel réussi, échecs, refus d'accès par transporteur), verte tant que rien n'est à
  corriger — jamais « à confirmer », pour ne pas retirer « Configuration : complète » à une installation qui n'a rien
  à régler.

## 6. Circuits mail — notifications natives, règle d'or : REGROUPER

> Principe directeur (décision projet) : **jamais N mails identiques quand 1 mail groupé suffit.**
> Les listes dans les corps de mail sont plafonnées à `Expedition::MAIL_LIST_MAX` (20) lignes
> (« … et N autres ») ; le détail complet part en **pièce jointe Excel** quand pertinent.

Depuis l'audit « natif d'abord » (septembre 2026), **chaque envoi du plugin est une notification native de GLPI**
(`NotificationTarget`, `NotificationTemplate`, `QueuedNotification`) : gabarit, activation et destinataires se
règlent dans Configuration → Notifications. `PluginPrintgestionNotify` (`inc/notify.class.php`) tient la liste des
circuits, les crée à l'installation et émet les événements ; trois cibles portent les balises :
`NotificationTargetAlert` (alerte toner), `NotificationTargetPurchaseorder` (commande, planification, courtoisie,
commande non transmise), `NotificationTargetExpedition` (suivi de colis, rappel d'installation).

### 6.1 Destinataires par rôle

4 rôles configurables (Configuration → Print Gestion → Rôles & notifications) : `planif`, `achat`, `commercial`,
`technicien`, chacun un groupe GLPI **ou** une liste d'utilisateurs GLPI. Ils sont proposés dans Configuration → Notifications
comme destinataires « Rôle Planification / Achats / Commercial / Technicien (Print Gestion) » (`Notify::ROLE_*`,
identifiants 7311–7313 et 7315 du type utilisateur) et résolus **au moment de l'envoi** (`Alert::resolveUsersForRole()` : identifiant,
nom, adresse par défaut, langue). Ajoutés par leur adresse au type « utilisateur GLPI » (`Notify::addUser()`) :
liens vers GLPI et pièces jointes comme pour un utilisateur, **sans le filtre d'entité** que GLPI applique aux
destinataires donnés par identifiant — un rôle est une liste d'adresses réglée par l'administrateur, comme avant.
L'**auteur** de la commande (`NotificationTargetPurchaseorder::AUTHOR`, 7301) est en copie des mails Achats et
planification ; le **contact des imprimantes** (`Notify::PRINTER_USER`, 7314 : lieu de livraison, utilisateur, entité) reçoit la courtoisie. L'administrateur
peut ajouter n'importe quel destinataire GLPI (profil, groupe) sur chaque notification. Un destinataire = un mail
(GLPI n'envoie pas de copie carbone) ; une adresse n'est servie qu'une fois par événement.

**beta5** : un quatrième rôle, `technicien` (`Notify::ROLE_TECHNICIEN`, 7315), et deux destinataires particuliers —
`Notify::TRANSFER_ROLES` (7316 : les rôles cochés au moment du transfert d'une alerte, option `roles`, jamais une
adresse venue du formulaire) et `Notify::GIVEN_RECIPIENTS` (7317 : les destinataires passés par l'appelant, option
`recipients` : envoi programmé, contact d'un relevé).

### 6.2 Les circuits

| Circuit | Objet / événement | Destinataires à la création | Pièce jointe |
|---|---|---|---|
| Commande aux Achats (toujours active) | `Purchaseorder` / `purchaseorder_sent` | rôle Achats, auteur | fichier Gesconso archivé (document de la commande) |
| Cartouche à expédier, 1 ligne | `Purchaseorder` / `purchaseorder_planif` | rôle Planification, auteur | — |
| Cartouches à expédier, N lignes | `Purchaseorder` / `purchaseorder_planif_group` | rôle Planification, auteur | fichier Gesconso archivé |
| Courtoisie client (par contact) | `Purchaseorder` / `purchaseorder_courtesy` | contact des imprimantes (lieu de livraison, utilisateur, entité) | — |
| Commande non transmise (> 4 h, file ordinaire) | `Purchaseorder` / `purchaseorder_not_sent` | administrateur, auteur | — |
| Alerte toner (digest horaire) | `Alert` / `toner_alert` | rôle Commercial | — |
| Suivi de colis (marquer expédié) | `Expedition` / `expedition_shipped` | rôle Commercial | — |
| Rappel installation (digest) | `Expedition` / `expedition_reminder` | rôles selon l'ancien réglage (planif / commercial / les deux) | — |
| Alerte transférée (beta5, active à la création) | `Alert` / `alert_transfer` | rôles choisis au transfert (Planification, Technicien) | — |
| Compteurs programmés (beta5, active) | `Billingschedule` / `billing_report` | destinataires réglés sur l'envoi | fichier Excel de la période (document de l'envoi) |
| Relevé demandé au client (beta5, active ; ne part que si le réglage est allumé) | `Readingrequest` / `clientreading_request` | contact de l'imprimante | — |
| Relevé client sans réponse (beta5, digest ; 1.0.3 : relevés reçus avec une anomalie aussi, « Relevés clients à suivre ») | `Readingrequest` / `clientreading_overdue` | rôle Commercial | — |
| Code du lien d'installation (1.0.5, active) | `Installlink` / `installlink_code` | adresse donnée en créant le lien, et elle seule | — |
| Lien d'installation (1.0.6, active) | `Installlink` / `installlink_send` | la même adresse, et elle seule | — |
| Sonde sans contact, imprimantes qui ne remontent plus (créées inactives) | `Agentalert` / `agent_silent`, `printer_silent` | administrateur de GLPI | — |
| Erreur rencontrée sur une sonde (1.0.3, créée inactive ; réglage Agent cleanup) | `Agentalert` / `probe_error` (une par sonde) | administrateur de GLPI | — |

Le relevé demandé au client part par contact (1.0.3) : un événement par contact, toutes ses imprimantes dues ce
jour-là (`##printgestion.printers_list##`, `##printgestion.count##`, `##printgestion.printer##` = « A, B et C » ;
`location` seulement pour une imprimante seule). Les cartes « Cartouche posée avant l'envoi » et les tickets
automatiques n'envoient aucun mail du plugin (un ticket suit les notifications natives de GLPI).

- **Envoi immédiat et résultat connu** : les cibles déclarent leurs événements dans `getEventsToSendImmediately()`,
  GLPI envoie dès la mise en file ; `Notify::raise()` relit ensuite `glpi_queuednotifications` (lignes créées
  pendant l'émission) : `sent_time` posé = parti. Un message que GLPI n'a pas pu remettre est **retiré de la file**
  (elle le renverrait d'elle-même plus tard, et une commande partirait deux fois) et l'erreur du serveur mail est
  rendue à l'appelant (`reason` : `disabled`, `inactive`, `no_recipient`, `failed`, `exception`) ; l'appelant garde
  ses gestes d'avant : commande « non transmise » et « Renvoyer aux Achats », alertes `mail_sent = 0` reprises au
  passage suivant (sauf mail « toner bas » parti pour une partie des destinataires, `sent` > 0 : noté parti, sinon
  ceux qui l'ont reçu le recevraient chaque heure — `Alert::isDigestSent()`), rappel recommencé. Les notifications de
  GLPI désactivées (`use_notifications`, `notifications_mailing`) sont une cause explicite, plus un envoi silencieux à
  côté.
- **Commande** (`Expedition::sendPurchaseOrderMail($order)`, appelée par `Purchaseorder::send()`) : au moins un
  destinataire du rôle Achats reste obligatoire (l'auteur seul ne vaut pas commande) ; le fichier archivé est
  rattaché à la commande (`Notify::ensureDocumentLink()`, `glpi_documents_items`) et la notification l'attache
  (`attach_documents = ATTACH_ALL_DOCUMENTS`) ; le fichier absent, vide ou illisible est refusé avant l'émission,
  comme avant. Les lignes du mail sont celles gardées avec la commande (`mail_rows`) : un renvoi envoie la même chose.
- **Planification** (`sendOrderPlanifMail($order)`) : une ligne → `purchaseorder_planif` ; plusieurs →
  `purchaseorder_planif_group` (fichier joint) ; chacune se rabat sur l'autre si elle est inactive (le gabarit
  groupé manquait : le gabarit simple servait). Les balises suivent le nombre de lignes, pas l'événement.
- **Courtoisie** (`sendOrderCourtesyMails($order)`) : regroupée par **destinataire** (clé = adresses du contact,
  triées) — un contact couvrant 3 imprimantes reçoit 1 seul mail (`##printgestion.printers_list##`) ; un événement
  par contact, ses adresses en option `recipients`. Destinataires (`resolveCourtesyRecipients()`, lieu de livraison
  gardé dans `mail_rows`), la première source qui donne une adresse : **adresses mail du commentaire du lieu de
  livraison** ou du lieu parent le plus proche qui en porte, puis **utilisateur de la fiche imprimante** (adresse
  par défaut), puis **messagerie de l'entité** ou d'un parent jusqu'à l'entité qui porte le code. Les adresses
  lues hors des utilisateurs GLPI partent au type « externe » (`NotificationTarget::EXTERNAL_USER`). Aucune : pas
  de mail pour cette imprimante, compté et signalé à la fin de la commande ; un mail en échec aussi (« Échec d'envoi de
  N mail(s) de courtoisie »), sans nouvel essai plus tard.
- **Digests** (`Alert::sendPendingAlerts()`, `Expedition::sendInstallReminders()`) : les items du passage sont
  collectés d'abord (anti-doublon 24 h par item dans `glpi_plugin_printgestion_alerts`), puis **un seul
  événement** est émis sur un objet vide (`getEmpty()`, `entities_id => 0`) avec la liste en option (`pending`,
  `items`), comme `CartridgeItem::cronCartridge()` ; 1 seul item → balises unitaires détaillées.
- **Suivi de colis** (`notifyShippedToCommercial()`) : l'expédition elle-même est l'objet de l'événement.
- Un circuit dont la notification est inactive ne fait rien et ne journalise rien ; sans destinataire, rien non
  plus (comme avant) ; un échec d'envoi est journalisé (`printgestion.log`) et, pour la commande, affiché.

### 6.3 Gabarits de notification

- **Source de vérité des textes par défaut : `hook.php` → `plugin_printgestion_template_definitions()`** (fonction
  pure, les 20 gabarits du plugin). À chaque install/« Mettre à jour », `plugin_printgestion_create_templates()` crée les
  gabarits **manquants** des circuits (un gabarit modifié n'est jamais réécrit : voir plus bas), avec pour type l'objet
  de leur circuit (`Notify::getTemplateTypes()` ; les anciens types `Printer` puis `Ticket` sont corrigés) ; les
  identifiants restent stockés dans la configuration (`gabarit_*`, dont `gabarit_suivi`) et servent à `Notify::install()`.
- **Notifications** (`Notify::install()`, idempotent, jamais modifiées ensuite ; appelé par « Mettre à jour », et à
  la première utilisation si aucune n'existe — plugin mis à jour par copie des fichiers — via
  `Notify::ensureInstalled()`, qui charge `hook.php` par `Plugin::includeHook()` — en navigation ordinaire GLPI ne
  le charge pas, et la création sautait sans rien dire jusqu'au 02/10/2026) : créées à l'entité racine,
  récursives, avec le gabarit choisi dans la configuration (sinon le gabarit du plugin de ce nom), **dans l'état
  qu'avait le circuit** (gabarit choisi = active ; la commande aux Achats toujours active), les destinataires d'avant
  et le réglage des pièces jointes. À la première création du suivi de colis, si le gabarit « Information client
  toner » avait été personnalisé, le gabarit de suivi en reprend le texte (il servait aux deux).
- **Langue** : le gabarit est rendu dans la langue du destinataire si sa traduction existe (ou une traduction par
  défaut), sinon la première disponible (`Notify::pickLanguage()`) — l'ancien repli sur le français.
- **Sujet** sans le préfixe « [GLPI] » (`getSubjectPrefix()` vide) : les sujets ne changent pas ; le pied de page
  natif (« Généré automatiquement par GLPI », signature) s'ajoute au corps.
- **Aperçu** : `docs/apercu_gabarits.html`, régénérable par `php tools/generate_apercu.php`
  (lit les vraies définitions, aucune BDD).
- **Présentation (1.0.7)** : `PluginPrintgestionMailtemplate`. `frame()` donne le cadre (carte blanche, titre, corps,
  pied), en tableaux et styles en ligne : une messagerie ne lit pas les styles de GLPI. Ni logo, ni société, ni réglage :
  l'administrateur les ajoute dans le gabarit, le logo dans la case vide à gauche du titre. Une valeur qui peut manquer
  est entourée de `##IF…##`, pour ne pas laisser de ligne vide.
- **Mise à jour des gabarits (1.0.7)** : chaque définition porte `previous`, les empreintes de tous les textes livrés
  avant. `Notify::upgradeTemplates()` lit chaque exemplaire, dans toutes ses traductions : un texte livré avant prend le
  texte actuel sur place, même numéro ; un texte modifié est gardé. Elle passe à chaque « Mettre à jour », avant chaque
  envoi des relevés demandés et une fois par base par `Schema::lateData()` (étape `mail_style`).
- **Carte « Modèles de mails »** (onglet Notifications des réglages, droit de modifier la configuration) :
  `Notify::mailDefs()` donne le gabarit employé par chaque notification, `Mailtemplate::card()` son état.
  « Reprendre le nouveau modèle » (`handlePost()`) écrit le texte actuel dans ce gabarit.
- **Gabarit supprimé ou vidé** : `Notify::repairTemplates()`, avant chaque envoi et à chaque « Mettre à jour », le remet
  avec le texte du plugin et le relie à sa notification. Un gabarit de l'administrateur et une notification réglée pour
  le navigateur seulement ne sont pas touchés ; une notification inactive le reste.
- **Balise du niveau (1.0.3)** : `Notify::upgradeLevelTag()` remplace `##printgestion.level##%` par
  `##printgestion.levelpercent##` dans tous les gabarits du plugin, toutes langues, retouchés compris, une fois par base
  (étape `level_tag` du repère `late_data_done`) : un `##printgestion.level##%` remis ensuite à la main reste.

### 6.4 Balises disponibles

`##printgestion.printer##`, `client`, `toner`, `level`, `levelpercent` (1.0.3 : « 45 % », ou « niveau non chiffré »
quand l'imprimante ne chiffre pas ; `level` vaut alors « ? », et `toner` ajoute « , presque vide selon
l'imprimante »), `days`, `cartridge`, `contract`, `carrier`, `tracking`,
`cartridges_list` (liste HTML détaillée), `printers_list` (liste imprimantes, courtoisie), `count`, `glpi_url`,
déclarées par `Notify::addTags()` (onglet « Balises disponibles » du gabarit) et posées à vide par
`Notify::getDefaultTags()` : toute balise non fournie ressort vide. Les listes HTML sont reconnues comme telles par
GLPI (`RichText`) et assainies ; les autres valeurs sont échappées. `stock` reste reconnue, toujours vide. Les
gabarits des commandes disposent aussi des balises `##order.*##` (identifiant, date, auteur, origine, lignes,
tentatives, dernière erreur, URL).

---

## 7. Tâches cron (classe `Reminder`)

| Tâche | Fréquence par défaut | Contenu |
|---|---|---|
| `PrintgestionSnapshotReadings` | quotidienne | Snapshot toner + bootstrap cartouches natives + détection changements + purge relevés > 400 j |
| `PrintgestionCheckAlerts` | horaire | Calcul alertes + **digest mail commercial** + **digest rappels installation** + rebuild `alertview` |
| `PrintgestionTrackingUpdate` | **toutes les 12 heures** (valeur initiale, réglée ensuite dans GLPI ; deux passages par jour suffisent aux deux suivis) | Dans l'ordre : rattrapage des BL signés du plugin Gestion (le cas normal part de la signature elle-même), puis `Glstracking::poll()` qui range ce que GLS publie et constate les remises, puis `Mbetracking::poll()` qui apparie ce qui ne l'est pas et **recoupe son statut avec celui que GLS vient d'écrire**, enfin `Publictracking::poll()` qui lit les pages de suivi publiques d'UPS et de GLS France pour ce qui reste parti et non livré. Rien sans clés pour l'API GLS et MBE ; les pages publiques n'en demandent pas (interrupteur, activé par défaut) |
| `PrintgestionProposeDemandes` | horaire, **enregistrée désactivée** | Demandes d'envoi proposées à partir des alertes, regroupées par client et site (`Demande::proposeFromAlerts()`) |
| `PrintgestionCheckAgentVersion` (classe `Agentsetting`) | hebdomadaire | Dernière version publiée de GLPI Agent sur GitHub (une saisie à la main est gardée) ; si elle est plus récente que la version servie et pas validée, son contrôle de compatibilité avec les installeurs (`Agentcompat::checkLatest()`) — rien n'est servi pour autant |
| `PrintgestionSilentProbes` (classe `Agentalert`) | quotidienne | Alertes « sonde sans contact » et « imprimante qui ne remonte plus » : ouverture, fermeture, notifications |
| `PrintgestionCollectSchedule` (classe `Collectfrequency`) | 15 minutes | Fréquence des relevés de chaque entité appliquée aux tâches GLPI Inventory des raccordements (date de début) |
| `PrintgestionBillingReports` (classe `Billingschedule`, beta5) | quotidienne | Envois programmés des compteurs dont la date est atteinte ; un envoi en échec garde sa date |
| `PrintgestionClientReadings` (classe `Readingrequest`, beta5) | quotidienne, plage 8 h – 18 h | Relevés demandés aux clients (imprimantes sans sonde), clôture des demandes devenues sans objet, mail « à appeler » ; rien tant que le réglage est coupé, rien le week-end |
| `PrintgestionEntityScope` (classe `Entityscope`) | quotidienne | Entité des données techniques recalée sur celle de l'imprimante ou du contrat, chaque écart corrigé journalisé en erreur ; lignes orphelines signalées ; données commerciales jamais lues |
| `PrintgestionRaccordements` (classe `Raccordement`) | 10 minutes | Raccordements en cours ; veilleurs des sondes (`Probeevent::watch()`), alertes et mails des sondes en erreur (`Agentalert::refreshProbeErrors()`), commandes à distance expirées (`Probecommand::expire()`), règles « Ne plus remonter » tenues (`Printerexclusion::maintain()`) |
| `PrintgestionAutoTickets` (classe `Autoticket`, 1.0.3) | 5 minutes | Tickets automatiques : épisodes ouverts, complétés en suivi, refermés ; rien tant que la carte est coupée |

1.0.3 : `PrintgestionSnapshotReadings` constate aussi la pose des toners sans pourcentage livrés
(`Cartridgehistory::detectStateInstalls()`) et reprend les envois sur un emplacement disparu
(`Expedition::reconcileOrphanSlots()`) ; `PrintgestionCheckAlerts` fait les rappels et les demandes avant son unique
calcul des alertes, puis retire les masquages devenus sans objet (`Prioritymute::cleanup()`) ;
`PrintgestionBillingReports` rattrape les périodes manquées (`billing_catchup_max`).

1.0.4 : `PrintgestionRebuildAlerts` (chaque minute) tient aussi la couverture des sondes à jour (toutes les
10 minutes), écrit la ligne des relevés d'état de la demi-heure et traite les recalculs demandés par les pages Sondes
et Imprimantes collectées ; `PrintgestionSnapshotReadings` efface le journal des raccordements de plus de 365 jours,
même module toner coupé ; `PrintgestionRaccordements` ferme les raccordements où plus rien n'attend, revoit les
raccordements fermés qui attendent des niveaux, confirme la version de GLPI Inventory et seul fait `expire()` des
commandes ; `PrintgestionCollectSchedule` repousse les tâches sans cible ; `PrintgestionTemoinCron` note les pannes du
cron système (plus d'une heure sans passage) et `PrintgestionSilentProbes` n'alerte plus sur les imprimantes muettes
pendant 24 h après la reprise d'une panne d'au moins 6 h. Aucune tâche nouvelle.

1.0.5 : `PrintgestionSnapshotReadings` efface aussi les clés et les liens d'installation finis depuis plus de 90 jours,
même module toner coupé ; `PrintgestionCollectSchedule` laisse sans date de début une tâche relancée à la main jusqu'au
retour de la sonde. Aucune tâche nouvelle.

Les 4 premières tâches sortent immédiatement (`return 0`) si la feature `toner` est désactivée, les 3 du module
Déploiement Agent si la feature `deploiement` l'est. Toutes sont enregistrées par `Reminder::install()`, sauf `PrintgestionEntityScope` (`Entityscope::install()`), qui
tourne quels que soient les modules actifs.
Un groupe client/site en échec termine `PrintgestionProposeDemandes` en erreur d'exécution (exception après le
bilan), jamais en succès. `PrintgestionProposeDemandes` est enregistrée désactivée : une ligne proposée bloque la commande de sa
cartouche depuis l'écran des alertes jusqu'à son export ou son annulation. L'activer quand l'export des
demandes validées est en service. Une mise à jour du plugin ne change pas l'état choisi.

---

## 8. Droits et profils

8 droits (`Profile::initProfile()`, ALLSTANDARDRIGHT au profil ayant `config` UPDATE à l'install) :

| Droit | Protège |
|---|---|
| `plugin_printgestion_contrats` | Dashboard contrats / Liste (READ) ; onglet « Coûts » des contrats, tarifs à la page et forfaits mensuels : READ voir, UPDATE modifier (« Éditer les tarifs »), toujours avec le droit natif sur le contrat |
| `plugin_printgestion_miseenservice` | Module « Mise en service » : CREATE pour mettre une imprimante sous contrat, PLUS les droits natifs de GLPI — créer un contrat (`Contract::canCreate()`) ou une imprimante (`Printer::canCreate()`) quand le formulaire les crée, modifier le contrat ou l'imprimante pour les relier (`canAddItem()`, la condition des onglets natifs « Éléments » et « Contrats »), puis la règle native du lien (`Contract_Item::can(-1, CREATE, …)` dans la transaction : entités compatibles, nombre maximal d'éléments du contrat ; refus journalisé en avertissement) ; sans droit de création, le mode « existant » est présélectionné ; contrat et imprimante déjà liés : dit tel quel, rien n'est écrit ; entité cible, contrat, imprimante et lieu toujours dans le périmètre du compte, contrôlés avant toute écriture. Accordé une fois (`Profile::ensureMiseEnServiceRight()`, réglage `miseenservice_right_granted`) aux profils qui avaient contrats UPDATE ; préparé par l'installation et, sans « Mettre à jour », une fois par session par `plugin_init` (drapeau posé après succès, trois essais au plus ; menu de session retiré en entier pour être reconstruit avec le module) |
| `plugin_printgestion_dashboard` | Alertes toner (dashboard + actions) ; onglet « Seuils d'alerte » des imprimantes (UPDATE pour enregistrer) |
| `plugin_printgestion_expedition` | Expéditions (UPDATE pour agir) |
| `plugin_printgestion_validation` | Demandes d'envoi : READ voir, UPDATE modifier / valider / annuler (file aussi visible avec `dashboard` READ, sans agir) |
| `plugin_printgestion_deploiement` | Collecte SNMP / Déploiement Agent : READ voir et télécharger l'installeur et les paquets de consigne, page « Sondes », onglet de la fiche Agent, cartes du tableau de bord, commandes à distance et leurs résultats ; UPDATE raccorder des imprimantes, régler la fréquence des relevés et le rythme des erreurs de l'entité (avec `config` UPDATE), régler la mise à jour des sondes, marquer le PC sonde, envoyer une commande à distance ; « Contrôle de la remontée » |
| `plugin_printgestion_sage` | Référentiel Sage : UPDATE import des référentiels (adresses, articles) ; READ sans écran propre |
| `plugin_printgestion_billing` | Coût à la page : écrans et onglet de la fiche imprimante (prix et coûts ; jamais le seul droit sur l'imprimante) |
| `plugin_printgestion_config` | Configuration du plugin (tickets automatiques compris) + mappings SNMP ; onglet « Print Gestion » des cartouches (liaisons SNMP) : READ voir, UPDATE enregistrer, toujours avec le droit natif sur la cartouche |

À l'installation, seul le profil qui installe reçoit les droits du plugin (`Profile::createFirstAccess`) ; les autres
profils partent à zéro et se règlent dans Administration → Profils → Print Gestion.

1.0.4, aucun droit nouveau. Ce que demandent les gestes nouveaux :
- **Déplacer la sonde** : `deploiement` UPDATE, plus les droits natifs Entités (modification, pour le TAG), Transférer
  (lecture), Ordinateurs et Agents (modification), et dans GLPI Inventory Plages IP et Tâches (modification) ; toutes
  les entités en jeu dans l'entité active (sinon un bouton « Passer en structure complète », pas un refus de droit).
- **Relever quand même** : `deploiement` UPDATE et Imprimantes (modification) ; l'entité du raccordement et celle de
  l'imprimante dans les entités de l'utilisateur.
- **Adopter** une clé de sonde refusée : `config` UPDATE et `deploiement` UPDATE.
- **Ramener ici** (raccordement) : inchangé (Imprimantes modification, Transférer, plusieurs entités visibles).
  Refusé pour un doublon de numéro de série quels que soient les droits, comme **Restaurer**.

1.0.5, aucun droit nouveau. **Partager un lien** et **Annuler** : `deploiement` READ, comme le téléchargement, et l'entité
visible. **Déplacer plusieurs sondes** : les droits du déplacement, vérifiés pour chaque sonde. **Donner un TAG** : Entités
en modification.

**Les pages sans session, assumées.** Le PC d'un client n'a aucun compte GLPI : quatre pages du déploiement répondent
sans être connecté, chacune derrière sa clé, dont seule l'empreinte est stockée. Une demande sans clé valable n'apprend
rien et ne remplit pas le journal.

| Page | Ce qu'elle donne | Ce qui la borne |
|---|---|---|
| `front/agentpull.php` | L'installeur officiel de GLPI Agent déjà servi par ce serveur ; avec `q=1`, l'état du fichier (`PGCLE …`) | Clé de récupération : 7 jours, un seul PC, dix récupérations comptées avant l'envoi ; refus en 404 muet |
| `front/agentreport.php` | Rien ; **écrit** le compte rendu d'installation | Clé à part : une fois, 7 jours, une seule entité, le PC qui a réservé le fichier |
| `front/installlink.php` (1.0.5) | Le fichier d'installation, au client | Clé du lien, **puis** code envoyé à l'adresse choisie par le technicien : 15 minutes, cinq essais, dix envois ; un GET n'a aucun effet |
| `front/probe.php` | Au script de sonde, ses consignes ; reçoit ses relevés | Clé propre à la sonde, dans un en-tête |

Aucune ne donne de session ni de donnée du parc. `front/agentprogress.php` (avancement de la découverte pendant une
installation, un quart d'heure) et `front/clientreading.php` (relevé saisi par un client) suivent la même règle.

`front/agentreport.php` crée aussi le raccordement à partir des adresses saisies sur le PC. Ce que ça ouvre, et il faut le
dire : qui détient le fichier d'installation d'une intervention peut, une fois, faire créer dans cette entité-là un
raccordement visant les adresses de son choix — donc faire balayer en SNMP une plage de ce réseau. C'est borné par la clé
(une fois, 7 jours, une seule entité), c'est visible dans l'écran Raccordements avec son journal, et ça ne donne accès à
aucune donnée de GLPI. Le fichier se donne au technicien pour l'intervention, ou au client par un lien protégé d'un code ;
il ne s'archive pas.

---

## 9. Intégration moteur de recherche natif (points non triviaux)

1. **Tables matérialisées** : les alertes (calcul coûteux) et le billing (dépendant d'une période
   par utilisateur) ne peuvent pas être requêtés en direct par le Search. On matérialise :
   `alertview` (globale, rebuild cron/bouton) et `billing_view` (par utilisateur, recalcul au
   submit du formulaire de filtres, cache calcul 10 min).
2. **Mapping table ↔ itemtype** : `glpi_plugin_printgestion_billing_view` contient un underscore
   que `getItemTypeForTable()` interprète mal (→ `Billing_View`). Le mapping est enregistré
   explicitement dans `setup.php` (`$CFG_GLPI['glpiitemtypetables']` + réciproque). À refaire
   pour toute nouvelle table dont le nom ne se re-déduit pas par split sur `_`.
3. **`plugin_printgestion_addDefaultWhere()`** (setup.php) : périmètres natifs pour
   `PluginPrintgestionContract` (contrats liés à ≥1 imprimante), `Billingview` (lignes du user
   courant + vue courante) et `Expedition` (seconde barrière : restriction explicite sur l'`entities_id` de
   l'expédition, figée à sa création, la même que la restriction native ; jamais l'entité de l'imprimante).
4. **Itemtype dédié `PluginPrintgestionContract`** : sous-classe de Contract sans table propre,
   pour isoler session de recherche/colonnes/exports et porter l'autorisation par le droit plugin.

---

## 10. Dépendances

- **GLPI 11.0.x** (bornes dans `setup.php`) — utilise `GLPIMailer` (Symfony Mailer),
  `glpi_printers_cartridgeinfos` (inventaire SNMP natif), ECharts bundlé.
- **PhpSpreadsheet** : fourni par le vendor de GLPI (génération des Excel de commande).
- **Plugin Gestion** (optionnel) : liaison BL signés → expéditions delivered. Les appels sont
  défensifs : absence du plugin = ignoré silencieusement.
- **APIs transporteurs** (optionnel) : UPS / GLS / Chronopost, clés dans la config ; tout échec
  d'API est ignoré silencieusement (le cron continue).
