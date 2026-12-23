<?php
/**
 * PluginPrintgestionNotificationTargetAgentalert — notifications natives GLPI des alertes de sondes
 * (NotificationTarget, événements, file d'attente QueuedNotification).
 *
 * Événements :
 *   - agent_silent   : sonde GLPI Agent sans contact depuis silent_days jours ;
 *   - printer_silent : imprimantes d'une entité qui ne remontent plus alors que leur sonde contacte GLPI (une
 *                      notification par entité et par passage de la tâche, avec la liste des imprimantes) ;
 *   - probe_error    : sonde en « Erreur rencontrée » depuis plus du délai réglé (1.0.3), avec ses erreurs ouvertes
 *                      (où, pourquoi, depuis quand).
 * Gros parc : sondes muettes et sondes en erreur groupées par entité comme les imprimantes (liste « probes ») ; au-delà
 * de dix entités pour un même événement dans un passage, un seul mail de résumé adressé à l'entité commune
 * (PluginPrintgestionAgentalert::notifyPending()). Listes bornées à 200 lignes, le reste compté (##…more##). Les
 * balises d'une seule sonde (##agent.name##…) donnent les valeurs de toutes, séparées par des virgules : un gabarit
 * modifié avant ce changement reste lisible.
 * Émises seulement si le réglage correspondant est activé dans Configuration > Inventaire > Agent cleanup.
 * Destinataires : ceux de GLPI, choisis dans Configuration > Notifications. Notifications créées INACTIVES à
 * l'installation, destinataire par défaut l'administrateur GLPI — pas l'administrateur de l'entité, qui peut
 * être le client.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotificationTargetAgentalert extends NotificationTarget {

    public function getEvents() {
        return [
            PluginPrintgestionAgentalert::TYPE_AGENT   => __('Sonde GLPI Agent sans contact', 'printgestion'),
            PluginPrintgestionAgentalert::TYPE_PRINTER => __('Imprimantes qui ne remontent plus (sonde active)', 'printgestion'),
            PluginPrintgestionAgentalert::TYPE_PROBE   => __('Erreur rencontrée sur une sonde', 'printgestion'),
        ];
    }

    public function addDataForTemplate($event, $options = []) {
        global $CFG_GLPI, $DB;

        $alert = $this->obj;
        if (!($alert instanceof PluginPrintgestionAgentalert)) {
            return;
        }

        $f       = $alert->fields;
        $events  = $this->getAllEvents();
        $base    = rtrim((string) $CFG_GLPI['url_base'], '/') . '/plugins/printgestion/front';
        $reasons = PluginPrintgestionAgentalert::getReasonLabels();
        $max     = PluginPrintgestionAgentalert::NOTIFY_LIST_MAX;
        $ids     = array_values(array_filter(array_map('intval', (array) ($options['alerts_ids'] ?? [$alert->getID()]))));
        if ($ids === []) {
            $ids = [(int) $alert->getID()];
        }
        $summary = (int) ($options['summary_entities'] ?? 0);
        $more    = static fn(int $total): string => $total > $max ? sprintf(__('… et %d autre(s), voir dans GLPI.', 'printgestion'), $total - $max) : '';

        $this->data['##alert.action##']    = $events[$event] ?? $event;
        // Résumé de plusieurs entités : l'entité commune et leur nombre.
        $this->data['##alert.entity##']    = $summary > 1
            ? sprintf(__('%1$s (%2$d entités)', 'printgestion'), Dropdown::getDropdownName('glpi_entities', (int) ($options['entities_id'] ?? 0)), $summary)
            : Dropdown::getDropdownName('glpi_entities', (int) $f['entities_id']);
        $this->data['##alert.days##']      = (string) PluginPrintgestionCollect::getSilentDays();
        $this->data['##alert.datebegin##'] = empty($f['date_begin']) ? '' : Html::convDateTime((string) $f['date_begin']);
        $this->data['##collect.url##']     = $base . '/collect.php';

        // Sondes de la notification : celles de l'entité (ou de toutes, pour un résumé) pour une sonde muette ou en erreur,
        // la sonde de la première alerte pour les imprimantes (balises d'une seule sonde).
        $this->data['probes'] = [];
        $this->data['errors'] = [];
        $probe_alerts = [];
        if ($event === PluginPrintgestionAgentalert::TYPE_AGENT || $event === PluginPrintgestionAgentalert::TYPE_PROBE) {
            foreach ($DB->request([
                'SELECT' => ['id', 'agents_id', 'printers_id', 'entities_id', 'date_begin'],
                'FROM'   => PluginPrintgestionAgentalert::getTable(),
                'WHERE'  => ['id' => $ids, 'type' => $event],
                'ORDER'  => ['entities_id', 'id'],
            ]) as $row) {
                $probe_alerts[] = $row;
            }
        }
        if ($probe_alerts === []) {
            $probe_alerts[] = $f;
        }
        $agents_ids = array_values(array_unique(array_filter(array_map(static fn(array $r): int => (int) $r['agents_id'], $probe_alerts))));
        $agents     = [];
        if (!empty($agents_ids)) {
            foreach ($DB->request(['FROM' => Agent::getTable(), 'WHERE' => ['id' => $agents_ids]]) as $row) {
                $agents[(int) $row['id']] = $row;
            }
        }

        // Erreurs ouvertes des sondes (1.0.3) : par agent, ou par clé quand GLPI ne l'a pas encore rattachée à un agent.
        $errors_by_owner = [];
        $computers       = [];
        $errors_total    = 0;
        if ($event === PluginPrintgestionAgentalert::TYPE_PROBE) {
            $keys_ids = array_values(array_unique(array_filter(array_map(
                static fn(array $r): int => (int) $r['agents_id'] > 0 ? 0 : (int) $r['printers_id'],
                $probe_alerts
            ))));
            $or = [];
            if (!empty($agents_ids)) {
                $or[] = ['agents_id' => $agents_ids];
            }
            if (!empty($keys_ids)) {
                $or[] = ['agents_id' => 0, 'probekeys_id' => $keys_ids];
            }
            if (!empty($or)) {
                foreach ($DB->request([
                    'FROM'  => PluginPrintgestionProbeevent::TABLE,
                    'WHERE' => ['date_end' => null, ['OR' => $or]],
                    'ORDER' => ['date_begin'],
                ]) as $row) {
                    $owner = (int) $row['agents_id'] > 0 ? 'a' . (int) $row['agents_id'] : 'k' . (int) $row['probekeys_id'];
                    $computers[$owner] ??= (string) $row['computer'];
                    // Vingt erreurs par sonde au plus, comme avant.
                    if (count($errors_by_owner[$owner] ?? []) < 20) {
                        $errors_by_owner[$owner][] = $row;
                    }
                }
            }
        }
        $sources = $event === PluginPrintgestionAgentalert::TYPE_PROBE ? PluginPrintgestionProbeevent::getSourceLabels() : [];

        $names = $versions = $contacts = $hosts = $urls = [];
        foreach ($probe_alerts as $row) {
            $agents_id = (int) $row['agents_id'];
            $agent     = $agents[$agents_id] ?? null;
            $owner     = $agents_id > 0 ? 'a' . $agents_id : 'k' . (int) $row['printers_id'];
            $name      = $agent !== null ? (string) $agent['name']
                : (($computers[$owner] ?? '') !== '' ? (string) $computers[$owner] : sprintf(__('Agent n° %d', 'printgestion'), $agents_id));
            $url       = $agent !== null ? $base . '/sondes.php?id=' . $agents_id . ($event === PluginPrintgestionAgentalert::TYPE_PROBE ? '&onglet=erreurs' : '')
                : ($event === PluginPrintgestionAgentalert::TYPE_PROBE ? $base . '/alerts.php?kind=probe_update' : $base . '/sondes.php');
            $version   = $agent !== null ? PluginPrintgestionAgentsetting::getAgentVersion($agent) : '';
            $host      = $agent !== null ? PluginPrintgestionAgentsetting::getHostName($agent) : '';
            $contact   = $agent !== null && !empty($agent['last_contact']) ? Html::convDateTime((string) $agent['last_contact']) : __('jamais', 'printgestion');
            $names[]    = $name;
            $urls[]     = $url;
            $versions[] = $version;
            $hosts[]    = $host;
            $contacts[] = $contact;
            if (count($this->data['probes']) < $max) {
                $this->data['probes'][] = [
                    '##probe.name##'        => $name,
                    '##probe.entity##'      => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                    '##probe.host##'        => $host,
                    '##probe.version##'     => $version,
                    '##probe.lastcontact##' => $contact,
                    '##probe.since##'       => empty($row['date_begin']) ? '' : Html::convDateTime((string) $row['date_begin']),
                    '##probe.errors##'      => (string) count($errors_by_owner[$owner] ?? []),
                    '##probe.url##'         => $url,
                ];
            }
            foreach ($errors_by_owner[$owner] ?? [] as $error) {
                $errors_total++;
                if (count($this->data['errors']) < $max) {
                    $this->data['errors'][] = [
                        '##error.probe##' => $name,
                        '##error.where##' => $sources[(string) $error['source']] ?? (string) $error['source'],
                        '##error.why##'   => (string) $error['message'],
                        '##error.since##' => Html::convDateTime((string) $error['date_begin']),
                    ];
                }
            }
        }
        // Balises d'une seule sonde : ses valeurs, ou celles de toutes (bornées), séparées par des virgules.
        $join = static fn(array $values): string => implode(', ', array_slice($values, 0, 20)) . (count($values) > 20 ? ', …' : '');
        $this->data['##agent.name##']        = $join($names);
        $this->data['##agent.version##']     = $join(array_values(array_unique(array_filter($versions))));
        $this->data['##agent.lastcontact##'] = $join($contacts);
        $this->data['##agent.host##']        = $join(array_values(array_filter($hosts)));
        $this->data['##agent.url##']         = count($urls) === 1 ? $urls[0] : $base . '/sondes.php';
        $this->data['##probes.count##']      = (string) count($probe_alerts);
        $this->data['##probes.more##']       = $more(count($probe_alerts));
        $this->data['##errors.count##']      = (string) $errors_total;
        $this->data['##errors.more##']       = $more($errors_total);

        $this->data['printers'] = [];
        $printers_total         = 0;
        if ($event === PluginPrintgestionAgentalert::TYPE_PRINTER) {
            $rows = iterator_to_array($DB->request([
                'SELECT'    => ['al.printers_id', 'al.entities_id', 'al.reason', 'al.date_begin', 'p.name', 'ag.name AS agent_name'],
                'FROM'      => PluginPrintgestionAgentalert::getTable() . ' AS al',
                'LEFT JOIN' => [
                    'glpi_printers AS p' => ['ON' => ['al' => 'printers_id', 'p' => 'id']],
                    'glpi_agents AS ag'  => ['ON' => ['al' => 'agents_id', 'ag' => 'id']],
                ],
                'WHERE'     => ['al.id' => $ids, 'al.type' => PluginPrintgestionAgentalert::TYPE_PRINTER],
                'ORDER'     => ['al.entities_id', 'p.name'],
            ]), false);
            $printers_total = count($rows);
            $rows           = array_slice($rows, 0, $max);
            $ips            = [];
            if (!empty($rows)) {
                foreach ($DB->request([
                    'SELECT'   => ['mainitems_id', 'name'],
                    'DISTINCT' => true,
                    'FROM'     => 'glpi_ipaddresses',
                    'WHERE'    => ['mainitemtype' => Printer::class, 'mainitems_id' => array_column($rows, 'printers_id'), 'version' => 4, 'is_deleted' => 0],
                ]) as $ip) {
                    $ips[(int) $ip['mainitems_id']][] = (string) $ip['name'];
                }
            }
            foreach ($rows as $row) {
                $printers_id              = (int) $row['printers_id'];
                $this->data['printers'][] = [
                    '##printer.name##'          => (string) ($row['name'] ?? ('#' . $printers_id)),
                    '##printer.ip##'            => implode(', ', $ips[$printers_id] ?? []),
                    '##printer.entity##'        => Dropdown::getDropdownName('glpi_entities', (int) $row['entities_id']),
                    '##printer.reason##'        => $reasons[(string) $row['reason']] ?? (string) $row['reason'],
                    '##printer.lastinventory##' => (string) $row['reason'] === PluginPrintgestionCollect::STATE_NO_INVENTORY || empty($row['date_begin'])
                        ? __('aucun', 'printgestion')
                        : Html::convDateTime((string) $row['date_begin']),
                    '##printer.probe##'         => (string) ($row['agent_name'] ?? ''),
                    '##printer.url##'           => $this->formatURL($options['additionnaloption']['usertype'] ?? '', 'Printer_' . $printers_id),
                ];
            }
        }
        $this->data['##printers.count##'] = (string) $printers_total;
        $this->data['##printers.more##']  = $more($printers_total);

        $this->getTags();
        foreach ($this->tag_descriptions[NotificationTarget::TAG_LANGUAGE] as $tag => $values) {
            if (!isset($this->data[$tag])) {
                $this->data[$tag] = $values['label'];
            }
        }
    }

    public function getTags() {
        $tags = [
            'alert.action'          => _n('Event', 'Events', 1),
            'alert.entity'          => Entity::getTypeName(1),
            'alert.days'            => __('Délai en jours', 'printgestion'),
            'alert.datebegin'       => __('Depuis le', 'printgestion'),
            'agent.name'            => __('Sonde', 'printgestion'),
            'agent.version'         => __('Version de GLPI Agent', 'printgestion'),
            'agent.lastcontact'     => __('Dernier contact', 'printgestion'),
            'agent.host'            => __('PC hôte', 'printgestion'),
            'agent.url'             => __('URL de la sonde', 'printgestion'),
            'collect.url'           => __('URL du contrôle de la remontée', 'printgestion'),
            'probes.count'          => __('Nombre de sondes', 'printgestion'),
            'probes.more'           => __('Sondes au-delà de la liste', 'printgestion'),
            'probe.name'            => __('Sonde', 'printgestion'),
            'probe.entity'          => __('Entité de la sonde', 'printgestion'),
            'probe.host'            => __('PC hôte', 'printgestion'),
            'probe.version'         => __('Version de GLPI Agent', 'printgestion'),
            'probe.lastcontact'     => __('Dernier contact', 'printgestion'),
            'probe.since'           => __('Depuis le', 'printgestion'),
            'probe.errors'          => __('Nombre d\'erreurs de la sonde', 'printgestion'),
            'probe.url'             => __('URL de la sonde', 'printgestion'),
            'printers.count'        => __('Nombre d\'imprimantes', 'printgestion'),
            'printers.more'         => __('Imprimantes au-delà de la liste', 'printgestion'),
            'printer.name'          => _n('Imprimante', 'Imprimantes', 1, 'printgestion'),
            'printer.ip'            => __('Adresse IP', 'printgestion'),
            'printer.entity'        => __('Entité de l\'imprimante', 'printgestion'),
            'printer.reason'        => __('Motif', 'printgestion'),
            'printer.lastinventory' => __('Dernier inventaire réseau', 'printgestion'),
            'printer.probe'         => __('Sonde de l\'imprimante', 'printgestion'),
            'printer.url'           => __('URL de l\'imprimante', 'printgestion'),
            'errors.count'          => __('Nombre d\'erreurs de la sonde', 'printgestion'),
            'errors.more'           => __('Erreurs au-delà de la liste', 'printgestion'),
            'error.probe'           => __('Sonde', 'printgestion'),
            'error.where'           => __('Où', 'printgestion'),
            'error.why'             => __('Pourquoi', 'printgestion'),
            'error.since'           => __('Depuis le', 'printgestion'),
        ];
        foreach ($tags as $tag => $label) {
            $this->addTagToList(['tag' => $tag, 'label' => $label, 'value' => true]);
        }
        $this->addTagToList([
            'tag'     => 'probes',
            'label'   => __('Sondes', 'printgestion'),
            'foreach' => true,
        ]);
        $this->addTagToList([
            'tag'     => 'printers',
            'label'   => _n('Imprimante', 'Imprimantes', Session::getPluralNumber(), 'printgestion'),
            'foreach' => true,
        ]);
        $this->addTagToList([
            'tag'     => 'errors',
            'label'   => __('Erreurs de la sonde', 'printgestion'),
            'foreach' => true,
        ]);

        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    // ── Installation ──────────────────────────────────────────────────────────

    /** Gabarits par défaut : événement => [nom, sujet, corps HTML]. Une notification par entité, ou un résumé. */
    private static function getDefaultTemplates(): array {
        return [
            PluginPrintgestionAgentalert::TYPE_AGENT => [
                'Print Gestion - Sonde GLPI Agent sans contact',
                '[Print Gestion] ##probes.count## sonde(s) sans contact : ##alert.entity##',
                '<p>Ces sondes de ##alert.entity## ne contactent plus GLPI (seuil : ##alert.days## jours) :</p>'
                . '<ul>##FOREACHprobes##<li><a href="##probe.url##">##probe.name##</a> (##probe.entity##) — PC hôte ##probe.host## — dernier contact : ##probe.lastcontact## — GLPI Agent ##probe.version##</li>##ENDFOREACHprobes##</ul>'
                . '<p>##probes.more##</p>'
                . '<p>Tant qu\'une sonde ne contacte pas GLPI, les imprimantes de son site ne sont plus inventoriées et aucune alerte toner ne peut partir. Causes habituelles : PC éteint, remplacé ou débranché du réseau, service GLPI Agent arrêté, accès au serveur GLPI bloqué. Plusieurs sondes à la fois : chercher une cause commune (fermeture, coupure réseau).</p>',
            ],
            PluginPrintgestionAgentalert::TYPE_PRINTER => [
                'Print Gestion - Imprimantes qui ne remontent plus',
                '[Print Gestion] ##printers.count## imprimante(s) ne remontent plus : ##alert.entity##',
                '<p>Chez ##alert.entity##, ces imprimantes ne remontent plus alors que leur sonde contacte GLPI (seuil : ##alert.days## jours) :</p>'
                . '<ul>##FOREACHprinters##<li><a href="##printer.url##">##printer.name##</a> (##printer.ip##) — ##printer.entity## — ##printer.reason## — dernier inventaire réseau : ##printer.lastinventory## — sonde ##printer.probe##</li>##ENDFOREACHprinters##</ul>'
                . '<p>##printers.more##</p>'
                . '<p>Causes habituelles : imprimante éteinte ou remplacée, adresse IP changée, SNMP désactivé ou communauté modifiée. Une imprimante qui ne remonte plus ne déclenche aucune alerte toner.</p>'
                . '<p><a href="##collect.url##">Contrôle de la remontée</a></p>',
            ],
            PluginPrintgestionAgentalert::TYPE_PROBE => [
                'Print Gestion - Erreur rencontrée sur une sonde',
                '[Print Gestion] ##probes.count## sonde(s) en erreur : ##alert.entity##',
                '<p>Ces sondes de ##alert.entity## sont en « Erreur rencontrée » :</p>'
                . '<ul>##FOREACHerrors##<li><strong>##error.probe##</strong> — ##error.where## : ##error.why## (depuis le ##error.since##)</li>##ENDFOREACHerrors##</ul>'
                . '<p>##errors.more##</p>'
                . '<p>Une erreur se referme d\'elle-même quand sa cause disparaît ; la page de chaque sonde dit où, pourquoi et depuis quand, avec le détail technique.</p>'
                . '<ul>##FOREACHprobes##<li><a href="##probe.url##">##probe.name##</a> (##probe.entity##)</li>##ENDFOREACHprobes##</ul>'
                . '<p>##probes.more##</p>',
            ],
        ];
    }

    /**
     * Gabarits par défaut d'avant le regroupement par entité (1.0.3) : un gabarit encore identique à l'un d'eux est
     * remplacé par le texte actuel (upgradeDefaultTemplates()) ; un gabarit modifié par l'administrateur est gardé.
     */
    private static function getPreviousDefaultTemplates(): array {
        return [
            PluginPrintgestionAgentalert::TYPE_AGENT => [
                'Print Gestion - Sonde GLPI Agent sans contact',
                '[Print Gestion] Sonde sans contact : ##agent.name## (##alert.entity##)',
                '<p>La sonde <strong>##agent.name##</strong> de ##alert.entity## ne contacte plus GLPI depuis le ##agent.lastcontact## (seuil : ##alert.days## jours).</p>'
                . '<p>PC hôte : ##agent.host## — GLPI Agent ##agent.version##</p>'
                . '<p>Tant qu\'elle ne contacte pas GLPI, les imprimantes de ce site ne sont plus inventoriées et aucune alerte toner ne peut partir. Causes habituelles : PC éteint, remplacé ou débranché du réseau, service GLPI Agent arrêté, accès au serveur GLPI bloqué.</p>'
                . '<p><a href="##agent.url##">Ouvrir la sonde dans GLPI</a></p>',
            ],
            PluginPrintgestionAgentalert::TYPE_PRINTER => [
                'Print Gestion - Imprimantes qui ne remontent plus',
                '[Print Gestion] ##printers.count## imprimante(s) ne remontent plus : ##alert.entity##',
                '<p>Chez ##alert.entity##, ces imprimantes ne remontent plus alors que leur sonde contacte GLPI (seuil : ##alert.days## jours) :</p>'
                . '<ul>##FOREACHprinters##<li><a href="##printer.url##">##printer.name##</a> (##printer.ip##) — ##printer.reason## — dernier inventaire réseau : ##printer.lastinventory## — sonde ##printer.probe##</li>##ENDFOREACHprinters##</ul>'
                . '<p>Causes habituelles : imprimante éteinte ou remplacée, adresse IP changée, SNMP désactivé ou communauté modifiée. Une imprimante qui ne remonte plus ne déclenche aucune alerte toner.</p>'
                . '<p><a href="##collect.url##">Contrôle de la remontée</a></p>',
            ],
            PluginPrintgestionAgentalert::TYPE_PROBE => [
                'Print Gestion - Erreur rencontrée sur une sonde',
                '[Print Gestion] Erreur sur la sonde ##agent.name## (##alert.entity##)',
                '<p>La sonde <strong>##agent.name##</strong> de ##alert.entity## est en « Erreur rencontrée » depuis le ##alert.datebegin## :</p>'
                . '<ul>##FOREACHerrors##<li><strong>##error.where##</strong> : ##error.why## (depuis le ##error.since##)</li>##ENDFOREACHerrors##</ul>'
                . '<p>Une erreur se referme d\'elle-même quand sa cause disparaît ; la page de la sonde dit où, pourquoi et depuis quand, avec le détail technique.</p>'
                . '<p><a href="##agent.url##">Ouvrir la sonde dans GLPI</a></p>',
            ],
        ];
    }

    /** Version texte d'un gabarit : liens écrits « libellé : adresse », un paragraphe ou un élément de liste par ligne. */
    private static function toText(string $html): string {
        $text = (string) preg_replace('/<a href="([^"]+)">(.*?)<\/a>/', '$2 : $1', $html);
        return trim(html_entity_decode(strip_tags(str_replace(['</p>', '</li>'], "\n", $text))));
    }

    /**
     * Gabarits par défaut encore identiques à ceux d'avant le regroupement par entité : remplacés par le texte actuel
     * (une reprise par base, PluginPrintgestionSchema::lateData()). Un gabarit modifié par l'administrateur n'est pas
     * touché : ses balises d'une seule sonde donnent alors les valeurs de toutes les sondes du mail.
     *
     * @return int traductions remplacées
     */
    public static function upgradeDefaultTemplates(): int {
        global $DB;

        $current = self::getDefaultTemplates();
        $updated = 0;
        foreach (self::getPreviousDefaultTemplates() as $event => [$name, $subject, $html]) {
            if (!isset($current[$event])) {
                continue;
            }
            [, $new_subject, $new_html] = $current[$event];
            foreach ($DB->request([
                'SELECT'     => ['tr.id', 'tr.subject', 'tr.content_html'],
                'FROM'       => 'glpi_notificationtemplatetranslations AS tr',
                'INNER JOIN' => ['glpi_notificationtemplates AS t' => ['ON' => ['tr' => 'notificationtemplates_id', 't' => 'id']]],
                'WHERE'      => ['t.itemtype' => PluginPrintgestionAgentalert::class, 't.name' => $name, 't.comment' => 'Created by plugin printgestion'],
            ]) as $row) {
                if ((string) $row['subject'] !== $subject || (string) $row['content_html'] !== $html) {
                    continue;
                }
                $DB->update('glpi_notificationtemplatetranslations', [
                    'subject'      => $new_subject,
                    'content_text' => self::toText($new_html),
                    'content_html' => $new_html,
                ], ['id' => (int) $row['id']]);
                $updated++;
            }
        }
        return $updated;
    }

    /**
     * Crée, s'ils manquent, les gabarits et les notifications (INACTIVES, destinataire par défaut :
     * administrateur GLPI). Idempotent : rien n'est modifié s'ils existent.
     */
    public static function install(): void {
        global $DB;

        $itemtype = PluginPrintgestionAgentalert::class;
        $now      = $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
        foreach (self::getDefaultTemplates() as $event => [$name, $subject, $html]) {
            if (countElementsInTable('glpi_notifications', ['itemtype' => $itemtype, 'event' => $event]) > 0) {
                continue;
            }

            $existing     = $DB->request([
                'SELECT' => ['id'],
                'FROM'   => 'glpi_notificationtemplates',
                'WHERE'  => ['itemtype' => $itemtype, 'name' => $name],
                'LIMIT'  => 1,
            ])->current();
            $templates_id = is_array($existing) ? (int) $existing['id'] : 0;
            if ($templates_id <= 0) {
                $template     = new NotificationTemplate();
                $templates_id = (int) $template->add([
                    'name'     => $name,
                    'itemtype' => $itemtype,
                    'date_mod' => $now,
                    'comment'  => 'Created by plugin printgestion',
                    'css'      => '',
                ]);
                (new NotificationTemplateTranslation())->add([
                    'notificationtemplates_id' => $templates_id,
                    'language'                 => '',
                    'subject'                  => $subject,
                    'content_text'             => self::toText($html),
                    'content_html'             => $html,
                ]);
            }

            $notification     = new Notification();
            $notifications_id = (int) $notification->add([
                'name'         => $name,
                'entities_id'  => 0,
                'itemtype'     => $itemtype,
                'event'        => $event,
                'comment'      => 'Created by plugin printgestion — choisir les destinataires, activer, puis activer l\'envoi dans Configuration > Inventaire > Agent cleanup.',
                'is_recursive' => 1,
                'is_active'    => 0,
                'date_mod'     => $now,
            ]);
            (new Notification_NotificationTemplate())->add([
                'notifications_id'         => $notifications_id,
                'mode'                     => Notification_NotificationTemplate::MODE_MAIL,
                'notificationtemplates_id' => $templates_id,
            ]);
            (new NotificationTarget())->add([
                'notifications_id' => $notifications_id,
                'type'             => Notification::USER_TYPE,
                'items_id'         => Notification::GLOBAL_ADMINISTRATOR,
            ]);
        }
    }

    static function uninstall(Migration $migration) {
        global $DB;

        $itemtype = PluginPrintgestionAgentalert::class;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => $itemtype]]) as $row) {
            (new Notification())->delete(['id' => (int) $row['id']], true);
        }
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notificationtemplates', 'WHERE' => ['itemtype' => $itemtype]]) as $row) {
            (new NotificationTemplate())->delete(['id' => (int) $row['id']], true);
        }
        return true;
    }
}
