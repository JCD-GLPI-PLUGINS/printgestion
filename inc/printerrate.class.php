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
 * sur l'imprimante seulement. Vide : aucun, et rien n'est ajouté nulle part. Sur une période, prix × mois entamés.
 *
 * Table créée à l'installation et par « Mettre à jour » (PluginPrintgestionSchema::install()).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterrate extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_contrats';

    /** Tarifs propres déjà lus : printers_id => ['nb' => ?float, 'color' => ?float, 'price' => ?float]. */
    private static ?array $overrides = null;

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_printerrates';
        }
        return parent::getTable($classname);
    }

    static function getTypeName($nb = 0) {
        return _n('Tarif d\'imprimante', 'Tarifs d\'imprimante', $nb, 'printgestion');
    }

    /**
     * Tarifs propres de toutes les imprimantes, lus en une requête (printers_id => ['nb' => ?float, 'color' => ?float,
     * 'price' => ?float]). price : prix du contrat, forfait mensuel facturé en plus des pages (Easy Print).
     */
    private static function getOverrides(): array {
        global $DB;

        if (self::$overrides === null) {
            self::$overrides = [];
            foreach ($DB->request(['SELECT' => ['printers_id', 'rate_nb', 'rate_color', 'contract_price'], 'FROM' => self::getTable()]) as $row) {
                self::$overrides[(int) $row['printers_id']] = [
                    'nb'    => $row['rate_nb'] === null ? null : (float) $row['rate_nb'],
                    'color' => $row['rate_color'] === null ? null : (float) $row['rate_color'],
                    'price' => $row['contract_price'] === null ? null : (float) $row['contract_price'],
                ];
            }
        }
        return self::$overrides;
    }

    /** Tarif propre d'une imprimante, type par type (null : celui du contrat), et son prix du contrat (null : aucun). */
    public static function getOverride(int $printers_id): array {
        return self::getOverrides()[$printers_id] ?? ['nb' => null, 'color' => null, 'price' => null];
    }

    /**
     * Tarif appliqué à une imprimante : le sien type par type, sinon celui du contrat. price : son prix du contrat
     * (forfait mensuel, null s'il n'en a pas) ; il n'existe que sur l'imprimante, jamais sur le contrat.
     *
     * @param ?array $contract_rates Tarifs du contrat déjà lus (['nb', 'color']) ; null : lus ici
     * @return array ['nb' => float, 'color' => float, 'nb_own' => bool, 'color_own' => bool, 'price' => ?float]
     */
    public static function getRatesForPrinter(int $printers_id, ?array $contract_rates = null): array {
        $contract_rates ??= PluginPrintgestionContractrate::getRatesForContract(
            PluginPrintgestionContractrate::getContractIdForPrinter($printers_id)
        );
        $own = self::getOverride($printers_id);
        return [
            'nb'        => $own['nb'] ?? (float) $contract_rates['nb'],
            'color'     => $own['color'] ?? (float) $contract_rates['color'],
            'nb_own'    => $own['nb'] !== null,
            'color_own' => $own['color'] !== null,
            'price'     => $own['price'],
        ];
    }

    /** Prix du contrat sur une période : prix mensuel × mois entamés (PluginPrintgestionPeriod::monthsCovered), arrondi au centime. */
    public static function contractPriceFor(?float $monthly, int $months): float {
        return ($monthly === null || $monthly <= 0 || $months <= 0) ? 0.0 : round($monthly * $months, 2);
    }

    /** Prix du contrat lisible : « 15,00 €/mois × 3 mois = 45,00 € » (onglet de l'imprimante), sans le total si $with_total est faux (export). */
    public static function describeContractPrice(float $monthly, int $months, bool $with_total = true): string {
        $text = sprintf(__('%1$s/mois × %2$d mois', 'printgestion'), PluginPrintgestionBilling::formatMoney($monthly), $months);
        return $with_total ? $text . ' = ' . PluginPrintgestionBilling::formatMoney(self::contractPriceFor($monthly, $months)) : $text;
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
     * Enregistre le tarif propre d'une imprimante et son prix du contrat (les trois champs vides : retour au tarif du
     * contrat, sans prix du contrat, ligne retirée).
     *
     * @return string[] erreurs (vide : enregistré)
     */
    public static function saveFor(Printer $printer, string $raw_nb, string $raw_color, string $raw_price = ''): array {
        $nb    = self::parseRate($raw_nb);
        $color = self::parseRate($raw_color);
        $price = self::parsePrice($raw_price);
        $errors = [];
        foreach ([[$nb, __('Tarif N&B', 'printgestion')], [$color, __('Tarif Couleur', 'printgestion')]] as [$value, $label]) {
            if ($value === false) {
                $errors[] = sprintf(__('%s : nombre positif attendu (6 décimales au plus), ou vide pour le tarif du contrat.', 'printgestion'), $label);
            }
        }
        if ($price === false) {
            $errors[] = __('Prix du contrat : montant positif attendu (2 décimales au plus), ou vide s\'il n\'y en a pas.', 'printgestion');
        }
        if (!empty($errors)) {
            return $errors;
        }

        $printers_id = (int) $printer->getID();
        $existing    = new self();
        $found       = $existing->getFromDBByCrit(['printers_id' => $printers_id]);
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
                'users_id'       => (int) Session::getLoginUserID(),
                'entities_id'    => (int) $printer->fields['entities_id'],
            ];
            $ok = $found ? $existing->update(['id' => $existing->getID()] + $fields) : (bool) $existing->add($fields);
            if (!$ok) {
                return [__('Enregistrement refusé par GLPI.', 'printgestion')];
            }
        }
        self::$overrides = null;
        // Facturation et export : recalcul au prochain affichage, sans attendre la fin du cache de 10 minutes.
        PluginPrintgestionBilling::invalidateCache();
        return [];
    }
}
