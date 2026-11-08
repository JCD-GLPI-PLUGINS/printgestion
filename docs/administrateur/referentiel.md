---
title: Clients, lieux et cartouches
parent: Guide administrateur
nav_order: 4
---

# Clients, lieux et cartouches

Le plugin n'a pas de table de correspondance à remplir : il lit des **champs natifs de GLPI**. Cette page dit
lesquels.

## Les clients (entités)

| Champ de l'entité | Sert à |
|---|---|
| **Nom** | Le **code client Sage**, s'il en a la forme (majuscules, chiffres, `. _ -`, 17 caractères au plus, sans espace). Sinon, c'est le nom de l'entité parente la plus proche qui a cette forme. |
| **Commentaires**, première ligne | L'**intitulé de livraison** par défaut, quand aucun lieu n'en porte. |
| **Adresse de messagerie** | Dernier recours du **mail de courtoisie**. |

Exemple : une entité nommée `MAIRIEEXEMPLE`, dont les commentaires commencent par `HOTEL DE VILLE`.

## Les lieux

| Champ du lieu | Sert à |
|---|---|
| **Code** | L'**intitulé de livraison Sage** de ce lieu. Un client a autant d'adresses de livraison que de lieux qui portent un code. Vide : le lieu parent le plus proche qui en porte un. |
| **Commentaires** | Les **contacts** : les adresses mail qu'on y trouve reçoivent le **mail de courtoisie**. Noms et téléphones peuvent y figurer, seules les adresses sont prises. Le reste du commentaire (sans les adresses) sert de complément de livraison. |

Seuls les lieux **du client** sont lus : ceux de l'entité de l'imprimante ou de ses parents jusqu'à l'entité qui porte
le code client. Un lieu créé plus haut et partagé entre clients est ignoré et signalé, pour qu'une cartouche ou un
mail ne parte jamais chez un autre client.

Exemple :

```
Hôtel de ville            Code : HOTEL DE VILLE   Commentaires : Secrétariat — marie.exemple@…
 ├─ Accueil                Code : (vide)           Commentaires : (vide)
 └─ État civil (1er étage) Code : (vide)           Commentaires : Paul Démo — paul.demo@…
```

Une cartouche pour l'imprimante de l'accueil part à l'intitulé `HOTEL DE VILLE`, et le mail de courtoisie à Marie.
Pour celle de l'état civil : même intitulé, mail de courtoisie à Paul.

Le guide utilisateur explique la même chose pas à pas : [Faire partir le mail de courtoisie](../utilisateur/mail-courtoisie.md).

## Les cartouches

Pour qu'un toner en alerte soit **commandable**, le plugin doit savoir quelle cartouche lui correspond. La règle est
stricte, jamais de devinette :

1. l'imprimante a un **modèle** ;
2. la cartouche (Gestion → Cartouches) est déclarée **compatible avec ce modèle** (onglet *Modèles d'imprimantes* de
   la cartouche) ;
3. la cartouche est **liée à son emplacement** : onglet **Print Gestion** de la cartouche, cocher l'emplacement
   (*Toner noir*, *Toner cyan*…, le nom technique de l'inventaire en petit à côté).

![Lier une cartouche à son emplacement](../images/admin_cartouche_liaison.png)

La **référence** de la cartouche (champ *Référence*) est celle écrite dans le fichier de commande Gesconso. Si deux
cartouches compatibles conviennent au même emplacement, le plugin ne choisit pas : la ligne affiche
« Réf. non résolue ». Il vaut mieux corriger le référentiel que commander la mauvaise cartouche.

## Le référentiel Sage

**Print Gestion → Référentiel Sage → Import du référentiel.** On y dépose les fichiers exportés de Sage
(xlsx, xls, ods ou csv) : **adresses de livraison** et **articles**. Ils ne décident de rien : ils servent à
**vérifier** que les codes clients, intitulés et références écrits dans GLPI existent dans Sage. Un aperçu et un
rapport d'écarts s'affichent avant validation. Aucune connexion directe à Sage.
