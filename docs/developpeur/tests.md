---
title: Tests et CI
parent: Documentation développeur
nav_order: 7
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
| `test_tonerchart.php` | Historique des cartouches, le graphique ; 1.0.6 : niveau actuel ajouté comme dernier point |
| `test_historique.php` | 1.0.6 : liste des changements de cartouche (une ligne par cartouche, même sans courbe), envois et poses des entités de l'utilisateur seulement, colonne « Changé le » |
| `test_alerts.php` | Alertes toner : seuils, jours restants fiables avant le pourcentage, niveau figé suspect, actions, capacité importée du consommable avant le rendement par défaut |
| `test_premiers_jours.php` | 1.0.7 : une sonde posée hier — aucun jour restant avant 14 jours et une consommation mesurée, jamais le rendement par défaut pour un développeur ou un kit, niveau figé seulement après 7 jours et pour un toner, imprimantes qui comptent de 10 en 10 |
| `test_ecran_toner.php` | 1.0.6 : cellules du tableau (niveau, tous les toners, client court, jours restants vides), exports en texte simple, tri, colonnes par défaut et leur mise à jour |
| `test_cancel.php` | Annulation d'un envoi |
| `test_retours.php` | Retours en arrière d'un envoi |
| `test_alertes.php` | Onglet Alertes : envois, sourdines |
| `test_printerevent.php` | 1.0.6 : tableau des alertes d'imprimantes — l'état calculé en PHP et son filtre SQL disent la même chose, actions permises selon la ligne |
| `test_resolution.php` | Résolution de la cartouche en lot, niveaux partiels |
| `test_periods.php` | Périodes du coût à la page, mois comptés pour un prix mensuel |
| `test_billing.php` | Coût à la page et forfait d'une imprimante : saisie, prix × mois, imprimante gardée par son forfait, total du client |
| `test_libelles.php` | Libellés et formats |
| `test_schedule.php` | beta5 : période et date suivante d'un envoi programmé, adresses saisies, nom du fichier ; clé et délai du relevé demandé au client ; réseau retenu pour le raccordement sans saisie |
| `test_printerstatus.php` | 1.0.3 : ce que le plugin comprend d'un relevé de la sonde — nature de chaque alerte de l'imprimante (intervention, entretien, blocage, consommable, information), bruit écarté, état d'erreur sans doublon avec une alerte, nom et valeur d'un consommable que l'agent ne range pas ; 1.0.6 : papier et pause jamais en alerte, 24 h d'un bourrage, 48 h d'une demande due au papier, panne qui alerte malgré le papier, lignes de la 1.0.5 reprises |
| `test_compat.php` | Consommables compatibles : familles de modèles (E77822 = E778), emplacement déduit du nom, capacité, nom de la cartouche, suite recopiée par Excel, plan d'import selon les choix ; champs gardés quand la sonde reprend une fiche manuelle |
| `test_billing_counters.php` | 1.0.3 : pages d'une période tirées des relevés (relevé sans couleur, remise à zéro, fautes de frappe, petite baisse, saut anormal, période coupée, client de chaque jour), tarifs datés et contrat retenu, forfait au prorata des jours |
| `test_tarifs.php` | 1.0.7, base simulée : tarif du contrat ou raison de son absence, tarif propre, forfait de l'imprimante et contrat choisi (1.0.8) enregistrés chacun de leur côté (300 suites de changements comparées à un modèle au jour près), phrases de l'onglet |
| `test_contractfees.php` | 1.0.8, base simulée : forfaits mensuels d'un contrat — additionnés, comptés une fois par contrat, montant changé, arrêt et annulation comparés à un modèle au jour près, mois au prorata ou entiers, client facturé (transfert, corbeille), jamais avec celui d'une imprimante, imprimantes décochées d'un envoi, aucun montant dans l'historique GLPI |
| `test_toners.php` | 1.0.3 : estimation des toners (cycle depuis la pose, rendement du modèle pour une imprimante neuve, estimation qui vieillit), toner sans pourcentage, masquages retirés, recalcul demandé servi par un calcul commencé après |
| `test_remplacement.php` | 1.0.6, base simulée : « Ne plus alerter jusqu'au remplacement » — fin sur une hausse, une pose ou un état redevenu normal, date limite, commande et demande refusées pendant l'attente |
| `test_livraison.php` | 1.0.3, base simulée : pose sur une commande encore en attente, « Marquer posée », masquages, mails d'une commande envoyés une seule fois, livraison annoncée avant le départ |
| `test_un_envoi.php` | 1.0.6, base simulée : « À surveiller » au pourcentage sans mail ni demande, autres toners proposés, toner verrouillé entre-temps retiré de la commande |
| `test_entityscope.php` | 1.0.4 : ce que GLPI Inventory relève depuis une plage (entité de la plage et ses entités mères), position d'une entité par rapport à une autre et ses libellés, arbre d'entités abîmé |
| `test_regle.php` | 1.0.4, base simulée : couverture des sondes alignée sur GLPI Inventory, raison d'une sonde à zéro, « Relever quand même » (garde-fous, ajout, retrait) ; sonde dans MAIRIEEXEMPLE, imprimantes dans l'entité sœur CABINETDEMO |
| `test_probemove.php` | 1.0.4 : déplacement d'une sonde — noms des plages et des tâches, décision de l'étape TAG, job propre à la sonde, entité proposée, empreinte de l'aperçu ; 1.0.5 : plusieurs sondes, sonde de même TAG à ajouter, entité de départ |
| `test_probemove_run.php` | 1.0.4, base simulée : les six étapes d'un déplacement jouées en entier, coupées à chaque écriture puis reprises ; retour en arrière refusé, oubli, verrou ; 1.0.5 : plusieurs sondes l'une après l'autre, arrêt et reprise |
| `test_sonde.php` | 1.0.4 : rattachement d'une clé à son agent (nom court, deviceid, jamais depuis la racine), texte envoyé au journal du PC, journal rapatrié du plus récent au plus ancien |
| `test_sonde_cle.php` | 1.0.4, base simulée : clé d'une sonde — fichier lancé sur un autre PC refusé, clé vivante d'un homonyme jamais supprimée, entité de la clé qui suit son agent, « Adopter » (administrateur, même PC, jamais à la place d'un script vivant) |
| `test_sonde_etat.php` | 1.0.5 : colonne « Script de sonde » — à jour, en attente, en retard, pas de script ; la règle PHP et sa copie SQL donnent le même résultat (extension `sqlite3` nécessaire) |
| `test_installkeys.php` | 1.0.5, base simulée : clés d'installation — un PC par fichier, dix récupérations, délai de grâce, fichier expiré, utilisé, annulé ou à refaire, reprise des clés de la 1.0.4, deux demandes à la fois |
| `test_fichiers.php` | 1.0.5 : fichiers d'installation des trois systèmes — contenu et syntaxe, puis la vérification à l'ouverture jouée contre un petit serveur local (chaque réponse « PGCLE … », page de connexion, 404, serveur muet) ; sans `sh` ou sans PowerShell, la partie concernée est sautée |
| `test_installlink.php` | 1.0.5, base simulée : lien partagé — code bon, faux, expiré, demandé trop vite ; aucun fichier sans code ; ouverture de la page sans effet ; annulation, expiration, installation faite ; 1.0.6 : mail du lien envoyé, en échec, renvoyé |
| `test_mails.php` | 1.0.7, base simulée : modèles de mail — neutres (ni société ni image externe), balises attendues, textes d'avant reconnus, mise à jour sur place, modèle modifié gardé, « Reprendre le nouveau modèle » |
| `test_tagrename.php` | 1.0.5, base simulée : TAG renommé — à qui l'envoyer, plusieurs changements de suite, ancien TAG repris ailleurs, inventaire arrivé avec l'ancien, TAG vidé ou parti avec une sonde |
| `test_doublons.php` | 1.0.4, base simulée : doublons de numéro de série — « Remonter à nouveau », restauration native et « Restaurer » ; imprimantes que la sonde relève déjà ; fiche active prise avant celle de la corbeille |
| `test_ecritures.php` | 1.0.4, base simulée : « Ramener ici » et « Restaurer » refusés sans rien toucher, même par un formulaire fabriqué ; purges par paquets bornées aux lignes lues |
| `test_textes.php` | 1.0.4 : version de GLPI Inventory (bloquante, note, validée), vérification d'un raccordement, « Découverte lancée » terminée, « Ramener ici » et ses refus (doublon de numéro de série compris), bandeau du raccordement, « Déplacer la sonde » jamais proposé si elle y perdait des imprimantes |
| `test_notes.php` | 1.0.6 : commentaires de l'imprimante — droits, fenêtre, un par imprimante, autre client refusé, colonne « Commentaire », colonnes de l'utilisateur gardées ; 1.0.7 : modifier, supprimer, changé entre-temps, mise en forme gardée, réussite jamais affichée en erreur |
| `test_grosparc.php` | 1.0.4 : couverture servie ou recalculée, contrôle du schéma, journal résumé, tâches sans cible repoussées, quota d'installeurs ; 1.0.5 : relance à la main gardée jusqu'au retour de la sonde |
| `test_parcpages.php` | 1.0.4 : purge par paquets, listes rangées dans la configuration bornées en taille, pages Sondes et Imprimantes collectées (calcul à refaire, relais de l'écran) |
| `test_sonde_script.pl` | 1.0.4, en Perl : le script de sonde joué avec une horloge simulée (attente d'étalement, pose pendant l'attente, bilan de la veille, fin du relevé) ; 1.0.5 : TAG écrit à la place de l'ancien, jamais d'un autre, une seule relance de l'agent, nouvelle version refusée si elle rate son premier passage |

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
2. Section du `CHANGELOG.md` ; la release la reprend.
3. Pousser, attendre la CI verte, créer la release : étiquettes `printgestion-<version>_glpi11` et
   `printgestion-<version>_glpi12`, même numéro sur les deux branches.

La procédure complète, avec la liste de contrôle de mise en production, est dans la
[documentation de maintenance](../DOC_MAINTENANCE.md).
