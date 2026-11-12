---
title: Tâches automatiques
parent: Guide administrateur
nav_order: 5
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
| `PrintgestionSnapshotReadings` | 1 fois par jour | Photographie les niveaux et compteurs de chaque imprimante, détecte les cartouches changées (et clôt les expéditions posées). Donne aux nouveaux modèles d'imprimante les cartouches de leur famille. |
| `PrintgestionCheckAlerts` | Toutes les heures | Calcule les alertes toner, envoie le récapitulatif au rôle Commercial, met à jour l'écran Alertes toner. |
| `PrintgestionRebuildAlerts` | Toutes les minutes | Ne fait rien, sauf si quelqu'un a cliqué « Recalculer maintenant ». |
| `PrintgestionTrackingUpdate` | Toutes les 12 heures | Suivi des colis (GLS, pages publiques) et rattrapage des bons de livraison signés. |
| `PrintgestionProposeDemandes` | Toutes les heures | **Désactivée à l'installation.** Propose les demandes d'envoi à partir des alertes. |
| `PrintgestionCollectSchedule` | Toutes les 15 minutes | Applique la fréquence de relevé choisie par entité. |
| `PrintgestionRaccordements` | Toutes les 10 minutes | Fait avancer les raccordements d'imprimantes lancés depuis les entités ; crée le raccordement d'une sonde installée sans adresses (réseau de son PC). |
| `PrintgestionBillingReports` | 1 fois par jour | Envoie les compteurs programmés dont la date est arrivée (Coût à la page → Envois programmés). |
| `PrintgestionClientReadings` | 1 fois par jour, entre 8 h et 18 h | Demande leur relevé aux clients des imprimantes sans sonde, et prévient quand il ne vient pas. Ne fait rien tant que le réglage est coupé. |
| `PrintgestionCheckAgentVersion` | 1 fois par semaine | Vérifie la dernière version de GLPI Agent. |
| `PrintgestionSilentProbes` | 1 fois par jour | Signale les sondes muettes. |
| `PrintgestionEntityScope` | 1 fois par jour | Contrôle que les données du plugin suivent l'entité de leur imprimante. |
| `PrintgestionTemoinCron` | Toutes les minutes | Témoin : prouve que le cron système passe (la carte Santé s'en sert). |

> **Rapidité**
> Les tâches sont écrites pour un gros parc : sur un banc de 2 500 imprimantes, le calcul horaire des alertes tient en
> quelques centaines de requêtes et quelques secondes. Le détail est dans la
> [documentation technique](../DOC_TECHNIQUE.md).
