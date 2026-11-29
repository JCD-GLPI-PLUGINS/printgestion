<?php
/**
 * PluginPrintgestionBillingcounters — pages imprimées sur une période à partir des relevés de compteurs, sans base de
 * données (testé seul : .github/ci/test_billing_counters.php). Les relevés sont lus par
 * PluginPrintgestionPrinterCostsTab::getReadingsForPrinters() ; la facturation (PluginPrintgestionBilling) découpe la
 * période en parties (changement de client, de tarif) et demande ici les pages de chacune.
 *
 * Ce qui ne doit jamais donner une facture fausse sans rien dire :
 *   - relevé sans compteur couleur d'une imprimante couleur (page client, saisie partielle, inventaire incomplet) :
 *     écarté, le relevé complet le plus proche sert à sa place — sinon un mois tout en N&B, le suivant tout en couleur ;
 *   - compteur remis à zéro (carte remplacée) : les pages de part et d'autre de la chute sont comptées ;
 *   - relevé aberrant isolé (faute de frappe vers le haut ou vers le bas) : ignoré, le compteur reprend sa course ;
 *   - compteur en baisse sans explication : 0 page, signalé ;
 * et chaque cas est signalé (« À vérifier ») : un signalement ne retire jamais de pages, il dit pourquoi les regarder.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionBillingcounters {

    /** Baisse tolérée entre deux relevés (pages) avant d'y voir une anomalie : bruit des sous-compteurs. */
    const DROP_MIN = 100;

    /** Baisse tolérée en part du compteur précédent (2 %), si elle dépasse DROP_MIN. */
    const DROP_RATIO = 0.02;

    /** Jours avant la période sur lesquels se mesure le rythme habituel d'une imprimante (détection des sauts). */
    const LOOKBACK_DAYS = 90;

    /**
     * Compteurs d'un relevé natif — logique universelle pour toutes marques. GLPI stocke brut ce que remonte l'agent,
     * sans fusion : selon la marque, bw_pages direct (Canon, certains Ricoh), sous-compteurs bw_prints + bw_copies (HP,
     * Xerox) ou juste total_pages (inventaires partiels).
     *   1. TOTAL : le plus grand des trois — total_pages, bw_pages + color_pages, prints + copies ;
     *   2. COULEUR : le plus grand de color_pages et color_prints + color_copies ;
     *   3. N&B = TOTAL − COULEUR.
     *
     * @return array ['date' => Y-m-d|'', 'total' => int, 'color' => int, 'nb' => int]
     */
    public static function extract(?array $row): array {
        if (!is_array($row)) {
            return ['date' => '', 'total' => 0, 'color' => 0, 'nb' => 0];
        }
        $int   = static fn(string $key): int => (int) ($row[$key] ?? 0);
        $total = max($int('total_pages'), $int('bw_pages') + $int('color_pages'), $int('bw_prints') + $int('color_prints') + $int('bw_copies') + $int('color_copies'));
        $color = max($int('color_pages'), $int('color_prints') + $int('color_copies'));
        return ['date' => substr((string) ($row['date'] ?? ''), 0, 10), 'total' => $total, 'color' => $color, 'nb' => max(0, $total - $color)];
    }

    /** Relevé sans compteur couleur : un total, mais aucune page couleur (n'a de sens que pour une imprimante couleur). */
    public static function isPartial(array $reading): bool {
        return $reading['total'] > 0 && $reading['color'] === 0;
    }

    /** Baisse au-delà du bruit des sous-compteurs ? */
    public static function isDrop(int $before, int $after): bool {
        return $after < $before - max(self::DROP_MIN, (int) floor($before * self::DROP_RATIO));
    }

    /** Valeur à peu près atteinte (même tolérance que isDrop) : le compteur a repris sa course. */
    private static function reaches(int $value, int $level): bool {
        return !self::isDrop($level, $value);
    }

    /** Nombre de relevés d'affilée qu'on accepte d'écarter comme fautes de frappe ; au-delà, c'est une vraie chute. */
    const ANOMALY_MAX = 2;

    /**
     * Relevés aberrants et remises à zéro d'une série de valeurs d'un compteur (triées par date). À chaque chute :
     *   - le compteur retrouve, dans les ANOMALY_MAX relevés suivants, le niveau d'avant : relevés trop bas, écartés ;
     *   - sinon il retrouve le niveau d'avant les ANOMALY_MAX derniers relevés : ceux-là étaient trop hauts, écartés ;
     *   - sinon c'est une vraie chute (carte remplacée, même d'occasion avec son propre compteur) : remise à zéro.
     * Les relevés d'après la période, quand il y en a, servent à juger son dernier relevé.
     *
     * @param array $values [['date' => …, 'value' => int], …]
     * @return array ['anomalies' => [indices], 'resets' => [indices]]
     */
    public static function classify(array $values): array {
        $n   = count($values);
        $out = ['anomalies' => [], 'resets' => []];
        if ($n < 2) {
            return $out;
        }
        $kept = [0];
        $k    = 1;
        while ($k < $n) {
            $value = $values[$k]['value'];
            $prev  = $values[end($kept)]['value'];
            if (!self::isDrop($prev, $value)) {
                $kept[] = $k++;
                continue;
            }
            // Relevés trop bas : le compteur revient au niveau d'avant juste après.
            $recover = null;
            for ($j = $k + 1; $j < $n && $j <= $k + self::ANOMALY_MAX; $j++) {
                if (self::reaches($values[$j]['value'], $prev)) {
                    $recover = $j;
                    break;
                }
            }
            if ($recover !== null) {
                for ($j = $k; $j < $recover; $j++) {
                    $out['anomalies'][] = $j;
                }
                $kept[] = $recover;
                $k      = $recover + 1;
                continue;
            }
            // Relevés trop hauts : la valeur retrouve celle d'avant eux.
            $spikes = null;
            for ($back = 1; $back <= self::ANOMALY_MAX && $back < count($kept); $back++) {
                if (self::reaches($value, $values[$kept[count($kept) - 1 - $back]]['value'])) {
                    $spikes = array_slice($kept, -$back);
                    break;
                }
            }
            if ($spikes !== null) {
                foreach ($spikes as $i) {
                    $out['anomalies'][] = $i;
                }
                $kept   = array_slice($kept, 0, count($kept) - count($spikes));
                $kept[] = $k++;
                continue;
            }
            $out['resets'][] = $k;
            $kept[]          = $k++;
        }
        sort($out['anomalies']);
        return $out;
    }

    /**
     * Pages d'une série de valeurs déjà nettoyée (classify()) : chaque course, de chute en chute, compte de son premier
     * à son dernier relevé.
     *
     * @return array ['pages' => int, 'resets' => [indices], 'backwards' => bool]
     */
    private static function pagesOf(array $values): array {
        $out = ['pages' => 0, 'resets' => [], 'backwards' => false];
        if ($values === []) {
            return $out;
        }
        $values = array_values($values);
        $base   = $values[0];
        $prev   = $base;
        for ($i = 1, $n = count($values); $i < $n; $i++) {
            $value = $values[$i];
            if (self::isDrop($prev, $value)) {
                $out['pages']    += max(0, $prev - $base);
                $out['backwards'] = $out['backwards'] || $prev < $base;
                $out['resets'][]  = $i;
                $base = $value;
            }
            $prev = $value;
        }
        // Petite baisse jamais rattrapée (dans la tolérance) : rien à compter, mais à regarder.
        $out['backwards'] = $out['backwards'] || $prev < $base;
        $out['pages']    += max(0, $prev - $base);
        return $out;
    }

    /**
     * Pages d'une série de valeurs d'un compteur (déjà triées par date) : relevés aberrants écartés, remises à zéro
     * comptées de part et d'autre (classify()).
     *
     * @param array $values [['date' => …, 'value' => int], …]
     * @return array ['pages' => int, 'resets' => [dates], 'anomalies' => [dates], 'backwards' => bool]
     */
    public static function runs(array $values): array {
        $values = array_values($values);
        $class  = self::classify($values);
        $bad    = array_flip($class['anomalies']);
        $clean  = array_values(array_filter($values, static fn($i) => !isset($bad[$i]), ARRAY_FILTER_USE_KEY));
        $pages  = self::pagesOf(array_column($clean, 'value'));
        return [
            'pages'     => $pages['pages'],
            'resets'    => array_map(static fn(int $i) => $clean[$i]['date'], $pages['resets']),
            'anomalies' => array_map(static fn(int $i) => $values[$i]['date'], $class['anomalies']),
            'backwards' => $pages['backwards'],
        ];
    }

    /**
     * Pages de chaque partie d'une période.
     *
     * @param array $readings relevés triés par date (extract()) : ceux de la période, et autour d'elle quand le
     *                        chargeur les a lus (90 jours avant pour le rythme et le relevé de départ, un mois après
     *                        pour juger le dernier relevé)
     * @param array $parts    [[début, fin], …] contigus, du premier au dernier jour de la période
     * @param array $options  is_color (imprimante couleur), skip_partial (écarter les relevés sans couleur),
     *                        reset_segments (relevés aberrants écartés, remise à zéro comptée de part et d'autre ;
     *                        sinon fin − début, 0 au plus bas)
     * @return array une entrée par partie : ['nb', 'color', 'total', 'start' => ?relevé, 'end' => ?relevé,
     *               'readings' => int (relevés retenus dans la partie), 'flags' => [['code', 'level', 'dates']],
     *               'daily' => ?float (rythme d'avant la période), 'confirmed' => bool (un relevé suit la partie),
     *               'last_step' => int (pages du dernier relevé de la partie)]
     */
    public static function measure(array $readings, array $parts, array $options = []): array {
        $is_color = !empty($options['is_color']);
        $skip     = $options['skip_partial'] ?? true;
        $resets   = $options['reset_segments'] ?? true;
        $parts    = array_values($parts);

        usort($readings, static fn(array $a, array $b) => strcmp($a['date'], $b['date']));
        $partials = [];
        if ($is_color && $skip) {
            $complete = [];
            foreach ($readings as $reading) {
                if (self::isPartial($reading)) {
                    $partials[] = $reading['date'];
                } else {
                    $complete[] = $reading;
                }
            }
            $readings = $complete;
        }
        // Relevés aberrants écartés une fois pour toute la série (relevés d'avant et d'après compris) : chaque partie
        // part et finit sur des relevés justes.
        $anomalies = [];
        if ($resets) {
            $series = static fn(string $key) => array_map(static fn(array $r) => ['date' => $r['date'], 'value' => $r[$key]], $readings);
            $bad    = self::classify($series('total'))['anomalies'];
            if ($is_color) {
                $bad = array_merge($bad, self::classify($series('color'))['anomalies']);
            }
            $bad = array_flip($bad);
            foreach (array_keys($bad) as $i) {
                $anomalies[] = $readings[$i]['date'];
            }
            $readings = array_values(array_filter($readings, static fn($i) => !isset($bad[$i]), ARRAY_FILTER_USE_KEY));
            sort($anomalies);
        }

        $out   = [];
        $daily = null;
        foreach ($parts as $index => [$from, $to]) {
            // Départ : le dernier relevé avant la partie ; à défaut (imprimante neuve, quelle que soit la partie), le
            // premier relevé de la partie.
            $si = null;
            $ei = null;
            foreach ($readings as $i => $reading) {
                if ($reading['date'] < $from) {
                    $si = $i;
                }
                if ($reading['date'] <= $to) {
                    $ei = $i;
                }
            }
            if ($si === null) {
                foreach ($readings as $i => $reading) {
                    if ($reading['date'] >= $from && $reading['date'] <= $to) {
                        $si = $i;
                        break;
                    }
                }
            }
            if ($index === 0) {
                $daily = self::dailyBefore($readings, $from, $si);
            }
            $inside = count(array_filter($readings, static fn(array $r) => $r['date'] >= $from && $r['date'] <= $to));
            $result = [
                'nb' => 0, 'color' => 0, 'total' => 0,
                'start'     => $si !== null ? $readings[$si] : null,
                'end'       => $ei !== null ? $readings[$ei] : null,
                'readings'  => $inside,
                'flags'     => [],
                'daily'     => $daily,
                'confirmed' => $readings !== [] && end($readings)['date'] > $to,
                'last_step' => 0,
            ];
            $since   = $si !== null ? $readings[$si]['date'] : $from;
            $skipped = array_values(array_filter($partials, static fn(string $d) => $d >= $since && $d <= $to));
            if ($skipped !== []) {
                $result['flags'][] = ['code' => 'partial', 'level' => 'warning', 'dates' => $skipped];
            }
            $wrong = array_values(array_filter($anomalies, static fn(string $d) => $d >= $since && $d <= $to));
            if ($wrong !== []) {
                $result['flags'][] = ['code' => 'anomaly', 'level' => 'warning', 'dates' => $wrong];
            }
            // Relevé de départ plus bas que celui juste avant lui : remise à zéro ou relevé faux à l'entrée de la période.
            if ($index === 0 && $si !== null && $si > 0 && $readings[$si]['date'] < $from
                && (self::isDrop($readings[$si - 1]['total'], $readings[$si]['total'])
                    || ($is_color && self::isDrop($readings[$si - 1]['color'], $readings[$si]['color'])))) {
                $result['flags'][] = ['code' => 'reset_before', 'level' => 'warning', 'dates' => [$readings[$si]['date']]];
            }
            if ($si !== null && $ei !== null && $ei >= $si) {
                $span = array_slice($readings, $si, $ei - $si + 1);
                if ($ei > $si) {
                    $result['last_step'] = max(0, $readings[$ei]['total'] - $readings[$ei - 1]['total']);
                }
                if ($resets) {
                    $total = self::pagesOf(array_column($span, 'total'));
                    $color = self::pagesOf(array_column($span, 'color'));
                    $result['total'] = $total['pages'];
                    $result['color'] = $color['pages'];
                    $resets_at = array_values(array_unique(array_map(static fn(int $i) => $span[$i]['date'], array_merge($total['resets'], $color['resets']))));
                    if ($resets_at !== []) {
                        sort($resets_at);
                        $result['flags'][] = ['code' => 'reset', 'level' => 'warning', 'dates' => $resets_at];
                    }
                    if ($total['backwards'] || $color['backwards']) {
                        $result['flags'][] = ['code' => 'backwards', 'level' => 'warning', 'dates' => [end($span)['date']]];
                    }
                } else {
                    // Ancienne règle (réglage coupé) : fin − début, jamais sous zéro — mais la baisse reste signalée.
                    $first = $span[0];
                    $last  = end($span);
                    $result['total'] = max(0, $last['total'] - $first['total']);
                    $result['color'] = max(0, $last['color'] - $first['color']);
                    if ($last['total'] < $first['total'] || $last['color'] < $first['color']) {
                        $result['flags'][] = ['code' => 'backwards', 'level' => 'warning', 'dates' => [$last['date']]];
                    }
                }
                $result['nb'] = $result['total'] - $result['color'];
                if ($result['nb'] < 0) {
                    // Plus de pages couleur que de pages en tout : compteurs incohérents, la couleur est gardée.
                    $result['nb']      = 0;
                    $result['flags'][] = ['code' => 'color_over_total', 'level' => 'warning', 'dates' => []];
                }
            }
            $out[] = $result;
        }
        return $out;
    }

    /**
     * Rythme habituel avant la période : pages par jour sur les 90 jours d'avant jusqu'au relevé de départ, depuis la
     * dernière remise à zéro s'il y en a eu une (une carte remplacée il y a deux mois ne coupe plus la détection des
     * sauts). Null s'il n'y a pas au moins deux relevés de dates différentes.
     */
    private static function dailyBefore(array $readings, string $period_start, ?int $si): ?float {
        if ($si === null) {
            return null;
        }
        $from = date('Y-m-d', strtotime($period_start . ' -' . self::LOOKBACK_DAYS . ' days'));
        $seq  = array_values(array_filter(array_slice($readings, 0, $si + 1), static fn(array $r) => $r['date'] >= $from));
        for ($i = count($seq) - 1; $i > 0; $i--) {
            if (self::isDrop($seq[$i - 1]['total'], $seq[$i]['total'])) {
                $seq = array_slice($seq, $i);
                break;
            }
        }
        if (count($seq) < 2) {
            return null;
        }
        return self::dailyRate($seq[0], end($seq));
    }

    /**
     * Saut anormal ? Pages de la partie au-delà de $factor × le rythme habituel (pages par jour sur les 90 jours d'avant)
     * × les jours de la partie, et au-delà de $min_pages. Rythme inconnu (imprimante neuve) : jamais un saut. $factor
     * <= 0 : détection coupée.
     */
    public static function isJump(int $pages, ?float $daily, int $days, float $factor, int $min_pages): bool {
        if ($factor <= 0 || $daily === null || $days <= 0) {
            return false;
        }
        return $pages > max($min_pages, $factor * $daily * $days);
    }

    /**
     * Pages par jour entre deux relevés. Null si l'écart est nul ou si le compteur a baissé entre les deux (remise à
     * zéro, relevé faux : rien à comparer).
     */
    public static function dailyRate(?array $lookback, ?array $start): ?float {
        if ($lookback === null || $start === null || $lookback['date'] === '' || $start['date'] <= $lookback['date']) {
            return null;
        }
        $days = (int) (new DateTimeImmutable($lookback['date']))->diff(new DateTimeImmutable($start['date']))->days;
        if ($days <= 0 || $start['total'] < $lookback['total']) {
            return null;
        }
        return ($start['total'] - $lookback['total']) / $days;
    }

    /**
     * Faut-il lire tous les relevés autour de la période (et non seulement le départ, la fin, le relevé du rythme et le
     * relevé suivant) ? Oui quand la période est coupée en parties, quand le compteur baisse (avant le départ, entre le
     * départ et la fin, après la fin), ou quand le départ ou la fin d'une imprimante couleur n'a pas de compteur
     * couleur. Le cas courant (compteur qui monte, relevés complets) n'en a pas besoin : le parc entier reste à quelques
     * requêtes.
     */
    public static function needsDetail(?array $start, ?array $end, bool $is_color, bool $split, bool $skip_partial, ?array $before = null, ?array $next = null): bool {
        if ($split) {
            return true;
        }
        if ($start === null || $end === null) {
            return false;
        }
        $drop = static fn(?array $a, ?array $b): bool => $a !== null && $b !== null
            && (self::isDrop($a['total'], $b['total']) || ($is_color && self::isDrop($a['color'], $b['color'])));
        if ($drop($start, $end) || $drop($before, $start) || $drop($end, $next)) {
            return true;
        }
        return $is_color && $skip_partial && (self::isPartial($start) || self::isPartial($end));
    }

    /**
     * Parties d'une période, coupée aux jours donnés (chaque jour de coupure commence une partie) : [[début, fin], …].
     */
    public static function split(string $start, string $end, array $cuts): array {
        $cuts = array_values(array_unique(array_filter($cuts, static fn(string $d) => $d > $start && $d <= $end)));
        sort($cuts);
        $parts = [];
        $from  = $start;
        foreach ($cuts as $cut) {
            $parts[] = [$from, date('Y-m-d', strtotime($cut . ' -1 day'))];
            $from    = $cut;
        }
        $parts[] = [$from, $end];
        return $parts;
    }

    /**
     * Client (entité) de chaque jour d'une période, d'après les changements d'entité notés par GLPI (historique de
     * l'imprimante) : [[début, fin, entities_id], …]. Un changement noté un jour vaut à partir de ce jour-là ; un
     * changement après la période dit qui était le client pendant (l'entité d'avant ce changement).
     *
     * @param array $changes [['date' => Y-m-d H:i:s, 'old' => int, 'new' => int], …] depuis le début de la période
     */
    public static function entityParts(int $current, array $changes, string $start, string $end): array {
        usort($changes, static fn(array $a, array $b) => strcmp((string) $a['date'], (string) $b['date']));
        $parts  = [];
        $cursor = $start;
        foreach ($changes as $change) {
            $day = substr((string) $change['date'], 0, 10);
            if ($day <= $start) {
                // Changement du premier jour : le client du début est déjà le nouveau, rien à couper.
                continue;
            }
            if ($day > $end) {
                $parts[] = [$cursor, $end, (int) $change['old']];
                $cursor  = null;
                break;
            }
            $parts[] = [$cursor, date('Y-m-d', strtotime($day . ' -1 day')), (int) $change['old']];
            $cursor  = $day;
        }
        if ($cursor !== null) {
            $parts[] = [$cursor, $end, $current];
        }
        // Parties voisines du même client réunies (aller-retour, changement sans effet).
        $merged = [];
        foreach ($parts as $part) {
            $last = count($merged) - 1;
            if ($last >= 0 && $merged[$last][2] === $part[2]) {
                $merged[$last][1] = $part[1];
            } else {
                $merged[] = $part;
            }
        }
        return $merged;
    }
}
