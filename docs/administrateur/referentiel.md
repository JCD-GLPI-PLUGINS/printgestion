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

Pour tout un catalogue, inutile de le faire cartouche par cartouche : l'[import des consommables
compatibles](#importer-les-consommables-compatibles-dun-fournisseur) fait les étapes 2 et 3 pour chaque référence du
fichier d'un fournisseur.

### La capacité d'un consommable

L'onglet **Print Gestion** de la cartouche montre aussi sa **capacité** : le nombre de pages que fait ce consommable
(cartouche, tambour, bac de récupération…). Elle est notée **pour chaque modèle d'imprimante compatible**, parce que le
fournisseur en donne parfois une différente selon la machine. Ce n'est pas un compteur de l'imprimante.

![La capacité d'un consommable](../images/admin_cartouche_capacite.png)

- Elle vient du fichier du fournisseur, ou d'une **correction** dans cette carte : saisir le nombre de pages, puis
  *Enregistrer les capacités*. Vide : pas de capacité.
- Une capacité corrigée à la main (*corrigée à la main*) n'est **jamais remplacée** par un nouvel import du fichier.
- Elle sert aux alertes toner : tant qu'aucun cycle complet n'a été mesuré sur l'imprimante, la fin du consommable
  est estimée avec sa capacité plutôt qu'avec le rendement par défaut. Un rendement réglé sur l'imprimante (onglet
  *Seuils d'alerte*) passe avant.

## Le référentiel Sage

**Print Gestion → Référentiel Sage → Import du référentiel.** On y dépose les fichiers exportés de Sage
(xlsx, xls, ods ou csv) : **adresses de livraison** et **articles**. Ils ne décident de rien : ils servent à
**vérifier** que les codes clients, intitulés et références écrits dans GLPI existent dans Sage. Un aperçu et un
rapport d'écarts s'affichent avant validation. Aucune connexion directe à Sage.

La même page accepte un troisième fichier, qui ne vient pas de Sage : les consommables compatibles d'un fournisseur
(ci-dessous).

Le menu à gauche (1.0.5) : **Importer** pour déposer un fichier, **Colonnes** pour les colonnes attendues dans chaque
fichier, **Historique** pour les derniers imports.

## Importer les consommables compatibles d'un fournisseur

Le fichier d'un fournisseur liste, ligne par ligne, quel consommable va dans quelle machine : fabricant, **modèle**,
nom du consommable, **référence** (`#Pièce` convient) et capacité en pages. L'import crée les cartouches qui manquent
et les déclare compatibles avec les bons modèles de GLPI.

**Print Gestion → Référentiel Sage → Import du référentiel**, référentiel **« Consommables compatibles (fichier
fournisseur) »**, choisir le fichier, puis **Analyser**. Rien n'est encore enregistré.

![La partie Importer : déposer le fichier du fournisseur](../images/admin_import_depot.png)

### Comment les modèles sont reconnus

Un modèle du fichier va aux modèles de GLPI **de la même famille** : la lettre et les trois premiers chiffres du code.
Les deux chiffres qui suivent sont la variante de la machine, qui prend les mêmes consommables. « Flow », « MFP »,
« Enterprise » et la marque ne comptent pas.

| Dans le fichier | Va aussi à ces modèles GLPI |
|---|---|
| Color LaserJet Flow E778 | Color LaserJet MFP E778, Color LaserJet MFP E77822, HP Color LaserJet MFP E77830 |
| Color LaserJet Enterprise M553dn | HP Color LaserJet Enterprise M553n, M553x |
| e-STUDIO 2010AC (Toshiba) | TOSHIBA e-STUDIO2010AC, mais pas e-STUDIO2015AC : le code Toshiba compte en entier |

### L'écran de contrôle

![L'écran de contrôle](../images/admin_import_controle.png)

- **En haut** : le nombre de lignes retenues (une ligne répétée à l'identique compte une fois), de modèles du fichier,
  de modèles sans équivalent dans GLPI, de cartouches à créer et de cartouches déjà présentes.
- **Suite suspecte** : plusieurs modèles qui se suivent avec une ligne chacun (M880, M881… M890) sont en général une
  recopie incrémentée d'Excel. Case cochée : les consommables de toute la suite vont au premier modèle.
- **Modèles du fichier et modèles GLPI** : pour chaque modèle du fichier, les modèles GLPI retenus et leur nombre
  d'imprimantes. **Modifier** pour en ajouter ou en retirer. Un modèle qui reste sans modèle GLPI voit ses consommables
  ignorés.

![Les consommables à importer](../images/admin_import_consommables.png)

- **Consommables** : une ligne par référence, avec le nom de la cartouche, ses emplacements, sa capacité, les modèles
  du fichier qui l'utilisent et son état (*à créer*, *existante*). L'**emplacement** est déduit du nom (*Cartouche de
  noir* → toner noir, *Tambour cyan* → tambour cyan, *Unité de récupération* → bac de récupération, *Kit de fusion* →
  four…) : c'est lui qui permet à la commande de toner de trouver la cartouche. **Modifier** pour le corriger ;
  décocher **Importer** pour laisser une référence de côté.
- **Points à vérifier** : un emplacement qui deviendrait ambigu (deux cartouches pour le même toner d'un même modèle,
  la commande ne saurait pas laquelle prendre : retirez l'emplacement en trop), une capacité différente selon le
  modèle, un nom qui cite une autre référence que la sienne (erreur probable du fichier).

**Importer** enregistre tout d'un coup, ou rien en cas de problème.

### Ce que fait l'import

- Une cartouche par référence, créée dans l'**entité active** et visible dans ses sous-entités : placez-vous sur
  l'entité racine pour un catalogue commun à tous les clients.
- Une cartouche qui porte déjà la référence est **reprise** : jamais renommée, seuls ses compatibilités, emplacements et
  capacités manquants sont ajoutés.
- Elle est déclarée compatible avec les modèles retenus (onglet natif *Modèles d'imprimantes compatibles*), liée à ses
  emplacements (onglet *Print Gestion*), et sa capacité est notée pour chaque modèle.
- **Rien n'est supprimé.** Relancer le même fichier plus tard ne crée pas de doublon.
- Il faut le droit *Référentiel Sage* en modification, plus le droit GLPI de créer (ou de modifier) les cartouches.
