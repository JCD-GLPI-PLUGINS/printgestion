---
title: Voir les toners qui baissent
parent: Guide utilisateur
nav_order: 1
---

# Voir les toners qui baissent

**Où :** Print Gestion → Gestion toner & expéditions → **Alertes toner**.

![L'écran Alertes toner](../images/alertes_toner.png)

## Ce que montre l'écran

En haut, des compteurs. Un clic sur un compteur filtre le tableau.

| Compteur | Ce que cela veut dire |
|---|---|
| **Critiques** | Toner presque vide : il faut envoyer une cartouche maintenant. |
| **À surveiller** | Toner qui baisse : il sera critique dans les semaines qui viennent. |
| **En alerte mais verrouillés** | Une cartouche est déjà en route ou déjà demandée : rien à faire, le plugin évite le double envoi. |
| **Sans référence** | Le plugin ne sait pas quelle cartouche commander pour ce toner : à signaler à l'administrateur. |
| **Niveaux figés suspects** | Le niveau ne bouge plus alors que l'imprimante imprime : l'estimation est approximative. |
| **Sans relevé** | Imprimante qui ne donne plus de nouvelles : sans relevé, pas d'alerte possible. Une imprimante suivie à la main n'y entre qu'après 35 jours sans relevé. |

Dans le tableau, une ligne par toner en alerte :

- **Toner** : l'emplacement, en clair (*Toner noir*, *Toner cyan*…).
- **Cartouche** : la cartouche qui sera commandée, avec sa référence.
- **Niveau** : le dernier niveau connu, en %.
- **Jours restants** : l'estimation du plugin, d'après ce que l'imprimante consomme d'habitude.
- **Statut** : *Critique* (rouge) ou *À surveiller* (orange).
- **Verrou** : pourquoi la ligne ne peut pas être commandée en ce moment, une couleur par raison :
  *Envoi en cours* en bleu (une cartouche est partie), *Demande en cours* en violet (elle est déjà dans une demande
  d'envoi), *Garde après pose* en turquoise (une cartouche vient d'être posée), *Ticket récent* en indigo.
- **Envoi en cours** : où en est le colis, s'il y en a un.

Le tableau est un tableau GLPI classique : tri en cliquant sur un titre de colonne, recherche, export.

> **Ce qui se passe en coulisses**
> Chaque jour, les sondes relèvent le niveau des toners et les compteurs de pages. Le plugin compare ces relevés,
> calcule la consommation de chaque imprimante et en déduit les jours restants. Les alertes sont recalculées toutes
> les heures. Le bouton **Recalculer maintenant** force ce calcul tout de suite, par exemple juste après un relevé.

## Agir sur une ligne

Faites un **clic droit** sur la ligne (sur une case de texte, pas sur le nom de l'imprimante) :

![Le menu du clic droit sur une alerte](../images/alertes_clic_droit.png)

| Action | À quoi elle sert |
|---|---|
| **Mettre en demande d'envoi…** | Prépare l'envoi de la cartouche : voir [Demander l'envoi d'une cartouche](demandes.md). |
| **Commander…** | Commande tout de suite, sans passer par une demande (réservé à ceux qui valident les demandes). |
| **Alerte ›** | Ne plus alerter pendant quelques jours, réactiver, régler les seuils de cette imprimante. |
| **Imprimante ›** | Ouvrir la fiche, saisir un relevé manuel, voir le stock de la cartouche. |

Pour agir sur **plusieurs lignes à la fois**, cochez-les puis utilisez le bouton **Actions** au-dessus du tableau.

## Une alerte qui n'a pas lieu d'être ?

- Le client a déjà une cartouche d'avance : **Alerte › Ne plus alerter pendant…**, et choisissez une durée.
- Cette imprimante imprime peu et alerte trop tôt : **Alerte › Seuils d'alerte de l'imprimante…**, puis baissez
  le seuil (en % ou en jours restants) pour elle seule.
- Le niveau affiché est faux, parce que l'imprimante ne remonte plus rien : faites un [relevé manuel](releve-manuel.md).
