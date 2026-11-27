---
title: "Les sondes : mise à jour et relevé d'état"
parent: Guide administrateur
nav_order: 5
---

# Les sondes : mise à jour et relevé d'état

**Où :** Print Gestion → Collecte SNMP / Déploiement Agent → **Sondes** ; la fiche d'une sonde (clic sur son nom),
carte **Version et mise à jour**. Le déploiement lui-même (TAG, paquets, raccordement des imprimantes) est décrit dans
la [documentation de maintenance](../DOC_MAINTENANCE.md#déployer-glpi-agent-chez-un-client-windows-linux-macos).

Une sonde, c'est GLPI Agent installé chez le client sur un PC qui reste allumé. Depuis la 1.0.3, le fichier
d'installation y pose aussi un petit **script de sonde** : c'est lui qui met l'agent à jour et qui relève l'état des
imprimantes. GLPI décide, le PC exécute : il n'y a plus rien à lancer sur place.

## Ce que fait le script de sonde

| Quand | Ce qu'il fait |
|---|---|
| Toutes les 30 minutes, et au démarrage du PC | Il se signale à GLPI et lui demande s'il y a quelque chose à faire. |
| Chaque nuit à 3 h (ou au premier passage suivant, si le PC était éteint) | Il demande la version du parc. Si l'agent est en retard et que la mise à jour automatique est posée, il télécharge l'installeur **depuis le serveur GLPI**, contrôle son empreinte, l'installe quand l'agent ne travaille pas, puis rend compte. |
| Au rythme des relevés du client | Il lit l'état des imprimantes que la sonde suit : erreurs, alertes, consommables. Voir [Les erreurs d'une imprimante](../utilisateur/erreurs-imprimante.md). |

Sur le PC : tâche planifiée **Print Gestion - sonde** (Windows, compte SYSTEM), fichier
`/etc/cron.d/printgestion-sonde` (Linux), service `com.printgestion.sonde` (macOS). Journal du script :
`C:\ProgramData\PrintGestion\sonde.log` sous Windows, `/var/log/printgestion-sonde.log` sous Linux et macOS.

- **L'installeur** est celui que la page *Installeur GLPI Agent* a vérifié : le PC ne va jamais le chercher sur
  Internet, et contrôle son empreinte SHA-256 avant de l'installer. La configuration de l'agent (serveur, TAG) est
  gardée.
- **Chaque sonde a sa clé**, remise une fois pour toutes quand le script s'enregistre ; GLPI refuse un script sans
  clé valide. La clé n'est lisible que par le compte système du PC (et les administrateurs sous Windows), et ne vaut plus rien une fois la sonde retirée
  (fichier de retrait, ou agent supprimé dans GLPI).
- **Aucun mail** : une sonde en erreur arrive dans l'onglet [Alertes](../utilisateur/alertes.md) (carte « Sonde en
  difficulté »), comme une sonde sans nouvelles depuis trois jours.

## La page Sondes

![La page Sondes, colonnes Dernière vérification et Erreurs de la sonde](../images/sondes_liste_maj.png)

La vignette et la colonne **Erreurs de la sonde** disent si une sonde a rencontré une erreur (voir plus bas) ; la
colonne **Dernière vérification** dit où en est sa mise à jour :

| Ce qui s'affiche | Ce que ça veut dire |
|---|---|
| **À jour** (date) | L'agent est dans la version du parc. |
| **Mise à jour réussie** (date) | L'agent vient d'être mis à jour ; la bulle donne l'ancienne et la nouvelle version. |
| **Mise à jour en cours** (date) | L'installeur est parti vers la sonde ; le compte rendu arrive à la fin de l'installation, en quelques minutes. |
| **Reportée, agent occupé** (date) | L'agent travaillait (inventaire, relevé) : nouvel essai au passage suivant. |
| **À faire à la main** (date) | La mise à jour automatique est coupée sur cette sonde et une version plus récente existe : **Mettre à jour maintenant**. |
| **Installeur absent** (date) | Le fichier de cette version, pour ce système, manque sur la page *Installeur GLPI Agent*. |
| **Échec de la mise à jour** (date) | L'installation n'a pas abouti. La cause est en bulle : code de l'installeur, version constatée, ce que dit son journal. |
| **Sans nouvelles depuis le** … | Le script n'a pas appelé GLPI depuis trois jours : PC éteint, script retiré, ou serveur GLPI injoignable depuis ce PC. |
| **Pas encore vérifiée** | Le script vient d'être posé : la première vérification se fait la nuit (ou tout de suite si l'agent est déjà à jour). |
| **Ancien mécanisme** | La sonde a été installée avant la 1.0.3 : elle n'a pas le script (voir plus bas). |

## La fiche d'une sonde

![La carte Version et mise à jour d'une sonde](../images/sonde_fiche_maj.png)

- **Mettre à jour maintenant** : la sonde s'en charge à son prochain passage (30 minutes au plus), sans attendre la
  nuit. Le résultat s'affiche ici quelques minutes plus tard.
- **Couper la mise à jour automatique** / **Poser la mise à jour automatique** : vaut tout de suite, rien à lancer sur
  le PC. Coupée, la sonde est seulement vérifiée chaque nuit (« À faire à la main »).
- **Reposer le script de sonde** : fabrique un fichier à lancer une fois sur le PC, si le script en a disparu (PC
  réinstallé, nettoyage trop zélé).
- La dernière ligne dit quand la sonde a relevé l'état des imprimantes, et combien ont répondu.

## Les erreurs d'une sonde

Tout ce qui empêche une sonde de faire son travail est une **erreur rencontrée** : installation, lanceur du script,
script de sonde, GLPI Agent, mise à jour de l'agent, relevé d'état, connexion à GLPI. Rien à voir avec les erreurs
des imprimantes, qui ont leur propre onglet.

![La carte Erreurs de la sonde, avec son historique](../images/sonde_erreurs.png)

- **Où la voir** : vignette et colonne *Erreurs de la sonde* de la page Sondes, état « Erreur rencontrée » sur la
  fiche du client (onglet Déploiement Agent), carte **Erreurs de la sonde** de la page de la sonde (où, pourquoi,
  depuis quand ; le détail technique en bulle), onglet [Alertes](../utilisateur/alertes.md).
- **Rien ne se perd** : le PC garde ses erreurs et les envoie au passage suivant, même après une coupure (« GLPI
  injoignable depuis ce PC : 4 passages manqués »). Si le script lui-même ne peut plus tourner (GLPI Agent
  désinstallé, script abîmé), la tâche planifiée le signale toute seule. Ce que le PC ne peut pas dire (PC éteint,
  tâche supprimée), GLPI le constate.
- **Elle se referme seule** quand la cause disparaît : agent relancé, script reposé, relevé reçu, mise à jour réussie.
  L'historique (douze mois) reste replié sous la carte.

Les erreurs courantes et leur remède sont dans le [dépannage](depannage.md).

## Ce que remonte chaque modèle

Toutes les imprimantes ne disent pas tout : certaines ne donnent pas le niveau de leur tambour, d'autres déclarent
leur bac de récupération sous un type « autre » que l'agent ne range pas (la sonde l'ajoute alors à l'onglet
Cartouches). *Imprimantes collectées* → **Ce que remonte chaque modèle** fait le point, modèle par modèle : toner,
tambour, bac de récupération, kits ; « dont N ajouté(s) » compte ce que la sonde a complété.

![Ce que remonte chaque modèle](../images/rapport_modeles.png)

## Ne plus remonter une imprimante

Supprimer une imprimante ne suffit pas : la sonde la retrouve au passage suivant. **Ne plus remonter** (carte
*Sonde responsable* de la fiche de l'imprimante, clic droit dans *Imprimantes collectées*, ou résultats d'un
raccordement) l'écarte pour de bon : une règle d'import de GLPI la refuse, quelle que soit la sonde, et elle passe à
la corbeille — son historique reste.

![Ne plus remonter une imprimante, et la liste des imprimantes exclues](../images/ne_plus_remonter.png)

- **Imprimantes collectées → Imprimantes exclues** : la liste, et **Remonter à nouveau** pour revenir en arrière
  (restaurer l'imprimante depuis la corbeille de GLPI fait de même).
- Il faut le droit *Collecte SNMP / Déploiement Agent* en modification, et celui de mettre l'imprimante à la corbeille.
- Une imprimante sans numéro de série ni adresse MAC ne peut pas être exclue : GLPI n'a rien pour la reconnaître.
  Retirer plutôt son adresse de la plage de la sonde.

## Les sondes installées avant la 1.0.3

Elles gardent leur ancienne tâche de mise à jour mensuelle tant qu'on ne leur a pas posé le script : leur ligne dit
« Ancien mécanisme » et la carte *Santé de la configuration* les compte. Sur leur fiche, deux boutons :

- **Poser le script de sonde et mettre à jour** : un fichier à lancer une fois sur le PC (double-clic sous Windows,
  `sudo sh` sous Linux et macOS) ; il pose le script, retire l'ancienne tâche, enregistre la sonde et met l'agent à jour
  tout de suite ;
- **Poser le script de sonde** : la même chose, sans mise à jour immédiate (elle se fera la nuit).

Ensuite, plus rien à faire sur place. Le fichier porte une clé valable une fois et 24 heures : le régénérer s'il a déjà
servi.

## Voir ce que la sonde lit d'une imprimante

Sur le PC de la sonde, en administrateur, la commande `test` interroge une imprimante comme le fait le relevé, sans
rien envoyer à GLPI (Windows : depuis `C:\Program Files\GLPI-Agent`, `perl\bin\glpi-agent.exe
C:\ProgramData\PrintGestion\printgestion-sonde.pl test 192.168.1.20 public`). `capture` en garde un relevé brut, en
lecture seule, pour reproduire chez nous le comportement d'une imprimante. Le détail, SNMP v3 compris, est dans la
[documentation de maintenance](../DOC_MAINTENANCE.md#sondes--script-de-sonde-mise-à-jour-et-relevé-détat-103).

> **Linux sans cron**
> Le script passe par cron. Sur un Linux qui n'a pas de démon cron (Arch, conteneur minimal), l'installation le dit :
> « cron absent : installez cron (paquet cron ou cronie), puis relancez ce fichier ».
