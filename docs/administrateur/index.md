---
title: Guide administrateur
nav_order: 3
has_children: true
permalink: /administrateur/
---

# Guide administrateur

Ce guide s'adresse à la personne qui **installe**, **règle** et **ouvre les droits** de Print Gestion. Il suppose
de connaître GLPI (profils, entités, lieux, notifications, actions automatiques).

## Mise en route, dans l'ordre

| Étape | Où | Détail |
|---|---|---|
| 1. Installer et activer le plugin | Configuration → Plugins | [Installation et mise à jour](installation.md) |
| 2. Ouvrir les droits aux profils | Administration → Profils → onglet Print Gestion | [Droits](droits.md) |
| 3. Allumer les modules utiles | Configuration → Print Gestion | [Configuration](configuration.md#modules) |
| 4. Déclarer les clients et leurs lieux | Entités, Lieux | [Clients, lieux et cartouches](referentiel.md) |
| 5. Déclarer les cartouches et leurs modèles | Gestion → Cartouches, ou tout un catalogue par Print Gestion → Référentiel Sage → Import du référentiel | [Clients, lieux et cartouches](referentiel.md#les-cartouches), [Importer les consommables compatibles](referentiel.md#importer-les-consommables-compatibles-dun-fournisseur) |
| 6. Choisir les types de contrat « consommables inclus » | Configuration → Print Gestion | [Configuration](configuration.md#contrats-consommables-inclus) |
| 7. Choisir qui reçoit les mails | Configuration → Print Gestion → Rôles & notifications | [Notifications](configuration.md) |
| 8. Vérifier les tâches automatiques | Configuration → Actions automatiques | [Tâches automatiques](taches.md) |
| 9. Déployer les sondes chez les clients | Print Gestion → Collecte SNMP / Déploiement Agent, depuis l'onglet *Déploiement Agent* de l'entité des imprimantes | [Installer une sonde](installer-sonde.md) (fichier, ou lien pour le client), [doc de maintenance](../DOC_MAINTENANCE.md) pour le détail, puis [Les sondes](sondes.md) pour leur suivi ; sonde dans la mauvaise entité : [Une sonde et ses entités](sonde-entite.md) |
| 10. Lire la carte « Santé de la configuration » | Configuration → Print Gestion | [Configuration](configuration.md) |

La carte **Santé de la configuration**, en haut de la configuration du plugin, vérifie tout cela pour vous et dit ce
qui manque.

## Les pages de ce guide

- [Installation et mise à jour](installation.md)
- [Droits par profil](droits.md)
- [Configuration du plugin](configuration.md)
- [Clients, lieux et cartouches](referentiel.md)
- [Installer une sonde : fichier ou lien](installer-sonde.md)
- [Les sondes : mise à jour et relevé d'état](sondes.md)
- [Une sonde et ses entités](sonde-entite.md)
- [Tâches automatiques](taches.md)
- [Dépannage](depannage.md)
