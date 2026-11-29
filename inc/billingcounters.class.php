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

    /**
     * Pages d'une série de valeurs d'un compteur (déjà triées par date), chute après chute.
     *   - chute puis retour au niveau d'avant plus loin : relevé aberrant vers le bas, ignoré ;
     *   - chute qui retombe au-dessus du point de départ de la course : relevés d'avant aberrants vers le haut, ignorés ;
     *   - chute sous le point de départ, sans retour : remise à zéro ; on compte jusqu'à la chute puis depuis elle.
     *
     * @param array $values [['date' => …, 'value' => int], …]
     * @return array ['pages' => int, 'resets' => [dates], 'anomalies' => [dates], 'backwards' => bool]
     */
    public static function runs(array $values): array {
        $out = ['pages' => 0, 'resets' => [], 'anomalies' => [], 'backwards' => false];
        $n   = count($values);
        if ($n === 0) {
            return $out;
        }
        $base = $values[0]['value'];
        $kept = [0];                // indices gardés dans la course en cours
        $prev = $base;
        for ($k = 1; $k < $n; $k++) {
            $value = $values[$k]['value'];
            if (!self::isDrop($prev, $value)) {
                $kept[] = $k;
                $prev   = $value;
                continue;
            }
            if (self::reaches($value, $base)) {
                // Retombe dans la course : les relevés au-dessus de celui-ci, depuis le dernier qui ne le dépasse pas,
                // étaient trop hauts (saisie erronée).
                while (count($kept) > 1 && self::isDrop($values[end($kept)]['value'], $value)) {
                    $out['anomalies'][] = $values[array_pop($kept)]['date'];
                }
                $kept[] = $k;
                $prev   = $value;
                continue;
            }
            // Sous le départ de la course : relevé trop bas si le compteur revient plus loin au niveau d'avant…
            $recovers = null;
            for ($j = $k + 1; $j < $n; $j++) {
                if (self::reaches($values[$j]['value'], $prev)) {
                    $recovers = $j;
                    break;
                }
            }
            if ($recovers !== null) {
                for ($j = $k; $j < $recovers; $j++) {
                    $out['anomalies'][] = $values[$j]['date'];
                }
                $k = $recovers - 1;
                continue;
            }
            // … sinon remise à zéro : la course s'arrête au relevé d'avant, une autre commence ici.
            $out['pages']   += max(0, $prev - $base);
            $out['resets'][] = $values[$k]['date'];
            $base = $value;
            $prev = $value;
            $kept = [$k];
        }
        if ($prev < $base) {
            // Petite baisse jamais rattrapée (dans la tolérance) : rien à compter, mais à regarder.
            $out['backwards'] = true;
        }
        $out['pages'] += max(0, $prev - $base);
        return $out;
    }

    /**
     * Pages de chaque partie d'une période.
     *
     * @param array $readings relevés triés par date (extract()) ; le premier peut précéder la période (relevé de départ)
     * @param array $parts    [[début, fin], …] contigus, du premier au dernier jour de la période
     * @param array $options  is_color (imprimante couleur), skip_partial (écarter les relevés sans couleur),
     *                        reset_segments (compter de part et d'autre d'une remise à zéro ; sinon fin − début, 0 au plus bas)
     * @return array une entrée par partie : ['nb', 'color', 'total', 'start' => ?relevé, 'end' => ?relevé,
     *               'readings' => int (relevés retenus dans la partie), 'flags' => [['code', 'level', 'dates']]]
     */
    public static function measure(array $readings, array $parts, array $options = []): array {
        $is_color = !empty($options['is_color']);
        $skip     = $options['skip_partial'] ?? true;
        $resets   = $options['reset_segments'] ?? true;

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

        $out = [];
        foreach (array_values($parts) as $index => [$from, $to]) {
            // Départ : le dernier relevé avant la partie ; à défaut (première partie seulement), le premier de la partie.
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
            if ($si === null && $index === 0) {
                foreach ($readings as $i => $reading) {
                    if ($reading['date'] >= $from && $reading['date'] <= $to) {
                        $si = $i;
                        break;
                    }
                }
            }
            $inside = count(array_filter($readings, static fn(array $r) => $r['date'] >= $from && $r['date'] <= $to));
            $result = [
                'nb' => 0, 'color' => 0, 'total' => 0,
                'start'    => $si !== null ? $readings[$si] : null,
                'end'      => $ei !== null ? $readings[$ei] : null,
                'readings' => $inside,
                'flags'    => [],
            ];
            $since = $si !== null ? $readings[$si]['date'] : $from;
            $skipped = array_values(array_filter($partials, static fn(string $d) => $d >= $since && $d <= $to));
            if ($skipped !== []) {
                $result['flags'][] = ['code' => 'partial', 'level' => 'warning', 'dates' => $skipped];
            }
            if ($si !== null && $ei !== null && $ei >= $si) {
                $span = array_slice($readings, $si, $ei - $si + 1);
                if ($resets) {
                    $total = self::runs(array_map(static fn(array $r) => ['date' => $r['date'], 'value' => $r['total']], $span));
                    $color = self::runs(array_map(static fn(array $r) => ['date' => $r['date'], 'value' => $r['color']], $span));
                    $result['total'] = $total['pages'];
                    $result['color'] = $color['pages'];
                    $resets_at    = array_values(array_unique(array_merge($total['resets'], $color['resets'])));
                    $anomalies_at = array_values(array_unique(array_merge($total['anomalies'], $color['anomalies'])));
                    if ($resets_at !== []) {
                        $result['flags'][] = ['code' => 'reset', 'level' => 'warning', 'dates' => $resets_at];
                    }
                    if ($anomalies_at !== []) {
                        $result['flags'][] = ['code' => 'anomaly', 'level' => 'warning', 'dates' => $anomalies_at];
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
     * Saut anormal ? Pages de la partie au-delà de $factor × le rythme habituel (pages par jour sur les 90 jours d'avant)
     * × les jours de la partie, et au-delà de $min_pages. Rythme inconnu (imprimante neuve, remise à zéro juste avant) :
     * jamais un saut. $factor <= 0 : détection coupée.
     */
    public static function isJump(int $pages, ?float $daily, int $days, float $factor, int $min_pages): bool {
        if ($factor <= 0 || $daily === null || $days <= 0) {
            return false;
        }
        return $pages > max($min_pages, $factor * $daily * $days);
    }

    /**
     * Rythme habituel : pages par jour entre le premier relevé des 90 jours d'avant et le relevé de départ. Null si
     * l'écart est nul ou si le compteur a baissé entre les deux (remise à zéro, relevé faux : rien à comparer).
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
     * Faut-il lire tous les relevés de la période (et non seulement le premier et le dernier) ? Oui quand la période est
     * coupée en parties, quand le compteur a baissé entre le début et la fin, ou quand l'un des deux relevés d'une
     * imprimante couleur n'a pas de compteur couleur. Le cas courant (compteur qui monte, relevés complets) n'en a pas
     * besoin : deux relevés suffisent, le parc entier reste à quelques requêtes.
     */
    public static function needsDetail(?array $start, ?array $end, bool $is_color, bool $split, bool $skip_partial): bool {
        if ($split) {
            return true;
        }
        if ($start === null || $end === null) {
            return false;
        }
        if (self::isDrop($start['total'], $end['total']) || ($is_color && self::isDrop($start['color'], $end['color']))) {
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
