<?php
/**
 * PluginPrintgestionNotificationTargetAlert — notification native de l'alerte toner (information commerciale).
 *
 * Événement toner_alert : un seul mail par passage de la tâche horaire, toutes les alertes du passage dedans
 * (objet vide, liste en option, comme les alertes de cartouches de GLPI). Destinataire par défaut : le rôle
 * Commercial du plugin. Envoi immédiat, résultat lu par PluginPrintgestionNotify::raise().
 */

if (!defined('GLPI_ROOT')) {
    die("Sorry. You can't access this file directly");
}

class PluginPrintgestionNotificationTargetAlert extends NotificationTarget {

    public function getEvents() {
        return [
            'toner_alert'    => __('Alerte toner (information commerciale, un mail par passage)', 'printgestion'),
            // beta5 : clic droit « Transférer » d'Alertes toner, aux rôles choisis à ce moment-là.
            'alert_transfer' => __('Alerte transférée à la planification ou au technicien', 'printgestion'),
        ];
    }

    public function getEventsToSendImmediately(): array {
        return ['toner_alert', 'alert_transfer'];
    }

    /** Sujet tel que le gabarit l'écrit, sans préfixe [GLPI] : les sujets des mails du plugin ne changent pas. */
    public function getSubjectPrefix($event = '') {
        return '';
    }

    public function addAdditionalTargets($event = '') {
        PluginPrintgestionNotify::addRoleTargets($this);
        $this->addTarget(PluginPrintgestionNotify::TRANSFER_ROLES, __('Rôles choisis au transfert (Print Gestion)', 'printgestion'));
    }

    public function addSpecificTargets($data, $options) {
        PluginPrintgestionNotify::addSpecificRecipients($this, $data, $options);
    }

    public function addDataForTemplate($event, $options = []) {
        $pending = array_values((array) ($options['pending'] ?? []));
        $tags    = PluginPrintgestionNotify::getDefaultTags();
        $esc     = static fn($value) => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
        // Niveau d'une ligne de liste : « 35% », ou l'état dit par l'imprimante pour un toner sans pourcentage.
        $level_cell = static fn(array $row): string => ($row['level'] ?? null) === null
            ? match ($row['level_state'] ?? null) {
                PluginPrintgestionAlert::STATE_EMPTY => __('vide selon l\'imprimante', 'printgestion'),
                PluginPrintgestionAlert::STATE_LOW   => __('presque vide selon l\'imprimante', 'printgestion'),
                default                              => '?',
            }
            : (int) $row['level'] . '%';
        // Jours restants d'une ligne de liste : « 12 j », ou dit en clair quand l'imprimante n'a pas encore d'estimation.
        $days_cell = static fn(array $row): string => ($row['days_remaining'] ?? null) !== null
            ? $row['days_remaining'] . ' j'
            : __('temps restant non estimé', 'printgestion');
        // Plus bas niveau chiffré d'une liste, « ? » s'il n'y en a aucun (que des toners sans pourcentage).
        $level_min = static function (array $rows): string {
            $levels = array_filter(array_map(static fn(array $row) => $row['level'] ?? null, $rows), static fn($l) => $l !== null);
            return empty($levels) ? '?' : (string) min(array_map('intval', $levels));
        };

        if ($event === 'alert_transfer') {
            // Lignes cochées dans Alertes toner : mêmes balises, plus le lieu, l'auteur et son message.
            $rows  = array_values((array) ($options['rows'] ?? []));
            $label = static fn(array $row): string => PluginPrintgestionManualreading::labelFor((string) $row['property']);
            $days  = static fn(array $row): string => $row['days_remaining'] !== null ? (string) $row['days_remaining'] : 'N/A';
            $tags['##printgestion.author##']  = (string) ($options['author'] ?? '');
            $tags['##printgestion.comment##'] = (string) ($options['comment'] ?? '') !== '' ? (string) $options['comment'] : '—';
            $tags['##printgestion.count##']   = (string) count($rows);
            $tags['##printgestion.cartridges_list##'] = '—';
            if (count($rows) === 1) {
                $row = $rows[0];
                $tags['##printgestion.printer##']   = (string) $row['printer_name'];
                $tags['##printgestion.client##']    = (string) $row['entity_name'];
                $tags['##printgestion.location##']  = (string) $row['location'] !== '' ? (string) $row['location'] : '—';
                $tags['##printgestion.toner##']     = PluginPrintgestionNotify::tonerText((string) $row['property'], $row['level_state'] ?? null);
                $tags['##printgestion.level##']     = PluginPrintgestionNotify::levelText($row['level'] ?? null);
                $tags['##printgestion.days##']      = $days($row);
                $tags['##printgestion.cartridge##'] = (string) $row['cartridge'] !== '' ? (string) $row['cartridge'] : '—';
            } elseif (count($rows) > 1) {
                $max   = PluginPrintgestionExpedition::MAIL_LIST_MAX;
                $lines = [];
                foreach (array_slice($rows, 0, $max) as $row) {
                    $lines[] = '<strong>' . $esc($row['printer_name']) . '</strong> — ' . $esc($row['entity_name'])
                        . ((string) $row['location'] !== '' ? ' — ' . $esc($row['location']) : '')
                        . ' — ' . $esc($label($row)) . ' — ' . $esc($level_cell($row)) . ' — ' . $esc($days_cell($row))
                        . ((string) $row['cartridge'] !== '' ? ' — ' . $esc($row['cartridge']) : '');
                }
                $clients  = array_values(array_unique(array_map(static fn(array $row) => (string) $row['entity_name'], $rows)));
                $printers = array_values(array_unique(array_map(static fn(array $row) => (string) $row['printer_name'], $rows)));
                $tags['##printgestion.printer##']   = count($printers) > 1 ? sprintf(__('%d imprimantes', 'printgestion'), count($printers)) : (string) ($printers[0] ?? '');
                $tags['##printgestion.client##']    = count($clients) > 1 ? sprintf(__('%d clients', 'printgestion'), count($clients)) : (string) ($clients[0] ?? '');
                $tags['##printgestion.location##']  = '—';
                $tags['##printgestion.toner##']     = sprintf(__('%d consommables', 'printgestion'), count($rows));
                $tags['##printgestion.level##']     = $level_min($rows);
                $tags['##printgestion.days##']      = '—';
                $tags['##printgestion.cartridge##'] = '—';
                $tags['##printgestion.cartridges_list##'] = PluginPrintgestionNotify::htmlList($lines, max(0, count($rows) - $max));
            }
            $this->data = array_merge($this->data, PluginPrintgestionNotify::withLevelPercent($tags));
            return;
        }

        if (count($pending) === 1) {
            // Envoi simple : balises unitaires détaillées.
            $row = $pending[0]['row'];
            $tags['##printgestion.printer##']   = (string) $row['printer_name'];
            $tags['##printgestion.client##']    = (string) $row['entity_name'];
            $tags['##printgestion.toner##']     = PluginPrintgestionNotify::tonerText((string) $row['property'], $row['level_state'] ?? null);
            $tags['##printgestion.level##']     = PluginPrintgestionNotify::levelText($row['level'] ?? null);
            $tags['##printgestion.days##']      = $row['days_remaining'] !== null ? (string) $row['days_remaining'] : 'N/A';
            $tags['##printgestion.cartridge##'] = (string) ($row['cartridge_type'] ?? PluginPrintgestionManualreading::labelFor((string) $row['property']));
        } elseif (count($pending) > 1) {
            // Envoi multi : agrégats et liste détaillée, plafonnée.
            $max   = PluginPrintgestionExpedition::MAIL_LIST_MAX;
            $lines = [];
            foreach (array_slice($pending, 0, $max) as $p) {
                $row     = $p['row'];
                $lines[] = '<strong>' . $esc($row['printer_name']) . '</strong> — ' . $esc($row['entity_name'])
                    . ' — ' . $esc(PluginPrintgestionManualreading::labelFor((string) $row['property'])) . ' — ' . $esc($level_cell($row)) . ' — ' . $esc($days_cell($row));
            }
            $clients   = array_values(array_unique(array_map(static fn($p) => (string) $p['row']['entity_name'], $pending)));
            $printers  = array_values(array_unique(array_map(static fn($p) => (string) $p['row']['printer_name'], $pending)));
            $lowest    = $level_min(array_map(static fn($p) => $p['row'], $pending));
            $days_vals = array_filter(array_map(static fn($p) => $p['row']['days_remaining'], $pending), static fn($d) => $d !== null);

            $tags['##printgestion.printer##']         = count($printers) > 1 ? sprintf(__('%d imprimantes', 'printgestion'), count($printers)) : (string) ($printers[0] ?? '');
            $tags['##printgestion.client##']          = count($clients) > 1 ? sprintf(__('%d clients', 'printgestion'), count($clients)) : (string) ($clients[0] ?? '');
            $tags['##printgestion.toner##']           = sprintf(__('%d toners bas', 'printgestion'), count($pending));
            $tags['##printgestion.level##']           = $lowest;
            $tags['##printgestion.days##']            = !empty($days_vals) ? (string) min($days_vals) : 'N/A';
            $tags['##printgestion.cartridges_list##'] = PluginPrintgestionNotify::htmlList($lines, max(0, count($pending) - $max));
            $tags['##printgestion.count##']           = (string) count($pending);
        }
        $this->data = array_merge($this->data, PluginPrintgestionNotify::withLevelPercent($tags));
    }

    public function getTags() {
        PluginPrintgestionNotify::addTags($this);
        asort($this->tag_descriptions);
        return $this->tag_descriptions;
    }

    static function uninstall(Migration $migration) {
        global $DB;

        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => 'glpi_notifications', 'WHERE' => ['itemtype' => PluginPrintgestionAlert::class]]) as $row) {
            (new Notification())->delete(['id' => (int) $row['id']], true);
        }
        return true;
    }
}
