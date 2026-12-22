---
title: Traiter ce qui demande une action
parent: Guide utilisateur
nav_order: 6
---

# Traiter ce qui demande une action

> **Filtrer** : le bandeau du haut compte les alertes par nature (*Livraison en retard*, *Commande sans nouvelles*,
> *Cartouche posée avant l'envoi*, *Cartouche toujours pas posée*, *Erreur d'imprimante*, *Sonde en difficulté*…) ;
> une nature sans alerte n'y figure pas. Un clic sur une vignette ne garde que cette nature ; *Toutes* les réaffiche.

**Où :** Print Gestion → Gestion toner & expéditions → **Alertes**. La pastille rouge sur l'onglet donne le nombre
d'alertes en cours.

Cet onglet ne montre que ce qui **attend quelqu'un** : le reste avance tout seul. Vous ne le voyez pas ? Il se
rallume dans [Mes préférences](index.md#choisir-ce-que-vous-affichez), sauf si l'administrateur l'a coupé.

Chacun n'y voit que ce que ses droits lui ouvrent : les envois avec *Expéditions → Voir* (ou *Demandes d'envoi →
Voir*), les erreurs d'imprimante avec *Alertes toner → Voir*, les sondes avec *Collecte SNMP / Déploiement Agent →
Voir*.

![L'onglet Alertes : envois, imprimantes et sonde](../images/alertes_onglet.png)

## Les alertes possibles

| Alerte | Ce qui se passe | Ce que vous pouvez faire |
|---|---|---|
| **Livraison en retard** | Le colis est parti depuis plus longtemps que le délai habituel du transporteur, sans livraison constatée. | Suivre le colis ; appeler le client ; **Marquer livrée** s'il l'a reçu. |
| **Cartouche toujours pas posée** | La cartouche est livrée depuis plusieurs jours, mais le niveau du toner n'est pas remonté. | Relancer le client ; **Marquer posée** s'il l'a posée. |
| **Commande sans nouvelles** | La commande est passée depuis plus de 7 jours (délai de rappel) et toujours « En attente » : personne n'a dit à GLPI si elle est partie de notre stock ou si le grossiste l'a livrée. | Demander aux Achats, puis **Expédiée depuis notre stock…** ou **Livrée en direct par le grossiste…** ; sinon la remettre en demande ou l'annuler. |
| **Cartouche posée avant l'envoi** | Le niveau du toner est remonté alors que la commande est encore « En attente » : une cartouche a été posée (d'avance, ou venue d'ailleurs) avant que celle-ci parte. | Demander aux Achats. La commande doit partir quand même (cartouche d'avance pour le client) : **Garder la commande**. Elle ne sert plus : **⋯ Actions › Changer le statut › Annuler l'expédition…**. |
| **Commande non transmise aux Achats** | La commande est enregistrée, les cartouches sont réservées, mais le mail aux Achats n'est pas parti. | **Ne recommandez pas** : renvoyez le fichier d'origine avec le bouton de l'alerte. |
| **Cartouche posée sur une autre imprimante** | Le niveau est remonté sur une imprimante voisine du même client, pas sur celle prévue. | **Réattribuer à…** (l'envoi est alors marqué posé sur la bonne imprimante), ou ignorer. |
| **Intervention demandée par l'imprimante** | L'imprimante demande un technicien : panne, erreur moteur. Son écran est recopié en fin de ligne. | Prévoir l'intervention. Le détail et l'historique sont dans l'onglet [Erreurs et alertes](erreurs-imprimante.md) de l'imprimante. |
| **Entretien à prévoir** | Bac de récupération plein, tambour ou kit de maintenance à changer — quand ce niveau n'est pas déjà suivi dans [Alertes toner](alertes-toner.md). | Prévoir la pièce ou le passage du technicien. |
| **Imprimante bloquée** | Bourrage, capot ouvert, bac de sortie plein ou imprimante arrêtée faute de papier **depuis plus de 4 heures** (délai réglé par l'administrateur). Un seul bac vide, imprimante en marche, n'alerte pas. Plus court, la situation reste dans l'historique de l'imprimante, sans alerte. | Appeler le client. |
| **Mise à jour de la sonde en échec** | La mise à jour de GLPI Agent sur le PC sonde n'a pas abouti ; la cause donnée par l'installeur est en fin de ligne. | Ouvrir la sonde, **Mettre à jour maintenant** une fois la cause levée (voir [la page des sondes](../administrateur/sondes.md)). |
| **Erreur rencontrée sur la sonde** | Quelque chose empêche la sonde de travailler : installation, script de sonde, GLPI Agent arrêté, relevé d'état, connexion à GLPI. La ligne dit où et pourquoi. | Ouvrir la sonde : sa carte *Erreurs de la sonde* donne le détail ; l'alerte part d'elle-même une fois la cause réglée ([les sondes](../administrateur/sondes.md#les-erreurs-dune-sonde)). Une sonde que GLPI n'a pas encore reliée à son agent n'a ni lien ni menu : son nom de PC suffit pour appeler le client (la bulle **i** dit pourquoi). |
| **Sonde sans nouvelles** | Le script de sonde n'a pas donné de nouvelles depuis trois jours : PC éteint, débranché, ou script retiré. | Voir avec le client si le PC est allumé. |

Les cartes d'imprimante et de sonde partent d'elles-mêmes : quand l'imprimante ne signale plus rien au relevé
suivant, quand la sonde est à jour, n'a plus d'erreur ou se manifeste de nouveau. La carte « Cartouche posée avant
l'envoi » part quand la commande part, est annulée, livrée en direct ou posée, ou d'un clic sur **Garder la
commande** ; elle prend la place de « Commande sans nouvelles » pour cette commande.

![La carte Cartouche posée avant l'envoi et son menu Actions](../images/alerte_pose_avant_envoi.png)

## Le menu « ⋯ Actions »

Chaque carte a un bouton **⋯ Actions** (ou clic droit sur la carte) :

- **Ne plus alerter ›** : pendant 3, 7, 15 ou 30 jours, une autre durée, ou définitivement. Pratique quand un retard
  est normal (client fermé, colis en relais). **Définitivement** n'est pas proposé sur *Commande sans nouvelles*,
  *Livraison en retard* et *Cartouche posée avant l'envoi* : une commande en souffrance finit toujours par revenir.
- **Expédiée depuis notre stock…** et **Livrée en direct par le grossiste…** (commande encore « En attente ») : voir
  [Le circuit d'une commande](circuit-commande.md), étape 5.
- **Marquer livrée**, **Marquer posée…**, **Modifier l'expédition…** : la même chose que dans l'écran Expéditions.
- **Changer le statut ›** : **Remettre en demande d'envoi…** (colis perdu, commande à refaire) ou **Annuler
  l'expédition…**, avec un motif gardé dans les notes. Les Achats ne sont pas prévenus d'une annulation.
- **Ouvrir ›** : l'expédition, l'imprimante, la page du transporteur ; pour une erreur d'imprimante, **La fiche
  imprimante** et **Ses erreurs et alertes** ; pour une sonde, **La sonde**.

Sur une carte d'imprimante ou de sonde, le menu n'a que **Ne plus alerter** et **Ouvrir** : la situation se règle sur
place. Une erreur d'imprimante peut aussi être classée **Solutionné** dans l'onglet *Erreurs et alertes* de
l'imprimante (menu **Ouvrir › Ses erreurs et alertes**, voir [Les erreurs d'une imprimante](erreurs-imprimante.md)).

![Le menu d'une carte, sous-menu « Ne plus alerter »](../images/alertes_menu.png)

![Une commande sans nouvelles et son menu](../images/alerte_sans_nouvelles.png)

Une alerte mise en sourdine apparaît dans une liste à part, en bas de l'onglet, avec un bouton **Réactiver**. Elle
perd aussi son masquage d'elle-même, au passage horaire : quand son problème est réglé (un problème nouveau sur la
même expédition, imprimante ou sonde s'affichera donc), quand un problème plus récent apparaît, quand la durée choisie
est passée, ou quand le toner d'une commande masquée devient critique.

> **Ce qui se passe en coulisses**
> Les alertes de cet onglet se recalculent à chaque affichage. Dès que la situation change (colis livré, cartouche
> posée), l'alerte disparaît d'elle-même. Les erreurs d'imprimante viennent du dernier relevé de la sonde : elles
> changent au relevé suivant (toutes les heures, d'habitude). Ces cartes n'envoient pas de mail d'elles-mêmes ;
> l'administrateur peut faire prévenir par mail d'une sonde en erreur, et faire ouvrir un ticket GLPI pour une
> imprimante ou une sonde en difficulté ([tickets automatiques](../administrateur/configuration.md#tickets-automatiques)).
