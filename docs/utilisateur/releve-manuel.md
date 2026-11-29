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

3. **Date du relevé** : le jour où le compteur a été lu (aujourd'hui, d'office). Une photo de la page d'état prise
   lundi se saisit avec la date de lundi : la facturation range les pages au bon mois. Jamais après aujourd'hui, ni
   avant le dernier relevé de l'imprimante.
4. Remplissez **seulement ce que vous connaissez** : le niveau de chaque toner en %, le compteur de pages. Une case
   vide ne change rien. Le texte gris dans chaque case rappelle la valeur actuelle. La fenêtre ne propose que les
   toners de cette imprimante (un seul pour une noir et blanc) et les compteurs utiles : total, noir et blanc, et
   couleur pour une imprimante couleur. Les autres compteurs, rarement connus, sont sous **Autres compteurs**.
   Sur une imprimante couleur, le **compteur couleur** (astérisque rouge) est obligatoire dès que vous saisissez le
   total : sans lui, toutes les pages passeraient en noir.
5. Notez d'où vient le relevé dans **Commentaire** (« photo envoyée par mail », « appel du secrétariat »…).
6. Cliquez sur **Enregistrer le relevé**.

![La fenêtre de relevé manuel, remplie](../images/releve_fenetre.png)

Le message « Relevé manuel enregistré » s'affiche et la jauge du toner prend la nouvelle valeur. Un compteur plus bas
que le précédent (total ou couleur) est accepté, mais signalé : la ligne de la Facturation le dira « relevé manuel à
vérifier ». Le bouton **Historique** liste tous les relevés saisis à la main, avec la personne et la date. Le **dernier relevé**
affiche la date du relevé ; sa bulle dit quand il a été saisi, et « par le client (lien du mail) » s'il vient du
client.

> **Ce qui se passe en coulisses**
> Le relevé est enregistré là où GLPI range les relevés des sondes : niveaux des cartouches, compteurs de pages.
> Les alertes de cette imprimante sont recalculées **tout de suite**, et le coût à la page en tient compte.
> Si vous saisissez un niveau qui remonte (cartouche neuve), le plugin comprend que la cartouche a été changée
> et clôt l'expédition en cours.

> **À savoir**
> Si une sonde relève plus tard cette imprimante, son relevé passe devant le vôtre : la sonde a toujours raison.

## Quand le client saisit lui-même son relevé

Si votre administrateur l'a activé, GLPI écrit de lui-même au contact d'une imprimante sans sonde, à intervalle
régulier (tous les 30 jours par défaut, ou à partir d'un jour fixe du mois). Un contact qui a plusieurs imprimantes à
relever ce jour-là reçoit **un seul mail**, qui les liste toutes. Le bouton **Saisir le relevé** ouvre une page
simple, sans compte, « Relevé de vos imprimantes » : une date de relevé commune, puis, pour chaque imprimante, son
compteur de pages et le niveau de ses cartouches. Ce relevé arrive dans GLPI comme si vous l'aviez saisi.

- Le client peut n'en remplir que certaines : « Merci, relevé enregistré pour … », et les autres restent à saisir sur
  le même lien.
- Un relevé reçu avec une anomalie (compteur en baisse…) est signalé une fois dans le mail « Relevés clients à
  suivre » : à vérifier avant de facturer.

<!-- IMAGE À FAIRE : releve_client_lot.png — page publique « Relevé de vos imprimantes » d'un client fictif (CABINETDEMO) : la date commune, deux imprimantes avec leurs compteurs (couleur marqué « obligatoire avec le compteur total ») et leurs cartouches -->

- Le client ne répond pas : au bout de quelques jours (7 par défaut), les personnes désignées reçoivent la liste des
  **clients à appeler**. Appelez, puis saisissez le relevé comme ci-dessus : la demande se ferme toute seule.
- Aucun contact n'est connu pour l'imprimante : elle figure tout de suite dans cette liste. Le contact se renseigne
  dans le commentaire du lieu de l'imprimante (voir [Le mail de courtoisie](mail-courtoisie.md)).
- Un relevé que vous saisissez vous-même dans l'intervalle évite le mail au client.

## Voir l'évolution des niveaux

Le bouton **Graphique des cartouches**, dans l'onglet Cartouches de l'imprimante, montre les niveaux de chaque toner
dans le temps. Chaque remontée brusque est une cartouche changée (repère **●**). Un repère **▼** marque le jour où un
envoi de cartouche a été déclenché pour ce toner.

Passez la souris sur une date : vous voyez le niveau de chaque toner ce jour-là, avec **Envoi de cartouche
déclenché** ou **cartouche changée** à côté du toner concerné. Pratique pour vérifier à quel pourcentage une commande
est partie.

![Le graphique des niveaux de cartouches](../images/graphique_cartouches.png)
