<?php
/**
 * PluginPrintgestionPrinterrate — tarif à la page propre à une imprimante, prioritaire sur celui de son contrat.
 *
 * Le tarif N&B / couleur se règle d'abord par contrat (PluginPrintgestionContractrate, fiche du contrat). Une
 * imprimante peut avoir le sien, type par type : un tarif N&B saisi sur l'imprimante remplace celui du contrat, un
 * champ laissé vide garde celui du contrat. getRatesForPrinter() est le seul endroit qui décide du tarif d'une
 * imprimante : facturation, export Excel et onglet « Coût à la page » passent tous par lui.
 *
 * Prix du contrat (contract_price, beta3) : forfait mensuel facturé en plus des pages (forfait Easy Print, rare), saisi
 * sur l'imprimante seulement. Vide : aucun, et rien n'est ajouté nulle part. Sur une période, prix × mois au prorata
 * des jours couverts (PluginPrintgestionPeriod::monthsInForce()).
 *
 * Tarifs datés : un changement s'applique à partir d'une date (le 1er du mois en cours par défaut). Le tarif d'avant
 * part dans printerratehistories avec ses dates : une période passée se refacture aux tarifs de l'époque, et l'export
 * d'un mois déjà facturé redonne les chiffres envoyés.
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

    /** Tarifs propres en vigueur déjà lus : printers_id => ['nb', 'color', 'price', 'from', 'to']. */
    private static ?array $overrides = null;

    /** Tarifs propres d'avant déjà lus : printers_id => [['nb', 'color', 'price', 'from', 'to'], …], du plus ancien au plus récent. */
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

    /** Une ligne de tarif (en vigueur ou d'avant) : tarifs, prix du contrat, dates (vides : sans borne). */
    private static function versionOf(array $row): array {
        $date = static fn($value): ?string => ($value === null || $value === '') ? null : substr((string) $value, 0, 10);
        return [
            'nb'    => ($row['rate_nb'] ?? null) === null ? null : (float) $row['rate_nb'],
            'color' => ($row['rate_color'] ?? null) === null ? null : (float) $row['rate_color'],
            'price' => ($row['contract_price'] ?? null) === null ? null : (float) $row['contract_price'],
            'from'  => $date($row['date_start'] ?? null),
            'to'    => $date($row['date_end'] ?? null),
        ];
    }

    /**
     * Tarifs propres de toutes les imprimantes, lus en une requête (printers_id => ['nb' => ?float, 'color' => ?float,
     * 'price' => ?float, 'from' => ?date]). price : prix du contrat, forfait mensuel facturé en plus des pages (Easy Print).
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

    /** Tarif propre d'une imprimante, type par type (null : celui du contrat), et son prix du contrat (null : aucun). */
    public static function getOverride(int $printers_id): array {
        return self::getOverrides()[$printers_id] ?? ['nb' => null, 'color' => null, 'price' => null, 'from' => null, 'to' => null];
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
        $found = ['nb' => null, 'color' => null, 'price' => null];
        foreach (self::getOverrideVersions($printers_id) as $version) {
            if (($version['from'] === null || $version['from'] <= $date) && ($version['to'] === null || $version['to'] >= $date)) {
                $found = ['nb' => $version['nb'], 'color' => $version['color'], 'price' => $version['price']];
            }
        }
        return $found;
    }

    /** Jours de ]début, fin] où le tarif propre change : une période se coupe là pour être facturée aux bons tarifs. */
    public static function boundaries(int $printers_id, string $start, string $end): array {
        $out = [];
        foreach (self::getOverrideVersions($printers_id) as $version) {
            foreach ([$version['from'], $version['to'] !== null ? date('Y-m-d', strtotime($version['to'] . ' +1 day')) : null] as $day) {
                if ($day !== null && $day > $start && $day <= $end) {
                    $out[$day] = $day;
                }
            }
        }
        sort($out);
        return array_values($out);
    }

    /**
     * Tarif appliqué à une imprimante : le sien type par type, sinon celui du contrat. price : son prix du contrat
     * (forfait mensuel, null s'il n'en a pas) ; il n'existe que sur l'imprimante, jamais sur le contrat.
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

    /** Prix du contrat sur une période : prix mensuel × mois (au prorata, PluginPrintgestionPeriod::monthsInForce), arrondi au centime. */
    public static function contractPriceFor(?float $monthly, float $months): float {
        return ($monthly === null || $monthly <= 0 || $months <= 0) ? 0.0 : round($monthly * $months, 2);
    }

    /** Prix du contrat lisible : « 15,00 €/mois × 3 mois = 45,00 € » (onglet de l'imprimante), sans le total si $with_total est faux (export). */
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

    /** Un prix du contrat saisi (€ par mois) : vide = aucun (null) ; sinon nombre positif, 2 décimales au plus. false si invalide. */
    public static function parsePrice(string $raw): float|null|false {
        $raw = str_replace([' ', "\u{00A0}", "\u{202F}", '€'], '', trim($raw));
        $raw = str_replace(',', '.', $raw);
        if ($raw === '') {
            return null;
        }
        return preg_match('/^\d{1,8}(\.\d{1,2})?$/', $raw) ? (float) $raw : false;
    }

    /**
     * Enregistre le tarif propre d'une imprimante et son prix du contrat, applicables à partir d'une date (les trois
     * champs vides : retour au tarif du contrat, sans prix du contrat, à partir de cette date). Le tarif d'avant reste
     * dans l'historique jusqu'à la veille : une période déjà facturée garde ses chiffres. Une date antérieure au début
     * du tarif en vigueur est une correction : il est remplacé, et l'historique raccourci d'autant. Mêmes montants que
     * le tarif en vigueur (ou trois champs vides sans tarif propre) : rien n'est touché, la date seule ne fait pas un
     * nouveau tarif — le formulaire propose toujours le 1er du mois.
     *
     * @param ?bool $unchanged rendu vrai quand rien n'a été enregistré parce que rien ne changeait
     * @return string[] erreurs (vide : enregistré, ou inchangé)
     */
    public static function saveFor(Printer $printer, string $raw_nb, string $raw_color, string $raw_price = '', string $raw_from = '', ?bool &$unchanged = null): array {
        $unchanged = false;
        global $DB;

        $nb    = self::parseRate($raw_nb);
        $color = self::parseRate($raw_color);
        $price = self::parsePrice($raw_price);
        $from  = self::parseFrom($raw_from);
        $errors = [];
        foreach ([[$nb, __('Tarif N&B', 'printgestion')], [$color, __('Tarif Couleur', 'printgestion')]] as [$value, $label]) {
            if ($value === false) {
                $errors[] = sprintf(__('%s : nombre positif attendu (6 décimales au plus), ou vide pour le tarif du contrat.', 'printgestion'), $label);
            }
        }
        if ($price === false) {
            $errors[] = __('Prix du contrat : montant positif attendu (2 décimales au plus), ou vide s\'il n\'y en a pas.', 'printgestion');
        }
        if ($from === false) {
            $errors[] = __('Applicable à partir du : une date valide.', 'printgestion');
        }
        if (!empty($errors)) {
            return $errors;
        }

        $printers_id = (int) $printer->getID();
        $existing    = new self();
        $found       = $existing->getFromDBByCrit(['printers_id' => $printers_id]);
        $current     = $found ? self::versionOf($existing->fields) : null;
        if ($current === null
            ? ($nb === null && $color === null && $price === null)
            : ($current['nb'] === $nb && $current['color'] === $color && $current['price'] === $price)) {
            // Rien ne change : ni nouvelle version, ni historique (raccourcir l'historique d'une imprimante sans tarif
            // propre ferait perdre ses derniers jours à un tarif retiré).
            $unchanged = true;
            return [];
        }
        $users_id = (int) Session::getLoginUserID();
        $now      = date('Y-m-d H:i:s');
        $eve      = date('Y-m-d', strtotime($from . ' -1 day'));

        // Historique au-delà de la date : une correction antidatée le raccourcit (rien ne doit couvrir deux fois un jour).
        try {
            $DB->delete(self::HISTORY_TABLE, ['printers_id' => $printers_id, 'date_start' => ['>=', $from]]);
            $DB->update(self::HISTORY_TABLE, ['date_end' => $eve], ['printers_id' => $printers_id, 'date_end' => ['>=', $from]]);
            if ($current !== null && ($current['from'] === null || $current['from'] < $from)) {
                // L'ancien tarif reste celui des jours d'avant.
                $DB->insert(self::HISTORY_TABLE, [
                    'printers_id'    => $printers_id,
                    'rate_nb'        => $current['nb'],
                    'rate_color'     => $current['color'],
                    'contract_price' => $current['price'],
                    'date_start'     => $current['from'],
                    'date_end'       => $eve,
                    'users_id'       => $users_id,
                    'date_creation'  => $now,
                    'entities_id'    => (int) $printer->fields['entities_id'],
                    'is_recursive'   => (int) ($printer->fields['is_recursive'] ?? 0),
                ]);
            }
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('facturation', sprintf('Imprimante %d : historique des tarifs non écrit.', $printers_id), $e);
            return [__('Historique des tarifs indisponible : rien n\'a été enregistré (détail dans le journal printgestion).', 'printgestion')];
        }

        if ($nb === null && $color === null && $price === null) {
            if ($found) {
                $existing->delete(['id' => $existing->getID()], true);
            }
        } else {
            $fields = [
                'printers_id' => $printers_id,
                'rate_nb'     => $nb,
                'rate_color'     => $color,
                'contract_price' => $price,
                'date_start'     => $from,
                'users_id'       => $users_id,
                'entities_id'    => (int) $printer->fields['entities_id'],
            ];
            $ok = $found ? $existing->update(['id' => $existing->getID()] + $fields) : (bool) $existing->add($fields);
            if (!$ok) {
                return [__('Enregistrement refusé par GLPI.', 'printgestion')];
            }
        }
        self::resetCache();
        // Facturation et export : recalcul au prochain affichage, sans attendre la fin du cache de 10 minutes.
        PluginPrintgestionBilling::invalidateCache();
        return [];
    }
}
