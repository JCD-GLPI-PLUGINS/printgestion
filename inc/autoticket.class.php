<?php
/**
 * PluginPrintgestionAutoticket — tickets GLPI créés tout seuls pour ce qui demande quelqu'un (1.0.3) : une imprimante
 * qui réclame une intervention, un entretien, qui reste bloquée ou ne remonte plus ; une sonde en erreur ou muette.
 * Le ticket arrive dans la file des techniciens avant que le client n'appelle, avec les délais (SLA) que GLPI applique
 * à sa catégorie.
 *
 * Tout se règle (Configuration > Print Gestion, « Tickets automatiques ») : allumé ou non (éteint à l'installation),
 * pour chaque sorte de problème s'il fait un ticket et au bout de combien de temps, type, catégorie, urgence et groupe
 * du ticket, résolution quand la panne disparaît, nombre de tickets par passage.
 *
 * Un ticket par épisode et par objet (une imprimante, une sonde) : ses problèmes y sont listés ; un problème de plus
 * pendant l'épisode s'ajoute en suivi, jamais un second ticket. Quand plus rien n'est signalé, le ticket est résolu
 * (solution « résolu automatiquement ») s'il n'a reçu ni suivi ni tâche d'un technicien ; sinon un suivi dit que la
 * panne n'est plus signalée et le technicien conclut. Un ticket résolu ou supprimé à la main pendant que le problème
 * dure n'en fait pas naître un autre : l'épisode reste le même jusqu'à ce que le problème disparaisse.
 *
 * Tâche automatique PrintgestionAutoTickets (toutes les cinq minutes) ; sans réglage allumé, elle ne fait rien.
 * Les tickets de ce plugin ne bloquent pas les commandes de toner (verrou « ticket récent sur la machine »), sauf
 * réglage contraire.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionAutoticket extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_config';

    const TABLE = 'glpi_plugin_printgestion_autotickets';

    /** Réglages par défaut : délais en minutes. Éteint tant que l'administrateur ne l'allume pas. */
    const DEFAULTS = [
        'enabled'                   => 0,
        'printer_service'           => 1,
        'printer_service_delay'     => 0,
        'printer_maintenance'       => 0,
        'printer_maintenance_delay' => 1440,
        'printer_blocking'          => 1,
        'printer_blocking_delay'    => 0,
        'printer_silent'            => 0,
        'printer_silent_delay'      => 0,
        'probe_error'               => 1,
        'probe_error_delay'         => 120,
        'probe_silent'              => 1,
        'probe_silent_delay'        => 0,
        'type'                      => 1,
        'itilcategories_id'         => 0,
        'urgency'                   => 3,
        'groups_id'                 => 0,
        'solve'                     => 1,
        'max_per_run'               => 20,
        'blocks_orders'             => 0,
    ];

    /** Délais proposés (minutes). */
    const DELAYS = [0, 15, 30, 60, 120, 240, 480, 1440, 2880];

    static function getTypeName($nb = 0) {
        return _n('Ticket automatique', 'Tickets automatiques', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return self::TABLE;
        }
        return parent::getTable($classname);
    }

    private static function now(): string {
        return date('Y-m-d H:i:s');
    }

    // ── Réglages ───────────────────────────────────────────────────────────────

    public static function getSettings(): array {
        $raw  = (string) (PluginPrintgestionConfig::getInstance()->fields['autoticket_settings'] ?? '');
        $data = $raw !== '' ? json_decode($raw, true) : [];
        $out  = self::DEFAULTS;
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if (array_key_exists($key, self::DEFAULTS)) {
                $out[$key] = (int) $value;
            }
        }
        return $out;
    }

    /** Sortes de problèmes : clé => [libellé, ce que c'est]. */
    public static function getKinds(): array {
        return [
            'printer_service'     => [__('Imprimante : intervention demandée', 'printgestion'), __('Panne ou appel au technicien signalé par l\'imprimante.', 'printgestion')],
            'printer_maintenance' => [__('Imprimante : entretien dû', 'printgestion'), __('Kit, unité de fusion, tambour ou bac de récupération à changer, quand son niveau n\'est pas suivi par les alertes toner.', 'printgestion')],
            'printer_blocking'    => [__('Imprimante bloquée', 'printgestion'), __('Bourrage, capot ouvert, plus de papier, bac de sortie plein, au-delà du seuil « Imprimante bloquée » ; le délai ici s\'ajoute à ce seuil.', 'printgestion')],
            'printer_silent'      => [__('Imprimante qui ne remonte plus', 'printgestion'), __('Plus d\'inventaire réseau alors que sa sonde contacte GLPI (même alerte que le mail « imprimantes qui ne remontent plus »).', 'printgestion')],
            'probe_error'         => [__('Sonde en erreur', 'printgestion'), __('« Erreur rencontrée » : installation, script, GLPI Agent, mise à jour, relevé.', 'printgestion')],
            'probe_silent'        => [__('Sonde sans contact', 'printgestion'), __('GLPI Agent de la sonde ne contacte plus GLPI depuis le délai « muette » (même alerte que le mail « sonde sans contact »).', 'printgestion')],
        ];
    }

    private static function delayLabel(int $minutes): string {
        if ($minutes === 0) {
            return __('tout de suite', 'printgestion');
        }
        if ($minutes < 60) {
            return sprintf(__('après %d minutes', 'printgestion'), $minutes);
        }
        $hours = intdiv($minutes, 60);
        return sprintf(_n('après %d heure', 'après %d heures', $hours, 'printgestion'), $hours);
    }

    /** Carte de réglage, dans la page de configuration du plugin (formulaire commun, enregistré par saveFromConfigForm()). */
    public static function showConfigCard(bool $canedit): void {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $s   = self::getSettings();
        echo "<div class='card mb-3' id='pg-autotickets'><div class='card-header d-flex align-items-center gap-2'><h3 class='card-title mb-0'>"
            . $esc(__('Tickets automatiques', 'printgestion')) . "</h3><div class='ms-auto'>"
            . PluginPrintgestionUi::infoButton(__('Tickets automatiques', 'printgestion'),
                '<p>' . $esc(__('Un ticket GLPI part tout seul pour ce qui demande quelqu\'un : la file des techniciens l\'a avant que le client n\'appelle, avec les délais que GLPI applique à sa catégorie.', 'printgestion')) . '</p>'
                . '<p>' . $esc(__('Un ticket par imprimante ou par sonde et par épisode : un problème de plus s\'y ajoute en suivi. Quand plus rien n\'est signalé, le ticket est résolu s\'il n\'a reçu ni suivi ni tâche d\'un technicien ; sinon un suivi le dit, et le technicien conclut.', 'printgestion')) . '</p>'
                . '<p>' . $esc(__('Contrôle toutes les cinq minutes (tâche PrintgestionAutoTickets).', 'printgestion')) . '</p>', true)
            . "</div></div><div class='card-body'>";
        echo "<div class='form-check form-switch mb-3'><input type='hidden' name='autoticket[enabled]' value='0'>"
            . "<input type='checkbox' class='form-check-input' id='pg-autoticket-enabled' name='autoticket[enabled]' value='1'" . ($s['enabled'] ? ' checked' : '') . ">"
            . "<label class='form-check-label fw-bold' for='pg-autoticket-enabled'>" . $esc(__('Créer les tickets automatiquement', 'printgestion')) . "</label></div>";

        echo "<div class='table-responsive'><table class='table table-sm align-middle mb-3'><thead><tr><th>" . $esc(__('Quand', 'printgestion')) . "</th><th>"
            . $esc(__('Ticket', 'printgestion')) . "</th><th>" . $esc(__('Créé', 'printgestion')) . "</th></tr></thead><tbody>";
        foreach (self::getKinds() as $kind => [$label, $hint]) {
            $id = 'pg-autoticket-' . $kind;
            echo "<tr><td>" . $esc($label) . PluginPrintgestionUi::hint($hint) . "</td><td><div class='form-check form-switch mb-0'>"
                . "<input type='hidden' name='autoticket[" . $kind . "]' value='0'>"
                . "<input type='checkbox' class='form-check-input' id='" . $id . "' name='autoticket[" . $kind . "]' value='1'" . ($s[$kind] ? ' checked' : '')
                . " aria-label='" . $esc($label) . "'></div></td><td><select class='form-select form-select-sm w-auto' name='autoticket[" . $kind . "_delay]' aria-label='" . $esc(__('Délai', 'printgestion')) . "'>";
            foreach (self::DELAYS as $minutes) {
                echo "<option value='{$minutes}'" . ($minutes === (int) $s[$kind . '_delay'] ? ' selected' : '') . ">" . $esc(self::delayLabel($minutes)) . "</option>";
            }
            echo "</select></td></tr>";
        }
        echo "</tbody></table></div>";

        echo "<div class='row g-3'>";
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Type', 'printgestion')) . "</label>"
            . Ticket::dropdownType('autoticket[type]', ['value' => $s['type'], 'display' => false]) . "</div>";
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Catégorie', 'printgestion')) . PluginPrintgestionUi::hint(__('Les délais (SLA, OLA) et la file de la catégorie s\'appliquent comme à un ticket saisi à la main.', 'printgestion')) . "</label>"
            . ITILCategory::dropdown(['name' => 'autoticket[itilcategories_id]', 'value' => $s['itilcategories_id'], 'entity' => 0, 'entity_sons' => true, 'display' => false]) . "</div>";
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Urgence', 'printgestion')) . "</label>"
            . Ticket::dropdownUrgency(['name' => 'autoticket[urgency]', 'value' => $s['urgency'], 'display' => false]) . "</div>";
        echo "<div class='col-md-3'><label class='form-label'>" . $esc(__('Groupe chargé', 'printgestion')) . "</label>"
            . Group::dropdown(['name' => 'autoticket[groups_id]', 'value' => $s['groups_id'], 'entity' => 0, 'entity_sons' => true, 'condition' => ['is_assign' => 1], 'display' => false]) . "</div>";
        echo "</div><div class='row g-3 mt-1'>";
        $switch = static function (string $key, string $label, string $hint) use ($s, $esc): string {
            return "<div class='col-md-4'><div class='form-check form-switch'><input type='hidden' name='autoticket[" . $key . "]' value='0'>"
                . "<input type='checkbox' class='form-check-input' id='pg-autoticket-" . $key . "' name='autoticket[" . $key . "]' value='1'" . ($s[$key] ? ' checked' : '') . ">"
                . "<label class='form-check-label' for='pg-autoticket-" . $key . "'>" . $esc($label) . "</label>" . PluginPrintgestionUi::hint($hint) . "</div></div>";
        };
        echo $switch('solve', __('Résoudre quand la panne disparaît', 'printgestion'), __('Seulement si aucun technicien n\'a ajouté de suivi ni de tâche ; sinon un suivi dit que la panne n\'est plus signalée.', 'printgestion'));
        echo $switch('blocks_orders', __('Ces tickets bloquent les commandes de toner', 'printgestion'), __('Verrou « ticket récent sur la machine » des demandes d\'envoi : par défaut, un ticket ouvert par Print Gestion ne retient pas une cartouche.', 'printgestion'));
        echo "<div class='col-md-4'><label class='form-label'>" . $esc(__('Tickets créés par passage, au plus', 'printgestion'))
            . PluginPrintgestionUi::hint(__('Une coupure qui touche tout un site ne fait pas cent tickets d\'un coup : les suivants partent aux passages suivants (toutes les cinq minutes).', 'printgestion')) . "</label>"
            . "<input type='number' class='form-control' min='1' max='200' name='autoticket[max_per_run]' value='" . (int) $s['max_per_run'] . "'></div>";
        echo "</div></div></div>";
    }

    /** Enregistre la carte (tableau autoticket du formulaire de configuration) ; la tâche est posée si elle manque. */
    public static function saveFromConfigForm(array $input): bool {
        global $DB;

        if (!is_array($input) || !PluginPrintgestionSchema::ensureLate()) {
            return false;
        }
        $s = self::getSettings();
        foreach (self::DEFAULTS as $key => $default) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = (int) $input[$key];
            $s[$key] = match (true) {
                str_ends_with($key, '_delay') => in_array($value, self::DELAYS, true) ? $value : $default,
                $key === 'type'               => in_array($value, [Ticket::INCIDENT_TYPE, Ticket::DEMAND_TYPE], true) ? $value : $default,
                $key === 'urgency'            => max(1, min(5, $value)),
                $key === 'max_per_run'        => max(1, min(200, $value)),
                in_array($key, ['itilcategories_id', 'groups_id'], true) => max(0, $value),
                default                       => $value === 1 ? 1 : 0,
            };
        }
        $ok = (bool) $DB->update(PluginPrintgestionConfig::getTable(), ['autoticket_settings' => json_encode($s)], ['id' => 1]);
        if ($ok && $s['enabled']) {
            CronTask::Register(self::class, 'PrintgestionAutoTickets', 5 * MINUTE_TIMESTAMP, ['state' => CronTask::STATE_WAITING]);
        }
        return $ok;
    }

    // ── Les problèmes du moment ───────────────────────────────────────────────

    /**
     * Ce qui mérite un ticket maintenant, d'après les réglages : sujet => ['itemtype', 'items_id', 'entities_id',
     * 'name', 'problems' => [clé => texte]]. Quelques requêtes pour tout le parc, aucune par objet.
     */
    public static function collect(array $s, ?int $now = null): array {
        global $DB;

        $now   = $now ?? time();
        $out   = [];
        $since = static fn(string $kind): string => date('Y-m-d H:i:s', $now - (int) $s[$kind . '_delay'] * MINUTE_TIMESTAMP);
        $add   = static function (string $subject, string $itemtype, int $items_id, int $entities_id, string $key, string $text) use (&$out): void {
            $out[$subject] ??= ['itemtype' => $itemtype, 'items_id' => $items_id, 'entities_id' => $entities_id, 'problems' => []];
            $out[$subject]['problems'][$key] = $text;
        };

        // Erreurs d'imprimantes passées en alerte (PluginPrintgestionPrinterstatus) : intervention, entretien, blocage.
        $categories = [];
        foreach (['service' => 'printer_service', 'maintenance' => 'printer_maintenance', 'blocking' => 'printer_blocking'] as $category => $kind) {
            if ($s[$kind]) {
                $categories[$category] = $since($kind);
            }
        }
        if ($categories !== [] && $DB->tableExists(PluginPrintgestionPrinterstatus::EVENTS)) {
            $labels = PluginPrintgestionPrinterstatus::getCategories();
            foreach ($DB->request([
                'SELECT' => ['id', 'printers_id', 'entities_id', 'category', 'label', 'description', 'date_alert'],
                'FROM'   => PluginPrintgestionPrinterstatus::EVENTS,
                'WHERE'  => ['date_end' => null, 'NOT' => ['date_alert' => null], 'category' => array_keys($categories)] + PluginPrintgestionPrinterstatus::notSolved(),
            ]) as $row) {
                if ((string) $row['date_alert'] > $categories[(string) $row['category']]) {
                    continue;
                }
                $text = ($labels[(string) $row['category']][0] ?? (string) $row['category']) . ' : '
                    . trim((string) ($row['label'] ?? '') !== '' ? (string) $row['label'] : (string) ($row['description'] ?? ''));
                $add('printer:' . (int) $row['printers_id'], Printer::class, (int) $row['printers_id'], (int) $row['entities_id'], 'event:' . (int) $row['id'], $text);
            }
        }

        // Alertes « muette » (PluginPrintgestionAgentalert) : imprimante qui ne remonte plus, sonde sans contact.
        $silent_types = [];
        if ($s['printer_silent']) {
            $silent_types[PluginPrintgestionAgentalert::TYPE_PRINTER] = $since('printer_silent');
        }
        if ($s['probe_silent']) {
            $silent_types[PluginPrintgestionAgentalert::TYPE_AGENT] = $since('probe_silent');
        }
        if ($silent_types !== [] && $DB->tableExists(PluginPrintgestionAgentalert::getTable())) {
            $reasons = PluginPrintgestionAgentalert::getReasonLabels();
            foreach ($DB->request([
                'SELECT' => ['id', 'type', 'entities_id', 'agents_id', 'printers_id', 'reason', 'date_creation'],
                'FROM'   => PluginPrintgestionAgentalert::getTable(),
                'WHERE'  => ['date_end' => null, 'type' => array_keys($silent_types)],
            ]) as $row) {
                if ((string) $row['date_creation'] > $silent_types[(string) $row['type']]) {
                    continue;
                }
                $text = $reasons[(string) $row['reason']] ?? (string) $row['reason'];
                if ((string) $row['type'] === PluginPrintgestionAgentalert::TYPE_PRINTER) {
                    $add('printer:' . (int) $row['printers_id'], Printer::class, (int) $row['printers_id'], (int) $row['entities_id'], 'silent:' . (int) $row['id'], $text);
                } else {
                    $add('probe:' . (int) $row['agents_id'], Agent::class, (int) $row['agents_id'], (int) $row['entities_id'], 'silent:' . (int) $row['id'], $text);
                }
            }
        }

        // Erreurs de sondes ouvertes (PluginPrintgestionProbeevent), depuis plus que le délai.
        if ($s['probe_error'] && $DB->tableExists(PluginPrintgestionProbeevent::TABLE)) {
            $cutoff  = $since('probe_error');
            $sources = PluginPrintgestionProbeevent::getSourceLabels();
            foreach ($DB->request([
                'SELECT' => ['id', 'agents_id', 'probekeys_id', 'entities_id', 'computer', 'source', 'message', 'date_begin'],
                'FROM'   => PluginPrintgestionProbeevent::TABLE,
                'WHERE'  => ['date_end' => null, 'date_begin' => ['<=', $cutoff]],
            ]) as $row) {
                $text = ($sources[(string) $row['source']] ?? (string) $row['source']) . ' : ' . (string) $row['message'];
                if ((int) $row['agents_id'] > 0) {
                    $add('probe:' . (int) $row['agents_id'], Agent::class, (int) $row['agents_id'], (int) $row['entities_id'], 'probeevent:' . (int) $row['id'], $text);
                } elseif ((int) $row['probekeys_id'] > 0) {
                    $add('probekey:' . (int) $row['probekeys_id'], '', 0, (int) $row['entities_id'], 'probeevent:' . (int) $row['id'], $text);
                    $out['probekey:' . (int) $row['probekeys_id']]['name'] = (string) $row['computer'];
                }
            }
        }
        return $out;
    }

    // ── Tâche automatique ──────────────────────────────────────────────────────

    public static function cronInfo($name) {
        return ['description' => __('Print Gestion : tickets automatiques des imprimantes et des sondes en difficulté', 'printgestion')];
    }

    public static function cronPrintgestionAutoTickets($task = null) {
        $s = self::getSettings();
        if (!$s['enabled'] || !PluginPrintgestionSchema::ensureLate()) {
            return 0;
        }
        $stats = self::run($s);
        if ($task instanceof CronTask) {
            $task->addVolume($stats['created'] + $stats['ended']);
            $task->log(sprintf('Tickets créés : %1$d — problèmes ajoutés en suivi : %2$d — épisodes terminés : %3$d (résolus : %4$d) — en attente du passage suivant : %5$d — erreurs : %6$d',
                $stats['created'], $stats['followed'], $stats['ended'], $stats['solved'], $stats['postponed'], $stats['errors']));
        }
        return $stats['errors'] > 0 ? -1 : ($stats['created'] + $stats['ended'] > 0 ? 1 : 0);
    }

    /**
     * Un passage : tickets créés pour les problèmes nouveaux, suivis ajoutés aux épisodes en cours, épisodes refermés.
     *
     * @return array ['created', 'followed', 'ended', 'solved', 'postponed', 'errors']
     */
    public static function run(array $s): array {
        global $DB;

        $stats    = ['created' => 0, 'followed' => 0, 'ended' => 0, 'solved' => 0, 'postponed' => 0, 'errors' => 0];
        $problems = self::collect($s);
        $open     = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => ['date_end' => null]]) as $row) {
            $open[(string) $row['subject']] = $row;
        }

        // Nouveaux épisodes : un ticket chacun, dans la limite du passage.
        $budget = (int) $s['max_per_run'];
        foreach ($problems as $subject => $problem) {
            if (isset($open[$subject])) {
                continue;
            }
            if ($budget <= 0) {
                $stats['postponed']++;
                continue;
            }
            try {
                if (self::openEpisode($subject, $problem, $s)) {
                    $stats['created']++;
                    $budget--;
                } else {
                    $stats['errors']++;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                PluginPrintgestionLogger::error('autoticket', sprintf('Ticket automatique non créé (%s).', $subject), $e);
            }
        }

        foreach ($open as $subject => $row) {
            try {
                $known = json_decode((string) ($row['problems'] ?? ''), true);
                $known = is_array($known) ? $known : [];
                if (isset($problems[$subject])) {
                    // Épisode en cours : ce qui est nouveau s'ajoute au ticket en suivi.
                    $new = array_diff_key($problems[$subject]['problems'], $known);
                    if ($new !== []) {
                        self::followup((int) $row['tickets_id'], '<p>' . self::esc(__('Nouveau problème signalé :', 'printgestion')) . '</p>' . self::listHtml($new));
                        $DB->update(self::TABLE, ['problems' => json_encode($known + $new), 'date_mod' => self::now()], ['id' => (int) $row['id']]);
                        $stats['followed']++;
                    }
                    continue;
                }
                // Plus rien de signalé : l'épisode se termine.
                $action = self::closeEpisode($row, $s);
                $stats['ended']++;
                if ($action === 'solved') {
                    $stats['solved']++;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                PluginPrintgestionLogger::error('autoticket', sprintf('Ticket automatique #%d non mis à jour.', (int) $row['tickets_id']), $e);
            }
        }
        return $stats;
    }

    private static function esc($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private static function listHtml(array $problems): string {
        return '<ul>' . implode('', array_map(static fn(string $text): string => '<li>' . self::esc($text) . '</li>', array_values($problems))) . '</ul>';
    }

    /** L'objet du ticket : ce qui se lie au ticket (imprimante, ordinateur de la sonde), son nom et son lien. */
    private static function describeSubject(string $subject, array $problem): array {
        global $CFG_GLPI;

        $base = rtrim((string) ($CFG_GLPI['url_base'] ?? ''), '/');
        if ($problem['itemtype'] === Printer::class) {
            $printer = new Printer();
            $name    = $printer->getFromDB($problem['items_id']) ? (string) $printer->fields['name'] : sprintf(__('Imprimante n° %d', 'printgestion'), $problem['items_id']);
            return [Printer::class, $problem['items_id'], sprintf(__('Imprimante %s', 'printgestion'), $name), $base . Printer::getFormURLWithID($problem['items_id'], false)];
        }
        if ($problem['itemtype'] === Agent::class) {
            $agent = new Agent();
            $name  = $agent->getFromDB($problem['items_id']) ? PluginPrintgestionAgentsetting::getHostName($agent->fields) : '';
            $name  = $name !== '' ? $name : sprintf(__('Agent n° %d', 'printgestion'), $problem['items_id']);
            $item  = isset($agent->fields['itemtype']) && $agent->fields['itemtype'] === Computer::class ? [Computer::class, (int) $agent->fields['items_id']] : ['', 0];
            return [$item[0], $item[1], sprintf(__('Sonde %s', 'printgestion'), $name), $base . '/plugins/printgestion/front/sondes.php?id=' . (int) $problem['items_id']];
        }
        return ['', 0, sprintf(__('Sonde %s', 'printgestion'), (string) ($problem['name'] ?? '?')), $base . '/plugins/printgestion/front/alerts.php?kind=probe_update'];
    }

    private static function openEpisode(string $subject, array $problem, array $s): bool {
        global $DB;

        [$itemtype, $items_id, $label, $url] = self::describeSubject($subject, $problem);
        $entity = Dropdown::getDropdownName('glpi_entities', $problem['entities_id']);
        $first  = reset($problem['problems']);
        $input  = [
            'name'              => mb_substr(sprintf(__('[Print Gestion] %1$s : %2$s', 'printgestion'), $label, (string) $first), 0, 255),
            'content'           => '<p>' . self::esc(sprintf(__('%1$s (%2$s) signale :', 'printgestion'), $label, $entity)) . '</p>'
                . self::listHtml($problem['problems'])
                . '<p><a href="' . self::esc($url) . '">' . self::esc(__('Ouvrir dans GLPI', 'printgestion')) . '</a></p>'
                . '<p>' . self::esc(__('Ticket ouvert par Print Gestion. Il se résout de lui-même quand la panne n\'est plus signalée, tant qu\'aucun technicien n\'y a ajouté de suivi ni de tâche.', 'printgestion')) . '</p>',
            'entities_id'       => $problem['entities_id'],
            'type'              => (int) $s['type'],
            'urgency'           => (int) $s['urgency'],
            'itilcategories_id' => (int) $s['itilcategories_id'],
            '_disablenotif'     => false,
            // Ticket créé par le plugin, comme les tickets récurrents de GLPI : ni rédacteur pris dans la session
            // (la tâche tourne aussi pendant la page d'un utilisateur, en mode GLPI), ni champ obligatoire d'un gabarit
            // de ticket qui le refuserait faute de saisie.
            '_auto_import'      => true,
        ];
        if ($itemtype !== '' && $items_id > 0) {
            $input['items_id'] = [$itemtype => [$items_id]];
        }
        if ((int) $s['groups_id'] > 0) {
            $input['_actors'] = ['assign' => [['itemtype' => Group::class, 'items_id' => (int) $s['groups_id']]]];
        }
        $ticket     = new Ticket();
        $tickets_id = (int) $ticket->add($input);
        if ($tickets_id <= 0) {
            PluginPrintgestionLogger::error('autoticket', sprintf('Ticket automatique refusé par GLPI pour %s.', $subject));
            return false;
        }
        $ok = $DB->insert(self::TABLE, [
            'entities_id'   => $problem['entities_id'],
            'subject'       => mb_substr($subject, 0, 60),
            'itemtype'      => $problem['itemtype'],
            'items_id'      => $problem['items_id'],
            'tickets_id'    => $tickets_id,
            'problems'      => json_encode($problem['problems']),
            'date_creation' => self::now(),
            'date_mod'      => self::now(),
        ]);
        PluginPrintgestionLogger::info('autoticket', sprintf('Ticket #%1$d créé pour %2$s : %3$s.', $tickets_id, $label, implode(' ; ', $problem['problems'])));
        return (bool) $ok;
    }

    /**
     * Suivi public ajouté par le plugin, sans auteur : sinon GLPI y mettrait l'utilisateur de la session (tâche jouée
     * pendant sa page), et ce suivi compterait comme le travail d'un technicien (hasHumanWork()).
     */
    private static function followup(int $tickets_id, string $html): void {
        if ($tickets_id <= 0 || countElementsInTable(Ticket::getTable(), ['id' => $tickets_id, 'is_deleted' => 0]) === 0) {
            return;
        }
        (new ITILFollowup())->add(['itemtype' => Ticket::class, 'items_id' => $tickets_id, 'content' => $html, 'is_private' => 0, 'users_id' => 0]);
    }

    /** Un technicien a-t-il travaillé sur ce ticket (suivi ou tâche signés) ? */
    private static function hasHumanWork(int $tickets_id): bool {
        return countElementsInTable(ITILFollowup::getTable(), ['itemtype' => Ticket::class, 'items_id' => $tickets_id, 'users_id' => ['>', 0]]) > 0
            || countElementsInTable(TicketTask::getTable(), ['tickets_id' => $tickets_id, 'users_id' => ['>', 0]]) > 0;
    }

    /** Fin d'un épisode : ticket résolu, ou suivi seulement ; rend l'action faite. */
    private static function closeEpisode(array $row, array $s): string {
        global $DB;

        $tickets_id = (int) $row['tickets_id'];
        $ticket     = new Ticket();
        $action     = 'none';
        if ($tickets_id > 0 && $ticket->getFromDB($tickets_id) && (int) $ticket->fields['is_deleted'] === 0
            && !in_array((int) $ticket->fields['status'], [CommonITILObject::SOLVED, CommonITILObject::CLOSED], true)) {
            $text = '<p>' . self::esc(sprintf(__('Plus rien à signaler depuis le %s : la panne a disparu, ou a été marquée solutionnée.', 'printgestion'), Html::convDateTime(self::now()))) . '</p>';
            if ($s['solve'] && !self::hasHumanWork($tickets_id)) {
                // Sans auteur ni assignation : l'utilisateur de la session (mode GLPI) ne devient pas celui qui a résolu.
                (new ITILSolution())->add(['itemtype' => Ticket::class, 'items_id' => $tickets_id, 'content' => $text
                    . '<p>' . self::esc(__('Résolu automatiquement par Print Gestion.', 'printgestion')) . '</p>',
                    'users_id' => 0, '_disable_auto_assign' => true]);
                $action = 'solved';
            } else {
                self::followup($tickets_id, $text);
                $action = 'followup';
            }
        }
        $DB->update(self::TABLE, ['date_end' => self::now(), 'end_action' => $action, 'date_mod' => self::now()], ['id' => (int) $row['id']]);
        PluginPrintgestionLogger::info('autoticket', sprintf('Ticket #%1$d (%2$s) : plus rien de signalé — %3$s.', $tickets_id, (string) $row['subject'], $action));
        return $action;
    }

    /** Tickets ouverts par le plugin, pour le verrou « ticket récent » des commandes : tickets_id => true. */
    public static function getOwnTicketIds(array $tickets_ids): array {
        global $DB;

        $ids = array_values(array_unique(array_filter(array_map('intval', $tickets_ids))));
        if ($ids === [] || !PluginPrintgestionSchema::ensureLate() || !$DB->tableExists(self::TABLE)) {
            return [];
        }
        $out = [];
        foreach ($DB->request(['SELECT' => ['tickets_id'], 'FROM' => self::TABLE, 'WHERE' => ['tickets_id' => $ids]]) as $row) {
            $out[(int) $row['tickets_id']] = true;
        }
        return $out;
    }

    /** Un objet supprimé : ses épisodes en cours se terminent sans toucher aux tickets. */
    public static function forgetItem(string $itemtype, int $items_id): void {
        global $DB;

        if ($items_id > 0 && PluginPrintgestionSchema::ensureLate() && $DB->tableExists(self::TABLE)) {
            $DB->update(self::TABLE, ['date_end' => self::now(), 'end_action' => 'deleted', 'date_mod' => self::now()],
                ['itemtype' => $itemtype, 'items_id' => $items_id, 'date_end' => null]);
        }
    }

    static function uninstall(Migration $migration) {
        return true;
    }
}
