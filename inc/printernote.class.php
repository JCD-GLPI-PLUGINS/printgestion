<?php
/**
 * PluginPrintgestionPrinternote — les Notes natives de GLPI d'une imprimante (Notepad, onglet « Notes » de sa fiche),
 * lues et complétées depuis Alertes toner et la Facturation.
 *
 * Rien n'est gardé dans le plugin : la note écrite ici est une note de l'imprimante comme les autres, avec les droits de
 * GLPI (Imprimantes : « Lire les notes », « Mise à jour des notes »). La dernière note est la première de l'onglet :
 * la plus récemment écrite ou modifiée.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrinternote {

    /** Action de masse des deux tableaux. */
    const ACTION = 'pg_note';

    /** Notes montrées dans la fenêtre ; les autres sont sur la fiche. */
    const SHOWN = 5;

    const TEXT_MAX = 5000;

    /** Colonne « Dernière note » : caractères lus en base (balises comprises), et début montré dans la cellule. */
    const READ_MAX    = 4000;
    const PREVIEW_MAX = 60;

    public static function canRead(): bool {
        return Printer::canView() && Session::haveRight(Printer::$rightname, READNOTE);
    }

    public static function canWrite(): bool {
        return self::canRead() && Session::haveRight(Printer::$rightname, UPDATENOTE);
    }

    public static function getActionLabel(): string {
        return "<i class='ti ti-notes me-1'></i>" . __('Notes de l\'imprimante…', 'printgestion');
    }

    /** Onglet « Notes » de la fiche ; vide sans le droit de les lire. */
    public static function getTabURL(int $printers_id): string {
        return $printers_id > 0 && self::canRead()
            ? Printer::getFormURLWithID($printers_id) . '&forcetab=' . urlencode('Notepad$1')
            : '';
    }

    /**
     * Entrée du clic droit, la même dans les deux tableaux : la fenêtre pour qui peut écrire, l'onglet « Notes » de la
     * fiche pour qui peut seulement lire, rien sinon. notes_url vide (ligne sans imprimante) : entrée absente.
     */
    public static function getMenuItem(string $itemtype): ?array {
        if (!self::canRead()) {
            return null;
        }
        $item = ['key' => 'notes', 'icon' => 'ti ti-notes', 'require' => 'notes_url'];
        return self::canWrite()
            ? $item + ['label' => __('Notes de l\'imprimante…', 'printgestion'), 'kind' => 'native',
                'action' => $itemtype . MassiveAction::CLASS_ACTION_SEPARATOR . self::ACTION]
            : $item + ['label' => __('Notes de l\'imprimante', 'printgestion'), 'kind' => 'link', 'field' => 'notes_url'];
    }

    // ── Colonne « Dernière note » ─────────────────────────────────────────────

    /** Dernières notes par tableau, lues une fois par affichage. */
    private static array $last = [];

    /**
     * Dernière note de chaque imprimante d'un tableau (Alertes toner, Facturation), parmi celles que l'utilisateur voit :
     * imprimante => ['date', 'author', 'content'] (contenu en HTML, coupé à READ_MAX caractères).
     */
    public static function lastNotes(string $itemtype): array {
        global $DB;

        if (isset(self::$last[$itemtype]) || !self::canRead()) {
            return self::$last[$itemtype] ?? [];
        }
        self::$last[$itemtype] = [];
        $table = $itemtype::getTable();
        $scope = getEntitiesRestrictCriteria($table, '', '', false);
        if ($itemtype === 'PluginPrintgestionBillingview') {
            $scope['users_id'] = (int) Session::getLoginUserID();
        }
        foreach ($DB->request([
            'SELECT'     => [
                'n.items_id AS printers_id', 'n.date_mod AS date', 'u.id AS users_id', 'u.name AS login', 'u.realname AS realname',
                'u.firstname AS firstname', new \Glpi\DBAL\QueryExpression('SUBSTRING(`n`.`content`, 1, ' . self::READ_MAX . ') AS `content`'),
            ],
            'FROM'       => 'glpi_notepads AS n',
            'INNER JOIN' => ['glpi_printers AS p' => ['ON' => ['n' => 'items_id', 'p' => 'id']]],
            'LEFT JOIN'  => [
                'glpi_users AS u'        => ['ON' => ['n' => 'users_id_lastupdater', 'u' => 'id']],
                // Aucune note plus récente : seule la dernière de chaque imprimante est lue.
                'glpi_notepads AS newer' => ['ON' => ['n' => 'items_id', 'newer' => 'items_id', ['AND' => [
                    'newer.itemtype' => Printer::class,
                    new \Glpi\DBAL\QueryExpression('(`newer`.`date_mod` > `n`.`date_mod` OR (`newer`.`date_mod` = `n`.`date_mod` AND `newer`.`id` > `n`.`id`))'),
                ]]]],
            ],
            'WHERE'      => array_merge([
                'n.itemtype' => Printer::class,
                'newer.id'   => null,
                'n.items_id' => new \Glpi\DBAL\QuerySubQuery(['SELECT' => 'printers_id', 'FROM' => $table, 'WHERE' => $scope]),
            ], PluginPrintgestionSecurity::getPrinterCriteria('p')),
            'ORDER'      => ['n.date_mod DESC', 'n.id DESC'],
        ]) as $row) {
            // Une note sans date (reprise d'un ancien GLPI) n'écarte pas les autres : la première lue est la bonne.
            self::$last[$itemtype][(int) $row['printers_id']] ??= [
                'date'    => (string) $row['date'],
                'author'  => self::authorOf($row),
                'content' => (string) $row['content'],
            ];
        }
        return self::$last[$itemtype];
    }

    /** Cellule « Dernière note » : date, auteur et début du texte, le texte complet en bulle ; tout en clair à l'export. */
    public static function renderCell(string $itemtype, int $printers_id): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $note = self::lastNotes($itemtype)[$printers_id] ?? null;
        $html = (int) Search::$output_type === Search::HTML_OUTPUT;
        if ($note === null) {
            // Jamais vide : GLPI écrirait à la place la valeur brute, le numéro de l'imprimante.
            return $html ? "<span class='text-muted'>—</span>" : '—';
        }
        $head = Html::convDate(substr($note['date'], 0, 10)) . ' — ' . $note['author'];
        // Paragraphes et retours à la ligne gardés, liens et gras réduits à leur texte.
        $text = trim(\Glpi\RichText\RichText::getTextFromHtml($note['content'], true, true, false, true))
            . (mb_strlen($note['content']) >= self::READ_MAX ? ' […]' : '');
        $line = trim((string) preg_replace('/\s+/u', ' ', $text));
        if (!$html) {
            return $esc($head . ' : ' . $line);
        }
        $start = mb_strlen($line) > self::PREVIEW_MAX ? rtrim(mb_substr($line, 0, self::PREVIEW_MAX)) . '…' : $line;
        return "<span class='d-inline-block' style='cursor:help;min-width:11rem' data-bs-toggle='tooltip' data-bs-placement='left' title='" . $esc($text) . "'>"
            . "<i class='ti ti-notes me-1'></i>" . $esc($head) . "<br><span class='text-muted small'>" . $esc($start) . '</span></span>';
    }

    private static function authorOf(array $row): string {
        return (int) ($row['users_id'] ?? 0) > 0
            ? formatUserName((int) $row['users_id'], (string) $row['login'], (string) $row['realname'], (string) $row['firstname'])
            : __('Auteur inconnu', 'printgestion');
    }

    // ── Fenêtre « Notes de l'imprimante… » ────────────────────────────────────

    /** Lignes choisies d'un tableau, par imprimante : imprimante => [ligne => toner] ; en Facturation, les siennes seulement. */
    private static function linesByPrinter(string $itemtype, array $ids): array {
        global $DB;

        $billing = $itemtype === 'PluginPrintgestionBillingview';
        $where   = ['id' => array_values(array_map('intval', $ids))];
        if ($where['id'] === []) {
            return [];
        }
        if ($billing) {
            $where['users_id'] = (int) Session::getLoginUserID();
        }
        $out = [];
        foreach ($DB->request([
            'SELECT' => $billing ? ['id', 'printers_id'] : ['id', 'printers_id', 'toner_property'],
            'FROM'   => $itemtype::getTable(),
            'WHERE'  => $where,
        ]) as $row) {
            $out[(int) $row['printers_id']][(int) $row['id']] = (string) ($row['toner_property'] ?? '');
        }
        return $out;
    }

    /**
     * Contenu de la fenêtre : où en sont les toners choisis, les dernières notes, un champ et un bouton. Plusieurs
     * imprimantes : le champ seul, la même note sera ajoutée à chacune.
     */
    public static function showForm(MassiveAction $ma, string $itemtype): bool {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $lines = array_filter(
            self::linesByPrinter($itemtype, $ma->getItems()[$itemtype] ?? []),
            static fn(int $printers_id): bool => PluginPrintgestionSecurity::canAccessPrinter($printers_id),
            ARRAY_FILTER_USE_KEY
        );
        if (!self::canWrite() || $lines === []) {
            echo "<p class='text-muted'>" . $esc(__('Aucune imprimante accessible dans les lignes choisies.', 'printgestion')) . '</p>';
            return true;
        }
        echo "<div class='text-start'>";
        if (count($lines) === 1) {
            $printers_id = (int) array_key_first($lines);
            $printer     = new Printer();
            $printer->getFromDB($printers_id);
            echo "<div class='mb-2'><i class='ti ti-printer me-1'></i><strong>" . $esc($printer->fields['name'] ?? '') . '</strong></div>'
                . self::renderTonerDates($printer, array_values(array_unique(array_filter($lines[$printers_id], 'strlen'))))
                . self::renderNotes($printers_id);
        } else {
            echo "<p class='text-muted small'>" . $esc(sprintf(
                __('La même note sera ajoutée à chacune des %d imprimantes choisies.', 'printgestion'),
                count($lines)
            )) . '</p>';
        }
        echo "<textarea class='form-control mb-2' name='pg_note' rows='3' required maxlength='" . self::TEXT_MAX . "' aria-label='"
            . $esc(__('Nouvelle note', 'printgestion')) . "' placeholder='" . $esc(__('Nouvelle note : client rappelé, cartouche en stock chez lui…', 'printgestion')) . "'></textarea></div>";
        echo Html::submit(__('Ajouter la note', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
        return true;
    }

    /**
     * Dernière commande et dernier changement de chaque toner choisi (Alertes toner). Données de l'entité actuelle de
     * l'imprimante : après un transfert, celles de l'ancien client ne se montrent pas.
     */
    private static function renderTonerDates(Printer $printer, array $properties): string {
        global $DB;

        if ($properties === []) {
            return '';
        }
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $where  = ['printers_id' => $printer->getID(), 'toner_property' => $properties, 'entities_id' => (int) $printer->fields['entities_id']];
        $orders = [];
        $poses  = [];
        foreach ($DB->request([
            'SELECT' => ['toner_property', 'date_alert', 'date_installed', 'statut'],
            'FROM'   => PluginPrintgestionExpedition::getTable(),
            'WHERE'  => $where + ['NOT' => ['statut' => PluginPrintgestionExpedition::STATUS_CANCELLED]],
            'ORDER'  => ['date_alert DESC', 'id DESC'],
        ]) as $row) {
            $property = (string) $row['toner_property'];
            if ((string) $row['date_alert'] !== '') {
                $orders[$property] ??= $row;
            }
            if ($row['statut'] === PluginPrintgestionExpedition::STATUS_INSTALLED) {
                $poses[$property] = max($poses[$property] ?? '', (string) $row['date_installed']);
            }
        }
        foreach ($DB->request([
            'SELECT' => ['toner_property', 'date_install'],
            'FROM'   => PluginPrintgestionCartridgehistory::getTable(),
            'WHERE'  => $where + ['is_detected' => 1],
        ]) as $row) {
            $poses[(string) $row['toner_property']] = max($poses[(string) $row['toner_property']] ?? '', (string) $row['date_install']);
        }
        $html = '';
        foreach ($properties as $property) {
            $order = $orders[$property] ?? null;
            $pose  = $poses[$property] ?? '';
            $html .= "<div class='small mb-1'><strong>" . $esc(PluginPrintgestionManualreading::labelFor($property)) . '</strong> — '
                . $esc(sprintf(__('Dernière commande : %s', 'printgestion'), $order === null
                    ? __('aucune dans GLPI', 'printgestion')
                    : Html::convDate(substr((string) $order['date_alert'], 0, 10)) . ' (' . PluginPrintgestionExpedition::getStatusLabel((string) $order['statut']) . ')'))
                . ' · '
                . $esc(sprintf(__('Dernier changement de cartouche : %s', 'printgestion'), $pose === ''
                    ? __('aucun constaté', 'printgestion')
                    : Html::convDate(substr($pose, 0, 10))))
                . '</div>';
        }
        return $html . "<hr class='my-2'>";
    }

    /** Les dernières notes, avec leur mise en forme ; au-delà, le lien vers l'onglet de la fiche. */
    private static function renderNotes(int $printers_id): string {
        global $DB;

        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $notes = iterator_to_array($DB->request([
            'SELECT'    => ['n.date_mod AS date', 'n.content AS content', 'u.id AS users_id', 'u.name AS login', 'u.realname AS realname', 'u.firstname AS firstname'],
            'FROM'      => 'glpi_notepads AS n',
            'LEFT JOIN' => ['glpi_users AS u' => ['ON' => ['n' => 'users_id_lastupdater', 'u' => 'id']]],
            'WHERE'     => ['n.itemtype' => Printer::class, 'n.items_id' => $printers_id],
            'ORDER'     => ['n.date_mod DESC', 'n.id DESC'],
            'LIMIT'     => self::SHOWN + 1,
        ]), false);
        if ($notes === []) {
            return "<p class='text-muted small'>" . $esc(__('Aucune note pour cette imprimante.', 'printgestion')) . '</p>';
        }
        $html = "<div class='mb-2' style='max-height:40vh;overflow:auto'>";
        foreach (array_slice($notes, 0, self::SHOWN) as $note) {
            $html .= "<div class='border rounded p-2 mb-2'><div class='text-muted small'><i class='ti ti-notes me-1'></i>"
                . $esc(Html::convDateTime($note['date']) . ' — ' . self::authorOf($note)) . '</div>'
                . "<div class='rich_text_container'>" . \Glpi\RichText\RichText::getSafeHtml((string) $note['content']) . '</div></div>';
        }
        $html .= '</div>';
        return count($notes) > self::SHOWN
            ? $html . "<p class='small'><a href='" . $esc(self::getTabURL($printers_id)) . "'>" . $esc(__('Toutes les notes de l\'imprimante', 'printgestion')) . '</a></p>'
            : $html;
    }

    /**
     * « Ajouter la note » : une seule note par imprimante, même si plusieurs de ses lignes sont choisies. Droits et accès
     * à chaque imprimante revérifiés, puis ceux de GLPI sur la note.
     *
     * Toutes les notes sont écrites avant le compte rendu : au bout de 5 s, itemDone() recharge la page et GLPI rejoue
     * les lignes pas encore comptées. Les réussites sont donc comptées en premier, d'un seul coup.
     */
    public static function process(MassiveAction $ma, string $itemtype, array $ids): void {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ids  = array_values(array_map('intval', $ids));
        $text = mb_substr(trim((string) ($ma->getInput()['pg_note'] ?? '')), 0, self::TEXT_MAX);
        if ($text === '') {
            $ma->addMessage($esc(__('Note vide : rien n\'a été ajouté.', 'printgestion')));
            $ma->itemDone($itemtype, $ids, MassiveAction::ACTION_KO);
            return;
        }
        $done  = [];
        $added = 0;
        foreach (self::linesByPrinter($itemtype, $ids) as $printers_id => $lines) {
            $note  = new Notepad();
            $input = [
                'itemtype' => Printer::class,
                'items_id' => $printers_id,
                // Une note est du HTML : le texte saisi y entre échappé.
                'content'  => '<p>' . nl2br($esc($text), false) . '</p>',
            ];
            if (!self::canWrite() || !PluginPrintgestionSecurity::canAccessPrinter($printers_id) || !$note->can(-1, CREATE, $input)) {
                continue;
            }
            $ok     = (bool) $note->add($input);
            $added += $ok ? 1 : 0;
            foreach (array_keys($lines) as $id) {
                $done[$id] = $ok ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO;
            }
        }
        if ($added > 0) {
            $ma->addMessage($esc(sprintf(_n('Note ajoutée à %d imprimante.', 'Note ajoutée à %d imprimantes.', $added, 'printgestion'), $added)));
        }
        foreach ([MassiveAction::ACTION_OK, MassiveAction::ACTION_KO, MassiveAction::ACTION_NORIGHT] as $result) {
            // Ligne absente de $done : autre client, ligne de client sans imprimante, ou droit manquant.
            $lines = array_values(array_filter($ids, static fn(int $id): bool => ($done[$id] ?? MassiveAction::ACTION_NORIGHT) === $result));
            if ($lines !== []) {
                $ma->itemDone($itemtype, $lines, $result);
            }
        }
    }
}
