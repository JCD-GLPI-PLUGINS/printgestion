---
title: "Les sondes : mise à jour et relevé d'état"
parent: Guide administrateur
nav_order: 5
---

# Les sondes : mise à jour et relevé d'état

**Où :** Print Gestion → Collecte SNMP / Déploiement Agent → **Sondes** ; la fiche d'une sonde (clic sur son nom),
cartes **Version et mise à jour**, **Erreurs de la sonde** et **Commandes à distance**. Le déploiement lui-même (TAG,
paquets, raccordement des imprimantes) est décrit dans la
[documentation de maintenance](../DOC_MAINTENANCE.md#déployer-glpi-agent-chez-un-client-windows-linux-macos).

La même sonde se retrouve dans la fiche **Agent** de GLPI (Administration → Inventaire → Agents, avec le droit Agent),
en trois onglets sous les onglets natifs : **Sonde Print Gestion** (version, mise à jour, imprimantes collectées),
**Erreurs de la sonde** et **Commandes à distance**. Le nombre sur l'onglet compte les erreurs encore ouvertes et les
commandes pas encore rendues (si GLPI affiche les nombres sur les onglets).

![La fiche Agent de GLPI : onglets Sonde Print Gestion, Erreurs de la sonde et Commandes à distance](../images/agent_onglets_sonde.png)

Une sonde, c'est GLPI Agent installé chez le client sur un PC qui reste allumé. Depuis la 1.0.3, le fichier
d'installation y pose aussi un petit **script de sonde** : c'est lui qui met l'agent à jour, qui relève l'état des
imprimantes et qui joue les commandes demandées depuis GLPI. GLPI décide, le PC exécute : il n'y a plus rien à lancer
sur place.

## Ce que fait le script de sonde

| Quand | Ce qu'il fait |
|---|---|
| Toutes les 30 minutes (et au démarrage du PC sous Windows et Linux) | Il se signale à GLPI et lui demande s'il y a quelque chose à faire : relevé, commande, nouvelle version du script. |
| Chaque nuit à 3 h (ou au premier passage suivant, si le PC était éteint) | Il demande la version du parc. Si l'agent est en retard et que la mise à jour automatique est posée, il télécharge l'installeur **depuis le serveur GLPI**, contrôle sa taille et son empreinte, l'installe quand l'agent ne travaille pas, puis rend compte. |
| Toutes les heures (réglable par client) | Il lit l'état des imprimantes que la sonde suit : erreurs, alertes, écran, consommables. Voir [Les erreurs d'une imprimante](../utilisateur/erreurs-imprimante.md). |
| Quand vous le demandez | Il joue la commande choisie sur la page de la sonde (voir [Commandes à distance](#commandes-à-distance)). |

Sur le PC : tâche planifiée **Print Gestion - sonde** (Windows, compte SYSTEM), fichier
`/etc/cron.d/printgestion-sonde` (Linux), service `com.printgestion.sonde` (macOS : premier passage lancé à la pose,
pas de passage au démarrage du Mac). Journal du script : `C:\ProgramData\PrintGestion\sonde.log` sous Windows,
`/var/log/printgestion-sonde.log` sous Linux et macOS.

- **L'installeur** est celui que la page *Installeur GLPI Agent* a vérifié : le PC ne va jamais le chercher sur
  Internet, et contrôle sa taille et son empreinte SHA-256 avant de l'installer. La configuration de l'agent
  (serveur, TAG) est gardée.
- **Chaque sonde a sa clé**, remise une fois pour toutes quand le script s'enregistre ; GLPI refuse un script sans
  clé valide. La clé n'est lisible que par le compte système du PC (et les administrateurs sous Windows), et ne vaut
  plus rien une fois la sonde retirée par le fichier de retrait.
- **Le dossier de la sonde est fermé** : sous Windows, seuls le système et les administrateurs écrivent dans
  `C:\ProgramData\PrintGestion`, les utilisateurs du PC lisent. Les droits sont reposés à chaque passage. Sous Linux et
  macOS, le dossier `/var/lib/printgestion` (script, lanceur, clé) n'appartient qu'à root.
- **Le script se met à jour seul** quand celui du serveur change, même sous le même numéro. Le PC contrôle le fichier
  reçu et vérifie qu'il démarre avant de le mettre en place. Si la nouvelle version s'arrête net à son premier passage,
  l'ancienne revient d'elle-même et l'erreur le dit.
- **GLPI change d'adresse ?** Le PC l'apprend à son passage suivant, vérifie la nouvelle adresse par un appel réussi,
  puis l'adopte. Une adresse fausse n'est jamais adoptée : l'ancienne reste. Un PC renommé se fait reconnaître sous son
  nouveau nom.
- **Réinstaller une sonde** avec le fichier d'installation de l'entité remplace sa clé ; ses erreurs suivent. Un autre
  PC du même nom chez le même client, s'il est vivant, garde la sienne.
- **Agent supprimé dans GLPI** (à la main ou par le nettoyage des agents anciens) : la sonde n'est pas perdue. Si le
  PC revient, son script retrouve le nouvel agent au passage suivant, sans réinstallation. Une sonde sans agent et
  muette depuis 30 jours est oubliée.
- **Mail facultatif** : une sonde en erreur arrive toujours dans l'onglet [Alertes](../utilisateur/alertes.md) (carte
  « Sonde en difficulté »), comme une sonde sans nouvelles depuis trois jours. Elle peut aussi prévenir par mail (voir
  [Être prévenu d'une sonde en erreur](#être-prévenu-dune-sonde-en-erreur)) et ouvrir un ticket
  ([Tickets automatiques](configuration.md#tickets-automatiques)).

## La page Sondes

![La page Sondes, colonnes Dernière vérification et Erreurs de la sonde](../images/sondes_liste_maj.png)

La vignette et la colonne **Erreurs de la sonde** disent si une sonde a rencontré une erreur (voir plus bas) ; la
colonne **Dernière vérification** dit où en est sa mise à jour :

| Ce qui s'affiche | Ce que ça veut dire |
|---|---|
| **À jour** (date) | L'agent est dans la version du parc. |
| **Mise à jour réussie** (date) | L'agent vient d'être mis à jour ; la bulle donne l'ancienne et la nouvelle version. |
| **Mise à jour en cours** (date) | L'installeur est parti vers la sonde ; le compte rendu arrive à la fin de l'installation, en quelques minutes. |
| **Reportée, agent occupé** (date) | L'agent travaillait (inventaire, relevé), ou Windows Installer était pris par une autre installation, ou Windows attend un redémarrage pour finir, ou le PC a été redémarré pendant l'installation (nouvel essai tout seul, trois fois au plus). La bulle dit lequel, et quand la sonde réessaie. |
| **À faire à la main** (date) | La mise à jour automatique est coupée sur cette sonde et une version plus récente existe : **Mettre à jour maintenant**. |
| **Installeur absent** (date) | Le fichier de cette version, pour ce système, manque sur la page *Installeur GLPI Agent*. |
| **Échec de la mise à jour** (date) | L'installation n'a pas abouti. La cause est en bulle : code de l'installeur, version constatée, ce que dit son journal, téléchargement incomplet. |
| **Sans nouvelles depuis le** … | Le script n'a pas appelé GLPI depuis trois jours : PC éteint, script retiré, ou serveur GLPI injoignable depuis ce PC. |
| **Pas encore vérifiée** | Le script vient d'être posé : la première vérification se fait la nuit (ou tout de suite si l'agent est déjà à jour). |
| **Ancien mécanisme** | La sonde a été installée avant la 1.0.3 : elle n'a pas le script (voir plus bas). |

## La fiche d'une sonde

![La carte Version et mise à jour d'une sonde](../images/sonde_fiche_maj.png)

- **Mettre à jour maintenant** : la sonde s'en charge à son prochain passage (30 minutes au plus), sans attendre la
  nuit. Le résultat s'affiche ici quelques minutes plus tard.
- **Couper la mise à jour automatique** / **Poser la mise à jour automatique** : vaut tout de suite, rien à lancer sur
  le PC. Coupée, la sonde est seulement vérifiée chaque nuit (« À faire à la main »).
- **Reposer le script de sonde** : fabrique un fichier à lancer une fois sur le PC, si le script en a disparu (PC
  réinstallé, nettoyage trop zélé). C'est aussi lui qui pose le lanceur le plus récent (retour en arrière automatique,
  emplacement sous Linux et macOS) sur une sonde posée avant : le script, lui, se met à jour seul.
- La dernière ligne dit quand la sonde a relevé l'état des imprimantes, et combien ont répondu.

## Le relevé des erreurs des imprimantes

La sonde lit l'état de ses imprimantes **toutes les heures** par défaut, indépendamment de l'inventaire (qui relève
niveaux et compteurs, une fois par jour d'habitude). Pour changer ce rythme chez un client :

1. Ouvrez la fiche du client : *Administration → Entités* → le client → onglet **Déploiement Agent**.
2. Carte **4. Fréquence des relevés** : juste sous la fréquence des relevés, la ligne **Erreurs des imprimantes** dit le
   rythme actuel et d'où il vient (« réglée sur cette entité », « héritée de … »).
3. Choisissez **toutes les heures**, **toutes les 2, 3, 4, 6, 12 ou 24 heures**, ou **Comme l'entité parente**, puis
   **Enregistrer**.

![La carte Fréquence des relevés d'une entité, avec la ligne Erreurs des imprimantes](../images/frequence_erreurs.png)

Le réglage vaut au passage suivant de chaque sonde, rien à relancer. Il demande le droit de configuration du plugin et
*Collecte SNMP / Déploiement Agent* en modification (c'est une décision de service, comme la fréquence des relevés) ; les sous-entités sans réglage propre
en héritent.

Une sonde qui suit beaucoup d'imprimantes les lit **par roulement** : à chaque passage, celles qui n'ont jamais été lues
puis les moins récemment lues, 300 au plus. Aucune n'attend plus que les autres, et le relevé d'un passage ne dure jamais plus de
vingt minutes.

## Commandes à distance

Sur la page de la sonde, la carte **Commandes à distance** fait travailler le PC sans rien demander au client.

![La carte Commandes à distance d'une sonde : une commande faite, une en attente](../images/sonde_commandes.png)

1. Choisissez la commande. Pour **Tester une imprimante** et **Capturer une imprimante**, choisissez aussi
   l'imprimante (la liste ne montre que celles que suit la sonde).
2. Cliquez **Envoyer à la sonde**. Le message confirme : la commande partira au prochain passage du script (30
   minutes au plus).
3. Revenez plus tard : le tableau dit où en est chaque commande. **Voir** affiche le résultat, **Télécharger** le
   donne en fichier.

| Commande | Ce qu'elle fait |
|---|---|
| **Tester une imprimante** | Lit l'imprimante tout de suite (état, alertes, écran, consommables), comme le relevé d'état, avec les identifiants SNMP de GLPI. |
| **Capturer une imprimante** | Relevé brut de l'imprimante (fichier `.snmprec`), en lecture seule, à rejouer dans un simulateur pour reproduire un défaut. Il contient son nom, son lieu et son numéro de série : à transmettre, jamais à publier. |
| **Rapatrier le journal** | Les 300 dernières lignes du journal de la sonde et ses dernières erreurs de perl. |
| **Inventaire immédiat** | Demande à GLPI Agent de contacter GLPI tout de suite (inventaire, découverte, relevés), sans attendre son prochain contact. |
| **Relancer GLPI Agent** | Redémarre le service GLPI Agent du PC (agent bloqué, configuration changée). |

| État | Ce que ça veut dire |
|---|---|
| **En attente du prochain passage** | Le PC ne l'a pas encore prise. Jamais prise au bout de deux jours (PC éteint) : **Jamais reçue par le PC**. |
| **En cours sur le PC** | Le PC l'a prise. Sans résultat au bout d'une heure : **En échec** (« aucun résultat du PC »). |
| **Faite** / **En échec** | Le résultat, ou la raison de l'échec, en fin de ligne. |

- Cinq commandes au plus en attente pour une même sonde ; les résultats sont gardés 30 jours.
- **Inventaire immédiat** en échec « GLPI Agent refuse la demande (403) » : le réglage `httpd-trust` de l'agent doit
  autoriser l'adresse locale du PC (127.0.0.1).
- La carte n'apparaît qu'une fois le script de sonde posé sur le PC.
- **Il vous faut :** *Collecte SNMP / Déploiement Agent → Lecture* pour voir la carte et les résultats, *Mettre à jour*
  pour envoyer une commande.

## Les erreurs d'une sonde

Tout ce qui empêche une sonde de faire son travail est une **erreur rencontrée** : installation, lanceur du script,
script de sonde, GLPI Agent, mise à jour de l'agent, relevé d'état, connexion à GLPI. Rien à voir avec les erreurs
des imprimantes, qui ont leur propre onglet.

![La carte Erreurs de la sonde, avec son historique](../images/sonde_erreurs.png)

- **Où la voir** : vignette et colonne *Erreurs de la sonde* de la page Sondes, état « Erreur rencontrée » sur la
  fiche du client (onglet Déploiement Agent), carte **Erreurs de la sonde** de la page de la sonde (toutes les erreurs
  en cours, puis l'historique ; où, pourquoi, depuis quand ; le détail technique en bulle), onglet
  [Alertes](../utilisateur/alertes.md).
- **Une sonde que GLPI n'a pas encore reliée à son agent** (l'agent n'a jamais fait d'inventaire de ce PC, ou son nom
  ne correspond pas) a souvent le plus besoin d'aide : elle apparaît sous le nom du PC dans l'onglet Alertes (carte
  sans menu) et dans la santé de la configuration.
- **Rien ne se perd** : le PC garde ses erreurs et les envoie au passage suivant, même après une coupure (« GLPI
  injoignable depuis ce PC : 4 passages manqués »). Si le script lui-même ne peut plus tourner (GLPI Agent
  désinstallé, script abîmé), ou s'il ne joint plus GLPI trois passages de suite alors que le PC y arrive, le lanceur
  le signale tout seul. Ce que le PC ne peut pas dire (PC éteint, tâche supprimée), GLPI le constate.
- **Elle se referme seule** quand la cause disparaît : agent relancé, script reposé, relevé reçu, mise à jour réussie,
  passage terminé. L'historique (douze mois) reste replié sous la carte.

Les erreurs courantes et leur remède sont dans le [dépannage](depannage.md).

### Être prévenu d'une sonde en erreur

Par défaut, une sonde en erreur ne fait qu'une carte dans l'onglet Alertes. Pour recevoir aussi un mail :

1. *Configuration → Inventaire* → onglet **Agent cleanup**, carte Print Gestion : **Sondes en « Erreur rencontrée »**
   à **Oui**, et **Prévenir d'une sonde en erreur** : *tout de suite*, *après 1, 2, 4, 8 ou 24 heures* (2 heures par
   défaut : une coupure de quelques minutes se referme avant).
2. *Configuration → Notifications* → **Print Gestion - Erreur rencontrée sur une sonde** : choisissez les
   destinataires (onglet Destinataires), puis **Activé** à **Oui**. Elle est créée inactive, comme les autres.

![La carte Print Gestion de l'écran Agent cleanup : notifications des sondes](../images/agent_cleanup_sondes.png)

Le contrôle passe toutes les dix minutes. Un mail par sonde, une fois par épisode : il donne chaque erreur en cours
(où, pourquoi, depuis quand) et le lien de la sonde.

## Ce que remonte chaque modèle

Toutes les imprimantes ne disent pas tout : certaines ne donnent pas le niveau de leur tambour, d'autres déclarent
leur bac de récupération sous un type « autre » que l'agent ne range pas (la sonde l'ajoute alors à l'onglet
Cartouches). *Imprimantes collectées* → **Ce que remonte chaque modèle** fait le point, modèle par modèle : toner,
tambour, bac de récupération, kits ; « dont N ajouté(s) » compte ce que la sonde a complété.

![Ce que remonte chaque modèle](../images/rapport_modeles.png)

## Ne plus remonter une imprimante

Supprimer une imprimante ne suffit pas : la sonde la retrouve au passage suivant. **Ne plus remonter** (carte
*Sonde responsable* de la fiche de l'imprimante, clic droit dans *Imprimantes collectées*, ou résultats d'un
raccordement) l'écarte pour de bon : une règle d'import de GLPI la refuse, quelle que soit la sonde, et elle passe à
la corbeille — son historique reste.

![Ne plus remonter une imprimante, et la liste des imprimantes exclues](../images/ne_plus_remonter.png)

- **Imprimantes collectées → Imprimantes exclues** : la liste, et **Remonter à nouveau** pour revenir en arrière
  (restaurer l'imprimante depuis la corbeille de GLPI fait de même, même plugin désactivé à ce moment-là).
- Il faut le droit *Collecte SNMP / Déploiement Agent* en modification, et celui de mettre l'imprimante à la corbeille.
  Si GLPI refuse la mise à la corbeille, rien n'est changé.
- L'imprimante est reconnue par son numéro de série ; un numéro de série « bidon » (trop court, « 00000 »,
  « unknown »…) ne compte pas, son adresse MAC sert à la place.
- **Refusé** quand une autre imprimante, chez n'importe quel client, porte le même numéro de série ou la même adresse
  MAC : la règle la bloquerait aussi. Le message la nomme. Retirer alors l'adresse de l'imprimante de la plage de la
  sonde.
- Une imprimante sans numéro de série ni adresse MAC ne peut pas être exclue : GLPI n'a rien pour la reconnaître.
  Même remède.

## Les sondes installées avant la 1.0.3

Elles gardent leur ancienne tâche de mise à jour mensuelle tant qu'on ne leur a pas posé le script : leur ligne dit
« Ancien mécanisme » et la carte *Santé de la configuration* les compte. Sur leur fiche, deux boutons :

- **Poser le script de sonde et mettre à jour** : un fichier à lancer une fois sur le PC (double-clic sous Windows,
  `sudo sh` sous Linux et macOS) ; il pose le script, retire l'ancienne tâche, enregistre la sonde et met l'agent à jour
  tout de suite ;
- **Poser le script de sonde** : la même chose, sans mise à jour immédiate (elle se fera la nuit).

Ensuite, plus rien à faire sur place. Le fichier porte une clé valable une fois et 24 heures : le régénérer s'il a déjà
servi. Un seul lancement suffit : attendre son message vert. Lancé une seconde fois, il ne casse rien — « Attendez »
pendant la mise à jour de l'agent, « Ce fichier a déjà servi sur ce PC » ensuite.

Le fichier ne vaut que pour le PC de sa sonde : sur un autre, il s'arrête sans rien écrire. Sous Windows, un
double-clic suffit : une fenêtre administrateur s'ouvre après l'autorisation, c'est elle qui dit le résultat.

## Voir ce que la sonde lit d'une imprimante

Le plus simple : **Tester une imprimante** dans les [commandes à distance](#commandes-à-distance). Sur place, sur le PC
de la sonde, en administrateur, la commande `test` fait la même chose, sans rien envoyer à GLPI (Windows : depuis
`C:\Program Files\GLPI-Agent`, `perl\bin\glpi-agent.exe C:\ProgramData\PrintGestion\printgestion-sonde.pl test
192.168.1.20 public`). `capture` en garde un relevé brut, en lecture seule, pour reproduire chez nous le comportement
d'une imprimante. Le détail, SNMP v3 compris, est dans la
[documentation de maintenance](../DOC_MAINTENANCE.md#sondes--script-de-sonde-mise-à-jour-et-relevé-détat-103).

> **Linux sans cron**
> Le script passe par cron. Sur un Linux qui n'a pas de démon cron (Arch, conteneur minimal), l'installation le dit :
> « cron absent : installez cron (paquet cron ou cronie), puis relancez ce fichier ».
