<?php
/**
 * PluginPrintgestionPrinterCostsTab — Point 2 : onglet "Coût à la page" sur fiche imprimante.
 * Lit glpi_printerlogs (itemtype='Printer', items_id=printer_id).
 * Prix et coûts : droit du module Coût à la page (facturation, commerciaux), jamais le seul droit
 * de lecture des imprimantes. Les seuils d'alerte ont leur propre onglet (PrinterThresholdsTab).
 *
 * L'onglet montre exactement la ligne de la Facturation (PluginPrintgestionBilling::computeForPeriod(), filtrée sur
 * l'imprimante) : mêmes pages, mêmes tarifs, mêmes signalements. Une période coupée (changement de client, de tarif)
 * y montre chacune de ses parties.
 *
 * Au-dessus, « Tarif de cette imprimante » : celui de son contrat, d'office. Un tarif propre ne se saisit que sur demande
 * (« Définir un tarif pour cette imprimante ») ; sans tarif, la ligne dit pourquoi (contrat terminé, sans tarif, aucun
 * contrat). Plusieurs contrats en cours : « Changer de contrat » choisit celui qui sert.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterCostsTab extends CommonGLPI {

    static string $rightname = 'plugin_printgestion_billing';

    /** Jours lus après la période pour juger son dernier relevé (relevés qui le démentent ou le confirment). */
    const LOOKAHEAD_DAYS = 31;

    static function getTypeName($nb = 0) {
        return __('Coût à la page', 'printgestion');
    }

    /**
     * Icône de l'onglet. Onglet « Coût à la page » de la fiche Imprimante : ce qu'elle coûte.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui vaut « fa-empty-icon » et que
     * createTabEntry() remplace alors par rien.
     */
    static function getIcon() {
        return 'ti ti-coin';
    }

    function getTabNameForItem(CommonGLPI $item, $withtemplate = 0) {
        if ($item instanceof Printer && self::canViewCosts($item)) {
            return self::createTabEntry(__('Coût à la page', 'printgestion'));
        }
        return '';
    }

    static function displayTabContentForItem(CommonGLPI $item, $tabnum = 1, $withtemplate = 0) {
        // Contenu joignable par l'URL de l'onglet : module, droit et accès à l'imprimante revérifiés.
        if (!$item instanceof Printer || !self::canViewCosts($item)) {
            return false;
        }
        self::showCostTab($item);
        return true;
    }

    /** Module Coût à la page actif, droit Facturation en lecture, imprimante visible. */
    public static function canViewCosts(Printer $printer): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('cout')
            && Session::haveRight(self::$rightname, READ)
            && $printer->canViewItem();
    }

    /**
     * Carte « Tarif de cette imprimante » : le tarif appliqué aujourd'hui et d'où il vient, les changements déjà
     * prévus, puis à part le forfait mensuel : celui du contrat s'il en a un, sinon celui de l'imprimante. Un bouton par action,
     * pour qui peut modifier les tarifs et l'imprimante : chacun ouvre sa fenêtre et n'enregistre que ses champs.
     */
    private static function showRateCard(Printer $printer): void {
        $printers_id = (int) $printer->getID();
        $today       = date('Y-m-d');
        $canedit     = PluginPrintgestionPrinterrate::canEditFor($printer);
        $versions    = PluginPrintgestionPrinterrate::getOverrideVersions($printers_id);
        $own         = PluginPrintgestionPrinterrate::versionAt($versions, $today);
        $rates       = PluginPrintgestionPrinterrate::proposal($versions, ['nb', 'color'], $today);
        $entities_id = (int) $printer->fields['entities_id'];
        $names       = PluginPrintgestionContractrate::linkedNames($printers_id, $entities_id);
        $contract    = PluginPrintgestionContractrate::explainForPrinter($printers_id, $entities_id, $today, (int) $own['contract']);
        if (($contract['missing'] ?? []) === ['color'] && !PluginPrintgestionManualreading::isColorPrinter($printer)) {
            // Imprimante N&B, contrat sans tarif couleur : rien ne manque.
            unset($contract['missing']);
        }

        [$level, $text] = self::describeRate($own, $contract);
        $actions        = self::contractActions($contract, $own);
        if ($canedit) {
            $actions .= self::contractButton($printers_id, PluginPrintgestionContractrate::choicesFor($printers_id, $entities_id, $today),
                PluginPrintgestionPrinterrate::contractProposal($versions, $today), $names, $own['nb'] !== null && $own['color'] !== null);
            $actions .= self::rateButton($printers_id, $rates, $contract);
            if ($rates !== null) {
                $actions .= self::resetButton($printers_id, $contract, PluginPrintgestionPrinterrate::nextChange($versions, ['nb', 'color'], $today));
            }
        }
        $rows = PluginPrintgestionUi::statusRow($level, $text, $actions);

        // Changements déjà saisis : le tarif d'aujourd'hui n'est pas celui du mois prochain.
        $names = array_filter(array_column($versions, 'contract')) === [] ? null : $names;
        $shown = $own;
        foreach (PluginPrintgestionPrinterrate::boundaries($printers_id, $today, '9999-12-31') as $day) {
            $next = PluginPrintgestionPrinterrate::versionAt($versions, $day);
            if ($next !== $shown) {
                $rows .= PluginPrintgestionUi::statusRow('info', sprintf(__('À partir du %1$s : %2$s', 'printgestion'), Html::convDate($day), self::describeVersion($next, $names)));
                $shown = $next;
            }
        }

        // Forfaits du contrat : facturés une fois pour lui, jamais imprimante par imprimante.
        $fees    = PluginPrintgestionContractfee::summaryFor($printers_id, $entities_id);
        $covered = false;
        foreach ($fees as $id => $fee) {
            $covered = $covered || $fee['from'] === null;
            $money   = $fee['amount'] === null ? '' : ' : ' . PluginPrintgestionBilling::formatMoney($fee['amount']) . '/mois';
            $rows   .= PluginPrintgestionUi::statusRow('ok', sprintf(__('Forfait du contrat « %s »', 'printgestion'), $fee['name']) . $money
                . match (true) {
                    $fee['from'] === null && $fee['to'] === null => '',
                    $fee['from'] === null                        => ' ' . sprintf(__('jusqu\'au %s', 'printgestion'), Html::convDate($fee['to'])),
                    $fee['to'] === null                          => ' ' . sprintf(__('à partir du %s', 'printgestion'), Html::convDate($fee['from'])),
                    default                                      => ' ' . sprintf(__('du %1$s au %2$s', 'printgestion'), Html::convDate($fee['from']), Html::convDate($fee['to'])),
                } . __(', compté une seule fois pour tout le contrat', 'printgestion'),
                self::contractLink((int) $id, __('Ouvrir le contrat', 'printgestion'), PluginPrintgestionConfig::isFeatureEnabled('contrats') && PluginPrintgestionContractrate::canViewRates()));
        }

        // Forfait propre à l'imprimante : à part du coût à la page. Pas proposé tant que le contrat en a un sans fin (il serait compté
        // deux fois). Sans montant et sans droit de le saisir, rien à dire.
        $planned = PluginPrintgestionPrinterrate::proposal($versions, ['price'], $today);
        $free    = $canedit ? PluginPrintgestionContractfee::freeDay($printers_id, $entities_id) : null;
        if ($planned !== null && in_array($planned['next'], array_column($fees, 'from'), true)) {
            // Le changement prévu est le relais du contrat : il reste, quoi qu'on enregistre avant.
            $planned['next'] = null;
        }
        if ($planned !== null && $planned['price'] === $own['price'] && $planned['from'] > $today
            && in_array(PluginPrintgestionPrinterrate::nextChange($versions, ['price'], $today), array_column($fees, 'from'), true)) {
            // Le même montant, repris après le forfait du contrat : c'est celui d'aujourd'hui qu'on modifie.
            $planned['from'] = PluginPrintgestionPrinterrate::stretch($versions, ['price'], $today)['from'];
        }
        if ($own['price'] !== null || ($planned['price'] ?? null) !== null || $free !== null) {
            $text  = $own['price'] === null
                ? __('Forfait mensuel de cette imprimante : aucun', 'printgestion')
                : sprintf(__('Forfait mensuel de cette imprimante : %s/mois', 'printgestion'), PluginPrintgestionBilling::formatMoney($own['price']));
            $level = $own['price'] === null ? 'info' : 'ok';
            if ($own['price'] !== null && $covered) {
                $level = 'warning';
                $text .= ' — ' . __('non compté, le contrat a déjà un forfait', 'printgestion');
            } elseif ($own['price'] !== null && PluginPrintgestionBilling::getSettings()['prorate_price']
                && PluginPrintgestionContractrate::getInForceIntervals($printers_id, $today, $today) === []) {
                $level = 'warning';
                $text .= ' — ' . __('compté 0 € tant qu\'aucun contrat n\'est en cours', 'printgestion');
            }
            $rows .= PluginPrintgestionUi::statusRow($level, $text, $canedit ? self::priceButton($printers_id, $planned, $own['price'] !== null && $covered ? null : $free) : '');
        }

        echo "<div class='card mt-3'><div class='card-header'><h3 class='card-title mb-0'>" . self::esc(__('Tarif de cette imprimante', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Le tarif du contrat lié s\'applique d\'office. Un tarif défini pour cette imprimante le remplace, pour elle seulement, en N&B, en couleur ou les deux.', 'printgestion'))
            . "</h3></div><div class='card-body py-2'><div class='list-group list-group-flush'>{$rows}</div>" . self::renderVersions($versions, $names) . '</div></div>';
    }

    private static function esc($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** « N&B 0,008 €/page, couleur 0,05 €/page » ; $missing : le type que le contrat n'a pas, « couleur 0 € (pas de tarif au contrat) ». */
    private static function describeRates(float $nb, float $color, array $missing = []): string {
        $rate = static fn(string $type, float $value): string => in_array($type, $missing, true)
            ? __('0 € (pas de tarif au contrat)', 'printgestion')
            : PluginPrintgestionBilling::formatRate($value) . '/page';
        return sprintf(__('N&B %1$s, couleur %2$s', 'printgestion'), $rate('nb', $nb), $rate('color', $color));
    }

    /**
     * Une version à venir ou passée : « N&B 0,005 €, couleur contrat, forfait aucun ». $names : noms des contrats liés
     * (id => nom) quand un contrat a été choisi au moins une fois, pour dire lequel ; null : jamais.
     */
    private static function describeVersion(array $version, ?array $names): string {
        $rate = static fn(?float $value): string => $value === null ? __('contrat', 'printgestion') : PluginPrintgestionBilling::formatRate($value);
        $text = sprintf(__('N&B %1$s, couleur %2$s, forfait %3$s', 'printgestion'), $rate($version['nb']), $rate($version['color']),
            $version['price'] === null ? __('aucun', 'printgestion') : PluginPrintgestionBilling::formatMoney($version['price']));
        return $names === null ? $text : $text . ', ' . ($version['contract'] === null
            ? __('choix automatique du contrat', 'printgestion')
            : sprintf(__('contrat choisi « %s »', 'printgestion'), $names[$version['contract']] ?? '#' . $version['contract']));
    }

    /** Pourquoi le contrat ne donne aucun tarif : « aucun contrat en cours : « X » (terminé le …) » ; vide s'il en donne un. */
    public static function whyNoContractRate(array $contract): string {
        $names = [];
        foreach (array_slice($contract['contracts'], 0, 3, true) as $linked) {
            $names[] = '« ' . $linked['name'] . ' »' . ($linked['reason'] === '' ? '' : ' (' . $linked['reason'] . ')');
        }
        $more = count($contract['contracts']) - count($names);
        $list = implode(', ', $names) . ($more > 0 ? ' ' . sprintf(_n('et %d autre', 'et %d autres', $more, 'printgestion'), $more) : '');
        return match ($contract['state']) {
            'no_rate'      => sprintf(__('le contrat %s n\'a pas de tarif en vigueur', 'printgestion'), $list),
            'not_in_force' => sprintf(__('aucun contrat en cours, %s', 'printgestion'), $list),
            'none'         => __('aucun contrat lié', 'printgestion'),
            default        => '',
        };
    }

    /**
     * Tarif appliqué et d'où il vient (règle sans base, testée seule).
     *
     * @param array $own      tarif propre du jour : nb, color (null : celui du contrat)
     * @param array $contract PluginPrintgestionContractrate::explainForPrinter()
     * @return array [niveau, phrase]
     */
    public static function describeRate(array $own, array $contract): array {
        $nb    = $own['nb'] ?? $contract['nb'];
        $color = $own['color'] ?? $contract['color'];
        $why   = self::whyNoContractRate($contract);
        // Type sans tarif au contrat, et pas propre à l'imprimante : ses pages sont à 0 €, la phrase le dit.
        $missing = array_values(array_filter($contract['missing'] ?? [], static fn(string $type): bool => $own[$type] === null));
        // Tarif d'un contrat d'une autre entité : appliqué, mais à vérifier, comme dans la Facturation.
        [$good, $note] = empty($contract['other']) ? ['ok', ''] : ['warning', ' — ' . __('contrat d\'une autre entité, à vérifier', 'printgestion')];
        // Plusieurs contrats en cours : lequel sert, et qui l'a décidé. Un contrat choisi qui ne s'applique plus se voit, sauf
        // si aucun contrat n'est en cours : la phrase le dit déjà.
        $chosen = in_array($contract['state'], ['ok', 'no_rate'], true) ? ($contract['chosen'] ?? null) : null;
        $source = $chosen !== null && $chosen['reason'] === '' ? __('contrat choisi', 'printgestion') : __('contrat', 'printgestion');
        $lost   = '';
        if ($chosen !== null && $chosen['reason'] !== '') {
            $good = 'warning';
            $lost = ' — ' . sprintf(__('contrat choisi « %1$s » non appliqué (%2$s) : choix automatique', 'printgestion'), $chosen['name'], $chosen['reason']);
        } elseif ($chosen === null && ($contract['running'] ?? 0) > 1) {
            $note .= ' — ' . sprintf(__('choix automatique parmi %d contrats en cours', 'printgestion'), $contract['running']);
        }
        $note .= $lost;
        if ($own['nb'] !== null && $own['color'] !== null) {
            return ['ok', sprintf(__('Tarif propre à l\'imprimante : %s', 'printgestion'), self::describeRates($nb, $color))];
        }
        if ($own['nb'] === null && $own['color'] === null) {
            return $why === ''
                ? [$missing === [] ? $good : 'warning', sprintf(__('Tarif du %1$s « %2$s » : %3$s', 'printgestion'), $source, (string) (current($contract['contracts'])['name'] ?? ''), self::describeRates($nb, $color, $missing)) . $note]
                // Sans contrat du tout, c'est un état normal (imprimante hors contrat), pas une anomalie.
                : [$contract['state'] === 'none' ? 'info' : 'warning', sprintf(__('Pages comptées à 0 € aujourd\'hui : %s', 'printgestion'), $why) . $lost];
        }
        // Un seul des deux est propre à l'imprimante : l'autre vient du contrat, ou de nulle part.
        [$mine, $mine_rate, $other, $other_rate] = $own['nb'] !== null
            ? [__('N&B', 'printgestion'), $nb, __('couleur', 'printgestion'), $color]
            : [__('couleur', 'printgestion'), $color, __('N&B', 'printgestion'), $nb];
        $text = sprintf(__('Tarif propre à l\'imprimante en %1$s : %2$s/page', 'printgestion'), $mine, PluginPrintgestionBilling::formatRate($mine_rate));
        if ($why === '' && $missing !== []) {
            $why  = sprintf(__('pas de tarif au %1$s « %2$s »', 'printgestion'), $source, (string) (current($contract['contracts'])['name'] ?? ''));
            $lost = $note;
        }
        return $why === ''
            ? [$good, $text . ' ; ' . sprintf(__('%1$s, tarif du %2$s « %3$s » : %4$s/page', 'printgestion'), $other, $source, (string) (current($contract['contracts'])['name'] ?? ''), PluginPrintgestionBilling::formatRate($other_rate)) . $note]
            : ['warning', $text . ' ; ' . sprintf(__('%1$s à 0 € : %2$s', 'printgestion'), $other, $why) . $lost];
    }

    /** Aller au contrat : saisir ses tarifs s'il n'en a pas, sinon l'ouvrir ; la bulle dit comment le remettre en cours. */
    private static function contractActions(array $contract, array $own): string {
        $id = (int) (array_key_first($contract['contracts']) ?? 0);
        if ($id === 0 || ($own['nb'] !== null && $own['color'] !== null)) {
            return '';
        }
        $html = $contract['state'] === 'not_in_force' ? PluginPrintgestionUi::hint(PluginPrintgestionContractrate::inForceHint()) . ' ' : '';
        $item = new Contract();
        if (!$item->getFromDB($id) || !$item->can($id, READ)) {
            return $html;
        }
        $rates = PluginPrintgestionConfig::isFeatureEnabled('contrats') && PluginPrintgestionContractrate::canViewRates();
        $label = ($contract['state'] === 'no_rate' || !empty($contract['missing'])) && $rates && PluginPrintgestionContractrate::canEditRates($item)
            ? __('Saisir le tarif du contrat', 'printgestion')
            : __('Ouvrir le contrat', 'printgestion');
        // Contrat pas en cours : c'est sa fiche qu'il faut corriger, pas ses tarifs.
        return $html . self::contractLink($id, $label, $rates && $contract['state'] !== 'not_in_force');
    }

    /** Lien vers la fiche d'un contrat, sur son onglet « Coûts » ($costs) ; vide si l'utilisateur ne peut pas l'ouvrir. */
    private static function contractLink(int $id, string $label, bool $costs = true): string {
        $item = new Contract();
        if (!$item->getFromDB($id) || !$item->can($id, READ)) {
            return '';
        }
        return "<a class='btn btn-sm btn-outline-secondary me-1' href='" . self::esc(Contract::getFormURLWithID($id) . ($costs ? '&forcetab=' . urlencode('ContractCost$1') : ''))
            . "'><i class='ti ti-writing-sign me-1'></i>" . self::esc($label) . '</a>';
    }

    /**
     * Formulaire d'une fenêtre : ses champs, la date d'application, un seul bouton.
     *
     * @param ?string $planned premier jour des montants proposés ; à venir, c'est la date proposée : les corriger ne les avance pas
     * @param ?string $next    changement déjà prévu après ces montants : la fenêtre prévient qu'il sera remplacé
     * @param ?string $default date proposée quand rien n'est à venir (null : le 1er du mois)
     */
    private static function actionForm(int $printers_id, string $name, string $fields, string $button, ?string $planned = null, ?string $next = null, ?string $default = null): string {
        $id   = 'pc-' . str_replace('_', '-', $name) . '-' . $printers_id;
        $date = $planned !== null && $planned > date('Y-m-d') ? $planned : $default ?? date('Y-m-01');
        $note = $next === null ? '' : "<div class='alert alert-info py-2 mb-3'>"
            . self::esc(sprintf(__('Un changement est déjà prévu le %s : enregistrer à une date antérieure le remplace.', 'printgestion'), Html::convDate($next))) . '</div>';
        return "<form method='post' action='" . self::esc(PLUGIN_PRINTGESTION_WEBDIR . '/front/printerrate.form.php') . "'>" . $note . $fields
            . "<div class='mb-3'><label class='form-label' for='{$id}'>" . self::esc(__('Applicable à partir du', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Les jours d\'avant gardent leur tarif. Une date passée recalcule les périodes depuis cette date.', 'printgestion')) . "</label>"
            . "<input type='date' class='form-control' id='{$id}' name='date_start' value='" . self::esc($date) . "' required></div>"
            . Html::hidden('printers_id', ['value' => $printers_id])
            . "<div class='text-end'><button type='submit' name='" . self::esc($name) . "' value='1' class='btn btn-primary'>" . self::esc($button) . '</button></div>'
            . Html::closeForm(false);
    }

    /**
     * « Changer de contrat » : seulement s'il y a un choix à faire (au moins deux contrats en cours, dont un avec un tarif), ou
     * un choix déjà enregistré à défaire tant qu'un contrat est en cours.
     *
     * @param array  $choices  PluginPrintgestionContractrate::choicesFor(), le premier est celui du choix automatique
     * @param ?array $proposal PluginPrintgestionPrinterrate::contractProposal()
     * @param array  $names    noms des contrats liés (id => nom)
     * @param bool   $own      l'imprimante a son propre tarif en N&B et en couleur : la fenêtre dit qu'il passe avant
     */
    private static function contractButton(int $printers_id, array $choices, ?array $proposal, array $names, bool $own): string {
        $rated = array_filter($choices, static fn(array $choice): bool => $choice['rated']);
        if ($choices === [] || ($proposal === null && (count($choices) < 2 || $rated === []))) {
            return '';
        }
        // Un choix qui ne s'applique plus : rien de coché. Enregistrer sans regarder ne l'efface donc pas.
        $checked = (int) ($proposal['contract'] ?? 0);
        $lost    = $checked > 0 && !isset($rated[$checked]);
        $note    = match (true) {
            $lost   => sprintf(__('Contrat choisi : « %s ». Il ne s\'applique pas aujourd\'hui. Pour le garder, fermez cette fenêtre.', 'printgestion'), $names[$checked] ?? '#' . $checked),
            $own    => __('Cette imprimante a son propre tarif, en N&B et en couleur : il passe avant celui du contrat.', 'printgestion'),
            default => '',
        };
        $option  = static fn(int $id, string $title, string $detail, bool $enabled): string => "<label class='form-check mb-2'><input class='form-check-input' type='radio' name='contracts_id' required value='{$id}'"
            . ($enabled ? '' : ' disabled') . ($enabled && $id === $checked ? ' checked' : '') . "><span class='form-check-label'>" . self::esc($title) . "</span><span class='form-check-description'>" . self::esc($detail) . '</span></label>';
        $fields  = ($note === '' ? '' : "<div class='alert alert-info py-2 mb-3'>" . self::esc($note) . '</div>') . $option(0, __('Automatique', 'printgestion'), $rated === []
            ? __('Un contrat en cours avec un tarif, le plus récent.', 'printgestion')
            : sprintf(__('Un contrat en cours avec un tarif, le plus récent. Aujourd\'hui : « %s ».', 'printgestion'), (string) current($rated)['name']), true);
        foreach ($choices as $id => $choice) {
            $fields .= $option($id, $choice['name'], $choice['rated'] ? self::describeRates($choice['nb'], $choice['color'], $choice['missing']) : __('Pas de tarif en vigueur : ne peut pas être choisi.', 'printgestion'), $choice['rated']);
        }
        return PluginPrintgestionUi::modalButton(
            __('Changer de contrat', 'printgestion'),
            __('Contrat utilisé pour le coût à la page', 'printgestion'),
            self::actionForm($printers_id, 'save_contract', "<div class='mb-3'>{$fields}</div>", __('Enregistrer', 'printgestion'), $proposal['from'] ?? null, null, $lost ? date('Y-m-d') : null),
            ['icon' => 'ti ti-switch-horizontal', 'size' => 'modal-md']
        ) . ' ';
    }

    /** « Définir un tarif pour cette imprimante », ou « Modifier » quand l'imprimante a déjà le sien ($rates : Printerrate::proposal()). */
    private static function rateButton(int $printers_id, ?array $rates, array $contract): string {
        $value  = static fn(?float $rate): string => $rate === null ? '' : rtrim(rtrim(number_format($rate, 6, ',', ''), '0'), ',');
        $fields = "<div class='row g-2 mb-2'>";
        foreach (['rate_nb' => ['nb', __('Tarif N&B (€/page)', 'printgestion')], 'rate_color' => ['color', __('Tarif Couleur (€/page)', 'printgestion')]] as $name => [$key, $label]) {
            $fields .= "<div class='col-6'><label class='form-label' for='pc-{$name}-{$printers_id}'>" . self::esc($label) . '</label>'
                . "<input type='text' inputmode='decimal' class='form-control' id='pc-{$name}-{$printers_id}' name='{$name}' value='" . self::esc($value($rates[$key] ?? null)) . "'></div>";
        }
        $fields .= "</div><div class='form-hint mb-3'>" . self::esc($contract['state'] === 'ok'
            ? sprintf(__('Champ vide : tarif du contrat, %s.', 'printgestion'), self::describeRates($contract['nb'], $contract['color'], $contract['missing'] ?? []))
            : __('Champ vide : tarif du contrat lié.', 'printgestion')) . '</div>';
        return PluginPrintgestionUi::modalButton(
            $rates !== null ? __('Modifier', 'printgestion') : __('Définir un tarif pour cette imprimante', 'printgestion'),
            __('Tarif propre à cette imprimante', 'printgestion'),
            self::actionForm($printers_id, 'save_rate', $fields, __('Enregistrer', 'printgestion'), $rates['from'] ?? null, $rates['next'] ?? null),
            ['icon' => 'ti ti-pencil', 'size' => 'modal-md']
        );
    }

    /** « Revenir au tarif du contrat » : la fenêtre dit ce qui s'appliquera, y compris quand ce sera 0 €. */
    private static function resetButton(int $printers_id, array $contract, ?string $next): string {
        $why  = self::whyNoContractRate($contract);
        $text = $why === ''
            ? sprintf(__('Tarif du contrat « %1$s » : %2$s.', 'printgestion'), (string) (current($contract['contracts'])['name'] ?? ''), self::describeRates($contract['nb'], $contract['color'], $contract['missing'] ?? []))
            : sprintf(__('Pages comptées à 0 € : %s.', 'printgestion'), $why);
        return ' ' . PluginPrintgestionUi::modalButton(
            __('Revenir au tarif du contrat', 'printgestion'),
            __('Revenir au tarif du contrat', 'printgestion'),
            self::actionForm($printers_id, 'reset_rate', "<p>" . self::esc($text) . '</p>', __('Revenir au tarif du contrat', 'printgestion'), null, $next),
            ['icon' => 'ti ti-arrow-back-up', 'size' => 'modal-md']
        );
    }

    /** Forfait de l'imprimante : sa propre fenêtre, sans les tarifs à la page ($proposal : Printerrate::proposal(), $free : Contractfee::freeDay()). */
    private static function priceButton(int $printers_id, ?array $proposal, ?string $free = null): string {
        $price  = $proposal['price'] ?? null;
        $fields = "<div class='mb-3'><label class='form-label' for='pc-contract-price-{$printers_id}'>" . self::esc(__('Forfait (€/mois)', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Facturé en plus des pages, pour cette imprimante seulement. Un forfait pour tout le contrat se saisit dans l\'onglet « Coûts » du contrat. Vide : aucun.', 'printgestion')) . '</label>'
            . "<input type='text' inputmode='decimal' class='form-control' id='pc-contract-price-{$printers_id}' name='contract_price' value='"
            . self::esc($price === null ? '' : number_format($price, 2, ',', '')) . "' placeholder='" . self::esc(__('aucun', 'printgestion')) . "'></div>";
        return PluginPrintgestionUi::modalButton(
            $price === null ? __('Ajouter un forfait', 'printgestion') : __('Modifier', 'printgestion'),
            __('Forfait mensuel de cette imprimante', 'printgestion'),
            self::actionForm($printers_id, 'save_price', $fields, __('Enregistrer', 'printgestion'), $proposal['from'] ?? null, $proposal['next'] ?? null, $free),
            ['icon' => $price === null ? 'ti ti-plus' : 'ti ti-pencil', 'size' => 'modal-md']
        );
    }

    /** Versions d'avant : repliées, on les ouvre pour comprendre une ancienne facture. */
    private static function renderVersions(array $versions, ?array $names): string {
        // Un seul tarif, sans date : rien de plus que ce que dit la carte. Avec une fin, il a été retiré : on le montre.
        if ($versions === [] || (count($versions) === 1 && $versions[0]['from'] === null && $versions[0]['to'] === null)) {
            return '';
        }
        $html = "<details class='mt-2 mb-2'><summary class='small text-muted'>" . self::esc(sprintf(__('Historique du tarif (%d)', 'printgestion'), count($versions))) . "</summary><ul class='small mb-0 mt-1'>";
        foreach (array_reverse($versions) as $version) {
            $html .= '<li>' . self::esc(PluginPrintgestionContractrate::describeDates($version['from'], $version['to']) . ' : ' . self::describeVersion($version, $names)) . '</li>';
        }
        return $html . '</ul></details>';
    }

    /**
     * Lignes de facturation de l'imprimante sur la période : celles de l'écran Facturation, critères décochés (une
     * ligne même à zéro), dans le périmètre de l'utilisateur et l'entité de l'imprimante (imprimante récursive d'une
     * entité parente comprise).
     */
    public static function computeRows(Printer $printer, string $start, string $end): array {
        $scope = array_values(array_unique(array_merge(
            array_map('intval', (array) ($_SESSION['glpiactiveentities'] ?? [])),
            [(int) $printer->fields['entities_id']]
        )));
        return PluginPrintgestionBilling::computeForPeriod($start, $end, null, [
            'contract' => false, 'counter' => false, 'activity' => false, 'printers' => [(int) $printer->getID()],
        ], $scope);
    }

    /** Le tableau des coûts de la période (onglet et réponse de ajax/printer_costs.php) : HTML échappé ici. */
    public static function renderResult(Printer $printer, string $start, string $end, string $uid, ?array $rows = null): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $rows ??= self::computeRows($printer, $start, $end);
        if ($rows === []) {
            return "<div class='text-muted'>" . $esc(__('Rien à facturer sur la période pour cette imprimante.', 'printgestion')) . '</div>';
        }
        $line = static fn(string $label, string $html) => [
            'label' => "<span class='fw-bold'>" . $esc($label) . "</span>",
            'value' => $html,
        ];
        $num     = static fn($n) => number_format((int) $n, 0, '', ' ');
        $entries = [];
        $total   = 0.0;
        foreach ($rows as $row) {
            if ($row['segment_label'] !== '') {
                $entries[] = $line(__('Partie de la période', 'printgestion'), "<strong>" . $esc($row['segment_label']) . "</strong> — " . $esc($row['entity_name']))
                    + ['row_class' => 'tab_bg_2'];
            }
            $covered   = (int) $row['contracts_id'] > 0;
            // Contrat d'un client que l'utilisateur ne voit pas (imprimante transférée) : jamais son nom, comme dans la carte.
            if ($covered && in_array('contract_entity', array_column($row['flags'], 'code'), true)) {
                foreach (PluginPrintgestionContractrate::getLinked((int) $printer->getID()) as $linked) {
                    if ((int) $linked['id'] === (int) $row['contracts_id']) {
                        $shown = PluginPrintgestionContractrate::shownName($linked);
                        $row   = array_merge($row, ['contract_name' => $shown, 'flags_text' => str_replace('« ' . $row['contract_name'] . ' »', '« ' . $shown . ' »', (string) $row['flags_text'])]);
                    }
                }
            }
            $entries[] = $line(__('Contrat lié', 'printgestion'), $covered ? $esc($row['contract_name'])
                : "<span class='text-muted'>" . $esc(__('aucun contrat en cours sur ces jours', 'printgestion')) . '</span>');
            // D'où vient chaque tarif : celui de l'imprimante, sinon celui du contrat (PluginPrintgestionPrinterrate).
            $entries[] = $line(!empty($row['nb_own']) ? __('Tarif N&B (propre à l\'imprimante)', 'printgestion')
                : ($covered ? __('Tarif N&B (contrat)', 'printgestion') : __('Tarif N&B', 'printgestion')),
                $esc(PluginPrintgestionBilling::formatRate((float) $row['rate_nb']) . '/page'));
            $entries[] = $line(!empty($row['color_own']) ? __('Tarif Couleur (propre à l\'imprimante)', 'printgestion')
                : ($covered ? __('Tarif Couleur (contrat)', 'printgestion') : __('Tarif Couleur', 'printgestion')),
                $esc(PluginPrintgestionBilling::formatRate((float) $row['rate_color']) . '/page'));
            $entries[] = $line(__('Compteur N&B début → fin', 'printgestion'),
                $num($row['start_nb']) . ' → ' . $num($row['end_nb']) . ' <strong>(+' . $num($row['pages_nb']) . ')</strong>');
            $entries[] = $line(__('Compteur Couleur début → fin', 'printgestion'),
                $num($row['start_color']) . ' → ' . $num($row['end_color']) . ' <strong>(+' . $num($row['pages_color']) . ')</strong>');
            $entries[] = $line(__('Dernier relevé', 'printgestion'), $row['last_reading'] !== null ? $esc(Html::convDate($row['last_reading'])) : $esc(__('aucun', 'printgestion')));
            // Ligne du forfait de l'imprimante seulement s'il y en a un : sans forfait, l'onglet ne change pas.
            if ($row['contract_price'] !== null && $row['contract_price'] > 0) {
                $entries[] = $line(__('Forfait de l\'imprimante', 'printgestion'), $esc(PluginPrintgestionPrinterrate::describeContractPrice((float) $row['contract_price'], (float) $row['months'])));
            }
            if ($row['flags'] !== []) {
                $entries[] = $line(__('À vérifier', 'printgestion'), PluginPrintgestionBillingview::renderFlags((string) $row['flags_codes'], (string) $row['flags_text'], true));
            }
            if (count($rows) > 1) {
                $entries[] = $line(__('Coût de la partie', 'printgestion'), '<strong>' . $esc(PluginPrintgestionBilling::formatMoney((float) $row['total_cost'])) . '</strong>');
            }
            $total = round($total + (float) $row['total_cost'], 2);
        }
        $entries[] = $line(__('Coût total sur la période', 'printgestion'),
            "<strong style='font-size:1.3em;color:#1F4E79'>" . $esc(PluginPrintgestionBilling::formatMoney($total)) . "</strong>")
            + ['row_class' => 'tab_bg_2'];
        // Fiche de valeurs rendue par le gabarit natif (components/datatable.html.twig) : deux colonnes, sans ligne
        // d'en-tête. Aucun lien : la ligne ne s'ouvre pas d'un clic (comme avant).
        return PluginPrintgestionUi::datatable(
            ['label' => '', 'value' => ''],
            $entries,
            ['label' => 'raw_html', 'value' => 'raw_html'],
            null,
            false,
            ['datatable_id' => "{$uid}-table", 'no_header' => true]
        );
    }

    static function showCostTab(Printer $printer) {
        $printers_id = (int)$printer->getID();

        // Période (via GET, validée) : mois, trimestres ou période libre (PluginPrintgestionPeriod, commun avec la
        // Facturation).
        [$period, $start, $end] = PluginPrintgestionPeriod::resolve(
            (string) ($_GET['period'] ?? 'current'),
            isset($_GET['start']) ? (string) $_GET['start'] : null,
            isset($_GET['end']) ? (string) $_GET['end'] : null
        );

        $ajax_url = PLUGIN_PRINTGESTION_WEBDIR . '/ajax/printer_costs.php';
        $uid = 'pc-cost-' . $printers_id;

        self::showRateCard($printer);

        echo "<div class='card mt-3' id='{$uid}-card'>";
        echo "<div class='card-header'><h3 class='card-title mb-0'>"
            . __('Coût à la page', 'printgestion') . "</h3></div>";
        echo "<div class='card-body'>";

        // Formulaire période — submit JS (pas de rechargement de page pour ne pas
        // perdre les filtres à cause du système d'onglets AJAX de GLPI)
        echo "<form class='row g-2 mb-3' id='{$uid}-form' onsubmit='return false;'>";

        echo "<div class='col-md-3'><label class='form-label'>" . __('Période', 'printgestion') . "</label>";
        Dropdown::showFromArray('period', PluginPrintgestionPeriod::getChoices(null, $period), ['value' => $period]);
        echo "</div>";

        $dates_display = ($period === 'custom') ? 'block' : 'none';
        echo "<div class='col-md-3' id='{$uid}-col-start' style='display:{$dates_display}'>"
            . "<label class='form-label'>" . __('Début', 'printgestion') . "</label>";
        echo "<input type='date' class='form-control' name='start' value='"
            . htmlspecialchars($start, ENT_QUOTES, 'UTF-8') . "'></div>";
        echo "<div class='col-md-3' id='{$uid}-col-end' style='display:{$dates_display}'>"
            . "<label class='form-label'>" . __('Fin', 'printgestion') . "</label>";
        echo "<input type='date' class='form-control' name='end' value='"
            . htmlspecialchars($end, ENT_QUOTES, 'UTF-8') . "'></div>";
        echo "<div class='col-md-3 d-flex align-items-end'>"
            . "<button type='submit' class='btn btn-primary' id='{$uid}-submit'>"
            . _sx('button', 'Search') . "</button></div>";
        echo "</form>";

        // Le tableau vient du serveur, au premier affichage comme à chaque changement de période : une seule façon de
        // le rendre, celle de la Facturation.
        echo "<div id='{$uid}-result'>" . self::renderResult($printer, $start, $end, $uid) . "</div>";
        echo "</div></div>";

        // JS : toggle dates selon période + submit AJAX + restauration sessionStorage
        echo PluginPrintgestionUi::jsonData($uid . '-init', [
            'uid'            => $uid,
            'printers_id'    => $printers_id,
            'ajaxUrl'        => $ajax_url,
            'initPeriod'     => $period,
            'initStart'      => $start,
            'initEnd'        => $end,
            // Dates de chaque période prédéfinie, calculées par le serveur (mois, trimestres).
            'bounds'         => PluginPrintgestionPeriod::getBounds(null, $period),
        ], 'PC_COST_INIT');
        echo <<<'HTML'
<script>
(function() {
  const cfg = window.PC_COST_INIT;
  if (!cfg) return;
  const card = document.getElementById(cfg.uid + '-card');
  if (!card) return;

  const form     = document.getElementById(cfg.uid + '-form');
  const periodEl = form.querySelector('[name=period]');
  const startEl  = form.querySelector('[name=start]');
  const endEl    = form.querySelector('[name=end]');
  const colStart = document.getElementById(cfg.uid + '-col-start');
  const colEnd   = document.getElementById(cfg.uid + '-col-end');
  const result   = document.getElementById(cfg.uid + '-result');

  const STORAGE_KEY = 'pc_cost_filter_' + cfg.printers_id;

  function toggleDates() {
    const p = periodEl.value;
    const show = (p === 'custom');
    colStart.style.display = show ? 'block' : 'none';
    colEnd.style.display   = show ? 'block' : 'none';
  }

  // Dates d'une période prédéfinie (mois, trimestres) : celles du serveur ; période libre : les dates saisies.
  function computeBounds(period) {
    const b = cfg.bounds && cfg.bounds[period];
    return b ? { start: b.start, end: b.end } : { start: startEl.value, end: endEl.value };
  }

  function fetchAndRender() {
    const bounds = computeBounds(periodEl.value);
    if (periodEl.value === 'custom') {
      bounds.start = startEl.value;
      bounds.end   = endEl.value;
    } else {
      // Sync les inputs cachés pour cohérence lors du submit
      startEl.value = bounds.start;
      endEl.value   = bounds.end;
    }
    // Sauvegarde en sessionStorage pour restauration à la prochaine visite du tab
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify({
        period: periodEl.value, start: bounds.start, end: bounds.end,
      }));
    } catch (e) {}

    const url = cfg.ajaxUrl + '?printers_id=' + encodeURIComponent(cfg.printers_id)
              + '&start=' + encodeURIComponent(bounds.start)
              + '&end='   + encodeURIComponent(bounds.end);

    fetch(url, { credentials: 'same-origin', headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(r => r.json())
      .then(d => {
        if (!d || !d.ok || typeof d.html !== 'string') return;
        // HTML rendu et échappé par le serveur (renderResult), comme au premier affichage.
        result.innerHTML = d.html;
        if (window.bootstrap && bootstrap.Tooltip) {
          result.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(el => bootstrap.Tooltip.getOrCreateInstance(el));
        }
      })
      .catch(() => {});
  }

  // Restauration depuis sessionStorage si disponible
  try {
    const saved = sessionStorage.getItem(STORAGE_KEY);
    if (saved) {
      const s = JSON.parse(saved);
      if (s && s.period) {
        // Période mémorisée qui n'est plus proposée (trimestre trop ancien) : mois en cours.
        if (s.period !== 'custom' && !(cfg.bounds && cfg.bounds[s.period])) { s.period = 'current'; }
        periodEl.value = s.period;
        if (typeof jQuery !== 'undefined') { jQuery(periodEl).trigger('change.select2'); }
        if (s.period === 'custom') {
          if (s.start) startEl.value = s.start;
          if (s.end)   endEl.value   = s.end;
        }
        toggleDates();
        fetchAndRender();
      }
    }
  } catch (e) {}

  periodEl.addEventListener('change', toggleDates);
  if (typeof jQuery !== 'undefined') {
    jQuery(periodEl).on('change', toggleDates);
  }
  form.addEventListener('submit', function(e) {
    e.preventDefault();
    fetchAndRender();
  });
  toggleDates();
})();
</script>
HTML;
    }

    /**
     * Compteurs N&B / Couleur début et fin de période pour une imprimante.
     * GLPI 11 : glpi_printerlogs utilise `itemtype`='Printer' + `items_id`.
     */
    public static function getCountersForPeriod(int $printers_id, string $start, string $end): array {
        return self::getCountersForPrinters([$printers_id], $start, $end)[$printers_id]
            ?? ['start_nb' => 0, 'end_nb' => 0, 'start_color' => 0, 'end_color' => 0];
    }

    /**
     * Compteurs de début et de fin de période de plusieurs imprimantes (relevés bruts, sans les règles de la
     * facturation : getReadingsForPrinters() + PluginPrintgestionBillingcounters pour cela).
     *
     * @return array printers_id => ['start_nb', 'end_nb', 'start_color', 'end_color']
     */
    public static function getCountersForPrinters(array $printer_ids, string $start, string $end): array {
        $out = [];
        foreach (self::getReadingsForPrinters($printer_ids, $start, $end, [], false) as $printers_id => $data) {
            // Relevés lus autour de la période : départ = dernier avant le début (sinon premier de la période), fin =
            // dernier jusqu'à la fin.
            $first = null;
            $last  = null;
            foreach ($data['readings'] as $reading) {
                if ($reading['date'] < $start || ($first === null && $reading['date'] <= $end)) {
                    $first = $reading;
                }
                if ($reading['date'] <= $end) {
                    $last = $reading;
                }
            }
            $out[$printers_id] = [
                'start_nb'    => (int) ($first['nb'] ?? 0),
                'end_nb'      => (int) ($last['nb'] ?? 0),
                'start_color' => (int) ($first['color'] ?? 0),
                'end_color'   => (int) ($last['color'] ?? 0),
            ];
        }
        return $out;
    }

    /**
     * Relevés utiles à la facturation d'un lot d'imprimantes, quatre requêtes par paquet de 500 dans le cas courant :
     *   - départ : dernier relevé avant le début, sinon premier relevé de la période ;
     *   - fin    : dernier relevé jusqu'à la fin de journée du dernier jour ;
     *   - rythme : premier relevé des 90 jours d'avant (détection des sauts) ;
     * puis, pour les seules imprimantes qui le demandent (période coupée, compteur en baisse, relevé sans couleur
     * d'une imprimante couleur — PluginPrintgestionBillingcounters::needsDetail()), tous leurs relevés de la période et
     * le dernier relevé complet d'avant. Jointure sur la date extrême (clé unique itemtype, items_id, date).
     *
     * @param array $split printers_id => true : période coupée en parties pour cette imprimante
     * @return array printers_id => ['readings' => [relevés triés], 'lookback' => ?relevé, 'last' => ?date (dernier
     *               relevé jusqu'à la fin, partiel compris), 'in_period' => bool, 'is_color' => bool]
     */
    public static function getReadingsForPrinters(array $printer_ids, string $start, string $end, array $split = [], bool $skip_partial = true): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $printer_ids), static fn(int $id) => $id > 0)));
        $out = [];
        if (empty($ids)) {
            return $out;
        }
        $columns = 'l.`items_id`, l.`date`, l.`total_pages`, l.`bw_pages`, l.`color_pages`, l.`bw_prints`, l.`color_prints`, l.`bw_copies`, l.`color_copies`';
        $fetch   = static function (array $chunk, string $extreme, string $condition) use ($DB, $columns): array {
            $rows   = [];
            $result = $DB->doQuery(
                "SELECT {$columns} FROM `glpi_printerlogs` l"
                . " INNER JOIN (SELECT `items_id`, {$extreme}(`date`) AS `d` FROM `glpi_printerlogs`"
                . " WHERE `itemtype` = 'Printer' AND `items_id` IN (" . implode(',', $chunk) . ") AND {$condition}"
                . " GROUP BY `items_id`) m ON m.`items_id` = l.`items_id` AND m.`d` = l.`date`"
                . " WHERE l.`itemtype` = 'Printer'"
            );
            while ($result && ($row = $DB->fetchAssoc($result))) {
                $rows[(int) $row['items_id']] ??= PluginPrintgestionBillingcounters::extract($row);
            }
            return $rows;
        };
        $q        = static fn(string $date) => $DB->quoteValue($date);
        $lookback = date('Y-m-d', strtotime($start . ' -' . PluginPrintgestionBillingcounters::LOOKBACK_DAYS . ' days'));
        // Après la période : de quoi juger son dernier relevé (une faute de frappe démentie par les relevés suivants).
        $after    = date('Y-m-d', strtotime($end . ' +' . self::LOOKAHEAD_DAYS . ' days'));
        $before   = '`date` < ' . $q($start);
        $from     = '`date` >= ' . $q($start) . ' AND `date` <= ' . $q($end . ' 23:59:59');
        $until    = '`date` <= ' . $q($end . ' 23:59:59');
        $rhythm   = '`date` >= ' . $q($lookback) . ' AND `date` < ' . $q($start);
        $next     = '`date` > ' . $q($end . ' 23:59:59') . ' AND `date` <= ' . $q($after . ' 23:59:59');
        // Relevé complet d'une imprimante couleur : un compteur couleur, sous l'une ou l'autre forme.
        $complete = 'GREATEST(`color_pages`, `color_prints` + `color_copies`) > 0';

        foreach (array_chunk($ids, 500) as $chunk) {
            $starts  = $fetch($chunk, 'MAX', $before);
            $missing = array_values(array_diff($chunk, array_keys($starts)));
            if (!empty($missing)) {
                $starts += $fetch($missing, 'MIN', $from);
            }
            $ends   = $fetch($chunk, 'MAX', $until);
            $looks  = $fetch($chunk, 'MIN', $rhythm);
            $nexts  = $fetch($chunk, 'MIN', $next);
            $detail = [];
            $redo   = [];
            foreach ($chunk as $printers_id) {
                $s = $starts[$printers_id] ?? null;
                $e = $ends[$printers_id] ?? null;
                $l = $looks[$printers_id] ?? null;
                $n = $nexts[$printers_id] ?? null;
                $is_color = max($s['color'] ?? 0, $e['color'] ?? 0, $l['color'] ?? 0) > 0;
                // Relevé du rythme (90 jours avant), départ, fin, relevé suivant : tout ce que le calcul compare.
                $readings = [];
                foreach ([$l, $s, $e, $n] as $reading) {
                    if ($reading !== null) {
                        $readings[$reading['date']] = $reading;
                    }
                }
                ksort($readings);
                $out[$printers_id] = [
                    'readings'  => array_values($readings),
                    'last'      => $e['date'] ?? null,
                    'in_period' => $e !== null && $e['date'] >= $start,
                    'is_color'  => $is_color,
                ];
                if (PluginPrintgestionBillingcounters::needsDetail($s, $e, $is_color, isset($split[$printers_id]), $skip_partial, $l, $n)) {
                    $detail[] = $printers_id;
                    if ($is_color && $skip_partial && $s !== null && $s['date'] < $start && PluginPrintgestionBillingcounters::isPartial($s)) {
                        $redo[] = $printers_id;
                    }
                }
            }
            if ($detail === []) {
                continue;
            }
            // Tous les relevés autour de la période (90 jours avant, un mois après), pour ces imprimantes seulement.
            $period = [];
            $result = $DB->doQuery(
                "SELECT {$columns} FROM `glpi_printerlogs` l WHERE l.`itemtype` = 'Printer' AND l.`items_id` IN (" . implode(',', $detail) . ")"
                . " AND l.`date` >= " . $q($lookback) . " AND l.`date` <= " . $q($after . ' 23:59:59') . " ORDER BY l.`items_id`, l.`date`"
            );
            while ($result && ($row = $DB->fetchAssoc($result))) {
                $period[(int) $row['items_id']][] = PluginPrintgestionBillingcounters::extract($row);
            }
            // Départ sans compteur couleur : le dernier relevé complet d'avant la période prend sa place.
            $complete_starts = $redo !== [] ? $fetch($redo, 'MAX', $before . ' AND ' . $complete) : [];
            foreach ($detail as $printers_id) {
                $readings = [];
                foreach (array_merge(
                    isset($complete_starts[$printers_id]) ? [$complete_starts[$printers_id]] : [],
                    $out[$printers_id]['readings'],
                    $period[$printers_id] ?? []
                ) as $reading) {
                    $readings[$reading['date']] = $reading;
                }
                ksort($readings);
                $out[$printers_id]['readings'] = array_values($readings);
                foreach ($readings as $reading) {
                    if ($reading['color'] > 0) {
                        $out[$printers_id]['is_color'] = true;
                    }
                }
            }
            unset($period);
        }
        return $out;
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
