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
| GLPI Inventory | série 1.6, pour le module de collecte | série 1.7 |
| GLPI Agent (sondes) | 1.20 validée ; toute autre version est contrôlée avant d'être servie | idem |
| Facultatif | Plugin Gestion (bons de livraison signés), clés API GLS, identifiants MBE | idem |

## Installer

1. Récupérer l'archive de la dernière release (page *Releases* du dépôt), pour la bonne version de GLPI.
2. Copier le dossier dans `plugins/printgestion/` de GLPI.
3. **Configuration → Plugins** → Print Gestion → **Installer**, puis **Activer**.
4. Suivre la [mise en route](index.md#mise-en-route-dans-lordre).

L'installation crée les tables, les gabarits de mail, les notifications (inactives là où un destinataire doit d'abord
être choisi) et les tâches automatiques. Elle donne tous les droits du plugin au profil qui installe.

## Mettre à jour

Remplacer le dossier `plugins/printgestion/` par la nouvelle version, puis **Configuration → Plugins →
Mettre à jour**. Les données sont conservées ; les colonnes et index nouveaux sont ajoutés.

### Réappliquer une version sans changer de numéro

Pendant la bêta, une correction peut être publiée sous le même numéro de version : GLPI ne propose alors pas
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
