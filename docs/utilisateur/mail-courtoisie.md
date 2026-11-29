---
title: Faire partir le mail de courtoisie
parent: Guide utilisateur
nav_order: 8
---

# Faire partir le mail de courtoisie au bon contact

Le **mail de courtoisie** prévient le client qu'une cartouche est en route pour son imprimante. Il part tout seul :
vous n'avez **rien à écrire**. Il faut seulement que le plugin sache **à qui** l'envoyer. Pour cela, il suffit
d'écrire l'adresse mail du contact dans le **lieu** de l'imprimante.

## Où le plugin cherche l'adresse

Dans cet ordre, il s'arrête à la première adresse trouvée :

1. Les adresses écrites dans le **commentaire du lieu de livraison** (par exemple le sous-lieu « État civil ») ;
2. sinon, celles du commentaire du **lieu parent** (par exemple « Hôtel de ville ») ;
3. sinon, l'**utilisateur** indiqué sur la fiche de l'imprimante (champ *Utilisateur*) ;
4. sinon, l'**adresse de messagerie de l'entité** du client.

Si rien n'est trouvé, le mail ne part pas, et le plugin l'écrit dans son message de fin de commande.

```mermaid
flowchart TD
    A["Commentaire du sous-lieu<br/>ex. État civil (1er étage)"] -->|aucune adresse| B["Commentaire du lieu parent<br/>ex. Hôtel de ville"]
    B -->|aucune adresse| C["Utilisateur de la fiche imprimante"]
    C -->|personne| D["Adresse de messagerie de l'entité"]
```

## Ajouter l'adresse d'un contact, pas à pas

1. Ouvrez la fiche de l'imprimante et repérez son **Lieu** (par exemple *Hôtel de ville > État civil (1er étage)*).
   Cliquez sur l'icône **i** à côté du lieu pour l'ouvrir. Vous pouvez aussi passer par **Configuration →
   Intitulés → Lieux**.
2. Dans **Commentaires**, écrivez le contact **avec son adresse mail**. Vous pouvez écrire le nom, le téléphone,
   plusieurs personnes : seules les adresses mail sont prises.

   ![Le commentaire du lieu, avec l'adresse du contact](../images/courtoisie_lieu.png)

3. Cliquez sur **Sauvegarder**. C'est tout : la prochaine cartouche envoyée pour une imprimante de ce lieu préviendra
   ce contact.

**Quel lieu choisir ?**

- L'adresse sert à **tout un site** (l'accueil de la mairie, par exemple) : écrivez-la dans le **lieu principal**
  (*Hôtel de ville*). Tous ses sous-lieux en profitent.
- Un **service** a son propre contact : écrivez son adresse dans **son sous-lieu** (*État civil*). Elle passe
  avant celle du lieu principal.

> **À savoir**
> Modifier un lieu demande le droit GLPI sur les **Lieux**. Si le bouton **Sauvegarder** n'apparaît pas, demandez à
> votre administrateur d'ajouter l'adresse, ou de vous donner ce droit.

## Quand part-il ?

Le mail de courtoisie part dès que la commande est **transmise aux Achats**, par l'un ou l'autre chemin :

- à l'**envoi des demandes d'envoi** aux Achats ;
- par **Commander…** depuis Alertes toner (clic droit).

Dans les deux cas, la case **« Mail de courtoisie au client »** est **cochée d'avance** ; décochez-la seulement si le
client ne doit pas être prévenu. La fenêtre « Commander » affiche aussi, pour chaque imprimante, les adresses qui
recevront le mail et d'où elles viennent : c'est le moment de vérifier.

![La fenêtre « Commander » : destinataire de courtoisie et case à cocher](../images/commander_courtoisie.png)

Si l'imprimante a des sous-lieux (étages, services), choisissez d'abord **où livrer** dans *Lieu de livraison* :
c'est ce lieu qui donne l'adresse du mail de courtoisie. Il est repris automatiquement à la commande suivante.

Un même contact qui reçoit plusieurs cartouches en même temps reçoit **un seul mail**, qui les liste toutes.

Le mail part par la file d'envoi de GLPI : il arrive quelques instants après la commande, même pour une grosse
commande. Si la transmission aux Achats a échoué, il attend : il part au **Renvoyer aux Achats** réussi, une seule
fois — le client n'est pas prévenu deux fois. Un mail qui n'a pas pu partir est signalé dans le message de fin de
commande (« Échec d'envoi de 1 mail(s) de courtoisie ») : il n'est pas refait de lui-même.
