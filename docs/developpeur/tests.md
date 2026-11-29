---
title: Tests et CI
parent: Documentation développeur
nav_order: 3
---

# Tests et CI

Le workflow `.github/workflows/ci.yml` tourne à chaque poussée sur `GLPI_11` et `GLPI_12`, sur les demandes de
fusion, et à la demande (*workflow_dispatch*, sur une autre branche aussi).

| Tâche | Ce qu'elle vérifie |
|---|---|
| **Syntaxe** | `php -l` sur chaque fichier, pour chaque version de PHP acceptée par la série de GLPI. |
| **Tests sans base** | Les tests `test_*.php` ci-dessous, sur un harnais qui imite GLPI (`.github/ci/fakeglpi.php`). |
| **GLPI — installation** et **mise à jour** | Vrai GLPI (11.0.x ou 12.0.x) sur MariaDB, plugins requis, plugin installé et activé ; pour la mise à jour, en partant de la version précédente. |
| **Icônes** | Chaque icône Tabler employée par le plugin existe dans la version de GLPI. |
| **Chargement des classes** | `.github/ci/load_classes.php` : chaque classe chargée sur le vrai GLPI. |
| **Parcours des pages** | `.github/ci/smoke.py` : pages de GLPI et du plugin ; échoue sur une erreur 500 ou une ligne nouvelle dans `php-errors.log`. |
| **Reprise d'une fiche manuelle** | `.github/ci/test_inventory_link.sh` : fiche saisie à la main, inventaire réseau envoyé comme le fait la sonde (même numéro de série) ; une seule fiche, nom, lieu et modèle gardés, verrous natifs posés. |
| **Banc de charge** | 2 500 imprimantes (`.github/ci/perf_seed.sql`, `perf.sh`) : nombre de requêtes et durée de chaque tâche, plafond `PERF_MAX_QUERIES`. |
| **Failles des dépendances** | `composer audit` ; non bloquant. |

## Les tests sans base

| Fichier | Ce qu'il couvre |
|---|---|
| `test_deliverylocation.php` | Lieu de livraison (code du lieu = intitulé Sage, commentaire = contacts) |
| `test_tonerchart.php` | Graphique des cartouches |
| `test_alerts.php` | Alertes toner : seuils, niveau figé suspect, actions, capacité importée du consommable avant le rendement par défaut |
| `test_cancel.php` | Annulation d'un envoi |
| `test_retours.php` | Retours en arrière d'un envoi |
| `test_alertes.php` | Onglet Alertes de la fiche imprimante |
| `test_resolution.php` | Résolution de la cartouche en lot, niveaux partiels |
| `test_periods.php` | Périodes du coût à la page, mois comptés pour un prix mensuel |
| `test_billing.php` | Coût à la page et prix du contrat : saisie, prix × mois, imprimante gardée par son forfait, total du client |
| `test_libelles.php` | Libellés et formats |
| `test_schedule.php` | beta5 : période et date suivante d'un envoi programmé, adresses saisies, nom du fichier ; clé et délai du relevé demandé au client ; réseau retenu pour le raccordement sans saisie |
| `test_printerstatus.php` | 1.0.3 : ce que le plugin comprend d'un relevé de la sonde — nature de chaque alerte de l'imprimante (intervention, entretien, blocage, consommable, information), bruit écarté, état d'erreur sans doublon avec une alerte, nom et valeur d'un consommable que l'agent ne range pas |
| `test_compat.php` | Consommables compatibles : familles de modèles (E77822 = E778), emplacement déduit du nom, capacité, nom de la cartouche, suite recopiée par Excel, plan d'import selon les choix ; champs gardés quand la sonde reprend une fiche manuelle |
| `test_billing_counters.php` | 1.0.3 : pages d'une période tirées des relevés (relevé sans couleur, remise à zéro, fautes de frappe, petite baisse, saut anormal, période coupée, client de chaque jour), tarifs datés et contrat retenu, prix du contrat au prorata des jours |
| `test_toners.php` | 1.0.3 : estimation des toners (cycle depuis la pose, rendement du modèle pour une imprimante neuve, estimation qui vieillit), toner sans pourcentage, masquages retirés, recalcul demandé servi par un calcul commencé après |
| `test_livraison.php` | 1.0.3, base simulée : pose sur une commande encore en attente, « Marquer posée », masquages, mails d'une commande envoyés une seule fois, livraison annoncée avant le départ |

Le reste se vérifie sur le GLPI 12 de test, qui porte un jeu de données fictif (voir le
[guide administrateur](../administrateur/index.md)) : alertes, demandes, envois, mails (aperçu des gabarits :
`php tools/generate_apercu.php`).

## Avant de pousser

- `php -l` sur les fichiers touchés, et les tests sans base concernés ;
- appliquer d'abord sur `GLPI_12`, puis sur `GLPI_11` ;
- garder la fin de ligne de chaque fichier (`git ls-files --eol`).

## Publier une version

1. Numéro dans `setup.php` (`PLUGIN_PRINTGESTION_VERSION`) ; le schéma garde sa propre version
   (`PluginPrintgestionSchema::VERSION`).
2. Section du `CHANGELOG.md` ; la release GitHub la reprend.
3. Pousser, attendre la CI verte, créer la release : étiquettes `printgestion-<version>_glpi11` et
   `printgestion-<version>_glpi12`, même numéro sur les deux branches.

La procédure complète, avec la liste de contrôle de mise en production, est dans la
[documentation de maintenance](../DOC_MAINTENANCE.md).
