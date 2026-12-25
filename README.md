# Print Gestion

[![Documentation](https://img.shields.io/badge/documentation-en%20ligne-1f6feb?style=for-the-badge)](https://jcd-glpi-plugins.github.io/printgestion/) ![GLPI](https://img.shields.io/badge/GLPI-11%20%7C%2012-0e8a16) ![Licence](https://img.shields.io/badge/licence-GPL%20v3%2B-6e7781)

> 📖 **Documentation complète : [lire la documentation](https://jcd-glpi-plugins.github.io/printgestion/)**
>
> Guide utilisateur pas à pas, guide administrateur et documentation développeur, avec des captures.

Print Gestion est un plugin pour GLPI qui suit un parc d'imprimantes sous contrat : il **voit les toners qui baissent**, **prépare l'envoi des cartouches**, **suit les colis** jusqu'à la pose, et **calcule le coût à la page** de chaque client.

![Accueil du plugin](docs/images/accueil.png)

## Ce que fait le plugin

- **Toners** : les niveaux relevés par l'inventaire de GLPI, et une alerte avant la panne, calculée sur la consommation réelle.
- **Erreurs des imprimantes** : bourrage, panne, entretien dû, relevés par la sonde ; ce qui demande une intervention arrive dans l'onglet Alertes.
- **Demandes d'envoi** : les cartouches à envoyer, regroupées par client et par lieu de livraison, et le fichier de commande pour les achats.
- **Expéditions** : chaque colis suivi jusqu'à la pose de la cartouche (transporteurs, bons de livraison signés).
- **Contrats** : le tableau de bord des contrats d'impression, et la mise en service d'une imprimante en un écran.
- **Coût à la page** : par imprimante ou par client, sur la période de votre choix.
- **Mails regroupés** : un mail par circuit, jamais de rafale.

## Versions

| GLPI | Branche | Version du plugin | Téléchargement |
|---|---|---|---|
| 12.0.x | `GLPI_12` | 1.0.8 | `printgestion-1.0.8_glpi12` |
| 11.0.x | `GLPI_11` | 1.0.8 | `printgestion-1.0.8_glpi11` |

Prenez la version qui correspond à votre GLPI : une version prévue pour une série de GLPI ne s'installe pas sur une autre.
La 1.0.1 est la première version stable, la même sur les deux séries ; elle succède aux bêtas (1.0.0_beta1 à
beta6 pour GLPI 11, 1.1.0_beta1 à beta6 pour GLPI 12). La 1.0.2 limite les découvertes des sondes aux imprimantes.
La 1.0.3 fait piloter par GLPI la mise à jour des sondes, suit les erreurs des imprimantes (bourrage,
intervention, entretien) et celles des sondes elles-mêmes, et permet de ne plus remonter une imprimante.
La 1.0.4 range une sonde dans la bonne entité : **Déplacer la sonde** avec tout ce qui va avec, ou **Relever
quand même** les imprimantes d'une autre entité. Elle dit pourquoi une sonde ne relève rien, et tient mieux un gros parc.
La 1.0.5 permet au client d'installer la sonde lui-même : un lien, un code reçu par mail. Elle déplace plusieurs sondes
d'un coup, donne aux sondes le nouveau TAG d'une entité, et range ses écrans dans des menus à gauche, comme GLPI.
La 1.0.6 n'alerte plus pour le papier, range les alertes d'imprimantes dans un vrai tableau GLPI, et envoie elle-même le
lien d'installation au client. Ses Alertes toner montrent tous les toners d'une imprimante, proposent de les commander
ensemble, et savent attendre le remplacement d'une cartouche.
La 1.0.7 donne la même présentation à tous les mails, neutre et prête pour votre logo. Vos modèles modifiés sont gardés.
La 1.0.8 ajoute les forfaits mensuels d'un contrat, dans son onglet « Coûts », et laisse choisir le contrat qui sert au coût à la page quand une imprimante en a plusieurs en cours.

## Prérequis

- GLPI : la série indiquée dans le tableau des versions, avec la version de PHP qu'elle demande (extensions zip, mbstring et intl).
- **GLPI Inventory** et **GLPI Agent**, pour le relevé des toners par le réseau ; la mise à jour des agents et le relevé des erreurs passent par le script de sonde que pose le plugin.
- Facultatif : le plugin **Gestion** (bons de livraison signés), les accès aux suivis des transporteurs.

## Installation

1. Téléchargez l'archive de la version qui correspond à votre GLPI (tableau ci-dessus).
2. Décompressez-la dans le dossier `plugins` de GLPI : le dossier doit s'appeler `printgestion`.
3. Dans GLPI, ouvrez **Configuration > Plugins**, cliquez sur **Installer**, puis sur **Activer**.

Pour une mise à jour, les droits et les réglages, suivez le [guide administrateur](https://jcd-glpi-plugins.github.io/printgestion/administrateur/).

## Documentation

- [Guide utilisateur](https://jcd-glpi-plugins.github.io/printgestion/utilisateur/) : toners, demandes d'envoi, colis, mail de courtoisie, coût à la page, contrats
- [Guide administrateur](https://jcd-glpi-plugins.github.io/printgestion/administrateur/) : installation, droits, réglages, clients, lieux et cartouches, tâches automatiques, dépannage
- [Documentation développeur](https://jcd-glpi-plugins.github.io/printgestion/developpeur/) : fonctionnement interne, maintenance, tests, versions
- [Journal des modifications](CHANGELOG.md)

## Licence

Distribué sous licence GNU GPL v3 ou ultérieure. © JCD Groupe — Joris Reinert. Le texte complet est dans le fichier [LICENSE](LICENSE).
