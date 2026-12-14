# Print Gestion — Documentation de maintenance

> Comment maintenir, mettre à jour et dépanner le plugin sans casser l'existant.
> Pour comprendre le fonctionnement interne, lire d'abord [DOC_TECHNIQUE.md](DOC_TECHNIQUE.md).
>
> Le harnais de tests (dossier `tests/` : scripts Python, instance de test, faux plugin Gestion, faux SMTP) a été
> retiré du dépôt : il ne servait qu'au développement. Les scripts `tests/securite/…` cités ici restent consultables
> dans l'historique git, au commit qui précède « Retrait du harnais de tests ».

---

## 1. Installer et mettre à jour

Le plugin porte deux numéros :

- la **version du plugin** (`PLUGIN_PRINTGESTION_VERSION` dans `setup.php`) : `1.0.3`, le même sur GLPI 11
  et GLPI 12 ;
- la **version du schéma** (`PluginPrintgestionSchema::VERSION`), `1.0.0`, inchangée pendant toute la bêta et depuis
  (la 1.0.2 ajoute un réglage et une règle d'import de GLPI ; la 1.0.3 dix tables — `probekeys`, `printerstates`,
  `printerevents`, `cartridgefills`, `probeevents`, `printerexclusions`, `errorfrequencies`, `probecommands`,
  `autotickets`, `printerratehistories` —, des colonnes et des réglages : tout est posé par « Mettre à jour », et, sur
  une base déjà en 1.0.3, à la première requête par `Schema::ensureLate()`, §2).

**Base vierge** : déployer les fichiers dans `plugins/printgestion/`, puis Configuration → Plugins → Print Gestion →
**Installer**, puis **Activer**. Vérifier ensuite la carte « Santé de la configuration » (§6) et le tableau
**« Notifications du plugin »** (Rôles & notifications).

**Base en schéma 1.0.0** (toute version bêta, la 1.0.1, la 1.0.2 ou la 1.0.3) : remplacer les fichiers, puis **Mettre à jour**. L'installation est
idempotente : tables absentes créées, colonnes et index ajoutés pendant la bêta posés (`ensureColumn()`,
`ensureIndexes()`), tâches réenregistrées, gabarits existants jamais réécrits hors les deux reprises de la 1.0.3 (§3).
Aucune donnée n'est perdue.

**Même numéro, fichiers corrigés** : GLPI ne propose pas « Mettre à jour » ; rejouer l'installation en ligne de
commande (`--force` repasse sur la base existante) :

```bash
cd /var/www/html/glpi11   # ou glpi12
sudo -u www-data php bin/console plugin:install printgestion --username=glpi --force
sudo -u www-data php bin/console plugin:activate printgestion
```

**Autre schéma** (versions de développement 1.4 à 1.6.x, ou installation sans numéro) : l'installation est
**refusée** avec le message « Désinstallez d'abord le plugin ». La désinstallation supprime toutes les données du
plugin (§2) : l'exporter avant si elle contient quelque chose à garder.

Jeton anti-cache des ressources : si `public/css/*` ou `public/js/*` change, incrémenter `$cb = '?b=N'` dans
`setup.php`, sinon les navigateurs gardent l'ancien JS/CSS.

---

## 2. Schéma : une seule version, prouvée par comparaison

`inc/schema.class.php` porte les `CREATE TABLE` et les lignes de référence de la 1.0.0. Ils **n'ont pas été écrits à la
main** : relevés (`tests/securite/etat_installation.py`) sur une base installée par l'ancienne chaîne de migrations,
puis générés (`tests/securite/schema_depuis_etat.py`). Le relevé de référence est dans le dépôt
(`tests/securite/reference/etat-ancien-chemin.json`) et la preuve se rejoue : `tests/securite/comparer_etats.py`
entre ce relevé et celui d'une installation neuve rend **zéro écart** (tables, colonnes, types, index, défauts, jeux de
caractères, lignes de référence, tâches, notifications, gabarits, droits), hors les écarts volontaires déclarés dans
`installation.py` avec leur raison (en 1.0.0 : la date d'événement GLS gardée telle que GLS l'envoie ; les colonnes MBE, `mbe_username`, `mbe_passphrase`, `mbe_secret_date` de la configuration et `mbe_master_tracking` des expéditions, absentes de l'ancien chemin). `installation.py`
le vérifie à chaque passe.

- La version installée est dans `glpi_configs` (contexte `plugin:printgestion`, clé `schema_version`).
- **Désinstallation** : toutes les tables du plugin (vivantes et anciennes), les tâches automatiques, les notifications
  et gabarits, les droits, les préférences d'affichage et recherches enregistrées, les valeurs de configuration du
  plugin, le journal, les installeurs mis en réserve et les fichiers temporaires. Restent, parce qu'ils sont natifs ou
  appartiennent à l'exploitation : la règle d'affectation par TAG et les TAG posés sur les entités (des imprimantes en
  dépendent), les plages, identifiants et tâches créés dans GLPI Inventory par les raccordements (la collecte
  continue), l'historique natif des entités, les documents (archives Gesconso envoyées aux Achats : seuls leurs liens
  vers les objets du plugin sont retirés).
- **Faire évoluer le schéma pendant la bêta** : la colonne, la table ou l'index s'ajoute aux deux endroits — dans
  `Schema::TABLES` (`CREATE TABLE` d'une installation neuve) et dans `plugin_printgestion_install()` par
  `Schema::ensureColumn()`, `Schema::createIfMissing()` ou la constante `Schema::INDEXES` (base déjà installée). Le
  scénario « mise-a-jour » de la CI installe la version précédente, met à jour, et vérifie le résultat.
- **Ajout après la publication d'un numéro** (1.0.3) : la table, la colonne ou la valeur d'énumération s'ajoute à
  `Schema::TABLES` **et** à `LATE_TABLES`, `LATE_COLUMNS` ou `LATE_ENUMS` ; une reprise de données (gabarit,
  notification, tâche) à `lateData()`, sous un identifiant à elle. `ensureLate()` les pose à la première requête (cache
  d'un jour, propre à la base et au contenu des listes : une liste modifiée revérifie aussitôt) et à « Mettre à jour »
  sans cache. Chaque reprise de données n'est jouée **qu'une fois par base** : son identifiant s'ajoute au repère
  `late_data_done` (`glpi_configs`, contexte `plugin:printgestion` ; `level_tag`, `default_templates`,
  `probe_error_notification`, `autotickets_task`, séparés par des virgules), effacé à la désinstallation ; elle n'est
  pas rejouée à chaque fin du cache, et une notification que l'administrateur a supprimée n'est pas recréée par ce
  contrôle. Une étape qui échoue est journalisée (`printgestion.log`, contexte `schema` : « Tables ou colonnes de la
  1.0.3 non posées : vérifier les droits de la base », « Reprise de la 1.0.3 non faite (…) ») et reprise au contrôle
  suivant ; le code qui lit une table ou une colonne nouvelle teste `ensureLate()` ou `fieldExists()` d'abord. Pour
  forcer un nouveau contrôle sans attendre : vider le cache de GLPI (`php bin/console cache:clear`) ou « Mettre à
  jour » ; pour rejouer une reprise déjà faite, retirer son identifiant du repère `late_data_done`, puis forcer le
  contrôle.
- **Après la 1.0.0 définitive** : la première évolution réintroduira une étape de migration versionnée, avec sa preuve
  par comparaison. Jamais d'`ALTER TABLE` à la main sur une instance, jamais de désinstallation pour faire évoluer un
  schéma (destructif).

---

## 3. Gabarits mail : source de vérité et cycle de vie

- **Le texte par défaut est dans le code** : `hook.php → plugin_printgestion_template_definitions()`.
  À l'installation, les gabarits manquants sont créés en base (`glpi_notificationtemplates`, marqueur
  `comment = 'Created by plugin printgestion'`). **Un gabarit existant n'est jamais réécrit** : les
  modifications faites dans l'interface GLPI (Configuration → Notifications → Modèles) survivent aux mises à jour.
- Pour revenir au texte par défaut d'un gabarit : le supprimer dans GLPI, puis « Mettre à jour » le plugin,
  qui le recrée et reprend son identifiant dans la configuration.
- **Deux reprises, en 1.0.3** : `plugin_printgestion_upgrade_default_templates()` (à chaque « Mettre à jour », avant
  chaque envoi des relevés demandés au client, et une fois par base par `Schema::lateData()`) donne le texte actuel aux
  gabarits « Relevé demandé au client » et « Relevé client sans réponse » encore **exactement** dans un texte d'avant
  (`plugin_printgestion_template_previous_definitions()`, traduction fr_FR) — un gabarit retouché garde le sien ;
  `Notify::upgradeLevelTag()` (une fois par base, par `lateData()`, étape `level_tag`) remplace
  `##printgestion.level##%` par `##printgestion.levelpercent##` dans **tous** les gabarits du plugin, toutes langues,
  retouchés compris. Elle n'est pas rejouée ensuite : un `##printgestion.level##%` remis à la main dans un gabarit
  reste ; pour la rejouer, retirer `level_tag` du repère `late_data_done` (§2). Un gabarit retouché qui écrivait
  « (##printgestion.location##) » dans le relevé demandé affiche désormais « () » quand le mail liste plusieurs
  imprimantes.
- Changer un texte par défaut : ajouter l'ancien texte exact à `plugin_printgestion_template_previous_definitions()`,
  sinon les bases déjà installées gardent l'ancien.
- Après toute modification de gabarit, **régénérer l'aperçu** :

  ```bash
  cd plugins/printgestion
  php tools/generate_apercu.php     # → docs/apercu_gabarits.html
  ```

  Le générateur lit les définitions réelles (aucune BDD requise) ; si un nouveau gabarit ou une
  nouvelle variante d'envoi apparaît, ajouter un jeu d'exemple dans `$variants` du script.

Les circuits eux-mêmes sont des **notifications natives** (Configuration → Notifications), créées par
`PluginPrintgestionNotify::install()` à l'installation ou à la mise à jour, jamais modifiées ensuite : gabarit,
activation et destinataires appartiennent à l'administrateur. Une notification supprimée est recréée par « Mettre
à jour », dans l'état par défaut (gabarit du plugin, destinataires d'origine).

### Ajouter une balise mail

1. L'ajouter à `Notify::getTagLabels()` : déclarée dans « Balises disponibles » et posée à vide par défaut
   (une balise non fournie ne doit jamais rester visible dans un mail).
2. La renseigner dans `addDataForTemplate()` de la cible concernée (`inc/notificationtarget*.class.php`).
3. L'utiliser dans le gabarit (`hook.php`) ; mettre à jour l'aperçu.

### Ajouter un nouveau gabarit (nouveau circuit)

1. Ajouter l'entrée dans `plugin_printgestion_template_definitions()` (clé = nom du champ config) et son type
   dans `Notify::getTemplateTypes()`.
2. Ajouter la colonne `gabarit_xxx` dans la table configs (`Schema`, et `Notify::ensureSchema()` pour les
   installations existantes) ; `create_templates()` stocke automatiquement l'ID créé dans ce champ.
3. Déclarer le circuit dans `Notify::getCircuits()` (objet, événement, destinataires, pièces jointes) et
   l'événement dans la cible (`getEvents()`, `getEventsToSendImmediately()`, `addDataForTemplate()`) ; « Mettre à
   jour » crée la notification, dans l'état du gabarit choisi.

---

## 4. Règles à respecter pour tout NOUVEL envoi de mail

Décisions projet (à ne pas régresser) :

1. **Jamais N mails identiques** : si un événement concerne plusieurs items, envoyer UN mail
   groupé/digest par destinataire (cf. courtoisie regroupée par contact, digests cron).
2. **Liste plafonnée** : toute liste dans un corps de mail passe par
   `Expedition::MAIL_LIST_MAX` (20) avec ligne « … et N autres ».
3. **Le détail complet va dans l'Excel joint**, pas dans le corps :
   réutiliser `Expedition::buildPurchaseRowData()` + `buildPurchaseExcel()` ; pour les achats,
   passer EXCLUSIVEMENT par `sendPurchaseOrderMail($rows, $requester_uid)`.
4. **Toujours supprimer le fichier Excel temporaire** après envoi (`@unlink`).
5. Envoi simple (1 item) = balises unitaires détaillées ; multi = agrégats
   (« 4 clients », « 6 imprimantes ») + liste.
6. Anti-doublon : les crons tracent dans `glpi_plugin_printgestion_alerts` (24 h par item) —
   conserver ce mécanisme PAR ITEM même dans un digest.

---

## 5. Gotchas GLPI 11 connus (vécus sur ce plugin)

| Symptôme | Cause | Fix |
|---|---|---|
| `TypeError: getClassForItemtype(null)` dans le Search | Nom de table à underscore (`..._billing_view`) → `getItemTypeForTable()` déduit une mauvaise classe | Enregistrer le mapping dans `setup.php` : `$CFG_GLPI['glpiitemtypetables'][table] = classe` + réciproque. À faire pour TOUTE nouvelle table dont le nom splitté sur `_` ne reforme pas la classe |
| Table « doesn't exist » juste après réinstallation | Bloc cleanup d'install qui droppe une table vivante | Ne jamais lister `_alertview` / `_billing_view` dans un drop (§2) |
| « Accès refusé » (et « CSRF check failed » dans `access-errors.log`) après un clic sur un bouton lent, alors que l'action a abouti | Double clic : le second envoi réutilise le jeton CSRF déjà consommé par le premier | Mettre `data-pg-submit-once='1'` sur le bouton : `printgestion.js` n'envoie le formulaire qu'une fois (boutons de la page Installeur GLPI Agent, import Sage, renvoi aux Achats). Incrémenter le jeton anti-cache `?b=` de `setup.php` |
| `AccessDeniedHttpException` sur un POST ajax | Double validation CSRF : le `CheckCsrfListener` de GLPI 11 valide et CONSOMME le token avant le fichier ajax | Ne PAS appeler `Session::checkCSRF()` dans les fichiers `ajax/` (commentaire en tête des endpoints `ajax/` qui écrivent) |
| Formulaire qui casse après `showFormButtons()` | `Html::closeForm()` ajouté après `showFormButtons()` (qui ferme déjà le form) | Ne pas doubler la fermeture |
| XSS : un nom d'imprimante ou un n° de suivi contenant `</script>` exécute du code | Données PHP écrites dans un `<script>` avec `json_encode()` sans `JSON_HEX_TAG` : `</script` ferme la balise (même dans un `<script type="application/json">`) | Toute donnée PHP destinée au JavaScript passe par `PluginPrintgestionUi::jsonData($id, $data, $globale)` : bloc JSON non exécuté, encodé avec les quatre drapeaux `JSON_HEX_*`, relu par `JSON.parse()`. Jamais `window.X = <?= json_encode() ?>` ni un `{$json}` dans un script |

---

## 6. Dépannage

### Carte « Santé de la configuration » (à ouvrir en premier)

En tête de Configuration → Print Gestion (droit de configuration du plugin). Contrôles automatiques, relus à chaque
affichage ; la carte ne bloque rien. Le détail est toujours replié derrière un chevron : tout vert, une ligne
« Configuration : complète » ; sinon la bannière rouge des obligatoires manquants, puis une ligne « N points à voir :
… à corriger, … jamais confirmés par le réel, … à acquitter », et le chevron donne chaque contrôle avec ses boutons.

> **Piège des pages `front/` (GLPI 11).** Elles sont chargées **dans une fonction**
> (`LegacyFileLoadController::__invoke()` → `require()`) : une variable du fichier n'est donc pas une globale.
> Toute page qui se sert de `$DB` doit écrire `global $DB;` après l'`include`, sinon le premier appel meurt en
> « Call to a member function request() on null » — une erreur 500 que les scripts d'installation attrapent sans
> un mot. Le harnais de sécurité le vérifie pour toutes les pages du dossier `front/`.

| Contrôle | Rouge quand | Corriger |
|---|---|---|
| URL de l'application GLPI (obligatoire) | vide, `localhost` ou `127.x`, sans `https://`, ou nom sans domaine qui ne se résout pas : un agent déployé avec ne joindra jamais GLPI et ne se répare pas à distance ; le téléchargement des installeurs est bloqué. Syntaxe correcte mais aucun agent n'a encore remonté depuis qu'elle est en place : « jamais confirmée » (horloge), la carte reste dépliée jusqu'au premier agent qui remonte — seule preuve qu'elle est joignable depuis un réseau client | Configuration → Générale, « URL de l'application » |
| Inventaire GLPI activé (obligatoire) | « Activer l'inventaire » décoché | Administration → Inventaire |
| Pilotage des scans depuis GLPI — plugin GLPI Inventory | **rouge** quand il est posé mais inutilisable (inactif, version trop ancienne, fichiers ou tâche `taskscheduler` manquants) : un pilotage est promis et ne marche pas. **Absent** (jamais installé), ce n'est pas une panne mais un choix : ligne bleue « pour information », groupe Recommandé, aucun bandeau — les sondes scannent en local par la ToolBox de leur agent, les imprimantes remontent, mais plage IP, communauté SNMP et cadence sont écrites sur chaque PC à l'installation et ne se modifient pas depuis GLPI | Configuration → Plugins → Marketplace |
| Préparation des inventaires réseau (obligatoire, si Déploiement Agent et GLPI Inventory sont actifs) | une tâche de collecte gérée par le plugin sans job préparé depuis max(cadence, contact) + contact + 2 h, ou jamais préparée alors que `taskscheduler` ne tourne pas ; dans l'onglet d'une entité, seules ses propres tâches comptent | la ligne des actions automatiques : cron du serveur, planificateur de GLPI Inventory en CLI et actif |
| Actions automatiques du plugin en mode CLI avec un cron système (obligatoire) | aucun cron système prouvé (tâche témoin `PrintgestionTemoinCron`, CLI seulement, chaque minute, jamais passée ou pas depuis 15 min — `GLPI_SYSTEM_CRON` ne prouve rien : déclaré sans passage du témoin, c'est rouge, avec le nombre de tâches CLI de GLPI à l'arrêt), ou une tâche du plugin ou de GLPI Inventory en mode Interne, désactivée ou bloquée ; les autres tâches de GLPI ne sont pas jugées, `queuednotification` est affichée en lecture | sur le serveur : crontab `* * * * * php <GLPI>/front/cron.php`, puis `define('GLPI_SYSTEM_CRON', true);` dans `config/local_define.php` ; un bouton par correction au bout du tableau des tâches, chacun affiché seulement s'il sert, chacun confirmé, jamais automatique : « Passer les N tâches en mode CLI » (proposé, et accepté par le serveur, seulement une fois le témoin passé : sans cron, les tâches en CLI s'arrêteraient ; le mode seulement, l'état n'est pas touché), « Activer les N tâches désactivées » (l'état seulement, le mode n'est pas touché), « Débloquer les N tâches bloquées » (coincées « en cours d'exécution »), « Déclarer le cron système (GLPI_SYSTEM_CRON) » (proposé seulement une fois le témoin passé, donc la crontab prouvée ; écrit la ligne dans `config/local_define.php` après copie horodatée ; demande le droit GLPI de configuration) ; la proposition automatique des demandes d'envoi n'a pas de bouton ici (ce n'est pas une correction) : son interrupteur est dans les réglages, carte « Proposition automatique des demandes d'envoi » ; tant que le témoin n'est pas passé, la ligne de crontab à recopier est affichée dans le détail ; chaque tâche a son lien « Configurer dans GLPI » |
| Type de document xlsx autorisé (obligatoire) | extension xlsx sans « Autoriser l'import » : Gesconso non archivé, aucune commande | Configuration → Intitulés → Types de document |
| Notifications GLPI activées (obligatoire) | « Activer le suivi » à Non : aucune notification native ne part (commande non transmise, demandes, sondes, contrats) | Configuration → Notifications → Configuration des notifications |
| Règle d'affectation par TAG présente et active (obligatoire) | règle absente ou désactivée | bouton de la carte (créer ou activer) |
| Sauvegarde de `config/glpicrypt.key` (recommandé) | non vérifiable automatiquement : « jamais vérifié », ou vérification de plus de six mois ; bouton « J'ai vérifié » (date et auteur mémorisés), la ligne revient d'elle-même au bout de six mois | sauvegarde du serveur, avec la base |
| Identifiants MBE (recommandé) | sans identifiants : vert, rien ne manque ; saisis sans appel : en attente ; refus 401/403 : rouge tout de suite ; cinq échecs consécutifs : rouge | carte « MBE » : identifiant et passphrase, « Tester la connexion » |
| Suivi des colis GLS (recommandé) | clés saisies et cinq échecs techniques consécutifs ; « en attente » tant qu'aucun appel n'a réussi ; sans clés : vert, rien ne manque | carte « Suivi GLS » : Client ID, Client Secret, « Tester la connexion » ; détail : clés, dernier appel réussi, échecs (dernière erreur), quota du jour |
| Journal du plugin inscriptible (recommandé) | dossier ou fichier non inscriptible | droits du serveur web sur `files/_log` |

Le mode CLI est le prérequis le plus souvent négligé : en mode « GLPI », les actions ne tournent que quand quelqu'un
navigue (relevés irréguliers, alertes en retard, commande non transmise jamais signalée).

### Journal applicatif (à consulter en premier)

Vérifier qu'il s'écrit vraiment : Configuration → Print Gestion → carte « Santé de la configuration », ligne « Journal du plugin inscriptible » → « Écrire une entrée
de test et la relire ». « Non inscriptible » ou échec du test : droits d'écriture du compte du serveur web sur
`files/_log` (ou disque plein) ; en attendant, chaque trace part dans le journal d'erreurs du serveur web, préfixée
`[printgestion] journal … non inscriptible`. Un fichier `printgestion.log` absent n'est normal que si la carte
indique « Inscriptible ».


Toute erreur interceptée par le plugin est écrite dans **`files/_log/printgestion.log`**, avec le
niveau `[ERREUR]` ou `[AVERTISSEMENT]` et le contexte (`Classe::méthode` ou nom d'endpoint) :
échecs d'envoi de mail (y compris depuis les tâches automatiques), API Sage des BL indisponible
(tout code HTTP autre que 404), lots de relevés toner non insérés, suivi transporteur en échec.
Les erreurs techniques d'une commande (transaction annulée) figurent en plus dans le journal
d'erreurs GLPI (`files/_log/php-errors.log`). **Aucun `catch` ne doit rester muet** : toute
nouvelle interception passe par `PluginPrintgestionLogger`.

### « Entité de lignes corrigée » dans le journal (tâche `PrintgestionEntityScope`)

Chaque donnée technique (relevé, rendement, pose, seuil, mise en veille, tarif) porte l'entité de son imprimante ou
de son contrat, et GLPI s'en sert pour cloisonner les clients. La tâche quotidienne recale les écarts et les journalise
en `[ERREUR]` avec les tables et le nombre de lignes. Hors reprise de données à la main en base, un écart signale un
bug : un chemin d'écriture du plugin qui ne pose pas l'entité. Noter la table, chercher son insertion dans le code
(elle doit passer par `PluginPrintgestionEntityscope`), corriger. Un transfert d'imprimante ou de contrat ne produit
pas d'écart : les lignes techniques suivent au moment du transfert.

Les données commerciales (envois, alertes, liaisons BL, demandes) ne sont jamais recalées : leur entité est celle de
leur création. Une expédition restée chez le client A alors que son imprimante est passée chez B est normale et ne
doit pas être « corrigée » en base : c'est l'historique commercial de A.

### Lignes sans objet de rattachement (configuration du plugin)

La carte « Lignes sans objet de rattachement » de la configuration (comptes de l'entité racine), le journal de la
tâche `PrintgestionEntityScope` (« Lignes orphelines ») liste les lignes dont l'imprimante,
l'expédition, la demande ou le contrat a été purgé alors que leur entité n'était pas connue. Elles sont à l'entité
racine, non récursives : invisibles des comptes clients. Le plugin ne les rattache ni ne les supprime. Pour trancher :
retrouver le client (numéro de suivi, date, référence, BL, historique GLPI), puis soit renseigner l'entité en base
(`UPDATE <table> SET entities_id = <entité du client> WHERE id = …`), soit les laisser à la racine si elles ne
concernent aucun client. Ne jamais supprimer une expédition ni une demande.

### Les mails ne partent pas

1. Config GLPI → Notifications : mode mail activé + serveur SMTP fonctionnel (tester avec une
   notification native).
2. Plugin → Configuration → carte **« Rôles & notifications »** : adresses résolues de chaque rôle (rouge si
   aucune) et tableau « Notifications du plugin » — active ?, gabarit, destinataires ; chaque ligne mène à la
   notification native, et l'interrupteur de la colonne « État » l'active ou la coupe. Un rôle se compose d'un groupe
   GLPI, ou d'utilisateurs et d'adresses tapées (colonne `emails_<rôle>` : identifiants et adresses en CSV). Une
   adresse qui n'est celle d'aucun utilisateur reçoit le mail sans pièce jointe, sauf si GLPI l'autorise
   (`attach_documents_to_notifications_for_anonymous`).
3. Notification absente du tableau → relancer « Mettre à jour » (`Notify::install()` la recrée) ; inactive →
   l'activer dans Configuration → Notifications ; échec d'envoi → `files/_log/mail-error.log` et
   `printgestion.log`.
4. Crons : Configuration → Actions automatiques → `PrintgestionCheckAlerts` (logs de la tâche :
   volumes « Alertes: X — Rappels: Y »). Vérifier que la feature `toner` est activée
   (cron sort en silence sinon).
5. Anti-doublon : un mail déjà parti < 24 h pour le même item ne repart pas
   (table `glpi_plugin_printgestion_alerts`). Un mail « toner bas » parti pour une partie seulement des destinataires
   compte comme parti (« Alerte toner (…) partie pour N destinataire(s), pas pour les autres » dans
   `printgestion.log`) : il n'est pas renvoyé chaque heure à ceux qui l'ont reçu ; seul un envoi entièrement manqué
   repart au passage suivant.

### Les alertes toner sont vides / fausses

- Vérifier que l'inventaire SNMP GLPI remonte bien `glpi_printers_cartridgeinfos`.
- Cron `PrintgestionSnapshotReadings` exécuté ? (il faut ~30 j de relevés pour une vitesse fiable ;
  en-deçà, le calcul utilise la fenêtre disponible).
- Écran des alertes : bouton « Recalculer maintenant » (`Alertview::rebuild()`) ; un bandeau signale les
  actions (commandes, annulations…) pas encore reflétées depuis le dernier calcul complet.
- « Premier calcul des alertes en cours » qui ne finit pas : versions d'avant la 1.0.2 du 24/11/2026, sur un parc sans
  aucun niveau lu (chaque calcul finit vide, l'écran en redemande un toutes les 15 s ; journal : « Recalcul demandé
  lancé par l'écran » en boucle). Depuis : date du dernier calcul gardée même sans toner (`Alertview::getComputedAt()`).
- Durée d'un calcul : bulle sur « Alertes calculées le … », journal `printgestion.log` (« Recalcul complet des alertes :
  … s — … toner(s) »), onglet Journaux des actions automatiques `PrintgestionCheckAlerts` / `PrintgestionRebuildAlerts`.
- Seuils : config globale + seuils par imprimante (`printer_thresholds`), réglés dans l'onglet « Seuils d'alerte »
  de la fiche imprimante (droit Alertes toner : lecture pour voir, modification pour enregistrer). L'onglet
  « Coût à la page » de la fiche imprimante exige le droit Coût à la page : le droit sur les imprimantes ne suffit pas.

### Aucune demande d'envoi proposée

- Tâche `PrintgestionProposeDemandes` : installée **désactivée** (bandeau sur l'écran Demandes d'envoi).
- Seuls les toners critiques ou à surveiller, non snoozés et sans verrou bloquant sont proposés : un envoi
  en cours, une ligne déjà ouverte, une garde après pose ou un ticket récent excluent l'emplacement.
- Un toner au niveau figé suspect, ou dont les relevés sont arrêtés, n'est jamais proposé seul (réglage « Estimation
  douteuse : ni mail ni proposition ») : compteur « Écartés (niveau figé ou relevés arrêtés) » du journal de la tâche.
- Une ligne annulée (à la main, avec sa demande ou avec son expédition) écarte l'emplacement pendant 30 jours,
  sauf pose détectée ou confirmée depuis : compteur « Écartés (annulés < 30 j) » du journal de la tâche. La
  commande directe depuis l'écran des alertes reste possible.
- Un site dont les toners sont seulement « à surveiller » n'est pas proposé : il faut un toner critique sur le
  site, ou une demande déjà proposée à compléter. Un toner à surveiller sans cartouche résolue n'est jamais
  ajouté. Compteur « À surveiller en attente » du journal de la tâche.
- Tâche en « Erreur d'exécution » (Configuration → Actions automatiques) : au moins un groupe client/site a échoué ;
  « Groupes en échec » dans le journal de la tâche, cause de chaque groupe dans `files/_log/printgestion.log`. Les
  autres groupes ont bien été proposés ; le groupe en échec est retenté au passage suivant.
  (contexte `demandes`) ; le groupe est annulé en entier et retenté au passage suivant.

### Importer ou mettre à jour le référentiel Sage

1. Exporter de Sage un fichier par référentiel (adresses de livraison, articles) avec les colonnes décrites
   dans la doc technique (« Référentiel Sage ») ; l'écran de dépôt les rappelle.
2. Print Gestion → Référentiel Sage → Import du référentiel : déposer, **analyser**, lire le rapport d'écarts, valider.
3. Le code client et l'intitulé de livraison ne s'importent pas : ils se lisent sur l'entité (nom en forme de
   code client Sage, hérité du parent le plus proche ; première ligne des commentaires de cette même entité porteuse =
   intitulé de livraison). Le rapport d'écarts liste les entités à imprimantes sans code, sans intitulé, ou dont
   l'intitulé n'est pas une adresse de leur client dans le fichier.
4. Corriger dans GLPI : nom ou commentaires de l'entité, référence des cartouches, puis relancer l'analyse.

### Importer les consommables compatibles d'un fournisseur (beta4)

1. Fichier du fournisseur (xlsx, xls, ods ou csv), première feuille : Fabricant, **Modèle**, Nom du consommable,
   **Référence** (ou `#Pièce`), Capacité. Il peut contenir des erreurs : l'écran de contrôle les signale, le fichier
   n'a pas à être retouché avant.
2. Print Gestion → Référentiel Sage → Import du référentiel, référentiel « Consommables compatibles (fichier
   fournisseur) » : déposer, **analyser**.
3. Contrôler : modèles GLPI retenus pour chaque modèle du fichier (« modifier » pour en ajouter ou en retirer ; un
   modèle sans modèle GLPI voit ses consommables ignorés), suite suspecte à regrouper ou non, emplacements, cases
   « Importer », emplacements ambigus. Puis **Importer**.
4. Relancer le même fichier plus tard ne crée rien de plus : les cartouches sont reprises, seules les compatibilités,
   emplacements et capacités qui manquent sont ajoutés ; une capacité corrigée à la main sur la fiche de la cartouche
   reste.
5. Il faut, en plus du droit Référentiel Sage, le droit natif de créer (ou de modifier) les cartouches. Les cartouches
   sont créées dans l'entité active et visibles dans ses sous-entités : se placer sur l'entité racine pour un catalogue
   commun à tous les clients.

### Imprimante déjà saisie à la main, puis raccordée à une sonde

La sonde reprend la fiche qui porte le même numéro de série (règle native « Printer update (by serial) », Administration
→ Règles → Règles d'import et de liaison des équipements : à laisser active) ; nom, lieu, modèle, fabricant, numéro
d'inventaire et contact saisis restent, par des verrous natifs (onglet des champs verrouillés de la fiche, pour les
lever). Sans numéro de série, la fiche n'est pas retrouvée et une seconde est créée : Contrôle de la remontée liste
ces imprimantes, à compléter avant de raccorder la sonde. Deux fiches existent déjà : garder la bonne, supprimer
l'autre, et le passage suivant de la sonde reprend celle qui reste si elle a le numéro de série. Une fiche de même
numéro dans une autre entité ou à la corbeille est reprise telle quelle (sans transfert ni restauration) : le
raccordement la signale et la ramène dans l'entité, restaurée, d'un clic.

Une ligne « absente du dernier import » n'est pas perdue : elle redevient active si elle réapparaît.

### Commander : « Commande du jour », demandes d'envoi masquées (beta5)

- **L'onglet « Demandes d'envoi » a disparu** : normal tant que la proposition automatique est coupée et qu'aucune
  demande n'est proposée ou validée (`Demande::isPathActive()`). Il revient en activant la proposition automatique
  (Configuration → Print Gestion, carte « Proposition automatique des demandes d'envoi »). Ses pages restent joignables
  par leur adresse.
- **« Commande du jour » affiche 0** alors que des alertes existent : la liste ne prend que les lignes *critiques*
  commandables — sans envoi ni demande en cours, sans verrou (garde après pose, ticket récent), non mises en veille,
  niveau non douteux. « Ajouter les « À surveiller » » élargit. Une ligne « référence à saisir à l'étape suivante » se
  commande quand même : la référence se saisit dans la préparation.
- Plus de 150 cartouches prêtes : la commande se fait en plusieurs fois, les plus urgentes d'abord.

### Transférer une alerte (beta5)

Le mail part aux membres du groupe du rôle (Configuration → Print Gestion → Rôles & notifications). « Rôle sans
destinataire » : le groupe n'est pas choisi, ou aucun de ses membres n'a d'adresse de messagerie par défaut. La
notification est « Print Gestion - Alerte transférée » (Configuration → Notifications) ; désactivée, le transfert le dit
et rien n'est tracé.

### Envois programmés des compteurs (beta5)

- **Où** : Coût à la page → onglet « Envois programmés » (liste native ; « + Ajouter » dans la barre du haut ; un clic
  sur le client ouvre la fiche, qui porte « Enregistrer », « Envoyer maintenant » et « Supprimer »). Droit : Coût à la page, « Créer » (celui de l'export
  Excel) pour créer, modifier, supprimer, envoyer ; « Lecture » pour voir la liste.
- **Rien n'est parti à la date prévue** : la tâche `PrintgestionBillingReports` passe une fois par jour (Configuration →
  Actions automatiques). Le motif est dans la colonne « Résultat du dernier envoi » et sur la carte de santé : notification « Print
  Gestion - Compteurs programmés » désactivée, aucun destinataire avec une adresse, type de document xlsx non autorisé,
  serveur de messagerie. L'envoi garde sa date et repart au passage suivant ; « Envoyer maintenant » le rejoue tout de
  suite.
- **Le mail arrive sans le fichier** : le destinataire n'est pas un utilisateur GLPI. Le choisir dans « utilisateurs
  GLPI », ou activer « Joindre les documents aux notifications pour les utilisateurs anonymes » (Configuration →
  Notifications → Configuration des notifications).
- **Une imprimante manque** : elle n'a pas de contrat en cours (même règle que l'écran Facturation), ou elle est
  décochée dans l'envoi.
- Le fichier envoyé est gardé dans les Documents de GLPI, dans l'entité du client (un seul par envoi : celui de la
  dernière période remplace le précédent).
- **Tâche restée arrêtée** (1.0.3) : chaque échéance manquée part avec sa propre période, la plus ancienne d'abord,
  « Envois programmés en retard : périodes rattrapées par passage » au plus (12 par défaut, carte Facturation à la
  page) ; un échec arrête cet envoi-là jusqu'au passage suivant, sans trou. Pendant ce rattrapage, chaque envoi range
  comme date suivante l'échéance d'après de la même série (31/01, 28/02, 31/03…), pas la date d'avant avancée d'un
  mois. 0 : seulement la dernière période.
- **« Ce client a des sous-entités que vous ne voyez pas »** : créer, modifier, voir ou envoyer un envoi programmé
  demande l'accès au client et à toutes ses sous-entités (l'envoi compte leurs imprimantes).

### Relevé demandé au client (beta5)

- **Rien ne part** : le réglage est coupé par défaut (Configuration → Print Gestion → Collecte). Allumé : la tâche
  `PrintgestionClientReadings` passe une fois par jour entre 8 h et 18 h, du lundi au vendredi, et n'écrit qu'aux
  imprimantes **sans sonde**, **sous contrat en cours**, sans relevé ni demande depuis l'intervalle réglé.
- **À qui** : le contact du mail de courtoisie — adresses du commentaire du lieu de livraison, sinon utilisateur de la
  fiche imprimante, sinon messagerie de l'entité. Aucun : l'imprimante part tout de suite dans le mail « Relevé client
  sans réponse » (« aucun contact connu »). Renseigner le lieu ou l'entité, la demande suivante lui écrira.
- **Qui est prévenu sans réponse** : les destinataires de la notification « Print Gestion - Relevé client sans réponse »
  (rôle Commercial à la création ; ajouter qui l'on veut dans Configuration → Notifications).
- **Un mail par contact** (1.0.3) : toutes ses imprimantes dues ce jour-là, un seul lien (`batch_id`). La page liste
  les imprimantes encore ouvertes du lot ; celles que le client laisse vides restent ouvertes sur le même lien.
- **Le client dit que le lien ne marche plus** : il expire à la demande suivante ; une imprimante déjà saisie n'y
  figure plus. Saisir son relevé par la fiche de l'imprimante (« Saisir un relevé manuel ») ferme la demande.
- **Jour du mois des demandes** (même carte, 0 par défaut) : de 1 à 28, les demandes partent à partir de ce jour, une
  fois par échéance, l'intervalle toléré à sept jours près. 0 : dès que l'intervalle est écoulé.
- **Relevé reçu avec une anomalie** (compteur en baisse, par exemple) : ajouté une
  fois (`date_warned`) au mail « Relevés clients à suivre » (même notification que « sans réponse »).
- **« Le compteur couleur est obligatoire »** sur la page du client : réglage « Compteur couleur obligatoire pour une
  imprimante couleur » (carte Facturation à la page). Le champ couleur est proposé dès que l'imprimante est couleur
  (toner couleur connu ou pages couleur déjà comptées), sur la page du client comme dans la fenêtre du technicien.
- La page du client est `front/clientreading.php?t=…` : joignable sans compte, comme les pages du déploiement des
  sondes. Elle doit donc être joignable depuis Internet à l'« URL de l'application » de GLPI.

### Raccordement sans saisie (beta5)

- Une sonde installée sans adresse saisie crée seule son raccordement sur le réseau de son PC (journal du raccordement,
  étape 2 : « Raccordement sans saisie… »). Coupé : Configuration → Print Gestion → Collecte.
- **Rien n'a été créé** : GLPI ne connaissait pas encore l'adresse du PC (la fiche de la sonde le dit). La tâche
  `PrintgestionRaccordements` réessaie toutes les dix minutes pendant deux jours, dès que l'inventaire du PC est arrivé.
  Passé ce délai, ou si le PC n'a qu'une adresse publique : assistant Raccordements, à la main.
- **Mauvais réseau balayé** (PC à plusieurs cartes) : abandonner le raccordement et en créer un avec les bonnes
  adresses ; les cartes virtuelles (Hyper-V, VMware, VPN…) sont écartées d'office quand une vraie carte existe.
- Le scan confié au poste (« mode local ») et une sonde déjà raccordée ne sont jamais touchés.

### Sondes : n'importer que les imprimantes (1.0.2)

- Configuration → Print Gestion → Collecte, interrupteur **Sondes : n'importer que les imprimantes** (allumé par
  défaut). Une règle d'import de GLPI, **« Print Gestion — sondes : seulement les imprimantes »**, en tête de
  Administration → Règles → Règles d'import et de liaison des équipements : découverte réseau envoyée par une sonde,
  type autre qu'Imprimante → « Refuser l'import ». Ne pas la modifier : le plugin la tient (état sous l'interrupteur,
  ligne de la santé de la configuration, bouton **Remettre la règle en état**). Supprimée, la tâche
  `PrintgestionRaccordements` la repose ; désactivée ou déplacée à la main, elle le reste jusqu'au bouton.
- **Qui est une sonde** : un agent cité par un raccordement, ou acteur d'une tâche GLPI Inventory nommée
  « Print Gestion · … ». Un agent installé autrement n'est jamais filtré, même avec les modules réseau.
- **Voir ce qui a été refusé** : Administration → Inventaire → Équipements refusés, colonne Règle. Le journal de la
  tâche de découverte porte aussi « ==importdenied== » avec l'adresse et le type ; l'étape 4 du raccordement classe
  l'adresse « Répond, mais ce n'est pas une imprimante ». La tâche automatique ne garde que le dernier refus de chaque
  équipement (même type, nom, adresses) ; les refus anciens partent par la purge native de GLPI (Configuration →
  Générale → Journaux, « Équipements refusés »).
- **Importer quand même un équipement trouvé par une sonde** : l'ajouter à la main, ou l'inventorier avec son propre
  agent. Rejouer un refus depuis Équipements refusés repasse par la même règle (même sonde) : il est refusé de nouveau.
  Couper l'interrupteur importe à nouveau tout ce que les sondes trouvent, sur tous les clients.
- **Une imprimante n'arrive pas** : la règle ne refuse jamais le type Imprimante. Une imprimante qui ne répond pas en
  SNMP avec la communauté de la plage arrive en « Unmanaged » : celui-là est refusé (« Répond sur le réseau, pas en
  SNMP » à l'étape 4). Corriger la communauté, la découverte suivante la crée en imprimante.
- **Pas concerné** : l'inventaire du PC sonde lui-même, et le relevé SNMP des équipements déjà dans GLPI (un switch créé
  par une sonde avant la 1.0.2 continue d'être relevé ; le mettre à la corbeille s'il ne sert à rien, la sonde ne le
  recréera pas). Rien n'est jamais supprimé du parc.
- Version de GLPI qui ne permettrait plus de reconnaître une découverte réseau : la ligne de la santé de la
  configuration le dit (« Sans effet sur cette version de GLPI ») ; la règle ne refuse alors rien.

### Déployer GLPI Agent chez un client (Windows, Linux, macOS)

Une fois pour tout le parc :

1. Installer et activer le plugin **GLPI Inventory avant de déployer les sondes** : c'est lui qui donne aux
   sondes les plages IP à scanner. L'adresse donnée aux agents est l'URL de l'application GLPI (Configuration →
   Générale), indépendante du plugin : un agent déjà installé n'est pas à reprendre si le plugin change. Versions
   : 1.6.0 minimum (bloquant en dessous), validée avec 1.6.10 ; plus récente, simple avertissement, avec sa tâche
   automatique `taskscheduler` programmée et le cron de GLPI qui tourne.
2. Créer la règle d'affectation d'entité par TAG (Administration → Règles → Règles d'affectation d'un élément
   à une entité) : critère « Tag d'inventaire » vérifie l'expression régulière `/^(.*)$/`, action « Entité depuis
   TAG » = `#0`. Ou, en administrateur : bouton « Créer la règle d'affectation par TAG » (onglet Déploiement Agent
   d'une entité, bloc 1, ou page Installeur GLPI Agent, carte Prérequis), ou simplement « Créer le TAG et la règle
   d'affectation » sur la première entité sans TAG : une seule règle pour tous les clients, créée en dernière
   position ; si d'autres règles actives passent avant, le chevron du bloc 1 les nomme : les vérifier ou déplacer la
   nouvelle. Une règle présente mais **désactivée** compte comme absente (elle n'affecte rien) : état rouge « Règle
   d'affectation présente mais désactivée », et bouton « Activer la règle » (ou « Créer le TAG et activer la règle
   d'affectation ») à la place du bouton de création ; les boutons ne disparaissent qu'avec une règle active. Un
   technicien qui crée un TAG sans règle active n'obtient que le TAG, avec le message « l'administrateur doit la
   créer » ou « doit l'activer ».
3. Print Gestion → Collecte SNMP / Déploiement Agent → Installeur GLPI Agent : « Récupérer depuis GitHub » pour
   chaque fichier utile (MSI Windows ; installeur Perl Linux ; les deux paquets macOS). Sans accès Internet sur le
   serveur : déposer le fichier dans le dossier indiqué, choisir lequel, puis vérifier son empreinte.
4. Même page : vérifier « Dernière version connue » (GitHub, sinon saisie), choisir si les nouveaux paquets posent la
   mise à jour automatique, et le statut GLPI des PC sondes (à créer d'abord : Configuration → Intitulés → Statuts des
   éléments, à la racine, récursif).
5. Notifications des sondes : Configuration → Inventaire → « Agent cleanup », réglages « Print Gestion » ; puis
   Configuration → Notifications → « Print Gestion - Sonde GLPI Agent sans contact », « Print Gestion - Imprimantes
   qui ne remontent plus » et « Print Gestion - Erreur rencontrée sur une sonde » (1.0.3, avec le délai « Prévenir
   d'une sonde en erreur », 2 heures par défaut) : choisir les destinataires, activer. Ne pas choisir l'action native « Nettoyer les agents »
   (action par défaut) avec un délai court, ce que l'écran affiche en rouge : elle supprime l'agent et son historique ;
   le PC revient comme un nouvel agent, hors des tâches GLPI Inventory de ses raccordements et sans ses réglages Print
   Gestion. Une sonde éteinte pendant des congés serait ainsi effacée.

Pour chaque client :

1. Fiche de l'entité → Informations avancées : renseigner le TAG (lettres, chiffres, point, tiret, soulignement ;
   unique), **avant le premier inventaire** : les règles d'entité ne jouent qu'au premier import.
2. Onglet « Déploiement Agent » de l'entité : corriger ce qui n'est pas vert (le téléchargement reste bloqué tant que
   le TAG manque, que la règle d'affectation par TAG est absente ou désactivée, ou que l'URL de l'application GLPI
   est vide ou locale : une imprimante remontée avant resterait dans la mauvaise entité, un agent avec une URL
   fausse ne se répare pas à distance), régler la fréquence des relevés
   d'imprimantes (quotidienne par défaut, toutes les N heures ou tous les N jours), puis télécharger le paquet du
   système du PC sonde (Windows, Linux ou macOS).
3. Sur place : suivre `LISEZMOI.txt`, puis vérifier dans l'onglet que l'agent apparaît avec un contact récent et la
   collecte réseau installée. Page « Sondes » : « Marquer ce PC comme sonde ».
   - Les trois boutons (Windows, Linux, macOS) servent **un seul fichier**, rien à extraire ; une fenêtre s'ouvre,
     « Installer » fait le reste. Windows : clic droit → Exécuter en tant qu'administrateur. Linux et macOS : dans un
     terminal, taper `sudo sh` puis glisser le fichier téléchargé dans la fenêtre. Chaque fichier contient une clé
     valable **une seule fois et 7 jours** : le régénérer dans GLPI s'il a déjà servi, s'il a plus de 7 jours, ou si le
     téléchargement a été interrompu.
   - Recours si l'antivirus du client refuse les scripts : archives complètes (sans clé), dans le panneau replié
     « Comment lancer le fichier téléchargé ». Windows : extraire, clic droit sur `INSTALLER-GLPI-AGENT.bat` (seul fichier à lancer) → Exécuter en tant qu'administrateur,
     assistant, attendre le message final. Les archives n'installent que l'agent : le script de sonde (mise à jour
     pilotée par GLPI, relevé d'état des imprimantes) se pose ensuite depuis la fiche de la sonde, bouton « Poser le
     script de sonde » (un fichier à lancer une fois sur le PC).
   - Linux : `tar -xzf GLPI-Agent-…-linux-<TAG>.tar.gz`, `cd` dans le dossier, `sudo sh installer-glpi-agent.sh`.
   - macOS : double-clic sur le ZIP, installer le paquet de ce Mac (puce Apple : `_arm64`, Intel : `_x86_64`), puis
     coller dans Terminal les trois commandes affichées dans l'onglet (dépôt de `local.cfg`, arrêt et redémarrage de
     l'agent).
4. Toujours sur place : bloc 3 de l'onglet, « Nouveau raccordement » (droit Déploiement en modification). Choisir la
   sonde, saisir les adresses des imprimantes et, carte 2 bis, leur lieu, commentaire et contrat ; créer la
   configuration de collecte, lancer la découverte. Si GLPI ne joint pas la sonde (cas normal derrière la box) : sur
   le PC sonde, ouvrir `http://127.0.0.1:62354` et cliquer « Force an Inventory », puis refaire ce geste quand
   l'assistant annonce le relevé des niveaux. Ne pas partir avant d'avoir le résultat adresse par adresse ; appliquer
   lieu, commentaire et contrat (étape 5), puis « Terminer le raccordement ».

Échec d'installation : Windows, journal `%TEMP%\GLPI-Agent-install.log` sur le PC ; Linux, relancer la commande de
`commande.txt` avec `--verbose` (distribution non prise en charge : message de l'installeur) ; macOS, journal
`/var/log/install.log`, puis `/var/log/glpi-agent.log`. Agent absent de l'onglet : il est peut-être rattaché à une
autre entité (TAG, règle) — voir Administration → Inventaire → Agents. Mac qui ne découvre aucune imprimante :
`local.cfg` absent de `/Applications/GLPI-Agent/etc/conf.d/` ou agent pas redémarré (le paquet seul ne fait que
l'inventaire du poste).

Raccordement :
- **« Assistant arrêté : prérequis de GLPI Inventory manquants »** (en tête de l'assistant ; bloc 3 de l'onglet sans
  « Nouveau raccordement ») : le message dit quoi faire. Non installé : Configuration → Plugins (Marketplace, ou
  archive dans `plugins/glpiinventory`), « Installer » puis « Activer ». Désactivé : « Activer ». Mise à jour non
  lancée (fichiers d'une autre version déposés) : « Mettre à jour » puis « Activer ». Version non prise en charge :
  revenir à une 1.6.x, ou faire vérifier la nouvelle série puis relever les bornes (section 7). `taskscheduler`
  désactivée : Configuration → Actions automatiques, statut « Programmée ». Tant qu'un prérequis manque, rien n'est
  fait (seul « Abandonner » reste possible) ; un raccordement en cours reprend où il en était une fois réglé.
- **« À vérifier : … taskscheduler … n'a pas tourné depuis »** : le cron de GLPI ne tourne pas (ou GLPI est en mode
  interne sans visite) ; la découverte lancée par l'assistant part, pas les relevés suivants.
- **Configuration refusée** : le message dit pourquoi, rien n'est créé. « Tâche désactivée » : la réactiver dans GLPI Inventory plutôt que d'en créer une
  seconde.
- **Découverte « pas encore rendue »** : la sonde n'a pas reçu ou pas exécuté le job ; faire le geste sur place, ou
  attendre son prochain contact. Relancer la découverte ne crée rien de plus.
- **Mauvaise entité** : l'imprimante était déjà dans GLPI ailleurs, ou le TAG / la règle l'a envoyée ailleurs.
  Transférer l'imprimante à la main (Actions → Transférer), corriger la cause, puis relancer la découverte.
- **Pas de réponse SNMP** : imprimante éteinte, mauvaise adresse, SNMP désactivé ou autre communauté ; un « actif non
  géré » à l'adresse répond sur le réseau mais pas en SNMP avec ces identifiants.
- **Abandon** : rien n'est supprimé ; le journal le liste. Désactiver la tâche dans GLPI Inventory si la collecte
  ne doit pas avoir lieu.
- **Étape 5 : « rien n'est appliqué »** : la raison est affichée par adresse. Pas d'imprimante remontée : relancer
  la découverte ; imprimante dans une autre entité : transfert manuel d'abord ; contrat plein : augmenter son nombre
  maximal d'éléments ou choisir un autre contrat (carte 2 bis), puis appliquer à nouveau.
- **Lieu d'une imprimante remplacé par un nom venu de l'imprimante** : sans verrou, l'inventaire SNMP remplace le
  lieu par celui configuré dans l'imprimante (sysLocation). L'étape 5 pose le verrou ; pour une imprimante raccordée
  autrement, modifier son lieu dans GLPI suffit (GLPI verrouille alors le champ). Verrous : Administration →
  Inventaire → Champs verrouillés.
- Historique : page « Raccordements » du module ; chaque raccordement garde son journal horodaté.
- **Fiche imprimante : « Aucune sonde trouvée »** : aucune plage IP de GLPI Inventory de son entité (ou d'une entité
  parente) ne contient l'adresse de l'imprimante, ou aucune tâche ne vise cette plage ; la raccorder avec
  l'assistant. Le bloc de la sonde est dans la carte « Informations d'inventaire » pour les profils qui ont le droit
  Inventaire, sinon sous le formulaire ; le lien vers la fiche de l'agent demande le droit Agent.

### Sondes : script de sonde, mise à jour et relevé d'état (1.0.3)

- **Ce qui est posé** (fichier unique d'installation, ou « Poser le script de sonde » sur la fiche d'une sonde) :
  Windows, dossier `%ProgramData%\PrintGestion` (`printgestion-sonde.pl`, lancé par le perl de l'agent,
  `printgestion-sonde.cmd`, `sonde.cfg`, `sonde.key` lisible par SYSTEM et les administrateurs, `sonde.log` ; le
  dossier en écriture pour SYSTEM et les Administrateurs seuls, en lecture pour les Utilisateurs) et tâche
  planifiée **Print Gestion - sonde** (SYSTEM, toutes les 30 minutes, 5 minutes après le démarrage, passage manqué
  rattrapé) ; Linux, `/var/lib/printgestion/` (dossier en 700, clé en 600, lanceur `printgestion-sonde` en 700),
  `/etc/cron.d/printgestion-sonde`, journal `/var/log/printgestion-sonde.log` ; macOS, mêmes fichiers, service launchd
  `com.printgestion.sonde` (le lanceur en `ProgramArguments`, sans passage au démarrage, premier passage lancé à la
  pose). L'ancienne tâche mensuelle (winget, `cron.monthly`, launchd mensuel) et l'ancien lanceur
  `/usr/local/sbin/printgestion-sonde` sont retirés au passage. Fichiers de passage : `etat.json`, `erreurs.json`,
  `sonde.err`, `sonde.lock` ; après une mise à jour du script, `printgestion-sonde.pl.old` (version d'avant, gardée
  pour le retour en arrière) et, après un retour en arrière, `sonde.retour` le temps d'un passage.
- **Chaque nuit à 3 h** (ou au premier passage suivant), la sonde demande la version du parc (page *Installeur GLPI
  Agent*). Agent en retard et mise à jour automatique posée : l'installeur est téléchargé depuis **le serveur GLPI**
  (`front/probe.php`, clé de la sonde), son empreinte SHA-256 contrôlée, puis installé quand l'agent est au repos
  (`http://127.0.0.1:62354/status` = « waiting »), par le lanceur, une fois le script terminé. Le compte rendu (version
  constatée, code de l'installeur, cause tirée de son journal) arrive au passage qui suit. Sous Windows le journal de
  msiexec est `%ProgramData%\PrintGestion\maj\installeur.log` ; l'installeur d'un échec y reste
  pour une reprise à la main, il est effacé au téléchargement suivant.
- **Où regarder** : page « Sondes » (colonnes **Dernière vérification** et **Erreurs de la sonde**), page de la sonde
  (cartes **Version et mise à jour**, **Erreurs de la sonde** et **Commandes à distance** ; dans la fiche Agent de
  GLPI, les mêmes en trois onglets), santé de la configuration
  (sondes en erreur, sans nouvelles, encore sur l'ancien mécanisme, pas encore rattachées à un agent), onglet Alertes
  du module (carte « Sonde en difficulté »), et le mail « Erreur rencontrée sur une sonde » s'il est allumé. Sur le PC :
  `sonde.log`, une ligne par événement (« Vérification de version : … rien a faire », « Mise a jour … en echec : … »,
  « GLPI refuse cette sonde », « Adresse de GLPI changee : … (verifiee) », « Nom du PC change : … »), ou à distance
  **Rapatrier le journal**.
- **Mettre à jour maintenant** : la demande part au passage suivant (30 minutes au plus) ; agent occupé, elle reste
  posée et repart au passage d'après. **Couper / Poser la mise à jour automatique** : vaut tout de suite, rien à
  lancer sur le PC.
- **« Ancien mécanisme »** : sonde installée avant la 1.0.3. Sur sa fiche, « Poser le script de sonde et mettre à
  jour » (ou « Poser le script de sonde ») fabrique un fichier à lancer une fois sur le PC, en administrateur ; il
  retire la tâche mensuelle, pose le script et enregistre la sonde. Le fichier porte une clé valable une fois et 7 jours.
  Relancé par erreur : pendant la mise à jour de l'agent (tâche de la sonde en cours et dossier `maj`), « Attendez »,
  rien n'est touché ; une fois fini, « déjà servi sur ce PC » (empreinte de la clé gardée dans `etat.json`,
  `enroll_sha`), fichiers et tâche reposés ; clé périmée, message clair, `sonde.cfg` et `sonde.key` inchangés.
  Mauvais PC : « fait pour un autre PC », rien d'enregistré, la clé du fichier reste valable pour le bon ; un PC renommé
  passe s'il porte déjà la clé de cette sonde. Pas d'agent sur le PC : prendre le fichier d'installation de l'entité.
  GLPI injoignable : relancer le même fichier. Deux lancements à la fois : le second s'arrête.
- **Installer ou retirer pendant une mise à jour** : le fichier attend la fin du passage de la sonde (cinq minutes au
  plus), puis continue seul. Windows Installer occupé (1618) : nouvel essai toutes les dix secondes, cinq minutes ; apt :
  `DPkg::Lock::Timeout=300`. Le retrait relit les produits installés, quatre tours au plus.
- **Mise à jour interrompue** (PC redémarré ou éteint pendant l'installation) : « Reportée », nouvel essai de lui-même
  au passage suivant, trois fois de suite au plus pour une version ; ensuite échec, à reprendre par « Mettre à jour
  maintenant ».
- **Échecs courants** : « Error 1618 » (une autre installation Windows en cours : elle repassera), « Error 1603 »
  (erreur fatale : lire `installeur.log`), « téléchargement refusé » (clé de la sonde retirée, ou serveur GLPI
  injoignable depuis le PC), « téléchargement incomplet » (coupure, disque plein sur le PC), « empreinte différente »
  (fichier abîmé en route : rien n'est installé), « le PC n'a pas pu écrire la commande d'installation » (disque plein,
  droits du dossier). « Une autre installation est en cours » (1618) et « Windows demande un redémarrage » (3010, 1641)
  ne sont pas des échecs : la sonde reste « Reportée » et la version est revérifiée la nuit suivante. « GLPI refuse
  cette sonde » dans `sonde.log` : la sonde a été retirée par le fichier de retrait, ou sa clé effacée (sans agent et
  muette 30 jours) ; reposer le script. Un agent supprimé dans GLPI ne fait plus refuser la sonde : sa clé reste, et le
  PC retrouve son nouvel agent au passage suivant.
- **Sans nouvelles depuis trois jours** : PC éteint, script retiré, ou le PC ne joint plus GLPI ; sur le PC, tâche
  « Print Gestion - sonde » (Planificateur de tâches) et `sonde.log`.
- **Linux sans cron** : l'installation l'annonce (« cron absent : installez cron (paquet cron ou cronie), puis
  relancez ce fichier ») ; la sonde est enregistrée mais ne repasse pas tant que cron manque.
- **Voir ce que la sonde lit d'une imprimante** (sur le PC, en administrateur) : Windows, `cd "C:\Program Files\GLPI-Agent"`
  puis `perl\bin\glpi-agent.exe C:\ProgramData\PrintGestion\printgestion-sonde.pl test 192.168.1.20 public` ; Linux,
  `sudo perl /var/lib/printgestion/printgestion-sonde.pl test 192.168.1.20 public` ; macOS,
  `sudo /Applications/GLPI-Agent/bin/perl /var/lib/printgestion/printgestion-sonde.pl test 192.168.1.20 public`. En
  SNMP v3, sans communauté, avec les variables `PG_SNMP_USER`, `PG_SNMP_AUTHPROTO` (`sha`, `md5`…), `PG_SNMP_AUTHPASS`,
  `PG_SNMP_PRIVPROTO` (`aes`, `des`…), `PG_SNMP_PRIVPASS` : aucun mot de passe sur la ligne de commande. `capture` à la
  place de `test` (puis un nom de fichier) écrit un relevé brut `.snmprec`, en lecture seule, qu'on rejoue dans un
  simulateur SNMP pour reproduire l'imprimante : il contient son nom, son lieu et son numéro de série, à ne pas publier.
- **SNMP v3 sur une sonde Linux** : « Crypt::Rijndael perl module needs to be installed » — GLPI Agent n'installe pas le
  chiffrement AES ; `sudo apt install libcrypt-rijndael-perl` (Debian, Ubuntu) ou `sudo dnf install perl-Crypt-Rijndael`.
- **Erreurs de la sonde** (carte de la page de la sonde : où, pourquoi, depuis quand ; le détail technique en bulle).
  *Lanceur* : « GLPI Agent introuvable » (agent désinstallé ou déplacé : réinstaller avec le fichier de l'entité),
  « Script de sonde absent » (**Reposer le script de sonde**), « arrêté net (code N) » — N est le dernier code
  d'erreur du système, la cause est dans le détail (premières lignes d'erreur de perl) ; souvent un script abîmé :
  le reposer. *GLPI Agent* : « ne répond pas » = service arrêté (Windows : services, « GLPI Agent » ; Linux :
  `systemctl status glpi-agent`). *Connexion à GLPI* : arrive au retour de la liaison, avec le nombre de passages
  manqués (pare-feu, proxy, DNS, serveur arrêté). *Relevé d'état* : « module Perl absent » (SNMP v3 sous Linux : voir
  plus haut), « demandé, jamais reçu » (le relevé s'arrête sur le PC : `sonde.log`), « pas reçu par GLPI ».
  *Surveillance par GLPI* : sans nouvelles depuis trois jours. Une erreur se referme seule, au passage qui suit la
  réparation (30 minutes au plus). Sur le PC, la file en attente est `erreurs.json` (même dossier que `sonde.log`) ;
  `sonde.err`, les dernières lignes d'erreur de perl. Lanceur : codes 0 (normal), 250 (erreur déjà en file), 251 (GLPI
  injoignable depuis perl trois passages de suite : le lanceur le dit par PowerShell ou curl), 10 (mise à jour prête) ;
  tout autre code est signalé par le lanceur lui-même, ou fait remettre l'ancien script juste après une mise à jour.
- **Erreurs ajoutées par le script 3**, et leur remède :

  | Erreur (où / code) | Ce qui se passe | Que faire |
  |---|---|---|
  | Script / `nouvelle_version`, `telechargement`, `empreinte` | Nouvelle version du script refusée : téléchargement refusé ou incomplet, fichier différent de celui de GLPI | Rien : l'ancienne tourne, nouvel essai au passage suivant. Si cela dure : accès du PC à `front/probe.php?a=sonde` (proxy qui coupe, antivirus) |
  | Script / `compilation` | La nouvelle version ne démarre pas avec le perl de ce PC (module absent, perl trop ancien) ; le détail donne la sortie de `perl -c` | L'ancienne reste en place. Corriger le script (ou le PC), puis publier : le PC la redemande dès que l'empreinte change |
  | Lanceur / `retour_arriere` | La nouvelle version s'est arrêtée net à son premier passage : le lanceur a remis `printgestion-sonde.pl.old` | Lire le détail (premières lignes d'erreur de perl). Cette version n'est plus redemandée par ce PC tant que le script du serveur ne change pas |
  | Lanceur / `connexion_perl` | Le script ne joint plus GLPI depuis trois passages, alors que PowerShell ou curl y arrivent : proxy ou certificat que GLPI Agent ne connaît pas | Configuration de GLPI Agent (`proxy`, `ca-cert-file`, `no-ssl-check`) ; se referme au premier passage qui joint GLPI |
  | Lanceur / `script_crash` « code 251 » | Script 3 avec un lanceur d'avant : même cause que `connexion_perl`, mal nommée | **Reposer le script de sonde** (lanceur à jour) |
  | Relevé / `tronque` | GLPI a répondu, mais n'a pas reçu tout un morceau du relevé | Nouvel essai au relevé suivant ; si cela dure : `printgestion.log` (« relevé d'état illisible »), taille des requêtes acceptée par le serveur web |
  | Connexion / `refus` | GLPI répond par un refus (404, 4xx) : module Collecte SNMP / Déploiement Agent coupé, plugin désactivé, adresse fausse | Rallumer le module ou le plugin ; l'erreur arrive au retour de la liaison |
  | Script / `fichiers` | Le script n'écrit plus ses fichiers (disque plein, droits du dossier) | Place disque, droits de `%ProgramData%\PrintGestion` ; se referme au premier passage qui écrit `etat.json` |

- **Adresse de GLPI changée** : le PC l'apprend à son passage suivant (`endpoint` de la réponse), essaie la nouvelle
  adresse (`probe_only`) et ne l'écrit dans `sonde.cfg` qu'après un appel réussi ; un seul essai par jour pour une même
  adresse. Le serveur doit donc répondre aux deux adresses le temps que les sondes passent (une redirection vers le
  même serveur, http → https par exemple, est suivie). Une sonde qui ne joint plus l'ancienne adresse ne peut pas
  apprendre la nouvelle : la reposer.
- **Droits du dossier sous Windows** : reposés à chaque passage, seulement quand le script tourne en SYSTEM (tâche
  planifiée) ou en administrateur élevé ; lancé à la main sans élévation, il ne les touche pas. Vérifier :
  `icacls C:\ProgramData\PrintGestion` → `NT AUTHORITY\SYSTEM:(OI)(CI)(F)`, `BUILTIN\Administrateurs:(OI)(CI)(F)`,
  `BUILTIN\Utilisateurs:(OI)(CI)(RX)`, rien d'autre.
- **Réinstallation, agent supprimé, clé fantôme** : voir la page « Les sondes » du guide administrateur, partie « Ce que fait le script de sonde » (site de
  documentation commun aux deux versions : dossier `docs/` de la branche GLPI_11).
  Une clé sans agent et muette 30 jours est retirée par la tâche des raccordements (« Clé de la sonde … retirée » dans
  `printgestion.log`) : le PC qui reviendrait se réinstalle avec le fichier de l'entité.
- **Ne plus remonter une imprimante** : supprimer ne suffit pas (la sonde la retrouve). Carte « Sonde responsable »
  de sa fiche, clic droit d'« Imprimantes collectées » ou résultats d'un raccordement → **Ne plus remonter** : règle
  d'import « Print Gestion — ne plus remonter : … » en tête (Administration → Règles → Règles d'import et de liaison
  des équipements), imprimante à la corbeille. Revenir en arrière : Imprimantes collectées → **Imprimantes exclues**
  → **Remonter à nouveau**, ou restaurer l'imprimante depuis la corbeille. Les refus restent dans Administration →
  Inventaire → Équipements refusés. Impossible sans numéro de série ni adresse MAC : retirer alors l'adresse de la
  plage de la sonde. GLPI écrit lui-même « Undefined array key "id" at Printer.php line 214 » dans `php-errors.log`
  quand il refuse un inventaire réseau qui porte des compteurs, quelle que soit la règle qui refuse : avec GLPI
  Inventory, une imprimante exclue n'est plus inventoriée (elle est à la corbeille) ; en mode local (ToolBox de
  l'agent), la ligne peut revenir à chaque relevé : elle ne vient pas du plugin.
- **Retour à une version plus ancienne** : l'installeur Windows peut refuser de rétrograder ; désinstaller GLPI Agent
  sur le PC, réinstaller avec le paquet de l'entité (même TAG).
- **Relevé d'état des imprimantes** : au rythme des erreurs de l'entité (toutes les heures par défaut ; onglet
  Déploiement Agent de l'entité, carte « 4. Fréquence des relevés », ligne « Erreurs des imprimantes »), pour les
  imprimantes que la sonde suit déjà (adresse et identifiants SNMP retenus par l'inventaire), par roulement : 300 au
  plus par passage, les jamais lues puis les moins récemment lues, envoyées par morceaux de 100. Rien de relevé : la
  fiche de la sonde dit « pas encore reçu » (la sonde ne suit aucune imprimante, ou le rythme n'est pas encore passé) ;
  une imprimante qui ne répond pas reste « Ne répond pas au dernier relevé ». Une sonde qui suit plus de 300
  imprimantes n'en lit que 300 par passage (un passage toutes les 30 minutes) : au rythme d'une heure, une partie
  attend ; élargir le rythme de l'entité si le relevé prend du retard. Seuil des blocages : Configuration → Print Gestion → Collecte SNMP,
  « Imprimante bloquée : alerte après (heures) » (4 par défaut). Historique : 12 mois, purgé par la tâche quotidienne
  `PrintgestionSilentProbes`.

### Commandes à distance d'une sonde (1.0.3)

- **Où** : page de la sonde, carte « Commandes à distance », ou onglet « Commandes à distance » de la fiche Agent de
  GLPI (droit Déploiement en lecture pour voir, en modification pour envoyer). La carte dit « Disponible une fois le script de sonde posé » sur une sonde sans script.
- **Rien ne se passe** : le PC ne prend ses commandes qu'à son passage (30 minutes au plus). « Jamais reçue par le PC »
  après deux jours : sonde éteinte ou script arrêté (voir sa carte des erreurs). « En échec — aucun résultat du PC »
  une heure après la remise : passage interrompu, ou résultat refusé (plus de 2 Mo).
- **« Déjà 5 commandes en attente »** : attendre leur résultat. **« Cette imprimante n'est pas suivie par cette
  sonde »** : elle n'est pas dans sa couverture, ou n'a pas d'adresse IPv4 dans GLPI.
- **Inventaire immédiat** en échec « GLPI Agent refuse la demande (403) » : `httpd-trust` de l'agent n'autorise pas
  127.0.0.1 (ou l'adresse `httpd-ip` de sa configuration) ; « ne répond pas » : service arrêté, ou interface locale
  coupée (`no-httpd`).
- **Relancer GLPI Agent** : Windows, service `glpi-agent` (PowerShell `Restart-Service`) ; Linux, `systemctl restart
  glpi-agent` ; macOS, `launchctl kickstart -k system/com.teclib.glpi-agent`. Le résultat dit si l'agent répond cinq
  secondes après.
- Une **capture** contient le nom, le lieu et le numéro de série de l'imprimante : à transmettre, jamais à publier.
  Résultats effacés après 30 jours.
- Journal : `printgestion.log`, contexte `probecommand` (« Commande « test » demandée à la sonde … par … », « … :
  faite » ou « en échec — … ») ; sur le PC, `sonde.log` (« Commande test (#12) demandee par GLPI : faite. »).

### Tickets automatiques (1.0.3)

- **Où** : Configuration → Print Gestion, section Collecte SNMP, carte « Tickets automatiques » (module Déploiement
  allumé). Coupée par défaut ; l'enregistrer allumée pose la tâche `PrintgestionAutoTickets` si elle manque.
- **Aucun ticket** : carte ou sorte coupée ; délai pas écoulé (il compte depuis le passage en alerte pour une erreur
  d'imprimante, depuis le début de l'erreur pour une sonde, depuis l'ouverture de l'alerte « muette ») ; tâche
  arrêtée ou en mode GLPI (Configuration → Actions automatiques) ; « en attente du passage suivant » dans son journal :
  plafond par passage atteint. « Ticket automatique refusé par GLPI » dans `printgestion.log` (contexte `autoticket`) :
  GLPI n'a pas créé le ticket (règles métier des tickets, entité) ; `php-errors.log` en dit plus.
- **Délai d'une sonde sans contact** : l'alerte « muette » s'ouvre à la tâche quotidienne `PrintgestionSilentProbes` ;
  le ticket peut donc arriver jusqu'à un jour après le délai « Imprimante muette après (jours) ».
- **Un ticket ne se résout pas** : un technicien y a écrit (suivi ou tâche signés) — le plugin ajoute un suivi et
  laisse conclure ; ou « Résoudre quand la panne disparaît » est coupé. Les suivis et la solution du plugin sont sans
  auteur, même quand la tâche tourne en mode GLPI pendant la page d'un utilisateur : ticket créé avec `_auto_import`
  (ni rédacteur ni demandeur pris dans la session, champs obligatoires d'un gabarit de ticket sans effet), suivis et
  solution à `users_id` = 0, solution sans assignation automatique (`_disable_auto_assign`). Un suivi signé vient
  donc toujours d'un technicien.
- **Imprimante ou agent supprimé** : l'épisode se termine (`deleted`), le ticket reste tel quel.
- Une commande de toner retenue par un ticket automatique : réglage « Ces tickets bloquent les commandes de toner »
  allumé. Coupé (défaut), seuls les tickets ouverts par quelqu'un comptent pour « ticket récent ».

### Toner → livraison et facturation : les réglages de fiabilité (1.0.3)

- **Où** : Configuration → Print Gestion, carte « Fiabilité des alertes et des envois » (section Gestion toner &
  expéditions, quinze réglages) et carte « Facturation à la page » (section Coût à la page, neuf réglages). Tous
  allumés, ou à leur valeur de correction, d'origine : chacun se coupe à part pour retrouver l'ancien comportement. Le
  détail est dans le guide administrateur, page « Configuration », partie « Fiabilité des alertes et des envois »
  (dossier `docs/` de la branche GLPI_11).
- **Plus d'alertes couleur après la mise à jour** : le rendement par défaut n'est plus triplé pour la couleur ; régler
  « Rendement couleur par défaut ».
- **Un masquage disparu** : « Masquage levé quand c'est réglé » ou « Masquage borné des commandes » (journal de
  `PrintgestionCheckAlerts` : « Alertes démasquées … »).
- **Une ligne de Facturation « À vérifier »** : la colonne dit pourquoi (relevé sans couleur écarté, compteur remis à
  zéro, saut anormal, aucun relevé…) ; rien n'est retiré, rien n'est estimé. Un relevé manuel daté corrige un mois sans
  relevé. « Contrat sans tarif » : le contrat de ces jours-là (souvent un renouvellement saisi comme un nouveau
  contrat) n'a aucun tarif, les pages valent 0 € tant que ses tarifs ne sont pas saisis ; « contrat d'une autre
  entité » : aucun contrat de l'imprimante n'est visible depuis le client de ces jours-là (transférée avec son
  contrat ?) ; « dernier relevé à confirmer » : le saut tient dans le dernier relevé, une nouvelle recherche tranche
  quand le suivant arrive.
- **« … alerte « posée avant l'envoi » non enregistrée, commande close comme posée »** (`printgestion.log`, contexte
  `expedition`) : l'alerte n'a pas pu s'écrire, le plus souvent parce que la valeur `early_install` manque à
  `alerts.alert_type` (droits de la base : voir §2) ; la pose est gardée et la commande close comme avant, la
  détection des autres poses continue.
- **Les chiffres ne bougent pas après une correction** : le calcul est gardé 10 minutes ; il se refait de lui-même
  après un changement de contrat, de tarif, de configuration, un transfert, une corbeille, une restauration ou un relevé
  manuel.

### Limites connues (1.0.3)

- **Lanceur** : il n'arrive qu'avec une pose (fichier d'installation, « Reposer le script de sonde ») ; une sonde qui
  a pris le script 3 d'elle-même garde le lanceur d'avant, sans retour en arrière automatique, et signale un GLPI
  injoignable depuis perl comme « arrêté net (code 251) ».
- **Adresse de GLPI** : une sonde n'apprend la nouvelle qu'en joignant l'ancienne.
- **Mac** : pas de Mac au banc ; checklist en §8.
- **Mails de courtoisie** : un envoi interrompu n'est pas repris de lui-même (la réservation `followups_sent` n'en
  permet qu'un passage) ; un mail en échec est signalé à l'auteur de la commande (« Échec d'envoi de N mail(s) de
  courtoisie »), pas refait plus tard. Par la file de GLPI (réglage « Courtoisie par la file de GLPI »,
  `courtesy_queued`, allumé par défaut), chaque mail est mis en file et noté aussitôt (`courtesy_done`) : une grosse
  commande ne s'arrête pas à mi-chemin, et la tâche `queuednotification` refait elle-même les envois refusés par le
  serveur de mail.
- **Mesures** : les chiffres du banc grande échelle précèdent le relevé par roulement, les commandes et les tickets
  (DOC_TECHNIQUE).

### Fréquence des relevés d'imprimantes

- **Où** : onglet « Déploiement Agent » de l'entité, carte « 4. Fréquence des relevés » — administrateur du
  plugin seulement (droit de configuration en modification) : c'est une décision commerciale, pas une question de
  site, et le technicien ne la voit pas. Elle se change à tout moment, sans toucher à la sonde ; les sous-entités
  sans réglage propre en héritent. Le chevron « Comment la fréquence s'applique », sous les réglages, dit comment
  elle est appliquée et indique, tâche par tâche, le prochain relevé. Juste sous la ligne « Relevés des imprimantes »
  (1.0.3), la ligne « Erreurs des imprimantes » règle à part le relevé d'état fait par le script de sonde
  (toutes les heures par défaut ; 1, 2, 3, 4, 6, 12 ou 24 heures, ou comme l'entité parente), avec son propre bouton
  « Enregistrer » ; trace dans l'historique de l'entité.
- **« Fréquence des relevés hors service »** (onglet de l'entité, journal du plugin, tâche `PrintgestionCollectSchedule`
  en erreur) : GLPI Inventory a changé la structure de sa table des tâches (`datetime_start`/`datetime_end`) —
  mettre à jour Print Gestion avant de compter sur des relevés périodiques ; le plugin écrit directement dans cette
  table, faute d'une voie du plugin voisin.
- **Relevés moins fréquents que prévu** : la sonde ne reçoit ses jobs qu'à son contact, à la fréquence d'inventaire
  globale de GLPI (Administration → Inventaire, 24 h par défaut). Pour des relevés toutes les N heures, la régler à 1
  heure (tous les agents contacteront GLPI toutes les heures). Vérifier aussi l'action automatique
  `PrintgestionCollectSchedule` (Configuration → Actions automatiques) et celle de GLPI Inventory `taskscheduler`.
- **« Plage de dates réglée à la main »** : la tâche a une date de fin dans GLPI Inventory ; le plugin ne la touche
  pas. Effacer les dates de la tâche pour que la fréquence de l'entité s'applique.
- **Job annulé « due to the task's schedule »** dans GLPI Inventory : normal, la sonde a demandé ses jobs avant
  l'heure du prochain relevé ; il repart au contact suivant après cette heure.
- **Imprimante muette** : pas avant la fréquence de son entité plus un jour (le délai global
  « Imprimante muette après (jours) » reste le minimum).
- **Pas de notification** : réglages « Print Gestion » de Configuration → Inventaire → « Agent cleanup » ;
  notifications actives avec des destinataires (Configuration → Notifications) ; journal de la tâche
  `PrintgestionSilentProbes` (alertes ouvertes, fermées, notifiées). Une alerte n'est notifiée qu'une fois par
  épisode ; celle qui n'a pas pu l'être l'est au passage suivant. Sondes en erreur (1.0.3) : réglage « Sondes en
  « Erreur rencontrée » » et délai « Prévenir d'une sonde en erreur » (2 heures par défaut) ; contrôle par la tâche
  `PrintgestionRaccordements` (journal : « Sondes en erreur : … alerte(s) ouverte(s), … fermée(s), … notifiée(s) »).
- **Délai « sans contact »** : « Imprimante muette après (jours) » de Configuration → Print Gestion. Le délai natif
  « Agent cleanup » ne sert qu'aux actions natives.
- **Imprimante qui ne remonte plus alors que la sonde contacte GLPI** : motif dans la notification et dans « Contrôle
  de la remontée » (aucun inventaire réseau récent, jamais inventoriée, aucun niveau lisible). Causes : imprimante
  éteinte ou remplacée, adresse IP changée, SNMP coupé ou communauté modifiée. L'alerte se ferme au premier inventaire
  réseau réussi avec un niveau lisible ; tant que la sonde elle-même est sans contact, elle reste ouverte sans
  nouvelle notification.

### Cartouche « Réf. non résolue » (non commandable)

Le motif figure dans la colonne « Référence non résolue » de l'écran Alertes toner :

- **modèle non renseigné** : compléter le modèle sur la fiche imprimante ;
- **aucune cartouche** : sur la fiche de la cartouche, déclarer le modèle dans « Modèles d'imprimantes
  compatibles », puis lier la propriété SNMP dans l'onglet Print Gestion (ou renseigner le type de cartouche
  dans le mapping SNMP de la configuration). L'onglet liste toutes les propriétés remontées par les imprimantes
  de ces modèles, OK / WARNING compris, sous leur nom GLPI (`tonercyan`, `drumblack`, `fuserkit`…) ;
- **plusieurs cartouches possibles** (standard et XL, par exemple) : ne lier qu'une cartouche à la propriété
  pour ce modèle, ou n'en garder qu'une dans l'entité de l'imprimante.

### Tester l'import dans Gesconso avant de brancher l'envoi

1. Demandes d'envoi → « Exporter les demandes validées » → cocher plusieurs demandes.
2. « Télécharger le fichier (test, sans envoi) » : fichier `Gesconso_JJMMAAAA_HHMM.xlsx`, archivé sur les
   demandes avec la mention « non transmis » ; aucun statut ne change.
3. Faire importer ce fichier multi-lignes dans Gesconso par les Achats ; en cas de rejet, comparer au fichier
   réel de référence (en-têtes, 9 colonnes, date Excel, longueur de désignation — réglable en configuration).
4. Une fois l'import validé, utiliser « Envoyer aux Achats ». Attention : un fichier de test importé pour de
   bon dans Sage n'est pas tracé comme exporté — ne pas le renvoyer ensuite.

### « Commande ENREGISTRÉE mais NON TRANSMISE aux Achats »

La commande est enregistrée (expéditions, fichier archivé) et ses cartouches restent verrouillées, mais le mail aux
Achats n'est pas parti (serveur mail injoignable, aucun destinataire Achats, fichier archivé illisible : cause
exacte dans la carte et dans `printgestion.log`). **Ne pas recommander** : régler la cause, puis cliquer
« Renvoyer aux Achats » dans la carte « Commandes non transmises aux Achats » (écrans Expéditions, Demandes d'envoi
ou Export). Le renvoi reprend le fichier d'origine, jamais un fichier recalculé. Si les Achats confirment avoir
quand même reçu la commande (erreur signalée par le serveur après remise du message), ne pas renvoyer. Au-delà de
4 h, la notification « Print Gestion - Commande non transmise aux Achats » part à l'administrateur et à l'auteur ;
si le journal de la tâche `CheckAlerts` indique « non notifiées », vérifier que cette notification est active.

### Proposition automatique des demandes d'envoi : l'automatiser ou non

Configuration → Print Gestion → carte « Proposition automatique des demandes d'envoi », interrupteur « Activée ».
**Coupée par défaut**, et c'est un choix : rien n'en dépend.

- **Coupée** : les commandes se font depuis l'écran Alertes, en cochant des toners puis « Actions → Commander ».
  C'est le fonctionnement normal, rien ne manque.
- **Activée** : chaque heure, le plugin propose tout seul une demande par client et par site de livraison, avec une
  ligne par cartouche en alerte, au statut « Proposée ». Il ne commande rien et n'envoie rien : il remplit l'écran
  des demandes, que quelqu'un valide puis exporte aux Achats.

**Ce qui change vraiment** : une ligne proposée **bloque** la commande de sa cartouche depuis l'écran Alertes
jusqu'à son export ou son annulation. Le travail se déplace donc des Alertes vers les Demandes. À n'activer qu'une
fois l'export des demandes validées en service et suivi — sinon les commandes se bloquent sans que personne les
débloque.

**Couper n'efface rien** : les demandes déjà proposées restent et gardent leur verrou. Pour les lever, il faut les
valider et les exporter, ou les annuler.

La tâche écarte d'elle-même ce qui est déjà couvert (envoi en cours, demande ouverte, garde après une pose, ticket
récent) et les emplacements dont une ligne a été annulée récemment, pour ne pas reproposer ce qu'on vient de
refuser. Un groupe en échec n'est jamais enregistré à moitié : la tâche se termine alors en erreur, jamais en
succès silencieux.

### Suivi GLS : clés, test, ce qui s'affiche

Configuration → Print Gestion → carte « Suivi GLS » : Client ID et Client Secret de l'API GLS (Piste et Trace). Le
secret ne se relit jamais (« •••••••• défini le … », « Remplacer » pour en saisir un autre) ; « Retirer les clés »
efface les deux, le mémo de santé et le jeton, et laisse les suivis collectés en place. « Tester la connexion »
demande un jeton et le jette : « connexion établie » ou l'erreur. Aucun interrupteur : des clés saisies et un dernier
appel réussi, c'est un suivi actif ; sans clés, une expédition GLS s'affiche comme les autres (transporteur et numéro
saisis à la main), et le technicien ne voit rien d'une intégration. Les autres transporteurs n'ont pas d'intégration.

- **Ce qui s'affiche** sous le numéro saisi (liste des expéditions, cartes « en retard ») : une pastille, le libellé
  (« En transit », « Livré », « Livré en point relais », « Non livré »…), l'événement en français et sa date ; le
  chevron donne le lieu, le numéro réellement interrogé s'il diffère, la dernière interrogation. « Non livré » et
  « Non enlevé » sont en rouge, « à signaler aux Achats ». « Numéro non reconnu par GLS » après trois cycles ; « Sans
  nouvelles depuis 30 jours » quand plus rien ne bouge. Plusieurs colis pour un numéro : « 3 colis — 2 livrés, 1 en
  cours de livraison », le statut de tête est celui du colis le moins avancé, chaque colis derrière le chevron.
- **Transporteurs proposés** : GLS, UPS, Autre. Chronopost se lit sur les anciennes expéditions, ne se choisit plus.
- **Liaison avec le plugin Gestion** : carte « Liaison avec le plugin Gestion » de la configuration, interrupteur
  « Activée » (**oui par défaut**). La carte ne s'affiche pas du tout sur un GLPI qui n'a jamais eu le plugin
  Gestion. Plugin Gestion désactivé, ou son module « Bons de livraison » coupé dans ses réglages (Gestion 1.8.7) : la
  carte le signale et rien ne remonte. Coupée : aucun BL signé ne fait passer d'expédition en « livrée » et l'association de BL est refusée ;
  les expéditions déjà livrées le restent. Le passage en « livrée » est immédiat : le plugin Gestion
  appelle Print Gestion à la signature. En secours, les écrans Expéditions et Alertes reprennent les BL signés à
  leur ouverture, et la tâche horaire rattrape le reste — au pire une heure.
- **Après chaque mise à jour du plugin Gestion** : vérifier que les trois appels à Print Gestion sont toujours en
  place dans `gestion/front/traitement.php` (×2) et `gestion/front/traitement_combined_multi.php` (×1). Un paquet
  peut les emporter. Rien ne casse s'ils disparaissent — les écrans et la tâche horaire rattrapent — mais
  l'immédiateté est perdue sans prévenir : ce contrôle se fait à la main.
- **Quand** : tâche `PrintgestionTrackingUpdate` (horaire), une ligne par heure au plus, dix numéros par requête,
  arrêt à 400 requêtes par jour (quota GLS 500). Un 429 arrête la journée ; cinq échecs techniques consécutifs
  arrêtent le cycle (reprise au passage suivant). Le journal `printgestion.log` (contexte `gls`) garde les échecs,
  les numéros raccourcis et les codes non répertoriés.
- **Ce qui fait passer une expédition « livrée »**, dans l'ordre de force : un **BL signé** dans le plugin Gestion (immédiat, dès la signature) ; un **événement de livraison GLS** (`DELIVERED` ; un colis remis en point relais ne compte pas, personne ne l'a encore) ; le **statut MBE** `DELIVERED`. Le premier qui constate gagne, et une livraison constatée ne se reprend jamais. **Aucun délai ne fait passer une expédition « livrée »** : le temps qui passe ne produit qu'une alerte.
- **MBE seul ne suffit pas** : son statut reste « en attente de livraison » plusieurs jours après une remise déjà faite. Le plugin recoupe donc toujours avec ce que GLS a publié, et c'est GLS qui l'emporte. Pour un envoi UPS, MBE est la seule source.
- **Livraison en retard** : une expédition partie et toujours pas livrée au-delà du délai du transporteur (GLS 3 jours ouvrés, UPS 6, Chronopost 4, 4 par défaut) apparaît dans « Alertes prioritaires » de l'écran Expéditions. C'est un signalement, pas une conclusion.
- **Le suivi ne clôt rien** : un colis « livré » ne clôt pas l'envoi, seule la pose détectée le fait.

### MBE (intermédiaire de transport) : identifiants et test

Configuration → Print Gestion → carte « MBE (intermédiaire de transport) » : identifiant et passphrase de l'API MBE
France (e-link). MBE n'est pas un transporteur : c'est par lui que les cartouches du stock partent chez le client,
confiées à GLS ou à UPS ; le transporteur et son numéro se saisissent comme aujourd'hui. La passphrase API n'est pas
forcément le mot de passe de la console MBE. Elle ne se relit jamais (« •••••••• définie le … », « Remplacer ») ;
« Retirer les identifiants » efface les deux et le mémo de santé. Le bouton « Tester la connexion » affiche son résultat
dans une **fenêtre**, sans recharger la page : la saisie en cours n'est pas perdue et le test se relance autant de
fois qu'on veut. Il est **toujours affiché et toujours cliquable** : tant que l'identifiant ou la passphrase ne sont pas enregistrés, une ligne sous le
bouton liste ce qui manque, et le clic répond « non saisis » sans appeler MBE (le test appelle l'API avec ce qui est
en base, jamais avec ce qui est saisi à l'écran). Il lit la liste des expéditions
des sept derniers jours, page 1, et la jette : « Connexion MBE établie et réponse comprise : N expédition(s) …, dont
B avec un numéro de BL lisible dans les notes » ou l'erreur. Il passe par la même lecture de XML que le suivi : il
prouve donc que la réponse de MBE est comprise, pas seulement que les identifiants sont acceptés — et le décompte
des BL lisibles dit tout de suite si l'appariement par numéro de BL pourra fonctionner. Adresse et
système (FR) sont fixés dans le code, affichés en lecture seule.

- **Ce que fait cette version** : enregistrer et tester les identifiants, et la ligne « Identifiants MBE » de la
  carte Santé. Rien d'autre n'appelle MBE. Le suivi par MBE vient ensuite, sans changement de schéma.
- **Erreurs** : « HTTP 403 » = identifiant, passphrase ou droits du compte, réessayer ne change rien (la ligne Santé est
  rouge tout de suite) ; « HTTP 500, NullPointerException » = format de la requête, à signaler ; « MBE injoignable » =
  réseau ou proxy ; « MBE répond « KO » : … » = réponse de MBE avec son texte, identifiants et liens masqués.
- **Aucun secret** nulle part : ni dans les messages, ni dans les journaux, ni dans les pages. Les identifiants sont
  chiffrés avec la clé de GLPI (`glpicrypt.key`) ; `glpi:security:change_key` les rechiffre (déclarés dans
  `setup.php`, avec le secret GLS).

### Commande refusée : « Fichier Gesconso non archivé »

Rien n'a été enregistré ni envoyé aux Achats. Deux causes :

- **« le type de document .xlsx n'est pas autorisé dans GLPI »** : Configuration → Intitulés → Types de document,
  ligne `xlsx`, cocher « Autoriser l'import ». GLPI refuse sinon le fichier et le supprime ; avant la correction
  P0.4, le mail partait aux Achats sans pièce jointe ;
- **« copie dans le dossier des documents en échec »** : droits d'écriture ou place disque sur `files/_documents`
  (détail dans `printgestion.log`).

Relancer la commande une fois la cause réglée : aucune expédition n'est restée en attente.

### Commande refusée : « ne peuvent pas être écrites dans le fichier Gesconso »

Chaque ligne en défaut est listée avec son motif (`Gesconso::prepare()`) :

- **code client Sage absent** : ni le nom de l'entité ni celui d'un parent n'a la forme d'un code client
  (majuscules et chiffres, sans espace) : nommer l'entité cliente par son code Sage ;
- **intitulé de livraison absent** : champ « Commentaires » vide sur l'entité qui porte le code client (le message la
  nomme) : y mettre le nom du client tel que Sage le connaît (première ligne) ;
- **référence article absente** : référence de la cartouche vide, cartouche non résolue, ou référence
  absente du dernier import articles.

Aucun fichier n'est jamais produit avec une ligne incomplète. Deux avertissements non bloquants, comptés sur l'écran
d'envoi (« Envoyer aux Achats », sous-formulaire « Commander ») avec la liste des lignes derrière « voir », pour
décider avant le clic :

- **intitulé de livraison absent des adresses importées du client** : vérifier l'orthographe des commentaires de
  l'entité, ou réimporter les adresses ; Sage peut refuser la ligne ;
- **lieu absent de la fiche imprimante** : la désignation ne dira pas où est la machine ; renseigner le lieu de
  l'imprimante dans GLPI.

**Prix vide** : normal hors contrat (les Achats le renseignent). Prix 0 uniquement si l'imprimante a un
contrat **en cours** dont le type est coché dans « Contrats — consommables inclus ». Une ligne attendue
sous contrat mais au prix vide : vérifier le type du contrat, sa date de début, sa durée ou sa
reconduction tacite (un contrat terminé ne couvre plus rien).

---

## 7. Compatibilité et montée de version GLPI

- Bornes dans `setup.php` : `PLUGIN_PRINTGESTION_MIN_GLPI` / `MAX_GLPI` (actuel : 11.0.0 → 11.0.99, la série 11.1 n'étant pas testée) ; version de PHP et extensions déclarées dans `plugin_version_printgestion()`, vérifiées par GLPI avant l'installation.
  Après validation sur une nouvelle version GLPI, relever la borne max.
- GLPI Inventory : bornes `GLPIINVENTORY_MIN_VERSION` / `GLPIINVENTORY_MAX_VERSION` dans
  `inc/collectsetup.class.php` (actuel : minimum 1.6.0, validé avec 1.6.10). Plus ancienne que le minimum : assistant
  de raccordement arrêté. Plus récente que la version validée (série 1.7 comprise) : avertissement seulement, pour
  ne jamais bloquer les techniciens à la sortie d'une version. À chaque nouvelle version : refaire un raccordement
  complet sur une instance de test (tâches, jobs, plages IP, préparation des jobs, états des jobs), puis mettre à
  jour `GLPIINVENTORY_TESTED_VERSION`.
- Points sensibles à re-tester lors d'une montée GLPI :
  - notifications natives (`NotificationTarget`, envoi immédiat par `getEventsToSendImmediately()`, lecture de
    `glpi_queuednotifications` par `Notify::raise()`, pièces jointes par `glpi_documents_items`) ;
  - moteur Search (tables matérialisées, `addDefaultWhere`, mapping itemtype) ;
  - `glpi_printers_cartridgeinfos` (structure de l'inventaire SNMP) ;
  - validation CSRF des endpoints ajax (`CheckCsrfListener`).

---

## 8. Checklist avant mise en production

- [ ] `php -l` sur tous les fichiers modifiés.
- [ ] « Mettre à jour » le plugin sur un environnement de test (install idempotente, pas d'erreur).
- [ ] Jeton anti-cache incrémenté si JS/CSS modifié.
- [ ] `php tools/generate_apercu.php` exécuté si gabarits modifiés ; aperçu relu.
- [ ] Test d'un envoi de chaque circuit modifié (unitaire, groupé, commande, crons).
- [ ] Tableau « Notifications du plugin » (Rôles & notifications) cohérent avec l'attendu : actives, gabarits, destinataires.
- [ ] Carte « Santé de la configuration » : « Configuration : complète » sur le serveur cible.
- [ ] Pas de nouvelle table/colonne oubliée pour les instances existantes (§2).
- [ ] Aucune donnée PHP écrite dans un `<script>` exécuté : `PluginPrintgestionUi::jsonData()` (§5).
- [ ] Nouveau point d'entrée `front/` ou `ajax/` : garde « plugin actif ET module activé » en tête (même 404).
- [ ] Écran du module Déploiement : le technicien (droit Déploiement seul) voit l'état et l'action ; commandes, propriétés, chemins de menu, noms de règles et versions seulement pour l'administrateur (`PluginPrintgestionUi::statusLine()`, `adminDetails()`, `infoButton()`, `data-pg-admin`).
- [ ] Toute nouvelle table de données client porte `entities_id` / `is_recursive`, posés à l'écriture par `PluginPrintgestionEntityscope`.
- [ ] Sonde macOS (pas de Mac au banc), environ 20 minutes : fiche de la sonde → « Poser le script de sonde et mettre à
      jour » (macOS), `sudo sh <fichier>` sur le Mac → « OK », sans « Bootstrap failed: 5 » ;
      `sudo launchctl print system/com.printgestion.sonde` : `program` = `/var/lib/printgestion/printgestion-sonde`
      (pas `/bin/sh`), `run interval = 1800 seconds`, pas de `RunAtLoad` dans la plist, un premier passage déjà fait (lancé par
      `kickstart` à la pose) ; `ls -ld /var/lib/printgestion` (`drwx------ root`), `ls -l /var/lib/printgestion`
      (`printgestion-sonde` en `-rwx------`, `sonde.key` en `-rw-------`) ; `/usr/local/sbin/printgestion-sonde` absent ;
      Réglages → Général → Ouverture : l'élément montre `printgestion-sonde` ; `tail /var/log/printgestion-sonde.log` ;
      dans GLPI, colonne « Dernière vérification » à « À jour » ou « Mise à jour réussie » sous 5 minutes. Redémarrer le
      Mac : aucun passage au démarrage, donc aucune erreur « GLPI Agent ne répond pas » dans les cinq minutes ; le
      passage suivant arrive dans les 30 minutes. Reposer le script une seconde fois (bootout → attente → bootstrap)
      sans erreur. Commandes à distance : « Rapatrier le journal », « Inventaire immédiat », « Relancer GLPI Agent »
      (`launchctl kickstart -k system/com.teclib.glpi-agent`) → « Faite » au passage suivant. Erreurs de la sonde :
      `sudo launchctl bootout system /Library/LaunchDaemons/com.printgestion.sonde.plist` puis
      `sudo mv /Applications/GLPI-Agent/bin/perl{,.cache}`, `sudo /var/lib/printgestion/printgestion-sonde` → carte
      « Erreurs de la sonde » : « GLPI Agent introuvable » (curl) ; remettre perl, relancer le lanceur → l'erreur se
      referme ; recharger le service (`launchctl bootstrap system /Library/LaunchDaemons/com.printgestion.sonde.plist`).
      Fichier de retrait macOS : service, dossier et ancien lanceur partis, clé refusée.
- [ ] Script de sonde, retour en arrière (Windows et Linux, une fois par changement du lanceur) : sur une sonde de
      test, déposer à la main un `printgestion-sonde.pl.new` qui meurt (`die`), lancer le lanceur → `sonde.log` et
      carte « Erreurs de la sonde » : « remise en arrière » ; `printgestion-sonde.pl` est l'ancien, `sonde.retour`
      consommé au passage suivant.
- [ ] Script de sonde modifié (`resources/sonde/`) : `SONDE_VERSION` augmentée (sinon les sondes posées ne le reprennent pas), fichier
      en ASCII, essai réel sur un PC Windows (tâche planifiée, compte SYSTEM) et un Linux (cron, root), journal `sonde.log` relu.
