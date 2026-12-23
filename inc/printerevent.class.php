<?php
/**
 * PluginPrintgestionPrinterevent — ce que les imprimantes signalent, en liste native (1.0.6) : la partie « Imprimantes »
 * de l'onglet Alertes, une ligne par situation (table des erreurs relevées, PluginPrintgestionPrinterstatus).
 *
 * L'état d'une ligne n'est pas rangé en base, il se déduit de ses dates et du masquage de son imprimante
 * (PluginPrintgestionPrioritymute) :
 *   - à traiter : signalée, mise en alerte, imprimante non masquée ;
 *   - en cours  : signalée, sans alerte (information, blocage encore court) ;
 *   - masquée   : comme « à traiter », mais « Ne plus alerter » est en cours sur l'imprimante ;
 *   - terminée  : l'imprimante ne la signale plus ;
 *   - solutionnée : marquée par un technicien, que l'imprimante la signale encore ou non.
 * La règle est écrite deux fois, en PHP (stateOf()) et pour la base (stateCondition(), stateSql()) : le test
 * test_printerevent.php les compare sur tous les cas.
 *
 * Rien ne se crée, ne se modifie ni ne se supprime ici : « Solutionné », « Remettre en cours », « Ne plus alerter » et
 * « Réactiver » passent par les mêmes méthodes que l'onglet « Erreurs et alertes » de l'imprimante.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinterevent extends CommonDBTM implements \Glpi\Search\DefaultSearchRequestInterface {

    static string $rightname = 'plugin_printgestion_dashboard';

    const STATE_TODO    = 'todo';
    const STATE_RUNNING = 'running';
    const STATE_MUTED   = 'muted';
    const STATE_DONE    = 'done';
    const STATE_SOLVED  = 'solved';

    /** Colonnes que le code désigne par leur numéro (filtres, tri, crochet addWhere). */
    const OPTION_BEGIN  = 5;
    const OPTION_STATE  = 7;
    const OPTION_END    = 8;
    const OPTION_SOLVED = 14;

    /** Bouton « Historique » : un mois. Le champ date de GLPI ne connaît pas « 30 jours » (7 jours, puis semaines et mois). */
    const HISTORY_PERIOD = '-1MONTH';

    static function getIcon() {
        return 'ti ti-alert-octagon';
    }

    static function getTypeName($nb = 0) {
        return _n('Alerte d\'imprimante', 'Alertes d\'imprimantes', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return PluginPrintgestionPrinterstatus::EVENTS;
        }
        return parent::getTable($classname);
    }

    /** Droit et modules de l'écran au complet : la recherche native (ajax/search.php) ne contrôle que cette méthode. */
    public static function canView(): bool {
        return PluginPrintgestionConfig::isFeatureEnabled('toner')
            && PluginPrintgestionConfig::isFeatureEnabled('deploiement')
            && PluginPrintgestionUserpref::isEnabledByAdmin('alerts')
            && Session::haveRight('plugin_printgestion_dashboard', READ);
    }

    /** Lignes écrites par les relevés des sondes : ni création, ni modification, ni suppression à la main. */
    public static function canCreate(): bool {
        return false;
    }

    public static function canUpdate(): bool {
        return false;
    }

    public static function canDelete(): bool {
        return false;
    }

    public static function canPurge(): bool {
        return false;
    }

    public function getForbiddenStandardMassiveAction() {
        return array_merge(parent::getForbiddenStandardMassiveAction(), ['MassiveAction:*', 'Lock:*']);
    }

    static function getSearchURL($full = true) {
        return ($full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR) . '/front/alerts.php';
    }

    /** À l'ouverture et après « réinitialiser » : ce qui est à traiter, du plus récent au plus ancien. */
    public static function getDefaultSearchRequest(): array {
        return [
            'criteria' => self::getFilterCriteria(self::STATE_TODO),
            'sort'     => self::OPTION_BEGIN,
            'order'    => 'DESC',
        ];
    }

    // ── État d'une ligne ──────────────────────────────────────────────────────

    /** États : libellé et classe de pastille. */
    public static function getStates(): array {
        return [
            self::STATE_TODO    => [__('À traiter', 'printgestion'), 'bg-orange text-orange-fg'],
            self::STATE_RUNNING => [__('En cours', 'printgestion'), 'bg-blue text-blue-fg'],
            self::STATE_MUTED   => [__('Masquée', 'printgestion'), 'bg-secondary text-secondary-fg'],
            self::STATE_DONE    => [__('Terminée', 'printgestion'), 'bg-secondary-lt'],
            self::STATE_SOLVED  => [__('Solutionnée', 'printgestion'), 'bg-green text-green-fg'],
        ];
    }

    /** État d'une ligne de la table ; $muted : « Ne plus alerter » en cours sur son imprimante. */
    public static function stateOf(array $row, bool $muted): string {
        if (!empty($row['date_solved'])) {
            return self::STATE_SOLVED;
        }
        if (!empty($row['date_end'])) {
            return self::STATE_DONE;
        }
        if (empty($row['date_alert'])) {
            return self::STATE_RUNNING;
        }
        return $muted ? self::STATE_MUTED : self::STATE_TODO;
    }

    /**
     * La même règle en condition SQL, colonnes toujours préfixées : sans préfixe, ou avec un alias de plus, GLPI 12 ne
     * pagine plus en SQL.
     *
     * @param int[]  $muted  imprimantes masquées
     * @param string $table  nom protégé de la table
     * @param bool   $solved colonnes « Solutionné » posées (Schema::ensureLate())
     */
    public static function stateCondition(string $state, array $muted, string $table, bool $solved = true): string {
        $open     = "$table.`date_end` IS NULL" . ($solved ? " AND $table.`date_solved` IS NULL" : '');
        $alert    = "$open AND $table.`date_alert` IS NOT NULL";
        $printers = implode(', ', array_map('intval', $muted));
        return match ($state) {
            // Aucune imprimante masquée : pas de « NOT IN () », que la base refuse.
            self::STATE_TODO    => $alert . ($printers !== '' ? " AND $table.`printers_id` NOT IN ($printers)" : ''),
            self::STATE_MUTED   => $printers !== '' ? "$alert AND $table.`printers_id` IN ($printers)" : '1 = 0',
            self::STATE_RUNNING => "$open AND $table.`date_alert` IS NULL",
            self::STATE_DONE    => "$table.`date_end` IS NOT NULL" . ($solved ? " AND $table.`date_solved` IS NULL" : ''),
            self::STATE_SOLVED  => $solved ? "$table.`date_solved` IS NOT NULL" : '1 = 0',
            default             => '1 = 0',
        };
    }

    /** La même règle en valeur, pour trier la colonne « État ». */
    public static function stateSql(array $muted, string $table, bool $solved = true): string {
        $printers = implode(', ', array_map('intval', $muted));
        return 'CASE'
            . ($solved ? " WHEN $table.`date_solved` IS NOT NULL THEN '" . self::STATE_SOLVED . "'" : '')
            . " WHEN $table.`date_end` IS NOT NULL THEN '" . self::STATE_DONE . "'"
            . " WHEN $table.`date_alert` IS NULL THEN '" . self::STATE_RUNNING . "'"
            . ($printers !== '' ? " WHEN $table.`printers_id` IN ($printers) THEN '" . self::STATE_MUTED . "'" : '')
            . " ELSE '" . self::STATE_TODO . "' END";
    }

    /**
     * Filtre de la colonne « État » (hook addWhere). Jamais vide : le moteur de GLPI comparerait le code de l'état à une
     * date. Une recherche de texte (« Éléments visualisés contient … ») ignore cette colonne : elle ne connaît que des
     * codes que personne ne voit. $not dit alors déjà le sens : GLPI l'inverse pour « ne contient pas » avant l'appel.
     */
    public static function stateWhereSql(string $state, string $searchtype, bool $not): string {
        if (!in_array($searchtype, ['equals', 'notequals'], true)) {
            return $not ? '1 = 1' : '1 = 0';
        }
        $condition = self::stateCondition($state, self::getMutedPrinters(), '`' . self::getTable() . '`', PluginPrintgestionSchema::ensureLate());
        return (($searchtype === 'equals') !== $not ? '(' : 'NOT (') . $condition . ')';
    }

    /** Imprimantes dont les alertes sont masquées en ce moment. */
    public static function getMutedPrinters(): array {
        $out = [];
        foreach (PluginPrintgestionPrioritymute::getActive() as $mute) {
            if ((string) $mute['kind'] === 'printer_error') {
                $out[] = (int) $mute['expeditions_id'];
            }
        }
        return $out;
    }

    /**
     * Ce qui a un effet sur une ligne : le menu du clic droit n'en montre pas plus, l'action massive refuse le reste.
     *
     * @return array{solve: bool, reopen: bool, mute: bool, unmute: bool}
     */
    public static function getAllowedActions(array $row, bool $muted): array {
        $state = self::stateOf($row, $muted);
        $late  = PluginPrintgestionSchema::ensureLate();
        return [
            'solve'  => $late && in_array($state, [self::STATE_TODO, self::STATE_RUNNING, self::STATE_MUTED], true)
                && (string) $row['category'] !== PluginPrintgestionPrinterstatus::CAT_INFO,
            'reopen' => $late && $state === self::STATE_SOLVED && empty($row['date_end']),
            'mute'   => $state === self::STATE_TODO,
            'unmute' => $state === self::STATE_MUTED,
        ];
    }

    // ── Nombres et boutons-filtres ────────────────────────────────────────────

    /** Lignes en alerte par imprimante (masquées comprises), une fois par requête. */
    private static ?array $alerts = null;

    /** Lignes ouvertes visibles par l'utilisateur, comme la liste : ses entités, hors corbeille. */
    private static function openCriteria(): array {
        $table = self::getTable();
        return [
            'FROM'       => $table,
            'INNER JOIN' => ['glpi_printers' => ['ON' => [$table => 'printers_id', 'glpi_printers' => 'id']]],
            'WHERE'      => array_merge(
                [$table . '.date_end' => null, 'glpi_printers.is_deleted' => 0],
                PluginPrintgestionPrinterstatus::notSolved($table . '.'),
                getEntitiesRestrictCriteria($table, '', '', true)
            ),
        ];
    }

    private static function getAlertsByPrinter(): array {
        global $DB;

        if (self::$alerts === null) {
            self::$alerts = [];
            $table        = self::getTable();
            if ($DB->tableExists($table)) {
                $criteria = self::openCriteria();
                $criteria['WHERE']['NOT'] = [$table . '.date_alert' => null];
                foreach ($DB->request($criteria + [
                    'SELECT'  => [$table . '.printers_id', 'COUNT' => $table . '.id AS nb'],
                    'GROUPBY' => [$table . '.printers_id'],
                ]) as $row) {
                    self::$alerts[(int) $row['printers_id']] = (int) $row['nb'];
                }
            }
        }
        return self::$alerts;
    }

    /** Imprimantes à traiter : pastille de l'onglet et menu de gauche. Une imprimante compte une fois, quoi qu'elle signale. */
    public static function countTodoPrinters(): int {
        if (!self::canView()) {
            return 0;
        }
        try {
            return count(array_diff_key(self::getAlertsByPrinter(), array_flip(self::getMutedPrinters())));
        } catch (Throwable $e) {
            // La pastille est sur tous les écrans du module : une lecture ratée ne doit pas les empêcher de s'afficher.
            PluginPrintgestionLogger::error('printerstatus', 'Imprimantes à traiter non comptées pour l\'onglet Alertes.', $e);
            return 0;
        }
    }

    /** Lignes de chaque bouton-filtre, comme la liste qu'il ouvre. */
    public static function getFilterCounts(): array {
        global $DB;

        $muted  = array_flip(self::getMutedPrinters());
        $alerts = self::getAlertsByPrinter();
        $table  = self::getTable();
        $open   = 0;
        if ($DB->tableExists($table)) {
            $criteria = self::openCriteria();
            $criteria['WHERE'][$table . '.date_alert'] = null;
            $open = (int) ($DB->request($criteria + ['SELECT' => ['COUNT' => $table . '.id AS nb']])->current()['nb'] ?? 0);
        }
        return [
            self::STATE_TODO    => array_sum(array_diff_key($alerts, $muted)),
            self::STATE_RUNNING => $open,
            self::STATE_MUTED   => array_sum(array_intersect_key($alerts, $muted)),
        ];
    }

    /** Critères natifs d'un bouton-filtre : un état, ou « history » (terminées et solutionnées depuis un mois). */
    public static function getFilterCriteria(string $filter): array {
        $state = static fn(string $value): array => ['link' => 'AND', 'field' => self::OPTION_STATE, 'searchtype' => 'equals', 'value' => $value];
        $since = static fn(int $option): array => ['link' => 'AND', 'field' => $option, 'searchtype' => 'morethan', 'value' => self::HISTORY_PERIOD];
        if ($filter !== 'history') {
            return [$state($filter)];
        }
        $either = [['link' => 'AND', 'criteria' => [$state(self::STATE_DONE), $since(self::OPTION_END)]]];
        if (PluginPrintgestionSchema::ensureLate()) {
            $either[] = ['link' => 'OR', 'criteria' => [$state(self::STATE_SOLVED), $since(self::OPTION_SOLVED)]];
        }
        // Le « OU » reste dans un groupe : au premier niveau, GLPI 12.0.0 ne met pas de parenthèses et il annulerait la
        // restriction aux entités de l'utilisateur et à la corbeille.
        return [['link' => 'AND', 'criteria' => $either]];
    }

    public static function getFilterURL(string $filter): string {
        return self::getSearchURL() . '?' . http_build_query(['criteria' => self::getFilterCriteria($filter), 'reset' => 'reset']);
    }

    /**
     * Critères ramenés à ce qui compte : textes ; pour le premier d'un groupe, GLPI ne lit dans le lien que le « NON »
     * (vide, « ET » et « OU » n'y changent rien).
     */
    private static function normalizeCriteria(array $criteria): array {
        $out = [];
        foreach (array_values($criteria) as $i => $criterion) {
            $link  = is_scalar($criterion['link'] ?? null) ? (string) $criterion['link'] : 'AND';
            $clean = $i > 0 ? ['link' => $link] : ['not' => str_contains($link, 'NOT')];
            if (is_array($criterion['criteria'] ?? null)) {
                $clean['criteria'] = self::normalizeCriteria($criterion['criteria']);
            } else {
                foreach (['field', 'searchtype', 'value'] as $key) {
                    $clean[$key] = is_scalar($criterion[$key] ?? null) ? (string) $criterion[$key] : '';
                }
            }
            $out[] = $clean;
        }
        return $out;
    }

    /** Bouton-filtre qui correspond à la recherche affichée ; vide pour une recherche personnelle. */
    public static function getActiveFilter(array $criteria): string {
        $criteria = self::normalizeCriteria($criteria);
        foreach ([self::STATE_TODO, self::STATE_RUNNING, 'history', self::STATE_MUTED] as $filter) {
            if ($criteria === self::normalizeCriteria(self::getFilterCriteria($filter))) {
                return $filter;
            }
        }
        return '';
    }

    private static function showFilters(array $criteria): void {
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $counts  = self::getFilterCounts();
        $active  = self::getActiveFilter($criteria);
        $buttons = [
            self::STATE_TODO    => [__('À traiter (%d)', 'printgestion'), 'ti ti-alert-triangle', __('Intervention, entretien, ou imprimante bloquée depuis trop longtemps : quelqu\'un doit s\'en occuper.', 'printgestion')],
            self::STATE_RUNNING => [__('En cours (%d)', 'printgestion'), 'ti ti-activity', __('Signalé par l\'imprimante en ce moment, sans rien demander : papier, information, blocage encore court.', 'printgestion')],
            'history'           => [__('Historique', 'printgestion'), 'ti ti-history', __('Terminées ou solutionnées depuis un mois. Plus loin : changer la date dans la recherche.', 'printgestion')],
            self::STATE_MUTED   => [__('Masquées (%d)', 'printgestion'), 'ti ti-bell-off', __('Imprimantes en « Ne plus alerter » : clic droit, « Réactiver », pour les retrouver dans « À traiter ».', 'printgestion')],
        ];
        echo "<div class='d-flex flex-wrap gap-2 mb-2' id='pg-event-filters'>";
        foreach ($buttons as $filter => [$label, $icon, $tooltip]) {
            if ($filter === self::STATE_MUTED && $counts[$filter] === 0 && $active !== $filter) {
                continue;
            }
            echo "<a class='btn btn-sm " . ($active === $filter ? 'btn-primary' : 'btn-outline-secondary') . "' href='" . $esc(self::getFilterURL($filter)) . "'"
                . ($active === $filter ? " aria-current='true'" : '') . " data-bs-toggle='tooltip' title='" . $esc($tooltip) . "'>"
                . "<i class='" . $esc($icon) . " me-1'></i>" . $esc(sprintf($label, $counts[$filter] ?? 0)) . "</a>";
        }
        echo "</div>";
        // Recherche changée dans la page (GLPI recharge le tableau seul) : le bouton allumé suit l'adresse.
        echo <<<'JS'
<script>
(function () {
  var box = document.getElementById('pg-event-filters');
  if (!box || !window.jQuery) { return; }
  function canon(query) {
    var out = [];
    new URLSearchParams(query).forEach(function (value, key) {
      if (!/^criteria\[.*\[(link|field|searchtype|value)\]$/.test(key)) { return; }
      // Premier critère d'un groupe : seul le « NON » compte, comme dans normalizeCriteria().
      if (/\[0\]\[link\]$/.test(key)) { if (value.indexOf('NOT') < 0) { return; } value = 'NOT'; }
      out.push(key + '=' + value);
    });
    return out.sort().join('&');
  }
  window.jQuery(document).on('search_refresh', function () {
    var now = canon(window.location.search);
    if (now === '') { return; }
    box.querySelectorAll('a').forEach(function (a) {
      var on = canon(a.search) === now;
      a.classList.toggle('btn-primary', on);
      a.classList.toggle('btn-outline-secondary', !on);
      if (on) { a.setAttribute('aria-current', 'true'); } else { a.removeAttribute('aria-current'); }
    });
  });
})();
</script>
JS;
    }

    // ── Liste ─────────────────────────────────────────────────────────────────

    /**
     * Paramètres de recherche de la page. Écran ouvert sans rien demander : la vue par défaut, pas la dernière recherche
     * gardée en session (GLPI le ferait), sinon le menu annonce des imprimantes à traiter et la liste montre l'historique.
     */
    public static function openingParams(array $get): array {
        $asked = array_intersect_key($get, array_flip(['criteria', 'metacriteria', 'sort', 'order', 'start', 'savedsearches_id', 'as_map', 'browse', 'glpilist_limit']));
        $get   = array_diff_key($get, ['onglet' => 1, 'kind' => 1]); // le menu de gauche, pas la recherche
        return $asked === [] ? ['reset' => 'reset'] + $get : $get;
    }

    public static function showList(): void {
        // Colonnes par défaut posées au premier affichage : fichiers copiés sans « Mettre à jour ».
        if (countElementsInTable(DisplayPreference::getTable(), ['itemtype' => self::class, 'users_id' => 0]) === 0) {
            PluginPrintgestionSchema::installDisplayPreferences();
        }
        $params           = Search::manageParams(self::class, self::openingParams($_GET));
        $params['target'] = self::getSearchURL();
        self::showFilters((array) ($params['criteria'] ?? []));
        echo "<div class='search_page row'><div class='col search-container' data-glpi-search-container>";
        Search::showList(self::class, $params);
        echo '</div></div>';
        PluginPrintgestionContextmenu::render(self::class);
    }

    public function rawSearchOptions() {
        $table   = self::getTable();
        $solved  = PluginPrintgestionSchema::ensureLate();
        $printer = ['beforejoin' => ['table' => 'glpi_printers']];

        // Aucune option sur la colonne « id » : GLPI 12 en ferait la première colonne, à la place de l'imprimante.
        $tab   = [];
        $tab[] = ['id' => 'common', 'name' => self::getTypeName(2)];
        $tab[] = ['id' => '1', 'table' => 'glpi_printers', 'field' => 'name',
                  'name' => _n('Imprimante', 'Imprimantes', 1, 'printgestion'), 'datatype' => 'itemlink', 'massiveaction' => false];
        $tab[] = ['id' => '80', 'table' => 'glpi_entities', 'field' => 'completename',
                  'name' => __('Client', 'printgestion'), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '2', 'table' => 'glpi_printermodels', 'field' => 'name',
                  'name' => __('Modèle', 'printgestion'), 'datatype' => 'dropdown', 'joinparams' => $printer, 'massiveaction' => false];
        $tab[] = ['id' => '3', 'table' => $table, 'field' => 'category',
                  'name' => __('Nature', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];
        $tab[] = ['id' => '4', 'table' => $table, 'field' => 'label', 'additionalfields' => ['printers_id', 'description'],
                  'name' => __('Situation', 'printgestion'), 'datatype' => 'specific', 'massiveaction' => false];
        $tab[] = ['id' => (string) self::OPTION_BEGIN, 'table' => $table, 'field' => 'date_begin',
                  'name' => __('Début', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        // Durée et État : calculés à l'affichage d'après les dates de la ligne (getSpecificValueToDisplay()). GLPI range la
        // valeur calculée dans le champ de l'option : « open_lock » pour l'État, que l'affichage ne lit pas.
        $dates = array_merge(['date_begin', 'date_end', 'date_alert'], $solved ? ['date_solved', 'users_id_solved'] : []);
        $tab[] = ['id' => '6', 'table' => $table, 'field' => 'date_begin', 'additionalfields' => $dates,
                  'name' => __('Durée', 'printgestion'), 'datatype' => 'specific', 'nosearch' => true, 'nosort' => true, 'massiveaction' => false];
        $tab[] = ['id' => (string) self::OPTION_STATE, 'table' => $table, 'field' => 'open_lock', 'additionalfields' => array_merge($dates, ['printers_id']),
                  'computation' => self::stateSql(self::getMutedPrinters(), 'TABLE', $solved), 'nometa' => true,
                  'name' => __('État', 'printgestion'), 'datatype' => 'specific', 'searchtype' => ['equals', 'notequals'], 'massiveaction' => false];

        // Au choix de chacun (« Sélectionner les colonnes à afficher »).
        $tab[] = ['id' => (string) self::OPTION_END, 'table' => $table, 'field' => 'date_end',
                  'name' => __('Fin', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '9', 'table' => $table, 'field' => 'code',
                  'name' => __('Code', 'printgestion'), 'datatype' => 'specific', 'massiveaction' => false];
        $tab[] = ['id' => '10', 'table' => $table, 'field' => 'location',
                  'name' => __('Code constructeur', 'printgestion'), 'datatype' => 'specific', 'massiveaction' => false];
        $tab[] = ['id' => '11', 'table' => $table, 'field' => 'console',
                  'name' => __('Écran', 'printgestion'), 'datatype' => 'string', 'massiveaction' => false];
        $tab[] = ['id' => '12', 'table' => $table, 'field' => 'description',
                  'name' => __('Texte de l\'imprimante', 'printgestion'), 'datatype' => 'string', 'massiveaction' => false];
        $tab[] = ['id' => '13', 'table' => $table, 'field' => 'date_alert',
                  'name' => __('Mise en alerte', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        if ($solved) {
            $tab[] = ['id' => (string) self::OPTION_SOLVED, 'table' => $table, 'field' => 'date_solved',
                      'name' => __('Solutionnée le', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
            $tab[] = ['id' => '15', 'table' => 'glpi_users', 'field' => 'name', 'linkfield' => 'users_id_solved',
                      'name' => __('Solutionnée par', 'printgestion'), 'datatype' => 'dropdown', 'massiveaction' => false];
        }
        $tab[] = ['id' => '16', 'table' => $table, 'field' => 'date_seen',
                  'name' => __('Dernière confirmation', 'printgestion'), 'datatype' => 'datetime', 'massiveaction' => false];
        $tab[] = ['id' => '17', 'table' => 'glpi_agents', 'field' => 'name',
                  'name' => __('Sonde', 'printgestion'), 'datatype' => 'dropdown', 'massiveaction' => false];
        $tab[] = ['id' => '18', 'table' => 'glpi_locations', 'field' => 'completename',
                  'name' => __('Lieu', 'printgestion'), 'datatype' => 'dropdown', 'joinparams' => $printer, 'massiveaction' => false];
        $tab[] = ['id' => '19', 'table' => 'glpi_printers', 'field' => 'serial',
                  'name' => __('N° de série', 'printgestion'), 'datatype' => 'string', 'massiveaction' => false];
        return $tab;
    }

    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $value = (string) ($values[$field] ?? '');
        $esc   = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

        switch ($field) {
            case 'category':
                $categories = PluginPrintgestionPrinterstatus::getCategories();
                [$label, $icon, $color] = $categories[$value] ?? $categories[PluginPrintgestionPrinterstatus::CAT_INFO];
                return "<span class='text-nowrap'><i class='" . $esc($icon) . " text-" . $esc($color) . " me-1'></i>" . $esc($label) . "</span>";

            case 'label':
                // Ce que dit le plugin, puis le texte de l'imprimante ; le lien ouvre son onglet « Erreurs et alertes ».
                $printers_id = (int) ($values['printers_id'] ?? 0);
                $text        = trim((string) ($values['description'] ?? ''));
                return ($printers_id > 0 ? "<a href='" . $esc(self::getPrinterEventsURL($printers_id)) . "'>" . $esc($value) . "</a>" : $esc($value))
                    . ($text !== '' && $text !== $value ? "<div class='text-muted small'>" . $esc($text) . "</div>" : '');

            case 'date_begin':
                return "<span class='text-nowrap'>" . $esc(self::durationText($values)) . "</span>";

            case 'open_lock':
                return self::renderState($values, (int) ($options['raw_data']['id'] ?? 0));

            case 'code':
            case 'location':
                return (int) $value > 0 ? $esc((int) $value) : "<span class='text-muted'>—</span>";
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        $options['display'] = false;
        $options['value']   = $values[$field] ?? '';
        switch ($field) {
            case 'category':
                return Dropdown::showFromArray($name, array_map(static fn(array $c): string => $c[0], PluginPrintgestionPrinterstatus::getCategories()), $options);
            case 'open_lock':
                return Dropdown::showFromArray($name, array_map(static fn(array $s): string => $s[0], self::getStates()), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** Onglet « Erreurs et alertes » de la fiche de l'imprimante. */
    public static function getPrinterEventsURL(int $printers_id): string {
        return Printer::getFormURLWithID($printers_id) . '&forcetab=' . urlencode('PluginPrintgestionPrinterstatus$1');
    }

    /** Du début à la fin ; ligne encore signalée : jusqu'à « Solutionné », sinon jusqu'à maintenant. */
    private static function durationText(array $row): string {
        $begin = (int) strtotime((string) ($row['date_begin'] ?? ''));
        if ($begin <= 0) {
            return '—';
        }
        $end = (string) (($row['date_end'] ?? '') ?: ($row['date_solved'] ?? ''));
        return PluginPrintgestionPrinterstatus::formatDuration(max(60, ($end !== '' ? (int) strtotime($end) : time()) - $begin));
    }

    /** Pastille d'état, ce qu'il faut savoir en bulle, bouton « ⋯ » et marqueur du menu du clic droit. */
    private static function renderState(array $row, int $id): string {
        $esc         = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $printers_id = (int) ($row['printers_id'] ?? 0);
        $mute        = PluginPrintgestionPrioritymute::getActive()['printer_error|' . $printers_id] ?? null;
        $state       = self::stateOf($row, $mute !== null);
        [$label, $class] = self::getStates()[$state];
        $detail = match ($state) {
            self::STATE_MUTED  => sprintf(__('Masquée %s', 'printgestion'), self::cachedText('mute' . $printers_id, static fn(): string => PluginPrintgestionPrioritymute::describe($mute))),
            self::STATE_SOLVED => self::solvedText($row),
            default            => '',
        };
        $out = "<span class='d-inline-flex align-items-center gap-1 text-nowrap'><span class='badge {$class}'>" . $esc($label) . "</span>" . PluginPrintgestionUi::hint($detail);
        if (empty($row['date_end']) && self::isSilent($printers_id)) {
            $silent = $esc(__('Ne répond pas au dernier relevé', 'printgestion'));
            $out   .= "<i class='ti ti-plug-off text-warning' style='cursor:help' data-bs-toggle='tooltip' title='{$silent}' aria-label='{$silent}'></i>";
        }
        if (self::hasMenu()) {
            $actions = $esc(__('Actions', 'printgestion'));
            $out    .= "<button type='button' class='btn btn-sm btn-ghost-secondary btn-icon' data-pg-ctx-open='1' title='{$actions}' aria-label='{$actions}'><i class='ti ti-dots'></i></button>";
        }
        return $out . PluginPrintgestionContextmenu::rowMarker(self::class, $id) . "</span>";
    }

    /** « 23/12/2026 10:00, par Technicien », et si l'imprimante la signale encore. */
    private static function solvedText(array $row): string {
        $users_id = (int) ($row['users_id_solved'] ?? 0);
        $date     = Html::convDateTime((string) $row['date_solved']);
        $text     = $users_id > 0
            ? sprintf(__('%1$s, par %2$s', 'printgestion'), $date, self::cachedText('user' . $users_id, static fn(): string => (string) getUserName($users_id)))
            : $date;
        return empty($row['date_end']) ? sprintf(__('%s. L\'imprimante le signale encore.', 'printgestion'), $text) : $text;
    }

    /** Textes lus une fois par page (nom d'un technicien, masquage d'une imprimante). */
    private static array $texts = [];

    private static function cachedText(string $key, callable $read): string {
        return self::$texts[$key] ??= $read();
    }

    /** Imprimantes sans réponse au dernier relevé, lues une fois par page : printers_id => true. */
    private static ?array $silent = null;

    private static function isSilent(int $printers_id): bool {
        global $DB;

        if (self::$silent === null) {
            self::$silent = [];
            if ($DB->tableExists(PluginPrintgestionPrinterstatus::STATES)) {
                foreach ($DB->request(['SELECT' => ['printers_id'], 'FROM' => PluginPrintgestionPrinterstatus::STATES, 'WHERE' => ['answered' => 0]]) as $row) {
                    self::$silent[(int) $row['printers_id']] = true;
                }
            }
        }
        return isset(self::$silent[$printers_id]);
    }

    /** Une entrée au moins dans le menu du clic droit : sinon le bouton « ⋯ » n'ouvrirait rien. */
    private static ?bool $has_menu = null;

    private static function hasMenu(): bool {
        return self::$has_menu ??= !empty(PluginPrintgestionContextmenu::getItems(self::class));
    }

    // ── Actions massives ──────────────────────────────────────────────────────

    const ACTIONS = ['pg_solve' => 'solve', 'pg_reopen' => 'reopen', 'pg_mute' => 'mute', 'pg_unmute' => 'unmute'];

    function getSpecificMassiveActions($checkitem = null) {
        $actions = parent::getSpecificMassiveActions($checkitem);
        if (Session::haveRight('plugin_printgestion_dashboard', UPDATE)) {
            $self = __CLASS__ . MassiveAction::CLASS_ACTION_SEPARATOR;
            if (PluginPrintgestionSchema::ensureLate()) {
                $actions[$self . 'pg_solve']  = "<i class='ti ti-check me-1'></i>" . __('Solutionné', 'printgestion');
                $actions[$self . 'pg_reopen'] = "<i class='ti ti-arrow-back-up me-1'></i>" . __('Remettre en cours', 'printgestion');
            }
            $actions[$self . 'pg_mute']   = "<i class='ti ti-bell-off me-1'></i>" . __('Ne plus alerter pour cette imprimante…', 'printgestion');
            $actions[$self . 'pg_unmute'] = "<i class='ti ti-bell me-1'></i>" . __('Réactiver', 'printgestion');
        }
        return $actions;
    }

    static function showMassiveActionsSubForm(MassiveAction $ma) {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $note   = static fn(string $text): string => "<p class='text-muted small text-start'>" . $esc($text) . "</p>";
        $submit = static fn(string $label): string => Html::submit($label, ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
        switch ($ma->getAction()) {
            case 'pg_solve':
                echo $note(__('Plus affichées ni alertées, jusqu\'à ce que l\'imprimante cesse de les signaler puis les signale à nouveau.', 'printgestion')) . $submit(__('Solutionné', 'printgestion'));
                return true;

            case 'pg_reopen':
                echo $note(__('Seulement les lignes solutionnées que l\'imprimante signale encore.', 'printgestion')) . $submit(__('Remettre en cours', 'printgestion'));
                return true;

            case 'pg_mute':
                echo $note(__('Toutes les alertes des imprimantes choisies sont masquées ; elles restent dans « Masquées ».', 'printgestion'))
                    . "<select name='pg_days' class='form-select w-auto d-inline-block me-2'>";
                foreach ([3, 7, 15, 30] as $days) {
                    echo "<option value='{$days}'" . ($days === 7 ? ' selected' : '') . ">" . $esc(sprintf(__('Pendant %d jours', 'printgestion'), $days)) . "</option>";
                }
                echo "<option value='custom'>" . $esc(__('Autre durée (en jours)', 'printgestion')) . "</option><option value='0'>" . $esc(__('Définitivement', 'printgestion')) . "</option></select>"
                    . "<input type='number' name='pg_days_custom' value='60' min='1' max='" . PluginPrintgestionPrioritymute::MAX_DAYS . "' class='form-control d-inline-block me-2' style='width: 90px'"
                    . " aria-label='" . $esc(__('Autre durée (en jours)', 'printgestion')) . "'> " . $submit(__('Ne plus alerter', 'printgestion'));
                return true;

            case 'pg_unmute':
                echo $submit(__('Réactiver', 'printgestion'));
                return true;
        }
        return parent::showMassiveActionsSubForm($ma);
    }

    /** Durée choisie dans la fenêtre : jours (0 = définitivement), null si elle n'est pas valable. */
    public static function readDays(array $input): ?int {
        $choice = (string) ($input['pg_days'] ?? '');
        $custom = $choice === 'custom';
        $value  = $custom ? (string) ($input['pg_days_custom'] ?? '') : $choice;
        if (!ctype_digit($value) || (int) $value > PluginPrintgestionPrioritymute::MAX_DAYS || ($custom && (int) $value === 0)) {
            return null;
        }
        return (int) $value;
    }

    /** Lignes demandées, id => ligne : visibles par l'utilisateur, imprimante hors corbeille (comme la liste). */
    public static function readRows(array $ids): array {
        global $DB;

        $ids   = array_values(array_unique(array_filter(array_map('intval', $ids), static fn(int $id): bool => $id > 0)));
        $table = self::getTable();
        $out   = [];
        // Par paquets : une action massive peut porter sur des milliers de lignes.
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ($DB->request([
                'SELECT'     => [$table . '.*', 'glpi_printers.entities_id AS printer_entity', 'glpi_printers.is_recursive AS printer_recursive'],
                'FROM'       => $table,
                'INNER JOIN' => ['glpi_printers' => ['ON' => [$table => 'printers_id', 'glpi_printers' => 'id']]],
                'WHERE'      => array_merge([$table . '.id' => $chunk, 'glpi_printers.is_deleted' => 0], getEntitiesRestrictCriteria($table, '', '', true)),
            ]) as $row) {
                $out[(int) $row['id']] = $row;
            }
        }
        return $out;
    }

    /** Droit, périmètre de l'imprimante et effet possible revérifiés ligne par ligne. */
    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {
        $verb = self::ACTIONS[$ma->getAction()] ?? '';
        if ($verb === '') {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }
        $say  = static fn(string $text) => $ma->addMessage(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'));
        $days = $verb === 'mute' ? self::readDays($ma->getInput()) : 0;
        if ($days === null) {
            foreach ($ids as $id) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
            }
            $say(__('Nombre de jours invalide : de 1 à 3650.', 'printgestion'));
            return;
        }
        $rows    = self::canView() && Session::haveRight('plugin_printgestion_dashboard', UPDATE) ? self::readRows($ids) : [];
        // Masquages d'avant l'action : deux lignes de la même imprimante suivent le même sort.
        $muted   = array_flip(self::getMutedPrinters());
        $access  = [];
        $written = [];
        $refused = false;
        foreach ($ids as $id) {
            $row = $rows[(int) $id] ?? null;
            $pid = (int) ($row['printers_id'] ?? 0);
            if ($row === null || !($access[$pid] ??= PluginPrintgestionSecurity::canAccessPrinter($pid))) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            if (!self::getAllowedActions($row, isset($muted[$pid]))[$verb]) {
                $refused = true;
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
                continue;
            }
            $ok = match ($verb) {
                'solve'  => PluginPrintgestionPrinterstatus::solve($pid, [(int) $id]) > 0,
                'reopen' => PluginPrintgestionPrinterstatus::reopen($pid, (int) $id),
                'mute'   => $written[$pid] ??= PluginPrintgestionPrioritymute::mute('printer_error', $pid, $days),
                'unmute' => $written[$pid] ??= PluginPrintgestionPrioritymute::unmute('printer_error', $pid),
            };
            $ma->itemDone($item->getType(), $id, $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
        }
        if ($refused) {
            $say(match ($verb) {
                'solve'  => __('« Solutionné » : seulement une ligne encore signalée, et jamais une simple information.', 'printgestion'),
                'reopen' => __('« Remettre en cours » : seulement une ligne solutionnée que l\'imprimante signale encore.', 'printgestion'),
                'mute'   => __('« Ne plus alerter » : seulement une ligne « À traiter ».', 'printgestion'),
                'unmute' => __('« Réactiver » : seulement une ligne « Masquée ».', 'printgestion'),
            });
        }
    }
}
