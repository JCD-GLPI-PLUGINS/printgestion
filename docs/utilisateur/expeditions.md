---
title: Suivre un colis jusqu'à la pose
parent: Guide utilisateur
nav_order: 5
---

# Suivre un colis jusqu'à la pose

**Où :** Print Gestion → Gestion toner & expéditions → **Expéditions**.

![L'écran Expéditions](../images/expeditions.png)

## Les étapes d'une expédition

| Statut | Ce que cela veut dire | Qui le fait avancer |
|---|---|---|
| **En attente** | La commande est partie aux Achats, la cartouche n'est pas encore partie. | Vous, quand les Achats vous disent comment elle part : **Expédiée depuis notre stock…** (transporteur et n° de suivi) ou **Livrée en direct par le grossiste** (sans suivi). |
| **Expédiée** | La cartouche est partie, de notre stock ou de chez le grossiste. | Automatique ensuite. |
| **En transit** | Le transporteur a pris le colis en charge. | Le suivi du transporteur (GLS, UPS…), automatiquement. |
| **Livrée (non posée)** | Le colis est arrivé chez le client, mais la cartouche n'est pas encore dans l'imprimante. | Le transporteur, un bon de livraison signé, ou vous (**Marquer livrée**). |
| **Posée** | La cartouche neuve est dans l'imprimante. L'envoi est terminé. | Le plugin, quand il voit le niveau du toner remonter. Ou vous (**Marquer posée**). |
| **Annulée** | L'envoi a été annulé (motif gardé). | Vous (**Annuler l'expédition…**). |

Les compteurs en haut de l'écran donnent le nombre d'expéditions à chaque étape ; un clic sur un compteur filtre le
tableau, et **Toutes** les remontre toutes.

Une expédition encore **En attente** après le délai de rappel (7 jours par défaut) est signalée dans l'onglet
[Alertes](alertes.md) : **Commande sans nouvelles**.

> **Ce qui se passe en coulisses**
> Tant qu'une expédition n'est ni **posée** ni **annulée**, le toner de cette imprimante est **pris en charge** : impossible
> de recommander la même cartouche par erreur. Quand la sonde voit le niveau remonter, le plugin passe l'expédition
> à « posée » tout seul et libère le toner.

## Agir sur une expédition

**Clic droit** sur la ligne :

![Le menu d'une expédition, sous-menu « Changer le statut »](../images/expeditions_clic_droit.png)

- **Suivre le colis** : ouvre la page du transporteur avec le numéro de suivi.
- Sur une expédition **En attente**, comment elle part :
  - **Expédiée depuis notre stock…** : la fenêtre s'ouvre déjà sur « Expédiée » ; choisissez le transporteur et
    collez le numéro de suivi ;
  - **Livrée en direct par le grossiste** : l'expédition passe « Expédiée », sans numéro de suivi ; GLPI attend la
    pose.
- **Modifier expédition…** : transporteur, numéro de suivi, notes.
- **Changer le statut ›** :
  - **Marquer livrée** et **Marquer posée** si le client vous l'a confirmé ;
  - **Colis revenu : réexpédier…** quand le transporteur a ramené le colis : l'expédition repart, avec un nouveau
    numéro de suivi ;
  - **Remettre en demande d'envoi…** pour refaire passer la cartouche par une demande (par exemple pour changer de
    lieu de livraison) ;
  - **Annuler l'expédition…** : motif obligatoire. Une case permet de laisser la cartouche **reproposable tout de
    suite**.

- **Ouvrir ›** : la fiche de l'expédition, l'imprimante, la demande d'envoi d'origine, et **Le fichier Gesconso
  (télécharger)** : le fichier exact que les Achats ont reçu, utile pour vérifier une commande dont le client signale
  une erreur, quel que soit le statut de l'expédition.

Une expédition annulée par erreur se rouvre avec **Changer le statut › Rouvrir l'expédition annulée**.
