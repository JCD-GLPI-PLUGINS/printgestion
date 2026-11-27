---
title: Les contrats
parent: Guide utilisateur
nav_order: 10
---

# Les contrats

## Le tableau de bord des contrats

**Print Gestion → Gestion contractuelle → Dashboard.** Il ne montre que les contrats liés à au moins une imprimante.

![Le tableau de bord des contrats](../images/contrats_dashboard.png)

- **En préavis** : contrats dont le préavis de résiliation a commencé. C'est le moment de parler du renouvellement.
- **Dépassés** : contrats dont la date de fin est passée.
- **Bientôt expirés** : contrats qui se terminent dans les 3 mois.

Un clic sur un compteur ouvre la liste des contrats concernés.

L'onglet **Liste contrats** donne la liste complète, avec la recherche et l'export habituels de GLPI.

## Les tarifs à la page d'un contrat

Fiche du contrat → onglet **Tarifs Print Gestion**. Un tarif **N&B** et un tarif **Couleur**, en euros par page. Ce
sont eux qui servent au [coût à la page](cout-page.md).

![Les tarifs d'un contrat](../images/contrat_tarifs.png)

Pour ajouter un tarif : choisissez le type (*N&B*, *Couleur* ou *Les deux*), saisissez le prix par page (par exemple
`0,008`), puis **Ajouter**. Il faut le droit *Contrats → Éditer les tarifs*.

> **À savoir**
> Le **type** du contrat compte aussi pour les cartouches. Si votre administrateur l'a déclaré « consommables
> inclus », les cartouches des imprimantes de ce contrat sont **sous contrat** (prix 0) dans les demandes d'envoi.

## Mettre une imprimante sous contrat

**Print Gestion → Mise en service → Mettre une imprimante sous contrat.** En un seul écran, vous créez ou choisissez
le contrat **et** l'imprimante, et le plugin les relie.

![L'écran Mise en service](../images/miseenservice.png)

1. En haut, choisissez **Nouveau contrat** ou **Contrat existant**, puis **Nouvelle imprimante** ou **Imprimante
   existante**.
2. Choisissez l'**entité** (le client).
3. Remplissez les champs du contrat (nom, type, date de début, durée) et de l'imprimante (nom, marque, modèle,
   numéro de série).
4. Validez en bas de la page.

Il faut le droit *Mise en service*, ainsi que les droits GLPI habituels de création sur les contrats et les
imprimantes.

> **À savoir**
> Renseignez le **numéro de série** (étiquette de l'imprimante ou page de configuration) : c'est lui qui permet à une
> sonde, plus tard, de retrouver cette fiche au lieu d'en créer une seconde. Si une imprimante porte déjà ce numéro
> dans GLPI (même à la corbeille), la création est refusée et le message donne le lien de la fiche : choisissez alors
> **Imprimante existante**.
