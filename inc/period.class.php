<?php
/**
 * PluginPrintgestionPeriod — périodes proposées pour le coût à la page : écran Facturation (et son export Excel) et
 * onglet « Coût à la page » de la fiche imprimante. Une seule définition pour les deux écrans, côté serveur comme côté
 * navigateur (getBounds() est transmis au script : il n'y a plus de calcul de dates en double en JavaScript).
 *
 *   - current  : mois en cours (du 1er à aujourd'hui) ;
 *   - previous : mois précédent ;
 *   - qAAAA-N  : trimestre N de l'année AAAA ; la liste propose les quatre derniers, trimestre en cours compris (en
 *                janvier, le T4 de l'année d'avant reste proposé). Trimestre en cours : jusqu'à aujourd'hui ;
 *   - custom   : période libre (dates saisies).
 *
 * Sans base de données, testable seul (.github/ci/test_periods.php).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPeriod {

    /** Trimestres proposés dans la liste : les quatre derniers, trimestre en cours compris. */
    const QUARTERS_SHOWN = 4;

    private static function today(?DateTimeImmutable $today): DateTimeImmutable {
        return ($today ?? new DateTimeImmutable('today'))->setTime(0, 0);
    }

    /** Clé d'un trimestre : « q2026-3 ». */
    public static function quarterKey(int $year, int $quarter): string {
        return 'q' . $year . '-' . $quarter;
    }

    /** [année, trimestre] d'une clé de trimestre valide, sinon null. */
    public static function parseQuarter(string $key): ?array {
        if (!preg_match('/^q(\d{4})-([1-4])$/', $key, $m) || (int) $m[1] < 2000 || (int) $m[1] > 2100) {
            return null;
        }
        return [(int) $m[1], (int) $m[2]];
    }

    /** Libellé d'un trimestre : « T3 2026 (juillet – septembre) », « T4 2026 (en cours) ». */
    public static function quarterLabel(int $year, int $quarter, ?DateTimeImmutable $today = null): string {
        $today   = self::today($today);
        $current = (int) $today->format('Y') === $year && (int) ceil((int) $today->format('n') / 3) === $quarter;
        $months  = [
            1 => __('janvier – mars', 'printgestion'),
            2 => __('avril – juin', 'printgestion'),
            3 => __('juillet – septembre', 'printgestion'),
            4 => __('octobre – décembre', 'printgestion'),
        ];
        return sprintf(__('T%1$d %2$d (%3$s)', 'printgestion'), $quarter, $year, $current ? __('en cours', 'printgestion') : $months[$quarter]);
    }

    /** Les QUARTERS_SHOWN derniers trimestres, du plus ancien au plus récent : clé => [année, trimestre]. */
    public static function recentQuarters(?DateTimeImmutable $today = null): array {
        $today   = self::today($today);
        $year    = (int) $today->format('Y');
        $quarter = (int) ceil((int) $today->format('n') / 3);
        $out     = [];
        for ($i = 0; $i < self::QUARTERS_SHOWN; $i++) {
            $out = [self::quarterKey($year, $quarter) => [$year, $quarter]] + $out;
            if (--$quarter === 0) {
                $quarter = 4;
                $year--;
            }
        }
        return $out;
    }

    /**
     * Choix de la liste « Période » : clé => libellé. Un trimestre déjà choisi qui n'est plus parmi les quatre derniers
     * (filtre mémorisé, lien enregistré) reste dans la liste, pour qu'elle affiche ce qui est réellement calculé.
     */
    public static function getChoices(?DateTimeImmutable $today = null, ?string $selected = null): array {
        $choices = [
            'current'  => __('Mois en cours', 'printgestion'),
            'previous' => __('Mois précédent', 'printgestion'),
        ];
        $quarters = self::recentQuarters($today);
        $kept     = $selected !== null ? self::parseQuarter($selected) : null;
        if ($kept !== null && !isset($quarters[$selected])) {
            $quarters = [$selected => $kept] + $quarters;
        }
        foreach ($quarters as $key => [$year, $quarter]) {
            $choices[$key] = self::quarterLabel($year, $quarter, $today);
        }
        $choices['custom'] = __('Période libre', 'printgestion');
        return $choices;
    }

    /** Dates des périodes prédéfinies de la liste (sans « Période libre ») : clé => ['start' => Y-m-d, 'end' => Y-m-d]. */
    public static function getBounds(?DateTimeImmutable $today = null, ?string $selected = null): array {
        $out = [];
        foreach (array_keys(self::getChoices($today, $selected)) as $key) {
            if ($key !== 'custom') {
                $out[$key] = self::boundsOf($key, $today);
            }
        }
        return $out;
    }

    /** Dates d'une période prédéfinie ; null pour « Période libre » ou une clé inconnue. */
    public static function boundsOf(string $key, ?DateTimeImmutable $today = null): ?array {
        $today = self::today($today);
        if ($key === 'current') {
            return ['start' => $today->modify('first day of this month')->format('Y-m-d'), 'end' => $today->format('Y-m-d')];
        }
        if ($key === 'previous') {
            return [
                'start' => $today->modify('first day of previous month')->format('Y-m-d'),
                'end'   => $today->modify('last day of previous month')->format('Y-m-d'),
            ];
        }
        $q = self::parseQuarter($key);
        if ($q === null) {
            return null;
        }
        [$year, $quarter] = $q;
        $start = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, 3 * ($quarter - 1) + 1));
        $end   = $start->modify('+2 months')->modify('last day of this month');
        // Trimestre en cours : jusqu'à aujourd'hui (rien n'est encore imprimé après).
        if ($end > $today && $start <= $today) {
            $end = $today;
        }
        return ['start' => $start->format('Y-m-d'), 'end' => $end->format('Y-m-d')];
    }

    /**
     * Période demandée, validée : [clé, début, fin]. Une période prédéfinie est recalculée à chaque fois (un « mois en
     * cours » mémorisé le 7 novembre reste le mois en cours en décembre) ; « Période libre » garde les dates saisies si
     * elles sont valides, sinon le mois en cours ; une clé inconnue vaut « Mois en cours ».
     */
    public static function resolve(string $key, ?string $start = null, ?string $end = null, ?DateTimeImmutable $today = null): array {
        $date = static fn(?string $d): ?string => ($d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) ? $d : null;
        if ($key === 'custom') {
            $current = self::boundsOf('current', $today);
            return ['custom', $date($start) ?? $current['start'], $date($end) ?? $current['end']];
        }
        $bounds = self::boundsOf($key, $today);
        if ($bounds === null) {
            $key    = 'current';
            $bounds = self::boundsOf('current', $today);
        }
        return [$key, $bounds['start'], $bounds['end']];
    }

    /**
     * Nombre de mois d'une période pour un prix mensuel (prix du contrat) : chaque mois calendaire entamé compte.
     * Un mois (même en cours) = 1, un trimestre = 3, du 15/01 au 14/02 = 2. Dates invalides ou fin avant début : 0.
     */
    public static function monthsCovered(string $start, string $end): int {
        if (!preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $start, $s) || !preg_match('/^(\d{4})-(\d{2})-\d{2}$/', $end, $e) || $end < $start) {
            return 0;
        }
        return ((int) $e[1] * 12 + (int) $e[2]) - ((int) $s[1] * 12 + (int) $s[2]) + 1;
    }

    /**
     * Mois entamés d'une partie de période, sans prorata (réglage coupé) : chaque mois civil de la période est compté
     * une fois, dans la partie qui contient son dernier jour (ou le dernier jour de la période, s'il vient avant). Une
     * période coupée en deux le 16 compte son mois une fois, pas deux ; une période d'un seul tenant donne
     * monthsCovered().
     */
    public static function monthsCoveredInPart(string $from, string $to, string $period_end): int {
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $to < $from) {
            return 0;
        }
        $count  = 0;
        $cursor = (new DateTimeImmutable($from))->modify('first day of this month');
        $last   = new DateTimeImmutable($to);
        while ($cursor <= $last) {
            $closing = min($period_end, $cursor->modify('last day of this month')->format('Y-m-d'));
            if ($closing >= $from && $closing <= $to) {
                $count++;
            }
            $cursor = $cursor->modify('first day of next month');
        }
        return $count;
    }

    /**
     * Mois facturés d'un prix mensuel, au prorata : un mois civil entier compte 1, un mois entamé compte les jours
     * couverts sur les jours du mois (du 1er au 15 juin = 15/30) — un mois et un trimestre entiers donnent exactement 1
     * et 3. $intervals : jours où un contrat est en cours ([début, fin], fin vide = sans fin), null = toute la période.
     * Arrondi à 4 décimales : le montant affiché (prix × mois) retombe sur le montant facturé.
     */
    public static function monthsInForce(string $start, string $end, ?array $intervals = null): float {
        $date = static fn(string $d): ?DateTimeImmutable => preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? new DateTimeImmutable($d) : null;
        $from = $date($start);
        $to   = $date($end);
        if ($from === null || $to === null || $to < $from) {
            return 0.0;
        }
        $total  = 0.0;
        $cursor = $from->modify('first day of this month');
        while ($cursor <= $to) {
            $m_start = max($from, $cursor);
            $m_end   = min($to, $cursor->modify('last day of this month'));
            $days    = self::daysWithin($m_start, $m_end, $intervals);
            $total  += $days / (int) $cursor->format('t');
            $cursor  = $cursor->modify('first day of next month');
        }
        return round($total, 4);
    }

    /** Jours de [$from, $to] couverts par au moins un des intervalles (tous si $intervals est null). */
    private static function daysWithin(DateTimeImmutable $from, DateTimeImmutable $to, ?array $intervals): int {
        $span = static fn(DateTimeImmutable $a, DateTimeImmutable $b): int => $b < $a ? 0 : (int) $a->diff($b)->days + 1;
        if ($intervals === null) {
            return $span($from, $to);
        }
        // Intervalles bornés au mois puis fusionnés : deux contrats qui se chevauchent ne comptent pas deux fois un jour.
        $clipped = [];
        foreach ($intervals as [$a, $b]) {
            $a = max($from, new DateTimeImmutable((string) $a));
            $b = ($b === null || $b === '') ? $to : min($to, new DateTimeImmutable((string) $b));
            if ($a <= $b) {
                $clipped[] = [$a, $b];
            }
        }
        usort($clipped, static fn(array $x, array $y) => $x[0] <=> $y[0]);
        $days = 0;
        $open = null;
        foreach ($clipped as [$a, $b]) {
            if ($open !== null && $a <= $open[1]->modify('+1 day')) {
                $open[1] = max($open[1], $b);
                continue;
            }
            if ($open !== null) {
                $days += $span($open[0], $open[1]);
            }
            $open = [$a, $b];
        }
        return $days + ($open !== null ? $span($open[0], $open[1]) : 0);
    }

    /** « 3 », « 0,5 », « 0,9667 » : un nombre de mois tel qu'il est facturé (4 décimales au plus, sans zéros inutiles). */
    public static function formatMonths(float $months): string {
        return rtrim(rtrim(number_format($months, 4, ',', ' '), '0'), ',');
    }

    /** « du 01/07/2026 au 30/09/2026 », dates au format de GLPI. */
    public static function describe(string $start, string $end): string {
        return sprintf(__('du %1$s au %2$s', 'printgestion'), Html::convDate($start), Html::convDate($end));
    }

    /**
     * Période d'un export (à côté de chaque client) : « Période du 01/07/2026 au 30/09/2026 (T3 2026) » — le trimestre
     * seulement si les dates sont bien les siennes (un trimestre en cours s'arrête à la date de l'export).
     */
    public static function exportLabel(string $key, string $start, string $end): string {
        $label   = sprintf(__('Période %s', 'printgestion'), self::describe($start, $end));
        $quarter = self::parseQuarter($key);
        if ($quarter !== null && (self::boundsOf($key)['start'] ?? '') === $start) {
            $label .= ' ' . sprintf(__('(T%1$d %2$d)', 'printgestion'), $quarter[1], $quarter[0]);
        }
        return $label;
    }
}
