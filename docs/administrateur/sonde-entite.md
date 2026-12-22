---
title: Une sonde et ses entités
parent: Guide administrateur
nav_order: 6
---

# Une sonde et ses entités

**Où :** la page de la sonde (Print Gestion → Collecte SNMP / Déploiement Agent → **Sondes** → clic sur son nom) ;
la carte **Sonde responsable (Print Gestion)** de la fiche d'une imprimante ; l'étape 4 d'un raccordement ; l'onglet
*Déploiement Agent* d'une entité, carte **Déplacer une sonde**.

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

- **Page de la sonde**, carte *Imprimantes collectées par cette sonde (0)* : la raison est écrite. Par exemple
  « 12 imprimantes vues dans ses plages sont dans … > CABINETDEMO SIEGE (entité sœur) : depuis une plage de
  … > CABINETDEMO, GLPI Inventory ne relève que cette entité et ses entités mères. » Les autres raisons : aucune
  plage IP, aucune tâche d'inventaire réseau active, imprimantes sans identifiant SNMP, aucune imprimante trouvée.

  ![Une sonde qui ne relève rien, et pourquoi](../images/sonde_raison_zero.png)

- **Fiche de l'imprimante**, carte *Sonde responsable* : « Vue par la sonde « … », pas relevée », avec la position
  de l'entité sous le nom de l'agent (ici « Trouvée par la découverte du raccordement n° 17 · entité sœur ») et deux
  boutons, **Déplacer la sonde…** puis **Relever quand même…**. Sans sonde, elle dit « Aucune sonde ne la relève. »
  et pourquoi (plage d'une entité sœur, pas d'identifiant SNMP, tâche désactivée…).

  ![La carte Sonde responsable (Print Gestion) d'une imprimante vue mais pas relevée](../images/imprimante_sonde_responsable.png)

- **Raccordement**, étape 4 : les imprimantes concernées sont **Dans une autre entité** (orange). Le bandeau dit
  d'où viennent ces fiches : là avant le raccordement, arrivées avec lui, ou à la corbeille. Il propose **Déplacer la
  sonde vers « … »** et **Relever ces N imprimantes dans leur entité actuelle**. N compte celles qui peuvent l'être :
  ici 10 sur 12, deux sont écartées (voir [Relever quand même](#relever-quand-même-sans-rien-déplacer)).

  ![Raccordement : imprimantes « Dans une autre entité » et le bandeau orange](../images/raccordement_autre_entite.png)

- **Onglet *Déploiement Agent* de l'entité des imprimantes**, carte *Déplacer une sonde* : « La sonde … (rangée dans
  « … ») a trouvé 12 imprimantes d'ici : elle ne les relèvera pas tant qu'elle n'est pas ici », bouton **La faire
  venir ici**.

  ![La carte Déplacer une sonde, dans l'onglet Déploiement Agent d'une entité](../images/entite_deplacer_une_sonde.png)

- **Sur le PC**, journal `sonde.log` : une ligne « Etat : … GLPI ne me confie aucune imprimante : … » avec les
  numéros d'entité (voir [Les sondes](sondes.md#le-journal-de-la-sonde)).

## Déplacer la sonde (le bon remède)

Le déplacement range la sonde, et tout ce qui va avec, dans l'entité de ses imprimantes. Les imprimantes, leurs
contrats et leurs lieux ne bougent pas.

1. Ouvrez le déplacement : **Déplacer vers une autre entité…** sur la page de la sonde, **La faire venir ici** sur
   la carte de l'entité, ou **Déplacer la sonde vers « … »** dans le bandeau du raccordement. La cible est proposée
   d'office quand toutes les imprimantes hors de portée sont dans une seule entité.
2. Cliquez **Voir ce qui sera fait**. L'aperçu donne la liste exacte, étape par étape, avec les noms et les
   nombres ; puis les blocages (avec le geste qui les lève), les droits manquants et les avertissements, dont les
   imprimantes relevées aujourd'hui qui ne le seront plus depuis la cible.
3. Rien de bloqué : **Déplacer vers « … »**. Les étapes s'enchaînent.

Ci-dessous, rien ne bloque : les six étapes sont « À faire », et une dernière ligne dit que les 12 imprimantes
« Dans une autre entité » seront à portée de la sonde une fois dans la cible.

![L'aperçu d'un déplacement de sonde : six étapes « À faire », puis le bouton Déplacer vers « … »](../images/sonde_deplacer_apercu.png)

| Étape | Ce qu'elle fait |
|---|---|
| 1. TAG de l'entité | Retire le TAG de l'ancienne entité et le pose sur la cible : les prochains inventaires du PC vont dans la cible. |
| 2. Ordinateur et agent | Transfert natif de GLPI, réglé pour ne rien supprimer (historique, composants, réseau, lieu, informations financières gardés), puis l'agent. Les logiciels du PC ne reviennent pas : un PC sonde ne les remonte plus (voir plus bas). |
| 3. Plages IP (GLPI Inventory) | Les plages de la sonde passent dans la cible. |
| 4. Tâches de collecte (GLPI Inventory) | Les tâches et leurs jobs passent dans la cible. La case « Restreindre la portée à l'entité de la tâche » des jobs n'est pas touchée. |
| 5. Données de la sonde dans Print Gestion | Raccordement, clé de sonde, erreurs, commandes, alertes, tickets automatiques, comptes rendus d'installation. |
| 6. Relance des relevés | Tâches d'inventaire relancées, raccordement revérifié, « Inventaire immédiat » demandé à la sonde. Rien n'est envoyé au PC par le réseau : il le prend à son passage. |

**Ensuite.** Le suivi (bouton **Suivi du dernier déplacement** sur la page de la sonde) donne l'heure et le
résultat de chaque étape. Puis la carte **Ce qu'il reste à attendre** dit :
- le prochain contact de la sonde avec GLPI, avec son heure limite (« au plus tard le … ») ;
- où en est l'« Inventaire immédiat » : le script de sonde le passe à son prochain passage, trente minutes au plus.
  Sans script de sonde, la sonde prend ses relevés à son prochain contact avec GLPI ;
- les relevés préparés au déplacement, en attente du prochain contact de la sonde ;
- le raccordement et ses adresses (ici « Raccordement n° 17 : Trouvée, niveaux en attente : 12 »), avec **Ouvrir**
  et **Vérifier le raccordement**.

Après le passage de la sonde, **Vérifier le raccordement** met ses adresses à jour. GLPI le fait seul pendant les
24 heures qui suivent le déplacement.

![Le suivi d'un déplacement terminé : six étapes « Fait », puis Ce qu'il reste à attendre](../images/sonde_deplacer_suivi.png)

**Si une étape échoue.** Tout s'arrête là. La page de la sonde affiche **Déplacement interrompu : reprendre**.
Levez la cause, puis **Reprendre à cette étape**. **Oublier ce déplacement** efface le suivi sans rien défaire ; s'il
ne manquait que la dernière étape, ouvrez ensuite le raccordement et cliquez **Vérifier le raccordement**. Si
la situation a changé depuis l'aperçu, rien ne part : « La situation a changé depuis l'aperçu : relisez-le, puis
relancez ».

**Ce que le déplacement ne fait pas :**
- il ne déplace aucune imprimante, aucun contrat, aucun lieu ;
- il ne copie pas les rythmes de relevé (ce sont des réglages d'entité : l'aperçu les compare) ;
- il refuse une plage ou une tâche partagée avec d'autres agents, ou une plage en double dans la cible ;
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
