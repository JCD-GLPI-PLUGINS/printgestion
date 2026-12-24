<?php
/**
 * PluginPrintgestionAlert — calcul intelligent des alertes toner (Point 4).
 *
 * Vitesse de consommation basée sur fenêtre de 30 jours :
 *   vitesse = (level_t-30 - level_t) / 30
 *   jours_restants = level_t / vitesse
 *
 * Retourne le statut et déclenche les alertes quand seuils franchis.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionAlert extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_dashboard';

    const STATUS_OK       = 'ok';
    const STATUS_WATCH    = 'watch';
    const STATUS_CRITICAL = 'critical';

    static function getTypeName($nb = 0) {
        return _n('Alerte Print Gestion', 'Alertes Print Gestion', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_alerts';
        }
        return parent::getTable($classname);
    }

    /** Fenêtre de lissage de la cadence de pages par jour (vacances scolaires comprises). */
    const PAGES_RATE_DAYS = 28;

    /**
     * Relevés lus pour le calcul : les 160 derniers jours — la conservation des relevés avant le graphique des cartouches
     * (400 jours depuis) : le calcul reste celui d'avant, et ne lit pas une année de relevés pour chaque toner.
     */
    const READINGS_WINDOW_DAYS = 160;

    /** Imprimantes calculées par paquet (relevés, rendements, références) : mémoire bornée sur un gros parc. */
    const CHUNK_PRINTERS = 100;

    /** Hausse de niveau, en points, qui ouvre un nouveau cycle quand la configuration ne dit rien (detection_delta). */
    const DEFAULT_CYCLE_DELTA = 20;

    /**
     * Calcul d'estimation jours restants — approche FM Audit-like précise.
     *
     *   - cycle courant : depuis la dernière hausse ≥ detection_delta, ou depuis la dernière pose détectée ou confirmée
     *     si elle est plus récente (puce figée à 100 % : aucune hausse, la pose fait foi) ;
     *   - compteur du toner : noir → bw_pages, cyan / magenta / jaune → color_pages (total si l'imprimante ne sépare
     *     pas) ;
     *   - rendement : mesuré sur le cycle, sinon historique de CE toner, sinon moyenne des imprimantes du même modèle,
     *     sinon capacité de la cartouche, sinon défaut — mesurés sur le compteur de la cadence, jamais un autre ;
     *   - ce défaut ne donne jamais de jours restants : il ne sert qu'à repérer un niveau figé (onlyMeasuredDays()) ;
     *   - l'estimation vieillit : niveau en direct s'il est plus bas et plus récent que le dernier relevé, jours écoulés
     *     depuis ce relevé retirés, dernier rythme connu gardé quand les relevés s'arrêtent (et signalé).
     *
     * @param int    $level_live_snmp   Valeur SNMP live parsée
     * @param array  $readings          Tous les relevés stockés de ce toner (ASC par date)
     * @param string $toner_color       black / cyan / magenta / yellow / other
     * @param int    $default_yield     Yield par défaut (pages/cartouche entière)
     * @param float|null $historical_yield Yield du cycle précédent (pages/1%) ou null, quel que soit son compteur
     *                                  (remplacé par $options['historical'] quand il est donné)
     * @param int|null $capacity        Capacité de la cartouche sur ce modèle (pages, fichier fournisseur importé) ou
     *                                  null : passe avant le yield par défaut, tel quel pour chaque couleur
     * @param array  $options           'delta' (int), 'installed_at' (?string, pose la plus récente), 'historical'
     *                                  (compteur bw|color|total => pages par point), 'model' (compteur => ['yield',
     *                                  'cycles']), 'default_color_yield' (int, 0 = $default_yield), 'live_date'
     *                                  (?string, date du niveau en direct), 'seen_at' (?string, dernier inventaire),
     *                                  'live_counters' (compteurs du dernier inventaire : total_pages, bw_pages,
     *                                  color_pages), 'stale_days' (int, 0 = jamais signalé), 'now' (int, horodatage),
     *                                  'is_toner' (bool, false : tambour, développeur, kit, bac — jamais « figé »),
     *                                  'own_yield' (bool, $default_yield est saisi sur l'imprimante)
     */
    public static function computeRemainingPagesBased(
        int $level_live_snmp,
        array $readings,
        string $toner_color,
        int $default_yield,
        ?float $historical_yield = null,
        ?int $capacity = null,
        array $options = []
    ): array {
        $now        = (int) ($options['now'] ?? time());
        $stale_days = max(0, (int) ($options['stale_days'] ?? 0));
        $seen_ts    = !empty($options['seen_at']) ? strtotime((string) $options['seen_at']) : false;
        // Relevés arrêtés : le dernier inventaire réel, pas la date du dernier relevé gardé (un relevé n'est gardé que
        // si le niveau change, sa date ne dit pas que l'imprimante a été lue).
        $readings_age = ($stale_days > 0 && $seen_ts !== false && $seen_ts <= $now - $stale_days * 86400)
            ? (int) floor(($now - $seen_ts) / 86400)
            : null;

        if (empty($readings)) {
            return [
                'level'          => $level_live_snmp,
                'speed_per_day'  => 0.0,
                'days_remaining' => null,
                'is_estimate'    => $readings_age !== null,
                'readings_age'   => $readings_age,
            ];
        }

        // ── 1. Cycle courant : dernière hausse ≥ delta, ou dernière pose si elle est plus récente ──
        $delta           = max(1, (int) ($options['delta'] ?? self::DEFAULT_CYCLE_DELTA));
        $cycle_start_idx = 0;
        for ($i = count($readings) - 1; $i > 0; $i--) {
            if ((int) $readings[$i]['level_percent'] - (int) $readings[$i - 1]['level_percent'] >= $delta) {
                $cycle_start_idx = $i;
                break;
            }
        }
        // Pose sans relevé depuis (confirmée aujourd'hui) : les relevés sont ceux de l'ancienne cartouche, rien n'est
        // mesuré, le niveau en direct sert.
        $after_install = false;
        $installed_at  = (string) ($options['installed_at'] ?? '');
        if ($installed_at !== '') {
            $first = null;
            foreach ($readings as $i => $r) {
                if ((string) $r['reading_date'] >= $installed_at) {
                    $first = $i;
                    break;
                }
            }
            if ($first === null) {
                $after_install = true;
            } elseif ($first > $cycle_start_idx) {
                $cycle_start_idx = $first;
            }
        }
        $cycle = $after_install ? [] : array_slice($readings, $cycle_start_idx);

        // Relevés « niveau figé » (is_suspect) : compteurs fiables, niveau non. Ils servent à la
        // cadence de pages et aux pages imprimées depuis le dernier niveau fiable, pas au rendement.
        $reliable = array_values(array_filter($cycle, static fn(array $r) => empty($r['is_suspect'])));
        if (empty($reliable)) {
            $reliable = $cycle;
        }
        $latest_any = end($readings);
        $latest     = $after_install ? $latest_any : end($reliable);
        $level_now  = $after_install ? $level_live_snmp : (int) $latest['level_percent'];

        // ── 2. Compteur du toner : black/other → bw_pages ; cyan/magenta/yellow → color_pages ───
        $is_color_toner = in_array($toner_color, ['cyan', 'magenta', 'yellow'], true);
        $counter_key    = $is_color_toner ? 'color_pages' : 'bw_pages';
        $counter        = $is_color_toner ? 'color' : 'bw';

        $pages_now_cnt   = (int)($latest[$counter_key] ?? 0);
        $pages_now_total = (int)($latest['total_pages'] ?? 0);
        // Fallback : si le counter spécifique est 0 mais total > 0, on retombe sur total
        // (certaines imprimantes ne remontent pas split bw/color correctement)
        if ($pages_now_cnt === 0 && $pages_now_total > 0) {
            $pages_now_cnt = $pages_now_total;
            $counter       = 'total';
        }
        // Rendement d'un autre cycle : seulement mesuré sur ce compteur. Monochrome (aucune page couleur) : noir = total.
        $mono = !$is_color_toner && (int) ($latest['color_pages'] ?? 0) === 0;
        $pick = static function (array $by_counter) use ($counter, $mono) {
            if (isset($by_counter[$counter])) {
                return $by_counter[$counter];
            }
            if ($mono && in_array($counter, ['bw', 'total'], true)) {
                return $by_counter[$counter === 'bw' ? 'total' : 'bw'] ?? null;
            }
            return null;
        };

        // ── 3. Calcul du yield mesuré sur le cycle courant ───────────────
        // Baseline = premier relevé du cycle (juste après install), niveau le plus haut
        $baseline = reset($cycle);
        $yield_per_percent = 0.0;
        $yield_source      = 'default';
        $model_cycles      = null;

        if ($baseline) {
            $level_base    = (int)$baseline['level_percent'];
            $pages_base    = (int)($baseline[$counter_key] ?? 0);
            $pages_base_tt = (int)($baseline['total_pages'] ?? 0);
            if ($pages_base === 0 && $pages_base_tt > 0) {
                $pages_base = $pages_base_tt;
            }
            $delta_pct = $level_base - $level_now;
            $delta_pgs = $pages_now_cnt - $pages_base;
            if ($delta_pct >= 3 && $delta_pgs > 0) {
                $yield_per_percent = $delta_pgs / $delta_pct;
                $yield_source      = 'measured';
            }
        }

        // Fallback 1 : yield historique (cycles précédents de ce même toner, même compteur)
        if ($yield_per_percent <= 0) {
            $own = array_key_exists('historical', $options) ? $pick((array) $options['historical']) : $historical_yield;
            if ($own !== null && (float) $own > 0) {
                $yield_per_percent = (float) $own;
                $yield_source      = 'historical';
            }
        }

        // Fallback 2 : imprimante sans histoire propre — rendement moyen des imprimantes du même modèle, même toner et
        // même compteur (cycles mesurés en nombre suffisant, filtrés par l'appelant).
        if ($yield_per_percent <= 0 && !empty($options['model'])) {
            $model = $pick((array) $options['model']);
            if (is_array($model) && (float) ($model['yield'] ?? 0) > 0) {
                $yield_per_percent = (float) $model['yield'];
                $yield_source      = 'model';
                $model_cycles      = (int) ($model['cycles'] ?? 0);
            }
        }

        // Fallback 3 : capacité annoncée de CETTE cartouche sur ce modèle (consommables compatibles importés) : des
        // pages pour la cartouche entière, couleur comprise (le rendement fournisseur est donné par couleur).
        if ($yield_per_percent <= 0 && $capacity !== null && $capacity > 0) {
            $yield_per_percent = max(1.0, $capacity / 100.0);
            $yield_source      = 'capacity';
        }

        // Fallback 4 : yield configuré. Une cartouche couleur rend des pages couleur, comptées sur le compteur
        // couleur : son propre défaut (réglage), jamais le défaut noir multiplié.
        if ($yield_per_percent <= 0) {
            $color_default     = (int) ($options['default_color_yield'] ?? 0);
            $base_yield        = $is_color_toner && $color_default > 0 ? $color_default : $default_yield;
            $yield_per_percent = max(1.0, $base_yield / 100.0);
            $yield_source      = !empty($options['own_yield']) ? 'printer' : 'default';
        }

        // Niveau en direct plus bas et plus récent que le dernier relevé gardé : il fait foi (le relevé du jour n'est
        // pas encore pris, ou l'inventaire est passé depuis). Les pages imprimées entre-temps y sont déjà.
        $since_ts  = strtotime((string) $latest_any['reading_date']) ?: $now;
        $live_used = false;
        if ($after_install) {
            $since_ts = $now;
        } elseif ($level_live_snmp >= 0 && $level_live_snmp < $level_now) {
            $live_ts = !empty($options['live_date']) ? strtotime((string) $options['live_date']) : $now;
            if ($live_ts !== false && $live_ts > $since_ts) {
                $level_now = $level_live_snmp;
                $since_ts  = min($now, $live_ts);
                $live_used = true;
            }
        }

        // ── 4. Pages restantes ───────────────────────────────────────────
        $pages_remaining = $level_now * $yield_per_percent;

        // ── 5. Pages par jour lissées sur PAGES_RATE_DAYS (28) jours glissants : une semaine de
        //       vacances (écoles, mairies) ne fausse plus la cadence. Tous les relevés comptent,
        //       suspects compris, et la fenêtre dépasse le cycle courant (compteur de l'imprimante). ──
        $counter_of = static function (array $r) use ($counter_key): int {
            $specific = (int)($r[$counter_key] ?? 0);
            $total    = (int)($r['total_pages'] ?? 0);
            return ($specific === 0 && $total > 0) ? $total : $specific;
        };

        $pages_per_day = 0.0;
        $rate_days     = 0.0;   // Durée de relevés qui fonde la cadence (isReliable()).
        $cutoff_ts     = $now - (self::PAGES_RATE_DAYS * 86400);
        // Aucun relevé dans la fenêtre (relevés arrêtés) : la fenêtre se cale sur le dernier relevé, le dernier
        // rythme connu reste au lieu de tomber à zéro.
        $latest_ts = strtotime((string) $latest_any['reading_date']);
        if ($latest_ts !== false && $latest_ts <= $cutoff_ts) {
            $cutoff_ts = $latest_ts - (self::PAGES_RATE_DAYS * 86400);
        }
        $past_reading  = null;
        foreach ($readings as $r) {
            $ts = strtotime((string)$r['reading_date']);
            if ($ts !== false && $ts <= $cutoff_ts) {
                $past_reading = $r;
            }
        }
        // Moins de 28 jours d'historique : le plus ancien relevé disponible.
        if ($past_reading === null && count($readings) >= 2) {
            $past_reading = reset($readings);
        }

        $pages_last = $counter_of($latest_any);
        if ($past_reading && $past_reading !== $latest_any) {
            $pages_past = $counter_of($past_reading);
            $date_past  = strtotime((string)$past_reading['reading_date']);
            $date_now   = strtotime((string)$latest_any['reading_date']);
            if ($pages_last > $pages_past && $date_now > $date_past) {
                $days_elapsed  = max(1, ($date_now - $date_past) / 86400);
                $pages_per_day = ($pages_last - $pages_past) / $days_elapsed;
                $rate_days     = ($date_now - $date_past) / 86400;
            }
        }

        // Pages imprimées depuis le dernier niveau fiable (niveau figé) : déduites du restant.
        if (!$live_used && !$after_install) {
            $pages_remaining = max(0.0, $pages_remaining - max(0, $pages_last - $pages_now_cnt));
        }

        // Inventaire passé depuis le relevé (ou le niveau en direct) : un relevé n'est gardé que si le niveau change,
        // l'imprimante a pourtant été lue. Ce sont les pages imprimées depuis qui comptent, pas les jours — une
        // imprimante à l'arrêt trois semaines (vacances) ne perd rien. Sans inventaire depuis (relevés vraiment
        // arrêtés), les jours écoulés sont la seule mesure.
        if (!$after_install && $seen_ts !== false && $seen_ts > $since_ts) {
            if (!$live_used && !empty($options['live_counters'])) {
                $pages_inventory = $counter_of((array) $options['live_counters']);
                if ($pages_inventory > $pages_last) {
                    $pages_remaining = max(0.0, $pages_remaining - ($pages_inventory - $pages_last));
                }
            }
            $since_ts = min($now, $seen_ts);
        }

        // Niveau figé suspect, jugé ici avec le rendement de CETTE cartouche (mesuré, sinon historique, sinon
        // configuré) : pages imprimées depuis que le niveau n'a plus bougé, face à FROZEN_PERCENT_STEPS points de
        // cartouche. 1000 pages sans bouger : suspect ; 3 pages en un mois : non. Compteur de départ inconnu (0) ou
        // revenu en arrière (compteur remplacé) : jamais suspect, faute de savoir ce qui a été imprimé. Un niveau en
        // direct plus bas que le relevé : il bouge, il n'est pas figé.
        //   - un toner seulement : un kit, un tambour ou un développeur à 91 % ne bouge pas pendant des semaines ;
        //   - FROZEN_DAYS jours sans bouger : deux relevés ne disent rien ;
        //   - au-dessus de SAFETY_LEVEL : une cartouche presque vide reste à 1 % jusqu'au bout, et doit être commandée ;
        //   - une imprimante qui compte de 10 en 10 doit d'abord finir son palier (levelStep()) ;
        //   - rendement inconnu : FROZEN_UNKNOWN_YIELD pages par point au moins, le défaut de 50 accusait les grosses
        //     cartouches.
        $run_start = count($readings) - 1;
        while ($run_start > 0 && (int) $readings[$run_start - 1]['level_percent'] === (int) $latest_any['level_percent']) {
            $run_start--;
        }
        $pages_since   = $counter_of($readings[$run_start]);
        $frozen_pages  = ($pages_since > 0 && $pages_last > $pages_since) ? $pages_last - $pages_since : 0;
        $frozen_days   = (strtotime((string) $latest_any['reading_date']) - strtotime((string) $readings[$run_start]['reading_date'])) / 86400;
        $level_step    = self::levelStep($readings);
        $frozen_points = PluginPrintgestionTonerreading::FROZEN_PERCENT_STEPS + ($level_step > 1 ? 1.25 * $level_step : 0);
        $frozen_yield  = $yield_source === 'default' ? max((float) self::FROZEN_UNKNOWN_YIELD, $yield_per_percent) : $yield_per_percent;
        $level_suspect = !$live_used && $frozen_pages > 0
            && ($options['is_toner'] ?? true)
            && (int) $latest_any['level_percent'] > self::SAFETY_LEVEL
            && $frozen_days >= self::FROZEN_DAYS
            && $frozen_pages >= $frozen_points * $frozen_yield;

        $extra = [
            'counter'      => $counter,
            'model_cycles' => $model_cycles,
            'readings_age' => $readings_age,
            'live_used'    => $live_used,
            'rate_days'    => $rate_days,
        ];

        // ── 6. Jours restants ────────────────────────────────────────────
        // Guards : div 0 impossible ici (yield_per_percent >= 1 via max, pages_per_day > 0)
        // mais on vérifie explicitement par sécurité (configs invalides, edge cases).
        if ($pages_per_day <= 0 || $yield_per_percent <= 0) {
            return [
                'level'          => $level_now,
                'speed_per_day'  => 0.0,
                'days_remaining' => null,
                'is_estimate'    => $level_suspect || $readings_age !== null,
                'level_suspect'  => $level_suspect,
                'yield_source'   => $yield_source,
            ] + $extra;
        }

        // L'estimation vieillit : les jours passés depuis ce qui la fonde (dernier inventaire, sinon relevé ou niveau
        // en direct) sont retirés.
        $elapsed        = max(0, (int) floor(($now - $since_ts) / 86400));
        $days_remaining = max(0, (int)floor($pages_remaining / $pages_per_day) - $elapsed);

        return [
            'level'          => $level_now,
            'speed_per_day'  => $pages_per_day / $yield_per_percent,
            'days_remaining' => $days_remaining,
            'is_estimate'    => $yield_source !== 'measured' || $level_suspect || $readings_age !== null,
            'level_suspect'  => $level_suspect,
            'yield_source'   => $yield_source,
            'pages_per_day'  => $pages_per_day,
            'yield_per_pct'  => $yield_per_percent,
        ] + $extra;
    }

    /** Seuil « Critique sous X jours restants » par défaut (configuration). */
    const DEFAULT_DAYS_CRITICAL = 7;

    /** Estimation fiable : le pourcentage général n'est plus qu'un filet de sécurité, à ce niveau. */
    const SAFETY_LEVEL = 5;

    /** Jours de relevés à partir desquels l'estimation peut être crue ; avant, aucun jour restant n'est montré. */
    const RELIABLE_DAYS = 14;

    /** Jours sans bouger, l'imprimante imprimant, avant de dire un niveau « figé ». */
    const FROZEN_DAYS = 7;

    /** Pages par point supposées pour juger un niveau figé quand rien n'est connu : une cartouche de 30 000 pages. */
    const FROZEN_UNKNOWN_YIELD = 300;

    /**
     * Palier des niveaux de l'imprimante : 1 (au point près), ou 5, 10, 20, 25 quand tous ses relevés tombent dessus
     * (certaines marques comptent de 10 en 10). Un seul niveau vu jusqu'ici ne dit pas lequel : 10 au plus.
     */
    private static function levelStep(array $readings): int {
        $single = count(array_unique(array_map('intval', array_column($readings, 'level_percent')))) < 2;
        foreach ($single ? [10, 5] : [25, 20, 10, 5] as $step) {
            if (array_filter($readings, static fn(array $r): bool => (int) $r['level_percent'] % $step !== 0) === []) {
                return $step;
            }
        }
        return 1;
    }

    /**
     * Jours restants mesurés : au moins RELIABLE_DAYS jours de relevés, et un rendement connu pour ce consommable
     * (mesuré, cartouches précédentes, même modèle, capacité, ou saisi sur l'imprimante) — jamais le défaut général,
     * qui donnait « 4 jours » à un développeur à 91 %.
     */
    public static function isMeasured(array $computed): bool {
        return (float) ($computed['rate_days'] ?? 0) >= self::RELIABLE_DAYS
            && in_array((string) ($computed['yield_source'] ?? ''), ['measured', 'historical', 'model', 'capacity', 'printer'], true);
    }

    /** Avant d'être mesurés, les jours restants ne sont ni montrés ni jugés : le pourcentage décide seul. */
    public static function onlyMeasuredDays(array $computed): array {
        if (self::isMeasured($computed)) {
            return $computed;
        }
        return [
            'days_remaining' => null,
            'is_estimate'    => !empty($computed['level_suspect']) || ($computed['readings_age'] ?? null) !== null,
            'yield_source'   => 'pending',
        ] + $computed;
    }

    /**
     * Jours restants fiables : consommation mesurée sur CETTE imprimante (cartouche en cours, ou ses précédentes), sur
     * au moins RELIABLE_DAYS jours de relevés, niveau ni figé ni arrêté de remonter.
     */
    public static function isReliable(array $computed): bool {
        return ($computed['days_remaining'] ?? null) !== null
            && self::isMeasured($computed)
            && in_array((string) ($computed['yield_source'] ?? ''), ['measured', 'historical'], true)
            && empty($computed['level_suspect'])
            && ($computed['readings_age'] ?? null) === null;
    }

    /**
     * Pourcentage « Critique » à appliquer : 15 % durent un mois chez un client et un jour chez un autre. Celui de
     * l'imprimante ($own) est toujours respecté ; le général s'efface devant des jours restants fiables, sauf sous
     * SAFETY_LEVEL.
     */
    public static function levelThreshold(array $computed, int $general, ?int $own = null): int {
        if ($own !== null) {
            return $own;
        }
        return self::isReliable($computed) ? min($general, self::SAFETY_LEVEL) : $general;
    }

    /**
     * Classe un calcul en ok / watch / critical. Les deux façons d'alerter sont possibles ensemble : en pourcentage
     * (niveau sous X %, voir levelThreshold()) ou en jours restants estimés (sous X jours).
     *   - Critique : niveau <= $threshold_level %, OU jours restants <= $days_critical ;
     *   - À surveiller : jours restants <= $threshold_days.
     */
    public static function classify(array $computed, int $threshold_level, int $threshold_days, int $days_critical = self::DEFAULT_DAYS_CRITICAL): string {
        $level = (int)($computed['level'] ?? 0);
        $days  = $computed['days_remaining'];

        if ($level <= $threshold_level) {
            return self::STATUS_CRITICAL;
        }
        if ($days !== null && $days <= $days_critical) {
            return self::STATUS_CRITICAL;
        }

        // À surveiller : jours restants <= threshold_days
        if ($days !== null && $days <= $threshold_days) {
            return self::STATUS_WATCH;
        }

        return self::STATUS_OK;
    }

    /**
     * Bientôt à commander au seul pourcentage (réglage companion_level) : jours restants absents ou pas fiables, comme
     * les premières semaines d'une sonde. « À surveiller » à l'écran seulement : ni mail, ni demande automatique.
     */
    public static function isLowWithoutDays(array $computed, int $companion_level): bool {
        return $companion_level > 0
            && (int) ($computed['level'] ?? 0) <= $companion_level
            && !self::isReliable($computed);
    }

    /** État d'un toner que l'imprimante ne chiffre pas : presque vide (à surveiller) ou vide (critique). */
    const STATE_LOW   = 'low';
    const STATE_EMPTY = 'empty';

    /** Codes de la Printer-MIB (alertes « consommable ») qui disent vide, ou presque vide. */
    const SUPPLY_EMPTY_CODES = [13, 1101, 1102, 1103];
    const SUPPLY_LOW_CODES   = [12, 1104, 1105, 1106];

    /** État dit par une alerte « consommable » de l'imprimante (Printerstatus) : vide, presque vide, ou rien. */
    public static function supplyEventState(array $event): ?string {
        $code      = (int) ($event['code'] ?? 0);
        $signature = (string) ($event['signature'] ?? '');
        if (in_array($code, self::SUPPLY_EMPTY_CODES, true) || $signature === 'B:noToner') {
            return self::STATE_EMPTY;
        }
        if (in_array($code, self::SUPPLY_LOW_CODES, true) || $signature === 'B:lowToner') {
            return self::STATE_LOW;
        }
        return null;
    }

    /** Le plus grave de deux états (vide l'emporte sur presque vide). */
    public static function worstState(?string $a, ?string $b): ?string {
        return ($a === self::STATE_EMPTY || $b === self::STATE_EMPTY) ? self::STATE_EMPTY : ($a ?? $b);
    }

    /** Codes et signatures qui ne parlent que du toner (ou de l'encre), quel que soit le libellé. */
    const TONER_ONLY_CODES      = [1101, 1102, 1103, 1104, 1105, 1106];
    const TONER_ONLY_SIGNATURES = ['B:lowToner', 'B:noToner'];

    /**
     * Nature d'un emplacement ou d'une alerte : toner (toner, encre, cartouche de toner), tambour, développeur, autre.
     * Une alerte « vide » générique (codes 12, 13) n'est un toner que si son libellé le dit : une cartouche
     * d'agrafes, un bac ou un kit vide ne deviennent jamais un toner noir à commander.
     */
    private static function supplyKind(string $text, bool $is_property, bool $toner_code = false): string {
        $lower = mb_strtolower($text);
        if ($is_property) {
            return match (true) {
                str_starts_with($lower, 'drum')      => 'drum',
                str_starts_with($lower, 'developer') => 'developer',
                str_starts_with($lower, 'toner'), str_starts_with($lower, 'cartridge'), str_starts_with($lower, 'ink') => 'toner',
                default                              => 'other',
            };
        }
        $nature = PluginPrintgestionPrinterstatus::supplyNature($text);
        return match (true) {
            in_array($nature, ['waste', 'finisher'], true)      => 'other',
            in_array($nature, ['drum', 'developer'], true)      => $nature,
            $toner_code                                         => 'toner',
            (bool) preg_match('/roller|rouleau|paper|papier|tray|\bbac\b|finisher|finisseur/u', $lower) => 'other',
            $nature === 'toner'                                 => 'toner',
            default                                             => 'other',
        };
    }

    /** Emplacement de toner (toner, encre, cartouche) : ni tambour, ni développeur, ni bac, ni kit. */
    public static function isToner(string $property): bool {
        return self::supplyKind($property, true) === 'toner';
    }

    /**
     * Emplacement dont parle une alerte « consommable » de l'imprimante : même nature (toner, tambour, développeur) et
     * même couleur, lues dans son libellé ; couleur absente = le noir. Toner absent de l'inventaire : son nom
     * d'inventaire (tonerblack…), pour qu'il se commande comme les autres. null : rien à rattacher (bac de
     * récupération, tambour ou développeur que l'imprimante ne remonte pas).
     *
     * @param string[] $properties emplacements remontés par l'imprimante
     */
    public static function matchEventSlot(array $event, array $properties): ?string {
        $text       = trim((string) ($event['label'] ?? '') . ' ' . (string) ($event['description'] ?? ''));
        $toner_code = in_array((int) ($event['code'] ?? 0), self::TONER_ONLY_CODES, true)
            || in_array((string) ($event['signature'] ?? ''), self::TONER_ONLY_SIGNATURES, true);
        $kind = self::supplyKind($text, false, $toner_code);
        if ($kind === 'other') {
            return null;
        }
        $raw_color = PluginPrintgestionSnmpmapping::detectColor($text);
        if ($raw_color === 'other' && $kind === 'drum' && preg_match('/\bcolou?r\b|couleur|\bfarb|\bcolore\b/iu', $text) === 1) {
            return null;   // « Tambour couleur » : on ne sait pas lequel, et ce n'est pas le noir.
        }
        // Toner et tambour sans couleur dite : le noir. Développeur : sa couleur, ou aucune (développeur unique).
        $color = $raw_color === 'other' && $kind !== 'developer' ? 'black' : $raw_color;
        foreach ($properties as $property) {
            $property = (string) $property;
            if (self::supplyKind($property, true) !== $kind) {
                continue;
            }
            $slot_color = PluginPrintgestionSnmpmapping::detectColor($property);
            if (($slot_color === 'other' && $kind !== 'developer' ? 'black' : $slot_color) === $color) {
                return $property;
            }
        }
        if ($kind === 'developer' && $raw_color === 'other') {
            // Un seul développeur, nommé « developerblack » dans l'inventaire : c'est lui.
            $slots = array_values(array_filter($properties, static fn($property): bool => self::supplyKind((string) $property, true) === 'developer'));
            return count($slots) === 1 ? (string) $slots[0] : null;
        }
        return $kind === 'toner' ? 'toner' . $color : null;
    }

    /**
     * États des toners sans pourcentage d'une imprimante : « WARNING » remonté par l'inventaire (presque vide), et ses
     * alertes « consommable » ouvertes (vide, presque vide). Un emplacement chiffré n'en prend aucun : son pourcentage
     * fait foi.
     *
     * « WARNING » ne vaut « presque vide » que pour un toner. L'agent l'écrit quand l'imprimante répond « niveau
     * inconnu » (-2), ce que beaucoup de modèles répondent en permanence pour le bac de récupération, les tambours, le
     * développeur et les kits : ceux-là n'ont d'état que si l'imprimante signale quelque chose.
     *
     * @param array $levels emplacement => niveau lu (Snmpadapter::getLevels())
     * @param array $events alertes « consommable » ouvertes de l'imprimante
     * @return array emplacement => STATE_LOW | STATE_EMPTY
     */
    public static function slotStates(array $levels, array $events): array {
        $states = [];
        foreach ($levels as $property => $parsed) {
            if (empty($parsed['usable']) && ($parsed['type'] ?? '') === 'warning' && self::supplyKind((string) $property, true) === 'toner') {
                $states[(string) $property] = self::STATE_LOW;
            }
        }
        foreach ($events as $event) {
            $state    = self::supplyEventState($event);
            $property = $state !== null ? self::matchEventSlot($event, array_keys($levels)) : null;
            if ($property === null || !empty($levels[$property]['usable'])) {
                continue;
            }
            $states[$property] = self::worstState($states[$property] ?? null, $state);
        }
        return $states;
    }

    /** États des toners sans pourcentage de ces imprimantes, maintenant : printers_id => [emplacement => état]. */
    public static function currentSlotStates(array $printer_ids): array {
        $printer_ids = array_values(array_unique(array_map('intval', $printer_ids)));
        $levels      = PluginPrintgestionSnmpadapter::getLevels($printer_ids);
        $events      = self::loadSupplyEvents($printer_ids);
        $out         = [];
        foreach ($printer_ids as $pid) {
            $out[$pid] = self::slotStates($levels[$pid] ?? [], $events[$pid] ?? []);
        }
        return $out;
    }

    /** Alertes « consommable » ouvertes des imprimantes, vues récemment (une imprimante muette ne garde pas la sienne). */
    private static function loadSupplyEvents(array $printer_ids): array {
        global $DB;

        $table = PluginPrintgestionPrinterstatus::EVENTS;
        if (empty($printer_ids) || !$DB->tableExists($table)) {
            return [];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'code', 'signature', 'label', 'description'],
            'FROM'   => $table,
            'WHERE'  => [
                'printers_id' => $printer_ids,
                'category'    => PluginPrintgestionPrinterstatus::CAT_SUPPLY,
                'date_end'    => null,
                'date_seen'   => ['>=', date('Y-m-d H:i:s', time() - PluginPrintgestionPrinterstatus::STALE_OPEN_DAYS * DAY_TIMESTAMP)],
            ],
        ]) as $row) {
            $out[(int) $row['printers_id']][] = $row;
        }
        return $out;
    }

    /**
     * Dernière pose de chaque toner des imprimantes : détectée (hausse de niveau, hors lignes d'amorçage) ou confirmée
     * (expédition posée), en deux requêtes groupées. « imprimante|toner » => date.
     */
    private static function loadInstalls(array $printer_ids): array {
        global $DB;

        $out = [];
        if (empty($printer_ids)) {
            return $out;
        }
        $found = [];
        foreach ([
            'detected'  => [PluginPrintgestionCartridgehistory::getTable(), 'date_install', ['is_detected' => 1]],
            'confirmed' => [PluginPrintgestionExpedition::getTable(), 'date_installed', ['statut' => PluginPrintgestionExpedition::STATUS_INSTALLED]],
        ] as $source => [$table, $field, $criteria]) {
            foreach ($DB->request([
                'SELECT'  => ['printers_id', 'toner_property', new \Glpi\DBAL\QueryExpression("MAX(`{$field}`) AS `last_date`")],
                'FROM'    => $table,
                'WHERE'   => $criteria + ['printers_id' => $printer_ids, 'NOT' => [$field => null]],
                'GROUPBY' => ['printers_id', 'toner_property'],
            ]) as $row) {
                $found[$row['printers_id'] . '|' . $row['toner_property']][$source] = (string) ($row['last_date'] ?? '');
            }
        }
        foreach ($found as $key => $dates) {
            $out[$key] = self::combineInstalls($dates['detected'] ?? null, $dates['confirmed'] ?? null);
        }
        return $out;
    }

    /**
     * Pose qui ouvre le cycle : la plus récente des deux (détectée par une hausse, confirmée à la main). Les deux le
     * même jour, c'est la même cartouche : la plus ancienne, pour ne pas faire repartir le cycle une seconde fois
     * (« Marquer posée » le jour d'une hausse détectée).
     */
    public static function combineInstalls(?string $detected, ?string $confirmed): string {
        $detected  = (string) $detected;
        $confirmed = (string) $confirmed;
        if ($detected !== '' && $confirmed !== '' && substr($detected, 0, 10) === substr($confirmed, 0, 10)) {
            return min($detected, $confirmed);
        }
        return max($detected, $confirmed);
    }

    /** Rendements moyens par modèle, chargés une fois par requête : modèle => toner => compteur => ['yield', 'cycles']. */
    private static array $model_yields = [];

    /**
     * Rendement moyen par point des imprimantes de ces modèles, par toner et par compteur, d'après les cycles mesurés
     * (historical_yields) : une requête groupée pour les modèles pas encore lus. Un modèle n'a de moyenne qu'à partir
     * de $min_cycles cycles ; les lignes d'avant la colonne « counter » ont été mesurées sur le total.
     */
    private static function loadModelYields(array $model_ids, int $min_cycles): array {
        global $DB;

        $model_ids = array_values(array_filter(array_unique(array_map('intval', $model_ids)), static fn(int $id) => $id > 0));
        $missing   = array_values(array_diff($model_ids, array_keys(self::$model_yields)));
        $table     = 'glpi_plugin_printgestion_historical_yields';
        if (!empty($missing) && $min_cycles > 0 && $DB->tableExists($table)) {
            $with_counter = $DB->fieldExists($table, 'counter');
            $raw          = [];
            foreach ($DB->request([
                'SELECT'     => array_merge(
                    ['p.printermodels_id', 'h.property_name'],
                    $with_counter ? ['h.counter'] : [],
                    [
                        new \Glpi\DBAL\QueryExpression('AVG(`h`.`yield_per_percent`) AS `avg_yield`'),
                        new \Glpi\DBAL\QueryExpression('COUNT(*) AS `cycles`'),
                    ]
                ),
                'FROM'       => $table . ' AS h',
                'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['h' => 'printers_id', 'p' => 'id']]],
                'WHERE'      => ['p.printermodels_id' => $missing, 'h.yield_per_percent' => ['>', 0]],
                'GROUPBY'    => array_merge(['p.printermodels_id', 'h.property_name'], $with_counter ? ['h.counter'] : []),
            ]) as $row) {
                $counter = (string) ($row['counter'] ?? '') !== '' ? (string) $row['counter'] : 'total';
                $slot    = &$raw[(int) $row['printermodels_id']][(string) $row['property_name']][$counter];
                $slot ??= ['sum' => 0.0, 'cycles' => 0];
                $slot['sum']    += (float) $row['avg_yield'] * (int) $row['cycles'];
                $slot['cycles'] += (int) $row['cycles'];
                unset($slot);
            }
            foreach ($missing as $model) {
                self::$model_yields[$model] = [];
                foreach ($raw[$model] ?? [] as $property => $by_counter) {
                    foreach ($by_counter as $counter => $agg) {
                        if ($agg['cycles'] >= $min_cycles) {
                            self::$model_yields[$model][$property][$counter] = ['yield' => round($agg['sum'] / $agg['cycles'], 2), 'cycles' => $agg['cycles']];
                        }
                    }
                }
            }
        }
        return array_intersect_key(self::$model_yields, array_flip($model_ids));
    }

    /** Base de l'estimation gardée dans l'écran des alertes : source (« model:4 » : 4 cycles du modèle), ou « state ». */
    public static function estimateSourceOf(array $computed): string {
        $source = (string) ($computed['yield_source'] ?? 'default');
        return $source === 'model' ? 'model:' . (int) ($computed['model_cycles'] ?? 0) : $source;
    }

    /**
     * Génère la liste complète des alertes.
     * Retourne un tableau de lignes enrichies.
     *
     * @param int|null $entities_id         Filtre sur une entité précise, en plus du périmètre.
     * @param bool     $restrict_to_session true (défaut) : limité aux entités actives de
     *                                      l'utilisateur connecté. false : toutes les entités,
     *                                      réservé aux traitements internes (tâches
     *                                      automatiques, matérialisation) — jamais à un
     *                                      affichage ni à un export.
     * @param ?array   $printer_ids         Restreindre à ces imprimantes (recalcul partiel).
     */
    public static function listAll(?int $entities_id = null, bool $restrict_to_session = true, ?array $printer_ids = null): array {
        global $DB;

        $config               = PluginPrintgestionConfig::getInstance();
        $threshold_level_def  = (int)($config->fields['threshold_level'] ?? 15);
        $threshold_days_def   = (int)($config->fields['threshold_days']  ?? 30);
        $days_critical_def    = (int)($config->fields['threshold_days_critical'] ?? self::DEFAULT_DAYS_CRITICAL);
        $default_yield_config = (int)($config->fields['default_pages_per_cartridge'] ?? 5000);
        // Réglages de l'audit toner → livraison.
        $cycle_delta    = max(1, min(100, (int) ($config->fields['detection_delta'] ?? self::DEFAULT_CYCLE_DELTA)));
        $state_alerts   = PluginPrintgestionConfig::getTonerSetting('state_alerts') === 1;
        $install_resets = PluginPrintgestionConfig::getTonerSetting('install_resets') === 1;
        $color_yield    = PluginPrintgestionConfig::getTonerSetting('default_color_pages_per_cartridge');
        $model_min      = PluginPrintgestionConfig::getTonerSetting('model_yield_min_cycles');
        $stale_days     = PluginPrintgestionConfig::getTonerSetting('readings_stale_days');
        $companion_level = PluginPrintgestionConfig::getTonerSetting('companion_level');

        // Mises en veille à juger, et celles que ce calcul lève ou suit (écrites en groupe à la fin).
        $now     = date('Y-m-d H:i:s');
        $snoozed = self::loadSnoozes($printer_ids, $now);
        $replaced = $cleared = $returned = [];
        // « Niveau figé suspect » forcés à la main : « printers_id|propriété » => bool.
        $suspect_overrides = PluginPrintgestionToneroverride::getAll($printer_ids);

        $rows = [];

        // ── Petites tables, lues une fois pour tout le calcul ───────────────

        // Seuils personnalisés par imprimante (une ligne par imprimante qui en a).
        $printer_thresholds = [];
        if ($DB->tableExists('glpi_plugin_printgestion_printer_thresholds')) {
            foreach ($DB->request([
                'SELECT' => ['printers_id', 'threshold_level', 'threshold_days', 'threshold_days_critical', 'pages_per_cartridge'],
                'FROM'   => 'glpi_plugin_printgestion_printer_thresholds',
            ]) as $r) {
                $printer_thresholds[(int)$r['printers_id']] = $r;
            }
        }

        // Mapping SNMP (quelques lignes).
        $snmp_mappings_by_property = [];
        foreach ($DB->request([
            'SELECT' => ['snmp_property', 'toner_color', 'cartridgeitemtypes_id'],
            'FROM'   => 'glpi_plugin_printgestion_snmp_mapping',
        ]) as $r) {
            $snmp_mappings_by_property[strtolower((string)$r['snmp_property'])] = $r;
        }

        // Expéditions en cours (ni posées ni annulées) indexées par (printers_id, property)
        $active_expeditions = [];
        foreach ($DB->request([
            'FROM'  => 'glpi_plugin_printgestion_expeditions',
            'WHERE' => [
                'statut' => PluginPrintgestionExpedition::ACTIVE_STATUSES,
            ],
            'ORDER' => ['id DESC'],
        ]) as $e) {
            $k = $e['printers_id'] . '|' . $e['toner_property'];
            if (!isset($active_expeditions[$k])) {
                $active_expeditions[$k] = $e;
            }
        }

        // ── Imprimantes du périmètre ──
        $criteria = [
            'SELECT' => [
                'p.id AS printers_id',
                'p.name AS printer_name',
                'p.entities_id',
                'p.is_recursive',
                'p.printermodels_id',
                // Dernier inventaire réel : dit si les relevés se sont arrêtés.
                'p.last_inventory_update',
                'e.completename AS entity_name',
            ],
            'FROM'      => 'glpi_printers AS p',
            'LEFT JOIN' => [
                'glpi_entities AS e' => [
                    'ON' => ['p' => 'entities_id', 'e' => 'id'],
                ],
            ],
            'WHERE' => [
                'p.is_deleted'  => 0,
                'p.is_template' => 0,
            ],
            'ORDER' => ['e.completename', 'p.name'],
        ];
        if ($printer_ids !== null) {
            $criteria['WHERE']['p.id'] = array_values(array_unique(array_map('intval', $printer_ids))) ?: [0];
        }

        if ($entities_id !== null && $entities_id >= 0) {
            $criteria['WHERE']['p.entities_id'] = $entities_id;
        }
        if ($restrict_to_session) {
            // Cloisonnement client : jamais au-delà des entités de l'utilisateur,
            // même si le filtre d'entité est vide ou manipulé.
            $criteria['WHERE'][] = getEntitiesRestrictCriteria('p', '', '', true);
        }
        $printers = iterator_to_array($DB->request($criteria), false);

        // Relevés : colonnes présentes (bw_pages / color_pages / is_suspect sont venues après), et fenêtre de lecture.
        $tr_table  = 'glpi_plugin_printgestion_toner_readings';
        $tr_select = null;
        if ($DB->tableExists($tr_table)) {
            $tr_select = ['printers_id', 'property_name', 'level_percent', 'reading_date'];
            foreach (['total_pages', 'bw_pages', 'color_pages', 'is_suspect', 'source'] as $optional) {
                if ($DB->fieldExists($tr_table, $optional)) {
                    $tr_select[] = $optional;
                }
            }
        }
        $readings_from = date('Y-m-d H:i:s', strtotime('-' . self::READINGS_WINDOW_DAYS . ' days'));
        $yields_table  = $DB->tableExists('glpi_plugin_printgestion_historical_yields') ? 'glpi_plugin_printgestion_historical_yields' : null;
        $yield_select  = ['printers_id', 'property_name', 'yield_per_percent'];
        if ($yields_table !== null && $DB->fieldExists($yields_table, 'counter')) {
            $yield_select[] = 'counter';
        }

        // ── Calcul par paquets d'imprimantes : relevés, rendements et références d'un paquet à la fois, en quelques
        //    requêtes ; la mémoire reste bornée quelle que soit la taille du parc. ──
        foreach (array_chunk($printers, self::CHUNK_PRINTERS) as $chunk) {
            $chunk_ids = array_map(static fn(array $p) => (int)$p['printers_id'], $chunk);

            // Niveaux lisibles de l'inventaire (PluginPrintgestionSnmpadapter), et date de chaque valeur.
            $levels     = PluginPrintgestionSnmpadapter::getLevels($chunk_ids);
            $live_dates = PluginPrintgestionSnmpadapter::getDates($chunk_ids);
            // Compteurs du dernier inventaire : les pages imprimées depuis le relevé, en une requête pour le paquet.
            $live_counters = PluginPrintgestionTonerreading::latestCounters($chunk_ids);
            // Toners sans pourcentage : leur état (WARNING de l'inventaire, alertes « consommable » de l'imprimante).
            $events = $state_alerts ? self::loadSupplyEvents($chunk_ids) : [];
            $slots  = [];
            $states = [];
            foreach ($chunk as $printer) {
                $pid            = (int)$printer['printers_id'];
                $printer_levels = $levels[$pid] ?? [];
                if ($state_alerts) {
                    $states[$pid] = self::slotStates($printer_levels, $events[$pid] ?? []);
                    // Toner dont seule l'imprimante parle (absent de l'inventaire) : un emplacement de plus.
                    foreach (array_diff_key($states[$pid], $printer_levels) as $property => $state) {
                        $printer_levels[$property] = ['type' => 'event', 'value' => null, 'usable' => false, 'source' => 'event'];
                    }
                }
                ksort($printer_levels);
                foreach ($printer_levels as $property => $parsed) {
                    $slots[] = $printer + ['property' => (string) $property, 'parsed' => $parsed];
                }
            }

            // Toner sans pourcentage en veille : jugé ici, car redevenu « OK » il n'a plus de ligne plus bas. Sa veille
            // restait en base et faisait taire l'alerte de la cartouche suivante.
            $by_state = !$state_alerts ? [] : array_filter($snoozed, static fn(array $s): bool => $s['judged'] && $s['level_ref'] === null
                && isset($states[$s['printers_id']]) && empty($levels[$s['printers_id']][$s['toner_property']]['usable']));
            if ($by_state !== []) {
                $last_reads = PluginPrintgestionCartridgehistory::getLastReads(array_values(array_unique(array_column($by_state, 'printers_id'))));
                foreach ($by_state as $k => $snooze) {
                    [$pid, $property] = [$snooze['printers_id'], $snooze['toner_property']];
                    [$is_replaced, $since] = self::judgeState($snooze, $last_reads[$pid] ?? '', $states[$pid][$property] ?? null, $levels[$pid][$property] ?? null, $now);
                    if ($is_replaced) {
                        $replaced[] = $snooze['id'];
                        unset($snoozed[$k]);
                    } elseif ($since !== $snooze['cleared_since']) {
                        if ($since === null) {
                            $returned[] = $snooze['id'];
                        } else {
                            $cleared[] = $snooze['id'];
                        }
                    }
                }
            }

            // Relevés du paquet sur la fenêtre de calcul, groupés par toner (ASC par date).
            $all_readings_by_toner = [];
            if ($tr_select !== null) {
                foreach ($DB->request([
                    'SELECT' => $tr_select,
                    'FROM'   => $tr_table,
                    'WHERE'  => ['printers_id' => $chunk_ids, 'reading_date' => ['>=', $readings_from]],
                    'ORDER'  => ['printers_id', 'property_name', 'reading_date ASC'],
                ]) as $r) {
                    $all_readings_by_toner[$r['printers_id'] . '|' . $r['property_name']][] = $r;
                }
            }

            // Rendement mesuré des cycles précédents : le plus récent par toner et par compteur (les lignes d'avant la
            // colonne « counter » ont été mesurées sur le total).
            $historical_yields = [];
            if ($yields_table !== null) {
                foreach ($DB->request([
                    'SELECT' => $yield_select,
                    'FROM'   => $yields_table,
                    'WHERE'  => ['printers_id' => $chunk_ids],
                    'ORDER'  => ['date_creation DESC'],
                ]) as $r) {
                    $counter = (string) ($r['counter'] ?? '') !== '' ? (string) $r['counter'] : 'total';
                    $historical_yields[$r['printers_id'] . '|' . $r['property_name']][$counter] ??= (float)$r['yield_per_percent'];
                }
            }
            // Imprimantes neuves : rendement moyen de leur modèle, une requête pour les modèles pas encore lus.
            $model_yields = $model_min > 0
                ? self::loadModelYields(array_map(static fn(array $p) => (int)($p['printermodels_id'] ?? 0), $chunk), $model_min)
                : [];
            // Dernière pose détectée ou confirmée : toujours montrée (« Changé le »). Le cycle repart d'elle si le réglage
            // le veut (puce figée, aucune hausse de niveau).
            $installs = self::loadInstalls($chunk_ids);

            // Références des cartouches du paquet, résolues en quelques requêtes (libellés ci-dessous sans requête).
            PluginPrintgestionSnmpmapping::preloadResolutions(array_map(
                static fn(array $s) => [(int)$s['printers_id'], (string)$s['property']],
                array_filter($slots, static fn(array $s) => $s['parsed']['usable'] || isset($states[(int) $s['printers_id']][(string) $s['property']]))
            ));
            // Capacités des cartouches sur les modèles du paquet (consommables compatibles importés), en une requête.
            $capacities = PluginPrintgestionCompatimport::capacitiesFor(array_map(static fn(array $p) => (int)($p['printermodels_id'] ?? 0), $chunk));

            foreach ($slots as $r) {
                $parsed      = $r['parsed'];
                $printers_id = (int)$r['printers_id'];
                $property    = (string)$r['property'];
                $k           = $printers_id . '|' . $property;
                $level_state = $parsed['usable'] ? null : ($states[$printers_id][$property] ?? null);
                if (!$parsed['usable'] && $level_state === null) {
                    continue;
                }

                // Snooze : on NE skip PAS la ligne. À la place, on force le status
                // à 'ok' plus bas → la cartouche reste visible dans le dashboard
                // mais n'apparaît plus comme critique / à surveiller (pas d'alerte
                // mail, pas de pulse, pas de badge orange).
                $snooze     = $snoozed[$k] ?? null;
                $is_snoozed = $snooze !== null && $snooze['active'];

                // Seuils : ceux de l'imprimante s'ils sont saisis, sinon le réglage général.
                $pt = $printer_thresholds[$printers_id] ?? null;
                $own_level           = ($pt && !empty($pt['threshold_level'])) ? (int)$pt['threshold_level'] : null;
                $eff_threshold_days  = ($pt && !empty($pt['threshold_days']))  ? (int)$pt['threshold_days']  : $threshold_days_def;
                $eff_days_critical   = ($pt && $pt['threshold_days_critical'] !== null) ? (int)$pt['threshold_days_critical'] : $days_critical_def;
                // Rendement réglé sur l'imprimante : des pages par cartouche, pour ses toners seulement.
                $is_toner            = self::isToner($property);
                $own_yield           = $is_toner && $pt && !empty($pt['pages_per_cartridge']);
                $eff_yield           = $own_yield ? (int)$pt['pages_per_cartridge'] : $default_yield_config;
                // Capacité de la cartouche résolue pour ce toner, sur ce modèle : seulement sans rendement réglé sur
                // l'imprimante (un réglage explicite l'emporte). Résolution déjà préchargée : aucune requête ici.
                $capacity = null;
                if ($level_state === null && !$own_yield && !empty($capacities)) {
                    $cartridge_id = (int) PluginPrintgestionSnmpmapping::resolveCartridge($printers_id, $property)['cartridgeitems_id'];
                    $capacity     = $capacities[(int)($r['printermodels_id'] ?? 0) . '|' . $cartridge_id] ?? null;
                }

                // Mapping SNMP : batch preload (fix N+1)
                $mapping      = $snmp_mappings_by_property[strtolower($property)] ?? null;
                $toner_color  = is_array($mapping) ? (string)($mapping['toner_color'] ?? 'other') : 'other';
                // Détection couleur via property name si pas de mapping explicit
                if ($toner_color === 'other') {
                    $toner_color = PluginPrintgestionSnmpmapping::detectColor($property);
                }

                // Dernier relevé réel : l'inventaire, ou à défaut le dernier relevé saisi à la main (imprimante sans
                // sonde, jugée sur son propre délai).
                $readings = $all_readings_by_toner[$k] ?? [];
                $seen_at  = (string) ($r['last_inventory_update'] ?? '');
                $toner_stale_days = $stale_days;
                if ($seen_at === '') {
                    foreach ($readings as $reading) {
                        if ((string) ($reading['source'] ?? '') === PluginPrintgestionManualreading::SOURCE_MANUAL) {
                            $seen_at = max($seen_at, (string) $reading['reading_date']);
                        }
                    }
                    $toner_stale_days = $stale_days > 0 ? max($stale_days, PluginPrintgestionCollect::MANUAL_SILENT_DAYS) : 0;
                }

                $watch_level = false;
                if ($level_state !== null) {
                    // Pas de pourcentage : l'état de l'imprimante décide, sans niveau ni jours inventés.
                    $computed = [
                        'level'          => null,
                        'speed_per_day'  => 0.0,
                        'days_remaining' => null,
                        'is_estimate'    => false,
                        'level_suspect'  => false,
                        'yield_source'   => 'state',
                        'readings_age'   => self::computeRemainingPagesBased(0, [], $toner_color, $eff_yield, null, null, [
                            'seen_at' => $seen_at, 'stale_days' => $toner_stale_days,
                        ])['readings_age'],
                    ];
                    $status = $level_state === self::STATE_EMPTY ? self::STATUS_CRITICAL : self::STATUS_WATCH;
                } else {
                    $computed = self::computeRemainingPagesBased(
                        $parsed['value'],
                        $readings,
                        $toner_color,
                        $eff_yield,
                        null,
                        $capacity,
                        [
                            'delta'               => $cycle_delta,
                            'installed_at'        => $install_resets ? ($installs[$k] ?? null) : null,
                            'historical'          => $historical_yields[$k] ?? [],
                            'model'               => $model_yields[(int)($r['printermodels_id'] ?? 0)][$property] ?? [],
                            // Le rendement réglé sur l'imprimante vaut pour toutes ses couleurs.
                            'default_color_yield' => $own_yield ? 0 : $color_yield,
                            'own_yield'           => $own_yield,
                            'is_toner'            => $is_toner,
                            'live_date'           => $live_dates[$printers_id][$property] ?? null,
                            'live_counters'       => isset($live_counters[$printers_id]) ? [
                                'total_pages' => $live_counters[$printers_id]['total'],
                                'bw_pages'    => $live_counters[$printers_id]['bw'],
                                'color_pages' => $live_counters[$printers_id]['color'],
                            ] : null,
                            'seen_at'             => $seen_at,
                            'stale_days'          => $toner_stale_days,
                        ]
                    );
                    // « Niveau figé suspect » forcé à la main (jusqu'au prochain changement de cartouche) : passe avant le calcul.
                    if (array_key_exists($k, $suspect_overrides)) {
                        $computed['level_suspect'] = $suspect_overrides[$k];
                        $computed['is_estimate']   = (($computed['yield_source'] ?? 'default') !== 'measured') || $suspect_overrides[$k]
                            || ($computed['readings_age'] ?? null) !== null;
                    }
                    $computed = self::onlyMeasuredDays($computed);
                    $status = self::classify($computed, self::levelThreshold($computed, $threshold_level_def, $own_level), $eff_threshold_days, $eff_days_critical);
                    // Cartouche changée depuis la mise en veille : l'alerte vaut de nouveau, pour la suivante.
                    if ($snooze !== null && $snooze['judged'] && self::isReplaced($snooze, (int) $parsed['value'], $readings, $status !== self::STATUS_OK, $cycle_delta)) {
                        $replaced[] = $snooze['id'];
                        $is_snoozed = false;
                    }
                    // « À surveiller » au pourcentage, à l'écran seulement. Un seuil propre à l'imprimante passe avant.
                    $own_decides = $own_level !== null || (!empty($pt['threshold_days']) && $computed['days_remaining'] !== null);
                    if ($status === self::STATUS_OK && !$own_decides && $is_toner && self::isLowWithoutDays($computed, $companion_level)) {
                        $status      = self::STATUS_WATCH;
                        $watch_level = true;
                    }
                    // Niveau figé et aucun jour mesuré : ni le pourcentage ni les jours ne disent la vérité. À vérifier,
                    // à l'écran seulement, au lieu de passer pour « Bon ».
                    if ($status === self::STATUS_OK && !empty($computed['level_suspect']) && $computed['days_remaining'] === null) {
                        $status      = self::STATUS_WATCH;
                        $watch_level = true;
                    }
                }

                // Snooze actif : la cartouche n'est plus considérée comme en alerte.
                if ($is_snoozed) {
                    $status = self::STATUS_OK;
                }

                $expedition = $active_expeditions[$k] ?? null;

                // Label cartouche : utilise le mapping préchargé + fallback property name
                $cartridge_label = $property;
                if (is_array($mapping) && !empty($mapping['cartridgeitemtypes_id'])) {
                    // Note : getCartridgeLabelForProperty reste en fallback seulement pour cas complexes
                    $cartridge_label = PluginPrintgestionSnmpmapping::getCartridgeLabelForProperty($printers_id, $property);
                }

                $rows[] = [
                    'printers_id'    => $printers_id,
                    'printer_name'   => (string)$r['printer_name'],
                    'entities_id'    => (int)$r['entities_id'],
                    'is_recursive'   => (int)($r['is_recursive'] ?? 0),
                    'entity_name'    => (string)($r['entity_name'] ?? ''),
                    'property'       => $property,
                    'level'          => $computed['level'],
                    // Toner sans pourcentage : presque vide ou vide, d'après l'imprimante (jamais un % inventé).
                    'level_state'    => $level_state,
                    'speed_per_day'  => $computed['speed_per_day'],
                    'days_remaining' => $computed['days_remaining'],
                    'is_estimate'    => (bool)($computed['is_estimate'] ?? false),
                    // Niveau figé alors que l'imprimante imprime : lecture SNMP suspecte.
                    'level_suspect'  => (bool)($computed['level_suspect'] ?? false),
                    'estimate_source' => self::estimateSourceOf($computed),
                    'readings_age'   => $computed['readings_age'] ?? null,
                    'last_install'   => $installs[$k] ?? null,
                    'status'         => $status,
                    // « À surveiller » au seul pourcentage : ni mail, ni demande automatique.
                    'watch_level'    => $watch_level && !$is_snoozed,
                    'cartridge_type' => $cartridge_label,
                    'toner_color'    => $toner_color,
                    'expedition'     => $expedition,
                    'snoozed'        => $is_snoozed,
                    'snooze_until'   => $is_snoozed ? $snooze['snooze_until'] : null,
                ];
            }
        }

        // Avant les verrous : une veille levée ne bloque plus la commande. Une veille reprise pendant le calcul reste.
        if ($replaced !== []) {
            $DB->delete(self::SNOOZES, ['id' => $replaced, 'date_creation' => ['<=', $now]]);
            PluginPrintgestionLogger::info('alertes', sprintf('%d mise(s) en veille levée(s) : cartouche remplacée.', count($replaced)));
        }
        foreach ([[$cleared, $now], [$returned, null]] as [$ids, $since]) {
            if ($ids !== []) {
                $DB->update(self::SNOOZES, ['cleared_since' => $since], ['id' => $ids]);
            }
        }

        // Verrous anti-double-envoi (envoi en cours, garde après pose, ticket récent),
        // évalués en requêtes groupées pour toutes les lignes.
        $locks = PluginPrintgestionGuard::evaluate(array_map(static fn($r) => [
            'printers_id' => $r['printers_id'],
            'property'    => $r['property'],
            'level'       => $r['level'],
        ], $rows));
        foreach ($rows as &$row_ref) {
            $row_ref['lock'] = $locks[$row_ref['printers_id'] . '|' . $row_ref['property']] ?? null;
        }
        unset($row_ref);

        // Tri : critical en premier, puis watch, puis ok ; dans chaque groupe par jours restants
        $priority = [self::STATUS_CRITICAL => 0, self::STATUS_WATCH => 1, self::STATUS_OK => 2];
        usort($rows, function ($a, $b) use ($priority) {
            $pa = $priority[$a['status']] ?? 3;
            $pb = $priority[$b['status']] ?? 3;
            if ($pa !== $pb) return $pa <=> $pb;
            $da = $a['days_remaining'] ?? PHP_INT_MAX;
            $db = $b['days_remaining'] ?? PHP_INT_MAX;
            return $da <=> $db;
        });

        return $rows;
    }

    /**
     * Signale que l'écran des alertes (table matérialisée alertview) ne reflète plus l'état
     * réel : commande, annulation, seuils… Bandeau « Recalculer » sur l'écran ; recalcul
     * complet par la tâche horaire. Une commande revérifie de toute façon les verrous et les
     * références côté serveur.
     */
    public static function invalidateCache(): void {
        PluginPrintgestionAlertview::markStale();
    }

    /**
     * Enregistre une alerte en BDD (pour traçabilité + éviter les doublons de mail).
     */
    public static function logAlert(int $printers_id, string $property, int $level, ?int $days, string $type, ?array $scope = null): int {
        global $DB;

        // Entité figée à la création : celle de l'imprimante, ou celle de l'envoi concerné ($scope).
        $DB->insert(self::getTable(), ($scope ?? PluginPrintgestionEntityscope::forPrinter($printers_id)) + [
            'printers_id'    => $printers_id,
            'toner_property' => $property,
            'level_percent'  => $level,
            'estimated_days' => $days,
            'alert_type'     => $type,
            'date_alert'     => date('Y-m-d H:i:s'),
            'mail_sent'      => 0,
        ]);

        return (int)$DB->insertId();
    }

    /**
     * Parcourt les alertes critical/watch et déclenche les notifications mail.
     * Anti-doublon : n'envoie pas si une alerte du même toner est PARTIE depuis < 24h. Une alerte notée mais non
     * partie (serveur mail en panne, sans destinataire) repart au passage suivant, sur la même ligne : la table ne
     * grossit pas d'une ligne par heure tant que le mail ne part pas.
     *
     * DIGEST : toutes les alertes du run partent dans UN seul mail commercial
     * (liste des toners bas) au lieu d'un mail par imprimante/toner.
     *
     * @param ?array $rows calcul des alertes déjà fait par l'appelant (tâche horaire : un seul calcul pour les mails et
     *                     la vue des alertes) ; null : calculé ici.
     */
    public static function sendPendingAlerts(?array $rows = null): int {
        global $DB;

        // Tâche automatique : toutes les entités (destinataires internes uniquement).
        $rows    ??= self::listAll(null, false);
        $pending = [];
        $new     = [];

        // Anti-doublon 24 h : alertes « toner bas » déjà parties, et lignes notées mais pas parties (réutilisées),
        // lues en une requête.
        $recent = [];
        $unsent = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'printers_id', 'toner_property', 'mail_sent'],
            'FROM'   => self::getTable(),
            'WHERE'  => [
                'alert_type' => 'low_toner',
                'date_alert' => ['>=', date('Y-m-d H:i:s', strtotime('-24 hours'))],
            ],
            'ORDER'  => ['id ASC'],
        ]) as $alert) {
            $key = (int) $alert['printers_id'] . '|' . mb_strtolower((string) $alert['toner_property']);
            if ((int) $alert['mail_sent'] === 1) {
                $recent[$key] = true;
            } else {
                $unsent[$key] = (int) $alert['id'];
            }
        }
        $skip_doubtful = PluginPrintgestionConfig::getTonerSetting('suspect_no_auto') === 1;

        foreach ($rows as $row) {
            // Bon, ou « À surveiller » au seul pourcentage (affiché, pas annoncé).
            if ($row['status'] === self::STATUS_OK || !empty($row['watch_level'])) {
                continue;
            }
            // Ignorer tout emplacement verrouillé : envoi en cours quel que soit son
            // statut (commandé, expédié, en transit, livré non posé), garde
            // après pose ou ticket récent — sauf contournement (consommation anormale).
            if (!empty($row['lock']) && $row['lock']['blocking']) {
                continue;
            }
            // Niveau figé suspect (puce bloquée) ou relevés arrêtés (estimation qui ne fait que vieillir) : à vérifier,
            // pas à annoncer — la ligne reste à l'écran avec son marqueur.
            if ($skip_doubtful && self::isDoubtful($row)) {
                continue;
            }

            // Anti-doublon 24h
            $key = (int) $row['printers_id'] . '|' . mb_strtolower((string) $row['property']);
            if (isset($recent[$key])) {
                continue;
            }
            if (isset($unsent[$key])) {
                $pending[] = ['alert_id' => $unsent[$key], 'row' => $row];
                continue;
            }
            $new[] = $row;
        }

        // Alertes du passage notées en un lot (entité figée : celle de l'imprimante, déjà connue du calcul), comme
        // logAlert() le fait une à une, puis relues pour leurs identifiants.
        if (!empty($new)) {
            $stamp = date('Y-m-d H:i:s');
            PluginPrintgestionSchema::insertBulk(self::getTable(), array_map(static fn(array $row) => [
                'entities_id'    => (int) $row['entities_id'],
                'is_recursive'   => (int) ($row['is_recursive'] ?? 0),
                'printers_id'    => (int) $row['printers_id'],
                'toner_property' => (string) $row['property'],
                // Toner sans pourcentage : aucun niveau inventé.
                'level_percent'  => $row['level'] !== null ? (int) $row['level'] : null,
                'estimated_days' => $row['days_remaining'],
                'alert_type'     => 'low_toner',
                'date_alert'     => $stamp,
                'mail_sent'      => 0,
            ], $new));
            $ids = [];
            foreach ($DB->request([
                'SELECT' => ['id', 'printers_id', 'toner_property'],
                'FROM'   => self::getTable(),
                'WHERE'  => ['alert_type' => 'low_toner', 'date_alert' => $stamp, 'mail_sent' => 0],
            ]) as $alert) {
                $ids[(int) $alert['printers_id'] . '|' . (string) $alert['toner_property']] = (int) $alert['id'];
            }
            foreach ($new as $row) {
                $pending[] = ['alert_id' => $ids[(int) $row['printers_id'] . '|' . (string) $row['property']] ?? 0, 'row' => $row];
            }
        }

        if (empty($pending) || !PluginPrintgestionNotify::isActive(self::class, 'toner_alert')) {
            return 0;
        }

        // Notification native « Alerte toner » : un seul mail pour tout le passage, envoyé tout de suite (les
        // balises se calculent dans PluginPrintgestionNotificationTargetAlert). Non partie — sans destinataire,
        // serveur mail en panne — : les alertes restent « non envoyées » et repartent au prochain passage.
        $digest = new self();
        $digest->getEmpty();
        $sent = PluginPrintgestionNotify::raise($digest, 'toner_alert', ['entities_id' => 0, 'pending' => $pending]);
        if (!self::isDigestSent($sent)) {
            if ($sent['reason'] !== 'no_recipient') {
                PluginPrintgestionLogger::warning('alertes', sprintf('Alerte toner (%d alerte(s)) non envoyée : %s.', count($pending), $sent['error']));
            }
            return 0;
        }
        // Parti pour une partie des destinataires : noté envoyé (anti-doublon 24 h), sinon ceux qui l'ont reçu le
        // recevraient de nouveau chaque heure. Seul un envoi entièrement manqué est repris.
        if (!$sent['ok']) {
            PluginPrintgestionLogger::warning('alertes', sprintf('Alerte toner (%d alerte(s)) partie pour %d destinataire(s), pas pour les autres : %s.', count($pending), (int) $sent['sent'], $sent['error']));
        }

        $DB->update(self::getTable(), ['mail_sent' => 1], ['id' => array_column($pending, 'alert_id')]);

        return count($pending);
    }

    /**
     * Estimation douteuse, jamais annoncée ni commandée seule (réglage suspect_no_auto) : niveau figé suspect, ou
     * relevés arrêtés (le toner ne devient critique qu'à force de vieillir). La ligne reste à l'écran, marquée.
     */
    public static function isDoubtful(array $row): bool {
        return !empty($row['level_suspect']) || ($row['readings_age'] ?? null) !== null;
    }

    /**
     * Mail « toner bas » parti ? Oui dès qu'un destinataire l'a reçu (Notify::raise() : sent > 0), même si d'autres
     * copies ont échoué : le reprendre le renverrait chaque heure à ceux qui l'ont eu. Seul un envoi entièrement
     * manqué est repris au passage suivant.
     */
    public static function isDigestSent(array $sent): bool {
        return !empty($sent['ok']) || (int) ($sent['sent'] ?? 0) > 0;
    }

    /**
     * Utilisateurs GLPI d'un rôle (planif / achat / commercial) : identifiant, nom, adresse par défaut, langue.
     * Selon la configuration : mode « group », les membres du groupe GLPI ; mode « emails », les utilisateurs choisis et
     * les adresses tapées (la colonne `emails_X` mêle identifiants et adresses en CSV). Ce sont les destinataires
     * « Rôle … (Print Gestion) » des notifications natives du plugin, résolus au moment de l'envoi.
     */
    public static function resolveUsersForRole(string $role): array {
        $config = PluginPrintgestionConfig::getInstance();
        $mode   = (string)($config->fields['mode_' . $role] ?? 'group');

        if ($mode === 'emails') {
            $chosen = PluginPrintgestionConfig::splitRoleRecipients($config->fields['emails_' . $role] ?? '');
            return PluginPrintgestionBillingschedule::recipientsOf([
                'users'  => implode(',', $chosen['users']),
                'emails' => implode(',', $chosen['emails']['valid']),
            ]);
        }
        return self::resolveUsersOfGroup((int)($config->fields['group_' . $role] ?? 0));
    }

    /** Adresses mail d'un rôle (planif / achat / commercial). */
    public static function resolveRecipientsForRole(string $role): array {
        return array_column(self::resolveUsersForRole($role), 'email');
    }

    /**
     * Utilisateurs d'une liste d'identifiants avec leur adresse par défaut : sans adresse valide, ignorés ; une
     * même adresse une seule fois.
     */
    public static function resolveUsers(array $user_ids): array {
        global $DB;

        $user_ids = array_values(array_filter(array_map('intval', $user_ids), fn($id) => $id > 0));
        if (empty($user_ids)) {
            return [];
        }
        $users = [];
        foreach ($DB->request([
            'SELECT'     => ['u.id', 'u.name', 'u.realname', 'u.firstname', 'u.language', 'e.email'],
            'FROM'       => 'glpi_users AS u',
            'INNER JOIN' => [
                'glpi_useremails AS e' => ['ON' => ['e' => 'users_id', 'u' => 'id', ['AND' => ['e.is_default' => 1]]]],
            ],
            'WHERE'      => ['u.id' => $user_ids],
            'ORDER'      => ['u.id'],
        ]) as $row) {
            $email = trim((string)($row['email'] ?? ''));
            $key   = strtolower($email);
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || isset($users[$key])) {
                continue;
            }
            $users[$key] = [
                'users_id' => (int)$row['id'],
                'email'    => $email,
                'name'     => formatUserName((int)$row['id'], (string)$row['name'], (string)$row['realname'], (string)$row['firstname']),
                'language' => (string)($row['language'] ?? ''),
            ];
        }
        return array_values($users);
    }

    /** Membres d'un groupe GLPI, avec leur adresse par défaut. */
    public static function resolveUsersOfGroup(int $groups_id): array {
        global $DB;

        if ($groups_id <= 0) {
            return [];
        }
        $ids = [];
        foreach ($DB->request(['SELECT' => ['users_id'], 'FROM' => 'glpi_groups_users', 'WHERE' => ['groups_id' => $groups_id]]) as $row) {
            $ids[] = (int)$row['users_id'];
        }
        return self::resolveUsers($ids);
    }

    /**
     * Liste des alertes prioritaires pour le dashboard.
     * Agrège :
     *   - Alertes wrong_printer non résolues (avec jointures pour avoir les noms)
     *   - Expéditions en retard (shipped/transit depuis > reminder_days)
     *   - Livraisons en retard : parties et **toujours pas livrées** au-delà du délai du transporteur, en jours
     *     ouvrés (Delivery::delayThreshold()). C'est le seul rôle du temps qui passe : signaler, jamais conclure —
     *     aucun délai ne fait passer une expédition « livrée », il faut qu'une source l'ait constaté.
     *
     * Retourne un tableau de lignes typées : ['kind' => 'wrong_printer'|'late_shipment'|'late_delivery', ...]
     */
    public static function listPriorityAlerts(?int $entities_id = null): array {
        global $DB;

        $out = [];
        $config = PluginPrintgestionConfig::getInstance();

        // ── 1. Alertes wrong_printer non résolues ──
        $criteria = [
            'SELECT' => [
                'a.id',
                'a.detected_printers_id',
                'a.intended_printers_id',
                'a.expeditions_id',
                'a.toner_property',
                'a.level_percent',
                'a.date_alert',
                'pd.name AS detected_name',
                'pi.name AS intended_name',
                'a.entities_id',
                'ei.completename AS entity_name',
                'ex.statut AS expedition_statut',
                'ex.date_shipped',
                'ex.date_delivered',
            ],
            'FROM'      => 'glpi_plugin_printgestion_alerts AS a',
            'LEFT JOIN' => [
                'glpi_plugin_printgestion_expeditions AS ex' => [
                    'ON' => ['a' => 'expeditions_id', 'ex' => 'id'],
                ],
                'glpi_printers AS pd' => [
                    'ON' => ['a' => 'detected_printers_id', 'pd' => 'id'],
                ],
                'glpi_printers AS pi' => [
                    'ON' => ['a' => 'intended_printers_id', 'pi' => 'id'],
                ],
                'glpi_entities AS ei' => [
                    'ON' => ['a' => 'entities_id', 'ei' => 'id'],
                ],
            ],
            'WHERE' => [
                'a.alert_type'  => 'wrong_printer',
                'a.is_resolved' => 0,
            ],
            'ORDER' => ['a.date_alert DESC'],
        ];
        if ($entities_id !== null && $entities_id >= 0) {
            $criteria['WHERE']['a.entities_id'] = $entities_id;
        }
        // Cloisonnement client (affichage) : entité de l'alerte, figée à sa création.
        $criteria['WHERE'][] = getEntitiesRestrictCriteria('a', '', '', true);

        foreach ($DB->request($criteria) as $a) {
            $days_since = !empty($a['date_alert'])
                ? max(0, (int)((time() - strtotime((string)$a['date_alert'])) / 86400))
                : 0;

            $out[] = [
                'kind'                 => 'wrong_printer',
                'alert_id'             => (int)$a['id'],
                'detected_printers_id' => (int)$a['detected_printers_id'],
                'intended_printers_id' => (int)$a['intended_printers_id'],
                'expeditions_id'       => (int)$a['expeditions_id'],
                'detected_name'        => (string)($a['detected_name'] ?? '?'),
                'intended_name'        => (string)($a['intended_name'] ?? '?'),
                'entity_name'          => (string)($a['entity_name'] ?? ''),
                'toner_property'       => (string)$a['toner_property'],
                'level_percent'        => (int)($a['level_percent'] ?? 0),
                'days_since'           => $days_since,
                'date_detected'        => (string)($a['date_alert'] ?? ''),
                'expedition_statut'    => (string)($a['expedition_statut'] ?? ''),
                'date_shipped'         => (string)($a['date_shipped'] ?? ''),
                'date_delivered'       => (string)($a['date_delivered'] ?? ''),
            ];
        }

        // ── 1 bis. Cartouche posée avant l'envoi : la commande attend encore, la pose est déjà constatée. Le
        //          technicien décide — garder la commande ou l'annuler. Seulement quand l'onglet sait dessiner la carte. ──
        $early_ids = [];
        if (self::isEarlyInstallCardSupported()) {
            $criteria = [
                'SELECT' => [
                    'a.id',
                    'a.expeditions_id',
                    'a.printers_id',
                    'a.toner_property',
                    'a.level_percent',
                    'a.date_alert',
                    'ex.date_alert AS date_ordered',
                    'ex.statut AS expedition_statut',
                    'p.name AS printer_name',
                    'a.entities_id',
                    'ei.completename AS entity_name',
                ],
                'FROM'       => 'glpi_plugin_printgestion_alerts AS a',
                'INNER JOIN' => [
                    'glpi_plugin_printgestion_expeditions AS ex' => ['ON' => ['a' => 'expeditions_id', 'ex' => 'id']],
                ],
                'LEFT JOIN'  => [
                    'glpi_printers AS p'  => ['ON' => ['a' => 'printers_id', 'p' => 'id']],
                    'glpi_entities AS ei' => ['ON' => ['a' => 'entities_id', 'ei' => 'id']],
                ],
                'WHERE' => [
                    'a.alert_type'  => self::ALERT_EARLY_INSTALL,
                    'a.is_resolved' => 0,
                    'ex.statut'     => PluginPrintgestionExpedition::STATUS_PENDING,
                ],
                'ORDER' => ['a.date_alert DESC'],
            ];
            if ($entities_id !== null && $entities_id >= 0) {
                $criteria['WHERE']['a.entities_id'] = $entities_id;
            }
            $criteria['WHERE'][] = getEntitiesRestrictCriteria('a', '', '', true);
            foreach ($DB->request($criteria) as $a) {
                $early_ids[(int) $a['expeditions_id']] = true;
                $out[] = [
                    'kind'           => self::ALERT_EARLY_INSTALL,
                    'alert_id'       => (int) $a['id'],
                    'expedition_id'  => (int) $a['expeditions_id'],
                    'printers_id'    => (int) $a['printers_id'],
                    'printer_name'   => (string) ($a['printer_name'] ?? '?'),
                    'entity_name'    => (string) ($a['entity_name'] ?? ''),
                    'toner_property' => (string) $a['toner_property'],
                    'level_percent'  => $a['level_percent'] !== null ? (int) $a['level_percent'] : null,
                    'statut'         => (string) $a['expedition_statut'],
                    'carrier'        => '',
                    'tracking'       => '',
                    'date_detected'  => (string) ($a['date_alert'] ?? ''),
                    'date_ordered'   => (string) ($a['date_ordered'] ?? ''),
                    'days_since'     => !empty($a['date_alert']) ? max(0, (int) ((time() - strtotime((string) $a['date_alert'])) / 86400)) : 0,
                ];
            }
        }

        // ── 2. Expéditions en retard : expédiées, en transit ou livrées, mais non
        //       posées plus de reminder_days après l'expédition (interrupteur « toujours pas changée ») ──
        $reminder_days = max(1, (int)($config->fields['reminder_days'] ?? 7));
        $late_shipments = PluginPrintgestionConfig::isInstallReminderEnabled();
        $cutoff = date('Y-m-d H:i:s', strtotime("-{$reminder_days} days"));

        $criteria = [
            'SELECT' => [
                'e.id',
                'e.printers_id',
                'e.toner_property',
                'e.statut',
                'e.transport_carrier',
                'e.transport_number',
                'e.date_shipped',
                'e.date_delivered',
                'p.name AS printer_name',
                'e.entities_id',
                'ei.completename AS entity_name',
            ],
            'FROM'      => 'glpi_plugin_printgestion_expeditions AS e',
            'LEFT JOIN' => [
                'glpi_printers AS p' => [
                    'ON' => ['e' => 'printers_id', 'p' => 'id'],
                ],
                'glpi_entities AS ei' => [
                    'ON' => ['e' => 'entities_id', 'ei' => 'id'],
                ],
            ],
            'WHERE' => [
                'e.statut'       => ['shipped', 'transit', 'delivered'],
                'e.date_shipped' => ['<=', $cutoff],
            ],
            'ORDER' => ['e.date_shipped ASC'],
        ];
        if ($entities_id !== null && $entities_id >= 0) {
            $criteria['WHERE']['e.entities_id'] = $entities_id;
        }
        // Cloisonnement client (affichage) : entité de l'envoi, figée à sa création.
        $criteria['WHERE'][] = getEntitiesRestrictCriteria('e', '', '', true);

        foreach ($late_shipments ? $DB->request($criteria) : [] as $e) {
            $days_since = !empty($e['date_shipped'])
                ? max(0, (int)((time() - strtotime((string)$e['date_shipped'])) / 86400))
                : 0;

            $out[] = [
                'kind'             => 'late_shipment',
                'expedition_id'    => (int)$e['id'],
                'printers_id'      => (int)$e['printers_id'],
                'printer_name'     => (string)($e['printer_name'] ?? '?'),
                'entity_name'      => (string)($e['entity_name'] ?? ''),
                'toner_property'   => (string)$e['toner_property'],
                'statut'           => (string)$e['statut'],
                'carrier'          => (string)($e['transport_carrier'] ?? ''),
                'tracking'         => (string)($e['transport_number'] ?? ''),
                'days_since'       => $days_since,
                'date_shipped'     => (string)($e['date_shipped'] ?? ''),
                'date_delivered'   => (string)($e['date_delivered'] ?? ''),
            ];
        }

        // ── 3. Livraisons en retard : parties, non livrées, au-delà du délai du transporteur ──
        $late_delivery = [];
        //       Le pré-filtre en base est en jours calendaires (le plus court des seuils) ; le décompte exact en
        //       jours ouvrés se fait ensuite, il ne s'écrit pas en SQL sans y perdre la lisibilité.
        $criteria = [
            'SELECT' => [
                'e.id',
                'e.printers_id',
                'e.toner_property',
                'e.statut',
                'e.transport_carrier',
                'e.transport_number',
                'e.date_shipped',
                'p.name AS printer_name',
                'e.entities_id',
                'ei.completename AS entity_name',
            ],
            'FROM'      => 'glpi_plugin_printgestion_expeditions AS e',
            'LEFT JOIN' => [
                'glpi_printers AS p'  => ['ON' => ['e' => 'printers_id', 'p' => 'id']],
                'glpi_entities AS ei' => ['ON' => ['e' => 'entities_id', 'ei' => 'id']],
            ],
            'WHERE' => [
                'e.statut'       => ['shipped', 'transit'],
                'e.date_shipped' => ['<=', date('Y-m-d H:i:s', strtotime('-' . PluginPrintgestionDelivery::shortestDelay() . ' days'))],
            ],
            'ORDER' => ['e.date_shipped ASC'],
        ];
        if ($entities_id !== null) {
            $criteria['WHERE']['e.entities_id'] = $entities_id;
        }
        $criteria['WHERE'][] = getEntitiesRestrictCriteria('e', '', '', true);

        foreach ($DB->request($criteria) as $e) {
            $carrier   = (string) ($e['transport_carrier'] ?? '');
            $threshold = PluginPrintgestionDelivery::delayThreshold($carrier);
            $elapsed   = PluginPrintgestionDelivery::businessDaysSince((string) $e['date_shipped']);
            if ($elapsed < $threshold) {
                continue;
            }
            $late_delivery[(int) $e['id']] = true;
            $out[] = [
                'kind'           => 'late_delivery',
                'expedition_id'  => (int) $e['id'],
                'printers_id'    => (int) $e['printers_id'],
                'printer_name'   => (string) ($e['printer_name'] ?? '?'),
                'entity_name'    => (string) ($e['entity_name'] ?? ''),
                'toner_property' => (string) $e['toner_property'],
                'statut'         => (string) $e['statut'],
                'carrier'        => $carrier,
                'tracking'       => (string) ($e['transport_number'] ?? ''),
                'days_since'     => $elapsed,
                'threshold'      => $threshold,
                'date_shipped'   => (string) ($e['date_shipped'] ?? ''),
            ];
        }

        // ── 4. Commandes sans nouvelles : « En attente » depuis plus de reminder_days, ni départ de notre stock ni
        //       livraison directe enregistrés. Toujours active : sans elle, la cartouche resterait verrouillée en silence.
        foreach (PluginPrintgestionExpedition::listStaleOrders($reminder_days, $entities_id) as $row) {
            // Déjà sur la carte « posée avant l'envoi » : une seule carte, celle qui dit quoi décider.
            if (isset($early_ids[(int) $row['expedition_id']])) {
                continue;
            }
            $out[] = $row;
        }

        // Un envoi parti depuis longtemps et jamais livré tombe dans les deux alertes : « pose non constatée » et
        // « livraison en retard ». Une seule ligne, et c'est la seconde qui la garde — courir après une pose quand le
        // colis n'est jamais arrivé envoie le technicien au mauvais endroit.
        if (!empty($late_delivery)) {
            $out = array_values(array_filter($out, static fn(array $row): bool => $row['kind'] !== 'late_shipment'
                || !isset($late_delivery[(int) ($row['expedition_id'] ?? 0)])));
        }

        return $out;
    }

    /** Alerte « cartouche posée avant l'envoi » (table des alertes, comme « mauvaise imprimante »). */
    const ALERT_EARLY_INSTALL = 'early_install';

    /** L'onglet « Alertes » sait-il dessiner la carte « posée avant l'envoi » (PluginPrintgestionPriorityalert) ? */
    public static function isEarlyInstallCardSupported(): bool {
        return class_exists('PluginPrintgestionPriorityalert')
            && isset(PluginPrintgestionPriorityalert::KIND_CODES[self::ALERT_EARLY_INSTALL]);
    }

    /**
     * Pose détectée ou confirmée d'un toner : la cartouche est neuve, ce qui valait pour l'ancienne tombe — sa mise en
     * veille « jusqu'au remplacement », sa mise en veille datée (réglage install_resets : une veille d'un an survivait au
     * changement) et le « niveau figé suspect » forcé à la main.
     */
    public static function onInstall(int $printers_id, string $property): void {
        if ($printers_id <= 0 || $property === '') {
            return;
        }
        self::clearSnooze($printers_id, $property, PluginPrintgestionConfig::getTonerSetting('install_resets') !== 1);
        PluginPrintgestionToneroverride::clearForToner($printers_id, $property);
    }

    // ── Mises en veille : « Ne plus alerter pendant… » et « Ne plus alerter jusqu'au remplacement » ──

    const SNOOZES = 'glpi_plugin_printgestion_alert_snoozes';

    /** Hausse qui suffit à voir une cartouche entamée ou rechargée, si le toner n'est plus en alerte (points). */
    const SNOOZE_MIN_RISE = 10;

    /** Colonnes de « jusqu'au remplacement » présentes ? Base pas encore complétée : veilles datées seulement. */
    private static function hasReplacedColumns(): bool {
        global $DB;
        return $DB->fieldExists(self::SNOOZES, 'until_replaced');
    }

    /**
     * Met en veille l'alerte de plusieurs toners, écrite en groupe. Une veille déjà en place est remplacée : elle repart
     * de maintenant.
     *
     * @param array $slots          [['printers_id' => int, 'property' => string], ...]
     * @param int   $days           durée, ou délai au plus tard pour « jusqu'au remplacement »
     * @param bool  $until_replaced la veille s'arrête d'elle-même quand la nouvelle cartouche est vue
     */
    public static function snooze(array $slots, int $days, bool $until_replaced = false): bool {
        global $DB;

        $extended = self::hasReplacedColumns();
        if (empty($slots) || $days <= 0 || ($until_replaced && !$extended)) {
            return false;
        }
        $printer_ids = array_values(array_unique(array_map('intval', array_column($slots, 'printers_id'))));
        $scopes      = [];
        foreach ($DB->request(['SELECT' => ['id', 'entities_id', 'is_recursive'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $printer_ids]]) as $printer) {
            $scopes[(int) $printer['id']] = ['entities_id' => (int) $printer['entities_id'], 'is_recursive' => (int) $printer['is_recursive']];
        }
        // Niveau de départ relu dans l'inventaire : c'est lui que la nouvelle cartouche devra dépasser.
        $levels = PluginPrintgestionSnmpadapter::getLevels($printer_ids);
        $rows   = [];
        foreach ($slots as $slot) {
            $printers_id = (int) $slot['printers_id'];
            $property    = (string) $slot['property'];
            if (!isset($scopes[$printers_id]) || $property === '') {
                return false;
            }
            $parsed = $levels[$printers_id][$property] ?? null;
            $rows[] = $scopes[$printers_id] + [
                'printers_id'    => $printers_id,
                'toner_property' => $property,
                'snooze_until'   => date('Y-m-d H:i:s', strtotime("+{$days} days")),
                'users_id'       => (int) (Session::getLoginUserID() ?: 0),
                'date_creation'  => date('Y-m-d H:i:s'),
            ] + ($extended ? [
                'until_replaced' => $until_replaced ? 1 : 0,
                'level_ref'      => !empty($parsed['usable']) ? (int) $parsed['value'] : null,
                'cleared_since'  => null,
            ] : []);
        }
        $DB->beginTransaction();
        try {
            self::clearSnoozes($slots);
            PluginPrintgestionSchema::insertBulk(self::SNOOZES, $rows);
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('alertes', 'Mise en veille des alertes annulée : rien n\'est changé.', $e);
            return false;
        }
        return true;
    }

    /**
     * Veilles à juger, « printers_id|propriété » => veille : celles en cours (active), et celles « jusqu'au remplacement »
     * arrivées à leur date limite sans remplacement constaté — l'alerte est revenue, l'écran dit pourquoi. judged : la
     * veille tombe quand la nouvelle cartouche est vue (une veille datée, seulement avec le réglage install_resets).
     */
    private static function loadSnoozes(?array $printer_ids, string $now): array {
        global $DB;

        $extended = self::hasReplacedColumns();
        $resets   = PluginPrintgestionConfig::getTonerSetting('install_resets') === 1;
        $running  = ['snooze_until' => ['>', $now]];
        $where    = $extended ? ['OR' => [$running, ['until_replaced' => 1]]] : $running;
        if ($printer_ids !== null) {
            $where['printers_id'] = array_values(array_unique(array_map('intval', $printer_ids))) ?: [0];
        }
        $out = [];
        foreach ($DB->request(['FROM' => self::SNOOZES, 'WHERE' => $where]) as $r) {
            $until_replaced = (int) ($r['until_replaced'] ?? 0) === 1;
            $out[$r['printers_id'] . '|' . $r['toner_property']] = [
                'id'             => (int) $r['id'],
                'printers_id'    => (int) $r['printers_id'],
                'toner_property' => (string) $r['toner_property'],
                'snooze_until'   => (string) $r['snooze_until'],
                'date_creation'  => (string) $r['date_creation'],
                'until_replaced' => $until_replaced,
                'level_ref'      => isset($r['level_ref']) ? (int) $r['level_ref'] : null,
                'cleared_since'  => $r['cleared_since'] ?? null,
                'active'         => (string) $r['snooze_until'] > $now,
                'judged'         => $extended && ($until_replaced || $resets),
            ];
        }
        return $out;
    }

    /**
     * Toner en pourcentage : la cartouche a-t-elle été changée depuis la mise en veille ? Toujours une hausse mesurée
     * depuis le plus bas niveau vu : au moins $delta points, ou SNOOZE_MIN_RISE si le toner n'est plus en alerte. « Plus
     * en alerte » seul ne prouve rien (les jours restants varient), et un toner tombé à 0 % attend encore sa cartouche.
     * Une veille datée ne tombe ici que pour un toner alors sans pourcentage ; les autres, à la pose détectée.
     *
     * @param array $snooze   veille de loadSnoozes()
     * @param int   $level    niveau lu maintenant
     * @param array $readings relevés du toner ['reading_date', 'level_percent']
     * @param bool  $in_alert le toner serait-il en alerte sans sa veille ?
     */
    public static function isReplaced(array $snooze, int $level, array $readings, bool $in_alert, int $delta): bool {
        $since  = (string) $snooze['date_creation'];
        $before = array_filter($readings, static fn(array $r): bool => (string) $r['reading_date'] <= $since);
        if ($snooze['level_ref'] === null) {
            // Il se chiffre maintenant. Veille datée d'avant la 1.0.6 : des relevés plus anciens qu'elle disent qu'il
            // était déjà en pourcentage.
            return $level >= PluginPrintgestionCartridgehistory::STATE_INSTALL_MIN_LEVEL && ($snooze['until_replaced'] || $before === []);
        }
        if (!$snooze['until_replaced']) {
            return false;
        }
        $lowest = min([$snooze['level_ref'], ...array_map(static fn(array $r): int => (int) $r['level_percent'], array_values(array_diff_key($readings, $before)))]);
        return $level - $lowest >= $delta || ($level - $lowest >= self::SNOOZE_MIN_RISE && !$in_alert);
    }

    /**
     * Toner sans pourcentage : la cartouche a-t-elle été changée ? Oui quand l'imprimante ne le dit plus vide ni presque
     * vide depuis STATE_FRESH_DAYS jours, par une lecture récente et postérieure à la mise en veille (secouer une
     * cartouche efface un « presque vide » un moment). Imprimante muette ou niveau inconnu : rien de prouvé, le décompte
     * est gardé tel quel.
     *
     * @return array{0: bool, 1: ?string} [changée, plus dite vide depuis]
     */
    public static function judgeState(array $snooze, string $last_read, ?string $state, ?array $parsed, string $now): array {
        if ($state !== null) {
            return [false, null];
        }
        $limit = date('Y-m-d H:i:s', strtotime($now) - PluginPrintgestionCartridgehistory::STATE_FRESH_DAYS * DAY_TIMESTAMP);
        if (!PluginPrintgestionCartridgehistory::isStateCleared($last_read, (string) $snooze['date_creation'], $limit, $state, $parsed)) {
            return [false, $snooze['cleared_since']];
        }
        $since = $snooze['cleared_since'] ?? $now;
        return [$since <= $limit, $since];
    }

    /**
     * Veilles « jusqu'au remplacement » en cours de ces imprimantes : « printers_id|propriété » => ['since', 'until',
     * 'author']. La cartouche est déjà traitée : PluginPrintgestionGuard refuse d'en commander une autre.
     *
     * @param int[] $printer_ids
     */
    public static function getReplacementSnoozes(array $printer_ids): array {
        global $DB;

        $out = [];
        if (empty($printer_ids) || !self::hasReplacedColumns()) {
            return $out;
        }
        foreach ($DB->request([
            'SELECT'    => ['s.printers_id', 's.toner_property', 's.snooze_until', 's.date_creation', 's.users_id', 'u.name AS login', 'u.realname', 'u.firstname'],
            'FROM'      => self::SNOOZES . ' AS s',
            'LEFT JOIN' => ['glpi_users AS u' => ['ON' => ['s' => 'users_id', 'u' => 'id']]],
            'WHERE'     => ['s.printers_id' => $printer_ids, 's.until_replaced' => 1, 's.snooze_until' => ['>', date('Y-m-d H:i:s')]],
        ]) as $r) {
            $out[$r['printers_id'] . '|' . $r['toner_property']] = [
                'since'  => (string) $r['date_creation'],
                'until'  => (string) $r['snooze_until'],
                'author' => self::snoozeAuthor($r),
            ];
        }
        return $out;
    }

    /** Auteur d'une veille, lu avec elle (users_id, login, realname, firstname) : aucune requête de plus. */
    public static function snoozeAuthor(array $row): string {
        return empty($row['login'])
            ? __('GLPI', 'printgestion')
            : formatUserName((int) $row['users_id'], $row['login'], $row['realname'], $row['firstname']);
    }

    /** Lève les veilles de plusieurs toners (« Réactiver les alertes »). Mêmes $slots que snooze(). */
    public static function clearSnoozes(array $slots): bool {
        global $DB;

        $wanted = [];
        foreach ($slots as $slot) {
            $wanted[(int) $slot['printers_id'] . '|' . (string) $slot['property']] = (int) $slot['printers_id'];
        }
        $ids = [];
        foreach ($wanted === [] ? [] : $DB->request([
            'SELECT' => ['id', 'printers_id', 'toner_property'],
            'FROM'   => self::SNOOZES,
            'WHERE'  => ['printers_id' => array_values(array_unique($wanted))],
        ]) as $r) {
            if (isset($wanted[$r['printers_id'] . '|' . $r['toner_property']])) {
                $ids[] = (int) $r['id'];
            }
        }
        return $ids === [] || (bool) $DB->delete(self::SNOOZES, ['id' => $ids]);
    }

    /** Lève la veille d'un toner ; $replaced_only : seulement si elle court jusqu'au remplacement. */
    public static function clearSnooze(int $printers_id, string $property, bool $replaced_only = false): bool {
        global $DB;

        if ($replaced_only && !self::hasReplacedColumns()) {
            return true;
        }
        return (bool) $DB->delete(self::SNOOZES, [
            'printers_id'    => $printers_id,
            'toner_property' => $property,
        ] + ($replaced_only ? ['until_replaced' => 1] : []));
    }

    /**
     * Marque une alerte comme résolue (action manuelle "Ignorer").
     */
    public static function resolveAlert(int $alert_id): bool {
        global $DB;
        if ($alert_id <= 0) {
            return false;
        }
        return (bool)$DB->update('glpi_plugin_printgestion_alerts', [
            'is_resolved' => 1,
        ], ['id' => $alert_id]);
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
