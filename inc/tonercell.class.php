<?php
/**
 * PluginPrintgestionTonercell — cellules du tableau « Alertes toner » (PluginPrintgestionAlertview) : barre du niveau,
 * mini-jauges de tous les toners de l'imprimante, client court, icônes avec bulle seulement quand il y a quelque chose.
 *
 * Le tableau reste la recherche native de GLPI : types, tri et filtres des colonnes inchangés. À l'écran, le crochet
 * giveItem (hook.php) passe ici avant l'affichage natif ; dans un export, texte simple. Aucune requête : tout est lu avec
 * la ligne (additionalfields).
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionTonercell {

    /** À l'écran, et non dans un export (CSV, tableur, PDF) : le HTML n'est rendu que là. */
    private static function onScreen(): bool {
        return in_array((int) Search::$output_type, [Search::HTML_OUTPUT, Search::GLOBAL_SEARCH], true);
    }

    private static function esc($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /** Attributs d'une bulle d'aide. */
    private static function tip(string $text): string {
        return " data-bs-toggle='tooltip' data-bs-placement='top' title='" . self::esc($text) . "' aria-label='" . self::esc($text) . "'";
    }

    /** Petite icône avec sa bulle. */
    private static function icon(string $icon, string $text): string {
        return "<span class='ms-1' role='img' style='cursor:help'" . self::tip($text) . "><i class='{$icon}'></i></span>";
    }

    /**
     * Contenu d'une cellule (crochet giveItem). Chaîne vide : GLPI affiche la valeur comme d'habitude.
     *
     * @param int    $num  numéro de l'option de recherche
     * @param array  $data ligne du moteur de recherche (« <type>_<option> » => valeurs)
     * @param string $key  clé de cette cellule dans la ligne
     */
    public static function giveItem(int $num, array $data, string $key): string {
        $cell  = (array) ($data[$key][0] ?? []);
        $value = $cell['name'] ?? null;

        if ($num === 80) {
            $path = (new \Glpi\Toolbox\SanitizedStringsDecoder())->decodeHtmlSpecialCharsInCompletename((string) $value);
            if ($path === '') {
                return '';
            }
            return self::onScreen() ? Entity::badgeCompletename(self::shortEntity($path), $path) : self::esc($path);
        }
        if (!self::onScreen()) {
            return '';
        }
        switch ($num) {
            case 3:
                // Référence non résolue : signalée ici, à la place d'une colonne presque toujours vide.
                $error = trim((string) ($cell['ref_error'] ?? ''));
                return $error === '' ? '' : self::esc((string) $value !== '' ? $value : '—') . self::icon('ti ti-help-hexagon text-purple', $error);

            case 4:
                if ($value === null) {
                    return '';
                }
                // Un clic ouvre l'historique des cartouches (droit sur l'imprimante revérifié à l'ouverture).
                $chart = PluginPrintgestionTonerchart::canView() ? [
                    'printers-id'  => (int) ($cell['printers_id'] ?? 0),
                    'printer-name' => (string) ($data[PluginPrintgestionAlertview::class . '_1'][0]['name'] ?? ''),
                    'property'     => (string) ($cell['toner_property'] ?? ''),
                ] : [];
                return self::level((int) $value, (string) ($cell['toner_color'] ?? ''), $chart)
                    . (empty($cell['level_suspect']) ? '' : self::icon('ti ti-snowflake text-azure', sprintf(__('Niveau figé suspect : l\'imprimante imprime, mais ce niveau ne bouge plus depuis au moins %d jours.', 'printgestion'), PluginPrintgestionAlert::FROZEN_DAYS)));

            case 5:
                // Imprimante muette : les jours baissent tout seuls, l'horloge dit pourquoi.
                $age = (string) ($cell['readings_age'] ?? '') !== ''
                    ? self::icon('ti ti-clock-pause text-warning', sprintf(_n('Relevés arrêtés depuis %d jour : les jours restants suivent le dernier rythme connu.', 'Relevés arrêtés depuis %d jours : les jours restants suivent le dernier rythme connu.', (int) $cell['readings_age'], 'printgestion'), (int) $cell['readings_age']))
                    : '';
                if ($value !== null) {
                    return $age === '' ? '' : self::esc($value) . $age;
                }
                return "<span class='text-muted' style='cursor:help'" . self::tip((int) ($cell['level_percent'] ?? 0) < 0
                    ? __('L\'imprimante ne donne pas de pourcentage : pas de calcul possible.', 'printgestion')
                    : sprintf(__('En cours de mesure : il faut %d jours de relevés et une consommation mesurée. En attendant, c\'est le pourcentage qui décide.', 'printgestion'), PluginPrintgestionAlert::RELIABLE_DAYS)) . '>—</span>';

            case 20:
                // Jamais vu : dit pourquoi, au lieu d'une case blanche.
                return (string) $value !== '' ? '' : "<span class='text-muted' style='cursor:help'"
                    . self::tip(__('Aucun changement vu depuis que cette imprimante est suivie.', 'printgestion')) . '>—</span>';
        }
        return '';
    }

    /** Client d'un chemin d'entité : ses deux derniers niveaux (« Client > Site »), sans l'entité racine. */
    public static function shortEntity(string $path): string {
        $levels = explode(' > ', $path);
        if (count($levels) > 1) {
            array_shift($levels);
        }
        return implode(' > ', array_slice($levels, -2));
    }

    /** Remplissage d'une barre ou d'une jauge, à la couleur du toner (celles de PluginPrintgestionTonerchart::COLORS) ; rien à 0 %. */
    private static function fill(string $class, string $side, string $color, int $level): string {
        $ink = isset(PluginPrintgestionTonerchart::COLORS[$color]) ? $color : 'other';
        return $level === 0 ? '' : "<span class='{$class} pg-ink-{$ink}' style='{$side}:" . min(100, $level) . "%'></span>";
    }

    /**
     * Niveau d'un toner : barre à sa couleur et pourcentage ; sans pourcentage, barre hachurée et état.
     *
     * @param int   $level pourcentage, ou marque de l'état (PluginPrintgestionAlertview::LEVEL_*_STATE)
     * @param array $chart attributs « data-… » du clic qui ouvre l'historique ; vide : simple texte
     */
    public static function level(int $level, string $color, array $chart = []): string {
        $state = $level < 0;
        $tips  = array_filter([
            $state ? __('L\'imprimante ne donne pas de pourcentage, seulement cet état.', 'printgestion') : '',
            $chart !== [] ? __('Voir l\'historique des cartouches', 'printgestion') : '',
        ]);
        $attributes = $tips === [] ? '' : " data-bs-toggle='tooltip' data-bs-trigger='hover' data-bs-placement='top' title='" . self::esc(implode(' ', $tips)) . "'";
        foreach ($chart as $name => $value) {
            $attributes .= " data-{$name}='" . self::esc($value) . "'";
        }
        $text = match (true) {
            !$state                                                    => $level . ' %',
            $level === PluginPrintgestionAlertview::LEVEL_EMPTY_STATE => __('Vide', 'printgestion'),
            default                                                    => __('Presque vide', 'printgestion'),
        };
        $html = "<span class='pg-level-track" . ($state ? ' pg-level-none' : '') . "'>" . ($state ? '' : self::fill('pg-level-fill', 'width', $color, $level)) . '</span>'
            . "<span class='pg-level-value'>" . self::esc($text) . '</span>';
        return $chart !== []
            ? "<button type='button' class='pg-level' data-pg-toner-chart='1' aria-label='" . self::esc($text . ' — ' . implode(' ', $tips)) . "'{$attributes}>{$html}</button>"
            : "<span class='pg-level'{$attributes}>{$html}</span>";
    }

    /**
     * Consommables de chaque imprimante, rangés avec chacune de ses lignes (colonne printer_levels) : toners d'abord, noir,
     * cyan, magenta, jaune. Un consommable = [emplacement, couleur, niveau, statut] ; niveau null : toner que l'imprimante
     * montre sans le chiffrer (« OK »), pour ne pas faire croire qu'il manque.
     *
     * @param array $rows lignes de PluginPrintgestionAlert::listAll()
     * @param array $live niveaux de l'inventaire (PluginPrintgestionSnmpadapter::getLevels()), déjà lus par le calcul
     * @return array printers_id => JSON
     */
    public static function collect(array $rows, array $live): array {
        $printers = [];
        foreach ($rows as $row) {
            $property = (string) $row['property'];
            $printers[(int) $row['printers_id']][$property] = [
                $property,
                (string) ($row['toner_color'] ?? 'other'),
                PluginPrintgestionAlertview::levelValueOf($row),
                (string) ($row['status'] ?? PluginPrintgestionAlert::STATUS_OK),
            ];
        }
        $colors = array_flip(array_keys(PluginPrintgestionTonerchart::COLORS));
        $rank   = static fn(array $slot): array => [self::isToner($slot[0]) ? 0 : 1, $colors[$slot[1]] ?? 9, $slot[0]];
        $out    = [];
        foreach ($printers as $printers_id => $slots) {
            foreach (array_keys($live[$printers_id] ?? []) as $property) {
                $property = (string) $property;
                if (!isset($slots[$property]) && self::isToner($property)) {
                    $slots[$property] = [$property, PluginPrintgestionSnmpmapping::detectColor($property), null, PluginPrintgestionAlert::STATUS_OK];
                }
            }
            usort($slots, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
            $out[$printers_id] = (string) json_encode($slots, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        }
        return $out;
    }

    /** Toner ou cartouche d'encre, et non tambour, bac ou kit. */
    private static function isToner(string $property): bool {
        return PluginPrintgestionAlert::isToner($property);
    }

    /**
     * « Tous les toners » : une petite jauge par toner de l'imprimante, celle de la ligne en avant, un point orange sur
     * ceux qui sont en alerte ; tout est écrit dans la bulle (tambours et bacs compris) et dans les exports.
     *
     * @param string $json     colonne printer_levels (collect()), vide tant qu'aucun calcul ne l'a remplie
     * @param string $property emplacement de la ligne
     */
    public static function gauges(string $json, string $property): string {
        $slots  = json_decode($json, true);
        $names  = [
            'black'   => __('Noir', 'printgestion'),
            'cyan'    => __('Cyan', 'printgestion'),
            'magenta' => __('Magenta', 'printgestion'),
            'yellow'  => __('Jaune', 'printgestion'),
        ];
        $status = PluginPrintgestionAlertview::getStatusLabels();
        $gauges = '';
        $texts  = [];
        foreach (is_array($slots) ? $slots : [] as [$slot, $color, $level, $state]) {
            $toner   = self::isToner($slot);
            $name    = $toner ? ($names[$color] ?? null) : null;
            $alert   = $state !== PluginPrintgestionAlert::STATUS_OK;
            $texts[] = ($name ?? PluginPrintgestionManualreading::labelFor($slot)) . ' ' . match (true) {
                $level === null                                             => __('sans %', 'printgestion'),
                $level === PluginPrintgestionAlertview::LEVEL_EMPTY_STATE   => __('vide', 'printgestion'),
                $level < 0                                                  => __('presque vide', 'printgestion'),
                default                                                     => $level . ' %',
            } . ($alert ? ' (' . mb_strtolower($status[$state] ?? $state) . ')' : '');
            if (!$toner) {
                continue;
            }
            $tube = match (true) {
                $level === null => "<span class='pg-gauge-tube pg-gauge-unknown'>?</span>",
                $level < 0      => "<span class='pg-gauge-tube pg-level-none'></span>",
                default         => "<span class='pg-gauge-tube'>" . self::fill('pg-gauge-fill', 'height', $color, $level) . '</span>',
            };
            $gauges .= "<span class='pg-gauge" . ($slot === $property ? ' pg-gauge-on' : '') . "'>" . $tube
                . "<span class='pg-gauge-letter'>" . self::esc($name !== null ? mb_substr($name, 0, 1) : '•') . '</span>'
                . ($alert ? "<span class='pg-gauge-dot'></span>" : '') . '</span>';
        }
        $text = implode(' · ', $texts);
        if (!self::onScreen()) {
            return self::esc($text !== '' ? $text : '—');
        }
        return $gauges === ''
            ? "<span class='text-muted'" . ($text !== '' ? self::tip($text) : '') . '>—</span>'
            : "<span class='pg-gauges' role='img'" . self::tip($text) . ">{$gauges}</span>";
    }
}
