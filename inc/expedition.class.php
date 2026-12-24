<?php
/**
 * PluginPrintgestionExpedition — gestion du cycle d'expédition des cartouches (Point 4).
 *
 * Statuts : pending → shipped → transit → delivered → installed
 *           ou cancelled (annulée, jamais supprimée).
 *
 * Un envoi reste EN COURS (ACTIVE_STATUSES) tant que la pose n'est pas détectée ou
 * confirmée : « livrée » ne le clôt pas. Seuls installed et cancelled le clôturent.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionExpedition extends CommonDBTM {

    static string $rightname = 'plugin_printgestion_expedition';

    const STATUS_PENDING     = 'pending';
    const STATUS_SHIPPED     = 'shipped';
    const STATUS_TRANSIT     = 'transit';
    const STATUS_DELIVERED   = 'delivered';
    /** Pose détectée (hausse de niveau) ou confirmée manuellement : clôt l'envoi. */
    const STATUS_INSTALLED   = 'installed';
    /** Annulée (jamais supprimée) : clôt l'envoi sans pose. */
    const STATUS_CANCELLED   = 'cancelled';

    /**
     * Statuts d'un envoi EN COURS, sans borne de temps : commandé (pending), expédié,
     * en transit ET livré tant que la pose n'est pas constatée.
     */
    const ACTIVE_STATUSES = ['pending', 'shipped', 'transit', 'delivered'];
    /** Transporteurs saisis à la main sur une expédition (annotation, pas une intégration) : aucun par défaut. */
    /** Valeurs enregistrées (l'historique se lit, jamais réécrit). */
    const CARRIERS = ['ups', 'gls', 'chronopost', 'other'];
    /** Choix proposés pour une expédition : Chronopost n'est plus utilisé, il ne s'offre plus au clic. */
    const CARRIERS_OFFERED = ['gls', 'ups', 'other'];

    /** Libellés des transporteurs proposés (ou de tous, pour lire l'existant). */
    public static function getCarrierLabels(bool $offered_only = true): array {
        $labels = ['gls' => 'GLS', 'ups' => 'UPS', 'other' => __('Autre', 'printgestion')];
        return $offered_only ? $labels : $labels + ['chronopost' => 'Chronopost'];
    }

    /** Envois partis : seule leur cartouche peut avoir été posée (ailleurs que prévu). */
    const DEPARTED_STATUSES = ['shipped', 'transit', 'delivered'];

    /** Nombre max de lignes listées dans le corps d'un mail groupé/digest ;
     *  au-delà : « … et N autres » (le détail complet reste dans l'Excel joint). */
    const MAIL_LIST_MAX = 20;

    /**
     * Icône de l'itemtype, reprise par GLPI dans les listes, les en-têtes et les onglets. Expédition d'une cartouche : le colis qui part chez le client.
     *
     * Sans elle, GLPI retombe sur l'icône par défaut de CommonDBTM, qui ne montre rien.
     */
    static function getIcon() {
        return 'ti ti-truck-delivery';
    }

    static function getTypeName($nb = 0) {
        return _n('Expédition cartouche', 'Expéditions cartouches', $nb, 'printgestion');
    }

    public static function getTable($classname = null) {
        if ($classname === null || $classname === static::class) {
            return 'glpi_plugin_printgestion_expeditions';
        }
        return parent::getTable($classname);
    }

    // ── Intégration moteur Search natif (Phase 2) ─────────────────────────────

    public static function canView(): bool {
        return Session::haveRight('plugin_printgestion_expedition', READ);
    }

    public static function canCreate(): bool {
        return Session::haveRight('plugin_printgestion_expedition', CREATE);
    }

    // ── Actions de masse ──────────────────────────────────────────────────────

    /**
     * Actions de changement de statut, chacune son bouton et son motif obligatoire gardé dans les notes :
     * annuler, colis revenu (réexpédier), remettre en demande d'envoi, rouvrir une expédition annulée.
     */
    const STATUS_ACTIONS = ['pg_cancel', 'pg_reship', 'pg_requeue', 'pg_reopen'];

    /** Statuts d'un envoi parti, qu'un colis revenu ramène « En attente ». */
    const RESHIP_STATUSES = [self::STATUS_SHIPPED, self::STATUS_TRANSIT, self::STATUS_DELIVERED];

    /**
     * Confirmations rapides, sans motif (le constat va dans les notes) : livraison directe par le grossiste annoncée par
     * les Achats, livraison et pose vérifiées à la main.
     */
    const QUICK_ACTIONS = ['pg_direct', 'pg_delivered', 'pg_installed'];

    function getSpecificMassiveActions($checkitem = null) {
        $actions = parent::getSpecificMassiveActions($checkitem);
        if (Session::haveRight(self::$rightname, UPDATE)) {
            $sep = MassiveAction::CLASS_ACTION_SEPARATOR;
            $actions[self::class . $sep . 'pg_direct'] = "<i class='ti ti-building-warehouse me-1'></i>" . __('Livrée en direct par le grossiste', 'printgestion');
            $actions[self::class . $sep . 'pg_delivered'] = "<i class='ti ti-package me-1'></i>" . __('Marquer livrée', 'printgestion');
            $actions[self::class . $sep . 'pg_installed'] = "<i class='ti ti-circle-check me-1'></i>" . __('Marquer posée', 'printgestion');
            $actions[self::class . $sep . 'pg_reship'] = "<i class='ti ti-truck-return me-1'></i>" . __('Colis revenu : réexpédier…', 'printgestion');
            if (PluginPrintgestionDemande::canUpdate()) {
                $actions[self::class . $sep . 'pg_requeue'] = "<i class='ti ti-clipboard-plus me-1'></i>" . __('Remettre en demande d\'envoi…', 'printgestion');
            }
            $actions[self::class . $sep . 'pg_reopen'] = "<i class='ti ti-restore me-1'></i>" . __('Rouvrir l\'expédition annulée…', 'printgestion');
            $actions[self::class . $sep . 'pg_cancel'] = "<i class='ti ti-truck-off me-1'></i>" . __('Annuler l\'expédition…', 'printgestion');
        }
        return $actions;
    }

    static function showMassiveActionsSubForm(MassiveAction $ma) {
        $action = $ma->getAction();
        $esc    = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        if (in_array($action, self::QUICK_ACTIONS, true)) {
            [$text, $button] = match ($action) {
                'pg_direct' => [
                    __('Les Achats ont fait livrer la cartouche directement chez le client par le grossiste : chaque expédition cochée, en attente, passe « Expédiée » (transporteur « Autre », sans numéro de suivi), datée de maintenant. L\'envoi reste en cours jusqu\'à la pose, que GLPI constate seul au relevé suivant ; le constat va dans ses notes.', 'printgestion'),
                    __('Livrée en direct par le grossiste', 'printgestion'),
                ],
                'pg_delivered' => [
                    __('Le colis est bien arrivé : chaque expédition cochée, expédiée ou en transit, passe « Livrée (non posée) », datée de maintenant. L\'envoi reste en cours jusqu\'à la pose ; le constat va dans ses notes.', 'printgestion'),
                    __('Marquer livrée', 'printgestion'),
                ],
                default => [
                    __('La cartouche est en place : chaque expédition cochée, en cours, passe « Posée » et l\'envoi est clos (verrou libéré). Le constat va dans ses notes.', 'printgestion'),
                    __('Marquer posée', 'printgestion'),
                ],
            };
            echo "<div class='text-start'><p class='text-muted small'>" . $esc($text) . "</p></div>";
            echo Html::submit($button, ['name' => 'massiveaction', 'class' => 'btn btn-primary']);
            return true;
        }
        if (!in_array($action, self::STATUS_ACTIONS, true)) {
            return parent::showMassiveActionsSubForm($ma);
        }
        [$text, $warning, $button, $class] = match ($action) {
            'pg_reship' => [
                __('Le colis est revenu et repart : chaque expédition cochée, partie (expédiée, en transit ou livrée), repasse « En attente ». L\'ancien numéro de suivi et le motif vont dans ses notes ; suivi et dates d\'expédition et de livraison sont remis à zéro, à ressaisir au nouveau départ (« Modifier expédition… »). Aucune nouvelle commande : la cartouche reste verrouillée. Refusé si un BL signé est rattaché (le colis a été reçu).', 'printgestion'),
                '',
                __('Réexpédier', 'printgestion'),
                'btn-primary',
            ],
            'pg_requeue' => [
                __('Le colis est perdu ou la commande est à refaire : chaque expédition cochée (sauf posée) est annulée et sa cartouche ajoutée aussitôt à la demande d\'envoi à valider du client et du site — même référence, même lieu de livraison, même quantité. Tout ou rien : si la cartouche ne peut pas être remise en demande (verrou), l\'expédition n\'est pas annulée.', 'printgestion'),
                __('Les Achats ne sont pas prévenus de l\'annulation : si la commande leur a déjà été transmise, signalez-la-leur. La nouvelle commande partira à l\'export de la demande.', 'printgestion'),
                __('Remettre en demande', 'printgestion'),
                'btn-primary',
            ],
            'pg_reopen' => [
                __('Annulée par erreur : chaque expédition cochée reprend son statut (livrée, expédiée ou en attente, d\'après ses dates) et sa demande d\'envoi la suit. Refusé si un autre envoi ou une demande d\'envoi est en cours entre-temps pour ce toner.', 'printgestion'),
                '',
                __('Rouvrir', 'printgestion'),
                'btn-primary',
            ],
            default => [
                __('Chaque expédition cochée, ni posée ni déjà annulée, passe « Annulée » : la cartouche redevient commandable, la demande d\'envoi rattachée est mise à jour et le motif est gardé dans les notes de l\'expédition.', 'printgestion'),
                __('Les Achats ne sont pas prévenus : si la commande leur a déjà été transmise, signalez-leur l\'annulation.', 'printgestion'),
                __('Annuler l\'expédition', 'printgestion'),
                'btn-danger',
            ],
        };
        echo "<div class='text-start'><p class='text-muted small'>" . $esc($text) . "</p>";
        if ($warning !== '') {
            echo "<p class='text-warning small'><i class='ti ti-alert-triangle me-1'></i>" . $esc($warning) . "</p>";
        }
        echo "<textarea class='form-control mb-2' name='pg_cancel_reason' rows='2' required maxlength='1000' placeholder='"
            . $esc(__('Motif (obligatoire, gardé dans les notes)', 'printgestion')) . "'></textarea>";
        if ($action === 'pg_cancel') {
            echo PluginPrintgestionDemande::reproposableCheckbox('pg_reproposable', 'pg-exp-cancel-reproposable', __('Cartouche d\'une demande d\'envoi : reproposable tout de suite par la proposition automatique', 'printgestion'));
        }
        echo "</div>" . Html::submit($button, ['name' => 'massiveaction', 'class' => 'btn ' . $class]);
        return true;
    }

    static function processMassiveActionsForOneItemtype(MassiveAction $ma, CommonDBTM $item, array $ids) {
        $action = $ma->getAction();
        if (in_array($action, self::QUICK_ACTIONS, true)) {
            $printer_ids = [];
            foreach ($ids as $id) {
                $expedition = Session::haveRight(self::$rightname, UPDATE) ? PluginPrintgestionSecurity::getAccessibleExpedition((int) $id) : null;
                if ($expedition === null) {
                    $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                    continue;
                }
                $result = match ($action) {
                    'pg_direct'    => self::markDirectDelivery((int) $id),
                    'pg_delivered' => self::markDeliveredManually((int) $id),
                    default        => self::markInstalledManually((int) $id),
                };
                $ma->itemDone($item->getType(), $id, $result['ok'] ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
                if ($result['error'] !== '') {
                    $ma->addMessage(htmlspecialchars($result['error'], ENT_QUOTES, 'UTF-8'));
                }
                if ($result['ok']) {
                    $printer_ids[(int) $expedition['printers_id']] = (int) $expedition['printers_id'];
                }
            }
            if (!empty($printer_ids)) {
                PluginPrintgestionAlertview::rebuild(array_values($printer_ids));
            }
            return;
        }
        if (!in_array($action, self::STATUS_ACTIONS, true)) {
            parent::processMassiveActionsForOneItemtype($ma, $item, $ids);
            return;
        }
        $reason = trim((string) ($ma->getInput()['pg_cancel_reason'] ?? ''));
        if ($reason === '') {
            $ma->addMessage(htmlspecialchars(__('Motif obligatoire : aucune expédition modifiée.', 'printgestion'), ENT_QUOTES, 'UTF-8'));
            foreach ($ids as $id) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_KO);
            }
            return;
        }
        $reproposable = !empty($ma->getInput()['pg_reproposable']);
        // Remettre en demande : droit sur les expéditions ET sur les demandes d'envoi.
        $allowed = Session::haveRight(self::$rightname, UPDATE)
            && ($action !== 'pg_requeue' || PluginPrintgestionDemande::canUpdate());
        $printer_ids = [];
        $created     = [];
        foreach ($ids as $id) {
            // Droit d'agir et cloisonnement client, vérifiés à chaque ligne : une expédition d'un autre client n'existe pas.
            $expedition = $allowed ? PluginPrintgestionSecurity::getAccessibleExpedition((int) $id) : null;
            if ($expedition === null) {
                $ma->itemDone($item->getType(), $id, MassiveAction::ACTION_NORIGHT);
                continue;
            }
            if ($action === 'pg_cancel') {
                $result = in_array((string) $expedition['statut'], [self::STATUS_INSTALLED, self::STATUS_CANCELLED], true)
                    ? ['ok' => false, 'error' => sprintf(__('Expédition #%1$d déjà %2$s : non modifiée.', 'printgestion'), (int) $id, mb_strtolower(self::getStatusLabel((string) $expedition['statut'])))]
                    : ['ok' => self::cancel((int) $id, $reason), 'error' => ''];
                if ($result['ok'] && $reproposable) {
                    PluginPrintgestionDemande::markReproposableForExpedition((int) $id);
                }
            } else {
                $result = match ($action) {
                    'pg_reship'  => self::reship((int) $id, $reason),
                    'pg_requeue' => self::requeue((int) $id, $reason),
                    default      => self::reopen((int) $id, $reason),
                };
            }
            $ma->itemDone($item->getType(), $id, $result['ok'] ? MassiveAction::ACTION_OK : MassiveAction::ACTION_KO);
            if (($result['error'] ?? '') !== '') {
                $ma->addMessage(htmlspecialchars((string) $result['error'], ENT_QUOTES, 'UTF-8'));
            }
            if ($result['ok']) {
                $printer_ids[(int) $expedition['printers_id']] = (int) $expedition['printers_id'];
                if (!empty($result['created'])) {
                    $created[(int) $result['demandes_id']] = (int) $result['demandes_id'];
                }
            }
        }
        if (!empty($created)) {
            // Pas addMessage() : GLPI l'afficherait en « Erreur ».
            Session::addMessageAfterRedirect(htmlspecialchars(sprintf(
                _n('Demande d\'envoi à valider créée : #%s.', 'Demandes d\'envoi à valider créées : #%s.', count($created), 'printgestion'),
                implode(', #', $created)
            ), ENT_QUOTES, 'UTF-8'), false, INFO);
        }
        // Lignes des alertes toner de ces imprimantes recalculées aussitôt (cartouche commandable, verrou, demande).
        if (!empty($printer_ids)) {
            PluginPrintgestionAlertview::rebuild(array_values($printer_ids));
        }
    }

    static function getFormURL($full = true) {
        $dir = $full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR;
        return $dir . '/front/expedition.form.php';
    }

    static function getFormURLWithID($id = 0, $full = true) {
        return self::getFormURL($full) . '?id=' . (int) $id;
    }

    /**
     * URL de la liste : indispensable pour que la pagination / le tri / le
     * formulaire de recherche natifs pointent vers le dashboard (sinon GLPI
     * génère front/expedition.php, inexistant → 404 en page 2 ou au tri).
     */
    static function getSearchURL($full = true) {
        $dir = $full ? PLUGIN_PRINTGESTION_WEBDIR : PLUGIN_PRINTGESTION_NOTFULL_WEBDIR;
        return $dir . '/front/dashboard_expeditions.php';
    }

    /**
     * Tableau où revenir après la fiche d'expédition (confirmation ou « Annuler ») :
     * celui d'où l'on vient — alertes toner ou expéditions —, avec ses filtres et sa
     * page. Seules ces deux pages du plugin sont acceptées : l'adresse vient du
     * navigateur (Referer, champ caché), elle ne doit mener nulle part ailleurs.
     * À défaut, la liste des expéditions.
     */
    static function getReturnURL(string $candidate): string {
        $path = (string) (parse_url($candidate, PHP_URL_PATH) ?? '');
        foreach (['dashboard_alerts.php', 'dashboard_expeditions.php'] as $page) {
            if ($path === PLUGIN_PRINTGESTION_WEBDIR . '/front/' . $page) {
                $query = (string) (parse_url($candidate, PHP_URL_QUERY) ?? '');
                return $path . ($query !== '' ? '?' . $query : '');
            }
        }
        return self::getSearchURL();
    }

    /**
     * Options de recherche pour le moteur Search natif. Permet recherche / tri /
     * filtres / choix de colonnes / export sur les expéditions.
     */
    public function rawSearchOptions() {
        $tab = [];

        $tab[] = ['id' => 'common', 'name' => __('Expédition', 'printgestion')];

        $tab[] = [
            'id'            => '1',
            'table'         => self::getTable(),
            'field'         => 'id',
            'name'          => __('ID'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '2',
            'table'         => 'glpi_printers',
            'field'         => 'name',
            'name'          => _n('Imprimante', 'Imprimantes', 1, 'printgestion'),
            'datatype'      => 'itemlink',
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '80',
            'table'         => 'glpi_entities',
            'field'         => 'completename',
            'name'          => Entity::getTypeName(1),
            'datatype'      => 'dropdown',
            'massiveaction' => false, // entité de l'envoi, figée à sa création
        ];
        $tab[] = [
            'id'       => '3',
            'table'    => self::getTable(),
            'field'    => 'toner_property',
            'name'     => __('Toner', 'printgestion'),
            // Nom lisible (« Toner noir ») à l'affichage et au filtre ; le nom technique reste en base, jamais modifié en masse.
            'datatype'      => 'specific',
            'searchtype'    => ['equals', 'notequals'],
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => '4',
            'table'    => self::getTable(),
            'field'    => 'toner_color',
            'name'     => __('Couleur', 'printgestion'),
            'datatype' => 'string',
        ];
        $tab[] = [
            'id'            => '5',
            'table'         => self::getTable(),
            'field'         => 'statut',
            'name'          => __('Statut', 'printgestion'),
            'datatype'      => 'specific',   // badge coloré (getSpecificValueToDisplay)
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'            => '6',
            'table'         => self::getTable(),
            'field'         => 'transport_carrier',
            'name'          => __('Transporteur', 'printgestion'),
            'datatype'      => 'specific',   // libellé transporteur (getSpecificValueToDisplay)
            'massiveaction' => false,
        ];
        $tab[] = [
            'id'       => '7',
            'table'    => self::getTable(),
            'field'    => 'transport_number',
            'name'     => __('N° de suivi', 'printgestion'),
            'datatype' => 'specific',   // saisie brute + ligne de suivi GLS (getSpecificValueToDisplay), rien sans clés
        ];
        $tab[] = [
            'id'       => '8',
            'table'    => self::getTable(),
            'field'    => 'level_at_alert',
            'name'     => __('Niveau à l\'alerte (%)', 'printgestion'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => '9',
            'table'    => self::getTable(),
            'field'    => 'estimated_days',
            'name'     => __('Jours estimés', 'printgestion'),
            'datatype' => 'number',
        ];
        $tab[] = [
            'id'       => '10',
            'table'    => self::getTable(),
            'field'    => 'date_alert',
            'name'     => __('Date alerte', 'printgestion'),
            'datatype' => 'datetime',
        ];
        $tab[] = [
            'id'       => '11',
            'table'    => self::getTable(),
            'field'    => 'date_shipped',
            'name'     => __('Date expédition', 'printgestion'),
            'datatype' => 'datetime',
        ];
        $tab[] = [
            'id'       => '12',
            'table'    => self::getTable(),
            'field'    => 'date_delivered',
            'name'     => __('Date livraison', 'printgestion'),
            'datatype' => 'datetime',
        ];
        $tab[] = [
            'id'       => '14',
            'table'    => self::getTable(),
            'field'    => 'date_installed',
            'name'     => __('Date de pose', 'printgestion'),
            'datatype' => 'datetime',
        ];
        $tab[] = [
            'id'       => '13',
            'table'    => self::getTable(),
            'field'    => 'notes',
            'name'     => _n('Note', 'Notes', Session::getPluralNumber(), 'printgestion'),
            'datatype' => 'text',
        ];

        return $tab;
    }

    /** Libellé d'un statut d'expédition : celui des badges, de la fiche et des messages. */
    static function getStatusLabel(string $statut): string {
        $labels = [
            self::STATUS_PENDING   => __('En attente', 'printgestion'),
            self::STATUS_SHIPPED   => __('Expédiée', 'printgestion'),
            self::STATUS_TRANSIT   => __('En transit', 'printgestion'),
            self::STATUS_DELIVERED => __('Livrée (non posée)', 'printgestion'),
            self::STATUS_INSTALLED => __('Posée', 'printgestion'),
            self::STATUS_CANCELLED => __('Annulée', 'printgestion'),
        ];
        return $labels[$statut] ?? ($statut !== '' ? $statut : '—');
    }

    /**
     * Rendu HTML spécifique des colonnes du tableau natif (badges « comme avant »).
     * - statut          → badge coloré + pont caché (data-expid) pour le menu clic droit.
     * - transport_carrier → libellé transporteur en pastille.
     */
    static function getSpecificValueToDisplay($field, $values, array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        switch ($field) {
            case 'statut':
                $v   = (string) ($values[$field] ?? '');
                $map = [
                    'pending'     => 'bg-secondary text-secondary-fg',
                    'shipped'     => 'bg-primary text-primary-fg',
                    'transit'     => 'bg-info text-info-fg',
                    'delivered'   => 'bg-success text-success-fg',
                    'installed'   => 'bg-teal text-teal-fg',
                    'cancelled'   => 'bg-light text-muted border',
                ];
                $cls   = $map[$v] ?? 'bg-light text-dark border';
                $label = self::getStatusLabel($v);
                $out = "<span class='badge {$cls}'>" . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</span>";

                // Marqueur du menu clic droit : l'identité de la ligne quand la case native manque.
                return $out . PluginPrintgestionContextmenu::rowMarker(self::class, (int) ($options['raw_data']['id'] ?? 0));

            case 'toner_property':
                return htmlspecialchars(PluginPrintgestionManualreading::labelFor((string) ($values[$field] ?? '')), ENT_QUOTES, 'UTF-8');

            case 'transport_carrier':
                $v = trim((string) ($values[$field] ?? ''));
                if ($v === '') {
                    return "<span class='text-muted'>—</span>";
                }
                return "<span class='badge bg-light text-dark border'>"
                    . htmlspecialchars(strtoupper($v), ENT_QUOTES, 'UTF-8') . "</span>";

            case 'transport_number':
                // La saisie brute, jamais réécrite ; dessous, la ligne de suivi GLS quand il y en a une (rien sans clés).
                $v   = trim((string) ($values[$field] ?? ''));
                $out = $v === '' ? "<span class='text-muted'>—</span>" : htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
                $rawid = (int) ($options['raw_data']['id'] ?? 0);
                // Constat douteux du transporteur (livré avant le départ, retour à l'expéditeur) : l'icône, le détail en bulle.
                $warning = $rawid > 0 ? (self::getTrackingWarnings()[$rawid] ?? '') : '';
                if ($warning !== '') {
                    $out .= " <i class='ti ti-alert-triangle text-warning' data-bs-toggle='tooltip' title='"
                        . htmlspecialchars($warning, ENT_QUOTES, 'UTF-8') . "' aria-label='" . htmlspecialchars($warning, ENT_QUOTES, 'UTF-8') . "'></i>";
                }
                if ($v !== '' && $rawid > 0) {
                    $out .= PluginPrintgestionGlstracking::renderLineFor($rawid);
                }
                return $out;
        }
        return parent::getSpecificValueToDisplay($field, $values, $options);
    }

    static function getSpecificValueToSelect($field, $name = '', $values = '', array $options = []) {
        if (!is_array($values)) {
            $values = [$field => $values];
        }
        if ($field === 'toner_property') {
            $options['display'] = false;
            $options['value']   = $values[$field] ?? '';
            return Dropdown::showFromArray($name, PluginPrintgestionAlertview::getTonerChoices(), $options);
        }
        return parent::getSpecificValueToSelect($field, $name, $values, $options);
    }

    /** Avertissements de suivi des expéditions qui en portent, lus une fois par affichage : id => texte. */
    private static ?array $tracking_warnings = null;

    private static function getTrackingWarnings(): array {
        global $DB;

        if (self::$tracking_warnings === null) {
            self::$tracking_warnings = [];
            if ($DB->fieldExists(self::getTable(), 'tracking_warning')) {
                foreach ($DB->request([
                    'SELECT' => ['id', 'tracking_warning'],
                    'FROM'   => self::getTable(),
                    'WHERE'  => ['NOT' => ['tracking_warning' => null], 'statut' => self::ACTIVE_STATUSES],
                ]) as $row) {
                    self::$tracking_warnings[(int) $row['id']] = (string) $row['tracking_warning'];
                }
            }
        }
        return self::$tracking_warnings;
    }

    /**
     * Colonnes de suivi remises à zéro quand le numéro change (nouveau départ, numéro corrigé) : ce qu'un transporteur
     * a dit de l'ancien numéro ne vaut pas pour le nouveau, ni son rythme de lecture des pages publiques.
     */
    const TRACKING_RESET = [
        'tracking_key'            => null,
        'tracking_suffix'         => null,
        'tracking_status'         => null,
        'tracking_label'          => null,
        'tracking_event_datetime' => null,
        'tracking_event_place'    => null,
        'tracking_checked_at'     => null,
        'tracking_failures'       => 0,
        'tracking_state'          => '',
        'tracking_parcels'        => null,
        'mbe_master_tracking'     => null,
        'tracking_warning'        => null,
        'public_checked_at'       => null,
        'public_misses'           => 0,
        'public_next_at'          => null,
    ];

    /** Colonnes de TRACKING_RESET que la table porte (base pas encore complétée : les autres seulement). */
    public static function trackingResetFields(): array {
        global $DB;

        return array_filter(
            self::TRACKING_RESET,
            static fn(string $field): bool => $DB->fieldExists(self::getTable(), $field),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Retourne l'expédition en cours (ni posée ni annulée) pour une imprimante + propriété.
     */
    public static function getActiveForPrinterProperty(int $printers_id, string $property): ?array {
        global $DB;

        $row = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                'printers_id'    => $printers_id,
                'toner_property' => $property,
                'statut'         => self::ACTIVE_STATUSES,
            ],
            'ORDER' => ['id DESC'],
            'LIMIT' => 1,
        ])->current();

        return is_array($row) ? $row : null;
    }

    /**
     * Enregistre une expédition « en attente », sans aucun mail : les notifications d'une
     * commande sont envoyées par createPurchaseOrder(), seul parcours d'envoi. Aucun stock
     * n'est consulté : le stock est dans Sage.
     * @param string|null $group_id UUID partagé par les expéditions d'une même commande.
     */
    public static function createFromAlert(
        int $printers_id,
        string $property,
        ?int $level,
        ?int $estimated_days,
        ?string $group_id = null,
        int $locations_id = 0
    ): int {
        global $DB;

        // Pas de vérification applicative ici (elle renvoyait silencieusement l'envoi
        // existant et perdait la course sur un double clic) : l'unicité d'un envoi en
        // cours par (imprimante, toner) est garantie par la clé unique uniq_active_slot.
        // Un doublon lève une exception (voir isDuplicateActiveError()).

        $mapping = PluginPrintgestionSnmpmapping::resolveForPrinter($printers_id, $property);
        $color   = is_array($mapping) ? (string)($mapping['toner_color'] ?? 'other') : 'other';

        $fields = PluginPrintgestionEntityscope::forPrinter($printers_id) + [
            'printers_id'    => $printers_id,
            'toner_property' => $property,
            'toner_color'    => $color,
            'statut'         => self::STATUS_PENDING,
            'level_at_alert' => $level,
            'estimated_days' => $estimated_days,
            'date_alert'     => date('Y-m-d H:i:s'),
            'users_id_tech'  => (int)(Session::getLoginUserID() ?: 0),
            'group_id'       => $group_id,
        ];
        // Lieu de livraison de cette cartouche, gardé avec elle : il sert de « dernier lieu choisi » à la commande suivante.
        $fields['locations_id'] = max(0, $locations_id);
        $DB->insert(self::getTable(), $fields);

        return (int)$DB->insertId();
    }

    /**
     * Dernier sous-lieu de livraison choisi pour une imprimante (expédition la plus récente qui garde un lieu), s'il
     * est toujours l'un des sous-lieux du lieu de l'imprimante ; 0 sinon. Une dernière livraison au lieu de
     * l'imprimante lui-même n'est pas reprise d'office : elle a pu être enregistrée avant que ses sous-lieux
     * existent, et proposer le lieu parent ferait oublier l'étage. Imprimante déplacée depuis : 0.
     */
    public static function getLastDeliveryLocation(int $printers_id, int $printer_locations_id): int {
        global $DB;

        if ($printers_id <= 0 || $printer_locations_id <= 0) {
            return 0;
        }
        $row = $DB->request([
            'SELECT' => ['locations_id'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['printers_id' => $printers_id, 'locations_id' => ['>', 0]],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        $last = is_array($row) ? (int) $row['locations_id'] : 0;
        return ($last > 0 && $last !== $printer_locations_id && PluginPrintgestionDeliverylocation::isWithin($last, $printer_locations_id)) ? $last : 0;
    }

    // ═══════════════════════════════════════════════════════════════════════
    //  COMMANDE DE CARTOUCHES (mail achats + Excel) — mono / multi-imprimantes
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Données d'UNE cartouche pour les mails de commande (Achats, planification,
     * courtoisie) et pour sa ligne du fichier Gesconso : client (nom d'entité, pour les
     * mails), imprimante, cartouche, lieu de livraison (le lieu demandé s'il est sous
     * celui de l'imprimante, sinon le sien), son commentaire sans les adresses mail
     * (Complément livraison) et couverture contrat. Le contenu du fichier est construit
     * par PluginPrintgestionGesconso::prepare().
     */
    /**
     * Aperçu d'une commande directe, sans écriture ni verrou : ce qui empêcherait d'écrire le fichier Gesconso
     * (référence non résolue, ligne en erreur) et ce qui mérite d'être vu avant l'envoi (notices). Affiché dans le
     * sous-formulaire « Commander » avant le clic.
     *
     * @param array $items      [['printers_id', 'property', 'locations_id' (facultatif : lieu de livraison choisi)]]
     * @param array $cartridges « printers_id|property » => ['ref', 'name'] : cartouche saisie dans la commande, pas
     *                          encore créée, contrôlée comme si elle existait (Cartridgesnmp::renderQuickLink())
     * @return array ['errors' => string[], 'line_errors' => clé => string[] (lignes bloquées),
     *                'labels' => clé => libellé, 'notices' => notices de Gesconso::prepare()]
     */
    public static function previewPurchaseOrder(array $items, array $cartridges = []): array {
        global $DB;

        $line_errors = [];
        $labels      = [];
        $lines       = [];
        $names       = [];
        $ids    = array_values(array_unique(array_map(static fn(array $i) => (int) $i['printers_id'], $items)));
        if (!empty($ids)) {
            foreach ($DB->request(['SELECT' => ['id', 'name'], 'FROM' => 'glpi_printers', 'WHERE' => ['id' => $ids]]) as $printer) {
                $names[(int) $printer['id']] = (string) $printer['name'];
            }
        }
        // Références de toutes les lignes de la commande en quelques requêtes.
        PluginPrintgestionSnmpmapping::preloadResolutions(array_map(static fn(array $i) => [(int) $i['printers_id'], (string) $i['property']], $items));
        foreach ($items as $item) {
            $printers_id = (int) $item['printers_id'];
            $property    = (string) $item['property'];
            $key         = $printers_id . '|' . $property;
            $label       = sprintf('%s — %s', $names[$printers_id] ?? ('#' . $printers_id), PluginPrintgestionManualreading::labelFor($property));
            $ref         = PluginPrintgestionSnmpmapping::resolveCartridge($printers_id, $property);
            $labels[$key] = $label;
            if ($ref['cartridgeitems_id'] <= 0 && !isset($cartridges[$key])) {
                $line_errors[$key] = [$label . ' : ' . $ref['message']];
                continue;
            }
            $row  = self::buildPurchaseRowData($printers_id, $property, (int) $ref['cartridgeitems_id'], (int) ($item['locations_id'] ?? 0));
            $line = [
                'key'               => $key,
                'label'             => $label,
                'printers_id'       => $printers_id,
                'locations_id'      => $row['locations_id'],
                'cartridgeitems_id' => (int) $ref['cartridgeitems_id'],
                'quantity'          => 1,
                'unit_price'        => null,
                'under_contract'    => $row['under_contract'],
                'date'              => date('Y-m-d'),
                'complement'        => $row['complement'],
            ];
            if ($ref['cartridgeitems_id'] <= 0) {
                $line['cartridge'] = ['ref' => (string) $cartridges[$key]['ref'], 'name' => (string) $cartridges[$key]['name']];
            }
            $lines[] = $line;
        }
        $gesconso = empty($lines) ? ['errors' => [], 'notices' => PluginPrintgestionGesconso::emptyNotices()] : PluginPrintgestionGesconso::prepare($lines);
        $line_errors += $gesconso['errors'];
        return [
            'errors'      => empty($line_errors) ? [] : array_merge(...array_values($line_errors)),
            'line_errors' => $line_errors,
            'labels'      => $labels,
            'notices'     => $gesconso['notices'],
        ];
    }

    public static function buildPurchaseRowData(int $printers_id, string $property, int $cartridgeitems_id, int $locations_id = 0): array {
        global $DB;

        $entity_name = $loc_comment = $printer_name = $location_name = '';
        $delivery_id = 0;

        $printer = new Printer();
        if ($printer->getFromDB($printers_id)) {
            $printer_name = (string)($printer->fields['name'] ?? '');

            $entity = new Entity();
            if ($entity->getFromDB((int)$printer->fields['entities_id'])) {
                $entity_name = (string)($entity->fields['name'] ?? '');
            }

            // Lieu de livraison (choisi sous celui de l'imprimante, sinon le sien) : complément = son commentaire, ou
            // celui du lieu parent le plus proche, sans les adresses mail (elles servent à la courtoisie, pas à Sage).
            $delivery_id   = PluginPrintgestionDeliverylocation::resolveForPrinter((int)($printer->fields['locations_id'] ?? 0), $locations_id);
            $delivery      = PluginPrintgestionDeliverylocation::describe($delivery_id, (int)$printer->fields['entities_id']);
            $loc_comment   = $delivery['complement'];
            $location_name = $delivery['completename'];
        }

        $cart_name = '';
        if ($cartridgeitems_id > 0) {
            $ci = $DB->request([
                'SELECT' => ['name'],
                'FROM'   => 'glpi_cartridgeitems',
                'WHERE'  => ['id' => $cartridgeitems_id],
                'LIMIT'  => 1,
            ])->current();
            if (is_array($ci)) {
                $cart_name = (string)($ci['name'] ?? '');
            }
        }
        if ($cart_name === '') {
            $cart_name = PluginPrintgestionSnmpmapping::getCartridgeLabelForProperty($printers_id, $property);
        }

        return [
            'client'         => $entity_name,
            'complement'     => $loc_comment,
            // Sous contrat (type « consommables inclus », contrat en cours) : prix 0 dans le fichier.
            'under_contract' => PluginPrintgestionContractrate::getConsumablesCoverage($printers_id)['under_contract'],
            'printers_id'    => $printers_id,
            'printer_name'   => $printer_name,
            'cartridge_name' => $cart_name,
            'property'       => $property,
            // Lieu de livraison retenu, gardé avec la commande : la courtoisie et un renvoi relisent celui-ci.
            'locations_id'   => $delivery_id,
            'location_name'  => $location_name,
        ];
    }

    /**
     * Crée une COMMANDE de cartouches (mono OU multi-imprimantes) :
     *   - 1 expédition par cartouche (statut pending, group_id commun)
     *   - 1 fichier Excel (1 cartouche/ligne) envoyé aux ACHATS, demandeur en copie,
     *     corps de mail générique (tout le détail est dans l'Excel).
     *
     * Le mail aux Achats EST la commande. Les expéditions et ce mail sont traités
     * dans une même transaction : si l'envoi échoue (ou si aucun destinataire Achats
     * n'est configuré), la transaction est annulée, rien n'est enregistré et la cause
     * est renvoyée. Sans cela, l'anti-doublon bloquait ensuite la re-commande d'une
     * cartouche que les Achats n'avaient jamais reçue.
     *
     * @param array $items [['printers_id'=>int,'property'=>string,'level'=>int,'days'=>?int], ...]
     * Anti-double-envoi : les verrous (envoi en cours, garde après pose, ticket récent)
     * sont réévalués côté serveur avant toute écriture ; une seule ligne sous verrou
     * bloquant fait refuser la commande entière (écran périmé, à recharger). Une ligne
     * en double dans la commande est écartée, une commande sous contournement passe
     * avec un avertissement.
     * Référence : la cartouche est résolue strictement (Snmpmapping::resolveCartridge) ;
     * une seule ligne sans référence résolue fait aussi refuser la commande entière —
     * jamais de ligne sans référence dans le fichier des Achats.
     *
     * @return array ['ok'=>bool,'created'=>int,'skipped'=>int (toujours 0, conservé pour
     *                compatibilité),'mail'=>bool,'rows'=>int,'error'=>string (si ok = false),
     *                'warnings'=>string[] (contournements, lignes en double, mails complémentaires)]
     */
    public static function createPurchaseOrder(array $items, bool $send_planif = false, bool $send_courtesy = false): array {
        global $DB;

        $result = [
            'ok'       => false,
            'created'  => 0,
            'skipped'  => 0,
            'mail'     => false,
            'rows'     => 0,
            'error'    => '',
            'warnings' => [],
        ];
        if (empty($items)) {
            $result['error'] = __('Aucune cartouche à commander.', 'printgestion');
            return $result;
        }

        // ── 1. Lignes valides, une seule fois chacune ──
        $clean = [];
        foreach ($items as $item) {
            $printers_id = (int)($item['printers_id'] ?? 0);
            $property    = trim((string)($item['property'] ?? ''));
            if ($printers_id <= 0 || $property === '') {
                continue;
            }
            $key = $printers_id . '|' . $property;
            if (isset($clean[$key])) {
                // La même cartouche deux fois dans une commande serait déjà un double envoi.
                $result['warnings'][] = sprintf(
                    __('Ligne en double ignorée : toner %1$s de l\'imprimante #%2$d.', 'printgestion'),
                    PluginPrintgestionManualreading::labelFor($property),
                    $printers_id
                );
                continue;
            }
            $days = (isset($item['days']) && $item['days'] !== null) ? (int)$item['days'] : null;
            $clean[$key] = [
                'printers_id'  => $printers_id,
                'property'     => $property,
                // Toner sans pourcentage (état de l'imprimante) : aucun niveau, son état à la place.
                'level'        => isset($item['level']) && $item['level'] !== null ? (int) $item['level'] : null,
                'level_state'  => (string) ($item['level_state'] ?? '') !== '' ? (string) $item['level_state'] : null,
                'days'         => ($days !== null && $days > 0) ? $days : null,
                // Lieu de livraison demandé : vérifié par buildPurchaseRowData() (sous le lieu de l'imprimante, sinon le sien).
                'locations_id' => max(0, (int)($item['locations_id'] ?? 0)),
            ];
        }
        if (empty($clean)) {
            $result['error'] = __('Aucune cartouche valide à commander.', 'printgestion');
            return $result;
        }

        // ── 2. Verrous anti-double-envoi, évalués côté serveur (niveau relu dans l'inventaire) ──
        // Une seule ligne verrouillée fait refuser la commande entière : l'écran était
        // périmé (autre commande, pose, ticket…) et doit être rechargé avant de recommander.
        $printer_names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => ['id' => array_values(array_unique(array_column($clean, 'printers_id')))],
        ]) as $printer_row) {
            $printer_names[(int)$printer_row['id']] = (string)$printer_row['name'];
        }

        $locks   = PluginPrintgestionGuard::evaluateLive(array_values($clean));
        $refused = [];
        foreach ($clean as $key => $c) {
            $label = sprintf(
                '%s — %s',
                $printer_names[$c['printers_id']] ?? ('#' . $c['printers_id']),
                PluginPrintgestionManualreading::labelFor((string) $c['property'])
            );

            // Référence de cartouche : résolution stricte, pas de ligne sans référence.
            $ref = PluginPrintgestionSnmpmapping::resolveCartridge($c['printers_id'], $c['property']);
            if ($ref['cartridgeitems_id'] <= 0) {
                $refused[] = $label . ' : ' . $ref['message'];
                continue;
            }
            $clean[$key]['cartridgeitems_id'] = (int)$ref['cartridgeitems_id'];

            $lock = $locks[$key] ?? null;
            if ($lock === null) {
                continue;
            }
            if ($lock['blocking']) {
                $refused[] = $label . ' : ' . $lock['message'];
            } else {
                $result['warnings'][] = __('Commandé sous contournement', 'printgestion') . ' — ' . $label . ' : ' . $lock['message'];
            }
        }
        if (!empty($refused)) {
            $shown = array_slice($refused, 0, self::MAIL_LIST_MAX);
            if (count($refused) > self::MAIL_LIST_MAX) {
                $shown[] = sprintf(__('… et %d autre(s)', 'printgestion'), count($refused) - self::MAIL_LIST_MAX);
            }
            $result['warnings'] = [];
            $result['error']    = sprintf(
                __('Commande non passée : %d cartouche(s) non commandable(s) (verrou anti-double-envoi ou référence de cartouche non résolue). Rechargez l\'écran. Aucune expédition n\'a été enregistrée.', 'printgestion'),
                count($refused)
            ) . "\n- " . implode("\n- ", $shown);
            return $result;
        }

        // ── 3. Préparation, sans écriture : lignes du fichier Gesconso et expéditions à créer ──
        $rows      = [];
        $to_create = [];
        $lines     = [];
        foreach ($clean as $key => $c) {
            $cartridgeitems_id = $c['cartridgeitems_id'];

            $row = self::buildPurchaseRowData($c['printers_id'], $c['property'], $cartridgeitems_id, $c['locations_id']);
            // Niveau / jours restants : utilisés par le mail planif (envoi simple)
            $row['level'] = $c['level'];
            $row['days']  = $c['days'];
            if ($c['level_state'] !== null) {
                $row['level_state'] = $c['level_state'];
            }
            $rows[] = $row;

            $to_create[] = [
                'printers_id'  => $c['printers_id'],
                'property'     => $c['property'],
                'level'        => $c['level'],
                'days'         => $c['days'],
                'locations_id' => $row['locations_id'],
            ];

            $lines[] = [
                'key'               => $key,
                'label'             => sprintf('%s — %s', $printer_names[$c['printers_id']] ?? ('#' . $c['printers_id']), PluginPrintgestionManualreading::labelFor((string) $c['property'])),
                'printers_id'       => $c['printers_id'],
                'locations_id'      => $row['locations_id'],
                'cartridgeitems_id' => $cartridgeitems_id,
                'quantity'          => 1,
                'unit_price'        => null, // hors contrat : prix laissé aux Achats
                'under_contract'    => $row['under_contract'],
                'date'              => date('Y-m-d'),
                'complement'        => $row['complement'],
            ];
        }
        $result['rows'] = count($rows);

        // Contrôles avant export : une seule ligne impossible à écrire dans le fichier
        // Gesconso (code client, adresse de livraison ou référence article absents) fait
        // refuser la commande entière, avec la liste des lignes en défaut.
        $gesconso = PluginPrintgestionGesconso::prepare($lines);
        if (!empty($gesconso['errors'])) {
            $messages = array_merge(...array_values($gesconso['errors']));
            $shown    = array_slice($messages, 0, self::MAIL_LIST_MAX);
            if (count($messages) > self::MAIL_LIST_MAX) {
                $shown[] = sprintf(__('… et %d autre(s)', 'printgestion'), count($messages) - self::MAIL_LIST_MAX);
            }
            $result['warnings'] = [];
            $result['error']    = sprintf(
                __('Commande non passée : %d cartouche(s) ne peuvent pas être écrites dans le fichier Gesconso. Aucune expédition n\'a été enregistrée.', 'printgestion'),
                count($gesconso['errors'])
            ) . "\n- " . implode("\n- ", $shown);
            return $result;
        }
        $result['warnings'] = array_merge($result['warnings'], $gesconso['warnings']);

        try {
            $file = PluginPrintgestionGesconso::write($gesconso['rows']);
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('commande', 'Fichier Gesconso non généré.', $e);
            $result['error'] = __('Commande non passée : le fichier Gesconso n\'a pas pu être généré (détail dans le journal printgestion). Aucune expédition n\'a été enregistrée.', 'printgestion');
            return $result;
        }

        try {
            // ── 4. Enregistrement (expéditions, fichier archivé, transmission en attente), puis mail aux Achats ──
            // Enregistrer d'abord : un mail parti sur une commande non enregistrée ferait recommander la cartouche.
            $group_id = self::generateUuid();
            $DB->beginTransaction();
            // DBmysql n'expose pas l'état de la transaction : suivi local, pour ne jamais
            // appeler rollBack() hors transaction (qui lèverait une nouvelle exception).
            $in_transaction = true;
            $archive        = null; // Document créé, pour nettoyer sa copie si la transaction est annulée
            try {
                $expedition_ids = [];
                foreach ($to_create as $c) {
                    $expeditions_id = self::createFromAlert($c['printers_id'], $c['property'], $c['level'], $c['days'], $group_id, $c['locations_id']);
                    if ($expeditions_id > 0) {
                        $result['created']++;
                        $expedition_ids[] = $expeditions_id;
                    }
                }

                // Archivage du fichier transmis, rattaché aux expéditions : dans la transaction,
                // une commande n'est jamais passée sans sa preuve.
                $documents_id = PluginPrintgestionGesconso::archive(
                    $file,
                    sprintf(__('Commande directe envoyée aux Achats le %1$s par %2$s (%3$d ligne(s)).', 'printgestion'), Html::convDateTime(date('Y-m-d H:i:s')), getUserName((int) Session::getLoginUserID()), count($rows)),
                    array_map(static fn(int $id) => [self::class, $id], $expedition_ids)
                );
                $archive = new Document();
                $archive->getFromDB($documents_id);

                // Mails cochés à la commande, gardés avec elle : un « Renvoyer aux Achats » les envoie aussi.
                $order_id = PluginPrintgestionPurchaseorder::record($group_id, PluginPrintgestionPurchaseorder::SOURCE_DIRECT, $documents_id, $rows, $send_planif, $send_courtesy);
                $DB->commit();
                $in_transaction = false;
            } catch (Throwable $e) {
                \Glpi\Error\ErrorHandler::logCaughtException($e);
                if ($in_transaction) {
                    try {
                        $DB->rollBack();
                    } catch (Throwable $rollback_error) {
                        // Annulation impossible : tracée ; la réponse reste un échec explicite.
                        \Glpi\Error\ErrorHandler::logCaughtException($rollback_error);
                    }
                    if ($archive !== null) {
                        PluginPrintgestionGesconso::removeOrphanArchive($archive->fields);
                    }
                }
                $result['created'] = 0;
                $result['error']   = $e->getCode() === PluginPrintgestionGesconso::ARCHIVE_FAILURE
                    ? $e->getMessage()
                    : (self::isDuplicateActiveError($e)
                    ? __('Commande non passée : un autre envoi vient d\'être enregistré pour une de ces cartouches (commande simultanée). Rechargez l\'écran. Aucune expédition n\'a été enregistrée.', 'printgestion')
                    : __('Commande non passée : erreur technique pendant l\'enregistrement (détail dans le journal d\'erreurs GLPI). Aucune expédition n\'a été enregistrée, rien n\'a été envoyé aux Achats.', 'printgestion'));
                return $result;
            }
            $result['ok']       = true;
            $result['order_id'] = $order_id; // fichier archivé téléchargeable (Purchaseorder::getDownloadURL())

            // Commande enregistrée : mail aux Achats. En cas d'échec, elle reste enregistrée et verrouillée,
            // « non transmise », à renvoyer (jamais annulée ni renvoyée automatiquement).
            $sent = PluginPrintgestionPurchaseorder::send($order_id);
            $result['mail'] = $sent['ok'];
            if (!$sent['ok']) {
                $result['not_sent'] = PluginPrintgestionPurchaseorder::getNotSentMessage($sent['error']);
            }

            // ── 5. Mails complémentaires, seulement si la commande est transmise : non bloquants, mais jamais passés sous
            //       silence ; une seule fois par commande (un renvoi ne les refait pas). ──
            if ($sent['ok']) {
                $result['warnings'] = array_merge($result['warnings'], PluginPrintgestionPurchaseorder::sendFollowUps($order_id, $send_planif, $send_courtesy));
            }
        } finally {
            // Fichier temporaire supprimé dans tous les cas : succès, échec ou exception.
            if (is_file($file['path'])) {
                @unlink($file['path']);
            }
        }

        PluginPrintgestionAlert::invalidateCache();

        return $result;
    }

    /**
     * Balises agrégées pour le mail de commande achats (gabarit_achat).
     * Le détail ligne par ligne est dans l'Excel joint ; le corps reste synthétique.
     */
    public static function buildPurchaseBalises(array $rows): array {
        $uniq = function (string $key) use ($rows): array {
            $vals = [];
            foreach ($rows as $r) {
                $v = trim((string)($r[$key] ?? ''));
                if ($v !== '') {
                    $vals[$v] = $v;
                }
            }
            return array_values($vals);
        };
        $clients  = $uniq('client');
        $printers = $uniq('printer_name');
        $carts    = $uniq('cartridge_name');

        return [
            '##printgestion.count##'     => (string)count($rows),
            '##printgestion.client##'    => count($clients) > 1
                ? sprintf(__('%d clients', 'printgestion'), count($clients))
                : (string)($clients[0] ?? ''),
            '##printgestion.printer##'   => count($printers) > 1
                ? sprintf(__('%d imprimantes', 'printgestion'), count($printers))
                : (string)($printers[0] ?? ''),
            '##printgestion.cartridge##' => implode(', ', $carts),
        ];
    }

    /**
     * Mail de commande aux Achats d'une commande enregistrée : notification native « Commande aux Achats »
     * (rôle Achats, auteur en copie), fichier Gesconso archivé joint — c'est le document de la commande —,
     * envoyée tout de suite. L'appelant (Purchaseorder::send()) sait si elle est partie.
     *
     * @return array ['ok' => bool, 'error' => string] — error renseigné quand ok = false.
     */
    public static function sendPurchaseOrderMail(PluginPrintgestionPurchaseorder $order): array {
        $rows = json_decode((string) ($order->fields['mail_rows'] ?? ''), true);
        if (!is_array($rows) || empty($rows)) {
            return ['ok' => false, 'error' => __('Aucune ligne à commander.', 'printgestion')];
        }

        // Au moins un destinataire Achats valide est OBLIGATOIRE : l'auteur seul en destinataire ne vaut pas
        // commande (les Achats ne la recevraient jamais).
        if (empty(PluginPrintgestionAlert::resolveRecipientsForRole('achat'))) {
            return [
                'ok'    => false,
                'error' => __('Commande non envoyée : aucun destinataire Achats avec une adresse email valide n\'est configuré (Configuration → Print Gestion → Rôles & notifications).', 'printgestion'),
            ];
        }

        // Le fichier archivé, rattaché à la commande : la notification l'attache (attach_documents).
        PluginPrintgestionNotify::ensureDocumentLink($order, (int) ($order->fields['documents_id'] ?? 0));
        $sent = PluginPrintgestionNotify::raise($order, 'purchaseorder_sent', ['rows' => array_values($rows)]);
        if (!$sent['ok']) {
            return [
                'ok'    => false,
                'error' => sprintf(
                    __('Commande non envoyée : échec de l\'envoi du mail aux Achats (%s).', 'printgestion'),
                    $sent['error'] !== '' ? $sent['error'] : __('cause inconnue', 'printgestion')
                ),
            ];
        }
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Destinataires du mail de courtoisie pour une imprimante livrée au lieu donné — la première source qui donne
     * au moins une adresse, dans cet ordre :
     *   1. les adresses mail du commentaire du lieu de livraison, sinon du lieu parent le plus proche qui en porte
     *      (toutes : plusieurs contacts possibles ; noms et téléphones du commentaire ignorés) ;
     *   2. l'utilisateur de la fiche imprimante (champ « Utilisateur »), à son adresse par défaut ;
     *   3. l'adresse de messagerie de l'entité de l'imprimante, sinon d'un parent jusqu'à l'entité qui porte le
     *      code client.
     * Aucune : pas de destinataire, l'appelant le signale. Seuls les lieux et entités du client sont lus
     * (PluginPrintgestionDeliverylocation).
     *
     * @param int $locations_id Lieu de livraison gardé avec la commande ; -1 : non gardé (lieu de l'imprimante)
     * @return array ['recipients' => [['email', 'name', 'language', 'usertype'(, 'users_id')]],
     *                'source' => 'location'|'user'|'entity'|'', 'from' => string (lieu ou entité d'où viennent les adresses)]
     */
    public static function resolveCourtesyRecipients(int $printers_id, int $locations_id = -1): array {
        $none    = ['recipients' => [], 'source' => '', 'from' => ''];
        $printer = new Printer();
        if (!$printer->getFromDB($printers_id)) {
            return $none;
        }
        $entities_id = (int) $printer->fields['entities_id'];
        $external    = static fn(array $emails) => array_map(static fn(string $email) => [
            'email'    => $email,
            'name'     => '',
            'language' => '',
            'usertype' => NotificationTarget::EXTERNAL_USER,
        ], $emails);

        $delivery = PluginPrintgestionDeliverylocation::describe(
            $locations_id >= 0 ? $locations_id : (int) $printer->fields['locations_id'],
            $entities_id
        );
        if (!empty($delivery['emails'])) {
            return ['recipients' => $external($delivery['emails']), 'source' => 'location', 'from' => $delivery['emails_from']];
        }
        $uid = (int) ($printer->fields['users_id'] ?? 0);
        if ($uid > 0) {
            $users = PluginPrintgestionAlert::resolveUsers([$uid]);
            if (!empty($users)) {
                return ['recipients' => $users, 'source' => 'user', 'from' => getUserName($uid)];
            }
        }
        $entity = PluginPrintgestionDeliverylocation::entityEmails($entities_id);
        if (!empty($entity['emails'])) {
            return [
                'recipients' => $external($entity['emails']),
                'source'     => 'entity',
                'from'       => Dropdown::getDropdownName('glpi_entities', $entity['entities_id']),
            ];
        }
        return $none;
    }

    /**
     * Mail de planification (logistique) d'une commande — notification native, envoyée tout de suite :
     *   - 1 cartouche  → « Cartouche à expédier » (détail unitaire client / imprimante / cartouche) ;
     *   - N cartouches → « Cartouches à expédier, envoi groupé », client sur chaque ligne, fichier Gesconso joint.
     * Chacune se rabat sur l'autre si elle est inactive (le gabarit groupé manquait : le gabarit simple servait).
     * Rôle Planification et auteur en copie.
     */
    protected static function sendOrderPlanifMail(PluginPrintgestionPurchaseorder $order): bool {
        $rows = json_decode((string) ($order->fields['mail_rows'] ?? ''), true);
        if (!is_array($rows) || empty($rows)) {
            return false;
        }
        $events = count($rows) === 1
            ? ['purchaseorder_planif', 'purchaseorder_planif_group']
            : ['purchaseorder_planif_group', 'purchaseorder_planif'];
        foreach ($events as $event) {
            if (!PluginPrintgestionNotify::isActive(PluginPrintgestionPurchaseorder::class, $event)) {
                continue;
            }
            if ($event === 'purchaseorder_planif_group') {
                PluginPrintgestionNotify::ensureDocumentLink($order, (int) ($order->fields['documents_id'] ?? 0));
            }
            $sent = PluginPrintgestionNotify::raise($order, $event, ['rows' => array_values($rows)]);
            if (!$sent['ok']) {
                PluginPrintgestionLogger::warning('commande', sprintf('Transmission #%d : mail à la planification (%s) non parti : %s.', $order->getID(), $event, $sent['error']));
            }
            return $sent['ok'];
        }
        return false;
    }

    /**
     * Mail de courtoisie au client — regroupé par DESTINATAIRE : si le même contact couvre plusieurs imprimantes
     * (ex. 3 cartouches pour 3 imprimantes du même client), il reçoit UN seul mail listant toutes ses imprimantes.
     * Destinataires : resolveCourtesyRecipients() (lieu de livraison, utilisateur de l'imprimante, entité).
     * Notification native « Courtoisie client » (balise ##printgestion.printers_list##), un envoi par contact.
     */
    /**
     * Mails qui suivent une commande transmise aux Achats, les mêmes quel que soit le chemin (Commander depuis les
     * alertes, export des demandes) : planification (logistique) et courtoisie client. Non bloquants, jamais passés
     * sous silence : chaque mail qui ne part pas donne un avertissement.
     *
     * @return string[] avertissements à montrer à l'auteur de la commande
     */
    public static function sendFollowUpMails(int $order_id, bool $send_planif, bool $send_courtesy): array {
        $warnings = [];
        $order    = new PluginPrintgestionPurchaseorder();
        if ($order_id <= 0 || !$order->getFromDB($order_id)) {
            return $warnings;
        }
        // Notification désactivée : choix de l'administrateur, rien à envoyer ni à signaler.
        $active        = self::followUpMailsActive();
        $send_planif   = $send_planif && $active['planif'];
        $send_courtesy = $send_courtesy && $active['courtesy'];
        if ($send_planif && !self::sendOrderPlanifMail($order)) {
            $warnings[] = __('Commande envoyée aux Achats, mais le mail à la planification n\'est pas parti (notification inactive ou sans destinataire, ou erreur d\'envoi).', 'printgestion');
        }
        if ($send_courtesy) {
            $courtesy = self::sendOrderCourtesyMails($order);
            if ($courtesy['no_template']) {
                $warnings[] = __('Mail de courtoisie non envoyé : notification « Courtoisie client » inactive (Configuration → Notifications).', 'printgestion');
            }
            if ($courtesy['no_contact'] > 0) {
                $warnings[] = sprintf(
                    __('Mail de courtoisie non envoyé pour %d imprimante(s) : aucune adresse trouvée (commentaire du lieu de livraison ou d\'un lieu parent, utilisateur de la fiche imprimante, adresse de messagerie de l\'entité).', 'printgestion'),
                    $courtesy['no_contact']
                );
            }
            if ($courtesy['failed'] > 0) {
                $warnings[] = sprintf(
                    __('Échec d\'envoi de %d mail(s) de courtoisie.', 'printgestion'),
                    $courtesy['failed']
                );
            }
        }
        return $warnings;
    }

    /**
     * Mails qui suivent une commande, tels que réglés dans Configuration → Notifications : « planif » (« Cartouche à
     * expédier » ou « Cartouches à expédier, envoi groupé » active) et « courtesy » (« Courtoisie client » active).
     *
     * @return array ['planif' => bool, 'courtesy' => bool]
     */
    public static function followUpMailsActive(): array {
        return [
            'planif'   => PluginPrintgestionNotify::isActive(PluginPrintgestionPurchaseorder::class, 'purchaseorder_planif')
                || PluginPrintgestionNotify::isActive(PluginPrintgestionPurchaseorder::class, 'purchaseorder_planif_group'),
            'courtesy' => PluginPrintgestionNotify::isActive(PluginPrintgestionPurchaseorder::class, 'purchaseorder_courtesy'),
        ];
    }

    /**
     * Case d'un mail qui suit la commande (fenêtre « Commander », écran d'envoi des demandes) : cochée par défaut si sa
     * notification est active ; sinon grisée, décochée, avec la raison — on sait pourquoi rien ne partira.
     */
    public static function renderFollowUpCheckbox(string $name, string $id, string $icon, string $label, bool $active): string {
        $esc = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        return "<div class='form-check my-1'><input type='checkbox' class='form-check-input' name='" . $esc($name) . "' value='1' id='" . $esc($id) . "'"
            . ($active ? ' checked' : ' disabled') . ">"
            . "<label class='form-check-label" . ($active ? '' : ' text-muted') . "' for='" . $esc($id) . "'><i class='" . $esc($icon) . " me-1'></i>" . $esc($label)
            . ($active ? '' : ' — ' . $esc(__('désactivé dans Configuration → Notifications', 'printgestion')))
            . "</label></div>";
    }

    /**
     * Clé d'un contact de courtoisie : ses adresses, triées. Un contact servi pour une commande ne l'est plus jamais
     * pour elle (courtesy_done), quel que soit le chemin qui relance les mails.
     */
    public static function courtesyKey(array $users): string {
        $emails = array_map(static fn(array $u) => strtolower(trim((string) $u['email'])), $users);
        sort($emails);
        return implode(',', $emails);
    }

    protected static function sendOrderCourtesyMails(PluginPrintgestionPurchaseorder $order): array {
        global $DB;

        // Bilan renvoyé à l'appelant : rien ne doit rester non signalé.
        $stats = ['sent' => 0, 'failed' => 0, 'no_contact' => 0, 'no_template' => false, 'already' => 0];
        if (!PluginPrintgestionNotify::isActive(PluginPrintgestionPurchaseorder::class, 'purchaseorder_courtesy')) {
            $stats['no_template'] = true;
            return $stats;
        }
        $rows = json_decode((string) ($order->fields['mail_rows'] ?? ''), true);
        if (!is_array($rows)) {
            return $stats;
        }

        // 1 entrée par imprimante (plusieurs cartouches possibles par imprimante)
        $byPrinter = [];
        foreach ($rows as $r) {
            $pid = (int)($r['printers_id'] ?? 0);
            if ($pid > 0 && !isset($byPrinter[$pid])) {
                $byPrinter[$pid] = $r;
            }
        }

        // Regroupe les imprimantes partageant exactement les mêmes destinataires (lieu de livraison gardé avec la
        // commande ; une commande enregistrée avant lui retombe sur le lieu actuel de l'imprimante).
        $groups = [];
        foreach ($byPrinter as $pid => $r) {
            $users = self::resolveCourtesyRecipients($pid, isset($r['locations_id']) ? (int) $r['locations_id'] : -1)['recipients'];
            if (empty($users)) {
                $stats['no_contact']++;
                continue;
            }
            $key = self::courtesyKey($users);
            if (!isset($groups[$key])) {
                $groups[$key] = ['users' => $users, 'printers' => []];
            }
            $groups[$key]['printers'][] = $r;
        }

        // Contacts déjà servis pour cette commande : jamais deux fois, si ces mails venaient à être relancés. Ils ne
        // le sont pas d'eux-mêmes : la réservation de PluginPrintgestionPurchaseorder::sendFollowUps() n'en permet
        // qu'un passage, et un mail en échec est signalé à l'auteur de la commande, pas refait plus tard (des heures
        // après, à des contacts peut-être changés). Par la file de GLPI (réglage courtesy_queued, par défaut), chaque
        // mail est mis en file et noté aussitôt : une grosse commande ne s'arrête pas à mi-chemin d'une page, la tâche
        // queuednotification les envoie et refait elle-même les envois refusés par le serveur de mail.
        $tracked = $DB->fieldExists(PluginPrintgestionPurchaseorder::getTable(), 'courtesy_done');
        $done    = $tracked ? (json_decode((string) ($order->fields['courtesy_done'] ?? ''), true) ?: []) : [];
        $queued  = PluginPrintgestionConfig::getTonerSetting('courtesy_queued') === 1;
        foreach ($groups as $key => $g) {
            if (in_array($key, $done, true)) {
                $stats['already']++;
                continue;
            }
            $sent = PluginPrintgestionNotify::raise($order, 'purchaseorder_courtesy', ['rows' => $g['printers'], 'recipients' => $g['users'], 'queued' => $queued]);
            if (!$sent['ok']) {
                PluginPrintgestionLogger::warning('commande', sprintf('Transmission #%d : mail de courtoisie non parti : %s.', $order->getID(), $sent['error']));
                $stats['failed']++;
                continue;
            }
            $stats['sent']++;
            if ($tracked) {
                $done[] = $key;
                $DB->update(PluginPrintgestionPurchaseorder::getTable(), ['courtesy_done' => json_encode($done, JSON_UNESCAPED_UNICODE)], ['id' => $order->getID()]);
            }
        }

        return $stats;
    }

    /**
     * Vrai si l'exception est la violation de la clé unique « un seul envoi en cours
     * par imprimante et toner » (erreur MySQL/MariaDB 1062 sur uniq_active_slot).
     */
    public static function isDuplicateActiveError(Throwable $e): bool {
        $message = $e->getMessage();
        return str_contains($message, 'uniq_active_slot')
            || (str_contains($message, '(1062)') && str_contains($message, 'glpi_plugin_printgestion_expeditions'));
    }

    /**
     * Génère un UUID v4 (RFC 4122) sans dépendance externe : 36 caractères, la taille de
     * la colonne group_id (commande directe et export des demandes d'envoi).
     */
    public static function generateUuid(): string {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    /**
     * Passe une expédition au statut "shipped" après saisie par la planif.
     * Seul un envoi commandé (en attente) peut être marqué expédié : un envoi déjà
     * expédié, livré, posé ou annulé n'est ni modifié ni rouvert ici.
     */
    public static function markShipped(int $expedition_id, string $carrier, string $tracking, ?int $bl_surveys_id = null): bool {
        global $DB;

        // Transporteur inconnu ou non choisi : refus, jamais « Autre » en silence.
        if (!in_array($carrier, self::CARRIERS_OFFERED, true)) {
            return false;
        }

        // Nouveau départ : ce qu'un suivi aurait dit d'un ancien numéro ne vaut plus.
        $data = [
            'statut'            => self::STATUS_SHIPPED,
            'transport_carrier' => $carrier,
            'transport_number'  => trim($tracking),
            'date_shipped'      => date('Y-m-d H:i:s'),
            'users_id_planif'   => (int)(Session::getLoginUserID() ?: 0),
        ] + self::trackingResetFields();
        if ($bl_surveys_id !== null && $bl_surveys_id > 0) {
            $data['bl_surveys_id'] = $bl_surveys_id;
        }

        $ok = $DB->update(self::getTable(), $data, [
            'id'     => $expedition_id,
            'statut' => self::STATUS_PENDING,
        ]) && $DB->getAffectedRows() > 0;
        if ($ok) {
            self::onShipped($expedition_id);
        }
        return $ok;
    }

    /**
     * Ce qui suit un passage à « Expédiée » (markShipped(), fenêtre « Modifier expédition ») : écran des alertes à jour,
     * information de suivi au commercial, question « cartouche posée avant l'envoi » tranchée (la commande part).
     */
    public static function onShipped(int $expedition_id): void {
        self::syncAlertView($expedition_id);
        self::notifyShippedToCommercial($expedition_id);
        self::resolveAlertsOf($expedition_id, [PluginPrintgestionAlert::ALERT_EARLY_INSTALL]);
    }

    /**
     * Écran des alertes : sa table est recalculée par une tâche automatique, et la colonne
     * « Envoi en cours » y gardait « En attente » jusqu'au recalcul suivant — juste après
     * « Confirmer expédition », on croyait l'envoi non enregistré. Le statut de l'imprimante
     * et du toner de cette expédition y est reporté tout de suite ; le recalcul refait le reste.
     */
    protected static function syncAlertView(int $expedition_id): void {
        global $DB;

        $exp = $DB->request([
            'SELECT' => ['printers_id', 'toner_property', 'statut'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['id' => $expedition_id],
            'LIMIT'  => 1,
        ])->current();
        if (!$exp) {
            return;
        }
        $DB->update(PluginPrintgestionAlertview::getTable(), ['expedition_statut' => (string) $exp['statut']], [
            'printers_id'    => (int) $exp['printers_id'],
            'toner_property' => (string) $exp['toner_property'],
            'has_expedition' => 1,
        ]);
    }

    /** Expédition partie : notification native « Suivi de colis » au rôle Commercial (transporteur, numéro). */
    protected static function notifyShippedToCommercial(int $expedition_id): void {
        if (!PluginPrintgestionNotify::isActive(self::class, 'expedition_shipped')) {
            return;
        }
        $expedition = new self();
        if (!$expedition->getFromDB($expedition_id)) {
            return;
        }
        $sent = PluginPrintgestionNotify::raise($expedition, 'expedition_shipped');
        if (!$sent['ok'] && $sent['reason'] !== 'no_recipient') {
            PluginPrintgestionLogger::warning('expedition', sprintf('Expédition #%d : information de suivi au commercial non partie : %s.', $expedition_id, $sent['error']));
        }
    }

    /**
     * Appelée depuis cartridgehistory quand une pose est détectée (hausse de niveau) :
     * clôt l'envoi en cours de cette imprimante et de ce toner. Avec la confirmation
     * manuelle, c'est le seul événement qui clôt un envoi (« livrée » ne le fait pas).
     *
     * Seul un envoi parti (expédié, en transit, livré) est clos : une commande encore en attente n'a pas pu être
     * posée. La cartouche posée vient d'ailleurs (stock du client, technicien) : la commande est gardée et une alerte
     * « cartouche posée avant l'envoi » laisse le technicien décider — la garder ou l'annuler (réglage
     * early_install_alert ; éteint : close comme posée, comme avant).
     *
     * @return string 'installed' | 'early' | '' (aucun envoi en cours)
     */
    public static function markInstalledOnDetection(int $printers_id, string $property, string $detected_at, ?int $level = null): string {
        global $DB;

        $active = self::getActiveForPrinterProperty($printers_id, $property);
        if ($active === null) {
            return '';
        }
        if ((string) $active['statut'] === self::STATUS_PENDING
            && PluginPrintgestionConfig::getTonerSetting('early_install_alert') === 1) {
            // L'alerte ne s'écrit pas (type absent de l'énumération, SQL strict) : la pose reste enregistrée, et la
            // commande est close comme avant plutôt que de faire échouer toute la détection.
            try {
                self::logEarlyInstall($active, $level, $detected_at);
                return 'early';
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('expedition', sprintf(
                    'Expédition #%d en attente, pose détectée le %s : alerte « posée avant l\'envoi » non enregistrée, commande close comme posée.',
                    (int) $active['id'],
                    $detected_at
                ), $e);
            }
        }

        $DB->update(self::getTable(), [
            'statut'         => self::STATUS_INSTALLED,
            'date_installed' => $detected_at,
            'date_delivered' => !empty($active['date_delivered']) ? $active['date_delivered'] : $detected_at,
        ], ['id' => (int)$active['id']]);
        return 'installed';
    }

    /**
     * Alerte « cartouche posée avant l'envoi » sur une commande en attente : une seule ouverte par commande. Rangée
     * dans la table des alertes, comme « mauvaise imprimante » (entité de l'envoi, figée à sa création).
     */
    private static function logEarlyInstall(array $expedition, ?int $level, string $detected_at): void {
        global $DB;

        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_printgestion_alerts',
            'WHERE'  => ['alert_type' => PluginPrintgestionAlert::ALERT_EARLY_INSTALL, 'expeditions_id' => (int) $expedition['id'], 'is_resolved' => 0],
            'LIMIT'  => 1,
        ])->current();
        if (is_array($existing)) {
            return;
        }
        $DB->insert('glpi_plugin_printgestion_alerts', [
            'entities_id'    => (int) $expedition['entities_id'],
            'is_recursive'   => (int) ($expedition['is_recursive'] ?? 0),
            'alert_type'     => PluginPrintgestionAlert::ALERT_EARLY_INSTALL,
            'printers_id'    => (int) $expedition['printers_id'],
            'expeditions_id' => (int) $expedition['id'],
            'toner_property' => (string) $expedition['toner_property'],
            'level_percent'  => $level,
            'date_alert'     => $detected_at,
            'is_resolved'    => 0,
            'mail_sent'      => 0,
        ]);
        PluginPrintgestionLogger::warning('expedition', sprintf(
            'Expédition #%d encore en attente : pose détectée le %s sur l\'imprimante #%d (%s). Commande gardée, à garder ou à annuler.',
            (int) $expedition['id'],
            $detected_at,
            (int) $expedition['printers_id'],
            (string) $expedition['toner_property']
        ));
    }

    /**
     * Cron : rappel si une cartouche expédiée (expédiée, en transit ou livrée) n'est
     * toujours pas posée plus de reminder_days après l'expédition.
     */
    public static function sendInstallReminders(): int {
        global $DB;

        $config = PluginPrintgestionConfig::getInstance();
        $reminder_days = max(1, (int)($config->fields['reminder_days'] ?? 7));
        // Interrupteur « toujours pas changée » éteint (configuration) : ni alerte ni mail de rappel.
        if (!PluginPrintgestionConfig::isInstallReminderEnabled()
            || !PluginPrintgestionNotify::isActive(self::class, 'expedition_reminder')) {
            return 0;
        }

        $cutoff = date('Y-m-d H:i:s', strtotime("-{$reminder_days} days"));

        $expeditions = iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => [
                // « Livrée » n'est pas « posée » : le rappel continue jusqu'à la pose.
                'statut'       => ['shipped', 'transit', 'delivered'],
                'date_shipped' => ['<=', $cutoff],
            ],
        ]), false);
        if (empty($expeditions)) {
            return 0;
        }

        // Anti-doublon 24 h, noms des imprimantes et des clients : trois requêtes pour tous les envois.
        $recent = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'toner_property'],
            'FROM'   => 'glpi_plugin_printgestion_alerts',
            'WHERE'  => [
                'alert_type' => 'no_install_reminder',
                'date_alert' => ['>=', date('Y-m-d H:i:s', strtotime('-24 hours'))],
            ],
        ]) as $alert) {
            $recent[(int) $alert['printers_id'] . '|' . mb_strtolower((string) $alert['toner_property'])] = true;
        }
        $printer_names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => 'glpi_printers',
            'WHERE'  => ['id' => array_values(array_unique(array_map(static fn(array $e) => (int) $e['printers_id'], $expeditions)))],
        ]) as $printer) {
            $printer_names[(int) $printer['id']] = (string) $printer['name'];
        }
        $entity_names = [];
        foreach ($DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM'   => 'glpi_entities',
            'WHERE'  => ['id' => array_values(array_unique(array_map(static fn(array $e) => (int) $e['entities_id'], $expeditions)))],
        ]) as $entity) {
            $entity_names[(int) $entity['id']] = (string) $entity['completename'];
        }

        // Collecte des expéditions en retard (anti-doublon 24h conservé par item)
        $items = [];
        foreach ($expeditions as $exp) {
            if (isset($recent[(int) $exp['printers_id'] . '|' . mb_strtolower((string) $exp['toner_property'])])) {
                continue;
            }
            if (!isset($printer_names[(int) $exp['printers_id']])) {
                continue;
            }

            // Donnée commerciale : le client de l'envoi est l'entité figée à sa création.
            $entity_name = $entity_names[(int) $exp['entities_id']] ?? '';

            $items[] = [
                'scope'       => ['entities_id' => (int)$exp['entities_id'], 'is_recursive' => (int)$exp['is_recursive']],
                'printers_id' => (int)$exp['printers_id'],
                'property'    => (string)$exp['toner_property'],
                'level'       => (int)($exp['level_at_alert'] ?? 0),
                'printer'     => $printer_names[(int) $exp['printers_id']],
                'client'      => $entity_name,
                'days'        => max(0, (int)((time() - strtotime((string)$exp['date_shipped'])) / 86400)),
            ];
        }

        if (empty($items)) {
            return 0;
        }

        // Notification native « Rappel installation cartouche » : un seul mail listant toutes les cartouches en
        // retard (balises dans PluginPrintgestionNotificationTargetExpedition), envoyé tout de suite ; destinataires
        // réglés sur la notification (rôles Planification et/ou Commercial). Non parti : rien n'est journalisé
        // comme rappelé, le prochain passage recommence, comme avant.
        $digest = new self();
        $digest->getEmpty();
        $sent = PluginPrintgestionNotify::raise($digest, 'expedition_reminder', ['entities_id' => 0, 'items' => $items]);
        if (!$sent['ok']) {
            if ($sent['reason'] !== 'no_recipient') {
                PluginPrintgestionLogger::warning('rappels', sprintf('Rappel d\'installation (%d cartouche(s)) non envoyé : %s.', count($items), $sent['error']));
            }
            return 0;
        }

        foreach ($items as $it) {
            PluginPrintgestionAlert::logAlert(
                $it['printers_id'],
                $it['property'],
                $it['level'],
                null,
                'no_install_reminder',
                $it['scope']
            );
        }

        return count($items);
    }

    /**
     * Motif de refus d'une réattribution, chaîne vide si elle est acceptée. Réattribution
     * manuelle uniquement, d'un envoi déjà parti, vers l'imprimante où une alerte « mauvaise
     * imprimante » encore ouverte a détecté la pose : jamais vers une autre machine, jamais
     * un envoi en attente, posé ou annulé.
     */
    public static function getReassignRefusal(int $expedition_id, int $new_printers_id): string {
        global $DB;

        $exp = $DB->request([
            'SELECT' => ['id', 'statut'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['id' => $expedition_id],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($exp)) {
            return sprintf(__('Réattribution refusée : envoi #%d introuvable.', 'printgestion'), $expedition_id);
        }
        $statut = (string) $exp['statut'];
        if (in_array($statut, [self::STATUS_INSTALLED, 'cancelled'], true)) {
            return sprintf(__('Réattribution refusée : l\'envoi #%d est déjà clos (posé ou annulé).', 'printgestion'), $expedition_id);
        }
        if (!in_array($statut, self::DEPARTED_STATUSES, true)) {
            return sprintf(
                __('Réattribution refusée : l\'envoi #%d n\'est pas encore parti ; seul un envoi expédié, en transit ou livré peut avoir été posé ailleurs.', 'printgestion'),
                $expedition_id
            );
        }

        $alert = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => 'glpi_plugin_printgestion_alerts',
            'WHERE'  => [
                'alert_type'           => 'wrong_printer',
                'expeditions_id'       => $expedition_id,
                'detected_printers_id' => $new_printers_id,
                'is_resolved'          => 0,
            ],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($alert)) {
            return sprintf(
                __('Réattribution refusée : aucune alerte « mauvaise imprimante » en cours n\'a détecté la pose de l\'envoi #%d sur cette imprimante.', 'printgestion'),
                $expedition_id
            );
        }
        return '';
    }

    /**
     * Annule un envoi en cours (action « Annuler l'envoi en cours… » du tableau des alertes) : statut « Annulée », motif
     * ajouté aux notes de l'envoi avec la date et l'auteur, verrou anti-double-envoi libéré (la cartouche redevient
     * commandable), alerte « mauvaise imprimante » close, demande rattachée mise à jour. Un envoi déjà posé ou annulé
     * n'est pas touché.
     */
    public static function cancel(int $expedition_id, string $reason): bool {
        global $DB;

        $row = $DB->request(['SELECT' => ['statut', 'notes'], 'FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row) || in_array((string) $row['statut'], [self::STATUS_INSTALLED, self::STATUS_CANCELLED], true)) {
            return false;
        }
        $line  = sprintf(__('Annulée le %1$s par %2$s : %3$s', 'printgestion'), Html::convDateTime(date('Y-m-d H:i:s')), getUserName((int) Session::getLoginUserID()), trim($reason));
        $notes = trim((string) ($row['notes'] ?? ''));
        $ok    = $DB->update(self::getTable(), [
            'statut' => self::STATUS_CANCELLED,
            'notes'  => $notes === '' ? $line : $notes . "\n" . $line,
        ], ['id' => $expedition_id]);
        if (!$ok) {
            return false;
        }
        self::resolveWrongPrinterAlerts($expedition_id);
        PluginPrintgestionDemande::syncForExpedition($expedition_id);
        PluginPrintgestionAlert::invalidateCache();
        return true;
    }

    /** Ligne datée et signée ajoutée aux notes d'une expédition (motif d'un changement de statut). */
    private static function appendNote(?string $notes, string $line): string {
        $notes = trim((string) $notes);
        return $notes === '' ? $line : $notes . "\n" . $line;
    }

    /**
     * Livraison confirmée à la main (« Marquer livrée » : Expéditions, carte d'alerte « Livraison en retard ») : une
     * expédition partie (expédiée ou en transit) passe « Livrée (non posée) » par Delivery::markDelivered(), source
     * « confirmation manuelle », datée de maintenant ; le constat va dans ses notes, sa demande d'envoi suit. L'envoi
     * reste en cours jusqu'à la pose.
     *
     * @return array ['ok' => bool, 'error' => string]
     */
    public static function markDeliveredManually(int $expedition_id): array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id)];
        }
        $statut = (string) $row['statut'];
        if (!in_array($statut, PluginPrintgestionDelivery::FROM_STATUSES, true)) {
            return ['ok' => false, 'error' => sprintf(
                $statut === self::STATUS_PENDING
                    ? __('Expédition #%1$d « %2$s » : pas encore partie. Indiquez d\'abord comment elle part : « Expédiée depuis notre stock… » (numéro de suivi) ou « Livrée en direct par le grossiste » ; « Marquer posée » si la cartouche a été remise en main propre.', 'printgestion')
                    : __('Expédition #%1$d « %2$s » : seule une expédition expédiée ou en transit se marque livrée.', 'printgestion'),
                $expedition_id,
                self::getStatusLabel($statut)
            )];
        }
        $line = sprintf(__('Livraison confirmée à la main le %1$s par %2$s.', 'printgestion'), Html::convDateTime(self::nowDate()), getUserName((int) Session::getLoginUserID()));
        if (!PluginPrintgestionDelivery::markDelivered($expedition_id, PluginPrintgestionDelivery::SOURCE_MANUAL, null, $line)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d : livraison non enregistrée.', 'printgestion'), $expedition_id)];
        }
        $DB->update(self::getTable(), ['notes' => self::appendNote($row['notes'] ?? null, $line)], ['id' => $expedition_id]);
        PluginPrintgestionDemande::syncForExpedition($expedition_id);
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Livraison directe par le grossiste (« Livrée en direct par le grossiste » : Expéditions, carte « Commande sans
     * nouvelles ») : les Achats ont fait livrer la cartouche chez le client sans passer par notre stock, donc sans
     * numéro de suivi. Une expédition en attente passe « Expédiée », transporteur « Autre », datée de maintenant ;
     * le constat va dans ses notes, sa demande d'envoi suit. L'envoi reste en cours (verrou gardé) jusqu'à la pose,
     * constatée au relevé ou à la main ; au-delà du délai par défaut, « Livraison en retard » le signale.
     *
     * @return array ['ok' => bool, 'error' => string]
     */
    public static function markDirectDelivery(int $expedition_id): array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id)];
        }
        $statut = (string) $row['statut'];
        if ($statut !== self::STATUS_PENDING) {
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%1$d « %2$s » : seule une expédition en attente se déclare livrée en direct par le grossiste.', 'printgestion'),
                $expedition_id,
                self::getStatusLabel($statut)
            )];
        }
        $now  = self::nowDate();
        $line = sprintf(__('Livrée en direct par le grossiste (sans numéro de suivi), enregistré le %1$s par %2$s.', 'printgestion'), Html::convDateTime($now), getUserName((int) Session::getLoginUserID()));
        $DB->update(self::getTable(), [
            'statut'            => self::STATUS_SHIPPED,
            'transport_carrier' => 'other',
            'transport_number'  => null,
            'date_shipped'      => $now,
            'users_id_planif'   => (int) (Session::getLoginUserID() ?: 0),
            'notes'             => self::appendNote($row['notes'] ?? null, $line),
        ], ['id' => $expedition_id, 'statut' => self::STATUS_PENDING]);
        self::syncAlertView($expedition_id);
        self::resolveAlertsOf($expedition_id, [PluginPrintgestionAlert::ALERT_EARLY_INSTALL]);
        PluginPrintgestionDemande::syncForExpedition($expedition_id);
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Commandes sans nouvelles (onglet « Alertes », PluginPrintgestionAlert::listPriorityAlerts()) : expéditions « En
     * attente » commandées il y a plus de $days jours — ni départ de notre stock ni livraison directe par le grossiste
     * enregistrés. Sans cette alerte, la cartouche resterait verrouillée sans que personne ne le voie. Les commandes
     * pas encore transmises aux Achats n'y sont pas : elles ont leur propre carte (Purchaseorder::showNotSentCard()).
     */
    public static function listStaleOrders(int $days, ?int $entities_id = null): array {
        global $DB;

        $now      = strtotime(self::nowDate());
        $criteria = [
            'SELECT'    => [
                'e.id',
                'e.printers_id',
                'e.toner_property',
                'e.statut',
                'e.date_alert',
                'e.group_id',
                'p.name AS printer_name',
                'e.entities_id',
                'ei.completename AS entity_name',
            ],
            'FROM'      => self::getTable() . ' AS e',
            'LEFT JOIN' => [
                'glpi_printers AS p'  => ['ON' => ['e' => 'printers_id', 'p' => 'id']],
                'glpi_entities AS ei' => ['ON' => ['e' => 'entities_id', 'ei' => 'id']],
            ],
            'WHERE'     => [
                'e.statut'     => self::STATUS_PENDING,
                'e.date_alert' => ['<=', date('Y-m-d H:i:s', $now - max(1, $days) * 86400)],
            ],
            'ORDER'     => ['e.date_alert ASC'],
        ];
        if ($entities_id !== null && $entities_id >= 0) {
            $criteria['WHERE']['e.entities_id'] = $entities_id;
        }
        // Cloisonnement client (affichage) : entité de l'envoi, figée à sa création.
        $criteria['WHERE'][] = getEntitiesRestrictCriteria('e', '', '', true);
        $rows = iterator_to_array($DB->request($criteria), false);
        if (empty($rows)) {
            return [];
        }
        $not_sent = [];
        $groups   = array_values(array_unique(array_filter(array_map(static fn(array $r): string => (string) ($r['group_id'] ?? ''), $rows))));
        if (!empty($groups)) {
            foreach ($DB->request([
                'SELECT' => ['group_id'],
                'FROM'   => PluginPrintgestionPurchaseorder::getTable(),
                'WHERE'  => ['group_id' => $groups, 'NOT' => ['status' => PluginPrintgestionPurchaseorder::STATUS_SENT]],
            ]) as $order) {
                $not_sent[(string) $order['group_id']] = true;
            }
        }
        $out = [];
        foreach ($rows as $e) {
            if (isset($not_sent[(string) ($e['group_id'] ?? '')])) {
                continue;
            }
            $out[] = [
                'kind'           => 'stale_order',
                'expedition_id'  => (int) $e['id'],
                'printers_id'    => (int) $e['printers_id'],
                'printer_name'   => (string) ($e['printer_name'] ?? '?'),
                'entity_name'    => (string) ($e['entity_name'] ?? ''),
                'toner_property' => (string) $e['toner_property'],
                'statut'         => (string) $e['statut'],
                'carrier'        => '',
                'tracking'       => '',
                'days_since'     => max(0, intdiv($now - (int) strtotime((string) $e['date_alert']), 86400)),
                'date_ordered'   => (string) $e['date_alert'],
            ];
        }
        return $out;
    }

    /**
     * Pose confirmée à la main (« Marquer posée » : Expéditions, cartes d'alerte) : une expédition en cours, partie ou
     * remise en main propre, passe « Posée » et l'envoi est clos (verrou libéré), comme « Posée » dans « Modifier
     * expédition… » ; le constat va dans ses notes, une alerte « mauvaise imprimante » est close, sa demande suit.
     *
     * @return array ['ok' => bool, 'error' => string]
     */
    public static function markInstalledManually(int $expedition_id): array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id)];
        }
        $statut = (string) $row['statut'];
        if (!in_array($statut, self::ACTIVE_STATUSES, true)) {
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%1$d déjà %2$s : non modifiée.', 'printgestion'),
                $expedition_id,
                mb_strtolower(self::getStatusLabel($statut))
            )];
        }
        $now  = self::nowDate();
        $line = sprintf(__('Pose confirmée à la main le %1$s par %2$s.', 'printgestion'), Html::convDateTime($now), getUserName((int) Session::getLoginUserID()));
        $DB->update(self::getTable(), [
            'statut'         => self::STATUS_INSTALLED,
            'date_installed' => $now,
            'notes'          => self::appendNote($row['notes'] ?? null, $line),
        ], ['id' => $expedition_id, 'statut' => $statut]);
        self::resolveWrongPrinterAlerts($expedition_id);
        // Cartouche neuve : sa veille « Ne plus alerter » et son niveau figé forcé tombent, le cycle repart de la pose.
        PluginPrintgestionAlert::onInstall((int) $row['printers_id'], (string) $row['toner_property']);
        PluginPrintgestionDemande::syncForExpedition($expedition_id);
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'error' => ''];
    }

    private static function nowDate(): string {
        return $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
    }

    /**
     * Page de suivi publique du transporteur pour ce numéro (« Suivre le colis ») ; vide sans numéro ou pour
     * « Autre ».
     */
    public static function getCarrierTrackingUrl(string $carrier, string $number): string {
        $number = trim($number);
        if ($number === '') {
            return '';
        }
        return match ($carrier) {
            'gls'        => 'https://gls-group.com/FR/fr/suivi-colis/?match=' . rawurlencode($number),
            'ups'        => 'https://www.ups.com/track?loc=fr_FR&tracknum=' . rawurlencode($number),
            'chronopost' => 'https://www.chronopost.fr/tracking-no-cms/suivi-page?listeNumerosLT=' . rawurlencode($number),
            default      => '',
        };
    }

    /** Un BL signé (plugin Gestion) est rattaché à l'expédition : le colis a été reçu. */
    public static function hasSignedBl(int $expedition_id): bool {
        global $DB;

        if (!$DB->tableExists('glpi_plugin_gestion_surveys')) {
            return false;
        }
        $direct = $DB->request([
            'SELECT'     => ['s.id'],
            'FROM'       => self::getTable() . ' AS e',
            'INNER JOIN' => ['glpi_plugin_gestion_surveys AS s' => ['ON' => ['e' => 'bl_surveys_id', 's' => 'id']]],
            'WHERE'      => ['e.id' => $expedition_id, 's.signed' => 1],
            'LIMIT'      => 1,
        ])->current();
        if (is_array($direct)) {
            return true;
        }
        if (!$DB->tableExists('glpi_plugin_printgestion_expedition_bls')) {
            return false;
        }
        return is_array($DB->request([
            'SELECT'     => ['s.id'],
            'FROM'       => 'glpi_plugin_printgestion_expedition_bls AS eb',
            'INNER JOIN' => ['glpi_plugin_gestion_surveys AS s' => ['ON' => ['eb' => 'bl_surveys_id', 's' => 'id']]],
            'WHERE'      => ['eb.expeditions_id' => $expedition_id, 's.signed' => 1],
            'LIMIT'      => 1,
        ])->current());
    }

    /**
     * Colis revenu, à réexpédier (Expéditions « Colis revenu : réexpédier… ») : une expédition partie (expédiée, en
     * transit ou livrée) repasse « En attente ». L'ancien numéro de suivi et le motif vont dans ses notes ; numéro,
     * suivi de colis et dates d'expédition et de livraison sont remis à zéro, à ressaisir au nouveau départ. Aucune
     * nouvelle commande : l'envoi reste en cours, la cartouche verrouillée. Refusé si un BL signé est rattaché (le
     * colis a été reçu : le détacher d'abord).
     *
     * @return array ['ok' => bool, 'error' => string]
     */
    public static function reship(int $expedition_id, string $reason): array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id)];
        }
        $statut = (string) $row['statut'];
        if (!in_array($statut, self::RESHIP_STATUSES, true)) {
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%1$d « %2$s » : seule une expédition partie (expédiée, en transit ou livrée) se réexpédie.', 'printgestion'),
                $expedition_id,
                self::getStatusLabel($statut)
            )];
        }
        if (self::hasSignedBl($expedition_id)) {
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%d : un BL signé y est rattaché, le colis a été reçu. Détachez-le d\'abord (« Associer des BL… ») si c\'est une erreur.', 'printgestion'),
                $expedition_id
            )];
        }
        $old = trim(implode(' ', array_filter([
            strtoupper((string) ($row['transport_carrier'] ?? '')),
            (string) ($row['transport_number'] ?? ''),
        ])));
        $line = sprintf(
            __('Colis revenu le %1$s par %2$s : %3$s', 'printgestion'),
            Html::convDateTime(date('Y-m-d H:i:s')),
            getUserName((int) Session::getLoginUserID()),
            trim($reason)
        ) . ($old !== '' ? ' ' . sprintf(__('(ancien suivi : %s)', 'printgestion'), $old) : '');

        $ok = $DB->update(self::getTable(), [
            'statut'                  => self::STATUS_PENDING,
            'transport_number'        => null,
            'date_shipped'            => null,
            'date_delivered'          => null,
            'notes'                   => self::appendNote($row['notes'] ?? null, $line),
        ] + self::trackingResetFields(), ['id' => $expedition_id, 'statut' => $statut]);
        if (!$ok) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d : réexpédition non enregistrée.', 'printgestion'), $expedition_id)];
        }
        // Demande d'envoi rattachée : la ligne repasse « exportée ».
        PluginPrintgestionDemande::syncForExpedition($expedition_id);
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'error' => ''];
    }

    /**
     * Statut d'une expédition annulée qu'on rouvre, d'après ses dates : livrée, expédiée, sinon en attente.
     */
    public static function getReopenStatus(array $row): string {
        if (!empty($row['date_delivered'])) {
            return self::STATUS_DELIVERED;
        }
        return !empty($row['date_shipped']) ? self::STATUS_SHIPPED : self::STATUS_PENDING;
    }

    /**
     * Rouvre une expédition annulée par erreur (Expéditions « Rouvrir l'expédition annulée… ») : elle reprend son
     * statut d'après ses dates (getReopenStatus()), le motif va dans ses notes, ses lignes de demande d'envoi la
     * suivent. Refusé si, entre-temps, un autre envoi ou une demande d'envoi est en cours pour ce toner (la cartouche
     * serait commandée deux fois).
     *
     * @return array ['ok' => bool, 'error' => string, 'statut' => string]
     */
    public static function reopen(int $expedition_id, string $reason): array {
        global $DB;

        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id), 'statut' => ''];
        }
        if ((string) $row['statut'] !== self::STATUS_CANCELLED) {
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%1$d « %2$s » : seule une expédition annulée se rouvre.', 'printgestion'),
                $expedition_id,
                self::getStatusLabel((string) $row['statut'])
            ), 'statut' => ''];
        }
        $key  = (int) $row['printers_id'] . '|' . (string) $row['toner_property'];
        $lock = PluginPrintgestionGuard::evaluate([[
            'printers_id' => (int) $row['printers_id'],
            'property'    => (string) $row['toner_property'],
            'level'       => null,
        ]])[$key] ?? null;
        if ($lock !== null && in_array($lock['reason'], [PluginPrintgestionGuard::REASON_IN_PROGRESS, PluginPrintgestionGuard::REASON_DEMANDE], true)) {
            return ['ok' => false, 'error' => sprintf(__('Expédition #%1$d non rouverte : %2$s', 'printgestion'), $expedition_id, (string) $lock['message']), 'statut' => ''];
        }

        $target = self::getReopenStatus($row);
        $line   = sprintf(
            __('Rouverte (%1$s) le %2$s par %3$s : %4$s', 'printgestion'),
            mb_strtolower(self::getStatusLabel($target)),
            Html::convDateTime(date('Y-m-d H:i:s')),
            getUserName((int) Session::getLoginUserID()),
            trim($reason)
        );
        try {
            PluginPrintgestionDemande::transactional(static function () use ($expedition_id, $row, $target, $line) {
                global $DB;
                $DB->update(self::getTable(), [
                    'statut' => $target,
                    'notes'  => self::appendNote($row['notes'] ?? null, $line),
                ], ['id' => $expedition_id, 'statut' => self::STATUS_CANCELLED]);
                PluginPrintgestionDemande::reopenForExpedition($expedition_id);
            });
        } catch (Throwable $e) {
            if (self::isDuplicateActiveError($e)) {
                return ['ok' => false, 'error' => sprintf(
                    __('Expédition #%d non rouverte : un autre envoi est déjà en cours pour cette imprimante et ce toner.', 'printgestion'),
                    $expedition_id
                ), 'statut' => ''];
            }
            PluginPrintgestionLogger::error('expeditions', sprintf('Réouverture de l\'expédition #%d abandonnée.', $expedition_id), $e);
            return ['ok' => false, 'error' => sprintf(
                __('Expédition #%d non rouverte (erreur technique, détail dans le journal printgestion).', 'printgestion'),
                $expedition_id
            ), 'statut' => ''];
        }
        PluginPrintgestionAlert::invalidateCache();
        return ['ok' => true, 'error' => '', 'statut' => $target];
    }

    /**
     * Remet en demande d'envoi la cartouche d'une expédition (Expéditions « Remettre en demande d'envoi… ») : colis
     * perdu, commande à refaire. L'expédition est annulée (sauf si elle l'est déjà ; motif dans ses notes) et la
     * cartouche ajoutée aussitôt, en ligne proposée, à la demande proposée du client et du site
     * (Demande::addLines()) : même référence, même lieu de livraison et même quantité que la ligne d'origine. Tout ou
     * rien : si la cartouche ne peut pas être remise en demande (verrou, erreur), l'expédition n'est pas annulée.
     *
     * @return array ['ok' => bool, 'error' => string, 'demandes_id' => int, 'created' => bool]
     */
    public static function requeue(int $expedition_id, string $reason): array {
        global $DB;

        $out = ['ok' => false, 'error' => '', 'demandes_id' => 0, 'created' => false];
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $expedition_id], 'LIMIT' => 1])->current();
        if (!is_array($row)) {
            $out['error'] = sprintf(__('Expédition #%d introuvable.', 'printgestion'), $expedition_id);
            return $out;
        }
        if ((string) $row['statut'] === self::STATUS_INSTALLED) {
            $out['error'] = sprintf(__('Expédition #%d posée : sa cartouche a été installée, rien à remettre en demande.', 'printgestion'), $expedition_id);
            return $out;
        }
        // Ligne de demande d'origine (export d'une demande) : sa référence et sa quantité ; commande directe : 1.
        $origin = $DB->request([
            'SELECT' => ['quantity', 'cartridgeitems_id'],
            'FROM'   => PluginPrintgestionDemandeline::getTable(),
            'WHERE'  => ['expeditions_id' => $expedition_id],
            'ORDER'  => ['id DESC'],
            'LIMIT'  => 1,
        ])->current();
        $item = [
            'printers_id'       => (int) $row['printers_id'],
            'property'          => (string) $row['toner_property'],
            'locations_id'      => (int) ($row['locations_id'] ?? 0),
            'quantity'          => is_array($origin) ? (int) $origin['quantity'] : 1,
            'cartridgeitems_id' => is_array($origin) ? (int) $origin['cartridgeitems_id'] : 0,
            'level'             => $row['level_at_alert'],
            'days'              => $row['estimated_days'],
        ];
        $key = $item['printers_id'] . '|' . $item['property'];

        try {
            $added = PluginPrintgestionDemande::transactional(static function () use ($expedition_id, $row, $reason, $item, $key) {
                if ((string) $row['statut'] !== self::STATUS_CANCELLED
                    && !self::cancel($expedition_id, sprintf(__('remise en demande d\'envoi — %s', 'printgestion'), trim($reason)))) {
                    throw new RuntimeException(sprintf('Annulation de l\'expédition #%d refusée avant remise en demande.', $expedition_id));
                }
                $added = PluginPrintgestionDemande::addLines([$item], false);
                if (!isset($added['added'][$key])) {
                    // Motif métier (verrou) : rien n'est gardé, l'expédition reste telle quelle.
                    throw new DomainException((string) ($added['refused'][$key] ?? __('cartouche non remise en demande.', 'printgestion')));
                }
                return $added;
            });
        } catch (DomainException $e) {
            $out['error'] = sprintf(__('Expédition #%1$d inchangée, cartouche non remise en demande : %2$s', 'printgestion'), $expedition_id, $e->getMessage());
            return $out;
        } catch (Throwable $e) {
            PluginPrintgestionLogger::error('expeditions', sprintf('Remise en demande de l\'expédition #%d abandonnée.', $expedition_id), $e);
            $out['error'] = sprintf(__('Expédition #%d inchangée : remise en demande impossible (erreur technique, détail dans le journal printgestion).', 'printgestion'), $expedition_id);
            return $out;
        }
        $out['ok']          = true;
        $out['demandes_id'] = (int) $added['added'][$key];
        $out['created']     = in_array($out['demandes_id'], $added['created'], true);
        if ($out['created']) {
            PluginPrintgestionDemande::raiseEventFor('demande_proposed', $out['demandes_id']);
        }
        PluginPrintgestionAlert::invalidateCache();
        return $out;
    }

    /**
     * Résout les alertes ouvertes d'un envoi (réattribué, annulé ou posé) qui demandaient une décision : « mauvaise
     * imprimante » et « cartouche posée avant l'envoi ».
     */
    public static function resolveWrongPrinterAlerts(int $expedition_id): void {
        self::resolveAlertsOf($expedition_id, ['wrong_printer', PluginPrintgestionAlert::ALERT_EARLY_INSTALL]);
    }

    /**
     * Envois en cours sur un emplacement que l'imprimante ne remonte plus (renommé par une mise à jour de l'agent ou de
     * l'imprimante : « Toner Noir » devenu « tonerblack ») : jamais posés faute de relevé, ils restaient en cours pour
     * toujours pendant que le nouvel emplacement, libre, se recommandait. Après orphan_slot_days jours d'absence
     * CONTINUE de l'ancien nom (slot_missing_since, noté au premier passage qui ne le voit plus, effacé dès qu'il
     * revient : un inventaire incomplet ne ferme rien) : rattachés à l'emplacement de même nature et de même couleur
     * que l'imprimante remonte
     * (s'il n'a pas déjà son envoi), sinon clos comme posés s'ils étaient partis (la cartouche est chez le client) ;
     * une commande encore en attente reste telle quelle (« Commande sans nouvelles » la montre). Une ligne de journal
     * par envoi. Une imprimante qui ne remonte plus rien n'est pas jugée (les alertes de collecte s'en chargent), ni
     * un toner commandé sur l'état de l'imprimante (emplacement parfois connu d'elle seule).
     *
     * @return array ['attached' => int, 'closed' => int]
     */
    public static function reconcileOrphanSlots(?string $now = null): array {
        global $DB;

        $stats = ['attached' => 0, 'closed' => 0];
        $days  = PluginPrintgestionConfig::getTonerSetting('orphan_slot_days');
        if ($days <= 0) {
            return $stats;
        }
        // Sans la colonne de l'absence (base pas encore complétée) : rien n'est jugé, faute de savoir depuis quand.
        if (!$DB->fieldExists(self::getTable(), 'slot_missing_since')) {
            return $stats;
        }
        $now  ??= date('Y-m-d H:i:s');
        $cutoff = date('Y-m-d H:i:s', strtotime($now) - $days * DAY_TIMESTAMP);
        $rows   = iterator_to_array($DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['statut' => self::ACTIVE_STATUSES, 'NOT' => ['level_at_alert' => null]],
        ]), false);
        if (empty($rows)) {
            return $stats;
        }
        $printer_ids = array_values(array_unique(array_map(static fn(array $e): int => (int) $e['printers_id'], $rows)));
        $current     = PluginPrintgestionSnmpadapter::getLevels($printer_ids);
        // Emplacements qui ont déjà un envoi en cours : un seul par emplacement (clé uniq_active_slot).
        $busy = [];
        foreach ($DB->request([
            'SELECT' => ['printers_id', 'toner_property'],
            'FROM'   => self::getTable(),
            'WHERE'  => ['printers_id' => $printer_ids, 'statut' => self::ACTIVE_STATUSES],
        ]) as $slot) {
            $busy[(int) $slot['printers_id'] . '|' . mb_strtolower((string) $slot['toner_property'])] = true;
        }

        $started = []; // absents à ce passage, pas encore notés
        $back    = []; // revenus : l'absence s'efface
        $due     = [];
        foreach ($rows as $e) {
            $id         = (int) $e['id'];
            $pid        = (int) $e['printers_id'];
            $property   = (string) $e['toner_property'];
            $properties = array_map('strval', array_keys($current[$pid] ?? []));
            $since      = (string) ($e['slot_missing_since'] ?? '');
            if (empty($properties)) {
                continue; // l'imprimante ne remonte plus rien : rien à conclure sur un emplacement
            }
            if (in_array(mb_strtolower($property), array_map('mb_strtolower', $properties), true)) {
                if ($since !== '') {
                    $back[] = $id;
                }
                continue;
            }
            if ($since === '') {
                $started[] = $id;
            } elseif ($since <= $cutoff) {
                $due[] = $e + ['_properties' => $properties];
            }
        }
        if (!empty($started)) {
            $DB->update(self::getTable(), ['slot_missing_since' => $now], ['id' => $started]);
        }
        if (!empty($back)) {
            $DB->update(self::getTable(), ['slot_missing_since' => null], ['id' => $back]);
        }

        foreach ($due as $e) {
            $id          = (int) $e['id'];
            $pid         = (int) $e['printers_id'];
            $property    = (string) $e['toner_property'];
            $properties  = $e['_properties'];
            $replacement = self::findReplacementSlot($property, $properties);
            if ($replacement !== null && !isset($busy[$pid . '|' . mb_strtolower($replacement)])) {
                $line = sprintf(__('Emplacement « %1$s » plus remonté par l\'imprimante depuis %2$d jours : envoi rattaché à « %3$s », qui l\'a remplacé.', 'printgestion'), $property, $days, $replacement);
                try {
                    $DB->update(self::getTable(), ['toner_property' => $replacement, 'slot_missing_since' => null, 'notes' => self::appendNote($e['notes'] ?? null, $line)], ['id' => $id]);
                    $DB->update(PluginPrintgestionDemandeline::getTable(), ['toner_property' => $replacement], ['expeditions_id' => $id]);
                } catch (Throwable $exception) {
                    PluginPrintgestionLogger::error('expedition', sprintf('Expédition #%d : rattachement à « %s » impossible.', $id, $replacement), $exception);
                    continue;
                }
                $busy[$pid . '|' . mb_strtolower($replacement)] = true;
                PluginPrintgestionLogger::warning('expedition', sprintf('Expédition #%d (imprimante #%d) : %s', $id, $pid, $line));
                $stats['attached']++;
                continue;
            }
            if (!in_array((string) $e['statut'], self::DEPARTED_STATUSES, true)) {
                continue;
            }
            $line = sprintf(__('Emplacement « %1$s » plus remonté par l\'imprimante depuis %2$d jours, sans remplaçant : envoi clos comme posé (pose non constatée).', 'printgestion'), $property, $days);
            $DB->update(self::getTable(), [
                'statut'         => self::STATUS_INSTALLED,
                'date_installed' => $now,
                'date_delivered' => !empty($e['date_delivered']) ? $e['date_delivered'] : $now,
                'notes'          => self::appendNote($e['notes'] ?? null, $line),
            ], ['id' => $id, 'statut' => (string) $e['statut']]);
            self::resolveWrongPrinterAlerts($id);
            PluginPrintgestionDemande::syncForExpedition($id);
            PluginPrintgestionLogger::warning('expedition', sprintf('Expédition #%d (imprimante #%d) : %s', $id, $pid, $line));
            $stats['closed']++;
        }
        if ($stats['attached'] + $stats['closed'] > 0) {
            PluginPrintgestionAlert::invalidateCache();
        }
        return $stats;
    }

    /** Nature et couleur d'un emplacement, quel que soit son nom (« Toner Noir », « tonerblack », « Black Toner »). */
    private static function slotSignature(string $property): string {
        $lower = mb_strtolower($property);
        $kind  = match (true) {
            (bool) preg_match('/drum|tambour/u', $lower)                         => 'drum',
            (bool) preg_match('/developer|d[ée]velop/u', $lower)                 => 'developer',
            (bool) preg_match('/waste|r[ée]cup/u', $lower)                       => 'waste',
            (bool) preg_match('/fuser|four|fusion/u', $lower)                    => 'fuser',
            (bool) preg_match('/transfer/u', $lower)                             => 'transfer',
            (bool) preg_match('/maintenance/u', $lower)                          => 'maintenance',
            (bool) preg_match('/toner|cartridge|cartouche|\bink|encre/u', $lower) => 'toner',
            default                                                              => '',
        };
        if ($kind === '') {
            return '';
        }
        $color = PluginPrintgestionSnmpmapping::detectColor($lower);
        return $kind . '|' . ($color === 'other' && $kind === 'toner' ? 'black' : $color);
    }

    /**
     * Emplacement qui remplace un emplacement disparu : le seul de même nature et de même couleur parmi ceux que
     * l'imprimante remonte ; aucun ou plusieurs : null (jamais de choix au hasard).
     */
    public static function findReplacementSlot(string $old, array $properties): ?string {
        $signature = self::slotSignature($old);
        if ($signature === '') {
            return null;
        }
        $found = array_values(array_filter(
            $properties,
            static fn(string $p): bool => mb_strtolower($p) !== mb_strtolower($old) && self::slotSignature($p) === $signature
        ));
        return count($found) === 1 ? $found[0] : null;
    }

    /**
     * Base installée avant l'alerte « cartouche posée avant l'envoi » : la valeur s'ajoute à la colonne énumérée des
     * alertes. À appeler hors de toute transaction (un ALTER TABLE valide la transaction en cours) : la détection des
     * poses le fait avant d'en enregistrer une.
     */
    public static function ensureEarlyInstallType(): void {
        static $done = false;
        if ($done) {
            return; // une fois par requête suffit
        }
        $done = true;
        PluginPrintgestionSchema::ensureEnumValue(
            'glpi_plugin_printgestion_alerts',
            'alert_type',
            PluginPrintgestionAlert::ALERT_EARLY_INSTALL,
            "enum('low_toner','no_install_reminder','contract_expiry','wrong_printer','early_install') NOT NULL"
        );
    }

    /** Résout les alertes ouvertes de ces types pour un envoi. */
    public static function resolveAlertsOf(int $expedition_id, array $types): void {
        global $DB;

        $DB->update('glpi_plugin_printgestion_alerts', [
            'is_resolved' => 1,
        ], [
            'alert_type'     => $types,
            'expeditions_id' => $expedition_id,
            'is_resolved'    => 0,
        ]);
    }

    /**
     * Réassigne une expédition à une autre imprimante, depuis une alerte wrong_printer
     * où l'utilisateur, après vérification, accepte le nouveau destinataire. Refusée si
     * getReassignRefusal() donne un motif.
     *
     * Effets :
     *   - Met à jour expedition.printers_id = $new_printers_id
     *   - Crée rétroactivement une entrée glpi_cartridges sur la nouvelle imprimante
     *     (puisque le flux normal avait été skippé lors de la détection wrong_printer)
     *   - Clôture l'alerte wrong_printer associée
     *   - Passe l'expédition en « posée » (la cartouche a été constatée posée sur la
     *     nouvelle imprimante) : l'envoi est clos
     */
    public static function reassignToPrinter(int $expedition_id, int $new_printers_id): bool {
        global $DB;

        if ($expedition_id <= 0 || $new_printers_id <= 0
            || self::getReassignRefusal($expedition_id, $new_printers_id) !== '') {
            return false;
        }

        $exp = $DB->request([
            'FROM'  => self::getTable(),
            'WHERE' => ['id' => $expedition_id],
            'LIMIT' => 1,
        ])->current();
        if (!is_array($exp)) {
            return false;
        }

        // Vérifie que la nouvelle imprimante existe bien
        $printer = new Printer();
        if (!$printer->getFromDB($new_printers_id)) {
            return false;
        }

        $property = (string)$exp['toner_property'];

        // 1. Met à jour l'expédition : constatée posée sur la nouvelle imprimante.
        $now_date = date('Y-m-d H:i:s');
        // Donnée commerciale : l'envoi et ses liaisons BL gardent l'entité figée à la création.
        $DB->update(self::getTable(), [
            'printers_id'    => $new_printers_id,
            'statut'         => self::STATUS_INSTALLED,
            'date_installed' => $now_date,
            'date_delivered' => !empty($exp['date_delivered']) ? $exp['date_delivered'] : $now_date,
            'notes'          => trim(((string)($exp['notes'] ?? ''))
                . "\n[" . date('Y-m-d H:i') . "] Réassignée depuis l'imprimante #"
                . (int)$exp['printers_id'] . " vers #{$new_printers_id}"),
        ], ['id' => $expedition_id]);

        // 2. Crée rétroactivement la ligne glpi_cartridges sur la nouvelle imprimante
        //    et ferme la précédente si active pour ce couple.
        $now = date('Y-m-d H:i:s');
        $counter = PluginPrintgestionCartridgehistory::getPrinterPagesCounter($new_printers_id);

        // Appelle la sync comme si on venait de détecter un changement maintenant
        PluginPrintgestionCartridgehistory::syncNativeCartridges(
            $new_printers_id,
            $property,
            $now,
            $counter
        );

        // 3. Marque toutes les alertes wrong_printer liées comme résolues
        self::resolveWrongPrinterAlerts($expedition_id);
        // Pose constatée sur la nouvelle imprimante : sa veille « Ne plus alerter » tombe.
        PluginPrintgestionAlert::onInstall($new_printers_id, $property);

        return true;
    }

    static function install(Migration $migration) { return true; }
    static function uninstall(Migration $migration) { return true; }
}
