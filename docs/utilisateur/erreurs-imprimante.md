---
title: Les erreurs d'une imprimante
parent: Guide utilisateur
nav_order: 7
---

# Les erreurs d'une imprimante

**Où :** fiche de l'imprimante → onglet **Erreurs et alertes**. Il apparaît sur les imprimantes suivies par une sonde,
avec le droit *Alertes toner → Voir*.

La sonde du client interroge l'imprimante toutes les heures (rythme réglé par l'administrateur, client par client) et
lui demande ce qu'elle signale : bourrage, capot ouvert, plus de papier, panne, entretien à faire. Chaque situation
est gardée ici, avec son début, sa fin et sa durée. Sur un gros site, la sonde lit ses imprimantes par roulement : une
imprimante peut attendre un passage de plus.

![L'onglet Erreurs et alertes d'une imprimante](../images/imprimante_erreurs.png)

## En haut : l'état de l'imprimante

- **L'état** au dernier relevé : *Prête*, *En impression*, *Préchauffage*, *En alerte*, *En panne*, ou *Ne répond
  pas au dernier relevé*.
- **Une pastille par situation en cours**, avec sa durée : la plus grave d'abord.
- **L'écran de l'imprimante** (ce qu'elle affiche, quand elle le dit), l'heure du **dernier relevé** et la **sonde**
  qui l'a fait.

## En dessous : l'historique de 12 mois

Une ligne par situation : début, fin (*en cours* tant qu'elle dure), durée, nature, ce que dit l'imprimante, son code
et son écran. La cloche 🔔 marque une situation qui a donné une alerte. Deux listes filtrent le tableau : **En cours**,
**Sauf solutionnées**, **Alertes seulement** ou **Solutionnées**, et une **nature**.

**Solutionné** (droit *Alertes toner → Mettre à jour*) : au bout d'une ligne en cours, ou **Tout solutionner** pour toutes.
La situation n'est plus affichée ni alertée, même si l'imprimante la signale encore (un bac vide qu'on n'utilise pas, par
exemple). Elle reste dans l'historique, avec la date et l'auteur : filtre **Solutionnées**, flèche pour la remettre en
cours. Si l'imprimante cesse de la signaler puis la signale à nouveau, elle revient d'elle-même. Un toner à commander se
traite toujours dans [Alertes toner](alertes-toner.md).

| Nature | Ce que c'est | Alerte dans l'onglet Alertes |
|---|---|---|
| **Intervention** | L'imprimante demande un technicien (panne, erreur moteur, « appelez le service », module de finition HP en panne : code 66.80) | Tout de suite |
| **Entretien** | Bac de récupération plein, tambour, développeur, kit de maintenance ou de fusion à changer | Tout de suite, sauf si le niveau de ce consommable est déjà suivi dans [Alertes toner](alertes-toner.md) |
| **Blocage** | Bourrage, capot ouvert, bac de sortie plein, plus de papier (l'imprimante est arrêtée) | Si cela dure plus de 4 heures (réglage de l'administrateur) |
| **Consommable** | Toner, tambour ou développeur bas ou vide, suivi dans Alertes toner | Non : c'est le travail d'[Alertes toner](alertes-toner.md) |
| **Information** | Un bac vide alors que l'imprimante marche, papier bientôt épuisé, bac de sortie presque plein, « intervention demandée » sans autre précision alors que l'imprimante marche… | Non |

Un bourrage que quelqu'un dégage dans l'heure reste ainsi dans l'historique, sans déranger personne. Ce qui dure, ou ce
qui demande un technicien, arrive dans l'onglet [Alertes](alertes.md) — et, si l'administrateur l'a voulu, en ticket
GLPI : un ticket par imprimante et par épisode, résolu de lui-même quand l'imprimante ne signale plus rien et
qu'aucun technicien n'y a écrit.

Besoin de savoir tout de suite ce que dit l'imprimante ? Page de sa sonde, partie **Commandes** : **Tester une
imprimante** (réservé au droit *Collecte SNMP / Déploiement Agent → Mettre à jour* ; résultat au passage suivant de la
sonde, 30 minutes au plus).

Un bac vide que l'on n'utilise pas ne dérange donc personne. Si l'imprimante s'arrête faute de papier, une ligne **Plus
de papier** s'ouvre à part, avec sa propre durée.

> **Ce qui se passe en coulisses**
> Pour ses alertes, l'imprimante donne l'heure à laquelle elles ont commencé : le début est juste, même si la sonde ne
> passe qu'une fois par jour. Sinon, la situation commence au relevé qui l'a vue. Une situation qui disparaît d'un
> relevé à l'autre est close à l'heure de ce relevé. Une imprimante éteinte ou débranchée ne dit rien : elle relève de
> l'alerte « imprimante muette », pas de cet onglet.

## Dans l'onglet Cartouches

La sonde complète aussi l'onglet **Cartouches** de l'imprimante : ce que l'agent d'inventaire ne range pas (un bac de
récupération ou un tambour que l'imprimante déclare d'un type « autre », un kit de fusion…) y est ajouté, comme les
autres lignes. Une note sous le tableau dit ce qui a été ajouté.

![L'onglet Cartouches, avec les lignes ajoutées par la sonde](../images/cartouches_ajoutees.png)

**« WARNING »** à la place d'un pourcentage : l'imprimante ne donne pas de niveau chiffré pour ce consommable. Pour un
toner, il est traité comme presque vide. Pour un bac de récupération, un tambour, un développeur ou un kit, le niveau
est inconnu : rien à faire tant que l'imprimante ne signale rien. La note dit ce qu'elle signale en même temps (« Bac de
récupération presque plein depuis 1 j »).

![« WARNING » expliqué sous le tableau des cartouches](../images/cartouches_warning.png)
