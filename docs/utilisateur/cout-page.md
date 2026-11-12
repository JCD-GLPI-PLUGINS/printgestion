---
title: Le coût à la page
parent: Guide utilisateur
nav_order: 8
---

# Le coût à la page et l'export Excel

Le plugin calcule ce que chaque imprimante a coûté sur une période : **pages imprimées × tarif à la page** du contrat.
Ce sont les impressions et les copies, en noir et en couleur ; les scans ne sont jamais comptés. S'y ajoute, rarement,
un **prix du contrat** (le forfait Easy Print) : voir plus bas.

## Pour une imprimante

Fiche de l'imprimante → onglet **Coût à la page**. Choisissez la période, puis **Rechercher**.

![L'onglet Coût à la page d'une imprimante](../images/cout_onglet_imprimante.png)

Vous voyez le contrat utilisé, ses tarifs, les compteurs **au début et à la fin** de la période (avec le nombre de
pages imprimées entre les deux) et le **coût total**.

**Tarif propre à cette imprimante** : si une imprimante a un prix différent de son contrat, saisissez-le ici. Il
passe avant le tarif du contrat. Laissez vide pour garder celui du contrat.

### Le prix du contrat (forfait Easy Print)

Le forfait Easy Print est en général compris dans la vente ou la location. Sur les quelques contrats qui le facturent
encore chaque mois, saisissez-le dans **Prix du contrat (€/mois)**, à côté des tarifs, puis **Enregistrer**. Sans
forfait, laissez le champ vide : rien ne change, ni dans l'onglet, ni dans la Facturation, ni dans l'Excel.

C'est un prix **par mois**, recalculé sur la période choisie :

| Période | Prix compté pour 15 €/mois |
|---|---|
| Un mois (même le mois en cours) | 15 € × 1 = 15 € |
| Un trimestre | 15 € × 3 = 45 € |
| Période libre du 15/01 au 14/02 | 15 € × 2 = 30 € (chaque mois entamé compte) |

L'onglet affiche alors une ligne **Prix du contrat** (« 15,00 €/mois × 3 mois = 45,00 € ») et le **coût total** la
comprend.

## Pour tout le parc : l'écran Facturation

**Print Gestion → Coût à la page → Facturation.**

![L'écran Facturation](../images/facturation.png)

1. **Période** : mois en cours, mois précédent, un **trimestre** (T1 = janvier à mars, T2 = avril à juin,
   T3 = juillet à septembre, T4 = octobre à décembre), ou **période libre** (vous choisissez les dates).

   ![Les périodes proposées](../images/facturation_periodes.png)

2. **Client** : *Tous*, ou un client précis.
3. **Vue** : *Par imprimante* (une ligne par imprimante) ou *Par client* (une ligne par client, imprimantes
   additionnées).
4. Cliquez sur la **loupe** jaune.

Trois interrupteurs affinent la liste. Par défaut, ne sont gardées que les imprimantes **liées à un contrat**,
**avec un compteur de pages** et **qui ont imprimé** sur la période.

En haut, le résumé : nombre d'imprimantes, de clients, de pages et le **coût total**.

Dès qu'une imprimante de la liste a un prix du contrat, une colonne **Prix du contrat** apparaît (montant de la
période) et le coût total le comprend. Une imprimante avec un forfait reste dans la liste même si elle n'a rien
imprimé : le forfait est dû.

## Exporter en Excel

Bouton vert **Exporter Excel**, en haut à droite. Le fichier reprend exactement ce qui est affiché :

- **par imprimante** : un bloc par client, avec le nom du client et la **période** sur la première ligne, ses
  imprimantes, puis le **total du client**. Une ligne vide sépare les clients, et une ligne **TOTAL DES CLIENTS**
  termine le fichier dès qu'il y a au moins deux clients ;
- **par client** : une ligne par client, avec la période.

Une imprimante qui a un prix du contrat a **une ligne de plus, juste en dessous** : « Prix du contrat : 15,00 €/mois ×
3 mois », avec son montant dans *Coût total*. Elle compte dans le total du client. En vue par client, une colonne
**Prix du contrat (€)** s'ajoute, seulement si un client en a un.

Les totaux sont des formules Excel : si vous corrigez une valeur dans le fichier, les totaux suivent.

### Exporter seulement quelques lignes

Cochez les lignes voulues, puis **Actions → Exporter en Excel → Exporter** (ou clic droit sur une ligne →
*Exporter en Excel*). Le fichier a la même présentation que le bouton vert, avec seulement les imprimantes cochées
(ou les clients cochés en vue par client). Le téléchargement part dès le retour sur la Facturation ; son nom se
termine par `_selection`.

![Actions → Exporter en Excel](../images/facturation_export_selection.png)

## Recevoir les compteurs d'un client tout seul : les envois programmés

Plus besoin d'ouvrir GLPI chaque mois pour sortir les compteurs d'un client : onglet **Envois programmés**, à côté de
Facturation. C'est un tableau GLPI comme les autres (recherche, tri, colonnes).

1. Bouton **+ Ajouter**, en haut de l'écran : choisissez le client, ses imprimantes s'affichent.
2. Réglez la **cadence** (tous les mois, tous les 2, 3, 6 mois, tous les ans) et la date du **prochain envoi**. L'écran
   affiche la période que cet envoi couvrira : toujours les mois entiers qui précèdent le mois de l'envoi. Le 1er
   décembre tous les mois envoie novembre ; le 1er janvier tous les 3 mois envoie le quatrième trimestre.
3. Choisissez les **destinataires** : le commercial du client, et qui d'autre doit recevoir le fichier. Le champ
   fonctionne comme le demandeur d'un ticket : tapez le nom d'un utilisateur de GLPI, ou directement une adresse de
   messagerie, autant de fois que nécessaire.
4. Les **imprimantes** du client sous contrat sont toutes cochées. Décochez celles qui ne doivent pas figurer. Une
   imprimante ajoutée plus tard au client entre d'elle-même dans le rapport.
5. **Enregistrer**.

À la date prévue, chaque destinataire reçoit un mail avec le fichier Excel : le même que le bouton vert *Exporter
Excel* pour ce client, plus une feuille **Compteurs** (relevés de début et de fin de période, numéro de série).

Un clic sur le client ouvre la fiche de l'envoi :

| Bouton | Ce qu'il fait |
|---|---|
| **Enregistrer** | Changer la cadence, la date, les destinataires, les imprimantes, ou mettre l'envoi en pause (interrupteur *Actif*). |
| **Envoyer maintenant** | Envoie tout de suite le rapport de la dernière période entière. La date du prochain envoi ne change pas. |
| **Supprimer** | Retire l'envoi programmé. |

Pour plusieurs envois à la fois, cochez-les dans le tableau puis bouton **Actions** : **Modifier** change d'un coup
l'état (*Actif* oui ou non), la cadence ou la date du prochain envoi ; **Envoyer maintenant** et **Supprimer
définitivement** s'y trouvent aussi. Les colonnes
**Dernier envoi** et **Résultat du dernier envoi** disent ce qui s'est passé. Un envoi qui n'a pas pu partir garde sa date et repart le
lendemain.

**Il vous faut :** le droit *Coût à la page → Créer* (celui de l'export Excel) pour créer et modifier ; *Lecture* suffit
pour voir la liste.

> **Ce qui se passe en coulisses**
> Les compteurs viennent des relevés quotidiens des sondes (ou de vos [relevés manuels](releve-manuel.md)). Le plugin
> prend le dernier compteur connu avant la période et le dernier de la période : la différence donne les pages
> imprimées, en noir et en couleur. Il multiplie par les tarifs du contrat en cours, sauf si l'imprimante a son
> propre tarif, puis ajoute le prix du contrat de l'imprimante s'il y en a un (prix mensuel × mois de la période).

> **Une imprimante manque ?**
> Elle n'a peut-être pas de contrat en cours, pas de compteur, ou n'a rien imprimé sur la période : décochez
> l'interrupteur correspondant pour la voir. Une imprimante hors contrat apparaît sans tarif.
