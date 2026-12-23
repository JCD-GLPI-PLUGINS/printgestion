<?php
/**
 * PluginPrintgestionUi — fragments d'interface partagés par les écrans du plugin.
 *
 * statsBar() : la barre de vignettes chiffrées. Un seul `card` Tabler (celui de
 * GLPI, aucun CSS maison), une vignette par indicateur séparée par un `vr` —
 * exactement le rendu des barres de stats des plugins gestion et rp, pour que
 * les trois plugins se lisent de la même façon. La rangée de grosses cartes
 * pleines qu'elle remplace poussait les tableaux sous la ligne de flottaison.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionUi {

    // ── Deux publics, deux niveaux d'information ─────────────────────────────
    // Le technicien voit l'état et l'action, rien d'autre : les détails techniques (commandes, propriétés,
    // chemins de menu, noms de règles, versions) sont ABSENTS de sa page, pas repliés. L'administrateur (droit
    // de configuration du plugin) les a derrière un chevron fermé par défaut ou un bouton « i ». Tout élément
    // réservé porte data-pg-admin : le harnais vérifie qu'aucun n'arrive jusqu'à un compte technicien.

    /** Administrateur du plugin : droit de configuration. */
    public static function isAdmin(): bool {
        return Session::haveRight('plugin_printgestion_config', READ);
    }

    /**
     * Ligne d'état colorée, texte brut. $details_html : détail replié derrière un chevron fermé, rendu pour
     * l'administrateur seulement (absent de la page sinon). $hint : bulle d'aide, pour tout le monde.
     *
     * @param string $level ok, warning, error ou info
     */
    /**
     * Écran sans rien à montrer : une phrase qui dit par quoi commencer, et les liens pour y aller. Jamais un tableau
     * vide sans explication : pendant la première heure d'un nouvel utilisateur, l'écran vide est le produit.
     *
     * @param array $links [libellé => URL]
     */
    public static function emptyState(string $text, array $links = []): string {
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = "<div class='alert alert-info d-flex align-items-start gap-2 mb-3' data-pg-empty='1'><i class='ti ti-info-circle fs-2 mt-1'></i><div>" . $esc($text);
        if (!empty($links)) {
            $html .= "<div class='mt-2 d-flex flex-wrap gap-2'>";
            foreach ($links as $label => $url) {
                $html .= "<a class='btn btn-sm btn-outline-primary' href='" . $esc($url) . "'>" . $esc($label) . "</a>";
            }
            $html .= "</div>";
        }
        return $html . "</div></div>";
    }

    /**
     * Repli ouvrable par tous les profils, contrairement a adminDetails() et au chevron de statusLine().
     *
     * Ce qui se replie ici n'est pas un detail technique reserve a l'administrateur : c'est le geste d'appoint que
     * le technicien fera s'il se trouve devant la machine. Il doit pouvoir l'ouvrir. <details> natif : ni JavaScript,
     * ni classe Bootstrap a tenir a jour.
     */
    public static function foldedNote(string $label, string $html): string {
        if ($html === '') {
            return '';
        }
        return "<details class='mt-2'><summary class='text-muted' style='cursor:pointer'>"
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</summary>"
            . "<div class='border rounded p-3 my-2'>{$html}</div></details>";
    }

    // ── Listes d'objets GLPI : le gabarit natif ──────────────────────────────
    //
    // Les lignes de ces listes sont de vrais objets GLPI : Agent, Printer, raccordements. Le tableau, ses cases et sa
    // barre d'actions massives sont ceux du cœur (components/datatable.html.twig, l'appel de Certificate_Item) :
    // GLPI déduit l'itemtype du nom des cases et n'offre que les actions permises par les droits de l'utilisateur.
    // Le plugin n'y ajoute que deux gestes, par la classe pg-datatable (printgestion.css et printgestion.js) : la
    // barre reste cachée tant que rien n'est coché — GLPI déduit l'itemtype DES CASES COCHÉES, un menu ouvert sans
    // sélection serait vide — et toute la ligne ouvre la page de son premier lien.

    /**
     * Liste rendue par le gabarit natif.
     *
     * @param array       $columns    clé => libellé, dans l'ordre d'affichage
     * @param array       $entries    lignes : une valeur par clé de colonne ; 'itemtype' et 'id' pour la case à cocher
     * @param array       $formatters clé => formateur du gabarit (raw_html pour du HTML déjà échappé par l'appelant)
     * @param string|null $massive    itemtype des actions massives ; null : pas de cases
     * @param bool        $can_edit   droit de modification sur cet itemtype
     * @param array       $options    options natives du gabarit, transmises telles quelles : datatable_id (id du
     *                                <table>, pour un script qui le retrouve), no_header (pas de ligne d'en-tête),
     *                                super_header, row_class (classe de toutes les lignes), datatable_aria_label ;
     *                                table_class : classes ajoutées au <table> (ex. card-table dans une carte).
     *                                Par ligne, le gabarit lit aussi entry['row_class'] et entry['<colonne>_colspan'].
     */
    public static function datatable(array $columns, array $entries, array $formatters = [], ?string $massive = null, bool $can_edit = false, array $options = []): string {
        $massive_on = $massive !== null && $can_edit && !empty($entries);
        if ($massive_on) {
            // getMassiveActionCheckBox() et le menu relisent cette sélection de session : gardée d'une page à
            // l'autre, elle proposait des actions sur des lignes qu'on n'avait pas cochées ici.
            unset($_SESSION['glpimassiveactionselected'][$massive]);
        }
        $allowed = array_intersect_key($options, array_flip(['datatable_id', 'no_header', 'super_header', 'row_class', 'datatable_aria_label']));
        return \Glpi\Application\View\TemplateRenderer::getInstance()->render('components/datatable.html.twig', $allowed + [
            'is_tab'              => true,
            'nofilter'            => true,
            'nosort'              => true,
            'container_class'     => 'pg-datatable',
            'table_class_style'   => trim('table-sm table-hover align-middle mb-0 ' . (string) ($options['table_class'] ?? '')),
            'columns'             => $columns,
            'formatters'          => $formatters,
            'entries'             => $entries,
            'total_number'        => count($entries),
            'filtered_number'     => count($entries),
            'showmassiveactions'  => $massive_on,
            'massiveactionparams' => [
                'num_displayed' => count($entries),
                'container'     => 'mass' . str_replace('\\', '', (string) $massive) . mt_rand(),
            ],
        ]);
    }

    /**
     * Ligne d'état, avec son détail replié pour l'administrateur. $open : détail déjà déplié (retour d'une action
     * faite dans ce détail, pour ne pas le rouvrir à chaque fois).
     */
    public static function statusLine(string $level, string $text, string $details_html = '', bool $open = false, string $hint = ''): string {
        $styles = [
            'ok'      => ['ti-circle-check', 'text-success'],
            'warning' => ['ti-alert-triangle', 'text-warning'],
            'error'   => ['ti-alert-octagon', 'text-danger'],
            'info'    => ['ti-info-circle', 'text-info'],
        ];
        [$icon, $color] = $styles[$level] ?? $styles['info'];
        $details = $details_html !== '' && self::isAdmin();
        $id      = 'pg-detail-' . bin2hex(random_bytes(5));
        $out     = "<div class='d-flex align-items-center gap-2 py-1'" . ($details ? " data-pg-toggle='1'" : '') . "><i class='ti {$icon} {$color} fs-2'></i>"
            . "<span class='fw-bold'>" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "</span>" . self::hint($hint);
        if ($details) {
            $out .= self::chevron($id, $open);
        }
        $out .= "</div>";
        if ($details) {
            $out .= "<div class='collapse" . ($open ? ' show' : '') . "' id='{$id}' data-pg-admin='1'><div class='border rounded p-3 my-2'>{$details_html}</div></div>";
        }
        return $out;
    }

    /** Menus de gauche ouverts : false quand la page n'a qu'une partie (contenu rendu sans menu). */
    private static array $side = [];

    /**
     * Menu à gauche d'une page qui a plusieurs parties : le rendu et l'identifiant des onglets des fiches de GLPI, donc
     * ses couleurs dans tous les thèmes. Chaque entrée est un lien : seule la partie demandée est calculée, et son
     * adresse se garde ou s'envoie. Une seule entrée : pas de menu. Se referme par sideEnd().
     *
     * @param array $items clé => ['label' => court, 'icon' => 'ti …', 'url' => '' si pas encore ouvrable,
     *                     'title' => libellé complet, 'count' => nombre (0 : rien), 'level' => ok|warning|error|busy]
     */
    public static function sideStart(array $items, string $active): void {
        self::$side[] = count($items) > 1;
        if (count($items) < 2) {
            return;
        }
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $marks = [
            'ok'      => "<i class='ti ti-circle-check text-success ms-2'></i>",
            'warning' => "<i class='ti ti-alert-triangle text-warning ms-2'></i>",
            'error'   => "<i class='ti ti-alert-octagon text-danger ms-2'></i>",
            'busy'    => "<span class='spinner-border spinner-border-sm text-muted ms-2'></span>",
        ];
        echo "<div class='d-flex card-tabs flex-column flex-md-row vertical pg-side mb-3'><ul class='nav nav-tabs flex-row flex-md-column' id='tabspanel'>";
        foreach ($items as $key => $item) {
            $url   = (string) ($item['url'] ?? '');
            $title = (string) ($item['title'] ?? '');
            $level = (string) ($item['level'] ?? '');
            $count = (int) ($item['count'] ?? 0);
            $end   = $count > 0
                ? "<span class='badge " . ($level === 'error' ? 'bg-red text-red-fg' : 'glpi-badge') . "'>{$count}</span>"
                : ($marks[$level] ?? '');
            $class = 'nav-link justify-content-between pe-2' . ($key === $active ? ' active' : '') . ($url === '' ? ' disabled' : '');
            echo "<li class='nav-item ms-0'><a class='{$class}'" . ($url !== '' ? " href='" . $esc($url) . "'" : " aria-disabled='true'")
                . ($key === $active ? " aria-current='page'" : '') . ($title !== '' ? " title='" . $esc($title) . "'" : '') . ">"
                . "<span class='d-flex align-items-center text-nowrap'><i class='" . $esc($item['icon'] ?? 'ti ti-point') . " me-2'></i>" . $esc($item['label'] ?? '') . "</span>{$end}</a></li>";
        }
        echo "</ul><div class='tab-content p-2 flex-grow-1 card border-start-0 pg-side-pane'>";
    }

    public static function sideEnd(): void {
        if (array_pop(self::$side)) {
            echo "</div></div>";
        }
    }

    /** Section repliée (fermée) pour l'administrateur seulement ; chaîne vide pour les autres. */
    public static function adminDetails(string $label, string $html): string {
        if (!self::isAdmin() || $html === '') {
            return '';
        }
        $id = 'pg-detail-' . bin2hex(random_bytes(5));
        return "<div class='mt-2' data-pg-admin='1'><div class='d-flex align-items-center gap-2' data-pg-toggle='1'>"
            . "<span class='text-muted'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</span>" . self::chevron($id) . "</div>"
            . "<div class='collapse' id='{$id}'><div class='border rounded p-3 my-2'>{$html}</div></div></div>";
    }

    /** Bouton « i » ouvrant une fenêtre d'explications, pour l'administrateur seulement ; chaîne vide sinon. */
    public static function infoButton(string $title, string $html, bool $everyone = false): string {
        // $everyone : aide utile à tous les profils (comment lancer un fichier) ; sinon réservée à l'administrateur.
        if ((!$everyone && !self::isAdmin()) || $html === '') {
            return '';
        }
        $id    = 'pg-info-' . bin2hex(random_bytes(5));
        $title = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        return "<span" . ($everyone ? '' : " data-pg-admin='1'") . "><button type='button' class='btn btn-sm btn-ghost-secondary' data-bs-toggle='modal' data-bs-target='#{$id}' title='{$title}' aria-label='{$title}'>"
            . "<i class='ti ti-info-circle'></i></button>"
            . "<div class='modal fade' id='{$id}' tabindex='-1' aria-hidden='true'><div class='modal-dialog modal-lg modal-dialog-scrollable'><div class='modal-content'>"
            . "<div class='modal-header'><h5 class='modal-title'>{$title}</h5><button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='" . htmlspecialchars(__('Fermer', 'printgestion'), ENT_QUOTES, 'UTF-8') . "'></button></div>"
            . "<div class='modal-body'>{$html}</div></div></div></div></span>";
    }

    /** Aide au survol : une icône « i », la phrase dans la bulle. Pour une phrase ; au-delà, infoButton(). */
    public static function hint(string $text): string {
        if ($text === '') {
            return '';
        }
        $text = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
        return "<span class='text-muted ms-1' style='cursor:help' data-bs-toggle='tooltip' data-bs-placement='top' title='{$text}' aria-label='{$text}'><i class='ti ti-info-circle'></i></span>";
    }

    /**
     * Bouton qui ouvre une fenêtre : sort d'une carte un détail, un tableau ou un formulaire qu'on consulte rarement.
     * Options : icon (classes Tabler), class (classes du bouton), size (modal-lg, modal-xl), admin (réservé à
     * l'administrateur, marqué data-pg-admin), open (fenêtre rouverte au chargement, après une action faite dedans).
     */
    public static function modalButton(string $label, string $title, string $html, array $options = []): string {
        $admin = !empty($options['admin']);
        if ($html === '' || ($admin && !self::isAdmin())) {
            return '';
        }
        $esc   = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $id    = 'pg-modal-' . bin2hex(random_bytes(5));
        $icon  = (string) ($options['icon'] ?? '');
        $out   = "<span" . ($admin ? " data-pg-admin='1'" : '') . "><button type='button' class='" . $esc($options['class'] ?? 'btn btn-sm btn-outline-secondary') . "' data-bs-toggle='modal' data-bs-target='#{$id}'>"
            . ($icon !== '' ? "<i class='" . $esc($icon) . " me-1'></i>" : '') . $esc($label) . "</button>"
            . "<div class='modal fade' id='{$id}' tabindex='-1' aria-hidden='true'><div class='modal-dialog " . $esc($options['size'] ?? 'modal-lg') . " modal-dialog-scrollable'><div class='modal-content'>"
            . "<div class='modal-header'><h5 class='modal-title'>" . $esc($title) . "</h5><button type='button' class='btn-close' data-bs-dismiss='modal' aria-label='" . $esc(__('Fermer', 'printgestion')) . "'></button></div>"
            . "<div class='modal-body'>{$html}</div></div></div></div></span>";
        if (!empty($options['open'])) {
            $out .= "<script>document.addEventListener('DOMContentLoaded', function () { var m = document.getElementById('{$id}'); if (!m) { return; }"
                . " if (window.bootstrap && bootstrap.Modal) { bootstrap.Modal.getOrCreateInstance(m).show(); } else if (window.jQuery) { jQuery(m).modal('show'); } });</script>";
        }
        return $out;
    }

    /**
     * Ligne d'un bloc d'état : icône et phrase courte à gauche, action à droite (bouton, fenêtre). À poser dans un
     * <div class='list-group list-group-flush'>. $admin : ligne absente de la page des autres profils.
     *
     * @param string $level ok, warning, error ou info
     */
    public static function statusRow(string $level, string $text, string $action_html = '', bool $admin = false): string {
        if ($admin && !self::isAdmin()) {
            return '';
        }
        $styles = [
            'ok'      => ['ti-circle-check', 'text-success'],
            'warning' => ['ti-alert-triangle', 'text-warning'],
            'error'   => ['ti-alert-octagon', 'text-danger'],
            'info'    => ['ti-info-circle', 'text-info'],
        ];
        [$icon, $color] = $styles[$level] ?? $styles['info'];
        return "<div class='list-group-item px-0 d-flex align-items-center gap-2'" . ($admin ? " data-pg-admin='1'" : '') . "><i class='ti {$icon} {$color} fs-2'></i>"
            . "<span class='fw-bold flex-fill'>" . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . "</span>"
            . ($action_html !== '' ? "<span class='flex-shrink-0'>{$action_html}</span>" : '') . "</div>";
    }

    /**
     * Carte réservée à l'administrateur : titre et chevron dans l'en-tête, contenu replié (fermé par défaut).
     * Chaîne vide pour les autres profils.
     */
    /**
     * Carte réservée à l'administrateur.
     *
     * $collapsible : un chevron a sa place devant un détail qu'on consulte rarement ; devant des réglages qu'on
     * vient modifier, il ajoute un clic à chaque visite et cache ce qu'on est venu chercher.
     */
    public static function adminCard(string $title, string $html, bool $collapsible = true): string {
        if (!self::isAdmin() || $html === '') {
            return '';
        }
        $titre = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
        if (!$collapsible) {
            return "<div class='card mb-3' data-pg-admin='1'><div class='card-header'>"
                . "<h3 class='card-title mb-0'>{$titre}</h3></div><div class='card-body'>{$html}</div></div>";
        }
        $id = 'pg-detail-' . bin2hex(random_bytes(5));
        return "<div class='card mb-3' data-pg-admin='1'><div class='card-header d-flex align-items-center' data-pg-toggle='1'>"
            . "<h3 class='card-title mb-0'>{$titre}</h3><div class='ms-auto'>" . self::chevron($id) . "</div></div>"
            . "<div class='collapse' id='{$id}'><div class='card-body'>{$html}</div></div></div>";
    }

    private static function chevron(string $target, bool $expanded = false): string {
        $label = htmlspecialchars(__('Détail', 'printgestion'), ENT_QUOTES, 'UTF-8');
        // pg-chevron : pivote à l'ouverture (aria-expanded posé par Bootstrap, printgestion.css). Déplié d'entrée :
        // « true » dès le rendu, sinon la flèche pointerait à l'envers jusqu'au premier clic.
        return "<button type='button' class='btn btn-sm btn-ghost-secondary pg-chevron' data-pg-admin='1' data-bs-toggle='collapse' data-bs-target='#{$target}' aria-expanded='" . ($expanded ? 'true' : 'false') . "' aria-controls='{$target}' title='{$label}' aria-label='{$label}'>"
            . "<i class='ti ti-chevron-down'></i></button>";
    }

    /**
     * Rend une barre de statistiques.
     *
     * @param array $cards Vignettes, dans l'ordre d'affichage. Par vignette :
     *   - count       int|string  valeur affichée (déjà formatée si string)
     *   - label       string      libellé sous la valeur
     *   - icon        string      classe d'icône Tabler (ex. 'ti ti-file-text')
     *   - color       string      couleur Tabler de la pastille (primary, red…)
     *   - url         string      cible du lien (filtre du tableau) ; vignette inerte si absente
     *   - tooltip     string      explication : icône ⓘ visible à côté du libellé, bulle native au survol
     *   - count_attrs array       attributs du compteur (valeur peuplée en JS)
     *   - active      bool        vignette du filtre en cours : fond léger de sa couleur
     * @param string $id      Id du conteneur (facultatif, pour le ciblage JS).
     * @param string $actions HTML déjà échappé des boutons de l'écran (petits, btn-sm), posés à droite de la barre et
     *                        centrés sur sa hauteur (facultatif).
     */
    public static function statsBar(array $cards, string $id = '', string $actions = ''): void {
        if (empty($cards)) {
            return;
        }

        $id_attr = $id !== '' ? " id='" . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . "'" : '';
        echo "<div class='card mb-3'{$id_attr}>";
        echo "<div class='card-body py-2 px-3 d-flex flex-wrap align-items-center'>";

        // Compteurs secondaires (« more » => true) : dans une liste, derrière le bouton « N autres » tout à droite. Les
        // principaux restent seuls en vue : moins d'informations à lire, moins de risque de se tromper de filtre.
        $main = array_values(array_filter($cards, static fn(array $c) => empty($c['more'])));
        $more = array_values(array_filter($cards, static fn(array $c) => !empty($c['more'])));
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');

        foreach ($main as $index => $c) {
            if ($index > 0) {
                echo "<div class='vr mx-3 my-1'></div>";
            }

            /*
             * L'infobulle doit se suffire à elle-même : un libellé abrégé pour
             * tenir dans la barre perd son sens lu isolément. D'où `tooltip`,
             * qui donne la phrase complète, et le libellé en repli quand il est
             * déjà explicite.
             */
            $explain = trim((string) ($c['tooltip'] ?? ''));
            $tooltip = $explain !== '' ? $explain : ($c['label'] ?? '');
            $color   = $c['color'] ?? 'secondary';
            $icon    = $c['icon'] ?? 'ti ti-point';
            // Une explication se voit : icône ⓘ à côté du libellé (bulle Bootstrap native de GLPI), pas seulement un
            // survol de la vignette que rien ne signale.
            $info    = $explain !== ''
                ? " <i class='ti ti-info-circle text-info' data-bs-toggle='tooltip' title='" . $esc($explain)
                    . "' aria-label='" . $esc($explain) . "'></i>"
                : '';

            // Compteurs peuplés en JS (dashboards AJAX) : on pose leurs attributs.
            $count_attrs = '';
            foreach (($c['count_attrs'] ?? []) as $name => $value) {
                $count_attrs .= ' ' . $name . "='" . $esc($value) . "'";
            }

            $url  = trim((string) ($c['url'] ?? ''));
            $tag  = $url !== '' ? 'a' : 'div';
            $href = $url !== '' ? " href='" . $esc($url) . "'" : '';

            $active = !empty($c['active']) ? " rounded px-2 bg-{$color}-lt" : '';
            echo "<{$tag}{$href} class='d-flex align-items-center gap-2 text-decoration-none text-reset py-1{$active}'"
                // Bulle de la vignette : le libellé seul quand l'explication a son icône (jamais deux bulles superposées).
                . " title='" . $esc($explain !== '' ? ($c['label'] ?? '') : $tooltip) . "'>"
                . "<span class='avatar avatar-sm bg-{$color}-lt'><i class='{$icon}'></i></span>"
                . "<span class='d-flex flex-column lh-sm'>"
                . "<span class='h2 fw-bold mb-0'{$count_attrs}>" . $esc($c['count'] ?? '') . "</span>"
                . "<span class='text-muted small'>" . $esc($c['label'] ?? '') . $info . "</span>"
                . "</span></{$tag}>";
        }

        if ($actions !== '') {
            echo "<div class='ms-auto ps-3 py-1 d-flex align-items-center gap-2 flex-shrink-0'>{$actions}</div>";
        }

        if (!empty($more)) {
            // Les compteurs secondaires vont dans le volet que la page place à gauche de son tableau (Ui::statsPanel()).
            self::$more_cards[($id !== '' ? $id : 'pg-stats') . '-panel'] = $more;
        }

        echo "</div></div>";
    }

    /** Compteurs secondaires des barres affichées, en attente de leur volet : id du volet => cartes. */
    private static array $more_cards = [];

    /**
     * Volet des compteurs secondaires d'une barre (cartes « more » => true de statsBar()), que la page place dans la
     * rangée de son tableau, À GAUCHE. Plié (par défaut) : une colonne d'icônes seules, le nom et le nombre en
     * infobulle. Déplié : icône, nombre et libellé, aussi courts que dans la barre du haut (l'explication en ⓘ). Le
     * bouton du bas plie ou déplie, comme « Réduire le menu » de GLPI ; l'état est retenu par barre dans ce navigateur.
     */
    public static function statsPanel(string $bar_id): string {
        $panel = ($bar_id !== '' ? $bar_id : 'pg-stats') . '-panel';
        $cards = self::$more_cards[$panel] ?? [];
        if (empty($cards)) {
            return '';
        }
        $esc  = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        $html = "<style>"
            . ".pg-stats-side .card { width: 3.6rem; transition: width .15s; }"
            . ".pg-stats-side.is-open .card { width: 14rem; }"
            . ".pg-stats-side:not(.is-open) .pg-side-text { display: none !important; }"
            . ".pg-stats-side .list-group-item { padding: .5rem .55rem; }"
            // Plié : icône centrée, son nombre dessous (on voit tout de suite s'il y a quelque chose) ; déplié : le nombre
            // est dans le texte.
            . ".pg-stats-side:not(.is-open) .list-group-item { flex-direction: column; justify-content: center; gap: .2rem !important; }"
            . ".pg-stats-side.is-open .pg-side-count { display: none !important; }"
            . ".pg-side-count { font-size: .8rem; line-height: 1; }"
            . "</style>"
            . "<div class='col-auto align-self-start pg-stats-side mb-3' id='" . $esc($panel) . "'>"
            . "<div class='card d-flex flex-column'>"
            . "<div class='list-group list-group-flush'>";
        foreach ($cards as $c) {
            $url     = trim((string) ($c['url'] ?? ''));
            $tag     = $url !== '' ? 'a' : 'div';
            $href    = $url !== '' ? " href='" . $esc($url) . "'" : '';
            $explain = trim((string) ($c['tooltip'] ?? ''));
            $label   = (string) ($c['label'] ?? '');
            $html   .= "<{$tag}{$href} class='list-group-item list-group-item-action d-flex align-items-center gap-2 border-0'"
                . " title='" . $esc($label . ' : ' . ($c['count'] ?? '')) . "'>"
                . "<span class='avatar avatar-sm bg-" . $esc($c['color'] ?? 'secondary') . "-lt flex-shrink-0'><i class='"
                . $esc($c['icon'] ?? 'ti ti-point') . "'></i></span>"
                . "<span class='pg-side-count " . ((int) ($c['count'] ?? 0) > 0 ? 'fw-bold' : 'text-muted') . "'>" . $esc($c['count'] ?? '') . "</span>"
                . "<span class='pg-side-text d-flex flex-column lh-sm text-nowrap'>"
                . "<span class='h3 fw-bold mb-0'>" . $esc($c['count'] ?? '') . "</span>"
                . "<span class='text-muted small'>" . $esc($label)
                . ($explain !== ''
                    ? " <i class='ti ti-info-circle text-info' data-bs-toggle='tooltip' title='" . $esc($explain) . "' aria-label='" . $esc($explain) . "'></i>"
                    : '')
                . "</span></span></{$tag}>";
        }
        $html .= "</div>"
            . "<button type='button' class='btn btn-sm btn-ghost-secondary m-2 d-flex align-items-center justify-content-center'"
            . " data-pg-stats-panel='" . $esc($panel) . "' aria-expanded='false'"
            . " title='" . $esc(__('Plier ou déplier les autres compteurs', 'printgestion')) . "'>"
            . "<i class='ti ti-chevrons-right'></i><span class='pg-side-text ms-1'>" . $esc(__('Réduire', 'printgestion')) . "</span>"
            . "</button></div></div>";
        // Plier / déplier, état retenu par barre. GLPI peut recharger la zone du tableau, ce qui rejoue ce script : un
        // seul écouteur pour la page (délégation), l'état ré-appliqué au volet.
        $html .= "<script>(function () {\n"
            . "  var id = " . json_encode($panel) . ", key = 'pg-stats-open-' + id;\n"
            . "  var all = window.pgStatsPanels = window.pgStatsPanels || {};\n"
            . "  if (!all[id]) {\n"
            . "    var open = false; try { open = window.localStorage.getItem(key) === '1'; } catch (e) {}\n"
            . "    all[id] = { open: open };\n"
            . "    document.addEventListener('click', function (e) {\n"
            . "      var b = e.target.closest ? e.target.closest('[data-pg-stats-panel]') : null;\n"
            . "      if (!b || b.getAttribute('data-pg-stats-panel') !== id) { return; }\n"
            . "      all[id].open = !all[id].open;\n"
            . "      try { window.localStorage.setItem(key, all[id].open ? '1' : '0'); } catch (err) {}\n"
            . "      all[id].show();\n"
            . "    });\n"
            . "  }\n"
            . "  all[id].show = function () {\n"
            . "    var open = all[id].open, panel = document.getElementById(id);\n"
            . "    if (!panel) { return; }\n"
            . "    panel.classList.toggle('is-open', open);\n"
            . "    var b = panel.querySelector('[data-pg-stats-panel]');\n"
            . "    if (b) { b.setAttribute('aria-expanded', open ? 'true' : 'false'); b.querySelector('i').className = open ? 'ti ti-chevrons-left' : 'ti ti-chevrons-right'; }\n"
            . "  };\n"
            . "  all[id].show();\n"
            . "})();</script>";
        return $html;
    }

    /**
     * Données PHP pour le JavaScript d'une page, jamais écrites dans un script exécuté : bloc
     * <script type="application/json"> relu par JSON.parse() et, si $global est donné, placé dans window[$global]
     * par un script fixe.
     *
     * Le type application/json n'empêche pas « </script » de fermer la balise pour l'analyseur HTML : les drapeaux
     * JSON_HEX_TAG, JSON_HEX_AMP, JSON_HEX_APOS et JSON_HEX_QUOT encodent < > & ' " (\u003C…), si bien qu'aucune
     * valeur (nom d'imprimante venu du SNMP, n° de suivi, libellé) ne peut sortir du bloc, quelle que soit sa casse
     * ou son séparateur. Tout passage de données PHP vers le JavaScript d'une page passe par cette méthode.
     */
    public static function jsonData(string $id, $data, ?string $global = null): string {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9_-]*$/', $id) || ($global !== null && !preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $global))) {
            throw new InvalidArgumentException(sprintf('Bloc de données JSON : identifiant « %s » ou variable « %s » invalide.', $id, (string) $global));
        }
        $json = json_encode(
            $data,
            JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
        );
        $out = "<script type=\"application/json\" id=\"{$id}\">{$json}</script>";
        if ($global !== null) {
            $out .= "<script>window.{$global} = JSON.parse(document.getElementById(\"{$id}\").textContent);</script>";
        }
        return $out;
    }
}
