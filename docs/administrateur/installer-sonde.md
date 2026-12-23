---
title: "Installer une sonde : fichier ou lien"
parent: Guide administrateur
nav_order: 5
---

# Installer une sonde : fichier ou lien

**Où :** *Administration → Entités* → le client → onglet **Déploiement Agent**, carte **2. Télécharger
l'installeur**.

Une sonde, c'est GLPI Agent posé chez le client sur un PC qui reste allumé, sur le réseau des imprimantes. Depuis la
1.0.5, il y a deux façons de l'installer :

| Qui installe ? | Le geste |
|---|---|
| **Vous**, sur place ou à distance sur le PC | [Télécharger le fichier](#télécharger-le-fichier) |
| **Le client**, seul | [Partager un lien](#partager-un-lien-avec-le-client) : il reçoit un code par mail, puis télécharge |

Prenez toujours le fichier ou le lien dans l'entité **où sont les imprimantes** : la sonde y est rangée (voir
[Une sonde et ses entités](sonde-entite.md)).

## Ce que valent un fichier et un lien

| | Fichier téléchargé | Lien partagé |
|---|---|---|
| Durée | 7 jours | 7 jours, téléchargement compris |
| Nombre de PC | Un seul : le premier qui l'installe | Un seul : le premier qui l'installe |
| Coupure pendant l'installation | Relancer le même fichier, sur le même PC | Idem, ou télécharger de nouveau depuis le même lien |
| Protection | Aucune : à remettre à la bonne personne | Un code envoyé à l'adresse mail du client |
| Annuler | Non | Oui, à tout moment : la page et les fichiers déjà téléchargés ne marchent plus |

La fin est écrite dans la fenêtre d'installation : « Fichier valable jusqu'au …, pour un seul PC. » Si le TAG de
l'entité change, les fichiers et les liens faits avant sont **à refaire**.

## Télécharger le fichier

1. Cliquez **Windows**, **Linux** ou **macOS** : un seul fichier, rien à extraire.
2. Lancez-le sur le PC de la sonde :
   - Windows : double-clic, puis « Oui » quand Windows demande l'autorisation ;
   - Linux et macOS : dans un terminal, tapez `sudo sh` et un espace, glissez le fichier dans la fenêtre, puis
     Entrée.
3. Suivez la fenêtre : **Suivant**, puis **Installer** à la dernière page.

**Le fichier se vérifie d'abord.** Dès l'ouverture, avant toute question, il demande à GLPI s'il est encore bon. S'il
ne l'est plus, il le dit et s'arrête : rien n'est installé (voir
[Le fichier ou le lien ne marche plus](#le-fichier-ou-le-lien-ne-marche-plus)).

## Partager un lien avec le client

Les messageries bloquent souvent ce fichier en pièce jointe. Le lien l'évite.

1. Dans la carte **2. Télécharger l'installeur**, cliquez **Partager un lien…**.

   ![La fenêtre Partager un lien avec le client](../images/entite_partager_lien_fenetre.png)

2. Donnez l'**adresse mail du client** : elle reçoit le code qui débloque le téléchargement. Les **adresses des
   imprimantes** sont facultatives (une par ligne, une plage ou un réseau) : la fenêtre d'installation les propose
   d'avance.
3. **Envoyer le lien**. Le mail part tout de suite à cette adresse, avec le lien et sa date de fin. Le lien apparaît
   sous les boutons de téléchargement, avec **Copier le lien** pour le donner autrement.

   ![Le mail que reçoit le client](../images/lien_mail_envoi.png)

![La carte Télécharger l'installeur : les liens partagés et leur état](../images/entite_partager_lien.png)

> **Le lien ne s'affiche que pendant votre session**
> GLPI ne le garde pas. Perdu ? **Annuler**, puis en créer un autre.

**Le mail est-il parti ?** La ligne du lien le dit : « Mail envoyé le … ». Sinon elle donne la raison, avec le bouton
**Renvoyer** ; le lien, lui, reste bon.

**Le texte et le logo du mail** se changent dans GLPI, comme pour les autres mails du plugin :
[Changer le texte ou le logo d'un mail](configuration.md#changer-le-texte-ou-le-logo-dun-mail). Pour employer **votre
propre modèle** : [Choisir un autre modèle](configuration.md#choisir-un-autre-modèle-pour-les-mails-du-lien-dinstallation).

La liste montre les dix derniers liens, sur 30 jours :

| État | Ce que ça veut dire |
|---|---|
| **En attente, valable jusqu'au …** | Le client n'a encore rien téléchargé. |
| **Téléchargé le …, valable jusqu'au …** | Le fichier est parti, l'installation n'est pas faite. |
| **Installé sur … le …** | C'est fait. Le lien ne sert plus. |
| **Expiré le …** | Sept jours sont passés : créez un autre lien. |
| **Annulé le …** | Vous l'avez annulé. |
| **À refaire : le TAG de l'entité a changé** | Le fichier rangerait la sonde au mauvais endroit : créez un autre lien. |

**Annuler** coupe la page et les fichiers déjà téléchargés. La création, le premier téléchargement, l'installation et
l'annulation sont dans l'onglet **Historique** de l'entité.

**Le bouton est gris ?** La bulle dit pourquoi : les notifications par mail de GLPI sont coupées, la notification
**Print Gestion - Code du lien d'installation** est absente ou inactive (elle se règle dans *Configuration →
Notifications*), ou aucun fichier n'est prêt pour ce client.

**Droit :** le même que pour télécharger, *Collecte SNMP / Déploiement Agent → Lecture*.

## Ce que voit le client

1. **Il ouvre le lien sur le PC qui restera allumé**, puis clique **Recevoir mon code**. Le code part à l'adresse que
   vous avez donnée ; la page n'en montre que le début et la fin.

   ![La page du client : Recevoir mon code](../images/lien_client_debut.png)

2. **Il tape le code** : 6 chiffres, valables **15 minutes**, cinq essais. Rien reçu ? Regarder les courriers
   indésirables, puis **Recevoir un autre code** au bout d'une minute (dix codes au plus par lien).

   ![Le mail avec le code](../images/lien_mail_code.png)

   ![La page du client : saisie du code](../images/lien_client_code.png)

3. **Il télécharge.** La page reconnaît le système de son PC (Windows, Linux ou macOS) et met le bon fichier en premier ;
   les autres restent en dessous. Elle donne les étapes : garder le fichier si le
   navigateur le retient, l'ouvrir, accepter, **Suivant**, **Installer**. Le téléchargement reste ouvert une heure ;
   ensuite, un nouveau code suffit.

   ![La page du client : le téléchargement et les étapes](../images/lien_client_telechargement.png)

- Le **mot de passe administrateur** du PC peut être demandé : prévenez le client.
- Si Windows bloque le fichier, la page lui dit de ne changer **aucun réglage de protection** et de vous appeler.
- Sur un téléphone ou une tablette, pas de téléchargement : la page demande d'ouvrir le lien sur le PC.
- Une fois l'installation faite, la page le dit : « Vous n'avez plus rien à faire. »

## Le fichier ou le lien ne marche plus

Le fichier dit pourquoi dans une petite fenêtre, avec un seul bouton, **Fermer**.

![Un fichier d'installation expiré : la raison et quoi faire](../images/fichier_expire.png)

| Message | Pourquoi | Que faire |
|---|---|---|
| « Ce fichier a expiré le … » | Plus de 7 jours | En télécharger un nouveau, ou créer un nouveau lien |
| « Ce fichier a déjà servi le … : l'installation a été faite. » | L'installation est allée au bout | Rien : la sonde est dans GLPI |
| « Ce fichier est réservé au premier PC qui l'a lancé. » | Il a été lancé sur un autre PC avant | Un fichier ou un lien par PC |
| « Ce fichier a été relancé trop de fois sans aller au bout. » | Dix essais sur ce PC | Régler ce qui empêche l'installation, puis en refaire un |
| « Ce lien a été annulé. » | Quelqu'un l'a annulé dans GLPI | Créer un autre lien si besoin |
| « Ce fichier n'est plus à jour. » | TAG de l'entité changé, entité sans TAG, ou autre version de GLPI Agent depuis | Le télécharger de nouveau (avec un lien encore valable : depuis le même lien) |
| « GLPI ne reconnaît pas ce fichier (trop ancien ou supprimé). » | Fichier de plus de trois mois, ou d'un autre GLPI | En télécharger un nouveau |
| « Ce PC ne joint pas GLPI (…), ou GLPI est en maintenance. » | Réseau, proxy, pare-feu, mise à jour en cours | Vérifier la connexion, puis relancer **le même** fichier |

Une installation commencée avant la fin se termine : GLPI accepte encore son compte rendu pendant deux heures.

Un fichier fait avec la 1.0.4 et encore valable marche après la mise à jour, comme avant : une seule installation, sans
vérification à l'ouverture.

## Ce qui protège le lien

- **Rien n'est donné sans code vérifié.** Ouvrir le lien n'envoie rien et ne télécharge rien : un robot de messagerie
  qui le visite est sans effet.
- GLPI ne garde ni le lien ni le code, seulement leur empreinte. Le code n'est écrit dans aucun journal.
- Le fichier ne donne accès à aucune donnée de GLPI : il installe GLPI Agent pour ce client, sur un PC.
- La page dit au client : « Vous n'attendiez pas ce lien ? N'installez rien. »

## Ensuite

1. Dans l'onglet **Déploiement Agent**, vérifiez que la sonde apparaît (carte **3. Raccorder les imprimantes**).
2. [Raccordez les imprimantes](#raccorder-les-imprimantes).
3. Suivez la sonde : [Les sondes](sondes.md).

## Raccorder les imprimantes

Le raccordement relie les imprimantes du client à la sonde. S'il n'a pas été créé par l'installation, cliquez
**Nouveau raccordement** dans la carte 3 de l'onglet *Déploiement Agent*.

![Un raccordement : les cinq étapes, le journal et l'abandon dans le menu à gauche](../images/raccordement_menu.png)

Le menu à gauche donne les étapes (1.0.5). Une coche verte : l'étape est faite. Une étape grise s'ouvrira plus tard.

| Partie | Ce qu'on y fait |
|---|---|
| **1. Sonde** | Choisir la sonde du client. |
| **2. Adresses** | Donner les adresses des imprimantes, ou un réseau. |
| **3. Lieu, contrat** | Donner le lieu et le contrat des imprimantes. |
| **4. Découverte** | Lancer la recherche, voir ce que chaque adresse a répondu, **Terminer le raccordement**. |
| **5. Application** | Poser le lieu, le commentaire et le contrat sur les imprimantes trouvées. |
| **Journal** | Tout ce qui s'est passé, avec l'heure. |
| **Abandonner** | Arrêter ce raccordement. |

Le détail de chaque étape est dans la [documentation de
maintenance](../DOC_MAINTENANCE.md#déployer-glpi-agent-chez-un-client-windows-linux-macos).

## Préparer les installeurs (administrateur)

**Où :** Print Gestion → Collecte SNMP / Déploiement Agent → **Installeur GLPI Agent**. Les fichiers donnés aux clients
sont fabriqués avec les installeurs de cette page.

![La page Installeur GLPI Agent et son menu : Installeur, Réglages, PC sondes](../images/installeur.png)

| Partie | Ce qu'on y trouve |
|---|---|
| **Installeur** | Les fichiers officiels de GLPI Agent, récupérés et vérifiés par le serveur, et les prérequis. |
| **Réglages** | La version donnée aux sondes et leur mise à jour automatique. |
| **PC sondes** | Le type et le statut donnés aux PC des sondes dans le parc. |

Un technicien ne voit que la première partie.
