---
title: Traiter ce qui demande une action
parent: Guide utilisateur
nav_order: 6
---

# Traiter ce qui demande une action

**Où :** Print Gestion → Gestion toner & expéditions → **Alertes**. La pastille rouge sur l'onglet compte ce qui
attend quelqu'un : les imprimantes à traiter, les envois et les sondes.

Le menu à gauche sépare les trois sujets :

| Menu | Ce qu'il montre |
|---|---|
| **Imprimantes** | Ce que les imprimantes signalent, dans un tableau GLPI |
| **Envois** | Les commandes et les colis en souffrance |
| **Sondes** | Les PC sondes en difficulté |

Vous ne voyez pas l'onglet ? Il se rallume dans [Mes préférences](index.md#choisir-ce-que-vous-affichez), sauf si
l'administrateur l'a coupé. Chacun n'y voit que ce que ses droits lui ouvrent : les envois avec *Expéditions → Voir*
(ou *Demandes d'envoi → Voir*), les imprimantes avec *Alertes toner → Voir*, les sondes avec *Collecte SNMP /
Déploiement Agent → Voir*.

## Imprimantes

![Le tableau des alertes d'imprimantes](../images/alertes_tableau.png)

### Alerte ou information ?

Une **alerte** demande quelqu'un. Une **information** est seulement gardée dans l'historique : personne n'a rien à
faire, elle se ferme d'elle-même.

| Ce que dit l'imprimante | Alerte ? |
|---|---|
| Papier à recharger, format demandé, bac de sortie plein | **Jamais** : c'est une information |
| « Hors ligne » alors qu'elle répond au relevé | **Jamais** : information *En pause, mais joignable* |
| Bourrage, capot ouvert | Si cela dure plus de **24 heures** (réglable) |
| « Intervention demandée » à cause du papier | Une seule alerte, si cela dure plus de **48 heures** |
| Pièce absente, message critique inconnu | Si cela dure plus de **4 heures** (réglable) |
| Panne, erreur moteur, module de finition, « Intervention demandée » sans autre explication | **Tout de suite** |
| Entretien : bac de récupération plein, tambour ou kit à changer | **Tout de suite**, sauf si ce niveau est déjà suivi dans [Alertes toner](alertes-toner.md) |

Tout se ferme seul au relevé suivant, dès que l'imprimante ne signale plus rien.

### Les filtres du haut

| Bouton | Ce qu'il montre |
|---|---|
| **À traiter** | Les alertes en cours. C'est ce qui s'ouvre d'office. |
| **En cours** | Ce que l'imprimante signale sans alerte : les informations, et ce qui n'a pas encore atteint son délai |
| **Historique** | Ce qui est terminé ou solutionné, sur les 30 derniers jours |
| **Masquées** | Les imprimantes mises en sourdine, s'il y en a |

Pour voir plus loin que 30 jours, changez la date dans la recherche. Les alertes sont gardées 12 mois, les
informations 3 mois.

### Chercher, trier, exporter

C'est une liste de GLPI comme les autres : filtre par **client**, **imprimante**, **modèle**, **nature** ou date, tri
en cliquant sur un titre de colonne, export, recherches enregistrées. L'icône d'outil ajoute des colonnes (écran de
l'imprimante, code, sonde, lieu, numéro de série…).

Une petite icône à côté de l'imprimante dit qu'elle **ne répond pas au dernier relevé** : la situation affichée est
la dernière connue.

### Agir

Bouton **⋯** au bout de la ligne, ou clic droit :

- **Solutionné** : c'est réglé, ou cela ne vous concerne pas. La ligne passe dans l'historique avec votre nom, même
  si l'imprimante la signale encore. Une information n'a pas ce choix : elle se ferme seule.
- **Remettre en cours** : annule *Solutionné*, tant que l'imprimante signale encore la situation.
- **Ne plus alerter ›** : cette imprimante, pendant 3, 7, 15 ou 30 jours, une autre durée, ou définitivement.
  **Réactiver** l'annule.
- **Ouvrir ›** : la fiche de l'imprimante, **Ses erreurs et alertes** ([son historique](erreurs-imprimante.md)), sa
  sonde.

![Le menu d'une ligne](../images/alertes_tableau_menu.png)

Pour plusieurs lignes à la fois : cochez-les, puis **Actions**.

## Envois

![La partie Envois](../images/alertes_onglet.png)

Le bandeau compte les alertes par nature. Un clic sur une vignette ne garde que cette nature ; *Toutes* les réaffiche.

| Alerte | Ce qui se passe | Ce que vous pouvez faire |
|---|---|---|
| **Livraison en retard** | Le colis est parti depuis plus longtemps que le délai habituel du transporteur, sans livraison constatée. | Suivre le colis ; appeler le client ; **Marquer livrée** s'il l'a reçu. |
| **Cartouche toujours pas posée** | La cartouche est livrée depuis plusieurs jours, mais le niveau du toner n'est pas remonté. | Relancer le client ; **Marquer posée** s'il l'a posée. |
| **Commande sans nouvelles** | La commande est passée depuis plus de 7 jours (délai de rappel) et toujours « En attente » : personne n'a dit à GLPI si elle est partie de notre stock ou si le grossiste l'a livrée. | Demander aux Achats, puis **Expédiée depuis notre stock…** ou **Livrée en direct par le grossiste…** ; sinon la remettre en demande ou l'annuler. |
| **Cartouche posée avant l'envoi** | Le niveau du toner est remonté alors que la commande est encore « En attente » : une cartouche a été posée (d'avance, ou venue d'ailleurs) avant que celle-ci parte. | Demander aux Achats. La commande doit partir quand même (cartouche d'avance pour le client) : **Garder la commande**. Elle ne sert plus : **⋯ Actions › Changer le statut › Annuler l'expédition…**. |
| **Commande non transmise aux Achats** | La commande est enregistrée, les cartouches sont réservées, mais le mail aux Achats n'est pas parti. | **Ne recommandez pas** : renvoyez le fichier d'origine avec le bouton de l'alerte. |
| **Cartouche posée sur une autre imprimante** | Le niveau est remonté sur une imprimante voisine du même client, pas sur celle prévue. | **Réattribuer à…** (l'envoi est alors marqué posé sur la bonne imprimante), ou ignorer. |

La carte « Cartouche posée avant l'envoi » part quand la commande part, est annulée, livrée en direct ou posée, ou
d'un clic sur **Garder la commande** ; elle prend la place de « Commande sans nouvelles » pour cette commande.

![La carte Cartouche posée avant l'envoi et son menu Actions](../images/alerte_pose_avant_envoi.png)

Chaque carte a un bouton **⋯ Actions** (ou clic droit sur la carte) :

- **Ne plus alerter ›** : pendant 3, 7, 15 ou 30 jours, une autre durée, ou définitivement. Pratique quand un retard
  est normal (client fermé, colis en relais). **Définitivement** n'est pas proposé sur *Commande sans nouvelles*,
  *Livraison en retard* et *Cartouche posée avant l'envoi* : une commande en souffrance finit toujours par revenir.
- **Expédiée depuis notre stock…** et **Livrée en direct par le grossiste…** (commande encore « En attente ») : voir
  [Le circuit d'une commande](circuit-commande.md), étape 5.
- **Marquer livrée**, **Marquer posée…**, **Modifier l'expédition…** : la même chose que dans l'écran Expéditions.
- **Changer le statut ›** : **Remettre en demande d'envoi…** (colis perdu, commande à refaire) ou **Annuler
  l'expédition…**, avec un motif gardé dans les notes. Les Achats ne sont pas prévenus d'une annulation.
- **Ouvrir ›** : l'expédition, l'imprimante, la page du transporteur.

![Le menu d'une carte, sous-menu « Ne plus alerter »](../images/alertes_menu.png)

![Une commande sans nouvelles et son menu](../images/alerte_sans_nouvelles.png)

## Sondes

![La partie Sondes](../images/alertes_sondes.png)

| Alerte | Ce qui se passe | Ce que vous pouvez faire |
|---|---|---|
| **Mise à jour de la sonde en échec** | La mise à jour de GLPI Agent sur le PC sonde n'a pas abouti ; la cause donnée par l'installeur est en fin de ligne. | Ouvrir la sonde, **Mettre à jour maintenant** une fois la cause levée (voir [la page des sondes](../administrateur/sondes.md)). |
| **Erreur rencontrée sur la sonde** | Quelque chose empêche la sonde de travailler : installation, script de sonde, GLPI Agent arrêté, relevé d'état, connexion à GLPI. La ligne dit où et pourquoi. | Ouvrir la sonde : sa carte *Erreurs de la sonde* donne le détail ; l'alerte part d'elle-même une fois la cause réglée ([les sondes](../administrateur/sondes.md#les-erreurs-dune-sonde)). Une sonde que GLPI n'a pas encore reliée à son agent n'a ni lien ni menu : son nom de PC suffit pour appeler le client (la bulle **i** dit pourquoi). |
| **Sonde sans nouvelles** | Le script de sonde n'a pas donné de nouvelles depuis trois jours : PC éteint, débranché, ou script retiré. | Voir avec le client si le PC est allumé. |

Ces cartes partent d'elles-mêmes : quand la sonde est à jour, n'a plus d'erreur ou se manifeste de nouveau. Leur menu
n'a que **Ne plus alerter** et **Ouvrir** : la situation se règle sur place.

## Les alertes masquées

Un envoi ou une sonde mis en sourdine apparaît dans une liste à part, en bas de sa partie, avec un bouton
**Réactiver** ; une imprimante, avec le bouton **Masquées** du tableau.

Le masquage tombe de lui-même : quand le problème est réglé (un problème nouveau s'affichera donc), quand un problème
plus récent apparaît, quand la durée choisie est passée, ou quand le toner d'une commande masquée devient critique. Une
imprimante éteinte pour la nuit ou le week-end garde le sien.

> **Ce qui se passe en coulisses**
> Les erreurs d'imprimante viennent du dernier relevé de la sonde : elles changent au relevé suivant (toutes les
> heures, d'habitude). Les envois et les sondes se recalculent à chaque affichage. Cet onglet n'envoie pas de mail de
> lui-même ; l'administrateur peut faire prévenir par mail d'une sonde en erreur, et faire ouvrir un ticket GLPI pour
> une imprimante ou une sonde en difficulté
> ([tickets automatiques](../administrateur/configuration.md#tickets-automatiques)).
