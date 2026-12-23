---
title: Une sonde et ses entités
parent: Guide administrateur
nav_order: 7
---

# Une sonde et ses entités

**Où :** la page de la sonde (Print Gestion → Collecte SNMP / Déploiement Agent → **Sondes** → clic sur son nom),
partie **Déplacement** ;
la carte **Sonde responsable (Print Gestion)** de la fiche d'une imprimante ; l'étape 4 d'un raccordement ; l'onglet
*Déploiement Agent* d'une entité, bouton **Actions** du tableau des sondes ; et, pour plusieurs sondes, l'action
**Déplacer vers…** des listes de sondes.

Une sonde relève les imprimantes de **son entité** et des **entités au-dessus** d'elle. Jamais celles d'une entité
voisine ou d'en dessous. C'est la règle de GLPI Inventory ; Print Gestion la suit partout depuis la 1.0.4 et dit
quand elle bloque.

## La règle, en une table

Ce qui compte, c'est l'entité des plages IP de la sonde (celle où le raccordement les a créées). Une imprimante
trouvée dans ces plages est relevée selon l'entité de sa fiche :

| L'imprimante est dans… | Relevée ? |
|---|---|
| la même entité que la sonde | Oui. |
| une entité **mère** (le revendeur, la racine) | GLPI Inventory l'interroge. Print Gestion ne la confie à cette sonde (couverture, carte *Sonde responsable*, raccordement) que si la sonde l'a déjà trouvée (raccordement, inventaire) : la plage d'un autre client peut contenir la même adresse privée. |
| une entité **fille** | Non. |
| une entité **sœur** (même mère) | Non. |
| une autre entité, sans lien | Non. |
| la corbeille | Non. |

Le cas le plus courant : la sonde a été installée depuis la mauvaise entité. Le fichier d'installation vient de
l'onglet *Déploiement Agent* d'une entité ; le PC, l'agent, les plages et les tâches arrivent **dans cette
entité-là**. Si les imprimantes et leur contrat sont dans une entité sœur, la sonde les trouve mais ne les relève
jamais.

## Voir que quelque chose cloche

- **Page de la sonde**, partie **Imprimantes**, à zéro : la raison est écrite. Par exemple
  « 12 imprimantes vues dans ses plages sont dans … > CABINETDEMO SIEGE (entité sœur) : depuis une plage de
  … > CABINETDEMO, GLPI Inventory ne relève que cette entité et ses entités mères. » Les autres raisons : aucune
  plage IP, aucune tâche d'inventaire réseau active, imprimantes sans identifiant SNMP, aucune imprimante trouvée.

  ![Une sonde qui ne relève rien, et pourquoi](../images/sonde_raison_zero.png)

- **Fiche de l'imprimante**, carte *Sonde responsable* : « Vue par la sonde « … », pas relevée », avec la position
  de l'entité sous le nom de l'agent (ici « Trouvée par la découverte du raccordement n° 17 · entité sœur ») et deux
  boutons, **Déplacer la sonde…** puis **Relever quand même…**. Sans sonde, elle dit « Aucune sonde ne la relève. »
  et pourquoi (plage d'une entité sœur, pas d'identifiant SNMP, tâche désactivée…).

  ![La carte Sonde responsable (Print Gestion) d'une imprimante vue mais pas relevée](../images/imprimante_sonde_responsable.png)

- **Raccordement**, étape 4 (**Découverte** dans le menu) : les imprimantes concernées sont **Dans une autre entité** (orange). Le bandeau dit
  d'où viennent ces fiches : là avant le raccordement, arrivées avec lui, ou à la corbeille. Il propose **Déplacer la
  sonde vers « … »** et **Relever ces N imprimantes dans leur entité actuelle**. N compte celles qui peuvent l'être :
  ici 10 sur 12, deux sont écartées (voir [Relever quand même](#relever-quand-même-sans-rien-déplacer)).

  ![Raccordement, partie Découverte : imprimantes « Dans une autre entité » et le bandeau orange](../images/raccordement_autre_entite.png)

- **Onglet *Déploiement Agent* de l'entité des imprimantes**, carte *Déplacer une sonde* : « La sonde … (rangée dans
  « … ») a trouvé 12 imprimantes d'ici : elle ne les relèvera pas tant qu'elle n'est pas ici », bouton **La faire
  venir ici**. La carte ne s'affiche que dans ce cas, ou pour reprendre un déplacement interrompu.

  ![La carte Déplacer une sonde, dans l'onglet Déploiement Agent d'une entité](../images/entite_deplacer_une_sonde.png)

- **Sur le PC**, journal `sonde.log` : une ligne « Etat : … GLPI ne me confie aucune imprimante : … » avec les
  numéros d'entité (voir [Les sondes](sondes.md#le-journal-de-la-sonde)).

## Déplacer la sonde (le bon remède)

Le déplacement range la sonde, et tout ce qui va avec, dans l'entité de ses imprimantes. Les imprimantes, leurs
contrats et leurs lieux ne bougent pas. Rien à faire sur le PC.

1. Ouvrez le déplacement : partie **Déplacement** de la page de la sonde, **La faire venir ici** sur la carte de
   l'entité, ou **Déplacer la sonde vers « … »** dans le bandeau du raccordement. Dans une liste de sondes : cocher,
   **Actions**, **Déplacer vers…**.
   La cible est proposée d'office quand toutes les imprimantes hors de portée sont dans une seule entité.
2. Cliquez **Voir ce qui sera fait** : c'est l'aperçu. Rien n'est encore changé.
3. Lisez l'aperçu, puis cliquez **Déplacer la sonde**. Les étapes s'enchaînent.

![L'aperçu, dans la page de la sonde : le résumé, le bouton Déplacer la sonde, puis une ligne par étape](../images/sonde_deplacer_apercu.png)

**Lire l'aperçu** (refait en 1.0.5) :
- en haut, le résumé : d'où, vers où, et combien d'ordinateurs, de plages, de tâches et d'imprimantes retrouvées ;
- à droite, le bouton **Déplacer la sonde**. Il reste gris, avec « Levez d'abord ce qui bloque. » dessous, tant qu'il
  reste un blocage ;
- **Changer de cible**, replié, pour choisir une autre entité ;
- le choix du TAG : [le garder ou en changer](#garder-le-tag-ou-en-changer) ;
- les avertissements, dont les imprimantes relevées aujourd'hui qui ne le seront plus depuis la cible ;
- une ligne par étape : le chevron montre le détail. Une étape bloquée est déjà ouverte, avec le geste qui la lève.

| Étape | Ce qu'elle fait |
|---|---|
| 1. TAG de l'entité | Retire le TAG de l'ancienne entité et le pose sur la cible : les prochains inventaires du PC vont dans la cible. Si vous changez de TAG, le PC en reçoit un autre (voir plus bas). |
| 2. Ordinateur et agent | Transfert natif de GLPI, réglé pour ne rien supprimer (historique, composants, réseau, lieu, informations financières gardés), puis l'agent. Les logiciels du PC ne reviennent pas : un PC sonde ne les remonte plus (voir plus bas). |
| 3. Plages IP | Les plages de la sonde, dans GLPI Inventory, passent dans la cible. |
| 4. Tâches de collecte | Les tâches de GLPI Inventory et leurs jobs passent dans la cible. La case « Restreindre la portée à l'entité de la tâche » des jobs n'est pas touchée. |
| 5. Données de Print Gestion | Raccordement, clé de sonde, erreurs, commandes, alertes, tickets automatiques, comptes rendus d'installation. |
| 6. Relance des relevés | Tâches d'inventaire relancées, raccordement revérifié, « Inventaire immédiat » demandé à la sonde. Rien n'est envoyé au PC par le réseau : il le prend à son passage. |

### Plusieurs sondes d'un coup

Depuis la 1.0.5, un client qui a plusieurs sondes se déplace en une fois, dix sondes au plus.

1. Cochez les sondes : page **Sondes**, liste *Administration → Inventaire → Agents*, ou tableau des sondes de
   l'onglet *Déploiement Agent*.
2. **Actions** → **Déplacer vers…**, choisissez l'entité, puis **Voir ce qui sera fait**. L'action ne déplace rien :
   elle ouvre l'aperçu.

   ![La page Sondes : deux sondes cochées et l'action Déplacer vers…](../images/sondes_deplacer_action.png)

3. Une ligne par sonde ; le chevron ouvre ses six étapes. Cliquez **Déplacer les 2 sondes**.

![L'aperçu de deux sondes déplacées ensemble](../images/sonde_deplacer_plusieurs.png)

- Les sondes passent l'une après l'autre. À la première erreur, tout s'arrête.
- Les sondes d'une même entité ont le même TAG : elles se déplacent ensemble. S'il en manque une, l'aperçu le dit et
  propose **L'ajouter**. Pour la laisser où elle est, le bouton d'à côté : **Changer plutôt de TAG**, ou **Prendre plutôt
  le TAG « … » de la cible** si elle en a un.
- Une sonde déjà dans la cible est laissée de côté.
- Deux sondes qui ont une plage aux mêmes adresses : la cible n'en garde qu'une, supprimez l'autre d'abord.

### Garder le TAG ou en changer

Le TAG est l'étiquette que le PC envoie avec ses inventaires : c'est lui qui dit à GLPI dans quelle entité les ranger.
Sous la cible, l'aperçu propose deux choix (1.0.5) :

| Choix | Ce qui se passe | Quand le prendre |
|---|---|---|
| **Garder le TAG « … »** (d'office) | Le TAG passe de l'ancienne entité à la cible. Rien ne change sur le PC. | Toutes les sondes de l'entité partent, et la cible n'a pas de TAG à elle. |
| **Changer de TAG** | La cible n'a pas de TAG : elle prend celui que vous tapez (un nom est proposé), et le PC aussi. TAG modifié ? **Voir ce qui sera fait** refait l'aperçu. | Une autre sonde reste dans l'ancienne entité, qui garde alors son TAG. |
| **Prendre le TAG de la cible « … »** (à la place du précédent) | La cible a déjà un TAG : elle le garde, et le PC le prend. | La cible a déjà son TAG. |

![Le choix du TAG dans l'aperçu : le garder ou en changer](../images/sonde_deplacer_tag.png)

Plusieurs sondes qui n'ont pas le même TAG : le premier choix s'appelle **Garder leurs TAG**. La sonde envoie déjà le
TAG de la cible : rien à choisir, rien ne s'affiche.

Le nouveau TAG part au passage suivant du script de sonde, **30 minutes au plus**. Le suivi le dit : « Nouveau TAG
« … » : envoyé au prochain passage », puis « reçu le … ». Entre-temps, ce que cette sonde envoie est déjà rangé dans la
cible.

Le second choix est gris, avec la raison dessous, quand le PC n'a pas de script de sonde ou que ce script est muet depuis
plus de 24 heures (personne ne lui porterait le nouveau TAG), ou quand la règle d'affectation par TAG est absente ou
désactivée.

### Suivre le déplacement

Le suivi s'affiche dès le lancement. Plus tard, il se rouvre dans la partie **Déplacement** de la page de la sonde :
« Dernier déplacement : vers … », puis **Voir le suivi**. Il donne l'heure et le résultat de chaque
étape. Puis la carte **Ce qu'il reste à attendre** dit :
- le prochain contact de la sonde avec GLPI, avec son heure limite (« au plus tard le … ») ;
- où en est l'« Inventaire immédiat » : le script de sonde le passe à son prochain passage, trente minutes au plus.
  Sans script de sonde, la sonde prend ses relevés à son prochain contact avec GLPI ;
- les relevés préparés au déplacement, en attente du prochain contact de la sonde ;
- le raccordement et ses adresses (par exemple « Raccordement n° 17 : Trouvée, niveaux en attente : 12 »), avec
  **Ouvrir** et **Vérifier le raccordement**.

« Acceptée, aucun contact reçu » à côté de l'« Inventaire immédiat » : GLPI Agent est resté sur une tâche. Voir
[Les commandes à distance](sondes.md#commandes-à-distance).

Après le passage de la sonde, **Vérifier le raccordement** met ses adresses à jour. GLPI le fait seul pendant les
24 heures qui suivent le déplacement.

![Le suivi d'un déplacement terminé : six étapes « Fait », puis Ce qu'il reste à attendre](../images/sonde_deplacer_suivi.png)

### Si une étape échoue

Tout s'arrête là, et rien n'est fait après. Un triangle orange apparaît à côté de **Déplacement**, dans le menu de la
page de la sonde : ouvrez cette partie. Le suivi dit où : « Arrêté à l'étape 2 », avec la raison. L'onglet
*Déploiement Agent* de l'entité propose aussi **Reprendre le déplacement**.

![Un déplacement arrêté à l'étape 2 : la raison, Reprendre à l'étape 2 et Oublier](../images/sonde_deplacer_arrete.png)

- Levez la cause, puis **Reprendre à l'étape 2**. Les étapes faites ne sont pas refaites. Avec plusieurs sondes, les
  suivantes repartent aussi.
- **Oublier** efface le suivi sans rien défaire, pour repartir d'un nouvel aperçu. S'il ne manquait que la dernière
  étape, ouvrez ensuite le raccordement et cliquez **Vérifier le raccordement**.
- Si la situation a changé depuis l'aperçu, rien ne part : « La situation a changé depuis l'aperçu : relisez-le, puis
  relancez ».

**Ce que le déplacement ne fait pas :**
- il ne déplace aucune imprimante, aucun contrat, aucun lieu ;
- il ne copie pas les rythmes de relevé (ce sont des réglages d'entité : l'aperçu les compare) ;
- il refuse une plage ou une tâche partagée avec un agent que vous ne déplacez pas en même temps, ou une plage en
  double dans la cible ;
- il attend qu'un nouveau TAG déjà en route soit arrivé sur le PC ([Changer le TAG d'une
  entité](#changer-le-tag-dune-entité)), sinon la sonde reviendrait dans l'entité de départ. Pour ne pas attendre :
  changez de TAG dans l'aperçu ;
- il bloque sur ce qui a été saisi à la main sur le PC (contrats, documents, certificats, logiciels ou licences,
  appareils branchés, tickets venus d'ailleurs) et dit quoi faire ;
- il ne remet pas les logiciels du PC. Le transfert retire les liens posés par l'inventaire (logiciels, appareils
  branchés) ; l'inventaire suivant remet ce qu'il remonte encore, sauf les logiciels : un PC sonde ne les remonte
  plus. Les logiciels et les appareils eux-mêmes restent où ils sont. Un écran inventorié avec le PC reste donc dans
  l'ancienne entité : transférez-le à la main, sinon GLPI refait son lien à chaque inventaire. Aucun effet sur les
  relevés.

**Le PC a été transféré à la main** (transfert natif de GLPI : action « Ajouter à la liste de transfert » dans
*Parc → Ordinateurs*, puis *Administration → Règles → Transférer*) ? Le message orange « Le PC … porte une sonde Print
Gestion » donne le lien **Terminer le déplacement de la sonde** : le reste suit.

**La sonde relève déjà des imprimantes là où elle est ?** Si elles étaient dans GLPI avant elle et qu'elle devait les
perdre en venant, ni le bandeau, ni la carte de l'entité, ni la fiche de l'imprimante ne proposent de la déplacer. La
carte de l'entité dit de la garder là-bas et propose **Relever quand même…**.

**Revenir en arrière est refusé.** Quand la sonde perdrait autant d'imprimantes qu'elle en gagnerait, ou plus, le
déplacement est bloqué, même demandé à la main : une sonde bien placée n'est pas renvoyée là d'où elle vient. Si ces
imprimantes doivent vraiment changer d'entité, transférez-les d'abord (action native de GLPI), puis revenez.

**Droits :** *Collecte SNMP / Déploiement Agent* en modification ; dans GLPI, Entités, Ordinateurs et Agents en
modification, **Transférer** en lecture (onglet Administration du profil ; l'aperçu l'appelle « Transfert ») ; dans
GLPI Inventory, Plages IP et Tâches en modification. Les deux entités doivent être dans votre entité active ; si
elles sont dans votre profil, le bouton **Passer en structure complète** suffit. Voir [Droits par profil](droits.md).

## L'entité que la sonde a quittée

Quand la dernière sonde d'une entité part avec son TAG, l'entité n'en a plus. Son onglet *Déploiement Agent* le dit
(1.0.5) : « La sonde de cette entité a été déplacée vers « … » le … ». Il n'y a plus rien à télécharger ni à partager
ici : une sonde installée de là irait au mauvais endroit.

![L'onglet Déploiement Agent d'une entité dont la sonde a été déplacée](../images/entite_sonde_deplacee.png)

- **Aller sur …** ouvre l'onglet de la nouvelle entité. C'est le cas normal : on installe de là-bas.
- **Réutiliser cette entité…** : pour un autre client ou une autre sonde. Vous lui donnez un **nouveau** TAG, jamais
  celui qui est parti ; tout redevient normal aussitôt.
- Un fichier ou un lien fait ici avant le déplacement est refusé à l'ouverture : « Ce fichier n'est plus à jour. »

## Changer le TAG d'une entité

Vous renommez le TAG d'un client (fiche de l'entité, *Informations avancées*) ? Depuis la 1.0.5, ses sondes prennent
le nouveau toutes seules.

1. Chaque sonde le reçoit au passage suivant de son script, **30 minutes au plus**. Le script l'écrit dans la
   configuration de GLPI Agent, puis relance l'agent quand il ne travaille pas.
2. D'ici là, ce qui arrive avec l'ancien TAG est rangé **au bon endroit** quand même.
3. L'onglet *Déploiement Agent* dit où en est le changement : le compte dans la carte **1. Rattachement des
   équipements**, et l'état de chaque sonde sous son nom, dans le tableau **Sondes de ce client**. La page de la sonde
   le dit aussi.

![L'onglet Déploiement Agent après un changement de TAG : reçu par 1 sonde sur 2](../images/entite_tag_change.png)

| Ce qui s'affiche | Ce que ça veut dire |
|---|---|
| **Nouveau TAG : reçu par 1 sonde sur 2** | Une sonde l'a pris, l'autre pas encore. |
| **Nouveau TAG envoyé au prochain passage (30 minutes au plus)** | Le script de ce PC ne l'a pas encore demandé. |
| **Nouveau TAG envoyé, attendu au prochain contact de GLPI Agent** | Le PC l'a reçu ; l'agent le prend dès qu'il est au repos. |
| **Nouveau TAG reçu le …** | C'est fait. |
| **Pas de script de sonde : relancez le fichier d'installation sur ce PC** | Personne ne lui porte le nouveau TAG. Téléchargez un nouveau fichier et lancez-le sur ce PC. |
| **Ancien TAG non remplaçable à distance : relancez le fichier d'installation sur ce PC** | L'ancien TAG contient un caractère que le script refuse (un espace, un accent). Même geste. |
| **Aucun TAG sur ce PC : pour poser « … », relancez-y le fichier d'installation de cette entité** | Le PC n'envoie aucun TAG. GLPI le range quand même au bon endroit. |
| **Nouveau TAG pas encore pris par ce PC** | L'écriture ou la relance a échoué : la raison est en bulle, le script réessaie à chaque passage. |

**Avant de réutiliser l'ancien TAG pour un autre client**, attendez que toutes les sondes aient pris le nouveau. Sinon,
les imprimantes du premier client arriveraient chez le second. Print Gestion le refuse : « TAG « … » encore utilisé par
1 PC de « … », jusqu'à son prochain passage. » Dans la fiche native de l'entité, GLPI enregistre quand même, avec cet
avertissement : remettez alors un autre TAG.

- Il faut la règle d'affectation par TAG active (onglet *Déploiement Agent*, carte 1). Sans elle, rien n'est envoyé.
- Une sonde dont le script n'est pas à jour le met d'abord à jour : comptez un ou deux passages de plus.
- Les fichiers et les liens faits avec l'ancien TAG sont **à refaire**.
- Vider le TAG d'une entité n'envoie rien aux sondes : ce n'est pas un changement de nom.

## Relever quand même (sans rien déplacer)

Quand la sonde ne peut pas être déplacée (elle sert aussi l'autre entité, ou les droits manquent), ses imprimantes
peuvent être relevées **dans leur entité actuelle**.

1. **Relever ces N imprimantes dans leur entité actuelle** (bandeau du raccordement) ou **Relever quand même…**
   (carte *Sonde responsable*).
2. La page propose d'abord « Mieux : déplacer la sonde vers … » quand c'est possible.
3. Cochez les imprimantes, puis **Relever les imprimantes cochées**. **Inventaire immédiat** fait partir le relevé
   sans attendre.

![Relever quand même : 10 imprimantes cochées, et les 2 écartées avec leur raison](../images/relever_quand_meme.png)

- Les imprimantes deviennent des cibles directes de la tâche d'inventaire réseau de la sonde. Rien n'est déplacé :
  niveaux, compteurs et alertes vont sur leur fiche, dans leur entité, avec leur contrat.
- **Écartées d'office**, avec la raison : à la corbeille ; numéro de série vide, générique ou porté par une autre
  fiche (corbeille comprise) ; sans identifiant SNMP ; déjà relevée par une autre sonde ; rangée dans une entité qui
  transfère d'office les équipements inventoriés ; tâche de la sonde absente ou désactivée.
- La fiche de l'imprimante le dit : « Relevée hors de son entité par la sonde « … » », avec le bouton **Gérer**,
  qui ramène à cette page.
- **Retirer**, sur cette page, rend l'imprimante à la règle normale. Un déplacement de sonde retire de lui-même les
  cibles devenues inutiles.
- **Droits :** *Collecte SNMP / Déploiement Agent* et Imprimantes en modification.

![La carte Sonde responsable (Print Gestion) d'une imprimante relevée hors de son entité](../images/imprimante_relevee_hors_entite.png)

## Et « Ramener ici » ?

**Ramener ici** (raccordement, étape 4) déplace la **fiche de l'imprimante** dans l'entité du raccordement, par le
transfert natif de GLPI. Il sert pour une fiche **arrivée avec le raccordement** au mauvais endroit (règle
d'affectation, TAG). Une fiche à la corbeille de l'entité a son propre bouton, **Restaurer**. Quand le geste serait une
erreur, le plugin le bloque : pas de bouton, et la demande est refusée si elle part quand même (page restée ouverte).
« Ramener ici » est bloqué :
- quand une autre fiche, hors corbeille, porte le même numéro de série : ce serait un doublon (« Restaurer » aussi est
  bloqué) ;
- pour une fiche rangée dans une entité sœur : « la fiche y est sans doute à sa place. C'est la collecte qui doit
  la rejoindre » ;
- pour une fiche qui existait avant le raccordement dans une entité mère, fille ou sans lien ;
- quand son contrat ou son lieu est rangé dans son entité actuelle (le transfert l'emporterait ou le recopierait),
  ou quand des cartouches sont enregistrées sur l'imprimante.

La bulle dit pourquoi. Pour une sonde installée depuis la mauvaise entité, **ne ramenez pas les imprimantes** : elles
quitteraient leur contrat, et le plugin le refuse. Déplacez la sonde. Le cas pratique complet est dans le
[dépannage](depannage.md#cas-pratique--sonde-installée-depuis-la-mauvaise-entité).
