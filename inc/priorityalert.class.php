<?php
/**
 * PluginPrintgestionPriorityalert — onglet « Alertes » du module toner : ce qui demande une action, regroupé à un seul
 * endroit au lieu d'alourdir les écrans de travail (Expéditions, Demandes d'envoi, Export).
 *
 *   - commandes enregistrées mais non transmises aux Achats (PluginPrintgestionPurchaseorder::showNotSentCard()) ;
 *   - alertes prioritaires (PluginPrintgestionAlert::listPriorityAlerts()) : mauvaise imprimante, livraison en retard,
 *     cartouche expédiée ou livrée mais toujours pas posée (interrupteur de la configuration), commande sans nouvelles
 *     (toujours « En attente » après le délai de rappel : ni départ de notre stock ni livraison directe enregistrés) ;
 *   - 1.0.3 : erreurs d'imprimante relevées par les sondes (PluginPrintgestionPrinterstatus::listAlerts() :
 *     intervention, entretien dû, blocage de plus de N heures), et sondes dont la mise à jour échoue ou qui ne donnent
 *     plus de nouvelles (PluginPrintgestionProbekey::getProblems()). Aucun mail : l'onglet seulement.
 *
 * Chaque alerte est une carte encadrée de rouge, avec un clic droit (et un bouton « ⋯ ») : ne plus alerter pendant…
 * ou définitivement (PluginPrintgestionPrioritymute), marquer livrée ou posée, ouvrir l'expédition ou la fiche. Les
 * alertes masquées restent listées en bas, d'où elles se réactivent. L'onglet porte le nombre d'alertes visibles en
 * pastille rouge, visible depuis tous les écrans du module (PluginPrintgestionMenu::showTabBar()).
 *
 * Identifiant d'une carte pour le clic droit : expédition × 10 + code du type (KIND_CODES) — une même expédition peut
 * porter deux alertes de types différents. Pour une carte d'imprimante ou de sonde (1.0.3) : imprimante ou agent × 10
 * + code ; un seul menu pour tout l'onglet, chaque entrée ne s'affiche que sur les cartes qui la permettent.
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPriorityalert {

    const KIND_CODES = ['wrong_printer' => 1, 'late_shipment' => 2, 'late_delivery' => 3, 'stale_order' => 4, 'printer_error' => 5, 'probe_update' => 6, 'early_install' => 7];

    /** 1.0.3 : natures qui ne portent pas sur une expédition — l'identifiant est l'imprimante ou l'agent. */
    const MACHINE_KINDS = ['printer_error' => PluginPrintgestionPrinterstatus::class, 'probe_update' => PluginPrintgestionProbekey::class];

    /** Nombre d'alertes de l'onglet, pour sa pastille, calculé une fois par requête. */
    private static ?int $count = null;

    /** Alertes d'imprimantes et de sondes, une fois par requête : [visibles, masquées]. */
    private static ?array $machine = null;

    public static function count(): int {
        if (self::$count === null) {
            self::$count = (Session::haveRight(PluginPrintgestionPurchaseorder::$rightname, READ)
                    ? count(PluginPrintgestionPurchaseorder::getNotSentForSession()) : 0)
                + (Session::haveRight('plugin_printgestion_expedition', READ)
                    ? count(PluginPrintgestionPrioritymute::split(PluginPrintgestionAlert::listPriorityAlerts())[0]) : 0)
                + count(self::getMachineAlerts()[0]);
        }
        return self::$count;
    }

    /**
     * Erreurs d'imprimante en alerte (droit Alertes toner en lecture) et sondes en difficulté (droit Déploiement en
     * lecture), module Collecte SNMP / Déploiement allumé. Masquées à part, comme les autres.
     *
     * @return array{0: array, 1: array}
     */
    public static function getMachineAlerts(?int $entities_id = null): array {
        if ($entities_id === null && self::$machine !== null) {
            return self::$machine;
        }
        $alerts = [];
        if (PluginPrintgestionConfig::isFeatureEnabled('deploiement')) {
            try {
                if (Session::haveRight('plugin_printgestion_dashboard', READ)) {
                    foreach (PluginPrintgestionPrinterstatus::listAlerts($entities_id) as $alert) {
                        $alerts[] = $alert + ['expeditions_id' => (int) $alert['printers_id']];
                    }
                }
                if (Session::haveRight('plugin_printgestion_deploiement', READ)) {
                    $entities = $entities_id !== null ? [$entities_id] : ($_SESSION['glpiactiveentities'] ?? []);
                    // Les sondes que GLPI n'a pas encore rattachées à un agent aussi : souvent celles qui ont le plus besoin
                    // d'aide. Leur carte n'a pas de menu (ni page de sonde ni masquage : identifiant 0).
                    $problems = PluginPrintgestionProbekey::getProblems(array_values(array_map('intval', (array) $entities)));
                    $names = PluginPrintgestionPrinterstatus::getEntityNames(array_column($problems, 'entities_id'));
                    foreach ($problems as $row) {
                        $alerts[] = [
                            'kind'           => 'probe_update',
                            'expeditions_id' => max(0, (int) $row['agents_id']),
                            'probe'          => $row,
                            'entity_name'    => $names[(int) $row['entities_id']] ?? '',
                        ];
                    }
                }
            } catch (Throwable $e) {
                PluginPrintgestionLogger::error('printerstatus', 'Alertes d\'imprimantes et de sondes non lues pour l\'onglet Alertes.', $e);
            }
        }
        $split = PluginPrintgestionPrioritymute::split($alerts);
        if ($entities_id === null) {
            self::$machine = $split;
        }
        return $split;
    }

    /** Identifiant de carte (clic droit) : expédition × 10 + code du type. */
    public static function cardId(array $pa): int {
        return (int) ($pa['expedition_id'] ?? $pa['expeditions_id'] ?? 0) * 10 + (self::KIND_CODES[(string) $pa['kind']] ?? 0);
    }

    /** [type, expédition] d'un identifiant de carte ; type vide s'il n'est pas reconnu. */
    public static function decodeCardId(int $id): array {
        $kind = (string) (array_search($id % 10, self::KIND_CODES, true) ?: '');
        return [$kind, intdiv($id, 10)];
    }

    private static function esc($value): string {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * Où en est l'envoi, en clair, d'après son statut : « expédiée le 16/10/2026 », « en transit (expédiée le …) »,
     * « livrée le … (expédiée le …) ».
     */
    public static function statusPhrase(string $statut, string $date_shipped, string $date_delivered = ''): string {
        $shipped = $date_shipped !== '' ? Html::convDate(substr($date_shipped, 0, 10)) : '?';
        return match ($statut) {
            PluginPrintgestionExpedition::STATUS_TRANSIT   => sprintf(__('en transit (expédiée le %s)', 'printgestion'), $shipped),
            PluginPrintgestionExpedition::STATUS_DELIVERED => $date_delivered !== ''
                ? sprintf(__('livrée le %1$s (expédiée le %2$s)', 'printgestion'), Html::convDate(substr($date_delivered, 0, 10)), $shipped)
                : sprintf(__('livrée (expédiée le %s)', 'printgestion'), $shipped),
            default => sprintf(__('expédiée le %s', 'printgestion'), $shipped),
        };
    }

    /** Titre, icône et texte (HTML échappé) d'une alerte. */
    private static function describe(array $pa): array {
        $printer = static fn(int $id, string $name) => "<a href='" . self::esc(Printer::getFormURLWithID($id)) . "'><strong>" . self::esc($name) . "</strong></a>";
        $entity  = !empty($pa['entity_name']) ? ' — ' . self::esc($pa['entity_name']) : '';
        $tracking = !empty($pa['tracking'])
            ? ' — ' . ($pa['carrier'] !== '' ? strtoupper(self::esc($pa['carrier'])) . ' ' : '') . "<code>" . self::esc($pa['tracking']) . "</code>"
            : '';

        if ($pa['kind'] === 'printer_error') {
            // Une carte par imprimante : ses situations en cours, de la plus grave à la moins grave.
            $order  = [PluginPrintgestionPrinterstatus::CAT_SERVICE => 0, PluginPrintgestionPrinterstatus::CAT_MAINTENANCE => 1, PluginPrintgestionPrinterstatus::CAT_BLOCKING => 2];
            $events = (array) $pa['events'];
            usort($events, static fn($a, $b) => ($order[$a['category']] ?? 9) <=> ($order[$b['category']] ?? 9));
            $first  = (string) ($events[0]['category'] ?? PluginPrintgestionPrinterstatus::CAT_BLOCKING);
            [$title, $icon] = match ($first) {
                PluginPrintgestionPrinterstatus::CAT_SERVICE     => [__('Intervention demandée par l\'imprimante', 'printgestion'), 'ti ti-tool text-danger'],
                PluginPrintgestionPrinterstatus::CAT_MAINTENANCE => [__('Entretien à prévoir', 'printgestion'), 'ti ti-settings text-warning'],
                default                                          => [__('Imprimante bloquée', 'printgestion'), 'ti ti-hand-stop text-warning'],
            };
            $parts = [];
            foreach ($events as $event) {
                $parts[] = self::esc($event['label']) . ' ' . self::esc(sprintf(
                    __('depuis %s', 'printgestion'),
                    PluginPrintgestionPrinterstatus::formatDuration(time() - (int) strtotime((string) $event['date_begin']))
                ));
            }
            $screen = trim((string) ($events[0]['console'] ?? ''));
            return [$icon, $title . $entity, $printer((int) $pa['printers_id'], (string) $pa['printer_name']) . ' : ' . implode(' ; ', $parts)
                . ($screen !== '' ? " — <span class='font-monospace'>" . self::esc($screen) . "</span>" : '')];
        }
        if ($pa['kind'] === 'probe_update') {
            $row  = (array) $pa['probe'];
            $link = (int) $row['agents_id'] > 0
                ? "<a href='" . self::esc(PluginPrintgestionAgentsetting::getPageURL((int) $row['agents_id'], !empty($row['events']) ? 'erreurs' : '')) . "'><strong>" . self::esc((string) $row['computer']) . "</strong></a>"
                : "<strong>" . self::esc((string) $row['computer']) . "</strong>" . PluginPrintgestionUi::hint(__('Sonde que GLPI n\'a pas encore rattachée à son agent : GLPI Agent n\'a jamais fait d\'inventaire de ce PC, ou son nom ne correspond pas. Tant qu\'elle n\'est pas rattachée, elle n\'a pas de page de sonde : ses erreurs sont ici.', 'printgestion'));
            // 1.0.3 : erreurs de la sonde (où, pourquoi) — la plus récente, et combien d'autres.
            if (!empty($row['events'])) {
                return [
                    'ti ti-alert-octagon text-danger',
                    __('Erreur rencontrée sur la sonde', 'printgestion') . $entity,
                    $link . ' : ' . self::esc(PluginPrintgestionProbekey::problemText($row))
                        . ' — ' . self::esc(sprintf(__('depuis le %s', 'printgestion'), Html::convDateTime((string) $row['events'][0]['date_begin']))),
                ];
            }
            [, $text, $detail] = PluginPrintgestionProbekey::describe($row);
            $stale = PluginPrintgestionProbekey::isStale($row);
            return [
                $stale ? 'ti ti-plug-off text-danger' : 'ti ti-refresh-alert text-danger',
                ($stale ? __('Sonde sans nouvelles', 'printgestion') : __('Mise à jour de la sonde en échec', 'printgestion')) . $entity,
                $link . ' : ' . self::esc($text) . ($detail !== '' ? ' — ' . self::esc($detail) : ''),
            ];
        }
        if ($pa['kind'] === 'wrong_printer') {
            // Proposition à confirmer, jamais appliquée seule : l'envoi, les deux machines et les dates.
            $sent_label = !empty($pa['date_delivered'])
                ? sprintf(__('livré le %s', 'printgestion'), Html::convDateTime((string) $pa['date_delivered']))
                : sprintf(__('expédié le %s', 'printgestion'), Html::convDateTime((string) $pa['date_shipped']));
            return ['fa-solid fa-triangle-exclamation text-danger', __('Mauvaise imprimante', 'printgestion') . $entity, sprintf(
                __('Envoi #%1$d, %2$s (%3$s), prévu pour %4$s ; pose de la même référence détectée sur %5$s le %6$s. À vérifier sur place avant de réattribuer.', 'printgestion'),
                (int) $pa['expeditions_id'],
                self::esc(PluginPrintgestionManualreading::labelFor((string) $pa['toner_property'])),
                self::esc($sent_label),
                $printer((int) $pa['intended_printers_id'], (string) $pa['intended_name']),
                $printer((int) $pa['detected_printers_id'], (string) $pa['detected_name']),
                self::esc(Html::convDateTime((string) $pa['date_detected']))
            )];
        }
        if ($pa['kind'] === 'early_install') {
            // Pose constatée alors que la commande attend encore (cartouche de secours du client, ou autre source) :
            // la commande n'est pas close d'office, le technicien décide.
            return ['ti ti-package-import text-warning', __('Cartouche posée avant l\'envoi', 'printgestion') . $entity, sprintf(
                __('%1$s de %2$s : pose détectée le %3$s, alors que la commande du %4$s attend encore. Gardez-la (stock du client) ou annulez-la (bouton Actions).', 'printgestion'),
                self::esc(PluginPrintgestionManualreading::labelFor((string) $pa['toner_property'])),
                $printer((int) $pa['printers_id'], (string) $pa['printer_name']),
                self::esc(Html::convDateTime((string) $pa['date_detected'])),
                self::esc(Html::convDate(substr((string) ($pa['date_ordered'] ?? ''), 0, 10)))
            )];
        }
        if ($pa['kind'] === 'stale_order') {
            // Commandée, toujours « En attente » : personne n'a dit comment elle partait. La carte dit quoi faire.
            return ['fa-solid fa-hourglass-half text-warning', __('Commande sans nouvelles', 'printgestion') . $entity, sprintf(
                __('%1$s pour %2$s : commandée le %3$s, il y a %4$d jour(s), toujours « En attente ». Demandez aux Achats où elle en est, puis indiquez-le par le bouton Actions : expédiée depuis notre stock (numéro de suivi) ou livrée en direct par le grossiste.', 'printgestion'),
                self::esc(PluginPrintgestionManualreading::labelFor((string) $pa['toner_property'])),
                $printer((int) $pa['printers_id'], (string) $pa['printer_name']),
                self::esc(Html::convDate(substr((string) ($pa['date_ordered'] ?? ''), 0, 10))),
                (int) $pa['days_since']
            )];
        }
        if ($pa['kind'] === 'late_delivery') {
            // Partie et toujours pas livrée au-delà du délai du transporteur : la ligne signale, elle ne conclut pas.
            return ['fa-solid fa-truck-fast text-danger', __('Livraison en retard', 'printgestion') . $entity, sprintf(
                __('%1$s pour %2$s : %3$s, il y a %4$d jour(s) ouvré(s) ; aucune livraison constatée (délai %5$s : %6$d jour(s) ouvré(s))', 'printgestion'),
                self::esc(PluginPrintgestionManualreading::labelFor((string) $pa['toner_property'])),
                $printer((int) $pa['printers_id'], (string) $pa['printer_name']),
                self::esc(self::statusPhrase((string) $pa['statut'], (string) ($pa['date_shipped'] ?? ''))),
                (int) $pa['days_since'],
                $pa['carrier'] !== '' ? strtoupper(self::esc($pa['carrier'])) : __('par défaut', 'printgestion'),
                (int) $pa['threshold']
            ) . $tracking];
        }
        return ['fa-solid fa-clock text-warning', __('Cartouche toujours pas posée', 'printgestion') . $entity, sprintf(
            __('%1$s pour %2$s : %3$s, il y a %4$d jour(s) ; pas encore posée', 'printgestion'),
            self::esc(PluginPrintgestionManualreading::labelFor((string) $pa['toner_property'])),
            $printer((int) $pa['printers_id'], (string) $pa['printer_name']),
            self::esc(self::statusPhrase((string) $pa['statut'], (string) ($pa['date_shipped'] ?? ''), (string) ($pa['date_delivered'] ?? ''))),
            (int) $pa['days_since']
        ) . $tracking];
    }

    /** Natures d'alerte du bandeau de filtres, dans l'ordre des vignettes. */
    const KINDS = ['late_delivery', 'stale_order', 'early_install', 'late_shipment', 'wrong_printer', 'printer_error', 'probe_update'];

    /** Nature d'une alerte : retard de livraison, commande sans nouvelles, mauvaise imprimante, sinon cartouche pas posée. */
    public static function kindOf(array $pa): string {
        $kind = (string) ($pa['kind'] ?? '');
        return in_array($kind, ['late_delivery', 'stale_order', 'early_install', 'wrong_printer', 'printer_error', 'probe_update'], true) ? $kind : 'late_shipment';
    }

    /** Peut masquer ou réactiver une alerte de cette nature. */
    private static function canMute(string $kind): bool {
        return match ($kind) {
            'printer_error' => Session::haveRight('plugin_printgestion_dashboard', UPDATE),
            'probe_update'  => Session::haveRight('plugin_printgestion_deploiement', UPDATE),
            default         => Session::haveRight('plugin_printgestion_expedition', UPDATE),
        };
    }

    /**
     * Bandeau de filtres de l'onglet (PluginPrintgestionUi::statsBar(), le même que sur les Demandes d'envoi) : le
     * nombre d'alertes de chaque nature, un clic ne garde qu'elle. « Mauvaise imprimante », les erreurs d'imprimante
     * et les sondes n'apparaissent que s'il y en a.
     *
     * @return string la nature demandée, vide si elle est inconnue (toutes les alertes)
     */
    private static function showFilters(array $alerts, string $kind): string {
        $kind = in_array($kind, self::KINDS, true) ? $kind : '';
        if (empty($alerts)) {
            return $kind;
        }
        $counts = array_count_values(array_map([self::class, 'kindOf'], $alerts));
        $url    = PLUGIN_PRINTGESTION_WEBDIR . '/front/alerts.php';
        $labels = [
            'late_delivery' => [__('Livraison en retard', 'printgestion'), __('Parties et toujours pas livrées au-delà du délai du transporteur', 'printgestion'), 'ti ti-truck-delivery', 'red'],
            'stale_order'   => [__('Commande sans nouvelles', 'printgestion'), __('Commandées et toujours « En attente » : demander aux Achats où elles en sont', 'printgestion'), 'ti ti-hourglass', 'orange'],
            'early_install' => [__('Posée avant l\'envoi', 'printgestion'), __('Une cartouche a été posée alors que la commande attend encore : la garder ou l\'annuler', 'printgestion'), 'ti ti-package-import', 'orange'],
            'late_shipment' => [__('Cartouche toujours pas posée', 'printgestion'), __('Expédiées ou livrées depuis longtemps, pas encore posées sur l\'imprimante', 'printgestion'), 'ti ti-clock', 'orange'],
            'wrong_printer' => [__('Mauvaise imprimante', 'printgestion'), __('Cartouche posée sur une autre imprimante que celle prévue : à vérifier', 'printgestion'), 'ti ti-alert-triangle', 'red'],
            'printer_error' => [__('Erreur d\'imprimante', 'printgestion'), sprintf(__('Intervention demandée, entretien dû, ou imprimante bloquée depuis plus de %d h (relevé de la sonde)', 'printgestion'), PluginPrintgestionPrinterstatus::getBlockHours()), 'ti ti-alert-octagon', 'red'],
            'probe_update'  => [__('Sonde en difficulté', 'printgestion'), __('Erreur rencontrée sur la sonde (installation, script, agent, mise à jour, relevé), ou sonde sans nouvelles depuis plusieurs jours', 'printgestion'), 'ti ti-robot', 'red'],
        ];
        $cards = [[
            'count' => count($alerts), 'label' => __('Toutes', 'printgestion'), 'icon' => 'ti ti-list', 'color' => 'secondary',
            'url' => $url, 'active' => $kind === '',
        ]];
        foreach ($labels as $key => [$label, $tooltip, $icon, $color]) {
            if (in_array($key, ['wrong_printer', 'early_install', 'printer_error', 'probe_update'], true) && ($counts[$key] ?? 0) === 0 && $kind !== $key) {
                continue;
            }
            $cards[] = [
                'count' => (int) ($counts[$key] ?? 0), 'label' => $label, 'tooltip' => $tooltip, 'icon' => $icon, 'color' => $color,
                'url' => $url . '?kind=' . $key, 'active' => $kind === $key,
                // Nature sans alerte : derrière « N autres », la barre reste sur une ligne.
                'more' => (int) ($counts[$key] ?? 0) === 0 && $kind !== $key,
            ];
        }
        PluginPrintgestionUi::statsBar($cards, 'printgestionPriorityStatsBar');
        return $kind;
    }

    /** Contenu de l'onglet : filtres, commandes non transmises, alertes, puis alertes masquées. Vrai s'il y avait quelque chose. */
    public static function show(?int $entities_id = null, string $kind = ''): bool {
        $can_read = Session::haveRight('plugin_printgestion_expedition', READ);
        [$alerts, $muted] = $can_read
            ? PluginPrintgestionPrioritymute::split(PluginPrintgestionAlert::listPriorityAlerts($entities_id))
            : [[], []];
        // 1.0.3 : imprimantes et sondes, chacune avec son droit.
        [$machine, $machine_muted] = self::getMachineAlerts($entities_id);
        $alerts = array_merge($alerts, $machine);
        $muted  = array_merge($muted, $machine_muted);
        // Bandeau de filtres tout en haut, comme sur les Demandes d'envoi : toutes, puis une vignette par nature.
        $kind = self::showFilters($alerts, $kind);

        PluginPrintgestionPurchaseorder::showNotSentCard();
        $shown = !empty(PluginPrintgestionPurchaseorder::getNotSentForSession())
            && Session::haveRight(PluginPrintgestionPurchaseorder::$rightname, READ);
        if (empty($alerts) && empty($muted)) {
            return $shown;
        }
        $can_update = Session::haveRight('plugin_printgestion_expedition', UPDATE);

        if (empty($alerts)) {
            echo "<div class='text-muted mb-2'><i class='ti ti-bell-off me-1'></i>" . self::esc(__('Aucune alerte active : toutes les alertes en cours sont masquées.', 'printgestion')) . "</div>";
        } elseif ($kind !== '') {
            $alerts = array_values(array_filter($alerts, static fn(array $pa): bool => self::kindOf($pa) === $kind));
            if (empty($alerts)) {
                echo "<div class='text-muted mb-2'><i class='ti ti-filter-off me-1'></i>" . self::esc(__('Aucune alerte de cette nature.', 'printgestion')) . "</div>";
            }
        }
        foreach ($alerts as $pa) {
            [$icon, $title, $text] = self::describe($pa);
            $machine_card          = isset(self::MACHINE_KINDS[$pa['kind']]);
            // Carte neutre, liseré à gauche de la couleur de l'icône (rouge : retard ; orange : à surveiller). Un cadre
            // rouge épais autour de chaque carte rendait l'écran illisible dès trois alertes, et ne distinguait rien.
            // Le liseré est la bordure gauche de la carte : elle suit ses coins arrondis (un trait posé par-dessus
            // restait droit et dépassait des coins).
            $accent = str_contains($icon, 'text-danger') ? 'danger' : 'warning';
            echo "<div class='card mb-2 pg-ctx-card' style='border-left: 3px solid var(--tblr-" . $accent . ");'"
                . " data-itemtype='PluginPrintgestionPriorityalert' data-id='" . self::cardId($pa) . "'>"
                . "<div class='card-body py-2'><div class='d-flex align-items-start'>"
                // Icône dans une colonne de largeur fixe : les icônes Font Awesome (envois) et Tabler (imprimantes,
                // sondes) n'ont pas la même largeur, le texte des cartes commence ainsi au même endroit.
                . "<span class='me-3 mt-1 text-center flex-shrink-0' style='width: 1.5rem;'><i class='" . self::esc($icon) . " fa-lg'></i></span>"
                . "<div class='flex-grow-1'><strong>" . $title . "</strong><br>"
                . "<span class='text-muted small'>" . $text . "</span>"
                . (!$machine_card && $pa['kind'] !== 'wrong_printer' ? PluginPrintgestionGlstracking::renderLineFor((int) ($pa['expedition_id'] ?? 0)) : '')
                . "</div>";

            if ($pa['kind'] === 'wrong_printer' && $can_update) {
                echo "<div class='ms-3 d-flex gap-1 align-self-center'>";
                // Confirmation portée par un attribut data-* entièrement échappé et lue par un gestionnaire délégué :
                // aucun texte dynamique (nom d'imprimante issu du SNMP) dans un attribut on*.
                $confirm_msg = sprintf(
                    __('Réattribuer l\'envoi #%1$d de %2$s à %3$s ? Il sera marqué posé sur %3$s.', 'printgestion'),
                    (int) $pa['expeditions_id'],
                    $pa['intended_name'],
                    $pa['detected_name']
                );
                echo "<form method='post' action='" . PLUGIN_PRINTGESTION_WEBDIR . "/ajax/reassign_expedition.php' class='d-inline'"
                    . " data-pg-confirm=\"" . self::esc($confirm_msg) . "\">";
                echo Html::hidden('expedition_id', ['value' => $pa['expeditions_id']]);
                echo Html::hidden('new_printers_id', ['value' => $pa['detected_printers_id']]);
                echo "<button type='submit' class='btn btn-sm btn-primary' data-pa-reassign='1'><i class='fa-solid fa-exchange-alt me-1'></i>"
                    . self::esc(sprintf(__('Réattribuer à %s', 'printgestion'), $pa['detected_name'])) . "</button>";
                Html::closeForm();
                echo "<form method='post' action='" . PLUGIN_PRINTGESTION_WEBDIR . "/ajax/resolve_alert.php' class='d-inline'>";
                echo Html::hidden('alert_id', ['value' => $pa['alert_id']]);
                echo "<button type='submit' class='btn btn-sm btn-outline-secondary' data-pa-ignore='1'><i class='fa-solid fa-xmark me-1'></i>"
                    . __('Ignorer', 'printgestion') . "</button>";
                Html::closeForm();
                echo "</div>";
            }
            if ($pa['kind'] === 'early_install' && $can_update) {
                // « Garder la commande » : l'alerte se referme, la commande suit son cours. L'annulation est au menu.
                echo "<form method='post' action='" . PLUGIN_PRINTGESTION_WEBDIR . "/ajax/resolve_alert.php' class='ms-3 align-self-center'>";
                echo Html::hidden('alert_id', ['value' => (int) $pa['alert_id']]);
                echo "<button type='submit' class='btn btn-sm btn-outline-primary text-nowrap' data-pg-submit-once='1'><i class='ti ti-check me-1'></i>"
                    . self::esc(__('Garder la commande', 'printgestion')) . "</button>";
                Html::closeForm();
            }
            if ($machine_card || $can_update) {
                // Bouton « Actions », centré dans la carte : le même menu que le clic droit.
                echo "<button type='button' class='btn btn-sm btn-outline-secondary ms-3 align-self-center text-nowrap' data-pg-ctx-open='1'>"
                    . "<i class='ti ti-dots me-1'></i>" . self::esc(__('Actions', 'printgestion')) . "</button>";
            }
            echo "</div></div></div>";
        }

        if (!empty($muted)) {
            echo "<details class='mt-3'><summary class='text-muted'>" . self::esc(sprintf(__('Alertes masquées (%d)', 'printgestion'), count($muted))) . "</summary><div class='mt-2'>";
            foreach ($muted as $pa) {
                [$icon, $title, $text] = self::describe($pa);
                $machine_card          = isset(self::MACHINE_KINDS[$pa['kind']]);
                echo "<div class='card mb-2'><div class='card-body py-2 d-flex align-items-start'>"
                    . "<i class='" . self::esc($icon) . " me-3 mt-1 opacity-50'></i><div class='flex-grow-1'><strong>" . $title . "</strong><br>"
                    . "<span class='text-muted small'>" . $text . "</span><br><span class='small'><i class='ti ti-bell-off me-1'></i>"
                    . self::esc(sprintf(__('Masquée %s', 'printgestion'), PluginPrintgestionPrioritymute::describe($pa['mute']))) . "</span></div>";
                if (self::canMute((string) $pa['kind'])) {
                    echo "<button type='button' class='btn btn-sm btn-outline-primary ms-3' " . ($machine_card ? 'data-ps-unmute' : 'data-pa-unmute') . "='" . self::esc($pa['kind']) . "' data-expedition='"
                        . (int) ($pa['expedition_id'] ?? $pa['expeditions_id'] ?? 0) . "'><i class='ti ti-bell me-1'></i>" . self::esc(__('Réactiver', 'printgestion')) . "</button>";
                }
                echo "</div></div>";
            }
            echo "</div></details>";
        }

        // Fenêtre « Modifier expédition » et jeton CSRF (PC_CONFIG), puis le clic droit des cartes.
        PluginPrintgestionDashboardactions::renderSharedAssets('alerts');
        PluginPrintgestionContextmenu::render(self::class);
        echo PluginPrintgestionUi::jsonData('pa-config', [
            'url'     => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/priority_action.php',
            'machine' => PLUGIN_PRINTGESTION_WEBDIR . '/ajax/printer_status_action.php',
            'msg' => [
                'days'      => __('Ne plus alerter pendant combien de jours ? (1 à 3650)', 'printgestion'),
                'bad_days'  => __('Nombre de jours invalide : de 1 à 3650.', 'printgestion'),
                'installed' => __('Marquer la cartouche posée ? L\'envoi sera clos.', 'printgestion'),
                'direct'    => __('Livrée en direct par le grossiste ? L\'expédition passe « Expédiée » (sans numéro de suivi) et reste en cours jusqu\'à la pose, que GLPI constate seul au relevé suivant.', 'printgestion'),
                'cancel'    => __('Motif de l\'annulation (obligatoire, gardé dans les notes). Les Achats ne sont pas prévenus : si la commande leur a été transmise, signalez-leur l\'annulation.', 'printgestion'),
                'requeue'   => __('Motif (obligatoire, gardé dans les notes) : l\'expédition est annulée et la cartouche ajoutée à la demande d\'envoi à valider du client. Les Achats ne sont pas prévenus de l\'annulation.', 'printgestion'),
                'no_reason' => __('Motif obligatoire : rien n\'a été modifié.', 'printgestion'),
                'error'     => __('Action impossible.', 'printgestion'),
            ],
        ], 'PA_CONFIG');
        echo <<<'JS'
<script>
(function () {
  var cfg = window.PA_CONFIG;
  if (!cfg || window.PA_BOUND) { return; }
  window.PA_BOUND = true;
  function post(data, url) {
    var fd = new FormData();
    Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
    return fetch(url || cfg.url, {
      method: 'POST', body: fd, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-Glpi-Csrf-Token': window.PC_CONFIG ? window.PC_CONFIG.csrf : '' }
    })
      .then(function (r) { return r.json(); })
      .then(function (res) { if (res && res.ok) { window.location.reload(); } else { window.alert((res && res.error) || cfg.msg.error); } })
      .catch(function () { window.alert(cfg.msg.error); });
  }
  function days(which) {
    var d = which === 'forever' ? 0 : (which === 'custom' ? window.prompt(cfg.msg.days, '60') : which);
    if (d === null) { return null; }
    d = parseInt(d, 10);
    if (isNaN(d) || d < 0 || d > 3650 || (which === 'custom' && d === 0)) { window.alert(cfg.msg.bad_days); return null; }
    return d;
  }
  // Entrées « plugin » du clic droit des cartes (PluginPrintgestionContextmenu).
  document.addEventListener('pg:contextmenu', function (e) {
    var d = e.detail || {};
    if (d.itemtype !== 'PluginPrintgestionPriorityalert') { return; }
    var c = d.context || {};
    var base = { kind: c.kind, expedition_id: c.expedition_id };
    // Cartes d'imprimante et de sonde (1.0.3) : leur masquage passe par leur propre page.
    var machine = c.kind === 'printer_error' || c.kind === 'probe_update';
    var m = /^pa-mute-(\d+|forever|custom)$/.exec(d.action || '');
    if (m) {
      var k = days(m[1]);
      if (k === null) { return; }
      if (machine) { post({ action: 'mute', kind: c.kind, id: c.expedition_id, days: k }, cfg.machine); return; }
      post(Object.assign(base, { action: 'mute', days: k }));
    } else if (d.action === 'pa-delivered') {
      post(Object.assign(base, { action: 'delivered' }));
    } else if (d.action === 'pa-installed') {
      if (window.confirm(cfg.msg.installed)) { post(Object.assign(base, { action: 'installed' })); }
    } else if (d.action === 'pa-direct') {
      if (window.confirm(cfg.msg.direct)) { post(Object.assign(base, { action: 'direct' })); }
    } else if (d.action === 'pa-cancel' || d.action === 'pa-requeue') {
      var reason = window.prompt(d.action === 'pa-cancel' ? cfg.msg.cancel : cfg.msg.requeue, '');
      if (reason === null) { return; }
      if (reason.trim() === '') { window.alert(cfg.msg.no_reason); return; }
      post(Object.assign(base, { action: d.action === 'pa-cancel' ? 'cancel' : 'requeue', reason: reason.trim() }));
    } else if (d.action === 'pa-reassign' || d.action === 'pa-ignore') {
      // Les boutons de la carte gardent leur formulaire et leur confirmation : le menu les déclenche.
      var card = document.querySelector('.pg-ctx-card[data-id="' + d.id + '"]');
      var btn = card && card.querySelector(d.action === 'pa-reassign' ? '[data-pa-reassign]' : '[data-pa-ignore]');
      if (btn) { btn.click(); }
    }
  });
  document.addEventListener('click', function (e) {
    var b = e.target.closest('[data-pa-unmute]');
    if (b) { post({ action: 'unmute', kind: b.getAttribute('data-pa-unmute'), expedition_id: b.getAttribute('data-expedition') }); return; }
    var p = e.target.closest('[data-ps-unmute]');
    if (p) { post({ action: 'unmute', kind: p.getAttribute('data-ps-unmute'), id: p.getAttribute('data-expedition') }, cfg.machine); }
  });
  // Confirmation des formulaires data-pg-confirm : message lu par getAttribute(), jamais interprété.
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (form instanceof HTMLFormElement && form.hasAttribute('data-pg-confirm') && !window.confirm(form.getAttribute('data-pg-confirm'))) {
      e.preventDefault();
    }
  }, true);
})();
</script>
JS;
        return true;
    }
}
