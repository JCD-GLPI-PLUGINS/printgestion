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

La grille a les colonnes habituelles de GLPI : **Lecture**, **Mettre à jour**, **Créer**, **Supprimer
définitivement**. Ce que chaque case ouvre est rappelé sur la ligne elle-même.

| Droit | Lecture | Mettre à jour | Créer / Supprimer définitivement |
|---|---|---|---|
| **Contrats** | Tableau de bord et liste des contrats | Onglet *Coûts* du contrat : tarifs à la page et forfaits mensuels ; tarif propre et forfait d'une imprimante, avec le droit de la modifier et *Coût à la page → Lecture* | — |
| **Mise en service** | — | — | Créer : mettre une imprimante sous contrat (droits GLPI de création sur contrats et imprimantes contrôlés en plus) |
| **Alertes toner** | Écran Alertes toner, onglet *Seuils d'alerte* ; onglet *Erreurs et alertes* de l'imprimante et tableau **Imprimantes** de l'onglet Alertes | Ne plus alerter (toners et imprimantes), *Solutionné* et *Remettre en cours*, réactiver, recalculer, seuils par imprimante, **saisir un relevé manuel** | — |
| **Expéditions** | Écran Expéditions et onglet Alertes (envois) | Statut, transporteur, n° de suivi, annuler, réexpédier | Créer |
| **Demandes d'envoi** | Lire les demandes | Modifier, valider, annuler, **envoyer aux Achats**, **Commander** depuis les alertes | — |
| **Collecte SNMP / Déploiement Agent** | Sondes, installeurs, **partager un lien** avec le client et l'annuler (1.0.5) ; cartes « Sonde en difficulté » de l'onglet Alertes ; carte *Commandes à distance* d'une sonde et ses résultats | Raccorder des imprimantes ; **Mettre à jour maintenant**, couper ou poser la mise à jour automatique d'une sonde, poser le script de sonde, ne plus alerter sur une sonde, **envoyer une commande à distance** ; **déplacer une ou plusieurs sondes** et **relever quand même** (avec les droits GLPI ci-dessous) | Supprimer définitivement : retirer une sonde |
| **Référentiel Sage** | Voir le référentiel | Importer les fichiers Sage et les consommables compatibles d'un fournisseur | — |
| **Coût à la page** | Écran Facturation, onglet *Coût à la page* de l'imprimante | — | Créer : export Excel (tout, ou les lignes cochées) |
| **Configuration** | Voir la configuration | La modifier, dont les tickets automatiques et, avec *Collecte SNMP / Déploiement Agent → Mettre à jour*, le rythme du relevé des erreurs d'un client et **Adopter** une clé de sonde refusée | — |

> **À savoir**
> L'onglet Alertes s'ouvre avec **Expéditions**, **Alertes toner** ou **Collecte SNMP / Déploiement Agent** en
> lecture : chacun n'y voit que les parties de ses droits. Voir les demandes d'envoi est aussi permis avec **Alertes
> toner → Lecture** : on peut suivre la file sans pouvoir la valider. Seul **Demandes d'envoi → Mettre à jour** permet de valider et de commander. Les rappels « référentiel
> Sage non importé » ne s'affichent qu'à qui peut l'importer (**Référentiel Sage → Mettre à jour**).
>
> Les [tickets automatiques](configuration.md#tickets-automatiques) sont créés par le plugin lui-même : aucun droit
> sur les tickets n'est demandé à personne. Ils suivent ensuite les droits natifs de GLPI sur les tickets.

### Les gestes sur un toner ou une imprimante

| Geste | Droit Print Gestion | Droit GLPI en plus |
|---|---|---|
| **Ne plus alerter jusqu'au remplacement**, **Ne plus alerter pendant…**, **Réactiver les alertes** | Alertes toner → Mettre à jour | — |
| **Commander…**, et les autres toners proposés avec | Demandes d'envoi → Mettre à jour | — |
| **Historique des cartouches…** | Aucun (module *Toner* allumé) | Imprimantes → Lecture |
| Lire les commentaires d'une imprimante (colonne **Commentaire**, onglet **Notes**) | Celui de l'écran (Alertes toner ou Coût à la page → Lecture) | Imprimantes → Lecture et **Lire les notes** |
| **Commentaires…** : en ajouter, en modifier, en supprimer | Le même | Les deux précédents, et **Mise à jour des notes** |

Avec le seul droit de lire les notes, l'entrée du menu ouvre l'onglet **Notes** de l'imprimante. Sans ce droit, ni
l'entrée ni la colonne n'apparaissent.

## Droits GLPI à ne pas oublier

Le plugin s'appuie sur les objets de GLPI ; leurs droits natifs s'appliquent :

- **Imprimantes** (lecture) pour ouvrir les fiches et leurs onglets, et l'historique des cartouches ; **Lire les notes**
  et **Mise à jour des notes** pour les commentaires d'une imprimante (1.0.6) ;
- **Lieux** (modification) pour qui doit renseigner les **contacts du mail de courtoisie** dans les lieux ;
- **Contrats** et **Imprimantes** (création) pour la *Mise en service* ;
- **Cartouches** (modification) pour qui tient le référentiel des cartouches ; (création) en plus pour importer les
  consommables compatibles d'un fournisseur, qui crée les cartouches manquantes. La capacité d'un consommable se
  corrige avec les mêmes droits que ses emplacements (Cartouches en modification et Configuration du plugin) ;
- **Déplacer une sonde** (1.0.4) : Entités, Ordinateurs et Agents (modification), Transférer (lecture, onglet
  Administration du profil) ; dans GLPI Inventory, Plages IP et Tâches (modification). Les entités de départ et
  d'arrivée doivent être dans l'entité active (sinon **Passer en structure complète**). Voir
  [Une sonde et ses entités](sonde-entite.md) ;
- **Relever quand même** (1.0.4) : Imprimantes (modification), l'entité de l'imprimante dans le profil ;
- **Changer ou créer le TAG d'une entité** (*Réutiliser cette entité…* compris) : Entités (modification) ;
- l'**entité** : chacun ne voit que les imprimantes, demandes et expéditions des entités de son profil.

## Profils types

| Profil | Droits Print Gestion conseillés |
|---|---|
| **Suivi / commercial** | Alertes toner : Lecture · Demandes : Lecture · Expéditions : Lecture · Coût à la page : Lecture |
| **Technicien** | Alertes toner : Lecture, Mettre à jour · Expéditions : Lecture, Mettre à jour · Collecte : Lecture, Mettre à jour |
| **Logistique / validation** | Alertes toner : Lecture, Mettre à jour · Demandes : Lecture, Mettre à jour · Expéditions : Lecture, Mettre à jour |
| **Achats** | Expéditions : Lecture · Demandes : Lecture · Référentiel Sage : Lecture, Mettre à jour |
| **Facturation** | Contrats : Lecture, Mettre à jour · Coût à la page : Lecture, Créer |
| **Administrateur** | Tout, dont Configuration : Mettre à jour |
