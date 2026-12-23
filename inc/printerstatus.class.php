<?php
/**
 * PluginPrintgestionPrinterstatus — erreurs et alertes d'une imprimante (1.0.3).
 *
 * GLPI Agent ne lit ni la table des alertes de l'imprimante (Printer-MIB, prtAlertTable), ni son écran, ni l'état
 * d'erreur de Host-Resources (hrPrinterDetectedErrorState) : un bourrage, un capot ouvert ou un appel au technicien ne
 * remontaient jamais. Le script de sonde (PluginPrintgestionProbekey) les lit au rythme des relevés de l'entité et les
 * envoie tels quels ; c'est ici qu'ils sont compris :
 *  - chaque situation devient une ligne d'historique, ouverte tant que l'imprimante la signale, fermée avec sa durée
 *    quand elle disparaît (12 mois gardés) — onglet « Erreurs et alertes » de la fiche de l'imprimante ;
 *  - quelques-unes seulement deviennent une alerte, dans l'onglet Alertes du module (aucun mail) :
 *      intervention ou panne : tout de suite ;
 *      entretien dû (kit, fusion, tambour, bac de récupération) : tout de suite, sauf si son niveau est déjà suivi
 *      par les alertes toner ;
 *      bourrage, capot ouvert : au-delà de 24 heures (réglage « Bourrage ou capot ouvert ») ; pièce absente, message
 *      critique inconnu : au-delà de 4 heures (réglage « Imprimante bloquée »). L'imprimante donne l'heure de début : un
 *      bourrage de trois minutes reste une ligne d'historique ;
 *      le reste est une information, jamais une alerte (1.0.6) : papier, format, bac de sortie plein, imprimante en pause
 *      (« hors ligne » alors qu'elle répond), toner bas. Rien à solutionner, elle se ferme seule ;
 *  - une cause, pas ses conséquences : quand l'imprimante dit pourquoi elle est arrêtée, « intervention demandée » et
 *    « hors ligne » ne sont pas des lignes de plus (interpret()). Du papier demandé n'explique « intervention demandée »
 *    que SERVICE_HOLD secondes : une panne à côté d'un bac vide finit toujours par se voir.
 *
 *  - « Solutionné » (une ligne, ou toutes celles en cours, sauf les informations) : ce que l'imprimante signale encore n'est plus affiché ni
 *    alerté jusqu'à ce qu'elle cesse de le signaler ; signalé à nouveau ensuite, c'est une ligne neuve, affichée.
 *
 * Droits : voir = Alertes toner en lecture ; « Ne plus alerter », « Solutionné » = Alertes toner en modification. Module Collecte SNMP /
 * Déploiement coupé : rien n'est relevé, l'onglet disparaît.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterstatus extends CommonGLPI {

    static $rightname = 'plugin_printgestion_dashboard';

    const EVENTS = 'glpi_plugin_printgestion_printerevents';
    const STATES = 'glpi_plugin_printgestion_printerstates';

    /** Historique gardé : douze mois, trois pour les informations (papier, pause) : les plus nombreuses. */
    const RETENTION_DAYS      = 365;
    const INFO_RETENTION_DAYS = 90;

    /** Ligne ouverte que l'imprimante n'a plus confirmée depuis ce délai (imprimante muette) : fermée, fin inconnue. */
    const STALE_OPEN_DAYS = 7;

    /** Seuil « imprimante bloquée » par défaut, en heures (réglage printer_block_hours de la configuration). */
    const DEFAULT_BLOCK_HOURS = 4;

    /** Bourrage ou capot ouvert : délai par défaut, en heures (réglage printer_jam_hours). Le client a la journée pour s'en occuper. */
    const DEFAULT_JAM_HOURS = 24;

    /** « Intervention demandée » pendant que l'imprimante réclame du papier : une alerte seulement au-delà de ce délai (secondes). */
    const SERVICE_HOLD = 172800;

    /** Imprimante restée sans répondre plus longtemps (week-end, congés) : ce délai repart de zéro (secondes). */
    const SERVICE_GAP = 180000;

    /** Avance qu'un relevé peut avoir sur celui de la veille (secondes) : un délai de 24 h ne glisse pas d'un jour. */
    const READ_MARGIN = 900;

    const CAT_SERVICE     = 'service';
    const CAT_MAINTENANCE = 'maintenance';
    const CAT_BLOCKING    = 'blocking';
    const CAT_SUPPLY      = 'supply';
    const CAT_INFO        = 'info';

    /** Ce que le client règle seul : papier, format, bac de sortie. Toujours une information. */
    const PAPER_FAMILIES = ['paper', 'paperlow', 'manual', 'size', 'outfull', 'outnear'];

    /** Bourrage, capot ouvert : une alerte seulement si la situation dure (DEFAULT_JAM_HOURS). */
    const JAM_FAMILIES = ['jam', 'open'];

    static function getTypeName($nb = 0) {
        return __('Erreurs et alertes', 'printgestion');
    }

    static function getIcon() {
        return 'ti ti-alert-octagon';
    }

    // ── Ce que veut dire ce que l'imprimante signale ─────────────────────────

    /** Catégories : libellé, icône, couleur. */
    public static function getCategories(): array {
        return [
            self::CAT_SERVICE     => [__('Intervention', 'printgestion'), 'ti ti-tool', 'danger'],
            self::CAT_MAINTENANCE => [__('Entretien', 'printgestion'), 'ti ti-settings', 'warning'],
            self::CAT_BLOCKING    => [__('Blocage', 'printgestion'), 'ti ti-hand-stop', 'warning'],
            self::CAT_SUPPLY      => [__('Consommable', 'printgestion'), 'ti ti-droplet', 'secondary'],
            self::CAT_INFO        => [__('Information', 'printgestion'), 'ti ti-info-circle', 'secondary'],
        ];
    }

    /**
     * Codes d'alerte de la Printer-MIB (RFC 3805, PrtAlertCodeTC, et la liste tenue à jour par l'IANA) : [catégorie,
     * libellé, famille]. La famille sert à ne pas compter deux fois la même chose quand l'imprimante la dit aussi par
     * son état Host-Resources.
     */
    public static function getAlertCodes(): array {
        return [
            3    => [self::CAT_BLOCKING, __('Capot ouvert', 'printgestion'), 'open'],
            5    => [self::CAT_BLOCKING, __('Verrou ouvert', 'printgestion'), 'open'],
            8    => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            9    => [self::CAT_BLOCKING, __('Élément manquant', 'printgestion'), 'missing'],
            10   => [self::CAT_MAINTENANCE, __('Fin de vie proche', 'printgestion'), 'life'],
            11   => [self::CAT_MAINTENANCE, __('Fin de vie atteinte', 'printgestion'), 'life'],
            12   => [self::CAT_SUPPLY, __('Presque vide', 'printgestion'), 'low'],
            13   => [self::CAT_SUPPLY, __('Vide', 'printgestion'), 'empty'],
            14   => [self::CAT_INFO, __('Presque plein', 'printgestion'), 'nearfull'],
            15   => [self::CAT_BLOCKING, __('Plein', 'printgestion'), 'full'],
            16   => [self::CAT_MAINTENANCE, __('Limite bientôt atteinte', 'printgestion'), 'life'],
            17   => [self::CAT_MAINTENANCE, __('Limite atteinte', 'printgestion'), 'life'],
            18   => [self::CAT_BLOCKING, __('Ouvert', 'printgestion'), 'open'],
            22   => [self::CAT_INFO, __('En pause, mais joignable', 'printgestion'), 'offline'],
            29   => [self::CAT_SERVICE, __('Panne récupérable', 'printgestion'), 'service'],
            30   => [self::CAT_SERVICE, __('Panne', 'printgestion'), 'service'],
            31   => [self::CAT_SERVICE, __('Erreur de stockage', 'printgestion'), 'service'],
            32   => [self::CAT_SERVICE, __('Erreur de stockage', 'printgestion'), 'service'],
            33   => [self::CAT_SERVICE, __('Panne de moteur', 'printgestion'), 'service'],
            34   => [self::CAT_INFO, __('Mémoire saturée', 'printgestion'), 'memory'],
            35   => [self::CAT_SERVICE, __('Température trop basse', 'printgestion'), 'service'],
            36   => [self::CAT_SERVICE, __('Température trop haute', 'printgestion'), 'service'],
            37   => [self::CAT_SERVICE, __('Défaut de synchronisation', 'printgestion'), 'service'],
            38   => [self::CAT_SERVICE, __('Défaut de sonde de température', 'printgestion'), 'service'],
            501  => [self::CAT_BLOCKING, __('Porte ouverte', 'printgestion'), 'open'],
            801  => [self::CAT_BLOCKING, __('Bac papier absent', 'printgestion'), 'tray'],
            807  => [self::CAT_INFO, __('Papier bientôt épuisé', 'printgestion'), 'paperlow'],
            808  => [self::CAT_INFO, __('Plus de papier', 'printgestion'), 'paper'],
            809  => [self::CAT_INFO, __('Changement de papier demandé', 'printgestion'), 'manual'],
            810  => [self::CAT_INFO, __('Alimentation manuelle demandée', 'printgestion'), 'manual'],
            811  => [self::CAT_SERVICE, __('Défaut de positionnement du bac', 'printgestion'), 'service'],
            812  => [self::CAT_SERVICE, __('Défaut d\'élévation du bac', 'printgestion'), 'service'],
            813  => [self::CAT_INFO, __('Format de papier indisponible', 'printgestion'), 'size'],
            814  => [self::CAT_BLOCKING, __('Papier mal entraîné', 'printgestion'), 'jam'],
            815  => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            816  => [self::CAT_SERVICE, __('Panne du bac papier', 'printgestion'), 'service'],
            817  => [self::CAT_MAINTENANCE, __('Rouleau d\'entraînement : fin de vie proche', 'printgestion'), 'life'],
            818  => [self::CAT_MAINTENANCE, __('Rouleau d\'entraînement : fin de vie atteinte', 'printgestion'), 'life'],
            819  => [self::CAT_SERVICE, __('Panne du rouleau d\'entraînement', 'printgestion'), 'service'],
            820  => [self::CAT_BLOCKING, __('Rouleau d\'entraînement absent', 'printgestion'), 'missing'],
            901  => [self::CAT_BLOCKING, __('Bac de sortie absent', 'printgestion'), 'outtray'],
            902  => [self::CAT_INFO, __('Bac de sortie presque plein', 'printgestion'), 'outnear'],
            903  => [self::CAT_INFO, __('Bac de sortie plein', 'printgestion'), 'outfull'],
            904  => [self::CAT_INFO, __('Boîte aux lettres indisponible', 'printgestion'), 'mailbox'],
            905  => [self::CAT_BLOCKING, __('Papier mal entraîné', 'printgestion'), 'jam'],
            906  => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            907  => [self::CAT_SERVICE, __('Panne du bac de sortie', 'printgestion'), 'service'],
            1001 => [self::CAT_SERVICE, __('Unité de fusion trop froide', 'printgestion'), 'service'],
            1002 => [self::CAT_SERVICE, __('Unité de fusion trop chaude', 'printgestion'), 'service'],
            1003 => [self::CAT_SERVICE, __('Défaut de l\'unité de fusion', 'printgestion'), 'service'],
            1004 => [self::CAT_SERVICE, __('Défaut de sonde de l\'unité de fusion', 'printgestion'), 'service'],
            1007 => [self::CAT_MAINTENANCE, __('Limite atteinte', 'printgestion'), 'life'],
            1008 => [self::CAT_SERVICE, __('Panne du chariot', 'printgestion'), 'service'],
            1010 => [self::CAT_MAINTENANCE, __('Fin de vie proche', 'printgestion'), 'life'],
            1011 => [self::CAT_MAINTENANCE, __('Fin de vie atteinte', 'printgestion'), 'life'],
            1012 => [self::CAT_INFO, __('Mémoire saturée', 'printgestion'), 'memory'],
            1013 => [self::CAT_BLOCKING, __('Élément manquant', 'printgestion'), 'missing'],
            1014 => [self::CAT_SERVICE, __('Panne de moteur', 'printgestion'), 'service'],
            1015 => [self::CAT_MAINTENANCE, __('Limite bientôt atteinte', 'printgestion'), 'life'],
            1016 => [self::CAT_INFO, __('En pause, mais joignable', 'printgestion'), 'offline'],
            1017 => [self::CAT_BLOCKING, __('Ouvert', 'printgestion'), 'open'],
            1018 => [self::CAT_SERVICE, __('Température trop haute', 'printgestion'), 'service'],
            1020 => [self::CAT_SERVICE, __('Panne récupérable', 'printgestion'), 'service'],
            1024 => [self::CAT_SERVICE, __('Défaut de sonde de température', 'printgestion'), 'service'],
            1025 => [self::CAT_SERVICE, __('Défaut de synchronisation', 'printgestion'), 'service'],
            1028 => [self::CAT_SERVICE, __('Température trop basse', 'printgestion'), 'service'],
            1029 => [self::CAT_SERVICE, __('Panne', 'printgestion'), 'service'],
            1101 => [self::CAT_SUPPLY, __('Toner vide', 'printgestion'), 'toner'],
            1102 => [self::CAT_SUPPLY, __('Encre vide', 'printgestion'), 'toner'],
            1103 => [self::CAT_SUPPLY, __('Ruban vide', 'printgestion'), 'toner'],
            1104 => [self::CAT_SUPPLY, __('Toner presque vide', 'printgestion'), 'toner'],
            1105 => [self::CAT_SUPPLY, __('Encre presque vide', 'printgestion'), 'toner'],
            1106 => [self::CAT_SUPPLY, __('Ruban presque vide', 'printgestion'), 'toner'],
            1107 => [self::CAT_MAINTENANCE, __('Bac de récupération presque plein', 'printgestion'), 'waste'],
            1108 => [self::CAT_MAINTENANCE, __('Bac de récupération d\'encre presque plein', 'printgestion'), 'waste'],
            1109 => [self::CAT_MAINTENANCE, __('Bac de récupération plein', 'printgestion'), 'waste'],
            1110 => [self::CAT_MAINTENANCE, __('Bac de récupération d\'encre plein', 'printgestion'), 'waste'],
            1111 => [self::CAT_MAINTENANCE, __('Tambour : fin de vie proche', 'printgestion'), 'drum'],
            1112 => [self::CAT_MAINTENANCE, __('Tambour : fin de vie atteinte', 'printgestion'), 'drum'],
            1113 => [self::CAT_MAINTENANCE, __('Développeur presque vide', 'printgestion'), 'developer'],
            1114 => [self::CAT_MAINTENANCE, __('Développeur vide', 'printgestion'), 'developer'],
            1115 => [self::CAT_BLOCKING, __('Cartouche de toner absente', 'printgestion'), 'missing'],
            1116 => [self::CAT_BLOCKING, __('Élément manquant', 'printgestion'), 'missing'],
            1117 => [self::CAT_BLOCKING, __('Développeur absent', 'printgestion'), 'missing'],
            1118 => [self::CAT_BLOCKING, __('Unité de fusion absente', 'printgestion'), 'missing'],
            1119 => [self::CAT_BLOCKING, __('Cartouche d\'encre absente', 'printgestion'), 'missing'],
            1120 => [self::CAT_BLOCKING, __('Tambour absent', 'printgestion'), 'missing'],
            1121 => [self::CAT_BLOCKING, __('Consommable absent', 'printgestion'), 'missing'],
            1124 => [self::CAT_BLOCKING, __('Consommable absent', 'printgestion'), 'missing'],
            1127 => [self::CAT_BLOCKING, __('Bac de récupération absent', 'printgestion'), 'missing'],
            1128 => [self::CAT_BLOCKING, __('Bac de récupération absent', 'printgestion'), 'missing'],
            1129 => [self::CAT_BLOCKING, __('Bac de récupération absent', 'printgestion'), 'missing'],
            1130 => [self::CAT_BLOCKING, __('Cartouche de toner absente', 'printgestion'), 'missing'],
            1131 => [self::CAT_SERVICE, __('Panne', 'printgestion'), 'service'],
            1301 => [self::CAT_BLOCKING, __('Bac absent sur le chemin du papier', 'printgestion'), 'tray'],
            1302 => [self::CAT_INFO, __('Bac presque plein', 'printgestion'), 'outnear'],
            1303 => [self::CAT_INFO, __('Bac plein', 'printgestion'), 'outfull'],
            1304 => [self::CAT_INFO, __('Recto verso impossible sur ce papier', 'printgestion'), 'duplex'],
            1305 => [self::CAT_SERVICE, __('Panne', 'printgestion'), 'service'],
            1306 => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            1310 => [self::CAT_INFO, __('Alimentation manuelle demandée', 'printgestion'), 'manual'],
            1311 => [self::CAT_BLOCKING, __('Papier mal entraîné', 'printgestion'), 'jam'],
            1312 => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            1321 => [self::CAT_BLOCKING, __('Papier mal entraîné', 'printgestion'), 'jam'],
            1322 => [self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            1323 => [self::CAT_INFO, __('Bac de sortie plein', 'printgestion'), 'outfull'],
            1331 => [self::CAT_MAINTENANCE, __('Rouleau d\'entraînement : fin de vie proche', 'printgestion'), 'life'],
            1332 => [self::CAT_MAINTENANCE, __('Rouleau d\'entraînement : fin de vie atteinte', 'printgestion'), 'life'],
            1333 => [self::CAT_SERVICE, __('Panne du rouleau d\'entraînement', 'printgestion'), 'service'],
            1334 => [self::CAT_BLOCKING, __('Rouleau d\'entraînement absent', 'printgestion'), 'missing'],
            1507 => [self::CAT_INFO, __('Ressource d\'impression indisponible', 'printgestion'), 'resource'],
            1509 => [self::CAT_INFO, __('Page trop complexe', 'printgestion'), 'complex'],
        ];
    }

    /**
     * Événements de passage, jamais historisés : fermeture d'un capot, mise sous tension, veille, préchauffage,
     * changement de papier… L'imprimante les signale une fois ; ils ne disent rien d'un état.
     */
    const NOISE_CODES = [4, 6, 7, 19, 20, 21, 23, 24, 25, 26, 27, 28, 502, 503, 504, 505, 506, 507, 802, 803, 804, 805, 806, 1005, 1006, 1009, 1019, 1021, 1022, 1023, 1026, 1027, 1030, 1501, 1502, 1503, 1504, 1505, 1506, 1801];

    /** Codes ajoutés par l'IANA qui disent la même chose qu'un code plus ancien. */
    const SAME_CODES = [1122 => 12, 1123 => 13, 1125 => 1107, 1126 => 1109];

    /** Sévérités « avertissement » de la Printer-MIB (4, 5) : l'imprimante sert encore. */
    const WARNING_SEVERITIES = [4, 5];

    /**
     * Textes d'un état normal (veille, repos), envoyés avec un code « autre » : comparés en entier, jamais quand la
     * sévérité est critique.
     */
    const IDLE_TEXTS = ['sleep', 'sleep mode', 'sleep mode on', 'sleep mode is on', 'idle', 'ready', 'energiesparen', 'mode économie d\'énergie', 'mode veille', 'veille', 'prêt', 'prête'];

    /**
     * Ricoh finit chacun de ses messages par un numéro (« Near Replacing: Fusing Unit {30427} ») et envoie presque tout
     * avec le code « autre » et le niveau « technicien ». Le numéro ne dépend pas de la langue. Veille et préchauffage ;
     * messages administratifs (toner d'une autre marque, proxy, certificat, commande automatique) ; badge ou monnaie
     * attendus, l'état normal d'un copieur à accès contrôlé entre deux utilisateurs ; pièces à remplacer.
     */
    const RICOH_IDLE        = [10003, 10004, 10033, 10034, 10036, 10037, 310033];
    const RICOH_ADMIN       = [30136, 30608, 30609, 30610, 30616, 30617];
    const RICOH_BADGE       = [40910, 40911, 40912, 40913, 40914, 40915, 40916];
    const RICOH_MAINTENANCE = [30400, 30401, 30402, 30403, 30404, 30405, 30406, 30407, 30408, 30409, 30410, 30412, 30413, 30414, 30415,
        30416, 30417, 30419, 30420, 30421, 30426, 30427, 30428, 30429, 30433, 30434, 30440, 30441, 30443, 30444, 30445, 30448, 30450,
        30452, 30461, 30463, 30464, 30465, 31002, 31003, 31004, 31005, 31012, 31013, 31014, 31015, 40023, 40025, 40027, 40028, 40034,
        40035, 40036, 40037, 40041, 40042, 40402];

    /**
     * État d'erreur de Host-Resources (hrPrinterDetectedErrorState) : [octet, masque, catégorie, libellé, famille]. Il
     * sert quand l'imprimante n'a pas de table d'alertes, ou qu'elle n'y dit pas tout. « Plus de papier » (noPaper) :
     * l'imprimante est arrêtée ; « bac papier vide » (inputTrayEmpty) : un bac l'est, elle sert encore.
     */
    public static function getErrorBits(): array {
        return [
            'lowPaper'            => [0, 0x80, self::CAT_INFO, __('Papier bientôt épuisé', 'printgestion'), 'paperlow'],
            'noPaper'             => [0, 0x40, self::CAT_INFO, __('Plus de papier', 'printgestion'), 'paper'],
            'lowToner'            => [0, 0x20, self::CAT_SUPPLY, __('Toner presque vide', 'printgestion'), 'toner'],
            'noToner'             => [0, 0x10, self::CAT_SUPPLY, __('Toner vide', 'printgestion'), 'toner'],
            'doorOpen'            => [0, 0x08, self::CAT_BLOCKING, __('Porte ou capot ouvert', 'printgestion'), 'open'],
            'jammed'              => [0, 0x04, self::CAT_BLOCKING, __('Bourrage papier', 'printgestion'), 'jam'],
            'offline'             => [0, 0x02, self::CAT_INFO, __('En pause, mais joignable', 'printgestion'), 'offline'],
            'serviceRequested'    => [0, 0x01, self::CAT_SERVICE, __('Intervention demandée', 'printgestion'), 'service'],
            'inputTrayMissing'    => [1, 0x80, self::CAT_BLOCKING, __('Bac papier absent', 'printgestion'), 'tray'],
            'outputTrayMissing'   => [1, 0x40, self::CAT_BLOCKING, __('Bac de sortie absent', 'printgestion'), 'outtray'],
            'markerSupplyMissing' => [1, 0x20, self::CAT_BLOCKING, __('Consommable absent', 'printgestion'), 'missing'],
            'outputNearFull'      => [1, 0x10, self::CAT_INFO, __('Bac de sortie presque plein', 'printgestion'), 'outnear'],
            'outputFull'          => [1, 0x08, self::CAT_INFO, __('Bac de sortie plein', 'printgestion'), 'outfull'],
            'inputTrayEmpty'      => [1, 0x04, self::CAT_INFO, __('Bac papier vide', 'printgestion'), 'paper'],
            'overduePreventMaint' => [1, 0x02, self::CAT_MAINTENANCE, __('Entretien préventif en retard', 'printgestion'), 'life'],
        ];
    }

    /** Groupes de la Printer-MIB, pour préciser un libellé générique (« Plein » → « Bac de sortie : plein »). */
    private static function groupLabel(int $group): string {
        return match ($group) {
            5       => __('Imprimante', 'printgestion'),
            6       => __('Capot', 'printgestion'),
            8       => __('Bac papier', 'printgestion'),
            9       => __('Bac de sortie', 'printgestion'),
            10      => __('Moteur d\'impression', 'printgestion'),
            11      => __('Consommable', 'printgestion'),
            12      => __('Colorant', 'printgestion'),
            13      => __('Chemin du papier', 'printgestion'),
            30, 31, 32, 33 => __('Finisseur', 'printgestion'),
            default => '',
        };
    }

    /**
     * De quel consommable parle un texte de l'imprimante (libellé, nom du consommable), dans les langues que les marques
     * emploient : waste, drum, developer, fuserkit, transferkit, maintenancekit, cleaning, feederkit (chargeur de
     * documents), finisher, toner ; '' : on ne sait pas. Le bac de chutes de perforation et les agrafes sont au finisseur, jamais le bac de récupération.
     */
    public static function supplyNature(string $text): string {
        $text = mb_strtolower($text);
        return match (true) {
            preg_match('/punch|perforat|perforier|locher|foratura|staple|agraf|heftkl|graffett|grapas/u', $text) === 1 => 'finisher',
            preg_match('/waste|\bwt ?box|used toner|toner us(?:ag)?é|r[ée]cup(?!érable|erable)|recovery (?:box|bottle|container)|collect(?:ion|or|eur)|resttoner|alttoner|tonersammel|t[oó]ner.{0,12}r[ée]sid|r[ée]sid.{0,12}t[oó]ner|toner di scarto|di recupero|ink pad|tampon encreur|service (?:ink|fluid)/u', $text) === 1 => 'waste',
            preg_match('/drum ?cleaner/u', $text) === 1                                                      => 'cleaning',
            preg_match('/(?:document feeder|\badf\b|chargeur (?:automatique )?de documents).{0,20}(?:\bkit|roller|rouleau)|(?:\bkit|roller|rouleau).{0,25}(?:document feeder|\badf\b|chargeur (?:automatique )?de documents)/u', $text) === 1 => 'feederkit',
            preg_match('/drum|tambour|photo ?cond|photo ?r[ée]cept|imag(?:ing|e) (?:unit|kit)|unité d.image|\bopc\b|\bpcd?u\b|trommel|bildeinheit|tamburo|tambor\b|cylindre/u', $text) === 1 => 'drum',
            preg_match('/develop|d[ée]velop|entwickler|sviluppo|revelador/u', $text) === 1                    => 'developer',
            preg_match('/clean(?:ing|er)? ?(?:unit|kit|cartridge|web|roller|pad|blade|assembly)|(?:belt|fuser|roller|drum) cleaner|(?:unité|kit|cartouche|rouleau|module|bande|lame|tampon) de nettoyage|reinigungs(?:einheit|kit|kartusche|rolle|walze|vlies|band|klinge)|(?:unità|kit|cartuccia|rullo|nastro) (?:di|per la) pulizia|(?:unidad|kit|cartucho|rodillo|cinta) de limpieza/u', $text) === 1 => 'cleaning',
            preg_match('/fuser|fusing|fixing|fusion|fixation|\bfour\b|fixier|fusore|fusor/u', $text) === 1    => 'fuserkit',
            preg_match('/transfer[- ]?(?:belt|unit|kit|roller|assembly|module|cleaner|einheit|band|rolle|walze)|belt\b|courroie|(?:kit|rouleau|unité|module|bande|ensemble) de transfert|cinghia|(?:kit|rullo|unità|nastro) (?:di )?trasferimento|correa|(?:kit|rodillo|unidad|banda|cinta) de transferencia/u', $text) === 1 => 'transferkit',
            // « Transfert » d'un fax ou d'un fichier : pas le kit de transfert.
            preg_match('/transfer|trasferimento/u', $text) === 1
                && preg_match('/\bfax|memor|m[ée]moire|speicher|\bdis[ck]s?\b|disque|disco|festplatte|\bhdd\b|\busb\b|device|\bfiles?\b|fichier|\bdatei|archivo|\bscan|mail|bo[iî]te|buz[oó]n|postfach|casella|network|r[ée]seau|netzwerk|\bdata\b|donn[ée]es|\bdaten|\bdat[oi]s?\b|cancel|annul|stopp|abgebrochen/u', $text) !== 1 => 'transferkit',
            preg_match('/maintenance|wartung|manutenzione|mantenimiento|entretien/u', $text) === 1            => 'maintenancekit',
            preg_match('/toner|\bink\b|\bencre\b|tinte|cartridge|cartouche|ribbon|ruban/u', $text) === 1      => 'toner',
            default                                                                                           => '',
        };
    }

    /**
     * Un texte de l'imprimante demande-t-il de remplacer, de vider, ou l'annonce-t-il ? (codes « autre » de certaines
     * marques). Une panne, un bourrage, une pièce absente ou refusée, un capot ouvert, une pièce qui chauffe ou qu'on
     * vient de changer n'en sont pas : ces alertes gardent leur nature.
     */
    private static function saysReplace(string $text): bool {
        // « Toner usé » est le nom du bac, pas l'annonce d'une pièce usée.
        $text = (string) preg_replace('/\btoners? usés?\b/u', 'toner', mb_strtolower($text));
        // « Plein ou absent » : beaucoup de modèles ne distinguent pas les deux. Il faut s'en occuper.
        if (preg_match('/\bfull or (?:is )?(?:not |missing)|(?:not installed|missing) or (?:is )?full\b|plein ou (?:absent|manquant|non )|(?:absent|manquant|non install[ée]) ou plein/u', $text) === 1) {
            return true;
        }
        // Panne, pièce absente ou refusée, appel au technicien.
        if (preg_match('/\berror|defect|\bfail|unsupported|incompatib|non.?genuine|\bnot (?:installed|detected|recogni[sz]ed|inserted|present|set|in place|compatible|genuine|supported|available)|missing|call .*service|service call|out of order|erreur|d[ée]faut|d[ée]fectu|panne|absent|manquant|non recon|fehler|defekt|fehlt|nicht (?:erkannt|eingesetzt|installiert|kompatibel)|errore|guast|difettos|mancante|aver[ií]a|\bfalta\b/u', $text) === 1
            // Bourrage.
            || preg_match('/\bjam|mis-?feed|double feed|bourrage|stau\b|inceppa|atasco/u', $text) === 1
            // État de passage : en marche, en chauffe, vient d'être changé.
            || preg_match('/(?<!be )\breplaced\b|(?<!être )\bremplacée?\b|(?<!be )\bchanged\b|in use\b|warming|initiali[sz]|calibrat|calibrag|\bready\b|temperature|^cleaning (?!unit|kit|cartridge|web|roller|pad)/u', $text) === 1) {
            return false;
        }
        $explicit = preg_match('/\breplace(?:ment)?\b|near replacing|dispose of (?:the )?used toner|retire[rz] le toner usagé|be replaced|être remplac|remplace[rz]|remplacement|\bfull\b|plein|ersetz|wechsel|austausch|\bvoll|sostitu|\bpien[oa]\b|reemplaz|sustitu|\bllen[oa]\b/u', $text) === 1;
        if (!$explicit && preg_match('/\b(?:doors?|covers?|capot|porte|klappe|abdeckung|sportello|puerta|cubierta)\b/u', $text) === 1) {
            return false;
        }
        return $explicit || preg_match('/end soon|\bend$|life end|end of (?:(?:its|the) )?(?:service )?life|near(?:ing|ly)? ?(?:the )?(?:end|empty|life|exhaust)|almost|\bniveau (?:tr[eè]s )?bas\b|\blow\b|worn|exhaust|expired|\bempty\b|\bchange\b|\bprepare\b|\border\b|maintenance required|fin de vie|\bus(?:é|ée|és|ées)\b|\bvide[rz]?\b|[ée]puis|bient[ôo]t|presque|\bchange[rz]\b|commande[rz]|pr[ée]pare[rz]|tausch|\bleer\b|\bbald\b|verbraucht|erschöpft|esaur|quasi|fine vita|\bcambi(?:ar|are|e)\b|agotad|\bcasi\b|fin de (?:la )?vida/u', $text) === 1;
    }

    /**
     * Ce qui distingue deux messages d'un même code « autre » : leur texte, sans la casse, les chiffres ni la ponctuation
     * (« 5 % » devenu « 4 % » reste le même message).
     */
    private static function messageKey(string $description): string {
        return substr(sha1((string) preg_replace('/[^\p{L}]+/u', '', mb_strtolower($description))), 0, 8);
    }

    /**
     * Sévérité 5 (warningBinaryChangeEvent) : un avertissement qui dure tant que l'imprimante le garde dans sa table.
     * Xerox et Kyocera s'en servent pour un bac vide ou un toner bas ; Kyocera aussi pour son four froid en veille, qui
     * n'est pas une panne. Seuls le papier et les consommables sont repris ; un bac de sortie plein, l'état d'erreur le dit.
     */
    private static function isLastingWarning(int $code, int $group): bool {
        return in_array($code, [807, 808], true)
            || ($code >= 1101 && $code <= 1115)
            || ($group === 8 && in_array($code, [12, 13], true))
            || ($group === 11 && $code >= 10 && $code <= 17);
    }

    /** Numéro de message Ricoh (« … {30427} ») ; 0 : pas un message de ce format. */
    private static function ricohMessage(string $description): int {
        return preg_match('/\{(\d{5,6})\}$/', $description, $m) === 1 ? (int) $m[1] : 0;
    }

    /**
     * Ligne qui ne signale rien : vide (Brother et HP gardent des lignes sans code ni texte), ou veille, repos et
     * « consommable HP authentique » dits par un code « autre ». Un code normalisé sans texte est une vraie alerte
     * (Kyocera n'écrit jamais de texte).
     */
    private static function isIdleMessage(int $code, int $severity, int $training, int $group, string $description, int $ricoh): bool {
        if ($description === '') {
            return $training !== 5 && (($code <= 0 && ($severity !== 3 || $group <= 0)) || ($code <= 2 && !in_array($severity, [3, 4], true)));
        }
        if (isset(self::getAlertCodes()[$code])) {
            return false;
        }
        if (in_array($ricoh, self::RICOH_IDLE, true)) {
            return true;   // Le numéro ne prête pas à confusion, même quand Ricoh dit la veille « critique ».
        }
        if ($severity === 3) {
            return false;
        }
        $text = rtrim((string) preg_replace('/\s+/u', ' ', mb_strtolower($description)), ' .');
        return in_array($text, self::IDLE_TEXTS, true)
            || preg_match('/^genuine hp (?!.*\bnot\b)[\p{L} ]{0,40}installed$/u', $text) === 1;
    }

    /** Un texte qui demande le technicien en toutes lettres (Toshiba), sans code ni niveau de formation pour le dire. */
    private static function asksTechnician(string $text): bool {
        return preg_match('/contact (?:the |your )?service technician|(?<!not )call (?:for )?service\b|(?:contacte[rz]|appele[rz]) (?:le |un |votre )(?:technicien|service\b)(?! informatique)/u', mb_strtolower($text)) === 1;
    }

    /** Un texte qui annonce l'entretien périodique (Toshiba), et non un entretien en cours ou terminé. */
    private static function asksPeriodicMaintenance(string $text): bool {
        $text = mb_strtolower($text);
        return preg_match('/periodic maintenance|(?:maintenance|entretien) p[ée]riodique/u', $text) === 1
            && preg_match('/complet|termin|finished|in progress|en cours|effectu|r[ée]initialis|\breset\b|\bnot\b|\b(?:dans|in) \d/u', $text) !== 1;
    }

    /**
     * Code 66.80.xx de HP (« 66.80.27 Erreur ») : panne du module de finition. HP le publie sous le code « autre », sans
     * niveau de formation : seul son numéro le dit. '' si le texte n'en porte pas (une adresse IP n'en est pas un).
     */
    private static function hpFinisherCode(string $text): string {
        return preg_match('/(?<![\w.])66\.80\.[0-9A-F]{1,2}(?!\w|\.\d)/i', $text, $m) === 1 ? strtoupper($m[0]) : '';
    }

    /**
     * Un message libre (code « autre ») qui demande un geste au client : « Charger Bac 2 », « Tray 2 empty », « Format
     * inattendu dans le bac 2 », « Bourrage papier », « Capot ouvert ». Un mot de panne ou de pièce, ou un appel au
     * technicien, l'emporte toujours : dans le doute, le message garde son alerte.
     *
     * @return string famille : paper, size, outfull, jam, open ; '' : autre chose
     */
    private static function gestureOf(string $text): string {
        $text = mb_strtolower($text);
        if (preg_match('/err(?:or|eur)|d[ée]faut|fault|\bfail|panne|d[ée]faill|malfunction|dysfonction|trouble|probl[eè]m|anomal|abnorm|defekt|defect|d[ée]fect|fehler|st[öo]rung|guasto|aver[ií]a|moteur|motor|\blift|[ée]l[ée]vat|sensor|capteur|d[ée]tecteur|roller|rouleau|\bunit|\bkit\b|clutch|embrayage|worn|\bus(?:é|ée|és|ées)\b|\blife\b|\bvie\b|replac|rempla|wechsel|austausch|cannot|can\'t|impossible|unable|techni|service|toner|encre|\bink\b|cartouche|cartridge|drum|tambour|staple|agraf|r[ée]cup|\bcall\b|appele|contact|overheat|surchauff|stopped|\blost\b|disconnect|d[ée]branch|\bsc ?-?\d{3}|\bc[- ]?[a-f\d]\d{3}|\be\d{3,6}-|\b\d{3}-\d{3}\b/u', $text) === 1) {
            return '';
        }
        $tray = '(?:papiers?|\bbacs?\b|magasin|tiroir|cassettes?|\bpaper\b|\btrays?\b|drawer|(?:papier)?fach\b|kassette|\bcarta\b|cassetto|\bpapel\b|bandeja|gaveta)';
        return match (true) {
            preg_match('/\bjam(?!ais)|mis-?feed|no paper (?:feed|fed|pick)|did not (?:load|feed)|paper stuck|bourrage|incident papier|coinc[ée]|stau\b|inceppa|atasco/u', $text) === 1 => 'jam',
            preg_match('/(?:\bdoors?\b|\bcovers?\b|capot|couvercle|\bportes?\b|trappe|panneau|klappe|abdeckung|sportello|coperchio|puerta|cubierta).{0,40}(?:\bopen|not closed|ouvert|offen|apert|abiert)|(?:\bopen|\bclose\b|ouvert|\bferme[rz]\b).{0,12}(?:\bdoors?\b|\bcovers?\b|capot|couvercle|porte|trappe)/u', $text) === 1 => 'open',
            preg_match('/(?:sortie|r[ée]ception|output|standard bin|ausgabe|uscita|salida).{0,30}(?:plein|\bfull\b|\bvoll|pien[oa]|llen[oa])|\boutput (?:bin|tray) full|\b(?:bac|plateau) (?:sup[ée]rieur|inf[ée]rieur|gauche|droit|interne) plein|\b(?:upper|lower|inner|left|right|top|rear) (?:bin|tray) (?:is )?full/u', $text) === 1 => 'outfull',
            preg_match('/(?:format|\bsize\b|\btype\b|größe|formato|tama[ñn]o).{0,30}(?:inattendu|unexpected|mismatch|incorrect|diff[ée]rent|falsch|errat|inesperad)|(?:unexpected|incorrect|wrong|mauvais) (?:paper )?(?:size|type|format)/u', $text) === 1 && preg_match('/' . $tray . '/u', $text) === 1 => 'size',
            preg_match('/\b(?:re)?charge[rz]\b|\bajoute[rz]\b|\bremplir\b|\bremplissez\b|\bload\b|\badd\b|(?:\binsert|\bins[ée]rer?z?|\binserire)\b.{0,12}\b(?:paper|papier|carta)\b(?! ?(?:tray|drawer|cassette))|\bre-?fill\b|einlegen|nachlegen|auff[üu]llen|caricare|aggiunge|\bcargue|\bcargar\b|a[ñn]ad[ae]/u', $text) === 1 && preg_match('/' . $tray . '/u', $text) === 1,
            preg_match('/' . $tray . '.{0,25}(?:\bvides?\b|\bempty\b|\bleer\b|vuot[oa]|vac[ií][oa])/u', $text) === 1,
            preg_match('/(?:plus de|manque de|pas de|\bno\b|out of|\bkein|sin|senza) (?:papier|paper|papel|carta)\b|\bpaper out\b|\bpapiers? [ée]puis|papier nachf[üu]llen|placer du papier|\bmanual(?:ly)? feed|alimentation manuelle/u', $text) === 1 => 'paper',
            default => '',
        };
    }

    /**
     * Une alerte de la table de l'imprimante, ramenée à ce que Print Gestion en fait. null : bruit (événement de
     * passage, veille, ligne vide), rien à historiser.
     *
     * @param array $alert  ligne envoyée par le script de sonde (sev, train, grp, grpi, loc, code, desc, age)
     * @param array $supply consommables de la même lecture, par index (pour nommer celui dont parle l'alerte)
     */
    public static function classifyAlert(array $alert, array $supplies = []): ?array {
        $raw_code = (int) ($alert['code'] ?? 0);
        $code     = self::SAME_CODES[$raw_code] ?? $raw_code;
        $severity = (int) ($alert['sev'] ?? 0);
        $training = (int) ($alert['train'] ?? 0);
        $group    = (int) ($alert['grp'] ?? 0);
        $gindex   = (int) ($alert['grpi'] ?? 0);
        $description = trim((string) ($alert['desc'] ?? ''));
        $ricoh = self::ricohMessage($description);
        $finisher = '';
        if (in_array($code, self::NOISE_CODES, true) || ($severity === 5 && !self::isLastingWarning($code, $group))
            || self::isIdleMessage($code, $severity, $training, $group, $description, $ricoh)) {
            return null;
        }
        $codes = self::getAlertCodes();
        [$category, $label, $family] = $codes[$code] ?? [null, '', 'other'];
        // Consommable dont parle l'alerte : sa ligne dans la même lecture ; un bac qui se remplit (classe 4) en est un de récupération.
        $supply = $group === 11 && isset($supplies[$gindex]) ? $supplies[$gindex] : [];
        $name   = trim((string) ($supply['desc'] ?? ''));
        $nature = $group === 11 || $category === null ? (self::supplyNature($name) ?: self::supplyNature($description)) : '';
        if ((int) ($supply['class'] ?? 0) === 4 && in_array($nature, ['', 'toner'], true)) {
            $nature = 'waste';
        }
        if ($group >= 30 && $group <= 33) {
            $nature = '';   // Finisseur : ni toner, ni tambour, ni bac de récupération de toner.
        }

        // Codes génériques (« vide », « plein », « fin de vie ») : le groupe dit de quoi il s'agit.
        if ($group === 8 && in_array($code, [12, 13], true)) {
            [$category, $label, $family] = $code === 13
                ? [self::CAT_INFO, __('Plus de papier', 'printgestion'), 'paper']
                : [self::CAT_INFO, __('Papier bientôt épuisé', 'printgestion'), 'paperlow'];
        } elseif ($group === 9 && in_array($code, [14, 15], true)) {
            [$category, $label, $family] = $code === 15
                ? [self::CAT_INFO, __('Bac de sortie plein', 'printgestion'), 'outfull']
                : [self::CAT_INFO, __('Bac de sortie presque plein', 'printgestion'), 'outnear'];
        } elseif ($family === 'offline') {
            // L'imprimante, ou une de ses parties, se dit en pause. Elle répond : le réseau n'y est pour rien.
            if ($group !== 5 && self::groupLabel($group) !== '') {
                $label = sprintf(__('%s : en pause', 'printgestion'), self::groupLabel($group));
            }
        } elseif ($group === 11 && (in_array($code, [14, 15], true) || ($nature === 'waste' && in_array($code, [12, 13], true)))) {
            // Bac de récupération : « vide » (12, 13) y veut dire qu'il n'a plus de place.
            [$category, $label, $family] = [self::CAT_MAINTENANCE, in_array($code, [13, 15], true) ? __('Bac de récupération plein', 'printgestion') : __('Bac de récupération presque plein', 'printgestion'), 'waste'];
        } elseif ($group === 11 && in_array($code, [12, 13], true) && in_array($nature, ['fuserkit', 'transferkit', 'maintenancekit', 'cleaning', 'feederkit'], true)) {
            // Kit « presque vide » ou « vide » : il arrive en fin de vie, aucune alerte toner ne le suit.
            [$category, $label, $family] = [
                self::CAT_MAINTENANCE,
                ($name !== '' ? $name : ($description !== '' ? $description : self::groupLabel($group))) . ' : ' . mb_strtolower($codes[$code === 13 ? 11 : 10][1]),
                'life',
            ];
        } elseif ($label !== '' && in_array($code, [9, 10, 11, 12, 13, 16, 17, 18], true)) {
            $what = $name !== '' ? $name : self::groupLabel($group);
            if ($what !== '') {
                $label = $what . ' : ' . mb_strtolower($label);
            }
            // Fin de vie d'un tambour ou d'un développeur : elle ne dit pas « entretien préventif en retard ».
            if ($family === 'life' && in_array($nature, ['drum', 'developer'], true)) {
                $family = $nature;
            }
        }
        // Un bac vide, dit comme un avertissement : l'imprimante sert encore sur les autres.
        if ($family === 'paper' && in_array($severity, self::WARNING_SEVERITIES, true)) {
            $label = __('Bac papier vide', 'printgestion');
        }
        if ($category === null) {
            // Code « autre » ou inconnu : la description de l'imprimante sert de libellé, le niveau de formation dit
            // qui doit intervenir, la sévérité si elle bloque.
            $category = $severity === 3 ? self::CAT_BLOCKING : self::CAT_INFO;
            $label    = $description !== '' ? $description : sprintf(__('Alerte %d de l\'imprimante', 'printgestion'), $code);
            // Pièce à remplacer ou bac à vider, dits par un code propre à la marque : un entretien, comme les codes
            // normalisés. L'imprimante demande un technicien (5) : l'intervention passe d'abord, sauf chez Ricoh, qui
            // met ce niveau à toutes ses pièces.
            $piece = in_array($nature, ['waste', 'drum', 'developer', 'fuserkit', 'transferkit', 'maintenancekit', 'cleaning', 'feederkit'], true);
            $finisher = self::hpFinisherCode($description);
            if ($finisher !== '') {
                [$category, $family] = [self::CAT_SERVICE, 'service'];
                $label = sprintf(__('Panne du module de finition (%s)', 'printgestion'), $finisher);
            } elseif (($training !== 5 && (($piece && self::saysReplace($description)) || self::asksPeriodicMaintenance($description)))
                || in_array($ricoh, self::RICOH_MAINTENANCE, true)
                || ($ricoh > 0 && !in_array($nature, ['toner', 'finisher'], true) && preg_match('/^(?:near replacing|replace(?:ment)?)\b/i', $description) === 1)) {
                $category = self::CAT_MAINTENANCE;
                $family   = in_array($nature, ['waste', 'drum', 'developer'], true) ? $nature : 'life';
            } elseif ($ricoh === 10002) {
                [$category, $label, $family] = [self::CAT_INFO, __('En pause, mais joignable', 'printgestion'), 'offline'];
            } elseif (in_array($ricoh, self::RICOH_BADGE, true)) {
                $category = self::CAT_INFO;
            } elseif ($nature !== 'toner' && self::asksTechnician($description)) {
                [$category, $family] = [self::CAT_SERVICE, 'service'];
            } else {
                $gesture = self::gestureOf($description);
                if (in_array($gesture, self::PAPER_FAMILIES, true) && $nature === '') {
                    [$category, $family] = [self::CAT_INFO, $gesture];
                } elseif (($severity === 3 || $training === 5) && in_array($gesture, self::JAM_FAMILIES, true)) {
                    [$category, $family] = [self::CAT_BLOCKING, $gesture];
                }
            }
        }
        // Niveau de formation « technicien » (fieldService) : l'imprimante demande une intervention, quel que soit
        // le code — sauf s'il s'agit d'un consommable ou d'un entretien, qui gardent leur nature, d'un geste du client
        // (papier, bourrage, capot), d'une pause, ou d'un message administratif Ricoh.
        if ($training === 5 && in_array($category, [self::CAT_BLOCKING, self::CAT_INFO], true)
            && !($severity !== 3 && in_array($ricoh, self::RICOH_ADMIN, true)) && !in_array($ricoh, self::RICOH_BADGE, true)
            && !in_array($family, [...self::PAPER_FAMILIES, ...self::JAM_FAMILIES, 'offline'], true)) {
            $category = self::CAT_SERVICE;
            $family   = 'service';
        }
        // Codes « autre » : une imprimante s'en sert pour tous ses messages. Chaque message est une situation à part.
        $signature = sprintf('A:%d:%d:%d:%d', $group, $gindex, $code, (int) ($alert['loc'] ?? 0));
        // Code appris depuis : la ligne ouverte par une version précédente portait aussi son message, ou l'autre code.
        $before = sprintf('A:%d:%d:%d:%d', $group, $gindex, $raw_code, (int) ($alert['loc'] ?? 0));
        $before = isset($codes[$code]) ? $before . ($description !== '' ? ':' . self::messageKey($description) : '') : '';
        return [
            'source'      => 'alert',
            'signature'   => $signature . (!isset($codes[$code]) && $description !== '' ? ':' . self::messageKey($description) : ''),
            'base'        => $signature,
            'before'      => $before,
            'category'    => $category,
            'family'      => $family,
            'code'        => $code,
            'alert_group' => $group,
            'severity'    => $severity,
            'training'    => $training,
            'ricoh'       => $ricoh,
            'finisher'    => $finisher,
            'location'    => (int) ($alert['loc'] ?? 0),
            'label'       => mb_substr($label, 0, 255),
            'description' => $description !== '' ? mb_substr($description, 0, 255) : null,
            'supply'      => $group === 11 ? $gindex : null,
            'supply_name' => $name,
            'supply_type' => (int) ($supply['type'] ?? 0),
            'age'         => isset($alert['age']) && is_numeric($alert['age']) ? max(0, (int) $alert['age']) : null,
        ];
    }

    /** Situations dites par l'état Host-Resources (octets en hexadécimal). */
    public static function classifyErrorBits(string $hex): array {
        $hex = strtolower(trim($hex));
        if ($hex === '' || preg_match('/^(?:[0-9a-f]{2})+$/', $hex) !== 1) {
            return [];
        }
        $bytes = array_map('hexdec', str_split($hex, 2));
        $out   = [];
        foreach (self::getErrorBits() as $name => [$byte, $mask, $category, $label, $family]) {
            if ((($bytes[$byte] ?? 0) & $mask) === 0) {
                continue;
            }
            $out[] = [
                'source'      => 'state',
                'signature'   => 'B:' . $name,
                'category'    => $category,
                'family'      => $family,
                'code'        => 0,
                'alert_group' => null,
                'severity'    => null,
                'training'    => null,
                'location'    => null,
                'label'       => $label,
                'description' => null,
                'supply'      => null,
                'age'         => null,
            ];
        }
        return $out;
    }

    /**
     * L'état d'erreur manque-t-il à cette lecture ? Il se perd parfois alors que le reste répond ; la sonde rend alors une
     * valeur vide. Vide avec une imprimante en marche : elle ne signale rien.
     */
    private static function isErrorsUnread(array $reading): bool {
        $errors = $reading['hr']['errors'] ?? null;
        return !is_string($errors) || ($errors === '' && in_array((int) ($reading['hr']['device'] ?? 0), [0, 5], true));
    }

    /**
     * L'imprimante est-elle en marche ? Au repos ou en impression, oui, même quand son état général n'est pas dit. Pas lu
     * cette fois : celui du relevé précédent ($reading['hr']['before']) s'il disait « en marche ».
     */
    private static function isRunning(array $reading): bool {
        $device = (int) ($reading['hr']['device'] ?? 0);
        if ($device < 2 && in_array((int) ($reading['hr']['before'] ?? 0), [2, 3], true)) {
            return true;
        }
        return in_array($device, [2, 3], true) || ($device !== 5 && in_array((int) ($reading['hr']['printer'] ?? 0), [3, 4], true));
    }

    /**
     * Depuis quand l'imprimante, arrêtée, demande une intervention par son état : la date déjà notée, ou maintenant ; null
     * si elle ne demande rien. État non lu cette fois : la date notée reste.
     *
     * @param ?array $state ligne de l'imprimante dans STATES (service_since, date_answer, hr_device)
     */
    public static function serviceSince(array $reading, ?array $state, int $now): ?string {
        $noted = (string) ($state['service_since'] ?? '');
        if (self::isErrorsUnread($reading)) {
            return $noted !== '' ? $noted : null;
        }
        $reading['hr']['before'] = $state['hr_device'] ?? null;
        if (!in_array('B:serviceRequested', array_column(self::classifyErrorBits($reading['hr']['errors']), 'signature'), true) || self::isRunning($reading)) {
            return null;
        }
        $answer = (int) strtotime((string) ($state['date_answer'] ?? ''));
        return $noted !== '' && $answer > $now - self::SERVICE_GAP ? $noted : date('Y-m-d H:i:s', $now);
    }

    /**
     * Ce que l'imprimante signale dans une lecture : ses alertes, puis ce que son état d'erreur ajoute et que les
     * alertes ne disaient pas déjà (même famille = même situation).
     *
     * « Intervention demandée » par l'état seul :
     *  - imprimante en marche : une information, avec sa propre signature (« …:info »). Des Konica le lèvent en veille ou
     *    pour un bac vide. L'arrêt est une autre ligne ; storeReading() la tient encore un relevé (heldStop()), pour qu'une
     *    imprimante qui alterne garde une seule alerte ;
     *  - arrêtée, ou état inconnu : une intervention, sauf si l'imprimante dit elle-même pourquoi : bourrage, capot, pièce
     *    absente, panne ou badge (chacun a sa propre règle), ou papier demandé pendant moins de SERVICE_HOLD secondes
     *    ($reading['service_age']). Un simple avertissement (« un bac vide ») ou un message inconnu n'explique rien ;
     *  - $explained rend alors la ligne écartée et ses causes : storeReading() garde celle qui était là avant elles.
     *
     * « En pause » (hors ligne) : écartée quand une cause est dite ; une information sinon. Arrêtée sur un consommable ou un
     * entretien critique, qui n'alertent pas toujours : un blocage « Imprimante à l'arrêt », comme avant la 1.0.6.
     */
    public static function interpret(array $reading, ?array &$explained = null): array {
        $explained = null;
        $supplies  = [];
        foreach ((array) ($reading['supplies'] ?? []) as $supply) {
            if (preg_match('/^1\.(\d+)$/', (string) ($supply['i'] ?? ''), $m)) {
                $supplies[(int) $m[1]] = $supply;
            }
        }
        $uptime   = (int) ($reading['uptime'] ?? 0);
        $events   = [];
        $families = [];
        foreach ((array) ($reading['alerts'] ?? []) as $alert) {
            if (!is_array($alert)) {
                continue;
            }
            $event = self::classifyAlert($alert, $supplies);
            if ($event === null || isset($events[$event['signature']])) {
                continue;
            }
            // Heure de l'alerte à zéro : l'imprimante ne la donne pas, la sonde rend alors son temps de marche entier.
            if ($event['age'] !== null && $uptime > 0 && $event['age'] >= $uptime - 1) {
                $event['age'] = null;
            }
            $events[$event['signature']] = $event;
            $families[$event['family']]  = true;
        }
        $bits    = array_column(self::classifyErrorBits((string) ($reading['hr']['errors'] ?? '')), null, 'signature');
        $running = self::isRunning($reading);

        // Ce qui explique l'arrêt.
        $paper = $stops = [];
        $fault = $badge = $blocked = $used = $ricoh_used = $paused = false;
        foreach ($events + $bits as $signature => $event) {
            $critical = $event['severity'] === 3 || $event['source'] === 'state' || in_array($event['family'], self::JAM_FAMILIES, true);
            $ricoh    = (int) ($event['ricoh'] ?? 0) > 0 && $event['severity'] === 3;
            if ($ricoh && in_array($event['ricoh'], self::RICOH_BADGE, true)) {
                $badge = true;
            } elseif ($ricoh && $event['family'] === 'offline') {
                $paused = true;
            } elseif ($event['category'] === self::CAT_SERVICE && $signature !== 'B:serviceRequested') {
                $fault = true;
            } elseif ($critical && $signature !== 'B:inputTrayEmpty' && in_array($event['family'], ['paper', 'manual', 'size', 'outfull'], true)) {
                $paper[] = $signature;
            } elseif ($critical && $event['category'] === self::CAT_BLOCKING) {
                $blocked = true;
                if ($ricoh || in_array($event['family'], ['jam', 'open', 'missing', 'tray', 'outtray'], true)) {
                    $stops[] = $signature;
                }
            } elseif ($ricoh || $signature === 'B:noToner' || ($event['severity'] === 3 && ($event['category'] === self::CAT_MAINTENANCE
                || in_array($event['code'], PluginPrintgestionAlert::SUPPLY_EMPTY_CODES, true)))) {
                $used       = true;
                $ricoh_used = $ricoh_used || $ricoh;
            }
        }
        $asked = false;
        if (isset($bits['B:serviceRequested'])) {
            $age = isset($reading['service_age']) ? max(0, (int) $reading['service_age']) : null;
            if ($running) {
                $bits['B:serviceRequested']['category'] = self::CAT_INFO;
            } elseif ($fault || $badge || $ricoh_used || $paused) {
                $asked = $ricoh_used && !$fault && !$badge;
                unset($bits['B:serviceRequested']);
            } elseif ($stops !== [] || ($paper !== [] && (int) $age < self::SERVICE_HOLD - self::READ_MARGIN)) {
                $same      = array_column(array_intersect_key($events + $bits, array_flip([...$stops, ...$paper])), 'family');
                $explained = ['event' => $bits['B:serviceRequested'], 'causes' => array_filter($events + $bits, static fn(array $e): bool => in_array($e['family'], $same, true))];
                unset($bits['B:serviceRequested']);
            } else {
                $bits['B:serviceRequested']['age'] = $age;
                if ($paper !== []) {
                    $bits['B:serviceRequested']['label'] = __('Intervention demandée depuis plus de 48 h', 'printgestion');
                }
            }
        }
        $offline = isset($bits['B:offline']) || isset($families['offline']);
        if ($offline && ($fault || $badge || $blocked || $paper !== [] || ($used && !$running))) {
            unset($bits['B:offline']);
            $events = array_filter($events, static fn(array $e): bool => $e['family'] !== 'offline');
        }
        if ($used && !$running && ($offline || $asked) && !$fault && !$badge && !$blocked && !isset($bits['B:serviceRequested'])) {
            $events['B:stopped'] = ['source' => 'state', 'signature' => 'B:stopped', 'category' => self::CAT_BLOCKING, 'family' => 'stopped', 'code' => 0,
                'alert_group' => null, 'severity' => null, 'training' => null, 'location' => null, 'label' => __('Imprimante à l\'arrêt', 'printgestion'),
                'description' => null, 'supply' => null, 'age' => null, 'before' => 'B:offline'];
        }

        // Papier : une seule ligne quand l'état dit la même chose en moins précis.
        if (isset($families['paper']) || isset($bits['B:noPaper']) || isset($bits['B:inputTrayEmpty'])) {
            unset($bits['B:lowPaper']);
        }
        $no_paper = isset($bits['B:noPaper']);
        if ($no_paper) {
            unset($bits['B:inputTrayEmpty']);
            $bits['B:noPaper']['before'] = ['B:inputTrayEmpty', 'B:inputTrayEmpty:info'];
        } elseif (isset($bits['B:inputTrayEmpty'])) {
            $bits['B:inputTrayEmpty']['before'] = ['B:inputTrayEmpty:info', 'B:noPaper'];
        }
        foreach ($bits as $signature => $event) {
            if (!isset($families[$event['family']])) {
                $events[$signature] = $event;
            }
        }
        $out = [];
        foreach ($events as $event) {
            if ($event['family'] === 'paper' && in_array($event['code'], [13, 808], true)) {
                if ($no_paper) {
                    $event['label'] = __('Plus de papier', 'printgestion');
                } elseif ($running && $event['severity'] !== 3) {
                    $event['label'] = __('Bac papier vide', 'printgestion');
                }
                // Jusqu'à la 1.0.5, l'information avait sa propre ligne : elle continue.
                $event['before'] = [...(array) $event['before'], $event['signature'] . ':info'];
            }
            if ($event['category'] === self::CAT_INFO && $event['signature'] === 'B:serviceRequested') {
                $event = ['signature' => $event['signature'] . ':info', 'base' => $event['signature'] . ':info', 'before' => ''] + $event;
            }
            $out[] = $event;
        }
        return $out;
    }

    // ── Imprimantes confiées à une sonde ──────────────────────────────────────

    /**
     * Imprimantes qu'une sonde doit relever : celles qu'elle suit déjà (couverture des tâches et plages, dernier
     * inventaire réseau) et celles des entités filles de ses plages (Agentalert::getScriptPrinters()), avec leur adresse et leurs identifiants SNMP — ceux que l'inventaire a retenus.
     *
     * Avec $max_age : seulement celles dont le dernier relevé (réussi ou non) date de plus de $max_age secondes, les
     * jamais lues puis les moins récemment lues d'abord, $limit au plus. Un passage lit ce qu'il peut, le suivant
     * reprend où il s'est arrêté : une sonde qui suit tout un site ne dépasse jamais son temps, et aucune imprimante
     * n'attend plus que les autres.
     *
     * @param ?bool $none vrai en sortie si la sonde ne suit aucune imprimante (rien à relever, jamais) ; faux si sa
     *                    couverture est encore inconnue (calcul en cours)
     */
    public static function getPrintersForProbe(int $agents_id, ?int $max_age = null, int $limit = 0, ?bool &$none = null): array {
        global $DB;

        $none = false;
        $ids  = array_keys(PluginPrintgestionAgentalert::getScriptPrinters($agents_id));
        if (empty($ids)) {
            $none = !PluginPrintgestionAgentalert::isCoverageUnknown();
            return [];
        }
        $printers = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['id', 'snmpcredentials_id'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => $chunk, 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $printers[(int) $row['id']] = (int) $row['snmpcredentials_id'];
            }
        }
        if (empty($printers)) {
            $none = true;
            return [];
        }
        $ips = self::loadIps(array_keys($printers));
        $printers = array_intersect_key($printers, $ips);
        if ($max_age !== null) {
            $read = [];
            foreach (array_chunk(array_keys($printers), 1000) as $chunk) {
                foreach ($DB->request(['SELECT' => ['printers_id', 'date_reading'], 'FROM' => self::STATES, 'WHERE' => ['printers_id' => $chunk]]) as $row) {
                    $read[(int) $row['printers_id']] = empty($row['date_reading']) ? 0 : (int) strtotime((string) $row['date_reading']);
                }
            }
            $cutoff = time() - max(0, $max_age);
            $due    = [];
            foreach (array_keys($printers) as $id) {
                $last = $read[$id] ?? 0;
                if ($last < $cutoff) {
                    $due[$id] = $last;
                }
            }
            asort($due);
            if ($limit > 0) {
                $due = array_slice($due, 0, $limit, true);
            }
            $printers = array_intersect_key($printers, $due);
            // Ordre du relevé : celui du roulement.
            $printers = array_replace(array_intersect_key($due, $printers), $printers);
        }
        $credentials = self::loadCredentials(array_values(array_unique(array_filter($printers))));
        $out = [];
        foreach ($printers as $id => $credential_id) {
            $out[] = ['id' => $id, 'ip' => $ips[$id]] + ($credentials[$credential_id] ?? []);
        }
        return $out;
    }

    /** Une imprimante suivie par la sonde, prête à lire (commandes à distance : test, capture), ou null. */
    public static function getProbePrinter(int $agents_id, int $printers_id): ?array {
        global $DB;

        if ($printers_id <= 0 || !isset(PluginPrintgestionAgentalert::getScriptPrinters($agents_id)[$printers_id])) {
            return null;
        }
        $row = $DB->request(['SELECT' => ['id', 'snmpcredentials_id'], 'FROM' => Printer::getTable(),
            'WHERE' => ['id' => $printers_id, 'is_deleted' => 0, 'is_template' => 0], 'LIMIT' => 1])->current();
        $ips = is_array($row) ? self::loadIps([$printers_id]) : [];
        if (!isset($ips[$printers_id])) {
            return null;
        }
        $credentials = self::loadCredentials(array_filter([(int) $row['snmpcredentials_id']]));
        return ['id' => $printers_id, 'ip' => $ips[$printers_id]] + ($credentials[(int) $row['snmpcredentials_id']] ?? []);
    }

    /** Première adresse IPv4 utilisable de chaque imprimante : printers_id => adresse. */
    private static function loadIps(array $printer_ids): array {
        global $DB;

        $ips = [];
        foreach (array_chunk(array_values($printer_ids), 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT' => ['mainitems_id', 'name'],
                'FROM'   => 'glpi_ipaddresses',
                'WHERE'  => ['mainitemtype' => Printer::class, 'mainitems_id' => $chunk, 'version' => 4, 'is_deleted' => 0],
                'ORDER'  => ['id'],
            ]) as $row) {
                $ip = trim((string) $row['name']);
                if (!isset($ips[(int) $row['mainitems_id']]) && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && $ip !== '127.0.0.1') {
                    $ips[(int) $row['mainitems_id']] = $ip;
                }
            }
        }
        return $ips;
    }

    /** Identifiants SNMP natifs de GLPI, déchiffrés, dans la forme qu'attend GLPI::Agent::SNMP::Live. */
    private static function loadCredentials(array $ids): array {
        global $DB;

        if (empty($ids)) {
            return [];
        }
        $key = new GLPIKey();
        $out = [];
        foreach ($DB->request(['FROM' => SNMPCredential::getTable(), 'WHERE' => ['id' => $ids]]) as $row) {
            $credential = new SNMPCredential();
            $credential->getFromResultSet($row);
            $version = $credential->getRealVersion();
            if ($version === '') {
                continue;
            }
            $entry = ['version' => $version];
            if ($version === '3') {
                $entry['username'] = (string) $row['username'];
                $auth = $credential->getAuthProtocol();
                $priv = $credential->getEncryption();
                if ($auth !== '') {
                    $entry['authprotocol'] = $auth;
                    $entry['authpassword'] = (string) $key->decrypt((string) $row['auth_passphrase']);
                }
                if ($priv !== '') {
                    $entry['privprotocol'] = $priv;
                    $entry['privpassword'] = (string) $key->decrypt((string) $row['priv_passphrase']);
                }
            } else {
                $entry['community'] = (string) $row['community'];
            }
            $out[(int) $row['id']] = $entry;
        }
        return $out;
    }

    // ── Réception d'un relevé ─────────────────────────────────────────────────

    /** Seuil « imprimante bloquée », en heures. */
    public static function getBlockHours(): int {
        $hours = (int) (PluginPrintgestionConfig::getInstance()->fields['printer_block_hours'] ?? self::DEFAULT_BLOCK_HOURS);
        return $hours > 0 ? min($hours, 720) : self::DEFAULT_BLOCK_HOURS;
    }

    /** Bourrage ou capot ouvert : délai avant l'alerte, en heures. */
    public static function getJamHours(): int {
        $hours = (int) (PluginPrintgestionConfig::getInstance()->fields['printer_jam_hours'] ?? self::DEFAULT_JAM_HOURS);
        return $hours > 0 ? min($hours, 720) : self::DEFAULT_JAM_HOURS;
    }

    /**
     * Relevé d'une sonde : chaque lecture est rangée (état courant, historique, consommables manquants à l'inventaire).
     * Une imprimante que la sonde ne suit pas, ou dont le numéro de série a changé (adresse IP réattribuée), est écartée.
     *
     * @return array ['printers' => int (lectures reçues), 'read' => int, 'refused' => int, 'skipped' => int (pas essayées : budget de temps)]
     */
    public static function receive(array $probe, array $readings): array {
        global $DB;

        $agents_id = (int) $probe['agents_id'];
        $allowed   = $agents_id > 0 ? PluginPrintgestionAgentalert::getScriptPrinters($agents_id) : [];
        $ids       = [];
        foreach ($readings as $reading) {
            $id = (int) ($reading['id'] ?? 0);
            if ($id > 0 && isset($allowed[$id])) {
                $ids[$id] = true;
            }
        }
        $printers = [];
        if (!empty($ids)) {
            foreach ($DB->request([
                'SELECT' => ['id', 'entities_id', 'is_recursive', 'serial'],
                'FROM'   => Printer::getTable(),
                'WHERE'  => ['id' => array_keys($ids), 'is_deleted' => 0, 'is_template' => 0],
            ]) as $row) {
                $printers[(int) $row['id']] = $row;
            }
        }
        // Préchargés pour tout le morceau (une requête chacun, au lieu de deux par imprimante) : l'état de chaque
        // imprimante et ses lignes ouvertes. Gros parc relevé toutes les heures : chaque requête compte.
        $hashes = PluginPrintgestionSchema::ensureLate();
        $states = [];
        $open   = [];
        if (!empty($printers)) {
            foreach ($DB->request(['SELECT' => $hashes ? ['id', 'printers_id', 'hr_device', 'supplies_hash', 'date_answer', 'service_since'] : ['id', 'printers_id', 'hr_device'], 'FROM' => self::STATES, 'WHERE' => ['printers_id' => array_keys($printers)]]) as $row) {
                $states[(int) $row['printers_id']] = $row;
            }
            foreach ($DB->request(['FROM' => self::EVENTS, 'WHERE' => ['printers_id' => array_keys($printers), 'date_end' => null]]) as $row) {
                $open[(int) $row['printers_id']][(string) $row['signature']] = $row;
            }
        }
        $seen    = [];
        $read    = 0;
        $refused = 0;
        $skipped = 0;
        $block   = self::getBlockHours();
        $jam     = self::getJamHours();
        foreach ($readings as $reading) {
            $id = (int) ($reading['id'] ?? 0);
            if (!isset($printers[$id]) || !is_array($reading)) {
                $refused++;
                continue;
            }
            // Pas essayée par la sonde (budget de temps du relevé dépassé) : rien de neuf sur l'imprimante. Ni son état
            // (« n'a pas répondu ») ni sa date de relevé ne bougent : ses erreurs et alertes restent affichées, et elle
            // passe en tête du relevé suivant au lieu de rester en fin de liste à chaque passage. Comptée comme reçue.
            if (self::isSkippedReading($reading)) {
                $skipped++;
                continue;
            }
            $printer = $printers[$id];
            $serial  = trim((string) ($reading['serial'] ?? ''));
            if (!empty($reading['ok']) && $serial !== '' && trim((string) $printer['serial']) !== ''
                && strcasecmp($serial, trim((string) $printer['serial'])) !== 0) {
                $reading = ['ok' => false, 'error' => sprintf(__('numéro de série lu %1$s au lieu de %2$s : adresse IP réattribuée ?', 'printgestion'), $serial, (string) $printer['serial'])];
            }
            try {
                // Consommables que l'agent ne range pas : rangés seulement quand la table de l'imprimante a changé.
                $supplies = (array) ($reading['supplies'] ?? []);
                $hash     = $hashes && !empty($reading['ok']) ? sha1((string) json_encode($supplies)) : null;
                // Avant l'état : une pièce rangée ici a son emplacement, les alertes toner la suivent.
                if (!empty($reading['ok']) && ($hash === null || $hash !== (string) ($states[$id]['supplies_hash'] ?? ''))) {
                    try {
                        PluginPrintgestionCartridgefill::apply($id, $supplies);
                    } catch (Throwable $e) {
                        $hash = null;   // à refaire au prochain relevé
                        PluginPrintgestionLogger::error('printerstatus', sprintf('Consommables de l\'imprimante %d non rangés.', $id), $e);
                    }
                }
                if ($hashes && !empty($reading['ok'])) {
                    $reading['service_since'] = self::serviceSince($reading, $states[$id] ?? null, time());
                }
                self::storeReading($printer, $agents_id, $reading, $block, $states[$id] ?? null, $open[$id] ?? [], $seen, $hash, $jam);
                if (!empty($reading['ok'])) {
                    $read++;
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('printerstatus', sprintf('Relevé d\'état de l\'imprimante %d non rangé.', $id), $e);
            }
        }
        // Lignes toujours signalées, sans rien de neuf : vues maintenant, en une requête par paquet.
        $now = date('Y-m-d H:i:s');
        foreach (array_chunk($seen, 500) as $chunk) {
            $DB->update(self::EVENTS, ['date_seen' => $now, 'agents_id' => $agents_id], ['id' => $chunk]);
        }
        return ['printers' => count($readings), 'read' => $read, 'refused' => $refused, 'skipped' => $skipped];
    }

    /**
     * Lecture que la sonde n'a pas faite faute de temps : drapeau « skipped » (scripts à venir), ou texte du budget
     * dépassé du script 3 (PluginPrintgestionLogger::SKIPPED_TEXT). Une imprimante essayée sans réponse n'en est pas une.
     */
    public static function isSkippedReading(array $reading): bool {
        if (!empty($reading['ok'])) {
            return false;
        }
        return !empty($reading['skipped'])
            || trim((string) ($reading['error'] ?? '')) === PluginPrintgestionLogger::SKIPPED_TEXT;
    }

    /**
     * Une lecture : l'état de l'imprimante (ligne mise à jour ou créée), puis ses lignes ouvertes — nouvelles, confirmées
     * (ajoutées à $seen, mises à jour ensemble par receive()), passées en alerte, ou refermées.
     */
    private static function storeReading(array $printer, int $agents_id, array $reading, int $block_hours, ?array $state_row, array $open, array &$seen, ?string $supplies_hash, int $jam_hours = self::DEFAULT_JAM_HOURS): void {
        global $DB;

        $id  = (int) $printer['id'];
        $now = date('Y-m-d H:i:s');
        $ok  = !empty($reading['ok']);
        $console = implode(' — ', array_slice(array_map(static fn($l) => trim((string) $l), (array) ($reading['console'] ?? [])), 0, 6));
        $state = [
            'printers_id'  => $id,
            'entities_id'  => (int) $printer['entities_id'],
            'is_recursive' => (int) $printer['is_recursive'],
            'agents_id'    => $agents_id,
            'date_reading' => $now,
            'answered'     => $ok ? 1 : 0,
            'error'        => $ok ? null : mb_substr(trim((string) ($reading['error'] ?? '')), 0, 255),
            'date_mod'     => $now,
        ];
        if ($ok) {
            $state += [
                'date_answer' => $now,
                'hr_printer'  => isset($reading['hr']['printer']) ? (int) $reading['hr']['printer'] : null,
                'hr_device'   => isset($reading['hr']['device']) ? (int) $reading['hr']['device'] : null,
                'hr_errors'   => isset($reading['hr']['errors']) ? mb_substr((string) $reading['hr']['errors'], 0, 16) : null,
                'console'     => $console !== '' ? mb_substr($console, 0, 500) : null,
            ];
        }
        if ($supplies_hash !== null) {
            $state['supplies_hash'] = $supplies_hash;
        }
        if ($ok && array_key_exists('service_since', $reading)) {
            $state['service_since'] = $reading['service_since'];
            if ($reading['service_since'] !== null) {
                $reading['service_age'] = time() - (int) strtotime((string) $reading['service_since']);
            }
        }
        if ($state_row !== null) {
            $DB->update(self::STATES, $state, ['id' => (int) $state_row['id']]);
        } else {
            $DB->updateOrInsert(self::STATES, $state, ['printers_id' => $id]);
        }
        if (!$ok) {
            // Imprimante muette : on ne sait rien de neuf, ses lignes ouvertes restent ouvertes.
            return;
        }

        $current = [];
        if (is_array($reading['hr'] ?? null)) {
            $reading['hr']['before'] = $state_row['hr_device'] ?? null;
        }
        $device  = (int) ($reading['hr']['device'] ?? 0);
        $stopped = $device === 5 || (int) ($state_row['hr_device'] ?? 0) === 5;
        foreach (self::interpret($reading, $explained) as $event) {
            if ($stopped) {
                $event = self::heldStop($event, $open, $device === 5);
            }
            $current[$event['signature']] = $event;
        }
        $kept = $explained !== null && !isset($current['B:serviceRequested']) ? self::keptRequest($explained, $open, !empty($state_row['service_since'])) : null;
        if ($kept !== null) {
            $current[$kept['signature']] = $kept;
        }
        $tracked = null;
        foreach ($current as $signature => $event) {
            $event = self::settleOrphan($event, $id, $tracked);
            // Ligne ouverte avant que les messages d'un même code soient distingués : le même message garde sa ligne.
            $base = (string) ($event['base'] ?? $signature);
            if ($base !== $signature && !isset($open[$signature]) && isset($open[$base])
                && $signature === $base . ':' . self::messageKey((string) ($open[$base]['description'] ?? ''))) {
                $DB->update(self::EVENTS, ['signature' => $signature], ['id' => (int) $open[$base]['id']]);
                $open[$signature] = $open[$base];
                unset($open[$base]);
            }
            // Ligne ouverte avant que ce code soit connu : elle garde son début, son alerte et son « Solutionné ». Dite par
            // l'état seul, un « bac vide » solutionné ne devient pas « plus de papier » : c'est une situation neuve.
            foreach (array_filter((array) ($event['before'] ?? '')) as $before) {
                if ($before !== $signature && !isset($open[$signature]) && isset($open[$before]) && !isset($current[$before])
                    && ($before !== 'B:offline' || (string) $open[$before]['category'] === self::CAT_BLOCKING)   // jamais le début d'une pause
                    && ($event['source'] !== 'state' || empty($open[$before]['date_solved']) || (string) $open[$before]['label'] === (string) $event['label'])) {
                    $DB->update(self::EVENTS, ['signature' => $signature], ['id' => (int) $open[$before]['id']]);
                    $open[$signature] = $open[$before];
                    unset($open[$before]);
                }
            }
            $hours = in_array($event['family'], self::JAM_FAMILIES, true) ? $jam_hours : $block_hours;
            if (isset($open[$signature])) {
                $row   = $open[$signature];
                if (empty($reading['supplies']) && $event['category'] === self::CAT_SUPPLY && (string) $row['category'] === self::CAT_MAINTENANCE) {
                    // Table des consommables illisible cette fois : l'alerte ne dit plus de quelle pièce elle parle, la
                    // ligne garde la nature déjà comprise.
                    $event = ['category' => self::CAT_MAINTENANCE, 'label' => (string) $row['label']] + $event;
                }
                $alert = self::shouldAlert($event['category'], (string) $row['date_begin'], $hours, $id, $event, $tracked);
                // Nature mieux comprise depuis (mise à jour du plugin), ou libellé précisé : la ligne suit. Devenue une
                // simple information, un entretien déjà suivi par son niveau ou un blocage récent, elle n'est plus une alerte.
                if (empty($row['date_solved'])
                    && ((string) $row['category'] !== $event['category'] || (string) $row['label'] !== (string) $event['label'])) {
                    $change = array_intersect_key($event, array_flip(['category', 'severity', 'training', 'label', 'description']));
                    if (!$alert && ($event['category'] !== self::CAT_BLOCKING || (string) $row['category'] === self::CAT_SERVICE)) {
                        $change['date_alert'] = null;
                    }
                    $DB->update(self::EVENTS, $change, ['id' => (int) $row['id']]);
                }
                if (empty($row['date_alert']) && empty($row['date_solved']) && $alert && empty($event['held'])) {
                    $DB->update(self::EVENTS, ['date_seen' => $now, 'agents_id' => $agents_id, 'date_alert' => $now], ['id' => (int) $row['id']]);
                } else {
                    $seen[] = (int) $row['id'];
                }
                unset($open[$signature]);
                continue;
            }
            // Début : l'heure que donne l'imprimante (son horloge de démarrage), sinon maintenant.
            $begin = $event['age'] !== null && $event['age'] < 400 * DAY_TIMESTAMP ? date('Y-m-d H:i:s', time() - $event['age']) : $now;
            $DB->insert(self::EVENTS, [
                'printers_id'  => $id,
                'entities_id'  => (int) $printer['entities_id'],
                'is_recursive' => (int) $printer['is_recursive'],
                'agents_id'    => $agents_id,
                'signature'    => $signature,
                'source'       => $event['source'],
                'category'     => $event['category'],
                'code'         => (int) $event['code'],
                'alert_group'  => $event['alert_group'],
                'severity'     => $event['severity'],
                'training'     => $event['training'],
                'location'     => $event['location'],
                'label'        => $event['label'],
                'description'  => $event['description'],
                'console'      => $console !== '' ? mb_substr($console, 0, 255) : null,
                'date_begin'   => $begin,
                'date_seen'    => $now,
                'date_alert'   => self::shouldAlert($event['category'], $begin, $hours, $id, $event, $tracked) ? $now : null,
            ]);
        }
        // Ce que l'imprimante ne signale plus : fermé, avec sa durée.
        $unread = self::isErrorsUnread($reading);
        foreach ($open as $row) {
            if ($unread && str_starts_with((string) $row['signature'], 'B:')) {
                continue;   // État non lu cette fois : on ne sait pas, la ligne reste ouverte.
            }
            $DB->update(self::EVENTS, ['date_end' => $now, 'date_seen' => $now], ['id' => (int) $row['id']]);
        }
    }

    /**
     * « Intervention demandée » en marche (« …:info ») alors que la ligne d'arrêt est ouverte, et que l'imprimante était
     * arrêtée au relevé précédent : cette ligne continue, avec son début, son alerte et son « Solutionné ». Un seul relevé
     * en marche ne la ferme pas. Rien n'est créé ici, et une imprimante qui remarche (« held ») ne passe pas en alerte.
     */
    private static function heldStop(array $event, array $open, bool $still_stopped): array {
        if (!str_ends_with((string) $event['signature'], ':info')) {
            return $event;
        }
        $stop = substr((string) $event['signature'], 0, -5);
        if (!isset($open[$stop])) {
            return $event;
        }
        return ['signature' => $stop, 'base' => $stop, 'category' => (string) $open[$stop]['category'], 'label' => (string) $open[$stop]['label'],
            'held' => !$still_stopped] + $event;
    }

    /**
     * « Intervention demandée » que l'imprimante explique maintenant (capot, papier…), alors que sa ligne est déjà ouverte :
     * elle continue si elle était là avant ces causes — une panne ne disparaît pas parce qu'un technicien ouvre le capot —
     * si elle dure déjà depuis 48 h, ou si elle est solutionnée, pour ne pas revenir en ligne neuve. Sinon elle n'était
     * qu'une conséquence : null.
     *
     * @param bool $noted la demande était déjà là au relevé précédent : une cause ouverte à côté d'elle ne l'expliquait pas
     */
    private static function keptRequest(array $explained, array $open, bool $noted): ?array {
        $row = $open['B:serviceRequested'] ?? null;
        if ($row === null) {
            return null;
        }
        $first = time();
        foreach ($explained['causes'] as $signature => $cause) {
            $begin = time() - (int) ($cause['age'] ?? 0);
            foreach ([$signature, ...array_filter((array) ($cause['before'] ?? ''))] as $known) {
                if (isset($open[$known])) {
                    $begin = $noted ? time() : (int) strtotime((string) $open[$known]['date_begin']);
                    break;
                }
            }
            $first = min($first, $begin);
        }
        $first = max($first, time() - self::SERVICE_HOLD + self::READ_MARGIN + 1);
        return !empty($row['date_solved']) || (int) strtotime((string) $row['date_begin']) < $first
            ? ['category' => (string) $row['category'], 'label' => (string) $row['label']] + $explained['event']
            : null;
    }

    /** Emplacements de l'imprimante : nom => niveau chiffré ou non. Lus une fois par relevé. */
    private static function loadTracked(int $printers_id, ?array &$tracked): array {
        if ($tracked === null) {
            $tracked = [];
            foreach (PluginPrintgestionSnmpadapter::getLevels([$printers_id])[$printers_id] ?? [] as $property => $level) {
                $tracked[mb_strtolower((string) $property)] = !empty($level['usable']);
            }
        }
        return $tracked;
    }

    /**
     * Tambour ou développeur « vide » ou « presque vide » : les alertes toner le disent sur son emplacement. Sans
     * emplacement, rien ne le dirait : c'est un entretien, avec son alerte. L'emplacement arrive ensuite : la ligne
     * redevient un consommable au relevé suivant.
     */
    private static function settleOrphan(array $event, int $printers_id, ?array &$tracked): array {
        if ($event['category'] !== self::CAT_SUPPLY || !in_array((int) ($event['code'] ?? 0), [12, 13], true)
            // Toner et tambour en une seule cartouche, déclarée « toner » : les alertes toner la suivent.
            || in_array((int) ($event['supply_type'] ?? 0), [3, 5, 6, 21], true)
            || !in_array(self::supplyNature((string) ($event['supply_name'] ?? '') ?: (string) ($event['description'] ?? '')), ['drum', 'developer'], true)
            || PluginPrintgestionAlert::matchEventSlot($event, array_keys(self::loadTracked($printers_id, $tracked))) !== null) {
            return $event;
        }
        return ['category' => self::CAT_MAINTENANCE, 'orphan' => true] + $event;
    }

    /**
     * Faut-il en faire une alerte ? Intervention : oui. Entretien : oui, sauf si le niveau de ce consommable est déjà
     * suivi par les alertes toner. Blocage : au-delà du délai ($block_hours, celui de sa famille). Le reste : non.
     */
    private static function shouldAlert(string $category, string $begin, int $block_hours, int $printers_id, array $event, ?array &$tracked): bool {
        if ($category === self::CAT_SERVICE) {
            return true;
        }
        if ($category === self::CAT_BLOCKING) {
            return $begin !== '' && strtotime($begin) <= time() - $block_hours * HOUR_TIMESTAMP + self::READ_MARGIN;
        }
        if ($category !== self::CAT_MAINTENANCE) {
            return false;
        }
        if (!empty($event['orphan'])) {
            return true;
        }
        self::loadTracked($printers_id, $tracked);
        // État général de l'imprimante (« entretien préventif en retard ») : il ne parle d'aucun consommable suivi.
        if (($event['source'] ?? '') === 'state') {
            return true;
        }
        // Niveau chiffré déjà suivi pour ce consommable : les alertes toner s'en chargent.
        $needle = match ((string) ($event['family'] ?? '')) {
            'waste'     => 'wastetoner',
            'drum'      => 'drum',
            'developer' => 'developer',
            default     => '',
        };
        if ($needle === '' && ($event['description'] ?? '') !== null) {
            $nature = self::supplyNature((string) $event['label']) ?: self::supplyNature((string) ($event['description'] ?? ''));
            $needle = match ($nature) {
                'waste'                                                           => 'wastetoner',
                'drum', 'developer', 'fuserkit', 'transferkit', 'maintenancekit' => $nature,
                default                                                           => '',
            };
        }
        if ($needle === '' || !self::isTracked($needle, $event, $tracked)) {
            return true;
        }
        // Suivi, mais l'imprimante s'arrête dessus avec un code propre à la marque : un niveau encore haut n'alerterait
        // jamais. Même délai qu'un blocage.
        return (int) ($event['severity'] ?? 0) === 3 && !isset(self::getAlertCodes()[(int) ($event['code'] ?? 0)])
            && self::shouldAlert(self::CAT_BLOCKING, $begin, $block_hours, $printers_id, $event, $tracked);
    }

    /**
     * Ce consommable est-il suivi par un niveau chiffré ? Tambour et développeur : celui de la même couleur ; couleur
     * inconnue, seulement si tous ceux de l'imprimante sont chiffrés.
     *
     * @param array $levels emplacement => niveau chiffré ou non
     */
    private static function isTracked(string $needle, array $event, array $levels): bool {
        $slots = array_filter($levels, static fn(string $property): bool => str_starts_with($property, $needle), ARRAY_FILTER_USE_KEY);
        if (count($slots) > 1 && in_array($needle, ['drum', 'developer'], true)) {
            $color = PluginPrintgestionSnmpmapping::detectColor(implode(' ', [$event['supply_name'] ?? '', $event['label'] ?? '', $event['description'] ?? '']));
            if ($color === 'other') {
                return !in_array(false, $slots, true);
            }
            $slots = array_filter($slots, static fn(string $property): bool => PluginPrintgestionSnmpmapping::detectColor($property) === $color, ARRAY_FILTER_USE_KEY);
        }
        return in_array(true, $slots, true);
    }

    // ── Noms des clients, pour l'onglet Alertes ─────────────────────────────────

    /**
     * Noms complets d'entités (« Entité racine > Client »), en une requête : une par imprimante en alerte avant
     * (banc de 2 500 imprimantes : 193 en alerte, 194 requêtes pour l'onglet Alertes).
     *
     * @return array entities_id => nom complet
     */
    public static function getEntityNames(array $ids): array {
        global $DB;

        $out = [];
        foreach (array_chunk(array_values(array_unique(array_map('intval', $ids))), 1000) as $chunk) {
            foreach ($DB->request(['SELECT' => ['id', 'completename'], 'FROM' => Entity::getTable(), 'WHERE' => ['id' => $chunk]]) as $row) {
                $out[(int) $row['id']] = (string) $row['completename'];
            }
        }
        return $out;
    }

    /** Durée lisible : « 3 min », « 2 h 10 », « 4 j ». */
    public static function formatDuration(int $seconds): string {
        if ($seconds < HOUR_TIMESTAMP) {
            return sprintf(__('%d min', 'printgestion'), max(1, intdiv($seconds, 60)));
        }
        if ($seconds < DAY_TIMESTAMP) {
            $h = intdiv($seconds, HOUR_TIMESTAMP);
            $m = intdiv($seconds % HOUR_TIMESTAMP, 60);
            return $m > 0 ? sprintf(__('%1$d h %2$02d', 'printgestion'), $h, $m) : sprintf(__('%d h', 'printgestion'), $h);
        }
        return sprintf(__('%d j', 'printgestion'), intdiv($seconds, DAY_TIMESTAMP));
    }

    // ── « Solutionné » ────────────────────────────────────────────────────────

    /**
     * Critère « pas marquée solutionnée » (colonnes arrivées après la première publication de la 1.0.3 : rien à
     * restreindre tant qu'elles ne sont pas posées).
     */
    public static function notSolved(string $prefix = ''): array {
        return PluginPrintgestionSchema::ensureLate() ? [$prefix . 'date_solved' => null] : [];
    }

    public static function canSolveFor(Printer $printer): bool {
        return self::canViewFor($printer) && Session::haveRight(self::$rightname, UPDATE) && PluginPrintgestionSchema::ensureLate();
    }

    /**
     * « Solutionné » : les lignes choisies de l'imprimante, ou toutes celles en cours ($ids vide). Une information n'a rien à
     * solutionner : elle se ferme seule.
     *
     * @return int lignes marquées
     */
    public static function solve(int $printers_id, array $ids = []): int {
        global $DB;

        if ($printers_id <= 0 || !PluginPrintgestionSchema::ensureLate()) {
            return 0;
        }
        $where = ['printers_id' => $printers_id, 'date_end' => null, 'date_solved' => null, 'NOT' => ['category' => self::CAT_INFO]];
        if ($ids !== []) {
            $where['id'] = array_map('intval', $ids);
        }
        $count = countElementsInTable(self::EVENTS, $where);
        if ($count > 0) {
            $DB->update(self::EVENTS, ['date_solved' => date('Y-m-d H:i:s'), 'users_id_solved' => (int) Session::getLoginUserID()], $where);
        }
        return $count;
    }

    /** « Remettre en cours » : seulement une ligne que l'imprimante signale encore. */
    public static function reopen(int $printers_id, int $id): bool {
        global $DB;

        if ($printers_id <= 0 || $id <= 0 || !PluginPrintgestionSchema::ensureLate()) {
            return false;
        }
        $where = ['printers_id' => $printers_id, 'id' => $id, 'date_end' => null, 'NOT' => ['date_solved' => null]];
        return countElementsInTable(self::EVENTS, $where) > 0
            && (bool) $DB->update(self::EVENTS, ['date_solved' => null, 'users_id_solved' => 0], $where);
    }

    // ── Onglet de la fiche imprimante ─────────────────────────────────────────

    public static function canViewFor(Printer $printer): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('deploiement')
            && Session::haveRight(self::$rightname, READ)
            && $printer->canViewItem();
    }

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        global $DB;

        if (!$item instanceof Printer || (int) $item->getID() <= 0 || !self::canViewFor($item)) {
            return '';
        }
        $count = 0;
        if (!empty($_SESSION['glpishow_count_on_tabs']) && $DB->tableExists(self::EVENTS)) {
            $count = countElementsInTable(self::EVENTS, ['printers_id' => (int) $item->getID(), 'date_end' => null, 'NOT' => ['category' => [self::CAT_INFO]]] + self::notSolved());
        }
        return self::createTabEntry(self::getTypeName(), $count);
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        if (!$item instanceof Printer || !self::canViewFor($item)) {
            return false;
        }
        self::showForPrinter($item);
        return true;
    }

    /** Texte de l'état Host-Resources de l'imprimante ; arrêtée, c'est une panne seulement si elle en signale une ($fault). */
    private static function stateText(?array $state, bool $fault): array {
        if ($state === null || empty($state['date_answer'])) {
            return ['secondary', 'ti ti-question-mark', __('État jamais relevé', 'printgestion')];
        }
        if (empty($state['answered'])) {
            return ['secondary', 'ti ti-plug-off', __('Ne répond pas au dernier relevé', 'printgestion')];
        }
        $device = (int) ($state['hr_device'] ?? 0);
        $printer = (int) ($state['hr_printer'] ?? 0);
        return match (true) {
            $device === 5 && $fault => ['danger', 'ti ti-alert-octagon', __('En panne', 'printgestion')],
            $device === 5 => ['warning', 'ti ti-player-pause', __('À l\'arrêt', 'printgestion')],
            $device === 3 => ['warning', 'ti ti-alert-triangle', __('En alerte', 'printgestion')],
            $printer === 4 => ['success', 'ti ti-printer', __('En impression', 'printgestion')],
            $printer === 5 => ['success', 'ti ti-flame', __('Préchauffage', 'printgestion')],
            default => ['success', 'ti ti-circle-check', __('Prête', 'printgestion')],
        };
    }

    /**
     * État d'un lot d'imprimantes, en HTML court (icône, mot, nombre de situations en cours), lié à leur onglet
     * « Erreurs et alertes » : pour la fiche d'une sonde. Deux requêtes pour tout le lot.
     *
     * @return array printers_id => HTML
     */
    public static function getStateSummaries(array $printer_ids): array {
        global $DB;

        $ids = array_values(array_filter(array_map('intval', $printer_ids)));
        if (empty($ids) || !$DB->tableExists(self::STATES)) {
            return [];
        }
        $open   = [];
        $faults = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'category'],
            'FROM'   => self::EVENTS,
            'WHERE'  => ['printers_id' => $ids, 'date_end' => null, 'NOT' => ['category' => self::CAT_INFO]] + self::notSolved(),
        ]) as $row) {
            $open[(int) $row['printers_id']] = ($open[(int) $row['printers_id']] ?? 0) + 1;
            if ($row['category'] === self::CAT_SERVICE) {
                $faults[(int) $row['printers_id']] = true;
            }
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::STATES, 'WHERE' => ['printers_id' => $ids]]) as $state) {
            $pid = (int) $state['printers_id'];
            [$color, $icon, $text] = self::stateText($state, isset($faults[$pid]));
            $url = Printer::getFormURLWithID($pid) . '&forcetab=' . urlencode(self::class . '$1');
            $out[$pid] = "<a href='" . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . "' class='text-reset'><i class='" . htmlspecialchars($icon, ENT_QUOTES, 'UTF-8') . ' text-' . $color . " me-1'></i>"
                . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . (isset($open[$pid]) ? ' (' . (int) $open[$pid] . ')' : '') . '</a>';
        }
        return $out;
    }

    /**
     * Sous l'onglet natif « Cartouches » : ce que le relevé de la sonde y a ajouté, et ce que l'imprimante dit d'un
     * consommable affiché « WARNING » (l'agent écrit WARNING quand l'imprimante répond « inconnu »).
     */
    public static function renderCartridgeNote(Printer $printer): void {
        global $DB;

        if (!self::canViewFor($printer) || !$DB->tableExists(self::EVENTS)) {
            return;
        }
        $esc   = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $id    = (int) $printer->getID();
        $lines = [];
        // Les libellés que GLPI affiche dans le tableau juste au-dessus (« Corbeille », « Tambour Noir »…).
        $tags  = [];
        try {
            $tags = (new \Glpi\Inventory\Asset\Cartridge($printer))->knownTags();
        } catch (Throwable $e) {
            $tags = [];
        }
        $label = static fn(string $property): string => (string) ($tags[mb_strtolower($property)]['name'] ?? $property);
        $added = PluginPrintgestionCartridgefill::getForPrinter($id);
        if (!empty($added)) {
            $names = [];
            foreach ($added as $property => $row) {
                $names[] = $label((string) $property) . (!empty($row['description']) ? ' (' . $row['description'] . ')' : '');
            }
            $lines[] = "<i class='ti ti-plus me-1 text-muted'></i>" . $esc(sprintf(__('Ajouté par le relevé de la sonde, que l\'agent ne range pas : %s.', 'printgestion'), implode(', ', $names)));
        }
        $warning = [];
        foreach ($DB->request(['FROM' => 'glpi_printers_cartridgeinfos', 'WHERE' => ['printers_id' => $id, 'value' => 'WARNING']]) as $row) {
            $warning[] = $label((string) $row['property']);
        }
        if (!empty($warning)) {
            $said = [];
            foreach ($DB->request(['FROM' => self::EVENTS, 'WHERE' => ['printers_id' => $id, 'date_end' => null, 'category' => [self::CAT_MAINTENANCE, self::CAT_SUPPLY]] + self::notSolved()]) as $event) {
                $said[] = $event['label'] . ' ' . sprintf(__('depuis %s', 'printgestion'), self::formatDuration(time() - (int) strtotime((string) $event['date_begin'])));
            }
            $lines[] = "<i class='ti ti-help-circle me-1 text-muted'></i>" . $esc(sprintf(__('« WARNING » (%s) : l\'imprimante ne donne pas de niveau chiffré.', 'printgestion'), implode(', ', $warning))) . ' '
                . (empty($said)
                    ? $esc(__('Elle ne signale rien d\'autre pour l\'instant.', 'printgestion'))
                    : $esc(sprintf(__('Ce qu\'elle signale : %s.', 'printgestion'), implode(' ; ', $said))));
        }
        if (!empty($lines)) {
            echo "<div class='alert alert-info mt-3 mb-0 small'>" . implode('<br>', $lines) . "</div>";
        }
    }

    public static function showForPrinter(Printer $printer): void {
        global $DB;

        $esc = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $id  = (int) $printer->getID();
        $state = $DB->tableExists(self::STATES)
            ? ($DB->request(['FROM' => self::STATES, 'WHERE' => ['printers_id' => $id], 'LIMIT' => 1])->current() ?: null)
            : null;
        $events = [];
        if ($DB->tableExists(self::EVENTS)) {
            foreach ($DB->request([
                'FROM'  => self::EVENTS,
                'WHERE' => ['printers_id' => $id, 'date_begin' => ['>=', date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_TIMESTAMP)]],
                'ORDER' => ['date_begin DESC', 'id DESC'],
                'LIMIT' => 500,
            ]) as $row) {
                $events[] = $row;
            }
        }
        $open   = array_values(array_filter($events, static fn($e) => $e['date_end'] === null && empty($e['date_solved'])));
        $solved = count(array_filter($events, static fn($e) => !empty($e['date_solved'])));
        $manage = self::canSolveFor($printer);
        $todo   = count(array_filter($open, static fn($e) => $e['category'] !== self::CAT_INFO));
        [$color, $icon, $text] = self::stateText($state, in_array(self::CAT_SERVICE, array_column($open, 'category'), true));
        $order = [self::CAT_SERVICE => 0, self::CAT_MAINTENANCE => 1, self::CAT_BLOCKING => 2, self::CAT_SUPPLY => 3, self::CAT_INFO => 4];
        usort($open, static fn($a, $b) => ($order[$a['category']] ?? 9) <=> ($order[$b['category']] ?? 9));

        // Carte 1 : l'état, en une ligne, puis l'écran et la date du relevé.
        echo "<div class='card mb-3'><div class='card-body'>";
        echo "<div class='d-flex flex-wrap align-items-center gap-2'><i class='" . $esc($icon) . " text-" . $esc($color) . " fs-2'></i>"
            . "<span class='fs-3 fw-bold'>" . $esc($text) . "</span>";
        foreach ($open as $event) {
            if ($event['category'] === self::CAT_INFO) {
                continue;
            }
            [$label, $cicon, $ccolor] = self::getCategories()[$event['category']] ?? self::getCategories()[self::CAT_INFO];
            echo "<span class='badge bg-" . $esc($ccolor) . "-lt'><i class='" . $esc($cicon) . " me-1'></i>" . $esc($event['label'])
                . " · " . $esc(self::formatDuration(time() - (int) strtotime((string) $event['date_begin']))) . "</span>";
        }
        echo PluginPrintgestionUi::hint(sprintf(
            __('Relevé par la sonde, au rythme des relevés de l\'entité. Alerte tout de suite : panne, entretien dû. Alerte si ça dure : bourrage ou capot ouvert (%1$d h), autre blocage (%2$d h). Intervention demandée à cause du papier : après 48 h. Papier, pause, bac de sortie plein : une information, qui se ferme seule.', 'printgestion'),
            self::getJamHours(),
            self::getBlockHours()
        ));
        echo "</div>";
        if ($state !== null) {
            $line = [];
            if (!empty($state['console'])) {
                $line[] = "<span><i class='ti ti-device-desktop me-1 text-muted'></i><span class='font-monospace'>" . $esc($state['console']) . "</span></span>";
            }
            $when = !empty($state['date_reading']) ? Html::convDateTime((string) $state['date_reading']) : '—';
            $line[] = "<span class='text-muted'><i class='ti ti-clock me-1'></i>" . $esc(sprintf(__('Dernier relevé : %s', 'printgestion'), $when)) . "</span>";
            if (empty($state['answered']) && !empty($state['error'])) {
                $line[] = "<span class='text-muted small'>" . $esc($state['error']) . "</span>";
            }
            if ((int) $state['agents_id'] > 0) {
                $line[] = "<span class='text-muted'><i class='ti ti-plug-connected me-1'></i>" . $esc(Dropdown::getDropdownName(Agent::getTable(), (int) $state['agents_id'])) . "</span>";
            }
            echo "<div class='d-flex flex-wrap gap-3 mt-2'>" . implode('', $line) . "</div>";
        } else {
            echo "<p class='text-muted mb-0 mt-2'>" . $esc(__('Aucun relevé d\'état pour cette imprimante : sa sonde n\'a pas encore le script de sonde de la 1.0.3, ou elle n\'est suivie par aucune sonde.', 'printgestion')) . "</p>";
        }
        echo "</div></div>";

        // Carte 2 : l'historique, filtres en tête (en cours / tout, nature) ; une ligne solutionnée n'y est plus
        // affichée d'emblée, « Tout » ou « Solutionnées » la montrent.
        echo "<div class='card mb-3' id='pg-printer-events'><div class='card-header d-flex flex-wrap align-items-center gap-2'>"
            . "<h3 class='card-title mb-0'>" . $esc(sprintf(__('Historique (%d mois)', 'printgestion'), intdiv(self::RETENTION_DAYS, 30))) . "</h3>";
        echo "<div class='ms-auto d-flex flex-wrap gap-2'>";
        if ($manage && $todo > 1) {
            echo "<button type='button' class='btn btn-sm btn-outline-success' data-pg-ev-solve='all'><i class='ti ti-checks me-1'></i>"
                . $esc(sprintf(__('Tout solutionner (%d)', 'printgestion'), $todo)) . "</button>";
        }
        echo "<select class='form-select form-select-sm w-auto' data-pg-ev-filter='state'>"
            . ($solved > 0 ? "<option value='hide'>" . $esc(__('Sauf solutionnées', 'printgestion')) . "</option>" : '')
            . "<option value=''>" . $esc(__('Tout', 'printgestion')) . "</option>"
            . "<option value='open'>" . $esc(__('En cours', 'printgestion')) . "</option>"
            . "<option value='alert'>" . $esc(__('Alertes seulement', 'printgestion')) . "</option>"
            . ($solved > 0 ? "<option value='solved'>" . $esc(sprintf(__('Solutionnées (%d)', 'printgestion'), $solved)) . "</option>" : '') . "</select>";
        echo "<select class='form-select form-select-sm w-auto' data-pg-ev-filter='category'><option value=''>" . $esc(__('Toutes natures', 'printgestion')) . "</option>";
        foreach (self::getCategories() as $key => [$label]) {
            echo "<option value='" . $esc($key) . "'>" . $esc($label) . "</option>";
        }
        echo "</select></div></div><div class='card-body p-0'>";
        if (empty($events)) {
            echo "<p class='text-muted m-3'>" . $esc(__('Rien de signalé par l\'imprimante sur les douze derniers mois.', 'printgestion')) . "</p></div></div>";
            return;
        }
        echo "<div class='table-responsive'><table class='table table-sm table-hover align-middle mb-0'><thead><tr>"
            . "<th>" . $esc(__('Début', 'printgestion')) . "</th><th>" . $esc(__('Fin', 'printgestion')) . "</th><th>" . $esc(__('Durée', 'printgestion')) . "</th>"
            . "<th>" . $esc(__('Nature', 'printgestion')) . "</th><th>" . $esc(__('Situation', 'printgestion')) . "</th>"
            . "<th>" . $esc(__('Code', 'printgestion')) . "</th><th>" . $esc(__('Écran', 'printgestion')) . "</th>" . ($manage ? '<th></th>' : '') . "</tr></thead><tbody>";
        foreach ($events as $event) {
            [$label, $cicon, $ccolor] = self::getCategories()[$event['category']] ?? self::getCategories()[self::CAT_INFO];
            $begin = (int) strtotime((string) $event['date_begin']);
            $done  = !empty($event['date_solved']);
            $live  = $event['date_end'] === null;
            $end   = !$live ? (int) strtotime((string) $event['date_end']) : ($done ? (int) strtotime((string) $event['date_solved']) : time());
            // Fin : date donnée par l'imprimante, sinon « solutionné » (quand, par qui), sinon « en cours ».
            $fin   = !$live
                ? $esc(Html::convDateTime((string) $event['date_end']))
                : "<span class='badge bg-" . $esc($done ? 'success' : $ccolor) . "-lt'>" . $esc($done ? __('solutionné', 'printgestion') : __('en cours', 'printgestion')) . "</span>";
            if ($done) {
                $fin .= "<div class='text-muted small'><i class='ti ti-check me-1 text-success'></i>" . $esc((int) $event['users_id_solved'] > 0
                    ? sprintf(__('%1$s, par %2$s', 'printgestion'), Html::convDateTime((string) $event['date_solved']), getUserName((int) $event['users_id_solved']))
                    : Html::convDateTime((string) $event['date_solved'])) . "</div>";
            }
            $action = '';
            if ($manage && $live && ($done || $event['category'] !== self::CAT_INFO)) {
                $action = $done
                    ? "<button type='button' class='btn btn-sm btn-ghost-secondary' data-pg-ev-reopen='" . (int) $event['id'] . "' title='" . $esc(__('Remettre en cours', 'printgestion')) . "'><i class='ti ti-arrow-back-up'></i></button>"
                    : "<button type='button' class='btn btn-sm btn-outline-success text-nowrap' data-pg-ev-solve='" . (int) $event['id'] . "' title='" . $esc(__('Ne plus l\'afficher ni alerter, jusqu\'à ce que l\'imprimante cesse de le signaler puis le signale à nouveau', 'printgestion')) . "'><i class='ti ti-check me-1'></i>" . $esc(__('Solutionné', 'printgestion')) . "</button>";
            }
            $code  = (int) $event['code'] > 0 ? (string) (int) $event['code'] : '';
            if ((int) ($event['location'] ?? 0) > 0) {
                $code .= ($code !== '' ? ' · ' : '') . (int) $event['location'];
            }
            echo "<tr data-pg-ev-open='" . ($live && !$done ? '1' : '0') . "' data-pg-ev-solved='" . ($done ? '1' : '0') . "' data-pg-ev-alert='" . (empty($event['date_alert']) ? '0' : '1') . "' data-pg-ev-category='" . $esc($event['category']) . "'>"
                . "<td class='text-nowrap'>" . $esc(Html::convDateTime((string) $event['date_begin'])) . "</td>"
                . "<td class='text-nowrap'>" . $fin . "</td>"
                . "<td class='text-nowrap'>" . $esc(self::formatDuration(max(60, $end - $begin))) . "</td>"
                . "<td class='text-nowrap'><i class='" . $esc($cicon) . " text-" . $esc($ccolor) . " me-1'></i>" . $esc($label)
                . (!empty($event['date_alert']) ? " <i class='ti ti-bell-ringing text-" . $esc($ccolor) . "' title='" . $esc(__('Alerte', 'printgestion')) . "'></i>" : '') . "</td>"
                . "<td>" . $esc($event['label']) . (!empty($event['description']) && $event['description'] !== $event['label'] ? "<div class='text-muted small'>" . $esc($event['description']) . "</div>" : '') . "</td>"
                . "<td class='font-monospace small'>" . $esc($code) . "</td>"
                . "<td class='small text-muted'>" . $esc((string) ($event['console'] ?? '')) . "</td>"
                . ($manage ? "<td class='text-end'>" . $action . "</td>" : '') . "</tr>";
        }
        echo "</tbody></table></div><p class='text-muted m-3' data-pg-ev-empty style='display:none'>" . $esc(__('Rien à afficher avec ce filtre.', 'printgestion')) . "</p></div></div>";
        echo PluginPrintgestionUi::jsonData('pg-printer-events-config', [
            'url'     => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/printer_status_action.php',
            'printer' => $id,
            'all'     => __('Marquer solutionné tout ce qui est en cours sur cette imprimante ?', 'printgestion'),
            'error'   => __('Action impossible.', 'printgestion'),
        ], 'PG_EVENTS');
        echo <<<'JS'
<script>
(function () {
  var box = document.getElementById('pg-printer-events');
  var cfg = window.PG_EVENTS;
  if (!box || !cfg) { return; }
  box.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pg-ev-solve], [data-pg-ev-reopen]');
    if (!b || b.disabled) { return; }
    var solve = b.getAttribute('data-pg-ev-solve');
    if (solve === 'all' && !window.confirm(cfg.all)) { return; }
    var fd = new FormData();
    fd.append('kind', 'printer_error');
    fd.append('id', cfg.printer);
    fd.append('action', solve === 'all' ? 'solve_all' : (solve ? 'solve' : 'reopen'));
    fd.append('event', solve === 'all' ? 0 : (solve || b.getAttribute('data-pg-ev-reopen')));
    b.disabled = true;
    fetch(cfg.url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': typeof getAjaxCsrfToken === 'function' ? getAjaxCsrfToken() : '' } })
      .then(function (r) { return r.json(); })
      .then(function (res) { if (res && res.ok) { window.location.reload(); } else { b.disabled = false; window.alert((res && res.error) || cfg.error); } })
      .catch(function () { b.disabled = false; window.alert(cfg.error); });
  });
  var apply = function () {
    var state = box.querySelector('[data-pg-ev-filter="state"]').value;
    var cat = box.querySelector('[data-pg-ev-filter="category"]').value;
    var shown = 0;
    box.querySelectorAll('tbody tr').forEach(function (tr) {
      var solved = tr.getAttribute('data-pg-ev-solved') === '1';
      var show = (state === '' || (state === 'hide' && !solved) || (state === 'solved' && solved) || (state === 'open' && tr.getAttribute('data-pg-ev-open') === '1')
          || (state === 'alert' && !solved && tr.getAttribute('data-pg-ev-alert') === '1'))
        && (cat === '' || tr.getAttribute('data-pg-ev-category') === cat);
      tr.style.display = show ? '' : 'none';
      shown += show ? 1 : 0;
    });
    box.querySelector('[data-pg-ev-empty]').style.display = shown ? 'none' : '';
  };
  apply();
  box.querySelectorAll('[data-pg-ev-filter]').forEach(function (s) { s.addEventListener('change', apply); });
})();
</script>
JS;
    }

    // ── Entretien ─────────────────────────────────────────────────────────────

    /**
     * Tâche quotidienne (PluginPrintgestionReminder) : historique de plus de douze mois effacé, trois mois pour les
     * informations ; ligne ouverte que
     * l'imprimante ne confirme plus depuis une semaine (muette) fermée à sa dernière confirmation. Par paquets
     * (PluginPrintgestionPurge) : un rattrapage après une longue coupure ne bloque pas la table des relevés d'état.
     */
    public static function purge(): int {
        global $DB;

        if (!$DB->tableExists(self::EVENTS)) {
            return 0;
        }
        $closed = PluginPrintgestionPurge::updateInBatches(self::EVENTS, ['date_end' => new \Glpi\DBAL\QueryExpression($DB::quoteName('date_seen'))], [
            'date_end'  => null,
            'date_seen' => ['<', date('Y-m-d H:i:s', time() - self::STALE_OPEN_DAYS * DAY_TIMESTAMP)],
        ], 'printerstatus');
        return $closed + PluginPrintgestionPurge::deleteInBatches(self::EVENTS, [
            'date_end' => ['<', date('Y-m-d H:i:s', time() - self::RETENTION_DAYS * DAY_TIMESTAMP)],
        ], 'printerstatus') + PluginPrintgestionPurge::deleteInBatches(self::EVENTS, [
            'category' => self::CAT_INFO,
            'date_end' => ['<', date('Y-m-d H:i:s', time() - self::INFO_RETENTION_DAYS * DAY_TIMESTAMP)],
        ], 'printerstatus');
    }
}
