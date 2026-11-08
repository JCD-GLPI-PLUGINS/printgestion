---
title: Droits par profil
parent: Guide administrateur
nav_order: 2
---

# Droits par profil

**Où :** Administration → Profils → *le profil* → onglet **Print Gestion**.

![La grille des droits Print Gestion d'un profil](../images/admin_droits.png)

Un écran du plugin n'apparaît que si son **module est allumé** (configuration) **et** que le profil a le droit
correspondant. Le menu Print Gestion n'apparaît que si au moins un écran est accessible.

## Ce que donne chaque droit

| Droit | Niveaux | Ce qu'ils ouvrent |
|---|---|---|
| **Contrats — dashboard & liste** | Voir · Éditer les tarifs | Tableau de bord et liste des contrats · onglet *Tarifs Print Gestion* du contrat |
| **Mise en service** | Mettre une imprimante sous contrat | L'écran de mise sous contrat (les droits GLPI de création sur contrats et imprimantes sont contrôlés en plus) |
| **Alertes toner** | Voir · Agir | Écran Alertes toner, onglet *Seuils d'alerte* de l'imprimante, relevés · ne plus alerter, réactiver, recalculer, seuils par imprimante, **saisir un relevé manuel** |
| **Expéditions** | Voir · Éditer · Créer | Écran Expéditions et onglet Alertes · changer statut, transporteur, n° de suivi, annuler, réexpédier |
| **Demandes d'envoi — validation** | Voir · Modifier, valider, annuler | Lire les demandes · les modifier, valider, annuler, exporter vers les Achats, **Commander** depuis les alertes |
| **Collecte SNMP / Déploiement Agent** | Voir, télécharger l'installeur · Raccorder des imprimantes · Retirer une sonde | Écrans des sondes et installeurs · assistant de raccordement · fichier de retrait d'une sonde |
| **Référentiel Sage** | Voir · Importer, modifier les correspondances | Import des fichiers Sage (adresses de livraison, articles) |
| **Coût à la page** | Voir (dont l'onglet des imprimantes) · Exporter | Écran Facturation, onglet *Coût à la page* de l'imprimante · export Excel |
| **Configuration** | Voir · Modifier | La configuration du plugin |

> **À savoir**
> Voir les demandes d'envoi est aussi permis avec **Alertes toner → Voir** : on peut suivre la file sans pouvoir la
> valider. Seul **Demandes d'envoi → Modifier, valider, annuler** permet de valider et de commander.

## Droits GLPI à ne pas oublier

Le plugin s'appuie sur les objets de GLPI ; leurs droits natifs s'appliquent :

- **Imprimantes** (lecture) pour ouvrir les fiches et leurs onglets ;
- **Lieux** (modification) pour qui doit renseigner les **contacts du mail de courtoisie** dans les lieux ;
- **Contrats** et **Imprimantes** (création) pour la *Mise en service* ;
- **Cartouches** (modification) pour qui tient le référentiel des cartouches ;
- l'**entité** : chacun ne voit que les imprimantes, demandes et expéditions des entités de son profil.

## Profils types

| Profil | Droits Print Gestion conseillés |
|---|---|
| **Suivi / commercial** | Alertes toner : Voir · Demandes : Voir · Expéditions : Voir · Coût à la page : Voir |
| **Technicien** | Alertes toner : Voir, Agir · Expéditions : Voir, Éditer · Collecte : Voir, Raccorder |
| **Logistique / validation** | Alertes toner : Voir, Agir · Demandes : Voir, Modifier · Expéditions : Voir, Éditer |
| **Achats** | Expéditions : Voir · Demandes : Voir · Référentiel Sage : Voir, Importer |
| **Facturation** | Contrats : Voir, Éditer les tarifs · Coût à la page : Voir, Exporter |
| **Administrateur** | Tout, dont Configuration : Modifier |
