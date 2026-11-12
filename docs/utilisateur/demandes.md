---
title: Demander l'envoi d'une cartouche
parent: Guide utilisateur
nav_order: 4
---

# Demander l'envoi d'une cartouche

Une **demande d'envoi** est une **proposition** : elle regroupe les cartouches qu'il faudrait envoyer à un même client,
sur un même site de livraison. Elle vient de vous (**Mettre en demande d'envoi…**) ou de GLPI tout seul (proposition
automatique, si l'administrateur l'a activée). Une personne habilitée la **valide**, puis elle est **envoyée aux
Achats**, qui font partir les cartouches. **Rien ne part tant qu'elle n'est pas validée.**

Pour une cartouche à envoyer tout de suite, sans demande ni validation, utilisez plutôt **Commander…** dans
[Alertes toner](alertes-toner.md). La page [Le circuit d'une commande](circuit-commande.md) explique les deux chemins.

> **L'onglet « Demandes d'envoi » n'apparaît pas ?**
> C'est normal tant que votre administrateur n'a pas activé la proposition automatique des demandes et qu'aucune
> demande n'est en cours : il n'y a alors qu'un chemin, **Commander…** (ou la **Commande du jour**) depuis les Alertes
> toner. L'onglet et l'action « Mettre en demande d'envoi… » reviennent dès que les demandes sont activées. Autre
> raison possible : vous l'avez masqué vous-même dans [Mes préférences](index.md#choisir-ce-que-vous-affichez).

```mermaid
flowchart LR
    A["Proposée<br/>(à valider)"] --> B["Validée"] --> C["Exportée<br/>vers les Achats"] --> D["Expédition<br/>créée"]
```

## 1. Mettre une cartouche en demande

Dans [Alertes toner](alertes-toner.md), **clic droit** sur la ligne du toner → **Mettre en demande d'envoi…**, puis
cliquez sur **Mettre en demande**.

![La fenêtre « Mettre en demande d'envoi »](../images/demande_mettre_en_demande.png)

Le message « Mis en demande d'envoi : demande #1, à valider » confirme l'ajout. Si une demande existe déjà pour ce
client et ce site, la cartouche y est **ajoutée** ; sinon une nouvelle demande est créée. Vous pouvez cocher
plusieurs toners et utiliser le bouton **Actions** pour tout mettre en demande d'un coup.

> **À savoir**
> Selon le réglage de votre administrateur, le plugin peut aussi **proposer les demandes tout seul**, chaque heure,
> pour les toners critiques. Vous n'avez alors plus qu'à les valider : une demande proposée ne part **jamais** seule
> aux Achats.

## 2. Retrouver les demandes

**Print Gestion → Gestion toner & expéditions → Demandes d'envoi.** Le compteur **À valider** indique combien de
demandes attendent une validation ; **Toutes** remontre toutes les demandes, quel que soit leur statut.

![La liste des demandes d'envoi](../images/demandes_liste.png)

## 3. Vérifier et valider une demande

*Réservé au droit « Demandes d'envoi → Modifier, valider, annuler ».*

Cliquez sur le nom d'une demande pour l'ouvrir.

![Une demande d'envoi ouverte](../images/demande_fiche.png)

Vérifiez, ligne par ligne :

- **Cartouche** : la référence qui sera commandée.
- **Contrat** : *Sous contrat* (la cartouche est comprise dans le contrat, prix 0) ou *Hors contrat* (saisissez le
  prix unitaire).
- **Quantité** : 1 par défaut.
- **Contrôles** : *OK* en vert, sinon le motif du blocage (référence inconnue, envoi déjà en cours…).

Si besoin, complétez le **mode de livraison**, le **contact** et le **commentaire de livraison**. Pour retirer une
ligne, cochez sa case **Annuler** (au bout de la ligne). Puis :

- **Valider et envoyer aux Achats…** : le plus court. La demande est validée et l'écran d'envoi s'ouvre, cette demande
  déjà cochée : il ne reste qu'à cliquer sur **Envoyer aux Achats** ;
- **Valider la demande** : la demande attend, validée, pour partir plus tard avec d'autres.

La ligne **Livraison (Sage)** en haut de la demande dit ce que portera le fichier de commande : le code client et
l'intitulé de livraison. En rouge s'il en manque un : la demande ne pourrait pas partir.

> **Ce qui se passe en coulisses**
> Les contrôles sont refaits au moment de la validation. Une cartouche qui est déjà dans une autre demande, ou déjà
> en route, est refusée : **le plugin empêche le double envoi**, même si deux personnes cliquent en même temps.

## 4. Envoyer aux Achats

Sur la liste des demandes, bouton **Exporter les demandes validées (Gesconso)** (ou directement par **Valider et
envoyer aux Achats…**). Cochez les demandes à envoyer.

![L'écran d'export des demandes validées](../images/demande_export.png)

Les deux cases sous la liste sont **cochées d'avance** (grisées si l'administrateur a coupé ce mail) :

- **Prévenir la planification** : la logistique reçoit les cartouches à expédier ;
- **Mail de courtoisie au client** : chaque client est prévenu que sa cartouche arrive (voir
  [Faire partir le mail de courtoisie](mail-courtoisie.md)).

Puis :

- **Envoyer aux Achats** : le fichier de commande part par mail aux Achats, les demandes passent à « exportée » et
  une **expédition « En attente »** est créée pour chaque cartouche. Vous la suivez dans [Expéditions](expeditions.md) :
  quand les Achats vous disent comment elle est partie (notre stock ou le grossiste), indiquez-le comme expliqué dans
  [Le circuit d'une commande](circuit-commande.md), étape 4.
- **Télécharger le fichier (test, sans envoi)** : produit le même fichier, sans mail et sans rien changer. Pratique
  pour un essai.

## Revenir en arrière

Rien n'est jamais supprimé : une demande annulée reste consultable avec son motif.

| Vous voulez… | Comment |
|---|---|
| Annuler toute une demande | Bas de la demande : **Annuler la demande**, motif obligatoire. |
| Retirer une seule cartouche | Cochez **Annuler** sur sa ligne, puis **Enregistrer**. |
| Remettre une demande validée « à valider » | Clic droit sur la demande dans la liste → **Repasser à valider**. |
| Rouvrir une demande annulée par erreur | Clic droit sur la demande → **Rouvrir la demande annulée**. |

La case **« reproposable tout de suite »**, proposée à chaque annulation, laisse la proposition automatique
reproposer la cartouche sans attendre. Sinon, elle n'est plus proposée automatiquement pendant 30 jours.
