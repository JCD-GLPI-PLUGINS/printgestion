<?php
/**
 * PluginPrintgestionPrinterrate — tarif à la page propre à une imprimante, prioritaire sur celui de son contrat.
 *
 * Le tarif N&B / couleur se règle d'abord par contrat (PluginPrintgestionContractrate, fiche du contrat). Une
 * imprimante peut avoir le sien, type par type : un tarif N&B saisi sur l'imprimante remplace celui du contrat, un
 * champ laissé vide garde celui du contrat. getRatesForPrinter() est le seul endroit qui décide du tarif facturé :
 * facturation, export Excel et tableau de l'onglet « Coût à la page » passent tous par lui ; la carte de l'onglet
 * (PrinterCostsTab::describeRate()) dit d'où il vient, avec la même règle. L'écran ne propose un tarif propre que sur
 * demande (« Définir un tarif pour cette imprimante ») : sans lui, le tarif du contrat vaut d'office.
 *
 * Forfait de l'imprimante (contract_price, beta3) : prix mensuel facturé en plus des pages (Easy Print, rare), saisi
 * sur l'imprimante seulement. Vide : aucun, et rien n'est ajouté nulle part. Sur une période, prix × mois au prorata
 * des jours couverts (PluginPrintgestionPeriod::monthsInForce()).
 *
 * Contrat choisi (contracts_id, 1.0.8) : pour une imprimante liée à plusieurs contrats en cours, celui dont le tarif
 * s'applique. Vide : choix automatique. Il ne sert que les jours où ce contrat est en cours et a un tarif ; les autres
 * jours, le choix automatique reprend (PluginPrintgestionContractrate::chooseContract()).
 *
 * Tarifs datés : un changement s'applique à partir d'une date (le 1er du mois en cours par défaut). Le tarif d'avant
 * part dans printerratehistories avec ses dates : une période passée se refacture aux tarifs de l'époque, et l'export
 * d'un mois déjà facturé redonne les chiffres envoyés. Le tarif, le forfait et le contrat choisi s'enregistrent
 * chacun de leur côté : changer l'un ne déplace jamais les dates des autres (planChange()).
 *
 * Table créée à l'installation et par « Mettre à jour » (PluginPrintgestionSchema::install()).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterrate extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_contrats';

    /** Tarifs d'avant (du … au …) : ceux qui ne sont plus en vigueur. */
    const HISTORY_TABLE = 'glpi_plugin_printgestion_printerratehistories';

    /** Tarifs propres en vigueur déjà lus : printers_id => ['nb', 'color', 'price', 'contract', 'from', 'to']. */
    private static ?array $overrides = null;

    /** Tarifs propres d'avant déjà lus : printers_id => [['nb', 'color', 'price', 'contract', 'from', 'to'], …], du plus ancien au plus récent. */
    private static ?array $history = null;

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_printerrates';
        }
        return parent::getTable($classname);
    }

    static function getTypeName($nb = 0) {
        return _n('Tarif d\'imprimante', 'Tarifs d\'imprimante', $nb, 'printgestion');
    }

    /** Une ligne de tarif (en vigueur ou d'avant) : tarifs, forfait, contrat choisi, dates (vides : sans borne). */
    private static function versionOf(array $row): array {
        $date = static fn($value): ?string => ($value === null || $value === '') ? null : substr((string) $value, 0, 10);
        return [
            'nb'    => ($row['rate_nb'] ?? null) === null ? null : (float) $row['rate_nb'],
            'color' => ($row['rate_color'] ?? null) === null ? null : (float) $row['rate_color'],
            'price' => ($row['contract_price'] ?? null) === null ? null : (float) $row['contract_price'],
            'contract' => (int) ($row['contracts_id'] ?? 0) ?: null,
            'from'  => $date($row['date_start'] ?? null),
            'to'    => $date($row['date_end'] ?? null),
        ];
    }

    /**
     * Tarifs propres de toutes les imprimantes, lus en une requête (printers_id => ['nb' => ?float, 'color' => ?float,
     * 'price' => ?float, 'contract' => ?int, 'from' => ?date]). price : forfait mensuel facturé en plus des
     * pages (Easy Print) ; contract : contrat choisi.
     */
    private static function getOverrides(): array {
        global $DB;

        if (self::$overrides === null) {
            self::$overrides = [];
            // Toutes les colonnes : la date d'application n'existe qu'une fois la colonne posée (Schema::ensureLate()).
            foreach ($DB->request(['FROM' => self::getTable()]) as $row) {
                self::$overrides[(int) $row['printers_id']] = ['to' => null] + self::versionOf($row);
            }
        }
        return self::$overrides;
    }

    /** Tarifs propres d'avant de toutes les imprimantes, en une requête (table courte : une ligne par changement). */
    private static function getHistory(): array {
        global $DB;

        if (self::$history === null) {
            self::$history = [];
            try {
                foreach ($DB->request(['FROM' => self::HISTORY_TABLE, 'ORDER' => ['printers_id', 'date_start', 'id']]) as $row) {
                    self::$history[(int) $row['printers_id']][] = self::versionOf($row);
                }
            } catch (Throwable $e) {
                // Table pas encore posée (droits de la base) : pas d'historique, les tarifs en vigueur valent partout.
                self::$history = [];
            }
        }
        return self::$history;
    }

    /** Oublie les tarifs lus (après un enregistrement, ou d'un calcul à l'autre dans une tâche longue). */
    public static function resetCache(): void {
        self::$overrides = null;
        self::$history   = null;
    }

    /** Tarif propre d'une imprimante, type par type (null : celui du contrat), son forfait (null : aucun), son contrat choisi. */
    public static function getOverride(int $printers_id): array {
        return self::getOverrides()[$printers_id] ?? ['nb' => null, 'color' => null, 'price' => null, 'contract' => null, 'from' => null, 'to' => null];
    }

    /** Toutes les versions du tarif propre d'une imprimante, de la plus ancienne à celle en vigueur. */
    public static function getOverrideVersions(int $printers_id): array {
        $versions = self::getHistory()[$printers_id] ?? [];
        if (isset(self::getOverrides()[$printers_id])) {
            $versions[] = self::getOverrides()[$printers_id];
        }
        return $versions;
    }

    /** Tarif propre en vigueur le jour donné (la version la plus récente qui le couvre), null partout s'il n'y en a pas. */
    public static function overrideAt(int $printers_id, string $date): array {
        return self::versionAt(self::getOverrideVersions($printers_id), $date);
    }

    /** Même règle, sur des versions déjà lues (de la plus ancienne à celle en vigueur). */
    public static function versionAt(array $versions, string $date): array {
        $found = ['nb' => null, 'color' => null, 'price' => null, 'contract' => null];
        foreach ($versions as $version) {
            if (($version['from'] === null || $version['from'] <= $date) && ($version['to'] === null || $version['to'] >= $date)) {
                $found = ['nb' => $version['nb'], 'color' => $version['color'], 'price' => $version['price'], 'contract' => $version['contract'] ?? null];
            }
        }
        return $found;
    }

    /** Suites de jours où l'imprimante a son propre forfait, quel que soit son montant : liste de ['from' (null : depuis toujours), 'to' (null : sans fin)]. */
    public static function priceSpans(array $versions): array {
        $out = [];
        foreach ($versions as $version) {
            if ((float) $version['price'] <= 0) {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['to'] !== null && $version['from'] !== null && $version['from'] <= self::shift($out[$last]['to'], '+1 day')) {
                $out[$last]['to'] = $version['to'];
            } else {
                $out[] = ['from' => $version['from'], 'to' => $version['to']];
            }
        }
        return $out;
    }

    /** Le jour d'avant, le jour d'après. */
    private static function shift(string $day, string $step): string {
        return date('Y-m-d', strtotime($day . ' ' . $step));
    }

    /** Jours où une version commence, ou suit la fin d'une autre : du plus ancien au plus récent, sans doublon. */
    private static function changeDays(array $versions): array {
        $days = [];
        foreach ($versions as $version) {
            foreach ([$version['from'], $version['to'] !== null ? self::shift($version['to'], '+1 day') : null] as $day) {
                if ($day !== null) {
                    $days[$day] = $day;
                }
            }
        }
        sort($days);
        return $days;
    }

    /** Le forfait du contrat s'applique ce jour-là ($pauses : PluginPrintgestionContractfee::pausesFor()). */
    private static function pausedOn(array $pauses, string $day): bool {
        return array_filter($pauses, static fn(array $pause): bool => $pause['from'] <= $day && ($pause['to'] === null || $pause['to'] >= $day)) !== [];
    }

    /** Valeurs $keys (nb, color, price, contract) appliquées un jour donné. */
    private static function amountsAt(array $versions, array $keys, string $day): array {
        return array_intersect_key(self::versionAt($versions, $day), array_flip($keys));
    }

    /**
     * Ce qu'un changement donne à partir de sa date (règle sans base, testée seule) : les champs de $change prennent leur
     * nouvelle valeur pour tous les jours qui suivent, les autres gardent la leur, jour par jour. Changer le tarif ne
     * touche donc pas le forfait ni ses dates, et inversement.
     *
     * @param array $versions versions du tarif propre, de la plus ancienne à celle en vigueur
     * @param array $change   champs changés seulement, parmi nb, color, price, contract (null : tarif du contrat, aucun prix, choix
     *                        automatique)
     * @param array $pauses   jours où le forfait ne vaut pas, le contrat ayant le sien (PluginPrintgestionContractfee::pausesFor())
     * @return array versions à partir de $from ; la dernière n'a pas de fin (to null) sauf si plus rien n'est propre ensuite
     */
    public static function planChange(array $versions, string $from, array $change, array $pauses = []): array {
        $days = array_values(array_filter(self::changeDays(array_merge($versions, $pauses)), static fn(string $day): bool => $day > $from));
        $out  = [];
        array_unshift($days, $from);
        foreach ($days as $i => $day) {
            $values = array_merge(self::versionAt($versions, $day), $change);
            if (self::pausedOn($pauses, $day)) {
                $values['price'] = null;
            }
            $to     = isset($days[$i + 1]) ? self::shift($days[$i + 1], '-1 day') : null;
            $last   = count($out) - 1;
            if ($last >= 0 && self::sameValues($out[$last], $values)) {
                $out[$last]['to'] = $to;
                continue;
            }
            $out[] = $values + ['from' => $day, 'to' => $to];
        }
        return array_values(array_filter($out, static fn(array $v): bool => $v['nb'] !== null || $v['color'] !== null || $v['price'] !== null || $v['contract'] !== null));
    }

    /**
     * Un changement prévu est repoussé (règle sans base) : les montants $keys d'avant valent jusqu'à la veille de $to, ceux
     * qui étaient prévus ensuite. Les autres montants ne bougent pas.
     *
     * @param array $pauses voir planChange()
     * @return array versions à partir de $planned, comme planChange()
     */
    public static function planDelay(array $versions, string $planned, string $to, array $keys, array $pauses = []): array {
        $eve = self::shift($to, '-1 day');
        $out = [];
        foreach (self::planChange($versions, $planned, self::amountsAt($versions, $keys, self::shift($planned, '-1 day')), $pauses) as $version) {
            if ($version['from'] <= $eve) {
                $out[] = ['to' => $version['to'] === null || $version['to'] > $eve ? $eve : $version['to']] + $version;
            }
        }
        return array_merge($out, self::planChange($versions, $to, [], $pauses));
    }

    /**
     * Ce que la fenêtre d'un montant propose (règle sans base) : le dernier montant saisi ; s'il est retiré ensuite, celui
     * d'aujourd'hui ; sinon le premier à venir. Toujours avec son propre premier jour, jamais celui de son retrait.
     *
     * @param string[] $keys nb et color, ou price (contrat choisi : contractProposal())
     * @return ?array les montants, 'from' (premier jour, null : depuis toujours) et 'next' (jour du changement d'après, null :
     *                aucun) ; null quand l'imprimante n'en a pas
     */
    public static function proposal(array $versions, array $keys, string $today): ?array {
        $later = array_filter(self::changeDays($versions), static fn(string $day): bool => $day > $today);
        foreach (array_merge(['9999-12-31', $today], $later) as $day) {
            $amounts = self::amountsAt($versions, $keys, $day);
            if (array_filter($amounts, static fn($amount): bool => $amount !== null) !== []) {
                return $amounts + ['from' => self::stretch($versions, $keys, $day)['from'], 'next' => self::nextChange($versions, $keys, $day)];
            }
        }
        return null;
    }

    /**
     * Ce que la fenêtre « Changer de contrat » propose (règle sans base) : le dernier choix enregistré, « Automatique » compris,
     * avec son premier jour. Un retour prévu à l'automatique s'y voit donc, et se repousse en changeant sa date.
     *
     * @return ?array 'contract' (null : automatique) et 'from' ; null quand aucun contrat n'est choisi, ni aujourd'hui ni ensuite
     */
    public static function contractProposal(array $versions, string $today): ?array {
        return self::proposal($versions, ['contract'], $today) === null ? null
            : self::amountsAt($versions, ['contract'], '9999-12-31') + ['from' => self::stretch($versions, ['contract'], '9999-12-31')['from']];
    }

    /** Premier jour, après celui donné, où les montants $keys changent (null : jamais). */
    public static function nextChange(array $versions, array $keys, string $day): ?string {
        $to = self::stretch($versions, $keys, $day)['to'];
        return $to === null ? null : self::shift($to, '+1 day');
    }

    /**
     * Du … au … autour d'un jour : la suite de jours où les champs $keys (nb, color, price, contract) gardent les mêmes montants (règle
     * sans base). Les dates d'une version sont celles de son dernier changement, quel qu'il soit : un forfait ajouté en
     * décembre ne fait pas commencer en décembre un tarif de juin.
     *
     * @return array ['from' => ?Y-m-d (null : depuis toujours), 'to' => ?Y-m-d (null : sans fin)]
     */
    public static function stretch(array $versions, array $keys, string $day): array {
        $out = ['from' => null, 'to' => null];
        foreach (self::changeDays($versions) as $change) {
            $eve = self::shift($change, '-1 day');
            if (self::amountsAt($versions, $keys, $change) === self::amountsAt($versions, $keys, $eve)) {
                continue;
            }
            if ($change > $day) {
                $out['to'] = $eve;
                break;
            }
            $out['from'] = $change;
        }
        return $out;
    }

    /** Deux versions aux mêmes montants, avec le même contrat choisi (un tarif à 0 € n'est pas un tarif absent). */
    private static function sameValues(array $a, array $b): bool {
        return $a['nb'] === $b['nb'] && $a['color'] === $b['color'] && $a['price'] === $b['price'] && $a['contract'] === $b['contract'];
    }

    /** Jours de ]début, fin] où le tarif propre change : une période se coupe là pour être facturée aux bons tarifs. */
    public static function boundaries(int $printers_id, string $start, string $end): array {
        return array_values(array_filter(self::changeDays(self::getOverrideVersions($printers_id)), static fn(string $day): bool => $day > $start && $day <= $end));
    }

    /**
     * Tarif appliqué à une imprimante : le sien type par type, sinon celui du contrat. price : son propre forfait mensuel
     * (null s'il n'en a pas) ; ceux du contrat sont dans PluginPrintgestionContractfee.
     *
     * @param ?array  $contract_rates Tarifs du contrat déjà lus (['nb', 'color']) ; null : lus ici
     * @param ?string $date           jour du tarif (facturation d'une période) ; null : le tarif en vigueur
     * @return array ['nb' => float, 'color' => float, 'nb_own' => bool, 'color_own' => bool, 'price' => ?float]
     */
    public static function getRatesForPrinter(int $printers_id, ?array $contract_rates = null, ?string $date = null): array {
        $contract_rates ??= PluginPrintgestionContractrate::getRatesForContract(
            PluginPrintgestionContractrate::getContractIdForPrinter($printers_id),
            $date
        );
        $own = $date === null ? self::getOverride($printers_id) : self::overrideAt($printers_id, $date);
        return [
            'nb'        => $own['nb'] ?? (float) $contract_rates['nb'],
            'color'     => $own['color'] ?? (float) $contract_rates['color'],
            'nb_own'    => $own['nb'] !== null,
            'color_own' => $own['color'] !== null,
            'price'     => $own['price'],
        ];
    }

    /** Forfait sur une période : prix mensuel × mois (au prorata, PluginPrintgestionPeriod::monthsInForce), arrondi au centime. */
    public static function contractPriceFor(?float $monthly, float $months): float {
        return ($monthly === null || $monthly <= 0 || $months <= 0) ? 0.0 : round($monthly * $months, 2);
    }

    /** Forfait lisible : « 15,00 €/mois × 3 mois = 45,00 € » (onglet de l'imprimante), sans le total si $with_total est faux (export). */
    public static function describeContractPrice(float $monthly, float $months, bool $with_total = true): string {
        $text = sprintf(__('%1$s/mois × %2$s mois', 'printgestion'), PluginPrintgestionBilling::formatMoney($monthly), PluginPrintgestionPeriod::formatMonths($months));
        return $with_total ? $text . ' = ' . PluginPrintgestionBilling::formatMoney(self::contractPriceFor($monthly, $months)) : $text;
    }

    /** Date « applicable à partir du » saisie : vide = le 1er du mois en cours ; false si invalide. */
    public static function parseFrom(string $raw): string|false {
        $raw = trim($raw);
        if ($raw === '') {
            return date('Y-m-01');
        }
        return (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $raw, $m) && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) ? $raw : false;
    }

    /** Modifier le tarif d'une imprimante : droit d'édition des tarifs (module Contrats) et droit d'écriture sur elle. */
    public static function canEditFor(Printer $printer): bool {
        return Session::haveRight(self::$rightname, UPDATE) && $printer->can((int) $printer->getID(), UPDATE);
    }

    /** Un tarif saisi : vide = celui du contrat (null) ; sinon nombre positif, 6 décimales au plus. false si invalide. */
    public static function parseRate(string $raw): float|null|false {
        $raw = str_replace([' ', "\u{00A0}", "\u{202F}", '€'], '', trim($raw));
        $raw = str_replace(',', '.', $raw);
        if ($raw === '') {
            return null;
        }
        return preg_match('/^\d{1,4}(\.\d{1,6})?$/', $raw) ? (float) $raw : false;
    }

    /** Un forfait saisi (€ par mois) : vide = aucun (null) ; sinon nombre positif, 2 décimales au plus. false si invalide. */
    public static function parsePrice(string $raw): float|null|false {
        $raw = str_replace([' ', "\u{00A0}", "\u{202F}", '€'], '', trim($raw));
        $raw = str_replace(',', '.', $raw);
        if ($raw === '') {
            return null;
        }
        return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw) ? (float) $raw : false;
    }

    /**
     * Enregistre le tarif propre d'une imprimante, son forfait, ou les deux, applicables à partir d'une date. Un
     * champ à null n'est pas touché ; un champ vide revient au tarif du contrat (ou retire le forfait) à partir de
     * cette date. Règles des dates : applyChange(). Un forfait s'arrête de lui-même les jours où son contrat en a un, et reprend après.
     *
     * @param ?bool  $unchanged rendu vrai quand rien n'a été enregistré parce que rien ne changeait
     * @param ?array $pause     rendu : premiers jours, à venir ou passés, laissés au forfait du contrat (['from', 'to'])
     * @return string[] erreurs (vide : enregistré, ou inchangé)
     */
    public static function saveFor(Printer $printer, ?string $raw_nb, ?string $raw_color, ?string $raw_price = null, string $raw_from = '', ?bool &$unchanged = null, ?array &$pause = null): array {
        $unchanged = false;
        $pause     = null;
        $change    = [];
        $errors    = [];
        foreach (['nb' => [$raw_nb, __('Tarif N&B', 'printgestion')], 'color' => [$raw_color, __('Tarif Couleur', 'printgestion')]] as $key => [$raw, $label]) {
            if ($raw === null) {
                continue;
            }
            $change[$key] = self::parseRate($raw);
            if ($change[$key] === false) {
                $errors[] = sprintf(__('%s : nombre positif attendu (6 décimales au plus), ou vide pour le tarif du contrat.', 'printgestion'), $label);
            }
        }
        if ($raw_price !== null) {
            $change['price'] = self::parsePrice($raw_price);
            if ($change['price'] === false) {
                $errors[] = __('Forfait mensuel : montant positif attendu (2 décimales au plus), ou vide s\'il n\'y en a pas.', 'printgestion');
            }
        }
        $from = self::parseFrom($raw_from);
        if ($from === false) {
            $errors[] = __('Applicable à partir du : une date valide.', 'printgestion');
        }
        if (!empty($errors)) {
            return $errors;
        }
        // Un forfait sur le contrat ou sur l'imprimante, jamais les deux : il serait compté deux fois.
        $pauses = (float) ($change['price'] ?? 0) > 0 ? PluginPrintgestionContractfee::pausesFor((int) $printer->getID(), (int) $printer->fields['entities_id'], $from) : [];
        if ($pauses !== [] && $pauses[0]['from'] <= $from) {
            return [$pauses[0]['to'] === null
                ? sprintf(__('Forfait non enregistré : le contrat « %s » en a déjà un, il serait compté deux fois. Un forfait de plus s\'ajoute dans l\'onglet « Coûts » du contrat ; pour retirer celui de l\'imprimante, videz le champ.', 'printgestion'), $pauses[0]['contract'])
                : sprintf(__('Forfait non enregistré : le contrat « %1$s » en a un jusqu\'au %2$s, il serait compté deux fois. Faites commencer celui de l\'imprimante le %3$s.', 'printgestion'), $pauses[0]['contract'],
                    Html::convDate($pauses[0]['to']), Html::convDate(self::shift($pauses[0]['to'], '+1 day')))];
        }
        $errors = self::applyChange($printer, $change, $from, $unchanged, $pauses);
        $pause  = $errors === [] && !$unchanged ? $pauses[0] ?? null : null;
        return $errors;
    }

    /**
     * Contrat dont le tarif s'applique à une imprimante liée à plusieurs, à partir d'une date (0 : choix automatique). Refusé
     * si ce contrat n'est pas proposé ce jour-là : lié, visible depuis le client de l'imprimante, en cours, avec un tarif.
     *
     * @param ?bool $unchanged rendu vrai quand ce choix était déjà enregistré
     * @return string[] erreurs (vide : enregistré, ou inchangé)
     */
    public static function saveContractFor(Printer $printer, int $contracts_id, string $raw_from = '', ?bool &$unchanged = null): array {
        $unchanged = false;
        $from      = self::parseFrom($raw_from);
        if ($from === false) {
            return [__('Applicable à partir du : une date valide.', 'printgestion')];
        }
        if ($contracts_id > 0) {
            $day     = max($from, date('Y-m-d'));
            $choices = PluginPrintgestionContractrate::choicesFor((int) $printer->getID(), (int) $printer->fields['entities_id'], $day);
            if (empty($choices[$contracts_id]['rated'])) {
                return [sprintf(__('Contrat non enregistré : le %s, il n\'est pas en cours, n\'a pas de tarif ou n\'est plus lié à cette imprimante.', 'printgestion'), Html::convDate($day))];
            }
        }
        return self::applyChange($printer, ['contract' => $contracts_id > 0 ? $contracts_id : null], $from, $unchanged);
    }

    /**
     * Écrit un changement déjà contrôlé, à partir de sa date. Le tarif d'avant reste dans l'historique jusqu'à la veille : une
     * période déjà facturée garde ses chiffres. Une date antérieure au début du tarif en vigueur est une correction : il est
     * remplacé à partir d'elle, et l'historique raccourci d'autant. Rien de changé à partir d'aujourd'hui (ou de la date, si
     * elle est à venir) : rien n'est touché, la date seule ne fait pas un nouveau tarif, et un tarif déjà retiré garde ses
     * derniers jours. Un changement encore à venir, lui, s'avance ou se repousse (planDelay()).
     *
     * @param array $change champs changés seulement (planChange())
     * @param array $pauses jours où un nouveau forfait ne vaut pas (planChange())
     * @return string[] erreurs
     */
    private static function applyChange(Printer $printer, array $change, string $from, ?bool &$unchanged, array $pauses = []): array {
        global $DB;

        $printers_id = (int) $printer->getID();
        $base        = [
            'printers_id' => $printers_id,
            'users_id'    => (int) Session::getLoginUserID(),
            'entities_id' => (int) $printer->fields['entities_id'],
        ];
        $archive     = $base + ['date_creation' => date('Y-m-d H:i:s'), 'is_recursive' => (int) ($printer->fields['is_recursive'] ?? 0)];
        $columns     = static fn(array $version): array => ['rate_nb' => $version['nb'], 'rate_color' => $version['color'], 'contract_price' => $version['price'], 'contracts_id' => (int) $version['contract'], 'date_start' => $version['from']];

        // Relu en base, pas dans le cache : c'est ce qu'on réécrit.
        try {
            $history = iterator_to_array($DB->request(['FROM' => self::HISTORY_TABLE, 'WHERE' => ['printers_id' => $printers_id], 'ORDER' => ['date_start', 'id']]), false);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('facturation', sprintf('Imprimante %d : historique des tarifs illisible.', $printers_id), $e);
            return [__('Historique des tarifs indisponible : rien n\'a été enregistré (détail dans le journal printgestion).', 'printgestion')];
        }
        $row      = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['printers_id' => $printers_id]])->current();
        $current  = is_array($row) ? ['to' => null] + self::versionOf($row) : null;
        $versions = array_map([self::class, 'versionOf'], $history);
        $all      = $current === null ? $versions : array_merge($versions, [$current]);
        $today    = date('Y-m-d');
        // Forfait du contrat en cours aujourd'hui : le changement ne vaut que pour des jours passés, c'est là qu'on compare.
        $since    = self::pausedOn($pauses, $today) ? $from : max($from, $today);
        if (self::planChange($all, $since, $change, $pauses) === self::planChange($all, $since, [], $pauses)) {
            $planned = self::stretch($all, array_keys($change), $since)['from'];
            if ($planned === null || $planned <= $today || $planned >= $from) {
                // Rien ne change : ni nouvelle version, ni historique (raccourcir l'historique d'une imprimante sans tarif
                // propre ferait perdre ses derniers jours à un tarif retiré).
                $unchanged = true;
                return [];
            }
            // Ces montants étaient prévus plus tôt : le changement est repoussé à la date demandée.
            $plan = self::planDelay($all, $planned, $from, array_keys($change), $pauses);
            $from = $planned;
        } else {
            $plan = self::planChange($all, $from, $change, $pauses);
        }
        $eve = self::shift($from, '-1 day');

        // Un seul bloc : jamais un historique raccourci sans le tarif qui le remplace.
        $DB->beginTransaction();
        try {
            foreach ($history as $i => $old) {
                [$start, $end] = [$versions[$i]['from'], $versions[$i]['to']];
                if ($start !== null && $start >= $from) {
                    // Remplacé par le plan : rien ne doit couvrir deux fois un jour.
                    $DB->delete(self::HISTORY_TABLE, ['id' => (int) $old['id']]);
                } elseif ($end === null || $end >= $eve) {
                    if ($plan !== [] && $plan[0]['from'] === $from && self::sameValues($plan[0], $versions[$i])) {
                        // Retour aux montants de juste avant (saisie annulée) : la même version continue.
                        $plan[0]['from'] = $start;
                        $DB->delete(self::HISTORY_TABLE, ['id' => (int) $old['id']]);
                    } elseif ($end !== $eve) {
                        $DB->update(self::HISTORY_TABLE, ['date_end' => $eve], ['id' => (int) $old['id']]);
                    }
                }
            }
            if ($current !== null && ($current['from'] === null || $current['from'] < $from)) {
                // L'ancien tarif reste celui des jours d'avant.
                $DB->insert(self::HISTORY_TABLE, $archive + $columns($current) + ['date_end' => $eve]);
            }
            $open = $plan !== [] && $plan[count($plan) - 1]['to'] === null ? array_pop($plan) : null;
            foreach ($plan as $version) {
                $DB->insert(self::HISTORY_TABLE, $archive + $columns($version) + ['date_end' => $version['to']]);
            }
            // Écrit en direct : CommonDBTM::update() prend « 0 € » pour « vide » et n'enregistrerait pas ce tarif.
            if ($open === null) {
                $DB->delete(self::getTable(), ['printers_id' => $printers_id]);
            } elseif ($current !== null) {
                $DB->update(self::getTable(), $base + $columns($open) + ['date_mod' => date('Y-m-d H:i:s')], ['printers_id' => $printers_id]);
            } else {
                $DB->insert(self::getTable(), $base + $columns($open) + ['date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
            }
            $DB->commit();
        } catch (Throwable $e) {
            $DB->rollBack();
            PluginPrintgestionLogger::error('facturation', sprintf('Imprimante %d : tarif non enregistré.', $printers_id), $e);
            return [__('Tarif non enregistré : rien n\'a changé (détail dans le journal printgestion).', 'printgestion')];
        }
        self::resetCache();
        // Facturation et export : recalcul au prochain affichage, sans attendre la fin du cache de 10 minutes.
        PluginPrintgestionBilling::invalidateCache();
        return [];
    }
}
