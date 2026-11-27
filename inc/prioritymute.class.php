<?php
/**
 * PluginPrintgestionPrioritymute — alertes prioritaires masquées (onglet « Alertes ») : « Ne plus alerter pendant… »
 * ou « définitivement », pour UNE alerte (type + expédition), depuis le clic droit de sa carte.
 *
 * Une alerte masquée n'est pas résolue : l'expédition garde son statut, l'alerte est seulement cachée (et sortie de
 * la pastille) jusqu'à la date choisie, ou jusqu'à « Réactiver » pour un masquage définitif. Elle reste listée en bas
 * de l'onglet, sous « Alertes masquées », d'où elle se réactive. Une alerte qui disparaît d'elle-même (livraison
 * constatée, pose, annulation) n'a plus rien à masquer : sa ligne ne sert plus, sans gêner.
 *
 * La table est créée au premier usage si elle manque (Schema::createIfMissing()) : une base passée en beta2 avant son
 * ajout n'a pas besoin d'un nouveau « Mettre à jour ».
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionPrioritymute {

    const TABLE = 'glpi_plugin_printgestion_priority_mutes';

    /** Types d'alertes prioritaires qu'on peut masquer (Alert::listPriorityAlerts()). */
    const KINDS = ['wrong_printer', 'late_shipment', 'late_delivery', 'stale_order', 'printer_error', 'probe_update'];

    /** 1.0.3 : natures dont l'identifiant n'est pas une expédition — table et objet qui portent l'entité. */
    const OBJECT_TABLES = ['printer_error' => 'glpi_printers', 'probe_update' => 'glpi_agents'];

    /** Durée maximale d'un masquage daté ; au-delà, « définitivement ». */
    const MAX_DAYS = 3650;

    /** Masquages en cours, chargés une fois par requête : "type|expédition" => ligne. */
    private static ?array $active = null;

    private static function ensureTable(): void {
        PluginPrintgestionSchema::createIfMissing(self::TABLE);
    }

    private static function now(): string {
        return $_SESSION['glpi_currenttime'] ?? date('Y-m-d H:i:s');
    }

    /** Masquages en cours (définitifs, ou datés et pas encore échus). */
    public static function getActive(): array {
        global $DB;

        if (self::$active !== null) {
            return self::$active;
        }
        self::ensureTable();
        self::$active = [];
        foreach ($DB->request([
            'FROM'  => self::TABLE,
            'WHERE' => ['OR' => [['mute_until' => null], ['mute_until' => ['>', self::now()]]]],
        ]) as $row) {
            self::$active[(string) $row['kind'] . '|' . (int) $row['expeditions_id']] = $row;
        }
        return self::$active;
    }

    /** Clé d'une alerte de listPriorityAlerts() : son type et son expédition. */
    public static function keyOf(array $alert): string {
        return (string) $alert['kind'] . '|' . (int) ($alert['expedition_id'] ?? $alert['expeditions_id'] ?? 0);
    }

    /**
     * Sépare les alertes affichées des alertes masquées.
     *
     * @return array{0: array, 1: array} [visibles, masquées (chacune avec 'mute' => ligne du masquage)]
     */
    public static function split(array $alerts): array {
        $active  = self::getActive();
        $visible = [];
        $muted   = [];
        foreach ($alerts as $alert) {
            $key = self::keyOf($alert);
            if (isset($active[$key])) {
                $muted[] = $alert + ['mute' => $active[$key]];
            } else {
                $visible[] = $alert;
            }
        }
        return [$visible, $muted];
    }

    /**
     * Masque une alerte : $days jours (1 à MAX_DAYS), ou définitivement ($days = 0). Remplace un masquage existant.
     */
    public static function mute(string $kind, int $expeditions_id, int $days): bool {
        global $DB;

        if (!in_array($kind, self::KINDS, true) || $expeditions_id <= 0 || $days < 0 || $days > self::MAX_DAYS) {
            return false;
        }
        self::ensureTable();
        // L'entité du masquage : celle de l'expédition, ou de l'imprimante, ou de l'agent (1.0.3).
        $table      = self::OBJECT_TABLES[$kind] ?? PluginPrintgestionExpedition::getTable();
        $expedition = $DB->request([
            'SELECT' => ['entities_id', 'is_recursive'],
            'FROM'   => $table,
            'WHERE'  => ['id' => $expeditions_id],
            'LIMIT'  => 1,
        ])->current();
        if (!is_array($expedition)) {
            return false;
        }
        $fields = [
            'mute_until'    => $days > 0 ? date('Y-m-d H:i:s', strtotime(self::now()) + $days * DAY_TIMESTAMP) : null,
            'users_id'      => (int) Session::getLoginUserID(),
            'date_creation' => self::now(),
            'entities_id'   => (int) $expedition['entities_id'],
            'is_recursive'  => (int) $expedition['is_recursive'],
        ];
        $existing = $DB->request([
            'SELECT' => ['id'],
            'FROM'   => self::TABLE,
            'WHERE'  => ['kind' => $kind, 'expeditions_id' => $expeditions_id],
            'LIMIT'  => 1,
        ])->current();
        $ok = is_array($existing)
            ? $DB->update(self::TABLE, $fields, ['id' => (int) $existing['id']])
            : $DB->insert(self::TABLE, $fields + ['kind' => $kind, 'expeditions_id' => $expeditions_id]);
        self::$active = null;
        return (bool) $ok;
    }

    /** Réactive une alerte masquée. */
    public static function unmute(string $kind, int $expeditions_id): bool {
        global $DB;

        if (!in_array($kind, self::KINDS, true) || $expeditions_id <= 0) {
            return false;
        }
        self::ensureTable();
        $ok = $DB->delete(self::TABLE, ['kind' => $kind, 'expeditions_id' => $expeditions_id]);
        self::$active = null;
        return (bool) $ok;
    }

    /** « jusqu'au 15/11/2026 » ou « définitivement », et par qui. */
    public static function describe(array $mute): string {
        $until = $mute['mute_until'] === null
            ? __('définitivement', 'printgestion')
            : sprintf(__('jusqu\'au %s', 'printgestion'), Html::convDateTime((string) $mute['mute_until']));
        return (int) $mute['users_id'] > 0 ? sprintf(__('%1$s, par %2$s', 'printgestion'), $until, getUserName((int) $mute['users_id'])) : $until;
    }
}
