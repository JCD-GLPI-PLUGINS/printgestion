<?php
/**
 * PluginPrintgestionTonerchart — graphique des niveaux de cartouches d'une imprimante, sur le modèle du graphique natif
 * des compteurs de pages (PrinterLog::showMetrics()) : mêmes sélecteurs de période et de distribution, même widget
 * de tableau de bord (Glpi\Dashboard\Widget::multipleAreas()), même cadre (`div.dashboard.printer_barchart`).
 *
 * Bouton posé par le hook PRE_SHOW_TAB puis logé par le script dans l'en-tête du tableau natif « Cartouche -
 * Informations inventoriées » ; le graphique s'ouvre dans une fenêtre. Dans Alertes toner, une seule fenêtre pour toute la
 * page (renderForList()), ouverte par le clic droit ou un clic sur le niveau.
 *
 * Données : les relevés gardés par le plugin (PluginPrintgestionTonerreading, RETENTION_DAYS jours). La tâche
 * quotidienne n'enregistre un relevé que quand le niveau d'un toner CHANGE : un toner sans relevé un jour donné est
 * resté à son dernier niveau. Chaque toner est donc prolongé à son dernier niveau connu (levelsAt()) : à chaque date,
 * tous les toners ont une valeur. Une remontée d'au moins « Delta détection cartouche » points entre deux relevés est un
 * changement de cartouche (même seuil que la détection des poses), marqué sur la courbe et listé sous le graphique, avec
 * les poses qu'aucune hausse ne montre (toner sans pourcentage, « Marquer posée » : mergeChanges()).
 * Le niveau d'aujourd'hui, lu dans l'inventaire de GLPI, s'y ajoute sans attendre la tâche (withCurrent()).
 * Le widget natif ne connaît que sa palette : les couleurs des toners (noir, cyan, magenta, jaune) sont appliquées par
 * le script une fois le graphique créé.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionTonerchart {

    /** Couleur de courbe par couleur de toner (correspondance SNMP, sinon nom de la propriété). */
    const COLORS = [
        'black'   => '#1f2328',
        'cyan'    => '#0ea5e9',
        'magenta' => '#d6336c',
        'yellow'  => '#f2b200',
    ];
    const OTHER_COLORS = ['#6f42c1', '#2fb344', '#f76707', '#4263eb', '#868e96', '#ae3ec9'];

    /** Périodes : celles du graphique natif des compteurs de pages, libellés de GLPI. */
    public static function getPeriods(): array {
        return [
            'P1M'    => sprintf(__('Last %s days'), 30),
            'P3M'    => __('Last quarter'),
            'P1Y'    => __('Last year'),
            'P1000Y' => __('All time'),
        ];
    }

    /** Distributions : celles du graphique natif des compteurs de pages, libellés de GLPI. */
    public static function getFormats(): array {
        return [
            'dynamic' => __('Dynamic distribution'),
            'daily'   => __('Daily'),
            'weekly'  => __('Weekly'),
            'monthly' => __('Monthly'),
        ];
    }

    /** Le graphique se montre à qui peut voir l'imprimante, module toner allumé. Sans imprimante : le droit en général (liste). */
    public static function canView(?Printer $printer = null): bool {
        if (!PluginPrintgestionConfig::isFeatureEnabled('toner')) {
            return false;
        }
        return $printer === null
            ? Printer::canView()
            : (int) $printer->getID() > 0 && $printer->can((int) $printer->getID(), READ);
    }

    /** Menu déroulant au balisage du graphique natif (components/printer_graph_buttons.html.twig). */
    private static function dropdown(string $name, string $icon, array $choices, string $current): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = "<div class='dropdown' data-pg-select='" . $esc($name) . "'>"
            . "<button class='btn dropdown-toggle' type='button' data-bs-toggle='dropdown' aria-expanded='false'>"
            . "<i class='{$icon} me-2'></i><span data-pg-select-label='1'>" . $esc($choices[$current]) . "</span></button><ul class='dropdown-menu'>";
        foreach ($choices as $key => $label) {
            $html .= "<li><span class='dropdown-item" . ($key === $current ? ' active' : '') . "' role='button' data-key='" . $esc($key) . "'>"
                . $esc($label) . "</span></li>";
        }
        return $html . '</ul></div>';
    }

    /**
     * Bouton et fenêtre du graphique. Le bouton est déplacé par le script dans l'en-tête du tableau natif
     * « Cartouche - Informations inventoriées » (à droite) ; sans ce tableau, il reste en haut de l'onglet.
     */
    public static function renderButton(Printer $printer): void {
        if (!self::canView($printer)) {
            return;
        }
        $modal = 'pg-tonerchart-' . mt_rand();

        echo "<div class='d-flex justify-content-end mb-2' id='{$modal}-slot'>"
            . "<button type='button' class='btn btn-sm btn-primary text-nowrap' id='{$modal}-open' data-bs-toggle='modal' data-bs-target='#{$modal}'>"
            . "<i class='ti ti-chart-line me-1'></i>" . htmlspecialchars(__('Historique des cartouches', 'printgestion'), ENT_QUOTES, 'UTF-8') . "</button></div>";
        self::renderModal($modal, $printer);
    }

    /**
     * Alertes toner : la fenêtre seule, une pour toute la page. Le script l'ouvre pour l'imprimante de la ligne, au clic
     * droit (signal « toner-chart ») ou au clic sur un élément data-pg-toner-chart.
     */
    public static function renderForList(): void {
        if (!self::canView()) {
            return;
        }
        // Style du widget natif : GLPI ne le charge que sur ses propres pages à graphiques.
        echo Html::scss('css/standalone/dashboard.scss');
        self::renderModal('pg-tonerchart', null);
    }

    /** Fenêtre du graphique et son script. Sans imprimante, elle attend celle que le script lui donnera à l'ouverture. */
    private static function renderModal(string $modal, ?Printer $printer): void {
        global $CFG_GLPI;

        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $title = __('Historique des cartouches — %s', 'printgestion');

        echo "<div class='modal fade' id='{$modal}' tabindex='-1' aria-hidden='true'>"
            . "<div class='modal-dialog modal-xl modal-dialog-centered modal-dialog-scrollable' style='max-width:min(1360px, 94vw)'><div class='modal-content'>"
            . "<div class='modal-header'><h3 class='modal-title'><i class='ti ti-chart-line me-2'></i><span data-pg-chart-title='1'>"
            . $esc($printer !== null ? sprintf($title, $printer->getFriendlyName()) : '') . "</span></h3>"
            . "<button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='" . $esc(__('Fermer', 'printgestion')) . "'></button></div>"
            . "<div class='modal-body'>"
            . "<div class='d-flex gap-2 w-full'>"
            . self::dropdown('period', 'ti ti-calendar', self::getPeriods(), 'P1Y')
            . self::dropdown('format', 'ti ti-chart-dots-3', self::getFormats(), 'dynamic')
            . "</div>"
            . "<div class='dashboard printer_barchart pt-2' data-pg-chart='1'></div>"
            . "<div class='text-secondary small mt-2' data-pg-chart-status='1'></div>"
            . "<div class='mt-3' data-pg-chart-changes='1'></div>"
            . "</div></div></div></div>";

        $config = json_encode([
            'modal'    => $modal,
            'url'      => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/toner_chart.php',
            'printer'  => $printer !== null ? (int) $printer->getID() : 0,
            'name'     => $printer !== null ? (string) $printer->fields['name'] : '',
            'period'   => 'P1Y',
            'format'   => 'dynamic',
            'header'   => Printer_CartridgeInfo::getTypeName(Session::getPluralNumber()),
            'echarts'  => rtrim((string) $CFG_GLPI['root_doc'], '/') . '/lib/echarts.js',
            'messages' => [
                'title'   => $title,
                'loading' => __('Chargement des relevés…', 'printgestion'),
                'empty'   => __('Aucun relevé de niveau pour cette imprimante : le graphique se remplit avec les relevés SNMP (ou manuels).', 'printgestion'),
                'nolevel' => __('Cette imprimante ne donne pas de pourcentage, seulement un état : pas de courbe possible.', 'printgestion'),
                'error'   => __('Graphique indisponible (relevés illisibles) : réessayez, ou consultez le journal du plugin.', 'printgestion'),
                'summary' => __('%1$d relevé(s), du %2$s au %3$s.', 'printgestion'),
                'single'  => __('Un seul relevé pour l\'instant, le %s : la courbe se trace quand un niveau change.', 'printgestion'),
                'changes' => __('Changements de cartouche détectés', 'printgestion'),
                'none'    => __('Aucun changement de cartouche détecté sur cette période.', 'printgestion'),
                'since'   => __('Premier relevé le %s : les niveaux d\'avant ne sont pas connus.', 'printgestion'),
                'date'    => __('Date', 'printgestion'),
                'toner'   => __('Toner', 'printgestion'),
                'change'  => __('Constat', 'printgestion'),
                'changed' => __('Changement de cartouche', 'printgestion'),
                'replaced'       => __('cartouche changée', 'printgestion'),
                'sent'           => __('Cartouche commandée', 'printgestion'),
                'sent_cancelled' => __('Cartouche commandée (annulée depuis)', 'printgestion'),
                'legend'         => __('● cartouche changée, ▼ cartouche commandée.', 'printgestion'),
                'dashed'         => __('Pointillé : tambour, développeur, kit.', 'printgestion'),
            ],
        ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Page complète : le script du plugin est chargé en pied de page, donc après cet appel. Onglet : il est déjà là.
        echo "<script>(function () {
  var start = function () { if (window.pgTonerChart) { window.pgTonerChart({$config}); } };
  if (window.pgTonerChart) { start(); } else { document.addEventListener('DOMContentLoaded', start); }
})();</script>";
    }

    /** Début de la période (Y-m-d H:i:s), null pour tout l'historique. */
    public static function periodStart(string $period): ?string {
        return match ($period) {
            'P1M'    => date('Y-m-d 00:00:00', strtotime('-1 month')),
            'P3M'    => date('Y-m-d 00:00:00', strtotime('-3 months')),
            'P1000Y' => null,
            default  => date('Y-m-d 00:00:00', strtotime('-1 year')),
        };
    }

    /**
     * Le graphique d'une imprimante : widget natif (HTML et son script) et ce que le script y ajoute (couleurs des
     * toners, changements de cartouche), plus le tableau des changements.
     *
     * @return array ['html' => string, 'chart_id' => string, 'series' => [['property', 'name', 'cartridge', 'color', 'dashed',
     *                'marks' => [[index, niveau, date]], 'orders' => [[index, niveau, date, annulé]]]],
     *                'changes' => [['date', 'property', 'name', 'cartridge', 'color', 'text']] (même sans courbe),
     *                'count' => int (jours), 'from' => ?string, 'to' => ?string,
     *                'single' => ?string (date, quand un seul jour a été relevé),
     *                'since' => ?string (premier relevé, quand rien n'est connu avant la période),
     *                'no_percent' => bool (sans courbe : l'imprimante ne donne que des états)]
     */
    public static function getData(Printer $printer, string $period, string $format): array {
        global $DB;

        $printers_id = (int) $printer->getID();
        $delta       = max(1, min(100, (int) (PluginPrintgestionConfig::getInstance()->fields['detection_delta'] ?? 20)));
        $empty       = ['html' => '', 'chart_id' => '', 'series' => [], 'count' => 0, 'from' => null, 'to' => null, 'single' => null];

        // Tous les relevés de l'imprimante (dédoublonnés à l'écriture : peu de lignes), y compris avant la période :
        // le dernier relevé d'avant donne le niveau au début de la période.
        $readings = [];
        foreach ($DB->request([
            'SELECT' => ['property_name', 'level_percent', 'reading_date'],
            'FROM'   => PluginPrintgestionTonerreading::getTable(),
            'WHERE'  => ['printers_id' => $printers_id],
            'ORDER'  => ['reading_date', 'property_name'],
        ]) as $row) {
            $readings[(string) $row['property_name']][] = [(string) $row['reading_date'], max(0, min(100, (int) $row['level_percent']))];
        }
        // Et le niveau que GLPI connaît maintenant : la tâche quotidienne ne l'a pas forcément encore gardé.
        $levels         = PluginPrintgestionSnmpadapter::getLevels([$printers_id])[$printers_id] ?? [];
        $recorded       = $readings;
        $readings       = self::withCurrent($readings, $levels, PluginPrintgestionSnmpadapter::getDates([$printers_id])[$printers_id] ?? []);
        $last_inventory = trim((string) ($printer->fields['last_inventory_update'] ?? ''));
        $end            = $last_inventory !== '' ? date('Y-m-d 00:00:00', min(time(), (int) strtotime($last_inventory))) : null;
        $start          = self::periodStart($period);
        $timeline       = self::timeline($readings, $start, $end, $delta);
        $long           = new IntlDateFormatter($_SESSION['glpilanguage'] ?? 'fr_FR', IntlDateFormatter::MEDIUM, IntlDateFormatter::NONE);

        // Nom, cartouche et couleur d'un consommable, lus une fois (courbe et liste des changements).
        $tags      = (new \Glpi\Inventory\Asset\Cartridge($printer))->knownTags();
        $described = [];
        $other     = 0;
        $describe  = static function (string $property) use ($printers_id, $tags, &$described, &$other): array {
            if (!isset($described[$property])) {
                $mapping = PluginPrintgestionSnmpmapping::resolveForPrinter($printers_id, $property);
                $color   = (string) ($mapping['toner_color'] ?? '');
                if (!isset(self::COLORS[$color]) && preg_match('/(black|cyan|magenta|yellow)/', $property, $m)) {
                    $color = $m[1];
                }
                $cartridge_id         = PluginPrintgestionSnmpmapping::resolveCartridgeItemForSnmp($printers_id, $property);
                $described[$property] = [
                    'property'  => $property,
                    'name'      => (string) ($tags[$property]['name'] ?? $property),
                    'cartridge' => $cartridge_id > 0 ? (string) Dropdown::getDropdownName(CartridgeItem::getTable(), $cartridge_id) : '',
                    'color'     => self::COLORS[$color] ?? self::OTHER_COLORS[$other++ % count(self::OTHER_COLORS)],
                ];
            }
            return $described[$property];
        };

        // Changements de cartouche : hausses de niveau, et poses qu'aucune hausse ne montre. Relevé de la nuit ramené au vrai
        // jour (withCurrent()) : la pose détectée avec lui aussi.
        $installs = self::installsFor($printers_id, $start);
        foreach ($installs as &$install) {
            $at = array_search($install['date'], array_column($recorded[$install['property']] ?? [], 0), true);
            if ($at !== false) {
                $install['date'] = $readings[$install['property']][$at][0];
            }
        }
        unset($install);
        $merged  = self::mergeChanges(array_map(static fn(array $line): array => $line['changes'], $timeline['series']), $installs);
        $changes = [];
        foreach ($merged as $property => $list) {
            foreach ($list as $change) {
                $changes[] = $describe((string) $property) + [
                    'date' => (string) $long->format(new DateTime($change['date'])),
                    'sort' => $change['date'],
                    'text' => self::describeChange($change),
                ];
            }
        }
        usort($changes, static fn(array $a, array $b) => strcmp($b['sort'], $a['sort']));

        // Rien d'avant la période (« Depuis le début » : l'année, les relevés plus vieux finissent par être purgés).
        $days   = self::readingDays($readings);
        $first  = $days === [] ? null : min($days);
        $common = [
            'changes' => $changes,
            'since'   => $first !== null && $first >= substr((string) ($start ?? self::periodStart('P1Y')), 0, 10)
                ? (string) $long->format(new DateTime($first)) : null,
        ];
        if (empty($timeline['series'])) {
            return ['no_percent' => $levels !== [] && !in_array(true, array_column($levels, 'usable'), true)] + $common + $empty;
        }

        // Envois de cartouche déclenchés (commandes) depuis le début de l'axe : repérés sur la courbe et dans le survol,
        // pour vérifier d'un coup d'œil le niveau du toner le jour de la commande.
        $orders  = self::ordersFor($printers_id, (string) $timeline['from']);
        $dynamic = $format === 'dynamic' || !isset(self::getFormats()[$format]);

        // Changements à marquer sur les courbes : jamais avant le début de l'axe.
        $on_axis = array_map(
            static fn(array $list): array => array_filter($list, static fn(array $c): bool => $c['date'] >= $timeline['from']),
            array_intersect_key($merged, $timeline['series'])
        );

        // Dates du graphique : celles des relevés, des commandes et des poses (distribution dynamique) ou une par jour, semaine,
        // mois. array_values() avant l'éclatement : des clés texte (propriétés) seraient prises pour des arguments nommés.
        $dates = $dynamic
            ? array_values(array_unique(array_merge(
                array_column($orders, 'date'),
                ...array_values(array_map(static fn(array $list): array => array_column($list, 'date'), $on_axis)),
                ...array_values(array_map(static fn(array $s) => array_column($s['points'], 0), $timeline['series']))
            )))
            : self::bucketDates((string) $timeline['from'], (string) $timeline['to'], $format);
        sort($dates);

        $fmt = new IntlDateFormatter(
            $_SESSION['glpilanguage'] ?? 'fr_FR',
            IntlDateFormatter::NONE,
            IntlDateFormatter::NONE,
            null,
            null,
            $format === 'monthly' ? 'MMM y' : 'd MMM y'
        );
        $labels = array_map(static fn(string $date) => (string) $fmt->format(new DateTime($date)), $dates);

        $series = [];
        foreach (array_map('strval', array_keys($timeline['series'])) as $property) {
            // Changement de cartouche : sur le point de la date (ou de la période) qui le contient ; une pose sans hausse, au
            // niveau tracé ce jour-là (aucun repère s'il n'est pas connu).
            $values = self::levelsAt($readings[$property], $dates);
            $marks  = [];
            foreach ($on_axis[$property] ?? [] as $change) {
                foreach ($dates as $index => $date) {
                    if ($date >= $change['date']) {
                        $level = $change['from'] !== null ? $change['to'] : ($values[$index] ?? $change['to']);
                        if ($level !== null) {
                            $marks[] = [$index, $level, (string) $long->format(new DateTime($change['date']))];
                        }
                        break;
                    }
                }
            }
            // Envois déclenchés pour ce toner : sur le point de leur date, au niveau tracé ce jour-là.
            $sent = [];
            foreach (self::placeOrders(array_values(array_filter($orders, static fn(array $o) => $o['property'] === $property)), $dates) as [$index, $order]) {
                $sent[] = [
                    $index,
                    $values[$index] ?? $order['level'],
                    (string) $long->format(new DateTime($order['date'])),
                    $order['statut'] === 'cancelled',
                ];
            }
            $series[] = $describe($property) + [
                // Tambour, développeur, kit : même couleur que le toner, trait pointillé.
                'dashed' => !PluginPrintgestionAlert::isToner($property),
                'values' => $values,
                'marks'  => $marks,
                'orders' => $sent,
            ];
        }
        // Ordre habituel : les toners (noir, cyan, magenta, jaune), puis les autres consommables, par couleur et par nom.
        $rank = array_flip(array_values(self::COLORS));
        $sort = static fn(array $s): array => [$s['dashed'], $rank[$s['color']] ?? 99, $s['name']];
        usort($series, static fn(array $a, array $b) => $sort($a) <=> $sort($b));

        // Widget natif, tel que l'appelle le graphique des compteurs de pages (PrinterLog::showMetrics()).
        $rand = mt_rand();
        $html = \Glpi\Dashboard\Widget::multipleAreas([
            'data'        => [
                'labels' => $labels,
                'series' => array_map(static fn(array $s) => ['name' => $s['name'], 'data' => $s['values']], $series),
            ],
            'label'       => __('Niveaux des cartouches', 'printgestion'),
            'icon'        => CartridgeItem::getIcon(),
            'color'       => '#ffffff',
            'distributed' => false,
            'show_points' => true,
            'line_width'  => 2,
            'rand'        => $rand,
        ]);

        return $common + [
            'html'     => $html,
            'chart_id' => Toolbox::slugify('chart_' . $rand),
            'series'   => array_map(static fn(array $s) => array_diff_key($s, ['values' => true]), $series),
            'count'    => $timeline['count'],
            'from'     => (string) $long->format(new DateTime((string) $timeline['from'])),
            'to'       => (string) $long->format(new DateTime((string) $timeline['to'])),
            'single'   => count($days) === 1 ? (string) $long->format(new DateTime($days[0])) : null,
        ];
    }

    /**
     * Changements de cartouche de chaque toner : les hausses de niveau, plus les poses enregistrées qu'aucune hausse ne
     * montre. Même toner à un jour près : la même cartouche, une seule ligne (la tâche passe la nuit, une hausse porte
     * souvent la date du lendemain de la pose). Sans base, testée par la CI.
     *
     * @param array $rises    propriété => [['date', 'from', 'to']] (timeline())
     * @param array $installs [['date', 'property', 'level', 'confirmed']] (installsFor() : les détectées d'abord)
     * @return array propriété => [['date', 'from' => ?int (null : pose sans hausse), 'to' => ?int, 'confirmed' => ?bool]]
     */
    public static function mergeChanges(array $rises, array $installs): array {
        $day = static fn(string $date): int => (int) strtotime(substr($date, 0, 10) . ' 12:00:00 UTC');
        foreach ($installs as $install) {
            foreach ($rises[$install['property']] ?? [] as $known) {
                if (abs($day($known['date']) - $day($install['date'])) <= 86400) {
                    continue 2;
                }
            }
            $rises[$install['property']][] = ['date' => $install['date'], 'from' => null, 'to' => $install['level'], 'confirmed' => $install['confirmed']];
        }
        return $rises;
    }

    /** Ce qui dit qu'une cartouche a été changée : la hausse de niveau, la pose enregistrée, ou l'envoi marqué « Posée ». */
    private static function describeChange(array $change): string {
        return match (true) {
            $change['from'] !== null => sprintf(__('%1$d %% → %2$d %%', 'printgestion'), $change['from'], $change['to']),
            $change['confirmed']     => __('Envoi marqué « Posée »', 'printgestion'),
            $change['to'] !== null   => sprintf(__('Pose détectée (%d %%)', 'printgestion'), $change['to']),
            default                  => __('Pose détectée', 'printgestion'),
        };
    }

    /**
     * Relevés gardés, plus le niveau actuel de chaque toner (inventaire de GLPI), sans rien écrire. Son jour est celui où
     * ce niveau a changé : même jour que le dernier relevé, il le remplace ; plus récent, il s'ajoute ; plus ancien, il est
     * ignoré. Même niveau que le dernier relevé : la tâche passe la nuit, le relevé est ramené au vrai jour du changement
     * s'il tombe entre l'avant-dernier et lui ; rien si l'avant-dernier avait déjà ce niveau (relevés saisis à la main : le
     * jour de l'inventaire est celui de la saisie). Sans base, testée par la CI.
     *
     * @param array $readings propriété => [[date 'Y-m-d H:i:s', niveau]], chaque liste triée par date
     * @param array $levels   propriété => ['usable', 'value', 'source'] (PluginPrintgestionSnmpadapter::getLevels())
     * @param array $dates    ligne de l'inventaire => date de sa valeur (PluginPrintgestionSnmpadapter::getDates())
     * @return array comme $readings
     */
    public static function withCurrent(array $readings, array $levels, array $dates): array {
        foreach ($levels as $property => $level) {
            $property = (string) $property;
            // Niveau recalculé (restant / max) : sa date est celle de ses lignes d'état, la plus récente.
            $computed = ($level['source'] ?? '') === 'computed';
            $day      = '';
            foreach ($dates as $line => $date) {
                $slot = $computed ? (PluginPrintgestionSnmpadapter::getStateBase((string) $line)['base'] ?? null) : (string) $line;
                if ($slot === $property) {
                    $day = max($day, substr((string) $date, 0, 10));
                }
            }
            if (empty($level['usable']) || $day === '') {
                continue;
            }
            $value    = max(0, min(100, (int) $level['value']));
            $points   = $readings[$property] ?? [];
            $last     = count($points) - 1;
            $last_day = substr($points[$last][0] ?? '', 0, 10);
            if ($last >= 0 && $points[$last][1] === $value) {
                $changed = ($points[$last - 1][1] ?? null) !== $value;
                if ($changed && $day < $last_day && $day > substr($points[$last - 1][0] ?? '', 0, 10)) {
                    $points[$last][0] = $day . ' 00:00:00';
                }
            } elseif ($day === $last_day) {
                $points[$last][1] = $value;
            } elseif ($day > $last_day) {
                $points[] = [$day . ' 00:00:00', $value];
            }
            $readings[$property] = $points;
        }
        return $readings;
    }

    /** Jours des relevés, tous toners confondus (Y-m-d) : quatre toners relevés le même jour font un seul relevé. */
    private static function readingDays(array $readings, ?string $start = null): array {
        $days = [];
        foreach ($readings as $points) {
            foreach ($points as [$date]) {
                if ($start === null || $date >= $start) {
                    $days[substr($date, 0, 10)] = true;
                }
            }
        }
        return array_keys($days);
    }

    /**
     * Poses enregistrées d'une imprimante depuis une date (null : toutes), dans les entités de l'utilisateur : détectées
     * (`cartridge_history`, hors lignes d'amorçage), puis confirmées (expéditions « Posée »). Au jour, comme les relevés.
     *
     * @return array [['date' => 'Y-m-d 00:00:00', 'property' => string, 'level' => ?int, 'confirmed' => bool]]
     */
    private static function installsFor(int $printers_id, ?string $start): array {
        global $DB;

        $out = [];
        foreach ([
            [PluginPrintgestionCartridgehistory::getTable(), 'date_install', 'level_at_install', ['is_detected' => 1]],
            [PluginPrintgestionExpedition::getTable(), 'date_installed', null, ['statut' => PluginPrintgestionExpedition::STATUS_INSTALLED]],
        ] as [$table, $field, $level, $where]) {
            $where += ['printers_id' => $printers_id, 'NOT' => [$field => null]];
            if ($start !== null) {
                $where[$field] = ['>=', $start];
            }
            foreach ($DB->request([
                'SELECT' => array_filter(['toner_property', $field, $level]),
                'FROM'   => $table,
                'WHERE'  => array_merge($where, getEntitiesRestrictCriteria($table, '', '', true)),
                'ORDER'  => [$field],
            ]) as $row) {
                if ((string) $row['toner_property'] !== '') {
                    $out[] = [
                        'date'      => substr((string) $row[$field], 0, 10) . ' 00:00:00',
                        'property'  => (string) $row['toner_property'],
                        'level'     => $level !== null && $row[$level] !== null ? (int) $row[$level] : null,
                        'confirmed' => $level === null,
                    ];
                }
            }
        }
        return $out;
    }

    /**
     * Envois de cartouche déclenchés pour une imprimante depuis une date (date de la commande : `date_alert` de
     * l'expédition), les plus anciens d'abord. Entités de l'utilisateur seulement : une imprimante transférée laisse ses
     * envois à l'ancien client.
     *
     * @return array [['date' => 'Y-m-d H:i:s', 'property' => string, 'level' => ?int, 'statut' => string]]
     */
    private static function ordersFor(int $printers_id, string $from): array {
        global $DB;

        $table = PluginPrintgestionExpedition::getTable();
        $where = ['printers_id' => $printers_id, 'NOT' => ['date_alert' => null]];
        if ($from !== '') {
            $where['date_alert'] = ['>=', $from];
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => ['date_alert', 'toner_property', 'level_at_alert', 'statut'],
            'FROM'   => $table,
            'WHERE'  => array_merge($where, getEntitiesRestrictCriteria($table, '', '', true)),
            'ORDER'  => ['date_alert'],
        ]) as $row) {
            $out[] = [
                'date'     => (string) $row['date_alert'],
                'property' => (string) $row['toner_property'],
                'level'    => $row['level_at_alert'] === null ? null : (int) $row['level_at_alert'],
                'statut'   => (string) $row['statut'],
            ];
        }
        return $out;
    }

    /**
     * Point de l'axe de chaque commande : la première date de l'échelle qui la contient (la date même en distribution
     * dynamique, la fin du jour, de la semaine ou du mois sinon). Une commande après la fin de l'axe n'est pas placée.
     * Sans base, testée par la CI.
     *
     * @param array $orders [['date' => 'Y-m-d H:i:s', …]] triés par date
     * @param array $dates  dates triées
     * @return array [[index, commande]]
     */
    public static function placeOrders(array $orders, array $dates): array {
        $out = [];
        $i   = 0;
        $n   = count($dates);
        foreach ($orders as $order) {
            while ($i < $n && $dates[$i] < $order['date']) {
                $i++;
            }
            if ($i < $n) {
                $out[] = [$i, $order];
            }
        }
        return $out;
    }

    /**
     * Niveau d'un toner à chaque date (dernier relevé connu à cette date, null avant son premier relevé). Sans base,
     * testée par la CI.
     *
     * @param array $points [[date 'Y-m-d H:i:s', niveau]] triés par date
     * @param array $dates  dates triées
     * @return array niveaux (int|null), dans l'ordre des dates
     */
    public static function levelsAt(array $points, array $dates): array {
        $values  = [];
        $i       = 0;
        $current = null;
        foreach ($dates as $date) {
            while ($i < count($points) && $points[$i][0] <= $date) {
                $current = $points[$i][1];
                $i++;
            }
            $values[] = $current;
        }
        return $values;
    }

    /**
     * Dates d'une distribution journalière, hebdomadaire ou mensuelle entre deux dates : la fin de chaque jour, de chaque
     * semaine (dimanche) ou de chaque mois, la dernière ramenée à la date de fin. Sans base, testée par la CI.
     *
     * @return string[] dates 'Y-m-d H:i:s'
     */
    public static function bucketDates(string $from, string $to, string $format): array {
        $start = new DateTimeImmutable(substr($from, 0, 10));
        $stop  = new DateTimeImmutable(substr($to, 0, 10) . ' 23:59:59');
        $dates = [];
        $day   = $start;
        for ($guard = 0; $guard < 5000 && $day <= $stop; $guard++) {
            $bucket_end = match ($format) {
                'weekly'  => $day->modify('sunday this week')->setTime(23, 59, 59),
                'monthly' => $day->modify('last day of this month')->setTime(23, 59, 59),
                default   => $day->setTime(23, 59, 59),
            };
            $dates[] = ($bucket_end > $stop ? $stop : $bucket_end)->format('Y-m-d H:i:s');
            $day     = $bucket_end->modify('+1 second');
        }
        return $dates;
    }

    /**
     * Ligne de temps commune, sans base (testée par la CI) : les relevés ne sont enregistrés que quand un niveau change,
     * chaque toner est donc prolongé à son dernier niveau connu sur toutes les dates de l'échelle.
     *
     * Échelle : dates des relevés de la période, plus le début de la période quand un relevé d'avant donne le niveau à
     * prolonger (jamais un axe ouvert sur du vide), et la date de fin (dernier inventaire de l'imprimante) quand elle est
     * plus récente que le dernier relevé.
     *
     * @param array   $readings propriété => [[date 'Y-m-d H:i:s', niveau]], chaque liste triée par date
     * @param ?string $start    début de la période (null : tout l'historique)
     * @param ?string $end      dernier inventaire (null : inconnu)
     * @param int     $delta    remontée minimale (points) qui vaut changement de cartouche
     * @return array ['series' => propriété => ['points' => [[date, niveau]], 'changes' => [['date', 'from', 'to']]],
     *                'count' => jours relevés dans la période, 'from' => ?string, 'to' => ?string]
     */
    public static function timeline(array $readings, ?string $start, ?string $end, int $delta): array {
        $dates = [];
        foreach ($readings as $points) {
            foreach ($points as [$date]) {
                if ($start === null || $date >= $start) {
                    $dates[$date] = true;
                }
            }
        }
        $last = empty($dates) ? null : max(array_keys($dates));
        if ($end !== null && ($last === null || $end > $last) && ($start === null || $end >= $start)) {
            $dates[$end] = true;
        }
        // Début de période seulement s'il y a un niveau d'avant à prolonger : sinon l'axe s'ouvrirait sur du vide.
        if ($start !== null) {
            foreach ($readings as $points) {
                if (!empty($points) && $points[0][0] < $start) {
                    $dates[$start] = true;
                    break;
                }
            }
        }
        ksort($dates);
        $dates = array_keys($dates);

        $series = [];
        foreach ($readings as $property => $points) {
            $values = [];
            foreach (self::levelsAt($points, $dates) as $i => $level) {
                if ($level !== null) {
                    $values[] = [$dates[$i], $level];
                }
            }
            if (empty($values)) {
                continue;
            }
            $changes = [];
            for ($k = 1, $n = count($points); $k < $n; $k++) {
                if ($points[$k][1] - $points[$k - 1][1] >= $delta && ($start === null || $points[$k][0] >= $start)) {
                    $changes[] = ['date' => $points[$k][0], 'from' => $points[$k - 1][1], 'to' => $points[$k][1]];
                }
            }
            $series[(string) $property] = ['points' => $values, 'changes' => $changes];
        }
        return ['series' => $series, 'count' => count(self::readingDays($readings, $start)), 'from' => $dates[0] ?? null, 'to' => empty($dates) ? null : end($dates)];
    }
}
