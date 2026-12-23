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
| **Verrouillés** | Les toners dont vous avez coupé l'alerte avec **Ne plus alerter pendant…** : plus d'alerte jusqu'à la date choisie, ou jusqu'à la pose d'une cartouche neuve. |
| **Sans référence** | Le plugin ne sait pas quelle cartouche commander pour ce toner : à signaler à l'administrateur. |
| **Niveaux figés suspects** | Le niveau ne bouge plus alors que l'imprimante imprime : l'estimation est approximative. |
| **Sans relevé** | Imprimante qui ne donne plus de nouvelles : sans relevé, pas d'alerte possible. Une imprimante suivie à la main n'y entre qu'après 35 jours sans relevé. |

Dans le tableau, une ligne par toner en alerte :

- **Toner** : l'emplacement, en clair (*Toner noir*, *Toner cyan*…).
- **Cartouche** : la cartouche qui sera commandée, avec sa référence.
- **Niveau** : le dernier niveau connu, en %. Certaines imprimantes ne chiffrent pas leur toner : elles disent
  seulement qu'il est bas ou vide. La colonne affiche alors **Presque vide (sans %)** (le toner est *À surveiller*)
  ou **Vide (sans %)** (*Critique*), sans jours restants : le plugin n'invente aucun chiffre. Ces toners se commandent
  comme les autres.
- **Jours restants** : l'estimation du plugin, d'après ce que l'imprimante consomme d'habitude.
- **Estimation approximative** : une horloge quand l'imprimante ne donne plus de relevé depuis plusieurs jours
  (l'estimation continue au dernier rythme connu) ; la bulle dit sur quoi repose l'estimation (« Rendement moyen du
  même modèle d'imprimante (3 cartouches mesurées) — relevés arrêtés depuis 40 j »). Tant que l'imprimante est
  inventoriée, ce sont les pages imprimées depuis le dernier relevé qui font baisser l'estimation, pas les jours : une
  imprimante à l'arrêt pendant les vacances ne perd rien.
- **Statut** : *Critique* (rouge) ou *À surveiller* (orange). Quand les jours restants sont fiables, ce sont eux qui
  décident : un toner à 15 % qui tient encore un mois est *À surveiller*, un toner à 22 % qui finit dans la semaine est
  *Critique*. Sous 5 %, il est toujours *Critique*. Sur une imprimante récente, le pourcentage (15 %) décide encore.
- **Pris en charge** : qui s'en occupe déjà, une couleur par cas : *Envoi en cours* en bleu (une cartouche est
  partie), *Demande en cours* en violet (elle est déjà dans une demande d'envoi), *Garde après pose* en turquoise (une
  cartouche vient d'être posée), *Ticket récent* en indigo. Vide : personne, c'est à vous.
- **Envoi en cours** : où en est le colis, s'il y en a un.

Le tableau est un tableau GLPI classique : tri en cliquant sur un titre de colonne, recherche, export.

> **Ce qui se passe en coulisses**
> Chaque jour, les sondes relèvent le niveau des toners et les compteurs de pages. Le plugin compare ces relevés,
> calcule la consommation de chaque imprimante et en déduit les jours restants : d'après ce que la cartouche en place
> a déjà imprimé, sinon les cartouches précédentes du même toner, sinon les imprimantes du même modèle, sinon la
> capacité de la cartouche, sinon un rendement par défaut. Les alertes sont recalculées toutes les heures. Le bouton **Recalculer maintenant** force ce calcul tout de suite, par exemple juste après un relevé.
> Il tourne en arrière-plan : l'écran se met à jour tout seul quand il est fini. Passez la souris sur « Alertes
> calculées le … » : la bulle donne la durée du dernier calcul et le nombre de toners.

## Agir sur une ligne

Faites un **clic droit** sur la ligne (sur une case de texte, pas sur le nom de l'imprimante) :

![Le menu du clic droit sur une alerte](../images/alertes_clic_droit.png)

| Action | À quoi elle sert |
|---|---|
| **Commander…** | Pas de demande, pas de validation : la commande part directement aux Achats. |
| **Mettre en demande d'envoi…** | Vous préparez une demande, qu'il faut ensuite valider : pour regrouper plusieurs toners d'un client avant d'envoyer. Voir [Demander l'envoi d'une cartouche](demandes.md). *Affichée seulement si votre administrateur a activé les demandes d'envoi.* |
| **Transférer ›** | Envoyer l'alerte par mail à la planification, au technicien, ou aux deux, avec un message. Voir [Transférer une alerte](#transférer-une-alerte). |
| **Alerte ›** | Ne plus alerter pendant quelques jours, réactiver, régler les seuils de cette imprimante. |
| **Imprimante ›** | Ouvrir la fiche, saisir un relevé manuel, voir le stock de la cartouche. |

Ces deux premières entrées sont réservées aux personnes qui peuvent valider les demandes d'envoi. La page
[Le circuit d'une commande](circuit-commande.md) explique la suite : ce que reçoivent les Achats, et ce que vous
indiquez à GLPI quand la cartouche part.

Pour agir sur **plusieurs lignes à la fois**, cochez-les puis utilisez le bouton **Actions** au-dessus du tableau.

## Tout commander d'un coup : la Commande du jour

En haut de l'écran, le bouton **Commande du jour** porte le nombre de cartouches prêtes à partir. Il évite de cocher
les lignes une à une :

1. Cliquez **Commande du jour**. La liste montre toutes les cartouches en alerte **critique** qui peuvent être
   commandées : pas d'envoi ni de demande en cours, pas de verrou, pas mises en veille. Les plus urgentes sont en haut.
2. Elles sont toutes cochées. Décochez celles qui ne doivent pas partir aujourd'hui. Le bouton **Ajouter les « À
   surveiller »** élargit la liste.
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

La ligne garde la trace (« à la planification le 12/11 par … », colonne **Transférée**). Rien d'autre ne change : la
cartouche reste à commander normalement.

## Une alerte qui n'a pas lieu d'être ?

- Le client a déjà une cartouche d'avance : **Alerte › Ne plus alerter pendant…**, et choisissez une durée. Le toner
  passe dans **Verrouillés** (statut *Verrouillé*) ; clic droit → **Réactiver les alertes** pour le faire revenir. La
  pose d'une cartouche neuve (vue par la sonde, ou **Marquer posée**) le réactive d'elle-même.

  ![La vue Verrouillés](../images/alertes_verrouilles.png)

- Cette imprimante alerte trop tôt, ou trop tard (livraison longue) : **Alerte › Seuils d'alerte de l'imprimante…**,
  puis changez le seuil, en % ou en jours restants, pour elle seule. Le pourcentage saisi ici est toujours respecté.
- Le niveau affiché est faux, parce que l'imprimante ne remonte plus rien : faites un [relevé manuel](releve-manuel.md).
- Un toner au niveau figé suspect, ou dont les relevés sont arrêtés (horloge), reste dans le tableau, mais ne part ni
  dans le mail « toner bas » ni dans les demandes d'envoi proposées : vérifiez-le avant de commander.
