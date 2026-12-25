# Journal des changements

## 1.0.8 — 2026-12-24

Le contrat a maintenant ses forfaits mensuels, et tout se règle dans son onglet **Coûts**. Quand une imprimante est liée à plusieurs contrats en cours, vous choisissez celui dont le tarif s'applique.

### Contrat : tarifs et forfaits dans l'onglet « Coûts »

- L'onglet **Tarifs Print Gestion** disparaît. L'onglet **Coûts** de GLPI montre en haut **Coût à la page** (les tarifs déjà saisis sont gardés) et **Forfaits mensuels**. Les coûts de GLPI restent dessous, sans changement : ils ne sont pas facturés par Print Gestion.
- **Plusieurs forfaits** par contrat (maintenance, Easy Print…) : ils s'additionnent, et le total est affiché. Chacun a un nom, un montant par mois, une date de début et, si besoin, une date de fin.
- Un bouton par action : **Ajouter un forfait**, **Modifier** (nouveau montant à partir d'une date, il remplace l'ancien), **Arrêter** (dernier jour facturé), **Supprimer**. Un changement de montant peut s'annuler.
- Un forfait est compté **une seule fois pour tout le contrat**, quel que soit le nombre d'imprimantes, tant que le contrat est en cours, même sans page imprimée. Il a sa ligne dans la Facturation, l'Excel et les envois programmés.
- Il est facturé au client écrit sous le tableau. Contrat transféré, imprimante ajoutée ou remplacée : les mois d'avant gardent leur client. L'historique du contrat note chaque geste, sans les montants.
- Un forfait se met **sur le contrat ou sur l'imprimante, jamais les deux** : la saisie le refuse. Si les deux existent quand même (imprimante liée après coup), celui de l'imprimante n'est pas compté, et la Facturation le signale.
- Onglet **Coût à la page** de l'imprimante : le forfait de son contrat est affiché, avec sa fin s'il en a une. Celui de l'imprimante s'appelle **Forfait mensuel de cette imprimante**.

### Plusieurs contrats en cours

- Onglet **Coût à la page** de l'imprimante, nouveau bouton **Changer de contrat**. Il apparaît à partir de deux contrats en cours, dont un avec un tarif. Un contrat terminé n'est pas proposé ; un contrat sans tarif est montré, mais ne peut pas être choisi.
- Sans choix de votre part, le plugin prend un contrat en cours qui a un tarif, le plus récent. La ligne dit maintenant qu'il y en a d'autres.
- Le choix s'applique à partir du 1er du mois en cours, d'office : les mois d'avant gardent leur contrat. Une date passée recalcule les périodes depuis cette date.
- Il vaut pour l'onglet, la Facturation, l'export Excel et les envois programmés.
- Le contrat choisi se termine, perd son tarif ou n'est plus lié à l'imprimante : le choix automatique reprend, et la ligne le dit.
- Un tarif défini sur l'imprimante passe toujours avant celui du contrat.
- Le bouton « Utiliser un autre tarif » s'appelle **Définir un tarif pour cette imprimante**. Les champs restent vides, le tarif du contrat est écrit dessous.

### Corrections

- Envois programmés et mail de commande : le contrat nommé est celui de la Facturation, même quand l'imprimante est encore liée au contrat d'un autre client.
- Envoi programmé : une imprimante qui a deux lignes dans le fichier (contrat, tarif ou client changé en cours de mois) compte pour une dans « Envoyé à… ».
- Facturation : recalculée tout de suite quand un contrat s'ouvre ou non aux sous-entités (jusqu'à 10 minutes d'attente avant).
- **Imprimante retirée de son contrat avant l'envoi du rapport** : ses pages d'avant le retrait restent comptées à ce contrat, avec la mention « retirée du contrat ». Avant, elles disparaissaient de la Facturation et de l'envoi. Pareil pour une imprimante transférée à un autre client, même quand le transfert emporte aussi le contrat.
- **Imprimante passée dans un contrat déjà en cours**, ou ajoutée à un second contrat : ce contrat compte du jour où elle y entre, l'autre garde les jours d'avant. Avant, tout le mois passait au nouveau tarif.
- **Contrat qui n'a plus d'imprimante** : son forfait reste au client de la dernière. Avec deux envois pour ce client, il part dans celui où elle est cochée, plus dans les deux.
- **Adresse refusée par le serveur de messagerie** : les autres destinataires reçoivent le rapport une seule fois, la date avance, et le résultat dit « pas parti pour… ». Avant, l'envoi repartait chaque jour à tout le monde.
- **Envoyer maintenant** sur un envoi en retard : chaque période manquée part une fois, et la date avance. Avant, la tâche renvoyait la même période le lendemain. Un double clic, un clic pendant que la tâche envoie ou depuis une page qui n'est plus à jour ne fait plus partir le rapport deux fois : un message dit pourquoi.
- **Actions → Envoyer maintenant** : la fenêtre nomme les clients en retard et les autres avant l'envoi.
- **Envoyer maintenant** sur une fiche modifiée : rien ne part tant qu'elle n'est pas enregistrée. Avant, le rapport partait à l'ancien destinataire.
- **Envoyer maintenant** sur un envoi tous les 2 mois ou plus : la dernière période de la série part, plus une période à cheval sur deux rapports.
- Fiche d'un envoi enregistrée alors qu'il vient de partir : la date du prochain envoi ne revient plus en arrière.
- Destinataire dont l'adresse est sur plusieurs comptes GLPI : il reçoit bien le fichier Excel.
- Date changée par **Actions → Modifier** : le jour du mois choisi est gardé pour les envois suivants.
- Imprimante décochée d'un envoi, puis sortie de son contrat : elle reste décochée si elle y revient.
- Mail de plus de 30 lignes : les forfaits sont toujours nommés.
- Forfaits sans prorata : le mois où l'imprimante quitte son contrat, ou où il se termine, est compté en entier.
- Arrondi : un demi-centime monte toujours. Un montant déjà envoyé peut changer d'un centime s'il est recalculé.
- Imprimante supprimée définitivement : son tarif est effacé aussi, plus seulement l'historique.

Ajout en base : table `glpi_plugin_printgestion_contractfees`, colonne `contracts_id` de `glpi_plugin_printgestion_printerrates` et de `glpi_plugin_printgestion_printerratehistories`, colonne `contractfees_id` de `glpi_plugin_printgestion_billing_view`. « Mettre à jour » les pose ; sur un GLPI déjà en 1.0.8, le plugin le fait seul. Aucun droit ni aucune tâche nouvelle, script de sonde inchangé.

Copier le dossier de la version prévue pour votre GLPI, puis choisir « Mettre à jour » et « Activer » dans **Configuration → Plugins**.

## 1.0.7 — 2026-12-23

Mails du plugin : les 20 modèles ont la même présentation, claire et neutre, sans logo ni nom de société. Les textes sont plus courts, et une information absente ne laisse plus de ligne vide.

Votre logo et votre texte s'ajoutent dans chaque modèle : **Configuration → Notifications → Modèles de notifications**. Le logo se place dans la case vide à gauche du titre.

Mise à jour : un modèle jamais modifié prend la nouvelle présentation tout seul. Un modèle que vous avez modifié est gardé. Un modèle supprimé ou vidé reprend le texte du plugin : le mail part quand même. Pour ne plus l'envoyer, désactiver sa notification.

Nouvelle carte **Modèles de mails**, dans les réglages du plugin, onglet **Notifications** : l'état de chaque modèle, et **Reprendre le nouveau modèle** sur ceux que vous avez modifiés.

Les objets des mails, les destinataires et les envois ne changent pas. Aucune table, colonne ni tâche nouvelle, script de sonde inchangé.

### Alertes toner : une imprimante récente n'alerte plus à tort

- **Jours restants** : rien avant 14 jours de relevés et une consommation connue. La colonne dit « — », sa bulle « En cours de mesure », et seul le pourcentage décide. Avant, deux relevés suffisaient, et un développeur ou un kit à 91 % pouvait passer « Critique » avec « 4 jours ».
- **Rendement par défaut** (5 000 pages) : il ne donne plus jamais de jours restants, pour aucun consommable. Il aide seulement à repérer un niveau figé. Les pages par cartouche saisies sur une imprimante ne valent que pour ses toners.
- **Niveau figé suspect** : seulement pour un toner, après 7 jours sans bouger pendant que l'imprimante imprime. Plus jamais pour un tambour, un développeur, un kit ou un bac, ni pour un toner à 5 % ou moins : presque vide, il doit être commandé. Les imprimantes qui comptent de 10 en 10 ne sont plus accusées.
- Un toner figé dont les jours ne sont pas mesurés passe « À surveiller », à l'écran seulement, au lieu de « Bon ».
- Imprimante qui ne donne plus de relevé : une horloge à côté des jours restants.

### Commentaires d'une imprimante

- La colonne « Dernière note » s'appelle **Commentaire**, et l'entrée du menu **Commentaires…** (Alertes toner et Facturation). Un clic dans la colonne ouvre la même fenêtre.
- On peut en ajouter autant qu'on veut, **modifier** (crayon) et **supprimer** (corbeille). Un commentaire changé entre-temps par quelqu'un d'autre n'est jamais écrasé.
- Ce sont toujours les notes de GLPI, avec leurs droits. Les notes existantes sont gardées.

### Coût à la page : le tarif du contrat, d'office

- Onglet **Coût à la page** de l'imprimante : le tarif appliqué est écrit en tête, avec sa provenance. C'est celui du contrat lié ; il n'y a plus de champs vides à remplir.
- **Utiliser un autre tarif** : pour cette imprimante seulement, en N&B, en couleur ou les deux. **Revenir au tarif du contrat** l'enlève.
- Pages comptées à 0 € : l'onglet dit pourquoi (contrat terminé et sa date, contrat sans tarif, tarif couleur manquant, aucun contrat lié). Un bouton ouvre le contrat quand il y en a un.
- **Prix du contrat (forfait mensuel)** : à part, avec son bouton. Changer le tarif ne touche plus le forfait ni ses dates, et inversement.
- Fiche du contrat, onglet **Tarifs Print Gestion** : un avertissement quand le contrat n'est pas en cours, et la liste des imprimantes qui ont leur propre tarif.
- Le calcul ne change pas : un contrat terminé, sans reconduction tacite, ne donne toujours aucun tarif.
- Corrigé : un tarif propre à 0 € n'était pas enregistré quand l'imprimante avait déjà un forfait sans tarif.
- Un changement prévu pour plus tard (tarif, retour au contrat, forfait) peut être avancé ou repoussé ; le plugin répondait « Tarif inchangé ». La fenêtre prévient quand un changement déjà prévu sera remplacé.
- « Terminé le … » donne le dernier jour couvert, comme la fiche du contrat dans GLPI ; c'était le lendemain.

### Messages

- Une action réussie (commentaire, alerte transférée, commande, mise en demande, envoi programmé) ne s'affiche plus dans une bulle rouge « Erreur ».

Copier le dossier de la version prévue pour votre GLPI, puis choisir « Mettre à jour » et « Activer » dans **Configuration → Plugins**.

## 1.0.6 — 2026-12-23

Alertes d'imprimantes : une alerte veut dire que quelqu'un doit agir. Le papier à recharger, le format demandé et le bac de sortie plein deviennent des informations : jamais d'alerte, jamais de ticket. Une imprimante qui se dit « hors ligne » alors qu'elle répond au relevé est notée « En pause, mais joignable », en information.

« Intervention demandée » par une imprimante qui n'a plus de papier : plus d'alerte immédiate. Si la demande dure plus de 48 heures, une seule alerte, « Intervention demandée depuis plus de 48 h ». Une panne (four, moteur, module de finition…) ou une demande sans explication alerte toujours tout de suite, même s'il manque aussi du papier.

Bourrage ou capot ouvert : alerte après 24 heures au lieu de 4. Nouveau réglage « Bourrage ou capot : alerte après (h) », Configuration → Collecte SNMP. « Imprimante bloquée : alerte après (h) », 4 heures, ne sert plus que pour une pièce absente ou un message critique inconnu.

Onglet Alertes, partie **Imprimantes** : les cartes laissent la place à un vrai tableau GLPI (imprimante, client, modèle, nature, situation, début, durée, état), avec ses filtres, son tri, son export, ses recherches enregistrées et ses actions sur plusieurs lignes. Il s'ouvre sur « À traiter » ; « En cours », « Historique » et « Masquées » sont à un clic. Les envois et les sondes gardent leurs cartes, chacun dans sa partie du menu à gauche.

Tableau : clic droit ou bouton **⋯** sur une ligne pour « Solutionné », « Remettre en cours », « Ne plus alerter », « Réactiver », ouvrir l'imprimante, ses erreurs ou sa sonde. « Solutionné » n'est plus proposé sur une information : elle se ferme seule.

« Ne plus alerter » sur une imprimante : le masquage ne tombe plus quand elle est éteinte pour la nuit ou le week-end.

Historique : les informations sont gardées 3 mois, le reste 12 mois. Les lignes de papier déjà terminées restent écrites « Blocage ».

Lien d'installation : **Envoyer le lien** l'envoie lui-même au client, sans passer par votre messagerie. « Préparer un mail » disparaît ; « Copier le lien » et « Annuler » restent. La ligne dit « Mail envoyé le … », ou pourquoi il n'est pas parti, avec **Renvoyer**. Texte et logo se changent dans son modèle, comme les autres mails du plugin.

Mails du lien d'installation : deux listes dans les réglages du plugin, onglet **Notifications**, pour choisir votre modèle : « Modèle du mail du lien » et « Modèle du mail du code à 6 chiffres ». Un modèle sans la balise du lien ou du code est refusé, avec la raison.

Page du client et ses deux mails : même présentation que GLPI et que les mails de signature. Un modèle jamais modifié la reçoit tout seul ; un modèle retouché n'est pas touché.

Graphique des cartouches : il s'affiche dès le premier relevé, avec le niveau actuel comme dernier point. Une imprimante qui ne donne pas de pourcentage le dit clairement.

### Alertes toner : un tableau plus lisible

- **Niveau** en barre de couleur. Un toner sans pourcentage a une barre hachurée, avec « Vide » ou « Presque vide ». Un niveau figé suspect a un petit flocon.
- **Tous les toners** : une petite jauge par toner de l'imprimante, avec un point orange sur ceux qui baissent.
- **Changé le** : le dernier changement de cartouche vu.
- **Jours restants** vides : la bulle dit pourquoi. Ces lignes passent à la fin, le niveau le plus bas d'abord.
- **Entité** : les deux derniers niveaux du client seulement, le chemin complet dans la bulle et les exports. Pareil dans le tableau des alertes d'imprimantes.
- « Référence non résolue », « Niveau figé suspect » et « Envoi en cours » ne sont plus des colonnes par défaut : des icônes et « Pris en charge » les remplacent. Elles restent au choix.
- Corrigé : quand la colonne « Transférée » apparaissait, les colonnes choisies par l'utilisateur disparaissaient.
- Corrigé : un clic droit fait pendant le chargement des lignes disait « Aucune action » ; le menu se complète maintenant tout seul.
- Corrigé : une alerte transférée gardait l'ancien message quand l'imprimante changeait de client.

### Un seul envoi pour plusieurs toners

- **Commander…** propose les autres toners de l'imprimante, bientôt finis : cases décochées, même commande.
- **Commande du jour** : les mêmes, marqués « Bientôt », sous les lignes de chaque imprimante. Les toners d'une imprimante sont côte à côte.
- Un toner à 25 % ou moins, sans jours restants fiables, passe « À surveiller ». À l'écran seulement : aucun mail, aucune demande automatique.
- Nouveau réglage « Bientôt à commander sous (%) », onglet Toner, carte « Seuils d'alerte » : 25, 0 pour couper.

### Ne plus alerter jusqu'au remplacement

- Le client a déjà la cartouche : l'alerte se tait, et revient d'elle-même pour la suivante.
- L'attente s'arrête quand la nouvelle cartouche est vue, ou marquée posée. Sinon, à la date limite, et l'écran le dit.
- Pendant ce temps, ni commande ni demande d'envoi pour ce toner, même si l'imprimante a deux fiches dans GLPI. « Réactiver les alertes » les permet de nouveau.
- « Ne plus alerter pendant… » s'arrête maintenant aussi à la pose d'une cartouche sur un toner sans pourcentage.
- Nouveau réglage « En attente de remplacement, au plus (jours) », onglet Envois, carte « Fiabilité des alertes et des envois » : 90, de 15 à 365.

### Notes de l'imprimante

- **Notes de l'imprimante…** au clic droit et dans **Actions**, depuis les Alertes toner et la Facturation (vue par imprimante). Ce sont les notes de GLPI, avec ses droits : « Lire les notes », « Mise à jour des notes ».
- Colonne **Dernière note**, seulement quand il y en a une. Une note ne prévient personne.

### Historique des cartouches

- Le bouton « Graphique des cartouches » devient **Historique des cartouches**. Il s'ouvre aussi depuis les Alertes toner (clic droit, ou clic sur le niveau) et depuis la Facturation (clic droit), sans quitter le tableau.
- Sous la courbe, la liste des changements de cartouche, avec ce qui a été constaté. Elle s'affiche même pour une imprimante sans pourcentage.

### Base et installation

Ajouts en base : colonnes `printer_jam_hours`, `gabarit_lien`, `snooze_replaced_max_days` et `companion_level` de `glpi_plugin_printgestion_configs`, `until_replaced`, `level_ref` et `cleared_since` de `glpi_plugin_printgestion_alert_snoozes`, `last_install` et `printer_levels` de `glpi_plugin_printgestion_alertview`, `date_mail` et `mail_error` de `glpi_plugin_printgestion_installlinks`, `service_since` de `glpi_plugin_printgestion_printerstates`. Une notification nouvelle : « Print Gestion - Lien d'installation ». Aucune tâche nouvelle, aucun droit nouveau, script de sonde inchangé.

Colonnes par défaut des Alertes toner : mises à jour une seule fois. Une vue personnelle n'est pas touchée : y ajouter soi-même « Tous les toners » et « Changé le ».

Copier le dossier de la version prévue pour votre GLPI, puis choisir « Mettre à jour » et « Activer » dans **Configuration → Plugins**. Faire ensuite Ctrl + F5 une fois dans le navigateur.

## 1.0.5 — 2026-12-22

Installer une sonde chez un client : dans l'onglet *Déploiement Agent* de l'entité, le fichier se télécharge comme avant, ou se donne par un lien avec le nouveau bouton **Partager un lien…**. Le lien vaut 7 jours, pour un seul PC, et s'annule à tout moment ; la liste sous les boutons dit s'il est en attente, téléchargé, installé, expiré ou annulé. **Préparer un mail** et **Copier le lien** servent à l'envoyer. Les adresses des imprimantes peuvent être données d'avance : la fenêtre d'installation les propose.

Lien, côté client : la page s'ouvre sans compte GLPI. Le client clique **Recevoir mon code**, tape le code à 6 chiffres reçu par mail (15 minutes, cinq essais), puis télécharge le fichier de son système avec les étapes à suivre. Rien n'est donné sans code vérifié : un robot de messagerie qui ouvre le lien n'envoie rien et ne télécharge rien. GLPI ne garde ni le lien ni le code, seulement leur empreinte. Création, premier téléchargement, installation et annulation sont dans l'historique de l'entité. Sans envoi de mail possible dans GLPI, le bouton est gris et dit pourquoi.

Fichier d'installation : dès l'ouverture, avant toute question, il demande à GLPI s'il est encore bon. Expiré, déjà utilisé, réservé à un autre PC, annulé ou plus à jour (TAG de l'entité ou version de GLPI Agent changés), il dit pourquoi et quoi faire, et n'installe rien. Avant, un fichier périmé ne le disait qu'après toutes les questions, avec « téléchargement impossible ». La fenêtre affiche la date de fin.

Fichier d'installation interrompu : il vaut toujours 7 jours et pour un seul PC, mais il ne se perd plus à la première coupure. Le même PC peut le relancer (dix fois au plus) jusqu'à la fin de l'installation. Une installation commencée avant la date de fin se termine. Un fichier fait avec la 1.0.4 et encore valable marche après la mise à jour, comme avant.

Colonne **Script de sonde** (liste Sondes, liste des agents de GLPI, onglet *Déploiement Agent*, page de la sonde) : « À jour », « En attente du prochain passage », « En retard » avec la raison, ou « Pas de script ». Elle se trie et se filtre.

Déplacer plusieurs sondes d'un coup : cocher les sondes, puis action **Déplacer vers…** (dix au plus). Elles passent l'une après l'autre ; à la première erreur tout s'arrête, et **Reprendre à l'étape …** repart de là. Une sonde de même TAG oubliée est signalée, avec **L'ajouter**.

Aperçu et suivi du déplacement, plus lisibles : un résumé en haut (d'où, vers où, ordinateurs, plages, tâches, imprimantes retrouvées), le bouton **Déplacer la sonde** à côté, puis une ligne par étape avec son détail sous un chevron. Une étape bloquée est déjà ouverte. Les étapes portent des noms plus courts : TAG de l'entité, Ordinateur et agent, Plages IP, Tâches de collecte, Données de Print Gestion, Relance des relevés.

Déplacer en gardant ou en changeant de TAG : l'aperçu propose **Garder le TAG** (comme avant) ou **Changer de TAG**. Le PC prend alors le TAG de la cible, ou celui que vous tapez, au passage suivant du script de sonde (30 minutes au plus). Une sonde peut ainsi partir vers une entité qui a déjà son TAG, ou laisser les autres sondes dans l'ancienne entité. Bloqué sans script de sonde, ou quand il ne s'est pas manifesté depuis plus de 24 heures.

Entité que sa sonde a quittée : l'onglet *Déploiement Agent* disait « TAG de l'entité vide ». Il dit maintenant où la sonde est partie et quand, avec **Aller sur …**. Le téléchargement et le lien y sont bloqués. **Réutiliser cette entité…** lui donne un nouveau TAG, jamais celui qui est parti.

TAG d'une entité changé dans GLPI : ses sondes prennent le nouveau toutes seules, au passage suivant du script (30 minutes au plus ; un ou deux passages de plus pour une sonde dont le script n'est pas à jour), puis GLPI Agent est relancé une fois, au repos. D'ici là, ce qui arrive avec l'ancien TAG est rangé dans la bonne entité. L'onglet *Déploiement Agent* et la page de la sonde disent où ça en est (« Nouveau TAG : reçu par 1 sonde sur 2 »). L'ancien TAG est refusé pour un autre client tant qu'un PC l'envoie encore. Il faut la règle d'affectation par TAG active. Avant, il fallait relancer un fichier d'installation sur chaque PC.

Écrans rangés en menus, comme dans GLPI : la page d'une sonde, **Imprimantes collectées**, un raccordement, **Installeur GLPI Agent** et l'import Sage montrent leurs parties une par une, dans un menu à gauche. La configuration du plugin a huit onglets ; **Sauvegarder** enregistre toujours tout. **Recalculer maintenant** a sa partie **Recalcul** ; au-dessus des listes, il ne reste qu'une petite horloge, ou un rond qui tourne pendant un calcul. La fiche Agent de GLPI a un onglet de plus, « Imprimantes collectées ».

Onglet *Déploiement Agent* : la carte « Déplacer une sonde » ne s'affiche plus que lorsqu'elle sert (sonde à faire venir, déplacement à reprendre). Pour déplacer une sonde d'ici : bouton **Actions** du tableau des sondes.

Commandes à distance : « Inventaire immédiat » n'est « Faite » que lorsque GLPI Agent a vraiment contacté GLPI. S'il a accepté sans rien envoyer, la commande passe à « Acceptée, aucun contact reçu » après dix minutes et dit d'envoyer **Relancer GLPI Agent**. Avant, elle était donnée pour faite alors que l'agent restait sur une autre tâche. Les deux commandes en attente ensemble sont jouées dans le bon ordre : la relance, puis l'inventaire.

Commande **Rapatrier le journal** : elle ajoute l'état de GLPI Agent et la fin de son propre journal, sans les mots de passe.

Découverte ou relevé relancé à la main : il n'est plus annulé avant l'appel de la sonde. La planification remettait une date de début dans le futur, et GLPI Inventory annulait le travail au contact de l'agent. La demande est maintenant gardée jusqu'à la réponse de la sonde, deux jours au plus.

**Relancer la découverte** et **Demander le statut** sur un PC injoignable : GLPI n'attend plus que huit secondes. Avant, la page pouvait durer plus de trente secondes, ou finir en erreur alors que la découverte était préparée.

Alertes toner : quand les jours restants sont fiables (au moins deux semaines de relevés, consommation mesurée sur l'imprimante), ce sont eux qui décident. Le pourcentage du réglage général (15 %) n'est plus alors qu'un filet de sécurité à 5 %. Un toner à 15 % qui tient encore un mois passe « À surveiller » au lieu de « Critique ». Sans estimation fiable, rien ne change. Un pourcentage saisi sur l'imprimante est toujours respecté.

Onglet **Seuils d'alerte** d'une imprimante : textes plus clairs, réglage général rappelé avec son unité, une bulle d'aide par champ.

Imprimantes HP : le code 66.80.xx s'affiche « Panne du module de finition », en intervention, alertée tout de suite. « Hors ligne », sa conséquence, ne fait plus une seconde ligne.

Script de sonde version 5, donné aux sondes à leur passage suivant. Si le premier passage d'une nouvelle version échoue, le PC remet l'ancienne.

Ajouts en base : tables `glpi_plugin_printgestion_installkeys`, `glpi_plugin_printgestion_installlinks` et `glpi_plugin_printgestion_tagrenames` ; colonnes `sonde_sha`, `sonde_due_sha` et `sonde_old_since` de `glpi_plugin_printgestion_probekeys`, `gabarit_lien_code` de `glpi_plugin_printgestion_configs`. Une notification nouvelle : « Print Gestion - Code du lien d'installation ». Aucune tâche automatique ni aucun droit nouveau. Les clés et les liens finis sont effacés après 90 jours.

Copier le dossier de la version prévue pour votre GLPI, puis choisir « Mettre à jour » et « Activer » dans **Configuration → Plugins**.

## 1.0.4 — 2026-12-10

Les paramètres des modules, des alertes, des envois, de la collecte et de la facturation sont présentés dans des cartes avec les champs natifs de GLPI.

Raccordement depuis GLPI : avec des identifiants SNMP existants, la même communauté dans l'autre version (v2c ou v1) est ajoutée en second à la plage, comme à l'installation. Une imprimante qui ne répond qu'en SNMP v1 est trouvée.

Fichiers d'installation et de réparation de la sonde : la clé vaut 7 jours au lieu de 24 h (toujours une seule utilisation).

Adresses des imprimantes : la sonde n'interroge plus que les adresses déclarées, avec une plage IP par groupe d'adresses qui se suivent. Des adresses sur plusieurs réseaux éloignés donnaient une seule plage, de la plus petite à la plus grande. Même chose pour le scan en local par l'agent du PC ; un fichier d'installation déjà téléchargé est refusé dans ce mode si ses adresses sont trop éloignées (en télécharger un nouveau). À l'installation, la liste saisie n'est plus coupée à 500 caractères : 4 000 au plus, refusée au-delà avec un message.

Fenêtre d'installation sous Windows : les messages de GLPI et les noms des imprimantes trouvées gardent leurs accents.

Sonde relancée sur un réseau déjà déclaré en une seule très grande plage : cette plage du plugin est remplacée par les seules adresses utiles, et ses recherches en attente sont annulées. Les imprimantes déjà connues et leurs identifiants SNMP sont gardés. Une plage ou une tâche créée à la main n'est jamais modifiée. Le fichier d'installation, relancé sur le PC, arrête aussi une ancienne recherche encore en cours ; depuis GLPI, redémarrer le PC de la sonde si elle y est encore occupée.

Installation : sous Windows, une adresse mal écrite est signalée dès la page des adresses, avant toute installation, et se corrige sur place. Une adresse refusée par GLPI est expliquée dans la fenêtre et gardée sur la fiche de la sonde. Les messages répétés sont regroupés. Avec des adresses sur plusieurs plages, les niveaux des imprimantes sont relevés dès l'installation, sans attendre le passage suivant de la sonde. Les longues listes d'adresses passent aussi dans les fichiers Linux et macOS. Sous Linux, si la liste des paquets du poste est périmée, le fichier la met à jour et réessaie.

Alertes des consommables : « WARNING » sur un bac de récupération, un tambour, un développeur ou un kit veut dire « niveau inconnu » ; il ne donne plus d'alerte « Presque vide ». Pour un toner, rien ne change. Quand l'imprimante signale un bac plein, une pièce en fin de vie ou à remplacer, l'alerte d'entretien est levée, y compris avec les codes et les textes propres à certaines marques (français, anglais, allemand, espagnol, italien).

Erreurs et alertes des imprimantes : plus de codes et de textes sont reconnus, d'après la liste officielle des codes et les documents publics des fabricants (HP, Toshiba, Canon, Konica Minolta, Ricoh, Kyocera, Sharp, Xerox, Lexmark, Brother, Epson). Un seul bac vide, imprimante en marche, devient une information ; « Plus de papier » reste un blocage quand l'imprimante est arrêtée. « Intervention demandée » sans autre précision, imprimante en marche, reste dans l'historique, sans alerte. La veille, le repos et les lignes vides ne sont plus notés. Une pièce à remplacer ou un entretien périodique annoncé par un texte donne une alerte d'entretien. Un copieur Ricoh qui attend un badge n'est plus signalé en panne. Le script des sondes n'a rien à faire de plus : tout se passe dans GLPI.

Configuration, « Rôles & notifications » : avec « utilisateurs ou adresses directes », le champ accepte aussi des adresses de messagerie tapées, en plus des utilisateurs GLPI. Une adresse mal écrite est refusée avec un message. Dans « Notifications du plugin », un interrupteur active ou coupe chaque notification sans quitter l'écran.

Sonde installée depuis une autre entité que celle de ses imprimantes : nouvelle action **Déplacer vers une autre entité…** sur la page de la sonde, et carte « Déplacer une sonde » dans l'onglet *Déploiement Agent* de l'entité (« Déplacer vers… », « La faire venir ici »). Elle déplace la sonde avec tout ce qui va avec, en six étapes : le TAG, l'ordinateur (transfert natif de GLPI, réglé pour ne rien supprimer de ce qui a été saisi à la main ; les liens posés par l'inventaire reviennent à son passage suivant, sauf les logiciels d'un PC sonde) et l'agent, les plages IP, les tâches de GLPI Inventory, les données de Print Gestion (raccordement, clé, erreurs, commandes, alertes, tickets automatiques), puis la relance des relevés avec un « Inventaire immédiat ». L'aperçu dit exactement ce qui sera fait, avec les blocages, les droits manquants et les imprimantes qui ne seront plus relevées ; rien ne part si la situation a changé depuis l'aperçu. Chaque étape est relue dans la base ; à la première erreur, tout s'arrête et **Reprendre à cette étape** repart de là. La limite de temps de PHP ne coupe pas le déplacement, même sur un serveur lent. Le suivi donne l'heure et le résultat de chaque étape, puis ce qu'il reste à attendre. Les rythmes de relevé ne sont pas copiés. Un PC de sonde transféré à la main affiche le lien « Terminer le déplacement de la sonde ».

Relever quand même : les imprimantes qu'une sonde voit, mais qui sont rangées hors de sa portée, peuvent être relevées dans leur entité actuelle, sans rien déplacer (raccordement : « Relever ces N imprimantes dans leur entité actuelle » ; carte « Sonde responsable » : « Relever quand même… »). Elles deviennent des cibles directes de la tâche d'inventaire réseau de la sonde. Écartées d'office : imprimante à la corbeille, numéro de série vide, générique ou porté par une autre fiche (corbeille comprise), sans identifiant SNMP, déjà relevée par une autre sonde, ou rangée dans une entité qui transfère d'office les équipements inventoriés. **Retirer** rend l'imprimante à la règle des plages. La fiche de l'imprimante dit « Relevée hors de son entité par la sonde … ».

Une seule règle d'entité, celle de GLPI Inventory : depuis une plage IP, seules les imprimantes de l'entité de la plage et de ses entités mères sont relevées, jamais celles d'une entité sœur ou fille. La couverture des sondes, la carte « Sonde responsable » et les résultats du raccordement suivent tous cette règle. Une imprimante d'une entité mère (racine, revendeur) n'est confiée qu'à une sonde qui l'a déjà trouvée. Le script de la sonde continue de lire l'état des imprimantes d'une entité fille, comme en 1.0.3.

Deux fiches avec le même numéro de série, l'une à la corbeille : l'inventaire met à jour la fiche active. GLPI prenait la première venue, et pouvait ressortir l'ancienne de la corbeille. Actif avec le filtre des découvertes, allumé par défaut.

Carte « Sonde responsable » de l'imprimante : la sonde est trouvée par ce qu'elle a vraiment vu (adresses du raccordement, plages, cibles directes, dernier inventaire réseau), avec la position de son entité (même entité, entité mère, fille, sœur) et ce que cela change. « Vue par la sonde …, pas relevée » propose **Déplacer la sonde…**, puis **Relever quand même…**. Sans sonde, la vraie raison remplace « Aucune sonde trouvée ». Les noms des entités hors des droits de l'utilisateur sont masqués.

Raccordement : le résultat « Mauvaise entité » (rouge) devient « Dans une autre entité » (orange). Le bandeau dit d'où viennent ces fiches (là avant le raccordement, arrivées avec lui, à la corbeille) et propose **Déplacer la sonde vers …** ou **Relever ces N imprimantes dans leur entité actuelle**. **Ramener ici** passe par le transfert natif de GLPI, et seulement quand il ne casse rien : jamais pour une fiche rangée dans une entité sœur, jamais pour une fiche d'avant le raccordement rangée dans une entité mère, fille ou sans lien, jamais quand son contrat ou son lieu est rangé dans son entité actuelle, ni quand des cartouches sont enregistrées sur l'imprimante ; la bulle dit pourquoi. **Restaurer** et **Ramener ici** sont refusés pour une fiche dont le numéro de série est porté par une autre fiche hors corbeille : ce serait un doublon (un numéro générique, 0000000000 ou UNKNOWN, n'en fait jamais un). Le bandeau ne promet un de ces boutons que si toutes les fiches concernées l'ont. Aucun écran ne propose de déplacer la sonde vers une entité où elle perdrait des imprimantes déjà relevées et connues avant son raccordement, et le déplacement est refusé quand elle en perdrait autant qu'elle en gagnerait, ou plus : une sonde déplacée au bon endroit n'est pas renvoyée d'où elle vient. **Remonter à nouveau** (Imprimantes exclues), pour un doublon, retire la règle et laisse la fiche à la corbeille ; la restaurer depuis la corbeille de GLPI est refusé. « Découverte lancée » passe seul à « Terminé » quand plus rien n'attend la sonde ; un raccordement terminé se revérifie (**Vérifier de nouveau**). À l'étape 5, une imprimante relevée hors de l'entité du raccordement est signalée avant le clic : son lieu et son contrat se règlent dans son entité.

Page de la sonde : ligne « Dernier passage du script » (date et adresse du PC). Une sonde qui ne relève aucune imprimante dit pourquoi : pas de plage, pas de tâche active, imprimantes dans une autre entité, sans identifiant SNMP, ou jamais trouvées par elle. Sans droit sur l'entité d'une imprimante, son nom et son entité sont masqués. Les onglets de sonde n'apparaissent plus que sur les agents qui sont des sondes : un agent qui a une clé de sonde, qui collecte au moins une imprimante, ou qu'un raccordement ou une tâche de collecte de Print Gestion utilise.

Clé de sonde : le script enregistré avant le premier inventaire du PC est rattaché à son agent dès que GLPI crée cet agent. En attendant, la fiche dit « Script enregistré à hh:mm, rattachement au prochain passage » en bleu, sans bouton, et la carte Santé ne compte plus ces sondes dans l'« ancien mécanisme ». Le rattachement se fait par l'identifiant du PC (deviceid) ; par le nom, dans l'entité exacte du fichier d'installation, ou dans une de ses sous-entités pour un PC apparu dans GLPI après l'installation de la sonde (une heure de marge) ; jamais depuis la racine. À chaque passage, la clé suit l'entité de son agent. Un PC qui appelle avec une clé inconnue est signalé (carte Santé, carte « Clé de sonde refusée » de sa sonde) ; un administrateur peut l'**Adopter**.

Journal de la sonde sur le PC (`sonde.log` sous Windows, `/var/log/printgestion-sonde.log` sous Linux et macOS) : la ligne d'enregistrement donne l'entité et l'agent GLPI (numéros). Une ligne « Etat : … » est écrite quand l'état change, sans accents, par exemple « Etat : agent GLPI 48 (entite GLPI 12) ; GLPI ne me confie aucune imprimante : 12 imprimante(s) hors de portee : imprimantes dans l entite 13 (entite soeur), plages dans l entite 12. » Un bilan de la veille est écrit au premier passage du jour. Un ennui (GLPI injoignable, sonde refusée, GLPI Agent arrêté) s'écrit à son début, puis une fois par jour, puis à son retour, avec le nombre de passages. **Rapatrier le journal** l'affiche du plus récent au plus ancien, avec l'ancien journal (`.old`) après une rotation.

Commandes à distance : gardées douze mois (le résultat, 30 jours), les plus anciennes repliées sous la carte. Chaque demande et chaque issue s'écrivent aussi dans l'onglet Historique de l'agent.

GLPI Inventory : version validée 1.7.0 (nouvelle série à partir de 1.8.0). Une version plus récente ne donne plus d'avertissement jaune sur la page du raccordement : pour l'administrateur, c'est une note bleue, « pas encore confirmée par un relevé ». Dans la carte Santé, c'est un point « jamais confirmé par le réel ». Les deux disparaissent dès qu'une sonde a relevé des niveaux sous cette version ; un relevé d'avant la mise à jour ne compte pas. Ils reviennent à la version suivante.

Messages : « Rien ne remontera pour l'instant » seulement quand rien ne peut remonter (inventaire désactivé, GLPI Inventory inutilisable, dépendances, cron). « Collecte incomplète » passe en orange, avec les nombres ; il reste rouge quand l'inventaire est désactivé ou que GLPI Inventory est installé mais inactif. Une version de GLPI Agent épinglée n'est plus une alerte. Règle d'affectation par TAG créée par le plugin : motif `/^(.+)$/`, un agent sans TAG ne la déclenche plus ; l'ancienne règle du plugin en `/^(.*)$/` est corrigée au premier geste d'un administrateur sur le TAG (enregistrer un TAG, activer la règle, déplacer une sonde) ; une règle faite à la main jamais.

Gros parc : la couverture des sondes est calculée par la tâche de chaque minute `PrintgestionRebuildAlerts`, toutes les 10 minutes ou après un changement, jamais pendant le passage des sondes tant que la tâche tourne. Les pages Sondes et Imprimantes collectées montrent le dernier calcul et se mettent à jour seules. Chaque sonde Windows ou Linux attend de 0 à 10 minutes avant son passage, un décalage propre à chaque sonde, sauf dans l'heure qui suit son enregistrement. Au plus 20 installeurs de GLPI Agent par tranche de 10 minutes (hors « Mettre à jour maintenant ») ; un rattrapage de jour attend la nuit, sauf pour une sonde pas vérifiée depuis 2 jours. Purges des grosses tables par lots de 5 000 lignes ; journal des raccordements effacé après 365 jours. `printgestion.log` : une ligne de synthèse par demi-heure au lieu d'une par relevé. Mails des sondes sans contact ou en erreur : un par entité ; au-delà de 10 entités, un seul résumé si une notification couvre leur entité commune. Après une panne du cron d'au moins 6 h, pas d'alerte « imprimante muette » pendant au moins 24 h (3 jours au plus si les pannes se répètent). Une tâche d'inventaire sans aucune imprimante à relever est repoussée de 2 h au plus. Fichiers d'installation en très grand nombre : les clés les plus anciennes, encore valables, sont oubliées, et un message orange le dit.

Aucune table ni colonne nouvelle. Les gabarits des mails des sondes jamais modifiés sont mis à jour d'eux-mêmes à la première page ouverte.

Copier le dossier de la version prévue pour votre GLPI, puis choisir « Mettre à jour » et « Activer » dans **Configuration → Plugins**.

## 1.0.3 — 2026-11-29

La même pour GLPI 11 et GLPI 12 : étiquettes `printgestion-1.0.3_glpi11` et `printgestion-1.0.3_glpi12`. Dix
tables nouvelles (clés et erreurs des sondes, état et historique des imprimantes, consommables complétés, imprimantes
exclues, rythme du relevé des erreurs par entité, commandes à distance, tickets automatiques, historique des tarifs
propres des imprimantes), des colonnes nouvelles (dates d'application des tarifs et tarif qui en a terminé un autre,
lignes à vérifier de la Facturation, origine et anomalies des relevés manuels, relevés demandés groupés par contact,
mails d'une commande, suivi public des colis, emplacement disparu, base de l'estimation des toners, jour de la série
des envois programmés) et des réglages nouveaux : `printer_block_hours`, cartes « Fiabilité des alertes et des envois », « Facturation à la page » et
« Tickets automatiques », jour du mois des relevés demandés, mail des sondes en erreur. Depuis la 1.0.2 : remplacer le
dossier du plugin, puis « Mettre à jour » dans Configuration → Plugins, puis « Activer ». Sur une base déjà en 1.0.3,
ce qui manque (tables, colonnes, valeurs, notification des sondes en erreur, tâche des tickets automatiques,
gabarits) se crée de lui-même à la première requête : ni « Mettre à jour » ni réinstallation. Chaque reprise de
données n'est faite qu'une fois par base (repère `late_data_done` de la configuration du plugin, effacé à la
désinstallation) : une notification supprimée par l'administrateur n'est pas recréée ; une reprise en échec
est journalisée et refaite au contrôle suivant.

### Sondes : la mise à jour de GLPI Agent pilotée par GLPI

- Un script de sonde, posé par le fichier unique d'installation (ou, sur une sonde déjà en place, par « Poser le
  script de sonde » depuis sa fiche), passe toutes les 30 minutes : tâche planifiée « Print Gestion - sonde » sous
  Windows (compte SYSTEM, 5 minutes après le démarrage, passage manqué rattrapé), `/etc/cron.d/printgestion-sonde` sous
  Linux (et au démarrage), service launchd `com.printgestion.sonde` sous macOS (premier passage lancé à la pose). Il
  remplace la tâche mensuelle (winget, `cron.monthly`, launchd mensuel), retirée au passage : une seule mise à jour,
  celle que pilote GLPI.
- Chaque nuit à 3 h (ou au premier passage suivant si le PC était éteint), il demande à GLPI la version du parc.
  Agent en retard et mise à jour automatique posée : l'installeur officiel est téléchargé **depuis le serveur GLPI**,
  jamais depuis Internet, sa taille et son empreinte SHA-256 contrôlées, l'installation lancée quand l'agent est au
  repos (sinon reportée au passage suivant), puis le résultat rendu à GLPI : version constatée, code de l'installeur
  et cause lue dans son journal (« Error 1603. … »). La configuration de l'agent est gardée.
- Ce qui n'est pas un échec n'en est pas un : Windows Installer occupé par une autre installation (1618) ou
  redémarrage demandé pour finir (3010, 1641) sont dits tels quels, et la version est revérifiée la nuit suivante.
  Téléchargement incomplet (coupure, disque plein) et commande d'installation impossible à écrire sur le PC ont leur
  propre cause.
- Chaque sonde a sa propre clé, remise à l'enregistrement contre la clé à usage unique du fichier, lisible seulement
  par SYSTEM et les administrateurs (Windows) ou root (Linux, macOS). Elle ne vaut plus rien une fois la sonde retirée
  par le fichier de retrait. La sonde est rattachée à son agent par l'identifiant de celui-ci, même quand Windows
  tronque le nom du PC.
- Fiche de la sonde, carte « Version et mise à jour » : versions, dernier résultat, **Mettre à jour maintenant** (au
  prochain passage, 30 minutes au plus), **Couper** ou **Poser la mise à jour automatique** (rien à lancer sur le
  PC), **Reposer le script de sonde**. Page « Sondes » : colonne **Dernière vérification** (À jour, Mise à jour
  réussie, Échec de la mise à jour, Ancien mécanisme…). Santé de la configuration : sondes en échec, sans nouvelles
  depuis trois jours, ou encore sur l'ancien mécanisme.
- Une sonde déjà posée garde l'ancienne tâche mensuelle tant qu'on ne lui a pas posé le script : sa ligne dit
  « Ancien mécanisme », sa fiche propose **Poser le script de sonde et mettre à jour** (un fichier à lancer une fois
  sur le PC) et **Poser le script de sonde**.
- Une sonde dont l'agent est déjà dans la version du parc est dite « À jour » dès son premier passage, sans attendre
  la nuit ; un agent en retard attend la nuit (ou « Mettre à jour maintenant »).
- Paquets ZIP (recours quand l'antivirus refuse les scripts) : plus de tâche mensuelle ; le script de sonde se pose
  ensuite depuis la fiche de la sonde.
- Linux sans démon cron : l'installation le dit (« cron absent : installez cron (paquet cron ou cronie), puis
  relancez ce fichier ») au lieu de poser une tâche qui ne passerait jamais.
- « Poser le script de sonde » ne met pas l'agent à jour dans la journée : ce sera la nuit, ou tout de suite avec
  « Poser le script de sonde et mettre à jour » ou « Mettre à jour maintenant ». Après une réussite, l'installeur et
  son journal sont effacés du PC ; après un échec, ils restent pour le diagnostic.
- Compte rendu des fichiers d'installation et de retrait : un PC dont le nom dépasse 15 caractères (Windows le
  tronque) est retrouvé par son nom court, s'il est le seul de l'entité à commencer ainsi.
- Deux commandes de dépannage sur le PC de la sonde : `test` (ce que la sonde lit d'une imprimante, en SNMP v1, v2c
  ou v3) et `capture` (relevé brut, en lecture seule, au format d'un simulateur SNMP, pour reproduire une imprimante).
- Sonde Linux et imprimantes en SNMP v3 chiffré (AES) : GLPI Agent n'installe pas le module de chiffrement ; installer
  `libcrypt-rijndael-perl` (Debian, Ubuntu) ou `perl-Crypt-Rijndael` (Red Hat et dérivés). Sans lui, la sonde dit
  « Crypt::Rijndael perl module needs to be installed ».

### Sondes : un script qui se protège et se répare (révision 3)

- Script de sonde révision 3 : les PC qui ont une révision plus ancienne se mettent à jour seuls. Le lanceur nouveau
  (retour en arrière, GLPI injoignable dit par le lanceur, emplacement sous Linux et macOS) arrive avec le fichier
  d'installation ou « Reposer le script de sonde ».
- Dossier `%ProgramData%\PrintGestion` (Windows) : SYSTEM et les administrateurs seuls y écrivent, les utilisateurs
  lisent. Les droits sont posés à l'installation et repris à chaque passage, seulement quand le script tourne en
  SYSTEM ou en administrateur élevé ; la clé reste à SYSTEM et aux administrateurs seuls. Un utilisateur du PC ne peut
  plus y déposer un script ou une commande d'installation que la sonde lancerait avec les droits du système. Un
  nouveau script resté en attente (`.new`) au début d'un passage est effacé.
- Linux et macOS : le lanceur passe dans `/var/lib/printgestion/printgestion-sonde` (dossier et lanceur à root seul) ;
  l'ancien, dans `/usr/local/sbin` (laissé à l'utilisateur par Homebrew sur un Mac Intel), est retiré. Sous Linux, un
  seul lanceur à la fois (`flock`) : un passage long ne se double pas.
- macOS : le service lance le lanceur lui-même (c'est son nom que montre Réglages → Ouverture), sans passage au
  démarrage du Mac (réseau et agent pas encore prêts : fausses erreurs) ; le premier passage est lancé à la pose. Le
  rechargement du service attend la fin de l'arrêt avant de le relancer (« Bootstrap failed: 5 » évité), y compris
  quand l'installation relance GLPI Agent.
- Mise à jour du script : comparée par son empreinte SHA-256, si bien qu'un script retouché sous le même numéro
  arrive aussi sur les PC ; taille et empreinte contrôlées, puis compilation essayée avec le perl de l'agent avant
  d'être confiée au lanceur. Le lanceur garde l'ancienne version (`printgestion-sonde.pl.old`) et la remet en place si
  la nouvelle s'arrête net à son premier passage ; cette version-là n'est plus proposée au PC tant que le script du
  serveur ne change pas.
- Agent rattaché par son identifiant seulement dans l'entité de la sonde et ses sous-entités : la clé d'une sonde ne
  donne jamais les imprimantes (adresses, identifiants SNMP) d'un agent d'un autre client.
- Réinstallation sur un PC : sa clé est remplacée (même agent, ou même nom dans l'entité quand l'ancienne clé n'a pas
  d'agent ou se tait depuis trois jours) ; un autre PC vivant du même nom garde la sienne ; une clé fantôme du même
  agent part dès que la nouvelle le retrouve. Les erreurs passent à la nouvelle clé.
- Agent supprimé dans GLPI (nettoyage natif des agents anciens compris) : la clé de la sonde et ses erreurs restent,
  détachées ; le PC qui revient retrouve son nouvel agent au passage suivant, sans réinstallation. Une clé sans agent
  et sans nouvelles depuis 30 jours est retirée.
- Adresse de GLPI envoyée à chaque passage : un serveur renommé ou déplacé se dit tout seul. Le PC vérifie la nouvelle
  adresse par un appel réussi avant de l'écrire dans `sonde.cfg`, une fois par jour au plus ; une adresse fausse
  n'est pas adoptée. Une redirection vers le même serveur (http → https) est suivie. Le nom du PC est envoyé tel
  qu'il est maintenant : un PC renommé se fait reconnaître.

- Fichier de sonde ou d'installation lancé deux fois : pendant la mise à jour de l'agent, il s'arrête sans rien toucher
  (l'effacer annulait l'installation, code 1603) ; une fois fini, il dit que la sonde est déjà enregistrée. Clé périmée
  ou déjà utilisée ailleurs : le message dit quoi faire, et la sonde en place garde son adresse et sa clé.
- Compte rendu de mise à jour perdu en route : dès que le PC repasse avec la version envoyée, la sonde est « Mise à jour
  réussie » ; sinon l'installeur repart après deux heures, ou au passage suivant avec « Mettre à jour maintenant ».
- Fichier de sonde lancé sur un autre PC que le sien : refusé avant toute écriture, sans consommer sa clé (il
  rattachait la sonde d'un autre poste). Un PC renommé depuis son dernier inventaire reste accepté : sa sonde le prouve
  par sa clé. PC sans GLPI Agent : dit avant d'écrire quoi que ce soit. GLPI injoignable : message clair, la clé reste
  valable.
- Deux fichiers lancés en même temps : le second s'arrête en le disant. La demande d'autorisation administrateur est
  annoncée, et la fenêtre reste ouverte si PowerShell s'arrête avant la fin.
- Mise à jour de l'agent coupée net (PC redémarré, éteint) : dite « interrompue » et retentée d'elle-même, trois fois
  au plus, au lieu d'attendre la nuit suivante.
- Installation et retrait lancés pendant une mise à jour de l'agent : ils attendent que la sonde ait fini (Windows,
  Linux, macOS), puis le retrait relit ce qui est installé (il annonçait « Terminé » en laissant la nouvelle version).
  Windows Installer ou apt occupé : attente de cinq minutes au plus au lieu d'un échec.

### Sondes : erreurs rencontrées

- Ce qui empêche une sonde de faire son travail devient une **erreur rencontrée**, distincte des erreurs
  d'imprimantes : où (installation, lanceur du script, script de sonde, GLPI Agent, mise à jour de l'agent, relevé
  d'état, connexion à GLPI), pourquoi, depuis quand, combien de fois.
- Rien ne se perd : le script garde chaque erreur sur le PC (`erreurs.json`) et l'envoie au passage suivant, jusqu'à
  ce que GLPI l'ait enregistrée — coupure réseau comprise (« GLPI injoignable depuis ce PC : 4 passages manqués »).
  Une erreur n'est comptée reçue que si GLPI l'a écrite ; sinon le PC garde toute sa file. Ce que le script ne peut
  pas dire (GLPI Agent ou script introuvable, script arrêté net), le lanceur le signale lui-même — PowerShell sous
  Windows, curl sous Linux et macOS —, avec les premières lignes d'erreur de perl. Signaler ne fait jamais échouer le
  passage.
- Causes nouvelles : nouvelle version du script incomplète, d'une autre empreinte, ou qui ne démarre pas sur ce PC
  (l'ancienne reste en place) ; nouvelle version remise en arrière par le lanceur ; script qui ne joint plus GLPI
  alors que le PC y arrive (proxy, certificat : dit par le lanceur au troisième passage manqué) ; relevé d'état reçu
  incomplet ; GLPI qui refuse les appels de la sonde (module coupé, plugin désactivé).
- GLPI constate ce que le PC ne peut pas dire : sans nouvelles depuis trois jours, installeur envoyé et toujours sans
  compte rendu deux heures après, relevé demandé et jamais reçu. Une mise à jour en échec, un installeur absent du
  serveur, un module Perl absent du PC (SNMP v3 sous Linux) ou un script de sonde que le fichier d'installation n'a
  pas pu poser en sont aussi.
- Chaque erreur se referme d'elle-même quand sa cause disparaît : passage suivant terminé (une erreur d'installation
  se referme au premier passage), agent qui répond, relevé reçu, mise à jour réussie, script enregistré, fichiers du PC
  de nouveau écrits. Une sonde qui ne suit plus aucune imprimante n'attend plus de relevé ; un « relevé non reçu »
  arrivé après que GLPI l'a bien rangé est ignoré. La même erreur qui revient compte ses occurrences ; historique
  gardé douze mois.
- Page « Sondes » : vignette et colonne **Erreurs de la sonde** (« Erreur rencontrée », où et pourquoi en bulle), à
  côté de la conformité de version. Page de la sonde : carte **Erreurs de la sonde** (toutes les erreurs en cours,
  puis l'historique replié). Fiche du client, onglet Déploiement Agent : « Erreur rencontrée » sur la ligne de la
  sonde ; assistant de raccordement : l'erreur dans les conditions de la sonde. Onglet Alertes : carte « Erreur
  rencontrée sur la sonde ». Santé de la configuration : sondes en erreur. Une sonde que GLPI n'a pas encore
  rattachée à son agent (agent jamais inventorié, nom qui ne correspond pas) paraît aussi, sous le nom du PC, dans
  l'onglet Alertes (carte sans menu) et dans la santé de la configuration.

### Sondes : mail des sondes en erreur

- Notification nouvelle « Print Gestion - Erreur rencontrée sur une sonde » : un mail par sonde, avec ses erreurs en
  cours (où, pourquoi, depuis quand) et le lien de la sonde. Créée inactive, comme les autres : destinataires et
  activation dans Configuration → Notifications.
- Réglages dans Configuration → Inventaire → Agent cleanup, carte Print Gestion : **Sondes en « Erreur rencontrée »**
  (Oui / Non, Non par défaut) et **Prévenir d'une sonde en erreur** (liste native de GLPI : tout de suite, après 1, 2,
  4, 8 ou 24 heures ; 2 heures par défaut : une coupure passagère se referme seule). Contrôle toutes les dix minutes,
  par la tâche des raccordements.
- La notification et son gabarit sont posés une fois par base (installation, mise à jour, ou reprise d'une base déjà
  en 1.0.3) : supprimés par l'administrateur, ils ne reviennent plus, même à la sonde en erreur suivante.

### Imprimantes : erreurs et alertes

- Toutes les heures par défaut, la sonde lit l'état de chaque imprimante qu'elle suit : alertes de l'imprimante
  (table d'alertes Printer-MIB), état d'erreur, écran, consommables — en SNMP v1, v2c ou v3, avec les identifiants
  retenus par l'inventaire. Le relevé d'une imprimante dont le numéro de série a changé (adresse IP réattribuée) est
  écarté.
- Rythme réglable par entité, indépendant de l'inventaire : onglet « Déploiement Agent » de l'entité, carte « 4.
  Fréquence des relevés », ligne **Erreurs des imprimantes**, juste sous la fréquence des relevés (toutes les 1, 2,
  3, 4, 6, 12 ou 24 heures, ou comme l'entité parente ; administrateur du plugin). Pris en compte au passage suivant
  de chaque sonde.
- Par roulement : à chaque passage, les imprimantes dues, jamais lues d'abord puis les moins récemment lues, 300 au
  plus, envoyées à GLPI par morceaux de 100. Un gros site ne dépasse jamais le temps d'un passage, aucune imprimante
  n'attend plus que les autres. Un relevé vide, coupé ou mal formé n'est plus rangé : GLPI répond « relevé illisible »
  et la sonde le refait.
- Onglet **Erreurs et alertes** de la fiche imprimante : état actuel (en panne, bloquée, entretien dû…), situations
  en cours avec leur durée, écran de l'imprimante, dernier relevé, sonde ; historique de 12 mois (début, fin, durée,
  nature, code, écran), filtré par période et par nature.
- **Solutionné** (bouton sur chaque ligne en cours, ou **Tout solutionner**) : la situation n'est plus affichée ni
  alertée (pastilles, onglet Alertes, tickets automatiques), même si l'imprimante la signale encore. Elle reste dans
  l'historique (filtre « Solutionnées », avec la date et l'auteur), peut être remise en cours, et revient d'elle-même si
  l'imprimante cesse de la signaler puis la signale à nouveau. Droit : Alertes toner → Modification.
- Onglet **Alertes** du module, carte « Erreur d'imprimante » : **intervention** demandée par l'imprimante, tout de
  suite ; **entretien** dû (bac de récupération, tambour, kit), sauf si son niveau est déjà suivi par les alertes
  toner ; **blocage** (bourrage, papier, capot ouvert, bac de sortie plein) au-delà de 4 heures, réglable
  (Configuration → Print Gestion → Collecte SNMP, « Imprimante bloquée : alerte après (heures) »). Une imprimante qui
  ne répond plus relève de l'alerte « Muette », pas d'un doublon. Carte « Sonde en difficulté » : erreur rencontrée sur
  la sonde (installation, script, agent, mise à jour, relevé), sonde sans nouvelles. **Ne plus alerter** et
  **Ouvrir** comme sur les autres cartes.
- Droits : erreurs d'imprimante avec **Alertes toner → Lecture**, sondes avec **Collecte SNMP / Déploiement Agent →
  Lecture** ; l'onglet Alertes s'ouvre avec l'un des deux, ou avec Expéditions → Lecture comme avant.

### Sondes : commandes à distance

- Page de la sonde, carte **Commandes à distance** : **Tester une imprimante** (lecture immédiate, comme le relevé
  d'état), **Capturer une imprimante** (relevé brut `.snmprec`, en lecture seule), **Rapatrier le journal** (fin de
  `sonde.log` et dernières erreurs de perl), **Inventaire immédiat** (GLPI Agent contacte GLPI tout de suite),
  **Relancer GLPI Agent**. Rien à demander au client : le PC prend la commande à son passage suivant (30 minutes au
  plus), la joue, puis rend son résultat, à lire sur la carte ou à télécharger.
- Liste fermée : le PC ne joue que ces commandes, avec les adresses et identifiants SNMP que GLPI connaît pour les
  imprimantes de cette sonde. Cinq commandes en attente au plus par sonde ; une commande jamais prise expire après
  deux jours, une commande prise et sans résultat passe en échec après une heure ; résultats gardés 30 jours.
- Droits : voir la carte avec **Collecte SNMP / Déploiement Agent → Lecture**, envoyer une commande avec **Mettre à
  jour**.
- Fiche Agent de GLPI : erreurs et commandes ont chacune leur onglet, **Erreurs de la sonde** et **Commandes à
  distance**, à côté de **Sonde Print Gestion**, avec le nombre d'erreurs ouvertes et de commandes pas encore rendues.
  La page de la sonde du module garde ses trois cartes. Page « Sondes » : colonne Version lisible (« 1.21 » au lieu du
  champ brut de GLPI), recherche comprise.

### Tickets automatiques

- Configuration → Print Gestion, section Collecte SNMP, carte **Tickets automatiques**, **coupée par défaut** : un
  ticket GLPI part tout seul pour ce qui demande quelqu'un, avant que le client n'appelle, avec les délais (SLA) de sa
  catégorie.
- Pour chaque sorte, un interrupteur et un délai (tout de suite, 15 ou 30 minutes, 1, 2, 4, 8, 24 ou 48 heures) :
  intervention demandée par l'imprimante (oui, tout de suite), entretien dû (non, 24 h), imprimante bloquée (oui, tout
  de suite après le seuil « Imprimante bloquée »), imprimante qui ne remonte plus (non), sonde en erreur (oui, 2 h),
  sonde sans contact (oui). Puis le type (Incident), la catégorie, l'urgence (Moyenne) et le groupe chargé.
- Un ticket par imprimante ou par sonde et par épisode : un problème de plus s'y ajoute en suivi. Quand plus rien
  n'est signalé, le ticket est résolu (« Résoudre quand la panne disparaît », allumé) s'il n'a reçu ni suivi ni tâche
  d'un technicien ; sinon un suivi le dit, et le technicien conclut. Un ticket résolu ou supprimé à la main pendant que
  le problème dure n'en fait pas naître un autre. Rien n'y est mis au nom de l'utilisateur connecté quand la tâche
  tourne pendant sa page (mode GLPI) : ni rédacteur, ni auteur des suivis et de la solution, ni assignation.
- **Tickets créés par passage, au plus** : 20 par défaut (1 à 200) ; une coupure qui touche tout un site ne fait pas
  cent tickets d'un coup. Ces tickets ne bloquent pas la commande d'une cartouche (verrou « ticket récent »), sauf si
  **Ces tickets bloquent les commandes de toner** est allumé.
- Tâche automatique nouvelle `PrintgestionAutoTickets`, toutes les cinq minutes ; elle ne fait rien tant que la carte
  est coupée.

### Imprimantes : « Ne plus remonter »

- Supprimer une imprimante ne suffisait pas : la sonde la retrouvait. À la corbeille, GLPI la reconnaissait et la
  mettait encore à jour ; purgée, elle revenait comme neuve. **Ne plus remonter** (carte « Sonde responsable » de la
  fiche imprimante, clic droit d'« Imprimantes collectées », résultats d'un raccordement) pose une règle d'import
  native de GLPI, en tête : imprimante de ce numéro de série (ou, sans numéro, de cette adresse MAC) → import refusé,
  quelle que soit la sonde. L'imprimante passe à la corbeille : historique gardé, plus de relevé, plus d'alerte.
- Un numéro de série générique (trop court, un seul caractère répété, « unknown », « 123456789 »…) n'est pas retenu :
  l'adresse MAC sert à sa place. Le geste est refusé quand une autre imprimante hors corbeille, de n'importe quel
  client, porte le même numéro de série ou la même adresse MAC : la règle la bloquerait aussi. Si GLPI refuse la mise
  à la corbeille, rien n'est changé.
- **Imprimantes exclues** (page Imprimantes collectées) : la liste, qui et quand, **Remonter à nouveau** (règle
  retirée, imprimante sortie de la corbeille). La restaurer depuis la corbeille de GLPI fait de même, même quand la
  restauration s'est faite hors du plugin (l'entretien la rattrape) ; la purger garde la règle. Une règle supprimée ou
  modifiée à la main est reposée ; les refus répétés sont élagués (Équipements refusés).
- Droits : Collecte SNMP / Déploiement Agent en modification, et le droit natif de mettre cette imprimante à la
  corbeille. Sans numéro de série ni adresse MAC, le geste est impossible (GLPI n'a rien pour la reconnaître) : le
  bouton le dit.

### Consommables : bacs et kits dans l'onglet Cartouches

- Ce que l'agent ne range pas (bac de récupération ou tambour que l'imprimante déclare « autre », développeur, kit
  de fusion…) est ajouté aux lignes natives de l'onglet Cartouches, avec la valeur que l'agent aurait écrite ; le
  prochain inventaire ne l'efface plus. Si l'agent se met à le remonter, sa valeur reprend la main. Ces lignes ne sont
  réécrites que quand la table des consommables de l'imprimante a changé.
- Sous le tableau : ce que le plugin a ajouté, et ce que veut dire « WARNING » (l'imprimante ne donne pas de niveau
  chiffré), avec ce qu'elle signale en même temps.
- Imprimantes collectées : rapport **Ce que remonte chaque modèle** (toner, tambour, bac de récupération, kits).

### Toners : des alertes plus justes

- Toner que l'imprimante ne chiffre pas (« WARNING », alertes « presque vide » ou « vide » de l'imprimante) : colonne
  Niveau **Presque vide (sans %)** (à surveiller) ou **Vide (sans %)** (critique), et il se commande comme les autres.
  Aucun pourcentage ni nombre de jours n'est inventé. Réglage **Toner sans pourcentage**. Une alerte « consommable »
  de l'imprimante n'est un toner que sur les codes du toner ou un libellé qui le dit : agrafes, kits, bacs ne
  deviennent jamais un toner noir à commander ; un développeur est rattaché par sa couleur.
- Pose d'un toner sans pourcentage : cartouche livrée dont l'imprimante ne dit plus le toner presque vide ni vide
  (inventaire ou relevé de la sonde fait après la livraison, récent) = posée, comme une hausse de niveau détectée ;
  jamais avant la livraison (réglage **Pose d'un toner sans pourcentage**).
- Couleur : le rendement par défaut n'est plus multiplié par trois pour un toner cyan, magenta ou jaune. Il prend
  **Rendement couleur par défaut** (0 par défaut : le rendement par défaut tel quel). Sans historique, les jours
  restants d'un toner couleur sont donc plus courts qu'avant : plus d'alertes couleur après la mise à jour.
- Rendement, dans l'ordre : mesuré sur le cycle en cours, puis cycle précédent du même toner sur le même compteur,
  puis moyenne du même modèle d'imprimante (**Rendement du modèle (cycles mini)**, 2), puis capacité de la cartouche,
  puis rendement par défaut. Un rendement mesuré sur le compteur total ne sert plus à un toner couleur.
- Relevés arrêtés depuis 7 jours (**Relevés arrêtés après (jours)**) : l'estimation continue au dernier rythme connu,
  devient approximative et le dit (horloge et bulle de la colonne « Estimation approximative » : « Rendement moyen du
  même modèle d'imprimante (3 cartouches mesurées) — relevés arrêtés depuis 40 j »).
- Estimation qui vieillit : un inventaire passé depuis le relevé, ce sont les pages imprimées depuis (compteur du
  dernier inventaire) qui comptent, pas les jours — une imprimante à l'arrêt pendant les vacances ne perd rien. Les
  jours ne comptent que sans inventaire depuis.
- Une pose détectée ou confirmée (« Marquer posée ») fait repartir le cycle de la cartouche, même sans hausse de
  niveau (puce figée), et lève le « Ne plus alerter » de ce toner (**Une pose remet le toner à zéro**) ; confirmée le
  jour d'une pose détectée, c'est la plus ancienne qui ouvre le cycle. La hausse qui marque une cartouche changée suit
  « Delta détection cartouche (%) » (20 % par défaut), pour l'estimation aussi.
- Niveau figé suspect ou relevés arrêtés : visible dans les alertes avec son marqueur, mais ni mail « toner bas » ni
  demande d'envoi proposée (**Estimation douteuse : ni mail ni proposition**) ; journal de la proposition : « Écartés
  (niveau figé ou relevés arrêtés) ».
- Mail « toner bas » : l'anti-doublon de 24 heures ne compte plus que les alertes vraiment parties ; un envoi
  entièrement manqué repart au passage horaire suivant, un envoi parti pour une partie des destinataires est noté
  parti (journalisé) et n'est pas renvoyé chaque heure à ceux qui l'ont reçu. Un recalcul demandé est servi par le
  calcul complet qui le suit ; la tâche horaire n'en relance plus un second.
- Balise nouvelle `##printgestion.levelpercent##` : « 45 % », ou « niveau non chiffré ». Elle remplace
  `##printgestion.level##%` dans tous les gabarits du plugin, toutes langues ; `##printgestion.toner##` ajoute « ,
  presque vide selon l'imprimante » quand c'est le cas.

### Commandes et livraisons : des envois fiables

- Cartouche posée alors que sa commande est encore « En attente » : la commande est gardée, et l'onglet Alertes
  montre **Cartouche posée avant l'envoi** (à la place de « Commande sans nouvelles ») : **Garder la commande**, ou
  l'annuler par le menu ⋯ Actions. Aucun mail. Réglage **Pose avant l'envoi** ; coupé, la commande est close comme
  posée. Une alerte qui ne peut pas s'écrire est journalisée, et la commande close comme avant, sans faire échouer la
  détection des poses.
- Fenêtre « Modifier l'expédition » : « Expédiée » ou « En transit » demande un transporteur et un numéro de suivi
  (seul « Autre » peut s'en passer) ; changer de numéro ou de transporteur remet le suivi à zéro ; passer d'« En
  attente » à parti envoie le mail « Suivi de colis » au commercial ; « Posée » lève le « Ne plus alerter » du toner.
  Les dates de livraison et de pose sont posées au passage dans le statut seulement, plus à chaque enregistrement.
- Envoi en cours sur un emplacement que l'imprimante ne remonte plus depuis 14 jours (**Emplacement disparu
  (jours)**) : rattaché à l'emplacement de même nature et de même couleur qui l'a remplacé, avec une note ; sinon clos
  « posée » s'il était parti. Une commande en attente ne bouge pas. L'absence doit être continue (notée au premier
  inventaire qui ne voit plus l'emplacement, effacée dès qu'il revient) : un inventaire incomplet ne rattache ni ne
  ferme rien.
- Transporteur qui annonce une livraison plus d'un jour avant le départ enregistré (**Livraison avant départ
  (jours)**, ancien numéro recopié) : rien n'est constaté, l'expédition est signalée (icône près du numéro de suivi :
  « GLS annonce une livraison le …, avant le départ enregistré le … : numéro de suivi d'un autre colis ? Rien n'a été
  constaté. »).
- Pages de suivi publiques d'UPS et de GLS : 150 colis au plus par passage (**Suivi public : colis par passage**), les
  jamais lus et les moins récemment lus d'abord ; un numéro inconnu est relu après 1, 2, 4 puis 7 jours. Un « retour
  à l'expéditeur » GLS l'emporte sur « livré » et signale l'expédition.
- Mails d'une commande : les choix planification et courtoisie sont gardés avec la commande ; après un « Renvoyer aux
  Achats » réussi, ils partent, une seule fois (**« Renvoyer aux Achats » complet**). La courtoisie part par la file
  des notifications de GLPI, plus pendant la page (**Courtoisie par la file de GLPI**). Un mail de courtoisie en échec
  est signalé à l'auteur de la commande, pas refait plus tard.
- « Ne plus alerter › Définitivement » n'est plus proposé (ni accepté) sur « Commande sans nouvelles », « Livraison en
  retard » et « Cartouche posée avant l'envoi » ; un ancien masquage définitif sur ces cartes est retiré, et un
  masquage est levé si le toner devient critique, s'il ne l'était pas déjà au masquage (**Masquage borné des
  commandes**). Une alerte masquée dont le problème est réglé, ou remplacé par un plus récent, perd son masquage
  (**Masquage levé quand c'est réglé**), à chaque passage horaire.
- Ces quinze réglages sont dans Configuration → Print Gestion, section Gestion toner & expéditions, carte nouvelle
  **Fiabilité des alertes et des envois** ; tous allumés, ou à leur valeur de correction, par défaut.

### Coût à la page : des factures justes

- Configuration → Print Gestion, section nouvelle **Coût à la page**, carte **Facturation à la page** (module Coût à
  la page allumé) : neuf réglages, tous allumés par défaut ou à leur valeur de correction.
- Compteurs de la période : un relevé sans compteur couleur sur une imprimante couleur est écarté (le relevé complet
  le plus proche sert) ; un compteur remis à zéro compte les pages de part et d'autre ; un ou deux relevés incohérents
  d'affilée sont écartés comme fautes de frappe, au-delà c'est une vraie chute (carte remplacée, même d'occasion) ; le
  dernier relevé de la période est jugé avec ceux du mois suivant (écarté s'ils le démentent, « dernier relevé à
  confirmer » si un saut tient en lui seul sans relevé après) ; une baisse de 100 pages ou de 2 % au plus est du
  bruit ; couleur supérieure au total : N&B à 0. Saut anormal : au-delà de 5 fois le rythme des 90 jours d'avant,
  mesuré depuis la dernière remise à zéro (une remise à zéro ancienne n'est pas signalée), et d'au moins 1 000 pages.
  Imprimante neuve, même après une coupure : départ à son premier relevé. Aucun relevé sur la période : 0 page, jamais
  d'estimation. Relevés lus et mesurés par paquets de 500 imprimantes.
- Chaque ligne en doute porte ce qu'il faut vérifier (« relevé sans couleur écarté », « compteur remis à zéro »,
  « saut anormal », « aucun relevé sur la période », « relevé client à vérifier »…) : colonnes **À vérifier** et
  **Dernier relevé** de l'écran Facturation, vignette orange « À vérifier » qui filtre ces lignes. Rien n'est jamais
  retiré d'une facture par un signalement. Une imprimante à vérifier reste dans la liste même sans page.
- Imprimante changée de client en cours de période : chaque client reçoit les pages de ses jours (historique de
  l'imprimante) ; un changement de tarif coupe aussi la période. Contrat choisi partie par partie, parmi les contrats
  que voit le client de ces jours-là (son entité, ou une entité parente pour un contrat récursif), avec une coupure au
  début et à la fin d'un contrat : une imprimante passée d'un contrat à l'autre, ou un contrat renouvelé en cours de
  mois, est facturée à chaque contrat et à son prix ; une période recalculée plus tard garde ses contrats. Parties
  voisines identiques réunies. Signalés : « contrat sans tarif » sur ces jours (jamais 0 € en silence), « contrat
  d'une autre entité » ; « changement de contrat » pour information. Chaque partie a sa ligne, au nom de
  l'imprimante ; ses dates sont dans la bulle de son signalement (« … : cette ligne couvre du … au … ») et dans la
  colonne « À vérifier » des exports.
- Prix du contrat (forfait mensuel) au prorata des jours où un contrat est en cours (« × 0,5 mois ») ; coupé, chaque
  mois entamé compte pour un mois, une seule fois même sur une période coupée. Chaque ligne est arrondie au centime une
  fois ; les totaux additionnent ces lignes.
- Tarifs datés : onglet Tarifs Print Gestion du contrat, champ **Applicable à partir du** (le 1er du mois par défaut)
  et colonne **Applicable** ; un tarif nouveau termine la veille celui du même type ; « Les deux » n'est arrêté que
  par un « Les deux » à venir, N&B ou couleur par un tarif à venir du même type ou « Les deux » ; en supprimer un
  rouvre ceux qu'il avait terminés, et eux seuls. Tarif propre d'une imprimante : **Applicable à partir du**, et
  **Historique du tarif** ; les mêmes montants que le tarif en vigueur ne changent rien (« Tarif inchangé »). Une
  période passée se recalcule aux tarifs de ses jours.
- Filtre **Client** de la Facturation : le client et ses sous-entités. Une imprimante à la corbeille, ou exclue par
  « Ne plus remonter », est facturée si elle a été relevée pendant la période (« imprimante à la corbeille »).
  L'onglet « Coût à la page » d'une imprimante montre exactement ses lignes de la Facturation.
- Exports Excel : colonnes « Dernier relevé » et « À vérifier » (en orange), coûts en formules, totaux des clients et
  total des clients en SOUS.TOTAL sur une seule plage (jamais une formule trop longue, même avec des milliers de
  clients), feuille Compteurs complétée ; texte gardé tel quel (zéros de tête, « = »). Vue par client : motif « À
  vérifier » limité à 20 imprimantes nommées (« … et N autres »). Lignes cochées : l'imprimante et sa partie de
  période (une imprimante déménagée n'emporte pas la ligne de l'autre client).
- Envois programmés en retard : chaque période manquée part, la plus ancienne d'abord, 12 au plus par passage, et
  chaque envoi range comme date suivante l'échéance d'après de la même série ; le mail liste chaque partie avec ses
  dates. Le jour de la série est gardé en base (colonne `anchor_day`, créée d'elle-même) : un envoi du 31 part le 28
  février puis de nouveau le 31 mars, d'un passage de la tâche à l'autre, même modifié entre-temps sans changer sa
  date. Créer, voir ou envoyer un envoi demande l'accès au
  client et à toutes ses sous-entités.
- Relevé manuel : **Date du relevé** (pas après aujourd'hui, pas avant le dernier relevé) ; sur une imprimante
  couleur, le compteur couleur est obligatoire avec le total, et son champ toujours proposé (toners couleur connus ou
  non, page du client comprise) ; un compteur couleur en baisse est signalé. Origine gardée (technicien ou client).
- Relevé demandé au client : un seul mail par contact, pour toutes ses imprimantes à relever, avec un seul lien ; la
  page lui demande une date commune et garde ouvertes, sur le même lien, les imprimantes laissées vides. **Jour du
  mois des demandes** (0 par défaut : dès que l'intervalle est écoulé ; 1 à 28 : à partir de ce jour). Un relevé reçu
  avec une anomalie part dans le mail « Relevés clients à suivre », une fois. Les gabarits « Relevé demandé au
  client » et « Relevé client sans réponse » prennent leur texte nouveau s'ils n'ont jamais été modifiés.

### Onglet Alertes

- Les natures sans alerte ne s'affichent plus dans le bandeau : il reste sur une ligne.
- Texte des cartes aligné, quelle que soit leur icône.

### Tenue sur un gros parc

Vérifiée sur un banc de 2 500 imprimantes, 300 clients, 300 sondes, 2 000 postes, 600 tâches de collecte et 50 000
situations historisées :

- onglet Alertes, tout le parc : les noms des entités sont lus en une fois (194 requêtes avant, pour 193 imprimantes
  en alerte) ;
- onglet « Erreurs et alertes » d'une imprimante (13 mois d'historique) : 3 requêtes ; purge quotidienne : 2 ;
- réinventaire d'une imprimante : 302 requêtes avec le plugin, 295 sans ; les lignes ajoutées par le plugin restent ;
- relevé d'état : état et lignes ouvertes de tout un morceau lus en une requête chacun, lignes inchangées confirmées
  en une requête, consommables réécrits seulement quand ils ont changé ; tickets automatiques et alertes des sondes en
  erreur : quelques requêtes pour tout le parc, aucune par objet ;
- export Excel de la Facturation, tout le parc : environ 7 secondes au lieu de 23 (largeurs de colonnes calculées
  pendant l'écriture, styles repris d'une ligne à l'autre).

Essais réels : vraie montée de GLPI Agent 1.20 → 1.21 par la sonde, sous Windows (Windows Sandbox, compte SYSTEM) et
sous Linux (Ubuntu 24.04), configuration de l'agent gardée ; fichiers d'installation et de retrait pilotés par leur
fenêtre ; relevé d'état en SNMP v2c, v3 (SHA, AES), en mode local et sur une imprimante éteinte ; GLPI 11 et 12.
Pannes provoquées sur ces deux PC — service GLPI Agent arrêté, agent introuvable, script de sonde cassé, GLPI coupé —
chacune signalée à GLPI, puis refermée une fois réparée ; « Ne plus remonter » éprouvé par de vrais inventaires réseau
refusés (numéro de série, adresse MAC, imprimante purgée), sur GLPI 11 et 12.

## 1.0.2 — 2026-11-23

La même pour GLPI 11 et GLPI 12 : étiquettes `printgestion-1.0.2_glpi11` et `printgestion-1.0.2_glpi12`. Aucune table
ni colonne nouvelle : un réglage (`probe_filter`, allumé par défaut) et une règle d'import de GLPI, posés par « Mettre
à jour ». Remplacer le dossier du plugin, puis « Mettre à jour » dans Configuration → Plugins, puis « Activer ».

### Sondes : n'importer que les imprimantes

- Ce qu'une sonde trouve en découverte réseau n'entre dans GLPI que si c'est une imprimante : un PC sans agent, un
  téléphone, une box, un switch ou un NAS croisé par une sonde n'est plus créé. Une règle d'import de GLPI, « Print
  Gestion — sondes : seulement les imprimantes », en tête des règles d'import et de liaison des équipements, avec
  l'action native « Refuser l'import » : chaque refus se voit dans Administration → Inventaire → Équipements refusés.
- Pas concernés : un agent installé autrement, l'inventaire du PC sonde lui-même (écrans compris), le relevé SNMP des
  équipements déjà dans GLPI. Rien n'est supprimé du parc : ce qu'une sonde a créé avant reste.
- Interrupteur « Sondes : n'importer que les imprimantes » dans Configuration → Print Gestion → Collecte. Coupé (ou
  module « Collecte SNMP / Déploiement Agent » coupé) : la règle est désactivée et le plugin n'entre plus du tout dans
  l'import des équipements. Sous l'interrupteur, l'état de la règle ; « Remettre la règle en état » si elle a été
  désactivée, modifiée, déplacée ou supprimée dans GLPI. Même constat dans la santé de la configuration. Une règle
  supprimée est reposée par la tâche automatique des raccordements.
- Refus répétés : une sonde qui balaie chaque jour le même réseau refuse chaque jour les mêmes équipements ; la tâche
  automatique ne garde que le dernier refus de chacun (purge native de GLPI, fichier d'inventaire compris). Les refus
  anciens partent par la purge native des équipements refusés (un mois par défaut).
- Raccordement : une adresse où la sonde a trouvé autre chose qu'une imprimante est classée « Répond, mais ce n'est
  pas une imprimante : non importé dans GLPI », d'après le journal de la tâche de découverte.

### Qui est une sonde

- Une sonde est un agent que Print Gestion utilise : cité par un raccordement, ou acteur d'une tâche de collecte créée
  par Print Gestion (« Print Gestion · … »). Les modules découverte et inventaire réseau ne suffisent plus : un agent
  installé autrement avec ces modules n'est plus marqué « Sonde imprimantes » et garde son inventaire complet. Un PC
  marqué à tort par une version précédente garde son type (à changer à la main) et retrouve ses logiciels au
  prochain inventaire.
- Une sonde posée sur un poste qui garde son propre statut est filtrée aussi ; ce poste, lui, n'est toujours pas
  modifié d'office.

### Configuration : réglages de la Collecte SNMP enregistrés

- Une balise en trop après la section Transport refermait le formulaire de Configuration → Print Gestion : tout ce
  qui suit (Collecte SNMP, relevé demandé au client, règles et correspondances SNMP) restait hors du formulaire.
  « Sauvegarder » ne l'envoyait pas, et remettait « Imprimante muette après » à 3 jours, coupait « Raccordement sans
  saisie » et « Relevé demandé au client » et remettait leurs délais par défaut. Ces réglages s'enregistrent de
  nouveau ; un enregistrement sans modification ne change plus rien.

### Écran des alertes : plus de « Premier calcul » sans fin

- Un parc où aucun toner n'est encore lisible (sondes pas encore posées, imprimantes sans niveau remonté) restait sur
  « Premier calcul des alertes en cours » : le calcul se terminait en une fraction de seconde, mais sans aucune ligne,
  et l'écran en redemandait un toutes les 15 secondes, sans fin (une ligne « Recalcul demandé lancé par l'écran »
  toutes les 15 s dans le journal printgestion) ; la tâche PrintgestionRebuildAlerts refaisait elle aussi un calcul
  complet à chacun de ses passages. La date du dernier calcul est maintenant gardée même sans aucun toner : l'écran
  affiche « Aucune alerte pour l'instant » et cette date, et plus rien n'est recalculé sans demande.
- Durée du dernier calcul complet et nombre de toners : en bulle sur « Alertes calculées le … ». Le détail de chaque
  passage reste dans le journal printgestion (« Recalcul complet des alertes : … s — … toner(s) ») et dans l'onglet
  Journaux des actions automatiques PrintgestionCheckAlerts et PrintgestionRebuildAlerts.

### Tenue sur un gros parc

Vérifiée sur un banc de 2 500 imprimantes, 300 clients, 300 sondes, 1,5 million de relevés de toner et 600 tâches de
collecte : toutes les tâches automatiques et tous les écrans du plugin.

- Catalogue de traductions livré (`locales/en_GB.mo`, vide : aucun texte ne change). Sans lui, GLPI recherchait la
  traduction de chaque texte du plugin, à chaque fois, dans son cache ; le calcul des alertes y passait la plus grande
  partie de son temps.
- Une requête au lieu d'une par client, par contrat, par sonde ou par tâche de collecte : fréquence des relevés
  (Imprimantes collectées), tarifs des contrats (Coût à la page), marquage des PC sondes (liste des Sondes, tâche des
  raccordements toutes les 10 minutes), état des tâches de collecte (onglet Déploiement Agent, santé de la
  configuration) et planification des relevés (tâche toutes les 15 minutes).
- Contrôle quotidien de l'entité des données (PrintgestionEntityScope) : une simple lecture d'abord ; les tables de
  relevés ne sont plus parcourues en écriture, donc verrouillées, quand rien n'a bougé.

## 1.0.1 — 2026-11-20

Licence (20/11/2026) : GNU GPL v3 ou ultérieure, la même pour tous les plugins ; texte complet dans `LICENSE`. Auteur affiché dans GLPI : REINERT Joris.

**Première version stable**, la même pour GLPI 11 et GLPI 12 : étiquettes `printgestion-1.0.1_glpi11` et
`printgestion-1.0.1_glpi12`. Elle succède à la 1.0.0_beta6 (GLPI 11) et à la 1.1.0_beta6 (GLPI 12). Aucun changement de
base : remplacer le dossier du plugin, puis « Mettre à jour » dans Configuration → Plugins, puis « Activer ».

### PC sonde

- Le PC d'une sonde est reconnu d'office : type d'ordinateur « Sonde imprimantes », créé au premier marquage et posé
  sans rien régler ; c'est lui que la liste des ordinateurs montre (colonne Type) et lui qui allège l'inventaire. Le
  statut choisi par l'administrateur devient facultatif et s'ajoute au type ; un PC qui porte déjà un statut choisi
  par quelqu'un n'est pas modifié d'office. Mention du raccordement en commentaire de l'ordinateur.
- Bandeau « PC sonde Print Gestion » en tête de la fiche de l'ordinateur.
- Inventaire d'un PC sonde allégé : à la réception (matériel, système et réseau gardés ; logiciels, licences,
  processus, variables, comptes et bases de données écartés), et dès l'installation de l'agent (propriété
  `NO_CATEGORY` du MSI sous Windows, option `no-category` sous Linux et macOS). Un ordinateur inventorié pour lui-même
  garde son inventaire complet.
- Installeurs : les fichiers `.bat` (installation, retrait, mise à jour) demandent eux-mêmes les droits
  d'administrateur (double-clic, puis « Oui ») ; sans droits, le second lancement le dit et s'arrête.

### Écrans

- Page « Installeur GLPI Agent » : une carte d'état (une ligne par sujet, détail dans une fenêtre) et une carte de
  réglages, côte à côte ; le statut des PC sondes dans sa propre carte, avec le nombre de PC sondes marqués.
- Onglet « Déploiement Agent » d'un client : blocs côte à côte, « Retirer l'agent d'un PC » en menu ; tableau des
  sondes en clair (un état par colonne, dernier contact sous le nom, TAG seulement s'il diffère de celui du client,
  « Reprendre » et « Raccorder » en boutons).
- Fiche d'un raccordement et fiche d'une sonde : un seul en-tête, une seule carte.
- Détails repliables (lignes d'état, sections de l'administrateur, cartes) : un clic n'importe où sur la barre les
  ouvre ou les ferme.

### Liaison avec le plugin Gestion

- Avec Gestion 1.8.7, son module « Bons de livraison » coupé dans ses réglages vaut Gestion absent : aucun BL ne fait
  passer une expédition en « livrée », la carte « Liaison avec le plugin Gestion » le dit.

## 1.1.0_beta6 — 2026-11-13

**Version de test.** Base : une table (`userprefs`, préférences personnelles) et deux réglages de plus dans la
configuration (`enable_prioalerts`, `enable_ordertoday`). Depuis la beta5 : après la copie des fichiers, cliquer « Mettre
à jour » dans Configuration → Plugins (le plugin est désactivé tant que ce n'est pas fait), puis « Activer ». Aucune
donnée existante n'est modifiée ; tout reste affiché comme avant tant que personne ne change un réglage.

### Deux niveaux pour ce qui s'affiche

- **L'administrateur** (Configuration → Print Gestion, carte « Écrans du module Toner ») allume ou coupe pour tout le
  monde l'onglet « Alertes » et le bouton « Commande du jour ». La proposition automatique des demandes d'envoi garde
  son interrupteur, juste en dessous.
- **Chaque utilisateur** (Mes préférences → onglet « Print Gestion ») choisit ensuite ce qu'il affiche pour lui-même,
  parmi ce qui est allumé et que ses droits lui montrent : l'onglet « Alertes » (et sa pastille), l'onglet « Demandes
  d'envoi » (et « Mettre en demande d'envoi… »), le bouton « Commande du jour ». Rien d'autre.
- Masquer n'est pas un droit : les alertes existent toujours pour les autres et les mails ne changent pas.

### Envois programmés

- **Actions → Modifier** : l'état (actif ou non), la cadence et la date du prochain envoi se changent pour plusieurs
  envois cochés, avec les mêmes contrôles que dans la fiche.
- Les actions « Ajouter un document » et « Supprimer un document » ne sont plus proposées : le fichier joint est géré
  par l'envoi lui-même.

### PC sonde : reconnu d'office, inventaire allégé

- **Type posé tout seul, rien à régler.** Le PC de chaque sonde reçoit le type d'ordinateur « Sonde imprimantes »
  (créé au besoin) et une mention en tête de ses commentaires : au raccordement, à l'affichage des sondes et par la
  tâche automatique des raccordements. Les PC sondes se repèrent et se filtrent dans la liste des ordinateurs par la
  colonne Type. Un PC qui porte déjà un statut choisi par quelqu'un n'est jamais modifié d'office (le bouton « Marquer
  ce PC comme sonde » reste pour lui).
- **Statut facultatif** : celui choisi sur la page « Installeur GLPI Agent » (carte « PC des sondes dans le parc »),
  s'il y en a un, est donné en plus, d'office lui aussi.
- **Bandeau sur la fiche de l'ordinateur** : « PC sonde Print Gestion », avec le lien vers la sonde.
- **Inventaire allégé à la réception.** Pour un PC du type « Sonde imprimantes », GLPI ne garde plus que le matériel, le système et le
  réseau (ce qui sert à le reconnaître et à s'y connecter) : logiciels, licences, processus, variables, comptes et
  bases de données sont écartés avant l'import, et ceux déjà enregistrés sont retirés au prochain inventaire. Un
  ordinateur inventorié pour lui-même, même s'il héberge une sonde, garde son type, son statut et son inventaire
  complet.

### Installeurs

- **La sonde ne collecte plus les logiciels.** Les fichiers d'installation des trois systèmes règlent l'agent pour
  qu'il n'inventorie ni logiciels, ni licences, ni processus, ni variables, ni comptes, ni bases de données
  (`NO_CATEGORY` sous Windows, `no-category` sous Linux et macOS) : rien d'inutile ne quitte le PC, et l'inventaire
  est plus court. Vaut pour les sondes installées à partir de cette version ; les sondes déjà posées gardent leur
  réglage, et c'est l'allègement à la réception (ci-dessus) qui joue pour elles.
- **Windows : un double-clic.** Les fichiers `.bat` (installation, retrait, mise à jour) demandent eux-mêmes les droits
  d'administrateur : Windows affiche sa demande d'autorisation, on répond « Oui ». Plus de clic droit « Exécuter en
  tant qu'administrateur ». Linux et macOS ne changent pas.

### Écrans de la collecte simplifiés

- **Page « Installeur GLPI Agent »** : une carte d'état (fichiers, compatibilité, prérequis : une ligne chacun, le
  détail dans une fenêtre) et une carte de réglages, côte à côte. La liste technique et les explications passent
  derrière le « i ».
- **Onglet « Déploiement Agent » d'un client** : blocs 1 et 2 côte à côte ; une seule phrase d'aide, celle du système
  choisi ; « Retirer l'agent d'un PC » devient un menu discret ; l'aide complète est ouverte à tous.
- **Fiche d'un raccordement** : un seul en-tête (titre, statut, étapes, rappel), une seule carte « Configuration et
  découverte », le geste attendu en premier.
- **Fiche d'une sonde** : en-tête sur deux lignes, une seule carte « Version et mise à jour », précisions en bulle.

## 1.1.0_beta5 — 2026-11-12

**Version de test.** Base : trois tables (`alerttransfers`, `billingschedules`, `readingrequests`), onze réglages de plus
dans la configuration et une colonne dans la vue des alertes (`transfer_info`) ; quatre gabarits de mail, quatre
notifications et deux tâches automatiques sont créés. Depuis la beta4 : après la copie des fichiers, cliquer « Mettre à
jour » dans Configuration → Plugins (le plugin est désactivé tant que ce n'est pas fait), puis « Activer ». Aucune donnée
existante n'est modifiée.

Le fil de cette version : ce qui se faisait à la main se fait tout seul, et il n'y a plus qu'un chemin pour commander.

### Commander

- **Un seul chemin de commande.** Tant que la proposition automatique des demandes d'envoi est coupée (c'est le réglage
  d'origine) et qu'aucune demande n'est en cours, l'onglet « Demandes d'envoi » et l'action « Mettre en demande
  d'envoi… » (liste et clic droit) ne sont plus montrés : on commande depuis les alertes. Activer la proposition
  automatique (Configuration → Print Gestion) les fait revenir.
- **Commande du jour.** Bouton « Commande du jour » en haut des Alertes toner, avec le nombre de cartouches prêtes :
  toutes les cartouches en alerte critique sans envoi ni demande en cours, sans verrou, non mises en veille, les plus
  urgentes d'abord (150 au plus par commande). Elles sont toutes cochées ; « Tout commander » ouvre la même préparation
  que « Commander » (lieux de livraison, contrôle du fichier Gesconso, références à saisir, mails), puis l'envoi. Un
  bouton ajoute les « À surveiller ».
- **Les nouveaux modèles d'imprimante reprennent les cartouches de leur famille.** Un modèle créé par l'inventaire
  (« HP Color LaserJet MFP E77830 ») reçoit les cartouches compatibles et les capacités des modèles de sa famille
  (E778) dès sa création, au lieu de rester « sans référence » jusqu'à un réglage à la main ; rattrapage chaque nuit pour
  les modèles créés avant. Seulement pour un modèle qui n'a encore aucune cartouche.

### Transférer une alerte

Clic droit sur une ligne des Alertes toner (ou Actions) → **Transférer** → à la planification, au technicien, ou aux
deux : un mail part au groupe choisi (client, imprimante, lieu, consommable, niveau, jours restants, cartouche, et le
message saisi). La ligne garde la trace (« Transférée : à la planification le 12/11 par … », colonne affichée dès qu'un
transfert existe). Rien d'autre ne change, la ligne reste commandable. Le groupe du **technicien** se choisit dans
Configuration → Print Gestion → Rôles & notifications, comme les trois autres rôles.

### Compteurs envoyés au commercial

**Coût à la page → Envois programmés** (un onglet du module : tableau natif de GLPI, bouton « + Ajouter » en haut
comme pour toute liste, fiche courte) : pour un client, tous les 1, 2, 3, 6 ou 12 mois, le fichier Excel
de ses compteurs part tout seul aux destinataires choisis. Le champ « Destinataires » fonctionne comme le demandeur
d'un ticket : on y choisit des utilisateurs de GLPI ou on y tape des adresses, autant qu'il en faut.

- Chaque envoi porte sur les mois entiers qui précèdent le mois de l'envoi : le 1er décembre tous les mois envoie
  novembre ; le 1er janvier tous les 3 mois envoie le quatrième trimestre.
- Les imprimantes du client liées à un contrat en cours sont toutes cochées ; on décoche celles qui ne doivent pas
  figurer. Une imprimante ajoutée plus tard entre d'elle-même dans le rapport.
- Le fichier est celui de l'écran Facturation (par imprimante, total du client), plus une feuille « Compteurs » : relevés
  de début et de fin de période, N&B et couleur, numéro de série.
- « Envoyer maintenant » envoie tout de suite la dernière période entière, sans changer la date prévue. Un envoi qui ne
  part pas (serveur de messagerie) garde sa date et repart le lendemain ; son motif est écrit dans la liste.
- Une adresse qui n'est pas celle d'un utilisateur GLPI ne reçoit le fichier joint que si GLPI l'autorise
  (Configuration → Notifications, « joindre les documents pour les anonymes ») : l'enregistrement le dit.

### Relevé demandé au client (imprimantes sans sonde)

Coupé par défaut ; Configuration → Print Gestion → Collecte, carte « Relevé demandé au client ».

- Pour une imprimante sous contrat que ni une sonde ni personne ne relève depuis N jours (30 par défaut), le contact de
  l'imprimante (lieu de livraison, utilisateur de la fiche, messagerie de l'entité) reçoit un mail avec un lien
  personnel. La page s'ouvre sans compte GLPI : compteur total, pages couleur, niveau de chaque consommable. Ce qu'il
  saisit vaut un relevé manuel : alertes, jours restants et facturation suivent.
- Sans relevé N jours après le mail (7 par défaut), les destinataires de la notification « Relevé client sans réponse »
  (rôle Commercial par défaut) reçoivent la liste des clients à appeler. Une imprimante dont aucun contact n'est connu
  y figure tout de suite.
- Un relevé saisi entre-temps par un technicien, ou une sonde posée, ferme la demande sans alerte.
- Les mails partent en journée, du lundi au vendredi, 100 au plus par jour. Le lien vaut pour une imprimante, une seule
  saisie, jusqu'à la demande suivante ; seule son empreinte est gardée en base.

### Raccordement sans saisie

Une sonde installée sans qu'aucune adresse d'imprimante soit saisie n'attend plus personne : GLPI déclare de lui-même le
réseau du PC de la sonde (254 adresses, communauté « public » si rien n'a été saisi), crée le raccordement et lance la
découverte. Si GLPI ne connaît pas encore l'adresse du PC au moment de l'installation, la tâche des raccordements le
fait dans les minutes qui suivent son premier inventaire (pendant deux jours). Jamais un réseau public, jamais une carte
virtuelle si une vraie carte existe, rien si la sonde a déjà un raccordement. Réglage « Raccordement sans saisie »
(Configuration → Print Gestion → Collecte), allumé par défaut ; les fenêtres d'installation disent ce que devient le
champ laissé vide.

### Onglet « Alertes »

En haut, un bandeau de filtres comme sur les Demandes d'envoi : « Toutes », « Livraison en retard », « Commande sans
nouvelles », « Cartouche toujours pas posée » (et « Mauvaise imprimante » quand il y en a), chacune avec son nombre ; un
clic ne garde que cette nature d'alerte.

Les cartes n'ont plus de cadre rouge épais : carte neutre, avec un liseré à gauche de la couleur de l'icône (rouge pour
une livraison en retard ou une mauvaise imprimante, orange pour une cartouche pas posée ou une commande sans
nouvelles). Avec plusieurs alertes, l'écran reste lisible et la gravité se distingue.

### Santé de la configuration

- Deux corrections en un clic : « Activer l'inventaire » et « Autoriser les fichiers xlsx » (réglages natifs de GLPI,
  proposés à qui a le droit de configuration).
- Deux lignes de suivi : envois programmés non partis, relevés demandés aux clients (demandes en attente, imprimantes
  sans contact, notification désactivée).

### Dépôt et liens

Le dépôt de référence est le Forgejo de JCD. Dans Configuration → Plugins, le lien de Print Gestion mène à sa
documentation dans le dépôt ; le README lie la documentation en relatif, les branches et les versions sur le Forgejo.

## 1.1.0_beta4 — 2026-11-10

**Version de test.** Base : une table (`cartridgecapacities`, capacité d'un consommable par modèle d'imprimante) et une
valeur de plus pour le type du journal des imports (`sageimports.type` : `compat`). Depuis la beta3 : après la copie des
fichiers, cliquer « Mettre à jour » dans Configuration → Plugins (le plugin est désactivé tant que ce n'est pas fait),
puis « Activer ». Aucune donnée existante n'est modifiée.

### Import des consommables compatibles d'un fournisseur

**Print Gestion → Référentiel Sage → Import du référentiel**, référentiel **« Consommables compatibles (fichier
fournisseur) »** : un tableau fabricant / modèle / nom du consommable / référence / capacité (le fichier « Groupe JCD
Périphériques Consommables », par exemple) crée les cartouches et les déclare compatibles avec les modèles
d'imprimante de GLPI.

- **Les modèles se rapprochent par famille** : la lettre et les trois premiers chiffres d'un code HP, les deux derniers
  chiffres étant la variante qui prend les mêmes consommables. « Color LaserJet Flow E778 » du fichier va donc aux
  modèles GLPI « Color LaserJet MFP E778 », « Color LaserJet MFP E77822 », « HP Color LaserJet MFP E77830 ». « Flow »,
  « MFP », « Enterprise » et la marque ne comptent pas. Toshiba garde le code entier (2010AC n'est pas 2015AC).
- **Un écran de contrôle avant l'import** :
  - pour chaque modèle du fichier, les modèles GLPI trouvés et leurs imprimantes, à corriger (« modifier ») ;
  - pour chaque référence, la cartouche à créer ou celle qui existe déjà, l'emplacement déduit du nom (« Cartouche de
    noir » → toner noir, « Tambour cyan » → tambour cyan, « Unité de récupération » → bac de récupération, « Kit de
    fusion » → four…), modifiable, et une case pour ne pas l'importer ;
  - les points à vérifier : emplacement qui deviendrait ambigu (deux cartouches pour le même toner d'un même modèle :
    la commande ne saurait pas laquelle prendre), capacité différente selon le modèle, nom qui cite une autre
    référence (ligne 79 du fichier JCD), lignes répétées ;
  - une suite de modèles recopiée par Excel (M880, M881… M890 avec une ligne chacun) est signalée ; cochée, toute la
    suite va au premier modèle.
- **L'import**, tout ou rien :
  - une cartouche par référence, créée dans l'entité active et visible dans ses sous-entités (nom du fichier ; tambour
    commun aux quatre couleurs nommé sans couleur ; nom Toshiba « Black Toner » suivi de sa référence) ;
  - une cartouche qui porte déjà la référence est reprise, jamais renommée ;
  - compatibilité avec les modèles retenus (onglet natif « Modèles d'imprimantes compatibles »), emplacement lié (onglet
    Print Gestion de la cartouche) : la commande de toner trouve la cartouche sans réglage à la main ;
  - rien n'est supprimé ; une référence sans modèle GLPI retenu est ignorée.

### Capacité des consommables

- La **capacité** du fichier (pages que fait une cartouche, un tambour, un bac…) est gardée pour chaque modèle
  d'imprimante, le fournisseur en donnant parfois une différente selon la machine (P1B92A : 50 000 pages sur l'E65160,
  150 000 sur l'E676).
- **Fiche de la cartouche → onglet Print Gestion → « Capacité de ce consommable »** : une ligne par modèle compatible
  (modèle, référence du consommable, capacité, origine, date), **modifiable** ; vide = pas de capacité. Une capacité
  corrigée à la main n'est jamais remplacée par un nouvel import (l'écran de contrôle le signale).
- **Alertes toner** : tant qu'aucun cycle complet n'a été mesuré sur l'imprimante, la fin de la cartouche est estimée
  avec sa capacité au lieu des 5 000 pages par défaut. Ordre : rendement mesuré, cycle précédent, rendement réglé sur
  l'imprimante, capacité du consommable, défaut.

### Imprimante saisie à la main, puis remontée par une sonde

- **Pas de doublon** : GLPI reprend la fiche qui porte le même numéro de série (règle native « Printer update (by
  serial) », majuscules et minuscules confondues, même dans une autre entité ou à la corbeille).
- **La saisie est gardée** : au premier passage de la sonde, GLPI remplaçait le nom, le lieu (donc le lieu de
  livraison), le modèle (donc les cartouches compatibles), le fabricant, le numéro d'inventaire et le contact par ceux
  de l'imprimante. Ils restent désormais tels que saisis, par des verrous natifs de GLPI (déverrouillables sur la
  fiche) ; la sonde complète le reste (réseau, compteurs, niveaux, firmware).
- **Mise en service** : le numéro de série est nettoyé des espaces autour, et une « nouvelle » imprimante dont le numéro
  existe déjà est refusée, avec le lien de la fiche existante (choisir « Imprimante existante »).
- **Contrôle de la remontée** : nouvelle liste des imprimantes saisies à la main sans numéro de série, que la sonde ne
  pourrait pas retrouver (seconde fiche à son passage).

### Divers

- Cartouche ou modèle d'imprimante supprimé définitivement : ses emplacements liés et ses capacités partent avec lui.
- Journal des imports : colonne « Liaisons » (compatibilités ajoutées).

## 1.1.0_beta3 — 2026-11-09

**Version de test.** Base : deux colonnes, `printerrates.contract_price` (prix du contrat d'une imprimante, € par mois)
et `billing_view.contract_price` (son montant sur la période, écran Facturation). Depuis la beta2 : après la copie des
fichiers, cliquer « Mettre à jour » dans Configuration → Plugins (le plugin est désactivé tant que ce n'est pas fait),
puis « Activer ». Aucune donnée existante n'est modifiée.

### Prix du contrat : le forfait Easy Print dans le coût à la page

Le coût à la page facture les impressions et les copies, en noir et en couleur (les scans ne sont jamais comptés). La
seule chose à facturer en plus est le **forfait Easy Print**, devenu rare : il est en général compris dans la vente ou
la location, sauf sur quelques contrats en cours. Il se saisit donc à part et reste **optionnel** : vide, rien ne change
nulle part.

- **Saisie** : fiche de l'imprimante → onglet *Coût à la page* → *Tarif propre à cette imprimante* → champ
  **« Prix du contrat (€/mois) »**, à côté des tarifs N&B et couleur. Montant positif, deux décimales au plus
  (« 45 », « 45,50 », « 1 234,50 € »). Vider le champ retire le forfait.
- **Prix mensuel, recalculé sur la période** : × 1 pour un mois (même le mois en cours), × 3 pour un trimestre ; en
  période libre, chaque mois entamé compte (du 15/01 au 14/02 : 2 mois).
- **Onglet de l'imprimante** : une ligne « Prix du contrat », par exemple « 15,00 €/mois × 3 mois = 45,00 € », seulement
  quand il y en a un. Le coût total la comprend et suit le changement de période.
- **Facturation** : le coût total comprend le forfait, le résumé du haut aussi. La colonne « Prix du contrat »
  n'apparaît que si la liste en contient au moins un. Une imprimante avec un forfait reste dans la liste même sans
  compteur ni page imprimée, puisque le forfait est dû ; le filtre « liée à un contrat » s'applique toujours.
- **Export Excel par imprimante** : une ligne en italique sous l'imprimante, « Prix du contrat : 15,00 €/mois × 3 mois »,
  montant dans la colonne *Coût total (€)*, comptée dans le total du client et dans le TOTAL DES CLIENTS. La ligne de
  l'imprimante garde le coût de ses pages seules. Aucune ligne quand le champ est vide.
- **Export Excel par client** : colonne « Prix du contrat (€) » avant le coût total, seulement si au moins un client en
  a un.
- Un tarif ou un prix du contrat enregistré est pris en compte tout de suite par la Facturation et l'export (plus
  d'attente des 10 minutes de cache).

### Facturation : exporter seulement les lignes cochées

- **Actions → Exporter en Excel** (et clic droit → *Exporter en Excel*) : le fichier des seules lignes cochées, dans
  la présentation du bouton « Exporter Excel » (même période, regroupement par client, prix du contrat, totaux en
  formules). En vue par client, les clients cochés. Le téléchargement part au retour sur la Facturation ; le fichier
  se termine par `_selection`. Même droit que le bouton (Facturation, création).
- Le menu **Actions** de la Facturation ne propose plus *Modifier*, *Supprimer définitivement* ni *Ajouter à la liste
  de transfert* : ces lignes sont calculées pour vous, les modifier ou les supprimer n'avait aucun effet durable (elles
  revenaient au calcul suivant).

## 1.1.0_beta2 — 2026-11-07

**Version de test.** Base : une colonne (`demandelines.is_reproposable`) et une table (`priority_mutes`, alertes
masquées). Depuis la beta1 : après la copie des fichiers, cliquer « Mettre à jour » dans Configuration → Plugins (le
plugin est désactivé tant que ce n'est pas fait), puis « Activer ». Base déjà passée en beta2 (même numéro, GLPI ne propose pas « Mettre à jour ») : relancer
l'installation en ligne de commande depuis le dossier de GLPI, qui pose la table des alertes masquées et les index
manquants sans toucher aux données : `php bin/console plugin:install printgestion --username=glpi --force`, puis
`php bin/console plugin:activate printgestion`.

### Lien du plugin (08/11/2026)

Dans Configuration → Plugins, le lien de Print Gestion mène à sa documentation en ligne au
lieu du site de l'entreprise. Aucune modification de base : remplacer les fichiers suffit.

### Simplifications pour remplacer FMAudit (08/11/2026)

Aucune modification de base : sur une instance déjà en beta2, remplacer les fichiers suffit (rien à relancer).

- **Les mêmes mails, quel que soit le chemin de commande.** L'envoi des demandes d'envoi aux Achats prévient
  maintenant aussi la planification et le client (mail de courtoisie), comme « Commander » depuis les alertes. Les
  deux cases sont cochées par défaut, partout.
- **« Valider et envoyer aux Achats… »** sur la fiche demande : la demande est validée et l'écran d'envoi s'ouvre,
  cette demande cochée ; un clic de plus et c'est parti.
- **Des noms qu'on comprend** : « Toner noir » au lieu de `tonerblack` dans Alertes toner, Expéditions, les demandes,
  l'onglet Alertes et les mails (mail de courtoisie au client compris) ; la colonne Cartouche d'Alertes toner montre
  la cartouche qui sera commandée, avec sa référence.
- **Relevé manuel allégé** : seulement les toners de l'imprimante (un seul pour une noir et blanc) et trois compteurs
  (total, noir et blanc, couleur) ; les autres compteurs sont repliés.
- **« Sans relevé » juste** : une imprimante suivie à la main n'y entre qu'après 35 jours sans relevé (un relevé par
  mois suffit), plus après le délai des sondes.
- **Facturation 10 fois plus rapide** sur un gros parc : 2 505 imprimantes calculées en 0,7 s au lieu de 7,8 s,
  résultats identiques ligne à ligne. Montants lisibles : « 1 332,54 € », tarifs « 0,008 € ». La liste des périodes
  ne déborde plus sur la liste des clients.
- **Fiche demande plus claire** : une ligne « Livraison (Sage) » (code client et intitulé de livraison, en rouge s'il
  en manque un), le détail replié ; les rappels « référentiel Sage non importé » ne s'affichent plus qu'à qui peut
  l'importer.
- **Alertes toner s'ouvre sur ce qui est à vous** : les critiques dont personne ne s'occupe encore (« À traiter »).
  Quatre compteurs courts en avant : « Critiques (tous) », « À traiter », « À surveiller », « Pris en charge » (géré
  par les Achats, l'expédition ou le transporteur ; colonne « Pris en charge » au lieu de « Verrou »). Les autres
  dans un volet à gauche du tableau, plié en icônes avec leur nombre, déplié avec leur libellé : « Verrouillés »
  (alerte coupée par « Ne plus alerter pendant… », statut « Verrouillé »), « Sans référence », « Niveaux figés
  suspects », « Sans relevé ». L'accueil compte les « Toners critiques à traiter ».
- **« Toutes »** en tête des compteurs des Demandes d'envoi et des Expéditions : tout revoir d'un clic.
- **Prise en charge en couleur** dans Alertes toner : envoi en cours en bleu, demande en cours en violet, garde après
  pose en turquoise, ticket récent en indigo.
- **« Commande sans nouvelles »** (onglet Alertes, toujours active) : une commande toujours « En attente » après le
  délai de rappel (7 jours par défaut), ni expédiée depuis notre stock ni livrée en direct par le grossiste. Jusqu'ici
  elle restait verrouillée sans que rien ne la signale. Les commandes pas encore transmises aux Achats n'y sont pas
  (elles ont leur carte).
- **Dire comment la commande part**, chacun son entrée (Expéditions et cartes d'alerte) : « Expédiée depuis notre
  stock… » ouvre la fenêtre de l'expédition déjà sur « Expédiée » (reste le transporteur et le numéro de suivi) ;
  « Livrée en direct par le grossiste » passe l'expédition « Expédiée », transporteur « Autre », sans suivi, constat
  dans les notes, en attendant la pose. Aussi en action de masse dans Expéditions. Depuis une carte d'alerte :
  « Remettre en demande d'envoi… » et « Annuler l'expédition… » (motif obligatoire), sans passer par Expéditions.
- La fenêtre « Modifier expédition » nomme le toner (« Toner noir ») au lieu de `tonerblack`.
- **Graphique des cartouches plus lisible** : plus de dates au-dessus des changements de cartouche (le survol les
  donne). Le jour où un envoi de cartouche a été déclenché, un repère ▼ sur la courbe du toner et, au survol,
  « Envoi de cartouche déclenché » à côté de son niveau ce jour-là : on vérifie d'un coup d'œil à quel pourcentage la
  commande est partie. Un changement de cartouche se lit « cartouche changée » au survol.
- GLPI 12 : trois pages (onglet Alertes, graphique des cartouches, tarif d'une imprimante) incluaient encore
  `inc/includes.php`, obsolète et signalé par GLPI 12 : inclusion retirée, comme partout ailleurs.
- **Mails qui suivent une commande, à la carte** : « Cartouche(s) à expédier » (planification) et « Courtoisie
  client » se coupent dans Configuration → Notifications (Activé : Non). Leur case est alors grisée, avec la raison,
  dans la fenêtre « Commander » et sur l'écran d'envoi des demandes, et l'envoi ne signale plus « mail non parti » à
  chaque commande.
- **« Saisir un relevé manuel »** : un seul bouton dans l'onglet Cartouches, et de nouveau dans l'onglet Compteurs de
  pages (une fois les deux onglets ouverts, le bouton des compteurs passait dans l'onglet Cartouches).
- **Grille des droits lisible** : les colonnes habituelles de GLPI (Lecture, Mettre à jour, Créer, Supprimer
  définitivement) au lieu de quatorze ; ce que chaque case ouvre est dit sur la ligne. Les droits déjà donnés ne
  changent pas.
- Petites corrections : « Supprimer » au lieu de « Delete » et badge « Oui » lisible dans les tarifs du contrat, fiche
  cartouche au vouvoiement et en noms lisibles, plus de « Alertes du  affichées » au premier calcul.
- **Documentation** : site avec guide utilisateur, guide administrateur et documentation développeur
  (dossier `docs/` du dépôt), captures sur des données fictives. Nouvelle page « Le circuit d'une
  commande » : qui fait quoi (vous, les Achats sans GLPI, GLPI), « Commander… » (part directement aux Achats) et
  « Mettre en demande d'envoi… » (demande à valider, pour regrouper), demande = proposition qui ne part jamais seule,
  notre stock ou livraison directe, commande sans nouvelles, pose ; comment retrouver le fichier Gesconso envoyé.
- Tests sans base des libellés et formats (`.github/ci/test_libelles.php`) ; commande sans nouvelles et livraison
  directe ajoutées à `.github/ci/test_alertes.php`.

### Retours en arrière

- **Colis revenu : réexpédier** (Expéditions, clic droit ou « Actions ») : une expédition partie (expédiée, en
  transit ou livrée) repasse « En attente », sans nouvelle commande ; la cartouche reste verrouillée. L'ancien numéro
  de suivi et le motif vont dans les notes ; numéro, suivi de colis et dates d'expédition et de livraison sont remis
  à zéro, à ressaisir au nouveau départ. Refusé si un BL signé est rattaché (le colis a été reçu).
- **Remettre en demande d'envoi** (Expéditions) : colis perdu, commande à refaire. L'expédition est annulée et sa
  cartouche ajoutée aussitôt à la demande d'envoi à valider du client et du site (créée s'il n'y en a pas) : même
  référence, même lieu de livraison, même quantité. Tout ou rien : si la cartouche ne peut pas être remise en demande
  (verrou anti-double-envoi), l'expédition n'est pas annulée. Marche aussi sur une expédition déjà annulée.
- **Rouvrir une expédition annulée** (Expéditions) : elle reprend son statut d'après ses dates (livrée, expédiée ou
  en attente), sa demande d'envoi la suit, et une commande non transmise réapparaît dans « Commandes non transmises ».
  Refusé si un autre envoi ou une demande d'envoi est en cours entre-temps pour ce toner.
- **Demande validée → à valider** (Demandes d'envoi : fiche, clic droit ou « Actions ») : une demande validée, pas
  encore exportée, repasse « Proposée » pour corriger quantité, prix, lieu ou contact, puis se revalide. Refusé s'il
  existe déjà une autre demande à valider pour ce client et ce site (une seule à la fois).
- **Rouvrir une demande annulée** (Demandes d'envoi) : elle repasse « Proposée » avec ses lignes jamais parties en
  expédition ; une cartouche verrouillée entre-temps reste annulée, et le message dit pourquoi.
- **Mettre en demande d'envoi** (Alertes, à côté de « Commander… ») : ajoute un toner à la demande à valider de son
  client et de son site, même s'il n'est pas encore critique. Les verrous anti-double-envoi s'appliquent.
- **« Reproposable tout de suite »** : case à chaque annulation (demande, ligne de demande, expédition, envoi en cours
  depuis les alertes). Cochée, la proposition automatique peut reproposer la cartouche sans attendre les 30 jours de
  blocage ; non cochée, le comportement d'avant.
- Chaque action a son bouton et son motif obligatoire, gardé dans les notes de l'expédition ou dans l'historique de
  la demande. Les Achats ne sont jamais prévenus d'une annulation : les fenêtres le rappellent.

### Performances sur un gros parc (ajout du 07/11, beta2 republiée)

Mesuré en CI sur un parc simulé de 2 500 imprimantes (10 000 toners, 1,2 million de relevés). Ce qui est calculé ne
change pas — mêmes alertes, mêmes jours restants, mêmes verrous, cartouches et demandes, vérifiés au chiffre près entre
l'ancien et le nouveau code ; seule la façon de lire la base change.

| Tâche | Avant | Après |
|---|---|---|
| Calcul des alertes, chaque heure | 56 930 requêtes, 28 s, 821 Mo | 346 requêtes, 8 s, 155 Mo |
| Proposition des demandes, chaque heure | 30 080 requêtes, 16,5 s, 757 Mo | 269 requêtes, 8,8 s, 140 Mo |
| Relevé de nuit, chaque nuit | 41 871 requêtes, 16,5 s | 1 874 requêtes, 6,9 s |
| Relevé de nuit, arrivée du parc (une fois : 10 000 cartouches natives créées par GLPI) | 469 505 requêtes | 419 496 requêtes |

Avant, le calcul des alertes demandait 821 Mo : avec la limite PHP courante de 512 Mo, il s'arrêtait en erreur à
2 500 imprimantes.

- **Calcul des alertes** (tâche horaire, proposition des demandes) : par paquets de 100 imprimantes, mémoire bornée ;
  relevés lus sur 160 jours (le calcul d'avant le graphique des cartouches, qui conserve 400 jours) et non sur toute la
  table ; références des cartouches résolues en lot (quelques requêtes au lieu de 4 à 5 par toner) ; un seul calcul par
  passage horaire pour les mails « toner bas » et la vue des alertes (il y en avait deux).
- **Vue des alertes, imprimantes collectées, sondes, facturation** : lignes insérées par paquets de 500, et non une
  requête par ligne.
- **Relevé de nuit** : dernier relevé de chaque toner et dernier compteur de chaque imprimante par jointure sur la date
  maximale ; la liste de toutes les dates relisait presque toute la table.
- **Changements de cartouche** (nuit) : les deux derniers relevés de chaque toner en une requête, et non une par toner ;
  cartouches natives initialisées avec références, cartouches actives et historique ouvert lus d'un coup.
- **Mails** : anti-doublon des alertes « toner bas » et des rappels de pose, noms des imprimantes et des clients lus en
  une requête chacun, et non par toner ou par envoi.
- **À l'écran** : niveaux SNMP lus seulement pour les imprimantes concernées (une action sur une imprimante ne relit
  plus tout le parc) ; références résolues en lot pour le clic droit des alertes toner, les contrôles d'une demande
  d'envoi et l'aperçu d'une commande ; commandes non transmises et leurs expéditions en deux requêtes.
- **Index** ajoutés : expéditions par statut et date d'expédition, lignes de demande par statut, alertes par type et
  état, par type et date, par expédition. Posés à l'installation, ou par `plugin:install --force` sur une base en beta2.
- Avertissements PHP 8.4 (paramètre implicitement nullable) des tâches automatiques corrigés.
- **Correctif GLPI 12** : le recalcul complet du tableau des alertes échouait à chaque passage (vidage `[1]` refusé
  par GLPI 12, erreur avalée par la tâche automatique) ; corrigé comme pour les vues des sondes et des imprimantes.
- Le banc de charge échoue aussi si la vue des alertes reste incomplète ou si GLPI journalise une erreur pendant les
  tâches (une erreur attrapée par le cron de GLPI laisse la tâche « réussir »).
- **CI** : banc de charge (`.github/ci/perf_seed.sql`, `.github/ci/perf.sh`) — les vraies tâches automatiques sur ce
  parc, requêtes comptées par MariaDB, durée, mémoire, puis toutes les pages parcourues avec ce parc ; plafond de
  requêtes par tâche. Test d'équivalence de la résolution en lot (`.github/ci/test_resolution.php`).

### Coût à la page : trimestres et export Excel par client (ajout du 07/11, beta2 republiée)

- **Trimestres** dans la liste « Période » de l'écran Facturation et de l'onglet « Coût à la page » de la fiche
  imprimante : « T1 2026 (janvier – mars) »… « T4 2026 (en cours) », les quatre derniers trimestres (en janvier, ceux
  de l'année d'avant restent proposés ; le trimestre en cours s'arrête à aujourd'hui). Les dates de chaque période
  viennent d'un seul endroit, côté serveur, pour les deux écrans ; un « mois en cours » mémorisé se recalcule bien le
  mois suivant (il gardait ses anciennes dates).
- **Export Excel par imprimante** : un seul tableau regroupé par client — nom du client et période de l'export
  (« Période du 01/07/2026 au 30/09/2026 (T3 2026) ») sur une ligne, ses imprimantes, son total ; une ligne vide entre
  deux clients ; « TOTAL DES CLIENTS » tout en bas à partir de deux clients. Totaux en formules (ils suivent une
  correction faite à la main). Remplace l'onglet par client.
- **Export Excel par client** : colonne « Période » à côté du client.
- Correctif : un **0** n'était pas écrit dans l'export (pages ou tarif couleur d'une imprimante noir et blanc : cellule
  vide).

### Relevé manuel dans les onglets Cartouches et Compteurs de pages (ajout du 07/11, beta2 republiée)

- La même barre dans les deux onglets, sans texte : « Saisir un relevé manuel » et, s'il y a des relevés,
  « Historique (N) », qui ouvre la liste des relevés (date, contenu, auteur, commentaire, en vigueur ou dépassé par
  la sonde) au lieu de les afficher sous l'onglet. Dans l'onglet Cartouches, la barre est sous le tableau des
  propriétés inventoriées ; la phrase « Aucun relevé manuel… » est retirée.

### Onglet « Alertes » : agir sur une alerte (ajout du 07/11, beta2 republiée)

- Bouton « ⋯ Actions » centré sur chaque carte (le même menu que le clic droit) ; plus de phrase d'aide au-dessus.

- **Clic droit sur une alerte** (ou bouton « ⋯ » de la carte) :
  - **Ne plus alerter ›** pendant 3, 7, 15 ou 30 jours, une autre durée, ou définitivement. L'alerte masquée sort de
    la pastille rouge ; elle reste listée en bas de l'onglet, sous « Alertes masquées », d'où elle se **réactive**.
    Une alerte datée revient d'elle-même à l'échéance. Masquer ne change rien à l'expédition.
  - **Marquer livrée** (colis bien arrivé : « Livrée (non posée) », constat dans les notes) et **Marquer posée**
    (cartouche en place : l'envoi est clos).
  - **Modifier l'expédition…**, et **Ouvrir ›** l'expédition, la même expédition dans le tableau Expéditions (toutes
    ses actions), la fiche imprimante, le suivi du colis chez le transporteur.
  - « Mauvaise imprimante » : **Réattribuer** et **Ignorer** aussi dans le menu.
- **Texte des alertes** : le vrai statut et la date au lieu de « partie depuis » — « expédiée le 16/10/2026, il y a
  22 jour(s) ouvré(s) », « en transit (expédiée le …) », « livrée le … (expédiée le …) ». L'alerte « cartouche
  toujours pas changée » s'intitule désormais « Cartouche toujours pas posée ».
- « En transit » ne fait pas disparaître « Livraison en retard » : le colis n'est toujours pas livré, le délai se compte
  depuis l'expédition. Seuls livrée, posée, annulée, colis revenu ou le masquage la retirent.
- Correctif : « Ignorer » et « Réattribuer » d'une alerte « Mauvaise imprimante » ramenaient sur l'écran Expéditions ;
  ils restent sur l'onglet Alertes.
- Base : table `glpi_plugin_printgestion_priority_mutes`, créée à l'installation, à « Mettre à jour », ou d'elle-même au
  premier usage sur une base déjà passée en beta2.

### Autres entrées du clic droit (ajout du 07/11, beta2 republiée)

- Expéditions : **Suivre le colis** (page de suivi GLS, UPS ou Chronopost, nouvel onglet), **Marquer livrée** et
  **Marquer posée** dans « Changer le statut › », sans passer par « Modifier expédition… ».
- Alertes toner : **Ouvrir la demande d'envoi en cours** quand le toner est déjà dans une demande ; « Commander… » et
  « Mettre en demande d'envoi… » ne s'affichent plus pour un toner déjà en demande ou en cours d'envoi (le serveur
  l'aurait refusé).
- Demandes d'envoi : **Exporter vers les Achats…** sur une demande validée.
- Facturation : **Coût page de l'imprimante** (onglet du tarif propre à l'imprimante).

### Clic droit en sous-menus

- Comme le menu de Windows : une entrée « › » ouvre son sous-menu au survol (à gauche près du bord droit de l'écran,
  au toucher sur écran tactile). Un sous-menu sans entrée possible pour la ligne n'apparaît pas.
  - Alertes : « Commander… » et « Mettre en demande d'envoi… », puis « Alerte › », « Envoi en cours › »,
    « Imprimante › ».
  - Expéditions : « Ouvrir l'expédition », « Modifier expédition… », « Associer des BL… », puis « Changer le statut › »
    (réexpédier, remettre en demande, rouvrir, annuler) et « Ouvrir › » (fiche imprimante, demande d'envoi, fichier
    Gesconso).
  - Demandes d'envoi : « Ouvrir la demande », « Valider », puis « Changer le statut › » (repasser à valider,
    rouvrir, annuler).

### CI

- Tests sans base des retours en arrière (`.github/ci/test_retours.php`) sur une base simulée qui applique les clés
  uniques anti-double-envoi du schéma et annule les transactions (`.github/ci/fakeglpi.php`, partagé avec
  `test_cancel.php`, qui charge désormais les vraies classes).
- Tests sans base de l'onglet Alertes (`.github/ci/test_alertes.php`) : masquage, échéance, réactivation, marquer
  livrée ou posée, liens de suivi, identifiants des cartes, textes de statut.

## 1.1.0_beta1 — 2026-11-07

**Version de test** : le plugin n'est pas encore en production. Tout ce qui suit est regroupé dans cette seule version,
avec un seul schéma de base, sans étape de mise à jour intermédiaire. Cela vaut aussi pour les versions 1.1.0 à 1.1.2
publiées pendant le développement, dont les releases sont retirées. Sur une base de développement déjà installée :
cliquer « Mettre à jour » dans Configuration → Plugins.

### Ajouts du 07/11/2026

- **Alertes réglées imprimante par imprimante, en % ou en jours.** Les deux façons d'alerter jouent ensemble :
  « Critique sous X % », « Critique sous X jours restants » (réglable, au lieu des 7 jours figés dans le code) et
  « À surveiller sous X jours restants ». Valeurs globales dans la configuration, valeurs propres à une imprimante
  dans l'onglet « Seuils d'alerte » de sa fiche, ou depuis le tableau des alertes (action « Seuils d'alerte de
  l'imprimante… », par lot). Un client qui imprime peu tient 6 mois avec 3 %, un gros volume 3 jours avec 10 % : chaque
  imprimante a ses seuils.
- **« Niveau figé suspect » juste.** Il ne se fonde plus sur un rendement fixe de 5000 pages : il compare les pages
  imprimées depuis que le niveau n'a plus bougé à 3 % du rendement **mesuré** de la cartouche. 1000 pages sans bouger :
  suspect ; 3 pages en un mois : non. Un compteur de départ inconnu (0) ou revenu en arrière ne rend plus jamais un
  niveau suspect. Il se force aussi à la main (Oui, Non ou Automatique, clic droit ou « Actions »), jusqu'au prochain
  changement de cartouche du toner.
- **Annuler l'envoi en cours** depuis le tableau des alertes (clic droit ou « Actions ») : motif obligatoire, gardé
  dans les notes de l'envoi ; la cartouche redevient commandable.
- **Annuler l'expédition** depuis le tableau des Expéditions (clic droit ou « Actions », plusieurs lignes à la fois) :
  la même annulation, motif obligatoire ; une expédition posée ou déjà annulée n'est pas touchée et le message le dit.
  Les Achats ne sont pas prévenus, la fenêtre le rappelle. Une commande non transmise aux Achats dont toutes les
  expéditions sont annulées n'apparaît plus dans « Commandes non transmises », ne se renvoie plus et ne déclenche plus
  la notification « commande non transmise » ; annulée en partie, elle y reste avec « dont N annulée(s) », car le renvoi
  reprend le fichier d'origine.
- **Clic droit** : seuils d'alerte de l'imprimante, niveau figé suspect, annulation de l'envoi en cours, et lien vers
  l'onglet « Seuils d'alerte » de la fiche imprimante.
- **Colonnes des tableaux** : elles restent affichées quand on trie, filtre ou change de page. Les tableaux du plugin
  imposaient leurs colonnes au premier affichage seulement : au rechargement, il ne restait que le nom et l'entité, et
  le sélecteur de colonnes était vide. Les colonnes par défaut sont désormais posées dans les préférences d'affichage
  natives de GLPI (vue globale, à l'installation ou à la mise à jour) et se règlent dans « Sélectionner les colonnes à
  afficher ». La facturation (vue imprimante ou client), les sondes et les imprimantes collectées (colonnes réservées
  aux administrateurs) gardent leurs colonnes par `forcetoview`, que GLPI conserve au rechargement.
- **Alertes toner** : « Recalculer maintenant » et la date du calcul passent dans la barre du haut ; la vignette
  « Imprimantes muettes ou illisibles » devient « Sans relevé » (explication dans son ⓘ).
- **CI** : tests du classement des alertes et du niveau figé suspect, et de l'annulation d'expédition (sans base) ; contrôle que chaque icône du
  plugin existe dans la police d'icônes livrée avec GLPI (l'entrée « Ouvrir les seuils d'alerte de l'imprimante »
  du clic droit s'affichait sans icône : ti-sliders, nom Font Awesome, remplacé par ti-adjustments-horizontal ; la
  pastille des toners du relevé manuel utilisait ti-droplet-filled, absente de GLPI 11.0.12 officiel : ti-droplet).

### Ajouts du 06/11/2026

- **Le lieu de l'imprimante devient le lieu de livraison, et décide de l'adresse Sage, du complément et de la
  courtoisie.** Un client Sage a plusieurs adresses de livraison, une par lieu ou sous-lieu : deux imprimantes au
  même 193 rue, l'une à l'étage 1 et l'autre à l'étage 3, ont deux contacts différents. Le plugin lit le lieu de
  livraison puis ses parents jusqu'à la racine, et le premier lieu qui porte l'information l'emporte :
  - **intitulé de livraison** (colonne C du fichier Gesconso) : champ natif « Code » du lieu ; aucun lieu n'en porte
    → commentaires de l'entité, comme avant ;
  - **complément de livraison** (colonne I, commande directe) : commentaire du lieu, **adresses mail retirées**, sur
    une ligne (les noms et téléphones restent) ;
  - **mail de courtoisie** : toutes les adresses trouvées dans le commentaire du lieu (il peut porter des contacts
    complets — noms, téléphones, plusieurs personnes : seules les adresses sont prises) ; aucune → utilisateur de la
    fiche imprimante → adresse de messagerie de l'entité (ou d'un parent jusqu'à celle qui porte le code client).
    Avant, seul l'utilisateur de la fiche imprimante recevait la courtoisie : une imprimante sans utilisateur n'en
    avait aucune, elle part désormais à la messagerie de l'entité si elle en a une.

  Seuls les lieux du client sont lus : un lieu rattaché à une entité au-dessus du client (racine, regroupement
  partagé) est sauté et signalé, pour ne jamais envoyer la cartouche ou la courtoisie d'un client chez un autre. Le
  rapport d'écarts de l'import des adresses Sage signale aussi les lieux dont le « Code » n'est pas une adresse de
  leur client.
- **Choix du sous-lieu à la commande.** Dans « Commander » (alertes toner) et sur les lignes d'une demande d'envoi,
  une liste native des lieux apparaît pour chaque imprimante dont le lieu a des sous-lieux (tous les niveaux) ; sans
  sous-lieu, pas de liste : livraison au lieu de l'imprimante. Le dernier sous-lieu choisi est proposé ; la première
  fois, le choix est obligatoire (une livraison au lieu parent, enregistrée avant la création des étages, n'est pas
  reprise d'office : elle ferait oublier l'étage). L'aperçu de la commande dit pour chaque imprimante où elle est
  livrée, avec quel intitulé Sage, et à quelles adresses part la courtoisie (et d'où elles viennent). Le lieu choisi
  est gardé sur chaque expédition, chaque ligne de demande et avec la commande.
- **Interrupteur « Alerte toujours pas changée »** (Configuration → Print Gestion, à côté de « Délai rappel ») :
  éteint, une cartouche expédiée ou livrée dont la pose n'est pas détectée ne donne plus ni alerte ni mail de rappel.
  Allumé par défaut, comme avant.
- **Onglet « Alertes »** dans le module toner, avec une pastille rouge du nombre d'alertes visible depuis tous ses
  écrans : commandes non transmises aux Achats, mauvaise imprimante, livraison en retard, cartouche toujours pas
  changée — chacune encadrée de rouge. Le bloc « Alertes prioritaires » quitte le haut de « Expéditions », et la carte
  « Commandes non transmises » celui de « Expéditions », « Demandes d'envoi » et « Export » : les écrans de travail
  ne sont plus surchargés.
- **Graphique des cartouches** : bouton dans l'en-tête « Cartouche - Informations inventoriées » de l'onglet
  « Cartouches » d'une imprimante. **Le même graphique que celui des compteurs de pages** de GLPI : mêmes menus
  (période : 30 derniers jours, dernier trimestre, dernière année, depuis toujours ; distribution : dynamique,
  journalière, hebdomadaire, mensuelle), même widget du tableau de bord (légende cliquable, aires, points, « voir les
  données », « enregistrer l'image »), avec les couleurs des toners, l'échelle 0-100 % et chaque changement de
  cartouche (remontée d'au moins « Delta détection cartouche » points) marqué de sa date et listé dessous. La tâche
  n'enregistre un relevé que quand un niveau change : chaque toner est prolongé à son dernier niveau, tous les toners
  ont une valeur à chaque date et aucune courbe ne s'arrête au dernier changement. Image enregistrée sur fond plein.
  Les relevés de niveaux sont désormais gardés **400 jours** (160 avant).
- **Vignettes cliquables** : « En alerte mais verrouillés », « Sans référence », « Niveaux figés suspects » (alertes
  toner), les cinq statuts des expéditions et « Imprimantes sous contrat » (liste native des imprimantes ayant un
  contrat) filtrent maintenant le tableau, avec les critères de la recherche native. Une vignette qui a une
  explication porte une **icône ⓘ visible** ; celle de « En alerte mais verrouillés » dit ce que verrouillé veut dire
  (envoi ou demande en cours, garde après pose, ticket récent : pas de double envoi).
- **Facturation** : « Exporter Excel » passe dans la barre du haut, à droite, à côté de « Rafraîchir ».
- **Tarif à la page propre à une imprimante** (onglet « Coût à la page » de la fiche imprimante), prioritaire sur
  celui du contrat type par type : un champ vide garde le tarif du contrat. Facturation, export Excel et onglet de
  l'imprimante passent par le même calcul, et l'onglet dit d'où vient chaque tarif.
- **Natif GLPI** : remontée des lieux parents par `getAncestorsOf()` / `getSonsOf()` et leur cache (au lieu d'une
  boucle maison, aussi retirée du regroupement des demandes par site), listes de lieux par `Location::dropdown()`,
  ECharts et widget du tableau de bord de GLPI pour le graphique.
- **CI** : tests de la règle du lieu de livraison (arbre simulé, sans base) joués à chaque push.

### Développement : 1.1.1 — 2026-11-02

**Après la mise à jour : cliquer « Mettre à jour » dans Configuration → Plugins.**

- **L'extension PHP zip devient facultative**, comme pour GLPI. Obligatoire, elle faisait désactiver le plugin
  par GLPI à chaque `bin/console` lancé avec un PHP en ligne de commande sans zip (production, 02/11/2026 :
  Print Gestion désactivé après un `cache:clear`). Sans zip, seuls les paquets de sonde, les consignes de mise
  à jour et la lecture des fichiers xlsx/ods s'arrêtent, avec un message ; le diagnostic de configuration le
  signale.
- CI GitHub : syntaxe sur PHP 8.3 à 8.5, installation réelle dans GLPI 12.0.1, chargement de chaque classe,
  parcours des pages et de leurs onglets.

- **Liste des contrats d'impression : plus de vue « carte ».** GLPI proposait le bouton carte (les contrats ont un
  lieu), mais cette carte lit des colonnes que la liste ne sélectionne pas : elle restait vide et chaque affichage
  écrivait des centaines d'avertissements `Undefined array key "ITEM_PluginPrintgestionContract_998"` dans
  `php-errors.log`. Le bouton n'est plus proposé, et un choix « carte » resté en session revient au tableau.

- **Suivi public GLS : un passage raté n'est plus pris pour une livraison.** La lecture de la page de suivi GLS
  France prenait le type d'événement `LIV` (passage du livreur) pour une remise : un colis non livré (statut `PBA`,
  « adresse à préciser ») puis revenu en agence passait « livrée » — définitivement, puisque Delivery ne revient jamais
  sur une livraison. Seul le statut fait foi désormais, et c'est l'état actuel qui compte (statut du colis ou de son
  dernier événement), jamais un événement passé. Les anomalies vues sur les pages publiques sont écrites dans le
  journal du plugin le jour même. **Après mise à jour** : chercher dans `files/_log/printgestion.log` les lignes
  « constaté par événement de livraison GLS » dont le détail « GLS (suivi public) : … » porte un code autre que `LIV`
  ou `LTV` (souvent sans « signé ») — expéditions passées « livrée » à tort depuis le 19/10/2026 — et les remettre
  « partie » à la main.

- **Harnais de tests retiré du dépôt.** Le dossier `tests/` (scripts Python, instance de test, faux plugin Gestion,
  faux serveur SMTP) ne servait qu'au développement : rien ne change pour le plugin installé. Les scripts restent
  consultables dans l'historique git ; les documentations le disent en tête.

- **Vérification en plus par les pages de suivi publiques d'UPS et de GLS France.** Pour chaque expédition UPS ou
  GLS partie et pas encore livrée, la tâche de suivi lit ce qu'affichent les pages de suivi des deux transporteurs,
  comme le ferait le destinataire. Une remise au destinataire fait passer l'expédition « livrée », source `ups` ou
  `gls`, datée de l'événement. L'API GLS, MBE et le BL signé ne changent pas : cette lecture passe après eux et ne
  regarde que ce qu'ils n'ont pas encore constaté. Pour UPS, c'est la première lecture du transporteur lui-même ;
  jusqu'ici seuls MBE (souvent en retard de plusieurs jours) et le BL signé constataient une livraison UPS.
  - Point relais GLS, dépôt en UPS Access Point pas encore retiré, retour à l'expéditeur : jamais « livrée », même
    règle que `DELIVEREDPS`.
  - Aucune clé à saisir : nouvelle carte « Vérification par les pages de suivi publiques (UPS, GLS) », avec un
    interrupteur (activé par défaut) et « Tester la connexion » ; nouvelle ligne dans la carte Santé.
  - Ces pages ne sont pas des API publiées : elles peuvent changer sans prévenir, et la page UPS a un filtre
    anti-robots qui peut refuser l'accès. Dans ce cas rien n'est conclu : le transporteur est mis de côté six heures
    et la carte Santé passe au rouge.
  - Bornes : un passage par heure au plus, expéditions des 30 derniers jours, 150 par passage, un appel à la fois.
  - Aucune colonne ajoutée : l'interrupteur et les mémos vivent dans la configuration du plugin.

### Développement : 1.1.0 — 2026-10-12

Première version pour GLPI 12 (12.0.x). La série 1.0.x reste celle de GLPI 11.

- **Compatible GLPI 12 uniquement.** GLPI 12 déclare le type des propriétés de ses classes (`$rightname`,
  `$dohistory`…) ; une classe du plugin qui les redéfinit doit porter le même type, ce que GLPI 11 refuse. Les deux
  séries ne sont donc pas interchangeables.
- API retirées par GLPI 12 remplacées : `QueryExpression` global, `$DB->truncate()`, `$DB->affectedRows()`,
  `Toolbox::getGuzzleClient()` (repris à l'identique dans `PluginPrintgestionHttp`, proxy de GLPI compris).
- **Boutons de la carte « Santé de la configuration » et test de connexion GLS / MBE** : ils attendaient la balise
  `<meta property="glpi:csrf_token">`, que GLPI 12 n'émet plus, et ne faisaient plus rien.
- **GLPI Inventory 1.7.0** (série GLPI 12) : mêmes tables, mêmes classes et mêmes constantes que la 1.6.12 — seuls
  les types de propriétés changent. Elle était alors plus récente que la version validée (1.6.10) : un avertissement
  s'affichait aux administrateurs, sans condition. Depuis la 1.0.4, la 1.7.0 est la version validée sur GLPI 12. Une
  version plus récente ne donne qu'une note bleue sur la page du raccordement et un point « jamais confirmé par le
  réel » dans la carte Santé, jusqu'au premier relevé réussi sous cette version.
- Schéma inchangé : la version de schéma reste 1.0.0, « Mettre à jour » ne touche à aucune table.
- **Plus de jeton CSRF.** GLPI 12 contrôle l'origine de la requête (en-têtes `Sec-Fetch-Site` / `Origin`) : les
  champs `_glpi_csrf_token`, les en-têtes `X-Glpi-Csrf-Token` et les appels à `Session::checkCSRF()` /
  `getNewCSRFToken()` sont retirés.
- Inclusion de `inc/includes.php` retirée (obsolète).
- Aucune migration de base.
- **L'installeur suit l'authentification des agents de GLPI.** Administration → Inventaire, « Authentification des
  agents » : le réglage est lu à chaque téléchargement depuis la fiche de l'entité, jamais recopié dans le plugin.
  Avant, l'installeur ne posait aucune authentification : avec un autre choix que « Aucun », GLPI refusait la sonde
  (401) à chaque contact.
  - **Aucun** : rien ne change, les installeurs sont les mêmes à l'octet près.
  - **Authentification basique** : l'identifiant et le mot de passe partent dans l'installeur — propriétés `USER` et
    `PASSWORD` du MSI sous Windows, options `user` et `password` de `conf.d/90-printgestion.cfg` (Linux) et de
    `local.cfg` (macOS).
  - **OAuth, identifiants du client** : identifiant et secret d'un client OAuth actif (autorisation « Client
    credentials », portée « inventory ») — `OAUTH_CLIENT_ID` / `OAUTH_CLIENT_SECRET`, `oauth-client-id` /
    `oauth-client-secret`. S'il y en a plusieurs, il se choisit page « Installeur GLPI Agent » (le plus ancien par
    défaut). GLPI Agent 1.13 au moins.

  Le téléchargement est bloqué, motif affiché, quand l'installeur ne saurait pas poser ce que GLPI exige : identifiant
  ou mot de passe vide, caractère intransmissible (espace, guillemet, apostrophe, %, barre oblique inverse, accent),
  aucun client OAuth utilisable. Un secret ne s'affiche jamais, ni à l'écran ni dans le journal de l'installation ; le
  journal MSI détaillé est réduit quand la commande en porte un, et le fichier de configuration est lisible de root
  seul sous Linux et macOS. Les notes des paquets disent alors qu'ils portent l'authentification : ils ne se
  conservent pas. Une sonde déjà installée garde ses réglages : après un changement, relancer l'installeur dessus.
  Vérifié contre GLPI : sans identifiant la requête d'un agent est refusée (401), avec ceux de l'installeur elle
  passe, en basique comme en OAuth (jeton obtenu sur `api.php/token`).
- **Authentification des agents jamais choisie** : GLPI 12 refuse alors tout agent (erreur 503). Le téléchargement
  des installeurs est bloqué tant qu'un mode n'est pas enregistré, et la page « Installeur GLPI Agent » le dit.
- **Configuration de l'inventaire : carte « Print Gestion : notifications des sondes ».** GLPI 12 range cet écran en
  cartes et ne laissait au plugin qu'une demi-colonne de « Nettoyage de l'agent », où tout le texte s'empilait. Les
  deux réglages ont leur propre carte, à la suite ; l'avertissement sur l'action « Nettoyer les agents » passe en
  pleine largeur sous le délai et l'action. Mêmes champs, enregistrés comme avant par le formulaire de GLPI.
- **Corrigé : pages « Sondes » et « Imprimantes collectées » en erreur.** La reconstruction de leurs listes vidait
  la table avec le critère `[1]`, que GLPI 12 refuse (`analyseCrit(): Argument #1 must be of type array`).

### Développement : non publié

- **Changer la version de GLPI Agent : le plugin vérifie d'abord qu'elle ne casse pas les installeurs.** Dans la page
  « Installeur », enregistrer une autre version que celle servie lance un contrôle sur GitHub, comparé à la dernière
  version validée (1.20 au départ) :
  - les quatre fichiers servis (MSI, installeur Linux, paquets macOS) existent sous le nom attendu, avec leur empreinte ;
  - la version est dans winget (mise à jour automatique Windows) ;
  - les fichiers sources dont dépendent les installeurs n'ont pas changé : propriétés du MSI, installeur Linux et
    service, paquet macOS, interface locale de l'agent (/now, /status), ToolBox, configuration, `glpi-agent --version`
    — la communication avec GLPI (client HTTP, protocole, service) et le relevé SNMP des imprimantes sont signalés
    « à surveiller » : ils se jugent sur le terrain.

  Compatible : la version est servie et le message le dit. Un point à vérifier : **rien n'est enregistré**, la nouvelle
  carte « Compatibilité de GLPI Agent avec les installeurs » liste les fichiers modifiés avec le lien vers la
  différence, et un bouton à part permet de « Servir quand même » (journalisé). Un fichier absent : refusé. Le même
  contrôle joue à la demande (bouton « Vérifier la compatibilité ») et chaque semaine pour la dernière version publiée ;
  la carte « Santé de la configuration » a une ligne « Versions de GLPI Agent ». Les scripts d'installation, eux, ne
  changent pas d'un octet. GLPI Agent 1.21 (8 octobre 2026), contrôlée : compatible — seule la version d'OpenSSL du
  paquet macOS change ; à surveiller : un correctif OAuth du client HTTP (non utilisé par les sondes), deux correctifs
  de robustesse du service, et un module SNMP des téléphones GrandStream.

- **Sondes suivies après leur mise à jour.** Le plugin retient la version de GLPI Agent de chaque sonde. Quand elle
  change, il attend un relevé réussi : venu, la version est confirmée et validée ; absent au-delà du délai (deux
  passages attendus, un jour au moins), la sonde est signalée — journal, ligne rouge de la carte de santé, section
  « Sur le terrain » de la carte de compatibilité — avec la version d'avant, la date du changement et le dernier
  relevé. Nouvelle table `glpi_plugin_printgestion_agentversions`, créée d'elle-même.

- **Corrigé : fausse alerte rouge après la mise à jour de GLPI Inventory.** Le 06/10/2026 (GLPI Inventory 1.6.12),
  Print Gestion a annoncé « 7 éléments sur 86 ont changé ou disparu » alors que tout était en place : la page qui a
  fait le contrôle avait démarré juste avant l'activation, GLPI Inventory y était actif en base mais ses classes pas
  encore chargées. Le contrôle attend désormais une page où GLPI l'a chargé (cinq pages au plus) avant de conclure.

- **Accueil : chacun range ses cartes.** Sur l'accueil de Print Gestion, les cartes « Modules » se déplacent par
  glisser-déposer, par la poignée en haut à droite de chaque carte ; l'ordre est propre à chaque utilisateur et
  enregistré dès le dépôt. « Ordre par défaut » remet l'ordre d'origine. Une carte que l'utilisateur ne voit pas
  (module coupé, droit absent) garde sa place ; un module ajouté plus tard se range après les autres. Glisser-déposer
  de GLPI (celui du tri des recherches enregistrées), nouvelle table `glpi_plugin_printgestion_hubprefs` créée
  d'elle-même, effacée à la désinstallation et, pour sa ligne, à la suppression de l'utilisateur.

- **« Créer Print » devient le module « Mise en service », avec son droit.** Mettre une imprimante sous contrat
  (contrat nouveau ou existant, imprimante nouvelle ou existante) a son entrée dans le menu, son interrupteur dans
  les réglages « Modules » et son droit GLPI, « Mise en service — Mettre une imprimante sous contrat », séparé de
  « Contrats », qui garde la consultation et « Éditer les tarifs ». Les profils qui pouvaient « Créer print »
  reçoivent le nouveau droit une fois, et le module est allumé comme l'était la gestion contractuelle. L'ancienne
  adresse `front/print.form.php` mène à la même page. **Droits natifs de GLPI respectés** : jusqu'ici, la page ne
  contrôlait que l'entité ; elle exige désormais le droit de créer un contrat ou une imprimante quand elle les crée,
  celui de modifier le contrat ou l'imprimante pour les relier (la condition des onglets natifs), puis la règle native
  du lien (entités compatibles, nombre maximal d'éléments du contrat) — rien n'est créé sinon. Un profil qui avait
  « Créer print » sans ces droits natifs ne peut donc plus créer de contrat ou d'imprimante par cette page : c'est
  voulu (en production, seul Super-Admin avait ce droit, avec tous les droits natifs). Deux contrats et imprimantes
  déjà liés : dit tel quel, rien n'est modifié.

- **Menu du clic droit toujours visible.** Près du bord droit ou du bas de la fenêtre, il s'ouvre à gauche ou
  au-dessus du pointeur, au lieu de sortir de l'écran.

- **Demandes d'envoi : information en bulle.** Le bandeau « tâche PrintgestionProposeDemandes désactivée » est
  remplacé par une icône d'information tout à droite de la barre d'onglets, le texte dans sa bulle au survol
  (bulle native de GLPI). `PluginPrintgestionMenu::showTabBar()` prend pour cela un 3e paramètre facultatif.

- **Expédition : retour au tableau après « Confirmer expédition ».** La fiche renvoyait sur elle-même, avec un
  formulaire vide. Elle ramène maintenant au tableau d'où l'on est venu (alertes ou expéditions, avec ses filtres et
  sa page), comme « Annuler » ; à défaut, à la liste des expéditions. Saisie refusée (transporteur, n° de suivi, BL) :
  le formulaire est rouvert, sans perdre ce tableau de retour. Le statut « Envoi en cours » de l'écran des alertes
  suit tout de suite (il attendait le recalcul par tâche et restait « En attente »). Une expédition qui n'est plus en
  attente n'affiche plus de formulaire vide : sa fiche donne son statut, son transporteur et son n° de suivi ; une
  confirmation en double dit le statut actuel au lieu de « seul un envoi en attente… ».

- **Plus de calcul long pendant une page.** Recalcul des alertes : « Recalculer maintenant », « Rafraîchir » et la
  première visite posent une demande, faite par la nouvelle tâche minute `PrintgestionRebuildAlerts` (enregistrée
  d'elle-même) ; l'écran affiche « Recalcul en cours » et se recharge seul quand il est fini (pas pendant une
  fenêtre ouverte), ou signale une tâche qui ne passe pas au-delà de 5 min. Un seul recalcul à la fois (verrou de
  base) ; la table est remplacée dans une transaction, l'écran garde les alertes précédentes pendant le calcul au
  lieu d'une table vide. L'écran des alertes lit l'état de collecte déjà calculé au lieu de refaire l'analyse de
  tout le parc. Journal d'inventaire réseau de GLPI Inventory : lu une fois par requête, et filtré par la base pour
  une fiche imprimante. Couverture des sondes (onglet Agent, page Sondes, onglet Déploiement de l'entité) : en cache
  10 min, vidé à chaque changement fait par le plugin, recherche des plages IP par dichotomie. Facturation : les
  lignes ne sont réécrites que si le calcul a changé (plus à chaque tri ou page), tarifs lus une fois par contrat ;
  l'export Excel reprend le calcul en cache. Relevé manuel : détection des changements de cartouche sur cette
  imprimante seulement. Installeur d'agent : empreinte gardée tant que le fichier ne change pas. Passage d'une
  expédition à « livrée » : seules les demandes concernées sont resynchronisées. Durées des traitements longs dans
  `files/_log/printgestion.log` (INFO, AVERTISSEMENT au-delà de 30 s).

- **Mise à jour de GLPI Inventory surveillée.** Après « Mettre à jour » (ou une installation) de GLPI Inventory,
  Print Gestion revérifie les tables et colonnes qu'il lui emprunte ; après « Activer », tout, classes et constantes
  comprises. Message sur la page suivante : rouge avec chaque élément disparu et ce qu'il éteint dans Print
  Gestion, sinon une confirmation ; le résultat va aussi au journal. Liste des emprunts complétée : états et
  travaux des tâches (sonde du dernier inventaire réseau), configuration (conservation des journaux), constantes
  d'état des journaux et des travaux.

- **Sonde installée par le fichier d'installation : « AGENT D'IMPRIMANTE » dans les commentaires de son
  ordinateur**, en tête, le texte existant conservé (l'ancienne mention « AGENT IMPRIMANTE » est remplacée).

- **Commande de toner : référence de cartouche saisie sur place, envoi partiel confirmé.** Dans la fenêtre
  « Commander » des alertes toner, un toner sans cartouche liée et compatible propose « Associer une réf cartouche » :
  référence, nom, fabricant, type. À l'envoi, la cartouche est créée dans l'entité active (récursive), déclarée
  compatible avec le modèle et liée à la propriété SNMP, puis commandée dans le même fichier Gesconso ; une cartouche
  qui porte déjà la référence est reprise, pas dupliquée, et une référence absente du référentiel articles Sage est
  refusée avant toute création. Pendant la saisie, l'aperçu Gesconso se recalcule : les lignes débloquées passent au
  vert. Une cartouche qui reste impossible à écrire dans le fichier ne bloque plus toute la commande : au clic, une
  confirmation la nomme, et sur accord les autres partent, elle n'est ni commandée ni enregistrée. Une ligne
  verrouillée refuse toujours la commande entière. Droits requis pour la saisie : cartouches (création ou
  modification) et configuration du plugin.

- **Fichier Gesconso téléchargeable.** Case « Télécharger le fichier Gesconso envoyé aux Achats » dans la fenêtre
  « Commander » : le fichier arrive au retour sur l'écran des alertes. Le message de fin de commande porte aussi le
  lien. Clic droit « Télécharger le fichier Gesconso » sur une expédition (et sur une alerte dont l'expédition est
  en cours), commande directe comme export de demandes. C'est toujours le fichier archivé à l'envoi, celui que les
  Achats ont reçu, jamais un fichier refait. Droits : Expéditions ou Validation, et toutes les expéditions de la
  commande dans le périmètre de l'utilisateur (le fichier porte les lignes de tous ses clients).

- **Tous les tableaux de données du plugin passent par le gabarit natif de GLPI.** Seize tableaux encore écrits à la
  main rejoignent `components/datatable.html.twig` : export Gesconso, lignes de demande, règles SNMP, liaisons de
  cartouches, tarifs de contrat, installeurs et détail du paquet MSI, choix de la sonde, étape 3 et résultats du
  raccordement, tâches de la carte de santé, aide de l'import Sage, lignes orphelines, récapitulatif d'expédition,
  onglet « Coût à la page », fenêtre « Associer des BL ». Mêmes textes, mêmes champs, mêmes formulaires : comparé
  écran par écran en production, le texte visible est identique. Écarts d'allure du gabarit : survol des lignes,
  largeurs de colonnes non réglables, dernière ligne sans trait. Les lignes qui ne s'ouvrent pas d'un clic gardent
  le curseur ordinaire. Restent hors gabarit la grille des correspondances SNMP (lignes ajoutées en JavaScript), un
  tableau de mise en page et les gabarits de mail.

- **Collecte : cadence juste et panne visible.** La date de début des relevés recule d'un demi-contact au lieu d'un
  contact entier : une cadence de deux jours ne donne plus un relevé par jour (le quotidien ne change pas). Une date
  future n'est plus effacée quand GLPI Inventory a purgé l'historique des relevés (cadence mensuelle). Nouvelle ligne
  obligatoire de la carte de santé, « Préparation des inventaires réseau » : rouge quand une tâche de collecte n'a
  plus de travail préparé, avec la date du dernier et le dernier passage du planificateur de GLPI Inventory — dans
  l'onglet d'une entité, seules ses tâches comptent. La carte signale les tâches automatiques du plugin absentes de
  GLPI et les recrée par un bouton « Enregistrer les tâches manquantes » (la tâche de suivi des raccordements
  manquait en production).

- **Corrigé : les notifications natives des circuits mail n'étaient jamais créées.** Sur un plugin mis à jour par
  copie des fichiers, la création « à la première utilisation » sautait sans rien dire — `hook.php`, qui porte les
  gabarits, n'est pas chargé en navigation ordinaire — tout en écrivant « créées » dans le journal. Il est chargé par
  la fonction native `Plugin::includeHook()`, et le journal dit le nombre réel. En production, les sept
  notifications et le gabarit « Suivi de colis » sont créés depuis le 02/10.

- **Corrigé : étape 4 du raccordement, « Ramener ici » jamais affiché.** Pour une imprimante arrivée dans une autre
  entité, le bouton ne s'affichait pas et chaque ligne écrivait un avertissement PHP (droit de modification non
  transmis).

- **Carte de santé : un cron déclaré n'est plus un cron prouvé, et GLPI Inventory est surveillé.** Le 20/09, le
  bouton « Déclarer le cron système » a écrit `GLPI_SYSTEM_CRON` alors qu'aucun cron ne tournait sur le serveur ;
  la carte comptait cette déclaration comme une preuve et restait au vert, pendant que les tâches en mode CLI — celles
  du plugin et le planificateur de GLPI Inventory, que GLPI Inventory crée toujours en CLI — ne tournaient plus :
  plus aucun job préparé pour les sondes, onze jours sans inventaire réseau. Désormais seule la tâche témoin prouve
  le cron ; une déclaration sans passage du témoin est rouge, avec le nombre de tâches CLI de GLPI à l'arrêt, et le
  bouton de déclaration n'est proposé qu'une fois le cron prouvé. Les boutons « Passer en mode CLI », « Activer » et
  « Débloquer » couvrent aussi les tâches de GLPI Inventory (planificateur, réveil des agents, nettoyages), qui
  apparaissent dans le tableau des tâches ; les autres tâches de GLPI restent hors de la carte. Passer en CLI et déclarer
  le cron ne sont proposés, et acceptés par le serveur, qu'une fois le cron prouvé : en CLI sans cron, les tâches —
  le planificateur de GLPI Inventory compris — s'arrêteraient.

- **Les mails du plugin sont des notifications natives de GLPI.** Alerte toner, commande aux Achats, cartouches à
  expédier (simple et groupé), courtoisie client, suivi de colis, rappel d'installation : sept notifications
  (Configuration → Notifications), créées à la mise à jour — ou à la première utilisation si le plugin a été mis à
  jour par copie des fichiers — dans l'état qu'avait chaque circuit (gabarit choisi = active), avec les gabarits existants — jamais réécrits — et les destinataires d'avant : les rôles du plugin y sont
  proposés comme destinataires « Rôle Planification / Achats / Commercial (Print Gestion) », l'auteur de la
  commande en copie, l'usager de l'imprimante pour la courtoisie ; l'administrateur peut y ajouter profils et
  groupes. Ce qui ne change pas : envoi immédiat et résultat connu (la file d'attente est relue ; un message non
  remis est retiré de la file, la commande reste « non transmise » avec « Renvoyer aux Achats », les alertes
  repartent au passage suivant), fichier Gesconso obligatoire (document archivé de la commande, attaché par la
  notification), un seul mail par passage pour les digests, sujets identiques. Ce qui change : un mail par
  destinataire (plus de copie carbone visible), le pied de page natif de GLPI, un nouveau gabarit « Suivi de
  colis » (il reprend le texte personnalisé d'« Information client toner », qui servait aux deux), et la carte
  « Rôles & notifications » montre l'état de chaque notification (active, gabarit, destinataires) à la place des
  listes de gabarits et du bouton « Qui est notifié ? ». Les notifications de GLPI doivent être activées (elles
  l'étaient déjà pour les demandes, les sondes et les commandes en attente). Retirés : `Config::sendMail()`,
  `Expedition::sendRawMail()`.

- **Audit « natif d'abord » : moins de code au plugin, rien de changé à l'écran.** Neuf listes en lecture seule que
  le plugin dessinait à la main en HTML passent par le gabarit natif de GLPI (`components/datatable.html.twig`, le
  même que les listes du module) : imprimantes collectées par une sonde (onglet de la sonde), analyses de
  l'administrateur (valeurs de consommables et compteurs par modèle, anomalies de compteurs, numéros de série en
  double), journal d'un raccordement, récapitulatif « À appliquer » de l'étape 5, historique des imports Sage,
  commandes non transmises aux Achats. Même contenu, mêmes liens ; les lignes d'imprimante d'une sonde et des
  anomalies de compteurs s'ouvrent d'un clic, les autres restent inertes comme avant. Restent dessinés à la main les tableaux qui portent un champ de saisie ou un bouton par
  ligne (résultats et étape 3 du raccordement, tarifs, correspondances, lignes de demande…) et l'aide de l'import
  Sage. Cinq tableaux encore stylés à la façon de GLPI 9 (`tab_cadre_fixehov`) prennent les classes de GLPI 11
  (correspondances SNMP, tarifs de contrat, coûts par imprimante, expédition). Deux méthodes que rien n'appelait
  sont retirées (`Billing::isColorPrinter()`, `Cartridgehistory::getHistoryForPrinter()`). Vérifié : aucune
  classe, page, point d'entrée ou fichier statique orphelin ; aucun fichier de GLPI modifié (tout le code du cœur
  comparé à l'archive 11.0.8). **Gardés volontairement**, après lecture du circuit natif (`NotificationTarget`,
  `NotificationEvent`, `QueuedNotification`, `NotificationEventMailing`) : les sept envois par
  `Config::sendMail()` (alerte toner, commande aux Achats, envoi de cartouches, courtoisie, suivi de colis, rappel).
  Le circuit natif met le mail en file et l'envoie plus tard par la tâche `queuednotification`, sans dire à
  l'appelant s'il est parti ; il ne joint que des documents GLPI liés à l'objet, et envoie quand même si le fichier
  manque ; ses destinataires se choisissent dans Configuration → Notifications, pas par rôle ni par contact client.
  Le plugin, lui, doit savoir tout de suite si la commande est partie (« Commandes non transmises », renvoi,
  `mail_sent`), refuser un mail sans son fichier Gesconso, écrire aux contacts du client et regrouper par passage :
  le remplacer changerait le fonctionnement, pas seulement le code.

- **« Tous les jours » donnait un relevé tous les deux jours.** La tâche d'inventaire réseau devenait due au
  dernier relevé + 24 h, soit quelques minutes après le passage de la sonde (le relevé s'était fait pendant) ;
  la sonde, qui ne vient chercher ses tâches qu'à son rythme (contact de GLPI, 24 h par défaut), repartait sans
  rien et ne revenait que le lendemain. La tâche est maintenant due avant le passage de la sonde (cadence −
  un demi-intervalle de contact, corrigé le 02/10 : l'avance d'un contact entier faisait partir trop tôt les
  cadences de deux jours et plus) : un relevé à chaque passage pour une cadence quotidienne.

- **Relevé manuel : une imprimante sans sonde se suit à la main.** Certains clients refusent l'agent ; ils
  envoient ou dictent leurs niveaux et leurs compteurs. Un bouton « Saisir un relevé manuel » ouvre une fenêtre —
  niveaux par emplacement, rangés par famille et par couleur (toners, tambours, autres ; les toners standard et
  ceux que l'imprimante connaît, vide = inchangé), les douze compteurs du journal natif avec les noms de GLPI
  (pages, noir & blanc, couleur, recto/verso, impressions, photocopies, scans, fax — dernière valeur en filigrane),
  commentaire ; le relevé est daté de maintenant, comme un passage de sonde — dans les **onglets natifs « Cartouches » et
  « Compteurs de pages »** de l'imprimante (hook officiel autour des onglets, rien dans le code de GLPI), dans la
  carte « Sonde responsable » de la fiche, et par le clic droit des alertes toner et des imprimantes collectées. Le
  relevé est écrit là où l'inventaire l'aurait écrit, par les classes natives (cartouches d'inventaire, journal
  des compteurs, compteur de la fiche, historique de GLPI compris) : alertes, jours restants, cartouche changée,
  commande, expédition, coût à la page — tout suit sans distinction, et les alertes de l'imprimante sont
  recalculées sur-le-champ. Le plugin garde la trace de chaque relevé (qui, quand, quoi, commentaire), la montre
  sous le bouton et dans une carte « Informations d'inventaire manuel » sous la fiche (imprimante sans inventaire
  réseau, ou déjà relevée à la main), et compte un relevé manuel récent comme un inventaire dans « Imprimantes
  collectées » (colonne « Relevé manuel ») ; passé le délai « imprimante muette », elle redevient muette. **La
  sonde a raison** : un inventaire réseau reçu après un relevé manuel rend ce relevé caduc — valeurs de la sonde
  gardées, relevé du plugin retiré, trace marquée « dépassé par la sonde ». Droit : Alertes toner en
  modification, imprimante du périmètre ; compteur plus bas que le précédent signalé, pas refusé.

- **Réglages lisibles par un débutant.** Configuration → Print Gestion s'ouvre sur un sommaire et se lit en six
  sections dans l'ordre du menu — Modules, Gestion contractuelle, Gestion toner & expéditions, Transport, Collecte
  SNMP / Déploiement Agent, Maintenance —, chacune avec une phrase qui dit à quoi elle sert ; le seuil
  « imprimante muette après » quitte les seuils d'alerte pour la section Collecte, qui renvoie vers les réglages
  des sondes (version des agents, mise à jour automatique, statut des PC) sur la page « Installeur GLPI Agent »,
  dont la carte s'appelle désormais « Réglages des sondes ». Les textes qui disaient encore « mise à jour manuelle »
  pour macOS (fiche Agent, notice, panneau « i », compte rendu d'installation, documentation) disent maintenant ce
  qui est : le service launchd posé par le fichier d'installation, sans consigne à part.

- **Onglets « Sondes » et « Imprimantes collectées » : deux listes natives, à la place de « Sondes » et
  « Contrôle de la remontée » qui listaient chacun les mêmes agents dans un tableau fait à la main.** **Sondes** :
  la liste native des Agents de GLPI avec les colonnes du plugin (sonde, sans contact, conformité de version,
  imprimantes collectées, mise à jour automatique déclarée, dernier inventaire réseau réussi), tuiles « sans
  contact » et « à mettre à jour ». **Imprimantes collectées** : la liste native des Imprimantes avec l'état de la
  collecte, les dates d'inventaire et de découverte, la sonde ; tuiles par état, ligne des prérequis, analyses de
  réglage de l'administrateur. Recherche, tri, filtres par entité, par sonde et par état, choix des colonnes,
  export : tout est natif. Ces colonnes existent aussi dans Administration → Agents et Parc → Imprimantes (groupe
  « Print Gestion ») : c'est là que se font les actions massives sur ces objets, avec leurs droits natifs (aucune
  sur un type dérivé, qui écrirait l'historique sous un autre nom). Derrière : deux vues matérialisées
  (`collectviews`, `agentviews`) recalculées toutes les heures avec les alertes, à l'ouverture d'un onglet si elles
  datent de plus de quinze minutes, et par « Recalculer maintenant » ; créées d'elles-mêmes sur une installation
  existante. L'ancien lien `collect.php?state=` devient le filtre natif.

- **Onglet « Déploiement Agent » de l'entité : un seul tableau de sondes.** Le bloc 3 montrait « Raccordements
  en cours » puis « Sondes rattachées » — deux tableaux pour les mêmes machines. Il montre maintenant une ligne
  par sonde du client : dernier contact, état, version et TAG (administrateur), son dernier raccordement (numéro,
  statut, résultats, « Reprendre » s'il est en cours), imprimantes collectées ; clic droit sur une ligne pour
  ouvrir la sonde, reprendre son raccordement ou voir son historique. Les raccordements terminés ne sont plus
  repliés dans l'onglet : un lien « Historique des raccordements de ce client » ouvre la liste, filtrée. La
  fréquence des relevés, jusque-là repliée au fond du bloc 2, devient le bloc « 4. » — l'ordre d'un vrai
  déploiement.

- **Page « Raccordements » : la liste native de GLPI.** À la place d'une table faite à la main (300 lignes, ni
  filtre ni tri) : recherche, tri, filtres par client, par sonde et par statut, choix des colonnes, export,
  actions massives. Deux colonnes calculées, « Adresses » et « Résultats » (les mêmes pastilles qu'avant), le
  numéro ouvre l'assistant, et le clic droit ouvre le raccordement ou sa sonde.

- **Le clic droit revient sur les tableaux natifs — alertes toner, demandes d'envoi, expéditions, facturation.**
  Il avait disparu des alertes avec le passage au moteur de recherche de GLPI. Un seul menu, léger, posé
  par-dessus le tableau sans toucher à GLPI (`inc/contextmenu.class.php`) : les entrées « natives » cochent la
  ligne et ouvrent la fenêtre « Actions » de GLPI avec l'action déjà choisie — Commander…, Ne plus alerter
  pendant…, Réactiver les alertes, Valider, Annuler… —, les autres ouvrent une fiche (imprimante, stock de la
  cartouche, expédition en cours, demande d'envoi liée) ou l'une des fenêtres du plugin (Modifier expédition,
  Associer des BL). Chacun ne voit que ce qu'il a le droit de faire, et seulement ce qui a un sens pour la ligne
  (Réactiver sur une alerte suspendue, Annuler sur une demande encore ouverte). Le contexte des lignes affichées
  est lu en une requête (`ajax/rowcontext.php`), dans le périmètre de l'utilisateur : l'écran des expéditions
  n'embarque plus toutes les expéditions dans la page. Nouvelle action de masse « Annuler… » des demandes
  d'envoi, motif obligatoire, mêmes contrôles que la fiche.

- **macOS a enfin sa mise à jour automatique, comme Windows et Linux.** La première page de la fenêtre porte la
  case « Mettre à jour l'agent automatiquement (1er du mois à 3 h) », ou la phrase « posée sur ce Mac, réglage du
  serveur GLPI » quand l'administrateur a tranché — les mêmes mots que sous Windows. Derrière : un service
  `launchd` mensuel qui refuse d'agir pendant une tâche de l'agent, lit la release officielle, ne retient que le
  paquet de la puce du Mac, vérifie son empreinte SHA-256 publiée, et n'installe que si la version diffère. Le
  retrait l'enlève, service et script — sans quoi il aurait continué à mettre à jour un agent désinstallé.

- **Fenêtre macOS inerte : ni les boutons ni la croix ne répondaient.** Deux pièges du pont JavaScript de macOS,
  vérifiés sur un Mac : la constante « tous les événements » arrive arrondie à 2^63 et, repassée à Cocoa, ne garde
  qu'un bit — la boucle n'obtenait plus jamais un événement ; et dans le rappel d'un clic, le numéro du bouton
  arrive en chaîne, donc « 1 » n'était jamais égal à 1. Le masque est maintenant un nombre posé en clair, et le
  numéro est relu comme un nombre. Vérifié en pilotant la fenêtre par l'accessibilité du Mac : trois pages,
  saisie, menus, case, installation, étapes, fin, Entrée et Échap. Le harnais refuse désormais un fichier qui
  reprendrait l'un des deux pièges.

- **macOS : le suivi de la découverte attendait dix minutes une imprimante déjà dans GLPI, et le retrait disait
  « sonde introuvable ».** Le serveur retrouve la sonde par le nom exact de l'ordinateur dans GLPI, celui que l'agent
  déclare. Windows envoie COMPUTERNAME, qui est ce nom. Le script macOS envoyait « Mac.local » (`hostname`), alors
  que l'agent, sur macOS, déclare le « nom de l'ordinateur » des Réglages Système (module `MacOS/Hostname`,
  `system_profiler`), avec ses espaces : « Mac de TEST ». GLPI répondait « attente » au suivi sans rien écrire
  au journal, et « absente » au retrait. Les scripts envoient maintenant ce que l'agent déclare (`pg_poste` :
  `scutil --get ComputerName` sous macOS, nom coupé au premier point ailleurs), encodé pour l'URL comme le fait
  Windows (espaces, accents, virgules des adresses, communauté SNMP), pour le compte rendu, le retrait et la question
  « tout supprimer » ; le journal du poste dit le nom envoyé. Le serveur n'est pas touché : ce sont les mêmes points
  d'entrée que pour Windows. Dès que chaque imprimante a ses niveaux, la fenêtre conclut, comme sous Windows.

- **macOS : la fenêtre ne recevait jamais « Terminé », et le Terminal attendait pour toujours.** Le shell de macOS
  (`/bin/sh`, bash 3.2) lit « $pg_final¶ » comme le nom de variable « pg_final¶ » dès que la locale est UTF-8, celle
  de tout Terminal ; la variable n'existant pas, le script s'arrêtait net à la construction du message final, sans
  rien dire, et attendait qu'on ferme une fenêtre dont la croix était désactivée. Toute variable suivie d'un
  caractère non ASCII s'écrit désormais `${var}` — seize endroits, dans les scripts macOS, Linux et la fin du
  retrait. Le harnais refuse un fichier servi qui reprendrait la forme fautive. Rejoué sous `/bin/sh` en locale
  UTF-8 avec `set -u` : la fin s'écrit, avec et sans imprimante trouvée, à l'installation comme au retrait.

- **Linux : après un retrait, la réinstallation laissait un agent qui ne démarrait pas.** Le retrait enlevait
  `/etc/glpi-agent` à la main après un « apt-get remove » ; le paquet gère ses fichiers de configuration par `ucf`,
  qui en garde la trace et ne remet pas `agent.cfg` à la réinstallation tant que le paquet n'a pas été purgé. Sans lui, `conf.d` n'est pas lu, l'agent n'a pas de
  serveur, ne répond pas sur le poste, et GLPI répond NOAGENT au compte rendu : la sonde « remontait parfois, parfois
  pas ». Le retrait passe par « purge » sur tous les paquets `glpi-agent*` ; l'installation purge d'abord une trace
  laissée par un ancien retrait, et pose un `agent.cfg` minimal si le paquet ne l'a pas remis. Le compte rendu
  attend le serveur deux minutes au lieu de vingt secondes : la suppression d'une sonde avec ses objets de collecte
  dépassait ce délai, et le fichier annonçait « GLPI n'a pas reçu le compte rendu » alors que la suppression avait
  eu lieu. La mise à jour mensuelle accepte `wget` quand `curl` manque, comme le téléchargement de l'installation.

- **Linux et macOS : option `--console`.** `sudo sh fichier.sh --console` pose les questions dans le terminal même
  quand le poste a un écran, au lieu d'ouvrir la fenêtre : pour vérifier ce chemin, ou en SSH sans qu'une fenêtre
  s'ouvre sur l'écran du poste. Le journal le note. Installation comme retrait.

- **Linux fait maintenant la même chose que Windows et macOS.** Dans la fenêtre zenity : le téléchargement avance
  avec « 12 Mo sur 22 Mo », le texte de l'étape porte son détail (« Environ une minute », « Quelques minutes au
  plus »), et le formulaire donne les mêmes explications que les deux autres systèmes (mise à jour automatique
  imposée ou non et version visée, syntaxe des adresses, à quoi sert la fréquence, qui pilote le scan), avec les
  libellés en clair. Le message final nomme les imprimantes trouvées quel que soit le chemin (découverte GLPI ou
  ToolBox) avec l'état des niveaux, mot pour mot comme Windows. Si le script meurt en plein travail, la fenêtre
  reçoit « Interrompu » et son bouton OK, et la console le dit, au lieu de se taire. Le retrait enlève aussi ce que
  le paquet laisse derrière lui et ce que l'agent a écrit : `/etc/glpi-agent`, `/var/lib/glpi-agent`, l'installeur
  téléchargé dans `/tmp`. Rejoué en console sur un shell aux commandes substituées (root, perl, systemd, dpkg,
  apt-get), avec un faux serveur GLPI local et un faux agent local : chemin GLPI Inventory (réponse RUN, réveil de
  l'agent, suivi jusqu'aux niveaux), chemin ToolBox (réponse SCAN), retrait avec « tout supprimer ». Windows n'est
  pas touché.

- **macOS : une fenêtre d'installation ne peut plus rester ouverte sans bouton.** Si le script meurt en plein travail
  (erreur, Ctrl-C, fermeture du Terminal, arrêt forcé), la fenêtre passe à « Interrompu » avec « Fermer » et
  « Ouvrir le journal », comme le piège d'erreur de Windows. Trois filets, du plus simple au plus rude : la sortie
  ordinaire du script écrit la fin à la fenêtre si elle manque ; une sentinelle en tâche de fond, qui survit à Ctrl-C
  et au raccrochage, l'écrit si le script a disparu sans passer par sa sortie ; et la fenêtre elle-même, qui surveille
  le battement de la sentinelle (toutes les deux secondes), conclut seule après quinze secondes de silence. Vérifié
  sur un Mac avec le vrai fichier généré : script tué net, script et sentinelle tués net, arrêt demandé — dans les
  trois cas la fenêtre se ferme, et le journal porte une ligne IMPREVU quand le script a pu la laisser. Le parcours
  nominal a été joué de bout en bout sur le même Mac, fenêtre comprise, avec un faux serveur GLPI local : le suivi
  conclut dès que le serveur annonce les niveaux, le compte rendu porte le nom court du poste.

- **Le retrait macOS enlève tout ce que l'installation a posé**, comme le désinstalleur livré par Teclib et un peu
  plus : le service de mise à jour et son script, le service de l'agent — le processus est attendu trente secondes
  puis arrêté s'il traîne, avant d'effacer ses fichiers —, son dossier avec la ToolBox et sa configuration, son
  journal, `dmidecode` s'il vient du paquet (vérifié dans la liste des fichiers du paquet, jamais à l'aveugle), le
  reçu du paquet, et le paquet téléchargé que l'installation gardait pour une réinstallation. Les journaux de Print
  Gestion dans `/var/tmp` restent, comme sous Windows : c'est la trace de ce qui a été fait.

- **La fenêtre macOS a les mêmes champs, boutons et gestes que celle de Windows.** Les notes restent visibles sur
  les trois pages ; sous la case de mise à jour, ce que « décochée » veut dire et la version visée ; sous la
  fréquence, à quoi elle sert ; la liste des fréquences dans le même ordre, la même sélectionnée d'avance. Entrée
  fait « Suivant » puis « Installer » (jamais depuis la première page), Échap « Annuler », puis « Fermer » à la
  fin ; la fenêtre reste au-dessus du Terminal ; chaque bloc de texte prend la hauteur qu'il lui faut, et la
  fenêtre suit (un nom de client long ou une traduction plus longue ne passent plus sous un bouton). Pendant le
  travail, les mêmes mots que Windows sous la barre : « 12 Mo sur 22 Mo » pendant le téléchargement, « Environ une
  minute » pendant l'installation, la phrase du premier contact, celles de la découverte et de la ToolBox. À la
  fin, les imprimantes trouvées sont nommées quel que soit le chemin (découverte GLPI ou ToolBox de l'agent), avec
  l'état des niveaux, et les phrases de Windows mot pour mot (« Mac » pour « PC »). Sous Linux comme sous macOS, le
  suivi de la découverte attend maintenant le relevé de chaque imprimante avant de conclure, comme Windows, et
  non plus le premier. Côté serveur, rien de neuf ni de propre à un système : la même clé, le même compte rendu
  et les mêmes réponses servent les trois fichiers. Windows n'est pas touché.

- **Fenêtre macOS illisible en thème sombre.** Elle posait ses propres couleurs (bandeau bleu, cartes claires)
  mais laissait au Mac le fond et la couleur du texte par défaut : en thème sombre, ce texte devient blanc, donc
  invisible sur les cartes — et les libellés des boutons avec. Elle est maintenant dessinée en clair quel que soit
  le thème, comme les fenêtres Windows et Linux, et tout texte sans couleur explicite en reçoit une, sombre.

- **« sudo sh » : le texte dit où ne pas appuyer sur Entrée.** Valider après « sudo sh » ouvre un shell root — le
  mot de passe est demandé, tout semble normal —, et le fichier glissé ensuite est lancé au lieu d'être lu :
  « permission denied », alors que le fichier n'a rien. L'écran dit maintenant « suivi d'un espace SANS VALIDER »,
  et le panneau d'aide nomme l'erreur avec le geste qui en sort.

- **Le bouton de téléchargement mis en avant est celui de votre système.** Windows était en jaune pour tout le
  monde : depuis un Mac, il fallait chercher le sien parmi les trois. Les deux autres restent à côté, également
  cliquables. Un navigateur non reconnu, ou un téléphone, retombe sur Windows.

- **Un contrôle de ce que le plugin emprunte à GLPI, avec alerte à la mise à jour.** Tables, colonnes, classes et
  constantes dont Print Gestion dépend sont déclarées, chacune avec ce qu'elle sert. Le contrôle est joué à
  l'installation et à chaque mise à jour du plugin (message à l'administrateur : « 2 éléments sur 47 ont changé ou
  disparu », avec la liste et ce qui cesse de marcher), et veille en permanence dans la carte « Santé de la
  configuration ». Raison : quand un élément bouge chez le voisin, le plugin ne tombe pas en panne bruyamment — il
  devient aveugle, et l'on cherche des heures.

- **La fenêtre d'installation ne dépend plus d'un seul chemin pour reconnaître les imprimantes.** En plus des
  adresses saisies, elle retient celles que GLPI vient d'inventorier dans l'entité depuis le début de
  l'installation. L'agent 1.20 rangeait l'adresse ailleurs que la 1.19 : la fenêtre tournait dix minutes dans le
  vide devant une imprimante pourtant affichée dans GLPI, cartouches comprises.

- **La version des agents ne se présente plus comme « la référence du plugin ».** Le choix vide de la liste dit
  maintenant ce qu'il fait — « Ne rien épingler — version connue du plugin : 1.20 » — et la version connue passe à
  la 1.20, publiée le 24 septembre 2026. Rien n'est imposé : la liste propose toujours les versions publiées, et
  une version épinglée reste épinglée.

- **Le retrait ne laisse plus un dossier derrière lui.** Quand un programme tient encore un fichier de
  `C:\Program Files\GLPI-Agent` — un éditeur ouvert sur le journal de l'agent, par exemple —, la suppression
  échouait et le dossier restait indéfiniment. Deux ajouts : les programmes qui ont chargé une bibliothèque depuis
  ce dossier sont fermés eux aussi, et ce qui résiste encore est confié à Windows, qui l'effacera au prochain
  redémarrage (`MoveFileEx`, ce que font les installeurs) — sans tuer le programme de personne. La fenêtre le dit :
  « un dossier était encore utilisé : Windows l'effacera au prochain redémarrage ».

- **En mode local, le scan part tout de suite.** Le fichier appuie lui-même sur le « Run task » de la ToolBox de
  l'agent au lieu d'attendre sa minuterie — un appel HTTP local, rien ne s'affiche. Mesuré chez un client, journal
  de l'agent à l'appui : le premier passage est parti au bout de 5 min 30, puis de 14 minutes, alors que le code de
  l'agent annonce « dans la minute ». Le technicien repartait avant.

- **La fenêtre surveille dix minutes au lieu de six**, dans les deux modes. La ToolBox de l'agent met jusqu'à
  5 min 30 avant son premier scan : on repartait avec « rien trouvé » vingt secondes avant que tout arrive.
  L'attente s'arrête dès que tout est remonté, elle ne coûte donc rien.

- **Comment lancer le fichier est dit sous les boutons**, et plus seulement dans le panneau replié : sous Linux et
  macOS, un double-clic n'ouvre qu'un éditeur de texte, rien ne se passe, et rien ne l'expliquait au moment où l'on
  tient le fichier téléchargé.

- **En mode local, la fenêtre voit enfin ce qui remonte.** La cause tenait en un mot manquant : `global $DB`.
  GLPI 11 charge les pages `front/` **dans une fonction**, où rien n'est global de soi-même ; la page du suivi,
  écrite en dernier, l'avait oublié. Chaque interrogation mourait donc en « Call to a member function request() on
  null » — une erreur 500 que la fenêtre du poste attrape sans un mot avant de réessayer. 828 appels perdus en
  deux jours, pour une fenêtre qui semblait simplement chercher. Rien n'était visible côté poste : c'est le journal
  d'erreurs du serveur qui l'a dit. Un contrôle du harnais vérifie désormais que **toute page `front/` qui se sert
  de `$DB` le déclare**, et le suivi écrit dans le journal du plugin ce qu'il cherche et ce qu'il trouve, pour que
  la prochaine panne de ce genre se voie au lieu de se deviner.

  Trois autres défauts du même chemin, trouvés en cherchant celui-là : le suivi lisait la table d'adresses d'un
  raccordement laissé par une installation pilotée précédente (le mode voyage maintenant avec la clé, il ne se
  devine plus) ; il identifiait les imprimantes par l'agent du journal d'import, que l'inventaire natif ne rattache
  pas à la sonde (elles se reconnaissent maintenant aux adresses saisies par le technicien) ; et une imprimante
  déjà connue ne compte que si GLPI l'a inventoriée depuis l'ouverture de la clé, sans quoi la fenêtre annoncerait
  « trouvée » avant même le scan. Le journal Windows annonce aussi le bon pilotage quand le serveur n'a pas GLPI
  Inventory (« local », et non « glpi »).

- **« Rien ne remontera » ne s'affiche plus quand GLPI Inventory est simplement absent.** C'était vrai avant le
  mode local, et faux depuis : sans ce plugin, la sonde scanne par la ToolBox de son agent et les imprimantes
  remontent, cartouches et compteurs compris. La ligne de santé parle donc désormais de **pilotage** : absente, elle
  est bleue et explique ce qui change (plage, communauté SNMP et cadence écrites sur chaque PC, invisibles depuis
  GLPI) ; posée mais inutilisable, elle reste rouge — un pilotage promis qui ne marche pas. L'écran des sondes
  annonce « Mode local : chaque PC sonde scannera lui-même », et la carte « Fréquence des relevés » ne prétend plus
  régler à distance ce qui est écrit sur le poste.

- **« Tout supprimer » annonce ce qu'il emporte, avant de le faire.** Le fichier de retrait demande à GLPI ce que
  ce choix supprimerait et le montre : « Ce choix va supprimer définitivement de GLPI : 1 sonde(s), 10
  imprimante(s), 1 ordinateur(s), 6 objet(s) de collecte », puis attend un oui. « Non » arrête tout, avant que rien
  n'ait été touché. Sur un parc de dix imprimantes, lire les nombres après coup ne servait à rien : leurs compteurs
  de pages étaient déjà perdus. Les nombres viennent de la même sélection que la suppression, et la question ne
  supprime rien — sur les trois systèmes, avec la console quand aucune fenêtre ne s'ouvre.

- **Le retrait n'abandonne plus un dossier ouvert.** Le journal de l'agent, encore tenu par le service qui venait
  de s'arrêter, faisait échouer la suppression de `C:\Program Files\GLPI-Agent`. Ce qui tient un fichier est
  maintenant fermé, et la suppression retentée.

- **Fin de vérification : « sans réponse » ne veut plus dire « en attente du relevé ».** Une imprimante trouvée,
  dont seul le relevé de niveaux n'était pas encore passé, était annoncée « toujours sans réponse » — en
  contredisant la ligne du tableau juste en dessous, et en envoyant chercher une panne de réseau inexistante.
  Chaque cas a maintenant son message et son niveau, avec le geste qui fait gagner l'attente.

- **Les raccordements avancent tout seuls.** Une tâche automatique (10 minutes) reprend ceux qui sont lancés et
  prépare le relevé des niveaux dès la découverte terminée. Avant, il fallait qu'un humain ouvre l'écran du
  raccordement — sinon tout restait en attente, prêt mais figé.

- **En mode local, la fenêtre d'installation annonce enfin ce qui a été trouvé** : elle restait muette faute de
  raccordement à lire, même quand la ToolBox avait bien scanné.

- **Un refus côté GLPI est dit au technicien**, sur le PC : « plage IP en chevauchement », « identifiants déjà
  pris »… au lieu d'un laconique « rien à lancer » dont la cause dormait dans le journal du serveur.

- **Sur un parc, la fenêtre attend toutes les imprimantes**, pas seulement la première : « 10 imprimantes
  trouvées, 7 niveaux relevés — les autres au prochain passage de la sonde ». Surveillance portée à six minutes.

- **L'installation ne s'arrête plus à « l'imprimante existe ».** Après la découverte, le relevé SNMP attendait le
  prochain appel de la sonde — jusqu'à un jour. Le fichier réveille maintenant l'agent lui-même et attend les
  niveaux : « 1 imprimante trouvée et ajoutée dans GLPI, niveaux relevés ». C'est le travail du plugin, il est
  fait avant que le technicien reparte.

- **La fenêtre d'installation se parcourt en trois pages** — l'agent, les imprimantes, le scan — avec
  « Précédent » et « Suivant ». Elle tenait mal sur un petit écran ; elle fait maintenant moins de la moitié de sa
  hauteur. Windows et macOS ; sous Linux, le formulaire garde un seul tenant mais ses libellés sont raccourcis.

- **« Pas de réponse SNMP » ne cache plus une imprimante mise à la corbeille.** GLPI reconnaît un appareil à son
  adresse MAC même quand sa fiche est supprimée : une imprimante qui répondait très bien était annoncée muette,
  parce que sa fiche dormait dans une autre entité, à la corbeille. L'écran dit maintenant où elle est et dans quel
  état, et un bouton « Ramener ici » la restaure et la rattache à la bonne entité.

- **Le journal du raccordement remonte au-dessus du bouton d'abandon**, et se vide d'un clic (avec confirmation,
  pour qui peut modifier le raccordement). La ligne qui reste dit qui l'a vidé et quand.

- **La fenêtre d'installation annonce les imprimantes trouvées**, par leur nom : « 2 imprimantes trouvées et
  ajoutées dans GLPI ». Elle attend le résultat quelques minutes au lieu de laisser le technicien repartir sans
  savoir, et c'est cette attente qui fait avancer le raccordement — auparavant, il fallait qu'un administrateur
  ouvre l'écran du raccordement dans GLPI pour que le relevé SNMP parte. Windows, Linux et macOS.

- **Les imprimantes qui ne parlent que SNMPv1 sont enfin vues.** Le plugin ne posait que des identifiants v2c :
  sur un parc Canon, la découverte ne trouvait rien et rien ne l'expliquait. Il pose désormais les deux versions
  avec la même communauté, essayées dans l'ordre (v2c puis v1), aussi bien dans GLPI que dans la ToolBox de
  l'agent. L'assistant de raccordement propose « v2c et v1 » par défaut.

- **À l'installation, le technicien choisit qui pilote le scan des imprimantes** : GLPI (les tâches se voient et
  se modifient à distance) ou l'agent du PC lui-même (tout reste sur le poste). Le choix n'apparaît que si GLPI
  Inventory est installé sur le serveur ; sinon la fenêtre dit en une ligne que le scan sera local. Windows, Linux
  et macOS, fenêtre comme console.

- **Retirer une sonde est désormais un droit à part**, distinct de celui d'installer : un niveau « Retirer une
  sonde » sur le droit « Collecte SNMP / Déploiement Agent ». Sans lui, plus de boutons de retrait et plus de
  téléchargement possible. À la mise à jour, il est accordé une fois aux profils qui pouvaient déjà supprimer une
  sonde dans GLPI ; ensuite, il s'accorde profil par profil.

- **Le fichier de retrait peut aussi supprimer dans GLPI**, au choix : ne rien supprimer (par défaut), retirer la
  sonde, ou tout supprimer — la sonde, les imprimantes qu'elle a fait entrer et la fiche de l'ordinateur. Trois
  choix exclusifs dans la fenêtre, sur les trois systèmes, et le même menu en console. « Tout supprimer » défait
  aussi ce que le raccordement avait créé dans GLPI Inventory : tâches, plage IP et identifiants SNMP — ce qui
  avait seulement été réutilisé reste. La fenêtre affiche ce que GLPI a répondu, avec le compte exact : « 1 sonde,
  7 imprimantes, 1 ordinateur, 5 objets de collecte ». Les imprimantes relevées par une autre sonde, les
  expéditions et les demandes d'envoi restent.

- **Supprimer une sonde ou une imprimante depuis GLPI** emporte maintenant, aussi, ce que Print Gestion avait créé
  pour elle : réglages, alertes, raccordements, relevés, seuils et lignes de coût.

- **Une seule installation ou un seul retrait à la fois sur un poste.** Un double clic lançait deux fenêtres qui
  travaillaient en même temps. Le second lancement le dit et s'arrête sans rien toucher. Windows, Linux, macOS.

- **Windows : la fenêtre d'installation et de retrait s'affiche de nouveau.** Lancée sans console, elle s'ouvrait
  invisible : la console clignotait, puis plus rien, et PowerShell restait en attente d'un clic impossible (à
  terminer dans le Gestionnaire des tâches). Rien n'avait été installé ni retiré. Retéléchargez les fichiers
  depuis GLPI.

- **Windows : plus aucune panne muette.** Une erreur survenue avant l'ouverture de la fenêtre faisait disparaître le
  fichier sans rien montrer (la console clignotait, rien d'autre) : elle s'affiche maintenant dans une boîte de
  message, avec le chemin du journal. Un fichier illisible par PowerShell est détecté avant lancement et le dit.
  Et un nom de client avec une apostrophe typographique (« L’Atelier ») ne casse plus le fichier.

- **Sans GLPI Inventory, le scan des imprimantes est confié à la ToolBox de l'agent**, sa fonction native, au lieu
  d'une tâche planifiée maison (`schtasks` / cron) qui enchaînait `glpi-netdiscovery` et `glpi-injector`. L'agent
  planifie, scanne et envoie lui-même, à la fréquence choisie ; la tâche se voit et se modifie sur
  `http://127.0.0.1:62354/toolbox` du PC sonde. Windows, Linux et, nouveau, macOS. L'ancienne tâche est retirée à
  l'installation. Avec GLPI Inventory, rien ne change : les tâches sont réglées à distance par ce plugin.

- **Le journal de l'agent est connu** : `C:\Program Files\GLPI-Agent\logs\glpi-agent.log` sous Windows,
  `/var/log/glpi-agent.log` sous Linux et macOS (posé par la configuration). La fenêtre de fin donne son chemin.

- **Plus natif, plus solide aux mises à jour de GLPI.** Les cartouches passent par la classe `Cartridge`, les
  tâches automatiques par `CronTask` (`update()`, `resetState()`), la désinstallation par
  `Config::deleteConfigurationValues()` et `$DB->dropTable()`, le recalage des entités par `$DB->update()` : plus
  d'écriture directe dans les tables de GLPI. Les listes Sondes, Contrôle de la remontée et Raccordements utilisent
  le gabarit natif `components/datatable.html.twig`, et le raccordement a ses options de recherche natives.

- **Une seule fenêtre, sans console, pour installer comme pour retirer — sur Windows, Linux et macOS.** Réglages
  (ou confirmation pour le retrait), puis les étapes qui se cochent une à une, puis le résultat au même endroit, avec
  « Ouvrir le journal » et « Fermer ». Plus de boîte de message ni de seconde fenêtre. Sous Windows la console ne
  reste plus derrière (un éclair d'une seconde au lancement, le prix d'un `.bat`) ; sous macOS c'est une vraie
  fenêtre Cocoa ; sous Linux, un formulaire puis une fenêtre d'avancement (zenity ne sait pas changer de page). Sans
  écran — session SSH, serveur —, tout se fait en console, étape par étape : une fenêtre qui ne s'ouvre pas ne vaut
  jamais une annulation.

- **Un journal de chaque exécution sur le poste**, étape par étape, succès et échecs : `%TEMP%\PrintGestion` sous
  Windows, `/var/tmp` ailleurs. Empreintes, codes de retour, réponse de GLPI, et la sortie des installeurs qui
  défilait auparavant dans le terminal. Jamais la communauté SNMP ni la clé de téléchargement.

- **Les modules « Découverte réseau » et « Inventaire réseau » de la sonde sont cochés dès l'installation.** Tant
  qu'ils étaient décochés, GLPI Inventory n'envoyait aucune tâche réseau à la sonde : c'était la vraie raison pour
  laquelle rien ne partait. Ils ne s'activaient qu'à la configuration d'un raccordement. L'installation règle
  maintenant ce qui sert aux imprimantes : ordinateur, découverte et inventaire réseau cochés ; VMware, déploiement
  et collecte décochés.

- **L'installation attend que GLPI connaisse la sonde avant de lui confier les imprimantes.** Le compte rendu
  partait souvent avant le premier inventaire de l'agent : GLPI ne pouvait alors ni régler ses modules ni créer le
  raccordement. Et si GLPI ne la connaît toujours pas, la fenêtre le dit au lieu d'annoncer un succès.

- **Le fichier de retrait Windows ne crée plus de fichier parasite.** Sa première ligne portait le nom complet de
  l'entité, « Root entity > EASI SUPPORT > … », et cmd exécute les « > » même dans un commentaire.

- **La découverte part vraiment à la fin de l'installation.** C'était un défaut, pas un réglage : le fichier
  d'installation créait tout dans GLPI — raccordement, adresses, identifiants SNMP, tâches — puis s'arrêtait sans
  jamais lancer la découverte. Le raccordement restait « configuré », personne ne scannait, et il fallait rouvrir
  l'assistant pour un clic alors que le technicien était déjà reparti. Deux gestes complètent la chaîne : GLPI arme
  la découverte, puis **le script réveille l'agent depuis le PC lui-même** (`127.0.0.1`, l'adresse du bouton
  « Force an Inventory » — toujours ouverte sur le poste, et c'est là que le script tourne). L'agent rappelle GLPI
  dans la seconde et scanne. Rien à faire à distance, aucun VPN, aucune attente. Si le réveil échoue, la consigne
  reste armée et partira au prochain appel de l'agent : le script le dit, au lieu de laisser croire le contraire.

- **Le réveil de fin d'installation manquait sur macOS.** Il était rangé avec le scan local, qui est propre à
  Linux (macOS ne lit pas `/etc/cron.d`) : sur un Mac, la découverte restait armée sans que rien ne la déclenche
  avant le prochain appel de l'agent. Les deux sont désormais séparés — le réveil vaut pour les trois systèmes,
  le scan local reste Linux.

- **Le fichier de retrait Linux emporte aussi les deux journaux** que le plugin écrit dans `/var/log`
  (mise à jour, scan). Sur Windows ils étaient déjà retirés avec le dossier `PrintGestion` ; sur Linux ils
  restaient en place.

- **Réinstaller l'agent sur un PC déjà raccordé n'écrase plus rien.** Le fichier d'installation reprenait le
  raccordement en cours — c'est voulu — mais réécrivait ses adresses sans regarder son état, alors que l'assistant
  les fige dès que la collecte est configurée. Désormais : mêmes adresses, la découverte est simplement relancée ;
  adresses différentes, rien n'est touché et le raccordement le dit dans son journal.

- **Les listes deviennent de vrais tableaux GLPI**, avec cases à cocher et actions massives : **Sondes**,
  **Contrôle de la remontée** et **Raccordements**. Supprimer, transférer, modifier en lot — les actions natives de
  l'objet, offertes selon vos droits sur lui. Il fallait auparavant ouvrir chaque fiche l'une après l'autre.
  Le bouton « Actions » n'apparaît **qu'une fois un élément coché**, comme dans les listes de GLPI : ouvrir le menu
  sans rien avoir sélectionné ne pouvait donner qu'une liste d'actions vide, puisque GLPI déduit le type d'objet
  des cases cochées. Et la sélection ne survit plus d'une page à l'autre — on arrivait sinon sur une liste avec des
  cases déjà cochées sans avoir rien fait.

- **Les vignettes de la page Sondes s'alignent.** Trois cartes de trois hauteurs différentes : cette page était la
  seule à fabriquer ses vignettes à la main, un libellé long poussant sa carte plus haut que les voisines. Elle
  reprend la barre déjà utilisée par « Contrôle de la remontée ».

- **« Statut GLPI des PC sondes » rejoint les réglages**, sur « Installeur GLPI Agent ». C'était un formulaire
  d'administrateur posé au milieu d'un écran de consultation : on venait y regarder, on tombait sur un réglage.

- **« Pas de réponse » n'est plus écrit comme une panne.** Un agent installé et qui fonctionne affichait
  « Statut de « … » : pas de réponse » en avertissement. Ce n'était pas un défaut : GLPI appelait le PC sur son
  port 62354, en entrant, ce qui ne marche pas derrière la box d'un client — et n'a pas à marcher. **L'agent
  travaille en tirage : c'est lui qui appelle GLPI**, et GLPI lui rend alors la liste des tâches à exécuter. Le
  message devient une information, accompagnée de ce qui prouve vraiment qu'une sonde fonctionne : son dernier
  contact. Une seule situation reste un avertissement, et c'en est un vrai : une sonde **qui n'a jamais contacté
  GLPI**.

- **« Allez sur le PC et cliquez Force an Inventory » n'est plus la consigne.** L'assistant annonçait ce geste
  comme la solution, ce qui laissait croire qu'à distance on était bloqué. C'est faux : une découverte préparée
  part toute seule au prochain appel de la sonde. L'assistant annonce donc l'**échéance** — « au plus tard le
  22/09/2026 à 08:14 » — calculée depuis le dernier contact et le réglage natif *Administration → Inventaire,
  Fréquence d'inventaire (en heures)* (24 h par défaut, réglable de 1 à 240 ; le lien y mène pour l'administrateur).
  Le geste sur place reste, replié : ce qu'il fait gagner, c'est l'attente, rien d'autre.

- **Le lieu et le contrat se choisissent avec les outils de GLPI.** Le lieu était un champ texte où l'on tapait
  « Siège > Bâtiment B » : commode, mais une faute de frappe créait un lieu jumeau, et il n'y avait pas de bouton
  pour en créer un vrai. C'est désormais le sélecteur de lieux de GLPI, avec son bouton « + » qui ouvre le
  formulaire de création habituel. Le contrat passe lui aussi au sélecteur natif.

- **Une liste de contrats vide dit pourquoi elle est vide.** Un menu « — » et rien d'autre se lit comme une panne.
  GLPI ne montre, dans une entité, que les contrats de cette entité et ceux d'une entité parente cochés « visible
  dans les sous-entités » : le message dit lequel des deux cas s'applique et où corriger. Au passage, les lieux
  suivent maintenant la même règle : ceux d'une entité parente partagée manquaient à la liste.

- **L'assistant de raccordement n'affiche plus qu'une étape à la fois.** Il déroulait huit cartes et six tableaux
  d'un seul tenant, du choix de la sonde jusqu'au journal. La barre 1 → 5 devient la navigation : les étapes
  ouvrables sont cliquables, on revient corriger un oubli quand on veut, et l'enregistrement ramène là où l'on
  travaillait. La numérotation redevient franche — « 2 bis » n'était le numéro de rien :

      1. Sonde   2. Adresses des imprimantes   3. Lieu, commentaire, contrat
      4. Configuration et découverte           5. Application aux imprimantes

  Le journal du raccordement se replie, et les titres de cartes ne répètent plus le numéro que la barre porte déjà.

- **On ouvre une ligne de liste en cliquant n'importe où dessus** — raccordements, sondes, agents et imprimantes du
  contrôle de la remontée. Le lien tenait dans un nom ou dans le chiffre de la colonne « N° », qu'il fallait viser.

- **La carte « Dernière version, mise à jour automatique et PC sondes » s'appelle désormais « Prochains paquets,
  version de référence et repérage des sondes »** (page « Installeur GLPI Agent »). L'ancien titre se lisait comme une
  télécommande : on croyait y piloter la mise à jour des agents déjà installés. Ce n'est pas ce qu'il fait — et le
  plugin ne pousse aucune mise à jour. Ces quatre réglages disent la version publiée qui sert de référence (pour
  constater un retard sur la page « Sondes »), ce que **les prochains paquets** contiendront (tâche de mise à jour
  posée ou non, version visée) et le statut GLPI qui repère les PC sondes dans le parc. Aucun ne touche un PC déjà
  installé : pour cela, il faut lancer la consigne de la sonde sur le PC.

- **Un seul fichier à donner au technicien, et une vraie fenêtre** pour installer une sonde Windows. Deux nouveautés
  qui vont ensemble :

  - **L'installation pose ses questions dans une fenêtre**, plus dans la console. Le paquet ZIP emporte
    `fichiers/fenetre-installation.ps1` (PowerShell/WinForms, présent sur tout Windows 10 et 11) : elle rappelle le
    client, le TAG et le serveur — rien à saisir — et propose « Mettre à jour l'agent automatiquement », **décochée
    par défaut**. Puis le `.bat` installe. Sans PowerShell, la question revient en console comme avant (20 s, non par
    défaut) : une interface est un confort, jamais un passage obligé.

  - **Le technicien saisit les adresses des imprimantes sur le PC, et n'a plus rien à faire dans GLPI.** La fenêtre
    d'installation demande les adresses (`192.168.1.0/24`, une plage, une liste) et la communauté SNMP (préremplie
    `public`) ; le fichier les remonte avec son compte rendu, et **GLPI crée le raccordement tout seul** : plage IP,
    identifiants SNMP, tâches de découverte et d'inventaire. C'est un vrai raccordement, visible dans son écran avec
    son journal : vérifiable, corrigible, jamais caché. Sans communauté saisie, la création s'arrête après les
    adresses plutôt que d'inventer des identifiants.

  - **Le technicien choisit aussi la fréquence des relevés**, dans la même fenêtre : toutes les heures, 3 h, 6 h,
    une fois par jour (choisi d'avance), toutes les 2 semaines, une fois par mois. Ce choix devient la fréquence de
    relevés de l'entité — donc il replanifie les tâches **et** fait suivre le délai au-delà duquel GLPI signale
    qu'une imprimante ne remonte plus : un parc relevé une fois par mois n'est plus signalé en retard au bout de
    trois jours. L'alerte « sonde sans contact », elle, ne bouge pas : l'agent contacte GLPI à la fréquence
    d'inventaire de GLPI, qu'il scanne ou non, et la faire suivre reviendrait à ne plus voir une sonde morte.

  - **Sans le plugin GLPI Inventory, c'est le PC qui scanne.** Le plugin voisin apporte la planification des tâches
    réseau ; la réception des inventaires, elle, est native dans GLPI. Quand il manque, le fichier d'installation pose
    une tâche quotidienne sur le PC : `glpi-netdiscovery` balaie la plage, `glpi-injector` pousse les résultats vers
    `front/inventory.php`. Les imprimantes remontent pareil. La plage est calculée par le serveur, avec l'analyseur
    d'adresses déjà éprouvé du plugin. Windows et Linux.

  - **Un bouton pour retirer une sonde**, sous ceux qui l'installent, un fichier par système. Il retire les tâches
    planifiées posées par le plugin, ses fichiers, puis l'agent lui-même (registre sous Windows, gestionnaire de
    paquets sous Linux, service et paquet sous macOS), et déclare à GLPI que ce PC n'est plus une sonde — sans quoi
    la fiche continuerait d'afficher une tâche posée sur une machine qui n'a plus d'agent.

  - **La page « Installeur GLPI Agent » perd sa carte fourre-tout.** « Prochains paquets, version de référence et
    repérage des sondes » rassemblait quatre choses sans rien en commun. La dernière version publiée et son bouton de
    vérification ont rejoint la version des agents, « Mise à jour automatique des sondes » les paramètres des paquets,
    et le statut GLPI des PC sondes est parti sur la page « Sondes », à côté du bouton qui le pose. La saisie de
    secours de la dernière version ne s'affiche plus que si GitHub n'a pas répondu — affichée en permanence, elle
    invitait à remplir un champ inutile qui prenait ensuite le pas sur GitHub, en silence. Il reste trois cartes et un
    seul bouton « Enregistrer ».

  - **Corrigé : la tâche mensuelle réinstallait l'agent pour rien, tous les mois.** Sous Windows, dès qu'une version
    cible était réglée, la tâche lançait `winget install --version X --force` **sans jamais comparer à la version
    installée** — l'agent était donc réinstallé chaque mois, service arrêté et relancé au passage, alors qu'il était
    déjà à jour. Le script Linux, lui, comparait. La tâche Windows regarde désormais avant d'agir.

  - **Il n'y a plus qu'une seule version : « Version des agents ».** Elle était en trois exemplaires (par sonde,
    « cible du parc », « servie ») qui disaient la même chose à des moments différents, sans rien pour garantir
    qu'elles la disent pareil — un parc qui vise une version que le serveur ne distribue pas ne se met jamais à jour.
    Celle qui reste décide du fichier distribué aux nouvelles sondes **et** de ce vers quoi les sondes déjà
    installées convergent. « À jour » veut donc dire « dans la version du parc ».

  - **Les versions se choisissent dans une liste, elles ne se tapent plus.** « Version servie aux nouvelles sondes »
    et « Version cible du parc » sont devenues des menus déroulants alimentés par les releases publiées sur GitHub
    (mémorisées un jour, une tentative par jour même en échec). Une faute de frappe y passait inaperçue : le serveur
    cherchait un fichier qui n'existe pas. Au passage, un libellé faux corrigé — « Version épinglée (vide : dernière
    vérifiée) » ne donnait pas la dernière version publiée mais la version de référence du plugin, et c'est ce champ
    qui décide du fichier distribué. Si GitHub n'a jamais répondu, le champ libre revient avec la raison ; une version
    réglée mais absente de la liste reste proposée, pour qu'un épinglage ne disparaisse jamais en silence.

  - **Un bouton « Mettre à jour maintenant ».** Il manquait le geste le plus évident : la tâche planifiée attend le
    1er du mois, le fichier d'installation réinstalle tout, et entre les deux il n'y avait rien. Ce fichier lance le
    script de mise à jour une fois, tout de suite, sans toucher à l'automatisation — et affiche le journal à la fin,
    parce qu'il ne fait rien quand l'agent travaille et qu'il faut pouvoir lire pourquoi. Windows et Linux.

  - **La « Version cible » par sonde disparaît aussi.** Elle faisait doublon avec celle du parc (page « Installeur
    GLPI Agent ») et se répétait sur chaque fiche, alors qu'une version qui casse quelque chose casse partout. Il n'y
    a donc plus **aucun** réglage par sonde : la fiche montre ce que le PC a déclaré, et trois boutons qui disent ce
    qu'ils fabriquent. Ce qu'on perd, et qui est assumé : retenir une seule sonde sur une vieille version.

  - **La case « Mise à jour automatique » de la fiche d'une sonde disparaît, remplacée par deux boutons** : « Poser
    la mise à jour automatique » et « Retirer la mise à jour automatique ». Elle ne faisait rien au clic — son seul
    rôle était de dire ce que ferait le fichier de consigne — et elle pouvait donc afficher « oui » pour un PC où
    personne n'avait rien posé. Désormais GLPI ne garde aucun souhait : deux actions qui disent ce qu'elles
    fabriquent, et une seule source d'information sur l'état du PC, ce que l'installation a déclaré. La « version
    cible » reste, elle : c'est elle qui dit de quelle version la sonde doit être, et elle pilote le badge de
    conformité comme ce que la tâche installera.

  - **Qui décide de la mise à jour automatique : le serveur d'abord, le technicien à défaut.** Le réglage du serveur
    s'appelle désormais « Mise à jour automatique des sondes », et ce sont **deux boutons radio** qui écrivent les
    deux branches au lieu d'en sous-entendre une : « Toujours posée » (le fichier l'installe sans rien demander) ou
    « Laissée au technicien » (la case apparaît dans la fenêtre d'installation, décochée, et il décide sur place).
    L'ancienne case et son « sinon » renvoyaient à une case que le lecteur n'a pas sous les yeux — elle est dans la
    fenêtre qui s'ouvrira plus tard, sur le PC du client. La tâche est donc posée dès que l'un des deux la veut. Avant, le serveur
    disait « poser la mise à jour » et la fenêtre demandait quand même : deux avis pour une même décision, et le
    réglage du serveur ne servait qu'à autoriser la question.

  - **L'écran d'une sonde ne prétend plus savoir ce qu'il ignore.** En dernier geste, l'installation déclare à GLPI si
    la tâche a été posée sur ce PC (seconde clé à usage unique, `front/agentreport.php`). La fiche de la sonde montre
    désormais les deux : le réglage souhaité, et ce que l'installation a déclaré — **en signalant l'écart**. Jusqu'ici
    la case restait cochée par défaut pour un PC où personne n'avait rien posé, et rien ne le disait. Un compte rendu
    dit ce qui a été fait ce jour-là, pas ce que quelqu'un a changé depuis, et le texte le formule ainsi.

  - **L'installation dit où elle en est.** Sous Windows, une petite fenêtre d'avancement s'ouvre derrière : étape en
    cours, barre, et « 12 Mo sur 22 Mo » pendant le téléchargement — qui se fait désormais morceau par morceau, seule
    façon de savoir où l'on en est. L'installation elle-même n'a pas d'avancement à donner : barre défilante, et la
    fenêtre reste vivante parce qu'on interroge le processus au lieu de l'attendre. Sous Linux et macOS, l'avancement
    s'affiche dans le terminal (`curl --progress-bar`), là où le technicien se trouve déjà.
    Vérifié pour de vrai contre un petit serveur local : 23 068 672 octets envoyés, 23 068 672 reçus, 89 mises à jour
    de 1 % à 100 %.

  - **L'installation ne pose plus aucune question** (`/qn /norestart` sous Windows, `--silent` sous Linux ;
    `installer -pkg` l'était déjà sous macOS). Tout est renseigné d'avance : l'assistant de GLPI Agent n'avait plus
    rien à demander, il ne donnait qu'une occasion de se tromper. `/norestart` est volontaire : sans lui, l'installeur
    peut redémarrer le PC de lui-même pendant que quelqu'un travaille.

  - **La fenêtre a été refaite** : bandeau bleu avec ce qu'on installe, carte claire avec le client et le TAG, notes
    en gris, pied de page pour les boutons. Et surtout, **plus aucune hauteur devinée** : chaque bloc de texte se
    dimensionne tout seul et le suivant se pose dessous, si bien qu'un nom de client à rallonge, une traduction plus
    longue ou un écran réglé à 125 % ne coupent plus rien. Deux phrases en moins : « Ces valeurs sont déjà réglées :
    rien à saisir » (la fenêtre ne demande rien, le dire n'apprend rien) et « Version visée : la dernière publiée »
    (ce n'est pas une version — la ligne ne s'affiche plus que lorsqu'une version précise est épinglée).

  - **Les trois boutons (Windows, Linux, macOS) servent désormais un seul fichier chacun**, rien à extraire, rien à
    choisir dans un dossier. Chacun ouvre une fenêtre, télécharge l'installeur officiel depuis ce serveur GLPI,
    **vérifie son empreinte SHA-256** et installe. Sous Linux il pose aussi les réessais SNMP et la tâche cron de mise
    à jour si on l'a acceptée ; sous macOS il lit la puce du Mac, ne télécharge que le paquet correspondant, dépose
    local.cfg et relance le service — les trois commandes qu'il fallait coller à la main.
    L'installeur n'est pas dans le fichier : plusieurs mégaoctets encodés dans un script sont le motif que les
    antivirus refusent le plus volontiers, et un exécutable fabriqué ici ne serait pas signé. Chaque fichier emporte
    donc une **clé de récupération à usage unique, valable 24 h** (`front/agentpull.php`, seule page du plugin
    joignable sans être connecté — le PC d'un client n'a aucun compte GLPI). Ce que la clé ouvre : les fichiers
    officiels de ce système, déjà vérifiés, et rien d'autre. Ce sont les seuls livrables du plugin qui portent un
    secret : ils se donnent au technicien pour l'intervention, ils ne s'archivent pas.
    Les archives complètes (ZIP, .tar.gz), sans aucune clé, restent produites et atteignables depuis le panneau
    replié « Comment lancer le fichier téléchargé » : c'est le recours quand l'antivirus d'un client refuse les
    scripts, pas le chemin normal.

  Le harnais télécharge les trois fichiers, **fait analyser les deux scripts shell par « sh -n »**, relit la moitié cmd
  du `.bat` (ASCII pur, arrêtée avant la partie PowerShell), puis se sert de chaque clé **sans être connecté** : elle
  rend bien l'installeur officiel, le second appel est refusé, et une clé Windows ne sert pas le paquet macOS.

- **« Tester la connexion » (GLS et MBE) répond dans une fenêtre**, sans recharger la page : la saisie en cours
  n'est pas perdue et le test se relance autant de fois qu'on veut. L'appel passe par `ajax/test_connection.php`, où
  GLPI conserve le jeton CSRF. Sans JavaScript, le bouton reste un bouton d'envoi et le résultat s'affiche en
  message, comme avant.

- **La proposition automatique des demandes d'envoi a son interrupteur dans les réglages** : carte « Proposition
  automatique des demandes d'envoi », activable et coupable au même endroit. Ce n'est pas une correction mais un
  choix de fonctionnement, sa place n'était pas dans la carte de santé. La carte dit avant le clic ce que
  l'activation entraîne — chaque ligne proposée bloque la commande de sa cartouche depuis l'écran Alertes jusqu'à son
  export ou son annulation — et rappelle que couper n'efface pas les propositions déjà faites.

- **Le paquet Windows de la sonde n'a plus qu'un seul fichier à lancer** : `INSTALLER-GLPI-AGENT.bat`. Il vérifie
  qu'il est administrateur, ouvre la fenêtre d'installation, installe le MSI officiel, puis pose la mise à jour
  automatique mensuelle si la case était cochée. Les deux .bat numérotés obligeaient celui qui ouvrait le dossier à
  deviner lequel lancer et dans quel ordre ; la séparation des deux décisions est gardée, mais dans la fenêtre, pas
  dans les fichiers. Tout le reste du paquet (MSI, script de la tâche, fenêtre, commande de secours) est descendu
  dans le sous-dossier `fichiers/` : à la racine, il ne reste que ce qui se lance et ce qui se lit. Le LISEZMOI commence désormais par « UN SEUL FICHIER À LANCER », et le harnais vérifie qu'il n'y a qu'un
  seul `.bat` dans le paquet.

### Corrigé

- **Le formulaire de configuration ne portait aucun jeton CSRF.** GLPI émet le sien tout en bas, juste avant
  `</form>`, après une longue suite de gabarits et de tables — et il n'arrivait pas dans le formulaire. Tout envoi
  partait donc sans jeton et GLPI le refusait : « Tester la connexion » rendait une erreur d'accès, « Enregistrer »
  ne faisait rien du tout. Le plugin pose désormais son propre jeton en tête de formulaire, hors de toute table, et
  rattache le bouton « Enregistrer » au formulaire par l'attribut `form=` — deux garanties en HTML standard, qui ne
  dépendent plus de ce que font les gabarits.

- **Le bouton « Enregistrer » de la configuration ne partait pas.** Le garde-fou anti-double-clic s'appliquait au
  formulaire entier dès qu'il contenait une action lente — or la carte « Santé de la configuration » en pose une
  (« J'ai vérifié », création de la règle TAG). « Enregistrer » recevait alors la classe `disabled`, sur laquelle
  Bootstrap coupe les clics : bouton mort, sans message et sans rien dans les journaux, puisque aucune requête ne
  partait. Le garde-fou suit désormais le bouton cliqué, et lui seul.
- Le passage en « livrée » sur BL signé était en échec à chaque appel (alias de colonne SQL mal formé), et
  l'appariement MBE ne trouvait jamais rien (un `IN` sur `NULL` ne rapproche aucune ligne, et la clause de jointure
  des BL était mal formée). Les trois requêtes sont désormais exécutées par le harnais, pas seulement relues.

- **Une expédition peut enfin passer « livrée » toute seule.** Jusqu'ici, seul un BL signé le faisait ; le suivi GLS
  s'affichait sans rien décider et MBE ne servait qu'à tester la connexion. Trois sources constatent maintenant une
  livraison, dans cet ordre de force : BL signé, événement de livraison GLS, statut MBE. Un seul endroit décide
  (`Delivery`), une livraison constatée ne se reprend jamais, et « livrée » reste un envoi en cours — le verrou
  anti-doublon n'est pas levé, seule la pose détectée clôt.
- **MBE est branché** : appariement d'une expédition avec son expédition MBE par le **numéro de BL** des notes MBE
  (puis par le numéro transporteur en filet), puis lecture de son statut de livraison. L'API MBE n'offrant aucun
  filtre sur ces numéros, la fenêtre de dates est balayée **une fois par passage pour toutes les expéditions à
  apparier**, jamais une fois par expédition.
- **Double contrôle MBE + GLS** : le statut MBE reste « en attente de livraison » des jours après une remise déjà
  publiée par le transporteur. Le plugin recoupe donc chaque statut MBE avec celui que GLS vient d'écrire dans le même
  passage — sans un appel de plus — et c'est le transporteur qui l'emporte.
- **Nouvelle alerte « Livraison en retard »** sur l'écran Expéditions : partie et toujours pas livrée au-delà du délai
  du transporteur, en jours ouvrés (GLS 3, UPS 6, Chronopost 4, 4 par défaut). Aucun délai ne fait jamais passer une
  expédition « livrée » : il n'y a pas de livraison sans constat.
- **Cadence** : la tâche de suivi passe de toutes les heures à **deux fois par jour** (les deux suivis s'en
  contentent). Le quota MBE est de 500 appels par jour, arrêt à 80 % ; MBE garde en plus son propre délai minimal de
  onze heures entre deux passages, pour que remettre la tâche à l'heure dans GLPI n'épuise pas le quota.
- **Les boutons « Tester la connexion » de GLS et de MBE sont maintenant toujours visibles.** Ils n'apparaissaient
  qu'une fois les clés enregistrées : devant deux champs vides, rien ne disait qu'un test existait. Ils sont désormais
  affichés en permanence et restent cliquables — un bouton désactivé est délavé par le thème au point de disparaître
  sur fond blanc. Une ligne sous le bouton liste ce qui reste à enregistrer, et le clic sans clés répond « non saisis »
  sans appeler l'API : le test appelle l'API avec ce qui est **en base**, jamais avec ce qui est saisi à l'écran.
- Le test MBE passe par la même lecture de XML que le suivi : il ne prouve plus seulement que les identifiants sont
  acceptés, mais que la réponse est comprise, et il compte les expéditions dont les notes portent un numéro de BL
  lisible — de quoi savoir tout de suite si l'appariement par numéro de BL pourra fonctionner.
- La date de livraison retenue est celle de la source — signature du BL, événement GLS, date MBE — et non celle du
  passage de la tâche : un rattrapage ne réécrit plus l'histoire.

- **Liaison avec le plugin Gestion, sur trois couches.** Le passage d'une expédition en « livrée » sur BL signé est
  **immédiat** : le plugin Gestion appelle Print Gestion juste après chaque signature. En secours, les écrans
  Expéditions et Alertes reprennent les BL signés à leur ouverture (lecture directe de la table des BL, deux
  jointures locales), et la tâche **horaire** rattrape le reste — au pire une heure. Les trois appels vivent dans le
  plugin Gestion : une mise à jour de Gestion peut les emporter, et le harnais vérifie qu'ils sont toujours là.
- L'écran des alertes lit une table matérialisée qui garde le motif de verrou : une livraison constatée la marque
  désormais périmée, au lieu d'afficher un verrou d'avant la livraison.
- Nouvelle carte de configuration « Liaison avec le plugin Gestion », avec un interrupteur « Activée », **oui par
  défaut**. Elle ne s'affiche pas du tout sur un GLPI qui n'a jamais eu le plugin Gestion, et dit en toutes lettres
  quand le plugin est là mais inactif. Coupée, plus aucun BL signé ne fait passer d'expédition en « livrée » et
  l'association de BL à une expédition est refusée.
- La tâche du suivi n'est plus affichée deux fois dans la configuration : la carte « Suivi des expéditions : tâche
  automatique » est supprimée (elle répétait le tableau de la carte de santé), et son avertissement de fréquence est
  repris sous ce tableau. La tâche est renommée « Suivi des colis GLS (et rattrapage des BL signés du plugin
  Gestion) » : le suivi des colis est le seul de ses travaux qui exige un passage horaire.

- **Santé de la configuration, actions automatiques** : le bouton unique « Passer et activer les N tâches en CLI » est
  remplacé par un bouton par correction, affiché seulement s'il a quelque chose à corriger — « Passer les N tâches en
  mode CLI » (le mode seulement), « Activer les N tâches désactivées » (l'état seulement), « Débloquer les N tâches
  bloquées », « Déclarer le cron système (GLPI_SYSTEM_CRON) » et « Activer la proposition automatique des demandes
  d'envoi ». Chacun se clique seul : passer en CLI sans activer, activer sans passer en CLI, et ainsi de suite.
- La ligne dit désormais ce qui reste à corriger, correction par correction, et le dit en toutes lettres quand tout est
  réglé dans GLPI alors que le cron du serveur manque encore : aucun bouton de la carte ne peut le créer. Le détail
  affiche la ligne de crontab à recopier tant que la tâche témoin n'est pas passée.
- Une tâche du plugin coincée « en cours d'exécution » rend maintenant la ligne rouge au lieu d'être corrigée en
  silence.

### Développement : 1.0.0 — 2026-09-18

Première version publiée. Elle s'installe sur une base vierge du plugin (aucun chemin de mise à jour depuis les
versions de développement : désinstaller d'abord). Testée avec GLPI 11.0.8 et GLPI Inventory 1.6.10.

- **Collecte** : déploiement de GLPI Agent (Windows, Linux, macOS) avec TAG d'entité et règle d'affectation unique,
  assistant de raccordement des imprimantes, fréquence des relevés par entité, conformité et mise à jour des sondes,
  alertes de sondes muettes, contrôle de la remontée.
- **Toner** : relevés SNMP, détection des changements de cartouche, alertes et seuils par imprimante, verrous
  anti-double-envoi, demandes d'envoi proposées, validées, exportées.
- **Commandes** : fichier Gesconso (Sage) construit depuis l'entité qui porte le code client (son nom = code, ses commentaires =
  intitulé de livraison), contrôles avant envoi avec décompte de ce qui mérite d'être vu, transmission aux Achats enregistrée
  avant l'envoi et renvoyable, référentiels Sage (adresses, articles) importés par fichier pour vérification.
- **Expéditions** : suivi des colis GLS (jeton chiffré en cache, tâche horaire, quota, disjoncteur, multi-colis),
  affichage identique pour tous les profils, rien sans clés ; lien avec le plugin Gestion déduit (BL signé) ;
  identifiants MBE (intermédiaire de transport) enregistrés chiffrés et testables, rien d'autre encore.
- **Coût à la page** et facturation par contrat.
- **Configuration** : carte « Santé de la configuration » (prérequis GLPI vérifiés, jamais redéfinis), modules
  activables, gabarits de mail jamais réécrits à la mise à jour, aucun réglage que GLPI possède déjà.
- **Sécurité** : cloisonnement par entité à chaque point d'entrée, secrets chiffrés (GLPIKey) jamais réaffichés,
  harnais de tests rejouable (`tests/`), aucune donnée réelle dans le dépôt.
