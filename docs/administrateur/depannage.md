---
title: Dépannage
parent: Guide administrateur
nav_order: 7
---

# Dépannage

## Par où commencer

1. **La carte « Santé de la configuration »** (en haut de la configuration du plugin) : elle liste ce qui manque et
   mène à l'écran où le corriger.
2. **Le journal du plugin** : `files/_log/printgestion.log` dans GLPI. Chaque calcul, envoi, refus et erreur y est
   écrit, avec sa durée.
3. **Le journal PHP de GLPI** : `files/_log/php-errors.log`.

## Les cas les plus courants

| Symptôme | Cause probable | Que faire |
|---|---|---|
| Aucun mail ne part | Notifications GLPI désactivées, notification du plugin inactive, rôle sans destinataire | Configuration → Notifications (suivi activé) ; tableau *Notifications du plugin* (état, destinataires) |
| Le mail de courtoisie ne part pas | Aucune adresse dans le commentaire du lieu, ni utilisateur sur l'imprimante, ni adresse de l'entité | Ajouter l'adresse dans le lieu : [Clients, lieux et cartouches](referentiel.md#les-lieux) |
| Alertes toner vides | Pas de relevé (sondes muettes), tâches automatiques arrêtées | Compteur *Sans relevé* ; Configuration → Actions automatiques ; cron système |
| « Premier calcul des alertes en cours » qui ne finit jamais | 1.0.1, ou 1.0.2 d'avant le 24/11/2026, sur un parc où aucun niveau de toner n'est encore lu : chaque calcul finissait vide et l'écran en redemandait un | Mettre à jour en 1.0.2 : l'écran affiche « Aucune alerte pour l'instant » et la date du calcul |
| Une tâche ou un écran paraît lent | Tâches en mode « GLPI » (elles ne passent qu'à la navigation), ou calcul en cours | Carte *Santé de la configuration* : « Passer les tâches en mode CLI » ; durée de chaque passage : onglet **Journaux** de l'action automatique ; [Tâches automatiques](taches.md) |
| « Réf. non résolue » | Modèle absent, cartouche non compatible ou non liée à l'emplacement | [Les cartouches](referentiel.md#les-cartouches) ; pour tout un catalogue, [l'import des consommables compatibles](referentiel.md#importer-les-consommables-compatibles-dun-fournisseur) |
| Deux fiches pour la même imprimante après le passage d'une sonde | La fiche saisie à la main n'avait pas de numéro de série, ou un autre que celui de l'imprimante | Garder la bonne fiche, supprimer l'autre, corriger le numéro de série : [Une imprimante déjà saisie à la main](configuration.md#une-imprimante-déjà-saisie-à-la-main) |
| Un PC, un switch ou une box croisé par une sonde n'arrive pas dans GLPI | Voulu : les sondes n'importent que les imprimantes (1.0.2) | *Administration → Inventaire → Équipements refusés* ; [Sondes : n'importer que les imprimantes](configuration.md#sondes--nimporter-que-les-imprimantes) |
| Le nom, le lieu ou le modèle d'une imprimante ne suit pas ce que remonte la sonde | Saisie gardée par un verrou natif (fiche saisie à la main, puis reprise par la sonde) | Lever le verrou sur la fiche de l'imprimante pour accepter la valeur remontée |
| Une sonde reste « Ancien mécanisme » | Installée avant la 1.0.3 : le script de sonde n'est pas posé | Fiche de la sonde : **Poser le script de sonde et mettre à jour**, fichier à lancer une fois sur le PC ([Les sondes](sondes.md#les-sondes-installées-avant-la-103)) |
| « Échec de la mise à jour » sur une sonde | L'installeur de GLPI Agent n'a pas abouti sur le PC | La bulle donne le code et la cause (« Error 1618 » : une autre installation en cours ; « Error 1603 » : erreur fatale, voir le journal) ; journal complet sur le PC : `C:\ProgramData\PrintGestion\maj\installeur.log`. Puis **Mettre à jour maintenant** |
| « Sans nouvelles depuis le… » sur une sonde | PC éteint, script de sonde retiré, ou GLPI injoignable depuis ce PC | Voir avec le client ; sur le PC, journal `C:\ProgramData\PrintGestion\sonde.log` (`/var/log/printgestion-sonde.log` sous Linux et macOS) ; au besoin **Reposer le script de sonde** |
| « Crypt::Rijndael perl module needs to be installed » sur une imprimante suivie par une sonde Linux (erreur de la sonde « Module Perl absent du PC ») | Imprimante en SNMP v3 chiffré (AES) : GLPI Agent n'installe pas ce module | Sur le PC : `sudo apt install libcrypt-rijndael-perl` (ou `perl-Crypt-Rijndael`) |
| Sonde « Erreur rencontrée » : *GLPI Agent ne répond pas sur ce PC* | Service GLPI Agent arrêté | Le relancer (Windows : Services, « GLPI Agent » ; Linux : `sudo systemctl start glpi-agent`) ; l'erreur se referme au passage suivant |
| Sonde « Erreur rencontrée » : *GLPI Agent introuvable* ou *Script de sonde absent* | Agent désinstallé ou déplacé, script effacé | Réinstaller avec le fichier de l'entité, ou **Reposer le script de sonde** (page de la sonde) |
| Sonde « Erreur rencontrée » : *Le script de sonde s'est arrêté net (code N)* | Script abîmé, ou perl en panne | Le détail (bulle) donne les premières lignes d'erreur ; **Reposer le script de sonde** |
| Sonde « Erreur rencontrée » : *GLPI injoignable depuis ce PC* | Coupure réseau, pare-feu, proxy ou serveur arrêté pendant un moment | Rien si elle est refermée ; sinon vérifier l'accès du PC à l'adresse de GLPI |
| Une imprimante supprimée revient | La sonde la retrouve à chaque passage | **Ne plus remonter** ([Les sondes](sondes.md#ne-plus-remonter-une-imprimante)) |
| Onglet *Erreurs et alertes* vide, « État jamais relevé » | La sonde n'a pas encore relevé cette imprimante (au rythme des relevés du client), ou l'imprimante n'est suivie par aucune sonde | Attendre le relevé suivant ; fiche de la sonde, ligne « Relevé d'état des imprimantes » |
| Aucune demande proposée | Proposition automatique coupée (réglage par défaut) | [Configuration](configuration.md) → Proposition automatique |
| Commande « non transmise aux Achats » | Le mail aux Achats n'est pas parti | Onglet Alertes : renvoyer le fichier d'origine, **ne pas recommander** |
| Expédition GLS qui n'avance pas | Clés API GLS absentes ou expirées | Configuration → Transport → *Tester la connexion* |

La [documentation de maintenance](../DOC_MAINTENANCE.md) détaille chacun de ces cas, ainsi que le déploiement des
sondes, la fréquence des relevés et l'import Sage.
