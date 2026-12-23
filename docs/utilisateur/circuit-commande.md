---
title: Le circuit d'une commande
parent: Guide utilisateur
nav_order: 3
---

# Le circuit d'une commande

Cette page explique le chemin d'une cartouche, de l'alerte jusqu'à la pose chez le client : qui fait quoi, et ce que
vous avez à faire dans GLPI à chaque étape. Lisez-la une fois en entier : le reste du guide s'éclaire ensuite.

## Qui fait quoi

| Qui | Son rôle | A-t-il GLPI ? |
|---|---|---|
| **Vous** (la personne qui suit les alertes et le stock) | Vous décidez quelles cartouches partent, et vous dites à GLPI comment elles sont parties. | Oui |
| **Les Achats** | Ils reçoivent la commande par mail (fichier Gesconso joint), créent le bon de commande ou le bon de livraison dans Sage et font partir la cartouche. | Non : tout leur arrive par mail |
| **GLPI** | Il repère les toners qui baissent, réserve la cartouche (impossible de l'envoyer deux fois), suit le colis et voit la pose tout seul. | — |

## Le chemin, en un coup d'œil

```mermaid
flowchart TD
    A["Toner critique<br/>(Alertes toner)"] -->|"Commander…"| C["Commande envoyée<br/>aux Achats (mail + Gesconso)"]
    A -->|"Mettre en demande d'envoi…"| B["Demande d'envoi<br/>à valider"]
    P["Proposition automatique<br/>(si activée)"] --> B
    B -->|"Valider et envoyer aux Achats…"| C
    C --> D{"Comment la cartouche<br/>part-elle ?"}
    D -->|"Depuis notre stock"| E["Expédiée<br/>avec un n° de suivi"]
    D -->|"Le grossiste livre en direct"| F["Expédiée<br/>sans n° de suivi"]
    E --> G["En transit, puis livrée<br/>(suivi du transporteur)"]
    G --> H["Posée"]
    F --> H
```

## 1. Commander : deux façons, depuis Alertes toner

Dans [Alertes toner](alertes-toner.md), clic droit sur la ligne du toner :

- **Commander…** : pas de demande, pas de validation : **la commande part directement aux Achats**. C'est le plus
  rapide, pour une cartouche à envoyer tout de suite. La fenêtre propose aussi les autres toners de l'imprimante
  bientôt à commander, pour ne faire qu'[un seul envoi](alertes-toner.md#un-seul-envoi-pour-plusieurs-toners).
- **Mettre en demande d'envoi…** : vous préparez vous-même une **demande**, qu'il faut **ensuite valider**. Utile
  par exemple pour **regrouper plusieurs toners d'un même client** avant d'envoyer : la commande partira en une fois.

Ces deux entrées sont réservées aux personnes qui peuvent valider les demandes d'envoi.

## 2. Les demandes d'envoi sont des propositions

Une **demande d'envoi**, c'est une proposition : « voilà ce qu'il faudrait envoyer à ce client ». Elle vient :

- **de vous**, avec **Mettre en demande d'envoi…** ;
- **de GLPI tout seul**, chaque heure, pour les toners critiques, **si l'administrateur a activé la proposition
  automatique**.

**Rien ne part aux Achats tant qu'une personne n'a pas validé.** Valider, c'est dire « d'accord, on envoie » :
**Valider et envoyer aux Achats…** sur la demande (voir [Demander l'envoi d'une cartouche](demandes.md)). La
proposition automatique prépare le travail, elle ne commande jamais seule.

> **Sans proposition automatique**
> Si elle n'est pas activée, aucune demande n'apparaît toute seule : tout se passe depuis Alertes toner, avec
> **Commander…** ou **Mettre en demande d'envoi…**. Il n'y a alors à valider que les demandes que vous avez préparées
> vous-même.

## 3. Ce que reçoivent les Achats

Quand la commande part, les Achats reçoivent un mail avec le **fichier Gesconso** en pièce jointe : une ligne par
cartouche, avec le client, la référence et le lieu de livraison. Ils n'ont pas besoin d'ouvrir GLPI.

Vous recevez ce mail en copie. Les deux cases cochées d'avance au moment de l'envoi préviennent aussi :

- la **planification** (« Cartouche à expédier »), si une autre personne prépare le colis ;
- le **client**, par le [mail de courtoisie](mail-courtoisie.md) : sa cartouche arrive.

Une case grisée « désactivé dans Configuration → Notifications » veut dire que l'administrateur a coupé ce mail :
il ne partira pas, et c'est voulu.

Dans GLPI, chaque cartouche devient une **expédition « En attente »** : la commande est passée, la cartouche n'est pas
encore partie. Le toner est **pris en charge** : personne ne peut la recommander par erreur.

> **Retrouver le fichier envoyé aux Achats**
> Un client signale une erreur, et vous voulez revoir la commande ? Dans [Expéditions](expeditions.md), clic droit
> sur la ligne → **Ouvrir › Le fichier Gesconso (télécharger)**. C'est le fichier exact que les Achats ont reçu, quel
> que soit le statut de l'expédition (expédiée, livrée, posée, même annulée).

## 4. Comment la cartouche part : notre stock ou le grossiste

Les Achats vous disent comment la cartouche est partie. Dites-le à GLPI, depuis **Expéditions** (clic droit sur la
ligne « En attente ») ou depuis la carte de l'onglet **Alertes** (bouton **Actions**) :

![Le menu d'une expédition en attente](../images/expeditions_attente_menu.png)

| La cartouche part… | Dans GLPI | Ensuite |
|---|---|---|
| **De notre stock** : un colis avec un numéro de suivi | **Expédiée depuis notre stock…** : la fenêtre s'ouvre déjà sur « Expédiée » ; choisissez le transporteur, collez le numéro de suivi, **Sauvegarder**. | GLPI suit le colis chez GLS ou UPS : *En transit*, puis *Livrée*. |
| **Du grossiste, livrée directement chez le client** : pas de numéro de suivi | **Livrée en direct par le grossiste** : un clic, l'expédition passe « Expédiée », sans suivi. | Rien à faire : GLPI attend la pose. |

![Expédiée depuis notre stock : la fenêtre, déjà sur « Expédiée »](../images/commande_stock.png)

Dans les deux cas, l'expédition reste en cours jusqu'à la pose : le toner reste pris en charge.

## 5. Si personne ne dit rien : « Commande sans nouvelles »

Une commande toujours **« En attente »** après le **délai de rappel** (7 jours, sauf réglage de l'administrateur)
apparaît dans l'onglet [Alertes](alertes.md) : **Commande sans nouvelles**. Personne n'a dit à GLPI comment elle est
partie, et la cartouche reste réservée pendant ce temps.

![Une commande sans nouvelles et son menu](../images/alerte_sans_nouvelles.png)

Demandez aux Achats où elle en est, puis, avec le bouton **Actions** de la carte :

- elle est partie de notre stock : **Expédiée depuis notre stock…** ;
- le grossiste l'a livrée : **Livrée en direct par le grossiste…** ;
- le client l'a déjà en main : **Marquer posée…** ;
- elle n'est jamais partie et doit être refaite : **Changer le statut › Remettre en demande d'envoi…** ;
- elle n'est plus utile : **Changer le statut › Annuler l'expédition…**.

Pour **remettre en demande** et **annuler**, un motif est demandé (il est gardé dans les notes de l'expédition). Les
Achats ne sont **pas prévenus** d'une annulation : si la commande leur a été transmise, dites-le-leur.

## 6. La fin du circuit : la pose

Quand la sonde voit le niveau du toner remonter, GLPI passe l'expédition à **Posée** tout seul : le circuit est fini
et le toner redevient commandable. Un toner que l'imprimante ne chiffre pas est vu posé quand, la cartouche livrée,
l'imprimante ne le dit plus presque vide ni vide. Pour une imprimante sans sonde, faites un
[relevé manuel](releve-manuel.md) avec le nouveau niveau, ou **Marquer posée** dans Expéditions.

Si la cartouche tarde, l'onglet [Alertes](alertes.md) vous le dit : **Livraison en retard** (colis parti mais pas
livré) ou **Cartouche toujours pas posée** (livrée mais pas encore dans l'imprimante).

## En résumé

| Étape | Qui | Ce que vous faites dans GLPI |
|---|---|---|
| Le toner baisse | GLPI | Rien : il apparaît dans Alertes toner. |
| On décide d'envoyer | Vous | **Commander…** (part tout de suite), ou **Mettre en demande d'envoi…** puis **Valider et envoyer aux Achats…** |
| La commande est traitée | Les Achats | Rien : ils reçoivent le mail et le fichier Gesconso. |
| La cartouche part | Les Achats vous le disent | **Expédiée depuis notre stock…** (avec le suivi) ou **Livrée en direct par le grossiste**. |
| Pas de nouvelles après 7 jours | GLPI | Carte **Commande sans nouvelles** : demandez aux Achats, puis indiquez-le. |
| La cartouche est posée | GLPI (sonde) | Rien. Sans sonde : relevé manuel ou **Marquer posée**. |
