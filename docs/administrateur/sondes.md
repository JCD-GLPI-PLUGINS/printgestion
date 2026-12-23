---
title: "Les sondes : mise à jour et relevé d'état"
parent: Guide administrateur
nav_order: 6
---

# Les sondes : mise à jour et relevé d'état

**Où :** Print Gestion → Collecte SNMP / Déploiement Agent → **Sondes** ; un clic sur le nom d'une sonde ouvre sa
page, avec son [menu à gauche](#la-page-dune-sonde). Pour en installer une : [Installer une sonde](installer-sonde.md). Le déploiement en détail (TAG, paquets, raccordement des imprimantes) est
dans la [documentation de maintenance](../DOC_MAINTENANCE.md#déployer-glpi-agent-chez-un-client-windows-linux-macos).

La même sonde se retrouve dans la fiche **Agent** de GLPI (Administration → Inventaire → Agents, avec le droit Agent),
en quatre onglets sous les onglets natifs : **Sonde Print Gestion** (version, mise à jour, déplacement), **Erreurs de
la sonde**, **Commandes à distance** et **Imprimantes collectées** (1.0.5). Le nombre sur l'onglet compte les erreurs encore ouvertes et les
commandes pas encore rendues (si GLPI affiche les nombres sur les onglets). Depuis la 1.0.4, ces onglets ne
s'affichent que sur un agent qui est une sonde : il a une clé de sonde, il collecte au moins une imprimante, ou un
raccordement ou une tâche de collecte de Print Gestion s'en sert.

![La fiche Agent de GLPI : les quatre onglets de Print Gestion, ouverte sur Erreurs de la sonde](../images/agent_onglets_sonde.png)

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
| Quand vous le demandez | Il joue la commande choisie sur la page de la sonde, partie **Commandes** (voir [Commandes à distance](#commandes-à-distance)). |
| Quand le TAG de son entité change (1.0.5) | Il écrit le nouveau TAG dans GLPI Agent et le relance, au repos. Voir [Changer le TAG d'une entité](sonde-entite.md#changer-le-tag-dune-entité). |

**Passages étalés** (1.0.4) : à son heure, chaque sonde attend de 0 à 10 minutes avant son passage, un décalage
propre à chaque sonde. Les sondes d'un gros parc n'appellent donc pas GLPI toutes à la même seconde. Un lancement au
démarrage du PC ou à la main attend aussi s'il tombe dans ces 10 minutes ; à toute autre minute, il part tout de
suite. Pas d'attente au premier passage, dans l'heure qui suit la pose, ni sous macOS.

Sur le PC : tâche planifiée **Print Gestion - sonde** (Windows, compte SYSTEM), fichier
`/etc/cron.d/printgestion-sonde` (Linux), service `com.printgestion.sonde` (macOS : premier passage lancé à la pose,
pas de passage au démarrage du Mac). Journal du script : `C:\ProgramData\PrintGestion\sonde.log` sous Windows,
`/var/log/printgestion-sonde.log` sous Linux et macOS.

- **L'installeur** est celui que la page *Installeur GLPI Agent*, partie **Installeur**, a vérifié : le PC ne va jamais le chercher sur
  Internet, et contrôle sa taille et son empreinte SHA-256 avant de l'installer. La configuration de l'agent
  (serveur, TAG) est gardée.
- **Chaque sonde a sa clé**, remise une fois pour toutes quand le script s'enregistre ; GLPI refuse un script sans
  clé valide. La clé n'est lisible que par le compte système du PC (et les administrateurs sous Windows), et ne vaut
  plus rien une fois la sonde retirée par le fichier de retrait.
- **Le dossier de la sonde est fermé** : sous Windows, seuls le système et les administrateurs écrivent dans
  `C:\ProgramData\PrintGestion`, les utilisateurs du PC lisent. Les droits sont reposés à chaque passage. Sous Linux et
  macOS, le dossier `/var/lib/printgestion` (script, lanceur, clé) n'appartient qu'à root.
- **Le script se met à jour seul** quand celui du serveur change, même sous le même numéro. Le PC contrôle le fichier
  reçu et vérifie qu'il démarre avant de le mettre en place. Si la nouvelle version rate son premier passage (arrêt net,
  ou erreur depuis la 1.0.5), l'ancienne revient d'elle-même et l'erreur le dit. La colonne
  [Script de sonde](#la-colonne-script-de-sonde) montre où en est chaque PC.
- **GLPI change d'adresse ?** Le PC l'apprend à son passage suivant, vérifie la nouvelle adresse par un appel réussi,
  puis l'adopte. Une adresse fausse n'est jamais adoptée : l'ancienne reste. Un PC renommé se fait reconnaître sous son
  nouveau nom.
- **Réinstaller une sonde** avec le fichier d'installation de l'entité remplace sa clé ; ses erreurs suivent. Un autre
  PC du même nom chez le même client, s'il est vivant, garde la sienne.
- **Agent supprimé dans GLPI** (à la main ou par le nettoyage des agents anciens) : la sonde n'est pas perdue. Si le
  PC revient, son script retrouve le nouvel agent au passage suivant, sans réinstallation. Une sonde sans agent et
  muette depuis 30 jours est oubliée.
- **Sonde posée avant le premier inventaire du PC** (1.0.4) : le script est rattaché à son agent dès que GLPI crée
  cet agent, sans attendre le passage suivant. En attendant, la fiche dit en bleu « Script enregistré à hh:mm,
  rattachement au prochain passage ». Le rattachement se fait par l'identifiant du PC ; par le nom, dans l'entité exacte
  du fichier d'installation, ou dans une de ses sous-entités pour un PC apparu dans GLPI après la pose de la sonde
  (une heure de marge) ; jamais depuis la racine. La clé suit ensuite l'entité de son agent.
- **Clé de sonde refusée** (1.0.4) : un PC qui appelle avec une clé que ce GLPI ne connaît pas (sonde retirée puis
  revenue, base restaurée) est signalé dans la carte *Santé de la configuration* et sur la page de sa sonde, partie
  **Version**, carte **Clé de sonde refusée**. **Adopter** fait de cette clé celle de la sonde : son prochain passage est accepté, rien
  à lancer sur le PC. Vérifiez l'adresse affichée : c'est celle du PC qui appelle. Il faut le droit de configuration
  du plugin et *Collecte SNMP / Déploiement Agent* en modification.

  ![La carte Clé de sonde refusée, avec le bouton Adopter](../images/sonde_cle_refusee.png)
- **Mail facultatif** : une sonde en erreur arrive toujours dans l'onglet [Alertes](../utilisateur/alertes.md) (carte
  « Sonde en difficulté »), comme une sonde sans nouvelles depuis trois jours. Elle peut aussi prévenir par mail (voir
  [Être prévenu d'une sonde en erreur](#être-prévenu-dune-sonde-en-erreur)) et ouvrir un ticket
  ([Tickets automatiques](configuration.md#tickets-automatiques)).

## La page Sondes

![La page Sondes : le menu à gauche, l'horloge en haut à droite, la liste et ses colonnes](../images/sondes_liste_maj.png)

Le menu à gauche a deux parties : **Liste** et [Recalcul](#létat-affiché-et-son-recalcul). La vignette et la colonne **Erreurs de la sonde** disent si une sonde a rencontré une erreur (voir plus bas). Les
cases à gauche servent à [déplacer plusieurs sondes](sonde-entite.md#plusieurs-sondes-dun-coup) (1.0.5).

### La colonne Script de sonde

La colonne **Script de sonde** (1.0.5) compare le script du PC à celui du serveur :

| Ce qui s'affiche | Ce que ça veut dire | Que faire |
|---|---|---|
| **À jour** (vert) | Le PC a le script du serveur. | Rien. |
| **En attente du prochain passage** (bleu) | Le script du serveur a changé. Le PC le télécharge à un passage et s'en sert au suivant : une heure environ. | Rien. |
| **En retard** (orange) | Le PC repasse depuis plus d'une heure et quart avec son ancien script. La bulle dit pourquoi. | Suivre la raison ; sinon **Reposer le script de sonde** sur sa page. |
| **Pas de script** (gris) | Le PC n'a que GLPI Agent. | Poser le script (voir [plus bas](#les-sondes-installées-avant-la-103)). |

- La bulle donne aussi le dernier passage du PC : un PC éteint reste « En attente ».
- La colonne se trie et se filtre (« est », « n'est pas »). Elle est aussi dans le tableau des sondes de l'onglet
  *Déploiement Agent* du client, sur la page de la sonde, et, à ajouter vous-même, dans la liste native *Administration
  → Inventaire → Agents*.
- Juste après une mise à jour du plugin, toutes les sondes sont « En attente » : c'est normal.

### La colonne Dernière vérification

Elle dit où en est la mise à jour de GLPI Agent lui-même :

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

### L'état affiché et son recalcul

Les pages **Sondes** et **Imprimantes collectées** montrent le dernier calcul. Il se refait seul, en arrière-plan, et
la page se met à jour d'elle-même.

- **En haut à droite du tableau**, une petite horloge : la bulle donne la date du calcul. Pendant un calcul, un rond
  tourne à la place, avec « Recalcul en cours… ».
- **Pour ne pas attendre** : partie **Recalcul** du menu, bouton **Recalculer maintenant** (1.0.5 : il n'est plus
  au-dessus du tableau). Il vaut pour les deux pages. Il faut *Collecte SNMP / Déploiement Agent* en modification.
- Un triangle orange dans le menu : le calcul n'est pas passé. La partie **Recalcul** dit pourquoi.

![La partie Recalcul : la date du dernier calcul et le bouton Recalculer maintenant](../images/collecte_recalcul.png)

## La page d'une sonde

Depuis la 1.0.5, la page se lit partie par partie, avec un menu à gauche. L'en-tête reste en haut : nom, entité,
dernier contact, PC.

| Partie | Ce qu'on y trouve |
|---|---|
| **Version** | La version de GLPI Agent, sa mise à jour, le script de sonde. |
| **Erreurs** | [Les erreurs de la sonde](#les-erreurs-dune-sonde) et leur historique. Le nombre en rouge compte celles en cours. |
| **Commandes** | [Les commandes à distance](#commandes-à-distance). Le nombre compte celles qui attendent. |
| **Imprimantes** | Les imprimantes que la sonde relève ou, à zéro, pourquoi. |
| **Raccordements** | Les raccordements faits avec cette sonde. Absent s'il n'y en a pas. |
| **Déplacement** | [Déplacer la sonde vers une autre entité](sonde-entite.md#déplacer-la-sonde-le-bon-remède), et le suivi du dernier déplacement. Absent sans les droits. |

Sur un écran étroit, le menu passe au-dessus.

![La page d'une sonde, partie Version : l'agent et son script de sonde sont à jour](../images/sonde_fiche_maj.png)

**Dans la partie Version :**

- **Mettre à jour maintenant** : la sonde s'en charge à son prochain passage (30 minutes au plus), sans attendre la
  nuit. Le résultat s'affiche ici quelques minutes plus tard.
- **Couper la mise à jour automatique** / **Poser la mise à jour automatique** : vaut tout de suite, rien à lancer sur
  le PC. Coupée, la sonde est seulement vérifiée chaque nuit (« À faire à la main »).
- **Reposer le script de sonde** : fabrique un fichier à lancer une fois sur le PC, si le script en a disparu (PC
  réinstallé, nettoyage trop zélé). C'est aussi lui qui pose le lanceur le plus récent (retour en arrière automatique,
  emplacement sous Linux et macOS) sur une sonde posée avant : le script, lui, se met à jour seul.
- **Script de sonde** (1.0.5) : la même pastille que dans la liste (« À jour », « En attente… », « En retard »).
- **Dernier passage du script** (1.0.4) : date et adresse du PC. Un PC éteint la nuit se distingue ainsi d'une tâche
  arrêtée, bien avant les trois jours de « Sans nouvelles ».
- La dernière ligne dit quand la sonde a relevé l'état des imprimantes, et combien ont répondu.

**Dans la partie Imprimantes**, « Imprimantes collectées par cette sonde (0) » dit pourquoi (1.0.4) :
aucune plage IP, aucune tâche d'inventaire réseau active, imprimantes dans une autre entité, sans identifiant SNMP, ou
jamais trouvées. Le nom d'une entité hors de vos droits est masqué.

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

Sur la page de la sonde, la partie **Commandes** fait travailler le PC sans rien demander au client.

![La partie Commandes d'une sonde : une commande faite, un inventaire accepté sans contact reçu, une commande en attente](../images/sonde_commandes.png)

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
| **Rapatrier le journal** | Les 300 dernières lignes du journal de la sonde et ses dernières erreurs de perl. Depuis la 1.0.5 : ce que fait GLPI Agent en ce moment et les 150 dernières lignes de son propre journal, mots de passe masqués. |
| **Inventaire immédiat** | Demande à GLPI Agent de contacter GLPI tout de suite (inventaire, découverte, relevés), sans attendre son prochain contact. |
| **Relancer GLPI Agent** | Redémarre le service GLPI Agent du PC (agent bloqué, configuration changée). |

| État | Ce que ça veut dire |
|---|---|
| **En attente du prochain passage** | Le PC ne l'a pas encore prise. Jamais prise au bout de deux jours (PC éteint) : **Jamais reçue par le PC**. |
| **En cours sur le PC** | Le PC l'a prise. Sans résultat au bout d'une heure : **En échec** (« aucun résultat du PC »). |
| **Faite** / **En échec** | Le résultat, ou la raison de l'échec, en fin de ligne. |
| **Acceptée, contact attendu** (1.0.5) | *Inventaire immédiat* : GLPI Agent a dit oui, GLPI attend qu'il l'appelle. |
| **Acceptée, aucun contact reçu** (1.0.5) | Dix minutes plus tard, toujours rien : l'agent est sans doute resté sur une tâche. Voir ci-dessous. |

**« Acceptée, aucun contact reçu » : que faire ?** GLPI Agent accepte la demande même quand il est occupé, et ne la
prend qu'une fois sa tâche finie. S'il reste bloqué, envoyez **Relancer GLPI Agent**, puis **Inventaire immédiat** :
demandés ensemble, ils sont joués dans cet ordre, au même passage. Toujours rien ? **Rapatrier le journal** montre sur
quoi l'agent est resté.

- Cinq commandes au plus en attente pour une même sonde. Les commandes sont gardées douze mois, leur résultat
  30 jours ; les plus anciennes sont repliées en dessous (1.0.4).
- Chaque demande et chaque issue s'écrivent aussi dans l'onglet **Historique** de l'agent (1.0.4).
- **Rapatrier le journal** montre les lignes du plus récent au plus ancien, avec celles de l'ancien journal (`.old`)
  juste après une rotation.
- **Inventaire immédiat** en échec « GLPI Agent refuse la demande (403) » : le réglage `httpd-trust` de l'agent doit
  autoriser l'adresse locale du PC (127.0.0.1).
- Sans script de sonde sur le PC, aucune commande n'est possible : la partie le dit.
- **Il vous faut :** *Collecte SNMP / Déploiement Agent → Lecture* pour voir les commandes et les résultats, *Mettre à jour*
  pour envoyer une commande.

## Le journal de la sonde

Sur le PC, `C:\ProgramData\PrintGestion\sonde.log` (Windows) ou `/var/log/printgestion-sonde.log` (Linux, macOS).
Depuis la 1.0.4, il se lit sans GLPI, même pour une sonde rangée chez le mauvais client. Il donne les entités et
l'agent par leur numéro, jamais par leur nom.

| Ligne | Quand | Exemple |
|---|---|---|
| Enregistrement | À la pose du script | « Sonde enregistree aupres de GLPI (…) : entite GLPI 12, agent GLPI 48. » |
| État | Quand ce que GLPI dit de la sonde change | « Etat : agent GLPI 48 (entite GLPI 12) ; 14 imprimante(s) suivie(s). » ou « … ; GLPI ne me confie aucune imprimante : 12 imprimante(s) hors de portee : imprimantes dans l entite 13 (entite soeur), plages dans l entite 12. » |
| Bilan | Au premier passage du jour | « Bilan du … : 48 passage(s), GLPI joint 48 fois, … ; heure du PC …, passages decales de 4 min 10 s, script 5. » |
| Ennui | Au début d'un ennui (GLPI injoignable, sonde refusée, GLPI Agent arrêté), puis une fois par jour | « Toujours : … (depuis le …, 52 passages). » |
| TAG (1.0.5) | Quand le TAG de l'entité a changé dans GLPI | « TAG de GLPI Agent change comme dans GLPI : CABINETDEMO -> CABINETDEMO-SIEGE. » |
| Retour | Quand l'ennui cesse | « GLPI accepte de nouveau cette sonde apres 52 passage(s) (depuis le …). » |

Les numéros d'entité et d'agent sont ceux de GLPI : *Administration → Entités* et *Administration → Inventaire →
Agents*, colonne ID. **Rapatrier le journal** (commandes à distance) en rapporte les 300 dernières lignes, avec la fin
du journal de GLPI Agent (1.0.5).

## Les erreurs d'une sonde

Tout ce qui empêche une sonde de faire son travail est une **erreur rencontrée** : installation, lanceur du script,
script de sonde, GLPI Agent, TAG de GLPI Agent (1.0.5), mise à jour de l'agent, relevé d'état, connexion à GLPI. Rien
à voir avec les erreurs des imprimantes, qui ont leur propre onglet.

![La partie Erreurs de la page d'une sonde, avec son historique](../images/sonde_erreurs.png)

- **Où la voir** : vignette et colonne *Erreurs de la sonde* de la page Sondes, état « Erreur rencontrée » sur la
  fiche du client (onglet Déploiement Agent), partie **Erreurs** de la page de la sonde (toutes les erreurs
  en cours, puis l'historique ; où, pourquoi, depuis quand ; le détail technique en bulle), partie **Sondes** de l'onglet
  [Alertes](../utilisateur/alertes.md#sondes).
- **Une sonde que GLPI n'a pas encore reliée à son agent** (l'agent n'a jamais fait d'inventaire de ce PC, ou son nom
  ne correspond pas) a souvent le plus besoin d'aide : elle apparaît sous le nom du PC dans l'onglet Alertes (carte
  sans menu) et dans la santé de la configuration.
- **Rien ne se perd** : le PC garde ses erreurs et les envoie au passage suivant, même après une coupure (« GLPI
  injoignable depuis ce PC : 4 passages manqués »). Si le script lui-même ne peut plus tourner (GLPI Agent
  désinstallé, script abîmé), ou s'il ne joint plus GLPI trois passages de suite alors que le PC y arrive, le lanceur
  le signale tout seul. Ce que le PC ne peut pas dire (PC éteint, tâche supprimée), GLPI le constate.
- **Elle se referme seule** quand la cause disparaît : agent relancé, script reposé, relevé reçu, mise à jour réussie,
  passage terminé. L'historique (douze mois) reste replié en dessous.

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

## La page Imprimantes collectées

Toutes les imprimantes relevées, avec l'état de leur collecte. Les vignettes du haut filtrent la liste d'un clic.

![La page Imprimantes collectées : le menu, les vignettes et la liste](../images/imprimantes_collectees.png)

Le menu à gauche (1.0.5) :

| Partie | Ce qu'on y trouve |
|---|---|
| **Liste** | Les imprimantes et leur état : jamais inventoriée, muette, sans niveau lisible, collecte normale. |
| **Par modèle** | [Ce que remonte chaque modèle](#ce-que-remonte-chaque-modèle). |
| **Exclues** | [Les imprimantes à ne plus remonter](#ne-plus-remonter-une-imprimante), avec leur nombre. |
| **Santé** | Les prérequis de la collecte et les contrôles de réglage. Pour l'administrateur du plugin. |
| **Recalcul** | [La date de l'état affiché et le recalcul](#létat-affiché-et-son-recalcul). |

## Ce que remonte chaque modèle

Toutes les imprimantes ne disent pas tout : certaines ne donnent pas le niveau de leur tambour, d'autres déclarent
leur bac de récupération sous un type « autre » que l'agent ne range pas (la sonde l'ajoute alors à l'onglet
Cartouches). *Imprimantes collectées* → **Par modèle** fait le point, modèle par modèle : toner,
tambour, bac de récupération, kits ; « dont N ajouté(s) » compte ce que la sonde a complété.

![La partie Par modèle : ce que remonte chaque modèle](../images/rapport_modeles.png)

## Ne plus remonter une imprimante

Supprimer une imprimante ne suffit pas : la sonde la retrouve au passage suivant. **Ne plus remonter** (carte
*Sonde responsable* de la fiche de l'imprimante, clic droit dans *Imprimantes collectées*, ou résultats d'un
raccordement) l'écarte pour de bon : une règle d'import de GLPI la refuse, quelle que soit la sonde, et elle passe à
la corbeille — son historique reste.

![Ne plus remonter une imprimante et, dessous, la liste des imprimantes exclues (partie Exclues)](../images/ne_plus_remonter.png)

- **Imprimantes collectées → Exclues** : la liste, et **Remonter à nouveau** pour revenir en arrière
  (restaurer l'imprimante depuis la corbeille de GLPI fait de même, même plugin désactivé à ce moment-là).
- Une autre fiche, hors corbeille, porte le même numéro de série ? **Remonter à nouveau** retire la règle (elle bloquait
  aussi l'autre fiche) et laisse celle-ci à la corbeille : la sortir ferait un doublon. Pour la même raison, GLPI refuse
  alors de la restaurer.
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
« Ancien mécanisme » et la carte *Santé de la configuration* les compte. Sur leur page, partie **Version**, deux boutons :

- **Poser le script de sonde et mettre à jour** : un fichier à lancer une fois sur le PC (double-clic sous Windows,
  `sudo sh` sous Linux et macOS) ; il pose le script, retire l'ancienne tâche, enregistre la sonde et met l'agent à jour
  tout de suite ;
- **Poser le script de sonde** : la même chose, sans mise à jour immédiate (elle se fera la nuit).

Ensuite, plus rien à faire sur place. Ce fichier-là vaut 7 jours et ne pose le script qu'une fois ; après une coupure,
relancez-le. Un seul lancement suffit : attendre son message vert. Lancé une seconde fois, il ne casse rien —
« Attendez » pendant la mise à jour de l'agent, « Ce fichier a déjà servi sur ce PC » ensuite.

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
> Le script passe par cron. Sur un Linux qui n'a pas de démon cron (Arch, conteneur minimal), l'installation le dit.
> Installez cron (paquet cron ou cronie) : le script de sonde partira tout seul, sans relancer le fichier. D'ici là, ni
> mise à jour de l'agent, ni relevé d'état des imprimantes.
