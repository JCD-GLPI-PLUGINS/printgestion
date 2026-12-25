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

Fiche du contrat → onglet **Coûts**, tableau **Coût à la page**. Un tarif **N&B** et un tarif **Couleur**, en euros par page. Ils
s'appliquent d'office à toutes les imprimantes liées au contrat : voir le [coût à la page](cout-page.md). Une imprimante
liée à plusieurs contrats en cours n'en utilise qu'un :
[lequel, et comment en changer](cout-page.md#plusieurs-contrats-en-cours).

![L'onglet Coûts d'un contrat : tarifs à la page et forfaits mensuels](../images/contrat_couts.png)

Pour ajouter un tarif : choisissez le type (*N&B*, *Couleur* ou *Les deux*), saisissez le prix par page (par exemple
`0,008`), la date **À partir du** (le 1er du mois en cours, d'office), puis **Ajouter**. Il faut le droit
*Contrats → Mettre à jour*.

Un tarif a donc ses dates : la colonne **Période** dit « toujours », « depuis le … », « du … au … » (ou
« remplacé avant d'avoir servi »), et le tarif en vigueur est en tête. Un nouveau tarif termine la veille de sa date
celui du même type (*Les deux* termine les trois) : une période passée se recalcule aux tarifs de ses jours, et une
hausse au 1er janvier ne touche pas décembre. Saisi avant un tarif déjà prévu, il s'arrête la veille de celui qui le
remplacera : *Les deux* seulement avant un *Les deux* à venir (un *N&B* à venir ne remplace pas la couleur), *N&B* ou
*Couleur* avant un tarif à venir du même type ou *Les deux*. Supprimer un tarif rouvre ceux qu'il avait terminés, et
eux seuls (« Supprimer ce tarif ? Les périodes qu'il couvrait seront recalculées avec le tarif d'avant. »).

Un contrat renouvelé, saisi comme un nouveau contrat lié aux mêmes imprimantes, est facturé à partir de sa date de
début, même en cours de mois, dès qu'il a ses tarifs. L'ancien terminé et le nouveau sans tarif : la Facturation le
signale (« contrat sans tarif »), elle ne compte jamais 0 € en silence.

![Les tarifs datés d'un contrat et la date du formulaire d'ajout](../images/contrat_tarifs_dates.png)

**Contrat pas en cours** : ses tarifs et ses forfaits ne s'appliquent pas aujourd'hui, et l'onglet le dit en orange, avec la raison. Les
périodes où il était en cours gardent ses tarifs.

- *Terminé*, mais il court toujours : prolongez sa durée ou choisissez la reconduction tacite, dans sa fiche.
- *Sans durée ni reconduction tacite* : renseignez la durée, ou choisissez la reconduction tacite.
- *Sans date de début* : renseignez-la.
- *Pas encore commencé* : rien à faire, ses tarifs s'appliqueront à sa date de début.

**Imprimantes avec leur propre tarif** : sous les tarifs, une ligne à déplier les liste, avec leurs montants. Un clic
sur l'une d'elles ouvre son onglet *Coût à la page*, où l'on peut
[revenir au tarif du contrat](cout-page.md#donner-un-autre-tarif-à-une-imprimante). Il faut aussi le droit *Coût à la
page → Lecture*.

![Un contrat terminé, et une imprimante liée qui a son propre tarif](../images/contrat_termine.png)

## Les forfaits mensuels d'un contrat

Maintenance, Easy Print, location : un montant fixe par mois, en plus des pages. Fiche du contrat → onglet **Coûts**,
tableau **Forfaits mensuels**.

- Un forfait est compté **une seule fois pour tout le contrat**, qu'il ait une imprimante ou vingt.
- Plusieurs forfaits **s'additionnent** : le total par mois est écrit en haut du tableau.
- Il est dû tant que le contrat est en cours, même si rien n'est imprimé.
- Il est facturé au client écrit sous le tableau (« Facturé à : … »). Contrat transféré à un autre client, imprimante
  ajoutée ou remplacée : les mois d'avant gardent leur client.
- Le contrat n'a plus d'imprimante : le forfait reste dû, au client de la dernière. Pour qu'il cesse, **Arrêter**.

![La fenêtre Ajouter un forfait](../images/contrat_forfait_ajout.png)

| Bouton | Ce qu'il fait |
|---|---|
| **Ajouter un forfait** | Un forfait **de plus** : nom, montant par mois, début, et fin si vous la connaissez. |
| **Modifier** | Le nouveau montant **remplace** l'ancien à partir de la date choisie. Les jours d'avant gardent le leur. Une date passée remplace aussi les changements faits depuis ; un changement prévu plus tard reste prévu. |
| **Arrêter** | Choisir le **dernier jour facturé**. Vider la date le fait continuer sans fin. |
| **Supprimer** | L'enlève comme s'il n'avait jamais existé : les périodes passées sont recalculées. Pour qu'il cesse à une date, c'est **Arrêter**. |

**Historique des montants** (replié) liste les changements. **Annuler ce changement** rend le montant d'avant.

**Mauvaise date de début ?** Bouton **Modifier** : une date plus tôt avance le forfait ; un forfait pas encore commencé se
repousse en changeant seulement la date. Déjà commencé et à faire commencer plus tard : **Supprimer**, puis **Ajouter** à la
bonne date.

**Un forfait est déjà saisi sur une imprimante du contrat ?** Il serait compté deux fois : l'onglet le dit, nomme
l'imprimante et ne propose pas d'en ajouter. Retirez-le d'abord de
[l'imprimante](cout-page.md#les-forfaits-mensuels).

**Contrat créé depuis un modèle, ou copié** : ni ses tarifs ni ses forfaits ne sont recopiés, saisissez-les sur le nouveau
contrat.

**Contrat tout compris**, sans prix à la page : saisissez `0` en tarif N&B et couleur. Sans tarif du tout, la Facturation
signale « contrat sans tarif ».

**Autres coûts**, en bas de l'onglet : la liste de GLPI, pour votre suivi (budgets). Elle n'entre **pas** dans la
Facturation de Print Gestion.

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
