---
title: Questions fréquentes
parent: Guide utilisateur
nav_order: 11
---

# Questions fréquentes et petit lexique

## Questions fréquentes

**Je ne vois pas le menu Print Gestion, ou il me manque un écran.**
Vos droits ne l'ouvrent pas. Le tableau [Ce que vous voyez selon vos droits](index.md#ce-que-vous-voyez-selon-vos-droits)
dit quel droit demander à votre administrateur.

**Une imprimante n'apparaît jamais dans les alertes.**
Elle n'a probablement pas de relevé : regardez le compteur **Sans relevé** d'[Alertes toner](alertes-toner.md). Si
elle n'a pas de sonde, faites des [relevés manuels](releve-manuel.md) : un par mois suffit pour qu'elle ne soit plus
comptée « sans relevé ».

**Une imprimante est bien vue par la sonde, mais n'a jamais de niveaux.**
Ouvrez sa fiche, carte **Sonde responsable (Print Gestion)**. « Vue par la sonde « … », pas relevée » : la sonde
est rangée dans une autre entité que l'imprimante (souvent une entité voisine du même client), et GLPI ne la laisse
pas la relever. Votre administrateur déplace la sonde, ou la fait relever quand même
([Une sonde et ses entités](../administrateur/sonde-entite.md)).

**J'ai reçu un lien pour installer le suivi de mes imprimantes.**
Ouvrez-le sur le PC qui reste allumé, demandez le code (il arrive par mail, valable 15 minutes), puis téléchargez et
lancez le fichier. Le lien vaut 7 jours, pour un seul PC. Expiré ou annulé ? Demandez-en un autre à votre technicien
([Ce que voit le client](../administrateur/installer-sonde.md#ce-que-voit-le-client)).

**Le menu « Commander » ou « Mettre en demande d'envoi » n'apparaît pas sur une ligne.**
Le toner est déjà pris en charge : une cartouche est déjà en route ou déjà demandée (colonne **Pris en charge**).
C'est voulu : le plugin évite d'envoyer deux fois la même cartouche. Autre cas : son alerte est coupée jusqu'au
remplacement (vue **Verrouillés**) ; **Alerte › Réactiver les alertes** rend la commande possible.

**Je clique sur « Commander », et GLPI répond « Déjà traitée le … par … ».**
Quelqu'un a coupé l'alerte de ce toner **jusqu'au remplacement** : la cartouche est sans doute déjà chez le client.
Vérifiez avec cette personne ; pour commander quand même, **Alerte › Réactiver les alertes**.

**Les jours restants d'un toner sont vides.**
Passez la souris sur le tiret : soit la consommation est encore en cours de mesure (14 jours de relevés au moins), soit l'imprimante ne donne pas de
pourcentage. Voir [Alertes toner](alertes-toner.md).

**« Réf. non résolue » ou « Sans référence ».**
Le plugin ne sait pas quelle cartouche correspond à ce toner pour ce modèle d'imprimante. C'est un réglage du
référentiel des cartouches : à signaler à l'administrateur.

**Le client a reçu la cartouche, mais l'expédition reste « livrée ».**
Elle passera à « posée » toute seule quand la sonde verra le niveau remonter. Si le client l'a posée et qu'il n'y a
pas de sonde : **Marquer posée** dans [Expéditions](expeditions.md), ou faites un [relevé manuel](releve-manuel.md)
avec le nouveau niveau.

**Une commande est « En attente » depuis longtemps, et le toner ne se recommande pas.**
La cartouche est réservée tant que personne n'a dit à GLPI comment elle est partie. Après 7 jours, l'onglet
[Alertes](alertes.md) la signale (**Commande sans nouvelles**) : demandez aux Achats, puis indiquez **Expédiée depuis
notre stock…** ou **Livrée en direct par le grossiste…**. Voir [Le circuit d'une commande](circuit-commande.md).

**Un client signale une erreur sur une commande : je veux revoir le fichier envoyé aux Achats.**
Dans [Expéditions](expeditions.md), clic droit sur la ligne → **Ouvrir › Le fichier Gesconso (télécharger)**. C'est le
fichier exact que les Achats ont reçu, même après l'expédition, la pose ou une annulation.

**J'ai annulé une demande ou une expédition par erreur.**
Rien n'est supprimé : clic droit → **Rouvrir…** (voir la fin des pages [Demandes](demandes.md) et
[Expéditions](expeditions.md)).

**Le client n'a pas reçu le mail de courtoisie.**
Vérifiez qu'une adresse est écrite dans le commentaire du lieu de l'imprimante : voir
[Faire partir le mail de courtoisie](mail-courtoisie.md).

## Petit lexique

| Mot | Ce qu'il veut dire |
|---|---|
| **Sonde** | Petit programme (GLPI Agent) installé sur un PC chez le client. Il relève chaque jour les imprimantes du réseau. |
| **Relevé** | Les niveaux de toner et les compteurs de pages d'une imprimante, à une date. |
| **Toner noir, cyan, magenta, jaune** | Les quatre emplacements de cartouche. Leur nom technique (`tonerblack`, `tonercyan`…) n'apparaît plus qu'en petit sur la fiche des cartouches, pour l'administrateur. |
| **Jours restants** | L'estimation du nombre de jours avant que le toner soit vide, d'après la consommation habituelle. |
| **Pris en charge** | Quelqu'un s'occupe déjà du toner : envoi en cours, demande en cours, cartouche posée il y a peu, ticket récent. On ne peut pas le recommander. |
| **Verrouillé** | Toner dont l'alerte a été coupée avec « Ne plus alerter pendant… », jusqu'à la date choisie ou la pose d'une cartouche neuve. |
| **En attente de remplacement** | Toner dont l'alerte a été coupée avec « Ne plus alerter jusqu'au remplacement » : elle revient seule pour la cartouche suivante, ou à la date limite. |
| **Sous contrat / hors contrat** | Sous contrat : la cartouche est comprise dans le contrat du client (prix 0). Hors contrat : elle est facturée. |
| **Gesconso** | Le fichier de commande envoyé aux Achats, lu par le logiciel de gestion. |
| **Demande d'envoi** | Une proposition d'envoi (de vous ou de GLPI), à valider avant de partir aux Achats. |
| **Commande sans nouvelles** | Commande toujours « En attente » après le délai de rappel : ni départ de notre stock ni livraison directe indiqués. |
| **Livraison directe** | Le grossiste livre la cartouche chez le client sans passer par notre stock : pas de numéro de suivi. |
| **Lieu / sous-lieu** | Le site du client (*Hôtel de ville*) et ses parties (*État civil, 1er étage*). Le lieu décide de l'adresse de livraison et du contact du mail de courtoisie. |
| **Entité** | Le client, dans GLPI. |
