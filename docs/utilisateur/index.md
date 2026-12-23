---
title: Guide utilisateur
nav_order: 2
has_children: true
permalink: /utilisateur/
---

# Guide utilisateur

Ce guide explique, pas à pas, ce que vous pouvez faire avec Print Gestion. Chaque page tient en quelques minutes.
Vous n'avez rien à installer ni à régler : c'est le travail de l'administrateur.

## Où trouver le plugin

Dans le menu de GLPI : **Gestion → Print Gestion**. L'accueil du plugin affiche des cartes, une par module. Vous ne
voyez que les cartes auxquelles vos droits donnent accès. Vous pouvez les ranger dans l'ordre que vous voulez en les
faisant glisser par la poignée ⠿ en haut à droite de chaque carte.

![Où trouver Print Gestion](../images/accueil.png)

En haut de l'accueil, quatre chiffres résument la situation : contrats en cours, contrats dépassés, contrats en
préavis et **toners critiques à traiter** (ceux dont personne ne s'occupe encore).

## Ce que vous voyez selon vos droits

Vos droits sont réglés par l'administrateur, dans votre profil GLPI. Si un écran de ce guide n'apparaît pas chez vous,
c'est qu'il ne vous a pas été ouvert : demandez-le à votre administrateur.

| Vous pouvez… | Écran | Il vous faut le droit… |
|---|---|---|
| Voir les toners qui baissent | [Alertes toner](alertes-toner.md) | Alertes toner → Lecture |
| Saisir un relevé à la main, faire taire une alerte | [Relevé manuel](releve-manuel.md), Alertes toner | Alertes toner → Mettre à jour |
| Voir les demandes d'envoi | [Demandes d'envoi](demandes.md) | Alertes toner → Lecture, ou Demandes d'envoi → Lecture |
| Lire ou ajouter une note sur une imprimante | [Alertes toner](alertes-toner.md#noter-quelque-chose-sur-une-imprimante), [Coût à la page](cout-page.md#noter-quelque-chose-sur-une-imprimante) | Celui de l'écran, et les droits de GLPI sur les notes des imprimantes |
| Modifier, valider, annuler une demande ; commander | [Demandes d'envoi](demandes.md) | Demandes d'envoi → Mettre à jour |
| Suivre les colis | [Expéditions](expeditions.md) | Expéditions → Lecture |
| Changer le statut d'un colis (livré, posé, annulé…) | [Expéditions](expeditions.md) | Expéditions → Mettre à jour |
| Voir ce qui demande une action | [Alertes](alertes.md) | Expéditions → Lecture, ou Demandes d'envoi → Lecture ; Alertes toner → Lecture pour les imprimantes, Collecte SNMP / Déploiement Agent → Lecture pour les sondes |
| Voir les erreurs d'une imprimante (bourrage, panne, entretien) | [Les erreurs d'une imprimante](erreurs-imprimante.md) | Alertes toner → Lecture |
| Voir le coût à la page, l'exporter en Excel | [Coût à la page](cout-page.md) | Coût à la page → Lecture ; Créer pour l'export |
| Voir les contrats, régler les tarifs | [Contrats](contrats.md) | Contrats → Lecture ; Mettre à jour pour les tarifs |
| Mettre une imprimante sous contrat | [Contrats](contrats.md#mettre-une-imprimante-sous-contrat) | Mise en service |

## Les pages de ce guide

1. [Voir les toners qui baissent](alertes-toner.md)
2. [Saisir un relevé à la main](releve-manuel.md) (imprimante sans sonde)
3. [Le circuit d'une commande](circuit-commande.md) : qui fait quoi, de l'alerte à la pose. **À lire en premier.**
4. [Demander l'envoi d'une cartouche](demandes.md)
5. [Suivre un colis jusqu'à la pose](expeditions.md)
6. [Traiter ce qui demande une action](alertes.md)
7. [Les erreurs d'une imprimante](erreurs-imprimante.md) : bourrage, panne, entretien, et les bacs dans l'onglet Cartouches
8. [Faire partir le mail de courtoisie au bon contact](mail-courtoisie.md)
9. [Le coût à la page et l'export Excel](cout-page.md)
10. [Les contrats](contrats.md)
11. [Questions fréquentes et petit lexique](questions.md)

## Une astuce qui sert partout : le clic droit

Dans presque tous les tableaux du plugin, un **clic droit sur une ligne** ouvre un menu avec les actions possibles
pour cette ligne. Les entrées marquées d'une flèche **›** ouvrent un sous-menu quand vous passez la souris dessus.
Faites le clic droit sur une case de texte de la ligne, pas sur un lien : sur un lien, c'est le menu habituel du
navigateur qui s'ouvre.

Le bouton **⋯ Actions** au bout d'une carte ou d'une ligne ouvre le même menu.

## Choisir ce que vous affichez

Un écran dont vous ne vous servez pas vous encombre ? Cliquez sur votre nom en haut à droite de GLPI → **Mes
préférences** → onglet **Print Gestion**. Trois interrupteurs, pas plus :

| Interrupteur | Coupé, vous ne voyez plus… |
|---|---|
| **Onglet « Alertes »** | L'onglet et sa pastille rouge. |
| **Onglet « Demandes d'envoi »** | L'onglet, et « Mettre en demande d'envoi… » dans les alertes toner. |
| **Bouton « Commande du jour »** | Le bouton en haut des alertes toner. |

**Enregistrer**, et c'est fait : le réglage ne vaut que pour vous, vos collègues ne voient aucun changement, et vous le
rallumez au même endroit. Un interrupteur absent de la liste est un écran que l'administrateur a coupé pour tout le
monde, ou que vos droits ne vous montrent pas.
