---
title: Tâches automatiques
parent: Guide administrateur
nav_order: 8
---

# Tâches automatiques

**Où :** Configuration → Actions automatiques, filtrer sur « Printgestion ».

Le plugin travaille surtout seul, par ces tâches. Elles doivent tourner par le **cron système** de GLPI (mode CLI) :
en mode « GLPI », elles ne passent que lorsque quelqu'un navigue, et sans régularité.

```
* * * * * www-data /usr/bin/php /var/www/html/glpi11/front/cron.php
```

| Tâche | Fréquence | Ce qu'elle fait |
|---|---|---|
| `PrintgestionSnapshotReadings` | 1 fois par jour | Photographie les niveaux et compteurs de chaque imprimante, détecte les cartouches changées (et clôt les expéditions posées), y compris la pose d'un toner sans pourcentage livré que l'imprimante ne dit plus bas. Rattache un envoi en cours à l'emplacement qui a remplacé le sien, ou le clôt (*Emplacement disparu*). Donne aux nouveaux modèles d'imprimante les cartouches de leur famille. Efface le journal des raccordements de plus de 365 jours (1.0.4), et les clés des fichiers d'installation et les liens finis depuis plus de 90 jours (1.0.5). |
| `PrintgestionCheckAlerts` | Toutes les heures | Calcule les alertes toner, envoie le récapitulatif au rôle Commercial, met à jour l'écran Alertes toner. Retire le masquage des alertes réglées, remplacées ou dont le toner est devenu critique. |
| `PrintgestionRebuildAlerts` | Toutes les minutes | Tient à jour la couverture des sondes (qui relève quelle imprimante), toutes les 10 minutes ou après un changement. Écrit la ligne de synthèse des relevés d'état de la demi-heure. Fait les recalculs demandés depuis les écrans : alertes toner, pages Sondes et Imprimantes collectées (« Recalculer maintenant », ou page restée plus de 75 minutes sans calcul). |
| `PrintgestionTrackingUpdate` | Toutes les 12 heures | Suivi des colis (GLS, pages publiques : 150 colis au plus par passage) et rattrapage des bons de livraison signés. |
| `PrintgestionProposeDemandes` | Toutes les heures | **Désactivée à l'installation.** Propose les demandes d'envoi à partir des alertes. |
| `PrintgestionCollectSchedule` | Toutes les 15 minutes | Applique la fréquence de relevé choisie par entité. Une tâche d'inventaire qui n'a aucune imprimante à relever est repoussée, 2 heures au plus. 1.0.5 : une découverte ou un relevé relancé à la main attend l'appel de la sonde, sans être reporté entre-temps. |
| `PrintgestionRaccordements` | Toutes les 10 minutes | Fait avancer les raccordements d'imprimantes lancés depuis les entités ; crée le raccordement d'une sonde installée sans adresses (réseau de son PC). Surveille les sondes : erreurs constatées par GLPI, alerte et mail des sondes en erreur, commandes à distance expirées, clé d'une sonde sans agent muette depuis 30 jours retirée, règles « Ne plus remonter » tenues. 1.0.4 : passe à « Terminé » les raccordements où plus rien n'attend la sonde, revérifie chaque heure ceux qui attendent encore des niveaux, et note la version de GLPI Inventory dès qu'un relevé réussit avec elle. |
| `PrintgestionAutoTickets` | Toutes les 5 minutes | Ouvre, complète et résout les [tickets automatiques](configuration.md#tickets-automatiques). Ne fait rien tant que la carte est coupée. |
| `PrintgestionBillingReports` | 1 fois par jour | Envoie les compteurs programmés dont la date est arrivée (Coût à la page → Envois programmés) ; une tâche restée arrêtée rattrape chaque période manquée, 12 au plus par passage. |
| `PrintgestionClientReadings` | 1 fois par jour, entre 8 h et 18 h | Demande leur relevé aux clients des imprimantes sans sonde (un mail par contact), et prévient quand il ne vient pas ou qu'il arrive avec une anomalie. Ne fait rien tant que le réglage est coupé. |
| `PrintgestionCheckAgentVersion` | 1 fois par semaine | Vérifie la dernière version de GLPI Agent. |
| `PrintgestionSilentProbes` | 1 fois par jour | Signale les sondes muettes : un mail par entité. Au-delà de 10 entités, un seul résumé, si une notification active couvre leur entité commune (sinon, toujours un mail par entité). Après une panne du cron système, pas d'alerte « imprimante muette » pendant au moins 24 heures. Efface l'historique des erreurs d'imprimante de plus de 12 mois. |
| `PrintgestionEntityScope` | 1 fois par jour | Contrôle que les données du plugin suivent l'entité de leur imprimante. |
| `PrintgestionTemoinCron` | Toutes les minutes | Témoin : prouve que le cron système passe (la carte Santé s'en sert). Une heure sans passage est notée comme une panne du cron. |

> **Rapidité**
> Les tâches sont écrites pour un gros parc. Vérifié en 1.0.2 sur un banc de 2 500 imprimantes, 300 clients et
> 300 sondes : le calcul complet des alertes prend quelques secondes et tourne toujours en arrière-plan ; les autres
> tâches tiennent en moins d'une seconde. Le détail est dans la [documentation technique](../DOC_TECHNIQUE.md).
>
> Depuis la 1.0.4, les purges se font par lots de 5 000 lignes, 20 secondes au plus par passage : ce qui reste part
> au passage suivant. Aucune tâche nouvelle, en 1.0.5 non plus.

**Combien de temps a pris une tâche ?** Configuration → Actions automatiques → la tâche → onglet **Journaux** : chaque
passage, avec sa durée. Pour le calcul des alertes, la durée du dernier calcul est aussi en bulle sur « Alertes
calculées le … » (écran Alertes toner), et le journal `printgestion.log` note chaque calcul (« Recalcul complet des
alertes : 3,2 s — 4 210 toner(s) »).
