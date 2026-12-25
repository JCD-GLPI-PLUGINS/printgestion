---
title: Installation et mise à jour
parent: Guide administrateur
nav_order: 1
---

# Installation et mise à jour

## Prérequis

| Composant | GLPI 11 (branche `GLPI_11`) | GLPI 12 (branche `GLPI_12`) |
|---|---|---|
| GLPI | 11.0.x (la série 11.1 est refusée) | 12.0.x |
| PHP | 8.2 ou plus, extensions zip, mbstring, intl | 8.3 ou plus, mêmes extensions |
| Base | MariaDB 10.6 ou MySQL 8 (minimum de GLPI) | idem |
| GLPI Inventory | série 1.6, pour le module de collecte (validée 1.6.12) | série 1.7 (validée 1.7.0) |
| GLPI Agent (sondes) | 1.20 validée ; toute autre version est contrôlée avant d'être servie | idem |
| Facultatif | Plugin Gestion (bons de livraison signés), clés API GLS, identifiants MBE | idem |

Une version de GLPI Inventory plus récente que la version validée ne bloque rien. L'administrateur voit une note
bleue, et la carte *Santé de la configuration* dit « pas encore confirmée par un relevé ». La note disparaît dès
qu'une sonde a relevé des niveaux avec cette version (1.0.4).

## Installer

1. Récupérer l'archive de la dernière release (page *Releases* du dépôt), pour la bonne version de GLPI.
2. Copier le dossier dans `plugins/printgestion/` de GLPI.
3. **Configuration → Plugins** → Print Gestion → **Installer**, puis **Activer**.
4. Suivre la [mise en route](index.md#mise-en-route-dans-lordre).

L'installation crée les tables, les gabarits de mail, les notifications (inactives là où un destinataire doit d'abord
être choisi) et les tâches automatiques. Elle donne tous les droits du plugin au profil qui installe.

## Mettre à jour

Remplacer le dossier `plugins/printgestion/` par la nouvelle version, puis **Configuration → Plugins →
Mettre à jour**, puis **Activer**. Les données sont conservées ; les tables, colonnes et index nouveaux sont ajoutés.
Le plugin reste désactivé entre la copie des fichiers et « Mettre à jour ».

Après le passage en **1.0.3**, les sondes déjà installées gardent leur ancienne mise à jour mensuelle : leur ligne dit
« Ancien mécanisme ». Le script de sonde se pose depuis la fiche de chacune, une fois : voir
[Les sondes installées avant la 1.0.3](sondes.md#les-sondes-installées-avant-la-103). Une sonde qui a déjà le script
en reçoit la version nouvelle d'elle-même ; son lanceur, lui, se renouvelle avec **Reposer le script de sonde**.

Sur un GLPI déjà en 1.0.3, des fichiers plus récents de la même version complètent la base d'eux-mêmes, à la première
page ouverte : tables et colonnes nouvelles, notification des sondes en erreur, tâche des tickets automatiques,
gabarits de mail. La 1.0.4 n'ajoute ni table ni colonne ; ses gabarits des mails des sondes (un mail par entité)
remplacent d'eux-mêmes ceux qui n'ont jamais été modifiés. Chacune de ces reprises n'est faite qu'une fois par base : une notification ou une tâche que vous
supprimez ensuite n'est pas recréée chaque jour. Le journal `printgestion.log` dit si quelque chose n'a pas pu être
posé (droits de la base) ; ce qui a échoué est refait au contrôle suivant.

**Passage en 1.0.5.** « Mettre à jour » ajoute trois tables (clés des fichiers d'installation, liens partagés, TAG
renommés), quelques colonnes et la notification **Print Gestion - Code du lien d'installation**, active d'origine. À
savoir :
- les fichiers d'installation faits en 1.0.4 et encore valables marchent toujours ;
- toutes les sondes affichent « En attente du prochain passage » dans la colonne **Script de sonde** : elles reçoivent
  le script 5 d'elles-mêmes, en une heure environ. Rien à lancer sur les PC ;
- pour [partager un lien](installer-sonde.md#partager-un-lien-avec-le-client), les notifications par mail de GLPI
  doivent être activées.

**Passage en 1.0.6.** « Mettre à jour » ajoute douze colonnes et la notification **Print Gestion - Lien
d'installation**, active d'origine. À savoir :
- les alertes de papier encore ouvertes deviennent des informations au relevé suivant de l'imprimante, sans rien faire ;
- les lignes déjà terminées gardent leur ancienne nature ;
- les colonnes par défaut des Alertes toner sont mises à jour, une seule fois. Une vue choisie par une personne n'est
  pas touchée : elle ajoute elle-même **Tous les toners** et **Changé le** (bouton **Sélectionner les colonnes à
  afficher par défaut**, au-dessus du tableau) ;
- ces deux colonnes affichent « — » jusqu'au premier recalcul, que la mise à jour demande d'elle-même ;
- faire **Ctrl + F5** une fois dans le navigateur, pour prendre le nouveau tableau et le nouveau graphique.

**Passage en 1.0.7.** Rien de nouveau en base. Les modèles de mails jamais modifiés prennent la nouvelle présentation
d'eux-mêmes ; ceux que vous avez modifiés sont gardés. La carte **Modèles de mails** dit lesquels : voir
[Garder votre texte, ou reprendre celui du plugin](configuration.md#garder-votre-texte-ou-reprendre-celui-du-plugin).

**Passage en 1.0.8.** « Mettre à jour » ajoute une table et trois colonnes. Rien à régler :
- les tarifs à la page des contrats sont gardés ; ils se trouvent maintenant dans l'onglet **Coûts** du contrat ;
- le contrat du coût à la page se choisit tout seul, comme avant, tant que personne n'en
  [choisit un autre](../utilisateur/cout-page.md#plusieurs-contrats-en-cours) ;
- un forfait déjà saisi sur une imprimante reste compté. Pour le passer sur le contrat : le retirer de l'imprimante, puis
  l'[ajouter au contrat](../utilisateur/contrats.md#les-forfaits-mensuels-dun-contrat).

La 1.0.3 crée inactifs les réglages qui envoient quelque chose de nouveau : **tickets automatiques** (carte coupée) et
mail des **sondes en erreur** (réglage à Non, notification inactive). Les réglages de la carte *Fiabilité des alertes
et des envois* et de la carte *Facturation à la page* sont, eux, allumés d'origine : ils corrigent des comportements
(voir [Configuration](configuration.md)).

### Réappliquer une version sans changer de numéro

Une correction peut être publiée sous le même numéro de version : GLPI ne propose alors pas
« Mettre à jour ». Après avoir remplacé les fichiers, relancer l'installation en ligne de commande :

```bash
cd /var/www/html/glpi11   # ou glpi12
sudo -u www-data php bin/console plugin:install printgestion --username=glpi --force
sudo -u www-data php bin/console plugin:activate printgestion
```

`--force` rejoue l'installation sur la base existante : rien n'est perdu, les ajouts manquants sont posés.

## Désinstaller

**Configuration → Plugins → Désinstaller** supprime **toutes** les données du plugin (relevés, demandes, expéditions,
réglages). Les objets GLPI (imprimantes, contrats, cartouches, lieux) ne sont pas touchés. Exportez avant ce que
vous voulez garder.
