---
title: Traiter ce qui demande une action
parent: Guide utilisateur
nav_order: 6
---

# Traiter ce qui demande une action

> **Filtrer** : le bandeau du haut compte les alertes par nature (*Toutes*, *Livraison en retard*, *Commande sans
> nouvelles*, *Cartouche toujours pas posée*). Un clic sur une vignette ne garde que cette nature ; *Toutes* les réaffiche.

**Où :** Print Gestion → Gestion toner & expéditions → **Alertes**. La pastille rouge sur l'onglet donne le nombre
d'alertes en cours.

Cet onglet ne montre que ce qui **attend quelqu'un** : le reste avance tout seul. Vous ne le voyez pas ? Il se
rallume dans [Mes préférences](index.md#choisir-ce-que-vous-affichez), sauf si l'administrateur l'a coupé.

![L'onglet Alertes, menu « Ne plus alerter »](../images/alertes_onglet.png)

## Les alertes possibles

| Alerte | Ce qui se passe | Ce que vous pouvez faire |
|---|---|---|
| **Livraison en retard** | Le colis est parti depuis plus longtemps que le délai habituel du transporteur, sans livraison constatée. | Suivre le colis ; appeler le client ; **Marquer livrée** s'il l'a reçu. |
| **Cartouche toujours pas posée** | La cartouche est livrée depuis plusieurs jours, mais le niveau du toner n'est pas remonté. | Relancer le client ; **Marquer posée** s'il l'a posée. |
| **Commande sans nouvelles** | La commande est passée depuis plus de 7 jours (délai de rappel) et toujours « En attente » : personne n'a dit à GLPI si elle est partie de notre stock ou si le grossiste l'a livrée. | Demander aux Achats, puis **Expédiée depuis notre stock…** ou **Livrée en direct par le grossiste…** ; sinon la remettre en demande ou l'annuler. |
| **Commande non transmise aux Achats** | La commande est enregistrée, les cartouches sont réservées, mais le mail aux Achats n'est pas parti. | **Ne recommandez pas** : renvoyez le fichier d'origine avec le bouton de l'alerte. |
| **Cartouche posée sur une autre imprimante** | Le niveau est remonté sur une imprimante voisine du même client, pas sur celle prévue. | **Réattribuer à…** (l'envoi est alors marqué posé sur la bonne imprimante), ou ignorer. |

## Le menu « ⋯ Actions »

Chaque carte a un bouton **⋯ Actions** (ou clic droit sur la carte) :

- **Ne plus alerter ›** : pendant 3, 7, 15 ou 30 jours, une autre durée, ou définitivement. Pratique quand un retard
  est normal (client fermé, colis en relais).
- **Expédiée depuis notre stock…** et **Livrée en direct par le grossiste…** (commande encore « En attente ») : voir
  [Le circuit d'une commande](circuit-commande.md), étape 5.
- **Marquer livrée**, **Marquer posée…**, **Modifier l'expédition…** : la même chose que dans l'écran Expéditions.
- **Changer le statut ›** : **Remettre en demande d'envoi…** (colis perdu, commande à refaire) ou **Annuler
  l'expédition…**, avec un motif gardé dans les notes. Les Achats ne sont pas prévenus d'une annulation.
- **Ouvrir ›** : l'expédition, l'imprimante, la page du transporteur.

![Une commande sans nouvelles et son menu](../images/alerte_sans_nouvelles.png)

Une alerte mise en sourdine apparaît dans une liste à part, en bas de l'onglet, avec un bouton **Réactiver**.

> **Ce qui se passe en coulisses**
> Les alertes de cet onglet se recalculent à chaque affichage. Dès que la situation change (colis livré, cartouche
> posée), l'alerte disparaît d'elle-même.
