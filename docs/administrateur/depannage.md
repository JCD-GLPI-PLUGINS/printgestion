---
title: Dépannage
parent: Guide administrateur
nav_order: 9
---

# Dépannage

## Par où commencer

1. **La carte « Santé de la configuration »** (en haut de la configuration du plugin) : elle liste ce qui manque et
   mène à l'écran où le corriger.
2. **Le journal du plugin** : `files/_log/printgestion.log` dans GLPI. Chaque calcul, envoi, refus et erreur y est
   écrit, avec sa durée.
3. **Le journal PHP de GLPI** : `files/_log/php-errors.log`.

## Les cas les plus courants

| Symptôme | Cause probable | Que faire |
|---|---|---|
| Aucun mail ne part | Notifications GLPI désactivées, notification du plugin inactive, rôle sans destinataire | Configuration → Notifications (suivi activé) ; tableau *Notifications du plugin* (état, destinataires) |
| Le mail de courtoisie ne part pas | Aucune adresse dans le commentaire du lieu, ni utilisateur sur l'imprimante, ni adresse de l'entité | Ajouter l'adresse dans le lieu : [Clients, lieux et cartouches](referentiel.md#les-lieux) |
| Pas de jours restants (« — ») sur une imprimante récente, ou sur un développeur, un tambour, un kit | Voulu : il faut 14 jours de relevés et une consommation mesurée | Rien. En attendant, le pourcentage décide : [Pourcentage ou jours restants ?](configuration.md#pourcentage-ou-jours-restants-) |
| Alertes toner vides | Pas de relevé (sondes muettes), tâches automatiques arrêtées | Compteur *Sans relevé* ; Configuration → Actions automatiques ; cron système |
| « Premier calcul des alertes en cours » qui ne finit jamais | 1.0.1, ou 1.0.2 d'avant le 24/11/2026, sur un parc où aucun niveau de toner n'est encore lu : chaque calcul finissait vide et l'écran en redemandait un | Mettre à jour en 1.0.2 : l'écran affiche « Aucune alerte pour l'instant » et la date du calcul |
| Une tâche ou un écran paraît lent | Tâches en mode « GLPI » (elles ne passent qu'à la navigation), ou calcul en cours | Carte *Santé de la configuration* : « Passer les tâches en mode CLI » ; durée de chaque passage : onglet **Journaux** de l'action automatique ; [Tâches automatiques](taches.md) |
| Commande refusée : « Déjà traitée le … par … : pas de nouvelle commande avant le remplacement » (1.0.6) | Quelqu'un a coupé l'alerte de ce toner jusqu'au remplacement de la cartouche | Vérifier avec cette personne ; pour commander, vue **Verrouillés** des Alertes toner → **Alerte › Réactiver les alertes** |
| Un toner à 20 % est « À surveiller », mais n'est ni dans le mail « toner bas » ni dans les demandes (1.0.6) | Voulu : ses jours restants ne sont pas encore fiables, seul le pourcentage parle | Rien ; pour couper cet affichage : [Bientôt à commander sous (%)](configuration.md#seuils-dalerte) à 0 |
| Les colonnes « Tous les toners » et « Changé le » manquent chez une personne (1.0.6) | Elle a choisi ses propres colonnes : la mise à jour ne les change pas | Les ajouter avec **Sélectionner les colonnes à afficher par défaut**, au-dessus du tableau |
| « Réf. non résolue » | Modèle absent, cartouche non compatible ou non liée à l'emplacement | [Les cartouches](referentiel.md#les-cartouches) ; pour tout un catalogue, [l'import des consommables compatibles](referentiel.md#importer-les-consommables-compatibles-dun-fournisseur) |
| Deux fiches pour la même imprimante après le passage d'une sonde | La fiche saisie à la main n'avait pas de numéro de série, ou un autre que celui de l'imprimante | Garder la bonne fiche, supprimer l'autre, corriger le numéro de série : [Une imprimante déjà saisie à la main](configuration.md#une-imprimante-déjà-saisie-à-la-main) |
| L'imprimante demande du papier et n'apparaît pas dans « À traiter » | Voulu depuis la 1.0.6 : le papier n'est jamais une alerte | Bouton **En cours** de l'onglet Alertes, ou [l'historique de l'imprimante](../utilisateur/erreurs-imprimante.md) |
| Un PC, un switch ou une box croisé par une sonde n'arrive pas dans GLPI | Voulu : les sondes n'importent que les imprimantes (1.0.2) | *Administration → Inventaire → Équipements refusés* ; [Sondes : n'importer que les imprimantes](configuration.md#sondes--nimporter-que-les-imprimantes) |
| Le nom, le lieu ou le modèle d'une imprimante ne suit pas ce que remonte la sonde | Saisie gardée par un verrou natif (fiche saisie à la main, puis reprise par la sonde) | Lever le verrou sur la fiche de l'imprimante pour accepter la valeur remontée |
| Une sonde reste « Ancien mécanisme » | Installée avant la 1.0.3 : le script de sonde n'est pas posé | Fiche de la sonde : **Poser le script de sonde et mettre à jour**, fichier à lancer une fois sur le PC ([Les sondes](sondes.md#les-sondes-installées-avant-la-103)) |
| « Échec de la mise à jour » sur une sonde | L'installeur de GLPI Agent n'a pas abouti sur le PC | La bulle donne le code et la cause (« Error 1618 » : une autre installation en cours ; « Error 1603 » : erreur fatale, voir le journal) ; journal complet sur le PC : `C:\ProgramData\PrintGestion\maj\installeur.log`. Puis **Mettre à jour maintenant** |
| Fichier d'installation : « Ce fichier a expiré », « … a déjà servi », « … est réservé au premier PC », « … n'est plus à jour » (1.0.5) | Plus de 7 jours, installation déjà faite, lancé sur un autre PC avant, TAG de l'entité changé | En télécharger un nouveau, ou créer un nouveau lien : [Le fichier ou le lien ne marche plus](installer-sonde.md#le-fichier-ou-le-lien-ne-marche-plus) |
| Fichier d'installation : « Ce PC ne joint pas GLPI » (1.0.5) | Réseau, proxy ou pare-feu du client, GLPI en maintenance | Vérifier la connexion, puis relancer **le même** fichier : il n'a pas été consommé |
| Installation coupée en route (téléchargement, PC éteint) | — | Relancer le même fichier sur le même PC, pendant ses 7 jours (1.0.5) |
| **Partager un lien…** est gris (1.0.5) | Notifications par mail coupées dans GLPI, notification « Print Gestion - Code du lien d'installation » absente ou inactive, ou aucun fichier prêt | La bulle dit laquelle ; *Configuration → Notifications*, ou les blocages de la carte 2 |
| Lien : le mail n'est pas parti (1.0.6) | La ligne du lien dit pourquoi : notification « Print Gestion - Lien d'installation » absente ou inactive, serveur de messagerie qui refuse | Corriger la cause, puis **Renvoyer** ; ou **Copier le lien** et l'envoyer vous-même |
| Le client ne reçoit pas son code (1.0.5) | Courriers indésirables, adresse fausse, file des mails de GLPI en retard | Lui faire regarder ses indésirables, puis **Recevoir un autre code** au bout d'une minute ; adresse fausse : **Annuler** le lien et en créer un autre ; *Administration → File d'attente des notifications* |
| Lien : « Trop de codes demandés » (1.0.5) | Dix codes déjà envoyés pour ce lien | **Annuler** le lien, en créer un autre |
| Lien : « À refaire : le TAG de l'entité a changé » (1.0.5) | TAG changé, ou parti avec une sonde déplacée | Créer un autre lien, depuis l'entité où sont les imprimantes |
| « La sonde de cette entité a été déplacée vers « … » » : téléchargement bloqué (1.0.5) | Le TAG est parti avec la sonde | **Aller sur …**, ou **Réutiliser cette entité…** avec un nouveau TAG : [L'entité que la sonde a quittée](sonde-entite.md#lentité-que-la-sonde-a-quittée) |
| « TAG « … » encore utilisé par … PC de « … » » (1.0.5) | Cet ancien TAG est encore envoyé par des sondes d'un autre client | Attendre leur passage (30 minutes au plus), ou choisir un autre TAG : [Changer le TAG d'une entité](sonde-entite.md#changer-le-tag-dune-entité) |
| Colonne *Script de sonde* : « En retard » (1.0.5) | Le PC repasse avec son ancien script : fichier abîmé en route, disque plein, version remise en arrière | La bulle dit la raison ; sinon **Reposer le script de sonde** sur sa fiche |
| Toutes les sondes « En attente du prochain passage » (1.0.5) | Le plugin vient d'être mis à jour : le script du serveur a changé | Rien : elles passent « À jour » en une heure environ |
| Fichier de sonde : « ce fichier a été fait pour un autre PC » | Lancé sur le mauvais poste, ou PC renommé et jamais enrôlé | Le lancer sur le PC de sa sonde ; PC renommé : attendre son prochain inventaire, puis refaire le fichier |
| Fichier de sonde : « Attendez », « Ce fichier a déjà servi » | Lancé deux fois | Rien : la sonde est en place, ou sa mise à jour finit seule |
| Fichier de sonde : « GLPI Agent n'est pas installé sur ce PC » | Le fichier ne pose que le script | Prendre le fichier d'installation de l'entité (onglet *Déploiement Agent*) |
| Installation ou retrait : « Windows Installer est occupé », « La sonde termine son passage » | Mise à jour de l'agent ou de Windows en cours | Laisser la fenêtre ouverte : la suite reprend seule, cinq minutes au plus |
| Une sonde ne relève aucune imprimante (« Imprimantes collectées par cette sonde (0) ») | La carte dit pourquoi : pas de plage IP, pas de tâche d'inventaire réseau active, imprimantes dans une autre entité, sans identifiant SNMP, ou jamais trouvées | Suivre la raison donnée ; imprimantes dans une autre entité : [cas pratique](#cas-pratique--sonde-installée-depuis-la-mauvaise-entité) ci-dessous |
| Raccordement : imprimantes « Dans une autre entité » (orange) | Sonde installée depuis une autre entité que celle des imprimantes, ou fiches rangées ailleurs avant le raccordement | **Déplacer la sonde vers « … »**, ou **Relever ces N imprimantes dans leur entité actuelle** : [Une sonde et ses entités](sonde-entite.md) |
| Carte *Sonde responsable* : « Vue par la sonde « … », pas relevée » | L'imprimante est dans une entité sœur, fille ou sans lien avec les plages de la sonde | **Déplacer la sonde…**, sinon **Relever quand même…** ([Une sonde et ses entités](sonde-entite.md)) |
| Déplacement de sonde : « La situation a changé depuis l'aperçu » | Quelque chose a bougé entre l'aperçu et le clic (inventaire, autre administrateur) | Relire l'aperçu, puis relancer : rien n'est parti |
| « Déplacement interrompu : reprendre » sur la page d'une sonde | Une étape a échoué (blocage, droit, écriture refusée) | Ouvrir le suivi, lever la cause dite, **Reprendre à l'étape …** ; ou **Oublier** (rien n'est défait) |
| Déplacement de sonde : « Levez d'abord ce qui bloque. » | Un blocage : TAG partagé avec une sonde non choisie, plage en double, objet saisi à la main sur le PC, droit manquant | L'étape bloquée est ouverte et dit le geste ; pour un TAG partagé : **L'ajouter**, ou **Changer plutôt de TAG** ([Garder le TAG ou en changer](sonde-entite.md#garder-le-tag-ou-en-changer)) |
| Relever quand même : imprimante « écartée » | Corbeille, numéro de série vide, générique ou en double, pas d'identifiant SNMP, déjà relevée par une autre sonde, entité qui transfère d'office | La raison est sur la ligne : la lever (numéro de série, identifiant SNMP), ou déplacer la sonde |
| « Script enregistré à hh:mm, rattachement au prochain passage » (bleu) | Le script a été posé avant le premier inventaire du PC : GLPI ne connaît pas encore son agent | Rien : il se rattache dès que GLPI crée l'agent, au plus tard au passage suivant |
| Carte « Clé de sonde refusée » sur une sonde | Le PC appelle avec une clé inconnue de ce GLPI (sonde retirée puis revenue, base restaurée) | Vérifier l'adresse du PC, puis **Adopter** ([Les sondes](sondes.md)) |
| GLPI Inventory « pas encore confirmée par un relevé » (note bleue) | Version plus récente que celle validée avec Print Gestion | Rien : la note part au premier relevé de niveaux réussi avec cette version |
| Page Sondes ou Imprimantes collectées en retard sur un changement | Elles montrent le dernier calcul, fait par la tâche de chaque minute | Menu à gauche → **Recalcul** → **Recalculer maintenant** ; si rien ne vient, vérifier le cron système (tâche `PrintgestionRebuildAlerts`) |
| « Sans nouvelles depuis le… » sur une sonde | PC éteint, script de sonde retiré, ou GLPI injoignable depuis ce PC | Voir avec le client ; sur le PC, journal `C:\ProgramData\PrintGestion\sonde.log` (`/var/log/printgestion-sonde.log` sous Linux et macOS) ; au besoin **Reposer le script de sonde** |
| « Crypt::Rijndael perl module needs to be installed » sur une imprimante suivie par une sonde Linux (erreur de la sonde « Module Perl absent du PC ») | Imprimante en SNMP v3 chiffré (AES) : GLPI Agent n'installe pas ce module | Sur le PC : `sudo apt install libcrypt-rijndael-perl` (ou `perl-Crypt-Rijndael`) |
| Sonde « Erreur rencontrée » : *GLPI Agent ne répond pas sur ce PC* | Service GLPI Agent arrêté | Le relancer (Windows : Services, « GLPI Agent » ; Linux : `sudo systemctl start glpi-agent`) ; l'erreur se referme au passage suivant |
| Sonde « Erreur rencontrée » : *GLPI Agent introuvable* ou *Script de sonde absent* | Agent désinstallé ou déplacé, script effacé | Réinstaller avec le fichier de l'entité, ou **Reposer le script de sonde** (page de la sonde, partie **Version**) |
| Sonde « Erreur rencontrée » : *Le script de sonde s'est arrêté net (code N)* | Script abîmé, ou perl en panne | Le détail (bulle) donne les premières lignes d'erreur ; **Reposer le script de sonde** |
| Sonde « Erreur rencontrée » : *GLPI injoignable depuis ce PC* | Coupure réseau, pare-feu, proxy ou serveur arrêté pendant un moment | Rien si elle est refermée ; sinon vérifier l'accès du PC à l'adresse de GLPI |
| Sonde « Erreur rencontrée » : *Le script de sonde n'arrive plus à joindre GLPI alors que le PC, lui, y arrive* | Réglages réseau de GLPI Agent : proxy, certificat du serveur (le lanceur, lui, passe par Windows ou curl) | Le détail donne la réponse obtenue ; corriger le proxy ou le certificat dans la configuration de GLPI Agent, puis **Inventaire immédiat** pour vérifier |
| Sonde « Erreur rencontrée » : *GLPI refuse les appels de la sonde* | Module Collecte SNMP / Déploiement Agent coupé, plugin désactivé, page absente | Rallumer le module ou le plugin ; l'erreur arrive au retour, avec la date |
| Sonde « Erreur rencontrée » : *Nouvelle version du script de sonde refusée* ou *incomplète* | Fichier abîmé en route, coupure, disque plein sur le PC ; ou la nouvelle version ne démarre pas avec le perl de ce PC (détail) | Rien : l'ancienne version continue de tourner, nouvel essai au passage suivant. Si elle ne démarre pas, faire suivre le détail |
| Sonde « Erreur rencontrée » : *Nouveau TAG non écrit sur ce PC* (1.0.5) | Configuration de GLPI Agent en lecture seule, ou autre TAG que celui que GLPI connaît | Rien d'abord : nouvel essai à chaque passage, l'ancien TAG reste. Si cela dure, la cause est dans le message ; au pire, relancer un nouveau fichier d'installation sur ce PC |
| Sonde « Erreur rencontrée » : *GLPI Agent ne s'est pas relancé* après un nouveau TAG (1.0.5) | Le service n'a pas redémarré | **Relancer GLPI Agent** dans les commandes à distance ; sinon, il prend le TAG à son prochain démarrage |
| Linux : « cron absent » à la fin de l'installation | Pas de démon cron sur ce poste | Installer cron (paquet cron ou cronie) : le script de sonde partira tout seul |
| Sonde « Erreur rencontrée » : *Nouvelle version … remise en arrière* | La nouvelle version a raté son premier passage (arrêt net ou erreur) : le lanceur a remis l'ancienne | Faire suivre le détail ; cette version n'est plus proposée à ce PC tant que le script du serveur ne change pas |
| Sonde « Erreur rencontrée » : *Relevé d'état reçu incomplet* | Un morceau du relevé n'est pas arrivé en entier | Rien : nouvel essai au relevé suivant ; si cela dure, **Rapatrier le journal** |
| Sonde « Erreur rencontrée » : *arrêté net (code 251)* | Sonde au script récent mais au lanceur d'avant : GLPI injoignable depuis perl plusieurs passages de suite | **Reposer le script de sonde** (lanceur à jour), puis voir la ligne « n'arrive plus à joindre GLPI » |
| Commande à distance « Jamais reçue par le PC » | Le PC n'a pas appelé GLPI pendant deux jours : éteint, script arrêté | Voir la sonde (« Sans nouvelles ») ; renvoyer la commande quand elle repasse |
| *Inventaire immédiat* : « Acceptée, aucun contact reçu » (1.0.5) | GLPI Agent a dit oui mais reste sur une tâche | Envoyer **Relancer GLPI Agent**, puis **Inventaire immédiat** ; toujours rien : **Rapatrier le journal** ([Les sondes](sondes.md#commandes-à-distance)) |
| Une découverte relancée à la main ne donne rien, puis « This job can not be executed anymore due to the task's schedule » dans GLPI Inventory | Avant la 1.0.5, la demande était annulée si la sonde mettait trop longtemps à appeler GLPI | Mettre à jour en 1.0.5, puis **Relancer la découverte** : la demande attend la sonde, deux jours au moins |
| *Inventaire immédiat* : « GLPI Agent refuse la demande (403) » | Le réglage `httpd-trust` de l'agent n'autorise pas l'adresse locale du PC | Ajouter 127.0.0.1 à `httpd-trust` dans la configuration de GLPI Agent, ou attendre son prochain contact |
| Pas de mail pour une sonde en erreur | Réglage « Sondes en « Erreur rencontrée » » à Non, notification inactive ou sans destinataire, délai pas encore écoulé | [Être prévenu d'une sonde en erreur](sondes.md#être-prévenu-dune-sonde-en-erreur) |
| Aucun ticket automatique | Carte coupée (par défaut), sorte décochée, délai pas encore écoulé, plafond par passage atteint | [Tickets automatiques](configuration.md#tickets-automatiques) ; journal de la tâche `PrintgestionAutoTickets` (créés, en attente du passage suivant, erreurs) |
| Un ticket automatique ne se résout pas seul | Un technicien y a ajouté un suivi ou une tâche : le plugin ajoute un suivi « plus rien n'est signalé » et laisse conclure | Le résoudre à la main |
| « Ne plus remonter » refusé : *porte le même numéro de série* (ou *adresse MAC*) | Une autre imprimante, chez un autre client peut-être, a le même identifiant : la règle la bloquerait aussi | Retirer l'adresse de l'imprimante de la plage de la sonde ; corriger le numéro de série s'il est faux |
| Une imprimante supprimée revient | La sonde la retrouve à chaque passage | **Ne plus remonter** ([Les sondes](sondes.md#ne-plus-remonter-une-imprimante)) |
| Onglet *Erreurs et alertes* vide, « État jamais relevé » | La sonde n'a pas encore relevé cette imprimante (toutes les heures par défaut, par roulement sur un gros site), ou l'imprimante n'est suivie par aucune sonde | Attendre le relevé suivant ; fiche de la sonde, ligne « Relevé d'état des imprimantes » ; **Tester une imprimante** dans ses commandes à distance |
| Une imprimante suivie ne donne jamais d'erreur, ou « Ne répond pas au dernier relevé » la nuit | Réglage SNMP de l'imprimante : [réglages par marque](#réglages-snmp-des-imprimantes) | **Tester une imprimante** dans les commandes à distance de la sonde, puis régler l'imprimante |
| Toners couleur plus souvent en alerte depuis la 1.0.3 | Le rendement par défaut n'est plus multiplié par trois pour la couleur | Configuration → *Fiabilité des alertes et des envois*, **Rendement couleur par défaut** |
| Facturation : ligne « À vérifier » | Relevé écarté, compteur remis à zéro, saut anormal, dernier relevé à confirmer, aucun relevé, relevé manuel ou client douteux, contrat sans tarif ou d'une autre entité | Lire la colonne *À vérifier* ; [Le coût à la page](../utilisateur/cout-page.md#les-lignes-à-vérifier) |
| Aucune demande proposée | Proposition automatique coupée (réglage par défaut) | [Configuration](configuration.md) → Proposition automatique |
| Commande « non transmise aux Achats » | Le mail aux Achats n'est pas parti | Onglet Alertes : renvoyer le fichier d'origine, **ne pas recommander** |
| Expédition GLS qui n'avance pas | Clés API GLS absentes ou expirées | Configuration → Transport → *Tester la connexion* |

## Réglages SNMP des imprimantes

À faire sur l'imprimante (page web d'administration), quand ses erreurs ne remontent pas. Les noms des menus changent un
peu d'un modèle à l'autre.

| Marque | Réglage |
|---|---|
| **Canon** (imageRUNNER ADVANCE, i-SENSYS professionnels) | SNMPv1 activé ; *Reject SNMP Packets While in Sleep Mode* sur **Non**, sinon elle ne répond pas en veille ; *Format Host Resources MIB to RFC2790* sur **Oui**, si ce menu existe, pour que l'état d'erreur soit au format standard. Redémarrer l'imprimante ensuite |
| **Konica Minolta** (bizhub) | SNMP v1/v2c activé, avec la même communauté de lecture que dans GLPI |
| **HP, Toshiba** | SNMP v1/v2c en lecture. En SNMP v3, un « nom de contexte » exigé par l'imprimante n'est pas pris en charge : utiliser v2c, ou laisser le contexte vide |

La [documentation de maintenance](../DOC_MAINTENANCE.md) détaille chacun de ces cas, ainsi que le déploiement des
sondes, la fréquence des relevés et l'import Sage.

## Cas pratique : sonde installée depuis la mauvaise entité

Les noms sont fictifs. Sous l'entité REVENDEUR DEMO, un client a deux entités sœurs : **CABINETDEMO** et
**CABINETDEMO SIEGE**. Ses 12 imprimantes et leur contrat sont dans CABINETDEMO SIEGE. Le technicien a pris le
fichier d'installation dans l'onglet *Déploiement Agent* de **CABINETDEMO**. Le PC, l'agent, la clé, les plages IP,
les tâches et le raccordement sont donc dans CABINETDEMO.

**Ce que l'on voit :**
- le raccordement trouve les 12 imprimantes, mais les classe **Dans une autre entité** (entité sœur), avec le
  bandeau orange ;
- la page de la sonde, partie **Imprimantes**, dit « Imprimantes collectées par cette sonde (0) » et la raison : « 12 imprimantes vues dans
  ses plages sont dans … > CABINETDEMO SIEGE (entité sœur) : depuis une plage de … > CABINETDEMO, GLPI Inventory ne
  relève que cette entité et ses entités mères. » ;
- sur chaque imprimante, la carte *Sonde responsable* dit « Vue par la sonde « … », pas relevée » ;
- dans l'onglet *Déploiement Agent* de CABINETDEMO SIEGE, la carte *Déplacer une sonde* dit que la sonde a trouvé
  12 imprimantes d'ici et propose **La faire venir ici** ;
- sur le PC, `sonde.log` : « Etat : … GLPI ne me confie aucune imprimante : 12 imprimante(s) hors de portee :
  imprimantes dans l entite … (entite soeur), plages dans l entite … ».

**Pourquoi :** depuis une plage IP, GLPI Inventory ne relève que les imprimantes de l'entité de la plage et de ses
entités mères. Une entité sœur n'en fait pas partie. La découverte, elle, trouve les imprimantes quelle que soit
leur entité : elles sont vues, jamais relevées.

**Que faire :**
1. Dans le bandeau du raccordement, cliquez **Déplacer la sonde vers « … > CABINETDEMO SIEGE »** (ou **La faire
   venir ici** depuis CABINETDEMO SIEGE).
2. Lisez l'aperçu. Levez les blocages s'il y en a. Si la sonde relève aussi des imprimantes de CABINETDEMO,
   l'aperçu le dit : elles ne le seront plus depuis CABINETDEMO SIEGE. Si ces imprimantes étaient dans GLPI avant la
   sonde, les boutons de l'étape 1 n'apparaissent pas : gardez la sonde où elle est (voir « Relever » plus bas).
3. Cliquez **Déplacer la sonde**. Les six étapes rangent dans CABINETDEMO SIEGE le TAG, le PC, l'agent, les plages,
   les tâches et les données de Print Gestion, puis relancent les relevés. CABINETDEMO SIEGE a déjà son TAG ? Choisissez
   **Prendre le TAG de la cible « … »** : la sonde prend celui de CABINETDEMO SIEGE.
4. Attendez la sonde. Le suivi dit ce qu'il reste à attendre : le prochain contact de la sonde avec GLPI, et
   l'« Inventaire immédiat », que le script de sonde passe à son prochain passage (30 minutes au plus). Sans script
   de sonde, il faut attendre le prochain contact de la sonde. Sa page compte alors ses imprimantes. Les adresses du
   raccordement passent de « Trouvée, niveaux en attente » à « Trouvée » à sa vérification suivante (**Vérifier le
   raccordement** dans le suivi, ou seul pendant les 24 heures qui suivent le déplacement).

Si la sonde doit rester dans CABINETDEMO (elle sert aussi ce site) : **Relever ces 12 imprimantes dans leur entité
actuelle** (moins de 12 si certaines sont écartées, la page dit pourquoi). Elles sont relevées dans CABINETDEMO
SIEGE, où elles restent.

**À ne pas faire :**
- **Ramener ici** les imprimantes dans CABINETDEMO : elles quitteraient l'entité de leur contrat (facturation,
  tickets). Le plugin le bloque depuis une entité sœur : pas de bouton, et la demande est refusée ;
- poser le même TAG sur les deux entités ;
- décocher « Restreindre la portée à l'entité de la tâche » dans GLPI Inventory : la tâche viserait aussi les
  imprimantes d'autres clients qui ont les mêmes adresses ;
- supprimer l'agent ou les tâches pour repartir de zéro ;
- ranger les plages dans REVENDEUR DEMO : depuis là, les entités filles ne sont pas relevées non plus.

Pour une nouvelle sonde, prenez toujours le fichier d'installation dans l'onglet *Déploiement Agent* de **l'entité
où sont les imprimantes**.
