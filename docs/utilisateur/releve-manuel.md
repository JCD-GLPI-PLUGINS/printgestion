---
title: Saisir un relevé à la main
parent: Guide utilisateur
nav_order: 2
---

# Saisir un relevé à la main

Certaines imprimantes n'ont pas de sonde : personne ne relève leurs niveaux automatiquement. Le client vous envoie
une photo de la page d'état, ou vous dicte les chiffres au téléphone : vous les saisissez dans GLPI, et le plugin
s'en sert exactement comme d'un relevé de sonde.

**Il vous faut :** le droit *Alertes toner → Agir*.

## Pas à pas

1. Ouvrez la fiche de l'imprimante (**Parc → Imprimantes**, puis cliquez sur son nom).
2. Allez dans l'onglet **Cartouches** (ou **Compteurs de pages**) et cliquez sur **Saisir un relevé manuel**.

   ![Le bouton Saisir un relevé manuel](../images/releve_bouton.png)

3. Remplissez **seulement ce que vous connaissez** : le niveau de chaque toner en %, le compteur de pages. Une case
   vide ne change rien. Le texte gris dans chaque case rappelle la valeur actuelle. La fenêtre ne propose que les
   toners de cette imprimante (un seul pour une noir et blanc) et les compteurs utiles : total, noir et blanc, et
   couleur pour une imprimante couleur. Les autres compteurs, rarement connus, sont sous **Autres compteurs**.
4. Notez d'où vient le relevé dans **Commentaire** (« photo envoyée par mail », « appel du secrétariat »…).
5. Cliquez sur **Enregistrer le relevé**.

![La fenêtre de relevé manuel, remplie](../images/releve_fenetre.png)

Le message « Relevé manuel enregistré » s'affiche et la jauge du toner prend la nouvelle valeur. Le bouton
**Historique** liste tous les relevés saisis à la main, avec la personne et la date.

> **Ce qui se passe en coulisses**
> Le relevé est enregistré là où GLPI range les relevés des sondes : niveaux des cartouches, compteurs de pages.
> Les alertes de cette imprimante sont recalculées **tout de suite**, et le coût à la page en tient compte.
> Si vous saisissez un niveau qui remonte (cartouche neuve), le plugin comprend que la cartouche a été changée
> et clôt l'expédition en cours.

> **À savoir**
> Si une sonde relève plus tard cette imprimante, son relevé passe devant le vôtre : la sonde a toujours raison.

## Voir l'évolution des niveaux

Le bouton **Graphique des cartouches**, dans l'onglet Cartouches de l'imprimante, montre les niveaux de chaque toner
dans le temps. Chaque remontée brusque est une cartouche changée (repère **●**). Un repère **▼** marque le jour où un
envoi de cartouche a été déclenché pour ce toner.

Passez la souris sur une date : vous voyez le niveau de chaque toner ce jour-là, avec **Envoi de cartouche
déclenché** ou **cartouche changée** à côté du toner concerné. Pratique pour vérifier à quel pourcentage une commande
est partie.

![Le graphique des niveaux de cartouches](../images/graphique_cartouches.png)
