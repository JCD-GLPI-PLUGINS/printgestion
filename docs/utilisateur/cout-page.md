---
title: Le coût à la page
parent: Guide utilisateur
nav_order: 9
---

# Le coût à la page et l'export Excel

Le plugin calcule ce que chaque imprimante a coûté sur une période : **pages imprimées × tarif à la page** du contrat.
Ce sont les impressions et les copies, en noir et en couleur ; les scans ne sont jamais comptés. S'y ajoutent, s'il y en a,
les [forfaits mensuels](#les-forfaits-mensuels).

## Pour une imprimante

Fiche de l'imprimante → onglet **Coût à la page**. Choisissez la période, puis **Rechercher**.

![L'onglet Coût à la page d'une imprimante](../images/cout_onglet_imprimante.png)

En tête, **Tarif de cette imprimante** : le tarif appliqué aujourd'hui, et d'où il vient.

- **Le tarif du contrat s'applique d'office.** Il se saisit une seule fois, sur le
  [contrat](contrats.md#les-tarifs-à-la-page-dun-contrat) : rien à remplir ici.
- **Plusieurs contrats en cours** : le plugin en prend un tout seul, et vous pouvez en
  [choisir un autre](#plusieurs-contrats-en-cours).
- **Pages comptées à 0 €** : la ligne dit pourquoi ; s'il y a un contrat, un bouton l'ouvre.

| Ce qui s'affiche | Que faire |
|---|---|
| **aucun contrat en cours**, « … » (terminé le …) | Le contrat est fini : ses tarifs ne s'appliquent plus. S'il court toujours, prolongez sa durée ou choisissez la reconduction tacite dans sa fiche. Les autres raisons sont [ici](contrats.md#les-tarifs-à-la-page-dun-contrat). |
| **le contrat n'a pas de tarif en vigueur** | **Saisir le tarif du contrat**. |
| couleur (ou N&B) **0 € (pas de tarif au contrat)** | Le contrat n'a de tarif que pour l'autre type : ajoutez celui qui manque. |
| **aucun contrat lié** | Reliez l'imprimante à un contrat, ou donnez-lui son propre tarif. |

![Contrat terminé : l'onglet dit pourquoi les pages sont à 0 €](../images/cout_contrat_termine.png)

Dessous, **Coût à la page** montre exactement ce que l'écran Facturation compte pour elle : le contrat utilisé, ses
tarifs, les compteurs **au début et à la fin** de la période (avec le nombre de pages imprimées entre les deux), la date
du **dernier relevé**, ce qui est **à vérifier** et le **coût**. Une imprimante qui a changé de client, de contrat ou de
tarif pendant la période a une ligne par partie (« Partie de la période : du … au … »), chacune avec son contrat et son
coût. Rien de compté : « Rien à facturer sur la période pour cette imprimante. »

### Donner un autre tarif à une imprimante

1. **Définir un tarif pour cette imprimante** : une petite fenêtre s'ouvre.
2. Saisissez le tarif **N&B**, le tarif **couleur**, ou les deux. Un champ vide garde celui du contrat, rappelé dessous.
3. **À partir du** : le 1er du mois en cours, d'office. Les jours d'avant gardent leur tarif ; une date passée
   recalcule les périodes depuis cette date.
4. **Enregistrer**.

![La fenêtre du tarif propre à une imprimante](../images/cout_autre_tarif.png)

La ligne dit alors « Tarif propre à l'imprimante ». **Modifier** le change, **Revenir au tarif du contrat** l'enlève à
partir de la date choisie. **Historique du tarif** (replié) liste toutes ses versions, avec leurs dates. Une date plus
ancienne que celle du tarif en cours corrige celui-ci au lieu d'en ajouter un. Sur un tarif en cours, la date seule ne
change rien : « Tarif inchangé ».

**Un changement prévu pour plus tard** s'annonce sur sa propre ligne (« À partir du … »).

- **L'avancer ou le repousser** : même bouton, mêmes montants, autre date.
- **L'annuler** : enregistrez le tarif d'aujourd'hui à une date antérieure. Un enregistrement remplace tout ce qui était
  prévu après sa date ; la fenêtre le rappelle.

![Une imprimante avec son propre tarif, son forfait et son historique](../images/tarif_imprimante_date.png)

Il faut le droit *Contrats → Mettre à jour*, et pouvoir modifier l'imprimante. Sans lui, la carte se lit seulement.

### Plusieurs contrats en cours

Une imprimante peut être liée à plusieurs contrats. Sans rien faire, le plugin prend un contrat **en cours** qui a **un
tarif**, le plus récent, à partir du jour où l'imprimante y est liée. La ligne le dit : « choix automatique parmi 3
contrats en cours ».

Pour en prendre un autre : **Changer de contrat**.

![La fenêtre Changer de contrat](../images/cout_changer_contrat.png)

- Seuls les contrats en cours sont proposés. Un contrat **sans tarif** est affiché, mais ne peut pas être choisi.
- **À partir du** : le 1er du mois en cours, d'office. Les mois d'avant gardent leur contrat. Une date passée
  recalcule les périodes depuis cette date. Le contrat choisi ne s'applique plus : la fenêtre propose la date du jour.
- **Automatique** annule votre choix.
- Le contrat choisi se termine, perd son tarif ou n'est plus lié : le choix automatique reprend, et la ligne le dit.

Le choix vaut partout : cet onglet, la Facturation, l'export Excel et les envois programmés. Un
[tarif défini sur l'imprimante](#donner-un-autre-tarif-à-une-imprimante) passe toujours avant.

![Un contrat choisi parmi plusieurs](../images/cout_contrat_choisi.png)

### Les forfaits mensuels

Un forfait s'ajoute au coût des pages, sans changer le tarif à la page. Il se met à **un seul** endroit :

- **sur le contrat**, le cas habituel : compté une fois pour tout le contrat, quel que soit le nombre d'imprimantes. Voir
  [les forfaits mensuels d'un contrat](contrats.md#les-forfaits-mensuels-dun-contrat). L'onglet de l'imprimante le
  rappelle, avec un bouton qui ouvre le contrat ;
- **sur l'imprimante**, pour elle seule : ligne **Forfait mensuel de cette imprimante**, bouton **Ajouter un forfait**.
  Pour l'arrêter : **Modifier**, videz le champ, choisissez la date.

![L'onglet d'une imprimante dont le contrat a un forfait](../images/cout_forfait_contrat.png)

Jamais les deux : le second est refusé. Le contrat a un forfait à partir d'une date ? Celui de l'imprimante s'arrête de
lui-même la veille, et reprend après si celui du contrat a une fin. Une imprimante qui a déjà son forfait et que l'on relie ensuite à un contrat qui en
a un : seul celui du contrat est compté, et la Facturation le signale (« forfait de l'imprimante non compté »).

C'est un prix **par mois**, compté au **prorata des jours** de la période où un contrat est en cours sur l'imprimante :
un mois entier compte 1, un mois entamé compte ses jours sur les jours du mois.

| Période | Prix compté pour 15 €/mois |
|---|---|
| Un mois entier (le mois précédent) | 15 € × 1 = 15 € |
| Un trimestre entier | 15 € × 3 = 45 € |
| Le mois en cours, le 15 juin | 15 € × 0,5 = 7,50 € (15 jours sur 30) |
| Période libre du 15/01 au 14/02 | 15 € × 1,0484 = 15,73 € (17 jours sur 31, puis 14 sur 28) |
| Juin, contrat commencé le 16 juin | 15 € × 0,5 = 7,50 € (15 jours en contrat sur 30) |

Un forfait saisi sur l'imprimante a sa ligne dans l'onglet, **Forfait de l'imprimante** (« 15,00 €/mois × 0,5 mois =
7,50 € »), et le **coût total** la comprend. Votre administrateur peut revenir au calcul d'avant, où chaque mois entamé compte pour un mois entier — une
seule fois, même quand la période est coupée en parties.

## Pour tout le parc : l'écran Facturation

**Print Gestion → Coût à la page → Facturation.**

![L'écran Facturation : des imprimantes, et les deux forfaits de leur contrat](../images/facturation.png)

1. **Période** : mois en cours, mois précédent, un **trimestre** (T1 = janvier à mars, T2 = avril à juin,
   T3 = juillet à septembre, T4 = octobre à décembre), ou **période libre** (vous choisissez les dates).

   ![Les périodes proposées](../images/facturation_periodes.png)

2. **Client** : *Tous*, ou un client précis — ses sous-entités comprises (sites, services).
3. **Vue** : *Par imprimante* (une ligne par imprimante) ou *Par client* (une ligne par client, imprimantes
   additionnées).
4. Cliquez sur la **loupe** jaune.

Trois interrupteurs affinent la liste. Par défaut, ne sont gardées que les imprimantes **liées à un contrat**,
**avec un compteur de pages** et **qui ont imprimé** sur la période. Une imprimante **à vérifier** reste dans la
liste même sans page imprimée (aucun relevé, relevé écarté) : c'est justement celle qu'il faut regarder.

En haut, le résumé : nombre d'imprimantes, de clients, de pages et le **coût total**. Une vignette orange **À
vérifier** apparaît dès qu'une ligne l'est ; un clic dessus ne garde que ces lignes.

Chaque **forfait d'un contrat** a sa propre ligne, sans imprimante : la colonne *Contrat* donne son nom. Une colonne
**Forfait** apparaît (montant de la période), et le coût total le comprend. Il reste dans la liste même si rien n'a été
imprimé : il est dû. Une imprimante qui a son propre forfait le porte sur sa ligne.

Deux colonnes aident à contrôler : **Dernier relevé** (date du dernier compteur connu) et **À vérifier** (ce qui
cloche, en clair). Chaque ligne est arrondie au centime ; les totaux additionnent ces lignes arrondies.

![L'écran Facturation : vignette À vérifier, colonnes Dernier relevé et À vérifier, imprimante en deux parties](../images/facturation_a_verifier.png)

### Commenter une imprimante

« Compteur vérifié avec le client », « facture à envoyer au siège » : dans la vue **Par imprimante**, clic droit sur la
ligne → **Commentaires…**, écrivez, puis **Ajouter le commentaire**. Le crayon modifie un commentaire, la corbeille le
supprime. Pour plusieurs imprimantes, cochez-les, puis **Actions**.

Ce sont les notes de GLPI, celles de l'onglet **Notes** de l'imprimante : les mêmes que dans les
[Alertes toner](alertes-toner.md#commenter-une-imprimante). Elles ne préviennent personne.

Dès qu'une imprimante de la liste a un commentaire, la colonne **Commentaire** apparaît : la date, l'auteur et le début
du dernier, le reste dans la bulle ; un clic dessus ouvre la fenêtre. Elle reste à l'écran : ni l'export Excel, ni les
envois programmés ne la reprennent.

### Voir l'historique des cartouches

Un volume surprend ? Dans la vue **Par imprimante**, clic droit sur la ligne → **Historique des cartouches…** : les niveaux
dans le temps et les cartouches changées, sans quitter la page. C'est la même fenêtre que dans les
[Alertes toner](alertes-toner.md#voir-lhistorique-des-cartouches).

### Les lignes à vérifier

Le plugin ne retire jamais rien d'une facture tout seul, et n'invente aucun compteur : quand un relevé paraît faux, il
compte ce qui est sûr et vous le dit.

| Ce qui s'affiche | Ce que ça veut dire | Pages comptées |
|---|---|---|
| **relevé sans couleur écarté** | Imprimante couleur : un relevé n'avait qu'un total (saisie partielle, inventaire incomplet). | Le relevé complet le plus proche sert à sa place. Si c'est le dernier du mois, ses pages passent au mois suivant. |
| **compteur remis à zéro** | Le compteur est retombé et ne revient pas à son niveau d'avant (carte remplacée, même d'occasion, remise à zéro). | Les pages d'avant et d'après la chute, additionnées. |
| **relevé incohérent écarté** | Un ou deux relevés d'affilée trop hauts ou trop bas, que les relevés voisins démentent (faute de frappe). Le dernier relevé de la période est jugé avec ceux du mois suivant. Au-delà de deux relevés, c'est une vraie chute : « compteur remis à zéro ». | Sans eux. |
| **compteur en baisse** | Petite baisse jamais rattrapée. Une baisse de 100 pages ou de 2 % au plus n'est que du bruit, jamais signalée. | 0 pour la baisse. |
| **compteur en baisse avant la période** | Le relevé de départ (le dernier avant la période) est plus bas que celui qui le précède : remise à zéro ou relevé faux juste avant la période. Une remise à zéro plus ancienne n'est pas signalée. | Normalement. |
| **couleur supérieure au total** | Le compteur couleur dépasse le total. | N&B à 0. |
| **saut anormal** | Bien plus de pages que d'habitude (5 fois le rythme des 90 jours d'avant, mesuré depuis la dernière remise à zéro s'il y en a eu une, et au moins 1 000 pages). | Toutes : à vérifier avant d'envoyer. |
| **dernier relevé à confirmer** | Le saut anormal tient dans le dernier relevé de la période, et aucun relevé ne le suit encore : rien ne le confirme ni ne le dément. | Toutes : à vérifier ; une nouvelle recherche, une fois le relevé suivant arrivé, tranche. |
| **contrat sans tarif** | Le contrat de ces jours-là n'a aucun tarif (un renouvellement saisi sans ses tarifs, par exemple). | Pages à 0 € : saisissez les tarifs du contrat. |
| **contrat d'une autre entité** | Aucun contrat de l'imprimante n'est visible depuis le client de ces jours-là (imprimante transférée avec son contrat ?). | Aux tarifs du contrat lié : à vérifier. |
| **aucun relevé sur la période** | Ni sonde, ni relevé manuel, ni réponse du client. | 0. Un relevé manuel, puis une nouvelle recherche, corrige. |
| **relevé manuel à vérifier** / **relevé client à vérifier** | Un relevé saisi à la main ou par le client a été signalé douteux à la saisie. | Normalement. |
| **imprimante à la corbeille** | Imprimante mise à la corbeille (ou « Ne plus remonter ») mais relevée pendant la période. | Normalement : ses pages sont dues. |
| **retirée du contrat** | Imprimante retirée de son contrat, sans autre contrat ces jours-là. | Celles d'avant le retrait, au tarif de ce contrat. |
| **changement de client** / **changement de contrat** / **changement de tarif** | Pour information : la période est coupée (voir ci-dessous). | Chaque partie à part. |

### Une imprimante qui change de client, de contrat ou de tarif

- **Changement de client** (transfert d'entité en cours de période) : chaque client reçoit les pages de ses jours,
  d'après l'historique de l'imprimante. L'ancien client voit encore sa partie, même si l'imprimante est partie.
- **Changement de contrat** : le contrat se choisit partie par partie, parmi ceux de l'imprimante que voit le client
  de ces jours-là (son entité, ou une entité parente pour un contrat récursif). La période se coupe au début et à la
  fin d'un contrat, et à la date d'un [contrat choisi](#plusieurs-contrats-en-cours) : une imprimante passée d'un
  contrat à l'autre, ou un contrat renouvelé en cours de mois, est facturée à chaque contrat pour ses jours, à son
  prix. Une période recalculée plus tard garde ses contrats, sauf si vous en choisissez un à une date passée.
- **Imprimante retirée de son contrat**, ou transférée à un autre client : ses pages d'avant le retrait restent comptées à ce
  contrat. Vous pouvez donc la retirer avant le départ du rapport du mois. Un relevé fait le jour du retrait est compté aussi.
- **Imprimante passée dans un contrat déjà en cours**, ou ajoutée à un second contrat : ce contrat compte à partir du jour où
  vous l'avez liée, l'autre garde les jours d'avant. Un contrat qui vient de commencer compte depuis son début. Lien saisi en
  retard ? [Choisissez ce contrat](#plusieurs-contrats-en-cours) à la bonne date.
- **Changement de tarif** (contrat ou tarif propre) : une ligne par tarif, chacune à son tarif.
- Deux parties voisines qui ont le même client, le même contrat et les mêmes tarifs ne font qu'une ligne : une ligne
  de plus seulement quand quelque chose change vraiment.
- Chaque partie a sa ligne, au nom de l'imprimante, marquée « changement de client » (ou « de contrat », « de
  tarif ») : sa bulle dit les jours qu'elle couvre (« cette ligne couvre du … au … »), comme la colonne « À vérifier »
  des exports. En vue par client, elle compte chez son client.

## Exporter en Excel

Bouton vert **Exporter Excel**, en haut à droite. Le fichier reprend exactement ce qui est affiché :

- **par imprimante** : un bloc par client, avec le nom du client et la **période** sur la première ligne, ses
  imprimantes, puis le **total du client**. Une ligne vide sépare les clients, et une ligne **TOTAL DES CLIENTS**
  termine le fichier dès qu'il y a au moins deux clients. Colonnes **Dernier relevé** (une vraie date) et **À
  vérifier** (en orange quand il y a quelque chose) ;
- **par client** : une ligne par client, avec la période, et une dernière colonne **À vérifier** (imprimante : ce qui
  cloche ; les 20 premières imprimantes à vérifier sont nommées, les autres comptées : « … et 12 autres »).

Les forfaits d'un contrat suivent les imprimantes du client, **une ligne chacun** : « Forfait Maintenance : 110,00 €/mois ×
1 mois », avec le montant dans *Coût total*. Le forfait d'une imprimante a sa ligne juste sous elle. Tous comptent dans
le total du client. En vue par client, une colonne **Forfaits (€)** s'ajoute, seulement si un client en a un.

Les coûts et les totaux sont des formules Excel : si vous corrigez une valeur dans le fichier, les totaux suivent. Ce
sont des SOUS.TOTAL : la ligne **TOTAL DES CLIENTS** additionne les imprimantes une fois, sans recompter les totaux des
clients, même avec des centaines de clients. Les textes restent tels quels (un numéro de série qui commence par des
zéros, par exemple).

### Exporter seulement quelques lignes

Cochez les lignes voulues, puis **Actions → Exporter en Excel → Exporter** (ou clic droit sur une ligne →
*Exporter en Excel*). Le fichier a la même présentation que le bouton vert, avec seulement les lignes cochées (ou les
clients cochés en vue par client) : une imprimante coupée en parties n'emporte que la partie cochée, pas les autres.
Le téléchargement part dès le retour sur la Facturation ; son nom se termine par `_selection`.

![Actions → Exporter en Excel](../images/facturation_export_selection.png)

## Recevoir les compteurs d'un client tout seul : les envois programmés

Plus besoin d'ouvrir GLPI chaque mois pour sortir les compteurs d'un client : onglet **Envois programmés**, à côté de
Facturation. C'est un tableau GLPI comme les autres (recherche, tri, colonnes).

1. Bouton **+ Ajouter**, en haut de l'écran : choisissez le client, ses imprimantes s'affichent.
2. Réglez la **cadence** (tous les mois, tous les 2, 3, 6 mois, tous les ans) et la date du **prochain envoi**. L'écran
   affiche la période que cet envoi couvrira : toujours les mois entiers qui précèdent le mois de l'envoi. Le 1er
   décembre tous les mois envoie novembre ; le 1er janvier tous les 3 mois envoie le quatrième trimestre.
3. Choisissez les **destinataires** : le commercial du client, et qui d'autre doit recevoir le fichier. Le champ
   fonctionne comme le demandeur d'un ticket : tapez le nom d'un utilisateur de GLPI, ou directement une adresse de
   messagerie, autant de fois que nécessaire.
4. Les **imprimantes** du client sous contrat sont toutes cochées. Décochez celles qui ne doivent pas figurer. Une
   imprimante ajoutée plus tard au client entre d'elle-même dans le rapport.
   Les forfaits de leurs contrats y sont aussi, chacun en entier ; décocher toutes les imprimantes d'un contrat retire ses
   forfaits. Contrat qui n'a plus d'imprimante : son forfait suit la case de la dernière. Deux envois pour le même client peuvent
   compter le même forfait : l'écran prévient à l'enregistrement.
5. **Enregistrer**.

À la date prévue, chaque destinataire reçoit un mail avec le fichier Excel : le même que le bouton vert *Exporter
Excel* pour ce client, plus une feuille **Compteurs** (relevés de début et de fin de période, numéro de série, dernier
relevé, à vérifier). Le mail liste chaque imprimante, avec ses dates si elle est coupée en parties, et « — à
vérifier » quand c'est le cas.

Un clic sur le client ouvre la fiche de l'envoi :

![La fiche d'un envoi programmé](../images/envoi_programme.png)

| Bouton | Ce qu'il fait |
|---|---|
| **Enregistrer** | Changer la cadence, la date, les destinataires, les imprimantes, ou mettre l'envoi en pause (interrupteur *Actif*). |
| **Envoyer maintenant** | Envoie tout de suite le rapport de la dernière période entière (sa bulle donne les dates). La date du prochain envoi ne change pas. Envoi en retard : les périodes manquées partent, et la date avance. Fiche modifiée : enregistrez d'abord, sinon rien ne part. |
| **Supprimer** | Retire l'envoi programmé. |

Pour plusieurs envois à la fois, cochez-les dans le tableau puis bouton **Actions** : **Modifier** change d'un coup
l'état (*Actif* oui ou non), la cadence ou la date du prochain envoi ; **Envoyer maintenant** et **Supprimer
définitivement** s'y trouvent aussi. Avant d'envoyer, la fenêtre nomme les clients en retard et les autres. Les colonnes
**Dernier envoi** et **Résultat du dernier envoi** disent ce qui s'est passé. Un envoi qui n'a pas pu partir garde sa
date et repart le lendemain. Si les envois ont été arrêtés plusieurs mois, chaque période manquée part ensuite, la
plus ancienne d'abord (12 au plus par jour) : il ne manque jamais un mois.

![Actions → Envoyer maintenant, sur deux envois](../images/envois_maintenant.png)

**Une adresse est refusée par le serveur de messagerie ?** Les autres destinataires reçoivent le rapport, une seule fois, et
la date avance. Le résultat dit « pas parti pour… », avec la période : corrigez l'adresse, puis envoyez-lui le fichier
(Facturation → **Exporter Excel**). **Envoyer maintenant** le renverrait à tout le monde.

**« Cet envoi a changé depuis l'affichage de la page »** : il vient de partir tout seul, ou un collègue l'a modifié. Votre clic
n'a rien envoyé de plus, et le message donne le dernier résultat. Pour envoyer quand même, rouvrez la fiche et recommencez.

**Envoi mis en pause puis réactivé** : les périodes passées pendant la pause partent aussi. Pour les sauter, changez la
date du prochain envoi avant de le réactiver.

**Il vous faut :** le droit *Coût à la page → Créer* (celui de l'export Excel) pour créer et modifier ; *Lecture* suffit
pour voir la liste. Un client dont vous ne voyez pas toutes les sous-entités ne peut pas recevoir d'envoi programmé
de votre part : l'envoi compterait des imprimantes hors de votre périmètre (le message le dit).

> **Ce qui se passe en coulisses**
> Les compteurs viennent des relevés quotidiens des sondes (ou de vos [relevés manuels](releve-manuel.md)). Le plugin
> prend le dernier compteur connu avant la période et le dernier de la période : la différence donne les pages
> imprimées, en noir et en couleur, après les contrôles décrits plus haut. Il multiplie par les tarifs en vigueur ces
> jours-là — ceux du contrat de ces jours-là, sauf si l'imprimante a son propre tarif —, puis ajoute les forfaits
> (prix mensuel au prorata des jours).

> **Une imprimante manque ?**
> Elle n'a peut-être pas de contrat en cours, pas de compteur, ou n'a rien imprimé sur la période : décochez
> l'interrupteur correspondant pour la voir. Une imprimante hors contrat apparaît sans tarif.
