---
title: Configuration du plugin
parent: Guide administrateur
nav_order: 3
---

# Configuration du plugin

**Où :** Configuration → Plugins → Print Gestion (ou Configuration → Générale → onglet **Print Gestion**).
Les réglages sont rangés en huit onglets (1.0.5). Les bulles d’aide affichées à côté des champs expliquent leur rôle. Le bouton **Sauvegarder** est en bas à droite : il enregistre **tous les onglets**, pas seulement celui qui est ouvert.

![Les onglets de la configuration, ouverte sur Toner](../images/config_onglets.png)

| Onglet | Ce qu'on y règle |
|---|---|
| **Général** | [Santé de la configuration](#santé-de-la-configuration), [modules](#modules) |
| **Contrats** | Alertes de contrat, [contrats consommables inclus](#contrats-consommables-inclus) |
| **Toner** | [Seuils d'alerte](#seuils-dalerte), [écrans du module Toner](#écrans-du-module-toner), lecture des niveaux SNMP |
| **Envois** | [Anti-double-envoi](#anti-double-envoi), [fiabilité](#fiabilité-des-alertes-et-des-envois), [proposition automatique](#proposition-automatique-des-demandes-denvoi), fichier Gesconso |
| **Transporteurs** | [GLS, MBE, pages de suivi publiques](#transport) |
| **Notifications** | [Rôles et notifications](#rôles-et-notifications) |
| **Collecte** | [Collecte SNMP](#collecte-snmp), [relevé demandé au client](#relevé-demandé-au-client-imprimantes-sans-sonde), [tickets automatiques](#tickets-automatiques) |
| **Facturation** | [Facturation à la page](#coût-à-la-page--facturation-à-la-page) |

Un onglet sans réglage à montrer (module éteint) ne s'affiche pas.

## Santé de la configuration

![La carte Santé de la configuration](../images/admin_sante.png)

Onglet **Général**. La première carte vérifie la configuration et liste ce qui manque ou n'a jamais été confirmé par le réel :
notifications inactives, tâches automatiques arrêtées, inventaire GLPI désactivé, types de document absents… Chaque
point mène à l'écran où le corriger. **C'est la carte à ouvrir en premier** quand quelque chose ne marche pas.

Certains points se corrigent **d'un clic**, sans quitter la carte : enregistrer les tâches manquantes, créer la règle
d'affectation par TAG, **activer l'inventaire** de GLPI, **autoriser les fichiers xlsx**. Deux lignes suivent les
envois automatiques : les **envois programmés des compteurs** qui ne sont pas partis, et le **relevé demandé au
client** (demandes en attente, imprimantes sans contact). Une autre suit les **sondes** : mises à jour en échec,
sondes en erreur, sondes sans nouvelles depuis trois jours, sondes encore sur l'ancien mécanisme de mise à jour (voir
[Les sondes](sondes.md)). Une sonde que GLPI n'a pas encore reliée à son agent y figure sous le nom de son PC.

Depuis la 1.0.4, la carte signale aussi les PC qui appellent avec une **clé de sonde refusée** (« Adopter » sur la
fiche de leur sonde), ne compte plus dans l'« ancien mécanisme » une sonde dont le script attend son rattachement,
et dit pour GLPI Inventory « Actif, version … : pas encore confirmée par un relevé » tant qu'aucune sonde n'a relevé
de niveaux avec une version plus récente que la version validée. La ligne du journal du plugin dit comment il est
tourné (journaux circulaires de GLPI, tâche `circularlogs`).

## Modules

![Activation des modules](../images/admin_modules.png)

N'allumez que ce que vous utilisez : un module éteint n'a ni menu, ni onglet, ni tâche automatique.

| Module | Sert à |
|---|---|
| Gestion contractuelle | Tableau de bord et liste des contrats, tarifs à la page |
| Mise en service | Mettre une imprimante sous contrat en un écran |
| Gestion toner & expéditions | Alertes toner, demandes d'envoi, expéditions, onglet Alertes |
| Coût à la page | Écran Facturation et onglet de l'imprimante |
| Collecte SNMP / Déploiement Agent | Sondes chez les clients, raccordement des imprimantes |
| Référentiel Sage | Import des fichiers Sage |

## Seuils d'alerte

![Les seuils d'alerte](../images/admin_seuils.png)

| Réglage | Effet | Défaut |
|---|---|---|
| À surveiller sous (jours restants) | Un toner passe « à surveiller » | 30 jours |
| Critique sous (%) | Un toner passe « critique » sous ce niveau, tant que ses jours restants ne sont pas fiables (voir plus bas) | 15 % |
| Critique sous (jours restants) | … ou s'il lui reste moins de ces jours | 7 jours |
| Bientôt à commander sous (%) | Deux effets. À ce niveau ou en dessous, un toner sans jours restants fiables passe « à surveiller », à l'écran seulement. Et il est proposé, case décochée, quand on commande un autre toner de la même imprimante, s'il lui reste 60 jours au plus ou si ses jours restants ne sont pas connus ; un toner déjà en alerte est proposé quel que soit son niveau. De 0 à 60 ; 0 = les deux sont coupés | 25 % |
| Délai rappel (jours) | Une cartouche expédiée depuis ce délai et toujours pas posée est signalée (onglet Alertes, mail de rappel). Une commande toujours « En attente » après ce délai est signalée « Commande sans nouvelles » (onglet Alertes, toujours actif) | 7 jours |
| Alerte « toujours pas changée » | Active ou coupe ce signalement | Activée |
| Delta détection cartouche (%) | Hausse de niveau qui signifie « cartouche changée » ; l'estimation des jours restants repart de cette hausse | 20 % |
| Rendement par défaut (pages/cartouche) | Quand rien d'autre n'est connu. Ne donne jamais de jours restants : il aide seulement à repérer un niveau figé | 5 000 |

### Pourcentage ou jours restants ?

15 % de toner durent un mois chez un client, et un jour chez un autre. Les **jours restants** décident donc dès qu'ils
sont fiables : au moins deux semaines de relevés, et une consommation mesurée sur cette imprimante (la cartouche en
place ou ses précédentes). Le pourcentage n'est plus alors qu'un filet de sécurité, à 5 %.

**Avant 14 jours de relevés, aucun jour restant n'est montré** : la colonne dit « — », et seul le pourcentage décide.
Même chose, plus longtemps, tant que rien ne dit combien de pages fait ce consommable (développeur, tambour, kit).

| Toner | Jours restants | Statut |
|---|---|---|
| 15 % | 30 jours, fiables | À surveiller |
| 22 % | 7 jours | Critique |
| 5 % | 20 jours, fiables | Critique (filet de sécurité) |
| 15 % | Pas encore fiables (imprimante récente) | Critique |
| 20 % | Pas encore fiables (imprimante récente) | À surveiller, à l'écran seulement : ni mail, ni demande d'envoi automatique |

### Une imprimante à part

Ce sont des réglages **généraux**. Chaque imprimante peut avoir les siens : onglet **Seuils d'alerte** de sa fiche, ou
action *Seuils d'alerte de l'imprimante…* dans Alertes toner. Un champ vide garde le réglage général. Un pourcentage
saisi ici est **toujours respecté**, même quand les jours restants sont fiables.

![L'onglet Seuils d'alerte d'une imprimante](../images/imprimante_seuils.png)

- **Critique sous (jours)** : à augmenter si la livraison chez ce client prend plus de temps.
- **Pages par cartouche** : pour ses toners. Sert à estimer les jours restants après 14 jours de relevés, tant que la vraie
  consommation n'est pas mesurée.

## Anti-double-envoi

![Les réglages anti-double-envoi](../images/admin_antidoublon.png)

Un envoi en cours bloque **toujours** une nouvelle commande pour la même machine et le même toner, jusqu'à la pose ou
l'annulation. Deux verrous temporaires s'y ajoutent :

- **Garde après pose** : pendant N jours après la pose d'une cartouche, on ne recommande pas ;
- **Ticket récent** : un ticket ouvert récemment sur la machine bloque la commande (0 = désactivé).

Ces deux verrous sautent si le niveau mesuré passe sous le **seuil de contournement** (consommation anormale).

Un ticket ouvert par Print Gestion lui-même ([tickets automatiques](#tickets-automatiques)) ne compte pas comme
« ticket récent », sauf réglage contraire dans sa carte.

## Fiabilité des alertes et des envois

Onglet **Envois**, juste après l'anti-double-envoi. Chaque réglage corrige un
comportement : ils sont tous allumés, ou à leur valeur de correction, d'origine. Coupez-en un seulement pour retrouver
l'ancien comportement. Chaque champ a sa bulle **i**.

![La carte Fiabilité des alertes et des envois, réglages par défaut](../images/config_fiabilite.png)

**Estimation**

| Réglage | Effet | Défaut |
|---|---|---|
| **Toner sans pourcentage** | Un toner que l'imprimante ne chiffre pas (« WARNING », ou ses alertes « presque vide », « vide ») passe « à surveiller » ou « critique » et se commande comme les autres. Une alerte de l'imprimante ne compte pour un toner que si son code ou son libellé parle du toner : agrafes, kits ou bacs vides ne deviennent jamais un toner noir à commander. Coupé : il est ignoré. | Activé |
| **Une pose remet le toner à zéro** | Une pose détectée ou confirmée (« Marquer posée ») fait repartir le cycle de la cartouche, même sans hausse de niveau, et lève son « Ne plus alerter pendant… » (« Ne plus alerter jusqu'au remplacement » est levé dans tous les cas). Confirmée le jour même d'une pose détectée, c'est la même cartouche : le cycle part de la plus ancienne des deux. | Activé |
| **Estimation douteuse : ni mail ni proposition** | Un toner au niveau figé suspect, ou dont les relevés sont arrêtés, reste dans les alertes avec son marqueur, mais ne part ni dans le mail « toner bas » ni dans les demandes proposées : quelqu'un vérifie d'abord. | Activé |
| **Pose d'un toner sans pourcentage** | Toner que l'imprimante ne chiffre pas, cartouche livrée : quand l'imprimante ne le dit plus presque vide ni vide (inventaire ou relevé de la sonde fait après la livraison), la pose est constatée comme une hausse de niveau. Jamais avant la livraison. Sans effet si *Toner sans pourcentage* est coupé. | Activé |
| **Rendement couleur par défaut** | La même chose que *Rendement par défaut*, pour une cartouche cyan, magenta ou jaune : aide seulement à repérer un niveau figé. | 0 (= le rendement par défaut) |
| **Rendement du modèle (cycles mini)** | Imprimante sans mesure ni historique : rendement moyen des imprimantes du même modèle, dès ce nombre de cartouches mesurées. Donne des jours restants après 14 jours de relevés. 0 = jamais. | 2 |
| **Relevés arrêtés après (jours)** | Sans inventaire depuis ce délai, l'alerte le dit (« relevés arrêtés depuis N j ») et l'estimation continue au dernier rythme connu, en retirant les jours écoulés. Tant qu'un inventaire passe, ce sont les pages imprimées depuis le relevé qui comptent. 0 = jamais signalé. | 7 |

**Envois et suivi**

| Réglage | Effet | Défaut |
|---|---|---|
| **Pose avant l'envoi** | Cartouche posée alors que la commande est encore « En attente » : la commande est gardée, une alerte « Cartouche posée avant l'envoi » laisse la garder ou l'annuler. Coupé : la commande est close comme posée. | Activé |
| **Masquage borné des commandes** | « Ne plus alerter › Définitivement » refusé sur « Commande sans nouvelles », « Livraison en retard » et « Cartouche posée avant l'envoi » ; un masquage est levé si le toner devient critique (s'il ne l'était pas déjà au masquage). | Activé |
| **Masquage levé quand c'est réglé** | Une alerte masquée dont le problème est réglé perd son masquage : un nouveau problème sur la même expédition, imprimante ou sonde s'affiche. | Activé |
| **En attente de remplacement, au plus (jours)** | Durée maximale de « Ne plus alerter jusqu'au remplacement » (Alertes toner). Pendant l'attente, ce toner ne peut pas être commandé. Passé ce délai sans cartouche neuve constatée, l'alerte revient et le dit. De 15 à 365. La date limite est fixée au moment du geste : changer ce réglage ne touche pas les attentes déjà posées. | 90 |
| **« Renvoyer aux Achats » complet** | Après un renvoi réussi, les mails cochés à la commande (planification, courtoisie) partent, une seule fois. | Activé |
| **Courtoisie par la file de GLPI** | Les mails de courtoisie partent par la file des notifications (tâche `queuednotification`) et non pendant la page : une grosse commande ne s'arrête pas à mi-chemin. | Activé |
| **Livraison avant départ (jours)** | Un transporteur qui annonce une livraison plus de N jours avant le départ enregistré (ancien numéro recopié) : rien n'est constaté, l'expédition est signalée. | 1 |
| **Emplacement disparu (jours)** | Envoi en cours sur un emplacement absent de tous les inventaires de l'imprimante depuis N jours : rattaché à l'emplacement de même couleur qui l'a remplacé, sinon clos. L'emplacement qui reparaît remet le compte à zéro : un inventaire incomplet ne rattache ni ne clôt rien. 0 = jamais. | 14 |
| **Suivi public : colis par passage** | Colis lus sur les pages de suivi d'UPS et de GLS à chaque passage (10 à 2 000), les moins lus d'abord ; un numéro inconnu est relu de moins en moins souvent. | 150 |

## Contrats consommables inclus

![Types de contrat consommables inclus](../images/admin_consommables.png)

Choisissez les **types de contrat** GLPI qui incluent les cartouches. Une imprimante liée à un contrat **en cours** de
l'un de ces types a ses cartouches **sous contrat** (prix 0). Sinon elles sont **hors contrat** : le prix est à
saisir. **Sans type choisi, tout est hors contrat.**

## Rôles et notifications

![Rôles et notifications](../images/admin_roles.png)

Les mails du plugin sont des **notifications natives de GLPI** : modèle, activation et destinataires se règlent
dans *Configuration → Notifications*. Le plugin définit quatre **rôles** que l'on retrouve comme destinataires
(« Rôle … (Print Gestion) ») :

| Rôle | Reçoit |
|---|---|
| **Planification** (logistique) | Les cartouches à expédier (à chaque envoi aux Achats, demandes ou « Commander »), les rappels de pose |
| **Achats** | La commande, avec le fichier Gesconso joint |
| **Commercial** | Les alertes toner (un mail récapitulatif par passage), le suivi des colis, les relevés clients restés sans réponse |
| **Technicien** | Les alertes qu'on lui transfère (clic droit → *Transférer › Au technicien*) |

Pour chaque rôle : un **groupe GLPI**, ou des **utilisateurs** choisis un par un (interrupteur). La ligne *Adresses
résolues* montre à qui le mail partira vraiment. Le tableau **Notifications du plugin**, en dessous, liste chaque
envoi avec son état, son modèle et ses destinataires : un clic sur son nom ouvre la notification GLPI.

![Le tableau Notifications du plugin](../images/admin_notifications.png)

Le **mail de courtoisie** au client n'a pas de rôle : il part au contact de chaque imprimante, trouvé dans le
commentaire de son lieu (voir [Clients, lieux et cartouches](referentiel.md#les-lieux)). Planification et
courtoisie partent de la même façon par les deux chemins de commande (envoi des demandes, « Commander »), cases
cochées d'avance. Les choix cochés sont gardés avec la commande : si sa transmission aux Achats a échoué, ces mails
partent au « Renvoyer aux Achats » réussi, une seule fois. La courtoisie passe par la file des notifications de GLPI
(quelques instants après la commande).

### Les mails d'une commande : qui reçoit quoi

| Notification GLPI | Destinataires à l'installation | À quoi elle sert |
|---|---|---|
| **Print Gestion - Commande aux Achats** | Rôle Achats, auteur de la commande | La commande, fichier Gesconso joint. C'est elle qui fait travailler les Achats : à garder active. |
| **Print Gestion - Cartouche à expédier (planification)** et **… envoi groupé** | Rôle Planification, auteur de la commande | Prévenir la personne qui prépare le colis, si ce n'est pas celle qui reçoit la commande. |
| **Print Gestion - Courtoisie client** | Contact des imprimantes | Prévenir le client que sa cartouche arrive. |

Les destinataires se changent dans l'onglet **Destinataires** de chaque notification (rôles du plugin, auteur de la
commande, ou n'importe quel utilisateur, groupe ou profil GLPI). Pour **couper** un mail, mettez **Activé** à
**Non** : sa case est alors grisée dans la fenêtre « Commander » et sur l'écran d'envoi, avec la raison, et rien
n'est signalé à l'envoi. Si ce sont les Achats qui font partir les colis, « Cartouche à expédier » leur ferait
recevoir la même commande deux fois : désactivez-la.

> **Regroupement**
> Le plugin n'envoie jamais de rafale : une commande de plusieurs cartouches fait **un** mail (liste plafonnée,
> détail dans l'Excel joint), et un contact qui reçoit plusieurs cartouches reçoit **un** mail de courtoisie.

Deux mails partent au client à qui vous donnez un **lien d'installation**, à l'adresse saisie en créant le lien. Ils n'ont
ni rôle ni destinataire à choisir :

| Notification GLPI | Ce qu'elle envoie |
|---|---|
| **Print Gestion - Lien d'installation** (1.0.6) | Le lien, dès que vous cliquez **Envoyer le lien** |
| **Print Gestion - Code du lien d'installation** (1.0.5) | Le code à 6 chiffres, quand le client le demande |

Notification du code coupée : plus de lien à partager, le bouton est gris et le dit. Voir
[Installer une sonde](installer-sonde.md#partager-un-lien-avec-le-client).

### Changer le texte ou le logo d'un mail

1. Dans **Notifications du plugin**, cliquez le mail à changer : sa notification GLPI s'ouvre.
2. Onglet **Gabarits** : ouvrez le modèle, puis sa traduction (onglet **Traductions de modèle**).
3. Changez le texte dans l'éditeur.
4. Pour le logo, cliquez dans la **case vide à gauche du titre**, insérez l'image, puis réglez sa taille.
5. Gardez les **balises** entre `##` : GLPI les remplace. Pour le mail du lien, `##printgestion.link##` (le lien),
   `##printgestion.client##` (le client) et `##printgestion.expires##` (la date de fin).

![Le modèle du mail du lien](../images/lien_mail_modele.png)

Tous les mails ont la même présentation, neutre : ni logo ni nom de société (1.0.7). Le logo s'ajoute dans chaque modèle
où vous le voulez.

### Garder votre texte, ou reprendre celui du plugin

![La carte Modèles de mails](../images/admin_carte_modeles_mail.png)

La carte **Modèles de mails** (réglages du plugin, onglet **Notifications**, en bas) montre chaque modèle. Cliquez son
nom pour l'ouvrir dans GLPI.

| État | À la mise à jour du plugin |
|---|---|
| **À jour** | Le modèle suit le texte du plugin. |
| **Modifié, texte conservé** | Votre modèle est gardé, tel quel. |

**Reprendre le nouveau modèle** remplace votre texte par celui du plugin. Votre texte et votre logo sont alors perdus dans
ce modèle : copiez-les avant, si vous voulez les remettre.

### Choisir un autre modèle pour les mails du lien d'installation

![Les deux listes : modèle du mail du lien, modèle du mail du code](../images/admin_modeles_mail.png)

1. *Configuration → Notifications → Modèles de notifications* : ouvrez **Print Gestion - Lien d'installation** (ou
   **Print Gestion - Code du lien d'installation**), puis **Actions → Clôner**.
2. Ouvrez la copie : donnez-lui un nom, puis changez son texte dans l'onglet **Traductions de modèle**.
3. Dans les réglages du plugin, onglet **Notifications**, choisissez-la dans **Modèle du mail du lien** ou **Modèle du
   mail du code à 6 chiffres**, puis **Sauvegarder**.

Le modèle doit garder sa balise : `##printgestion.link##` pour le lien, `##printgestion.code##` pour le code. Sans elle, le
client ne recevrait ni lien ni code : le plugin refuse le modèle et dit pourquoi.

Pour revenir au mail d'origine, choisissez de nouveau le modèle **Print Gestion - …** dans la liste.

Les **compteurs programmés** (Coût à la page → Envois programmés) n'ont pas de rôle non plus : chaque envoi a ses
propres destinataires. Une adresse qui n'est pas celle d'un utilisateur GLPI ne reçoit le fichier joint que si
*Configuration → Notifications → Configuration des notifications* autorise les documents pour les utilisateurs
anonymes.

## Écrans du module Toner

Deux cases, cochées d’origine, décident de ce que **tout le monde** voit dans Gestion toner & expéditions :

| Case | Effet si elle est décochée |
|---|---|
| **Onglet « Alertes »** | L'onglet et sa pastille disparaissent pour tout le monde. Les mails de rappel ne changent pas. |
| **Bouton « Commande du jour »** | Le bouton disparaît des Alertes toner. « Commander… » sur les lignes cochées reste. |

L'onglet **Demandes d'envoi** suit, lui, la proposition automatique ci-dessous.

Ce qui est allumé ici, chaque utilisateur peut ensuite le masquer **pour lui-même** : son nom en haut à droite → *Mes
préférences* → onglet **Print Gestion**
([guide utilisateur](../utilisateur/index.md#choisir-ce-que-vous-affichez)). Il n'y trouve que ces trois écrans, et
seulement ceux qui sont allumés et que ses droits lui montrent. Masquer n'est pas un droit : rien n'est retiré aux
autres.

## Proposition automatique des demandes d'envoi

![Proposition automatique](../images/admin_proposition.png)

**Coupée** (par défaut) : il n'y a qu'un chemin de commande, « Commander… » et la « Commande du jour » depuis Alertes
toner ; l'onglet **Demandes d'envoi** et l'action « Mettre en demande d'envoi… » ne sont pas montrés (sauf s'il reste
une demande en cours). **Activée** : chaque heure, le plugin crée lui-même les demandes pour les toners critiques, une
par client et par site ; l'onglet et l'action reviennent. Il ne reste qu'à valider.

À savoir avant d'activer : une ligne proposée **bloque** la commande directe de sa cartouche jusqu'à son export ou son
annulation. Le travail passe des Alertes aux Demandes : n'activez qu'une fois le circuit d'export vers les Achats en
place.

## Transport

- **Suivi GLS** : identifiant client et secret de l'API GLS. Avec des clés valides, les expéditions GLS passent
  seules à « en transit » puis « livrée ». Bouton **Tester la connexion**.
- **MBE** : identifiants de l'intermédiaire de transport (test de connexion seulement pour l'instant).
- **Pages de suivi publiques (UPS, GLS)** : en complément, le plugin lit les pages de suivi publiques comme le
  ferait le destinataire.
- **Liaison avec le plugin Gestion** : un bon de livraison signé fait passer l'expédition à « livrée ».

## Collecte SNMP

![Collecte SNMP](../images/admin_collecte.png)

**Imprimante muette après (jours)** : au-delà, une imprimante sans nouvelle relève est comptée « sans relevé ». Une
imprimante suivie à la main (relevés saisis) a son propre délai : 35 jours, pour qu'un relevé par mois suffise.

**Bourrage ou capot : alerte après (h)** (1.0.6) : 24 heures par défaut, 720 au plus. Le client s'en occupe
d'habitude dans la journée ; dégagé avant, il n'y a pas d'alerte.

**Imprimante bloquée : alerte après (h)** : pour une pièce absente ou un message critique que Print Gestion ne
connaît pas. 4 heures par défaut, 720 au plus.

En deçà de ces délais, la situation reste dans l'historique de l'imprimante (onglet *Erreurs et alertes*). Une panne ou
un entretien dû alerte tout de suite. Le papier, le bac de sortie plein et la pause n'alertent jamais
([le détail](../utilisateur/alertes.md#alerte-ou-information-)).

Les réglages des sondes elles-mêmes (version servie, mise à jour automatique des nouvelles sondes) sont sur la page
**Installeur GLPI Agent** du module, partie **Réglages** ; le suivi de chacune, sur la page [Les sondes](sondes.md). Le rythme du relevé
des erreurs des imprimantes (toutes les heures par défaut) se règle par client, dans l'onglet *Déploiement Agent* de
l'entité ([Les sondes](sondes.md#le-relevé-des-erreurs-des-imprimantes)) ; le mail des sondes en erreur, dans
*Configuration → Inventaire → Agent cleanup* ([Être prévenu](sondes.md#être-prévenu-dune-sonde-en-erreur)). Le
déploiement des sondes est dans [Installer une sonde](installer-sonde.md), et en détail dans la
[documentation de maintenance](../DOC_MAINTENANCE.md).

### Raccordement sans saisie

La case **Raccordement sans saisie** est cochée par défaut. Quand une sonde est installée sans qu'aucune adresse
d'imprimante soit saisie dans la fenêtre d'installation, GLPI déclare de lui-même le réseau du PC de la sonde (254
adresses, communauté SNMP « public » si rien n'a été saisi), crée le raccordement et lance la découverte. Si GLPI ne
connaît pas encore l'adresse du PC à ce moment-là, c'est fait dans les minutes qui suivent son premier inventaire.

Jamais un réseau public ; jamais une carte virtuelle (Hyper-V, VMware, VPN) si une vraie carte existe ; rien si la sonde
a déjà un raccordement. Coupé : sans adresse saisie, rien n'est créé, le raccordement reste à faire dans l'assistant.

### Sondes : n'importer que les imprimantes

Une sonde balaie le réseau de son client, parfois 254 adresses : tout ce qui y répond pourrait entrer dans le parc
(PC sans agent, téléphones, box, switches, NAS). La case **Sondes : importer uniquement les imprimantes** est cochée par
défaut : ce qu'une sonde trouve en balayant le réseau n'entre dans GLPI **que si c'est une imprimante**.

- C'est une règle d'import de GLPI, **« Print Gestion — sondes : seulement les imprimantes »**, placée en tête de
  *Administration → Règles → Règles d'import et de liaison des équipements* et tenue par le plugin : ne la modifiez
  pas. Sous la case, une ligne dit si elle est en service ; si quelqu'un l'a désactivée, modifiée, déplacée ou
  supprimée, le bouton **Remettre la règle en état** la répare (même constat dans la santé de la configuration).
- **Pas concernés** : un agent installé autrement que par Print Gestion (il importe tout, comme avant), l'inventaire
  du PC sonde lui-même, et le relevé des équipements déjà dans GLPI. **Rien n'est supprimé** : ce qu'une sonde a créé
  avant reste dans le parc ; mettez à la corbeille ce qui ne sert à rien, la sonde ne le recréera pas.
- Ce qui a été écarté se voit dans *Administration → Inventaire → Équipements refusés* ; à l'étape 4 d'un
  raccordement, l'adresse est classée « Répond, mais ce n'est pas une imprimante : non importé dans GLPI ».
- Pour faire entrer quand même un équipement trouvé par une sonde : ajoutez-le à la main, ou installez-lui son propre
  agent. Décocher la case fait de nouveau tout importer, chez tous les clients.

Une **sonde**, pour cette règle, est un agent que le plugin utilise : celui d'un raccordement, ou celui d'une tâche
de collecte créée par Print Gestion. Un agent installé autrement n'en est jamais une, même s'il fait de la découverte
réseau.

Depuis la 1.0.4, la page **Sondes**, ses alertes et les onglets de sonde de la fiche *Agent* comptent aussi un agent
qui a une clé de sonde ou qui collecte au moins une imprimante. La règle d'import et le type « Sonde imprimantes » du
PC gardent la règle ci-dessus.

### Reconnaître un PC sonde dans le parc

Le PC qui porte une sonde est un ordinateur comme un autre dans GLPI. Pour le distinguer des ordinateurs
inventoriés, **il n'y a rien à régler** : chaque PC sonde (le PC d'un agent que le plugin utilise, voir plus haut)
reçoit de lui-même le type **« Sonde imprimantes »**. Dans
*Parc → Ordinateurs*, la colonne **Type** les montre, et un filtre sur ce type les isole.

Sur la fiche de l'ordinateur, un bandeau « PC sonde Print Gestion » mène à la sonde. Son **inventaire est allégé** :
matériel, système et réseau sont gardés, les logiciels ne sont plus importés (ceux déjà enregistrés partent au prochain
inventaire). Un ordinateur qui porte déjà un statut choisi par quelqu'un n'est jamais modifié d'office : c'est
peut-être un poste inventorié pour lui-même. Pour le traiter en sonde, ouvrez la sonde et cliquez **Marquer ce PC
comme sonde**.

Facultatif : *Collecte SNMP → Installeur GLPI Agent*, partie **PC sondes**, pour leur donner aussi un
statut (« Installé », par exemple).

### Relevé demandé au client (imprimantes sans sonde)

Onglet **Collecte**, carte **Relevé demandé au client**, **coupée par défaut** : aucun mail ne part chez un client sans que vous l'ayez
voulu.

| Réglage | Effet |
|---|---|
| **Activé** | Le plugin écrit au contact de chaque imprimante sous contrat que ni une sonde ni personne ne relève. |
| **Demander un relevé tous les (jours)** | Délai depuis le dernier relevé (ou la dernière demande) avant un nouveau mail. 30 par défaut. |
| **Sans réponse après (jours) : prévenir** | Passé ce délai, la notification « Relevé client sans réponse » part, avec la liste des clients à appeler. 7 par défaut. |
| **Jour du mois des demandes** | 0 (par défaut) : la demande part dès que l'intervalle est écoulé. De 1 à 28 : elle part à partir de ce jour du mois, une fois par échéance, au premier passage de la tâche en semaine — le 25, les compteurs arrivent avant la facturation. |

- Le contact est celui du mail de courtoisie : adresses du commentaire du lieu, sinon utilisateur de la fiche
  imprimante, sinon messagerie de l'entité. Sans contact, l'imprimante est signalée tout de suite « à appeler ».
- Les personnes prévenues sont les destinataires de la notification **Print Gestion - Relevé client sans réponse**
  (rôle Commercial à la création) : ajoutez qui vous voulez dans *Configuration → Notifications*.
- Les mails partent en journée, du lundi au vendredi, 100 au plus par jour. **Un seul mail par contact** : toutes
  ses imprimantes à relever ce jour-là, avec un seul lien.
- La page de saisie du client s'ouvre **sans compte GLPI** : GLPI doit être joignable depuis Internet à son « URL de
  l'application ». Elle liste les imprimantes du mail : celles que le client laisse vides restent à saisir, sur le même
  lien, jusqu'à la demande suivante.
- Un relevé reçu avec une anomalie (compteur en baisse, couleur sans total…) part dans le mail « Relevés clients à
  suivre », une fois : à vérifier avant de facturer.

### Tickets automatiques

Onglet **Collecte**, carte **Tickets automatiques** (module Collecte SNMP / Déploiement Agent allumé),
**coupée par défaut**. Allumée, elle ouvre d'elle-même un ticket GLPI pour ce qui demande quelqu'un : la file des
techniciens l'a avant que le client n'appelle, avec les délais (SLA, OLA) de sa catégorie.

![La carte Tickets automatiques : les six sortes de problèmes, leur case et leur délai](../images/config_tickets_auto.png)

1. Allumez **Créer les tickets automatiquement**.
2. Pour chaque sorte de problème, choisissez s'il fait un ticket (colonne *Ticket*) et au bout de combien de temps
   (colonne *Créé* : tout de suite, après 15 ou 30 minutes, après 1, 2, 4, 8, 24 ou 48 heures).
3. Choisissez le **Type**, la **Catégorie**, l'**Urgence** et le **Groupe chargé** des tickets.
4. **Sauvegarder** en bas de la page.

| Sorte | Ce que c'est | Ticket | Créé |
|---|---|---|---|
| **Imprimante : intervention demandée** | Panne ou appel au technicien signalé par l'imprimante ; à cause du papier seulement, après 48 heures | Oui | tout de suite |
| **Imprimante : entretien dû** | Kit, unité de fusion, tambour ou bac de récupération à changer, quand son niveau n'est pas suivi par les alertes toner | Non | après 24 heures |
| **Imprimante bloquée** | Bourrage ou capot ouvert, pièce absente, au-delà de leur délai d'alerte ; ce délai-ci s'y ajoute. Jamais pour le papier | Oui | tout de suite |
| **Imprimante qui ne remonte plus** | Plus d'inventaire réseau alors que sa sonde contacte GLPI | Non | tout de suite |
| **Sonde en erreur** | « Erreur rencontrée » : installation, script, GLPI Agent, mise à jour, relevé | Oui | après 2 heures |
| **Sonde sans contact** | GLPI Agent de la sonde ne contacte plus GLPI depuis le délai « muette » | Oui | tout de suite |

| Réglage | Effet | Défaut |
|---|---|---|
| **Type** | Incident ou Demande | Incident |
| **Catégorie** | Catégorie ITIL du ticket : ses délais et sa file s'appliquent comme à un ticket saisi à la main | aucune |
| **Urgence** | Urgence du ticket | Moyenne |
| **Groupe chargé** | Groupe attribué au ticket | aucun |
| **Résoudre quand la panne disparaît** | Plus rien de signalé : le ticket est résolu (« Résolu automatiquement par Print Gestion ») s'il n'a reçu ni suivi ni tâche d'un technicien ; sinon un suivi le dit, et le technicien conclut | Activé |
| **Ces tickets bloquent les commandes de toner** | Allumé, un ticket ouvert par Print Gestion compte comme « ticket récent » et retient la commande d'une cartouche | Coupé |
| **Tickets créés par passage, au plus** | Une coupure qui touche tout un site ne fait pas cent tickets d'un coup : les suivants partent aux passages suivants | 20 (1 à 200) |

- **Un ticket par imprimante ou par sonde, et par épisode.** Un problème de plus pendant l'épisode s'ajoute en suivi,
  jamais un second ticket. Le ticket est lié à l'imprimante (ou à l'ordinateur de la sonde) et donne le lien pour
  l'ouvrir dans GLPI.
- Un ticket résolu ou supprimé à la main pendant que le problème dure n'en fait pas naître un autre : l'épisode reste
  le même jusqu'à ce que le problème disparaisse.
- Rien n'est mis au nom de l'utilisateur connecté, même quand la tâche tourne pendant sa page (mode GLPI) : ni
  rédacteur, ni auteur des suivis et de la solution, ni assignation. Un champ obligatoire du gabarit de ticket ne
  bloque pas la création.
- Le contrôle passe toutes les cinq minutes (tâche `PrintgestionAutoTickets`, voir [Tâches automatiques](taches.md)).

### Une imprimante déjà saisie à la main

Une imprimante créée à la main (fiche GLPI, ou *Mise en service*) puis trouvée par une sonde n'est **pas en double** :
GLPI reprend la fiche qui porte **le même numéro de série** (règle native *Printer update (by serial)*, dans
Administration → Règles → Règles d'import et de liaison des équipements : à laisser active). Majuscules et minuscules
ne comptent pas ; la fiche peut être dans une autre entité ou à la corbeille.

- **Ce qui a été saisi reste** : nom, lieu (donc le lieu de livraison), modèle (donc les cartouches compatibles),
  fabricant, numéro d'inventaire et contact. Sans le plugin, GLPI les remplaçait par ceux de l'imprimante au premier
  passage de la sonde. Ils sont protégés par des **verrous natifs** de GLPI ; pour accepter la valeur de la sonde,
  levez le verrou sur la fiche de l'imprimante.
- **Ce que la sonde ajoute** : réseau, compteurs de pages, niveaux des consommables, firmware.
- **Sans numéro de série**, la sonde ne retrouve pas la fiche et en crée une seconde. L'onglet *Imprimantes
  collectées* liste les imprimantes saisies à la main sans numéro de série : complétez-les avant de raccorder la sonde.

Ce que fait la sonde selon la fiche qu'elle trouve :

| Fiche déjà dans GLPI | Ce qui se passe |
|---|---|
| Même numéro de série, saisie à la main | Fiche reprise, pas de doublon ; la saisie reste, la sonde complète |
| Déjà remontée par une sonde | Mise à jour de la même fiche ; un champ modifié à la main ensuite est verrouillé par GLPI |
| Même numéro, dans une autre entité | Fiche reprise, elle reste dans son entité ; le raccordement la classe « Dans une autre entité » et dit quoi faire : déplacer la sonde, relever quand même, ou la ramener si elle est arrivée avec le raccordement ([Une sonde et ses entités](sonde-entite.md)) |
| Même numéro, à la corbeille | Fiche reprise mais toujours à la corbeille, donc sans relevé ; le raccordement propose **Restaurer** |
| Même numéro sur deux fiches, l'une à la corbeille | La fiche active est mise à jour, l'ancienne reste à la corbeille (filtre des découvertes allumé) ; **Restaurer** est refusé, ce serait un doublon |
| Sans numéro de série, ou un numéro différent (faute de frappe) | Pas reconnue : **seconde fiche créée**, le seul cas de doublon |
| Deux fiches avec ce numéro | Une seule est reprise ; *Imprimantes collectées → Numéros de série en double* les liste, à corriger |

## Coût à la page : facturation à la page

La carte **Facturation à la page** apparaît quand la case **Coût à la page** est cochée dans
**Activation des modules**. Elle regroupe les réglages qui protègent une facture. Ce que l'écran Facturation en montre est dans le [guide utilisateur](../utilisateur/cout-page.md).

![La carte Facturation à la page, réglages par défaut](../images/config_facturation.png)

| Réglage | Effet | Défaut |
|---|---|---|
| **Relevé sans compteur couleur : prendre le relevé complet le plus proche** | Imprimante couleur : un relevé qui n'a qu'un total ferait passer toutes ses pages en N&B, puis en couleur le mois suivant. Il est écarté, la ligne est signalée. | Activé |
| **Compteur remis à zéro : compter les pages de part et d'autre** | Carte remplacée, compteur réinitialisé : les pages d'avant et d'après la chute s'additionnent au lieu de 0. Un ou deux relevés incohérents d'affilée (faute de frappe) sont écartés, le dernier de la période jugé avec ceux du mois suivant ; au-delà de deux, c'est une vraie chute. Toujours signalé. | Activé |
| **Compteur couleur obligatoire pour une imprimante couleur** | Relevé manuel et page du client : un total sans compteur couleur est refusé sur une imprimante couleur. | Activé |
| **Imprimante changée de client : couper la période** | Chaque client reçoit les pages de ses jours, d'après l'historique de l'imprimante (transfert, changement d'entité). | Activé |
| **Forfaits mensuels au prorata des jours** | Mois entier = 1 mois ; mois entamé = jours couverts / jours du mois, seulement les jours où un contrat est en cours. Coupé : chaque mois entamé compte pour un mois, une seule fois même sur une période coupée en parties. | Activé |
| **Montrer les imprimantes à vérifier, même sans page** | Le filtre « qui ont imprimé » ne cache plus une imprimante non relevée sur la période, ou dont le relevé a été écarté : elle reste, signalée, avec la date de son dernier relevé. | Activé |
| **Saut anormal : fois le rythme habituel** | Pages de la période au-delà de ce nombre de fois le rythme des 90 jours d'avant : ligne signalée « saut anormal ». 0 = pas de détection. | 5 |
| **Saut anormal : au moins (pages)** | En dessous, jamais de saut signalé : une petite imprimante qui double son volume n'est pas une erreur. | 1 000 |
| **Envois programmés en retard : périodes rattrapées par passage** | Une tâche arrêtée plusieurs mois envoie ensuite chaque période manquée, la plus ancienne d'abord. 0 = seulement la dernière période. | 12 (0 à 60) |

Enregistrer ces réglages refait les chiffres de la Facturation au prochain affichage. Le module Coût à la page coupé,
la carte disparaît et ses réglages restent tels quels.
