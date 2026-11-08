---
title: Le coût à la page
parent: Guide utilisateur
nav_order: 7
---

# Le coût à la page et l'export Excel

Le plugin calcule ce que chaque imprimante a coûté sur une période : **pages imprimées × tarif à la page** du contrat.

## Pour une imprimante

Fiche de l'imprimante → onglet **Coût à la page**. Choisissez la période, puis **Rechercher**.

![L'onglet Coût à la page d'une imprimante](../images/cout_onglet_imprimante.png)

Vous voyez le contrat utilisé, ses tarifs, les compteurs **au début et à la fin** de la période (avec le nombre de
pages imprimées entre les deux) et le **coût total**.

**Tarif propre à cette imprimante** : si une imprimante a un prix différent de son contrat, saisissez-le ici. Il
passe avant le tarif du contrat. Laissez vide pour garder celui du contrat.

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

## Exporter en Excel

Bouton vert **Exporter Excel**, en haut à droite. Le fichier reprend exactement ce qui est affiché :

- **par imprimante** : un bloc par client, avec le nom du client et la **période** sur la première ligne, ses
  imprimantes, puis le **total du client**. Une ligne vide sépare les clients, et une ligne **TOTAL DES CLIENTS**
  termine le fichier dès qu'il y a au moins deux clients ;
- **par client** : une ligne par client, avec la période.

Les totaux sont des formules Excel : si vous corrigez une valeur dans le fichier, les totaux suivent.

> **Ce qui se passe en coulisses**
> Les compteurs viennent des relevés quotidiens des sondes (ou de vos [relevés manuels](releve-manuel.md)). Le plugin
> prend le dernier compteur connu avant la période et le dernier de la période : la différence donne les pages
> imprimées, en noir et en couleur. Il multiplie par les tarifs du contrat en cours, sauf si l'imprimante a son
> propre tarif.

> **Une imprimante manque ?**
> Elle n'a peut-être pas de contrat en cours, pas de compteur, ou n'a rien imprimé sur la période : décochez
> l'interrupteur correspondant pour la voir. Une imprimante hors contrat apparaît sans tarif.
