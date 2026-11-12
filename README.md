# Print Gestion

[![Documentation](https://img.shields.io/badge/documentation-en%20ligne-1f6feb?style=for-the-badge)](https://glpi-jcd.github.io/printgestion/) ![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-0e8a16) ![Licence](https://img.shields.io/badge/licence-GPL%20v3%2B-6e7781)

> 📖 **Documentation complète : [glpi-jcd.github.io/printgestion](https://glpi-jcd.github.io/printgestion/)**
>
> Guide utilisateur pas à pas, guide administrateur et documentation développeur, avec des captures.

Print Gestion est un plugin pour GLPI qui suit un parc d'imprimantes sous contrat : il **voit les toners qui baissent**, **prépare l'envoi des cartouches**, **suit les colis** jusqu'à la pose, et **calcule le coût à la page** de chaque client.

![Accueil du plugin](https://glpi-jcd.github.io/printgestion/images/accueil.png)

## Ce que fait le plugin

- **Toners** : les niveaux relevés par l'inventaire de GLPI, et une alerte avant la panne, calculée sur la consommation réelle.
- **Demandes d'envoi** : les cartouches à envoyer, regroupées par client et par lieu de livraison, et le fichier de commande pour les achats.
- **Expéditions** : chaque colis suivi jusqu'à la pose de la cartouche (transporteurs, bons de livraison signés).
- **Contrats** : le tableau de bord des contrats d'impression, et la mise en service d'une imprimante en un écran.
- **Coût à la page** : par imprimante ou par client, sur la période de votre choix.
- **Mails regroupés** : un mail par circuit, jamais de rafale.

## Versions

| GLPI | Branche | Version du plugin | Téléchargement |
|---|---|---|---|
| 12.0.x | [`GLPI_12`](https://github.com/GLPI-JCD/printgestion/tree/GLPI_12) | 1.1.0_beta4 | [PrintGestion_GLPI12_1.1.0_beta4](https://github.com/GLPI-JCD/printgestion/releases/tag/PrintGestion_GLPI12_1.1.0_beta4) (pré-version) |
| 11.0.x | [`GLPI_11`](https://github.com/GLPI-JCD/printgestion/tree/GLPI_11) | 1.0.0_beta4 | [PrintGestion_GLPI11_1.0.0_beta4](https://github.com/GLPI-JCD/printgestion/releases/tag/PrintGestion_GLPI11_1.0.0_beta4) (pré-version) |

Prenez la version qui correspond à votre GLPI : une version prévue pour une série de GLPI ne s'installe pas sur une autre.
Print Gestion est encore en pré-version (bêta) sur les deux séries.

## Prérequis

- GLPI : la série indiquée dans le tableau des versions, avec la version de PHP qu'elle demande (extensions zip, mbstring et intl).
- **GLPI Inventory** et **GLPI Agent**, pour le relevé des toners par le réseau.
- Facultatif : le plugin **Gestion** (bons de livraison signés), les accès aux suivis des transporteurs.

## Installation

1. Téléchargez l'archive de la version qui correspond à votre GLPI (tableau ci-dessus).
2. Décompressez-la dans le dossier `plugins` de GLPI : le dossier doit s'appeler `printgestion`.
3. Dans GLPI, ouvrez **Configuration > Plugins**, cliquez sur **Installer**, puis sur **Activer**.

Pour une mise à jour, les droits et les réglages, suivez le [guide administrateur](https://glpi-jcd.github.io/printgestion/administrateur/).

## Documentation

- [Guide utilisateur](https://glpi-jcd.github.io/printgestion/utilisateur/) : toners, demandes d'envoi, colis, mail de courtoisie, coût à la page, contrats
- [Guide administrateur](https://glpi-jcd.github.io/printgestion/administrateur/) : installation, droits, réglages, clients, lieux et cartouches, tâches automatiques, dépannage
- [Documentation développeur](https://glpi-jcd.github.io/printgestion/developpeur/) : fonctionnement interne, maintenance, tests, versions
- [Journal des modifications](CHANGELOG.md)

## Licence

Distribué sous licence GNU GPL v3 ou ultérieure. © 2026 JCD Groupe — Joris Reinert. Le texte complet est dans le fichier [LICENSE](LICENSE).
