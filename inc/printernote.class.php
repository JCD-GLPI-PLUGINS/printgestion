<?php
/**
 * PluginPrintgestionPrinternote — « Commentaires » d'une imprimante : ses Notes natives de GLPI (Notepad, onglet
 * « Notes » de sa fiche), lues, ajoutées, modifiées et supprimées depuis Alertes toner et la Facturation.
 *
 * Rien n'est gardé dans le plugin : le commentaire écrit ici est une note de l'imprimante comme les autres, avec les
 * droits de GLPI (Imprimantes : « Lire les notes », « Mise à jour des notes »). Le dernier est le premier de l'onglet :
 * le plus récemment écrit ou modifié.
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

    /** Colonne « Commentaire » : caractères lus en base (balises comprises), et début montré dans la cellule. */
    const READ_MAX    = 4000;
    const PREVIEW_MAX = 60;

    public static function canRead(): bool {
        return Printer::canView() && Session::haveRight(Printer::$rightname, READNOTE);
    }

    public static function canWrite(): bool {
        return self::canRead() && Session::haveRight(Printer::$rightname, UPDATENOTE);
    }

    public static function getActionLabel(): string {
        return "<i class='ti ti-message me-1'></i>" . __('Commentaires…', 'printgestion');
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
        $item = ['key' => 'notes', 'icon' => 'ti ti-message', 'require' => 'notes_url'];
        return self::canWrite()
            ? $item + ['label' => __('Commentaires…', 'printgestion'), 'kind' => 'native',
                'action' => $itemtype . MassiveAction::CLASS_ACTION_SEPARATOR . self::ACTION]
            : $item + ['label' => __('Commentaires', 'printgestion'), 'kind' => 'link', 'field' => 'notes_url'];
    }

    // ── Colonne « Commentaire » ───────────────────────────────────────────────

    /** Dernières notes par tableau, lues une fois par affichage. */
    private static array $last = [];

    /**
     * Dernière note de chaque imprimante d'un tableau (Alertes toner, Facturation), parmi celles que l'utilisateur voit :
     * imprimante => ['date', 'author', 'content', 'count'] (contenu en HTML, coupé à READ_MAX caractères ; nombre de notes).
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
                new \Glpi\DBAL\QueryExpression("(SELECT COUNT(*) FROM `glpi_notepads` AS `every` WHERE `every`.`itemtype` = 'Printer' AND `every`.`items_id` = `n`.`items_id`) AS `nb`"),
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
                'count'   => (int) $row['nb'],
            ];
        }
        return self::$last[$itemtype];
    }

    /**
     * Cellule « Commentaire » : le dernier (date, auteur, début du texte, le reste en bulle) et leur nombre ; tout en clair
     * à l'export. Pour qui peut écrire, un clic ouvre la fenêtre du clic droit (data-pg-ctx-run, PluginPrintgestionContextmenu).
     */
    public static function renderCell(string $itemtype, int $printers_id): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $note = self::lastNotes($itemtype)[$printers_id] ?? null;
        $html = (int) Search::$output_type === Search::HTML_OUTPUT;
        $edit = $html && $printers_id > 0 && self::canWrite();
        if ($note === null) {
            // Jamais vide : GLPI écrirait à la place la valeur brute, le numéro de l'imprimante.
            if ($edit) {
                $add = $esc(__('Ajouter un commentaire', 'printgestion'));
                return "<button type='button' class='btn btn-sm btn-icon btn-ghost-secondary' data-pg-ctx-run='notes' title='{$add}' aria-label='{$add}'><i class='ti ti-message-plus'></i></button>";
            }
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
        $count = $note['count'] > 1
            ? " <span class='badge bg-secondary-lt' title='" . $esc(sprintf(__('%d commentaires', 'printgestion'), $note['count'])) . "'>" . $note['count'] . '</span>'
            : '';
        $body  = "<i class='ti ti-message me-1'></i>" . $esc($head) . $count . "<br><span class='text-muted small'>" . $esc($start) . '</span>';
        $tip   = " data-bs-toggle='tooltip' data-bs-trigger='hover' data-bs-placement='left' title='" . $esc($text) . "'";
        return $edit
            ? "<button type='button' class='pg-comment' data-pg-ctx-run='notes'{$tip}>{$body}</button>"
            : "<span class='pg-comment'{$tip}>{$body}</span>";
    }

    private static function authorOf(array $row): string {
        return (int) ($row['users_id'] ?? 0) > 0
            ? formatUserName((int) $row['users_id'], (string) $row['login'], (string) $row['realname'], (string) $row['firstname'])
            : __('Auteur inconnu', 'printgestion');
    }

    // ── Fenêtre « Commentaires… » ─────────────────────────────────────────────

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
     * Contenu de la fenêtre : où en sont les toners choisis, les derniers commentaires (chacun à modifier ou à supprimer),
     * un champ et un bouton pour en ajouter un. Plusieurs imprimantes : le champ seul, le même pour chacune.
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
                __('Le même commentaire sera ajouté à chacune des %d imprimantes choisies.', 'printgestion'),
                count($lines)
            )) . '</p>';
        }
        echo "<textarea class='form-control mb-2' name='pg_note' rows='3' required maxlength='" . self::TEXT_MAX . "' aria-label='"
            . $esc(__('Nouveau commentaire', 'printgestion')) . "' placeholder='" . $esc(__('Nouveau commentaire : client rappelé, cartouche en stock chez lui…', 'printgestion')) . "'></textarea></div>";
        echo Html::submit(__('Ajouter le commentaire', 'printgestion'), ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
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

    /**
     * Texte d'une note faite de simples paragraphes, tel qu'il se retape dans un champ ; null si elle a une mise en forme
     * (gras, image, liste, écrite dans l'éditeur de GLPI) ou dépasse TEXT_MAX : un champ simple la lui ferait perdre.
     */
    public static function plainText(string $html): ?string {
        $text = (string) preg_replace(['~</p>\s*<p>~i', '~</?p>~i', '~<br\s*/?>\r?\n?~i'], ["\n\n", '', "\n"], trim($html));
        if (str_contains($text, '<')) {
            return null;
        }
        $text = trim(html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return mb_strlen($text) <= self::TEXT_MAX ? $text : null;
    }

    /** Une note telle que l'éditeur de GLPI l'enregistre : du HTML, le texte saisi y entre échappé. */
    private static function toHtml(string $text): string {
        return '<p>' . nl2br(htmlspecialchars($text, ENT_QUOTES, 'UTF-8'), false) . '</p>';
    }

    /** Boutons « Modifier » et « Supprimer » d'un commentaire, et ce qu'ils ouvrent sous lui. */
    private static function renderNoteActions(array $note, int $printers_id): array {
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id     = (int) $note['id'];
        $button = static fn(string $target, string $icon, string $label): string => "<button type='button' class='btn btn-sm btn-icon btn-ghost-secondary' data-bs-toggle='collapse' data-bs-target='{$target}' aria-expanded='false' title='"
            . $esc($label) . "' aria-label='" . $esc($label) . "'><i class='ti {$icon}'></i></button>";
        $submit = static fn(string $action, string $label, string $class): string => "<button type='submit' name='pg_note_do' value='{$action}:{$id}' formnovalidate class='btn btn-sm {$class}'>" . $esc($label) . '</button>';
        $text   = self::plainText((string) $note['content']);
        $edit   = __('Modifier', 'printgestion');

        $buttons = $text !== null
            ? $button(".pg-note-{$id}", 'ti-pencil', $edit)
            : "<a class='btn btn-sm btn-icon btn-ghost-secondary' href='" . $esc(self::getTabURL($printers_id)) . "' title='" . $esc(__('Commentaire avec une mise en forme : à modifier dans l\'onglet Notes de la fiche', 'printgestion'))
                . "' aria-label='" . $esc($edit) . "'><i class='ti ti-external-link'></i></a>";
        $buttons .= $button("#pg-note-delete-{$id}", 'ti-trash', __('Supprimer', 'printgestion'));

        // Lu avec le commentaire : s'il change entre-temps, rien n'est écrasé.
        $panels = "<input type='hidden' name='pg_note_seen[{$id}]' value='" . $esc($note['date']) . "'>";
        if ($text !== null) {
            $panels .= "<div class='collapse pg-note-{$id}'><textarea class='form-control my-2' name='pg_note_edit[{$id}]' rows='3' maxlength='" . self::TEXT_MAX . "' aria-label='" . $esc($edit) . "'>"
                . $esc($text) . '</textarea>' . $submit('update', __('Enregistrer', 'printgestion'), 'btn-primary') . '</div>';
        }
        $panels .= "<div class='collapse' id='pg-note-delete-{$id}'><div class='d-flex align-items-center gap-2 mt-2'><span class='small'>" . $esc(__('Supprimer ce commentaire ?', 'printgestion')) . '</span>'
            . $submit('delete', __('Supprimer', 'printgestion'), 'btn-outline-danger') . '</div></div>';
        return [$buttons, $panels];
    }

    /** Les derniers commentaires, avec leur mise en forme ; au-delà, le lien vers l'onglet de la fiche. */
    private static function renderNotes(int $printers_id): string {
        global $DB;

        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $notes = iterator_to_array($DB->request([
            'SELECT'    => ['n.id AS id', 'n.date_mod AS date', 'n.content AS content', 'u.id AS users_id', 'u.name AS login', 'u.realname AS realname', 'u.firstname AS firstname'],
            'FROM'      => 'glpi_notepads AS n',
            'LEFT JOIN' => ['glpi_users AS u' => ['ON' => ['n' => 'users_id_lastupdater', 'u' => 'id']]],
            'WHERE'     => ['n.itemtype' => Printer::class, 'n.items_id' => $printers_id],
            'ORDER'     => ['n.date_mod DESC', 'n.id DESC'],
            'LIMIT'     => self::SHOWN + 1,
        ]), false);
        if ($notes === []) {
            return "<p class='text-muted small'>" . $esc(__('Aucun commentaire pour cette imprimante.', 'printgestion')) . '</p>';
        }
        $html = "<div class='mb-2' style='max-height:40vh;overflow:auto'>";
        foreach (array_slice($notes, 0, self::SHOWN) as $note) {
            [$buttons, $panels] = self::renderNoteActions($note, $printers_id);
            $html .= "<div class='border rounded p-2 mb-2'><div class='d-flex align-items-center text-muted small'><span class='me-auto'><i class='ti ti-message me-1'></i>"
                . $esc(Html::convDateTime($note['date']) . ' — ' . self::authorOf($note)) . '</span>' . $buttons . '</div>'
                . "<div class='collapse show pg-note-" . (int) $note['id'] . "'><div class='rich_text_container'>" . \Glpi\RichText\RichText::getSafeHtml((string) $note['content']) . '</div></div>'
                . $panels . '</div>';
        }
        $html .= '</div>';
        return count($notes) > self::SHOWN
            ? $html . "<p class='small'><a href='" . $esc(self::getTabURL($printers_id)) . "'>" . $esc(__('Tous les commentaires de l\'imprimante (onglet Notes de sa fiche)', 'printgestion')) . '</a></p>'
            : $html;
    }

    /**
     * « Ajouter le commentaire » : une seule note par imprimante, même si plusieurs de ses lignes sont choisies. Droits et accès
     * à chaque imprimante revérifiés, puis ceux de GLPI sur la note.
     *
     * Toutes les notes sont écrites avant le compte rendu : au bout de 5 s, itemDone() recharge la page et GLPI rejoue
     * les lignes pas encore comptées. Les réussites sont donc comptées en premier, d'un seul coup.
     */
    public static function process(MassiveAction $ma, string $itemtype, array $ids): void {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $ids  = array_values(array_map('intval', $ids));
        if (preg_match('/^(update|delete):(\d+)$/D', (string) ($ma->getInput()['pg_note_do'] ?? ''), $wanted) === 1) {
            self::change($ma, $itemtype, $ids, $wanted[1], (int) $wanted[2]);
            return;
        }
        $text = mb_substr(trim((string) ($ma->getInput()['pg_note'] ?? '')), 0, self::TEXT_MAX);
        if ($text === '') {
            $ma->addMessage($esc(__('Commentaire vide : rien n\'a été ajouté.', 'printgestion')));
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
                'content'  => self::toHtml($text),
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
        // Une seule imprimante : le « Opération réalisée avec succès » de GLPI suffit. Jamais addMessage() pour une réussite :
        // GLPI l'afficherait en « Erreur ».
        if ($added > 1) {
            Session::addMessageAfterRedirect($esc(sprintf(__('Commentaire ajouté à %d imprimantes.', 'printgestion'), $added)), false, INFO);
        }
        foreach ([MassiveAction::ACTION_OK, MassiveAction::ACTION_KO, MassiveAction::ACTION_NORIGHT] as $result) {
            // Ligne absente de $done : autre client, ligne de client sans imprimante, ou droit manquant.
            $lines = array_values(array_filter($ids, static fn(int $id): bool => ($done[$id] ?? MassiveAction::ACTION_NORIGHT) === $result));
            if ($lines !== []) {
                $ma->itemDone($itemtype, $lines, $result);
            }
        }
    }

    /**
     * « Enregistrer » ou « Supprimer » un commentaire de l'imprimante choisie. Refusé s'il est à une autre imprimante, s'il a
     * changé depuis l'ouverture de la fenêtre, ou si l'enregistrer ferait perdre sa mise en forme.
     */
    private static function change(MassiveAction $ma, string $itemtype, array $ids, string $action, int $notes_id): void {
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $input = $ma->getInput();
        $lines = self::linesByPrinter($itemtype, $ids);
        $note  = new Notepad();
        $printers_id = count($lines) === 1 ? (int) array_key_first($lines) : 0;
        if ($printers_id <= 0 || !self::canWrite() || !PluginPrintgestionSecurity::canAccessPrinter($printers_id)) {
            $ma->itemDone($itemtype, $ids, MassiveAction::ACTION_NORIGHT);
            return;
        }
        $text  = mb_substr(trim((string) ($input['pg_note_edit'][$notes_id] ?? '')), 0, self::TEXT_MAX);
        $error = match (true) {
            !$note->getFromDB($notes_id) || $note->fields['itemtype'] !== Printer::class || (int) $note->fields['items_id'] !== $printers_id
                => __('Ce commentaire n\'existe plus sur cette imprimante.', 'printgestion'),
            (string) ($input['pg_note_seen'][$notes_id] ?? '') !== (string) $note->fields['date_mod']
                => __('Ce commentaire a été modifié entre-temps par quelqu\'un d\'autre : rien n\'a été changé, relisez-le d\'abord.', 'printgestion'),
            $action === 'update' && self::plainText((string) $note->fields['content']) === null
                => __('Ce commentaire a une mise en forme : modifiez-le dans l\'onglet Notes de la fiche.', 'printgestion'),
            $action === 'update' && $text === ''
                => __('Commentaire vide : rien n\'a été changé. Pour l\'enlever, utilisez « Supprimer ».', 'printgestion'),
            default => '',
        };
        if ($error !== '') {
            $ma->addMessage($esc($error));
            $ma->itemDone($itemtype, $ids, MassiveAction::ACTION_KO);
            return;
        }
        if (!$note->can($notes_id, $action === 'update' ? UPDATE : PURGE)) {
            $ma->itemDone($itemtype, $ids, MassiveAction::ACTION_NORIGHT);
            return;
        }
        // « Visible depuis un ticket » : redonné, GLPI l'éteint quand il manque.
        $done = $action === 'update'
            ? $note->update(['id' => $notes_id, 'content' => self::toHtml($text), 'visible_from_ticket' => (int) ($note->fields['visible_from_ticket'] ?? 0)])
            : $note->delete(['id' => $notes_id], true);
        $ma->itemDone($itemtype, $ids, $done ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
    }
}
