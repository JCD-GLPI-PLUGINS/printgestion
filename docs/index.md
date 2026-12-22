---
title: Accueil
nav_order: 1
permalink: /
---

# Print Gestion

Print Gestion est un plugin pour GLPI qui suit un parc d'imprimantes sous contrat : il **voit les toners qui
baissent**, **prépare l'envoi des cartouches**, **suit les colis** jusqu'à la pose, et **calcule le coût à la page**
de chaque client.

![Accueil du plugin](images/accueil.png)

## Par où commencer ?

| Vous êtes… | Lisez | Ce que vous y trouverez |
|---|---|---|
| **Utilisateur** : vous suivez les imprimantes, les demandes, les colis | [Guide utilisateur](utilisateur/index.md) | Comment faire, pas à pas, avec des captures |
| **Administrateur** : vous installez et réglez le plugin | [Guide administrateur](administrateur/index.md) | Installation, droits, réglages, notifications, tâches automatiques |
| **Développeur** : vous reprenez le code | [Documentation développeur](developpeur/index.md) | Fonctionnement interne, maintenance, tests, versions |

## Le circuit d'une cartouche, en une image

```mermaid
flowchart LR
    A["Relevé<br/>(sonde ou saisie)"] --> B["Alerte toner<br/>critique"]
    B --> C["Demande d'envoi<br/>à valider"]
    C --> D["Validée puis<br/>envoyée aux Achats"]
    D --> E["Expédition<br/>en route"]
    E --> F["Livrée"]
    F --> G["Posée<br/>(niveau remonté)"]
```

Chaque étape se voit dans un onglet du plugin. Le plugin fait le gros du travail tout seul : relevés, calcul des
jours restants, suivi des colis, détection de la pose. Vous intervenez pour **valider** et **traiter les imprévus**.

Les sondes relèvent aussi les **erreurs des imprimantes** (bourrage, panne, entretien dû), toutes les heures : ce qui
demande une intervention arrive dans l'onglet [Alertes](utilisateur/alertes.md) — et, si l'administrateur le veut, en
ticket GLPI —, le reste dans [l'historique de chaque imprimante](utilisateur/erreurs-imprimante.md). Leur propre mise à
jour, leurs erreurs et des commandes de dépannage se pilotent depuis GLPI ([Les sondes](administrateur/sondes.md)).
Pour installer une sonde, un fichier à lancer sur place, ou un lien à donner au client
([Installer une sonde](administrateur/installer-sonde.md)).

## Versions

| GLPI | Version du plugin | Branche |
|---|---|---|
| GLPI 11.0.x | 1.0.5 | `GLPI_11` |
| GLPI 12.0.x | 1.0.5 | `GLPI_12` |

Les écrans sont les mêmes dans les deux versions. Les captures de cette documentation viennent d'une instance de
test : **toutes les données sont fictives** (clients, adresses, mails).
