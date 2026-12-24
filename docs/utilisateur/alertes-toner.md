---
title: Voir les toners qui baissent
parent: Guide utilisateur
nav_order: 1
---

# Voir les toners qui baissent

**Où :** Print Gestion → Gestion toner & expéditions → **Alertes toner**.

![L'écran Alertes toner](../images/alertes_toner.png)

## Ce que montre l'écran

**À l'ouverture, le tableau ne montre que ce qui est à vous : les toners critiques dont personne ne s'occupe
encore.** Ce qui est déjà parti chez les Achats, l'expédition ou le transporteur n'encombre pas la vue.

En haut, quatre compteurs. Un clic sur un compteur filtre le tableau.

| Compteur | Ce que cela veut dire |
|---|---|
| **Critiques (tous)** | Tous les toners critiques, pris en charge ou non : pour tout voir d'un coup. |
| **À traiter** | Toner critique, et personne ne s'en occupe : il faut envoyer une cartouche maintenant. **C'est la vue par défaut.** |
| **À surveiller** | Toner qui baisse, dont personne ne s'occupe encore : il sera critique dans les semaines qui viennent. |
| **Pris en charge** | Une cartouche est déjà en route, déjà demandée, vient d'être posée, ou un ticket est ouvert sur l'imprimante : rien à faire de votre côté. |

À gauche du tableau, un volet réunit les compteurs moins utiles au quotidien. Plié, il montre leurs icônes et leur
nombre (en gras s'il y a quelque chose ; survolez une icône pour voir son nom) ; le bouton **»** en bas le déplie,
**« Réduire** le replie. Le navigateur se souvient de votre choix.

![Le volet déplié, à gauche du tableau](../images/alertes_toner_plus.png)

| Compteur | Ce que cela veut dire |
|---|---|
| **Verrouillés** | Les toners dont l'alerte est coupée, jusqu'au remplacement de la cartouche ou jusqu'à la date choisie : voir [Une alerte qui n'a pas lieu d'être](#une-alerte-qui-na-pas-lieu-dêtre-). |
| **Sans référence** | Le plugin ne sait pas quelle cartouche commander pour ce toner : à signaler à l'administrateur. |
| **Niveaux figés suspects** | Un toner qui ne bouge plus depuis au moins 7 jours, alors que l'imprimante imprime : l'estimation est approximative. |
| **Sans relevé** | Imprimante qui ne donne plus de nouvelles : sans relevé, pas d'alerte possible. Une imprimante suivie à la main n'y entre qu'après 35 jours sans relevé. |

Dans le tableau, une ligne par toner en alerte. Les colonnes, de gauche à droite :

- **Imprimante**, puis **Entité** : le client. Seuls ses deux derniers niveaux s'affichent (*MAIRIEEXEMPLE › École du
  Centre*) ; le chemin complet est dans la bulle, et dans les exports.
- **Toner** : l'emplacement, en clair (*Toner noir*, *Toner cyan*…).
- **Niveau** : une barre à la couleur du toner, et le dernier pourcentage connu. Un clic dessus ouvre
  [l'historique des cartouches](#voir-lhistorique-des-cartouches). Certaines imprimantes ne chiffrent pas leur toner :
  elles disent seulement qu'il est bas ou vide. La barre est alors hachurée, avec **Presque vide** (le toner est
  *À surveiller*) ou **Vide** (*Critique*), sans jours restants : le plugin n'invente aucun chiffre. Ces toners se
  commandent comme les autres. Un petit flocon signale un niveau figé suspect : au moins 7 jours sans bouger, alors que
  l'imprimante imprime. Seulement pour un toner : un tambour, un développeur ou un kit garde le même niveau des semaines.
- **Tous les toners** : une petite jauge par toner de l'imprimante, **N**, **C**, **M**, **J** (noir, cyan, magenta,
  jaune). Celle de la ligne est entourée ; un point orange signale un toner *À surveiller* ou *Critique* ; un « ? »,
  un toner que l'imprimante ne chiffre pas. La bulle écrit tout en clair : « Noir 13 % (critique) · Cyan 60 % ·
  Magenta 45 % · Jaune 17 % (à surveiller) ».
- **Jours restants** : l'estimation du plugin, d'après ce que l'imprimante consomme d'habitude. **« — »** : pas
  d'estimation, et la bulle dit pourquoi. Soit la consommation est [en cours de mesure](#les-premières-semaines-dune-imprimante),
  soit l'imprimante ne donne pas de pourcentage. Une horloge à côté du chiffre : l'imprimante ne donne plus de relevé, et
  l'estimation suit le dernier rythme connu.
- **Changé le** : le jour du dernier changement de cartouche vu pour ce toner. « — » : aucun changement vu depuis que
  l'imprimante est suivie. Un changement vu par la sonde y apparaît après le passage de la nuit.
- **Cartouche** : la cartouche qui sera commandée, avec sa référence. Une icône violette : la référence n'est pas
  trouvée, et la bulle dit pourquoi.
- **Statut** : *Critique* (rouge) ou *À surveiller* (orange). Quand les jours restants sont fiables, ce sont eux qui
  décident : un toner à 15 % qui tient encore un mois est *À surveiller*, un toner à 22 % qui finit dans la semaine est
  *Critique*. À 5 % ou moins, il est toujours *Critique*. Tant que les jours restants ne sont pas fiables, le pourcentage
  (15 %) décide.
- **Pris en charge** : qui s'en occupe déjà, une couleur par cas : *Envoi en cours* en bleu (une cartouche est
  partie), *Demande en cours* en violet (elle est déjà dans une demande d'envoi), *Garde après pose* en turquoise (une
  cartouche vient d'être posée), *Ticket récent* en indigo. La bulle donne le détail. « — » : personne, c'est à vous.

Les toners qui finissent le plus tôt sont en haut. Ceux qui n'ont pas de jours restants viennent après, le niveau le
plus bas d'abord.

Deux colonnes s'ajoutent d'elles-mêmes à droite quand elles ont quelque chose à montrer : **Transférée** (voir
[Transférer une alerte](#transférer-une-alerte)) et **Commentaire** (voir
[Commenter une imprimante](#commenter-une-imprimante)).

Le tableau est un tableau GLPI classique : tri en cliquant sur un titre de colonne, recherche, export. Le bouton
**Sélectionner les colonnes à afficher par défaut**, au-dessus du tableau, en ajoute d'autres, si votre profil le
permet :

- **Envoi en cours** : où en est le colis ;
- **Référence non résolue** et **Niveau figé suspect** : la même chose que les icônes, en colonnes ;
- **Estimation approximative** : la bulle dit sur quoi repose l'estimation (« Rendement moyen du même modèle
  d'imprimante (3 cartouches mesurées) — relevés arrêtés depuis 40 j »). Une horloge : l'imprimante ne donne plus de
  relevé depuis plusieurs jours, et l'estimation continue au dernier rythme connu. Tant que l'imprimante est
  inventoriée, ce sont les pages imprimées depuis le dernier relevé qui font baisser l'estimation, pas les jours : une
  imprimante à l'arrêt pendant les vacances ne perd rien.

> **Vous aviez choisi vos propres colonnes ?**
> La mise à jour ne les change pas : ajoutez vous-même **Tous les toners** et **Changé le** avec ce même bouton.

### Les premières semaines d'une imprimante

Deux relevés ne disent rien de la consommation. Pendant les **14 premiers jours**, la colonne **Jours restants** montre
donc « — », et c'est le pourcentage qui décide : *Critique* à 15 % ou moins. Il n'y a rien à régler.

Les jours apparaissent ensuite, dès que la consommation est connue. Cela peut prendre plus longtemps pour un
développeur, un tambour ou un kit : leur niveau baisse très lentement.

### « À surveiller » sous 25 %

Tant que les jours restants ne sont pas fiables, un toner à **25 % ou moins**, mais
au-dessus du seuil *Critique*, passe quand même *À surveiller* : vous le voyez venir.

**C'est à l'écran seulement.** Pour cette seule raison, aucun mail ne part et aucune demande d'envoi n'est créée. Dès que
les jours restants sont fiables, ce sont eux qui décident. Un seuil réglé sur l'imprimante passe avant. L'administrateur
peut changer ce pourcentage, ou le couper ([Seuils d'alerte](../administrateur/configuration.md#seuils-dalerte)).

> **Ce qui se passe en coulisses**
> Chaque jour, les sondes relèvent le niveau des toners et les compteurs de pages. Le plugin compare ces relevés,
> calcule la consommation de chaque imprimante et en déduit les jours restants, à partir de 14 jours de relevés : d'après
> ce que la cartouche en place a déjà imprimé, sinon les cartouches précédentes du même toner, sinon les imprimantes du
> même modèle, sinon la capacité de la cartouche. Rien de tout cela n'est connu : pas de jours restants. Les alertes sont recalculées toutes les heures. Le bouton **Recalculer maintenant** force ce calcul tout de suite, par exemple juste après un relevé.
> Il tourne en arrière-plan : l'écran se met à jour tout seul quand il est fini. Passez la souris sur « Alertes
> calculées le … » : la bulle donne la durée du dernier calcul et le nombre de toners.

## Agir sur une ligne

Faites un **clic droit** sur la ligne (sur une case de texte, pas sur le nom de l'imprimante) :

![Le menu du clic droit sur une alerte](../images/alertes_clic_droit.png)

| Action | À quoi elle sert |
|---|---|
| **Commander…** | Pas de demande, pas de validation : la commande part directement aux Achats. La fenêtre propose aussi [les autres toners de l'imprimante](#un-seul-envoi-pour-plusieurs-toners). |
| **Mettre en demande d'envoi…** | Vous préparez une demande, qu'il faut ensuite valider : pour regrouper plusieurs toners d'un client avant d'envoyer. Voir [Demander l'envoi d'une cartouche](demandes.md). *Affichée seulement si votre administrateur a activé les demandes d'envoi.* |
| **Commentaires…** | Lire les commentaires de l'imprimante, en ajouter, les modifier, les supprimer. Voir [Commenter une imprimante](#commenter-une-imprimante). |
| **Transférer ›** | Envoyer l'alerte par mail à la planification, au technicien, ou aux deux, avec un message. Voir [Transférer une alerte](#transférer-une-alerte). |
| **Alerte ›** | Ne plus alerter jusqu'au remplacement, ou pendant quelques jours ; réactiver ; régler les seuils de cette imprimante. |
| **Historique des cartouches…** | Les niveaux dans le temps et les cartouches changées, [sans quitter le tableau](#voir-lhistorique-des-cartouches). |
| **Imprimante ›** | Ouvrir la fiche, saisir un relevé manuel, voir le stock de la cartouche. |

Les deux premières entrées sont réservées aux personnes qui peuvent valider les demandes d'envoi. La page
[Le circuit d'une commande](circuit-commande.md) explique la suite : ce que reçoivent les Achats, et ce que vous
indiquez à GLPI quand la cartouche part.

Pour agir sur **plusieurs lignes à la fois**, cochez-les puis utilisez le bouton **Actions** au-dessus du tableau.

## Un seul envoi pour plusieurs toners

Quand vous commandez un toner, un autre de la même imprimante est souvent bientôt fini. La fenêtre **Commander…** vous
le propose, pour ne faire qu'un seul envoi.

![La fenêtre Commander, avec les autres toners de l'imprimante](../images/commander_autres_toners.png)

1. Clic droit sur la ligne → **Commander…**.
2. Regardez le cadre **Autres toners de cette imprimante, bientôt à commander** : le niveau, les jours restants et la
   cartouche de chacun.
3. **Rien n'est coché d'avance** : cochez ceux que vous voulez joindre.
4. Cliquez **Envoyer la commande**. Tout part dans la même commande.

Sont proposés les toners déjà en alerte, et ceux à 25 % ou moins (réglable) qui ont au plus 60 jours devant eux, ou pas
encore de jours restants. Ne sont jamais proposés : un toner dont l'alerte est coupée, un toner déjà pris en charge, un niveau figé suspect,
un toner sans cartouche connue. Rien à proposer : le cadre n'apparaît pas.

Un toner ajouté que quelqu'un d'autre prend en charge entre-temps est retiré, avec un message ; le reste de la commande
part.

## Tout commander d'un coup : la Commande du jour

En haut de l'écran, le bouton **Commande du jour** porte le nombre de cartouches prêtes à partir. Il évite de cocher
les lignes une à une :

1. Cliquez **Commande du jour**. La liste montre toutes les cartouches en alerte **critique** qui peuvent être
   commandées : pas d'envoi ni de demande en cours, et une alerte qui n'est pas coupée. L'imprimante la plus urgente est
   en haut, et les toners d'une même imprimante sont côte à côte.
2. Elles sont toutes cochées. Décochez celles qui ne doivent pas partir aujourd'hui. Les lignes marquées **Bientôt**
   sont [d'autres toners des mêmes imprimantes](#un-seul-envoi-pour-plusieurs-toners) : décochées, à cocher pour ne
   faire qu'un seul envoi. Le bouton **Ajouter les « À surveiller »** élargit la liste.
3. Cliquez **Tout commander**. L'écran suivant est le même que pour « Commander… » : lieux de livraison à choisir,
   contrôle du fichier pour les Achats, références à saisir, mails à la planification et au client.
4. Cliquez **Envoyer la commande**. Rien n'est envoyé avant ce dernier clic.

Au-delà de 150 cartouches, la commande se fait en plusieurs fois : les plus urgentes d'abord.

**Il vous faut :** le droit de valider les demandes d'envoi (le même que pour « Commander… »). Le bouton se masque
et se rallume dans [Mes préférences](index.md#choisir-ce-que-vous-affichez).

## Transférer une alerte

Une alerte qui demande l'avis de quelqu'un d'autre — une livraison à organiser, un passage du technicien — se
transmet sans quitter l'écran : clic droit → **Transférer** → **À la planification**, **Au technicien** ou **Aux
deux**. Vous pouvez ajouter un message. Le mail part au groupe concerné, avec le client,
l'imprimante, son lieu, le consommable, son niveau et les jours restants.

La ligne garde la trace pendant 30 jours (« à la planification le 12/11 par … », colonne **Transférée**), avec votre
message dans la bulle. Rien d'autre ne change : la cartouche reste à commander normalement.

## Commenter une imprimante

« Client rappelé », « cartouche en stock chez lui », « ne pas livrer le mercredi » : écrivez-le sur l'imprimante, tout le
monde le retrouvera.

![La fenêtre des commentaires d'une imprimante](../images/alertes_notes.png)

1. Clic droit sur la ligne → **Commentaires…**, ou un clic dans la colonne **Commentaire**. En haut, la dernière commande
   et le dernier changement de cartouche de ce toner ; en dessous, les cinq derniers commentaires, avec leur auteur et
   leur date.
2. Écrivez dans le champ du bas, puis cliquez **Ajouter le commentaire**. Il s'ajoute aux autres, sans rien remplacer.

Sur un commentaire déjà écrit :

- **le crayon** le modifie : changez le texte, puis **Enregistrer** ;
- **la corbeille** le supprime, après confirmation.

À savoir :

- **Qui les voit ?** Ce sont les notes de GLPI, celles de l'onglet **Notes** de la fiche de l'imprimante. Toute personne
  qui voit l'imprimante et a le droit de lire les notes les voit. Elles suivent l'imprimante si elle change de client.
- **Un commentaire ne prévient personne** : aucun mail ne part. Pour prévenir quelqu'un,
  [transférez l'alerte](#transférer-une-alerte).
- Dès qu'une imprimante a un commentaire, la colonne **Commentaire** apparaît dans le tableau : la date, l'auteur et le
  début du dernier. Le texte complet est dans la bulle, et un chiffre dit combien il y en a s'ils sont plusieurs.
- Plusieurs lignes cochées, puis **Actions** : le même commentaire va à chaque imprimante, une seule fois chacune.
- Un commentaire mis en forme dans la fiche (gras, liste, image) se modifie dans l'onglet **Notes**, pour ne rien perdre.
- Quelqu'un d'autre l'a changé pendant que vous écriviez ? Rien n'est écrasé : un message vous demande de le relire.
- Vous pouvez lire les notes, mais pas en écrire ? L'entrée du menu ouvre alors l'onglet **Notes** de la fiche. Sans le
  droit de les lire, elle n'apparaît pas ([les droits](../administrateur/droits.md#les-gestes-sur-un-toner-ou-une-imprimante)).

Les mêmes commentaires se lisent et s'écrivent depuis la [Facturation](cout-page.md#commenter-une-imprimante).

## Voir l'historique des cartouches

Quand ce toner a-t-il été changé ? À quel niveau était-il quand la commande est partie ? Sans quitter le tableau, faites
un clic droit → **Historique des cartouches…**, ou cliquez sur le **niveau**.

![L'historique des cartouches ouvert depuis le tableau](../images/alertes_historique.png)

La courbe du toner de la ligne est plus épaisse que les autres. Dessous, la liste **Changements de cartouche détectés**
donne la date, le toner et ce qui a été constaté. La page
[Saisir un relevé à la main](releve-manuel.md#voir-lévolution-des-niveaux) explique comment lire le graphique.

**L'historique commence au premier relevé** de l'imprimante : les niveaux d'avant ne sont pas connus. La fenêtre le dit,
avec la date.

La même entrée existe au clic droit dans la [Facturation](cout-page.md#voir-lhistorique-des-cartouches).

## Une alerte qui n'a pas lieu d'être ?

### Le client a déjà la cartouche : ne plus alerter jusqu'au remplacement

La cartouche est déjà chez lui, ou vous l'avez envoyée sans passer par GLPI : plus besoin d'alerte pour celle-ci, mais il
en faudra une pour la suivante.

1. Clic droit sur la ligne → **Alerte › Ne plus alerter jusqu'au remplacement**.
2. La fenêtre donne la date limite. Confirmez avec le bouton du même nom.

![La fenêtre Ne plus alerter jusqu'au remplacement](../images/alertes_jusquau_remplacement.png)

Le toner passe dans **Verrouillés**, avec le statut *En attente de remplacement*. La bulle dit depuis quand, par qui, et
jusqu'à quand au plus tard.

- **L'attente s'arrête toute seule** quand la nouvelle cartouche est vue : le niveau remonte nettement, une pose est
  détectée, ou quelqu'un fait **Marquer posée**. Le toner alertera de nouveau pour la cartouche suivante. Un toner sans
  pourcentage est vu remplacé quand l'imprimante ne le dit plus vide ni presque vide depuis deux jours.
- **Il y a une date limite** : 90 jours, sauf réglage de l'administrateur. Si aucun remplacement n'a été vu d'ici là,
  l'alerte revient, et sa bulle le dit : « Remplacement jamais constaté depuis le … ».
- **La commande est bloquée pendant ce temps** : ce toner ne peut être ni commandé ni mis en demande pour cette
  imprimante, même si elle a deux fiches dans GLPI. Pour commander quand même, réactivez d'abord l'alerte.
- **Pour réactiver** : cliquez sur **Verrouillés**, dans le volet à gauche du tableau, puis clic droit sur la ligne →
  **Alerte › Réactiver les alertes**.

![La vue Verrouillés](../images/alertes_verrouilles.png)

L'entrée n'apparaît pas quand un envoi ou une demande est en cours : le toner est déjà pris en charge jusqu'à la pose.

### Les autres cas

- Vous voulez être tranquille un moment (client fermé, livraison déjà prévue) : **Alerte › Ne plus alerter pendant…**, et
  choisissez une durée. Le statut devient *Verrouillé* ; la bulle dit jusqu'à quand. L'alerte revient à cette date, ou dès
  qu'une cartouche neuve est posée, toner sans pourcentage compris. Ici, la commande reste possible : cochez la
  ligne, puis **Actions › Commander**.
- Cette imprimante alerte trop tôt, ou trop tard (livraison longue) : **Alerte › Seuils d'alerte de l'imprimante…**,
  puis changez le seuil, en % ou en jours restants, pour elle seule. Le pourcentage saisi ici est toujours respecté.
- Le niveau affiché est faux, parce que l'imprimante ne remonte plus rien : faites un [relevé manuel](releve-manuel.md).
- Un toner au niveau figé suspect (flocon), ou dont les relevés sont arrêtés, reste dans le tableau, mais ne part ni
  dans le mail « toner bas » ni dans les demandes d'envoi proposées : vérifiez-le avant de commander.
